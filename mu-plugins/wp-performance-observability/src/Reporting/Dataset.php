<?php
/**
 * Aggregates log records into distributions (one streaming pass per stream).
 *
 * Population statistics use only fully sampled records (kind=full), weighted
 * by 1/sample_rate. Summary-only and forced records are counted separately
 * and never mixed into percentiles, because they are not random samples.
 *
 * @package WPO
 */

namespace WPO\Reporting;

/**
 * Dataset.
 */
final class Dataset {

	use ExtendedData;

	/** @var int */
	public $cap;

	/** @var int Reservoir size for per-route and per-group distributions (bounds memory on large windows). */
	public $group_cap;

	/** @var float */
	public $slow_ms;

	/** @var array Request aggregates. */
	public $req = array();

	/** @var array Other aggregates. */
	public $agg = array();

	/** @var array Counters. */
	public $count = array();

	/** @var array<string,bool> */
	private $seen_nid = array();

	/**
	 * Constructor.
	 *
	 * @param int   $cap Reservoir size.
	 * @param float $slow_ms Slow threshold.
	 */
	public function __construct( int $cap = 20000, float $slow_ms = 1500 ) {
		$this->cap       = $cap;
		$this->group_cap = max( 1000, min( $cap, intdiv( $cap, 10 ) ) );
		$this->slow_ms = $slow_ms;
	}

	/**
	 * Get or create a distribution.
	 *
	 * @param array  $bucket Bucket (by reference).
	 * @param string $k Key.
	 */
	private function d( &$bucket, string $k, ?int $cap = null ): Distribution {
		if ( ! is_array( $bucket ) ) {
			$bucket = array();
		}
		if ( ! isset( $bucket[ $k ] ) ) {
			$bucket[ $k ] = new Distribution( $cap ?? $this->cap );
		}
		return $bucket[ $k ];
	}

	/**
	 * Increment a counter.
	 *
	 * @param string $path Dot path.
	 * @param float  $by Amount.
	 */
	public function inc( string $path, float $by = 1.0 ): void {
		$parts = explode( '.', $path );
		$last  = array_pop( $parts );
		$ref   = &$this->count;
		foreach ( $parts as $p ) {
			if ( ! isset( $ref[ $p ] ) || ! is_array( $ref[ $p ] ) ) {
				$ref[ $p ] = array();
			}
			$ref = &$ref[ $p ];
		}
		$ref[ $last ] = ( isset( $ref[ $last ] ) && is_numeric( $ref[ $last ] ) ? $ref[ $last ] : 0 ) + $by;
		unset( $ref );
	}

	/**
	 * Weight of a record.
	 *
	 * @param array $r Record.
	 */
	public static function weight( array $r ): float {
		$sr = isset( $r['sr'] ) && is_numeric( $r['sr'] ) ? (float) $r['sr'] : 1.0;
		return $sr > 0 ? 1.0 / $sr : 1.0;
	}

	/**
	 * Group key used for root-cause analysis.
	 *
	 * @param array $r Record.
	 */
	public static function group( array $r ): string {
		$class = (string) ( $r['class'] ?? 'other' );
		if ( 'frontend' === $class ) {
			return 'page:' . ( '' !== (string) ( $r['pt'] ?? '' ) ? $r['pt'] : 'unknown' );
		}
		if ( in_array( $class, array( 'wc_ajax', 'ajax', 'rest', 'wc_rest', 'wc_store_api' ), true ) ) {
			return 'endpoint:' . (string) ( $r['route'] ?? '' );
		}
		return 'class:' . $class;
	}

	/**
	 * Add metrics to a bucket of distributions.
	 *
	 * @param array $bucket Bucket.
	 * @param array $m metric => value.
	 * @param float $w Weight.
	 */
	private function addm( &$bucket, array $m, float $w, ?int $cap = null ): void {
		if ( ! is_array( $bucket ) ) {
			$bucket = array();
		}
		foreach ( $m as $k => $v ) {
			if ( null !== $v ) {
				$this->d( $bucket, $k, $cap )->add( $v, $w );
			}
		}
	}

