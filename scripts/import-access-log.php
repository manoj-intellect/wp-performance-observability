<?php
/**
 * WP Performance Observability: access log analyser (CLI only, read-only).
 *
 * Use it to confirm the integration signature (for example Odoo) before relying
 * on integration reports, and to see traffic that never reaches PHP (page-cache
 * hits). Output never contains IP addresses, query strings or identifiers.
 *
 *   php scripts/import-access-log.php --file=/path/access.log[.gz] --summarise-agents
 *   php scripts/import-access-log.php --file=access.log --summarise-api
 *   php scripts/import-access-log.php --file=access.log --match='odoo' [--field=ua|path] [--json]
 *
 * Supports the Apache/Nginx "combined" format (optionally with extra fields
 * after the user agent, e.g. request time or cache status).
 *
 * @package WPO
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$opts = getopt( '', array( 'file:', 'summarise-agents', 'summarize-agents', 'summarise-api', 'match:', 'field:', 'json', 'limit:', 'help' ) );
if ( isset( $opts['help'] ) || empty( $opts['file'] ) ) {
	fwrite( STDOUT, "Usage: php import-access-log.php --file=<log[.gz]> (--summarise-agents | --summarise-api | --match=<regex>) [--field=ua|path] [--json] [--limit=30]\n" );
	exit( isset( $opts['help'] ) ? 0 : 2 );
}
$file = (string) $opts['file'];
if ( ! is_readable( $file ) ) {
	fwrite( STDERR, "Cannot read $file\n" );
	exit( 2 );
}

$src = dirname( __DIR__ ) . '/wp-performance-observability/src';
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', '/nonexistent-wordpress-root/' );
}
require $src . '/Support/Autoloader.php';
\WPO\Support\Autoloader::register( $src );
$defaults = require dirname( __DIR__ ) . '/wp-performance-observability/config/defaults.php';
$routes   = new \WPO\Support\RouteNormaliser( (array) $defaults['routes']['patterns'] );

$limit = max( 5, (int) ( $opts['limit'] ?? 30 ) );
$json  = isset( $opts['json'] );
$match = isset( $opts['match'] ) ? '#' . str_replace( '#', '\\#', (string) $opts['match'] ) . '#i' : null;
$field = in_array( $opts['field'] ?? 'ua', array( 'ua', 'path' ), true ) ? ( $opts['field'] ?? 'ua' ) : 'ua';
if ( null !== $match && false === @preg_match( $match, '' ) ) {
	fwrite( STDERR, "Invalid --match regex\n" );
	exit( 2 );
}

/** Reduce a user agent to a family without versions or device details. */
function wpo_ua_family( string $ua ): string {
	$ua = trim( $ua );
	if ( '' === $ua || '-' === $ua ) {
		return '(none)';
	}
	if ( preg_match( '#(Googlebot|bingbot|AhrefsBot|SemrushBot|YandexBot|Applebot|facebookexternalhit|GPTBot|ClaudeBot|PetalBot|DotBot|MJ12bot)#i', $ua, $m ) ) {
		return 'bot:' . $m[1];
	}
	if ( preg_match( '#^(WordPress|WP Rocket|python-requests|Odoo|curl|Wget|Go-http-client|okhttp|Java|axios|node-fetch|GuzzleHttp|PostmanRuntime|Cloudflare|Varnish)#i', $ua, $m ) ) {
		return $m[1];
	}
	if ( preg_match( '#(Odoo|python-requests|xmlrpc|WooCommerce)#i', $ua, $m ) ) {
		return 'contains:' . $m[1];
	}
	$dev = preg_match( '#Mobile|Android|iPhone#i', $ua ) ? 'mobile' : 'desktop';
	$br  = preg_match( '#Edg/#', $ua ) ? 'Edge' : ( preg_match( '#SamsungBrowser#', $ua ) ? 'Samsung' : ( preg_match( '#Chrome/#', $ua ) ? 'Chrome' : ( preg_match( '#Firefox/#', $ua ) ? 'Firefox' : ( preg_match( '#Safari/#', $ua ) ? 'Safari' : 'other' ) ) ) );
	return 'browser:' . $br . '/' . $dev;
}

