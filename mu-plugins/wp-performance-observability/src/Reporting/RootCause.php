<?php
/**
 * Evidence-based bottleneck indicators.
 *
 * Every rule compares medians of measured components with the median request
 * duration of the same group. Thresholds are documented in docs/collectors.md.
 *
 * @package WPO
 */

namespace WPO\Reporting;

/**
 * Root cause classifier (indicators, not diagnoses).
 */
final class RootCause {

	/** @var Dataset */
	private $d;

	/** @var int */
	private $min;

	/**
	 * Constructor.
	 *
	 * @param Dataset $d Data.
	 * @param int     $min Minimum samples.
	 */
	public function __construct( Dataset $d, int $min ) {
		$this->d   = $d;
		$this->min = $min;
	}

	/**
	 * p50 of a metric in a group.
	 *
	 * @param array  $g Group.
	 * @param string $k Metric.
	 */
	private static function p50( array $g, string $k ): ?float {
		return isset( $g['m'][ $k ] ) && $g['m'][ $k ]->n ? (float) $g['m'][ $k ]->percentile( 50 ) : null;
	}

	/**
	 * Confidence from sample size and margin over the threshold.
	 *
	 * @param int   $n Samples.
	 * @param float $ratio Observed / threshold.
	 */
	private function confidence( int $n, float $ratio ): string {
		if ( $n >= 100 && $ratio >= 1.5 ) {
			return 'high';
		}
		if ( $n >= $this->min && $ratio >= 1.0 ) {
			return 'medium';
		}
		return 'low';
	}

	/**
	 * Finding row.
	 *
	 * @param string $indicator Indicator.
	 * @param string $affected Affected.
	 * @param int    $n Samples.
	 * @param string $evidence Evidence.
	 * @param string $confidence Confidence.
	 * @param string $limitations Limitations.
	 * @param string $next Next investigation.
	 * @param string $opportunity Opportunity.
	 * @param string $risk Risk.
	 */
	private static function f( string $indicator, string $affected, int $n, string $evidence, string $confidence, string $limitations, string $next, string $opportunity, string $risk ): array {
		return compact( 'indicator', 'affected', 'n', 'evidence', 'confidence', 'limitations' ) + array(
			'next_investigation' => $next,
			'opportunity'        => $opportunity,
			'risk'               => $risk,
		);
	}

	/**
	 * Stage exclusive p50 for a group.
	 *
	 * @param string $group Group.
	 * @param string $stage Stage.
	 */
	private function stage( string $group, string $stage ): float {
		$m = $this->d->agg['stage'][ $group ][ $stage ]['excl'] ?? null;
		return $m && $m->n ? (float) $m->percentile( 50 ) : 0.0;
	}

	/**
	 * Top plugins for a group.
	 *
	 * @param string $group Group.
	 */
	private function top_plugins( string $group ): string {
		$list = array();
		foreach ( (array) ( $this->d->agg['plugin_group'][ $group ] ?? array() ) as $slug => $dist ) {
			$list[ $slug ] = (float) $dist->percentile( 50 );
		}
		arsort( $list );
		$out = array();
		foreach ( array_slice( $list, 0, 4, true ) as $slug => $ms ) {
			$out[] = $slug . ' ' . round( $ms, 1 ) . ' ms';
		}
		return implode( ', ', $out );
	}

