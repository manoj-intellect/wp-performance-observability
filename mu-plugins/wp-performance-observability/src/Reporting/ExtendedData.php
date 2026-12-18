<?php
/**
 * Aggregation for callbacks, scheduled actions, product loops, integrations and events.
 *
 * @package WPO
 */

namespace WPO\Reporting;

/**
 * Part of Dataset.
 */
trait ExtendedData {

	/** @var array Filters that apply to rows inside a record (callback, plugin, action_hook). */
	public $row_filters = array();

	/** @var array<string,bool> Seen action executions (duplicate records). */
	private $seen_exec = array();

	/** @var array<string,bool> UTC minutes in which something happened, per category. */
	public $events = array();

	/**
	 * Note that something happened in the minute of a timestamp.
	 *
	 * @param string $category Category.
	 * @param string $ts ISO timestamp.
	 */
	private function event( string $category, string $ts ): void {
		if ( '' !== $ts ) {
			$this->events[ $category ][ substr( $ts, 0, 16 ) ] = true;
		}
	}

	/**
	 * Request-level events and memory outliers.
	 *
	 * @param array $r Request record.
	 */
	private function request_events( array $r ): void {
		$ts    = (string) ( $r['ts'] ?? '' );
		$class = (string) ( $r['class'] ?? '' );
		$ms    = (float) ( $r['timing']['php_total_ms'] ?? 0 );
		if ( 'frontend' === $class && $ms >= $this->slow_ms ) {
			$this->event( 'slow_frontend', $ts );
		}
		if ( 'wc_ajax' === $class ) {
			$this->event( 'wc_ajax', $ts );
		}
		if ( 'action_scheduler' === $class || 'cron' === $class ) {
			$this->event( 'scheduled_actions', $ts );
		}
		if ( ! empty( $r['int'] ) ) {
			$this->event( 'integration', $ts );
		}
		if ( ! empty( $r['http']['count'] ) ) {
			$this->event( 'external_http', $ts );
		}
		foreach ( (array) ( $r['cache']['events'] ?? array() ) as $name => $n ) {
			if ( 'product_imported' === $name ) {
				$this->event( 'product_import', $ts );
			} elseif ( preg_match( '/purge|cleared/', (string) $name ) ) {
				$this->event( 'cache_invalidation', $ts );
			}
		}
		$mem = (float) ( $r['mem_peak'] ?? 0 ) / 1048576;
		if ( $mem >= (float) ( $this->row_filters['high_memory_mb'] ?? 200 ) ) {
			$this->agg['heavy'][] = array(
				'rid'    => (string) ( $r['rid'] ?? '' ),
				'ts'     => $ts,
				'class'  => $class,
				'route'  => (string) ( $r['route'] ?? '' ),
				'mem_mb' => round( $mem, 1 ),
				'timing' => (string) ( $r['database']['timing'] ?? '' ),
			);
			if ( count( $this->agg['heavy'] ) > 500 ) {
				usort(
					$this->agg['heavy'],
					static function ( $a, $b ) {
						return $b['mem_mb'] <=> $a['mem_mb'];
					}
				);
				array_splice( $this->agg['heavy'], 200 );
			}
		}
	}

