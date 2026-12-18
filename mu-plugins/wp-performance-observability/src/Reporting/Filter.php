<?php
/**
 * Record filters for reports.
 *
 * @package WPO
 */

namespace WPO\Reporting;

/**
 * Filter set built from CLI/dashboard options.
 */
final class Filter {

	public const TYPE_ALIASES = array(
		'ajax'     => array( 'ajax', 'wc_ajax' ),
		'wc-ajax'  => array( 'wc_ajax' ),
		'wc_ajax'  => array( 'wc_ajax' ),
		'rest'     => array( 'rest', 'wc_rest', 'wc_store_api' ),
		'frontend' => array( 'frontend' ),
		'admin'    => array( 'admin' ),
		'cron'     => array( 'cron', 'action_scheduler' ),
		'action_scheduler' => array( 'action_scheduler' ),
	);

	/** @var array */
	public $o;

	/**
	 * Constructor.
	 *
	 * @param array $opts Options: type, page, device, device_tier, endpoint, plugin, hook, integration, cache_status, slow_only, auth.
	 */
	public function __construct( array $opts ) {
		$this->o = $opts;
	}

	/**
	 * Comma list option.
	 *
	 * @param string $k Key.
	 */
	public function values( string $k ): array {
		$v = $this->o[ $k ] ?? '';
		if ( is_array( $v ) ) {
			return $v;
		}
		return '' === (string) $v ? array() : array_map( 'trim', explode( ',', (string) $v ) );
	}

	/**
	 * Classes for --type.
	 */
	public function classes(): array {
		$out = array();
		foreach ( $this->values( 'type' ) as $t ) {
			$out = array_merge( $out, self::TYPE_ALIASES[ $t ] ?? array( $t ) );
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Does a server-side record (any stream with a header) pass?
	 *
	 * @param array $r Record.
	 */
	public function server( array $r ): bool {
		$classes = $this->classes();
		if ( $classes && ! in_array( $r['class'] ?? '', $classes, true ) ) {
			return false;
		}
		$pages = $this->values( 'page' );
		if ( $pages && ! in_array( $r['pt'] ?? '', $pages, true ) ) {
			return false;
		}
		$dev = $this->values( 'device' );
		if ( $dev && ! in_array( $r['dev'] ?? '', $dev, true ) ) {
			return false;
		}
		$rid = (string) ( $this->o['request_id'] ?? '' );
		if ( '' !== $rid && ( $r['rid'] ?? '' ) !== $rid ) {
			return false;
		}
		$ep = (string) ( $this->o['endpoint'] ?? '' );
		if ( '' !== $ep && false === strpos( (string) ( $r['route'] ?? '' ), $ep ) ) {
			return false;
		}
		$int = (string) ( $this->o['integration'] ?? '' );
		if ( '' !== $int && ( $r['int'] ?? '' ) !== $int ) {
			return false;
		}
		$auth = (string) ( $this->o['auth'] ?? '' );
		if ( '' !== $auth && isset( $r['auth'] ) && $r['auth'] !== $auth ) {
			return false;
		}
		$cs = (string) ( $this->o['cache_status'] ?? '' );
		if ( '' !== $cs && isset( $r['cache'] ) ) {
			$bypass = ! empty( $r['cache']['bypass_cookies'] ) || ! empty( $r['cache']['donotcache'] );
			if ( ( 'bypass' === $cs && ! $bypass ) || ( 'no-bypass' === $cs && $bypass ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Does a RUM record pass?
	 *
	 * @param array $r Record.
	 */
	public function rum( array $r ): bool {
		$pages = $this->values( 'page' );
		if ( $pages && ! in_array( $r['pt'] ?? '', $pages, true ) ) {
			return false;
		}
		$dev = $this->values( 'device' );
		if ( $dev && ! in_array( $r['dev']['type'] ?? '', $dev, true ) ) {
			return false;
		}
		$tier = $this->values( 'device_tier' );
		if ( $tier && ! in_array( $r['tier'] ?? '', $tier, true ) ) {
			return false;
		}
		$cs = (string) ( $this->o['cache_status'] ?? '' );
		if ( '' !== $cs ) {
			$type = $r['corr']['type'] ?? 'uncorrelated';
			if ( 'cached' === $cs && 'direct' === $type ) {
				return false;
			}
			if ( 'uncached' === $cs && 'direct' !== $type ) {
				return false;
			}
		}
		return true;
	}
}