	/**
	 * All findings, strongest first.
	 */
	public function findings(): array {
		$out          = array();
		$insufficient = array();
		foreach ( $this->d->req as $key => $g ) {
			if ( 0 !== strpos( $key, 'group:' ) ) {
				continue;
			}
			$group = substr( $key, 6 );
			if ( $g['n'] < $this->min ) {
				$insufficient[] = $group . ' (n=' . $g['n'] . ')';
				continue;
			}
			$t = self::p50( $g, 'dur' );
			if ( ! $t || $t <= 0 ) {
				continue;
			}
			$cpu  = self::p50( $g, 'cpu' );
			$db   = self::p50( $g, 'dbms' );
			$http = (float) self::p50( $g, 'http' );
			$loop = (float) self::p50( $g, 'loop' );
			$pre  = isset( $g['m']['pre'] ) ? (float) $g['m']['pre']->percentile( 95 ) : 0.0;
			$n    = $g['n'];
			$base = sprintf( 'median request %.0f ms', $t );

			if ( null !== $db && $db / $t >= 0.3 && $db >= 100 ) {
				$out[] = self::f( 'Database bottleneck', $group, $n, sprintf( '%s; median DB time %.0f ms (%.0f%%); median queries %s', $base, $db, 100 * $db / $t, (string) round( (float) self::p50( $g, 'q' ) ) ), $this->confidence( $n, ( $db / $t ) / 0.3 ), 'DB time needs SAVEQUERIES (global or detailed sampling); queries before the MU plugin are unobserved.', 'Run detailed DB sampling (wp wpo enable --db-detailed=10) and review fingerprints and callers in the database section.', 'Index or cache the slowest fingerprints; remove duplicate queries.', 'medium' );
			}
			if ( $http / $t >= 0.25 && $http >= 100 ) {
				$out[] = self::f( 'External HTTP bottleneck', $group, $n, sprintf( '%s; median outgoing HTTP %.0f ms (%.0f%%)', $base, $http, 100 * $http / $t ), $this->confidence( $n, ( $http / $t ) / 0.25 ), 'Only WordPress HTTP API calls are visible.', 'See external_http section for host, endpoint and calling component.', 'Cache responses, move calls to background jobs, add timeouts.', 'medium' );
			}
			$init = (float) self::p50( $g, 'plugins' ) + (float) self::p50( $g, 'theme' ) + $this->stage( $group, 'plugins_loaded' ) + $this->stage( $group, 'after_setup_theme' ) + $this->stage( $group, 'init' ) + $this->stage( $group, 'wp_loaded' );
			if ( $init / $t >= 0.4 && $init >= 200 ) {
				$out[] = self::f( 'Plugin initialisation bottleneck', $group, $n, sprintf( '%s; plugin/theme loading + plugins_loaded/after_setup_theme/init/wp_loaded ≈ %.0f ms (%.0f%%). Top plugin intervals: %s', $base, $init, 100 * $init / $t, $this->top_plugins( $group ) ), $this->confidence( $n, ( $init / $t ) / 0.4 ), 'Loading intervals are estimates; stage times include every callback at the hook. Sum of medians is approximate.', 'Deep hook profiling on staging for init/wp_loaded; compare plugin intervals across routes.', 'Request-specific plugin loading or deferred initialisation (see recommendations).', 'high' );
			}
			if ( $loop / $t >= 0.3 && $loop >= 200 ) {
				$out[] = self::f( 'Product loop bottleneck', $group, $n, sprintf( '%s; median product loop %.0f ms (%.0f%%)', $base, $loop, 100 * $loop / $t ), $this->confidence( $n, ( $loop / $t ) / 0.3 ), 'Loop timing spans woocommerce_before_shop_loop to after_shop_loop and includes everything rendered in it.', 'Deep-profile woocommerce_before/after_shop_loop_item on staging to attribute per-item callbacks.', 'Reduce per-item work (wishlist/compare/quick-view buttons, swatches, price HTML).', 'medium' );
			}
			if ( null !== $cpu && $cpu / $t >= 0.7 && $t >= 500 ) {
				$out[] = self::f( 'PHP execution bottleneck', $group, $n, sprintf( '%s; median CPU %.0f ms (%.0f%% of wall time)', $base, $cpu, 100 * $cpu / $t ), $this->confidence( $n, ( $cpu / $t ) / 0.7 ), 'CPU is measured from MU-plugin load (getrusage delta).', 'Deep hook profiling to find the CPU-heavy callbacks; check OPcache hit rate.', 'Reduce PHP work on this route; check OPcache memory and validation settings.', 'medium' );
			}
			if ( null !== $cpu ) {
				$wait = $t - $cpu - (float) $db - $http;
				if ( $wait / $t >= 0.5 && $t >= 500 ) {
					$out[] = self::f( 'Possible server resource contention', $group, $n, sprintf( '%s; %.0f ms (%.0f%%) is neither CPU, DB nor HTTP time', $base, $wait, 100 * $wait / $t ), 'low', 'Unexplained wall time may be I/O, locks, Redis latency, CPU steal or time not covered by timers (DB time unknown without SAVEQUERIES).', 'Collect server snapshots (scripts/collect-server-metrics.sh) and compare in server_correlation.', 'Depends on the resource found.', 'unknown' );
				}
			}
			if ( $pre >= 250 ) {
				$out[] = self::f( 'Possible server resource contention', $group, $n, sprintf( 'p95 time before the MU plugin loaded: %.0f ms (PHP start-up, wp-config, drop-ins, earlier MU plugins)', $pre ), 'low', 'Derived from REQUEST_TIME_FLOAT; excludes PHP-FPM queue time.', 'Check advanced-cache.php/object-cache.php connect times, earlier MU plugins, OPcache.', 'Load this monitor first (0- prefix) to split the interval.', 'low' );
			}
		}
		$out = array_merge( $out, $this->hooks(), $this->rum(), $this->cache(), $this->integrations() );
		if ( $insufficient ) {
			$out[] = self::f( 'Insufficient evidence', implode( '; ', array_slice( $insufficient, 0, 15 ) ), 0, 'Fewer than ' . $this->min . ' sampled requests.', 'n/a', 'Percentiles on small samples are unstable.', 'Extend the window or raise sampling for these classes.', '', '' );
		}
		$rank = array( 'high' => 0, 'medium' => 1, 'low' => 2, 'n/a' => 3 );
		usort(
			$out,
			static function ( $a, $b ) use ( $rank ) {
				return ( $rank[ $a['confidence'] ] ?? 9 ) <=> ( $rank[ $b['confidence'] ] ?? 9 ) ?: $b['n'] <=> $a['n'];
			}
		);
		return $out;
	}

