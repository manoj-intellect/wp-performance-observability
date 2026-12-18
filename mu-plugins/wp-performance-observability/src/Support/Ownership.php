<?php
/**
 * Callback ownership resolution (core, WooCommerce, plugin, MU plugin, theme, child theme).
 *
 * @package WPO
 */

namespace WPO\Support;

use WPO\Security\Redactor;

/**
 * Resolves who owns a callback or a file. Cached per request.
 */
final class Ownership {

	/** @var array<string,array> */
	private $cache = array();

	/** @var array<string,string>|null prefix => owner */
	private $prefixes = null;

	/** @var Redactor */
	private $redactor;

	/**
	 * Constructor.
	 *
	 * @param Redactor $redactor Redactor.
	 */
	public function __construct( Redactor $redactor ) {
		$this->redactor = $redactor;
	}

	/**
	 * Build prefix map lazily (theme dirs are known only after setup_theme).
	 */
	private function prefixes(): array {
		if ( null !== $this->prefixes ) {
			return $this->prefixes;
		}
		$map = array();
		$add = function ( $dir, $owner ) use ( &$map ) {
			if ( ! is_string( $dir ) || '' === $dir ) {
				return;
			}
			$n         = rtrim( str_replace( '\\', '/', $dir ), '/' ) . '/';
			$map[ $n ] = $owner;
			$real      = realpath( $dir );
			if ( false !== $real ) {
				$map[ rtrim( str_replace( '\\', '/', $real ), '/' ) . '/' ] = $owner;
			}
		};
		if ( function_exists( 'get_stylesheet_directory' ) && did_action( 'setup_theme' ) ) {
			$style    = get_stylesheet();
			$template = get_template();
			if ( $style !== $template ) {
				$add( get_stylesheet_directory(), 'child-theme:' . $style );
			}
			$add( get_template_directory(), 'theme:' . $template );
		}
		if ( defined( 'WPMU_PLUGIN_DIR' ) ) {
			$add( WPMU_PLUGIN_DIR, 'mu:' );
		}
		if ( defined( 'WP_PLUGIN_DIR' ) ) {
			$add( WP_PLUGIN_DIR, 'plugin:' );
		}
		// Symlinked plugins registered by core.
		if ( ! empty( $GLOBALS['wp_plugin_paths'] ) && is_array( $GLOBALS['wp_plugin_paths'] ) ) {
			foreach ( $GLOBALS['wp_plugin_paths'] as $dir => $real ) {
				$map[ rtrim( str_replace( '\\', '/', (string) $real ), '/' ) . '/' ] = 'plugin:' . basename( (string) $dir );
			}
		}
		if ( defined( 'ABSPATH' ) ) {
			$add( ABSPATH . 'wp-includes', 'core' );
			$add( ABSPATH . 'wp-admin', 'core' );
		}
		// Longest prefix first.
		uksort(
			$map,
			static function ( $a, $b ) {
				return strlen( $b ) <=> strlen( $a );
			}
		);
		if ( did_action( 'setup_theme' ) ) {
			$this->prefixes = $map;
		}
		return $map;
	}

	/**
	 * Owner of a file.
	 *
	 * @param string $file Absolute path.
	 */
	public function owner_of_file( string $file ): string {
		if ( '' === $file ) {
			return 'unknown';
		}
		$f = str_replace( '\\', '/', $file );
		foreach ( $this->prefixes() as $prefix => $owner ) {
			if ( 0 !== strpos( $f, $prefix ) ) {
				continue;
			}
			if ( 'plugin:' === $owner || 'mu:' === $owner ) {
				$rest  = substr( $f, strlen( $prefix ) );
				$first = explode( '/', $rest )[0];
				$slug  = preg_replace( '/\.php$/', '', $first );
				if ( 'plugin:' === $owner && 'woocommerce' === $slug ) {
					return 'woocommerce';
				}
				return $owner . $slug;
			}
			return $owner;
		}
		return 'unknown';
	}

	/**
	 * Resolve a callback.
	 *
	 * @param mixed  $cb Callback.
	 * @param string $key Optional stable cache key (WP_Hook idx).
	 * @return array{owner:string,label:string,file:string,line:int}
	 */
	public function resolve( $cb, string $key = '' ): array {
		$ck = '' !== $key ? $key : self::key( $cb );
		if ( '' !== $ck && isset( $this->cache[ $ck ] ) ) {
			return $this->cache[ $ck ];
		}
		$out = array( 'owner' => 'unknown', 'label' => 'unknown', 'file' => '', 'line' => 0 );
		try {
			$ref = null;
			if ( is_string( $cb ) && false !== strpos( $cb, '::' ) ) {
				$cb = explode( '::', $cb, 2 );
			}
			if ( is_array( $cb ) && 2 === count( $cb ) ) {
				$obj          = $cb[0];
				$method       = (string) $cb[1];
				$class        = is_object( $obj ) ? get_class( $obj ) : (string) $obj;
				$out['label'] = $class . ( is_object( $obj ) ? '->' : '::' ) . $method;
				if ( method_exists( $obj, $method ) ) {
					$ref = new \ReflectionMethod( $obj, $method );
				} elseif ( class_exists( $class, false ) ) {
					$ref = new \ReflectionClass( $class ); // __call/__callStatic: attribute to the class.
				}
			} elseif ( $cb instanceof \Closure ) {
				$ref          = new \ReflectionFunction( $cb );
				$out['label'] = 'closure';
			} elseif ( is_object( $cb ) && method_exists( $cb, '__invoke' ) ) {
				$ref          = new \ReflectionMethod( $cb, '__invoke' );
				$out['label'] = get_class( $cb ) . '->__invoke';
			} elseif ( is_string( $cb ) && function_exists( $cb ) ) {
				$ref          = new \ReflectionFunction( $cb );
				$out['label'] = $cb;
			}
			if ( $ref ) {
				$file = (string) $ref->getFileName();
				if ( '' === $file && $ref instanceof \ReflectionFunctionAbstract && $ref->isInternal() ) {
					$out['owner'] = 'php';
				} else {
					$out['owner'] = $this->owner_of_file( $file );
					$out['file']  = $this->redactor->relative( $file );
					$out['line']  = method_exists( $ref, 'getStartLine' ) ? (int) $ref->getStartLine() : 0;
					if ( 'closure' === $out['label'] ) {
						$out['label'] = 'closure@' . $out['file'] . ':' . $out['line'];
					}
				}
			}
		} catch ( \Throwable $e ) {
			$out['owner'] = 'unknown';
		}
		if ( '' !== $ck ) {
			$this->cache[ $ck ] = $out;
		}
		return $out;
	}

	/**
	 * Cache key for a callback.
	 *
	 * @param mixed $cb Callback.
	 */
	public static function key( $cb ): string {
		if ( is_string( $cb ) ) {
			return $cb;
		}
		if ( is_object( $cb ) ) {
			return 'o' . spl_object_id( $cb );
		}
		if ( is_array( $cb ) && isset( $cb[0], $cb[1] ) ) {
			return ( is_object( $cb[0] ) ? 'o' . spl_object_id( $cb[0] ) : (string) $cb[0] ) . '::' . $cb[1];
		}
		return '';
	}
}