	/**
	 * Per-callback rows of a deep profile.
	 *
	 * @param array $r Hooks record.
	 */
	private function callbacks( array $r ): void {
		$class = (string) ( $r['class'] ?? '' );
		$route = (string) ( $r['route'] ?? '' );
		$f     = $this->row_filters;
		foreach ( (array) $r['callbacks'] as $c ) {
			$owner = (string) ( $c['owner'] ?? '' );
			$label = (string) ( $c['label'] ?? '' );
			if ( ! empty( $f['plugin'] ) && false === stripos( $owner, (string) $f['plugin'] ) ) {
				continue;
			}
			if ( ! empty( $f['hook'] ) && false === strpos( (string) $c['hook'], (string) $f['hook'] ) ) {
				continue;
			}
			if ( ! empty( $f['callback'] ) && false === stripos( $label, (string) $f['callback'] ) ) {
				continue;
			}
			foreach ( array( 'cb' => '', 'cb_ep' => $class . '|' . $route . '|' ) as $bucket => $prefix ) {
				$k = $prefix . $c['hook'] . '|' . $label;
				if ( ! isset( $this->agg[ $bucket ][ $k ] ) ) {
					if ( count( $this->agg[ $bucket ] ?? array() ) >= 2000 ) {
						$this->inc( 'callbacks_not_aggregated' );
						continue;
					}
					$this->agg[ $bucket ][ $k ] = array( 'hook' => $c['hook'], 'label' => $label, 'owner' => $owner, 'priority' => $c['priority'] ?? '', 'endpoint' => $class . ' ' . $route, 'parent' => '', 'ms' => new Distribution( 'cb' === $bucket ? $this->cap : $this->group_cap ), 'excl' => 0.0, 'calls' => 0, 'max_call' => 0.0, 'q' => null, 'db_ms' => null, 'mem' => 0.0, 'http_n' => 0, 'http_ms' => 0.0, 'exited' => 0, 'classes' => array() );
				}
				$a = &$this->agg[ $bucket ][ $k ];
				$a['ms']->add( $c['ms'] ?? null );
				$a['excl']    += (float) ( $c['excl_ms'] ?? $c['ms'] ?? 0 );
				$a['calls']   += (int) ( $c['calls'] ?? 0 );
				$a['max_call'] = max( $a['max_call'], (float) ( $c['max_ms'] ?? 0 ) );
				foreach ( array( 'q' => 'queries', 'db_ms' => 'db_ms' ) as $to => $from ) {
					if ( isset( $c[ $from ] ) ) {
						$a[ $to ] = (float) $a[ $to ] + (float) $c[ $from ];
					}
				}
				$a['mem']              += (float) ( $c['mem'] ?? 0 );
				$a['http_n']           += (int) ( $c['http_n'] ?? 0 );
				$a['http_ms']          += (float) ( $c['http_ms'] ?? 0 );
				$a['exited']           += (int) ( $c['exited'] ?? 0 );
				$a['classes'][ $class ] = true;
				if ( '' === $a['parent'] ) {
					$a['parent'] = (string) ( $c['parent'] ?? '' );
				}
				unset( $a );
			}
			if ( ! isset( $this->agg['owner_cost'][ $owner ] ) ) {
				$this->agg['owner_cost'][ $owner ] = array( 'excl' => 0.0, 'calls' => 0, 'callbacks' => array(), 'requests' => array() );
			}
			$o                                        = &$this->agg['owner_cost'][ $owner ];
			$o['excl']                               += (float) ( $c['excl_ms'] ?? $c['ms'] ?? 0 );
			$o['calls']                              += (int) ( $c['calls'] ?? 0 );
			$o['callbacks'][ $c['hook'] . $label ]    = true;
			$o['requests'][ (string) ( $r['rid'] ?? '' ) ] = true;
			unset( $o );
		}
	}

