<?php
/**
 * Streaming distribution with sampling weights and a bounded reservoir.
 *
 * Percentiles:
 *  - equal weights: linear interpolation between closest ranks (Hyndman & Fan
 *    type 7, the default of NumPy and Excel PERCENTILE.INC);
 *  - unequal weights (populations sampled at different rates): weighted
 *    nearest-rank, the smallest value whose cumulative weight reaches p·W.
 * Beyond the reservoir size, values are kept by reservoir sampling
 * (Algorithm R, deterministic seed) and results are flagged approximate.
 *
 * @package WPO
 */

namespace WPO\Reporting;

/**
 * Distribution.
 */
final class Distribution {

	/** @var array<int,float> */
	private $values = array();

	/** @var array<int,float> Per-value weights; empty while every weight equals $uniform. */
	private $weights = array();

	/** @var float|null The single weight seen so far (memory saving for the common case). */
	private $uniform = null;

	/** @var int */
	public $n = 0;

	/** @var float Sum of weights. */
	public $w = 0.0;

	/** @var float Weighted sum. */
	public $sum = 0.0;

	/** @var float|null */
	public $min = null;

	/** @var float|null */
	public $max = null;

	/** @var array<string,bool> Distinct weights seen (capped). */
	private $distinct = array();

	/** @var int */
	private $cap;

	/** @var int LCG state. */
	private $seed = 42;

	/** @var bool */
	private $sorted = false;

	/**
	 * Constructor.
	 *
	 * @param int $cap Reservoir size.
	 */
	public function __construct( int $cap = 100000 ) {
		$this->cap = max( 100, $cap );
	}

	/**
	 * Add a value.
	 *
	 * @param mixed $v Value.
	 * @param float $weight Weight (1/sample_rate).
	 */
	public function add( $v, float $weight = 1.0 ): void {
		if ( null === $v || ! is_numeric( $v ) ) {
			return;
		}
		$v = (float) $v;
		if ( ! is_finite( $v ) || $weight <= 0 ) {
			return;
		}
		++$this->n;
		$this->w   += $weight;
		$this->sum += $v * $weight;
		$this->min  = null === $this->min ? $v : min( $this->min, $v );
		$this->max  = null === $this->max ? $v : max( $this->max, $v );
		if ( count( $this->distinct ) < 8 ) {
			$this->distinct[ (string) round( $weight, 6 ) ] = true;
		}
		$this->sorted = false;
		if ( ! $this->weights ) {
			if ( null === $this->uniform ) {
				$this->uniform = $weight;
			} elseif ( round( $weight, 6 ) !== round( $this->uniform, 6 ) ) {
				// First different weight: keep per-value weights from now on.
				$this->weights = $this->values ? array_fill( 0, count( $this->values ), $this->uniform ) : array();
				$this->uniform = null;
			}
		}
		$per_value = null === $this->uniform;
		if ( count( $this->values ) < $this->cap ) {
			$this->values[] = $v;
			if ( $per_value ) {
				$this->weights[] = $weight;
			}
			return;
		}
		$j = $this->rand( $this->n );
		if ( $j < $this->cap ) {
			$this->values[ $j ] = $v;
			if ( $per_value ) {
				$this->weights[ $j ] = $weight;
			}
		}
	}

	/**
	 * Weight of the stored value at an index.
	 *
	 * @param int $i Index.
	 */
	private function wt( int $i ): float {
		return null === $this->uniform ? (float) $this->weights[ $i ] : (float) $this->uniform;
	}

	/**
	 * Deterministic random int in [0, $n).
	 *
	 * @param int $n Upper bound.
	 */
	private function rand( int $n ): int {
		$this->seed = ( $this->seed * 1103515245 + 12345 ) & 0x7fffffff;
		return ( $this->seed >> 7 ) % $n; // The low bits of an LCG have short periods.
	}

	/**
	 * Mixed sampling weights?
	 */
	public function mixed_weights(): bool {
		return count( $this->distinct ) > 1;
	}

	/**
	 * Approximate (reservoir in use)?
	 */
	public function approximate(): bool {
		return $this->n > $this->cap;
	}

	/**
	 * Weighted mean.
	 */
	public function mean(): ?float {
		return $this->w > 0 ? $this->sum / $this->w : null;
	}

	/**
	 * Estimated population count (sum of 1/rate).
	 */
	public function population(): float {
		return $this->w;
	}

	/**
	 * Sort values with weights.
	 */
	private function sort(): void {
		if ( $this->sorted ) {
			return;
		}
		if ( null === $this->uniform ) {
			array_multisort( $this->values, SORT_ASC, SORT_NUMERIC, $this->weights );
		} else {
			sort( $this->values, SORT_NUMERIC );
		}
		$this->sorted = true;
	}

	/**
	 * Percentile (0-100).
	 *
	 * @param float $p Percentile.
	 */
	public function percentile( float $p ): ?float {
		$count = count( $this->values );
		if ( 0 === $count ) {
			return null;
		}
		$this->sort();
		$p = max( 0.0, min( 100.0, $p ) ) / 100;
		if ( ! $this->mixed_weights() ) {
			$h  = ( $count - 1 ) * $p;
			$lo = (int) floor( $h );
			$hi = (int) ceil( $h );
			return $this->values[ $lo ] + ( $h - $lo ) * ( $this->values[ $hi ] - $this->values[ $lo ] );
		}
		$total  = null === $this->uniform ? array_sum( $this->weights ) : $this->uniform * $count;
		$target = $p * $total;
		$cum    = 0.0;
		foreach ( $this->values as $i => $v ) {
			$cum += $this->wt( $i );
			if ( $cum >= $target - 1e-9 ) {
				return $v;
			}
		}
		return $this->values[ $count - 1 ];
	}

	/**
	 * Share of (weighted) values >= threshold.
	 *
	 * @param float $threshold Threshold.
	 */
	public function share_at_least( float $threshold ): ?float {
		if ( ! $this->values ) {
			return null;
		}
		$hit = 0.0;
		$all = 0.0;
		foreach ( $this->values as $i => $v ) {
			$wi   = $this->wt( $i );
			$all += $wi;
			if ( $v >= $threshold ) {
				$hit += $wi;
			}
		}
		return $all > 0 ? $hit / $all : null;
	}

	/**
	 * Summary array.
	 *
	 * @param array $ps Percentiles.
	 */
	public function summary( array $ps = array( 50, 75, 90, 95, 99 ) ): array {
		$out = array(
			'n'    => $this->n,
			'mean' => null === $this->mean() ? null : round( $this->mean(), 3 ),
			'min'  => null === $this->min ? null : round( $this->min, 3 ),
			'max'  => null === $this->max ? null : round( $this->max, 3 ),
		);
		foreach ( $ps as $p ) {
			$v                = $this->percentile( (float) $p );
			$out[ 'p' . $p ] = null === $v ? null : round( $v, 3 );
		}
		return $out;
	}

	/**
	 * Sample-size quality label.
	 *
	 * @param int $min Minimum samples.
	 */
	public function quality( int $min = 30 ): string {
		if ( $this->n < $min ) {
			return 'insufficient';
		}
		if ( $this->n < $min * 3 ) {
			return 'low';
		}
		return 'ok';
	}
}
