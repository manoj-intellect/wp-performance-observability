<?php
/**
 * Configuration manager.
 *
 * @package WPO
 */

namespace WPO\Core;

/**
 * Immutable-ish configuration: defaults < WPO_CONFIG < runtime overrides.
 */
final class Config {

	/**
	 * Merged values.
	 *
	 * @var array
	 */
	private $data;

	/**
	 * Where each top-level override came from (for `wp wpo config list`).
	 *
	 * @var array<string,string>
	 */
	private $sources = array();

	/**
	 * Constructor.
	 *
	 * @param array $data Merged configuration.
	 * @param array $sources Key => source.
	 */
	public function __construct( array $data, array $sources = array() ) {
		$this->data    = $data;
		$this->sources = $sources;
	}

	/**
	 * Load defaults plus WPO_CONFIG.
	 *
	 * @param array|null $override Explicit override (tests); null reads WPO_CONFIG.
	 */
	public static function load( ?array $override = null ): self {
		$defaults = require dirname( __DIR__, 2 ) . '/config/defaults.php';
		$sources  = array();
		if ( null === $override && defined( 'WPO_CONFIG' ) && is_array( WPO_CONFIG ) ) {
			$override = WPO_CONFIG;
		}
		$data = $defaults;
		if ( is_array( $override ) ) {
			$data = self::merge( $defaults, $override );
			foreach ( self::flatten( $override ) as $k => $unused ) {
				$sources[ $k ] = 'WPO_CONFIG';
			}
		}
		if ( defined( 'WPO_LOG_DIR' ) && is_string( WPO_LOG_DIR ) && '' !== WPO_LOG_DIR ) {
			$data['storage']['log_dir'] = WPO_LOG_DIR;
			$sources['storage.log_dir'] = 'WPO_LOG_DIR';
		}
		return new self( $data, $sources );
	}

	/**
	 * Recursive merge: associative arrays merge, lists replace.
	 *
	 * @param array $base Base.
	 * @param array $over Override.
	 */
	public static function merge( array $base, array $over ): array {
		foreach ( $over as $k => $v ) {
			if ( is_array( $v ) && isset( $base[ $k ] ) && is_array( $base[ $k ] ) && self::is_assoc( $v ) && self::is_assoc( $base[ $k ] ) ) {
				$base[ $k ] = self::merge( $base[ $k ], $v );
			} else {
				$base[ $k ] = $v;
			}
		}
		return $base;
	}

	/**
	 * Is an array associative (non-list)?
	 *
	 * @param array $a Array.
	 */
	private static function is_assoc( array $a ): bool {
		if ( array() === $a ) {
			return true;
		}
		return array_keys( $a ) !== range( 0, count( $a ) - 1 );
	}

	/**
	 * Flatten to dot keys (lists are leaves).
	 *
	 * @param array  $a Array.
	 * @param string $prefix Prefix.
	 */
	public static function flatten( array $a, string $prefix = '' ): array {
		$out = array();
		foreach ( $a as $k => $v ) {
			$key = '' === $prefix ? (string) $k : $prefix . '.' . $k;
			if ( is_array( $v ) && self::is_assoc( $v ) && array() !== $v ) {
				$out += self::flatten( $v, $key );
			} else {
				$out[ $key ] = $v;
			}
		}
		return $out;
	}

	/**
	 * Get a value by dot path.
	 *
	 * @param string $path Dot path.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	public function get( string $path, $default = null ) {
		$node = $this->data;
		foreach ( explode( '.', $path ) as $part ) {
			if ( ! is_array( $node ) || ! array_key_exists( $part, $node ) ) {
				return $default;
			}
			$node = $node[ $part ];
		}
		return $node;
	}

	/**
	 * Float getter clamped to [0,1].
	 *
	 * @param string $path Path.
	 */
	public function rate( string $path ): float {
		$v = $this->get( $path, 0 );
		$v = is_numeric( $v ) ? (float) $v : 0.0;
		return max( 0.0, min( 1.0, $v ) );
	}

