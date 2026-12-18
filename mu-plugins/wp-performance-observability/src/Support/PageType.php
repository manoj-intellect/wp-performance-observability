<?php
/**
 * Page type from conditional tags (valid only after the main query ran).
 *
 * @package WPO
 */

namespace WPO\Support;

/**
 * Page type detection.
 */
final class PageType {

	/**
	 * Detect the page type. Call at `wp` or later.
	 */
	public static function detect(): string {
		if ( ! function_exists( 'is_front_page' ) || ! did_action( 'wp' ) && ! did_action( 'template_redirect' ) ) {
			return '';
		}
		$wc = function_exists( 'is_woocommerce' );
		if ( is_search() ) {
			return 'search';
		}
		// A shop used as the front page is a product listing first.
		if ( $wc && function_exists( 'is_shop' ) && is_shop() ) {
			return 'shop';
		}
		if ( is_front_page() ) {
			return 'home';
		}
		if ( $wc ) {
			if ( function_exists( 'is_product_category' ) && is_product_category() ) {
				return 'product_category';
			}
			if ( function_exists( 'is_product_tag' ) && is_product_tag() ) {
				return 'product_tag';
			}
			if ( function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() ) {
				return 'product_taxonomy';
			}
			if ( function_exists( 'is_shop' ) && is_shop() ) {
				return 'shop';
			}
			if ( function_exists( 'is_product' ) && is_product() ) {
				return 'product';
			}
			if ( function_exists( 'is_cart' ) && is_cart() ) {
				return 'cart';
			}
			if ( function_exists( 'is_checkout' ) && is_checkout() ) {
				if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' ) ) {
					return 'order_received';
				}
				return 'checkout';
			}
			if ( function_exists( 'is_account_page' ) && is_account_page() ) {
				return 'account';
			}
		}
		if ( is_404() ) {
			return '404';
		}
		if ( is_home() ) {
			return 'blog';
		}
		if ( is_singular( 'post' ) ) {
			return 'post';
		}
		if ( is_page() ) {
			return 'page';
		}
		if ( is_singular() ) {
			return 'singular';
		}
		if ( is_archive() ) {
			return 'archive';
		}
		if ( is_feed() ) {
			return 'feed';
		}
		return 'other';
	}
}
