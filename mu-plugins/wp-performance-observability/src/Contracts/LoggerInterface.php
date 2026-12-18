<?php
/**
 * Logger contract.
 *
 * @package WPO
 */

namespace WPO\Contracts;

/**
 * Buffered structured logger.
 */
interface LoggerInterface {

	/**
	 * Buffer a record for a stream.
	 *
	 * @param string $stream Stream name (see StorageManager::STREAMS).
	 * @param array  $record Record (header fields are added by the logger).
	 */
	public function add( string $stream, array $record ): void;

	/**
	 * Write buffered records. Never throws.
	 *
	 * @return array{written:int,dropped:int,bytes:int,errors:array}
	 */
	public function flush(): array;
}
