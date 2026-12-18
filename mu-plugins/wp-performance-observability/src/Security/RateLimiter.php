<?php
/**
 * RUM rate limiting and duplicate protection without persistent IP tracking.
 *
 * With a persistent object cache: a global per-minute counter, a per-client
 * counter keyed by a salted hash that rotates daily and expires after 2
 * minutes, and a navigation-id dedupe key. Without one: a file-based global
 * per-minute counter only (no per-client limit, no dedupe; reports dedupe).
 *
 * @package WPO
 */

namespace WPO\Security;

use WPO\Core\Config;
use WPO\Storage\StorageManager;

/**
 * Rate limiter.
 */
final class RateLimiter {

	/** @var Config */
	private $config;

	/** @var StorageManager */
	private $storage;

	/** @var bool */
	private $ext;

	/**
	 * Constructor.
	 *
	 * @param Config         $config Config.
	 * @param StorageManager $storage Storage.
	 * @param bool|null      $ext Force external cache detection (tests).
	 */
	public function __construct( Config $config, StorageManager $storage, ?bool $ext = null ) {
		$this->config  = $config;
		$this->storage = $storage;
		$this->ext     = null !== $ext ? $ext : ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() );
	}

	/**
	 * Ephemeral client key (never stored on disk).
	 *
	 * @param string $ip IP.
	 */
	public static function client_key( string $ip ): string {
		// Constants so the key is the same before and after pluggable.php loads (early ingest).
		$salt = ( defined( 'NONCE_KEY' ) ? (string) NONCE_KEY : '' ) . ( defined( 'NONCE_SALT' ) ? (string) NONCE_SALT : '' );
		if ( '' === $salt ) {
			$salt = defined( 'ABSPATH' ) ? ABSPATH : 'wpo';
		}
		return substr( hash_hmac( 'sha256', $ip, $salt . gmdate( 'Ymd' ) ), 0, 16 );
	}

	/**
	 * Client IP for rate limiting only.
	 *
	 * @param array $server $_SERVER.
	 */
	public static function client_ip( array $server ): string {
		foreach ( array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR' ) as $k ) {
			if ( ! empty( $server[ $k ] ) && is_string( $server[ $k ] ) ) {
				return trim( explode( ',', $server[ $k ] )[0] );
			}
		}
		return '';
	}

	/**
	 * Check and count one beacon.
	 *
	 * @param string $ip Client IP.
	 * @return string '' when allowed, else the reason.
	 */
	public function hit( string $ip ): string {
		$minute = (int) floor( time() / 60 );
		$global = (int) $this->config->get( 'rum.global_per_minute', 600 );
		$client = (int) $this->config->get( 'rum.client_per_minute', 20 );
		if ( $this->ext ) {
			if ( $this->incr( 'rum_g_' . $minute ) > $global ) {
				return 'rate_global';
			}
			if ( '' !== $ip && $this->incr( 'rum_c_' . self::client_key( $ip ) . '_' . $minute ) > $client ) {
				return 'rate_client';
			}
			return '';
		}
		return $this->file_hit( $minute ) > $global ? 'rate_global' : '';
	}

	/**
	 * Object cache counter.
	 *
	 * @param string $key Key.
	 */
	private function incr( string $key ): int {
		if ( wp_cache_add( $key, 1, 'wpo', 120 ) ) {
			return 1;
		}
		$n = wp_cache_incr( $key, 1, 'wpo' );
		return false === $n ? 1 : (int) $n;
	}

	/**
	 * File-based global counter.
	 *
	 * @param int $minute Minute.
	 */
	private function file_hit( int $minute ): int {
		if ( true !== $this->storage->prepare() ) {
			return 0;
		}
		$f   = $this->storage->state_dir() . '/rum-rate.json';
		$new = ! file_exists( $f );
		$fh  = @fopen( $f, 'c+' ); // phpcs:ignore
		if ( $fh && $new ) {
			@chmod( $f, 0640 ); // phpcs:ignore
		}
		if ( ! $fh ) {
			return 0;
		}
		$n = 0;
		if ( flock( $fh, LOCK_EX ) ) {
			$raw = stream_get_contents( $fh );
			$d   = is_string( $raw ) ? json_decode( $raw, true ) : null;
			$n   = ( is_array( $d ) && (int) ( $d['m'] ?? 0 ) === $minute ) ? (int) $d['n'] + 1 : 1;
			ftruncate( $fh, 0 );
			rewind( $fh );
			fwrite( $fh, (string) json_encode( array( 'm' => $minute, 'n' => $n ) ) ); // phpcs:ignore
			fflush( $fh );
			flock( $fh, LOCK_UN );
		}
		fclose( $fh ); // phpcs:ignore
		return $n;
	}

	/**
	 * Duplicate navigation id? (only with a persistent object cache)
	 *
	 * @param string $nid Navigation id.
	 * @return bool|null null when it cannot be checked.
	 */
	public function duplicate( string $nid ): ?bool {
		if ( ! $this->ext ) {
			return null;
		}
		return ! wp_cache_add( 'rum_n_' . $nid, 1, 'wpo', (int) $this->config->get( 'rum.dedupe_seconds', 1800 ) );
	}
}
