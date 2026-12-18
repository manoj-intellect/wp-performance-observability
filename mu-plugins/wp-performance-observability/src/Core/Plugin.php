<?php
/**
 * Plugin orchestrator.
 *
 * Disabled path (default): load config, one autoloaded option read, one stat
 * for the emergency flag, register management surfaces (CLI, admin menu,
 * REST route). Nothing else runs.
 *
 * Active path: classify, sample, start collectors for sampled requests, and
 * finalise at the end of `shutdown` (or from the fatal error handler).
 *
 * @package WPO
 */

namespace WPO\Core;

use WPO\Collectors\CacheCollector;
use WPO\Collectors\DatabaseCollector;
use WPO\Collectors\ErrorCollector;
use WPO\Collectors\HttpCollector;
use WPO\Collectors\RequestCollector;
use WPO\Frontend\RumInjector;
use WPO\Integrations\CronCollector;
use WPO\Integrations\IntegrationRegistry;
use WPO\Integrations\WooCommerceCollector;
use WPO\Logging\Logger;
use WPO\Profilers\BoundaryTracker;
use WPO\Profilers\HookProfiler;
use WPO\Profilers\LifecycleProfiler;
use WPO\Profilers\PluginLoadProfiler;
use WPO\Rest\CollectEndpoint;
use WPO\Sampling\RequestClassifier;
use WPO\Sampling\Sampler;
use WPO\Security\Redactor;
use WPO\Storage\StorageManager;
use WPO\Support\Device;
use WPO\Support\Ownership;
use WPO\Support\PageType;

/**
 * Main plugin.
 */
final class Plugin {

	/** @var Plugin|null */
	private static $instance = null;

	/** @var bool */
	private static $failed_logged = false;

	/** @var Config */
	public $config;

	/** @var StorageManager */
	public $storage;

	/** @var State */
	public $state;

	/** @var RequestContext|null */
	public $ctx = null;

	/** @var CollectorRegistry|null */
	public $registry = null;

	/** @var Logger|null */
	public $logger = null;

	/** @var Services|null */
	public $services = null;

	/** @var IntegrationRegistry|null */
	public $integrations = null;

	/** @var bool */
	public $active = false;

	/** @var string */
	public $reason = '';

	/** @var int */
	public $expires_at = 0;

	/** @var bool */
	private $finalized = false;

	/** @var array */
	public $last_result = array();

	/**
	 * Boot (idempotent).
	 *
	 * @param array $loader Loader timing references.
	 */
	public static function boot( array $loader ): void {
		if ( null !== self::$instance ) {
			return;
		}
		self::$instance = new self();
		self::$instance->init( $loader );
	}

	/**
	 * Instance.
	 */
	public static function instance(): ?self {
		return self::$instance;
	}

	/**
	 * Reset (tests only).
	 */
	public static function reset(): void {
		self::$instance = null;
	}

	/**
	 * Log a monitoring failure once per request. Never rethrows.
	 *
	 * @param \Throwable $e Error.
	 * @param string     $where Where.
	 */
	public static function fail( \Throwable $e, string $where ): void {
		if ( self::$failed_logged ) {
			return;
		}
		self::$failed_logged = true;
		error_log( '[wp-performance-observability] ' . $where . ' failed: ' . get_class( $e ) . ': ' . substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}

	/**
	 * Initialise.
	 *
	 * @param array $loader Loader references.
	 */
	private function init( array $loader ): void {
		$this->config  = Config::load();
		$this->storage = new StorageManager( $this->config );
		$this->state   = State::load();

		$now = time();
		if ( $this->storage->is_emergency() ) {
			list( $this->active, $this->reason, $this->expires_at ) = array( false, 'emergency', 0 );
		} else {
			list( $this->active, $this->reason, $this->expires_at ) = $this->state->evaluate( $this->config, $now );
		}
		if ( $this->active ) {
			$this->config  = $this->config->with( $this->state->overrides(), 'state' );
			$this->storage = new StorageManager( $this->config );
		}

		// Management surfaces work whether or not monitoring is active.
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WPO\CLI\Commands::register( $this );
		}
		if ( $this->config->get( 'admin.enabled', true ) && is_admin() && ! wp_doing_ajax() ) {
			\WPO\Admin\Dashboard::register( $this );
		}
		CollectEndpoint::register( $this );

		if ( ! $this->active ) {
			return;
		}
		$this->start_request( $loader );
	}

