<?php
/**
 * Log directory layout, quota, retention, emergency flag, suspensions.
 *
 * @package WPO
 */

namespace WPO\Storage;

use WPO\Core\Config;

/**
 * Storage manager. Every method fails closed for writing and open for the site:
 * errors are returned, never thrown.
 */
final class StorageManager {

	public const STREAMS = array( 'requests', 'lifecycle', 'plugins', 'hooks', 'database', 'woocommerce', 'external-http', 'browser-rum', 'integrations', 'errors', 'cron', 'reports', 'server' );

	/** @var Config */
	private $config;

	/** @var string */
	private $dir;

	/** @var array{ok:bool,reason:string,public:bool} */
	private $check;

	/** @var array|null */
	private $usage = null;

	/** @var bool */
	private $prepared = false;

	/**
	 * Constructor.
	 *
	 * @param Config $config Config.
	 */
	public function __construct( Config $config ) {
		$this->config = $config;
		$this->dir    = PathGuard::resolve( (string) $config->get( 'storage.log_dir', '' ) );
		$this->check  = PathGuard::check( $this->dir, (bool) $config->get( 'storage.allow_public_dir', false ) );
	}

	/**
	 * Log directory path.
	 */
	public function dir(): string {
		return $this->dir;
	}

	/**
	 * Validation result.
	 */
	public function check(): array {
		return $this->check;
	}

	/**
	 * Path of the state directory.
	 */
	public function state_dir(): string {
		return $this->dir . '/state';
	}

	/**
	 * Emergency flag path.
	 */
	public function emergency_flag(): string {
		return $this->state_dir() . '/DISABLED';
	}

	/**
	 * Is the emergency flag set? (one stat; no directory creation)
	 */
	public function is_emergency(): bool {
		return $this->check['ok'] && @file_exists( $this->emergency_flag() ); // phpcs:ignore
	}

	/**
	 * Create the directory tree if needed.
	 *
	 * @return bool|string true or a reason.
	 */
	public function prepare() {
		if ( $this->prepared ) {
			return true;
		}
		if ( ! $this->check['ok'] ) {
			return $this->check['reason'];
		}
		$mode = (int) $this->config->get( 'storage.dir_mode', 0750 );
		if ( ! is_dir( $this->dir ) && ! @mkdir( $this->dir, $mode, true ) && ! is_dir( $this->dir ) ) { // phpcs:ignore
			return 'log_dir_not_creatable';
		}
		if ( ! is_writable( $this->dir ) ) {
			return 'log_dir_not_writable';
		}
		if ( ! is_dir( $this->state_dir() ) ) {
			@mkdir( $this->state_dir(), $mode, true ); // phpcs:ignore
		}
		if ( $this->check['public'] ) {
			PathGuard::protect( $this->dir );
		}
		$this->prepared = true;
		return true;
	}

	/**
	 * Directory for a stream (created on demand).
	 *
	 * @param string $stream Stream.
	 */
	public function stream_dir( string $stream ): ?string {
		if ( ! in_array( $stream, self::STREAMS, true ) ) {
			return null;
		}
		if ( true !== $this->prepare() ) {
			return null;
		}
		$d = $this->dir . '/' . $stream;
		if ( ! is_dir( $d ) && ! @mkdir( $d, (int) $this->config->get( 'storage.dir_mode', 0750 ), true ) && ! is_dir( $d ) ) { // phpcs:ignore
			return null;
		}
		return $d;
	}

	/**
	 * Cached usage summary from state/usage.json.
	 */
	public function usage(): array {
		if ( null !== $this->usage ) {
			return $this->usage;
		}
		$f = $this->state_dir() . '/usage.json';
		$u = array();
		if ( $this->check['ok'] && is_readable( $f ) ) {
			$raw = @file_get_contents( $f ); // phpcs:ignore
			$u   = is_string( $raw ) ? json_decode( $raw, true ) : array();
		}
		$this->usage = is_array( $u ) ? $u : array();
		return $this->usage;
	}

	/**
	 * May records be written now (quota and disk checks from the last maintenance)?
	 */
	public function writable(): bool {
		if ( ! $this->check['ok'] ) {
			return false;
		}
		$u = $this->usage();
		return empty( $u['over_quota'] ) && empty( $u['low_disk'] );
	}

	/**
	 * Run maintenance if it is due. Called from the shutdown of sampled requests only.
	 */
	public function maybe_maintain(): void {
		if ( ! $this->check['ok'] ) {
			return;
		}
		$u   = $this->usage();
		$due = (int) ( $u['checked_at'] ?? 0 ) + (int) $this->config->get( 'storage.maintenance_interval', 600 );
		if ( time() < $due ) {
			return;
		}
		$this->maintain( false );
	}