	/**
	 * Requests stream.
	 *
	 * @param array $r Record.
	 */
	public function request( array $r ): void {
		$kind  = (string) ( $r['kind'] ?? 'full' );
		$class = (string) ( $r['class'] ?? 'other' );
		$this->inc( 'kinds.' . $kind );
		if ( 'summary' === $kind ) {
			$this->inc( 'summary.' . $class . '.n' );
			$key = $class . '|' . (string) ( $r['route'] ?? '' );
			if ( ! isset( $this->agg['summary'][ $key ] ) ) {
				$this->agg['summary'][ $key ] = array( 'class' => $class, 'route' => (string) ( $r['route'] ?? '' ), 'pt' => (string) ( $r['pt'] ?? '' ), 'n' => 0, 'errors' => 0, 'dur' => new Distribution( $this->cap ) );
			}
			$s = &$this->agg['summary'][ $key ];
			++$s['n'];
			$s['dur']->add( $r['timing']['php_total_ms'] ?? null );
			if ( (int) ( $r['status'] ?? 0 ) >= 500 || isset( $r['error'] ) ) {
				++$s['errors'];
			}
			unset( $s );
			return;
		}
		if ( 'forced' === $kind ) {
			$this->inc( 'forced.' . $class );
			return;
		}
		$this->request_events( $r );
		$w      = self::weight( $r );
		$t      = (array) ( $r['timing'] ?? array() );
		$dur    = $t['php_total_ms'] ?? null;
		$status = (int) ( $r['status'] ?? 0 );
		$err    = $status >= 500 || isset( $r['error'] ) ? 1 : 0;
		$slow   = null !== $dur && (float) $dur >= $this->slow_ms ? 1 : 0;
		$lc     = (array) ( $r['lifecycle'] ?? array() );
		$db     = (array) ( $r['database'] ?? array() );
		$http   = (array) ( $r['http'] ?? array() );
		$wc     = (array) ( $r['woocommerce'] ?? array() );
		$cache  = (array) ( $r['cache'] ?? array() );
		$ov     = (array) ( $r['overhead'] ?? array() );
		$metrics = array(
			'dur'     => $dur,
			'pre'     => $t['pre_bootstrap_ms'] ?? null,
			'unattr'  => $t['unattributed_ms'] ?? null,
			'cpu'     => $r['cpu_ms'] ?? null,
			'mem'     => isset( $r['mem_peak'] ) ? $r['mem_peak'] / 1048576 : null,
			'q'       => $db['queries'] ?? null,
			'dbms'    => $db['time_ms'] ?? null,
			'http'    => $http['ms'] ?? null,
			'httpn'   => $http['count'] ?? null,
			'over'    => $ov['total_ms'] ?? null,
			'overshare' => isset( $ov['share'] ) ? $ov['share'] * 100 : null,
			'plugins' => $r['plugins']['plugins_ms'] ?? ( $lc['plugin_files_ms'] ?? null ),
			'theme'   => $lc['theme_files_ms'] ?? null,
			'render'  => $lc['template_render_ms'] ?? null,
			'loop'    => $wc['loop']['loop_ms'] ?? null,
			'totals'  => $wc['pairs']['calculate_totals']['ms'] ?? null,
			'minicart' => $wc['pairs']['mini_cart']['ms'] ?? null,
			'session' => $wc['pairs']['cart_from_session']['ms'] ?? null,
		);
		foreach ( array( 'class:' . $class, 'route:' . $class . '|' . (string) ( $r['route'] ?? '' ), 'group:' . self::group( $r ) ) as $key ) {
			if ( ! isset( $this->req[ $key ] ) ) {
				$this->req[ $key ] = array( 'n' => 0, 'w' => 0.0, 'err' => 0.0, 'slow' => 0.0, 'class' => $class, 'route' => (string) ( $r['route'] ?? '' ), 'pt' => (string) ( $r['pt'] ?? '' ), 'm' => array(), 'status' => array(), 'sr' => array() );
			}
			$g = &$this->req[ $key ];
			++$g['n'];
			$g['w']    += $w;
			$g['err']  += $err * $w;
			$g['slow'] += $slow * $w;
			$sk         = $status >= 500 ? '5xx' : ( $status >= 400 ? '4xx' : ( $status >= 300 ? '3xx' : '2xx' ) );
			$g['status'][ $sk ] = ( $g['status'][ $sk ] ?? 0 ) + 1;
			$g['sr'][ (string) ( $r['sr'] ?? '' ) ] = true;
			$this->addm( $g['m'], $metrics, $w, 0 === strpos( $key, 'class:' ) ? null : $this->group_cap );
			unset( $g );
		}
		if ( 'frontend' === $class ) {
			$pt = (string) ( $r['pt'] ?? '' );
			$this->addm( $this->agg['page'][ $pt ], array( 'dur' => $dur, 'loop' => $metrics['loop'], 'products' => $wc['loop']['products'] ?? null, 'item' => $wc['loop']['item_avg_ms'] ?? null, 'q' => $metrics['q'], 'mem' => $metrics['mem'] ), $w );
			$this->inc( 'page_n.' . $pt );
			if ( 'product_category' === $pt ) {
				$path = (string) ( $r['route'] ?? $r['path'] ?? '' );
				$this->addm( $this->agg['category'][ $path ], array( 'dur' => $dur, 'loop' => $metrics['loop'], 'products' => $wc['loop']['products'] ?? null, 'item' => $wc['loop']['item_avg_ms'] ?? null, 'filtered' => isset( $wc['loop']['filtered'] ) ? (int) $wc['loop']['filtered'] : null ), $w, $this->group_cap );
			}
			if ( 'GET' === ( $r['method'] ?? '' ) && 'guest' === ( $r['auth'] ?? '' ) ) {
				$this->inc( 'cache.guest_get', $w );
				foreach ( (array) ( $cache['bypass_cookies'] ?? array() ) as $b ) {
					$this->inc( 'cache.bypass.' . $b, $w );
				}
				if ( ! empty( $cache['donotcache'] ) ) {
					$this->inc( 'cache.donotcache', $w );
				}
				if ( empty( $cache['bypass_cookies'] ) && empty( $cache['donotcache'] ) ) {
					$this->inc( 'cache.no_bypass_indicator', $w );
				}
			}
			$this->inc( 'cache.frontend', $w );
		}
		if ( isset( $cache['oc_ratio'] ) ) {
			$this->d( $this->agg['cache'], 'oc_ratio' )->add( $cache['oc_ratio'] * 100, $w );
		}
		if ( isset( $cache['object_cache'] ) ) {
			$this->inc( 'cache.type.' . $cache['object_cache'] );
		}
		if ( isset( $cache['opcache']['hit_rate'] ) ) {
			$this->d( $this->agg['cache'], 'opcache_hit' )->add( $cache['opcache']['hit_rate'] );
		}
		// Time series.
		$ts   = (string) ( $r['ts'] ?? '' );
		$hour = substr( $ts, 0, 13 );
		$min  = substr( $ts, 0, 16 );
		if ( '' !== $hour ) {
			$this->d( $this->agg['hour'], $hour )->add( $dur, $w );
		}
		if ( '' !== $min && in_array( $class, array( 'frontend', 'wc_ajax', 'ajax' ), true ) ) {
			if ( ! isset( $this->agg['minute'][ $min ] ) ) {
				$this->agg['minute'][ $min ] = array( 'w' => 0.0, 'slow' => 0.0, 'sum' => 0.0, 'n' => 0 );
			}
			$this->agg['minute'][ $min ]['w']    += $w;
			$this->agg['minute'][ $min ]['slow'] += $slow * $w;
			$this->agg['minute'][ $min ]['sum']  += (float) $dur;
			++$this->agg['minute'][ $min ]['n'];
		}
		// Completeness.
		foreach ( (array) ( $r['collectors'] ?? array() ) as $id => $st ) {
			$this->inc( 'collectors.' . $id . '.' . $st );
		}
		foreach ( (array) ( $r['other_monitors'] ?? array() ) as $m ) {
			$this->inc( 'other_monitors.' . str_replace( '.', '_', (string) $m ) );
		}
		if ( ! empty( $r['truncated'] ) ) {
			$this->inc( 'truncated' );
		}
		if ( ! empty( $ov['over_budget'] ) ) {
			$this->inc( 'over_budget' );
		}
		if ( isset( $db['unobserved'] ) ) {
			$this->inc( 'db.unobserved', (float) $db['unobserved'] );
			$this->inc( 'db.observed', (float) ( $db['observed'] ?? 0 ) );
		}
		$this->inc( 'db.timing.' . (string) ( $db['timing'] ?? 'none' ) );
		$this->inc( 'auth.' . (string) ( $r['auth'] ?? 'unknown' ) );
		$this->inc( 'end.' . (string) ( $r['end'] ?? 'shutdown' ) );
		$this->inc( 'sr.' . $class . '.' . str_replace( '.', '_', (string) ( $r['sr'] ?? '' ) ) );
		if ( ! empty( $r['deep'] ) ) {
			$this->inc( 'deep' );
		}
	}