	/**
	 * Hook findings.
	 */
	private function hooks(): array {
		$out = array();
		foreach ( (array) ( $this->d->agg['hook'] ?? array() ) as $hook => $m ) {
			$d = $m['ms'] ?? null;
			if ( ! $d || $d->n < $this->min ) {
				continue;
			}
			$p75 = (float) $d->percentile( 75 );
			if ( $p75 >= 200 && 'shutdown' !== $hook ) {
				$owners = (array) ( $this->d->agg['inventory'][ $hook ] ?? array() );
				arsort( $owners );
				$out[] = self::f( 'Hook execution bottleneck', $hook, $d->n, sprintf( 'p75 %.0f ms, p95 %.0f ms per request; callbacks by owner: %s', $p75, (float) $d->percentile( 95 ), implode( ', ', array_slice( array_map( static function ( $k, $v ) { return $k . '×' . $v; }, array_keys( $owners ), $owners ), 0, 5 ) ) ), $this->confidence( $d->n, $p75 / 200 ), 'Boundary timing covers all callbacks; ownership counts are not time.', 'Deep-profile this hook on staging (hooks.deep.hooks) to get per-callback time.', 'Conditional hook removal or deferral for the costly callback (separate change).', 'high' );
			}
		}
		return $out;
	}

	/**
	 * Browser findings.
	 */
	private function rum(): array {
		$out = array();
		foreach ( (array) ( $this->d->agg['rum'] ?? array() ) as $g => $m ) {
			if ( 0 === strpos( $g, 'tier:' ) ) {
				$inp = $m['inp'] ?? null;
				$tbt = $m['tbt_est'] ?? null;
				$n   = max( $inp ? $inp->n : 0, $tbt ? $tbt->n : 0 );
				if ( $n < $this->min ) {
					continue;
				}
				$ip = $inp && $inp->n ? (float) $inp->percentile( 75 ) : 0.0;
				$tp = $tbt && $tbt->n ? (float) $tbt->percentile( 75 ) : 0.0;
				if ( $ip > 200 || $tp > 300 ) {
					$out[] = self::f( 'Frontend JavaScript bottleneck', 'device ' . $g, $n, sprintf( 'INP p75 %.0f ms, long-task blocking estimate p75 %.0f ms, JS p50 %s KB', $ip, $tp, isset( $m['js_kb'] ) ? (string) round( (float) $m['js_kb']->percentile( 50 ) ) : '?' ), $this->confidence( $n, max( $ip / 200, $tp / 300 ) ), 'INP and long tasks come from Chromium browsers only; tiers are coarse.', 'Record a performance trace on a throttled low-end device for the worst page type.', 'Defer or remove non-critical scripts (Page Asset Manager rules), reduce third-party JS.', 'medium' );
				}
			}
			if ( 0 === strpos( $g, 'pt:' ) ) {
				$lcp  = $m['lcp'] ?? null;
				$ttfb = $m['ttfb'] ?? null;
				if ( ! $lcp || $lcp->n < $this->min || ! $ttfb ) {
					continue;
				}
				$l = (float) $lcp->percentile( 75 );
				$t = (float) $ttfb->percentile( 75 );
				if ( $l > 2500 && $t < 0.4 * $l ) {
					$out[] = self::f( 'Image or resource loading bottleneck', 'page ' . substr( $g, 3 ), $lcp->n, sprintf( 'LCP p75 %.0f ms with TTFB p75 %.0f ms: most of LCP happens after the first byte', $l, $t ), $this->confidence( $lcp->n, $l / 2500 ), 'LCP element type is coarse (img/text); render-blocking CSS/JS also delays LCP.', 'Check resources section and the LCP element on a throttled device.', 'Preload/prioritise the LCP image, serve smaller images, reduce render-blocking CSS.', 'low' );
				}
				if ( $t > 800 ) {
					$out[] = self::f( 'PHP execution bottleneck', 'page ' . substr( $g, 3 ) . ' (browser TTFB)', $ttfb->n, sprintf( 'Browser TTFB p75 %.0f ms', $t ), $this->confidence( $ttfb->n, $t / 800 ), 'TTFB includes network, CDN, cache misses and PHP time.', 'Compare with server durations for the same page type (slow_pages) and the cache section.', 'Improve cache hit rate for this page type or reduce PHP time.', 'medium' );
				}
			}
		}
		return $out;
	}