	/**
	 * Retention + usage + disk check. Holds a non-blocking lock so only one process runs it.
	 *
	 * @param bool $dry_run Report only.
	 * @return array Summary.
	 */
	public function maintain( bool $dry_run ): array {
		$summary = array( 'deleted' => array(), 'bytes' => 0, 'files' => 0, 'over_quota' => false, 'low_disk' => false, 'free' => null, 'locked' => false );
		if ( true !== $this->prepare() ) {
			return $summary;
		}
		$lock = @fopen( $this->state_dir() . '/maintenance.lock', 'c' ); // phpcs:ignore
		@chmod( $this->state_dir() . '/maintenance.lock', 0640 ); // phpcs:ignore
		if ( ! $lock || ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			if ( $lock ) {
				fclose( $lock ); // phpcs:ignore
			}
			$summary['locked'] = true;
			return $summary;
		}
		try {
			$cutoff = gmdate( 'Y-m-d', time() - ( (int) $this->config->get( 'storage.retention_days', 7 ) * 86400 ) );
			foreach ( $this->files() as $f ) {
				if ( 'reports' !== $f['stream'] && '' !== $f['date'] && $f['date'] < $cutoff ) {
					$summary['deleted'][] = $f['name'];
					if ( ! $dry_run ) {
						@unlink( $f['path'] ); // phpcs:ignore
					}
					continue;
				}
				$summary['bytes'] += $f['size'];
				++$summary['files'];
			}
			$free                  = @disk_free_space( $this->dir ); // phpcs:ignore
			$summary['free']       = false === $free ? null : (int) $free;
			$summary['over_quota'] = $summary['bytes'] >= (int) $this->config->get( 'storage.max_total_bytes' );
			$summary['low_disk']   = null !== $summary['free'] && $summary['free'] < (int) $this->config->get( 'storage.min_free_disk_bytes' );
			if ( ! $dry_run ) {
				$this->usage = array(
					'checked_at' => time(),
					'bytes'      => $summary['bytes'],
					'files'      => $summary['files'],
					'free'       => $summary['free'],
					'over_quota' => $summary['over_quota'],
					'low_disk'   => $summary['low_disk'],
				);
				self::atomic_write( $this->state_dir() . '/usage.json', \WPO\Support\Json::encode( $this->usage ) );
			}
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock ); // phpcs:ignore
		}
		return $summary;
	}

	/**
	 * All log files.
	 *
	 * @return array<int,array{stream:string,name:string,path:string,size:int,date:string,mtime:int}>
	 */
	public function files(): array {
		$out = array();
		if ( ! $this->check['ok'] || ! is_dir( $this->dir ) ) {
			return $out;
		}
		foreach ( self::STREAMS as $stream ) {
			$d = $this->dir . '/' . $stream;
			if ( ! is_dir( $d ) ) {
				continue;
			}
			foreach ( (array) @scandir( $d ) as $name ) { // phpcs:ignore
				if ( ! is_string( $name ) || '.' === $name[0] ) {
					continue;
				}
				$p = $d . '/' . $name;
				if ( ! is_file( $p ) ) {
					continue;
				}
				$date = preg_match( '/(\d{4}-\d{2}-\d{2})/', $name, $m ) ? $m[1] : '';
				$out[] = array(
					'stream' => $stream,
					'name'   => $stream . '/' . $name,
					'path'   => $p,
					'size'   => (int) @filesize( $p ), // phpcs:ignore
					'date'   => $date,
					'mtime'  => (int) @filemtime( $p ), // phpcs:ignore
				);
			}
		}
		return $out;
	}

	/**
	 * Read suspended collectors (id => until).
	 */
	public function suspensions(): array {
		$f = $this->state_dir() . '/suspended.json';
		if ( ! $this->check['ok'] || ! @is_file( $f ) ) { // phpcs:ignore
			return array();
		}
		$raw = json_decode( (string) @file_get_contents( $f ), true ); // phpcs:ignore
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$now = time();
		$out = array();
		foreach ( $raw as $id => $row ) {
			if ( is_array( $row ) && (int) ( $row['until'] ?? 0 ) > $now ) {
				$out[ (string) $id ] = $row;
			}
		}
		return $out;
	}

	/**
	 * Suspend a collector.
	 *
	 * @param string $id Collector.
	 * @param string $reason Reason.
	 */
	public function suspend( string $id, string $reason ): void {
		if ( true !== $this->prepare() ) {
			return;
		}
		$all        = $this->suspensions();
		$all[ $id ] = array(
			'until'  => time() + (int) $this->config->get( 'limits.suspend_seconds', 3600 ),
			'reason' => substr( $reason, 0, 200 ),
			'at'     => time(),
		);
		self::atomic_write( $this->state_dir() . '/suspended.json', \WPO\Support\Json::encode( $all ) );
	}

	/**
	 * Clear suspensions.
	 */
	public function clear_suspensions(): void {
		@unlink( $this->state_dir() . '/suspended.json' ); // phpcs:ignore
	}

	/**
	 * Add to the per-day count of records that could not be written.
	 *
	 * @param int $n Records.
	 */
	public function count_dropped( int $n ): void {
		$file = $this->state_dir() . '/dropped.json';
		if ( ! is_dir( dirname( $file ) ) ) {
			return;
		}
		$data = self::read_dropped_file( $file );
		$day  = gmdate( 'Y-m-d' );
		$data[ $day ] = (int) ( $data[ $day ] ?? 0 ) + $n;
		self::atomic_write( $file, (string) json_encode( array_slice( $data, -30, null, true ) ) );
	}

	/**
	 * Records dropped per day.
	 *
	 * @return array<string,int>
	 */
	public function dropped(): array {
		return self::read_dropped_file( $this->state_dir() . '/dropped.json' );
	}

	/**
	 * Read the dropped counter.
	 *
	 * @param string $file File.
	 */
	private static function read_dropped_file( string $file ): array {
		$d = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : array(); // phpcs:ignore
		return is_array( $d ) ? $d : array();
	}

	/**
	 * Write a file atomically (temp + rename).
	 *
	 * @param string $file Path.
	 * @param string $data Data.
	 */
	public static function atomic_write( string $file, string $data ): bool {
		$tmp = $file . '.' . bin2hex( random_bytes( 4 ) ) . '.tmp';
		if ( false === @file_put_contents( $tmp, $data ) ) { // phpcs:ignore
			return false;
		}
		@chmod( $tmp, 0640 ); // phpcs:ignore
		if ( ! @rename( $tmp, $file ) ) { // phpcs:ignore
			@unlink( $tmp ); // phpcs:ignore
			return false;
		}
		return true;
	}

	/**
	 * Config accessor.
	 */
	public function config(): Config {
		return $this->config;
	}
}