	/**
	 * Begin monitoring this request.
	 *
	 * @param array $loader Loader references.
	 */
	private function start_request( array $loader ): void {
		$redactor   = new Redactor( (array) $this->config->get( 'privacy.sensitive_fields', array() ) );
		$classifier = new RequestClassifier( $this->config );
		$env        = array(
			'cli'         => defined( 'WP_CLI' ) && WP_CLI,
			'cron'        => function_exists( 'wp_doing_cron' ) && wp_doing_cron(),
			'ajax'        => function_exists( 'wp_doing_ajax' ) && wp_doing_ajax(),
			'admin'       => is_admin(),
			'rest_prefix' => function_exists( 'rest_get_url_prefix' ) ? rest_get_url_prefix() : 'wp-json',
		);
		$c          = $classifier->classify( $_SERVER, $_GET, $_POST, $env ); // phpcs:ignore WordPress.Security.NonceVerification

		if ( 'rum_collect' === $c['class'] ) {
			return; // Never profile telemetry ingestion (recursion, misleading data).
		}
		if ( 'cli' === $c['class'] && ! $this->config->get( 'monitoring.monitor_cli', false ) ) {
			return;
		}

		$ctx                      = new RequestContext();
		$ctx->id                  = bin2hex( random_bytes( 8 ) );
		$ctx->loader_ns           = (int) ( $loader['hr'] ?? Clock::ns() );
		$ctx->loader_wall         = (float) ( $loader['wall'] ?? microtime( true ) );
		$ctx->loader_mem          = (int) ( $loader['mem'] ?? memory_get_usage() );
		$ctx->loader_queries      = isset( $loader['queries'] ) ? (int) $loader['queries'] : null;
		$ctx->loader_cpu_us       = isset( $loader['ru'] ) && is_array( $loader['ru'] ) ? Clock::cpu_us( $loader['ru'] ) : null;
		$ctx->loader_files        = (int) ( $loader['files'] ?? 0 );
		$ctx->request_start_known = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) && is_numeric( $_SERVER['REQUEST_TIME_FLOAT'] );
		$ctx->request_start       = $ctx->request_start_known ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : $ctx->loader_wall;
		$ctx->class               = $c['class'];
		$ctx->method              = $c['method'];
		$ctx->path                = $c['path'];
		$ctx->route               = $c['route'];
		$ctx->action              = $c['action'];
		$ctx->rest_route          = $c['rest_route'];
		$ctx->family              = $c['family'];
		$ctx->blog_id             = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
		$ua                       = isset( $_SERVER['HTTP_USER_AGENT'] ) && is_string( $_SERVER['HTTP_USER_AGENT'] ) ? $_SERVER['HTTP_USER_AGENT'] : ''; // phpcs:ignore
		$ctx->device              = in_array( $ctx->class, array( 'cli', 'cron' ), true ) ? 'server' : Device::category( $ua );

		$this->integrations = IntegrationRegistry::from_config( $this->config );
		if ( $this->config->collector_enabled( 'integrations' ) ) {
			$ctx->integration = $this->integrations->match( $_SERVER, $c );
		}

