<?php
/**
 * Strict schema validation for browser beacons. Unknown fields are dropped,
 * numbers are range-checked, strings come from allow-lists.
 *
 * @package WPO
 */

namespace WPO\Rest;

use WPO\Security\Redactor;

/**
 * RUM payload validator.
 */
final class RumValidator {

	public const PAGE_TYPES = array( 'home', 'shop', 'product_category', 'product_tag', 'product_taxonomy', 'product', 'cart', 'checkout', 'order_received', 'account', 'search', '404', 'blog', 'post', 'page', 'singular', 'archive', 'feed', 'other', '' );

	private const NAV_TYPES   = array( 'navigate', 'reload', 'back_forward', 'prerender', 'restore', 'unknown' );
	private const LCP_EL      = array( 'img', 'text', 'video', 'svg', 'other', '' );
	private const DEV_TYPES   = array( 'mobile', 'tablet', 'desktop', 'unknown' );
	private const VW          = array( 'xs', 'sm', 'md', 'lg', 'xl', '' );
	private const ECT         = array( 'slow-2g', '2g', '3g', '4g', '' );
	private const BROWSERS    = array( 'chrome', 'safari', 'firefox', 'samsung', 'edge', 'opera', 'uc', 'other', '' );
	private const VIS         = array( 'visible', 'hidden', 'prerender', '' );
	private const OS          = array( 'android', 'ios', 'windows', 'macos', 'linux', 'chromeos', 'other', '' );
	private const RES_TYPES   = array( 'js', 'css', 'img', 'font', 'xhr', 'other' );
	private const MODES       = array( 'full', 'summary', 'forced' );

	/** @var int */
	private $leaves = 0;

	/** @var int */
	private $max_leaves;

	/**
	 * Constructor.
	 *
	 * @param int $max_metrics Maximum numeric/string leaves.
	 */
	public function __construct( int $max_metrics = 100 ) {
		$this->max_leaves = $max_metrics;
	}

