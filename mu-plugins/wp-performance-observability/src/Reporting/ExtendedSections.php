<?php
/**
 * Report sections for callbacks, product loops, scheduled actions, integrations,
 * browser segments and collector health.
 *
 * @package WPO
 */

namespace WPO\Reporting;

/**
 * Part of ReportBuilder.
 */
trait ExtendedSections {

	/**
	 * Percentile, min and max columns from one distribution, so they are always consistent.
	 *
	 * @param Distribution|null $d Distribution.
	 * @param int               $p Precision.
	 */
	private function stat_cols( ?Distribution $d, int $p = 2 ): array {
		$d = $d && $d->n ? $d : null;
		return array(
			'min_ms' => $d ? self::r( $d->min, $p ) : null,
			'p50_ms' => $d ? self::r( $d->percentile( 50 ), $p ) : null,
			'p75_ms' => $d ? self::r( $d->percentile( 75 ), $p ) : null,
			'p95_ms' => $d ? self::r( $d->percentile( 95 ), $p ) : null,
			'p99_ms' => $d ? self::r( $d->percentile( 99 ), $p ) : null,
			'max_ms' => $d ? self::r( $d->max, $p ) : null,
		);
	}

	private function callback_row( array $a ): array {
		return array(
			'hook'        => $a['hook'],
			'priority'    => $a['priority'],
			'callback'    => $a['label'],
			'owner'       => $a['owner'],
			'requests'    => $a['ms']->n,
			'calls'       => $a['calls'],
			'total_ms'    => self::r( $a['ms']->sum, 1 ),
			'excl_ms'     => self::r( $a['excl'], 1 ),
			'max_call_ms' => self::r( $a['max_call'], 2 ),
			'queries'     => null === $a['q'] ? null : (int) $a['q'],
			'db_ms'       => self::r( $a['db_ms'], 1 ),
			'http_n'      => $a['http_n'],
			'http_ms'     => self::r( $a['http_ms'], 1 ),
			'mem_kb'      => self::r( $a['mem'] / 1024, 0 ),
			'exited'      => $a['exited'],
			'parent'      => $a['parent'],
			'request_types' => implode( ',', array_keys( $a['classes'] ) ),
			'quality'     => $this->q( $a['ms']->n ),
		) + $this->stat_cols( $a['ms'] );
	}

	private const CALLBACK_COLS = array( 'hook', 'priority', 'callback', 'owner', 'requests', 'calls', 'total_ms', 'excl_ms', 'min_ms', 'p50_ms', 'p75_ms', 'p95_ms', 'p99_ms', 'max_ms', 'max_call_ms', 'queries', 'db_ms', 'http_n', 'http_ms', 'mem_kb', 'exited', 'parent', 'request_types', 'quality' );

	private function deep_note(): string {
		return sprintf(
			'Deep-profiled requests: %d. Callback invocations skipped by the per-request budget: %d.',
			(int) ( $this->data->count['hooks']['deep_requests'] ?? 0 ),
			(int) ( $this->data->count['hooks']['callbacks_skipped'] ?? 0 )
		) . ( empty( $this->data->count['hooks']['deep_requests'] ) ? ' No deep data: it needs hooks.deep.enabled, a non-production environment (or hooks.deep.allow_production) and sampling.deep > 0 (wp wpo enable --deep=<rate>) or a wpo_profile token with wpo_deep=1.' : '' );
	}

	private function s_callbacks(): array {
		$rows = array();
		foreach ( (array) ( $this->data->agg['cb'] ?? array() ) as $a ) {
			$rows[] = $this->callback_row( $a );
		}
		return self::section( 'callbacks', self::CALLBACK_COLS, $this->top( $rows, 'total_ms' ), array( 'Percentiles, min and max are the inclusive time per request (all calls of the callback summed). max_call_ms is the longest single call. excl_ms excludes nested timed callbacks. exited = the callback ended the request.', $this->deep_note() ) );
	}

