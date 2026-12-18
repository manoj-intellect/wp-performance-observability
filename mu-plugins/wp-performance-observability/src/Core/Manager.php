<?php
/**
 * Management operations shared by WP-CLI and the admin dashboard.
 *
 * Nothing here runs on normal frontend requests.
 *
 * @package WPO
 */

namespace WPO\Core;

use WPO\Profilers\HookProfiler;
use WPO\Reporting\LogReader;
use WPO\Reporting\ReportBuilder;
use WPO\Sampling\RequestClassifier;
use WPO\Security\Redactor;
use WPO\Storage\StorageManager;
use WPO\Support\Json;
use WPO\Support\Ownership;

/**
 * Manager.
 */
final class Manager {

	/** @var Plugin */
	private $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Base configuration (without state overrides) and a fresh state.
	 */
	public function base_config(): Config {
		return Config::load();
	}

	/**
	 * Storage for the effective configuration.
	 */
	public function storage(): StorageManager {
		return $this->plugin->storage;
	}

	/**
	 * Status summary.
	 */
	public function status(): array {
		$config  = $this->base_config();
		$state   = State::load();
		$storage = new StorageManager( $config->with( $state->overrides(), 'state' ) );
		$now     = time();
		if ( $storage->is_emergency() ) {
			list( $active, $reason, $exp ) = array( false, 'emergency', 0 );
		} else {
			list( $active, $reason, $exp ) = $state->evaluate( $config, $now );
		}
		$eff   = $config->with( $state->overrides(), 'state' );
		$usage = $storage->usage();
		$check = $storage->check();
		return array(
			'version'          => defined( 'WPO_VERSION' ) ? WPO_VERSION : '',
			'active'           => $active,
			'reason'           => $reason,
			'expires_at'       => $exp ? gmdate( 'c', $exp ) : '',
			'remaining_hours'  => $exp > $now ? round( ( $exp - $now ) / 3600, 2 ) : 0,
			'label'            => (string) $state->get( 'label' ),
			'started_at'       => $state->get( 'started_at' ) ? gmdate( 'c', (int) $state->get( 'started_at' ) ) : '',
			'emergency'        => $storage->is_emergency(),
			'log_dir'          => $storage->dir(),
			'log_dir_ok'       => $check['ok'],
			'log_dir_problem'  => $check['reason'],
			'log_bytes'        => (int) ( $usage['bytes'] ?? 0 ),
			'log_files'        => (int) ( $usage['files'] ?? 0 ),
			'over_quota'       => ! empty( $usage['over_quota'] ),
			'low_disk'         => ! empty( $usage['low_disk'] ),
			'rates'            => (array) $eff->get( 'sampling.rates' ),
			'rum_enabled'      => (bool) $eff->get( 'rum.enabled' ),
			'rum_rate'         => (float) $eff->get( 'sampling.rum' ),
			'deep_rate'        => (float) $eff->get( 'sampling.deep' ),
			'db_detailed_rate' => (float) $eff->get( 'sampling.database_detailed' ),
			'suspended'        => array_keys( $storage->suspensions() ),
		);
	}