	/**
	 * Lifecycle stream.
	 *
	 * @param array $r Record.
	 */
	public function lifecycle( array $r ): void {
		if ( 'full' !== ( $r['mode'] ?? 'full' ) ) {
			return;
		}
		$w     = self::weight( $r );
		$group = self::group( $r );
		foreach ( array( 'all', $group ) as $g ) {
			foreach ( (array) ( $r['stages'] ?? array() ) as $hook => $s ) {
				$this->addm( $this->agg['stage'][ $g ][ $hook ], array( 'incl' => $s['ms'] ?? null, 'excl' => $s['excl_ms'] ?? null, 'count' => $s['count'] ?? null, 'cb' => $s['callbacks'] ?? null, 'q' => $s['queries'] ?? null, 'mem' => isset( $s['mem'] ) ? $s['mem'] / 1024 : null, 'peak' => $s['peak_delta'] ?? null ), $w, 'all' === $g ? null : $this->group_cap );
				if ( ! empty( $s['incomplete'] ) ) {
					$this->inc( 'lifecycle.incomplete' );
				}
				if ( ! empty( $s['exited'] ) && 'all' === $g ) {
					$this->inc( 'lifecycle.exited' );
				}
			}
			foreach ( (array) ( $r['named'] ?? array() ) as $k => $v ) {
				$this->d( $this->agg['named'][ $g ], (string) $k )->add( $v, $w );
			}
			$this->d( $this->agg['named'][ $g ], 'observed_ms' )->add( $r['observed_ms'] ?? null, $w );
			$this->d( $this->agg['named'][ $g ], 'measured_ms' )->add( $r['measured_ms'] ?? null, $w );
		}
		foreach ( (array) ( $r['segments'] ?? array() ) as $seg ) {
			if ( 'between' === ( $seg['kind'] ?? '' ) ) {
				$this->d( $this->agg['segment'], $seg['from'] . ' → ' . $seg['to'] )->add( $seg['ms'] ?? null, $w );
			}
		}
	}