	private function s_callback_endpoints(): array {
		$rows = array();
		foreach ( (array) ( $this->data->agg['cb_ep'] ?? array() ) as $a ) {
			$rows[] = array( 'endpoint' => $a['endpoint'] ) + $this->callback_row( $a );
		}
		return self::section( 'callback_endpoints', array_merge( array( 'endpoint' ), self::CALLBACK_COLS ), $this->top( $rows, 'total_ms' ), array( 'Callback cost per request type and route.', $this->deep_note() ) );
	}

	private function s_unexpected_callbacks(): array {
		$expected = (array) ( $this->opts['expected_contexts'] ?? array() );
		$rows     = array();
		foreach ( (array) ( $this->data->agg['cb_ep'] ?? array() ) as $a ) {
			$class = (string) strtok( $a['endpoint'], ' ' );
			if ( isset( $expected[ $a['owner'] ] ) && ! in_array( $class, (array) $expected[ $a['owner'] ], true ) ) {
				$rows[] = array( 'owner' => $a['owner'], 'callback' => $a['label'], 'hook' => $a['hook'], 'endpoint' => $a['endpoint'], 'requests' => $a['ms']->n, 'total_ms' => self::r( $a['ms']->sum, 1 ) );
			}
		}
		return self::section( 'unexpected_callbacks', array( 'owner', 'callback', 'hook', 'endpoint', 'requests', 'total_ms' ), $this->top( $rows, 'total_ms' ), array( 'Candidates only: the owner ran on a request type outside reporting.expected_contexts. Many plugins legitimately bootstrap everywhere. Nothing is disabled.', $this->deep_note() ) );
	}

	private function s_plugin_cost(): array {
		$rows = array();
		foreach ( (array) ( $this->data->agg['owner_cost'] ?? array() ) as $owner => $o ) {
			$n      = count( $o['requests'] );
			$rows[] = array( 'owner' => $owner, 'requests' => $n, 'callbacks' => count( $o['callbacks'] ), 'calls' => $o['calls'], 'total_excl_ms' => self::r( $o['excl'], 1 ), 'mean_ms_per_request' => $n ? self::r( $o['excl'] / $n, 2 ) : null, 'quality' => $this->q( $n ) );
		}
		return self::section( 'plugin_cost', array( 'owner', 'requests', 'callbacks', 'calls', 'total_excl_ms', 'mean_ms_per_request', 'quality' ), $this->top( $rows, 'total_excl_ms' ), array( 'Cumulative exclusive callback time on the instrumented hooks only, in deep-profiled requests. It is not the whole cost of a plugin (file loading is in plugin_loading).', $this->deep_note() ) );
	}

