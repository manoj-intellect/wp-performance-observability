<?php
/**
 * Hook boundary tracker: one pair of marker callbacks per watched hook.
 *
 * Markers are added at PHP_INT_MIN and PHP_INT_MAX. They take one argument and
 * return it unchanged, so filters keep their value and actions ignore the return.
 * Registered callbacks are never replaced or wrapped.
 *
 * Nesting: a frame stack attributes time of nested watched hooks to the
 * parent's "child" time, so exclusive times never double count.
 *
 * @package WPO
 */

namespace WPO\Profilers;

use WPO\Core\Clock;
use WPO\Core\RequestContext;
use WPO\Support\Ownership;
use WPO\Support\QueryMeter;

/**
 * Boundary tracker shared by the lifecycle, hook and WooCommerce collectors.
 */
final class BoundaryTracker {

	/** @var RequestContext */
	private $ctx;

	/** @var array<string,bool> */
	private $watched = array();

	/** @var array<int,array> open frames */
	private $stack = array();

	/** @var array<string,array> hook => stats */
	private $stats = array();

	/** @var array<int,array> top-level timeline (first occurrences) */
	private $timeline = array();

	/** @var array<string,array<int,callable>> */
	private $start_listeners = array();

	/** @var array<string,array<int,callable>> */
	private $end_listeners = array();

	/** @var array<int,bool> spl_object_id of our own marker closures */
	private $own = array();

	/** @var int ns spent inside our markers */
	private $overhead_ns = 0;

	/** @var int marker invocations */
	private $marker_calls = 0;

	/** @var array<string,bool> hooks whose inventory to capture */
	private $inventory_hooks = array();

	/** @var array<string,array> */
	private $inventory = array();

	/** @var Ownership|null */
	private $ownership;

	/** @var int */
	private $unmatched_end = 0;

	/** @var int */
	private $timeline_cap = 200;

	/**
	 * Constructor.
	 *
	 * @param RequestContext $ctx Context.
	 * @param Ownership|null $ownership Ownership resolver for inventories.
	 */
	public function __construct( RequestContext $ctx, ?Ownership $ownership = null ) {
		$this->ctx       = $ctx;
		$this->ownership = $ownership;
	}

	/**
	 * Watch a hook (idempotent).
	 *
	 * @param string $hook Hook.
	 * @param bool   $inventory Capture a callback inventory at first run.
	 */
	public function watch( string $hook, bool $inventory = false ): void {
		if ( $inventory ) {
			$this->inventory_hooks[ $hook ] = true;
		}
		if ( isset( $this->watched[ $hook ] ) || ! function_exists( 'add_filter' ) ) {
			return;
		}
		$this->watched[ $hook ] = true;
		$self                   = $this;
		$start                  = static function ( $value = null ) use ( $self, $hook ) {
			$self->open( $hook );
			return $value;
		};
		$end                    = static function ( $value = null ) use ( $self, $hook ) {
			$self->close( $hook );
			return $value;
		};
		$this->own[ spl_object_id( $start ) ] = true;
		$this->own[ spl_object_id( $end ) ]   = true;
		add_filter( $hook, $start, PHP_INT_MIN, 1 );
		add_filter( $hook, $end, PHP_INT_MAX, 1 );
	}

	/**
	 * Is the callable one of our markers?
	 *
	 * @param mixed $fn Callable.
	 */
	public function is_own( $fn ): bool {
		return is_object( $fn ) && isset( $this->own[ spl_object_id( $fn ) ] );
	}

	/**
	 * Register a closure as our own (deep-mode markers).
	 *
	 * @param object $fn Closure.
	 */
	public function mark_own( $fn ): void {
		if ( is_object( $fn ) ) {
			$this->own[ spl_object_id( $fn ) ] = true;
		}
	}

	/**
	 * Listen to frame start/end of a watched hook.
	 *
	 * @param string        $hook Hook.
	 * @param callable|null $on_start fn(string $hook, int $depth).
	 * @param callable|null $on_end fn(string $hook, array $frame).
	 */
	public function listen( string $hook, ?callable $on_start, ?callable $on_end ): void {
		if ( $on_start ) {
			$this->start_listeners[ $hook ][] = $on_start;
		}
		if ( $on_end ) {
			$this->end_listeners[ $hook ][] = $on_end;
		}
	}