	/**
	 * Plugins stream.
	 *
	 * @param array $r Record.
	 */
	public function plugins( array $r ): void {
		if ( 'full' !== ( $r['mode'] ?? 'full' ) ) {
			return;
		}
		$w     = self::weight( $r );
		$route = (string) ( $r['class'] ?? '' ) . '|' . (string) ( $r['route'] ?? '' );
		$group = self::group( $r );
		$this->inc( 'plugins.requests' );
		foreach ( (array) ( $r['items'] ?? array() ) as $it ) {
			$slug = (string) ( $it['kind'] ?? 'plugin' ) . ':' . (string) ( $it['slug'] ?? '?' );
			$this->addm( $this->agg['plugin'][ $slug ], array( 'ms' => $it['ms'] ?? null, 'mem' => isset( $it['mem'] ) ? $it['mem'] / 1024 : null, 'q' => $it['queries'] ?? null ), $w );
			if ( 0 === strpos( $group, 'endpoint:' ) || 0 === strpos( $group, 'page:' ) ) {
				if ( count( $this->agg['plugin_group'][ $group ] ?? array() ) < 200 ) {
					$this->d( $this->agg['plugin_group'][ $group ], $slug )->add( $it['ms'] ?? null, $w );
				}
			}
		}
		foreach ( (array) ( $r['named'] ?? array() ) as $k => $v ) {
			$this->d( $this->agg['plugin_named'], (string) $k )->add( $v, $w );
		}
		foreach ( (array) ( $r['mu_untimed'] ?? array() ) as $mu ) {
			$this->agg['mu_untimed'][ (string) $mu ] = true;
		}
		unset( $route );
	}