	/**
	 * Open a monitoring window.
	 *
	 * @param float $hours Hours.
	 * @param array $opts sample, rum_sample, no_rum, deep, db_detailed, label, by, clear_emergency.
	 * @return array{ok:bool,message:string}
	 */
	public function enable( float $hours, array $opts ): array {
		$config = $this->base_config();
		$max    = (float) $config->get( 'monitoring.max_hours', 168 );
		if ( $hours <= 0 || $hours > $max ) {
			return array( 'ok' => false, 'message' => sprintf( 'Hours must be between 0 and %s (monitoring.max_hours).', $max ) );
		}
		$storage = new StorageManager( $config );
		$check   = $storage->check();
		if ( ! $check['ok'] ) {
			return array( 'ok' => false, 'message' => 'Log directory is not usable: ' . $check['reason'] . ' (' . $storage->dir() . '). Set WPO_LOG_DIR to a private absolute path.' );
		}
		$prep = $storage->prepare();
		if ( true !== $prep ) {
			return array( 'ok' => false, 'message' => 'Log directory cannot be created or written: ' . (string) $prep );
		}
		if ( $storage->is_emergency() ) {
			if ( empty( $opts['clear_emergency'] ) ) {
				return array( 'ok' => false, 'message' => 'Emergency stop flag is present (' . $storage->emergency_flag() . '). Re-run with --clear-emergency to remove it.' );
			}
			@unlink( $storage->emergency_flag() ); // phpcs:ignore
		}
		$state = State::load();
		$set   = array( 'label' => (string) ( $opts['label'] ?? '' ), 'by' => (string) ( $opts['by'] ?? '' ) );
		$rates = array();
		if ( isset( $opts['sample'] ) && '' !== $opts['sample'] ) {
			$s = (float) $opts['sample'];
			if ( $s < 0 || $s > 1 ) {
				return array( 'ok' => false, 'message' => '--sample must be between 0 and 1.' );
			}
			foreach ( (array) $config->get( 'sampling.rates' ) as $class => $r ) {
				if ( ! in_array( $class, array( 'login', 'cli' ), true ) ) {
					$rates[ $class ] = $s;
				}
			}
		}
		foreach ( (array) ( $opts['rates'] ?? array() ) as $class => $r ) {
			$rates[ $class ] = max( 0.0, min( 1.0, (float) $r ) );
		}
		$set['rates'] = $rates;
		$set['rum']   = isset( $opts['rum_sample'] ) && '' !== $opts['rum_sample'] ? max( 0.0, min( 1.0, (float) $opts['rum_sample'] ) ) : null;
		$set['rum_enabled'] = ! empty( $opts['no_rum'] ) ? false : null;
		$set['deep']        = isset( $opts['deep'] ) && '' !== $opts['deep'] ? max( 0.0, min( 1.0, (float) $opts['deep'] ) ) : null;
		$set['db_detailed'] = isset( $opts['db_detailed'] ) && '' !== $opts['db_detailed'] ? max( 0.0, min( 1.0, (float) $opts['db_detailed'] ) ) : null;
		if ( null !== $set['deep'] && $set['deep'] > 0 && ! HookProfiler::deep_allowed( $config ) ) {
			return array( 'ok' => false, 'message' => 'Deep hook profiling is not allowed by configuration (hooks.deep.enabled, hooks.deep.allow_production).' );
		}
		$state->enable( $hours, $set );
		$storage->clear_suspensions();
		$ok = $state->save();
		$this->audit( 'enable', array( 'hours' => $hours, 'sample' => $opts['sample'] ?? null, 'rum' => $set['rum'], 'deep' => $set['deep'], 'db' => $set['db_detailed'], 'label' => $set['label'] ) );
		return array( 'ok' => true, 'saved' => (bool) $ok, 'message' => sprintf( 'Monitoring enabled for %s hours, until %s UTC.', $hours, gmdate( 'Y-m-d H:i', (int) $state->get( 'expires_at' ) ) ) );
	}

	/**
	 * Close the window.
	 *
	 * @param bool   $emergency Also write the emergency flag file.
	 * @param string $by Who.
	 */
	public function disable( bool $emergency, string $by = '' ): array {
		$state = State::load();
		$state->disable( $by );
		$state->save();
		$msg = 'Monitoring disabled.';
		if ( $emergency ) {
			$storage = $this->storage();
			if ( true === $storage->prepare() && false !== @file_put_contents( $storage->emergency_flag(), gmdate( 'c' ) . "\n" ) && @chmod( $storage->emergency_flag(), 0640 ) ) { // phpcs:ignore
				$msg .= ' Emergency flag written: ' . $storage->emergency_flag();
			} else {
				$msg .= ' Emergency flag could not be written; define WPO_DISABLE in wp-config.php if needed.';
			}
		}
		$this->audit( 'disable', array( 'emergency' => $emergency ) );
		return array( 'ok' => true, 'message' => $msg );
	}

	/**
	 * Small audit trail of management actions (no personal data: user ID only).
	 *
	 * @param string $action Action.
	 * @param array  $data Data.
	 */
	public function audit( string $action, array $data ): void {
		$storage = $this->storage();
		if ( true !== $storage->prepare() ) {
			return;
		}
		$line = Json::encode(
			array(
				'ts'     => gmdate( 'c' ),
				'action' => $action,
				'user'   => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
				'via'    => ( defined( 'WP_CLI' ) && WP_CLI ) ? 'cli' : 'admin',
				'data'   => $data,
			)
		);
		$file = $storage->state_dir() . '/audit.jsonl';
		@file_put_contents( $file, $line . "\n", FILE_APPEND | LOCK_EX ); // phpcs:ignore
		@chmod( $file, 0640 ); // phpcs:ignore
	}

