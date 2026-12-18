<?php
/**
 * JSON helpers.
 *
 * @package WPO
 */

namespace WPO\Support;

/**
 * JSON encoding that never throws and never fails on invalid UTF-8.
 */
final class Json {

	public const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION;

	/**
	 * Encode.
	 *
	 * @param mixed $v Value.
	 */
	public static function encode( $v ): string {
		$s = json_encode( $v, self::FLAGS ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		return false === $s ? 'null' : $s;
	}

	/**
	 * Decode an object/array line; null on failure.
	 *
	 * @param string $s JSON.
	 */
	public static function decode( string $s ): ?array {
		$v = json_decode( $s, true, 64 );
		return is_array( $v ) ? $v : null;
	}
}
