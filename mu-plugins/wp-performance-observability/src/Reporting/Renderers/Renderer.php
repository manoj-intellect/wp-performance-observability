<?php
/**
 * Report renderers: markdown, html, csv, json, plain text.
 *
 * @package WPO
 */

namespace WPO\Reporting\Renderers;

use WPO\Support\Json;

/**
 * Renderer.
 */
final class Renderer {

	/**
	 * Cell to string.
	 *
	 * @param mixed $v Value.
	 */
	public static function cell( $v ): string {
		if ( null === $v ) {
			return '';
		}
		if ( is_bool( $v ) ) {
			return $v ? 'yes' : 'no';
		}
		if ( is_array( $v ) ) {
			return Json::encode( $v );
		}
		if ( is_float( $v ) ) {
			return rtrim( rtrim( number_format( $v, 3, '.', '' ), '0' ), '.' );
		}
		return (string) $v;
	}

	/**
	 * Render.
	 *
	 * @param array  $report Report.
	 * @param string $format markdown|html|csv|json|text.
	 */
	public static function render( array $report, string $format ): string {
		switch ( $format ) {
			case 'json':
				return (string) json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR ); // phpcs:ignore
			case 'csv':
				return self::csv( $report );
			case 'html':
				return self::html( $report );
			case 'text':
				return self::text( $report );
			default:
				return self::markdown( $report );
		}
	}

	/**
	 * Markdown.
	 *
	 * @param array $report Report.
	 */
	public static function markdown( array $report ): string {
		$o   = array();
		$o[] = '# WP Performance Observability report';
		$o[] = '';
		$o[] = sprintf( 'Generated %s. Window %s → %s (UTC).', $report['generated_at'] ?? '', $report['window']['from'] ?? '', $report['window']['to'] ?? '' );
		if ( ! empty( $report['filters'] ) ) {
			$o[] = 'Filters: ' . self::cell( $report['filters'] );
		}
		$o[] = '';
		foreach ( (array) ( $report['sections'] ?? array() ) as $s ) {
			$o[] = '## ' . $s['title'];
			$o[] = '';
			if ( $s['rows'] ) {
				$cols = $s['columns'];
				$o[]  = '| ' . implode( ' | ', $cols ) . ' |';
				$o[]  = '|' . str_repeat( ' --- |', count( $cols ) );
				foreach ( $s['rows'] as $r ) {
					$cells = array();
					foreach ( $cols as $c ) {
						$cells[] = str_replace( array( '|', "\n" ), array( '\\|', ' ' ), self::cell( $r[ $c ] ?? null ) );
					}
					$o[] = '| ' . implode( ' | ', $cells ) . ' |';
				}
			} else {
				$o[] = '_No data in this window._';
			}
			$o[] = '';
			foreach ( (array) $s['notes'] as $n ) {
				$o[] = '> ' . $n;
				$o[] = '>';
			}
			if ( $s['notes'] ) {
				array_pop( $o );
			}
			$o[] = '';
		}
		return implode( "\n", $o ) . "\n";
	}

	/**
	 * Escape HTML.
	 *
	 * @param string $s String.
	 */
	private static function e( string $s ): string {
		return htmlspecialchars( $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * Standalone HTML (inline CSS, no scripts, no external requests).
	 *
	 * @param array $report Report.
	 * @param bool  $fragment Without html/head wrapper (dashboard).
	 */
	public static function html( array $report, bool $fragment = false ): string {
		$o = array();
		if ( ! $fragment ) {
			$o[] = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WP Performance Observability report</title>';
			$o[] = '<style>body{font:14px/1.45 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;margin:24px;color:#1d2327;max-width:1400px}h1{font-size:22px}h2{font-size:17px;margin-top:32px;border-bottom:1px solid #dcdcde;padding-bottom:4px}table{border-collapse:collapse;width:100%;font-size:12.5px;margin:8px 0}th,td{border:1px solid #dcdcde;padding:4px 6px;text-align:left;vertical-align:top}th{background:#f6f7f7;position:sticky;top:0}td.n{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}.notes{color:#50575e;font-size:12.5px}.notes p{margin:4px 0}.meta{color:#50575e}.wpo-wrap{overflow-x:auto}</style></head><body>';
			$o[] = '<h1>WP Performance Observability report</h1>';
		}
		$o[] = '<p class="meta">Generated ' . self::e( (string) ( $report['generated_at'] ?? '' ) ) . '. Window ' . self::e( (string) ( $report['window']['from'] ?? '' ) ) . ' → ' . self::e( (string) ( $report['window']['to'] ?? '' ) ) . ' (UTC).</p>';
		foreach ( (array) ( $report['sections'] ?? array() ) as $s ) {
			$o[] = '<h2 id="' . self::e( $s['id'] ) . '">' . self::e( $s['title'] ) . '</h2>';
			if ( $s['rows'] ) {
				$o[] = '<div class="wpo-wrap"><table><thead><tr>';
				foreach ( $s['columns'] as $c ) {
					$o[] = '<th scope="col">' . self::e( $c ) . '</th>';
				}
				$o[] = '</tr></thead><tbody>';
				foreach ( $s['rows'] as $r ) {
					$o[] = '<tr>';
					foreach ( $s['columns'] as $c ) {
						$v   = $r[ $c ] ?? null;
						$o[] = '<td' . ( is_int( $v ) || is_float( $v ) ? ' class="n"' : '' ) . '>' . self::e( self::cell( $v ) ) . '</td>';
					}
					$o[] = '</tr>';
				}
				$o[] = '</tbody></table></div>';
			} else {
				$o[] = '<p><em>No data in this window.</em></p>';
			}
			if ( $s['notes'] ) {
				$o[] = '<div class="notes">';
				foreach ( $s['notes'] as $n ) {
					$o[] = '<p>' . self::e( (string) $n ) . '</p>';
				}
				$o[] = '</div>';
			}
		}
		if ( ! $fragment ) {
			$o[] = '</body></html>';
		}
		return implode( "\n", $o ) . "\n";
	}

	/**
	 * CSV: one block per section, first column = section id. Formula injection is neutralised.
	 *
	 * @param array $report Report.
	 */
	public static function csv( array $report ): string {
		$fh = fopen( 'php://temp', 'w+' ); // phpcs:ignore
		foreach ( (array) ( $report['sections'] ?? array() ) as $s ) {
			fputcsv( $fh, array_merge( array( 'section' ), $s['columns'] ), ',', '"', '\\' );
			foreach ( $s['rows'] as $r ) {
				$line = array( $s['id'] );
				foreach ( $s['columns'] as $c ) {
					$v = self::cell( $r[ $c ] ?? null );
					if ( '' !== $v && in_array( $v[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) && ! is_numeric( $v ) ) {
						$v = "'" . $v;
					}
					$line[] = $v;
				}
				fputcsv( $fh, $line, ',', '"', '\\' );
			}
			fputcsv( $fh, array(), ',', '"', '\\' );
		}
		rewind( $fh );
		$out = (string) stream_get_contents( $fh );
		fclose( $fh ); // phpcs:ignore
		return $out;
	}

	/**
	 * Plain text tables (used when WP-CLI formatting is not available).
	 *
	 * @param array $report Report.
	 */
	public static function text( array $report ): string {
		$o = array();
		foreach ( (array) ( $report['sections'] ?? array() ) as $s ) {
			$o[] = '== ' . $s['title'] . ' ==';
			$o[] = self::table( $s['columns'], $s['rows'] );
			foreach ( (array) $s['notes'] as $n ) {
				$o[] = '  * ' . $n;
			}
			$o[] = '';
		}
		return implode( "\n", $o );
	}

	/**
	 * ASCII table.
	 *
	 * @param array $cols Columns.
	 * @param array $rows Rows.
	 */
	public static function table( array $cols, array $rows ): string {
		if ( ! $rows ) {
			return '  (no data)';
		}
		$w = array();
		foreach ( $cols as $c ) {
			$w[ $c ] = strlen( $c );
		}
		$cells = array();
		foreach ( $rows as $r ) {
			$line = array();
			foreach ( $cols as $c ) {
				$v = self::cell( $r[ $c ] ?? null );
				if ( strlen( $v ) > 60 ) {
					$v = substr( $v, 0, 57 ) . '...';
				}
				$line[ $c ] = $v;
				$w[ $c ]    = max( $w[ $c ], strlen( $v ) );
			}
			$cells[] = $line;
		}
		$sep = '+';
		$hdr = '|';
		foreach ( $cols as $c ) {
			$sep .= str_repeat( '-', $w[ $c ] + 2 ) . '+';
			$hdr .= ' ' . str_pad( $c, $w[ $c ] ) . ' |';
		}
		$o = array( $sep, $hdr, $sep );
		foreach ( $cells as $line ) {
			$l = '|';
			foreach ( $cols as $c ) {
				$l .= ' ' . str_pad( $line[ $c ], $w[ $c ] ) . ' |';
			}
			$o[] = $l;
		}
		$o[] = $sep;
		return implode( "\n", $o );
	}
}