	/**
	 * Collector descriptions (build a registry without starting it).
	 */
	public function collectors(): array {
		$config     = $this->plugin->config;
		$redactor   = new Redactor( (array) $config->get( 'privacy.sensitive_fields', array() ) );
		$s          = new Services( $config, $this->plugin->storage, $redactor, new Ownership( $redactor ), new RequestClassifier( $config ) );
		$registry   = Plugin::build_registry( $s, $config, $this->plugin->storage );
		return $registry->describe();
	}

	/**
	 * Current hook inventory (callbacks per hook with owners) for this process.
	 *
	 * @param string $hook Only this hook (optional).
	 */
	public function hook_inventory( string $hook = '' ): array {
		global $wp_filter;
		$config    = $this->plugin->config;
		$redactor  = new Redactor( (array) $config->get( 'privacy.sensitive_fields', array() ) );
		$own       = new Ownership( $redactor );
		$hooks     = '' !== $hook ? array( $hook ) : (array) $config->get( 'hooks.selected', array() );
		$rows      = array();
		foreach ( $hooks as $h ) {
			if ( empty( $wp_filter[ $h ] ) || ! is_object( $wp_filter[ $h ] ) ) {
				continue;
			}
			foreach ( (array) $wp_filter[ $h ]->callbacks as $prio => $cbs ) {
				foreach ( (array) $cbs as $idx => $item ) {
					if ( 0 === strpos( (string) $idx, 'wpo_' ) ) {
						continue;
					}
					$o      = $own->resolve( $item['function'] ?? null, (string) $idx );
					$rows[] = array(
						'hook'     => $h,
						'priority' => $prio,
						'owner'    => $o['owner'],
						'callback' => $o['label'],
						'file'     => $o['file'] . ( $o['line'] ? ':' . $o['line'] : '' ),
					);
				}
			}
		}
		return $rows;
	}

	/**
	 * Build a report.
	 *
	 * @param array $opts from,to,filters,sections,slow_ms,min_samples.
	 */
	public function report( array $opts ): array {
		$cfg  = $this->plugin->config;
		$opts = $opts + array(
			'from'        => time() - (int) $cfg->get( 'reporting.dashboard_window_hours', 48 ) * 3600,
			'to'          => time(),
			'filters'     => array(),
			'sections'    => array(),
			'min_samples' => (int) $cfg->get( 'reporting.min_samples', 30 ),
			'slow_ms'     => (float) $cfg->get( 'thresholds.slow_request_ms', 1500 ),
			'reservoir'   => (int) $cfg->get( 'reporting.reservoir_size', 20000 ),
			'max_records' => 0,
		);
		$opts += array(
			'expected_contexts' => (array) $cfg->get( 'reporting.expected_contexts', array() ),
			'rum_min_samples'   => (int) $cfg->get( 'reporting.rum_min_samples', 100 ),
			'peak_hours_utc'    => (array) $cfg->get( 'reporting.peak_hours_utc', array() ),
			'high_memory_mb'    => (float) $cfg->get( 'thresholds.high_memory_mb', 200 ),
			'runtime'           => $this->runtime_health(),
		);
		$b = new ReportBuilder( $this->storage()->dir(), $opts );
		if ( ! empty( $opts['group_by'] ) ) {
			$section = $b->grouped( (string) $opts['group_by'] );
			return array(
				'generated_at' => gmdate( 'c' ),
				'window'       => array( 'from' => gmdate( 'c', (int) $opts['from'] ), 'to' => gmdate( 'c', (int) $opts['to'] ) ),
				'filters'      => array_filter( (array) $opts['filters'] ),
				'sections'     => array( $section['id'] => $section ),
				'metrics'      => $b->key_metrics(),
			);
		}
		return $b->build( (array) $opts['sections'] );
	}

