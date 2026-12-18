<?php
/**
 * Product loop measurement for any template that renders products.
 *
 * Loop frames come from WooCommerce's loop_start/loop_end filters (archives,
 * shortcodes, related, up-sells, cross-sells, AJAX listings); item frames from
 * the shop loop item hooks. A frame that never closes is counted, not timed.
 *
 * @package WPO
 */

namespace WPO\Integrations;

use WPO\Core\Clock;
use WPO\Support\QueryMeter;

/**
 * Loop tracker.
 */
final class ProductLoopTracker {

	/** Item hooks in template order: each closes the previous segment. */
	private const SEGMENTS = array(
		'woocommerce_before_shop_loop_item_title' => 'open_link',
		'woocommerce_shop_loop_item_title'        => 'image_and_badges',
		'woocommerce_after_shop_loop_item_title'  => 'title',
		'woocommerce_after_shop_loop_item'        => 'rating_and_price',
	);

	private const MAX_LOOPS = 20;

	/** @var array<int,array> finished loops */
	private $loops = array();

	/** @var array<int,array> open loops */
	private $stack = array();

	/** @var array|null open item */
	private $item = null;

	/** @var array<string,array{n:int,ns:int}> */
	private $segments = array();

	/** @var int */
	private $incomplete_items = 0;

	/** @var int */
	private $incomplete_loops = 0;

	/** @var int */
	private $dropped = 0;

	/** @var array<int,int> product query start times */
	private $query_open = array();

	/** @var int */
	private $query_ns = 0;

	/** @var int */
	private $query_n = 0;

	/**
	 * Register markers. All are value preserving.
	 */
	public function register(): void {
		$self = $this;
		$on   = static function ( string $hook, int $priority, callable $fn ) {
			add_filter(
				$hook,
				static function ( $v = null, $extra = null ) use ( $fn ) {
					$fn( $v, $extra );
					return $v;
				},
				$priority,
				2
			);
		};
		$on( 'woocommerce_product_loop_start', PHP_INT_MIN, static function () use ( $self ) {
			$self->loop_start();
		} );
		$on( 'woocommerce_product_loop_end', PHP_INT_MAX, static function () use ( $self ) {
			$self->loop_end();
		} );
		$on( 'woocommerce_before_shop_loop_item', PHP_INT_MIN, static function () use ( $self ) {
			$self->item_start();
		} );
		foreach ( self::SEGMENTS as $hook => $name ) {
			$on( $hook, PHP_INT_MIN, static function () use ( $self, $name ) {
				$self->segment( $name );
			} );
		}
		$on( 'woocommerce_after_shop_loop_item', PHP_INT_MAX, static function () use ( $self ) {
			$self->item_end();
		} );
		// Product queries: from SQL being about to run to the posts being returned.
		$on( 'posts_pre_query', PHP_INT_MAX, static function ( $v, $query ) use ( $self ) {
			if ( self::is_product_query( $query ) ) {
				$self->query_start( spl_object_id( $query ) );
			}
		} );
		$on( 'the_posts', PHP_INT_MIN, static function ( $v, $query ) use ( $self ) {
			if ( is_object( $query ) ) {
				$self->query_end( spl_object_id( $query ) );
			}
		} );
	}

	/**
	 * Is a WP_Query a product listing query?
	 *
	 * @param mixed $query Query.
	 */
	public static function is_product_query( $query ): bool {
		if ( ! is_object( $query ) || ! method_exists( $query, 'get' ) ) {
			return false;
		}
		return in_array( 'product', (array) $query->get( 'post_type' ), true ) || 'product_query' === $query->get( 'wc_query' ) || (bool) $query->get( 'product_cat' );
	}

	/**
	 * Query start.
	 *
	 * @param int $id Query object id.
	 */
	public function query_start( int $id ): void {
		$this->query_open[ $id ] = Clock::ns();
	}

	/**
	 * Query end.
	 *
	 * @param int $id Query object id.
	 */
	public function query_end( int $id ): void {
		if ( isset( $this->query_open[ $id ] ) ) {
			$this->query_ns += Clock::ns() - $this->query_open[ $id ];
			++$this->query_n;
			unset( $this->query_open[ $id ] );
		}
	}

