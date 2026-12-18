<?php
/**
 * WooCommerce performance collector.
 *
 * Uses only existing WooCommerce hooks with value-preserving markers and
 * counters. Never reads cart contents, sessions, customer, order or payment data.
 *
 * @package WPO
 */

namespace WPO\Integrations;

use WPO\Collectors\AbstractCollector;
use WPO\Core\Clock;
use WPO\Core\RequestContext;
use WPO\Security\Redactor;

/**
 * WooCommerce collector.
 */
final class WooCommerceCollector extends AbstractCollector {

	/** Start hook => [end hook, name]. Start at PHP_INT_MIN, end at PHP_INT_MAX. */
	private const PAIRS = array(
		'woocommerce_before_calculate_totals'       => array( 'woocommerce_after_calculate_totals', 'calculate_totals' ),
		'woocommerce_load_cart_from_session'        => array( 'woocommerce_cart_loaded_from_session', 'cart_from_session' ),
		'woocommerce_before_mini_cart'              => array( 'woocommerce_after_mini_cart', 'mini_cart' ),
		'woocommerce_before_shop_loop'              => array( 'woocommerce_after_shop_loop', 'product_loop' ),
		'woocommerce_before_shop_loop_item'         => array( 'woocommerce_after_shop_loop_item', 'loop_item' ),
		'woocommerce_before_single_product_summary' => array( 'woocommerce_after_single_product_summary', 'single_product' ),
		'woocommerce_before_cart'                   => array( 'woocommerce_after_cart', 'cart_page' ),
		'woocommerce_before_checkout_form'          => array( 'woocommerce_after_checkout_form', 'checkout_form' ),
		'woocommerce_review_order_before_cart_contents' => array( 'woocommerce_review_order_after_order_total', 'order_review' ),
	);

	/** Filters that are only counted. */
	private const COUNTERS = array(
		'woocommerce_get_price_html'              => 'price_html',
		'woocommerce_product_get_price'           => 'price_reads',
		'woocommerce_product_variation_get_price' => 'variation_price_reads',
		'woocommerce_product_get_stock_status'    => 'stock_reads',
		'woocommerce_available_variation'         => 'variations_built',
		'wp_get_attachment_image_attributes'      => 'images_rendered',
		'woocommerce_package_rates'               => 'shipping_rate_calcs',
		'woocommerce_coupon_is_valid'             => 'coupon_validations',
		'woocommerce_add_to_cart_fragments'       => 'fragment_builds',
	);

	/** @var array<string,array> name => stats */
	private $pairs = array();

	/** @var array<string,array<int,int>> name => open starts */
	private $open = array();

	/** @var array<string,int> */
	private $counts = array();

	/** @var array */
	private $loop = array();

	/** @var ProductLoopTracker|null */
	private $loops = null;

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'woocommerce';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return 'WooCommerce';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function supports( RequestContext $ctx ): bool {
		return in_array( $ctx->class, array( 'frontend', 'wc_ajax', 'ajax', 'wc_store_api', 'wc_rest', 'rest' ), true );
	}

	/**
	 * Pair start.
	 *
	 * @param string $name Name.
	 */
	public function pair_start( string $name ): void {
		$this->open[ $name ][] = Clock::ns();
	}

	/**
	 * Pair end.
	 *
	 * @param string $name Name.
	 */
	public function pair_end( string $name ): void {
		if ( empty( $this->open[ $name ] ) ) {
			return;
		}
		$d = Clock::ns() - array_pop( $this->open[ $name ] );
		if ( ! isset( $this->pairs[ $name ] ) ) {
			$this->pairs[ $name ] = array( 'count' => 0, 'ns' => 0, 'max_ns' => 0, 'min_ns' => PHP_INT_MAX, 'slow' => 0 );
		}
		$p = &$this->pairs[ $name ];
		++$p['count'];
		$p['ns']    += $d;
		$p['max_ns'] = max( $p['max_ns'], $d );
		$p['min_ns'] = min( $p['min_ns'], $d );
		if ( 'loop_item' === $name && $d >= 50000000 ) {
			++$p['slow'];
		}
		unset( $p );
	}

