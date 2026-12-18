<?php
/**
 * Request-level metrics: status, CPU, memory, auth state, REST pattern, environment.
 *
 * @package WPO
 */

namespace WPO\Collectors;

use WPO\Core\Clock;
use WPO\Core\RequestContext;
use WPO\Support\RouteNormaliser;

/**
 * Request collector.
 */
final class RequestCollector extends AbstractCollector {

	/** Known instrumentation that distorts timings when active at the same time. */
	private const OTHER_MONITORS = array(
		'st-timing.php'               => 'st-timing',
		'wc-cart-profiler.php'        => 'wc-cart-profiler',
		'wc-hook-profiler.php'        => 'wc-hook-profiler',
		'wc-performance-optimizer'    => 'wc-performance-optimizer',
		'wc-ajax-isolation-test.php'  => 'wc-ajax-isolation-test',
		'deep-monitor/'               => 'deep-monitor',
		'request-flight-recorder/'    => 'request-flight-recorder',
		'query-monitor/'              => 'query-monitor',
		'pdp-hook-monitor.php'        => 'pdp-hook-monitor',
		'debug-bar/'                  => 'debug-bar',
		'xhprof'                      => 'xhprof',
		'tideways'                    => 'tideways',
	);

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'request';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return 'Request metrics';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function start( RequestContext $ctx ): void {
		if ( in_array( $ctx->class, array( 'rest', 'wc_rest', 'wc_store_api', 'integration' ), true ) || '' !== $ctx->rest_route ) {
			add_filter(
				'rest_dispatch_request',
				static function ( $result, $request = null, $route = '' ) use ( $ctx ) {
					if ( is_string( $route ) && '' !== $route && '' === ( $ctx->flags['rest_pattern'] ?? '' ) ) {
						$pattern                   = RouteNormaliser::rest_pattern( $route );
						$ctx->flags['rest_pattern'] = $pattern;
						$ctx->rest_route           = $pattern;
						$ctx->route                = 'rest:' . $pattern;
					}
					return $result;
				},
				PHP_INT_MAX,
				3
			);
		}
	}

	/**
	 * Current auth state, coarse.
	 */
	public static function auth(): string {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'cli';
		}
		if ( ! function_exists( 'is_user_logged_in' ) || ! function_exists( 'wp_get_current_user' ) ) {
			return 'unknown';
		}
		if ( ! is_user_logged_in() ) {
			return 'guest';
		}
		return current_user_can( 'edit_posts' ) ? 'staff' : 'user';
	}

	/**
	 * Detect other instrumentation loaded in this request.
	 */
	public static function other_monitors(): array {
		$found = array();
		foreach ( get_included_files() as $f ) {
			foreach ( self::OTHER_MONITORS as $needle => $name ) {
				if ( false !== strpos( $f, $needle ) ) {
					$found[ $name ] = true;
				}
			}
		}
		if ( extension_loaded( 'xdebug' ) && false !== strpos( (string) ini_get( 'xdebug.mode' ), 'profile' ) ) {
			$found['xdebug-profiler'] = true;
		}
		return array_keys( $found );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function collect( RequestContext $ctx ): array {
		$cpu_now = function_exists( 'getrusage' ) ? Clock::cpu_us( @getrusage() ) : null; // phpcs:ignore
		$cpu     = ( null !== $cpu_now && null !== $ctx->loader_cpu_us ) ? round( ( $cpu_now - $ctx->loader_cpu_us ) / 1000, 3 ) : null;
		$plugins = function_exists( 'wp_get_active_and_valid_plugins' ) && did_action( 'plugins_loaded' ) ? count( (array) get_option( 'active_plugins', array() ) ) : null;
		$out     = array(
			'auth'            => self::auth(),
			'cpu_ms'          => $cpu,
			'mem_peak'        => memory_get_peak_usage(),
			'mem_peak_real'   => memory_get_peak_usage( true ),
			'mem_end'         => memory_get_usage(),
			'mem_at_loader'   => $ctx->loader_mem,
			'files_included'  => count( get_included_files() ),
			'files_before'    => $ctx->loader_files,
			'active_plugins'  => $plugins,
			'php'             => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
		);
		if ( isset( $GLOBALS['wp_version'] ) ) {
			$out['wp'] = (string) $GLOBALS['wp_version'];
		}
		$monitors = self::other_monitors();
		if ( defined( 'SAVEQUERIES' ) && SAVEQUERIES && empty( $ctx->flags['savequeries_by_wpo'] ) ) {
			$monitors[] = 'SAVEQUERIES(global)';
		}
		if ( $monitors ) {
			$out['other_monitors'] = $monitors;
		}
		return array( 'summary' => $out );
	}
}