	/**
	 * Hooks stream.
	 *
	 * @param array $r Record.
	 */
	public function hooks( array $r ): void {
		if ( 'full' !== ( $r['mode'] ?? 'full' ) ) { // Forced (token) profiles are excluded from statistics, like summaries.
			return;
		}
		$w = self::weight( $r );
		foreach ( (array) ( $r['hooks'] ?? array() ) as $hook => $s ) {
			$this->addm( $this->agg['hook'][ $hook ], array( 'ms' => $s['ms'] ?? null, 'excl' => $s['excl_ms'] ?? null, 'calls' => $s['count'] ?? null, 'max' => $s['max_ms'] ?? null, 'cb' => $s['callbacks'] ?? null ), $w );
			foreach ( (array) ( $s['owners'] ?? array() ) as $owner => $n ) {
				$cur = $this->agg['inventory'][ $hook ][ $owner ] ?? 0;
				$this->agg['inventory'][ $hook ][ $owner ] = max( $cur, (int) $n );
			}
		}
		foreach ( (array) ( $r['inventory'] ?? array() ) as $hook => $row ) {
			foreach ( (array) ( $row['owners'] ?? array() ) as $owner => $n ) {
				$cur = $this->agg['inventory'][ $hook ][ $owner ] ?? 0;
				$this->agg['inventory'][ $hook ][ $owner ] = max( $cur, (int) $n );
			}
		}
		if ( ! empty( $r['callbacks'] ) ) {
			$this->inc( 'hooks.deep_requests' );
			$this->inc( 'hooks.callbacks_skipped', (float) ( $r['callbacks_skipped'] ?? 0 ) );
			$this->callbacks( $r );
			foreach ( (array) ( $r['owner_ms'] ?? array() ) as $owner => $ms ) {
				$this->d( $this->agg['owner'], (string) $owner )->add( $ms );
			}
		}
	}

	/**
	 * Database stream.
	 *
	 * @param array $r Record.
	 */
	public function database( array $r ): void {
		$this->inc( 'db.detailed_requests' );
		foreach ( (array) ( $r['fingerprints'] ?? array() ) as $f ) {
			$h = (string) ( $f['hash'] ?? '' );
			if ( '' === $h ) {
				continue;
			}
			if ( ! isset( $this->agg['fp'][ $h ] ) ) {
				if ( count( $this->agg['fp'] ?? array() ) >= 5000 ) {
					continue;
				}
				$this->agg['fp'][ $h ] = array( 'component' => $f['component'] ?? '', 'category' => $f['category'] ?? '', 'n1' => 0, 'fp' => $f['fp'] ?? '', 'op' => $f['op'] ?? '', 'tables' => implode( ',', (array) ( $f['tables'] ?? array() ) ), 'caller' => $f['caller'] ?? '', 'count' => 0, 'ms' => 0.0, 'max' => 0.0, 'req' => 0 );
			}
			$a          = &$this->agg['fp'][ $h ];
			$a['count'] += (int) ( $f['count'] ?? 0 );
			$a['ms']    += (float) ( $f['ms'] ?? 0 );
			$a['max']    = max( $a['max'], (float) ( $f['max_ms'] ?? 0 ) );
			++$a['req'];
			$a['n1'] += empty( $f['n_plus_one'] ) ? 0 : 1;
			unset( $a );
		}
		$this->inc( 'db.slow_queries', count( (array) ( $r['slow'] ?? array() ) ) );
		$this->inc( 'db.duplicates', (float) ( $r['duplicates'] ?? 0 ) );
	}

