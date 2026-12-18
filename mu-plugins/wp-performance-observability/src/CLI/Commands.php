<?php
/**
 * WP-CLI commands: `wp wpo ...`.
 *
 * @package WPO
 */

namespace WPO\CLI;

use WPO\Core\Config;
use WPO\Core\Manager;
use WPO\Core\Plugin;
use WPO\Reporting\Comparison;
use WPO\Reporting\Renderers\Renderer;
use WPO\Reporting\ReportBuilder;
use WPO\Sampling\Sampler;

/**
 * Command set.
 */
final class Commands {

	/** @var Plugin */
	private $plugin;

	/** @var Manager */
	private $m;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
		$this->m      = new Manager( $plugin );
	}

	/**
	 * Register every command.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public static function register( Plugin $plugin ): void {
		$c   = new self( $plugin );
		$fmt = array( 'type' => 'assoc', 'name' => 'format', 'optional' => true, 'default' => 'table', 'options' => array( 'table', 'json', 'csv', 'yaml' ) );
		$win = array(
			array( 'type' => 'assoc', 'name' => 'last', 'optional' => true, 'description' => 'Window length, e.g. 24h, 7d, 90m.' ),
			array( 'type' => 'assoc', 'name' => 'from', 'optional' => true, 'description' => 'Start (ISO 8601 or Y-m-d H:i, UTC).' ),
			array( 'type' => 'assoc', 'name' => 'to', 'optional' => true, 'description' => 'End (UTC).' ),
		);
		$flt = array(
			array( 'type' => 'assoc', 'name' => 'type', 'optional' => true, 'description' => 'Request type: frontend, ajax, wc-ajax, rest, admin, cron (comma list).' ),
			array( 'type' => 'assoc', 'name' => 'page-type', 'optional' => true, 'description' => 'Page type: product, product_category, shop, cart, checkout, home ...' ),
			array( 'type' => 'assoc', 'name' => 'device', 'optional' => true, 'description' => 'mobile, tablet, desktop, bot.' ),
			array( 'type' => 'assoc', 'name' => 'device-tier', 'optional' => true, 'description' => 'low, medium, high, unknown (browser data).' ),
			array( 'type' => 'assoc', 'name' => 'endpoint', 'optional' => true, 'description' => 'Route or AJAX action substring.' ),
			array( 'type' => 'assoc', 'name' => 'plugin', 'optional' => true, 'description' => 'Plugin slug (plugin loading and ownership sections).' ),
			array( 'type' => 'assoc', 'name' => 'hook', 'optional' => true, 'description' => 'Hook name (hook section).' ),
			array( 'type' => 'assoc', 'name' => 'integration', 'optional' => true, 'description' => 'Integration name, e.g. odoo.' ),
			array( 'type' => 'assoc', 'name' => 'auth', 'optional' => true, 'description' => 'guest, user, staff.' ),
			array( 'type' => 'assoc', 'name' => 'cache-status', 'optional' => true, 'description' => 'Browser: direct, cached_response, uncorrelated.' ),
			array( 'type' => 'flag', 'name' => 'slow-only', 'optional' => true, 'description' => 'Only requests over the slow threshold.' ),
			array( 'type' => 'assoc', 'name' => 'request-id', 'optional' => true, 'description' => 'One request id.' ),
			array( 'type' => 'assoc', 'name' => 'min-duration', 'optional' => true, 'description' => 'Only requests taking at least this many ms.' ),
			array( 'type' => 'assoc', 'name' => 'callback', 'optional' => true, 'description' => 'Callback name substring (callback sections).' ),
			array( 'type' => 'assoc', 'name' => 'action-hook', 'optional' => true, 'description' => 'Scheduled hook substring (cron sections).' ),
			array( 'type' => 'assoc', 'name' => 'min-samples', 'optional' => true, 'description' => 'Minimum samples for a percentile to be reported as reliable.' ),
		);

		\WP_CLI::add_command( 'wpo status', array( $c, 'status' ), array( 'shortdesc' => 'Show monitoring state, window, sampling and storage.', 'synopsis' => array( $fmt ) ) );
		\WP_CLI::add_command(
			'wpo enable',
			array( $c, 'enable' ),
			array(
				'shortdesc' => 'Open a time-limited monitoring window.',
				'synopsis'  => array(
					array( 'type' => 'assoc', 'name' => 'hours', 'optional' => true, 'default' => '48', 'description' => 'Window length in hours (max monitoring.max_hours).' ),
					array( 'type' => 'assoc', 'name' => 'sample', 'optional' => true, 'description' => 'Server sampling rate 0..1 for every request class (login and CLI excluded).' ),
					array( 'type' => 'assoc', 'name' => 'rum-sample', 'optional' => true, 'description' => 'Browser sampling rate 0..1.' ),
					array( 'type' => 'flag', 'name' => 'rum', 'optional' => true, 'description' => 'Browser monitoring follows the configuration; pass --no-rum to switch it off for this window.' ),
					array( 'type' => 'assoc', 'name' => 'deep', 'optional' => true, 'description' => 'Deep per-callback hook profiling rate (only if allowed by configuration).' ),
					array( 'type' => 'assoc', 'name' => 'db-detailed', 'optional' => true, 'description' => 'Rate of requests with SAVEQUERIES detail (fingerprints only, never values).' ),
					array( 'type' => 'assoc', 'name' => 'rate', 'optional' => true, 'description' => 'Per class overrides: class=rate,class=rate (e.g. wc_ajax=0.2,integration=0.5).' ),
					array( 'type' => 'assoc', 'name' => 'label', 'optional' => true, 'description' => 'Label for this window, e.g. before-change.' ),
					array( 'type' => 'flag', 'name' => 'clear-emergency', 'optional' => true, 'description' => 'Remove the emergency stop flag.' ),
				),
			)
		);
		\WP_CLI::add_command(
			'wpo disable',
			array( $c, 'disable' ),
			array(
				'shortdesc' => 'Close the monitoring window immediately.',
				'synopsis'  => array( array( 'type' => 'flag', 'name' => 'emergency', 'optional' => true, 'description' => 'Also write the emergency stop flag file (blocks enabling until cleared).' ) ),
			)
		);
		\WP_CLI::add_command( 'wpo config list', array( $c, 'config_list' ), array( 'shortdesc' => 'Show the effective configuration and where each value comes from.', 'synopsis' => array( array( 'type' => 'assoc', 'name' => 'filter', 'optional' => true, 'description' => 'Only keys starting with this prefix.' ), $fmt ) ) );
		\WP_CLI::add_command( 'wpo config validate', array( $c, 'config_validate' ), array( 'shortdesc' => 'Validate the configuration.' ) );
		\WP_CLI::add_command( 'wpo collectors list', array( $c, 'collectors_list' ), array( 'shortdesc' => 'List collectors with enabled, available and suspended state.', 'synopsis' => array( $fmt ) ) );
		\WP_CLI::add_command( 'wpo collectors reset', array( $c, 'collectors_reset' ), array( 'shortdesc' => 'Clear automatic collector suspensions.' ) );
		\WP_CLI::add_command( 'wpo doctor', array( $c, 'doctor' ), array( 'shortdesc' => 'Check the environment for monitoring readiness and distortions.', 'synopsis' => array( $fmt ) ) );
		\WP_CLI::add_command( 'wpo logs list', array( $c, 'logs_list' ), array( 'shortdesc' => 'List log files.', 'synopsis' => array( array( 'type' => 'assoc', 'name' => 'stream', 'optional' => true ), $fmt ) ) );
		\WP_CLI::add_command( 'wpo logs size', array( $c, 'logs_size' ), array( 'shortdesc' => 'Total log size per stream.', 'synopsis' => array( $fmt ) ) );
		\WP_CLI::add_command( 'wpo logs rotate', array( $c, 'logs_rotate' ), array( 'shortdesc' => 'Run retention, quota and disk checks now.', 'synopsis' => array( array( 'type' => 'flag', 'name' => 'dry-run', 'optional' => true ) ) ) );
		\WP_CLI::add_command(
			'wpo logs cleanup',
			array( $c, 'logs_cleanup' ),
			array(
				'shortdesc' => 'Delete log files (all, or older than retention).',
				'synopsis'  => array(
					array( 'type' => 'flag', 'name' => 'all', 'optional' => true, 'description' => 'Delete every log file, not only expired ones.' ),
					array( 'type' => 'flag', 'name' => 'include-reports', 'optional' => true, 'description' => 'With --all, also delete saved reports and snapshots.' ),
					array( 'type' => 'flag', 'name' => 'dry-run', 'optional' => true, 'description' => 'Show what would be deleted.' ),
					array( 'type' => 'flag', 'name' => 'yes', 'optional' => true, 'description' => 'Do not ask for confirmation.' ),
				),
			)
		);
		\WP_CLI::add_command( 'wpo health', array( $c, 'health' ), array( 'shortdesc' => 'Collector health, sample counts, suspensions and data quality.', 'synopsis' => array_merge( $win, array( array( 'type' => 'assoc', 'name' => 'format', 'optional' => true, 'default' => 'text', 'options' => array( 'text', 'markdown', 'json', 'csv', 'html' ) ) ) ) ) );
		\WP_CLI::add_command( 'wpo token', array( $c, 'token' ), array( 'shortdesc' => "Print today's force-profile token (?wpo_profile=<token>) for a fully profiled test request." ) );
		\WP_CLI::add_command( 'wpo hooks inventory', array( $c, 'hooks_inventory' ), array( 'shortdesc' => 'Callbacks attached to the watched hooks (as loaded in this CLI process).', 'synopsis' => array( array( 'type' => 'assoc', 'name' => 'hook', 'optional' => true ), $fmt ) ) );

		$report_syn = array_merge(
			$win,
			$flt,
			array(
				array( 'type' => 'assoc', 'name' => 'sections', 'optional' => true, 'description' => 'Comma list of section ids (default all). See `wp wpo report --list-sections`.' ),
				array( 'type' => 'assoc', 'name' => 'group-by', 'optional' => true, 'description' => 'page, route, class, device, device-tier, hour, endpoint, plugin, hook.' ),
				array( 'type' => 'assoc', 'name' => 'slow-ms', 'optional' => true, 'description' => 'Slow request threshold (default thresholds.slow_request_ms).' ),
				array( 'type' => 'assoc', 'name' => 'format', 'optional' => true, 'default' => 'text', 'options' => array( 'text', 'markdown', 'html', 'json', 'csv' ) ),
				array( 'type' => 'flag', 'name' => 'save', 'optional' => true, 'description' => 'Save the output under reports/ in the log directory.' ),
				array( 'type' => 'flag', 'name' => 'list-sections', 'optional' => true ),
			)
		);
		\WP_CLI::add_command( 'wpo report', array( $c, 'report' ), array( 'shortdesc' => 'Generate a performance report from the logs.', 'synopsis' => $report_syn ) );
		\WP_CLI::add_command(
			'wpo export',
			array( $c, 'export' ),
			array(
				'shortdesc' => 'Export a report to a file (csv, json, markdown, html).',
				'synopsis'  => array_merge(
					array( array( 'type' => 'positional', 'name' => 'format', 'options' => array( 'csv', 'json', 'markdown', 'html' ) ) ),
					$win,
					$flt,
					array(
						array( 'type' => 'assoc', 'name' => 'sections', 'optional' => true ),
						array( 'type' => 'assoc', 'name' => 'output', 'optional' => true, 'description' => 'File path. Default: reports/ in the log directory.' ),
					)
				),
			)
		);
		\WP_CLI::add_command(
			'wpo snapshot save',
			array( $c, 'snapshot_save' ),
			array(
				'shortdesc' => 'Save key metrics of a window as a named snapshot for later comparison.',
				'synopsis'  => array_merge( array( array( 'type' => 'positional', 'name' => 'name' ) ), $win, $flt ),
			)
		);
		\WP_CLI::add_command( 'wpo snapshot list', array( $c, 'snapshot_list' ), array( 'shortdesc' => 'List saved snapshots.', 'synopsis' => array( $fmt ) ) );
		\WP_CLI::add_command(
			'wpo compare',
			array( $c, 'compare' ),
			array(
				'shortdesc' => 'Compare two snapshots, two windows, device tiers or page types.',
				'synopsis'  => array(
					array( 'type' => 'assoc', 'name' => 'before', 'optional' => true, 'description' => 'Snapshot name, or a window: 2026-12-01..2026-12-03.' ),
					array( 'type' => 'assoc', 'name' => 'after', 'optional' => true, 'description' => 'Snapshot name, or a window.' ),
					array( 'type' => 'assoc', 'name' => 'device-tier', 'optional' => true, 'description' => 'Side by side tiers in one window, e.g. low,high.' ),
					array( 'type' => 'assoc', 'name' => 'page', 'optional' => true, 'description' => 'Side by side page types in one window, e.g. product,product_category.' ),
					array( 'type' => 'assoc', 'name' => 'metric', 'optional' => true, 'description' => 'Only metrics containing this text.' ),
					array( 'type' => 'assoc', 'name' => 'last', 'optional' => true ),
					array( 'type' => 'assoc', 'name' => 'min-samples', 'optional' => true ),
					array( 'type' => 'assoc', 'name' => 'format', 'optional' => true, 'default' => 'table', 'options' => array( 'table', 'json', 'csv', 'markdown' ) ),
				),
			)
		);
		\WP_CLI::add_command( 'wpo recommendations', array( $c, 'recommendations' ), array( 'shortdesc' => 'Bottleneck indicators and optimisation opportunities (analysis only; nothing is changed).', 'synopsis' => array_merge( $win, $flt, array( array( 'type' => 'assoc', 'name' => 'format', 'optional' => true, 'default' => 'text', 'options' => array( 'text', 'markdown', 'json' ) ) ) ) ) );
	}

	/**
	 * Output rows.
	 *
	 * @param array  $rows Rows.
	 * @param array  $a Assoc args.
	 * @param array  $cols Columns (optional).
	 */
	private function out( array $rows, array $a, array $cols = array() ): void {
		$format = (string) ( $a['format'] ?? 'table' );
		if ( ! $rows ) {
			if ( 'json' === $format ) {
				\WP_CLI::line( '[]' );
			} else {
				\WP_CLI::log( 'No rows.' );
			}
			return;
		}
		if ( ! $cols ) {
			$cols = array_keys( reset( $rows ) );
		}
		foreach ( $rows as &$r ) {
			foreach ( $r as $k => $v ) {
				if ( is_array( $v ) || is_bool( $v ) || null === $v ) {
					$r[ $k ] = 'json' === $format ? $v : Renderer::cell( $v );
				}
			}
		}
		unset( $r );
		\WP_CLI\Utils\format_items( $format, $rows, $cols );
	}

	/**
	 * Show status.
	 *
	 * @param array $args Args.
	 * @param array $a Assoc.
	 */
	public function status( $args, $a ) {
		$s = $this->m->status();
		if ( 'json' === ( $a['format'] ?? '' ) ) {
			\WP_CLI::line( (string) wp_json_encode( $s, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		$rows = array();
		foreach ( $s as $k => $v ) {
			$rows[] = array( 'key' => $k, 'value' => Renderer::cell( $v ) );
		}
		$this->out( $rows, $a, array( 'key', 'value' ) );
		if ( ! $s['active'] ) {
			\WP_CLI::log( 'Monitoring is inactive (' . $s['reason'] . '). Start a window with: wp wpo enable --hours=48' );
		}
	}

	/**
	 * Enable.
	 *
	 * @param array $args Args.
	 * @param array $a Assoc.
	 */
	public function enable( $args, $a ) {
		$rates = array();
		if ( ! empty( $a['rate'] ) ) {
			foreach ( explode( ',', (string) $a['rate'] ) as $pair ) {
				$kv = explode( '=', $pair, 2 );
				if ( 2 !== count( $kv ) || ! is_numeric( $kv[1] ) ) {
					\WP_CLI::error( 'Invalid --rate pair: ' . $pair );
				}
				$rates[ trim( $kv[0] ) ] = (float) $kv[1];
			}
		}
		$r = $this->m->enable(
			(float) ( $a['hours'] ?? 48 ),
			array(
				'sample'          => $a['sample'] ?? '',
				'rum_sample'      => $a['rum-sample'] ?? '',
				'no_rum'          => array_key_exists( 'rum', $a ) && ! $a['rum'], // --no-rum.
				'deep'            => $a['deep'] ?? '',
				'db_detailed'     => $a['db-detailed'] ?? '',
				'rates'           => $rates,
				'label'           => (string) ( $a['label'] ?? '' ),
				'by'              => 'cli',
				'clear_emergency' => ! empty( $a['clear-emergency'] ),
			)
		);
		if ( ! $r['ok'] ) {
			\WP_CLI::error( $r['message'] );
		}
		\WP_CLI::success( $r['message'] );
		if ( defined( 'SAVEQUERIES' ) && SAVEQUERIES ) {
			\WP_CLI::warning( 'SAVEQUERIES is defined true globally in wp-config.php. This costs memory and CPU on every request; consider removing it during the window.' );
		}
		$others = \WPO\Collectors\RequestCollector::other_monitors();
		if ( $others ) {
			\WP_CLI::warning( 'Other profilers are loaded and will inflate timings: ' . implode( ', ', $others ) );
		}
	}

	/**
	 * Disable.
	 *
	 * @param array $args Args.
	 * @param array $a Assoc.
	 */
	public function disable( $args, $a ) {
		$r = $this->m->disable( ! empty( $a['emergency'] ), 'cli' );
		\WP_CLI::success( $r['message'] );
	}

	/**
	 * Config list.
	 *
	 * @param array $args Args.
	 * @param array $a Assoc.
	 */
	public function config_list( $args, $a ) {
		$cfg    = $this->plugin->config;
		$src    = $cfg->sources();
		$prefix = (string) ( $a['filter'] ?? '' );
		$rows   = array();
		foreach ( Config::flatten( $cfg->all() ) as $k => $v ) {
			if ( '' !== $prefix && 0 !== strpos( $k, $prefix ) ) {
				continue;
			}
			// Values that can authenticate a caller are never printed.
			$secret = preg_match( '/header_equals|secret|password|force_token/i', $k ) && array() !== $v && '' !== $v;
			$rows[] = array( 'key' => $k, 'value' => $secret ? '[redacted]' : Renderer::cell( $v ), 'source' => $src[ $k ] ?? 'default' );
		}
		$this->out( $rows, $a, array( 'key', 'value', 'source' ) );
	}

	/**
	 * Validate config.
	 */
	public function config_validate() {
		$errors = $this->m->base_config()->validate();
		if ( $errors ) {
			foreach ( $errors as $e ) {
				\WP_CLI::warning( $e );
			}
			\WP_CLI::error( count( $errors ) . ' configuration problem(s).' );
		}
		\WP_CLI::success( 'Configuration is valid.' );
	}

	/**
	 * Collectors.
	 *
	 * @param array $args Args.
	 * @param array $a Assoc.
	 */
	public function collectors_list( $args, $a ) {
		$this->out( $this->m->collectors(), $a, array( 'id', 'label', 'enabled', 'available', 'suspended' ) );
	}

	/**
	 * Reset suspensions.
	 */
	public function collectors_reset() {
		$this->m->storage()->clear_suspensions();
		\WP_CLI::success( 'Collector suspensions cleared.' );
	}

	/**
	 * Doctor.
	 *
	 * @param array $args Args.
	 * @param array $a Assoc.
	 */
	public function doctor( $args, $a ) {
		$rows = $this->m->doctor();
		$this->out( $rows, $a, array( 'check', 'status', 'detail' ) );
		$fails = count( array_filter( $rows, static function ( $r ) { return 'fail' === $r['status']; } ) );
		$warns = count( array_filter( $rows, static function ( $r ) { return 'warn' === $r['status']; } ) );
		if ( 'table' === ( $a['format'] ?? 'table' ) ) {
			\WP_CLI::log( sprintf( '%d failure(s), %d warning(s).', $fails, $warns ) );
		}
	}

	/**
	 * Logs list.
	 *
	 * @param array $args Args.
	 * @param array $a Assoc.
	 */
	public function logs_list( $args, $a ) {
		$rows = $this->m->logs();
		if ( ! empty( $a['stream'] ) ) {
			$rows = array_values( array_filter( $rows, static function ( $r ) use ( $a ) { return $r['stream'] === $a['stream']; } ) );
		}
		$this->out( $rows, $a, array( 'stream', 'file', 'size', 'bytes', 'date' ) );
	}

	/**
	 * Logs size.
	 *
	 * @param array $args Args.
	 * @param array $a Assoc.
	 */
	public function logs_size( $args, $a ) {
		$by = array();
		$t  = 0;
		foreach ( $this->m->logs() as $r ) {
			$by[ $r['stream'] ] = ( $by[ $r['stream'] ] ?? array( 'stream' => $r['stream'], 'files' => 0, 'bytes' => 0 ) );
			++$by[ $r['stream'] ]['files'];
			$by[ $r['stream'] ]['bytes'] += $r['bytes'];
			$t                           += $r['bytes'];
		}
		ksort( $by );
		$rows = array();
		foreach ( $by as $r ) {
			$r['size'] = Manager::size( $r['bytes'] );
			$rows[]    = $r;
		}
		$cfg    = $this->plugin->config;
		$rows[] = array( 'stream' => 'TOTAL', 'files' => array_sum( array_column( $rows, 'files' ) ), 'bytes' => $t, 'size' => Manager::size( $t ) . ' of ' . Manager::size( (int) $cfg->get( 'storage.max_total_bytes' ) ) );
		$this->out( $rows, $a, array( 'stream', 'files', 'size', 'bytes' ) );
	}

	/**
	 * Rotate / maintain.
	 *
	 * @param array $args Args.
	 * @param array $a Assoc.
	 */
	public function logs_rotate( $args, $a ) {
		$dry = ! empty( $a['dry-run'] );
		$r   = $this->m->storage()->maintain( $dry );
		if ( $r['locked'] ) {
			\WP_CLI::warning( 'Maintenance is already running in another process.' );
			return;
		}
		foreach ( $r['deleted'] as $f ) {
			\WP_CLI::log( ( $dry ? 'Would delete: ' : 'Deleted: ' ) . $f );
		}
		\WP_CLI::success( sprintf( '%d file(s), %s retained. Over quota: %s. Low disk: %s.', $r['files'], Manager::size( $r['bytes'] ), $r['over_quota'] ? 'yes' : 'no', $r['low_disk'] ? 'yes' : 'no' ) );
	}

	/**
	 * Cleanup.
	 *
	 * @param array $args Args.
	 * @param array $a Assoc.
	 */
	public function logs_cleanup( $args, $a ) {
		$dry = ! empty( $a['dry-run'] );
		if ( empty( $a['all'] ) ) {
			$this->logs_rotate( $args, $a );
			return;
		}
		$list = $this->m->purge( true, ! empty( $a['include-reports'] ) );
		if ( ! $list ) {
			\WP_CLI::success( 'Nothing to delete.' );
			return;
		}
		if ( $dry ) {
			foreach ( $list as $f ) {
				\WP_CLI::log( 'Would delete: ' . $f );
			}
			\WP_CLI::success( count( $list ) . ' file(s) would be deleted.' );
			return;
		}
		\WP_CLI::confirm( sprintf( 'Delete %d log file(s) in %s?', count( $list ), $this->m->storage()->dir() ), $a );
		$done = $this->m->purge( false, ! empty( $a['include-reports'] ) );
		\WP_CLI::success( count( $done ) . ' file(s) deleted.' );
	}

	/**
	 * Force-profile token.
	 */
	public function token() {
		\WP_CLI::line( Sampler::force_token() );
		\WP_CLI::log( 'Append ?wpo_profile=<token> to a URL for one fully profiled request (valid today, UTC; excluded from population statistics). Only while monitoring is active.' );
	}

	/**
	 * Hook inventory.
	 *
	 * @param array $args Args.
	 * @param array $a Assoc.
	 */
	public function hooks_inventory( $args, $a ) {
		$this->out( $this->m->hook_inventory( (string) ( $a['hook'] ?? '' ) ), $a, array( 'hook', 'priority', 'owner', 'callback', 'file' ) );
		\WP_CLI::log( 'Note: this is the CLI process view. Frontend-only callbacks are captured in the hooks log stream (inventory) during monitoring.' );
	}

	/**
	 * Report options from assoc args.
	 *
	 * @param array $a Assoc.
	 */
	private function report_opts( array $a ): array {
		list( $from, $to ) = Manager::window( $a, (int) $this->plugin->config->get( 'reporting.dashboard_window_hours', 48 ) );
		$filters           = array();
		foreach ( array( 'type', 'page-type' => 'page', 'device', 'device-tier' => 'device_tier', 'endpoint', 'plugin', 'hook', 'integration', 'auth', 'cache-status' => 'cache_status', 'request-id' => 'request_id', 'min-duration' => 'min_duration', 'callback', 'action-hook' => 'action_hook' ) as $k => $v ) {
			$arg = is_int( $k ) ? $v : $k;
			if ( isset( $a[ $arg ] ) && '' !== $a[ $arg ] ) {
				$filters[ $v ] = (string) $a[ $arg ];
			}
		}
		if ( ! empty( $a['slow-only'] ) ) {
			$filters['slow_only'] = true;
		}
		$o = array( 'from' => $from, 'to' => $to, 'filters' => $filters );
		if ( isset( $a['min-samples'] ) ) {
			$o['min_samples'] = max( 1, (int) $a['min-samples'] );
		}
		if ( isset( $a['slow-ms'] ) ) {
			$o['slow_ms'] = max( 1.0, (float) $a['slow-ms'] );
		}
		if ( ! empty( $a['sections'] ) ) {
			$o['sections'] = array_map( 'trim', explode( ',', (string) $a['sections'] ) );
		}
		if ( ! empty( $a['group-by'] ) ) {
			$o['group_by'] = (string) $a['group-by'];
		}
		return $o;
	}

	/**
	 * Report.
	 *
	 * @param array $args Args.
	 * @param array $a Assoc.
	 */
	public function report( $args, $a ) {
		if ( ! empty( $a['list-sections'] ) ) {
			$rows = array();
			foreach ( ReportBuilder::types() as $id => $t ) {
				$rows[] = array( 'id' => $id, 'title' => $t );
			}
			$this->out( $rows, array( 'format' => 'table' ) );
			return;
		}
		$format = (string) ( $a['format'] ?? 'text' );
		$report = $this->m->report( $this->report_opts( $a ) );
		$out    = Renderer::render( $report, $format );
		if ( ! empty( $a['save'] ) ) {
			$ext  = array( 'markdown' => 'md', 'text' => 'txt' )[ $format ] ?? $format;
			$path = $this->m->save_report( $out, $ext );
			if ( null === $path ) {
				\WP_CLI::error( 'Could not save the report (log directory not writable).' );
			}
			\WP_CLI::success( 'Saved ' . $path );
			return;
		}
		\WP_CLI::line( $out );
		$stats = $report['reader'] ?? array();
		if ( ! empty( $stats['bad'] ) ) {
			\WP_CLI::warning( $stats['bad'] . ' unreadable log line(s) were skipped.' );
		}
	}

	/**
	 * Collector health: the collector_health report section.
	 *
	 * @param array $args Args.
	 * @param array $a Assoc.
	 */
	public function health( $args, $a ) {
		$this->report( $args, array( 'sections' => 'collector_health' ) + $a );
	}

	/**
	 * Export.
	 *
	 * @param array $args Args.
	 * @param array $a Assoc.
	 */
	public function export( $args, $a ) {
		$format = (string) $args[0];
		$report = $this->m->report( $this->report_opts( $a ) );
		$out    = Renderer::render( $report, $format );
		$ext    = 'markdown' === $format ? 'md' : $format;
		if ( ! empty( $a['output'] ) ) {
			$path = (string) $a['output'];
			if ( \WPO\Storage\PathGuard::is_public( $path ) ) {
				\WP_CLI::warning( 'The output path is inside the public web root. Reports contain operational detail; move or delete the file after use.' );
			}
			if ( false === file_put_contents( $path, $out ) ) { // phpcs:ignore
				\WP_CLI::error( 'Could not write ' . $path );
			}
		} else {
			$path = $this->m->save_report( $out, $ext, 'export-' . gmdate( 'Ymd-His' ) );
			if ( null === $path ) {
				\WP_CLI::error( 'Could not save the export (log directory not writable).' );
			}
		}
		\WP_CLI::success( 'Exported ' . $path );
	}

	/**
	 * Snapshot save.
	 *
	 * @param array $args Args.
	 * @param array $a Assoc.
	 */
	public function snapshot_save( $args, $a ) {
		$name   = (string) $args[0];
		$o      = $this->report_opts( $a );
		$report = $this->m->report( $o + array( 'sections' => array( 'executive' ) ) );
		if ( ! Comparison::save( $this->m->storage(), $name, $report ) ) {
			\WP_CLI::error( 'Could not save the snapshot.' );
		}
		\WP_CLI::success( sprintf( 'Snapshot "%s" saved with %d metrics (%s to %s).', $name, count( $report['metrics'] ), $report['window']['from'], $report['window']['to'] ) );
	}

	/**
	 * Snapshot list.
	 *
	 * @param array $args Args.
	 * @param array $a Assoc.
	 */
	public function snapshot_list( $args, $a ) {
		$rows = array();
		foreach ( (array) glob( $this->m->storage()->dir() . '/reports/snapshot-*.json' ) as $f ) {
			$s = \WPO\Support\Json::decode( (string) file_get_contents( $f ) ); // phpcs:ignore
			if ( $s ) {
				$rows[] = array( 'name' => $s['name'] ?? '', 'saved' => $s['saved'] ?? '', 'from' => $s['window']['from'] ?? '', 'to' => $s['window']['to'] ?? '', 'metrics' => count( (array) ( $s['metrics'] ?? array() ) ) );
			}
		}
		$this->out( $rows, $a, array( 'name', 'saved', 'from', 'to', 'metrics' ) );
	}

	/**
	 * Resolve a snapshot name or a window "a..b" into metrics.
	 *
	 * @param string $spec Spec.
	 */
	private function metrics_for( string $spec ): array {
		if ( false !== strpos( $spec, '..' ) ) {
			list( $f, $t ) = explode( '..', $spec, 2 );
			$report        = $this->m->report( array( 'from' => (int) \WPO\Reporting\LogReader::parse_time( $f ), 'to' => (int) \WPO\Reporting\LogReader::parse_time( $t ), 'sections' => array( 'executive' ) ) );
			return (array) $report['metrics'];
		}
		$s = Comparison::load( $this->m->storage(), $spec );
		if ( null === $s ) {
			\WP_CLI::error( 'Snapshot not found: ' . $spec );
		}
		return (array) ( $s['metrics'] ?? array() );
	}

	/**
	 * Compare.
	 *
	 * @param array $args Args.
	 * @param array $a Assoc.
	 */
	public function compare( $args, $a ) {
		$min    = isset( $a['min-samples'] ) ? (int) $a['min-samples'] : (int) $this->plugin->config->get( 'reporting.min_samples', 30 );
		$metric = (string) ( $a['metric'] ?? '' );
		if ( ! empty( $a['device-tier'] ) || ! empty( $a['page'] ) ) {
			$kind   = ! empty( $a['device-tier'] ) ? 'tier' : 'page';
			$groups = array_map( 'trim', explode( ',', (string) ( $a['device-tier'] ?? $a['page'] ) ) );
			$report = $this->m->report( $this->report_opts( array( 'last' => $a['last'] ?? '' ) ) + array( 'sections' => array( 'executive' ) ) );
			$rows   = Comparison::side_by_side( (array) $report['metrics'], $kind, $groups, $min );
			if ( '' !== $metric ) {
				$rows = array_values( array_filter( $rows, static function ( $r ) use ( $metric ) { return false !== strpos( $r['metric'], $metric ); } ) );
			}
			$cols = array( 'metric' );
			foreach ( $groups as $g ) {
				$cols[] = $g;
				$cols[] = 'n_' . $g;
			}
			$cols[] = 'note';
			$this->emit_compare( $rows, $cols, $a );
			return;
		}
		if ( empty( $a['before'] ) || empty( $a['after'] ) ) {
			\WP_CLI::error( 'Give --before and --after (snapshot names or windows), or --device-tier / --page.' );
		}
		$rows = Comparison::diff( $this->metrics_for( (string) $a['before'] ), $this->metrics_for( (string) $a['after'] ), $min, $metric );
		$this->emit_compare( $rows, array( 'metric', 'before', 'after', 'delta', 'pct', 'n_before', 'n_after', 'note' ), $a );
		if ( in_array( $a['format'] ?? 'table', array( 'table', 'markdown' ), true ) ) {
			\WP_CLI::log( 'Deltas are differences of sampled estimates. Treat changes smaller than normal day-to-day variation, or with insufficient samples, as inconclusive.' );
		}
	}

	/**
	 * Output comparison rows.
	 *
	 * @param array $rows Rows.
	 * @param array $cols Columns.
	 * @param array $a Assoc.
	 */
	private function emit_compare( array $rows, array $cols, array $a ): void {
		if ( 'markdown' === ( $a['format'] ?? '' ) ) {
			\WP_CLI::line( Renderer::markdown( array( 'sections' => array( array( 'id' => 'compare', 'title' => 'Comparison', 'columns' => $cols, 'rows' => $rows, 'notes' => array() ) ) ) ) );
			return;
		}
		$this->out( $rows, $a, $cols );
	}

	/**
	 * Recommendations.
	 *
	 * @param array $args Args.
	 * @param array $a Assoc.
	 */
	public function recommendations( $args, $a ) {
		$o             = $this->report_opts( $a );
		$o['sections'] = array( 'findings', 'recommendations' );
		$report        = $this->m->report( $o );
		\WP_CLI::line( Renderer::render( $report, (string) ( $a['format'] ?? 'text' ) ) );
		\WP_CLI::log( 'These are analysis results only. No setting, plugin, hook or cache has been changed.' );
	}
}
