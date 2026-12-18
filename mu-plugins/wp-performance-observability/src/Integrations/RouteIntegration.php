<?php
/**
 * Configurable integration matcher (Odoo and similar external systems).
 *
 * @package WPO
 */

namespace WPO\Integrations;

use WPO\Contracts\IntegrationInterface;

/**
 * Matches by path regex, user-agent substring, header presence or REST user id.
 * The user agent is inspected but never stored.
 */
final class RouteIntegration implements IntegrationInterface {

	/** @var string */
	private $name;

	/** @var array */
	private $match;

	/**
	 * Constructor.
	 *
	 * @param string $name Name.
	 * @param array  $match Match rules.
	 */
	public function __construct( string $name, array $match ) {
		$this->name  = $name;
		$this->match = $match;
	}

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return $this->name;
	}

	/** @var array<string,bool> Signals that matched on this request. */
	private $signals = array();

	/** @var bool Whether the "require" constraints hold for this request. */
	private $allowed = true;

	/**
	 * {@inheritDoc}
	 *
	 * @param array $server $_SERVER.
	 * @param array $classified Classified request.
	 */
	public function matches( array $server, array $classified ): bool {
		$this->signals = array();
		$this->allowed = $this->constraints( $classified );
		if ( ! $this->allowed ) {
			return false;
		}
		$uri = is_string( $server['REQUEST_URI'] ?? null ) ? (string) parse_url( $server['REQUEST_URI'], PHP_URL_PATH ) : ''; // phpcs:ignore
		foreach ( (array) ( $this->match['path_regex'] ?? array() ) as $re ) {
			if ( '' !== (string) $re && @preg_match( (string) $re, $uri ) ) { // phpcs:ignore
				$this->signals['path'] = true;
			}
		}
		$rest = (string) ( $classified['rest_route'] ?? '' );
		foreach ( (array) ( $this->match['rest_route_regex'] ?? array() ) as $re ) {
			if ( '' !== $rest && '' !== (string) $re && @preg_match( (string) $re, $rest ) ) { // phpcs:ignore
				$this->signals['rest_route'] = true;
			}
		}
		$ua = is_string( $server['HTTP_USER_AGENT'] ?? null ) ? strtolower( $server['HTTP_USER_AGENT'] ) : '';
		if ( '' !== $ua ) {
			foreach ( (array) ( $this->match['user_agent_contains'] ?? array() ) as $needle ) {
				if ( '' !== (string) $needle && false !== strpos( $ua, strtolower( (string) $needle ) ) ) {
					$this->signals['user_agent'] = true;
				}
			}
		}
		foreach ( (array) ( $this->match['header_present'] ?? array() ) as $h ) {
			if ( '' !== (string) $h && isset( $server[ (string) $h ] ) ) {
				$this->signals['header'] = true;
			}
		}
		foreach ( (array) ( $this->match['header_equals'] ?? array() ) as $h => $value ) {
			if ( '' !== (string) $value && isset( $server[ $h ] ) && is_string( $server[ $h ] ) && hash_equals( (string) $value, $server[ $h ] ) ) {
				$this->signals['header_value'] = true;
			}
		}
		$ip = self::client_ip( $server, (array) ( $this->match['trusted_proxies'] ?? array() ) );
		if ( '' !== $ip && self::ip_in( $ip, (array) ( $this->match['ip_ranges'] ?? array() ) ) ) {
			$this->signals['source_ip'] = true;
		}
		// Which WooCommerce API key was presented: only the configured tail is compared, nothing is stored.
		$key = is_string( $server['PHP_AUTH_USER'] ?? null ) ? $server['PHP_AUTH_USER'] : '';
		foreach ( (array) ( $this->match['api_key_suffix'] ?? array() ) as $suffix ) {
			if ( strlen( (string) $suffix ) >= 6 && substr( $key, -strlen( (string) $suffix ) ) === (string) $suffix ) {
				$this->signals['api_key'] = true;
			}
		}
		return (bool) $this->signals;
	}

	/**
	 * "require" narrows a match; it never creates one.
	 *
	 * @param array $classified Classified request.
	 */
	private function constraints( array $classified ): bool {
		$req     = (array) ( $this->match['require'] ?? array() );
		$methods = array_map( 'strtoupper', (array) ( $req['methods'] ?? array() ) );
		if ( $methods && ! in_array( (string) ( $classified['method'] ?? '' ), $methods, true ) ) {
			return false;
		}
		$re = (string) ( $req['rest_route_regex'] ?? '' );
		if ( '' !== $re && ! @preg_match( $re, (string) ( $classified['rest_route'] ?? '' ) ) ) { // phpcs:ignore
			return false;
		}
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $user_id User id.
	 */
	public function matches_user( int $user_id ): ?bool {
		$ids = array_map( 'intval', (array) ( $this->match['rest_user_ids'] ?? array() ) );
		if ( ! $ids || ! $this->allowed || $user_id <= 0 || ! in_array( $user_id, $ids, true ) ) {
			return null;
		}
		$this->signals['authenticated_user'] = true;
		return true;
	}

	/**
	 * Signals that matched.
	 *
	 * @return string[]
	 */
	public function signals(): array {
		return array_keys( $this->signals );
	}

	/**
	 * Confidence from the signals: identity or two independent signals are high,
	 * a spoofable client property is medium, a URL pattern alone is low.
	 *
	 * @param string[] $signals Signals.
	 */
	public static function confidence( array $signals ): string {
		if ( array_intersect( $signals, array( 'authenticated_user', 'api_key', 'header_value' ) ) || count( $signals ) > 1 ) {
			return 'high';
		}
		return array_intersect( $signals, array( 'user_agent', 'source_ip', 'header' ) ) ? 'medium' : 'low';
	}

	/**
	 * Client address. Forwarding headers count only when the peer is a trusted proxy.
	 *
	 * @param array $server Server.
	 * @param array $trusted CIDR list.
	 */
	public static function client_ip( array $server, array $trusted ): string {
		$ip = is_string( $server['REMOTE_ADDR'] ?? null ) ? $server['REMOTE_ADDR'] : '';
		if ( ! $trusted || ! self::ip_in( $ip, $trusted ) ) {
			return $ip;
		}
		if ( ! empty( $server['HTTP_CF_CONNECTING_IP'] ) ) {
			return trim( (string) $server['HTTP_CF_CONNECTING_IP'] );
		}
		$chain = array_reverse( array_map( 'trim', explode( ',', (string) ( $server['HTTP_X_FORWARDED_FOR'] ?? '' ) ) ) );
		foreach ( $chain as $hop ) {
			if ( '' !== $hop && ! self::ip_in( $hop, $trusted ) ) {
				return $hop;
			}
		}
		return $ip;
	}

	/**
	 * Is an address inside any of the addresses or CIDR ranges (IPv4 and IPv6)?
	 *
	 * @param string $ip Address.
	 * @param array  $ranges Ranges.
	 */
	public static function ip_in( string $ip, array $ranges ): bool {
		$a = @inet_pton( $ip ); // phpcs:ignore
		if ( false === $a ) {
			return false;
		}
		foreach ( $ranges as $range ) {
			list( $net, $bits ) = array_pad( explode( '/', (string) $range, 2 ), 2, null );
			$b                  = @inet_pton( $net ); // phpcs:ignore
			if ( false === $b || strlen( $a ) !== strlen( $b ) ) {
				continue;
			}
			$bits  = null === $bits ? 8 * strlen( $a ) : max( 0, min( 8 * strlen( $a ), (int) $bits ) );
			$bytes = intdiv( $bits, 8 );
			if ( substr( $a, 0, $bytes ) !== substr( $b, 0, $bytes ) ) {
				continue;
			}
			$rest = $bits % 8;
			if ( 0 === $rest || ( ord( $a[ $bytes ] ) >> ( 8 - $rest ) ) === ( ord( $b[ $bytes ] ) >> ( 8 - $rest ) ) ) {
				return true;
			}
		}
		return false;
	}
}
