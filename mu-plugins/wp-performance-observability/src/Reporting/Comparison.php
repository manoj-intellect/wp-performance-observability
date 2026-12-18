<?php
/**
 * Snapshots and comparisons.
 *
 * @package WPO
 */

namespace WPO\Reporting;

use WPO\Storage\StorageManager;
use WPO\Support\Json;

/**
 * Snapshot store + comparisons.
 */
final class Comparison {

	/**
	 * Snapshot path.
	 *
	 * @param StorageManager $storage Storage.
	 * @param string         $name Name.
	 */
	public static function path( StorageManager $storage, string $name ): string {
		$name = preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $name ) );
		return $storage->dir() . '/reports/snapshot-' . $name . '.json';
	}

	/**
	 * Save a snapshot of key metrics.
	 *
	 * @param StorageManager $storage Storage.
	 * @param string         $name Name.
	 * @param array          $report Report.
	 */
	public static function save( StorageManager $storage, string $name, array $report ): bool {
		if ( null === $storage->stream_dir( 'reports' ) ) {
			return false;
		}
		$snap = array(
			'name'    => $name,
			'saved'   => gmdate( 'c' ),
			'window'  => $report['window'] ?? array(),
			'filters' => $report['filters'] ?? array(),
			'metrics' => $report['metrics'] ?? array(),
		);
		return StorageManager::atomic_write( self::path( $storage, $name ), Json::encode( $snap ) );
	}

	/**
	 * Load a snapshot.
	 *
	 * @param StorageManager $storage Storage.
	 * @param string         $name Name.
	 */
	public static function load( StorageManager $storage, string $name ): ?array {
		$f = self::path( $storage, $name );
		if ( ! is_readable( $f ) ) {
			return null;
		}
		return Json::decode( (string) file_get_contents( $f ) ); // phpcs:ignore
	}

	/**
	 * Compare two metric maps.
	 *
	 * @param array $before Before metrics.
	 * @param array $after After metrics.
	 * @param int   $min Minimum samples.
	 * @param string $match Substring filter.
	 */
	public static function diff( array $before, array $after, int $min, string $match = '' ): array {
		$rows = array();
		foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) ) as $k ) {
			if ( '' !== $match && false === strpos( $k, $match ) ) {
				continue;
			}
			$b  = $before[ $k ] ?? null;
			$a  = $after[ $k ] ?? null;
			$bv = $b['v'] ?? null;
			$av = $a['v'] ?? null;
			$d  = ( null !== $bv && null !== $av ) ? round( $av - $bv, 3 ) : null;
			$nb = (int) ( $b['n'] ?? 0 );
			$na = (int) ( $a['n'] ?? 0 );
			$rows[] = array(
				'metric'  => $k,
				'before'  => $bv,
				'after'   => $av,
				'delta'   => $d,
				'pct'     => ( null !== $d && $bv ) ? round( 100 * $d / $bv, 1 ) : null,
				'n_before' => $nb,
				'n_after' => $na,
				'note'    => ( $nb < $min || $na < $min ) ? 'insufficient samples' : '',
			);
		}
		return $rows;
	}

	/**
	 * Side-by-side comparison of groups within one window.
	 *
	 * @param array  $metrics Key metrics of one report.
	 * @param string $kind tier|page.
	 * @param array  $groups Group names.
	 * @param int    $min Min samples.
	 */
	public static function side_by_side( array $metrics, string $kind, array $groups, int $min ): array {
		$rows   = array();
		$series = array();
		foreach ( $metrics as $k => $v ) {
			foreach ( $groups as $g ) {
				$needles = 'tier' === $kind ? array( 'rum:tier:' . $g . '.' ) : array( 'rum:pt:' . $g . '.', 'group:page:' . $g . '.' );
				foreach ( $needles as $n ) {
					if ( 0 === strpos( $k, $n ) ) {
						$metric                      = ( 0 === strpos( $n, 'rum:' ) ? 'browser ' : 'server ' ) . substr( $k, strlen( $n ) );
						$series[ $metric ][ $g ]     = $v;
					}
				}
			}
		}
		ksort( $series );
		foreach ( $series as $metric => $vals ) {
			$row = array( 'metric' => $metric );
			foreach ( $groups as $g ) {
				$row[ $g ]          = $vals[ $g ]['v'] ?? null;
				$row[ 'n_' . $g ] = $vals[ $g ]['n'] ?? 0;
			}
			$low = false;
			foreach ( $groups as $g ) {
				$low = $low || ( (int) ( $vals[ $g ]['n'] ?? 0 ) < $min );
			}
			$row['note'] = $low ? 'insufficient samples' : '';
			$rows[]      = $row;
		}
		return $rows;
	}
}
