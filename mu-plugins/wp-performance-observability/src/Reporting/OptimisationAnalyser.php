<?php
/**
 * Optimisation opportunities — analysis only. Nothing is applied.
 *
 * @package WPO
 */

namespace WPO\Reporting;

/**
 * Produces recommendation rows from measured data.
 */
final class OptimisationAnalyser {

	/** @var Dataset */
	private $d;

	/** @var int */
	private $min;

	/**
	 * Constructor.
	 *
	 * @param Dataset $d Data.
	 * @param int     $min Min samples.
	 */
	public function __construct( Dataset $d, int $min ) {
		$this->d   = $d;
		$this->min = $min;
	}

	/**
	 * Row.
	 *
	 * @param array $a Fields.
	 */
	private static function row( array $a ): array {
		return $a + array( 'component' => '', 'impact' => '', 'routes' => '', 'hook_or_callback' => '', 'dependencies' => '', 'risks' => '', 'approach' => '', 'tests' => '', 'rollback' => '' );
	}

	/**
	 * Recommendations.
	 */
	public function recommendations(): array {
		$out = array();
		// 1. Request-specific plugin loading on slow endpoints.
		foreach ( $this->d->req as $key => $g ) {
			if ( 0 !== strpos( $key, 'group:endpoint:' ) || $g['n'] < $this->min ) {
				continue;
			}
			$route = substr( $key, strlen( 'group:endpoint:' ) );
			$p50   = isset( $g['m']['dur'] ) ? (float) $g['m']['dur']->percentile( 50 ) : 0;
			if ( $p50 < 300 ) {
				continue;
			}
			$plugins = array();
			foreach ( (array) ( $this->d->agg['plugin_group'][ 'endpoint:' . $route ] ?? array() ) as $slug => $dist ) {
				if ( false !== strpos( $slug, 'woocommerce' ) && 'plugin:woocommerce' === $slug ) {
					continue;
				}
				$plugins[ $slug ] = (float) $dist->percentile( 50 );
			}
			arsort( $plugins );
			$top = array_slice( $plugins, 0, 5, true );
			if ( ! $top ) {
				continue;
			}
			$list  = array();
			$total = 0;
			foreach ( $top as $s => $ms ) {
				$list[] = $s . ' ' . round( $ms, 1 ) . ' ms';
				$total += $ms;
			}
			$out[] = self::row(
				array(
					'component'        => implode( ', ', array_keys( $top ) ),
					'impact'           => sprintf( 'endpoint p50 %.0f ms (n=%d); these plugins\' loading intervals sum to ≈ %.0f ms at p50: %s', $p50, $g['n'], $total, implode( '; ', $list ) ),
					'routes'           => $route,
					'hook_or_callback' => 'plugin_loaded intervals',
					'dependencies'     => 'Check each plugin: does it add fragments, cart item data, prices, session data, shipping, emails or REST routes used by this endpoint? Composite Products / Product Bundles / wishlist / compare usually do.',
					'risks'            => 'High. Excluding a plugin a request needs breaks the cart, prices or emails silently. option_active_plugins runs before conditional tags work, so only URL-based checks are possible. Existing filters (skip-yaymail-frontend, wc-ajax-isolation-test, WCPO) already do this for YayMail — combine carefully.',
					'approach'         => 'Separate MU plugin with option_active_plugins filter matching only this wc-ajax / admin-ajax action, staging first, one plugin at a time, behind a constant.',
					'tests'            => 'Add/remove cart for simple, variable, composite and bundle products; fragment HTML identical before/after; mini-cart totals; coupons; shipping threshold bar; order emails; logged-in and guest.',
					'rollback'         => 'Delete the MU plugin file or set its constant to false.',
				)
			);
		}
		// 2. Cart fragments.
		$frag = null;
		foreach ( $this->d->req as $key => $g ) {
			if ( 0 === strpos( $key, 'route:' ) && false !== strpos( $key, 'get_refreshed_fragments' ) ) {
				$frag = $g;
				break;
			}
		}
		if ( $frag && $frag['n'] >= $this->min ) {
			$all = 0.0;
			foreach ( $this->d->req as $key => $g ) {
				if ( 0 === strpos( $key, 'class:' ) ) {
					$all += $g['w'];
				}
			}
			$out[] = self::row(
				array(
					'component'        => 'WooCommerce cart fragments (wc-cart-fragments, theme mini-cart)',
					'impact'           => sprintf( 'get_refreshed_fragments ≈ %d requests (%.1f%% of PHP requests), p50 %.0f ms, p95 %.0f ms', (int) round( $frag['w'] ), $all > 0 ? 100 * $frag['w'] / $all : 0, (float) $frag['m']['dur']->percentile( 50 ), (float) $frag['m']['dur']->percentile( 95 ) ),
					'routes'           => 'wc-ajax:get_refreshed_fragments',
					'hook_or_callback' => 'woocommerce_add_to_cart_fragments, woocommerce_before/after_mini_cart',
					'dependencies'     => 'Woostify mini cart, shipping threshold bar, wishlist/compare counters may rely on fragments.',
					'risks'            => 'Medium. Stale mini-cart if fragments stop refreshing after cart changes.',
					'approach'         => 'Load fragments only when the cart cookie exists (woocommerce_items_in_cart) or on cart interaction; check whether the theme enqueues wc-cart-fragments on every page.',
					'tests'            => 'Mini-cart after add/remove on cached pages, multiple tabs, logged-in vs guest, empty cart.',
					'rollback'         => 'Remove the dequeue/conditional code.',
				)
			);
		}
		// 3. Slow hooks.
		foreach ( (array) ( $this->d->agg['hook'] ?? array() ) as $hook => $m ) {
			$d = $m['ms'] ?? null;
			if ( ! $d || $d->n < $this->min || (float) $d->percentile( 75 ) < 100 || 'shutdown' === $hook ) {
				continue;
			}
			$owners = (array) ( $this->d->agg['inventory'][ $hook ] ?? array() );
			arsort( $owners );
			$cbs = array();
			foreach ( (array) ( $this->d->agg['cb'] ?? array() ) as $c ) {
				if ( $c['hook'] === $hook ) {
					$cbs[ $c['owner'] . ' ' . $c['label'] ] = (float) $c['ms']->percentile( 50 );
				}
			}
			arsort( $cbs );
			$out[] = self::row(
				array(
					'component'        => implode( ', ', array_slice( array_keys( $owners ), 0, 4 ) ),
					'impact'           => sprintf( '%s p75 %.0f ms per request (n=%d)', $hook, (float) $d->percentile( 75 ), $d->n ),
					'routes'           => 'all requests that run ' . $hook,
					'hook_or_callback' => $cbs ? implode( '; ', array_map( static function ( $k, $v ) { return $k . ' p50 ' . round( $v, 1 ) . ' ms'; }, array_keys( array_slice( $cbs, 0, 3, true ) ), array_slice( $cbs, 0, 3, true ) ) ) : 'run deep profiling to identify callbacks',
					'dependencies'     => 'Other callbacks and plugins that expect the work to have happened at this hook.',
					'risks'            => 'Medium–high: removing or deferring callbacks changes behaviour.',
					'approach'         => 'Conditional removal (remove_action on a later hook, guarded by request type) or deferral to a later/lazy hook, in a separate plugin.',
					'tests'            => 'Every feature of the owning plugin on the affected routes.',
					'rollback'         => 'Remove the conditional code.',
				)
			);
		}
		// 4. Product loop.
		foreach ( (array) ( $this->d->agg['page'] ?? array() ) as $pt => $m ) {
			$item = $m['item'] ?? null;
			if ( ! $item || $item->n < $this->min || (float) $item->percentile( 50 ) < 10 ) {
				continue;
			}
			$owners = array();
			foreach ( array( 'woocommerce_before_shop_loop_item', 'woocommerce_after_shop_loop_item' ) as $h ) {
				foreach ( (array) ( $this->d->agg['inventory'][ $h ] ?? array() ) as $o => $n ) {
					$owners[ $o ] = ( $owners[ $o ] ?? 0 ) + $n;
				}
			}
			arsort( $owners );
			$out[] = self::row(
				array(
					'component'        => implode( ', ', array_slice( array_keys( $owners ), 0, 5 ) ),
					'impact'           => sprintf( '%s: per-product p50 %.1f ms × products p50 %s', $pt, (float) $item->percentile( 50 ), isset( $m['products'] ) ? (string) round( (float) $m['products']->percentile( 50 ) ) : '?' ),
					'routes'           => 'page type ' . $pt,
					'hook_or_callback' => 'woocommerce_before_shop_loop_item … woocommerce_after_shop_loop_item',
					'dependencies'     => 'Wishlist / compare / quick-view buttons, swatches, badges, price HTML.',
					'risks'            => 'Medium: visual/functional changes on archives.',
					'approach'         => 'Render optional per-item buttons lazily (JS) or cache per-product fragments; reduce products per page.',
					'tests'            => 'Archive layout, buttons, filters, pagination, sorting, swatches, quick view.',
					'rollback'         => 'Revert template/hook changes.',
				)
			);
		}
		// 5/6. Action Scheduler and WP-Cron.
		foreach ( array( 'as_action' => 'Action Scheduler', 'cron_event' => 'WP-Cron' ) as $bucket => $label ) {
			foreach ( (array) ( $this->d->agg[ $bucket ] ?? array() ) as $hook => $a ) {
				$p95 = (float) $a['ms']->percentile( 95 );
				if ( $p95 < 2000 && 0 === $a['failed'] ) {
					continue;
				}
				$out[] = self::row(
					array(
						'component'        => $label,
						'impact'           => sprintf( '%s: %d runs, p95 %.0f ms, max %.0f ms, failed %d', $hook, $a['n'], $p95, (float) $a['ms']->max, $a['failed'] ),
						'routes'           => 'cron / queue runner',
						'hook_or_callback' => $hook,
						'dependencies'     => 'The plugin that schedules the hook.',
						'risks'            => 'Low–medium: delayed background work.',
						'approach'         => 'Smaller batches (action_scheduler_queue_runner_batch_size), lower concurrency, off-peak scheduling, fix failures.',
						'tests'            => 'Job completes; no backlog growth (wp action-scheduler list --status=pending).',
						'rollback'         => 'Remove filters.',
					)
				);
			}
		}
		// 7. Full-page cache.
		$c = (array) ( $this->d->count['cache'] ?? array() );
		if ( (float) ( $c['no_bypass_indicator'] ?? 0 ) >= 50 ) {
			$out[] = self::row(
				array(
					'component'        => 'Page cache (WP Rocket / Varnish / Cloudflare)',
					'impact'           => sprintf( '≈ %d guest GET page views executed PHP without any bypass cookie', (int) round( (float) $c['no_bypass_indicator'] ) ),
					'routes'           => 'frontend',
					'hook_or_callback' => '',
					'dependencies'     => 'Cache lifespan, purge rules (product updates from Odoo can purge often), preload, query-string handling.',
					'risks'            => 'Low (configuration change, outside this plugin).',
					'approach'         => 'Check purge frequency vs Odoo product updates, cache lifespan, ignored query parameters, preload coverage.',
					'tests'            => 'Cache headers on repeat requests; cart/checkout/account never cached.',
					'rollback'         => 'Restore cache settings export.',
				)
			);
		}
		// 8. Integration scheduling.
		foreach ( (array) ( $this->d->agg['int'] ?? array() ) as $name => $a ) {
			$vals = array_values( $a['minute'] );
			if ( ! $vals ) {
				continue;
			}
			$max  = max( $vals );
			$mean = array_sum( $vals ) / count( $vals );
			if ( $max >= max( 20, 3 * $mean ) ) {
				$out[] = self::row(
					array(
						'component'        => $name . ' integration',
						'impact'           => sprintf( 'peak %d requests/min vs mean %.1f; p95 %.0f ms', (int) $max, $mean, (float) $a['ms']->percentile( 95 ) ),
						'routes'           => implode( ', ', array_slice( array_keys( $a['routes'] ), 0, 5 ) ),
						'hook_or_callback' => '',
						'dependencies'     => 'External system schedule (not changed by this plugin).',
						'risks'            => 'Low on the WordPress side; sync latency on the Odoo side.',
						'approach'         => 'Spread batches, batch endpoints (/batch), off-peak schedules, rate limit per API user.',
						'tests'            => 'Stock/price/order sync completeness after rescheduling.',
						'rollback'         => 'Restore the previous schedule.',
					)
				);
			}
		}
		// 9. Conditional assets.
		foreach ( (array) ( $this->d->agg['rum'] ?? array() ) as $g => $m ) {
			if ( 0 !== strpos( $g, 'pt:' ) || ! isset( $m['js_n'] ) || $m['js_n']->n < $this->min ) {
				continue;
			}
			$n  = (float) $m['js_n']->percentile( 50 );
			$kb = isset( $m['js_kb'] ) ? (float) $m['js_kb']->percentile( 50 ) : 0;
			if ( $n >= 30 || $kb >= 400 ) {
				$out[] = self::row(
					array(
						'component'        => 'Frontend assets',
						'impact'           => sprintf( '%s: %d scripts / %.0f KB JS at p50', substr( $g, 3 ), (int) $n, $kb ),
						'routes'           => 'page type ' . substr( $g, 3 ),
						'hook_or_callback' => 'wp_enqueue_scripts',
						'dependencies'     => 'Scripts needed by visible features on that page type.',
						'risks'            => 'Medium: broken widgets if a needed script is removed.',
						'approach'         => 'Page Asset Manager rules per page type; delay non-critical third-party scripts.',
						'tests'            => 'All interactive features of the page type on a low-end device.',
						'rollback'         => 'Disable the rule.',
					)
				);
			}
		}
		return $out;
	}
}
