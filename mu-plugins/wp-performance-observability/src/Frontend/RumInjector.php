<?php
/**
 * Enqueues the RUM script on frontend HTML pages while monitoring is active.
 *
 * Sampling and expiry are enforced in the browser (cached HTML keeps working)
 * and again by the collection endpoint.
 *
 * @package WPO
 */

namespace WPO\Frontend;

use WPO\Core\Plugin;
use WPO\Support\PageType;

/**
 * RUM injector.
 */
final class RumInjector {

	public const HANDLE = 'wpo-rum';

	/**
	 * Register hooks.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public static function register( Plugin $plugin ): void {
		$c = $plugin->config;
		if ( ! $c->get( 'rum.enabled', true ) || ( $c->rate( 'sampling.rum' ) <= 0 && ! $c->get( 'rum.segment_rates' ) ) ) {
			return;
		}
		if ( null === $plugin->ctx || 'GET' !== $plugin->ctx->method ) {
			return;
		}
		add_action(
			'wp_enqueue_scripts',
			static function () use ( $plugin ) {
				self::enqueue( $plugin );
			},
			PHP_INT_MAX - 10,
			0
		);
		if ( $c->get( 'rum.wp_rocket_exclusions', false ) ) {
			$add = static function ( $list ) {
				$list   = is_array( $list ) ? $list : array();
				$list[] = 'wpo-rum';
				$list[] = 'wpoRumConfig';
				return $list;
			};
			add_filter( 'rocket_delay_js_exclusions', $add );
			add_filter( 'rocket_exclude_defer_js', $add );
			add_filter( 'rocket_exclude_js', $add );
		}
	}

	/**
	 * Enqueue script + inline configuration.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public static function enqueue( Plugin $plugin ): void {
		if ( is_admin() || is_feed() || is_robots() || is_trackback() || ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) || wp_doing_ajax() ) {
			return;
		}
		$c   = $plugin->config;
		$pt  = '' !== $plugin->ctx->page_type ? $plugin->ctx->page_type : PageType::detect();
		$cfg = array(
			'v'        => 1,
			'endpoint' => esc_url_raw( rest_url( trim( (string) $c->get( 'rum.endpoint_namespace', 'wpo/v1' ), '/' ) . '/collect' ) ),
			'sample'   => $c->rate( 'sampling.rum' ),
			'expires'  => (int) $plugin->expires_at,
			'pt'       => $pt,
			'consent'  => (string) $c->get( 'rum.consent', 'none' ),
			'res'      => (bool) $c->get( 'rum.collect_resources', true ),
			'maxRes'   => (int) $c->get( 'rum.max_resources', 400 ),
		);
		if ( $c->get( 'rum.segment_rates' ) ) {
			$cfg['seg']       = (array) $c->get( 'rum.segment_rates' );
			$cfg['cachedAge'] = (int) $c->get( 'rum.cached_age_seconds', 30 );
		}
		$url = plugins_url( 'assets/js/wpo-rum.js', WPO_DIR . '/bootstrap.php' );
		$args = version_compare( (string) get_bloginfo( 'version' ), '6.3', '>=' ) ? array( 'in_footer' => true, 'strategy' => 'defer' ) : true;
		wp_register_script( self::HANDLE, $url, array(), WPO_VERSION, $args );
		wp_add_inline_script( self::HANDLE, 'window.wpoRumConfig=' . wp_json_encode( $cfg ) . ';', 'before' );
		wp_enqueue_script( self::HANDLE );
	}
}