	/**
	 * Return a copy with runtime overrides applied.
	 *
	 * @param array  $over Overrides.
	 * @param string $source Source label.
	 */
	public function with( array $over, string $source ): self {
		$sources = $this->sources;
		foreach ( self::flatten( $over ) as $k => $unused ) {
			$sources[ $k ] = $source;
		}
		return new self( self::merge( $this->data, $over ), $sources );
	}

	/**
	 * Whole array.
	 */
	public function all(): array {
		return $this->data;
	}

	/**
	 * Sources.
	 */
	public function sources(): array {
		return $this->sources;
	}

	/**
	 * Is a collector enabled by configuration?
	 *
	 * @param string $id Collector id.
	 */
	public function collector_enabled( string $id ): bool {
		return (bool) $this->get( 'collectors.' . $id . '.enabled', false );
	}

	/**
	 * Validate configuration. Returns a list of problems (empty when valid).
	 */
	public function validate(): array {
		$errors = array();
		foreach ( (array) $this->get( 'sampling.rates', array() ) as $class => $rate ) {
			if ( ! is_numeric( $rate ) || $rate < 0 || $rate > 1 ) {
				$errors[] = sprintf( 'sampling.rates.%s must be between 0 and 1', $class );
			}
		}
		foreach ( array( 'sampling.rum', 'sampling.deep', 'sampling.database_detailed', 'sampling.integration_tracking' ) as $k ) {
			$v = $this->get( $k );
			if ( ! is_numeric( $v ) || $v < 0 || $v > 1 ) {
				$errors[] = $k . ' must be between 0 and 1';
			}
		}
		foreach ( array( 'storage.max_file_bytes', 'storage.max_total_bytes', 'storage.retention_days', 'limits.max_record_bytes', 'limits.max_events', 'thresholds.slow_request_ms' ) as $k ) {
			$v = $this->get( $k );
			if ( ! is_numeric( $v ) || $v <= 0 ) {
				$errors[] = $k . ' must be a positive number';
			}
		}
		if ( (int) $this->get( 'storage.max_file_bytes' ) > (int) $this->get( 'storage.max_total_bytes' ) ) {
			$errors[] = 'storage.max_file_bytes must not exceed storage.max_total_bytes';
		}
		if ( ! in_array( $this->get( 'database.mode' ), array( 'basic', 'detailed' ), true ) ) {
			$errors[] = 'database.mode must be basic or detailed';
		}
		$hours = $this->get( 'monitoring.duration_hours' );
		if ( ! is_numeric( $hours ) || $hours <= 0 || $hours > (float) $this->get( 'monitoring.max_hours', 168 ) ) {
			$errors[] = 'monitoring.duration_hours must be > 0 and <= monitoring.max_hours';
		}
		if ( $this->get( 'monitoring.enabled' ) && (int) $this->get( 'monitoring.expires_at' ) <= 0 && $this->get( 'monitoring.auto_expiry' ) ) {
			$errors[] = 'monitoring.enabled=true in WPO_CONFIG requires monitoring.expires_at (unix time) while auto_expiry is on';
		}
		$consent = (string) $this->get( 'rum.consent', 'none' );
		if ( ! preg_match( '/^(none|complianz|cookie:[A-Za-z0-9_\-]+|function:[A-Za-z_][A-Za-z0-9_.]*)$/', $consent ) ) {
			$errors[] = 'rum.consent must be none, complianz, cookie:<name> or function:<name>';
		}
		foreach ( (array) $this->get( 'routes.patterns', array() ) as $i => $p ) {
			if ( ! is_array( $p ) || 2 !== count( $p ) || false === @preg_match( (string) $p[0], '' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$errors[] = 'routes.patterns[' . $i . '] is not a valid [regex, replacement] pair';
			}
		}
		foreach ( (array) $this->get( 'integrations', array() ) as $name => $int ) {
			foreach ( (array) ( $int['match']['path_regex'] ?? array() ) as $re ) {
				if ( false === @preg_match( (string) $re, '' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					$errors[] = 'integrations.' . $name . '.match.path_regex contains an invalid regex';
				}
			}
		}
		return $errors;
	}
}
