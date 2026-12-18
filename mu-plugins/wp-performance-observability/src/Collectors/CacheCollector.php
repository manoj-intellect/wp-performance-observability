<?php
/**
 * Cache observability (indicators only; never flushes or configures caches).
 *
 * A PHP-observed request was not served by a full-page cache. Whether it was a
 * miss, a bypass or a warm-up is not knowable from PHP, so only *indicators*
 * are recorded. Unknown values stay null.
 *
 * @package WPO
 */

namespace WPO\Collectors;

use WPO\Core\RequestContext;

/**
 * Cache collector.
 */
final class CacheCollector extends AbstractCollector {

	/** @var int|null */
	private $hits0 = null;

	/** @var int|null */
	private $miss0 = null;

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'cache';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return 'Cache indicators';
	}

	/**
	 * Object cache hit/miss counters if the implementation exposes them.
	 *
	 * @return array{0:?int,1:?int}
	 */
	public static function counters(): array {
		$c = $GLOBALS['wp_object_cache'] ?? null;
		if ( ! is_object( $c ) ) {
			return array( null, null );
		}
		$h = null;
		$m = null;
		if ( isset( $c->cache_hits ) && is_numeric( $c->cache_hits ) ) {
			$h = (int) $c->cache_hits;
		}
		if ( isset( $c->cache_misses ) && is_numeric( $c->cache_misses ) ) {
			$m = (int) $c->cache_misses;
		}
		if ( null === $h && method_exists( $c, 'info' ) ) {
			try {
				$i = $c->info();
				if ( is_object( $i ) ) {
					$h = isset( $i->hits ) && is_numeric( $i->hits ) ? (int) $i->hits : null;
					$m = isset( $i->misses ) && is_numeric( $i->misses ) ? (int) $i->misses : null;
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		return array( $h, $m );
	}

	/** Hook => event name. */
	private const EVENTS = array(
		'clean_post_cache'                     => 'post_cache_cleared',
		'woocommerce_delete_product_transients' => 'product_transients_cleared',
		'after_rocket_clean_domain'            => 'rocket_domain_purge',
		'after_rocket_clean_post'              => 'rocket_post_purge',
		'breeze_clear_all_cache'               => 'breeze_purge',
		'woocommerce_new_product'              => 'product_created',
		'woocommerce_update_product'           => 'product_updated',
		'woocommerce_product_set_stock'        => 'stock_changed',
		'woocommerce_new_order'                => 'order_created',
		'woocommerce_product_import_inserted_product_object' => 'product_imported',
	);

	/**
	 * Object cache implementation label.
	 */
	public static function object_cache_type(): string {
		if ( ! function_exists( 'wp_using_ext_object_cache' ) || ! wp_using_ext_object_cache() ) {
			return 'none';
		}
		$c = $GLOBALS['wp_object_cache'] ?? null;
		if ( ! is_object( $c ) ) {
			return 'unknown';
		}
		$class = get_class( $c );
		if ( false !== stripos( $class, 'RedisCachePro' ) || defined( 'WP_REDIS_CONFIG' ) && false !== stripos( $class, 'ObjectCache' ) ) {
			return 'object-cache-pro';
		}
		if ( false !== stripos( $class, 'Redis' ) ) {
			return 'redis';
		}
		if ( false !== stripos( $class, 'Memcache' ) ) {
			return 'memcached';
		}
		return 'external';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function start( RequestContext $ctx ): void {
		list( $this->hits0, $this->miss0 ) = self::counters();
		// Cache invalidations and product writes, for correlation. Counted only.
		foreach ( self::EVENTS as $hook => $name ) {
			add_action(
				$hook,
				static function () use ( $ctx, $name ) {
					$ctx->counters[ 'ev_' . $name ] = ( $ctx->counters[ 'ev_' . $name ] ?? 0 ) + 1;
				},
				PHP_INT_MAX,
				0
			);
		}
	}

	/**
	 * Request cookie names that commonly make page caches bypass (names only, never values).
	 */
	public static function bypass_cookies(): array {
		$found = array();
		foreach ( array_keys( $_COOKIE ) as $name ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$n = (string) $name;
			if ( 0 === strpos( $n, 'wordpress_logged_in_' ) ) {
				$found['logged_in'] = true;
			} elseif ( 'woocommerce_items_in_cart' === $n ) {
				$found['items_in_cart'] = true;
			} elseif ( 'woocommerce_cart_hash' === $n ) {
				$found['cart_hash'] = true;
			} elseif ( 0 === strpos( $n, 'wp_woocommerce_session_' ) ) {
				$found['wc_session'] = true;
			} elseif ( 0 === strpos( $n, 'comment_author_' ) ) {
				$found['comment_author'] = true;
			} elseif ( 0 === strpos( $n, 'wp-postpass_' ) ) {
				$found['post_password'] = true;
			}
		}
		return array_keys( $found );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function collect( RequestContext $ctx ): array {
		list( $h1, $m1 ) = self::counters();
		$hits            = ( null !== $h1 && null !== $this->hits0 ) ? $h1 - $this->hits0 : $h1;
		$miss            = ( null !== $m1 && null !== $this->miss0 ) ? $m1 - $this->miss0 : $m1;
		$out             = array(
			'object_cache'  => self::object_cache_type(),
			'oc_hits'       => $hits,
			'oc_misses'     => $miss,
			'oc_ratio'      => ( null !== $hits && null !== $miss && ( $hits + $miss ) > 0 ) ? round( $hits / ( $hits + $miss ), 4 ) : null,
			'oc_scope'      => null !== $this->hits0 ? 'since_monitor_start' : 'whole_request',
			'page_cache'    => 'php_executed',
			'wp_cache'      => defined( 'WP_CACHE' ) && WP_CACHE,
			'donotcache'    => defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE,
		);
		$bypass = self::bypass_cookies();
		if ( $bypass ) {
			$out['bypass_cookies'] = $bypass;
		}
		$via = array();
		if ( isset( $_SERVER['HTTP_X_VARNISH'] ) ) {
			$via[] = 'varnish';
		}
		if ( isset( $_SERVER['HTTP_CF_RAY'] ) ) {
			$via[] = 'cloudflare';
		}
		if ( $via ) {
			$out['via'] = $via;
		}
		if ( isset( $_SERVER['HTTP_CACHE_CONTROL'] ) && false !== stripos( (string) $_SERVER['HTTP_CACHE_CONTROL'], 'no-cache' ) ) { // phpcs:ignore
			$out['client_no_cache'] = true;
		}
		$resp = array();
		foreach ( headers_list() as $line ) {
			$parts = explode( ':', $line, 2 );
			$name  = strtolower( trim( $parts[0] ) );
			if ( in_array( $name, array( 'cache-control', 'x-cache', 'x-cache-status', 'x-rocket-nginx-bypass', 'x-litespeed-cache', 'expires', 'pragma', 'vary', 'x-varnish', 'age' ), true ) ) {
				$resp[ $name ] = substr( trim( $parts[1] ?? '' ), 0, 120 );
			}
		}
		if ( $resp ) {
			$out['response_headers'] = $resp;
		}
		if ( $this->s->config->get( 'cache.opcache_status', true ) && function_exists( 'opcache_get_status' ) && ! ini_get( 'opcache.restrict_api' ) ) {
			$st = @opcache_get_status( false ); // phpcs:ignore
			if ( is_array( $st ) ) {
				$out['opcache'] = array(
					'enabled'  => ! empty( $st['opcache_enabled'] ),
					'full'     => ! empty( $st['cache_full'] ),
					'hit_rate' => isset( $st['opcache_statistics']['opcache_hit_rate'] ) ? round( (float) $st['opcache_statistics']['opcache_hit_rate'], 2 ) : null,
					'mem_used_pct' => isset( $st['memory_usage']['used_memory'], $st['memory_usage']['free_memory'] ) && ( $st['memory_usage']['used_memory'] + $st['memory_usage']['free_memory'] ) > 0 ? round( 100 * $st['memory_usage']['used_memory'] / ( $st['memory_usage']['used_memory'] + $st['memory_usage']['free_memory'] ), 1 ) : null,
					'restarts' => (int) ( $st['opcache_statistics']['oom_restarts'] ?? 0 ) + (int) ( $st['opcache_statistics']['hash_restarts'] ?? 0 ),
				);
			}
		}
		$events = array();
		foreach ( $ctx->counters as $key => $n ) {
			if ( 0 === strpos( (string) $key, 'ev_' ) ) {
				$events[ substr( (string) $key, 3 ) ] = $n;
			}
		}
		if ( $events ) {
			$out['events'] = $events;
		}
		return array( 'summary' => $out );
	}
}
