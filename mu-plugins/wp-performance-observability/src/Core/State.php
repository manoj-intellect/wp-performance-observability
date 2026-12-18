<?php
/**
 * Runtime monitoring state (enable window, sampling overrides).
 *
 * Stored in one autoloaded option, written only by an administrator
 * (WP-CLI or the dashboard). Reading it adds no query: autoloaded options
 * are loaded by WordPress anyway.
 *
 * @package WPO
 */

namespace WPO\Core;

/**
 * Monitoring window state.
 */
final class State {

	public const OPTION = 'wpo_state';

	/**
	 * Raw state.
	 *
	 * @var array
	 */
	private $data;

	/**
	 * Constructor.
	 *
	 * @param array $data State.
	 */
	public function __construct( array $data ) {
		$this->data = array_merge( self::blank(), $data );
	}

	/**
	 * Empty state.
	 */
	public static function blank(): array {
		return array(
			'enabled'     => false,
			'started_at'  => 0,
			'expires_at'  => 0,
			'rates'       => array(),
			'rum'         => null,
			'rum_enabled' => null,
			'deep'        => null,
			'db_detailed' => null,
			'label'       => '',
			'updated_by'  => '',
			'updated_at'  => 0,
		);
	}

	/**
	 * Load from the options table (no extra query: autoloaded).
	 */
	public static function load(): self {
		if ( ! function_exists( 'get_option' ) || ( function_exists( 'wp_installing' ) && wp_installing() ) ) {
			return new self( array() );
		}
		$raw = get_option( self::OPTION, array() );
		return new self( is_array( $raw ) ? $raw : array() );
	}

	/**
	 * Persist.
	 */
	public function save(): bool {
		$this->data['updated_at'] = time();
		if ( false === get_option( self::OPTION, false ) ) {
			return add_option( self::OPTION, $this->data, '', true );
		}
		return update_option( self::OPTION, $this->data, true );
	}

	/**
	 * Get a field.
	 *
	 * @param string $k Key.
	 * @return mixed
	 */
	public function get( string $k ) {
		return $this->data[ $k ] ?? null;
	}

	/**
	 * Raw array.
	 */
	public function all(): array {
		return $this->data;
	}

	/**
	 * Open a monitoring window.
	 *
	 * @param float  $hours Window length.
	 * @param array  $opts  rates (class=>rate), rum, rum_enabled, deep, db_detailed, label, by.
	 * @param int    $now   Now.
	 */
	public function enable( float $hours, array $opts = array(), ?int $now = null ): void {
		$now                     = $now ?? time();
		$this->data['enabled']    = true;
		$this->data['started_at'] = $now;
		$this->data['expires_at'] = $now + (int) round( $hours * 3600 );
		foreach ( array( 'rates', 'rum', 'rum_enabled', 'deep', 'db_detailed', 'label' ) as $k ) {
			if ( array_key_exists( $k, $opts ) ) {
				$this->data[ $k ] = $opts[ $k ];
			}
		}
		$this->data['updated_by'] = (string) ( $opts['by'] ?? '' );
	}

	/**
	 * Close the window.
	 *
	 * @param string $by Who.
	 */
	public function disable( string $by = '' ): void {
		$this->data['enabled']    = false;
		$this->data['updated_by'] = $by;
	}

	/**
	 * Compute whether monitoring is active.
	 *
	 * @param Config $config Config.
	 * @param int    $now Now.
	 * @return array{0:bool,1:string,2:int} active, reason, expires_at
	 */
	public function evaluate( Config $config, int $now ): array {
		$auto_expiry = (bool) $config->get( 'monitoring.auto_expiry', true );
		$max_hours   = (float) $config->get( 'monitoring.max_hours', 168 );

		if ( $config->get( 'monitoring.enabled' ) ) {
			$exp = (int) $config->get( 'monitoring.expires_at', 0 );
			if ( $auto_expiry && $exp <= 0 ) {
				return array( false, 'config_enabled_without_expiry', 0 );
			}
			if ( $auto_expiry && $now >= $exp ) {
				return array( false, 'expired', $exp );
			}
			return array( true, 'config', $exp );
		}
		if ( empty( $this->data['enabled'] ) ) {
			return array( false, 'disabled', 0 );
		}
		$exp   = (int) $this->data['expires_at'];
		$start = (int) $this->data['started_at'];
		if ( $auto_expiry ) {
			if ( $exp <= 0 || $now >= $exp ) {
				return array( false, 'expired', $exp );
			}
			// Defensive: never honour a window longer than max_hours.
			if ( $start > 0 && ( $exp - $start ) > (int) ( $max_hours * 3600 ) + 60 ) {
				return array( false, 'window_exceeds_max_hours', $exp );
			}
		}
		return array( true, 'state', $exp );
	}

	/**
	 * Configuration overrides from the state.
	 */
	public function overrides(): array {
		$o = array();
		if ( ! empty( $this->data['rates'] ) && is_array( $this->data['rates'] ) ) {
			foreach ( $this->data['rates'] as $class => $rate ) {
				if ( is_numeric( $rate ) ) {
					$o['sampling']['rates'][ (string) $class ] = max( 0.0, min( 1.0, (float) $rate ) );
				}
			}
		}
		if ( is_numeric( $this->data['rum'] ) ) {
			$o['sampling']['rum'] = max( 0.0, min( 1.0, (float) $this->data['rum'] ) );
		}
		if ( null !== $this->data['rum_enabled'] ) {
			$o['rum']['enabled'] = (bool) $this->data['rum_enabled'];
		}
		if ( is_numeric( $this->data['deep'] ) ) {
			$o['sampling']['deep'] = max( 0.0, min( 1.0, (float) $this->data['deep'] ) );
		}
		if ( is_numeric( $this->data['db_detailed'] ) ) {
			$o['sampling']['database_detailed'] = max( 0.0, min( 1.0, (float) $this->data['db_detailed'] ) );
			if ( (float) $this->data['db_detailed'] > 0 ) {
				$o['database']['mode'] = 'detailed';
			}
		}
		return $o;
	}
}
