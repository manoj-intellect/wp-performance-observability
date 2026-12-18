<?php
/**
 * Bootstrap: constants, autoloader, plugin start.
 *
 * @package WPO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPO_VERSION', '1.1.0' );
define( 'WPO_SCHEMA_VERSION', 1 );
define( 'WPO_DIR', __DIR__ );

require_once __DIR__ . '/src/Support/Autoloader.php';
\WPO\Support\Autoloader::register( __DIR__ . '/src' );

try {
	\WPO\Core\Plugin::boot( isset( $GLOBALS['wpo_loader_start'] ) ? $GLOBALS['wpo_loader_start'] : array() );
} catch ( \Throwable $e ) {
	\WPO\Core\Plugin::fail( $e, 'boot' );
}
