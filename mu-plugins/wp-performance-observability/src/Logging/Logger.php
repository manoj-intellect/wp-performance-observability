<?php
/**
 * Buffered per-request JSONL logger.
 *
 * @package WPO
 */

namespace WPO\Logging;

use WPO\Contracts\LoggerInterface;
use WPO\Core\Clock;
use WPO\Security\Redactor;
use WPO\Storage\JsonlWriter;
use WPO\Storage\StorageManager;
use WPO\Support\Json;

/**
 * Collects records during the request and writes each stream once at shutdown.
 */
final class Logger implements LoggerInterface {

	/** @var StorageManager */
	private $storage;

	/** @var JsonlWriter */
	private $writer;

	/** @var array<string,array> */
	private $buffer = array();

	/** @var int */
	private $count = 0;

	/** @var int */
	private $dropped = 0;

	/** @var array Header merged into every record. */
	private $header = array();

	/** @var Redactor */
	private $redactor;

	/**
	 * Constructor.
	 *
	 * @param StorageManager $storage Storage.
	 * @param Redactor       $redactor Redactor.
	 */
	public function __construct( StorageManager $storage, Redactor $redactor ) {
		$this->storage  = $storage;
		$this->writer   = new JsonlWriter( $storage );
		$this->redactor = $redactor;
	}

	/**
	 * Set the header merged into every record.
	 *
	 * @param array $header Header.
	 */
	public function set_header( array $header ): void {
		$this->header = $header;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $stream Stream.
	 * @param array  $record Record.
	 */
	public function add( string $stream, array $record ): void {
		$max = (int) $this->storage->config()->get( 'limits.max_events', 200 );
		if ( $this->count >= $max ) {
			++$this->dropped;
			return;
		}
		++$this->count;
		$this->buffer[ $stream ][] = $record;
	}

	/**
	 * Buffered record count.
	 */
	public function count(): int {
		return $this->count;
	}

	/**
	 * Encode a record, trimming lists until it fits the size cap.
	 *
	 * @param array $record Record.
	 * @param int   $max Max bytes.
	 */
	public static function encode_bounded( array $record, int $max ): string {
		$line = Json::encode( $record );
		$pass = 0;
		while ( strlen( $line ) > $max && $pass < 8 ) {
			$record = self::trim_lists( $record );
			$record['truncated'] = true;
			$line   = Json::encode( $record );
			++$pass;
		}
		if ( strlen( $line ) > $max ) {
			$keep = array();
			foreach ( array( 'schema', 'stream', 'ts', 'rid', 'class', 'route', 'sr', 'mode', 'dev', 'pt', 'int' ) as $k ) {
				if ( isset( $record[ $k ] ) ) {
					$keep[ $k ] = $record[ $k ];
				}
			}
			$keep['truncated'] = 'record_too_large';
			$line              = Json::encode( $keep );
		}
		return $line;
	}

	/**
	 * Halve every list with more than 4 items, recursively.
	 *
	 * @param array $a Array.
	 */
	private static function trim_lists( array $a ): array {
		foreach ( $a as $k => $v ) {
			if ( is_array( $v ) ) {
				$is_list = array() !== $v && array_keys( $v ) === range( 0, count( $v ) - 1 );
				if ( count( $v ) > 4 ) {
					$v = array_slice( $v, 0, (int) ceil( count( $v ) / 2 ), ! $is_list );
				}
				$a[ $k ] = self::trim_lists( $v );
			}
		}
		return $a;
	}

	/**
	 * {@inheritDoc}
	 */
	public function flush(): array {
		$result = array( 'written' => 0, 'dropped' => $this->dropped, 'bytes' => 0, 'errors' => array() );
		if ( ! $this->buffer ) {
			return $result;
		}
		try {
			if ( ! $this->storage->writable() ) {
				$result['errors'][]  = 'storage_quota_or_disk';
				$result['dropped'] += $this->count;
				$this->buffer        = array();
				return $result;
			}
			$max      = (int) $this->storage->config()->get( 'limits.max_record_bytes', 65536 );
			$ts       = Clock::iso();
			$buffered = $this->buffer;
			$this->buffer = array();

			/**
			 * Filters the whole batch before it is written. Return false to skip writing.
			 *
			 * @param array $buffered stream => records
			 */
			$buffered = function_exists( 'apply_filters' ) ? apply_filters( 'wpo_before_log_write', $buffered ) : $buffered;
			if ( ! is_array( $buffered ) ) {
				return $result;
			}
			$budget = (int) $this->storage->config()->get( 'limits.memory_budget_bytes', 8388608 );
			$used   = 0;
			foreach ( $buffered as $stream => $records ) {
				$lines = array();
				foreach ( (array) $records as $record ) {
					// Header keys (rid, class, route, sr, mode, ...) always win, so a
					// collector field can never change how a record is attributed.
					$full = array_merge(
						array(
							'schema' => WPO_SCHEMA_VERSION,
							'stream' => $stream,
							'ts'     => $record['ts'] ?? $ts,
						),
						$this->header,
						array_diff_key( $record, $this->header )
					);
					/**
					 * Filters one record. Return false to drop it.
					 *
					 * @param array  $full Record.
					 * @param string $stream Stream.
					 */
					$full = function_exists( 'apply_filters' ) ? apply_filters( 'wpo_log_record', $full, $stream ) : $full;
					if ( ! is_array( $full ) ) {
						++$result['dropped'];
						continue;
					}
					$line  = self::encode_bounded( $this->redactor->scrub_keys( $full ), $max );
					$used += strlen( $line );
					if ( $used > $budget ) {
						++$result['dropped'];
						$result['errors'][] = 'memory_budget';
						continue;
					}
					$lines[] = $line;
				}
				if ( ! $lines ) {
					continue;
				}
				$bytes = $this->writer->append( (string) $stream, $lines );
				if ( false === $bytes ) {
					$result['errors'][]  = 'write_failed:' . $stream;
					$result['dropped'] += count( $lines );
				} else {
					$result['written'] += count( $lines );
					$result['bytes']   += $bytes;
				}
			}
			if ( function_exists( 'do_action' ) ) {
				/**
				 * Fires after records were written.
				 *
				 * @param array $result written, dropped, bytes, errors.
				 */
				do_action( 'wpo_after_log_write', $result );
			}
			if ( $result['dropped'] > 0 ) {
				$this->storage->count_dropped( $result['dropped'] );
			}
		} catch ( \Throwable $e ) {
			$result['errors'][] = 'exception:' . get_class( $e );
		}
		return $result;
	}

	/**
	 * Write one record immediately (used by RUM ingestion and CLI).
	 *
	 * @param string $stream Stream.
	 * @param array  $record Full record.
	 * @return bool
	 */
	public function write_now( string $stream, array $record ): bool {
		if ( ! $this->storage->writable() ) {
			return false;
		}
		$record = array_merge( array( 'schema' => WPO_SCHEMA_VERSION, 'stream' => $stream, 'ts' => Clock::iso() ), $record );
		$line   = self::encode_bounded( $this->redactor->scrub_keys( $record ), (int) $this->storage->config()->get( 'limits.max_record_bytes', 65536 ) );
		return false !== $this->writer->append( $stream, array( $line ) );
	}
}