	/**
	 * What only the live environment knows: suspensions, dropped records, configuration gaps.
	 */
	public function runtime_health(): array {
		$status = $this->status();
		$cfg    = $this->plugin->config->with( State::load()->overrides(), 'state' );
		$store  = $this->storage();
		$rows   = array();
		$add    = static function ( string $area, string $item, string $value ) use ( &$rows ) {
			$rows[] = array( 'area' => $area, 'item' => $item, 'value' => $value );
		};
		foreach ( (array) $cfg->get( 'collectors', array() ) as $id => $def ) {
			$add( 'config', 'collector ' . $id, empty( $def['enabled'] ) ? 'disabled' : 'enabled' );
		}
		$add( 'sampling', 'window', $status['active'] ? 'active until ' . $status['expires_at'] : 'inactive (' . $status['reason'] . ')' );
		$rates = array();
		foreach ( (array) $cfg->get( 'sampling.rates', array() ) as $class => $rate ) {
			$rates[] = $class . '=' . $rate;
		}
		$add( 'sampling', 'server rates', implode( ', ', $rates ) );
		$add( 'sampling', 'browser / deep / database detail', $cfg->get( 'sampling.rum' ) . ' / ' . $cfg->get( 'sampling.deep' ) . ' / ' . $cfg->get( 'sampling.database_detailed' ) );
		$deep = HookProfiler::deep_allowed( $cfg );
		$add( 'dependency', 'deep profiling', $deep ? 'allowed' : 'not allowed (hooks.deep.enabled / allow_production)' );
		$add( 'dependency', 'database timing', 'detailed' === $cfg->get( 'database.mode' ) || ( defined( 'SAVEQUERIES' ) && SAVEQUERIES ) ? 'available on sampled requests' : 'off (enable with --db-detailed): query times are not collected' );
		$add( 'unsupported', 'queries before the MU plugin loaded', 'cannot be timed' );
		$add( 'unsupported', 'PHP-FPM queue time, page-cache hits', 'not observable from PHP' );
		$add( 'permission', 'log directory', $status['log_dir_ok'] ? ( is_dir( $store->dir() ) && ! is_writable( $store->dir() ) ? 'NOT writable' : 'ok' ) : 'unusable: ' . $status['log_dir_problem'] );
		$add( 'permission', '/proc readable (server collector)', @is_readable( '/proc/stat' ) ? 'yes' : 'no (open_basedir or restricted host; the shell collector may still read it)' ); // phpcs:ignore
		$autoload = $this->autoload_bytes();
		if ( null !== $autoload ) {
			$add( 'database', 'autoloaded options size', self::size( $autoload ) . ( $autoload > 800000 ? ' (large: loaded on every request)' : '' ) );
		}
		return array( 'suspended' => $store->suspensions(), 'dropped' => $store->dropped(), 'rows' => $rows );
	}

	/**
	 * Total size of autoloaded options (one read-only query; CLI and admin only).
	 */
	private function autoload_bytes(): ?int {
		$db = $GLOBALS['wpdb'] ?? null;
		if ( ! is_object( $db ) || empty( $db->options ) || ! method_exists( $db, 'get_var' ) ) {
			return null;
		}
		$v = $db->get_var( "SELECT SUM(LENGTH(option_value)) FROM {$db->options} WHERE autoload IN ('yes','on','auto','auto-on')" ); // phpcs:ignore
		return null === $v ? null : (int) $v;
	}