	private function s_product_loops(): array {
		$rows = array();
		foreach ( (array) ( $this->data->agg['loop'] ?? array() ) as $k => $m ) {
			list( $where, $type ) = array_pad( explode( '|', $k, 2 ), 2, '' );
			$n                    = isset( $m['ms'] ) ? $m['ms']->n : 0;
			$p50                  = static function ( $key, int $p = 1 ) use ( $m ) {
				return isset( $m[ $key ] ) && $m[ $key ]->n ? self::r( $m[ $key ]->percentile( 50 ), $p ) : null;
			};
			$rows[] = array( 'where' => $where, 'loop' => $type, 'n' => $n, 'products_p50' => $p50( 'products', 0 ), 'item_avg_ms' => $p50( 'item', 2 ), 'item_max_ms' => isset( $m['item_max'] ) ? self::r( $m['item_max']->max, 2 ) : null, 'queries_p50' => $p50( 'q', 0 ), 'db_ms_p50' => $p50( 'db' ), 'meta_queries_p50' => $p50( 'meta', 0 ), 'quality' => $this->q( $n ) ) + $this->stat_cols( $m['ms'] ?? null, 1 );
		}
		foreach ( (array) ( $this->data->agg['loop_segment'] ?? array() ) as $k => $d ) {
			list( $where, $part ) = array_pad( explode( '|', $k, 2 ), 2, '' );
			$rows[]               = array( 'where' => $where, 'loop' => 'item segment: ' . $part, 'n' => $d->n, 'quality' => $this->q( $d->n ) ) + $this->stat_cols( $d, 3 );
		}
		foreach ( (array) ( $this->data->agg['loop_query'] ?? array() ) as $where => $d ) {
			$rows[] = array( 'where' => $where, 'loop' => 'product queries (per request)', 'n' => $d->n, 'quality' => $this->q( $d->n ) ) + $this->stat_cols( $d, 1 );
		}
		foreach ( (array) ( $this->data->agg['cb'] ?? array() ) as $a ) {
			if ( preg_match( '/shop_loop|product_loop/', $a['hook'] ) ) {
				$rows[] = array( 'where' => 'component: ' . $a['owner'], 'loop' => $a['label'], 'n' => $a['ms']->n, 'quality' => $this->q( $a['ms']->n ) ) + $this->stat_cols( $a['ms'] );
			}
		}
		$c     = (array) ( $this->data->count['loops'] ?? array() );
		$notes = array(
			'Loop rows: woocommerce_product_loop_start to _end; ms percentiles are per loop. item segment rows: mean time per product between consecutive item hooks. db and meta columns need database detail. component rows need deep profiling.',
			sprintf( 'Requests with loops: %d. Incomplete loops: %d, incomplete items: %d, loops over the per-request cap: %d (none of these are timed).', (int) ( $c['requests'] ?? 0 ), (int) ( $c['incomplete_loops'] ?? 0 ), (int) ( $c['incomplete_items'] ?? 0 ), (int) ( $c['dropped'] ?? 0 ) ),
			'Listings served from page cache, or rendered by templates that fire none of the WooCommerce loop hooks, are not measured.',
		);
		return self::section( 'product_loops', array( 'where', 'loop', 'n', 'products_p50', 'min_ms', 'p50_ms', 'p75_ms', 'p95_ms', 'max_ms', 'item_avg_ms', 'item_max_ms', 'queries_p50', 'db_ms_p50', 'meta_queries_p50', 'quality' ), $rows, $notes );
	}

	private function s_cron(): array {
		$rows = array();
		foreach ( array( 'cron_event' => 'wp-cron', 'as_action' => 'action-scheduler' ) as $bucket => $label ) {
			foreach ( (array) ( $this->data->agg[ $bucket ] ?? array() ) as $hook => $a ) {
				$rows[] = array(
					'kind'       => $label,
					'hook'       => $hook,
					'owner'      => $a['owner'],
					'group'      => $a['group'],
					'runs'       => $a['n'],
					'est_runs'   => (int) round( $a['est'] ),
					'timed_runs' => $a['ms']->n,
					'total_ms'   => self::r( $a['total'], 1 ),
					'wait_p95_s' => $a['wait']->n ? self::r( $a['wait']->percentile( 95 ), 1 ) : null,
					'db_ms'      => self::r( $a['db_ms'], 1 ),
					'queries'    => null === $a['q'] ? null : (int) $a['q'],
					'http_n'     => $a['http_n'],
					'http_ms'    => self::r( $a['http_ms'], 1 ),
					'failed'     => $a['failed'],
					'incomplete' => $a['incomplete'],
					'recurring'  => $a['recurring'] ? 'yes' : '',
					'runners'    => implode( ',', array_keys( $a['runners'] ) ),
					'quality'    => $this->q( $a['ms']->n ),
				) + $this->stat_cols( $a['ms'], 1 );
			}
		}
		$runner = $this->data->agg['runner']['ms'] ?? null;
		$notes  = array(
			'From sampled requests only. runs = observed, est_runs = sum of 1/sample_rate (estimate). Duration columns use individual runs (timed_runs); older records that stored only a multi-run total count toward runs and total_ms but not toward percentiles. Arguments are never read.',
			sprintf( 'Duplicate execution records ignored: %d. Executions over the per-request record limit: %d. Actions scheduled by sampled requests: %d.', (int) ( $this->data->count['actions']['duplicates'] ?? 0 ), (int) ( $this->data->count['actions']['records_dropped'] ?? 0 ), (int) ( $this->data->count['actions']['scheduled'] ?? 0 ) ),
		);
		if ( $runner ) {
			$all = array();
			foreach ( (array) ( $this->data->agg['exec_iv'] ?? array() ) as $iv ) {
				$all[] = array( min( array_column( $iv, 0 ) ), max( array_column( $iv, 1 ) ) );
			}
			$notes[] = sprintf( 'Queue runner (whole batch, not an action): n=%d, p50 %.1f ms, max %.1f ms. Most overlapping sampled runners: %d.', $runner->n, $runner->percentile( 50 ), $runner->max, self::max_concurrency( $all ) );
		}
		return self::section( 'cron', array( 'kind', 'hook', 'owner', 'group', 'runs', 'est_runs', 'timed_runs', 'total_ms', 'min_ms', 'p50_ms', 'p75_ms', 'p95_ms', 'p99_ms', 'max_ms', 'wait_p95_s', 'db_ms', 'queries', 'http_n', 'http_ms', 'failed', 'incomplete', 'recurring', 'runners', 'quality' ), $this->top( $rows, 'total_ms' ), $notes );
	}