	/**
	 * Validate.
	 *
	 * @param array $p Decoded payload.
	 * @param int   $now Server time.
	 * @return array{ok:bool,error:string,data:array}
	 */
	public function validate( array $p, int $now ): array {
		$this->leaves = 0;
		if ( 1 !== ( $p['v'] ?? null ) ) {
			return $this->err( 'schema_version' );
		}
		$nid = $p['nid'] ?? '';
		if ( ! is_string( $nid ) || ! preg_match( '/^[a-f0-9]{16,32}$/', $nid ) ) {
			return $this->err( 'nid' );
		}
		$sr = $p['sr'] ?? null;
		if ( ! is_numeric( $sr ) || $sr <= 0 || $sr > 1 ) {
			return $this->err( 'sample_rate' );
		}
		$exp = $p['exp'] ?? null;
		if ( ! is_int( $exp ) || $exp <= $now ) {
			return $this->err( 'expired' );
		}
		$out = array(
			'nid' => $nid,
			'sr'  => (float) $sr,
			'pt'  => $this->enum( $p['pt'] ?? '', self::PAGE_TYPES ),
			'path' => Redactor::sanitize_path( is_string( $p['path'] ?? null ) ? substr( $p['path'], 0, 400 ) : '/' ),
			't'   => $this->num( $p['t'] ?? null, 0, 3600000 ),
			'vis' => $this->enum( $p['vis'] ?? '', self::VIS ),
		);
		if ( null === $out['pt'] ) {
			return $this->err( 'page_type' );
		}
		$nav = is_array( $p['nav'] ?? null ) ? $p['nav'] : array();
		$out['nav'] = $this->clean(
			array(
				'type'     => $this->enum( $nav['type'] ?? 'unknown', self::NAV_TYPES ),
				'ttfb'     => $this->num( $nav['ttfb'] ?? null, 0, 300000 ),
				'fcp'      => $this->num( $nav['fcp'] ?? null, 0, 300000 ),
				'dcl'      => $this->num( $nav['dcl'] ?? null, 0, 300000 ),
				'load'     => $this->num( $nav['load'] ?? null, 0, 300000 ),
				'dur'      => $this->num( $nav['dur'] ?? null, 0, 300000 ),
				'dns'      => $this->num( $nav['dns'] ?? null, 0, 60000 ),
				'tcp'      => $this->num( $nav['tcp'] ?? null, 0, 60000 ),
				'req'      => $this->num( $nav['req'] ?? null, 0, 300000 ),
				'transfer' => $this->num( $nav['transfer'] ?? null, 0, 100000000 ),
				'decoded'  => $this->num( $nav['decoded'] ?? null, 0, 100000000 ),
			)
		);
		$cwv        = is_array( $p['cwv'] ?? null ) ? $p['cwv'] : array();
		$out['cwv'] = $this->clean(
			array(
				'lcp'    => $this->num( $cwv['lcp'] ?? null, 0, 300000 ),
				'lcp_el' => $this->enum( $cwv['lcp_el'] ?? '', self::LCP_EL ),
				'lcp_res' => isset( $cwv['lcp_res'] ) ? (bool) $cwv['lcp_res'] : null,
				'cls'    => $this->num( $cwv['cls'] ?? null, 0, 100 ),
				'inp'    => $this->num( $cwv['inp'] ?? null, 0, 300000 ),
				'inp_n'  => $this->int( $cwv['inp_n'] ?? null, 0, 100000 ),
				'fid'    => $this->num( $cwv['fid'] ?? null, 0, 300000 ),
			)
		);
		$lt        = is_array( $p['lt'] ?? null ) ? $p['lt'] : array();
		$out['lt'] = $this->clean(
			array(
				'n'       => $this->int( $lt['n'] ?? null, 0, 100000 ),
				'total'   => $this->num( $lt['total'] ?? null, 0, 3600000 ),
				'max'     => $this->num( $lt['max'] ?? null, 0, 3600000 ),
				'tbt_est' => $this->num( $lt['tbt_est'] ?? null, 0, 3600000 ),
			)
		);
		if ( is_array( $p['res'] ?? null ) ) {
			$res = array();
			foreach ( self::RES_TYPES as $type ) {
				if ( is_array( $p['res'][ $type ] ?? null ) ) {
					$r            = $p['res'][ $type ];
					$res[ $type ] = $this->clean(
						array(
							'n'      => $this->int( $r['n'] ?? null, 0, 10000 ),
							'kb'     => $this->num( $r['kb'] ?? null, 0, 1000000 ),
							'max_ms' => $this->num( $r['max_ms'] ?? null, 0, 300000 ),
							'ms'     => $this->num( $r['ms'] ?? null, 0, 36000000 ),
						)
					);
				}
			}
			$res['slow_n']  = $this->int( $p['res']['slow_n'] ?? null, 0, 10000 );
			$res['slowest'] = $this->enum( $p['res']['slowest'] ?? '', array_merge( self::RES_TYPES, array( '' ) ) );
			$res['third']   = $this->int( $p['res']['third'] ?? null, 0, 10000 );
			$res['third_kb'] = $this->num( $p['res']['third_kb'] ?? null, 0, 1000000 );
			$res['third_ms'] = $this->num( $p['res']['third_ms'] ?? null, 0, 36000000 );
			$out['res']     = $this->clean( $res );
		}
		$out['dom'] = $this->int( $p['dom'] ?? null, 0, 1000000 );
		$out['err'] = $this->int( $p['err'] ?? null, 0, 10000 );
		$dev        = is_array( $p['dev'] ?? null ) ? $p['dev'] : array();
		$out['dev'] = $this->clean(
			array(
				'type'  => $this->enum( $dev['type'] ?? 'unknown', self::DEV_TYPES ),
				'vw'    => $this->enum( $dev['vw'] ?? '', self::VW ),
				'cores' => $this->int( $dev['cores'] ?? null, 1, 256 ),
				'mem'   => $this->num( $dev['mem'] ?? null, 0.125, 1024 ),
				'ect'   => $this->enum( $dev['ect'] ?? '', self::ECT ),
				'save'  => isset( $dev['save'] ) ? (bool) $dev['save'] : null,
				'br'    => $this->enum( $dev['br'] ?? '', self::BROWSERS ),
				'os'    => $this->enum( $dev['os'] ?? '', self::OS ),
			)
		);
		if ( is_array( $p['st'] ?? null ) ) {
			$st  = $p['st'];
			$rid = is_string( $st['rid'] ?? null ) && preg_match( '/^[a-f0-9]{16}$/', $st['rid'] ) ? $st['rid'] : null;
			$ts  = $this->int( $st['ts'] ?? null, 1600000000, 4102444800 );
			if ( null !== $rid && null !== $ts ) {
				$out['st'] = array( 'rid' => $rid, 'ts' => $ts, 'm' => $this->enum( $st['m'] ?? 'full', self::MODES ) ?? 'full' );
			}
		}
		if ( $this->leaves > $this->max_leaves ) {
			return $this->err( 'too_many_metrics' );
		}
		return array( 'ok' => true, 'error' => '', 'data' => $this->clean( $out ) );
	}

	/**
	 * Error result.
	 *
	 * @param string $e Code.
	 */
	private function err( string $e ): array {
		return array( 'ok' => false, 'error' => $e, 'data' => array() );
	}

	/**
	 * Float in range, else null.
	 *
	 * @param mixed $v Value.
	 * @param float $min Min.
	 * @param float $max Max.
	 */
	private function num( $v, float $min, float $max ): ?float {
		if ( null === $v || is_bool( $v ) || ! is_numeric( $v ) ) {
			return null;
		}
		$f = (float) $v;
		if ( ! is_finite( $f ) || $f < $min || $f > $max ) {
			return null;
		}
		++$this->leaves;
		return round( $f, 4 );
	}

	/**
	 * Int in range, else null.
	 *
	 * @param mixed $v Value.
	 * @param int   $min Min.
	 * @param int   $max Max.
	 */
	private function int( $v, int $min, int $max ): ?int {
		$f = $this->num( $v, $min, $max );
		return null === $f ? null : (int) round( $f );
	}

	/**
	 * Enum value or null.
	 *
	 * @param mixed $v Value.
	 * @param array $allowed Allowed.
	 */
	private function enum( $v, array $allowed ): ?string {
		if ( ! is_string( $v ) || ! in_array( $v, $allowed, true ) ) {
			return null;
		}
		if ( '' !== $v ) {
			++$this->leaves;
		}
		return $v;
	}

	/**
	 * Drop nulls and empty arrays.
	 *
	 * @param array $a Array.
	 */
	private function clean( array $a ): array {
		foreach ( $a as $k => $v ) {
			if ( null === $v || array() === $v ) {
				unset( $a[ $k ] );
			}
		}
		return $a;
	}
}
