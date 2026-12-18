<?php
/**
 * Shared timing service.
 *
 * @package WPO
 */

namespace WPO\Core;

/**
 * Monotonic time (hrtime) with a microtime fallback.
 */
final class Clock {

	/**
	 * Whether hrtime() is available.
	 *
	 * @var bool|null
	 */
	private static $hr = null;

	/**
	 * Monotonic nanoseconds.
	 */
	public static function ns(): int {
		if ( null === self::$hr ) {
			self::$hr = function_exists( 'hrtime' );
		}
		if ( self::$hr ) {
			return (int) hrtime( true );
		}
		return (int) ( microtime( true ) * 1e9 );
	}

	/**
	 * Is the clock monotonic?
	 */
	public static function monotonic(): bool {
		return function_exists( 'hrtime' );
	}

	/**
	 * Nanoseconds to milliseconds (3 decimals).
	 *
	 * @param int|float $ns Nanoseconds.
	 */
	public static function ms( $ns ): float {
		return round( $ns / 1e6, 3 );
	}

	/**
	 * ISO-8601 UTC timestamp with milliseconds.
	 *
	 * @param float|null $t Unix time.
	 */
	public static function iso( ?float $t = null ): string {
		$t   = $t ?? microtime( true );
		$sec = (int) floor( $t );
		$ms  = (int) floor( ( $t - $sec ) * 1000 );
		return gmdate( 'Y-m-d\TH:i:s', $sec ) . sprintf( '.%03dZ', $ms );
	}

	/**
	 * CPU (user+system) microseconds from a getrusage() array.
	 *
	 * @param array|null $ru Rusage.
	 */
	public static function cpu_us( ?array $ru ): ?int {
		if ( ! is_array( $ru ) || ! isset( $ru['ru_utime.tv_sec'] ) ) {
			return null;
		}
		return (int) ( $ru['ru_utime.tv_sec'] * 1000000 + $ru['ru_utime.tv_usec'] + $ru['ru_stime.tv_sec'] * 1000000 + $ru['ru_stime.tv_usec'] );
	}
}