	private function s_scheduled_actions(): array {
		$rows = (array) ( $this->data->agg['executions'] ?? array() );
		foreach ( $rows as &$x ) {
			$x['action_id']   = $x['id'] ?? null;
			$x['duration_ms'] = $x['ms'] ?? null;
			$x['parent_rid']  = $x['rid'] ?? '';
		}
		unset( $x );
		return self::section( 'scheduled_actions', array( 'action_id', 'hook', 'group', 'owner', 'status', 'scheduled', 'start', 'end', 'duration_ms', 'wait_s', 'queries', 'db_ms', 'http_n', 'http_ms', 'mem', 'runner', 'parent_rid' ), $this->top( $rows, 'duration_ms' ), array( 'Slowest individual executions seen in sampled requests. Retry attempts are in the action_queue section (Action Scheduler stores them in the database). status incomplete = the request ended inside the action.' ) );
	}

	private function s_action_queue(): array {
		list( $rows, $notes ) = ActionQueue::read( (int) $this->opts['from'], (int) $this->opts['to'] );
		return self::section( 'action_queue', array( 'item', 'hook', 'count', 'detail' ), $rows, $notes );
	}

	private function s_integration_endpoints(): array {
		$rows  = array();
		$want  = (string) ( $this->opts['filters']['integration'] ?? '' );
		foreach ( (array) ( $this->data->agg['int'] ?? array() ) as $name => $a ) {
			if ( '' !== $want && $want !== $name ) {
				continue;
			}
			foreach ( $a['endpoint'] as $endpoint => $e ) {
				$rows[] = array(
					'integration'        => $name,
					'direction'          => 'incoming',
					'endpoint'           => $endpoint,
					'category'           => $e['category'],
					'requests'           => (int) round( $e['w'] ),
					'total_ms'           => self::r( $e['total'], 0 ),
					'queries_p50'        => $e['q']->n ? self::r( $e['q']->percentile( 50 ), 0 ) : null,
					'db_ms_p50'          => $e['db']->n ? self::r( $e['db']->percentile( 50 ), 1 ) : null,
					'errors'             => (int) round( $e['err'] ),
					'repeat_after_error' => $e['repeat_after_error'],
				) + $this->stat_cols( $e['ms'], 1 );
			}
		}
		foreach ( (array) ( $this->data->agg['http'] ?? array() ) as $h ) {
			if ( '' === ( $h['int'] ?? '' ) && 'wc_webhook' !== ( $h['kind'] ?? '' ) ) {
				continue;
			}
			$rows[] = array( 'integration' => (string) ( $h['int'] ?? '' ), 'direction' => 'wc_webhook' === ( $h['kind'] ?? '' ) ? 'outgoing webhook' : 'outgoing', 'endpoint' => $h['host'] . $h['endpoint'], 'category' => (string) ( $h['topic'] ?? '' ), 'requests' => $h['n'], 'total_ms' => self::r( $h['ms']->sum, 0 ), 'errors' => $h['err'] ) + $this->stat_cols( $h['ms'], 1 );
		}
		return self::section( 'integration_endpoints', array( 'integration', 'direction', 'endpoint', 'category', 'requests', 'total_ms', 'min_ms', 'p50_ms', 'p95_ms', 'max_ms', 'queries_p50', 'db_ms_p50', 'errors', 'repeat_after_error' ), $this->top( $rows, 'total_ms' ), array( 'total_ms is the estimated processing workload. repeat_after_error = same endpoint called within 5 minutes of a 4xx/5xx: a retry candidate, not proof. db_ms needs database detail. Outgoing rows come from sampled requests only.' ) );
	}

