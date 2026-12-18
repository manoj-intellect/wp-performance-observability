<?php
/**
 * Streaming JSONL reader (constant memory per line).
 *
 * @package WPO
 */

namespace WPO\Reporting;

/**
 * Reads stream files in a time window.
 */
final class LogReader {

	/** @var string */
	private $dir;

	/** @var array<string,int> */
	public $stats = array( 'files' => 0, 'lines' => 0, 'bad' => 0, 'out_of_window' => 0, 'schema_mismatch' => 0 );

	/**
	 * Constructor.
	 *
	 * @param string $dir Log directory.
	 */
	public function __construct( string $dir ) {
		$this->dir = rtrim( $dir, '/' );
	}

	/**
	 * Files of a stream overlapping [from, to] (by date in the file name).
	 *
	 * @param string $stream Stream.
	 * @param int    $from Unix from.
	 * @param int    $to Unix to.
	 * @return string[]
	 */
	public function files( string $stream, int $from, int $to ): array {
		$d = $this->dir . '/' . $stream;
		if ( ! is_dir( $d ) ) {
			return array();
		}
		$lo  = gmdate( 'Y-m-d', $from );
		$hi  = gmdate( 'Y-m-d', $to );
		$out = array();
		foreach ( (array) scandir( $d ) as $name ) {
			if ( ! is_string( $name ) || ! preg_match( '/^' . preg_quote( $stream, '/' ) . '-(\d{4}-\d{2}-\d{2})(?:\.(\d+))?\.jsonl$/', $name, $m ) ) {
				continue;
			}
			if ( $m[1] >= $lo && $m[1] <= $hi ) {
				$out[ $m[1] . sprintf( '%05d', (int) ( $m[2] ?? 0 ) ) ] = $d . '/' . $name;
			}
		}
		ksort( $out );
		return array_values( $out );
	}

	/**
	 * Records of a stream in the window.
	 *
	 * @param string $stream Stream.
	 * @param int    $from Unix from.
	 * @param int    $to Unix to.
	 * @return \Generator<int,array>
	 */
	public function records( string $stream, int $from, int $to ): \Generator {
		$lo = gmdate( 'Y-m-d\TH:i:s', $from );
		$hi = gmdate( 'Y-m-d\TH:i:s', $to ) . '.999Z';
		foreach ( $this->files( $stream, $from, $to ) as $file ) {
			$fh = @fopen( $file, 'rb' ); // phpcs:ignore
			if ( ! $fh ) {
				continue;
			}
			++$this->stats['files'];
			while ( false !== ( $line = fgets( $fh, 1048576 ) ) ) { // phpcs:ignore
				++$this->stats['lines'];
				$line = trim( $line );
				if ( '' === $line ) {
					continue;
				}
				$r = json_decode( $line, true );
				if ( ! is_array( $r ) ) {
					++$this->stats['bad'];
					continue;
				}
				$ts = (string) ( $r['ts'] ?? '' );
				if ( $ts < $lo || $ts > $hi ) {
					++$this->stats['out_of_window'];
					continue;
				}
				if ( (int) ( $r['schema'] ?? 0 ) !== 1 ) {
					++$this->stats['schema_mismatch'];
				}
				yield $r;
			}
			fclose( $fh ); // phpcs:ignore
		}
	}

	/**
	 * Parse a window option ("24h", "48h", "7d", "30m").
	 *
	 * @param string $last Window.
	 */
	public static function parse_last( string $last ): int {
		if ( preg_match( '/^(\d+(?:\.\d+)?)\s*([mhdw])$/i', trim( $last ), $m ) ) {
			$mult = array( 'm' => 60, 'h' => 3600, 'd' => 86400, 'w' => 604800 );
			return (int) round( (float) $m[1] * $mult[ strtolower( $m[2] ) ] );
		}
		return 0;
	}

	/**
	 * Parse a time option (ISO-8601 or "YYYY-MM-DD HH:MM", UTC).
	 *
	 * @param string $t Time.
	 */
	public static function parse_time( string $t ): ?int {
		$t = trim( $t );
		if ( '' === $t ) {
			return null;
		}
		if ( ctype_digit( $t ) ) {
			return (int) $t;
		}
		$ts = strtotime( $t . ( preg_match( '/(Z|[+\-]\d{2}:?\d{2})$/', $t ) ? '' : ' UTC' ) );
		return false === $ts ? null : $ts;
	}
}
