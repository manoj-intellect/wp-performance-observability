<?php
/**
 * Running query count and time for the current request.
 *
 * @package WPO
 */

namespace WPO\Support;

/**
 * Query meter. Time exists only while SAVEQUERIES records queries; a cursor over
 * $wpdb->queries keeps the total cost linear in the number of queries.
 */
final class QueryMeter {

	/** @var int Index of the next unread entry. */
	private static $cursor = 0;

	/** @var float Seconds summed so far. */
	private static $seconds = 0.0;

	/**
	 * Totals so far. Null means "not measurable", never zero.
	 *
	 * @return array{n:int|null,ms:float|null}
	 */
	public static function totals(): array {
		$db = $GLOBALS['wpdb'] ?? null;
		$n  = is_object( $db ) && isset( $db->num_queries ) ? (int) $db->num_queries : null;
		if ( ! is_object( $db ) || ! defined( 'SAVEQUERIES' ) || ! SAVEQUERIES || ! isset( $db->queries ) || ! is_array( $db->queries ) ) {
			return array( 'n' => $n, 'ms' => null );
		}
		$count = count( $db->queries );
		if ( $count < self::$cursor ) {
			self::$cursor = 0; // The list was emptied by other code; keep the sum.
		}
		for ( ; self::$cursor < $count; self::$cursor++ ) {
			self::$seconds += (float) ( $db->queries[ self::$cursor ][1] ?? 0 );
		}
		return array( 'n' => $n, 'ms' => self::$seconds * 1000 );
	}

	/**
	 * Reset (tests).
	 */
	public static function reset(): void {
		self::$cursor  = 0;
		self::$seconds = 0.0;
	}
}