	private function s_browser(): array {
		$rows    = array();
		$min     = (int) ( $this->opts['rum_min_samples'] ?? 100 );
		$metrics = array( 'ttfb' => 0, 'fcp' => 0, 'lcp' => 0, 'inp' => 0, 'cls' => 3, 'dcl' => 0, 'load' => 0, 'lt_total' => 0, 'tbt_est' => 0, 'js_kb' => 0, 'third' => 0, 'third_ms' => 0, 'dom' => 0 );
		$names   = array( 'dev' => 'device', 'tier' => 'capability', 'net' => 'network', 'cache' => 'page cache', 'pt' => 'page type', 'nav' => 'navigation', 'os' => 'os', 'br' => 'browser' );
		foreach ( (array) ( $this->data->agg['rum'] ?? array() ) as $g => $m ) {
			list( $dim, $value ) = array_pad( explode( ':', $g, 2 ), 2, '' );
			if ( 'all' !== $g && ! isset( $names[ $dim ] ) ) {
				continue;
			}
			$n   = 0;
			$row = array( 'dimension' => 'all' === $g ? 'all' : $names[ $dim ], 'value' => 'all' === $g ? '' : $value );
			foreach ( $metrics as $k => $precision ) {
				$d                  = $m[ $k ] ?? null;
				$row[ $k . '_p75' ] = $d && $d->n ? self::r( $d->percentile( 75 ), $precision ) : null;
				$n                  = max( $n, $d ? $d->n : 0 );
			}
			$row['n']       = $n;
			$row['quality'] = $n < $min ? 'INSUFFICIENT' : 'ok';
			$rows[]         = $row;
		}
		$cols = array( 'dimension', 'value', 'n' );
		foreach ( $metrics as $k => $unused ) {
			$cols[] = $k . '_p75';
		}
		$cols[] = 'quality';
		return self::section( 'browser', $cols, $rows, array( sprintf( 'p75 per segment. ms except CLS (score), js_kb (KB), third (requests), dom (nodes). Rows marked INSUFFICIENT (n < %d) are not a Core Web Vitals assessment.', $min ), 'tbt_est is estimated; the rest is measured by browser APIs where supported. Capability tiers describe hardware hints, not device age. Page cache "unknown" = no server timing reached the browser.' ) );
	}

	private function s_memory_outliers(): array {
		return self::section( 'memory_outliers', array( 'rid', 'ts', 'class', 'route', 'mem_mb', 'timing' ), $this->top( (array) ( $this->data->agg['heavy'] ?? array() ), 'mem_mb' ), array( 'Requests at or over thresholds.high_memory_mb (full and summary records). timing global_savequeries or savequeries_sampled means recorded queries inflated memory. Find the stage: wp wpo report --sections=lifecycle_memory --request-id=<rid>.' ) );
	}

	private function s_lifecycle_memory(): array {
		$rows = array();
		foreach ( (array) ( $this->data->agg['stage']['all'] ?? array() ) as $hook => $m ) {
			if ( isset( $m['peak'] ) && $m['peak']->max > 0 ) {
				$rows[] = array( 'stage' => $hook, 'n' => $m['peak']->n, 'peak_rise_p95_mb' => self::r( $m['peak']->percentile( 95 ) / 1048576, 1 ), 'peak_rise_max_mb' => self::r( $m['peak']->max / 1048576, 1 ) );
			}
		}
		return self::section( 'lifecycle_memory', array( 'stage', 'n', 'peak_rise_p95_mb', 'peak_rise_max_mb' ), $this->top( $rows, 'peak_rise_max_mb' ), array( 'How much the request peak memory rose while each watched hook ran. Memory allocated between hooks (template rendering) is not in any row.' ) );
	}

