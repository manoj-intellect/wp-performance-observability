<?php
/**
 * Redaction and sanitisation of everything that is logged.
 *
 * @package WPO
 */

namespace WPO\Security;

/**
 * Redactor. Defaults are strict: paths lose query strings, identifiers and
 * anything that looks like an email, a token or a long number.
 */
final class Redactor {

	public const PERSONAL_KEYS = array( 'password', 'passwd', 'pwd', 'pass', 'secret', 'client_secret', 'consumer_key', 'consumer_secret', 'api_key', 'apikey', 'access_token', 'refresh_token', 'token', 'authorization', 'cookie', 'cookies', 'set-cookie', 'session_id', 'sessionid', 'email', 'user_email', 'phone', 'first_name', 'last_name', 'address', 'postcode', 'ip', 'ip_address', 'remote_addr', 'user_agent', 'card', 'card_number', 'cvv', 'cvc' );

	/** @var array<string,bool> */
	private $sensitive = array();

	/** @var string[] Absolute path prefixes to strip. */
	private $roots = array();

	/**
	 * Constructor.
	 *
	 * @param string[] $sensitive_fields Field names to redact.
	 */
	public function __construct( array $sensitive_fields = array() ) {
		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters the field names that are always redacted.
			 *
			 * @param string[] $sensitive_fields
			 */
			$sensitive_fields = (array) apply_filters( 'wpo_sensitive_fields', $sensitive_fields );
		}
		foreach ( $sensitive_fields as $f ) {
			$this->sensitive[ strtolower( (string) $f ) ] = true;
		}
		foreach ( array( 'WP_CONTENT_DIR' => 'wp-content', 'ABSPATH' => '' ) as $const => $label ) {
			if ( defined( $const ) ) {
				$this->roots[ rtrim( str_replace( '\\', '/', (string) constant( $const ) ), '/' ) . '/' ] = '' === $label ? '' : $label . '/';
			}
		}
	}

	/**
	 * Is a field name sensitive (exact or prefix like "password_confirm")?
	 *
	 * @param string $name Name.
	 */
	public function is_sensitive( string $name ): bool {
		$n = strtolower( $name );
		if ( isset( $this->sensitive[ $n ] ) ) {
			return true;
		}
		foreach ( $this->sensitive as $s => $unused ) {
			if ( strlen( $s ) >= 4 && false !== strpos( $n, $s ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Sanitise a URL or URI to a path: no scheme, host, query, fragment or identifiers.
	 *
	 * @param string $uri URI.
	 * @param int    $max Max length.
	 */
	public static function sanitize_path( string $uri, int $max = 160 ): string {
		$path = (string) parse_url( 'http://x' . ( '' !== $uri && '/' !== $uri[0] && false === strpos( $uri, '://' ) ? '/' : '' ) . preg_replace( '#^[a-z][a-z0-9+.\-]*://[^/]*#i', '', $uri ), PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		$path = rawurldecode( $path );
		$path = preg_replace( '/[\x00-\x1F\x7F]/', '', $path );
		$segs = array();
		foreach ( explode( '/', $path ) as $seg ) {
			if ( '' === $seg ) {
				continue;
			}
			if ( '.' === $seg || '..' === $seg ) {
				continue;
			}
			$segs[] = self::sanitize_segment( $seg );
		}
		$out = '/' . implode( '/', $segs );
		if ( '/' !== $out && '/' === substr( $path, -1 ) ) {
			$out .= '/';
		}
		if ( strlen( $out ) > $max ) {
			$out = substr( $out, 0, $max ) . '…';
		}
		return $out;
	}

	/**
	 * Sanitise one path segment.
	 *
	 * @param string $seg Segment.
	 */
	public static function sanitize_segment( string $seg ): string {
		if ( false !== strpos( $seg, '@' ) ) {
			return '{redacted}';
		}
		if ( preg_match( '/^\d+$/', $seg ) ) {
			return '{id}';
		}
		if ( preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $seg ) || preg_match( '/^[0-9a-f]{16,}$/i', $seg ) ) {
			return '{hash}';
		}
		if ( preg_match( '/^[A-Za-z0-9_\-]{24,}$/', $seg ) && preg_match( '/\d/', $seg ) && preg_match( '/[A-Z]/', $seg ) && preg_match( '/[a-z]/', $seg ) ) {
			return '{token}';
		}
		if ( preg_match( '/^(wc_order_|order_|key_)/i', $seg ) ) {
			return '{redacted}';
		}
		if ( strlen( $seg ) > 80 ) {
			return '{long}';
		}
		return preg_replace( '/[^\p{L}\p{N}._~\-+%]/u', '', $seg ) ?? '';
	}

	/**
	 * Path relative to the WordPress root (never absolute).
	 *
	 * @param string $file File.
	 */
	public function relative( string $file ): string {
		$f = str_replace( '\\', '/', $file );
		foreach ( $this->roots as $root => $label ) {
			if ( 0 === strpos( $f, $root ) ) {
				return $label . substr( $f, strlen( $root ) );
			}
		}
		return '' === $f ? '' : '…/' . basename( $f );
	}

	/**
	 * Sanitise an error message: relative paths, no emails, tokens, long numbers or quoted values.
	 *
	 * @param string $msg Message.
	 * @param int    $max Max length.
	 */
	public function message( string $msg, int $max = 300 ): string {
		foreach ( $this->roots as $root => $label ) {
			$msg = str_replace( $root, $label, $msg );
		}
		$msg = preg_replace( '#(?<![\w.])/(?:[\w.\-]+/){2,}[\w.\-]+#', '…/path', $msg );
		$msg = preg_replace( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email]', $msg );
		$msg = preg_replace( "/'[^']{0,200}'/", "'?'", $msg );
		$msg = preg_replace( '/"[^"]{0,200}"/', '"?"', $msg );
		$msg = preg_replace( '/\b\d{6,}\b/', '[num]', $msg );
		$msg = preg_replace( '/\b[A-Za-z0-9_\-]{32,}\b/', '[token]', $msg );
		$msg = preg_replace( '/\s+/', ' ', (string) $msg );
		return function_exists( 'mb_substr' ) ? mb_substr( (string) $msg, 0, $max ) : substr( (string) $msg, 0, $max );
	}

	/**
	 * Names of non-sensitive query parameters (values are never returned).
	 *
	 * @param array $params Params.
	 * @param int   $max Max names.
	 */
	public function param_names( array $params, int $max = 12 ): array {
		$out = array();
		foreach ( array_keys( $params ) as $k ) {
			$k = (string) $k;
			if ( $this->is_sensitive( $k ) || ! preg_match( '/^[A-Za-z0-9_\-\[\]]{1,40}$/', $k ) ) {
				continue;
			}
			$out[] = $k;
			if ( count( $out ) >= $max ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Recursively replace values of sensitive keys (defence against extensions adding data).
	 *
	 * @param array $a Record.
	 * @param int   $depth Depth.
	 */
	public function scrub_keys( array $a, int $depth = 0 ): array {
		if ( $depth > 8 ) {
			return array( 'truncated' => 'depth' );
		}
		foreach ( $a as $k => $v ) {
			if ( is_string( $k ) && self::is_personal_key( $k ) ) {
				$a[ $k ] = '[redacted]';
				continue;
			}
			if ( is_array( $v ) ) {
				$a[ $k ] = $this->scrub_keys( $v, $depth + 1 );
			}
		}
		return $a;
	}

	/**
	 * Record keys that can only hold secrets or personal data. This is a last line
	 * of defence against a custom collector or filter adding such a field; the
	 * built-in collectors never produce them. It is deliberately separate from
	 * privacy.sensitive_fields (request parameter names), which contains generic
	 * words such as "order" and "code".
	 *
	 * @param string $k Key.
	 */
	public static function is_personal_key( string $k ): bool {
		$k = strtolower( $k );
		if ( in_array( $k, self::PERSONAL_KEYS, true ) ) {
			return true;
		}
		return (bool) preg_match( '/(^|_)(password|passwd|secret|email|phone|cookie|token|cvv|cvc|iban|card_number)$/', $k ) || (bool) preg_match( '/^(billing|shipping)_(first_name|last_name|company|address_1|address_2|city|postcode|country|state)$/', $k );
	}

	/**
	 * WordPress-compatible sanitize_key (usable before WordPress functions exist).
	 *
	 * @param mixed $v Value.
	 */
	public static function key( $v ): string {
		if ( ! is_scalar( $v ) ) {
			return '';
		}
		return substr( (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ), 0, 80 );
	}
}
