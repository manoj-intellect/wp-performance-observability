<?php
/**
 * Integration registry.
 *
 * @package WPO
 */

namespace WPO\Integrations;

use WPO\Contracts\IntegrationInterface;
use WPO\Core\Config;

/**
 * Holds integration matchers from configuration and the wpo_register_integrations action.
 */
final class IntegrationRegistry {

	/** @var array<string,IntegrationInterface> */
	private $items = array();

	/**
	 * Build from configuration.
	 *
	 * @param Config $config Config.
	 */
	public static function from_config( Config $config ): self {
		$r = new self();
		foreach ( (array) $config->get( 'integrations', array() ) as $name => $def ) {
			if ( is_array( $def ) && ! empty( $def['enabled'] ) ) {
				$r->add( new RouteIntegration( (string) $name, (array) ( $def['match'] ?? array() ) ) );
			}
		}
		if ( function_exists( 'do_action' ) ) {
			/**
			 * Register extra integrations. Runs at MU-plugin time.
			 *
			 * @param IntegrationRegistry $r
			 */
			do_action( 'wpo_register_integrations', $r );
		}
		return $r;
	}

	/**
	 * Add.
	 *
	 * @param IntegrationInterface $i Integration.
	 */
	public function add( IntegrationInterface $i ): void {
		$this->items[ $i->name() ] = $i;
	}

	/**
	 * All.
	 *
	 * @return array<string,IntegrationInterface>
	 */
	public function all(): array {
		return $this->items;
	}

	/**
	 * First matching integration name.
	 *
	 * @param array $server Server.
	 * @param array $classified Classified.
	 */
	public function match( array $server, array $classified ): string {
		foreach ( $this->items as $name => $i ) {
			try {
				if ( $i->matches( $server, $classified ) ) {
					return $name;
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		return '';
	}

	/**
	 * Signals and confidence of a matched integration.
	 *
	 * @param string $name Name.
	 * @return array{signals:string[],confidence:string}
	 */
	public function detail( string $name ): array {
		$i = $this->items[ $name ] ?? null;
		if ( ! $i instanceof RouteIntegration ) {
			return array( 'signals' => array( 'custom' ), 'confidence' => 'unrated' );
		}
		$signals = $i->signals();
		return array( 'signals' => $signals, 'confidence' => RouteIntegration::confidence( $signals ) );
	}

	/**
	 * Late match by user id.
	 *
	 * @param int $user_id User id.
	 */
	public function match_user( int $user_id ): string {
		foreach ( $this->items as $name => $i ) {
			try {
				if ( true === $i->matches_user( $user_id ) ) {
					return $name;
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		return '';
	}
}
