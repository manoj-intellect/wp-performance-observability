<?php
/**
 * Builds report sections from the logs.
 *
 * @package WPO
 */

namespace WPO\Reporting;

/**
 * Report builder.
 */
final class ReportBuilder {

	use ExtendedSections;

	public const SECTIONS = array(
		'executive'          => 'Executive performance summary',
		'findings'           => 'Bottleneck indicators (evidence-based)',
		'slow_pages'         => 'Slowest frontend pages',
		'slow_categories'    => 'Slowest product categories',
		'slow_ajax'          => 'Slowest AJAX and REST endpoints',
		'lifecycle'          => 'WordPress lifecycle breakdown',
		'plugin_loading'     => 'Estimated plugin loading cost',
		'hooks'              => 'Hook execution',
		'callback_ownership' => 'Callback ownership inventory',
		'database'           => 'Database performance',
		'external_http'      => 'External HTTP performance',
		'integrations'       => 'Integration (Odoo) traffic distribution',
		'rum_by_tier'        => 'Browser performance by device tier',
		'mobile_vs_desktop'  => 'Mobile versus desktop (browser)',
		'cwv_distribution'   => 'Core Web Vitals distribution',
		'long_tasks'         => 'JavaScript long task analysis',
		'resources'          => 'Resource loading analysis',
		'cache'              => 'Cache observability',
		'memory'             => 'Memory consumption',
		'errors'             => 'Error distribution',
		'overhead'           => 'Monitoring overhead',
		'cron'               => 'WP-Cron and Action Scheduler',
		'server_correlation' => 'Server metrics correlation',
		'slow_summaries'     => 'Slow requests outside the sample (summary-only)',
		'recommendations'    => 'Optimisation opportunities (analysis only)',
		'completeness'       => 'Data completeness and collector limitations',
		'callbacks'          => 'Individual callback performance (deep profiling)',
		'callback_endpoints' => 'Callback performance by endpoint',
		'unexpected_callbacks' => 'Callbacks on unexpected request types (candidates)',
		'plugin_cost'        => 'Plugin cumulative callback cost',
		'product_loops'      => 'Product loop performance',
		'scheduled_actions'  => 'Slowest scheduled action executions',
		'action_queue'       => 'Action Scheduler queue (live, read only)',
		'integration_endpoints' => 'Integration endpoints (incoming and outgoing)',
		'browser'            => 'Browser and device performance',
		'memory_outliers'    => 'High memory requests',
		'lifecycle_memory'   => 'Peak memory rise by stage',
		'collector_health'   => 'Collector health and data quality',
	);

	/** @var LogReader */
	private $reader;

	/** @var array */
	private $opts;

	/** @var Dataset */
	public $data;

	/** @var Filter */
	private $filter;

	/** @var int */
	private $min;

	/**
	 * Constructor.
	 *
	 * @param string $log_dir Log directory.
	 * @param array  $opts from, to, filters, min_samples, slow_ms, reservoir, max_records.
	 */
	public function __construct( string $log_dir, array $opts ) {
		$this->reader = new LogReader( $log_dir );
		$this->opts   = $opts + array( 'min_samples' => 30, 'slow_ms' => 1500, 'reservoir' => 20000, 'max_records' => 0 );
		$this->filter = new Filter( (array) ( $opts['filters'] ?? array() ) );
		$this->min    = (int) $this->opts['min_samples'];
		$this->data   = new Dataset( (int) $this->opts['reservoir'], (float) $this->opts['slow_ms'] );
		$filters      = (array) ( $opts['filters'] ?? array() );
		$this->data->row_filters = array(
			'callback'       => (string) ( $filters['callback'] ?? '' ),
			'plugin'         => (string) ( $filters['plugin'] ?? '' ),
			'hook'           => (string) ( $filters['hook'] ?? '' ),
			'action_hook'    => (string) ( $filters['action_hook'] ?? '' ),
			'high_memory_mb' => (float) ( $this->opts['high_memory_mb'] ?? 200 ),
		);
	}

	/**
	 * Read all streams once.
	 */
	public function load(): void {
		$from    = (int) $this->opts['from'];
		$to      = (int) $this->opts['to'];
		$max     = (int) $this->opts['max_records'];
		$streams = array(
			'requests'      => 'request',
			'lifecycle'     => 'lifecycle',
			'plugins'       => 'plugins',
			'hooks'         => 'hooks',
			'database'      => 'database',
			'external-http' => 'http',
			'cron'          => 'cron',
			'integrations'  => 'integration',
			'errors'        => 'error',
			'woocommerce'   => 'woocommerce',
			'browser-rum'   => 'rum',
			'server'        => 'server',
		);
		$n    = 0;
		$rids = $this->request_ids( $from, $to );
		foreach ( $streams as $stream => $method ) {
			foreach ( $this->reader->records( $stream, $from, $to ) as $r ) {
				if ( $max > 0 && ++$n > $max ) {
					$this->data->inc( 'record_limit_hit' );
					break 2;
				}
				if ( 'browser-rum' === $stream ) {
					if ( ! $this->filter->rum( $r ) ) {
						continue;
					}
				} elseif ( 'server' !== $stream && ! $this->filter->server( $r ) ) {
					continue;
				}
				if ( null !== $rids && 'server' !== $stream && 'browser-rum' !== $stream && ! isset( $rids[ (string) ( $r['rid'] ?? '' ) ] ) ) {
					continue;
				}
				$this->data->$method( $r );
			}
		}
	}

	/**
	 * Request ids passing the duration filters, which only the requests stream can answer.
	 * Null when no such filter is set.
	 *
	 * @param int $from From.
	 * @param int $to To.
	 */
	private function request_ids( int $from, int $to ): ?array {
		$f    = (array) ( $this->opts['filters'] ?? array() );
		$min  = (float) ( $f['min_duration'] ?? 0 );
		$slow = ! empty( $f['slow_only'] );
		if ( $min <= 0 && ! $slow ) {
			return null;
		}
		$min  = max( $min, $slow ? (float) $this->opts['slow_ms'] : 0 );
		$ids  = array();
		foreach ( $this->reader->records( 'requests', $from, $to ) as $r ) {
			if ( (float) ( $r['timing']['php_total_ms'] ?? 0 ) >= $min && $this->filter->server( $r ) ) {
				$ids[ (string) ( $r['rid'] ?? '' ) ] = true;
			}
		}
		return $ids;
	}

