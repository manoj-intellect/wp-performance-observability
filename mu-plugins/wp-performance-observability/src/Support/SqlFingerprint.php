<?php
/**
 * SQL fingerprinting: removes every literal so no customer data is logged.
 *
 * @package WPO
 */

namespace WPO\Support;

/**
 * SQL normaliser.
 */
final class SqlFingerprint {

	/**
	 * Normalise a query to a literal-free fingerprint.
	 *
	 * @param string $sql SQL.
	 * @param int    $max Max length.
	 */
	public static function normalise( string $sql, int $max = 300 ): string {
		$s = $sql;
		$s = preg_replace( '#/\*.*?\*/#s', ' ', $s );
		// Strings (handles backslash escapes and doubled quotes).
		$s = preg_replace( "/'(?:[^'\\\\]|\\\\.|'')*'/s", '?', (string) $s );
		$s = preg_replace( '/"(?:[^"\\\\]|\\\\.|"")*"/s', '?', (string) $s );
		// Line comments after strings, so "--" or "#" inside a literal is not a comment.
		$s = preg_replace( '/(--\s|#)[^\r\n]*/', ' ', (string) $s );
		// Any unterminated quote left: cut there.
		$q = strpos( (string) $s, "'" );
		if ( false !== $q ) {
			$s = substr( (string) $s, 0, $q ) . '?';
		}
		$s = preg_replace( '/\b0x[0-9a-f]+\b/i', '?', (string) $s );
		$s = preg_replace( '/(?<![\w$.])-?\d+(?:\.\d+)?(?:e[+-]?\d+)?(?![\w$])/i', '?', (string) $s );
		$s = preg_replace( '/\s+/', ' ', (string) $s );
		$s = strtolower( trim( (string) $s ) );
		$s = preg_replace( '/\bin\s*\(\s*\?(?:\s*,\s*\?)*\s*\)/', 'in (?+)', (string) $s );
		$s = preg_replace( '/\bvalues\s*\(.*$/', 'values (?+)', (string) $s );
		$s = preg_replace( '/\blimit \?(?:\s*,\s*\?)?(?:\s+offset \?)?/', 'limit ?', (string) $s );
		$s = (string) $s;
		return strlen( $s ) > $max ? substr( $s, 0, $max ) . '…' : $s;
	}

	/**
	 * Operation type.
	 *
	 * @param string $fp Fingerprint.
	 */
	public static function operation( string $fp ): string {
		if ( preg_match( '/^\(?\s*([a-z]+)/', $fp, $m ) ) {
			return in_array( $m[1], array( 'select', 'insert', 'update', 'delete', 'replace', 'show', 'set', 'start', 'commit', 'rollback', 'create', 'alter', 'drop', 'truncate', 'describe', 'explain', 'lock', 'unlock', 'optimize' ), true ) ? $m[1] : 'other';
		}
		return 'other';
	}

	/**
	 * Table names referenced (identifiers only).
	 *
	 * @param string $fp Fingerprint.
	 */
	public static function tables( string $fp ): array {
		$out = array();
		if ( preg_match_all( '/\b(?:from|join|into|update|table)\s+`?([a-z0-9_$]+)`?(?:\.`?([a-z0-9_$]+)`?)?/', $fp, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $row ) {
				$t = isset( $row[2] ) && '' !== $row[2] ? $row[2] : $row[1];
				if ( 'select' !== $t && 'set' !== $t ) {
					$out[ $t ] = true;
				}
			}
		}
		return array_slice( array_keys( $out ), 0, 6 );
	}

	/**
	 * Short hash.
	 *
	 * @param string $fp Fingerprint.
	 */
	public static function hash( string $fp ): string {
		return substr( md5( $fp ), 0, 12 );
	}

	/**
	 * Reduce a wpdb caller string ("a, b, c") to its last frames, without arguments or paths.
	 *
	 * @param string $caller Caller.
	 * @param int    $frames Frames.
	 */
	public static function caller( string $caller, int $frames = 3 ): string {
		$parts = array_map( 'trim', explode( ',', $caller ) );
		$parts = array_filter(
			$parts,
			static function ( $p ) {
				return '' !== $p && 0 !== strpos( $p, 'require' ) && 0 !== strpos( $p, 'include' );
			}
		);
		$parts = array_slice( array_values( $parts ), -$frames );
		$s     = implode( ' > ', $parts );
		$s     = preg_replace( "/\('[^']*'\)/", '()', $s );
		return substr( self::strip_paths( (string) $s ), 0, 200 );
	}

	/**
	 * Remove absolute file paths from a string. PHP 8.4+ names closures
	 * "{closure:/abs/path/file.php:12}" in call stacks; such paths become
	 * relative to the WordPress root (or just the file name outside it).
	 *
	 * @param string $s String.
	 */
	public static function strip_paths( string $s ): string {
		$roots = array();
		foreach ( array( 'WP_CONTENT_DIR' => 'wp-content/', 'ABSPATH' => '' ) as $const => $label ) {
			if ( defined( $const ) ) {
				$roots[ rtrim( str_replace( '\\', '/', (string) constant( $const ) ), '/' ) . '/' ] = $label;
			}
		}
		return (string) preg_replace_callback(
			'#(?:(?<![A-Za-z0-9_])[A-Za-z]:)?[\\\\/][^\s,>(){}\'"]*\.(?:php|inc)\b#',
			static function ( $m ) use ( $roots ) {
				$p = str_replace( '\\', '/', $m[0] );
				foreach ( $roots as $root => $label ) {
					if ( 0 === strpos( $p, $root ) ) {
						return $label . substr( $p, strlen( $root ) );
					}
				}
				return basename( $p );
			},
			$s
		);
	}
}