		$sampler          = new Sampler( $this->config );
		$rate             = $sampler->rate( '' !== $ctx->integration ? 'integration' : $ctx->class );
		$forced           = Sampler::forced( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification
		$full             = $forced || $sampler->hit( $rate );
		/**
		 * Filters whether this request gets a full profile. Runs at MU-plugin time:
		 * register it from an MU plugin that loads before this one.
		 *
		 * @param bool           $full Sampled.
		 * @param RequestContext $ctx Context.
		 */
		$full             = (bool) apply_filters( 'wpo_should_sample_request', $full, $ctx );
		$ctx->mode        = $forced ? 'forced' : ( $full ? 'full' : 'summary' );
		$ctx->sample_rate = $forced ? 1.0 : $rate;
		if ( $full ) {
			$ctx->deep        = HookProfiler::deep_allowed( $this->config ) && ( $forced && isset( $_GET['wpo_deep'] ) || self::deep_targeted( $this->config, $ctx ) && $sampler->hit( $this->config->rate( 'sampling.deep' ) ) ); // phpcs:ignore
			$ctx->db_detailed = 'detailed' === $this->config->get( 'database.mode' ) && ( $forced || $sampler->hit( $this->config->rate( 'sampling.database_detailed' ) ) );
		}
		/**
		 * Filters the request context before collection starts.
		 *
		 * @param RequestContext $ctx
		 */
		$filtered = apply_filters( 'wpo_request_context', $ctx );
		if ( $filtered instanceof RequestContext ) {
			$ctx = $filtered;
		}
		$this->ctx = $ctx;

		$ownership      = new Ownership( $redactor );
		$tracker        = $full ? new BoundaryTracker( $ctx, $ownership ) : null;
		$this->services = new Services( $this->config, $this->storage, $redactor, $ownership, $classifier, $tracker );
		$this->logger   = new Logger( $this->storage, $redactor );

		if ( $full ) {
			/**
			 * Fires before collectors start on a fully sampled request.
			 *
			 * @param RequestContext $ctx
			 */
			do_action( 'wpo_before_request_collection', $ctx );
			$this->registry = self::build_registry( $this->services, $this->config, $this->storage, false );
			$this->registry->start( $ctx );
			// Extensions register at the start of plugins_loaded, so any MU or regular
			// plugin can add collectors; only the new ones are started then.
			$registry = $this->registry;
			$services = $this->services;
			add_action(
				'plugins_loaded',
				static function () use ( $registry, $services, $ctx ) {
					try {
						do_action( 'wpo_register_collectors', $registry, $services );
						$registry->start( $ctx );
					} catch ( \Throwable $e ) {
						self::fail( $e, 'register_collectors' );
					}
				},
				PHP_INT_MIN,
				0
			);
		}

		// Page type for frontend requests (all modes; needed by RUM and summaries).
		if ( 'frontend' === $ctx->class ) {
			add_action(
				'wp',
				static function () use ( $ctx ) {
					$ctx->page_type = PageType::detect();
				},
				PHP_INT_MAX,
				0
			);
			if ( $this->config->get( 'correlation.server_timing', true ) ) {
				add_action( 'send_headers', array( $this, 'send_correlation_header' ), PHP_INT_MAX, 0 );
			}
			RumInjector::register( $this );
		}

		add_action( 'shutdown', array( $this, 'on_shutdown' ), PHP_INT_MAX, 0 );
		// The fatal error handler runs before the shutdown action and exits in wp_die(),
		// so finalise from inside it.
		add_filter( 'wp_php_error_message', array( $this, 'on_fatal' ), PHP_INT_MAX, 2 );

		$ctx->boot_end_ns = Clock::ns();
	}

	/**
	 * Does the request match the deep profiling targets? Empty targets match all.
	 *
	 * @param Config         $config Config.
	 * @param RequestContext $ctx Context.
	 */
	public static function deep_targeted( Config $config, RequestContext $ctx ): bool {
		$classes = (array) $config->get( 'hooks.deep.targets.classes', array() );
		if ( $classes && ! in_array( $ctx->class, $classes, true ) ) {
			return false;
		}
		$routes = (array) $config->get( 'hooks.deep.targets.routes', array() );
		foreach ( $routes as $needle ) {
			if ( '' !== (string) $needle && false !== strpos( $ctx->route, (string) $needle ) ) {
				return true;
			}
		}
		return ! $routes;
	}

