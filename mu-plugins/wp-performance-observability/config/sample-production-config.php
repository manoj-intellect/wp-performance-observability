<?php
/**
 * Sample production configuration for WP Performance Observability.
 *
 * Copy the block below into wp-config.php, ABOVE the line
 * "That's all, stop editing!". Do not copy this file into the site as-is:
 * it is documentation. Only keys you set are overridden; everything else
 * comes from config/defaults.php.
 *
 * Tuned for a WooCommerce store behind Varnish and Cloudflare with Redis
 * object caching and a high-volume ERP integration (for example Odoo).
 *
 * @package WPO
 */

// phpcs:disable

/*
// ----- WP Performance Observability ---------------------------------------
// Private log directory OUTSIDE public_html. On Cloudways, private_html sits
// next to public_html and is not served by the web server.
define( 'WPO_LOG_DIR', '/home/master/applications/APP_ID/private_html/performance-logs' );

// Emergency stop: uncomment to switch every part of the plugin off instantly.
// define( 'WPO_DISABLE', true );

define( 'WPO_CONFIG', array(
	// Monitoring stays OFF until `wp wpo enable --hours=48` opens a window.
	'monitoring' => array(
		'max_hours' => 72,
	),
	'sampling'   => array(
		'rates' => array(
			'frontend'         => 0.05, // ~1 in 20 uncached page requests.
			'wc_ajax'          => 0.03, // get_refreshed_fragments etc. are frequent.
			'ajax'             => 0.03,
			'rest'             => 0.05,
			'integration'      => 0.10, // Odoo traffic: every request still gets a 1-line summary.
			'cron'             => 0.25,
			'action_scheduler' => 0.25,
			'admin'            => 0.01,
		),
		'rum'  => 0.05, // 5% of page views (including cached ones) send one beacon.
	),
	'thresholds' => array(
		'slow_request_ms' => 1500,
		'slow_query_ms'   => 50,
	),
	'storage'    => array(
		'max_total_bytes' => 262144000, // 250 MB.
		'retention_days'  => 7,
	),
	'integrations' => array(
		'odoo' => array(
			// Confirm from access logs before the window: `php scripts/import-access-log.php --file=<log> --summarise-api`.
			'match' => array(
				// Any rule matching marks the request as integration traffic.
				'path_regex'          => array( '#/odoo#i' ),
				'user_agent_contains' => array( 'odoo' ),
				// If Odoo uses the WooCommerce REST API with its own API user, put that user ID here.
				'rest_user_ids'       => array(),
				'header_present'      => array( 'HTTP_X_ODOO_DATABASE' ),
				// Last 7 characters of the WooCommerce API key Odoo uses.
				'api_key_suffix'      => array(),
			),
		),
	),
	'rum'        => array(
		// WP Rocket "Delay JavaScript execution": exclude the RUM script so early metrics are captured.
		'wp_rocket_exclusions' => true,
		// Consent: 'none' (aggregated, no identifiers), or e.g. 'cookie:cmplz_statistics=allow'.
		'consent'              => 'none',
	),
	'reporting'  => array(
		'peak_hours_utc' => array( 4, 5, 6, 7, 8, 9, 10, 11, 12, 13 ), // Set to the store's busy hours.
	),
	'hooks'      => array(
		'deep' => array(
			'enabled'          => false, // Per-callback timing. Enable on staging only.
			'allow_production' => false,
		),
	),
) );
// --------------------------------------------------------------------------
*/
