<?php
/**
 * Plugin loading profiler.
 *
 * Intervals are wall-clock time between consecutive load checkpoints
 * (`mu_plugin_loaded`, `network_plugin_loaded`, `plugin_loaded`). Each interval
 * covers the plugin's include and everything that include triggered; since
 * WordPress 6.7 it also covers core's get_plugin_data() for that plugin.
 * These are estimates, not plugin-exclusive CPU time.
 *
 * @package WPO
 */

namespace WPO\Profilers;

use WPO\Collectors\AbstractCollector;
use WPO\Core\Clock;
use WPO\Core\RequestContext;

/**
 * Plugin load intervals.
 */
final class PluginLoadProfiler extends AbstractCollector {

	/** @var array<int,array> */
	private $items = array();

	/** @var int */
	private $last_ns = 0;

	/** @var int */
	private $last_mem = 0;

	/** @var int|null */
	private $last_q = null;

	/** @var array<string,float> */
	private $phases = array();

	/** @var int|null */
	private $mu_end_ns = null;

	/** @var bool */
	private $plugins_started = false;

	/** @var array */
	private $mu_before = array();

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'plugins';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return 'Plugin loading';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function supports( RequestContext $ctx ): bool {
		// Only useful when we are loaded before plugins.
		return ! did_action( 'plugins_loaded' );
	}

	/**
	 * Checkpoint.
	 *
	 * @param string $kind mu|network|plugin.
	 * @param string $file File.
	 */
	public function mark( string $kind, string $file ): void {
		$now = Clock::ns();
		$mem = memory_get_usage();
		$q   = BoundaryTracker::queries();
		$row = array(
			'kind'  => $kind,
			'slug'  => self::slug( $file, $kind ),
			'ms'    => Clock::ms( $now - $this->last_ns ),
			'mem'   => $mem - $this->last_mem,
			'order' => count( $this->items ),
		);
		if ( null !== $q && null !== $this->last_q ) {
			$row['queries'] = $q - $this->last_q;
		}
		if ( 'plugin' === $kind && ! $this->plugins_started ) {
			$row['includes_core_setup'] = true;
		}
		if ( 'plugin' === $kind ) {
			$this->plugins_started = true;
		}
		$this->items[]  = $row;
		$this->last_ns  = Clock::ns();
		$this->last_mem = memory_get_usage();
		$this->last_q   = $q;
	}

