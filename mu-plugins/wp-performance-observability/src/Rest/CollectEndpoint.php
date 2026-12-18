<?php
/**
 * POST /wp-json/wpo/v1/collect
 *
 * @package WPO
 */

namespace WPO\Rest;

use WPO\Core\Plugin;

/**
 * Collection endpoint.
 */
final class CollectEndpoint {

	/**
	 * Register: early handling for our own path, else the REST route.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public static function register( Plugin $plugin ): void {
		if ( self::is_collect_request( $_SERVER, $_GET, (string) $plugin->config->get( 'rum.endpoint_namespace', 'wpo/v1' ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$early_reject = ! $plugin->active && $plugin->config->get( 'rum.early_reject', true );
			$early_ingest = $plugin->active && $plugin->config->get( 'rum.early_ingest', false );
			if ( $early_reject || $early_ingest ) {
				$r = $early_reject ? array( 'status' => 410, 'reason' => 'inactive' ) : RumIngestor::ingest( $plugin, self::body(), $_SERVER, time() );
				self::respond_early( $r );
				return;
			}
		}
		add_action(
			'rest_api_init',
			static function () use ( $plugin ) {
				register_rest_route(
					trim( (string) $plugin->config->get( 'rum.endpoint_namespace', 'wpo/v1' ), '/' ),
					'/collect',
					array(
						'methods'             => 'POST',
						'permission_callback' => '__return_true', // Anonymous telemetry; see RumIngestor for the defences.
						'callback'            => static function ( $request ) use ( $plugin ) {
							$r = RumIngestor::ingest( $plugin, (string) $request->get_body(), $_SERVER, time() );
							return self::response( $r );
						},
					)
				);
			}
		);
	}

	/**
	 * Is this a POST to the collect route?
	 *
	 * @param array  $server Server.
	 * @param array  $get Get.
	 * @param string $ns Namespace.
	 */
	public static function is_collect_request( array $server, array $get, string $ns ): bool {
		if ( 'POST' !== strtoupper( (string) ( $server['REQUEST_METHOD'] ?? '' ) ) ) {
			return false;
		}
		$route = '/' . trim( $ns, '/' ) . '/collect';
		if ( isset( $get['rest_route'] ) && is_string( $get['rest_route'] ) ) {
			return rtrim( $get['rest_route'], '/' ) === $route;
		}
		$path = (string) parse_url( (string) ( $server['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore
		return '' !== $path && substr( rtrim( $path, '/' ), -strlen( $route ) ) === $route;
	}

	/**
	 * Raw body, bounded.
	 */
	private static function body(): string {
		$fh = @fopen( 'php://input', 'rb' ); // phpcs:ignore
		if ( ! $fh ) {
			return '';
		}
		$b = (string) fread( $fh, 65536 ); // phpcs:ignore
		fclose( $fh ); // phpcs:ignore
		return $b;
	}

	/**
	 * REST response (minimal).
	 *
	 * @param array $r Result.
	 * @return \WP_REST_Response
	 */
	public static function response( array $r ) {
		$res = new \WP_REST_Response( 204 === $r['status'] ? null : array( 'r' => $r['reason'] ), $r['status'] );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	/**
	 * Respond before WordPress loads the rest of the plugins, then exit.
	 *
	 * @param array $r Result.
	 */
	private static function respond_early( array $r ): void {
		if ( ! headers_sent() ) {
			http_response_code( (int) $r['status'] );
			header( 'Cache-Control: no-store' );
			header( 'X-WPO: ' . preg_replace( '/[^a-z_]/', '', (string) $r['reason'] ) );
			if ( 204 !== $r['status'] ) {
				header( 'Content-Type: application/json' );
				echo '{"r":"' . preg_replace( '/[^a-z_]/', '', (string) $r['reason'] ) . '"}'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
		}
		exit;
	}
}
