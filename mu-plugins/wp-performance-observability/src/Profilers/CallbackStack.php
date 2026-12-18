<?php
/**
 * Callback frames: inclusive and exclusive time, queries, memory, HTTP and nesting.
 *
 * @package WPO
 */

namespace WPO\Profilers;

use WPO\Core\Clock;
use WPO\Core\RequestContext;
use WPO\Support\Ownership;
use WPO\Support\QueryMeter;

/**
 * One stack across all instrumented hooks, so nested callbacks know their parent.
 */
final class CallbackStack {

	/** @var RequestContext */
	private $ctx;

	/** @var Ownership */
	private $ownership;

	/** @var array<int,array> */
	private $stack = array();

	/** @var array<string,array> */
	private $stats = array();

	/** @var int Timed invocations. */
	public $invocations = 0;

	/** @var int ns spent measuring. */
	public $overhead_ns = 0;

	/** @var int Invocations not timed because the budget was spent. */
	public $skipped = 0;

	/** @var int */
	private $max_invocations;

	/** @var int */
	private $max_ns;

	/**
	 * Constructor.
	 *
	 * @param RequestContext $ctx Context.
	 * @param Ownership      $ownership Ownership.
	 * @param int            $max_invocations Invocation budget per request.
	 * @param float          $max_ms Measurement time budget per request.
	 */
	public function __construct( RequestContext $ctx, Ownership $ownership, int $max_invocations = 20000, float $max_ms = 50.0 ) {
		$this->ctx             = $ctx;
		$this->ownership       = $ownership;
		$this->max_invocations = $max_invocations;
		$this->max_ns          = (int) ( $max_ms * 1e6 );
	}

	/**
	 * Is there budget for another frame?
	 */
	public function has_budget(): bool {
		return $this->invocations < $this->max_invocations && $this->overhead_ns < $this->max_ns;
	}

	/**
	 * Open a frame.
	 *
	 * @param string $key Stats key.
	 * @param string $hook Hook.
	 * @param mixed  $fn Callback.
	 * @param string $idx WP_Hook key.
	 * @param mixed  $priority Priority.
	 * @return bool False when over budget (no frame opened).
	 */
	public function open( string $key, string $hook, $fn, string $idx, $priority ): bool {
		$t0 = Clock::ns();
		if ( ! $this->has_budget() ) {
			++$this->skipped;
			return false;
		}
		++$this->invocations;
		$q             = QueryMeter::totals();
		$parent        = $this->stack ? $this->stack[ count( $this->stack ) - 1 ]['key'] : '';
		$this->stack[] = array(
			'key'      => $key,
			'hook'     => $hook,
			'fn'       => $fn,
			'idx'      => $idx,
			'priority' => $priority,
			'parent'   => $parent,
			'child'    => 0,
			'q'        => $q['n'],
			'db'       => $q['ms'],
			'http_n'   => $this->ctx->counters['http_n'] ?? 0,
			'http_us'  => $this->ctx->counters['http_us'] ?? 0,
			'mem'      => memory_get_usage(),
			'start'    => 0,
		);
		$now                                                  = Clock::ns();
		$this->stack[ count( $this->stack ) - 1 ]['start'] = $now;
		$this->overhead_ns                                   += $now - $t0;
		return true;
	}

	/**
	 * Close the innermost frame with this key. Frames above it did not return.
	 *
	 * @param string $key Stats key.
	 */
	public function close( string $key ): void {
		$now = Clock::ns();
		for ( $i = count( $this->stack ) - 1; $i >= 0; $i-- ) {
			if ( $this->stack[ $i ]['key'] === $key ) {
				while ( count( $this->stack ) > $i + 1 ) {
					$this->finish( array_pop( $this->stack ), $now, true );
				}
				$this->finish( array_pop( $this->stack ), $now, false );
				break;
			}
		}
		$this->overhead_ns += Clock::ns() - $now;
	}

	/**
	 * Close every open frame: the callback ended the request (exit, wp_die) or threw.
	 */
	public function close_all(): void {
		$now = Clock::ns();
		while ( $this->stack ) {
			$this->finish( array_pop( $this->stack ), $now, true );
		}
	}

	/**
	 * Account one frame.
	 *
	 * @param array $f Frame.
	 * @param int   $now Now.
	 * @param bool  $exited Did not return normally.
	 */
	private function finish( array $f, int $now, bool $exited ): void {
		$incl = max( 0, $now - $f['start'] );
		$q    = QueryMeter::totals();
		$key  = $f['key'];
		if ( ! isset( $this->stats[ $key ] ) ) {
			$who  = $this->ownership->resolve( $f['fn'], $f['idx'] );
			$name = $who['label'];
			$cm   = preg_split( '/->|::/', $name, 2 );
			$this->stats[ $key ] = array(
				'hook'     => $f['hook'],
				'priority' => $f['priority'],
				'owner'    => $who['owner'],
				'label'    => $name,
				'class'    => isset( $cm[1] ) ? $cm[0] : '',
				'method'   => $cm[1] ?? $name,
				'parent'   => '',
				'calls'    => 0,
				'ns'       => 0,
				'excl_ns'  => 0,
				'max_ns'   => 0,
				'q'        => null,
				'db_ms'    => null,
				'mem'      => 0,
				'http_n'   => 0,
				'http_ms'  => 0.0,
				'exited'   => 0,
			);
		}
		$s = &$this->stats[ $key ];
		++$s['calls'];
		$s['ns']      += $incl;
		$s['excl_ns'] += max( 0, $incl - $f['child'] );
		$s['max_ns']   = max( $s['max_ns'], $incl );
		if ( null !== $q['n'] && null !== $f['q'] ) {
			$s['q'] = (int) $s['q'] + $q['n'] - $f['q'];
		}
		if ( null !== $q['ms'] && null !== $f['db'] ) {
			$s['db_ms'] = (float) $s['db_ms'] + $q['ms'] - $f['db'];
		}
		$s['mem']     += memory_get_usage() - $f['mem'];
		$s['http_n']  += ( $this->ctx->counters['http_n'] ?? 0 ) - $f['http_n'];
		$s['http_ms'] += ( ( $this->ctx->counters['http_us'] ?? 0 ) - $f['http_us'] ) / 1000;
		$s['exited']  += $exited ? 1 : 0;
		if ( '' !== $f['parent'] && '' === $s['parent'] ) {
			$s['parent'] = $f['parent'];
		}
		unset( $s );
		$n = count( $this->stack );
		if ( $n ) {
			$this->stack[ $n - 1 ]['child'] += $incl;
		}
	}

	/**
	 * Rows sorted by inclusive time. Parent keys become readable labels.
	 */
	public function rows(): array {
		$rows = $this->stats;
		uasort(
			$rows,
			static function ( $a, $b ) {
				return $b['ns'] <=> $a['ns'];
			}
		);
		foreach ( $rows as &$r ) {
			if ( '' !== $r['parent'] && isset( $this->stats[ $r['parent'] ] ) ) {
				$p           = $this->stats[ $r['parent'] ];
				$r['parent'] = $p['hook'] . ' ' . $p['label'];
			}
		}
		unset( $r );
		return array_values( $rows );
	}
}