	/**
	 * External HTTP stream.
	 *
	 * @param array $r Record.
	 */
	public function http( array $r ): void {
		foreach ( (array) ( $r['calls'] ?? array() ) as $c ) {
			$k = (string) ( $c['host'] ?? '?' ) . (string) ( $c['endpoint'] ?? '' );
			if ( ! isset( $this->agg['http'][ $k ] ) ) {
				$this->agg['http'][ $k ] = array( 'host' => $c['host'] ?? '?', 'endpoint' => $c['endpoint'] ?? '', 'ms' => new Distribution( $this->cap ), 'n' => 0, 'err' => 0, 'timeouts' => 0, 'short' => 0, 'nonblocking' => 0, 'callers' => array(), 'classes' => array() );
			}
			$a = &$this->agg['http'][ $k ];
			++$a['n'];
			$a['ms']->add( $c['ms'] ?? null );
			if ( 'error' === ( $c['status'] ?? null ) || ( is_int( $c['status'] ?? null ) && $c['status'] >= 500 ) ) {
				++$a['err'];
			}
			if ( ! empty( $c['timed_out'] ) ) {
				++$a['timeouts'];
			}
			if ( ! empty( $c['short_circuit'] ) ) {
				++$a['short'];
			}
			if ( isset( $c['blocking'] ) && ! $c['blocking'] ) {
				++$a['nonblocking'];
			}
			$a['kind']                = (string) ( $c['kind'] ?? ( $a['kind'] ?? '' ) );
			$a['topic']               = (string) ( $c['topic'] ?? ( $a['topic'] ?? '' ) );
			$a['int']                 = (string) ( $c['int'] ?? ( $a['int'] ?? '' ) );
			$caller                   = (string) ( $c['caller'] ?? '' );
			$a['callers'][ $caller ]  = ( $a['callers'][ $caller ] ?? 0 ) + 1;
			$cl                       = (string) ( $r['class'] ?? '' );
			$a['classes'][ $cl ]      = ( $a['classes'][ $cl ] ?? 0 ) + 1;
			unset( $a );
		}
	}

	/**
	 * Errors stream.
	 *
	 * @param array $r Record.
	 */
	public function error( array $r ): void {
		$k = (string) ( $r['component'] ?? 'unknown' ) . '|' . (string) ( $r['type'] ?? '' ) . '|' . md5( (string) ( $r['message'] ?? '' ) );
		if ( ! isset( $this->agg['errors'][ $k ] ) ) {
			$this->agg['errors'][ $k ] = array( 'component' => $r['component'] ?? 'unknown', 'type' => $r['type'] ?? '', 'message' => $r['message'] ?? '', 'file' => $r['file'] ?? '', 'line' => $r['line'] ?? 0, 'n' => 0, 'classes' => array(), 'last' => '' );
		}
		++$this->agg['errors'][ $k ]['n'];
		$cl = (string) ( $r['class'] ?? '' );
		$this->agg['errors'][ $k ]['classes'][ $cl ] = true;
		$this->agg['errors'][ $k ]['last']           = max( $this->agg['errors'][ $k ]['last'], (string) ( $r['ts'] ?? '' ) );
	}