	/**
	 * Scheduled actions and WP-Cron events.
	 *
	 * Percentiles, minimum and maximum always come from one set of individual
	 * run durations. Records written before 1.1 hold one total per request and
	 * hook: they are a single run only when the count is 1; other totals are
	 * reported as workload, never mixed into the run distribution.
	 *
	 * @param array $r Cron record.
	 */
	public function cron( array $r ): void {
		$f     = $this->row_filters;
		$ts    = (string) ( $r['ts'] ?? '' );
		$w     = self::weight( $r );
		$exact = array_key_exists( 'executions', $r );
		$this->event( 'scheduled_actions', $ts );
		foreach ( (array) ( $r['executions'] ?? array() ) as $x ) {
			$hook = (string) ( $x['hook'] ?? 'unknown' );
			if ( ! empty( $f['action_hook'] ) && false === strpos( $hook, (string) $f['action_hook'] ) ) {
				continue;
			}
			$key = ( $x['id'] ?? '' ) . '|' . ( $x['start'] ?? '' );
			if ( isset( $this->seen_exec[ $key ] ) ) {
				$this->inc( 'actions.duplicates' );
				continue;
			}
			$this->seen_exec[ $key ] = true;
			$a                       = &$this->hook_stats( 'as_action', $hook );
			$a['owner']              = (string) ( $x['owner'] ?? $a['owner'] );
			$a['group']              = (string) ( $x['group'] ?? $a['group'] );
			if ( 'incomplete' === ( $x['status'] ?? '' ) ) {
				++$a['incomplete']; // No completion time: not a duration.
				unset( $a );
				continue;
			}
			$a['ms']->add( $x['ms'] ?? null );
			$a['wait']->add( $x['wait_s'] ?? null );
			++$a['n'];
			$a['est']     += $w;
			$a['total']   += (float) ( $x['ms'] ?? 0 );
			$a['failed']  += 'failed' === ( $x['status'] ?? '' ) ? 1 : 0;
			$a['http_n']  += (int) ( $x['http_n'] ?? 0 );
			$a['http_ms'] += (float) ( $x['http_ms'] ?? 0 );
			if ( isset( $x['db_ms'] ) ) {
				$a['db_ms'] = (float) $a['db_ms'] + (float) $x['db_ms'];
			}
			if ( isset( $x['queries'] ) ) {
				$a['q'] = (float) $a['q'] + (float) $x['queries'];
			}
			$a['mem_max']  = max( $a['mem_max'], (float) ( $x['mem'] ?? 0 ) );
			$a['recurring'] = $a['recurring'] || ! empty( $x['recurring'] );
			$a['runners'][ (string) ( $x['runner'] ?? 'unknown' ) ] = true;
			unset( $a );
			$this->agg['executions'][] = array( 'rid' => (string) ( $r['rid'] ?? '' ) ) + $x;
			if ( count( $this->agg['executions'] ) > 1000 ) {
				$this->trim_executions();
			}
			$start = strtotime( (string) ( $x['start'] ?? '' ) );
			if ( false !== $start && count( $this->agg['exec_iv'] ?? array() ) < 100000 ) {
				$this->agg['exec_iv'][ (string) ( $r['rid'] ?? '' ) ][] = array( $start, $start + (float) ( $x['ms'] ?? 0 ) / 1000 );
			}
		}
		foreach ( array( 'events' => 'cron_event', 'actions' => 'as_action' ) as $key => $bucket ) {
			if ( 'actions' === $key && $exact ) {
				continue; // Individual executions above are the source.
			}
			foreach ( (array) ( $r[ $key ] ?? array() ) as $hook => $s ) {
				if ( ! empty( $f['action_hook'] ) && false === strpos( (string) $hook, (string) $f['action_hook'] ) ) {
					continue;
				}
				$count = (int) ( $s['count'] ?? 1 );
				$runs  = (array) ( $s['runs'] ?? array() );
				if ( ! $runs && 1 === $count ) {
					$runs = array( $s['ms'] ?? null );
				}
				$a = &$this->hook_stats( $bucket, (string) $hook );
				foreach ( $runs as $ms ) {
					$a['ms']->add( $ms );
				}
				if ( ! $runs ) {
					$a['unsampled_runs'] += $count; // Only a multi-run total was stored.
				}
				$a['n']      += $count;
				$a['est']    += $count * $w;
				$a['total']  += (float) ( $s['ms'] ?? 0 );
				$a['failed'] += (int) ( $s['failed'] ?? 0 );
				unset( $a );
			}
		}
		if ( isset( $r['runner_ms'] ) ) {
			$this->d( $this->agg['runner'], 'ms' )->add( $r['runner_ms'], $w );
		}
		$this->inc( 'actions.records_dropped', (float) ( $r['dropped'] ?? 0 ) );
		$this->inc( 'actions.scheduled', (float) ( $r['scheduled'] ?? 0 ) );
	}

