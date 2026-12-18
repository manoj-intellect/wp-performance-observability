<?php
/**
 * Outgoing HTTP via the WordPress HTTP API.
 *
 * Uses `pre_http_request` (start, or short-circuit) and `http_api_debug`
 * (end). Direct cURL, Guzzle or SDK clients that bypass WP_Http are not seen.
 * Only host, a sanitised path class, method, status, timing and the calling
 * component are recorded. Never headers, bodies, query strings or credentials.
 *
 * @package WPO
 */

namespace WPO\Collectors;

use WPO\Core\Clock;
use WPO\Core\RequestContext;
use WPO\Security\Redactor;

/**
 * HTTP collector.
 */
final class HttpCollector extends AbstractCollector {

	/** @var array<int,array> open requests */
	private $open = array();

	/** @var array<int,array> finished */
	private $calls = array();

	/** @var int */
	private $total = 0;

	/** @var RequestContext|null */
	private $ctx = null;

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'http';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return 'External HTTP (WP HTTP API)';
	}

	/**
	 * Endpoint class from a URL: host + first path segments, identifiers replaced.
	 *
	 * @param string $url URL.
	 * @return array{host:string,endpoint:string,scheme:string}
	 */
	public static function endpoint( string $url ): array {
		$p    = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		$host = strtolower( (string) ( $p['host'] ?? '' ) );
		$path = Redactor::sanitize_path( (string) ( $p['path'] ?? '/' ) );
		$segs = array_slice( array_values( array_filter( explode( '/', $path ), 'strlen' ) ), 0, 3 );
		return array(
			'host'     => '' === $host ? 'unknown' : $host,
			'endpoint' => '/' . implode( '/', $segs ),
			'scheme'   => strtolower( (string) ( $p['scheme'] ?? '' ) ),
		);
	}

	/**
	 * Calling component from a backtrace.
	 */
	private function caller(): string {
		if ( ! $this->s->config->get( 'http.attribute_caller', true ) ) {
			return '';
		}
		$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 25 ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
		foreach ( $trace as $f ) {
			$file = isset( $f['file'] ) ? str_replace( '\\', '/', $f['file'] ) : '';
			if ( '' === $file || false !== strpos( $file, '/wp-includes/' ) || false !== strpos( $file, 'performance-observability' ) ) {
				continue;
			}
			return $this->s->ownership->owner_of_file( $file );
		}
		return 'core';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function start( RequestContext $ctx ): void {
		$this->ctx = $ctx;
		$self      = $this;
		add_filter(
			'pre_http_request',
			static function ( $preempt, $args = array(), $url = '' ) use ( $self ) {
				$self->on_start( $preempt, is_array( $args ) ? $args : array(), (string) $url );
				return $preempt;
			},
			PHP_INT_MAX,
			3
		);
		add_action(
			'http_api_debug',
			static function ( $response, $context = '', $class = '', $args = array(), $url = '' ) use ( $self ) {
				if ( 'response' === $context ) {
					$self->on_end( $response, is_array( $args ) ? $args : array(), (string) $url );
				}
			},
			PHP_INT_MAX,
			5
		);
	}

	/**
	 * Start (or record a short-circuit).
	 *
	 * @param mixed  $preempt Preempt value.
	 * @param array  $args Args.
	 * @param string $url URL.
	 */
	public function on_start( $preempt, array $args, string $url ): void {
		++$this->total;
		$e    = self::endpoint( $url );
		$call = array(
			'host'     => $e['host'],
			'endpoint' => $e['endpoint'],
			'method'   => strtoupper( Redactor::key( $args['method'] ?? 'GET' ) ),
			'timeout'  => isset( $args['timeout'] ) ? (float) $args['timeout'] : null,
			'blocking' => ! isset( $args['blocking'] ) || (bool) $args['blocking'],
			'caller'   => $this->caller(),
			'start'    => Clock::ns(),
			'url_hash' => md5( $url ),
		);
		$headers = isset( $args['headers'] ) && is_array( $args['headers'] ) ? array_change_key_case( $args['headers'] ) : array();
		if ( isset( $headers['x-wc-webhook-topic'] ) ) {
			// An outgoing WooCommerce webhook: the topic is a fixed vocabulary, not data.
			$call['kind']  = 'wc_webhook';
			$call['topic'] = substr( (string) preg_replace( '/[^a-z_.]/', '', strtolower( (string) $headers['x-wc-webhook-topic'] ) ), 0, 40 );
		}
		foreach ( (array) $this->s->config->get( 'integrations', array() ) as $name => $def ) {
			foreach ( (array) ( $def['outgoing_hosts'] ?? array() ) as $h ) {
				if ( '' !== (string) $h && ( $e['host'] === strtolower( (string) $h ) || substr( $e['host'], -strlen( '.' . $h ) ) === strtolower( '.' . $h ) ) ) {
					$call['int'] = (string) $name;
				}
			}
		}
		if ( false !== $preempt ) {
			$call['short_circuit'] = true;
			$call['ms']            = 0.0;
			$call['status']        = is_array( $preempt ) && isset( $preempt['response']['code'] ) ? (int) $preempt['response']['code'] : ( function_exists( 'is_wp_error' ) && is_wp_error( $preempt ) ? 'error' : null );
			unset( $call['start'], $call['url_hash'] );
			$this->push( $call );
			return;
		}
		$this->open[] = $call;
	}

	/**
	 * End.
	 *
	 * @param mixed  $response Response.
	 * @param array  $args Args.
	 * @param string $url URL.
	 */
	public function on_end( $response, array $args, string $url ): void {
		$now  = Clock::ns();
		$hash = md5( $url );
		$idx  = null;
		for ( $i = count( $this->open ) - 1; $i >= 0; $i-- ) {
			if ( $this->open[ $i ]['url_hash'] === $hash ) {
				$idx = $i;
				break;
			}
		}
		if ( null === $idx ) {
			return;
		}
		$call = $this->open[ $idx ];
		array_splice( $this->open, $idx, 1 );
		$call['ms'] = Clock::ms( $now - $call['start'] );
		if ( function_exists( 'is_wp_error' ) && is_wp_error( $response ) ) {
			$msg             = strtolower( (string) $response->get_error_message() );
			$call['status']  = 'error';
			$call['err']     = Redactor::key( $response->get_error_code() );
			$call['timeout'] = $call['timeout'];
			if ( false !== strpos( $msg, 'curl error 28' ) || false !== strpos( $msg, 'timed out' ) || false !== strpos( $msg, 'timeout' ) ) {
				$call['timed_out'] = true;
			}
		} elseif ( is_array( $response ) ) {
			$call['status'] = isset( $response['response']['code'] ) ? (int) $response['response']['code'] : null;
		}
		unset( $call['start'], $call['url_hash'] );
		$this->push( $call );
	}

	/**
	 * Store a finished call (bounded).
	 *
	 * @param array $call Call.
	 */
	private function push( array $call ): void {
		if ( $this->ctx ) {
			$this->ctx->counters['http_n']  = ( $this->ctx->counters['http_n'] ?? 0 ) + 1;
			$this->ctx->counters['http_us'] = ( $this->ctx->counters['http_us'] ?? 0 ) + (int) round( 1000 * (float) ( $call['ms'] ?? 0 ) );
		}
		if ( count( $this->calls ) < (int) $this->s->config->get( 'http.max_calls', 50 ) ) {
			$this->calls[] = $call;
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function collect( RequestContext $ctx ): array {
		foreach ( $this->open as $call ) {
			$call['ms']         = Clock::ms( Clock::ns() - $call['start'] );
			$call['incomplete'] = true;
			unset( $call['start'], $call['url_hash'] );
			$this->push( $call );
		}
		$this->open = array();
		$ms         = 0.0;
		$errors     = 0;
		$timeouts   = 0;
		$hosts      = array();
		foreach ( $this->calls as $c ) {
			$ms += (float) ( $c['ms'] ?? 0 );
			if ( 'error' === ( $c['status'] ?? null ) || ( is_int( $c['status'] ?? null ) && $c['status'] >= 500 ) ) {
				++$errors;
			}
			if ( ! empty( $c['timed_out'] ) ) {
				++$timeouts;
			}
			$hosts[ $c['host'] ] = true;
		}
		$summary = array(
			'count'    => $this->total,
			'ms'       => round( $ms, 3 ),
			'errors'   => $errors,
			'timeouts' => $timeouts,
			'hosts'    => array_slice( array_keys( $hosts ), 0, 10 ),
		);
		if ( ! $this->calls ) {
			return array( 'summary' => $summary );
		}
		return array(
			'summary' => $summary,
			'records' => array( 'external-http' => array( array( 'calls' => $this->calls, 'count' => $this->total, 'ms' => round( $ms, 3 ) ) ) ),
		);
	}
}