	/**
	 * RUM stream.
	 *
	 * @param array $r Record.
	 */
	public function rum( array $r ): void {
		$nid = (string) ( $r['nid'] ?? '' );
		if ( '' !== $nid ) {
			if ( isset( $this->seen_nid[ $nid ] ) ) {
				$this->inc( 'rum.duplicates' );
				return;
			}
			if ( count( $this->seen_nid ) < 2000000 ) {
				$this->seen_nid[ $nid ] = true;
			}
		}
		$w   = self::weight( $r );
		$res = (array) ( $r['res'] ?? array() );
		$kb  = 0.0;
		foreach ( array( 'js', 'css', 'img', 'font', 'xhr', 'other' ) as $t ) {
			$kb += (float) ( $res[ $t ]['kb'] ?? 0 );
		}
		$m = array(
			'lcp'      => $r['cwv']['lcp'] ?? null,
			'inp'      => $r['cwv']['inp'] ?? null,
			'cls'      => $r['cwv']['cls'] ?? null,
			'fid'      => $r['cwv']['fid'] ?? null,
			'ttfb'     => $r['nav']['ttfb'] ?? null,
			'fcp'      => $r['nav']['fcp'] ?? null,
			'dcl'      => $r['nav']['dcl'] ?? null,
			'load'     => $r['nav']['load'] ?? null,
			'lt_n'     => $r['lt']['n'] ?? null,
			'lt_total' => $r['lt']['total'] ?? null,
			'tbt_est'  => $r['lt']['tbt_est'] ?? null,
			'dom'      => $r['dom'] ?? null,
			'err'      => $r['err'] ?? null,
			'js_n'     => $res['js']['n'] ?? null,
			'css_n'    => $res['css']['n'] ?? null,
			'img_n'    => $res['img']['n'] ?? null,
			'js_kb'    => $res['js']['kb'] ?? null,
			'css_kb'   => $res['css']['kb'] ?? null,
			'img_kb'   => $res['img']['kb'] ?? null,
			'res_kb'   => $res ? $kb : null,
			'slow_res' => $res['slow_n'] ?? null,
			'third'    => $res['third'] ?? null,
		);
		$tier = (string) ( $r['tier'] ?? 'unknown' );
		$dev  = (string) ( $r['dev']['type'] ?? 'unknown' );
		$pt   = (string) ( $r['pt'] ?? '' );
		$net   = (string) ( $r['dev']['ect'] ?? '' );
		$cache = (string) ( $r['cache'] ?? ( isset( $r['corr']['type'] ) && 'direct' === $r['corr']['type'] ? 'uncached' : ( 'cached_response' === ( $r['corr']['type'] ?? '' ) ? 'cached' : 'unknown' ) ) );
		$extra = array(
			'net:' . ( '' !== $net ? $net : 'unknown' ),
			'cache:' . $cache,
			'nav:' . (string) ( $r['nav']['type'] ?? 'unknown' ),
			'os:' . (string) ( $r['dev']['os'] ?? 'unknown' ),
			'br:' . (string) ( $r['dev']['br'] ?? 'unknown' ),
		);
		$m['third_kb'] = $res['third_kb'] ?? null;
		$m['third_ms'] = $res['third_ms'] ?? null;
		foreach ( array_merge( array( 'all', 'tier:' . $tier, 'dev:' . $dev, 'pt:' . $pt, 'tierpt:' . $tier . '|' . $pt, 'devpt:' . $dev . '|' . $pt ), $extra ) as $g ) {
			$this->addm( $this->agg['rum'][ $g ], $m, $w, 'all' === $g ? null : $this->group_cap );
		}
		$this->inc( 'rum.n' );
		$this->inc( 'rum.corr.' . (string) ( $r['corr']['type'] ?? 'uncorrelated' ) );
		$this->inc( 'rum.nav.' . (string) ( $r['nav']['type'] ?? 'unknown' ) );
		$this->inc( 'rum.tier_basis.' . (string) ( $r['tier_basis'] ?? 'none' ) );
		$this->inc( 'rum.vis.' . ( '' !== (string) ( $r['vis'] ?? '' ) ? $r['vis'] : 'unknown' ) );
		if ( isset( $r['cwv']['lcp_el'] ) ) {
			$this->inc( 'rum.lcp_el.' . $r['cwv']['lcp_el'] );
		}
		if ( ! empty( $res['slowest'] ) ) {
			$this->inc( 'rum.slowest.' . $pt . '.' . $res['slowest'] );
		}
		if ( 'direct' === ( $r['corr']['type'] ?? '' ) && isset( $r['corr']['rid'] ) ) {
			$this->agg['rum_rid'][ (string) $r['corr']['rid'] ] = array( 'ttfb' => $m['ttfb'], 'lcp' => $m['lcp'] );
		}
		if ( count( $this->agg['rum_rid'] ?? array() ) > 200000 ) {
			array_shift( $this->agg['rum_rid'] );
		}
	}

	/**
	 * Server metrics stream (snapshots from scripts/collect-server-metrics.sh).
	 *
	 * @param array $r Record.
	 */
	public function server( array $r ): void {
		$min = substr( (string) ( $r['ts'] ?? '' ), 0, 16 );
		if ( '' === $min ) {
			return;
		}
		foreach ( $r as $k => $v ) {
			if ( in_array( $k, array( 'schema', 'stream', 'ts', 'source', 'interval_s', 'cores' ), true ) || ! ( is_int( $v ) || is_float( $v ) ) ) {
				continue;
			}
			$this->agg['server'][ $min ][ $k ] = (float) $v;
			$this->d( $this->agg['server_dist'], (string) $k )->add( $v );
		}
		$this->inc( 'server.samples' );
	}
}
