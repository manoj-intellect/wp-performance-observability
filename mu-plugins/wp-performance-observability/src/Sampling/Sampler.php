<?php
/**
 * Sampling manager.
 *
 * @package WPO
 */

namespace WPO\Sampling;

use WPO\Core\Config;

/**
 * Decides which requests get a full profile.
 */
final class Sampler {

	/** @var Config */
	private $config;

	/** @var callable|null Random source returning [0,1). Injected in tests. */
	private $rng;

	/**
	 * Constructor.
	 *
	 * @param Config        $config Config.
	 * @param callable|null $rng RNG.
	 */
	public function __construct( Config $config, ?callable $rng = null ) {
		$this->config = $config;
		$this->rng    = $rng;
	}

	/**
	 * Random float in [0,1).
	 */
	public function random(): float {
		if ( $this->rng ) {
			return (float) call_user_func( $this->rng );
		}
		return mt_rand( 0, mt_getrandmax() - 1 ) / mt_getrandmax();
	}

	/**
	 * Rate for a request class.
	 *
	 * @param string $class Class.
	 */
	public function rate( string $class ): float {
		$rates = (array) $this->config->get( 'sampling.rates', array() );
		$rate  = $rates[ $class ] ?? ( $rates['other'] ?? 0.0 );
		return is_numeric( $rate ) ? max( 0.0, min( 1.0, (float) $rate ) ) : 0.0;
	}

	/**
	 * Bernoulli trial.
	 *
	 * @param float $rate Probability.
	 */
	public function hit( float $rate ): bool {
		if ( $rate <= 0.0 ) {
			return false;
		}
		if ( $rate >= 1.0 ) {
			return true;
		}
		return $this->random() < $rate;
	}

	/**
	 * Valid force-profile token for this site (HMAC of a daily label with AUTH_KEY and AUTH_SALT).
	 */
	public static function force_token(): string {
		// Constants, not wp_salt(): pluggable.php is not loaded yet when the sampling
		// decision runs at MU-plugin time, and the value must match `wp wpo token`.
		$salt = ( defined( 'AUTH_KEY' ) ? (string) AUTH_KEY : '' ) . ( defined( 'AUTH_SALT' ) ? (string) AUTH_SALT : '' );
		if ( strlen( $salt ) < 32 || false !== strpos( $salt, 'put your unique phrase here' ) ) {
			return ''; // No usable secret: forcing is disabled.
		}
		return substr( hash_hmac( 'sha256', 'wpo-force-profile|' . gmdate( 'Y-m-d' ), $salt ), 0, 24 );
	}

	/**
	 * Is the request carrying a valid force-profile token (?wpo_profile=)?
	 *
	 * @param array $get $_GET.
	 */
	public static function forced( array $get ): bool {
		if ( ! isset( $get['wpo_profile'] ) || ! is_string( $get['wpo_profile'] ) ) {
			return false;
		}
		$token = self::force_token();
		return '' !== $token && hash_equals( $token, $get['wpo_profile'] );
	}
}