	/**
	 * Cache findings.
	 */
	private function cache(): array {
		$out  = array();
		$corr = (array) ( $this->d->count['rum']['corr'] ?? array() );
		$tot  = array_sum( $corr );
		if ( $tot >= $this->min ) {
			$direct = (float) ( $corr['direct'] ?? 0 );
			if ( $direct / $tot >= 0.3 ) {
				$out[] = self::f( 'Cache-related bottleneck', 'frontend page views', (int) $tot, sprintf( '%.0f%% of measured page views were generated by PHP for that view (fresh Server-Timing header)', 100 * $direct / $tot ), $this->confidence( (int) $tot, ( $direct / $tot ) / 0.3 ), 'Pages served from a cache that keeps headers (Varnish) are recognised by age; logged-in and cart users always bypass caches.', 'Review cache bypass indicators in the cache section and the page cache lifespan/preload.', 'Raise cache hit rate (exclusions, cookies, preload).', 'medium' );
			}
		}
		$oc = $this->d->agg['cache']['oc_ratio'] ?? null;
		if ( $oc && $oc->n >= $this->min && (float) $oc->percentile( 50 ) < 80 ) {
			$out[] = self::f( 'Cache-related bottleneck', 'object cache', $oc->n, sprintf( 'median object cache hit ratio %.1f%%', (float) $oc->percentile( 50 ) ), 'medium', 'Ratio counted from MU-plugin load; non-persistent groups count as hits.', 'Check Redis memory/evictions (redis-cli INFO) and OCP diagnostics.', 'Fix evictions or cache-busting keys.', 'low' );
		}
		return $out;
	}

	/**
	 * Integration contention.
	 */
	private function integrations(): array {
		$out = array();
		$fm  = (array) ( $this->d->agg['minute'] ?? array() );
		foreach ( (array) ( $this->d->agg['int'] ?? array() ) as $name => $a ) {
			if ( ! $a['minute'] || ! $fm ) {
				continue;
			}
			$vals = array_values( $a['minute'] );
			sort( $vals );
			$median = $vals[ (int) floor( ( count( $vals ) - 1 ) / 2 ) ];
			$b      = array( 'busy' => array( 0.0, 0.0, 0 ), 'quiet' => array( 0.0, 0.0, 0 ) );
			foreach ( $fm as $m => $f ) {
				$k         = ( $a['minute'][ $m ] ?? 0 ) > max( 1, $median ) ? 'busy' : 'quiet';
				$b[ $k ][0] += $f['w'];
				$b[ $k ][1] += $f['slow'];
				++$b[ $k ][2];
			}
			if ( $b['busy'][2] < 10 || $b['quiet'][2] < 10 ) {
				continue;
			}
			$rb = $b['busy'][1] / max( 1e-9, $b['busy'][0] );
			$rq = $b['quiet'][1] / max( 1e-9, $b['quiet'][0] );
			if ( $rb >= 0.02 && $rb >= 2 * max( $rq, 0.005 ) ) {
				$out[] = self::f( 'Possible integration traffic contention', $name, (int) $b['busy'][2], sprintf( 'slow-request rate %.1f%% in busy %s minutes vs %.1f%% in quiet minutes', 100 * $rb, $name, 100 * $rq ), 'low', 'Time overlap only. Other load at the same time (crons, bots, campaigns) could explain it.', 'Correlate with server CPU/FPM snapshots for the same minutes; check whether the slow requests share the same PHP-FPM pool.', 'Throttle or reschedule integration batches (in the external system).', 'low' );
			}
		}
		return $out;
	}
}