	/**
	 * Save a rendered report into the reports stream directory.
	 *
	 * @param string $content Content.
	 * @param string $ext Extension.
	 * @param string $name Base name (optional).
	 * @return string|null Path.
	 */
	public function save_report( string $content, string $ext, string $name = '' ): ?string {
		$dir = $this->storage()->stream_dir( 'reports' );
		if ( null === $dir ) {
			return null;
		}
		$name = '' !== $name ? preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $name ) ) : 'report-' . gmdate( 'Ymd-His' );
		$ext  = preg_replace( '/[^a-z]/', '', $ext );
		$file = $dir . '/' . $name . '.' . $ext;
		return StorageManager::atomic_write( $file, $content ) ? $file : null;
	}

	/**
	 * Environment health checks.
	 *
	 * @return array<int,array{check:string,status:string,detail:string}>
	 */
	public function doctor(): array {
		$out = array();
		$add = static function ( string $check, string $status, string $detail ) use ( &$out ) {
			$out[] = array( 'check' => $check, 'status' => $status, 'detail' => $detail );
		};
		$cfg = $this->plugin->config;

		$add( 'PHP version', version_compare( PHP_VERSION, '7.4', '>=' ) ? 'ok' : 'fail', PHP_VERSION );
		$add( 'hrtime()', function_exists( 'hrtime' ) ? 'ok' : 'warn', function_exists( 'hrtime' ) ? 'monotonic nanosecond clock available' : 'falls back to microtime (less precise)' );
		$add( 'getrusage()', function_exists( 'getrusage' ) ? 'ok' : 'warn', function_exists( 'getrusage' ) ? 'CPU time available' : 'CPU time not reported' );

		$errors = $cfg->validate();
		$add( 'Configuration', $errors ? 'fail' : 'ok', $errors ? implode( '; ', $errors ) : 'valid' );

		$st    = $this->storage();
		$check = $st->check();
		$add( 'Log directory location', $check['ok'] ? ( $check['public'] ? 'warn' : 'ok' ) : 'fail', $st->dir() . ( $check['ok'] ? ( $check['public'] ? ' (inside web root, explicitly allowed)' : ' (outside web root)' ) : ' - ' . $check['reason'] ) );
		if ( $check['ok'] ) {
			$exists = is_dir( $st->dir() );
			$w      = $exists && is_writable( $st->dir() );
			$add( 'Log directory writable', $w ? 'ok' : ( $exists ? 'fail' : 'warn' ), $exists ? ( $w ? 'writable' : 'not writable by PHP user' ) : 'does not exist yet; created on enable' );
			$probe = $exists ? $st->dir() : dirname( $st->dir() );
			$free  = @disk_free_space( $probe ); // phpcs:ignore
			$min   = (int) $cfg->get( 'storage.min_free_disk_bytes' );
			$add( 'Free disk', false === $free ? 'warn' : ( $free < $min ? 'fail' : 'ok' ), false === $free ? 'unknown' : self::size( (int) $free ) . ' free (minimum ' . self::size( $min ) . ')' );
		}
		$add( 'Emergency flag', $st->is_emergency() ? 'warn' : 'ok', $st->is_emergency() ? 'present: monitoring is forced off' : 'absent' );

		$sq = defined( 'SAVEQUERIES' ) && SAVEQUERIES;
		$add( 'SAVEQUERIES', $sq ? 'warn' : 'ok', $sq ? 'defined true globally in wp-config.php: every request stores every query (memory and CPU cost). Recommend removing it; WPO enables it only for sampled detailed requests.' : 'not globally enabled' );
		$add( 'WP_DEBUG', ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ? 'warn' : 'ok', ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ? 'enabled: debug notices add overhead and distort timings' : 'disabled' );

		$others = \WPO\Collectors\RequestCollector::other_monitors();
		$add( 'Other profilers loaded', $others ? 'warn' : 'ok', $others ? implode( ', ', $others ) . ' (overlapping instrumentation inflates timings; disable during the window)' : 'none detected' );

		$dropins = array();
		foreach ( array( 'advanced-cache.php', 'object-cache.php', 'db.php', 'sunrise.php', 'fatal-error-handler.php' ) as $d ) {
			if ( defined( 'WP_CONTENT_DIR' ) && file_exists( WP_CONTENT_DIR . '/' . $d ) ) {
				$dropins[] = $d;
			}
		}
		$add( 'Drop-ins', in_array( 'db.php', $dropins, true ) ? 'warn' : 'ok', $dropins ? implode( ', ', $dropins ) . ( in_array( 'db.php', $dropins, true ) ? ' (custom db.php may report queries differently)' : '' ) : 'none' );
		$add( 'Page cache (WP_CACHE)', ( defined( 'WP_CACHE' ) && WP_CACHE ) ? 'ok' : 'info', ( defined( 'WP_CACHE' ) && WP_CACHE ) ? 'enabled: cached pages never reach PHP and are only visible via browser RUM' : 'disabled' );
		$add( 'Object cache', function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ? 'ok' : 'info', function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ? 'persistent object cache active (RUM rate limiting uses it)' : 'no persistent object cache (RUM rate limiting falls back to a file counter)' );
		$add( 'DISABLE_WP_CRON', ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ? 'info' : 'info', ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ? 'true: cron runs from a system cron job; cron requests are monitored when they hit wp-cron.php' : 'false: cron spawns from visitor requests' );
		$add( 'Action Scheduler', class_exists( 'ActionScheduler' ) ? 'ok' : 'info', class_exists( 'ActionScheduler' ) ? 'available' : 'not loaded' );
		$wc = defined( 'WC_VERSION' ) ? WC_VERSION : '';
		$hp = '';
		if ( $wc && class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'custom_orders_table_usage_is_enabled' ) ) {
			$hp = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? ', HPOS on' : ', HPOS off';
		}
		$add( 'WooCommerce', $wc ? 'ok' : 'info', $wc ? $wc . $hp : 'not active (WooCommerce collector stays idle)' );
		$add( 'Multisite', 'info', function_exists( 'is_multisite' ) && is_multisite() ? 'yes: one log directory for the network, records carry blog_id' : 'no' );
		$rocket_delay = function_exists( 'get_rocket_option' ) ? (bool) get_rocket_option( 'delay_js' ) : null;
		$add( 'WP Rocket delay JS', null === $rocket_delay ? 'info' : ( $rocket_delay && ! $cfg->get( 'rum.wp_rocket_exclusions' ) ? 'warn' : 'ok' ), null === $rocket_delay ? 'WP Rocket not active' : ( $rocket_delay ? 'enabled: the RUM script runs after first interaction unless rum.wp_rocket_exclusions is true; early metrics may be missed' : 'disabled' ) );
		$oc = function_exists( 'opcache_get_status' ) ? @opcache_get_status( false ) : false; // phpcs:ignore
		$add( 'OPcache', is_array( $oc ) && ! empty( $oc['opcache_enabled'] ) ? 'ok' : 'warn', is_array( $oc ) && ! empty( $oc['opcache_enabled'] ) ? 'enabled' : 'disabled or not visible from this SAPI (CLI often differs from PHP-FPM)' );
		$state = $this->status();
		$add( 'Monitoring window', $state['active'] ? 'ok' : 'info', $state['active'] ? 'active until ' . $state['expires_at'] : 'inactive (' . $state['reason'] . ')' );
		return $out;
	}

	/**
	 * Log files listing.
	 */
	public function logs(): array {
		$rows = array();
		foreach ( $this->storage()->files() as $f ) {
			$rows[] = array(
				'stream' => $f['stream'],
				'file'   => $f['name'],
				'bytes'  => $f['size'],
				'size'   => self::size( $f['size'] ),
				'date'   => $f['date'],
			);
		}
		return $rows;
	}

	/**
	 * Delete every log file (not state, not reports unless asked).
	 *
	 * @param bool $dry_run Report only.
	 * @param bool $include_reports Also delete reports.
	 */
	public function purge( bool $dry_run, bool $include_reports = false ): array {
		$deleted = array();
		foreach ( $this->storage()->files() as $f ) {
			if ( 'reports' === $f['stream'] && ! $include_reports ) {
				continue;
			}
			$deleted[] = $f['name'];
			if ( ! $dry_run ) {
				@unlink( $f['path'] ); // phpcs:ignore
			}
		}
		if ( ! $dry_run ) {
			$this->audit( 'purge', array( 'files' => count( $deleted ) ) );
		}
		return $deleted;
	}

	/**
	 * Parse a time window from CLI/admin args.
	 *
	 * @param array $a last, from, to.
	 * @return array{0:int,1:int}
	 */
	public static function window( array $a, int $default_hours = 48 ): array {
		$to   = time();
		$from = $to - $default_hours * 3600;
		if ( ! empty( $a['last'] ) ) {
			$s = LogReader::parse_last( (string) $a['last'] );
			if ( $s > 0 ) {
				$from = $to - $s;
			}
		}
		if ( ! empty( $a['from'] ) ) {
			$f = LogReader::parse_time( (string) $a['from'] );
			if ( null !== $f ) {
				$from = $f;
			}
		}
		if ( ! empty( $a['to'] ) ) {
			$t = LogReader::parse_time( (string) $a['to'] );
			if ( null !== $t ) {
				$to = $t;
			}
		}
		return array( $from, $to );
	}

	/**
	 * Human-readable size (no dependency on WordPress size_format()).
	 *
	 * @param int $bytes Bytes.
	 */
	public static function size( int $bytes ): string {
		$u = array( 'B', 'KB', 'MB', 'GB', 'TB' );
		$i = 0;
		$v = (float) $bytes;
		while ( $v >= 1024 && $i < 4 ) {
			$v /= 1024;
			++$i;
		}
		return round( $v, $i ? 1 : 0 ) . ' ' . $u[ $i ];
	}
}
