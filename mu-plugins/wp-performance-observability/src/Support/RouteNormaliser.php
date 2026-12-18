<?php
/**
 * Route normalisation.
 *
 * @package WPO
 */

namespace WPO\Support;

use WPO\Security\Redactor;

/**
 * Maps sanitised paths and REST patterns to low-cardinality routes.
 */
final class RouteNormaliser {

	/** @var array<int,array{0:string,1:string}> */
	private $patterns;

	/** @var int */
	private $max;

	/**
	 * Constructor.
	 *
	 * @param array $patterns [regex, replacement] pairs.
	 * @param int   $max Max length.
	 */
	public function __construct( array $patterns, int $max = 160 ) {
		$this->patterns = $patterns;
		$this->max      = $max;
	}

	/**
	 * Normalise a sanitised path.
	 *
	 * @param string $path Path from Redactor::sanitize_path().
	 */
	public function path( string $path ): string {
		$route = $path;
		foreach ( $this->patterns as $p ) {
			if ( ! is_array( $p ) || ! isset( $p[0], $p[1] ) ) {
				continue;
			}
			$new = @preg_replace( (string) $p[0], (string) $p[1], $path, 1, $count ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( null !== $new && $count > 0 ) {
				$route = $new;
				break;
			}
		}
		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters the normalised route of a request.
			 *
			 * @param string $route Normalised route.
			 * @param string $path  Sanitised path.
			 */
			$route = (string) apply_filters( 'wpo_normalise_route', $route, $path );
		}
		return strlen( $route ) > $this->max ? substr( $route, 0, $this->max ) : $route;
	}

	/**
	 * Turn a REST route regex into a readable template.
	 * "/wc/v3/products/(?P<id>[\d]+)" becomes "/wc/v3/products/{id}".
	 *
	 * @param string $pattern Pattern.
	 */
	public static function rest_pattern( string $pattern ): string {
		$p = preg_replace( '/\(\?P<([A-Za-z0-9_]+)>(?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)/', '{$1}', $pattern );
		$p = preg_replace( '/\((?:[^()]|\([^()]*\))*\)/', '{param}', (string) $p );
		$p = str_replace( array( '^', '$', '\\' ), '', (string) $p );
		$p = (string) preg_replace( '#/+#', '/', '/' . ltrim( (string) $p, '/' ) );
		$p = (string) preg_replace( '/[^A-Za-z0-9_\-\/{}.]/', '', $p );
		return substr( $p, 0, 160 );
	}

	/**
	 * Normalise a raw REST route (used before the pattern is known).
	 *
	 * @param string $route Raw route, e.g. /wc/v3/orders/123.
	 */
	public static function rest_raw( string $route ): string {
		$segs = array();
		foreach ( explode( '/', trim( $route, '/' ) ) as $i => $seg ) {
			if ( '' === $seg ) {
				continue;
			}
			$segs[] = Redactor::sanitize_segment( $seg );
			if ( $i >= 5 ) {
				$segs[] = '…';
				break;
			}
		}
		return '/' . implode( '/', $segs );
	}
}
