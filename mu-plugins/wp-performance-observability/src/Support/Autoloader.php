<?php
/**
 * PSR-4 autoloader for the WPO namespace.
 *
 * @package WPO
 */

namespace WPO\Support;

/**
 * Minimal PSR-4 autoloader (no Composer needed in production).
 */
final class Autoloader {

	/**
	 * Base directory.
	 *
	 * @var string
	 */
	private static $base = '';

	/**
	 * Register the autoloader.
	 *
	 * @param string $base Path to src/.
	 */
	public static function register( string $base ): void {
		if ( '' !== self::$base ) {
			return;
		}
		self::$base = rtrim( $base, '/\\' ) . '/';
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	/**
	 * Load a class.
	 *
	 * @param string $class Fully-qualified class.
	 */
	public static function load( string $class ): void {
		if ( 0 !== strpos( $class, 'WPO\\' ) ) {
			return;
		}
		$file = self::$base . str_replace( '\\', '/', substr( $class, 4 ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
}