$re    = '#^\S+ \S+ \S+ \[([^\]]+)\] "(\S+) (\S+)[^"]*" (\d{3}) (\S+) "[^"]*" "([^"]*)"#';
$fh    = fopen( ( preg_match( '/\.gz$/', $file ) ? 'compress.zlib://' : '' ) . $file, 'rb' );
$stats = array( 'lines' => 0, 'parsed' => 0, 'matched' => 0, 'first' => null, 'last' => null );
$agents = array();
$minutes = array();
$api     = array();
$mroutes = array();
$mstatus = array();
$mmethod = array();
$magents = array();

while ( false !== ( $line = fgets( $fh ) ) ) {
	++$stats['lines'];
	if ( ! preg_match( $re, $line, $m ) ) {
		continue;
	}
	++$stats['parsed'];
	$t = strtotime( str_replace( '/', ' ', preg_replace( '#^(\d+)/(\w+)/(\d+):#', '$1 $2 $3 ', $m[1] ) ) );
	if ( false === $t ) {
		continue;
	}
	$stats['first'] = null === $stats['first'] ? $t : min( $stats['first'], $t );
	$stats['last']  = null === $stats['last'] ? $t : max( $stats['last'], $t );
	$method = strtoupper( substr( preg_replace( '/[^A-Za-z]/', '', $m[2] ), 0, 8 ) );
	$path   = \WPO\Security\Redactor::sanitize_path( $m[3] );
	$route  = $routes->path( $path );
	if ( 0 === strpos( $path, '/wp-json/' ) ) {
		$route = 'rest:' . \WPO\Support\RouteNormaliser::rest_raw( substr( (string) parse_url( $m[3], PHP_URL_PATH ), 8 ) ); // phpcs:ignore
	} elseif ( preg_match( '#[?&]wc-ajax=([a-z0-9_\-]+)#i', $m[3], $w ) ) {
		$route = 'wc-ajax:' . strtolower( $w[1] );
	} elseif ( preg_match( '#\.(css|js|png|jpe?g|gif|webp|avif|svg|woff2?|ttf|ico|map)$#i', $path, $x ) ) {
		$route = '[static .' . strtolower( $x[1] ) . ']';
	}
	$fam = wpo_ua_family( $m[6] );
	if ( isset( $opts['summarise-agents'] ) || isset( $opts['summarize-agents'] ) ) {
		$a = &$agents[ $fam ];
		$a['n']               = ( $a['n'] ?? 0 ) + 1;
		$a['routes'][ $route ] = ( $a['routes'][ $route ] ?? 0 ) + 1;
		unset( $a );
	}
	// REST, XML-RPC and AJAX calls by method, route and client family: the evidence for integration rules.
	if ( isset( $opts['summarise-api'] ) && preg_match( '#^(rest:|wc-ajax:)|xmlrpc|admin-ajax|odoo#i', $route ) ) {
		$k = $method . ' ' . $route . '  [' . $fam . ']';
		if ( isset( $api[ $k ] ) || count( $api ) < 5000 ) {
			$api[ $k ]['n']                  = ( $api[ $k ]['n'] ?? 0 ) + 1;
			$api[ $k ]['status'][ $m[4] ]    = ( $api[ $k ]['status'][ $m[4] ] ?? 0 ) + 1;
		}
	}
	if ( null !== $match && preg_match( $match, 'ua' === $field ? $m[6] : $m[3] ) ) {
		++$stats['matched'];
		$min                       = gmdate( 'Y-m-d\TH:i', $t );
		$minutes[ $min ]           = ( $minutes[ $min ] ?? 0 ) + 1;
		$mroutes[ $route ]         = ( $mroutes[ $route ] ?? 0 ) + 1;
		$mstatus[ $m[4] ]          = ( $mstatus[ $m[4] ] ?? 0 ) + 1;
		$mmethod[ $method ]        = ( $mmethod[ $method ] ?? 0 ) + 1;
		$magents[ $fam ]           = ( $magents[ $fam ] ?? 0 ) + 1;
	}
}

