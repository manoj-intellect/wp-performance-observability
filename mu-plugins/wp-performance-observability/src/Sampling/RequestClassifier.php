<?php
/**
 * Early request classification (runs at MU-plugin load, before conditional tags exist).
 *
 * @package WPO
 */

namespace WPO\Sampling;

use WPO\Core\Config;
use WPO\Security\Redactor;
use WPO\Support\RouteNormaliser;

/**
 * Classifies a request from server variables only.
 */
final class RequestClassifier {

	/** @var Config */
	private $config;

	/** @var RouteNormaliser */
	private $routes;

	/**
	 * Constructor.
	 *
	 * @param Config $config Config.
	 */
	public function __construct( Config $config ) {
		$this->config = $config;
		$this->routes = new RouteNormaliser( (array) $config->get( 'routes.patterns', array() ), (int) $config->get( 'routes.max_length', 160 ) );
	}

	/**
	 * Route normaliser.
	 */
	public function routes(): RouteNormaliser {
		return $this->routes;
	}

	/**
	 * Classify.
	 *
	 * @param array $server $_SERVER.
	 * @param array $get $_GET.
	 * @param array $post $_POST.
	 * @param array $env Flags: cli, cron, ajax, admin, rest_prefix.
	 * @return array{class:string,method:string,path:string,route:string,action:string,rest_route:string,family:string}
	 */
	public function classify( array $server, array $get, array $post, array $env ): array {
		$method = strtoupper( Redactor::key( $server['REQUEST_METHOD'] ?? 'GET' ) );
		$method = in_array( $method, array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS' ), true ) ? $method : 'OTHER';
		$uri    = is_string( $server['REQUEST_URI'] ?? null ) ? $server['REQUEST_URI'] : '/';
		$path   = Redactor::sanitize_path( $uri, (int) $this->config->get( 'routes.max_length', 160 ) );
		$script = is_string( $server['SCRIPT_NAME'] ?? null ) ? basename( $server['SCRIPT_NAME'] ) : '';
		$out    = array(
			'class'      => 'frontend',
			'method'     => $method,
			'path'       => $path,
			'route'      => $path,
			'action'     => '',
			'rest_route' => '',
			'family'     => '',
		);

		if ( ! empty( $env['cli'] ) ) {
			$out['class'] = 'cli';
			$out['route'] = 'cli';
			$out['path']  = 'cli';
			return $out;
		}
		if ( ! empty( $env['cron'] ) || 'wp-cron.php' === $script ) {
			$out['class'] = 'cron';
			$out['route'] = 'wp-cron';
			return $out;
		}

		$prefix   = '/' . trim( (string) ( $env['rest_prefix'] ?? 'wp-json' ), '/' ) . '/';
		$raw_path = (string) parse_url( 'http://x/' . ltrim( $uri, '/' ), PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		$rest     = null;
		if ( isset( $get['rest_route'] ) && is_string( $get['rest_route'] ) ) {
			$rest = '/' . ltrim( $get['rest_route'], '/' );
		} else {
			$pos = strpos( $raw_path . '/', $prefix );
			if ( false !== $pos ) {
				$rest = '/' . ltrim( substr( $raw_path, $pos + strlen( $prefix ) - 1 ), '/' );
			}
		}
		if ( null !== $rest ) {
			$norm               = RouteNormaliser::rest_raw( $rest );
			$out['rest_route']  = $norm;
			$out['route']       = 'rest:' . $norm;
			$ns                 = (string) $this->config->get( 'rum.endpoint_namespace', 'wpo/v1' );
			if ( 0 === strpos( ltrim( $rest, '/' ), $ns . '/collect' ) ) {
				$out['class'] = 'rum_collect';
			} elseif ( 0 === strpos( $rest, '/wc/store' ) ) {
				$out['class'] = 'wc_store_api';
			} elseif ( preg_match( '#^/(wc|wc-analytics|wc-admin|wc-telemetry)(/|$)#', $rest ) ) {
				$out['class'] = 'wc_rest';
			} else {
				$out['class'] = 'rest';
			}
			return $out;
		}

		if ( isset( $get['wc-ajax'] ) ) {
			$action          = Redactor::key( $get['wc-ajax'] );
			$out['class']    = 'wc_ajax';
			$out['action']   = $action;
			$out['route']    = 'wc-ajax:' . ( '' === $action ? '(none)' : $action );
			$out['family']   = $this->family( $action );
			return $out;
		}

		if ( 'admin-ajax.php' === $script || ! empty( $env['ajax'] ) ) {
			$raw            = $post['action'] ?? ( $get['action'] ?? '' );
			$action         = Redactor::key( $raw );
			$out['action']  = $action;
			$out['route']   = 'ajax:' . ( '' === $action ? '(none)' : $action );
			$out['family']  = $this->family( $action );
			$out['class']   = 'action_scheduler' === $out['family'] ? 'action_scheduler' : 'ajax';
			return $out;
		}
		if ( 'xmlrpc.php' === $script ) {
			$out['class'] = 'xmlrpc';
			$out['route'] = 'xmlrpc';
			return $out;
		}
		if ( 'wp-login.php' === $script ) {
			$out['class'] = 'login';
			$out['route'] = 'wp-login';
			return $out;
		}
		if ( ! empty( $env['admin'] ) || false !== strpos( $raw_path, '/wp-admin/' ) ) {
			$out['class'] = 'admin';
			$page         = isset( $get['page'] ) ? Redactor::key( $get['page'] ) : '';
			$out['route'] = 'admin:' . ( '' !== $script ? basename( $script, '.php' ) : 'index' ) . ( '' !== $page ? '?page=' . $page : '' );
			return $out;
		}

		$out['route'] = $this->routes->path( $path );
		return $out;
	}

	/**
	 * AJAX family from configured patterns ("prefix*" supported).
	 *
	 * @param string $action Action.
	 */
	public function family( string $action ): string {
		if ( '' === $action ) {
			return '';
		}
		foreach ( (array) $this->config->get( 'ajax_families', array() ) as $family => $patterns ) {
			foreach ( (array) $patterns as $p ) {
				$p = strtolower( (string) $p );
				if ( '*' === substr( $p, -1 ) ? 0 === strpos( $action, substr( $p, 0, -1 ) ) : $action === $p ) {
					return (string) $family;
				}
			}
		}
		return 'other';
	}
}