	/**
	 * Stats entry for one scheduled hook.
	 *
	 * @param string $bucket Bucket.
	 * @param string $hook Hook.
	 */
	private function &hook_stats( string $bucket, string $hook ): array {
		if ( ! isset( $this->agg[ $bucket ][ $hook ] ) ) {
			$this->agg[ $bucket ][ $hook ] = array( 'n' => 0, 'est' => 0.0, 'total' => 0.0, 'ms' => new Distribution( $this->cap ), 'wait' => new Distribution( $this->group_cap ), 'failed' => 0, 'incomplete' => 0, 'unsampled_runs' => 0, 'owner' => '', 'group' => '', 'db_ms' => null, 'q' => null, 'http_n' => 0, 'http_ms' => 0.0, 'mem_max' => 0.0, 'recurring' => false, 'runners' => array() );
		}
		return $this->agg[ $bucket ][ $hook ];
	}

	/**
	 * Keep the slowest executions.
	 */
	private function trim_executions(): void {
		usort(
			$this->agg['executions'],
			static function ( $a, $b ) {
				return ( $b['ms'] ?? 0 ) <=> ( $a['ms'] ?? 0 );
			}
		);
		array_splice( $this->agg['executions'], 200 );
	}

	/**
	 * WooCommerce stream: product loops.
	 *
	 * @param array $r Record.
	 */
	public function woocommerce( array $r ): void {
		$p = (array) ( $r['product_loops'] ?? array() );
		if ( ! $p || 'full' !== ( $r['mode'] ?? 'full' ) ) {
			return;
		}
		$w    = self::weight( $r );
		$page = (string) ( $r['pt'] ?? '' );
		$page = '' !== $page ? $page : (string) ( $r['class'] ?? 'other' );
		$cat  = 'product_category' === $page ? (string) ( $r['route'] ?? '' ) : '';
		foreach ( (array) ( $p['loops'] ?? array() ) as $l ) {
			$m = array( 'ms' => $l['ms'] ?? null, 'products' => $l['products'] ?? null, 'item' => $l['item_avg_ms'] ?? null, 'item_max' => $l['item_max_ms'] ?? null, 'q' => $l['queries'] ?? null, 'db' => $l['db_ms'] ?? null, 'meta' => $l['meta_queries'] ?? null );
			$this->addm( $this->agg['loop'][ $page . '|' . ( $l['type'] ?? 'main' ) . ( ! empty( $l['depth'] ) ? ' (nested)' : '' ) ], $m, $w, $this->group_cap );
			if ( '' !== $cat ) {
				$this->addm( $this->agg['loop'][ $cat . '|' . ( $l['type'] ?? 'main' ) ], $m, $w, $this->group_cap );
			}
		}
		foreach ( (array) ( $p['segments'] ?? array() ) as $name => $s ) {
			if ( ! empty( $s['n'] ) ) {
				$this->d( $this->agg['loop_segment'], $page . '|' . $name, $this->group_cap )->add( $s['ms'] / $s['n'], $w );
			}
		}
		if ( null !== ( $p['query_ms'] ?? null ) ) {
			$this->d( $this->agg['loop_query'], $page, $this->group_cap )->add( $p['query_ms'], $w );
		}
		$this->inc( 'loops.requests' );
		$this->inc( 'loops.incomplete_loops', (float) ( $p['incomplete_loops'] ?? 0 ) );
		$this->inc( 'loops.incomplete_items', (float) ( $p['incomplete_items'] ?? 0 ) );
		$this->inc( 'loops.dropped', (float) ( $p['dropped_loops'] ?? 0 ) );
	}

