<?php
/**
 * Resolves and validates the private log directory.
 *
 * @package WPO
 */

namespace WPO\Storage;

/**
 * Never silently falls back to a public directory.
 */
final class PathGuard {

	/**
	 * Resolve the configured or default log directory.
	 *
	 * @param string $configured Configured path ('' = default).
	 * @return string Absolute path (may not exist yet).
	 */
	public static function resolve( string $configured ): string {
		if ( '' !== $configured ) {
			return self::normalise( $configured );
		}
		$root   = self::normalise( defined( 'ABSPATH' ) ? ABSPATH : getcwd() );
		$parent = dirname( $root );
		// Cloudways and several hosts provide a private sibling of public_html.
		if ( is_dir( $parent . '/private_html' ) && is_writable( $parent . '/private_html' ) ) {
			return $parent . '/private_html/performance-logs';
		}
		return $parent . '/performance-logs';
	}

	/**
	 * Normalise slashes, strip trailing slash.
	 *
	 * @param string $p Path.
	 */
	public static function normalise( string $p ): string {
		$p = str_replace( '\\', '/', $p );
		$p = preg_replace( '#/+#', '/', $p );
		return '/' === $p ? $p : rtrim( (string) $p, '/' );
	}

	/**
	 * Real path of the nearest existing ancestor (resolves symlinks).
	 *
	 * @param string $p Path.
	 */
	public static function nearest_real( string $p ): string {
		$p     = self::normalise( $p );
		$tail  = array();
		$guard = 0;
		while ( ! file_exists( $p ) && '/' !== $p && '' !== $p && $guard++ < 64 ) {
			array_unshift( $tail, basename( $p ) );
			$p = dirname( $p );
		}
		$real = realpath( $p );
		$real = false === $real ? $p : self::normalise( $real );
		return $tail ? rtrim( $real, '/' ) . '/' . implode( '/', $tail ) : $real;
	}

	/**
	 * Is the path inside a public web root?
	 *
	 * @param string $p Path.
	 */
	public static function is_public( string $p ): bool {
		$target = self::nearest_real( $p ) . '/';
		$roots  = array();
		if ( defined( 'ABSPATH' ) ) {
			$roots[] = ABSPATH;
		}
		if ( ! empty( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] ) ) {
			$roots[] = $_SERVER['DOCUMENT_ROOT']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		}
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$roots[] = WP_CONTENT_DIR;
		}
		foreach ( $roots as $root ) {
			$r = realpath( $root );
			if ( false === $r ) {
				continue;
			}
			$r = rtrim( self::normalise( $r ), '/' ) . '/';
			if ( '/' !== $r && 0 === strpos( $target, $r ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Validate a directory for writing.
	 *
	 * @param string $dir Directory.
	 * @param bool   $allow_public Explicit opt-in to a public location.
	 * @return array{ok:bool,reason:string,public:bool}
	 */
	public static function check( string $dir, bool $allow_public ): array {
		if ( '' === $dir || ( '/' !== $dir[0] && ! preg_match( '#^[A-Za-z]:/#', $dir ) ) ) {
			return array( 'ok' => false, 'reason' => 'log_dir_not_absolute', 'public' => false );
		}
		if ( false !== strpos( $dir, '..' ) ) {
			return array( 'ok' => false, 'reason' => 'log_dir_contains_dot_dot', 'public' => false );
		}
		$public = self::is_public( $dir );
		if ( $public && ! $allow_public ) {
			return array( 'ok' => false, 'reason' => 'log_dir_inside_web_root', 'public' => true );
		}
		return array( 'ok' => true, 'reason' => '', 'public' => $public );
	}

	/**
	 * Write deny files into a directory (only used when a public location was explicitly allowed).
	 *
	 * @param string $dir Directory.
	 */
	public static function protect( string $dir ): void {
		$files = array(
			'.htaccess'  => "Require all denied\nDeny from all\n",
			'index.php'  => "<?php\n// Silence.\n",
			'web.config' => "<?xml version=\"1.0\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
		);
		foreach ( $files as $name => $body ) {
			$f = $dir . '/' . $name;
			if ( ! file_exists( $f ) ) {
				@file_put_contents( $f, $body ); // phpcs:ignore
			}
		}
	}
}
