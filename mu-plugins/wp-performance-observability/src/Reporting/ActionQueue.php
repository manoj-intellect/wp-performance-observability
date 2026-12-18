<?php
/**
 * Live, read-only Action Scheduler queue figures (SELECT statements only).
 *
 * @package WPO
 */

namespace WPO\Reporting;

/**
 * Queue reader.
 */
final class ActionQueue {

	/**
	 * Read the queue.
	 *
	 * @param int $from Window start.
	 * @param int $to Window end.
	 * @return array{0:array,1:array} rows, notes
	 */
	public static function read( int $from, int $to ): array {
		$db = $GLOBALS['wpdb'] ?? null;
		if ( ! is_object( $db ) || ! method_exists( $db, 'get_results' ) || ! method_exists( $db, 'prepare' ) ) {
			return array( array(), array( 'Not available: needs WordPress (WP-CLI).' ) );
		}
		$t = $db->prefix . 'actionscheduler_actions';
		if ( $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) {
			return array( array(), array( 'Not available: no Action Scheduler table.' ) );
		}
		$rows = array();
		$now  = gmdate( 'Y-m-d H:i:s' );
		$a    = gmdate( 'Y-m-d H:i:s', $from );
		$b    = gmdate( 'Y-m-d H:i:s', $to );
		$add  = static function ( string $item, $list ) use ( &$rows ) {
			foreach ( (array) $list as $r ) {
				$rows[] = array( 'item' => $item, 'hook' => $r['hook'], 'count' => (int) $r['n'], 'detail' => $r['detail'] ?? '' );
			}
		};
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$pending = (array) $db->get_results( "SELECT hook, COUNT(*) n, MIN(scheduled_date_gmt) detail FROM {$t} WHERE status='pending' GROUP BY hook ORDER BY n DESC LIMIT 50", ARRAY_A );
		$add( 'pending (oldest scheduled)', $pending );
		$add( 'overdue (oldest scheduled)', $db->get_results( $db->prepare( "SELECT hook, COUNT(*) n, MIN(scheduled_date_gmt) detail FROM {$t} WHERE status='pending' AND scheduled_date_gmt < %s GROUP BY hook ORDER BY n DESC LIMIT 50", $now ), ARRAY_A ) );
		$add( 'completed in window (max attempts)', $db->get_results( $db->prepare( "SELECT hook, COUNT(*) n, MAX(attempts) detail FROM {$t} WHERE status='complete' AND last_attempt_gmt BETWEEN %s AND %s GROUP BY hook ORDER BY n DESC LIMIT 50", $a, $b ), ARRAY_A ) );
		$add( 'failed in window (max attempts)', $db->get_results( $db->prepare( "SELECT hook, COUNT(*) n, MAX(attempts) detail FROM {$t} WHERE status='failed' AND last_attempt_gmt BETWEEN %s AND %s GROUP BY hook ORDER BY n DESC LIMIT 50", $a, $b ), ARRAY_A ) );
		$add( 'recurring pending', $db->get_results( "SELECT hook, COUNT(*) n, '' detail FROM {$t} WHERE status='pending' AND (schedule LIKE '%IntervalSchedule%' OR schedule LIKE '%CronSchedule%') GROUP BY hook ORDER BY n DESC LIMIT 50", ARRAY_A ) );
		$add( 'running now (distinct claims)', $db->get_results( "SELECT hook, COUNT(*) n, COUNT(DISTINCT claim_id) detail FROM {$t} WHERE status='in-progress' GROUP BY hook LIMIT 50", ARRAY_A ) );
		// phpcs:enable
		foreach ( $pending as $p ) {
			if ( function_exists( 'has_action' ) && ! has_action( $p['hook'] ) ) {
				$rows[] = array( 'item' => 'orphan candidate', 'hook' => $p['hook'], 'count' => (int) $p['n'], 'detail' => 'no callback registered in this process' );
			}
		}
		$done = 0;
		foreach ( $rows as $r ) {
			$done += 0 === strpos( $r['item'], 'completed' ) ? $r['count'] : 0;
		}
		return array(
			$rows,
			array(
				sprintf( 'Queue state at %s UTC. Completed in window: %d (%.1f per hour, top 50 hooks). Action Scheduler deletes old completed actions, so long windows undercount.', $now, $done, $done / max( 1, ( $to - $from ) / 3600 ) ),
				'Orphan candidates may be hooks registered only on web requests. Nothing is cancelled, deleted or rescheduled.',
			),
		);
	}
}
