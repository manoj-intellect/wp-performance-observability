<?php
/**
 * Database collector.
 *
 * Basic mode: query counts (no extra work per query).
 * Detailed mode (sampled requests only): defines SAVEQUERIES for *this request*
 * at MU-plugin time when it is not defined yet, so wpdb records every later
 * query. Queries that ran before are counted as unobserved. wp-config.php is
 * never changed and no extra query is run.
 *
 * @package WPO
 */

namespace WPO\Collectors;

use WPO\Core\RequestContext;
use WPO\Support\SqlFingerprint;

/**
 * Database collector.
 */
final class DatabaseCollector extends AbstractCollector {

	/** @var int|null */
	private $start_queries = null;

	/** @var int index into $wpdb->queries where observation began */
	private $start_index = 0;

	/** @var string */
	private $timing = 'none';

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'database';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return 'Database';
	}

	/**
	 * {@inheritDoc}
	 */
	public function available(): bool {
		return isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function start( RequestContext $ctx ): void {
		global $wpdb;
		$this->start_queries = isset( $wpdb->num_queries ) ? (int) $wpdb->num_queries : null;
		$this->start_index   = is_array( $wpdb->queries ?? null ) ? count( $wpdb->queries ) : 0;
		if ( defined( 'SAVEQUERIES' ) ) {
			$this->timing = SAVEQUERIES ? 'global_savequeries' : 'disabled_by_constant';
			return;
		}
		if ( $ctx->db_detailed && $this->s->config->get( 'database.define_savequeries', true ) ) {
			define( 'SAVEQUERIES', true );
			$ctx->flags['savequeries_by_wpo'] = true;
			$this->timing                     = 'savequeries_sampled';
		}
		if ( 'savequeries_sampled' === $this->timing && $this->s->config->get( 'database.attribute_component', true ) ) {
			$this->attribute();
		}
	}

	/**
	 * Attach the calling component to each recorded query (WordPress 5.3+ custom query data).
	 */
	private function attribute(): void {
		$own = $this->s->ownership;
		add_filter(
			'log_query_custom_data',
			static function ( $data ) use ( $own ) {
				$data = is_array( $data ) ? $data : array();
				foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 40 ) as $f ) { // phpcs:ignore
					$file = isset( $f['file'] ) ? str_replace( '\\', '/', $f['file'] ) : '';
					if ( '' === $file || false !== strpos( $file, '/wp-includes/' ) || false !== strpos( $file, 'performance-observability' ) ) {
						continue;
					}
					$owner                 = $own->owner_of_file( $file );
					// index.php, wp-blog-header.php and friends sit in the WordPress root.
					$data['wpo_component'] = 'unknown' === $owner && defined( 'ABSPATH' ) && rtrim( dirname( $file ), '/' ) === rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) ? 'core' : $owner;
					break;
				}
				return $data;
			},
			PHP_INT_MAX,
			1
		);
	}

	/**
	 * Workload category of a fingerprint.
	 *
	 * @param string $fp Fingerprint.
	 */
	public static function category( string $fp ): string {
		foreach ( array( 'action_scheduler' => '/actionscheduler_/', 'product_lookup' => '/wc_product_(meta|attributes)_lookup/', 'product_meta' => '/postmeta/', 'options' => '/\w*options\b/', 'orders' => '/wc_order|woocommerce_order/' ) as $name => $re ) {
			if ( preg_match( $re, $fp ) ) {
				return $name;
			}
		}
		return 'other';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function collect( RequestContext $ctx ): array {
		global $wpdb;
		$total   = isset( $wpdb->num_queries ) ? (int) $wpdb->num_queries : null;
		$summary = array(
			'queries'          => $total,
			'before_monitor'   => $ctx->loader_queries,
			'timing'           => $this->timing,
		);
		$queries = is_array( $wpdb->queries ?? null ) ? $wpdb->queries : array();
		if ( ! $queries || 'none' === $this->timing || 'disabled_by_constant' === $this->timing ) {
			return array( 'summary' => $summary );
		}
		$observed = array_slice( $queries, 'savequeries_sampled' === $this->timing ? 0 : $this->start_index );
		$time     = 0.0;
		foreach ( $observed as $q ) {
			$time += isset( $q[1] ) ? (float) $q[1] : 0.0;
		}
		$summary['observed']    = count( $observed );
		$summary['unobserved']  = null !== $total ? max( 0, $total - count( $observed ) ) : null;
		$summary['time_ms']     = round( $time * 1000, 3 );
		if ( ! $ctx->db_detailed ) {
			return array( 'summary' => $summary );
		}

		$slow_ms = (float) $this->s->config->get( 'thresholds.slow_query_ms', 50 );
		$fps     = array();
		$exact   = array();
		$slow    = array();
		$ops     = array();
		foreach ( $observed as $q ) {
			$sql = (string) ( $q[0] ?? '' );
			$ms  = round( (float) ( $q[1] ?? 0 ) * 1000, 3 );
			$fp  = SqlFingerprint::normalise( $sql );
			$h   = SqlFingerprint::hash( $fp );
			$ex  = md5( $sql );
			$dup = isset( $exact[ $ex ] );
			$exact[ $ex ] = ( $exact[ $ex ] ?? 0 ) + 1;
			if ( ! isset( $fps[ $h ] ) ) {
				$fps[ $h ] = array(
					'fp'     => $fp,
					'op'     => SqlFingerprint::operation( $fp ),
					'tables' => SqlFingerprint::tables( $fp ),
					'count'  => 0,
					'ms'     => 0.0,
					'max_ms' => 0.0,
					'caller' => SqlFingerprint::caller( (string) ( $q[2] ?? '' ) ),
					'component' => (string) ( $q[4]['wpo_component'] ?? ( $this->s->config->get( 'database.attribute_component', true ) ? 'core' : 'unknown' ) ),
					'category'  => self::category( $fp ),
					'dupes'     => 0,
				);
			}
			++$fps[ $h ]['count'];
			$fps[ $h ]['dupes'] += $dup ? 1 : 0;
			$fps[ $h ]['ms']     += $ms;
			$fps[ $h ]['max_ms']  = max( $fps[ $h ]['max_ms'], $ms );
			$op                   = $fps[ $h ]['op'];
			$ops[ $op ]           = ( $ops[ $op ] ?? 0 ) + 1;
			if ( $ms >= $slow_ms ) {
				$slow[] = array( 'hash' => $h, 'ms' => $ms, 'caller' => $fps[ $h ]['caller'] );
			}
		}
		uasort(
			$fps,
			static function ( $a, $b ) {
				return $b['ms'] <=> $a['ms'];
			}
		);
		usort(
			$slow,
			static function ( $a, $b ) {
				return $b['ms'] <=> $a['ms'];
			}
		);
		$dupes = 0;
		foreach ( $exact as $n ) {
			if ( $n > 1 ) {
				$dupes += $n - 1;
			}
		}
		$repeated = 0;
		foreach ( $fps as $f ) {
			if ( $f['count'] >= 5 ) {
				++$repeated;
			}
		}
		$n1     = 0;
		$n1_min = (int) $this->s->config->get( 'database.n_plus_one_threshold', 10 );
		foreach ( $fps as &$f ) {
			// The same statement shape with different values, many times in one request.
			if ( 'select' === $f['op'] && $f['count'] - $f['dupes'] >= $n1_min ) {
				$f['n_plus_one'] = true;
				++$n1;
			}
		}
		unset( $f );
		$summary['n_plus_one']        = $n1;
		$summary['fingerprints']      = count( $fps );
		$summary['duplicate_queries'] = $dupes;
		$summary['repeated_patterns'] = $repeated;
		$summary['slow']              = count( $slow );
		$summary['ops']               = $ops;
		$top = array();
		foreach ( array_slice( $fps, 0, (int) $this->s->config->get( 'database.max_fingerprints', 25 ), true ) as $h => $f ) {
			$f['hash']   = $h;
			$f['ms']     = round( $f['ms'], 3 );
			$top[]       = $f;
		}
		$record = array(
			'timing'       => $this->timing,
			'observed'     => count( $observed ),
			'unobserved'   => $summary['unobserved'],
			'time_ms'      => $summary['time_ms'],
			'fingerprints' => $top,
			'slow'         => array_slice( $slow, 0, (int) $this->s->config->get( 'database.max_slow_queries', 10 ) ),
			'duplicates'   => $dupes,
			'ops'          => $ops,
		);
		return array( 'summary' => $summary, 'records' => array( 'database' => array( $record ) ) );
	}
}