	/**
	 * Build the registry with built-in collectors plus extensions.
	 *
	 * @param Services       $s Services.
	 * @param Config         $config Config.
	 * @param StorageManager $storage Storage.
	 */
	public static function build_registry( Services $s, Config $config, StorageManager $storage, bool $extensions = true ): CollectorRegistry {
		$r = new CollectorRegistry( $config, $storage );
		$r->add( new RequestCollector( $s ) );
		$r->add( new PluginLoadProfiler( $s ) );
		$r->add( new LifecycleProfiler( $s ) );
		$r->add( new HookProfiler( $s ) );
		$r->add( new DatabaseCollector( $s ) );
		$r->add( new HttpCollector( $s ) );
		$r->add( new CacheCollector( $s ) );
		$r->add( new ErrorCollector( $s ) );
		$r->add( new WooCommerceCollector( $s ) );
		$r->add( new CronCollector( $s ) );
		if ( $extensions && function_exists( 'do_action' ) ) {
			/**
			 * Register custom collectors (implement WPO\Contracts\CollectorInterface).
			 * Enable each with collectors.<id>.enabled = true in WPO_CONFIG.
			 *
			 * @param CollectorRegistry $r
			 * @param Services          $s
			 */
			do_action( 'wpo_register_collectors', $r, $s );
		}
		return $r;
	}

	/**
	 * Server-Timing correlation header (HTML responses only, when headers are still open).
	 */
	public function send_correlation_header(): void {
		if ( null === $this->ctx || headers_sent() ) {
			return;
		}
		header( sprintf( 'Server-Timing: wpo-rid;desc="%s", wpo-ts;desc="%d", wpo-m;desc="%s"', $this->ctx->id, time(), $this->ctx->mode ), false );
	}

	/**
	 * Shutdown handler.
	 */
	public function on_shutdown(): void {
		$this->finalize( 'shutdown' );
	}

	/**
	 * Fatal error handler hook.
	 *
	 * @param mixed $message Message.
	 * @param mixed $error Error.
	 * @return mixed
	 */
	public function on_fatal( $message, $error = null ) {
		$this->finalize( 'fatal_handler' );
		return $message;
	}

	/**
	 * Finalise: collect, build records, write. Never throws.
	 *
	 * @param string $trigger Trigger.
	 */
	public function finalize( string $trigger ): void {
		if ( $this->finalized || null === $this->ctx ) {
			return;
		}
		$this->finalized = true;
		try {
			$this->do_finalize( $trigger );
		} catch ( \Throwable $e ) {
			self::fail( $e, 'finalize' );
		}
	}

	/**
	 * Lightweight record for a request matched to an integration (incoming direction).
	 * Metrics a collector did not measure are null, never zero.
	 *
	 * @param array $base Base record.
	 * @param int   $status Status.
	 * @param float $ms Duration.
	 * @param array $summary Collector summaries (full profiles only).
	 */
	private function log_integration( array $base, int $status, float $ms, array $summary ): void {
		$ctx = $this->ctx;
		if ( '' === $ctx->integration || ! ( new Sampler( $this->config ) )->hit( $this->config->rate( 'sampling.integration_tracking' ) ) ) {
			return;
		}
		$detail = $this->integrations ? $this->integrations->detail( $ctx->integration ) : array( 'signals' => array(), 'confidence' => 'unrated' );
		$this->logger->add(
			'integrations',
			array(
				'ts'           => $base['ts'],
				'integration'  => $ctx->integration,
				'direction'    => 'incoming',
				'confidence'   => $detail['confidence'],
				'signals'      => $detail['signals'],
				'method'       => $ctx->method,
				'status'       => $status,
				'ms'           => $ms,
				'mem_peak'     => memory_get_peak_usage(),
				'queries'      => BoundaryTracker::queries(),
				'db_ms'        => $summary['database']['time_ms'] ?? null,
				'http_n'       => $summary['http']['count'] ?? null,
				'http_ms'      => $summary['http']['ms'] ?? null,
				'as_scheduled' => isset( $summary['cron'] ) ? $summary['cron']['as_scheduled'] : null,
				'category'     => self::operation_category( $ctx->route . ' ' . $ctx->action ),
				'tracking_sr'  => $this->config->rate( 'sampling.integration_tracking' ),
			)
		);
	}

	/**
	 * Operation category from the route or action name only (never from the body).
	 *
	 * @param string $route Route.
	 */
	public static function operation_category( string $route ): string {
		foreach ( array( 'stock' => 'stock|inventory', 'order' => 'order|refund', 'customer' => 'customer', 'product' => 'product|categor|attribute|variation' ) as $category => $re ) {
			if ( preg_match( '#(' . $re . ')#i', $route ) ) {
				return $category;
			}
		}
		return 'unknown';
	}