	/**
	 * Start marker body.
	 *
	 * @param string $hook Hook.
	 */
	public function open( string $hook ): void {
		$t0 = Clock::ns();
		++$this->marker_calls;
		// 'shutdown' runs after the request body ended, so frames still open here were
		// left by exit()/wp_die(): an expected early exit, not an instrumentation failure.
		if ( 'shutdown' === $hook && $this->stack ) {
			while ( $this->stack ) {
				$this->finish( array_pop( $this->stack ), $t0, false, true );
			}
		}
		$depth = count( $this->stack );
		$db    = QueryMeter::totals();
		$frame = array(
			'db'      => $db['ms'],
			'peak'    => memory_get_peak_usage(),
			'hook'    => $hook,
			'start'   => $t0,
			'mem'     => memory_get_usage(),
			'queries' => self::queries(),
			'child'   => 0,
			'depth'   => $depth,
		);
		if ( ! isset( $this->stats[ $hook ] ) ) {
			$this->stats[ $hook ] = array(
				'count'      => 0,
				'total_ns'   => 0,
				'excl_ns'    => 0,
				'max_ns'     => 0,
				'mem'        => 0,
				'queries'    => 0,
				'first_ns'   => $t0,
				'last_end'   => 0,
				'incomplete' => 0,
				'exited'     => 0,
				'db_ms'      => null,
				'peak'       => 0,
				'nested'     => 0,
				'callbacks'  => null,
			);
			if ( isset( $this->inventory_hooks[ $hook ] ) ) {
				$this->capture_inventory( $hook );
			}
		}
		if ( $depth > 0 ) {
			++$this->stats[ $hook ]['nested'];
		}
		$this->stack[] = $frame;
		if ( 0 === $depth && count( $this->timeline ) < $this->timeline_cap ) {
			$this->timeline[] = array( 'hook' => $hook, 'start' => $t0, 'end' => null );
		}
		if ( isset( $this->start_listeners[ $hook ] ) ) {
			foreach ( $this->start_listeners[ $hook ] as $fn ) {
				try {
					$fn( $hook, $depth );
				} catch ( \Throwable $e ) {
					unset( $e );
				}
			}
		}
		$this->overhead_ns += Clock::ns() - $t0;
	}

	/**
	 * End marker body.
	 *
	 * @param string $hook Hook.
	 */
	public function close( string $hook ): void {
		$t0 = Clock::ns();
		++$this->marker_calls;
		$found = null;
		for ( $i = count( $this->stack ) - 1; $i >= 0; $i-- ) {
			if ( $this->stack[ $i ]['hook'] === $hook ) {
				$found = $i;
				break;
			}
		}
		if ( null === $found ) {
			++$this->unmatched_end;
			$this->overhead_ns += Clock::ns() - $t0;
			return;
		}
		// Frames opened after this one but never closed (exception or missing end marker).
		while ( count( $this->stack ) - 1 > $found ) {
			$this->finish( array_pop( $this->stack ), $t0, true );
		}
		$this->finish( array_pop( $this->stack ), $t0, false );
		$this->overhead_ns += Clock::ns() - $t0;
	}

	/**
	 * Account a closed frame.
	 *
	 * @param array $frame Frame.
	 * @param int   $now Now ns.
	 * @param bool  $incomplete Closed implicitly.
	 */
	private function finish( array $frame, int $now, bool $incomplete, bool $exited = false ): void {
		$hook = $frame['hook'];
		$incl = max( 0, $now - $frame['start'] );
		$excl = max( 0, $incl - $frame['child'] );
		$s    = &$this->stats[ $hook ];
		++$s['count'];
		$s['total_ns'] += $incl;
		$s['excl_ns']  += $excl;
		$s['max_ns']    = max( $s['max_ns'], $incl );
		$s['mem']      += memory_get_usage() - $frame['mem'];
		$q              = self::queries();
		if ( null !== $q && null !== $frame['queries'] ) {
			$s['queries'] += $q - $frame['queries'];
		}
		$db = QueryMeter::totals()['ms'];
		if ( null !== $db && null !== $frame['db'] ) {
			$s['db_ms'] = (float) $s['db_ms'] + $db - $frame['db'];
		}
		// How far the request's peak memory rose while this hook ran.
		$s['peak']    += max( 0, memory_get_peak_usage() - $frame['peak'] );
		$s['exited']  += $exited ? 1 : 0;
		$s['last_end'] = $now;
		if ( $incomplete ) {
			++$s['incomplete'];
		}
		unset( $s );
		$n = count( $this->stack );
		if ( $n > 0 ) {
			$this->stack[ $n - 1 ]['child'] += $incl;
		} else {
			for ( $i = count( $this->timeline ) - 1; $i >= 0; $i-- ) {
				if ( $this->timeline[ $i ]['hook'] === $hook && null === $this->timeline[ $i ]['end'] ) {
					$this->timeline[ $i ]['end'] = $now;
					break;
				}
			}
		}
		if ( isset( $this->end_listeners[ $hook ] ) ) {
			$frame['incl_ns']    = $incl;
			$frame['excl_ns']    = $excl;
			$frame['end']        = $now;
			$frame['incomplete'] = $incomplete;
			foreach ( $this->end_listeners[ $hook ] as $fn ) {
				try {
					$fn( $hook, $frame );
				} catch ( \Throwable $e ) {
					unset( $e );
				}
			}
		}
	}