$out = array( 'file' => basename( $file ), 'lines' => $stats['lines'], 'parsed' => $stats['parsed'], 'from' => $stats['first'] ? gmdate( 'c', $stats['first'] ) : null, 'to' => $stats['last'] ? gmdate( 'c', $stats['last'] ) : null );
if ( $agents ) {
	uasort( $agents, static function ( $a, $b ) { return $b['n'] <=> $a['n']; } );
	foreach ( array_slice( $agents, 0, $limit, true ) as $fam => $a ) {
		arsort( $a['routes'] );
		$out['agents'][] = array( 'agent' => $fam, 'requests' => $a['n'], 'share_pct' => round( 100 * $a['n'] / max( 1, $stats['parsed'] ), 2 ), 'top_routes' => array_slice( $a['routes'], 0, 5, true ) );
	}
}
if ( $api ) {
	uasort( $api, static function ( $a, $b ) { return $b['n'] <=> $a['n']; } );
	foreach ( array_slice( $api, 0, $limit, true ) as $k => $a ) {
		$out['api'][] = array( 'call' => $k, 'requests' => $a['n'], 'status' => $a['status'] );
	}
}
if ( null !== $match ) {
	ksort( $minutes );
	$counts = array_values( $minutes );
	sort( $counts );
	$p = static function ( array $s, float $q ) { return $s ? $s[ (int) min( count( $s ) - 1, floor( $q * ( count( $s ) - 1 ) ) ) ] : 0; };
	arsort( $mroutes );
	arsort( $magents );
	ksort( $mstatus );
	$out['match'] = array(
		'pattern'          => (string) $opts['match'],
		'field'            => $field,
		'requests'         => $stats['matched'],
		'active_minutes'   => count( $minutes ),
		'per_minute_p50'   => $p( $counts, 0.5 ),
		'per_minute_p95'   => $p( $counts, 0.95 ),
		'per_minute_max'   => $counts ? max( $counts ) : 0,
		'busiest_minutes'  => array_slice( ( static function ( $m ) { arsort( $m ); return $m; } )( $minutes ), 0, 10, true ),
		'routes'           => array_slice( $mroutes, 0, $limit, true ),
		'status'           => $mstatus,
		'methods'          => $mmethod,
		'agents'           => array_slice( $magents, 0, 10, true ),
		'suggested_config' => 'Set integrations.<name>.match in WPO_CONFIG from the routes/agents above (path_regex, user_agent_contains), then verify with a short monitoring window.',
	);
}

if ( $json ) {
	echo json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), "\n";
	exit( 0 );
}
printf( "%s: %d lines, %d parsed, %s to %s (UTC)\n\n", $out['file'], $out['lines'], $out['parsed'], $out['from'] ?? '-', $out['to'] ?? '-' );
foreach ( (array) ( $out['agents'] ?? array() ) as $a ) {
	printf( "%-34s %8d  %6.2f%%  %s\n", $a['agent'], $a['requests'], $a['share_pct'], implode( ', ', array_map( static function ( $k, $v ) { return "$k ($v)"; }, array_keys( $a['top_routes'] ), $a['top_routes'] ) ) );
}
foreach ( (array) ( $out['api'] ?? array() ) as $a ) {
	printf( "%8d  %-80s %s\n", $a['requests'], $a['call'], implode( ' ', array_map( static function ( $k, $v ) { return "$k:$v"; }, array_keys( $a['status'] ), $a['status'] ) ) );
}
if ( isset( $out['match'] ) ) {
	$m = $out['match'];
	printf( "\nMatched %s on %s: %d requests in %d active minutes; per minute p50 %d, p95 %d, max %d\n", $m['pattern'], $m['field'], $m['requests'], $m['active_minutes'], $m['per_minute_p50'], $m['per_minute_p95'], $m['per_minute_max'] );
	foreach ( array( 'routes', 'status', 'methods', 'agents', 'busiest_minutes' ) as $k ) {
		echo "\n", $k, ":\n";
		foreach ( $m[ $k ] as $name => $n ) {
			printf( "  %-60s %d\n", $name, $n );
		}
	}
	echo "\n", $m['suggested_config'], "\n";
}
