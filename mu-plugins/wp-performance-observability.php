<?php
/**
 * Plugin Name:       WP Performance Observability
 * Description:       Time-boxed, sampled performance monitoring for WordPress and WooCommerce. Monitoring only: it never changes site behaviour. Disabled until enabled with `wp wpo enable`.
 * Version:           1.1.0
 * Requires PHP:      7.4
 * Requires at least: 6.2
 * Author:            Intellect Outsource
 * License:           GPL-2.0-or-later
 * Text Domain:       wp-performance-observability
 *
 * Must-use plugin loader. Place this file and the `wp-performance-observability/`
 * directory directly inside `wp-content/mu-plugins/`. Rename this file to
 * `0-wp-performance-observability.php` to load it before other MU plugins.
 *
 * Emergency disable (any of):
 *   define( 'WPO_DISABLE', true );         in wp-config.php
 *   WPO_DISABLE=1                          environment variable
 *   <log dir>/state/DISABLED               flag file (`wp wpo disable --emergency`)
 *   delete this file
 *
 * @package WPO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( defined( 'WPO_LOADED' ) ) {
	return;
}
define( 'WPO_LOADED', true );

// Capture the earliest timing reference before anything else runs.
$GLOBALS['wpo_loader_start'] = array(
	'hr'      => function_exists( 'hrtime' ) ? hrtime( true ) : null,
	'wall'    => microtime( true ),
	'mem'     => memory_get_usage(),
	'queries' => ( isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) && isset( $GLOBALS['wpdb']->num_queries ) ) ? (int) $GLOBALS['wpdb']->num_queries : null,
	'ru'      => function_exists( 'getrusage' ) ? @getrusage() : null, // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	'files'   => count( get_included_files() ),
);

// Emergency disable by constant or environment variable: nothing else is loaded.
if ( ( defined( 'WPO_DISABLE' ) && WPO_DISABLE ) || in_array( strtolower( (string) getenv( 'WPO_DISABLE' ) ), array( '1', 'true', 'yes', 'on' ), true ) ) {
	return;
}

if ( PHP_VERSION_ID < 70400 ) {
	return;
}

$wpo_bootstrap = __DIR__ . '/wp-performance-observability/bootstrap.php';
if ( is_readable( $wpo_bootstrap ) ) {
	try {
		require_once $wpo_bootstrap;
	} catch ( \Throwable $wpo_e ) {
		// Fail open: monitoring must never break the site.
		error_log( '[wp-performance-observability] bootstrap failed: ' . get_class( $wpo_e ) . ': ' . substr( $wpo_e->getMessage(), 0, 300 ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}
unset( $wpo_bootstrap );