	/**
	 * Close all open frames as incomplete (finalisation on fatal or early exit).
	 */
	public function close_all( bool $exited = false ): int {
		$now = Clock::ns();
		$n   = 0;
		while ( $this->stack ) {
			$this->finish( array_pop( $this->stack ), $now, ! $exited, $exited );
			++$n;
		}
		return $n;
	}

	/**
	 * Inventory of callbacks on a hook (excluding our markers).
	 *
	 * @param string $hook Hook.
	 */
	public function capture_inventory( string $hook ): void {
		global $wp_filter;
		if ( empty( $wp_filter[ $hook ] ) || ! is_object( $wp_filter[ $hook ] ) || ! isset( $wp_filter[ $hook ]->callbacks ) ) {
			return;
		}
		$count      = 0;
		$owners     = array();
		$priorities = array();
		foreach ( $wp_filter[ $hook ]->callbacks as $priority => $items ) {
			foreach ( $items as $idx => $item ) {
				if ( $this->is_own( $item['function'] ) || 0 === strpos( (string) $idx, 'wpo_' ) ) {
					continue;
				}
				++$count;
				$p                = PHP_INT_MIN === $priority ? 'min' : ( PHP_INT_MAX === $priority ? 'max' : (string) $priority );
				$priorities[ $p ] = ( $priorities[ $p ] ?? 0 ) + 1;
				if ( $this->ownership ) {
					$o            = $this->ownership->resolve( $item['function'], (string) $idx )['owner'];
					$owners[ $o ] = ( $owners[ $o ] ?? 0 ) + 1;
				}
			}
		}
		arsort( $owners );
		$this->inventory[ $hook ] = array( 'callbacks' => $count, 'owners' => $owners, 'priorities' => $priorities );
		if ( isset( $this->stats[ $hook ] ) ) {
			$this->stats[ $hook ]['callbacks'] = $count;
		}
	}

	/**
	 * Current query count, if wpdb exists.
	 */
	public static function queries(): ?int {
		return isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) && isset( $GLOBALS['wpdb']->num_queries ) ? (int) $GLOBALS['wpdb']->num_queries : null;
	}

	/**
	 * Raw stats.
	 */
	public function stats(): array {
		return $this->stats;
	}

	/**
	 * Inventories.
	 */
	public function inventory(): array {
		return $this->inventory;
	}

	/**
	 * Timeline of top-level frames.
	 */
	public function timeline(): array {
		return $this->timeline;
	}

	/**
	 * Overhead.
	 */
	public function overhead(): array {
		return array( 'markers_ns' => $this->overhead_ns, 'marker_calls' => $this->marker_calls, 'unmatched_end' => $this->unmatched_end, 'open_frames' => count( $this->stack ) );
	}

	/**
	 * Watched hooks.
	 */
	public function watched(): array {
		return array_keys( $this->watched );
	}

	/**
	 * Stats for one hook formatted for output.
	 *
	 * @param string $hook Hook.
	 */
	public function summary( string $hook ): ?array {
		if ( ! isset( $this->stats[ $hook ] ) ) {
			return null;
		}
		$s   = $this->stats[ $hook ];
		$out = array(
			'count'    => $s['count'],
			'ms'       => Clock::ms( $s['total_ns'] ),
			'excl_ms'  => Clock::ms( $s['excl_ns'] ),
			'max_ms'   => Clock::ms( $s['max_ns'] ),
			'start_ms' => $this->ctx->offset_ms( $s['first_ns'] ),
			'end_ms'   => $s['last_end'] ? $this->ctx->offset_ms( $s['last_end'] ) : null,
			'mem'      => $s['mem'],
			'queries'  => $s['queries'],
		);
		if ( null !== $s['db_ms'] ) {
			$out['db_ms'] = round( $s['db_ms'], 3 );
		}
		if ( $s['peak'] ) {
			$out['peak_delta'] = $s['peak'];
		}
		if ( $s['exited'] ) {
			$out['exited'] = $s['exited'];
		}
		if ( null !== $s['callbacks'] ) {
			$out['callbacks'] = $s['callbacks'];
		}
		if ( $s['incomplete'] ) {
			$out['incomplete'] = $s['incomplete'];
		}
		if ( $s['nested'] ) {
			$out['nested'] = $s['nested'];
		}
		return $out;
	}
}