	private function s_collector_health(): array {
		$c       = $this->data->count;
		$runtime = (array) ( $this->opts['runtime'] ?? array() );
		$rows    = array();
		$add     = static function ( $area, $item, $value, $confidence = '' ) use ( &$rows ) {
			$rows[] = array( 'area' => $area, 'item' => $item, 'value' => $value, 'confidence' => $confidence );
		};
		foreach ( (array) ( $c['collectors'] ?? array() ) as $id => $states ) {
			$add( 'collector', $id, self::kv( (array) $states ) );
		}
		foreach ( (array) ( $runtime['suspended'] ?? array() ) as $id => $s ) {
			$add( 'suspension', $id, (string) ( $s['reason'] ?? '' ) );
		}
		$full    = (int) ( $c['kinds']['full'] ?? 0 );
		$samples = array(
			'full requests'        => $full,
			'summary requests'     => (int) ( $c['kinds']['summary'] ?? 0 ),
			'deep profiles'        => (int) ( $c['hooks']['deep_requests'] ?? 0 ),
			'database detail'      => (int) ( $c['db']['detailed_requests'] ?? 0 ),
			'product loop requests' => (int) ( $c['loops']['requests'] ?? 0 ),
			'integration requests' => (int) array_sum( array_column( (array) ( $this->data->agg['int'] ?? array() ), 'n' ) ),
			'browser beacons'      => (int) ( $c['rum']['n'] ?? 0 ),
			'server snapshots'     => (int) ( $c['server']['samples'] ?? 0 ),
		);
		$why     = array(
			'deep profiles'        => 'hooks.deep.enabled, environment and --deep rate',
			'database detail'      => 'wp wpo enable --db-detailed=<rate>',
			'product loop requests' => 'listing pages may be served from cache or not sampled',
			'integration requests' => 'check integrations.<name>.match against access logs',
			'browser beacons'      => 'purge the page cache after enabling; check consent',
			'server snapshots'     => 'scripts/collect-server-metrics.sh is not running for this log directory',
		);
		foreach ( $samples as $k => $n ) {
			$add( 'samples', $k, 0 === $n ? '0 — no data (not a measurement of zero)' . ( isset( $why[ $k ] ) ? ': ' . $why[ $k ] : '' ) : $n, 0 === $n ? 'none' : $this->q( $n ) );
		}
		$add( 'quality', 'incomplete lifecycle frames (failures)', (int) ( $c['lifecycle']['incomplete'] ?? 0 ) );
		$add( 'quality', 'frames left by exit (expected)', (int) ( $c['lifecycle']['exited'] ?? 0 ) );
		$add( 'quality', 'requests over the monitoring budget', (int) ( $c['over_budget'] ?? 0 ) );
		$over = 0;
		foreach ( (array) ( $c['collectors'] ?? array() ) as $states ) {
			$over += (int) ( $states['over_budget'] ?? 0 );
		}
		$add( 'quality', 'collector executions over their budget', $over );
		$add( 'quality', 'truncated records', (int) ( $c['truncated'] ?? 0 ) );
		$add( 'quality', 'bad log lines', $this->reader->stats['bad'] );
		if ( isset( $runtime['dropped'] ) ) {
			$add( 'quality', 'records not written (by day)', $runtime['dropped'] ? self::kv( (array) $runtime['dropped'] ) : 'none recorded' );
		}
		$add( 'quality', 'other instrumentation seen', self::kv( (array) ( $c['other_monitors'] ?? array() ) ) );
		$add( 'quality', 'MU plugins loaded before the monitor', implode( ', ', array_keys( (array) ( $this->data->agg['mu_untimed'] ?? array() ) ) ) );
		foreach ( (array) ( $runtime['rows'] ?? array() ) as $r ) {
			$add( $r['area'], $r['item'], $r['value'] );
		}
		return self::section( 'collector_health', array( 'area', 'item', 'value', 'confidence' ), $rows, array( 'Unsupported metrics stay blank (null) in every section; they are never recorded as zero. Monitoring overhead: --sections=overhead.' ) );
	}
}