	/**
	 * Loop start.
	 *
	 * @param string $type Loop type; detected from WooCommerce when empty.
	 */
	public function loop_start( string $type = '' ): void {
		if ( count( $this->loops ) + count( $this->stack ) >= self::MAX_LOOPS ) {
			++$this->dropped;
			return;
		}
		if ( '' === $type ) {
			$name = function_exists( 'wc_get_loop_prop' ) ? (string) wc_get_loop_prop( 'name' ) : '';
			$type = '' === $name ? 'main' : substr( (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $name ) ), 0, 40 );
		}
		$q             = QueryMeter::totals();
		$this->stack[] = array(
			'type'    => $type,
			'depth'   => count( $this->stack ),
			'q'       => $q['n'],
			'db'      => $q['ms'],
			'meta'    => self::meta_queries(),
			'items'   => 0,
			'item_ns' => 0,
			'max_ns'  => 0,
			'start'   => Clock::ns(),
		);
	}

	/**
	 * Loop end.
	 */
	public function loop_end(): void {
		$l = array_pop( $this->stack );
		if ( null === $l ) {
			return;
		}
		$ns            = Clock::ns() - $l['start'];
		$q             = QueryMeter::totals();
		$meta          = self::meta_queries();
		$this->loops[] = array(
			'type'        => $l['type'],
			'depth'       => $l['depth'],
			'ms'          => Clock::ms( $ns ),
			'products'    => $l['items'],
			'item_avg_ms' => $l['items'] ? Clock::ms( (int) ( $l['item_ns'] / $l['items'] ) ) : null,
			'item_max_ms' => $l['items'] ? Clock::ms( $l['max_ns'] ) : null,
			'queries'     => null !== $q['n'] && null !== $l['q'] ? $q['n'] - $l['q'] : null,
			'db_ms'       => null !== $q['ms'] && null !== $l['db'] ? round( $q['ms'] - $l['db'], 3 ) : null,
			'meta_queries' => null !== $meta && null !== $l['meta'] ? $meta - $l['meta'] : null,
		);
	}

	/**
	 * Item start.
	 */
	public function item_start(): void {
		if ( null !== $this->item ) {
			++$this->incomplete_items; // The previous item never reached its end hook.
		}
		$now        = Clock::ns();
		$this->item = array( 'start' => $now, 'last' => $now );
	}

	/**
	 * Close the current segment.
	 *
	 * @param string $name Segment that just ended.
	 */
	public function segment( string $name ): void {
		if ( null === $this->item ) {
			return;
		}
		$now = Clock::ns();
		if ( ! isset( $this->segments[ $name ] ) ) {
			$this->segments[ $name ] = array( 'n' => 0, 'ns' => 0 );
		}
		++$this->segments[ $name ]['n'];
		$this->segments[ $name ]['ns'] += $now - $this->item['last'];
		$this->item['last']             = $now;
	}

	/**
	 * Item end.
	 */
	public function item_end(): void {
		if ( null === $this->item ) {
			return;
		}
		$this->segment( 'buttons_and_actions' );
		$ns         = Clock::ns() - $this->item['start'];
		$this->item = null;
		$i          = count( $this->stack ) - 1;
		if ( $i >= 0 ) {
			++$this->stack[ $i ]['items'];
			$this->stack[ $i ]['item_ns'] += $ns;
			$this->stack[ $i ]['max_ns']   = max( $this->stack[ $i ]['max_ns'], $ns );
		}
	}

	/**
	 * Queries on post or term meta so far (needs recorded queries).
	 */
	private static function meta_queries(): ?int {
		static $cursor = 0, $count = 0;
		$db = $GLOBALS['wpdb'] ?? null;
		if ( ! defined( 'SAVEQUERIES' ) || ! SAVEQUERIES || ! is_object( $db ) || ! is_array( $db->queries ?? null ) ) {
			return null;
		}
		$n = count( $db->queries );
		for ( ; $cursor < $n; $cursor++ ) {
			if ( preg_match( '/\b(postmeta|termmeta|wc_product_meta_lookup|wc_product_attributes_lookup)\b/', (string) ( $db->queries[ $cursor ][0] ?? '' ) ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Result, or an empty array when no product loop or item ran.
	 */
	public function result(): array {
		$this->incomplete_loops += count( $this->stack );
		$this->stack             = array();
		if ( null !== $this->item ) {
			++$this->incomplete_items;
			$this->item = null;
		}
		if ( ! $this->loops && ! $this->segments && ! $this->incomplete_items && ! $this->incomplete_loops ) {
			return array();
		}
		$segments = array();
		foreach ( $this->segments as $name => $s ) {
			$segments[ $name ] = array( 'n' => $s['n'], 'ms' => Clock::ms( $s['ns'] ) );
		}
		return array(
			'loops'            => $this->loops,
			'segments'         => $segments,
			'query_ms'         => $this->query_n ? Clock::ms( $this->query_ns ) : null,
			'query_n'          => $this->query_n,
			'incomplete_loops' => $this->incomplete_loops,
			'incomplete_items' => $this->incomplete_items,
			'dropped_loops'    => $this->dropped,
		);
	}
}