	/**
	 * Finalisation body.
	 *
	 * @param string $trigger Trigger.
	 */
	private function do_finalize( string $trigger ): void {
		$ctx    = $this->ctx;
		$t0     = Clock::ns();
		$err    = ErrorCollector::describe( $this->services->redactor, $this->services->ownership, error_get_last() );
		$status = (int) http_response_code();
		if ( null !== $err && $status < 500 && 'fatal_handler' === $trigger ) {
			$status = 500;
		}
		if ( 0 === $status && 'cli' !== $ctx->class ) {
			$status = 200;
		}
		$php_total = round( ( microtime( true ) - $ctx->request_start ) * 1000, 3 );
		$observed  = $ctx->elapsed_ms();
		$timing    = array(
			'php_total_ms'      => $php_total,
			'pre_bootstrap_ms'  => round( max( 0, ( $ctx->loader_wall - $ctx->request_start ) * 1000 ), 3 ),
			'observed_ms'       => $observed,
			'bootstrap_ms'      => $ctx->boot_end_ns ? Clock::ms( $ctx->boot_end_ns - $ctx->loader_ns ) : null,
			'start_source'      => $ctx->request_start_known ? 'REQUEST_TIME_FLOAT' : 'loader',
			'monotonic'         => Clock::monotonic(),
		);

		// Late integration match by user (e.g. REST API user used by Odoo).
		if ( '' === $ctx->integration && $this->integrations && function_exists( 'get_current_user_id' ) ) {
			$late = $this->integrations->match_user( (int) get_current_user_id() );
			if ( '' !== $late ) {
				$ctx->integration               = $late;
				$ctx->flags['late_integration'] = true;
			}
		}

		$this->logger->set_header( $ctx->header() );
		$base = array(
			'ts'     => Clock::iso( $ctx->request_start ),
			'kind'   => $ctx->mode,
			'method' => $ctx->method,
			'path'   => $ctx->path,
			'status' => $status,
			'end'    => $trigger,
		);
		foreach ( array( 'action', 'family', 'rest_route' ) as $k ) {
			if ( '' !== $ctx->$k ) {
				$base[ $k ] = $ctx->$k;
			}
		}
		if ( ! empty( $ctx->flags['reclassified_from'] ) ) {
			$base['reclassified_from'] = $ctx->flags['reclassified_from'];
		}

		$slow_ms = (float) $this->config->get( 'thresholds.slow_request_ms', 1500 );
		$slow    = $php_total >= $slow_ms;
		$failed  = $status >= 500 || null !== $err;

		if ( 'summary' === $ctx->mode ) {
			$heavy = memory_get_peak_usage() >= (int) $this->config->get( 'thresholds.high_memory_mb', 200 ) * 1048576;
			$write = ( $slow && $this->config->get( 'sampling.slow_summary', true ) ) || ( $failed && $this->config->get( 'sampling.error_summary', true ) ) || ( $heavy && $this->config->get( 'sampling.memory_summary', true ) );
			if ( $write ) {
				$rec = $base + array(
					'timing'  => $timing,
					'mem_peak' => memory_get_peak_usage(),
					'queries' => BoundaryTracker::queries(),
					'auth'    => RequestCollector::auth(),
					'slow'    => $slow,
					'note'    => 'summary only: not sampled; excluded from population statistics',
				);
				if ( $heavy ) {
					$rec['high_memory'] = true;
				}
				if ( $err ) {
					$rec['error'] = array( 'component' => $err['component'], 'type' => $err['type'] );
				}
				$this->logger->add( 'requests', $rec );
				if ( $err ) {
					$this->logger->add( 'errors', $err + array( 'ts' => $base['ts'] ) );
				}
			}
			$this->log_integration( $base, $status, $php_total, array() );
			$this->last_result = $this->logger->flush();
			return;
		}

		// Full profile.
		if ( $this->services->tracker ) {
			// Frames still open here did not reach their end marker (exit/wp_die inside
			// the hook, e.g. wc-ajax handlers on template_redirect): closed as incomplete.
			$this->services->tracker->close_all( 'shutdown' === $trigger );
		}
		$col                = $this->registry ? $this->registry->collect( $ctx ) : array( 'summary' => array(), 'records' => array(), 'status' => array(), 'collect_ms' => 0 );
		$summary            = $col['summary'];
		$lc                 = $summary['lifecycle'] ?? array();
		$timing['lifecycle_measured_ms'] = $lc['measured_ms'] ?? null;
		$timing['unattributed_ms']       = $lc['unattributed_ms'] ?? null;
		$markers            = $this->services->tracker ? $this->services->tracker->overhead() : array( 'markers_ns' => 0, 'marker_calls' => 0 );
		$finalize_ms        = Clock::ms( Clock::ns() - $t0 );
		$overhead           = array(
			'bootstrap_ms'  => $timing['bootstrap_ms'],
			'markers_ms'    => Clock::ms( $markers['markers_ns'] ),
			'marker_calls'  => $markers['marker_calls'],
			// Hook dispatch cost of marker callbacks is not measurable from inside; estimated at 0.3 µs each.
			'dispatch_est_ms' => round( $markers['marker_calls'] * 0.0003, 3 ),
			'collect_ms'    => $col['collect_ms'],
			'finalize_ms'   => $finalize_ms,
		);
		$overhead['total_ms'] = round( (float) $overhead['bootstrap_ms'] + $overhead['markers_ms'] + $overhead['dispatch_est_ms'] + $finalize_ms, 3 );
		$overhead['share']    = $observed > 0 ? round( $overhead['total_ms'] / $observed, 4 ) : null;
		$budget               = (float) $this->config->get( 'limits.request_budget_ms', 75 );
		$deep_ms = (float) ( $summary['hooks']['deep_overhead_ms'] ?? 0 );
		if ( $deep_ms > 0 ) {
			$overhead['deep_ms']  = $deep_ms;
			$overhead['total_ms'] = round( $overhead['total_ms'] + $deep_ms, 3 );
			$overhead['share']    = $observed > 0 ? round( $overhead['total_ms'] / $observed, 4 ) : null;
		}
		// A deep request is expected to cost more; it has its own budget.
		if ( $ctx->deep ) {
			$budget += (float) $this->config->get( 'hooks.deep.max_overhead_ms', 50 );
		}
		if ( $overhead['total_ms'] > $budget ) {
			$overhead['over_budget'] = true;
			// Suspend only what drove the cost: deep profiling on deep requests, else hook markers.
			if ( $overhead['markers_ms'] + $deep_ms > $budget / 2 ) {
				$this->storage->suspend( $ctx->deep ? 'hooks_deep' : 'hooks', sprintf( 'marker overhead %.1f ms over request budget %.1f ms', $overhead['markers_ms'] + $deep_ms, $budget ) );
			}
		}

		$states = array();
		foreach ( $col['status'] as $id => $st ) {
			$states[ $id ] = $st['state'] ?? 'unknown';
		}
		$record = $base + array(
			'slow'      => $slow,
			'timing'    => $timing,
			'deep'      => $ctx->deep,
			'db_detailed' => $ctx->db_detailed,
		) + $summary + array(
			'overhead'   => $overhead,
			'collectors' => $states,
		);
		if ( isset( $record['request'] ) ) {
			// Flatten the request collector for convenience.
			$record = array_merge( $record, $record['request'] );
			unset( $record['request'] );
		}
		if ( $err ) {
			$record['error'] = array( 'component' => $err['component'], 'type' => $err['type'] );
		}
		$this->logger->add( 'requests', $record );
		$this->log_integration( $base, $status, $php_total, $summary );
		foreach ( $col['records'] as $stream => $list ) {
			foreach ( $list as $rec ) {
				$this->logger->add( $stream, $rec + array( 'ts' => $base['ts'] ) );
			}
		}
		/**
		 * Fires after a full profile was assembled, before it is written.
		 *
		 * @param RequestContext $ctx
		 * @param array          $record The request record.
		 */
		do_action( 'wpo_after_request_collection', $ctx, $record );
		$this->last_result = $this->logger->flush();
		$this->storage->maybe_maintain();
	}
}