	/**
	 * Plugin slug from a path.
	 *
	 * @param string $file File.
	 * @param string $kind Kind.
	 */
	public static function slug( string $file, string $kind ): string {
		$file = str_replace( '\\', '/', $file );
		$base = 'mu' === $kind && defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : ( defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '' );
		$base = rtrim( str_replace( '\\', '/', $base ), '/' ) . '/';
		$rel  = 0 === strpos( $file, $base ) ? substr( $file, strlen( $base ) ) : basename( dirname( $file ) ) . '/' . basename( $file );
		$parts = explode( '/', $rel );
		return count( $parts ) > 1 ? $parts[0] : preg_replace( '/\.php$/', '', $parts[0] );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function start( RequestContext $ctx ): void {
		$this->last_ns  = Clock::ns();
		$this->last_mem = memory_get_usage();
		$this->last_q   = BoundaryTracker::queries();
		// MU plugins that loaded before this one are listed but not timed.
		if ( function_exists( 'wp_get_mu_plugins' ) ) {
			$self = defined( 'WPO_DIR' ) ? str_replace( '\\', '/', dirname( WPO_DIR ) ) : '';
			foreach ( wp_get_mu_plugins() as $mu ) {
				$mu = str_replace( '\\', '/', $mu );
				if ( '' !== $self && 0 === strpos( $mu, $self . '/' ) && false !== strpos( basename( $mu ), 'performance-observability' ) ) {
					break;
				}
				$this->mu_before[] = self::slug( $mu, 'mu' );
			}
		}
		$self = $this;
		add_action(
			'mu_plugin_loaded',
			static function ( $file = '' ) use ( $self ) {
				$self->mark( 'mu', (string) $file );
			},
			PHP_INT_MIN,
			1
		);
		add_action(
			'network_plugin_loaded',
			static function ( $file = '' ) use ( $self ) {
				$self->mark( 'network', (string) $file );
			},
			PHP_INT_MIN,
			1
		);
		add_action(
			'muplugins_loaded',
			static function () use ( $self ) {
				$self->phase( 'muplugins_loaded_end' );
			},
			PHP_INT_MAX,
			0
		);
		// Marker only: returns the option value unchanged. The first read after
		// muplugins_loaded is core's wp_get_active_and_valid_plugins(), so this
		// separates core set-up time from the first plugin include.
		add_filter(
			'option_active_plugins',
			static function ( $value ) use ( $self ) {
				$self->phase( 'active_plugins_read' );
				return $value;
			},
			PHP_INT_MAX,
			1
		);
		add_action(
			'plugin_loaded',
			static function ( $file = '' ) use ( $self ) {
				$self->mark( 'plugin', (string) $file );
			},
			PHP_INT_MIN,
			1
		);
		add_action(
			'plugins_loaded',
			static function () use ( $self ) {
				$self->phase( 'plugins_loaded_start' );
			},
			PHP_INT_MIN,
			0
		);
	}

	/**
	 * Phase marks.
	 *
	 * @param string $name Name.
	 */
	public function phase( string $name ): void {
		if ( isset( $this->phases[ $name ] ) ) {
			return;
		}
		if ( 'active_plugins_read' === $name && ( ! did_action( 'muplugins_loaded' ) || $this->plugins_started ) ) {
			return;
		}
		$now                   = Clock::ns();
		$this->phases[ $name ] = $now;
		if ( 'muplugins_loaded_end' === $name || 'active_plugins_read' === $name ) {
			// Restart the interval chain so the first plugin excludes core set-up.
			$this->last_ns  = $now;
			$this->last_mem = memory_get_usage();
			$this->last_q   = BoundaryTracker::queries();
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function collect( RequestContext $ctx ): array {
		$ph    = $this->phases;
		$named = array();
		if ( isset( $ph['muplugins_loaded_end'], $ph['active_plugins_read'] ) ) {
			$named['core_between_mu_and_plugins_ms'] = Clock::ms( $ph['active_plugins_read'] - $ph['muplugins_loaded_end'] );
			foreach ( $this->items as &$it ) {
				if ( ! empty( $it['includes_core_setup'] ) ) {
					unset( $it['includes_core_setup'] );
				}
			}
			unset( $it );
		}
		$total = array( 'mu' => 0.0, 'network' => 0.0, 'plugin' => 0.0 );
		foreach ( $this->items as $it ) {
			$total[ $it['kind'] ] += $it['ms'];
		}
		$last = null;
		foreach ( array_reverse( $this->items ) as $it ) {
			if ( 'plugin' === $it['kind'] ) {
				$last = $it;
				break;
			}
		}
		if ( isset( $ph['plugins_loaded_start'] ) && null !== $last ) {
			// After the last plugin: pluggable.php, more core set-up.
			$named['core_after_last_plugin_ms'] = round( Clock::ms( $ph['plugins_loaded_start'] - $this->last_ns ), 3 );
		}
		$top = $this->items;
		usort(
			$top,
			static function ( $a, $b ) {
				return $b['ms'] <=> $a['ms'];
			}
		);
		$summary = array(
			'count'         => count( $this->items ),
			'plugins_ms'    => round( $total['plugin'], 3 ),
			'mu_ms'         => round( $total['mu'], 3 ),
			'network_ms'    => round( $total['network'], 3 ),
			'top'           => array_map(
				static function ( $r ) {
					return $r['slug'] . '=' . $r['ms'];
				},
				array_slice( $top, 0, 5 )
			),
		) + $named;
		$record = array(
			'items'      => $this->items,
			'named'      => $named,
			'mu_untimed' => $this->mu_before,
			'estimate'   => true,
		);
		return array( 'summary' => $summary, 'records' => array( 'plugins' => array( $record ) ) );
	}
}
