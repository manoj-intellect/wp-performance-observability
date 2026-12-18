<?php
/**
 * Appends JSON Lines to daily, size-capped files with locking.
 *
 * @package WPO
 */

namespace WPO\Storage;

/**
 * JSONL writer.
 */
final class JsonlWriter {

	/** @var StorageManager */
	private $storage;

	/**
	 * Constructor.
	 *
	 * @param StorageManager $storage Storage.
	 */
	public function __construct( StorageManager $storage ) {
		$this->storage = $storage;
	}

	/**
	 * Target file for a stream today (UTC), moving to a new part when the size cap is reached.
	 *
	 * @param string   $stream Stream.
	 * @param int|null $t Unix time.
	 */
	public function target( string $stream, ?int $t = null ): ?string {
		$dir = $this->storage->stream_dir( $stream );
		if ( null === $dir ) {
			return null;
		}
		$date = gmdate( 'Y-m-d', $t ?? time() );
		$max  = (int) $this->storage->config()->get( 'storage.max_file_bytes', 26214400 );
		for ( $part = 0; $part < 1000; $part++ ) {
			$file = $dir . '/' . $stream . '-' . $date . ( $part ? '.' . $part : '' ) . '.jsonl';
			clearstatcache( true, $file );
			if ( ! file_exists( $file ) || (int) @filesize( $file ) < $max ) { // phpcs:ignore
				return $file;
			}
		}
		return null;
	}

	/**
	 * Append encoded lines (no trailing newline needed).
	 *
	 * @param string   $stream Stream.
	 * @param string[] $lines Encoded JSON lines.
	 * @return int|false Bytes written.
	 */
	public function append( string $stream, array $lines ) {
		if ( ! $lines ) {
			return 0;
		}
		try {
			$file = $this->target( $stream );
			if ( null === $file ) {
				return false;
			}
			$new = ! file_exists( $file );
			$fh  = @fopen( $file, 'ab' ); // phpcs:ignore
			if ( ! $fh ) {
				return false;
			}
			if ( $new ) {
				@chmod( $file, (int) $this->storage->config()->get( 'storage.file_mode', 0640 ) ); // phpcs:ignore
			}
			$locked   = false;
			$deadline = microtime( true ) + ( (int) $this->storage->config()->get( 'storage.lock_timeout_ms', 50 ) / 1000 );
			do {
				if ( flock( $fh, LOCK_EX | LOCK_NB ) ) {
					$locked = true;
					break;
				}
				usleep( 2000 );
			} while ( microtime( true ) < $deadline );
			if ( ! $locked ) {
				fclose( $fh ); // phpcs:ignore
				return false;
			}
			$payload = implode( "\n", $lines ) . "\n";
			$written = fwrite( $fh, $payload ); // phpcs:ignore
			fflush( $fh );
			flock( $fh, LOCK_UN );
			fclose( $fh ); // phpcs:ignore
			return false === $written ? false : $written;
		} catch ( \Throwable $e ) {
			return false;
		}
	}
}