	/**
	 * Integrations stream (incoming requests).
	 *
	 * @param array $r Record.
	 */
	public function integration( array $r ): void {
		$name = (string) ( $r['integration'] ?? $r['int'] ?? 'unknown' );
		$sr   = isset( $r['tracking_sr'] ) && $r['tracking_sr'] > 0 ? (float) $r['tracking_sr'] : 1.0;
		$w    = 1 / $sr;
		$ts   = (string) ( $r['ts'] ?? '' );
		if ( ! isset( $this->agg['int'][ $name ] ) ) {
			$this->agg['int'][ $name ] = array( 'n' => 0, 'w' => 0.0, 'err' => 0.0, 'ms' => new Distribution( $this->cap ), 'minute' => array(), 'hour' => array(), 'routes' => array(), 'methods' => array(), 'iv' => array(), 'confidence' => array(), 'endpoint' => array() );
		}
		$this->event( 'integration', $ts );
		$a = &$this->agg['int'][ $name ];
		++$a['n'];
		$a['w'] += $w;
		$a['ms']->add( $r['ms'] ?? null );
		$status = (int) ( $r['status'] ?? 0 );
		if ( $status >= 400 ) {
			$a['err'] += $w;
		}
		$m                     = substr( $ts, 0, 16 );
		$h                     = substr( $ts, 0, 13 );
		$a['minute'][ $m ]     = ( $a['minute'][ $m ] ?? 0 ) + $w;
		$a['hour'][ $h ]       = ( $a['hour'][ $h ] ?? 0 ) + $w;
		$route                 = (string) ( $r['route'] ?? '' );
		$a['routes'][ $route ] = ( $a['routes'][ $route ] ?? 0 ) + $w;
		$meth                  = (string) ( $r['method'] ?? '' );
		$a['methods'][ $meth ] = ( $a['methods'][ $meth ] ?? 0 ) + $w;
		$conf                  = (string) ( $r['confidence'] ?? 'unrated' );
		$a['confidence'][ $conf ] = ( $a['confidence'][ $conf ] ?? 0 ) + 1;
		$ek = $meth . ' ' . $route;
		if ( ! isset( $a['endpoint'][ $ek ] ) && count( $a['endpoint'] ) < 200 ) {
			$a['endpoint'][ $ek ] = array( 'w' => 0.0, 'err' => 0.0, 'total' => 0.0, 'repeat_after_error' => 0, 'last_error' => 0, 'category' => (string) ( $r['category'] ?? 'unknown' ), 'ms' => new Distribution( $this->group_cap ), 'q' => new Distribution( $this->group_cap ), 'db' => new Distribution( $this->group_cap ) );
		}
		$start = strtotime( substr( $ts, 0, 19 ) . ' UTC' );
		if ( isset( $a['endpoint'][ $ek ] ) ) {
			$e           = &$a['endpoint'][ $ek ];
			$e['w']     += $w;
			$e['total'] += (float) ( $r['ms'] ?? 0 ) * $w;
			$e['ms']->add( $r['ms'] ?? null );
			$e['q']->add( $r['queries'] ?? null );
			$e['db']->add( $r['db_ms'] ?? null );
			// The same endpoint again within 5 minutes of a failure: a possible retry.
			if ( $e['last_error'] && false !== $start && $start - $e['last_error'] <= 300 ) {
				++$e['repeat_after_error'];
			}
			if ( $status >= 400 ) {
				++$e['err'];
				$e['last_error'] = (int) $start;
			}
			unset( $e );
		}
		if ( false !== $start && count( $a['iv'] ) < 100000 ) {
			$s0        = $start + ( (float) ( '0.' . substr( $ts, 20, 3 ) ) );
			$a['iv'][] = array( $s0, $s0 + ( (float) ( $r['ms'] ?? 0 ) / 1000 ) );
		}
		unset( $a );
	}
}