	/**
	 * Report types added by extensions through `wpo_register_report_types`.
	 *
	 * Each entry: id => array( 'title' => string, 'callback' => callable ).
	 * The callback receives the ReportBuilder and returns
	 * array( 'columns' => string[], 'rows' => array[], 'notes' => string[] ).
	 * Ids must match [a-z0-9_]{1,40} and cannot replace a built-in section.
	 *
	 * @return array<string,array{title:string,callback:callable}>
	 */
	public static function custom_types(): array {
		if ( ! function_exists( 'apply_filters' ) ) {
			return array();
		}
		/**
		 * Filters the custom report section types.
		 *
		 * @param array $types id => array( 'title' => string, 'callback' => callable( ReportBuilder ) ).
		 */
		$raw = apply_filters( 'wpo_register_report_types', array() );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $id => $def ) {
			if ( ! is_string( $id ) || ! preg_match( '/^[a-z0-9_]{1,40}$/', $id ) || isset( self::SECTIONS[ $id ] ) ) {
				continue;
			}
			if ( ! is_array( $def ) || ! isset( $def['callback'] ) || ! is_callable( $def['callback'] ) ) {
				continue;
			}
			$out[ $id ] = array(
				'title'    => isset( $def['title'] ) && is_string( $def['title'] ) ? substr( $def['title'], 0, 120 ) : $id,
				'callback' => $def['callback'],
			);
		}
		return $out;
	}

	/**
	 * All section ids and titles: built-in first, then custom types.
	 *
	 * @return array<string,string>
	 */
	public static function types(): array {
		$types = self::SECTIONS;
		foreach ( self::custom_types() as $id => $def ) {
			$types[ $id ] = $def['title'];
		}
		return $types;
	}

	/**
	 * Records of one stream inside the report window that pass the report filters.
	 * For custom report types; this reads the files again.
	 *
	 * @param string $stream Stream name, e.g. requests.
	 * @return \Generator<array>
	 */
	public function stream( string $stream ): \Generator {
		foreach ( $this->reader->records( $stream, (int) $this->opts['from'], (int) $this->opts['to'] ) as $r ) {
			if ( 'browser-rum' === $stream ) {
				if ( ! $this->filter->rum( $r ) ) {
					continue;
				}
			} elseif ( 'server' !== $stream && ! $this->filter->server( $r ) ) {
				continue;
			}
			yield $r;
		}
	}

	/**
	 * Build the report.
	 *
	 * @param string[] $only Section ids (empty = all).
	 */
	public function build( array $only = array() ): array {
		$this->load();
		$custom   = self::custom_types();
		$all      = array_merge( array_keys( self::SECTIONS ), array_keys( $custom ) );
		$ids      = $only ? array_values( array_intersect( $all, $only ) ) : $all;
		$sections = array();
		foreach ( $ids as $id ) {
			try {
				if ( isset( $custom[ $id ] ) ) {
					$res             = call_user_func( $custom[ $id ]['callback'], $this );
					$res             = is_array( $res ) ? $res : array();
					$sections[ $id ] = self::section( $id, (array) ( $res['columns'] ?? array() ), (array) ( $res['rows'] ?? array() ), (array) ( $res['notes'] ?? array() ) );
					$sections[ $id ]['title'] = $custom[ $id ]['title'];
					continue;
				}
				$m               = 's_' . $id;
				$sections[ $id ] = $this->$m();
			} catch ( \Throwable $e ) {
				$sections[ $id ] = self::section( $id, array( 'note' ), array(), array( 'Section failed: ' . get_class( $e ) . ': ' . $e->getMessage() ) );
			}
		}
		$footer = sprintf(
			'Samples: %d full, %d summary-only. Sampling rates (class.rate=count): %s. Units: ms unless the column says otherwise. Confidence: INSUFFICIENT below %d samples, low below %d. Limits: docs/known-limitations.md.',
			(int) ( $this->data->count['kinds']['full'] ?? 0 ),
			(int) ( $this->data->count['kinds']['summary'] ?? 0 ),
			self::flat( (array) ( $this->data->count['sr'] ?? array() ) ),
			$this->min,
			3 * $this->min
		);
		foreach ( $sections as $id => $section ) {
			$sections[ $id ]['notes'][] = $footer;
		}
		$report = array(
			'generated_at' => gmdate( 'c' ),
			'window'       => array( 'from' => gmdate( 'c', (int) $this->opts['from'] ), 'to' => gmdate( 'c', (int) $this->opts['to'] ) ),
			'filters'      => array_filter( (array) ( $this->opts['filters'] ?? array() ) ),
			'reader'       => $this->reader->stats,
			'min_samples'  => $this->min,
			'sections'     => $sections,
			'metrics'      => $this->key_metrics(),
		);
		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters the generated report (add or change sections).
			 *
			 * @param array         $report
			 * @param ReportBuilder $builder
			 */
			$report = apply_filters( 'wpo_report_generated', $report, $this );
		}
		return $report;
	}

	/**
	 * Section structure.
	 *
	 * @param string $id Id.
	 * @param array  $columns Columns.
	 * @param array  $rows Rows (assoc arrays keyed by column).
	 * @param array  $notes Notes.
	 */
	public static function section( string $id, array $columns, array $rows, array $notes = array() ): array {
		// Rows carry exactly the declared columns, so every output format shows the same data.
		$keep = array_flip( array_map( 'strval', $columns ) );
		foreach ( $rows as $i => $row ) {
			$rows[ $i ] = is_array( $row ) ? array_intersect_key( $row, $keep ) : array();
		}
		return array(
			'id'      => $id,
			'title'   => self::SECTIONS[ $id ] ?? $id,
			'columns' => $columns,
			'rows'    => $rows,
			'notes'   => $notes,
		);
	}

	/**
	 * Round helper.
	 *
	 * @param mixed $v Value.
	 * @param int   $p Precision.
	 */
	public static function r( $v, int $p = 1 ) {
		return null === $v ? null : round( (float) $v, $p );
	}

	/**
	 * Percent helper.
	 *
	 * @param float $a Part.
	 * @param float $b Whole.
	 */
	public static function pct( float $a, float $b ): ?float {
		return $b > 0 ? round( 100 * $a / $b, 1 ) : null;
	}

	/**
	 * Distribution columns.
	 *
	 * @param Distribution|null $d Dist.
	 * @param string            $prefix Prefix.
	 * @param array             $ps Percentiles.
	 */
	private function dcols( ?Distribution $d, string $prefix = '', array $ps = array( 50, 75, 95 ) ): array {
		$out = array();
		foreach ( $ps as $p ) {
			$out[ $prefix . 'p' . $p ] = $d ? self::r( $d->percentile( $p ) ) : null;
		}
		return $out;
	}

	/**
	 * Quality label.
	 *
	 * @param int $n Samples.
	 */
	private function q( int $n ): string {
		return $n < $this->min ? 'INSUFFICIENT' : ( $n < 3 * $this->min ? 'low' : 'ok' );
	}

	/**
	 * Requests aggregate by prefix.
	 *
	 * @param string $prefix class:|route:|group:.
	 */
	private function req( string $prefix ): array {
		$out = array();
		foreach ( $this->data->req as $k => $g ) {
			if ( 0 === strpos( $k, $prefix ) ) {
				$out[ substr( $k, strlen( $prefix ) ) ] = $g;
			}
		}
		return $out;
	}

	/**
	 * Standard request row.
	 *
	 * @param string $label Label.
	 * @param array  $g Group.
	 */
	private function reqrow( string $label, array $g ): array {
		$d = $g['m']['dur'] ?? null;
		return array(
			'name'     => $label,
			'n'        => $g['n'],
			'est_total' => (int) round( $g['w'] ),
			'avg_ms'   => $d ? self::r( $d->mean() ) : null,
			'min_ms'   => $d ? self::r( $d->min ) : null,
			'p50_ms'   => $d ? self::r( $d->percentile( 50 ) ) : null,
			'p75_ms'   => $d ? self::r( $d->percentile( 75 ) ) : null,
			'p90_ms'   => $d ? self::r( $d->percentile( 90 ) ) : null,
			'p95_ms'   => $d ? self::r( $d->percentile( 95 ) ) : null,
			'p99_ms'   => $d ? self::r( $d->percentile( 99 ) ) : null,
			'max_ms'   => $d ? self::r( $d->max ) : null,
			'err_pct'  => self::pct( $g['err'], $g['w'] ),
			'slow_pct' => self::pct( $g['slow'], $g['w'] ),
			'mem_p95_mb' => isset( $g['m']['mem'] ) ? self::r( $g['m']['mem']->percentile( 95 ) ) : null,
			'q_p50'    => isset( $g['m']['q'] ) ? self::r( $g['m']['q']->percentile( 50 ), 0 ) : null,
			'db_p50_ms' => isset( $g['m']['dbms'] ) ? self::r( $g['m']['dbms']->percentile( 50 ) ) : null,
			'http_p50_ms' => isset( $g['m']['http'] ) ? self::r( $g['m']['http']->percentile( 50 ) ) : null,
			'quality'  => $this->q( $g['n'] ) . ( count( $g['sr'] ) > 1 ? ' (mixed rates)' : '' ),
		);
	}

	/**
	 * Sort rows by a numeric column desc and limit.
	 *
	 * @param array  $rows Rows.
	 * @param string $col Column.
	 */
	private function top( array $rows, string $col ): array {
		$sort = (string) ( $this->opts['sort'] ?? '' );
		if ( '' !== $sort && $rows && array_key_exists( $sort, $rows[0] ) ) {
			$col = $sort;
		}
		usort(
			$rows,
			static function ( $a, $b ) use ( $col ) {
				return ( $b[ $col ] ?? -INF ) <=> ( $a[ $col ] ?? -INF );
			}
		);
		$limit = (int) ( $this->opts['limit'] ?? 25 );
		return $limit > 0 ? array_slice( $rows, 0, $limit ) : $rows;
	}

	// ---------------------------------------------------------------- sections

	/**
	 * Executive summary.
	 */
	private function s_executive(): array {
		$rows = array();
		foreach ( $this->req( 'class:' ) as $class => $g ) {
			$d      = $g['m']['dur'] ?? null;
			$rows[] = array(
				'class'     => $class,
				'sampled'   => $g['n'],
				'est_total' => (int) round( $g['w'] ),
				'p50_ms'    => $d ? self::r( $d->percentile( 50 ) ) : null,
				'p95_ms'    => $d ? self::r( $d->percentile( 95 ) ) : null,
				'err_pct'   => self::pct( $g['err'], $g['w'] ),
				'slow_pct'  => self::pct( $g['slow'], $g['w'] ),
				'quality'   => $this->q( $g['n'] ),
			);
		}
		$rows  = $this->top( $rows, 'est_total' );
		$rum   = $this->data->agg['rum']['all'] ?? array();
		$notes = array(
			sprintf( 'Window %s to %s (UTC). Slow threshold %d ms.', gmdate( 'Y-m-d H:i', (int) $this->opts['from'] ), gmdate( 'Y-m-d H:i', (int) $this->opts['to'] ), (int) $this->opts['slow_ms'] ) ,
			'Durations are PHP request durations (REQUEST_TIME_FLOAT to the end of shutdown). They are not browser TTFB and exclude PHP-FPM queue time.',
			'est_total = sum of 1/sample_rate: an estimate of how many requests of that class PHP executed. Full-page cache hits never reach PHP and are not counted.',
		);
		if ( $rum ) {
			$notes[] = sprintf(
				'Browser (n=%d): LCP p75 %s ms, INP p75 %s ms, CLS p75 %s, TTFB p75 %s ms.',
				isset( $rum['ttfb'] ) ? $rum['ttfb']->n : ( isset( $rum['lcp'] ) ? $rum['lcp']->n : 0 ),
				isset( $rum['lcp'] ) ? self::r( $rum['lcp']->percentile( 75 ), 0 ) : 'n/a',
				isset( $rum['inp'] ) ? self::r( $rum['inp']->percentile( 75 ), 0 ) : 'n/a',
				isset( $rum['cls'] ) ? self::r( $rum['cls']->percentile( 75 ), 3 ) : 'n/a',
				isset( $rum['ttfb'] ) ? self::r( $rum['ttfb']->percentile( 75 ), 0 ) : 'n/a'
			);
		}
		$findings = ( new RootCause( $this->data, $this->min ) )->findings();
		foreach ( array_slice( $findings, 0, 5 ) as $f ) {
			$notes[] = sprintf( 'Indicator: %s — %s (confidence %s, n=%d).', $f['indicator'], $f['affected'], $f['confidence'], $f['n'] );
		}
		if ( ! $rows ) {
			$notes[] = 'No fully sampled requests in the window.';
		}
		return self::section( 'executive', array( 'class', 'sampled', 'est_total', 'p50_ms', 'p95_ms', 'err_pct', 'slow_pct', 'quality' ), $rows, $notes );
	}

	/**
	 * Findings.
	 */
	private function s_findings(): array {
		$rows = array();
		foreach ( ( new RootCause( $this->data, $this->min ) )->findings() as $f ) {
			$rows[] = $f;
		}
		return self::section(
			'findings',
			array( 'indicator', 'affected', 'n', 'evidence', 'confidence', 'limitations', 'next_investigation', 'opportunity', 'risk' ),
			$rows,
			array( 'Indicators are derived from medians and shares of measured time. They show where time goes, not why. Overlapping timestamps never prove causation.' )
		);
	}

	/**
	 * Slowest pages.
	 */
	private function s_slow_pages(): array {
		$rows = array();
		foreach ( $this->req( 'route:' ) as $k => $g ) {
			if ( 'frontend' !== $g['class'] ) {
				continue;
			}
			$row = array( 'page_type' => $g['pt'] ) + $this->reqrow( $g['route'], $g );
			$rows[] = $row;
		}
		$by_type = array();
		foreach ( $this->req( 'group:' ) as $k => $g ) {
			if ( 0 === strpos( $k, 'page:' ) ) {
				$by_type[] = array( 'page_type' => substr( $k, 5 ) ) + $this->reqrow( '(all ' . substr( $k, 5 ) . ')', $g );
			}
		}
		$rows = array_merge( $this->top( $by_type, 'p75_ms' ), $this->top( $rows, 'p75_ms' ) );
		return self::section( 'slow_pages', array( 'page_type', 'name', 'n', 'est_total', 'p50_ms', 'p75_ms', 'p95_ms', 'max_ms', 'slow_pct', 'err_pct', 'q_p50', 'db_p50_ms', 'quality' ), $rows, array( 'First rows aggregate by page type; then individual routes. Product pages share one route (/product/{slug}/).', 'Only requests that reached PHP (page-cache misses, bypasses, warm-ups) are included.' ) );
	}

	/**
	 * Slowest categories.
	 */
	private function s_slow_categories(): array {
		$rows = array();
		foreach ( (array) ( $this->data->agg['category'] ?? array() ) as $path => $m ) {
			$d      = $m['dur'] ?? null;
			$n      = $d ? $d->n : 0;
			$rows[] = array(
				'category'     => $path,
				'n'            => $n,
				'p50_ms'       => $d ? self::r( $d->percentile( 50 ) ) : null,
				'p75_ms'       => $d ? self::r( $d->percentile( 75 ) ) : null,
				'p95_ms'       => $d ? self::r( $d->percentile( 95 ) ) : null,
				'loop_p50_ms'  => isset( $m['loop'] ) ? self::r( $m['loop']->percentile( 50 ) ) : null,
				'products_p50' => isset( $m['products'] ) ? self::r( $m['products']->percentile( 50 ), 0 ) : null,
				'item_avg_ms'  => isset( $m['item'] ) ? self::r( $m['item']->percentile( 50 ), 2 ) : null,
				'filtered_pct' => isset( $m['filtered'] ) ? self::r( 100 * (float) $m['filtered']->mean() ) : null,
				'quality'      => $this->q( $n ),
			);
		}
		return self::section( 'slow_categories', array( 'category', 'n', 'p50_ms', 'p75_ms', 'p95_ms', 'loop_p50_ms', 'products_p50', 'item_avg_ms', 'filtered_pct', 'quality' ), $this->top( $rows, 'p75_ms' ), array( 'loop = woocommerce_before_shop_loop to woocommerce_after_shop_loop. item = before_shop_loop_item to after_shop_loop_item (includes add-to-cart, wishlist, compare and quick-view buttons). Approximate.' ) );
	}

	/**
	 * AJAX / REST endpoints.
	 */
	private function s_slow_ajax(): array {
		$rows = array();
		foreach ( $this->req( 'route:' ) as $g ) {
			if ( in_array( $g['class'], array( 'wc_ajax', 'ajax', 'rest', 'wc_rest', 'wc_store_api', 'action_scheduler' ), true ) ) {
				$row          = $this->reqrow( $g['route'], $g );
				$row['class'] = $g['class'];
				$rows[]       = $row;
			}
		}
		return self::section( 'slow_ajax', array( 'class', 'name', 'n', 'est_total', 'avg_ms', 'min_ms', 'p50_ms', 'p75_ms', 'p95_ms', 'p99_ms', 'max_ms', 'err_pct', 'mem_p95_mb', 'q_p50', 'db_p50_ms', 'http_p50_ms', 'quality' ), $this->top( $rows, 'p95_ms' ), array( 'Lifecycle breakdown per endpoint: wp wpo report --sections=lifecycle --endpoint=<route>.' ) );
	}

	/**
	 * Lifecycle.
	 */
	private function s_lifecycle(): array {
		$group = 'all';
		$stage = $this->data->agg['stage'][ $group ] ?? array();
		$named = $this->data->agg['named'][ $group ] ?? array();
		$obs   = isset( $named['observed_ms'] ) ? $named['observed_ms']->percentile( 50 ) : null;
		$rows  = array();
		foreach ( $stage as $hook => $m ) {
			$ex     = $m['excl'] ?? null;
			$rows[] = array(
				'stage'        => $hook,
				'n'            => isset( $m['incl'] ) ? $m['incl']->n : 0,
				'incl_p50_ms'  => isset( $m['incl'] ) ? self::r( $m['incl']->percentile( 50 ), 2 ) : null,
				'incl_p95_ms'  => isset( $m['incl'] ) ? self::r( $m['incl']->percentile( 95 ), 2 ) : null,
				'excl_p50_ms'  => $ex ? self::r( $ex->percentile( 50 ), 2 ) : null,
				'excl_p95_ms'  => $ex ? self::r( $ex->percentile( 95 ), 2 ) : null,
				'share_p50'    => ( $ex && $obs ) ? self::pct( (float) $ex->percentile( 50 ), (float) $obs ) : null,
				'runs_p50'     => isset( $m['count'] ) ? self::r( $m['count']->percentile( 50 ), 0 ) : null,
				'callbacks'    => isset( $m['cb'] ) ? self::r( $m['cb']->max, 0 ) : null,
				'queries_p50'  => isset( $m['q'] ) ? self::r( $m['q']->percentile( 50 ), 0 ) : null,
			);
		}
		foreach ( $named as $k => $d ) {
			$rows[] = array( 'stage' => '[' . $k . ']', 'n' => $d->n, 'incl_p50_ms' => self::r( $d->percentile( 50 ), 2 ), 'incl_p95_ms' => self::r( $d->percentile( 95 ), 2 ), 'share_p50' => $obs ? self::pct( (float) $d->percentile( 50 ), (float) $obs ) : null );
		}
		$seg = array();
		foreach ( (array) ( $this->data->agg['segment'] ?? array() ) as $k => $d ) {
			$seg[] = array( 'stage' => 'gap: ' . $k, 'n' => $d->n, 'incl_p50_ms' => self::r( $d->percentile( 50 ), 2 ), 'incl_p95_ms' => self::r( $d->percentile( 95 ), 2 ) );
		}
		usort(
			$seg,
			static function ( $a, $b ) {
				return $b['incl_p50_ms'] <=> $a['incl_p50_ms'];
			}
		);
		$rows = array_merge( $rows, array_slice( $seg, 0, 10 ) );
		return self::section(
			'lifecycle',
			array( 'stage', 'n', 'incl_p50_ms', 'incl_p95_ms', 'excl_p50_ms', 'excl_p95_ms', 'share_p50', 'runs_p50', 'callbacks', 'queries_p50' ),
			$rows,
			array(
				'incl = between the PHP_INT_MIN and PHP_INT_MAX markers of a hook (all callbacks, including other monitors at extreme priorities). excl = incl minus nested watched hooks. Approximate.',
				'[plugin_files_ms] muplugins_loaded end → plugins_loaded start (plugin includes). [theme_files_ms] setup_theme end → after_setup_theme start (functions.php). [template_render_ms] template_include end → shutdown.',
				'gap rows: unattributed time between consecutive top-level watched hooks.',
				'share_p50 = stage p50 / observed p50 (medians do not add up exactly).',
			)
		);
	}

	/**
	 * Plugin loading.
	 */
	private function s_plugin_loading(): array {
		$rows = array();
		$ver  = self::plugin_versions();
		foreach ( (array) ( $this->data->agg['plugin'] ?? array() ) as $slug => $m ) {
			list( $kind, $name ) = array_pad( explode( ':', $slug, 2 ), 2, '' );
			$want = (string) ( $this->opts['filters']['plugin'] ?? '' );
			if ( '' !== $want && false === stripos( $name, $want ) ) {
				continue;
			}
			$d      = $m['ms'] ?? null;
			$rows[] = array(
				'plugin'     => $name,
				'kind'       => $kind,
				'version'    => $ver[ $name ] ?? '',
				'n'          => $d ? $d->n : 0,
				'p50_ms'     => $d ? self::r( $d->percentile( 50 ), 2 ) : null,
				'p75_ms'     => $d ? self::r( $d->percentile( 75 ), 2 ) : null,
				'p95_ms'     => $d ? self::r( $d->percentile( 95 ), 2 ) : null,
				'max_ms'     => $d ? self::r( $d->max, 2 ) : null,
				'mem_p50_kb' => isset( $m['mem'] ) ? self::r( $m['mem']->percentile( 50 ), 0 ) : null,
				'queries_p50' => isset( $m['q'] ) ? self::r( $m['q']->percentile( 50 ), 0 ) : null,
			);
		}
		$rows = $this->top( $rows, 'p50_ms' );
		foreach ( (array) ( $this->data->agg['plugin_named'] ?? array() ) as $k => $d ) {
			$rows[] = array( 'plugin' => '[' . $k . ']', 'kind' => 'core', 'n' => $d->n, 'p50_ms' => self::r( $d->percentile( 50 ), 2 ), 'p95_ms' => self::r( $d->percentile( 95 ), 2 ) );
		}
		$notes = array(
			'Estimated loading interval: wall time between consecutive plugin_loaded checkpoints. It covers the include of the plugin\'s main file, everything that include ran, and (WordPress 6.7+) core\'s get_plugin_data() for that plugin. It is not plugin-exclusive CPU time and excludes the plugin\'s later hook callbacks (see hooks / callback_ownership).',
			'Loading cost here is file loading only. Hook callback cost and deferred runtime cost need deep hook profiling (sampling.deep, staging).',
		);
		if ( ! empty( $this->data->agg['mu_untimed'] ) ) {
			$notes[] = 'MU plugins loaded before the monitor (not timed): ' . implode( ', ', array_keys( $this->data->agg['mu_untimed'] ) ) . '. Rename the loader to 0-wp-performance-observability.php to time them.';
		}
		return self::section( 'plugin_loading', array( 'plugin', 'kind', 'version', 'n', 'p50_ms', 'p75_ms', 'p95_ms', 'max_ms', 'mem_p50_kb', 'queries_p50' ), $rows, $notes );
	}

	/**
	 * Installed plugin versions (read from headers when running inside WordPress).
	 */
	public static function plugin_versions(): array {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$cache = array();
		if ( ! function_exists( 'get_plugins' ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( function_exists( 'get_plugins' ) ) {
			foreach ( (array) get_plugins() as $file => $data ) {
				$slug           = false !== strpos( $file, '/' ) ? dirname( $file ) : basename( $file, '.php' );
				$cache[ $slug ] = (string) ( $data['Version'] ?? '' );
			}
		}
		return $cache;
	}

	/**
	 * Hooks.
	 */
	private function s_hooks(): array {
		$rows = array();
		$want = (string) ( $this->opts['filters']['hook'] ?? '' );
		foreach ( (array) ( $this->data->agg['hook'] ?? array() ) as $hook => $m ) {
			if ( '' !== $want && false === strpos( $hook, $want ) ) {
				continue;
			}
			$d      = $m['ms'] ?? null;
			$rows[] = array(
				'hook'      => $hook,
				'n'         => $d ? $d->n : 0,
				'p50_ms'    => $d ? self::r( $d->percentile( 50 ), 2 ) : null,
				'p75_ms'    => $d ? self::r( $d->percentile( 75 ), 2 ) : null,
				'p95_ms'    => $d ? self::r( $d->percentile( 95 ), 2 ) : null,
				'max_ms'    => $d ? self::r( $d->max, 2 ) : null,
				'excl_p50_ms' => isset( $m['excl'] ) ? self::r( $m['excl']->percentile( 50 ), 2 ) : null,
				'calls_p50' => isset( $m['calls'] ) ? self::r( $m['calls']->percentile( 50 ), 0 ) : null,
				'callbacks' => isset( $m['cb'] ) ? self::r( $m['cb']->max, 0 ) : null,
				'top_owners' => self::top_owners( (array) ( $this->data->agg['inventory'][ $hook ] ?? array() ), 3 ),
			);
		}
		$rows = $this->top( $rows, 'p75_ms' );
		$deep = array();
		foreach ( (array) ( $this->data->agg['cb'] ?? array() ) as $c ) {
			if ( '' !== $want && false === strpos( $c['hook'], $want ) ) {
				continue;
			}
			$deep[] = array(
				'hook'      => $c['hook'] . ' @' . $c['priority'],
				'n'         => $c['ms']->n,
				'p50_ms'    => self::r( $c['ms']->percentile( 50 ), 2 ),
				'p95_ms'    => self::r( $c['ms']->percentile( 95 ), 2 ),
				'max_ms'    => self::r( $c['ms']->max, 2 ),
				'calls_p50' => $c['ms']->n ? (int) round( $c['calls'] / $c['ms']->n ) : null,
				'top_owners' => $c['owner'] . ' ' . $c['label'],
			);
		}
		$rows = array_merge( $rows, $this->top( $deep, 'p95_ms' ) );
		$deep_n = (int) ( $this->data->count['hooks']['deep_requests'] ?? 0 );
		return self::section( 'hooks', array( 'hook', 'n', 'p50_ms', 'p75_ms', 'p95_ms', 'max_ms', 'excl_p50_ms', 'calls_p50', 'callbacks', 'top_owners' ), $rows, array( 'Hook rows: boundary timing (all callbacks at the hook, per request, summed over runs). Rows with "@priority": per-callback timing from deep profiling (' . $deep_n . ' requests), inclusive of nested hooks.' ) );
	}

	/**
	 * Owners summary string.
	 *
	 * @param array $owners owner => count.
	 * @param int   $n N.
	 */
	private static function top_owners( array $owners, int $n ): string {
		arsort( $owners );
		$out = array();
		foreach ( array_slice( $owners, 0, $n, true ) as $o => $c ) {
			$out[] = $o . '×' . $c;
		}
		return implode( ', ', $out );
	}

	/**
	 * Callback ownership.
	 */
	private function s_callback_ownership(): array {
		$owners = array();
		foreach ( (array) ( $this->data->agg['inventory'] ?? array() ) as $hook => $row ) {
			foreach ( $row as $owner => $n ) {
				if ( ! isset( $owners[ $owner ] ) ) {
					$owners[ $owner ] = array( 'callbacks' => 0, 'hooks' => array() );
				}
				$owners[ $owner ]['callbacks']       += $n;
				$owners[ $owner ]['hooks'][ $hook ] = $n;
			}
		}
		$rows = array();
		foreach ( $owners as $owner => $o ) {
			arsort( $o['hooks'] );
			$ms     = $this->data->agg['owner'][ $owner ] ?? null;
			$rows[] = array(
				'owner'        => $owner,
				'callbacks'    => $o['callbacks'],
				'hooks'        => count( $o['hooks'] ),
				'deep_p50_ms'  => $ms ? self::r( $ms->percentile( 50 ), 2 ) : null,
				'deep_p95_ms'  => $ms ? self::r( $ms->percentile( 95 ), 2 ) : null,
				'main_hooks'   => implode( ', ', array_slice( array_keys( $o['hooks'] ), 0, 4 ) ),
			);
		}
		return self::section( 'callback_ownership', array( 'owner', 'callbacks', 'hooks', 'deep_p50_ms', 'deep_p95_ms', 'main_hooks' ), $this->top( $rows, 'callbacks' ), array( 'Callbacks registered on the watched hooks (max seen per hook). Full inventory of every hook: wp wpo hooks inventory (runs in WP-CLI, not on visitor requests). deep_* columns need deep profiling.' ) );
	}

	/**
	 * Database.
	 */
	private function s_database(): array {
		$rows = array();
		foreach ( $this->req( 'class:' ) as $class => $g ) {
			$rows[] = array(
				'name'       => 'class:' . $class,
				'n'          => $g['n'],
				'q_p50'      => isset( $g['m']['q'] ) ? self::r( $g['m']['q']->percentile( 50 ), 0 ) : null,
				'q_p95'      => isset( $g['m']['q'] ) ? self::r( $g['m']['q']->percentile( 95 ), 0 ) : null,
				'db_p50_ms'  => isset( $g['m']['dbms'] ) ? self::r( $g['m']['dbms']->percentile( 50 ) ) : null,
				'db_p95_ms'  => isset( $g['m']['dbms'] ) ? self::r( $g['m']['dbms']->percentile( 95 ) ) : null,
				'count'      => null,
				'tables'     => '',
			);
		}
		$fps = array();
		foreach ( (array) ( $this->data->agg['fp'] ?? array() ) as $h => $f ) {
			$fps[] = array(
				'name'      => $f['op'] . ' #' . $h,
				'n'         => $f['req'],
				'count'     => $f['count'],
				'mean_ms'   => $f['count'] ? self::r( $f['ms'] / $f['count'], 2 ) : null,
				'max_ms'    => self::r( $f['max'], 2 ),
				'component' => $f['component'],
				'category'  => $f['category'],
				'n_plus_one' => $f['n1'] ? $f['n1'] : null,
				'tables'    => $f['tables'],
				'fingerprint' => $f['fp'],
				'caller'    => $f['caller'],
				'total_ms'  => self::r( $f['ms'] ),
			);
		}
		$fps   = $this->top( $fps, 'total_ms' );
		$c     = $this->data->count['db'] ?? array();
		$notes = array(
			'Query counts come from $wpdb->num_queries (basic mode, every sampled request). Times exist only when SAVEQUERIES is on: either globally (overhead on all traffic) or per detailed-sampled request.',
			sprintf( 'Timing sources: %s.', self::kv( (array) ( $c['timing'] ?? array() ) ) ),
		);
		if ( ! empty( $c['observed'] ) || ! empty( $c['unobserved'] ) ) {
			$notes[] = sprintf( 'Queries before observation started (unobserved): %d of %d.', (int) ( $c['unobserved'] ?? 0 ), (int) ( ( $c['unobserved'] ?? 0 ) + ( $c['observed'] ?? 0 ) ) );
		}
		if ( $fps ) {
			$notes[] = sprintf( 'Detailed requests: %d. Slow queries: %d. Exact duplicates: %d. Fingerprint rows: count = executions; n_plus_one = requests where it repeated with different values. Slow queries, tables and fingerprints are the top statements of each request. Literals are removed from fingerprints.', (int) ( $c['detailed_requests'] ?? 0 ), (int) ( $c['slow_queries'] ?? 0 ), (int) ( $c['duplicates'] ?? 0 ) );
		}
		return self::section( 'database', array( 'name', 'n', 'q_p50', 'q_p95', 'db_p50_ms', 'db_p95_ms', 'count', 'total_ms', 'mean_ms', 'max_ms', 'category', 'component', 'n_plus_one', 'tables', 'fingerprint', 'caller' ), array_merge( $rows, $fps ), $notes );
	}

	/**
	 * Key=value list.
	 *
	 * @param array $a Array.
	 */
	private static function kv( array $a ): string {
		$out = array();
		foreach ( $a as $k => $v ) {
			$out[] = $k . '=' . ( is_float( $v ) ? round( $v, 1 ) : ( is_array( $v ) ? count( $v ) : $v ) );
		}
		return $out ? implode( ', ', $out ) : 'none';
	}

	/**
	 * External HTTP.
	 */
	private function s_external_http(): array {
		$rows = array();
		foreach ( (array) ( $this->data->agg['http'] ?? array() ) as $a ) {
			arsort( $a['callers'] );
			$rows[] = array(
				'host'      => $a['host'],
				'endpoint'  => $a['endpoint'],
				'calls'     => $a['n'],
				'p50_ms'    => self::r( $a['ms']->percentile( 50 ) ),
				'p95_ms'    => self::r( $a['ms']->percentile( 95 ) ),
				'max_ms'    => self::r( $a['ms']->max ),
				'err'       => $a['err'],
				'timeouts'  => $a['timeouts'],
				'short_circuit' => $a['short'],
				'non_blocking' => $a['nonblocking'],
				'callers'   => implode( ', ', array_slice( array_keys( $a['callers'] ), 0, 3 ) ),
				'in'        => implode( ',', array_keys( $a['classes'] ) ),
			);
		}
		return self::section( 'external_http', array( 'host', 'endpoint', 'calls', 'p50_ms', 'p95_ms', 'max_ms', 'err', 'timeouts', 'short_circuit', 'non_blocking', 'callers', 'in' ), $this->top( $rows, 'p95_ms' ), array( 'WordPress HTTP API only. Direct cURL, Guzzle and vendor SDK calls are not visible. Calls are from sampled requests.' ) );
	}

	/**
	 * Integrations.
	 */
	private function s_integrations(): array {
		$rows  = array();
		$notes = array();
		$want  = (string) ( $this->opts['filters']['integration'] ?? '' );
		foreach ( (array) ( $this->data->agg['int'] ?? array() ) as $name => $a ) {
			if ( '' !== $want && $want !== $name ) {
				continue;
			}
			$per_min = array_values( $a['minute'] );
			sort( $per_min );
			$cnt     = count( $per_min );
			$mean    = $cnt ? array_sum( $per_min ) / $cnt : 0;
			$p95m    = $cnt ? $per_min[ (int) floor( 0.95 * ( $cnt - 1 ) ) ] : 0;
			$bursts  = array();
			foreach ( $a['minute'] as $m => $n ) {
				if ( $n >= max( 10, 3 * $mean ) ) {
					$bursts[ $m ] = $n;
				}
			}
			arsort( $bursts );
			$per_hour = array_values( $a['hour'] );
			$rows[]   = array(
				'integration'    => $name,
				'requests'       => (int) round( $a['w'] ),
				'active_minutes' => $cnt,
				'per_min_mean'   => self::r( $mean, 2 ),
				'per_min_p95'    => self::r( $p95m, 0 ),
				'per_min_max'    => $cnt ? (int) max( $per_min ) : 0,
				'per_hour_max'   => $per_hour ? (int) max( $per_hour ) : 0,
				'p50_ms'         => self::r( $a['ms']->percentile( 50 ) ),
				'p95_ms'         => self::r( $a['ms']->percentile( 95 ) ),
				'err_pct'        => self::pct( $a['err'], $a['w'] ),
				'max_concurrency' => self::max_concurrency( $a['iv'] ),
				'peak_per_hour'   => self::hour_rate( $a['hour'], (array) ( $this->opts['peak_hours_utc'] ?? array() ), true ),
				'offpeak_per_hour' => self::hour_rate( $a['hour'], (array) ( $this->opts['peak_hours_utc'] ?? array() ), false ),
				'confidence'      => self::kv( $a['confidence'] ),
				'burst_minutes'  => count( $bursts ),
			);
			arsort( $a['routes'] );
			$top = array();
			foreach ( array_slice( $a['routes'], 0, 8, true ) as $r => $n ) {
				$top[] = $r . ' (' . (int) round( $n ) . ')';
			}
			ksort( $a['hour'] );
			$notes[] = $name . ' requests by UTC hour: ' . self::kv( array_slice( $a['hour'], -48, null, true ) );
			$notes[] = $name . ' routes: ' . implode( '; ', $top );
			if ( $bursts ) {
				$notes[] = $name . ' busiest minutes (UTC): ' . self::kv( array_slice( $bursts, 0, 8, true ) );
			}
			$notes[] = $name . ' slow-rate correlation: ' . $this->integration_correlation( $a['minute'] );
		}
		$notes[] = 'Requests are matched by integrations.<name>.match rules. Verify them against access logs; unmatched traffic is not counted. Concurrency is estimated from overlapping request intervals.';
		return self::section( 'integrations', array( 'integration', 'requests', 'active_minutes', 'per_min_mean', 'per_min_p95', 'per_min_max', 'per_hour_max', 'p50_ms', 'p95_ms', 'err_pct', 'max_concurrency', 'burst_minutes', 'peak_per_hour', 'offpeak_per_hour', 'confidence' ), $rows, $notes );
	}

	/**
	 * Mean requests per active hour inside or outside the peak hours.
	 *
	 * @param array $hours "Y-m-dTH" => count.
	 * @param array $peak Peak hours (0-23).
	 * @param bool  $want_peak Which side.
	 */
	public static function hour_rate( array $hours, array $peak, bool $want_peak ): ?float {
		$v = array();
		foreach ( $hours as $h => $n ) {
			if ( in_array( (int) substr( (string) $h, 11, 2 ), array_map( 'intval', $peak ), true ) === $want_peak ) {
				$v[] = $n;
			}
		}
		return $v ? round( array_sum( $v ) / count( $v ), 1 ) : null;
	}

	/**
	 * Maximum overlapping intervals.
	 *
	 * @param array $iv Intervals.
	 */
	public static function max_concurrency( array $iv ): int {
		$ev = array();
		foreach ( $iv as $i ) {
			$ev[] = array( $i[0], 1 );
			$ev[] = array( $i[1], -1 );
		}
		usort(
			$ev,
			static function ( $a, $b ) {
				return $a[0] === $b[0] ? $a[1] <=> $b[1] : $a[0] <=> $b[0];
			}
		);
		$cur = 0;
		$max = 0;
		foreach ( $ev as $e ) {
			$cur += $e[1];
			$max  = max( $max, $cur );
		}
		return $max;
	}

	/**
	 * Slow rate of sampled frontend/AJAX requests in busy vs quiet integration minutes.
	 *
	 * @param array $minutes minute => integration count.
	 */
	private function integration_correlation( array $minutes ): string {
		$fm = (array) ( $this->data->agg['minute'] ?? array() );
		if ( ! $fm || ! $minutes ) {
			return 'not enough overlapping data';
		}
		$vals = array_values( $minutes );
		sort( $vals );
		$median = $vals[ (int) floor( ( count( $vals ) - 1 ) / 2 ) ];
		$b = array(
			'busy'  => array( 'w' => 0.0, 'slow' => 0.0, 'm' => 0 ),
			'quiet' => array( 'w' => 0.0, 'slow' => 0.0, 'm' => 0 ),
		);
		foreach ( $fm as $m => $f ) {
			$k              = ( $minutes[ $m ] ?? 0 ) > max( 1, $median ) ? 'busy' : 'quiet';
			$b[ $k ]['w']    += $f['w'];
			$b[ $k ]['slow'] += $f['slow'];
			++$b[ $k ]['m'];
		}
		$busy  = $b['busy'];
		$quiet = $b['quiet'];
		if ( $busy['m'] < 5 || $quiet['m'] < 5 ) {
			return sprintf( 'insufficient minutes (busy %d, quiet %d)', $busy['m'], $quiet['m'] );
		}
		return sprintf(
			'slow rate %.1f%% in busy minutes (%d) vs %.1f%% in quiet minutes (%d). Co-occurrence only, not causation.',
			100 * $busy['slow'] / max( 1e-9, $busy['w'] ),
			$busy['m'],
			100 * $quiet['slow'] / max( 1e-9, $quiet['w'] ),
			$quiet['m']
		);
	}

	/**
	 * RUM rows for a set of groups.
	 *
	 * @param string $prefix Prefix (tier:, dev:, pt:).
	 * @param array  $metrics Metrics.
	 * @param int    $p Percentile.
	 */
	private function rum_rows( string $prefix, array $metrics, int $p = 75 ): array {
		$rows = array();
		foreach ( (array) ( $this->data->agg['rum'] ?? array() ) as $g => $m ) {
			if ( 0 !== strpos( $g, $prefix ) ) {
				continue;
			}
			$n   = 0;
			$row = array( 'group' => substr( $g, strlen( $prefix ) ) );
			foreach ( $metrics as $k ) {
				$d                        = $m[ $k ] ?? null;
				$row[ $k . '_p' . $p ] = $d ? self::r( $d->percentile( $p ), 'cls' === $k ? 3 : 0 ) : null;
				$n                        = max( $n, $d ? $d->n : 0 );
			}
			$row['n']       = $n;
			$row['quality'] = $this->q( $n );
			$rows[]         = $row;
		}
		return $rows;
	}

	/**
	 * RUM by tier.
	 */
	private function s_rum_by_tier(): array {
		$metrics = array( 'ttfb', 'fcp', 'lcp', 'inp', 'cls', 'tbt_est', 'lt_total', 'load' );
		$rows    = $this->rum_rows( 'tier:', $metrics );
		$cols    = array( 'group', 'n' );
		foreach ( $metrics as $k ) {
			$cols[] = $k . '_p75';
		}
		$cols[] = 'quality';
		$basis  = self::kv( (array) ( $this->data->count['rum']['tier_basis'] ?? array() ) );
		return self::section( 'rum_by_tier', $cols, $rows, array( 'Tiers from navigator.deviceMemory, hardwareConcurrency and effectiveType (rules in docs/browser-rum.md). They indicate capability, not device age or model. Safari and Firefox do not expose deviceMemory: those use cores only or fall in "unknown".', 'Tier basis counts: ' . $basis ) );
	}

	/**
	 * Mobile vs desktop.
	 */
	private function s_mobile_vs_desktop(): array {
		$metrics = array( 'ttfb', 'fcp', 'lcp', 'inp', 'cls', 'tbt_est', 'js_kb', 'dom' );
		$rows    = $this->rum_rows( 'dev:', $metrics );
		$cols    = array( 'group', 'n' );
		foreach ( $metrics as $k ) {
			$cols[] = $k . '_p75';
		}
		$cols[] = 'quality';
		return self::section( 'mobile_vs_desktop', $cols, $rows );
	}

	/**
	 * CWV distribution.
	 */
	private function s_cwv_distribution(): array {
		$th   = array( 'lcp' => array( 2500, 4000 ), 'inp' => array( 200, 500 ), 'cls' => array( 0.1, 0.25 ), 'ttfb' => array( 800, 1800 ), 'fcp' => array( 1800, 3000 ) );
		$want = (string) ( $this->opts['metric'] ?? '' );
		$rows = array();
		foreach ( (array) ( $this->data->agg['rum'] ?? array() ) as $g => $m ) {
			if ( 'all' !== $g && 0 !== strpos( $g, 'pt:' ) && 0 !== strpos( $g, 'tier:' ) ) {
				continue;
			}
			foreach ( $th as $k => $t ) {
				if ( '' !== $want && $want !== $k ) {
					continue;
				}
				$d = $m[ $k ] ?? null;
				if ( ! $d || 0 === $d->n ) {
					continue;
				}
				$poor   = (float) $d->share_at_least( $t[1] );
				$ni     = (float) $d->share_at_least( $t[0] ) - $poor;
				$rows[] = array(
					'group'    => $g,
					'metric'   => $k,
					'n'        => $d->n,
					'p50'      => self::r( $d->percentile( 50 ), 'cls' === $k ? 3 : 0 ),
					'p75'      => self::r( $d->percentile( 75 ), 'cls' === $k ? 3 : 0 ),
					'p95'      => self::r( $d->percentile( 95 ), 'cls' === $k ? 3 : 0 ),
					'good_pct' => self::r( 100 * ( 1 - $poor - $ni ) ),
					'ni_pct'   => self::r( 100 * $ni ),
					'poor_pct' => self::r( 100 * $poor ),
					'p75_rating' => $d->n < (int) ( $this->opts['rum_min_samples'] ?? 100 ) ? 'insufficient data' : ( $d->percentile( 75 ) < $t[0] ? 'good' : ( $d->percentile( 75 ) < $t[1] ? 'needs-improvement' : 'poor' ) ),
					'quality'  => $this->q( $d->n ),
				);
			}
		}
		return self::section( 'cwv_distribution', array( 'group', 'metric', 'n', 'p50', 'p75', 'p95', 'good_pct', 'ni_pct', 'poor_pct', 'p75_rating', 'quality' ), $rows, array( 'Thresholds: LCP 2.5/4 s, INP 200/500 ms, CLS 0.1/0.25, TTFB 0.8/1.8 s, FCP 1.8/3 s. Field data from sampled page views; INP and LCP are only reported by Chromium-based browsers.' ) );
	}

	/**
	 * Long tasks.
	 */
	private function s_long_tasks(): array {
		$rows = array_merge( $this->rum_rows( 'tier:', array( 'lt_n', 'lt_total', 'tbt_est', 'inp' ) ), $this->rum_rows( 'pt:', array( 'lt_n', 'lt_total', 'tbt_est', 'inp' ) ) );
		return self::section( 'long_tasks', array( 'group', 'n', 'lt_n_p75', 'lt_total_p75', 'tbt_est_p75', 'inp_p75', 'quality' ), $rows, array( 'Long tasks (> 50 ms) from the Long Tasks API (Chromium). tbt_est is an estimate (sum of task time above 50 ms after FCP until the page was hidden), not Lighthouse TBT and not a Core Web Vital.' ) );
	}

	/**
	 * Resources.
	 */
	private function s_resources(): array {
		$rows   = $this->rum_rows( 'pt:', array( 'js_n', 'css_n', 'img_n', 'js_kb', 'css_kb', 'img_kb', 'res_kb', 'slow_res', 'third', 'dom' ), 50 );
		$notes  = array( 'Median (p50) per page view. Transfer sizes are 0 for cached and for cross-origin resources without Timing-Allow-Origin, so KB values are lower bounds.' );
		$slow   = (array) ( $this->data->count['rum']['slowest'] ?? array() );
		foreach ( $slow as $pt => $types ) {
			$notes[] = 'Largest time share by category on ' . ( '' === $pt ? 'unknown' : $pt ) . ': ' . self::kv( (array) $types );
		}
		$el = (array) ( $this->data->count['rum']['lcp_el'] ?? array() );
		if ( $el ) {
			$notes[] = 'LCP element types: ' . self::kv( $el );
		}
		return self::section( 'resources', array( 'group', 'n', 'js_n_p50', 'css_n_p50', 'img_n_p50', 'js_kb_p50', 'css_kb_p50', 'img_kb_p50', 'res_kb_p50', 'slow_res_p50', 'third_p50', 'dom_p50', 'quality' ), $rows, $notes );
	}

	/**
	 * Cache.
	 */
	private function s_cache(): array {
		$c    = (array) ( $this->data->count['cache'] ?? array() );
		$rum  = (array) ( $this->data->count['rum']['corr'] ?? array() );
		$oc   = $this->data->agg['cache']['oc_ratio'] ?? null;
		$op   = $this->data->agg['cache']['opcache_hit'] ?? null;
		$rows = array(
			array( 'indicator' => 'Object cache type(s)', 'value' => self::kv( (array) ( $c['type'] ?? array() ) ), 'note' => 'From sampled requests' ),
			array( 'indicator' => 'Object cache hit ratio p50 / p5 (%)', 'value' => $oc ? self::r( $oc->percentile( 50 ) ) . ' / ' . self::r( $oc->percentile( 5 ) ) : 'unknown', 'note' => 'Per request, since the monitor started' ),
			array( 'indicator' => 'OPcache hit rate p50 (%)', 'value' => $op ? self::r( $op->percentile( 50 ), 2 ) : 'unknown', 'note' => 'Server-wide value read on sampled requests' ),
			array( 'indicator' => 'Guest GET page views executed by PHP (est.)', 'value' => (int) round( (float) ( $c['guest_get'] ?? 0 ) ), 'note' => 'Page cache did not serve these: miss, bypass or warm-up' ),
			array( 'indicator' => '…of which carried bypass cookies (est.)', 'value' => self::kv( (array) ( $c['bypass'] ?? array() ) ), 'note' => 'Cookie names only (cart/session/login)' ),
			array( 'indicator' => '…of which had no bypass indicator (est.)', 'value' => (int) round( (float) ( $c['no_bypass_indicator'] ?? 0 ) ), 'note' => 'Likely cache misses or warm-ups; check cache lifespan, purge frequency, preload' ),
			array( 'indicator' => '…DONOTCACHEPAGE set (est.)', 'value' => (int) round( (float) ( $c['donotcache'] ?? 0 ) ), 'note' => 'A plugin asked page caches to skip this response' ),
			array( 'indicator' => 'Browser navigations: direct PHP / cached copy / no server header', 'value' => (int) ( $rum['direct'] ?? 0 ) . ' / ' . (int) ( $rum['cached_response'] ?? 0 ) . ' / ' . (int) ( $rum['uncorrelated'] ?? 0 ), 'note' => 'No header usually means a page-cache file served without PHP (WP Rocket) — a likely hit, not proven' ),
		);
		return self::section( 'cache', array( 'indicator', 'value', 'note' ), $rows, array( 'Full-page cache hits (Cloudflare, Varnish, WP Rocket files) never reach PHP, so PHP-side figures describe only misses and bypasses. Unknown values are reported as unknown, never as misses.', 'For cache hit rates use access logs (scripts/import-access-log.php) or the Cloudflare/Varnish statistics.' ) );
	}

	/**
	 * Memory.
	 */
	private function s_memory(): array {
		$rows = array();
		foreach ( $this->req( 'class:' ) as $class => $g ) {
			$d      = $g['m']['mem'] ?? null;
			$rows[] = array( 'class' => $class, 'n' => $g['n'] ) + $this->dcols( $d, 'mb_', array( 50, 95, 99 ) ) + array( 'mb_max' => $d ? self::r( $d->max ) : null );
		}
		foreach ( (array) ( $this->data->agg['page'] ?? array() ) as $pt => $m ) {
			$d      = $m['mem'] ?? null;
			$rows[] = array( 'class' => 'page:' . $pt, 'n' => $d ? $d->n : 0 ) + $this->dcols( $d, 'mb_', array( 50, 95, 99 ) ) + array( 'mb_max' => $d ? self::r( $d->max ) : null );
		}
		return self::section( 'memory', array( 'class', 'n', 'mb_p50', 'mb_p95', 'mb_p99', 'mb_max' ), $this->top( $rows, 'mb_p95' ), array( 'memory_get_peak_usage() at shutdown (PHP allocator, not real RSS). Global SAVEQUERIES inflates this figure.' ) );
	}

	/**
	 * Errors.
	 */
	private function s_errors(): array {
		$rows = array();
		foreach ( (array) ( $this->data->agg['errors'] ?? array() ) as $e ) {
			$rows[] = array( 'component' => $e['component'], 'type' => $e['type'], 'count' => $e['n'], 'where' => $e['file'] . ':' . $e['line'], 'message' => $e['message'], 'classes' => implode( ',', array_keys( $e['classes'] ) ), 'last' => $e['last'] );
		}
		$status = array();
		foreach ( $this->req( 'class:' ) as $class => $g ) {
			$status[] = $class . ': ' . self::kv( $g['status'] );
		}
		return self::section( 'errors', array( 'component', 'type', 'count', 'where', 'message', 'classes', 'last' ), $this->top( $rows, 'count' ), array( 'Fatal PHP errors only (messages sanitised). Warnings and notices are not captured, because capturing them would need an error handler that changes behaviour.', 'HTTP status of sampled requests — ' . implode( ' | ', $status ) ) );
	}

	/**
	 * Overhead.
	 */
	private function s_overhead(): array {
		$rows = array();
		foreach ( $this->req( 'class:' ) as $class => $g ) {
			$rows[] = array( 'class' => $class, 'n' => $g['n'] ) + $this->dcols( $g['m']['over'] ?? null, 'ms_', array( 50, 95 ) ) + $this->dcols( $g['m']['overshare'] ?? null, 'pct_', array( 50, 95 ) );
		}
		return self::section( 'overhead', array( 'class', 'n', 'ms_p50', 'ms_p95', 'pct_p50', 'pct_p95' ), $rows, array( 'Measured on fully sampled requests: bootstrap + marker callbacks + estimated hook dispatch for markers + finalisation. Log write time is not included in the record itself; see docs/performance-benchmarks.md for end-to-end measurements. Unsampled requests pay only the bootstrap and one shutdown callback.', 'over_budget requests: ' . (int) ( $this->data->count['over_budget'] ?? 0 ) ) );
	}

	/**
	 * Server correlation.
	 */
	private function s_server_correlation(): array {
		$srv  = (array) ( $this->data->agg['server'] ?? array() );
		$fm   = (array) ( $this->data->agg['minute'] ?? array() );
		$rows = array();
		foreach ( (array) ( $this->data->agg['server_dist'] ?? array() ) as $k => $d ) {
			$x = array();
			$y = array();
			foreach ( $srv as $m => $vals ) {
				if ( isset( $vals[ $k ], $fm[ $m ] ) && $fm[ $m ]['n'] > 0 ) {
					$x[] = $vals[ $k ];
					$y[] = $fm[ $m ]['sum'] / $fm[ $m ]['n'];
				}
			}
			$rows[] = array( 'metric' => $k, 'samples' => $d->n, 'p50' => self::r( $d->percentile( 50 ), 2 ), 'p95' => self::r( $d->percentile( 95 ), 2 ), 'max' => self::r( $d->max, 2 ), 'overlap_minutes' => count( $x ), 'pearson_r_vs_mean_ms' => count( $x ) >= 10 ? self::r( self::pearson( $x, $y ), 3 ) : null );
		}
		foreach ( $this->data->events as $event => $minutes ) {
			foreach ( (array) ( $this->data->agg['server_dist'] ?? array() ) as $k => $unused ) {
				$with    = array();
				$without = array();
				foreach ( $srv as $m => $vals ) {
					if ( isset( $vals[ $k ] ) ) {
						if ( isset( $minutes[ $m ] ) ) {
							$with[] = $vals[ $k ];
						} else {
							$without[] = $vals[ $k ];
						}
					}
				}
				if ( $with && $without ) {
					$rows[] = array( 'metric' => $k, 'event' => $event, 'minutes_with' => count( $with ), 'mean_with' => self::r( array_sum( $with ) / count( $with ), 2 ), 'minutes_without' => count( $without ), 'mean_without' => self::r( array_sum( $without ) / count( $without ), 2 ), 'quality' => count( $with ) < 10 || count( $without ) < 10 ? 'INSUFFICIENT' : 'ok' );
				}
			}
		}
		return self::section( 'server_correlation', array( 'event', 'minutes_with', 'mean_with', 'minutes_without', 'mean_without', 'quality', 'metric', 'samples', 'p50', 'p95', 'max', 'overlap_minutes', 'pearson_r_vs_mean_ms' ), $rows, array( 'Server snapshots come from scripts/collect-server-metrics.sh (optional). r = Pearson correlation between the server metric and the mean duration of sampled frontend/AJAX requests in the same UTC minute; needs ≥ 10 overlapping minutes. Event rows compare the metric in minutes where sampled monitoring saw the event with minutes where it did not. These are observed co-occurrences; none of them confirms causation, and unsampled events are invisible.' ) );
	}

	/**
	 * Pearson correlation.
	 *
	 * @param array $x X.
	 * @param array $y Y.
	 */
	public static function pearson( array $x, array $y ): ?float {
		$n = count( $x );
		if ( $n < 2 || count( $y ) !== $n ) {
			return null;
		}
		$mx  = array_sum( $x ) / $n;
		$my  = array_sum( $y ) / $n;
		$sxy = 0.0;
		$sxx = 0.0;
		$syy = 0.0;
		for ( $i = 0; $i < $n; $i++ ) {
			$sxy += ( $x[ $i ] - $mx ) * ( $y[ $i ] - $my );
			$sxx += ( $x[ $i ] - $mx ) ** 2;
			$syy += ( $y[ $i ] - $my ) ** 2;
		}
		return ( $sxx > 0 && $syy > 0 ) ? $sxy / sqrt( $sxx * $syy ) : null;
	}

	/**
	 * Slow summaries.
	 */
	private function s_slow_summaries(): array {
		$rows = array();
		foreach ( (array) ( $this->data->agg['summary'] ?? array() ) as $s ) {
			$rows[] = array( 'class' => $s['class'], 'route' => $s['route'], 'page_type' => $s['pt'], 'count' => $s['n'], 'errors' => $s['errors'], 'p50_ms' => self::r( $s['dur']->percentile( 50 ) ), 'max_ms' => self::r( $s['dur']->max ) );
		}
		return self::section( 'slow_summaries', array( 'class', 'route', 'page_type', 'count', 'errors', 'p50_ms', 'max_ms' ), $this->top( $rows, 'count' ), array( 'One-line records for requests that were not sampled but were slow or failed. They are a biased selection (only slow/failing), so they are never mixed into percentiles. Counts are actual, not estimates.' ) );
	}

	/**
	 * Recommendations.
	 */
	private function s_recommendations(): array {
		$rows = ( new OptimisationAnalyser( $this->data, $this->min ) )->recommendations();
		return self::section( 'recommendations', array( 'component', 'impact', 'routes', 'hook_or_callback', 'dependencies', 'risks', 'approach', 'tests', 'rollback' ), $rows, array( 'Analysis only. Nothing here is applied automatically. Each item needs its own staging test plan; see docs/optimisation-analysis.md.' ) );
	}

	/**
	 * Completeness.
	 */
	private function s_completeness(): array {
		$c    = $this->data->count;
		$rows = array(
			array( 'item' => 'Records by kind', 'value' => self::kv( (array) ( $c['kinds'] ?? array() ) ) ),
			array( 'item' => 'Sampling rates seen (class.rate=count)', 'value' => self::flat( (array) ( $c['sr'] ?? array() ) ) ),
			array( 'item' => 'Collector states (collector.state=count)', 'value' => self::flat( (array) ( $c['collectors'] ?? array() ) ) ),
			array( 'item' => 'Other instrumentation seen in requests', 'value' => self::kv( (array) ( $c['other_monitors'] ?? array() ) ) ),
			array( 'item' => 'Finalised by', 'value' => self::kv( (array) ( $c['end'] ?? array() ) ) ),
			array( 'item' => 'Truncated records', 'value' => (int) ( $c['truncated'] ?? 0 ) ),
			array( 'item' => 'Incomplete lifecycle frames (hook exited before its end marker, e.g. wc-ajax handlers that exit inside template_redirect)', 'value' => (int) ( $c['lifecycle']['incomplete'] ?? 0 ) ),
			array( 'item' => 'Deep-profiled requests', 'value' => (int) ( $c['deep'] ?? 0 ) ),
			array( 'item' => 'RUM beacons / duplicates dropped', 'value' => (int) ( $c['rum']['n'] ?? 0 ) . ' / ' . (int) ( $c['rum']['duplicates'] ?? 0 ) ),
			array( 'item' => 'RUM page visibility at start', 'value' => self::kv( (array) ( $c['rum']['vis'] ?? array() ) ) ),
			array( 'item' => 'RUM navigation types', 'value' => self::kv( (array) ( $c['rum']['nav'] ?? array() ) ) ),
			array( 'item' => 'Server metric snapshots', 'value' => (int) ( $c['server']['samples'] ?? 0 ) ),
			array( 'item' => 'Log lines read / bad / outside window', 'value' => $this->reader->stats['lines'] . ' / ' . $this->reader->stats['bad'] . ' / ' . $this->reader->stats['out_of_window'] ),
			array( 'item' => 'Record limit hit', 'value' => empty( $c['record_limit_hit'] ) ? 'no' : 'yes (report incomplete)' ),
		);
		return self::section(
			'completeness',
			array( 'item', 'value' ),
			$rows,
			array(
				'Not observable from PHP: full-page cache hits, PHP-FPM queue time, time before the MU plugin loaded (only its total via REQUEST_TIME_FLOAT), non-WordPress HTTP clients, PHP warnings.',
				'Other instrumentation active during the window distorts timings; remove it for clean measurements.',
				'Full list: docs/known-limitations.md.',
			)
		);
	}

	/**
	 * Flatten nested counters.
	 *
	 * @param array  $a Array.
	 * @param string $p Prefix.
	 */
	private static function flat( array $a, string $p = '' ): string {
		$out = array();
		foreach ( $a as $k => $v ) {
			$key = '' === $p ? (string) $k : $p . '.' . $k;
			if ( is_array( $v ) ) {
				$out[] = self::flat( $v, $key );
			} else {
				$out[] = $key . '=' . ( is_float( $v ) ? round( $v, 1 ) : $v );
			}
		}
		return implode( ', ', array_filter( $out ) );
	}

	/**
	 * Flat key metrics for snapshots and comparisons.
	 */
	public function key_metrics(): array {
		$m = array();
		foreach ( $this->data->req as $k => $g ) {
			if ( 0 === strpos( $k, 'route:' ) && $g['n'] < 5 ) {
				continue;
			}
			$d = $g['m']['dur'] ?? null;
			if ( ! $d ) {
				continue;
			}
			foreach ( array( 50, 75, 95 ) as $p ) {
				$m[ $k . '.p' . $p ] = array( 'v' => self::r( $d->percentile( $p ) ), 'n' => $g['n'] );
			}
			$m[ $k . '.err_pct' ]  = array( 'v' => self::pct( $g['err'], $g['w'] ), 'n' => $g['n'] );
			if ( isset( $g['m']['q'] ) ) {
				$m[ $k . '.queries_p50' ] = array( 'v' => self::r( $g['m']['q']->percentile( 50 ), 0 ), 'n' => $g['n'] );
			}
			if ( isset( $g['m']['mem'] ) ) {
				$m[ $k . '.mem_p95_mb' ] = array( 'v' => self::r( $g['m']['mem']->percentile( 95 ) ), 'n' => $g['n'] );
			}
		}
		foreach ( (array) ( $this->data->agg['rum'] ?? array() ) as $g => $ms ) {
			if ( 0 === strpos( $g, 'tierpt:' ) || 0 === strpos( $g, 'devpt:' ) ) {
				continue;
			}
			foreach ( array( 'lcp', 'inp', 'cls', 'ttfb', 'fcp', 'tbt_est', 'js_kb' ) as $k ) {
				if ( isset( $ms[ $k ] ) && $ms[ $k ]->n ) {
					$m[ 'rum:' . $g . '.' . $k . '.p75' ] = array( 'v' => self::r( $ms[ $k ]->percentile( 75 ), 'cls' === $k ? 3 : 1 ), 'n' => $ms[ $k ]->n );
				}
			}
		}
		foreach ( (array) ( $this->data->agg['plugin'] ?? array() ) as $slug => $pm ) {
			if ( isset( $pm['ms'] ) && $pm['ms']->n >= 5 ) {
				$m[ 'plugin:' . $slug . '.p50' ] = array( 'v' => self::r( $pm['ms']->percentile( 50 ), 2 ), 'n' => $pm['ms']->n );
			}
		}
		foreach ( (array) ( $this->data->agg['hook'] ?? array() ) as $hook => $hm ) {
			if ( isset( $hm['ms'] ) && $hm['ms']->n >= 5 ) {
				$m[ 'hook:' . $hook . '.p75' ] = array( 'v' => self::r( $hm['ms']->percentile( 75 ), 2 ), 'n' => $hm['ms']->n );
			}
		}
		ksort( $m );
		return $m;
	}

	/**
	 * Generic grouped view (--group-by).
	 *
	 * @param string $by page|route|class|device|hour|endpoint|plugin|hook|tier.
	 */
	public function grouped( string $by ): array {
		$this->load();
		$rows = array();
		switch ( $by ) {
			case 'plugin':
				return $this->s_plugin_loading();
			case 'hook':
				return $this->s_hooks();
			case 'tier':
			case 'device-tier':
				return $this->s_rum_by_tier();
			case 'hour':
				foreach ( (array) ( $this->data->agg['hour'] ?? array() ) as $h => $d ) {
					$rows[] = array( 'name' => $h . ':00Z', 'n' => $d->n, 'est_total' => (int) round( $d->population() ), 'p50_ms' => self::r( $d->percentile( 50 ) ), 'p95_ms' => self::r( $d->percentile( 95 ) ), 'max_ms' => self::r( $d->max ) );
				}
				ksort( $rows );
				return self::section( 'executive', array( 'name', 'n', 'est_total', 'p50_ms', 'p95_ms', 'max_ms' ), $rows, array( 'Grouped by UTC hour (all sampled classes).' ) );
			case 'page':
				$prefix = 'group:page:';
				break;
			case 'class':
				$prefix = 'class:';
				break;
			case 'device':
				return $this->s_mobile_vs_desktop();
			case 'endpoint':
				return $this->s_slow_ajax();
			default:
				$prefix = 'route:';
		}
		foreach ( $this->data->req as $k => $g ) {
			if ( 0 === strpos( $k, $prefix ) ) {
				$rows[] = $this->reqrow( substr( $k, strlen( $prefix ) ), $g );
			}
		}
		return self::section( 'slow_pages', array( 'name', 'n', 'est_total', 'avg_ms', 'p50_ms', 'p75_ms', 'p95_ms', 'p99_ms', 'max_ms', 'err_pct', 'slow_pct', 'quality' ), $this->top( $rows, 'p75_ms' ), array( 'Grouped by ' . $by . '.' ) );
	}
}