	/**
	 * Count.
	 *
	 * @param string $name Name.
	 */
	public function count( string $name ): void {
		$this->counts[ $name ] = ( $this->counts[ $name ] ?? 0 ) + 1;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function start( RequestContext $ctx ): void {
		$self        = $this;
		$this->loops = new ProductLoopTracker();
		$this->loops->register();
		foreach ( self::PAIRS as $start => $def ) {
			list( $end, $name ) = $def;
			add_filter(
				$start,
				static function ( $v = null ) use ( $self, $name ) {
					$self->pair_start( $name );
					return $v;
				},
				PHP_INT_MIN,
				1
			);
			add_filter(
				$end,
				static function ( $v = null ) use ( $self, $name ) {
					$self->pair_end( $name );
					return $v;
				},
				PHP_INT_MAX,
				1
			);
		}
		if ( $this->s->config->get( 'woocommerce.counters', true ) ) {
			$counters = self::COUNTERS;
			if ( $this->s->config->get( 'woocommerce.count_meta_access', false ) ) {
				$counters['get_post_metadata'] = 'post_meta_reads';
			}
			foreach ( $counters as $hook => $name ) {
				add_filter(
					$hook,
					static function ( $v = null ) use ( $self, $name ) {
						$self->count( $name );
						return $v;
					},
					PHP_INT_MAX,
					1
				);
			}
		}
		add_action(
			'woocommerce_after_shop_loop',
			static function () use ( $self ) {
				$self->capture_loop();
			},
			PHP_INT_MAX - 1,
			0
		);
	}

	/**
	 * Loop properties (no extra queries: values WooCommerce already computed).
	 */
	public function capture_loop(): void {
		if ( ! function_exists( 'wc_get_loop_prop' ) ) {
			return;
		}
		$this->loop = array(
			'total'    => (int) wc_get_loop_prop( 'total' ),
			'per_page' => (int) wc_get_loop_prop( 'per_page' ),
			'page'     => (int) wc_get_loop_prop( 'current_page' ),
			'columns'  => (int) wc_get_loop_prop( 'columns' ),
		);
	}

	/**
	 * Filter parameter names present (never values).
	 */
	private function filters(): array {
		$prefixes = (array) $this->s->config->get( 'woocommerce.filter_param_prefixes', array() );
		$found    = array();
		foreach ( array_keys( $_GET ) as $k ) { // phpcs:ignore WordPress.Security.NonceVerification
			$k = (string) $k;
			foreach ( $prefixes as $p ) {
				if ( 0 === strpos( $k, (string) $p ) ) {
					$found[ preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $k ) ) ] = true;
				}
			}
		}
		return array_slice( array_keys( $found ), 0, 10 );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function collect( RequestContext $ctx ): array {
		if ( ! class_exists( 'WooCommerce', false ) ) {
			return array( 'summary' => array( 'present' => false ), 'state' => 'unavailable' );
		}
		$pairs = array();
		foreach ( $this->pairs as $name => $p ) {
			$pairs[ $name ] = array(
				'count'  => $p['count'],
				'ms'     => Clock::ms( $p['ns'] ),
				'max_ms' => Clock::ms( $p['max_ns'] ),
				'min_ms' => Clock::ms( $p['min_ns'] ),
			);
			if ( 'loop_item' === $name ) {
				$pairs[ $name ]['avg_ms'] = $p['count'] ? Clock::ms( $p['ns'] / $p['count'] ) : null;
				$pairs[ $name ]['slow']   = $p['slow'];
			}
		}
		$summary = array(
			'present' => true,
			'version' => defined( 'WC_VERSION' ) ? WC_VERSION : null,
		);
		if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'custom_orders_table_usage_is_enabled' ) ) {
			try {
				$summary['hpos'] = (bool) \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		if ( $pairs ) {
			$summary['pairs'] = $pairs;
		}
		if ( $this->counts ) {
			$summary['counts'] = $this->counts;
		}
		if ( isset( $pairs['loop_item'] ) || $this->loop ) {
			$filters = $this->filters();
			$orderby = isset( $_GET['orderby'] ) ? Redactor::key( $_GET['orderby'] ) : ''; // phpcs:ignore
			$allowed = (array) $this->s->config->get( 'woocommerce.orderby_allowlist', array() );
			$summary['loop'] = array(
				'products'     => $pairs['loop_item']['count'] ?? 0,
				'loop_ms'      => $pairs['product_loop']['ms'] ?? null,
				'item_avg_ms'  => $pairs['loop_item']['avg_ms'] ?? null,
				'item_max_ms'  => $pairs['loop_item']['max_ms'] ?? null,
				'filtered'     => (bool) $filters,
				'filter_params' => $filters,
				'orderby'      => '' === $orderby ? '' : ( in_array( $orderby, $allowed, true ) ? $orderby : 'other' ),
			) + $this->loop;
		}
		$loops = $this->loops ? $this->loops->result() : array();
		if ( $loops ) {
			$summary['product_loops'] = $loops;
		}
		if ( '' !== $ctx->family ) {
			$summary['family'] = $ctx->family;
		}
		$records = array();
		if ( $pairs || $this->counts || $loops ) {
			$records['woocommerce'] = array( $summary );
		}
		return array( 'summary' => $summary, 'records' => $records );
	}
}
