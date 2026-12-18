<?php
/**
 * RUM ingestion shared by the REST route and the optional early path.
 *
 * Origin headers and nonces are not authentication for anonymous telemetry;
 * the defences are: active window, schema, size and metric caps, rate limits,
 * dedupe, and the fact that the data cannot change site behaviour.
 *
 * @package WPO
 */

namespace WPO\Rest;

use WPO\Core\Plugin;
use WPO\Logging\Logger;
use WPO\Security\RateLimiter;
use WPO\Security\Redactor;
use WPO\Support\Device;
use WPO\Support\Json;
use WPO\Support\RouteNormaliser;

/**
 * Ingestor.
 */
final class RumIngestor {

	/**
	 * Ingest one beacon.
	 *
	 * @param Plugin $plugin Plugin.
	 * @param string $body Raw body.
	 * @param array  $server $_SERVER.
	 * @param int    $now Now.
	 * @param RateLimiter|null $limiter Limiter (tests).
	 * @return array{status:int,reason:string}
	 */
	public static function ingest( Plugin $plugin, string $body, array $server, int $now, ?RateLimiter $limiter = null ): array {
		$c = $plugin->config;
		if ( ! $plugin->active ) {
			return array( 'status' => 410, 'reason' => 'inactive' );
		}
		if ( ! $c->get( 'rum.enabled', true ) || ( $c->rate( 'sampling.rum' ) <= 0 && ! $c->get( 'rum.segment_rates' ) ) ) {
			return array( 'status' => 410, 'reason' => 'rum_disabled' );
		}
		$max = (int) $c->get( 'rum.max_body_bytes', 8192 );
		if ( strlen( $body ) > $max || (int) ( $server['CONTENT_LENGTH'] ?? 0 ) > $max ) {
			return array( 'status' => 413, 'reason' => 'too_large' );
		}
		if ( ! self::origin_ok( $server ) ) {
			return array( 'status' => 403, 'reason' => 'origin' );
		}
		$limiter = $limiter ?? new RateLimiter( $c, $plugin->storage );
		$rl      = $limiter->hit( RateLimiter::client_ip( $server ) );
		if ( '' !== $rl ) {
			return array( 'status' => 429, 'reason' => $rl );
		}
		$p = Json::decode( $body );
		if ( null === $p ) {
			return array( 'status' => 400, 'reason' => 'json' );
		}
		$v = ( new RumValidator( (int) $c->get( 'rum.max_metrics', 100 ) ) )->validate( $p, $now );
		if ( ! $v['ok'] ) {
			return array( 'status' => 400, 'reason' => $v['error'] );
		}
		$d = $v['data'];
		if ( true === $limiter->duplicate( $d['nid'] ) ) {
			return array( 'status' => 204, 'reason' => 'duplicate' );
		}
		$tier = Device::tier( $d['dev']['cores'] ?? null, $d['dev']['mem'] ?? null, $d['dev']['ect'] ?? null );
		$routes = new RouteNormaliser( (array) $c->get( 'routes.patterns', array() ) );
		$corr   = array( 'type' => 'uncorrelated' );
		if ( isset( $d['st'] ) ) {
			$age  = $now - (int) $d['st']['ts'] - (int) round( ( $d['t'] ?? 0 ) / 1000 );
			$corr = array(
				'type'  => $age > (int) $c->get( 'rum.cached_age_seconds', 30 ) ? 'cached_response' : 'direct',
				'rid'   => $d['st']['rid'],
				'age_s' => $age,
				'mode'  => $d['st']['m'],
			);
		} else {
			$corr['hint'] = 'no_server_timing';
		}
		$record = array(
			'nid'    => $d['nid'],
			'pt'     => $d['pt'],
			'route'  => $routes->path( $d['path'] ),
			'path'   => $d['path'],
			'sr'     => $d['sr'],
			'tier'   => $tier['tier'],
			'tier_basis' => $tier['basis'],
			'corr'   => $corr,
			// Page-cache status is only known when the response carried our server timing.
			'cache'  => isset( $d['st'] ) ? ( 'direct' === $corr['type'] ? 'uncached' : 'cached' ) : 'unknown',
		);
		unset( $d['nid'], $d['pt'], $d['path'], $d['sr'], $d['st'] );
		$record += $d;
		$logger  = new Logger( $plugin->storage, new Redactor( (array) $c->get( 'privacy.sensitive_fields', array() ) ) );
		if ( ! $logger->write_now( 'browser-rum', $record ) ) {
			return array( 'status' => 503, 'reason' => 'storage' );
		}
		return array( 'status' => 204, 'reason' => 'ok' );
	}

	/**
	 * Origin / fetch-site check (an additional signal, not authentication).
	 *
	 * @param array $server Server.
	 */
	public static function origin_ok( array $server ): bool {
		$site = strtolower( (string) ( $server['HTTP_SEC_FETCH_SITE'] ?? '' ) );
		if ( 'cross-site' === $site ) {
			return false;
		}
		$origin = $server['HTTP_ORIGIN'] ?? '';
		if ( ! is_string( $origin ) || '' === $origin || 'null' === $origin ) {
			return true; // sendBeacon from same origin may omit Origin in some browsers.
		}
		$host = strtolower( (string) parse_url( $origin, PHP_URL_HOST ) ); // phpcs:ignore
		$home = function_exists( 'home_url' ) ? strtolower( (string) parse_url( home_url(), PHP_URL_HOST ) ) : ''; // phpcs:ignore
		$self = strtolower( (string) ( $server['HTTP_HOST'] ?? '' ) );
		$self = preg_replace( '/:\d+$/', '', $self );
		return '' !== $host && ( $host === $home || $host === $self );
	}
}
