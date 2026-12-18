<?php
/**
 * Hook and callback profiler.
 *
 * Lightweight (default): boundary timing + callback inventory for selected hooks.
 *
 * Deep (explicit opt-in, staging by default): per-callback timing by inserting
 * marker callbacks *around* each registered callback inside its priority array.
 * Registered callbacks keep their array key, function, priority and
 * accepted_args; nothing is wrapped. Markers are removed when the outermost
 * run of the hook ends. See docs/request-lifecycle.md for the safety analysis.
 *
 * @package WPO
 */

namespace WPO\Profilers;

use WPO\Collectors\AbstractCollector;
use WPO\Core\Clock;
use WPO\Core\RequestContext;

/**
 * Hook profiler.
 */
final class HookProfiler extends AbstractCollector {

	public const MARK_BEFORE = 'wpo_b_';
	public const MARK_AFTER  = 'wpo_a_';

	/** @var CallbackStack|null */
	private $frames = null;

	/** @var array<string,array<string,array>> hook => priority => keys present when the priority started */
	private $snapshot = array();

	/** @var array<string,array<int,bool>> hook => per marker pair: was a frame opened */
	private $cb_stack = array();

	/** @var array<string,bool> */
	private $deep_hooks = array();

	/** @var int */
	private $deep_markers = 0;

	/** @var array<string,int> Per-hook run depth (outermost run instruments and restores). */
	private $run_depth = array();

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'hooks';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return 'Hooks and callbacks';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function supports( RequestContext $ctx ): bool {
		return null !== $this->s->tracker;
	}

	/**
	 * Is deep mode permitted in this environment?
	 *
	 * @param \WPO\Core\Config $config Config.
	 */
	public static function deep_allowed( $config ): bool {
		if ( ! $config->get( 'hooks.deep.enabled' ) ) {
			return false;
		}
		$env = function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production';
		return 'production' !== $env || (bool) $config->get( 'hooks.deep.allow_production' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function start( RequestContext $ctx ): void {
		$inventory = (bool) $this->s->config->get( 'hooks.inventory', true );
		$selected  = array_map( 'strval', (array) $this->s->config->get( 'hooks.selected', array() ) );
		foreach ( $selected as $hook ) {
			$this->s->tracker->watch( $hook, $inventory );
		}
		if ( ! $ctx->deep || ! self::deep_allowed( $this->s->config ) || isset( $this->s->storage->suspensions()['hooks_deep'] ) ) {
			return;
		}
		$this->frames = new CallbackStack(
			$ctx,
			$this->s->ownership,
			(int) $this->s->config->get( 'hooks.deep.max_invocations', 20000 ),
			(float) $this->s->config->get( 'hooks.deep.max_overhead_ms', 50 )
		);
		$deep = array_map( 'strval', (array) $this->s->config->get( 'hooks.deep.hooks', array() ) );
		if ( ! $deep ) {
			$deep = $selected;
		}
		// The handler hooks of this request, when it is an AJAX request.
		if ( '' !== $ctx->action && 'wc_ajax' === $ctx->class ) {
			$deep[] = 'wc_ajax_' . $ctx->action;
		} elseif ( '' !== $ctx->action && 'ajax' === $ctx->class ) {
			$deep[] = 'wp_ajax_' . $ctx->action;
			$deep[] = 'wp_ajax_nopriv_' . $ctx->action;
		}
		if ( '' !== $ctx->rest_route ) {
			$this->time_rest_callbacks();
		}
		$frames = $this->frames;
		// A callback that exits never reaches its after marker. Close those frames when
		// shutdown starts so shutdown work is not charged to them.
		$this->s->tracker->watch( 'shutdown', $inventory );
		$this->s->tracker->listen(
			'shutdown',
			static function () use ( $frames ) {
				$frames->close_all();
			},
			null
		);
		$self = $this;
		foreach ( array_unique( $deep ) as $hook ) {
			$this->deep_hooks[ $hook ] = true;
			$this->s->tracker->watch( $hook, $inventory );
			$this->s->tracker->listen(
				$hook,
				static function ( $h ) use ( $self ) {
					$self->run_depth[ $h ] = ( $self->run_depth[ $h ] ?? 0 ) + 1;
					if ( 1 === $self->run_depth[ $h ] ) {
						$self->instrument( $h );
					}
				},
				static function ( $h ) use ( $self ) {
					$self->run_depth[ $h ] = max( 0, ( $self->run_depth[ $h ] ?? 1 ) - 1 );
					if ( 0 === $self->run_depth[ $h ] ) {
						$self->restore( $h );
					}
				}
			);
		}
	}

	/**
	 * Does a hook currently carry deep markers?
	 *
	 * @param string $hook Hook.
	 */
	public function instrumented( string $hook ): bool {
		global $wp_filter;
		if ( empty( $wp_filter[ $hook ] ) ) {
			return false;
		}
		foreach ( $wp_filter[ $hook ]->callbacks as $items ) {
			foreach ( $items as $idx => $unused ) {
				if ( 0 === strpos( (string) $idx, self::MARK_BEFORE ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Insert before/after markers around every callback of the hook (except the
	 * PHP_INT_MIN / PHP_INT_MAX groups, where our boundary markers live and
	 * which is the group currently iterating when this runs).
	 *
	 * @param string $hook Hook.
	 */
	public function instrument( string $hook ): void {
		global $wp_filter;
		if ( empty( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof \WP_Hook ) {
			return;
		}
		$h    = $wp_filter[ $hook ];
		$self = $this;
		foreach ( $h->callbacks as $priority => $items ) {
			if ( PHP_INT_MIN === $priority || PHP_INT_MAX === $priority ) {
				continue;
			}
			$new   = array();
			$first = true;
			foreach ( $items as $idx => $item ) {
				$idx = (string) $idx;
				if ( 0 === strpos( $idx, 'wpo_' ) ) {
					continue; // Drop stale markers; rebuilt below.
				}
				$key    = $hook . '|' . $priority . '|' . $idx;
				$take   = $first;
				$first  = false;
				$before = static function ( $value = null ) use ( $self, $hook, $key, $item, $idx, $priority, $take ) {
					$self->cb_begin( $hook, $key, $item['function'], $idx, $priority, $take );
					return $value;
				};
				$after  = static function ( $value = null ) use ( $self, $hook, $key ) {
					$self->cb_done( $hook, $key );
					return $value;
				};
				$this->s->tracker->mark_own( $before );
				$this->s->tracker->mark_own( $after );
				$new[ self::MARK_BEFORE . $idx ] = array( 'function' => $before, 'accepted_args' => 1 );
				$new[ $idx ]                     = $item;
				$new[ self::MARK_AFTER . $idx ]  = array( 'function' => $after, 'accepted_args' => 1 );
				$this->deep_markers             += 2;
			}
			$h->callbacks[ $priority ] = $new;
		}
	}

	/**
	 * Remove markers from a hook.
	 *
	 * @param string $hook Hook.
	 */
	public function restore( string $hook ): void {
		global $wp_filter;
		if ( empty( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof \WP_Hook ) {
			return;
		}
		$h = $wp_filter[ $hook ];
		foreach ( $h->callbacks as $priority => $items ) {
			$changed = false;
			foreach ( $items as $idx => $unused ) {
				if ( 0 === strpos( (string) $idx, self::MARK_BEFORE ) || 0 === strpos( (string) $idx, self::MARK_AFTER ) ) {
					unset( $items[ $idx ] );
					$changed = true;
				}
			}
			if ( $changed ) {
				$h->callbacks[ $priority ] = $items;
			}
		}
		$this->cb_stack[ $hook ] = array();
	}

	/**
	 * Before-marker body. WordPress iterates a copy of each priority taken when
	 * the priority starts, so the first marker takes the same snapshot: a callback
	 * removed earlier is not reported as having run.
	 *
	 * @param string $hook Hook.
	 * @param string $key Stats key.
	 * @param mixed  $fn Callback.
	 * @param string $idx WP_Hook key.
	 * @param mixed  $priority Priority.
	 * @param bool   $take Take the snapshot.
	 */
	public function cb_begin( string $hook, string $key, $fn, string $idx, $priority, bool $take ): void {
		global $wp_filter;
		if ( $take ) {
			$this->snapshot[ $hook ][ $priority ] = isset( $wp_filter[ $hook ]->callbacks[ $priority ] ) ? $wp_filter[ $hook ]->callbacks[ $priority ] : array();
		}
		$this->cb_stack[ $hook ][] = isset( $this->snapshot[ $hook ][ $priority ][ $idx ] ) && $this->frames->open( $key, $hook, $fn, $idx, $priority );
	}

	/**
	 * After-marker body.
	 *
	 * @param string $hook Hook.
	 * @param string $key Stats key.
	 */
	public function cb_done( string $hook, string $key ): void {
		if ( ! empty( $this->cb_stack[ $hook ] ) && array_pop( $this->cb_stack[ $hook ] ) ) {
			$this->frames->close( $key );
		}
	}

	/**
	 * Time the REST route callback itself (it is not a hook callback).
	 */
	private function time_rest_callbacks(): void {
		$self   = $this;
		$before = static function ( $response = null, $handler = null ) use ( $self ) {
			if ( is_array( $handler ) && isset( $handler['callback'] ) ) {
				$self->rest_frame( $handler['callback'] );
			}
			return $response;
		};
		$after  = static function ( $response = null ) use ( $self ) {
			$self->rest_frame( null );
			return $response;
		};
		add_filter( 'rest_request_before_callbacks', $before, PHP_INT_MAX, 2 );
		add_filter( 'rest_request_after_callbacks', $after, PHP_INT_MIN, 1 );
	}

	/**
	 * Open (callback) or close (null) the REST callback frame.
	 *
	 * @param mixed $fn Callback or null.
	 */
	public function rest_frame( $fn ): void {
		if ( null !== $fn ) {
			$idx                          = \WPO\Support\Ownership::key( $fn );
			$this->cb_stack['rest_callback'][] = $this->frames->open( 'rest_callback|' . $idx, 'rest_callback', $fn, $idx, 10 ) ? 'rest_callback|' . $idx : '';
			return;
		}
		if ( ! empty( $this->cb_stack['rest_callback'] ) ) {
			$key = array_pop( $this->cb_stack['rest_callback'] );
			if ( $key ) {
				$this->frames->close( $key );
			}
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function collect( RequestContext $ctx ): array {
		$tracker = $this->s->tracker;
		// Restore any hook still instrumented (exception / fatal path).
		foreach ( array_keys( $this->deep_hooks ) as $hook ) {
			if ( $this->instrumented( $hook ) ) {
				$this->restore( $hook );
			}
		}
		$inv   = $tracker->inventory();
		$hooks = array();
		foreach ( array_map( 'strval', (array) $this->s->config->get( 'hooks.selected', array() ) ) as $hook ) {
			$s = $tracker->summary( $hook );
			if ( null === $s ) {
				continue;
			}
			if ( isset( $inv[ $hook ] ) ) {
				$s['owners']     = array_slice( $inv[ $hook ]['owners'], 0, 15, true );
				$s['priorities'] = $inv[ $hook ]['priorities'];
			}
			$hooks[ $hook ] = $s;
		}
		$record = array( 'hooks' => $hooks, 'profile' => $this->frames ? 'deep' : 'lightweight' );
		$owners = array();
		if ( $this->frames ) {
			$this->frames->close_all();
			$list = $this->frames->rows();
			foreach ( $list as $c ) {
				// Exclusive time, so nested callbacks are not counted twice per owner.
				$owners[ $c['owner'] ] = ( $owners[ $c['owner'] ] ?? 0 ) + $c['excl_ns'];
			}
			arsort( $owners );
			$record['callbacks'] = array_map(
				static function ( $c ) {
					$row = array(
						'hook'     => $c['hook'],
						'priority' => $c['priority'],
						'owner'    => $c['owner'],
						'label'    => $c['label'],
						'class'    => $c['class'],
						'method'   => $c['method'],
						'calls'    => $c['calls'],
						'ms'       => Clock::ms( $c['ns'] ),
						'excl_ms'  => Clock::ms( $c['excl_ns'] ),
						'max_ms'   => Clock::ms( $c['max_ns'] ),
						'queries'  => $c['q'],
						'db_ms'    => null === $c['db_ms'] ? null : round( $c['db_ms'], 3 ),
						'mem'      => $c['mem'],
						'http_n'   => $c['http_n'],
						'http_ms'  => round( $c['http_ms'], 3 ),
					);
					if ( '' !== $c['parent'] ) {
						$row['parent'] = $c['parent'];
					}
					if ( $c['exited'] ) {
						$row['exited'] = $c['exited'];
					}
					return $row;
				},
				array_slice( $list, 0, (int) $this->s->config->get( 'hooks.deep.max_reported', 100 ) )
			);
			$record['owner_ms']           = array_map( array( Clock::class, 'ms' ), $owners );
			$record['deep_markers']       = $this->deep_markers;
			$record['callbacks_total']    = count( $list );
			$record['callbacks_skipped']  = $this->frames->skipped;
			$record['deep_overhead_ms']   = Clock::ms( $this->frames->overhead_ns );
			$record['inclusive']          = true;
		}
		// Inventory of other watched hooks (lifecycle stages) for ownership reports.
		$record['inventory'] = array();
		foreach ( $inv as $hook => $row ) {
			if ( ! isset( $hooks[ $hook ] ) ) {
				$record['inventory'][ $hook ] = array( 'callbacks' => $row['callbacks'], 'owners' => array_slice( $row['owners'], 0, 15, true ) );
			}
		}
		$slow = array();
		$th   = (float) $this->s->config->get( 'thresholds.slow_hook_ms', 100 );
		foreach ( $hooks as $hook => $s ) {
			if ( $s['ms'] >= $th ) {
				$slow[] = $hook;
			}
		}
		$summary = array( 'profile' => $record['profile'], 'watched' => count( $hooks ), 'slow' => $slow );
		if ( $this->frames ) {
			$summary['callbacks_timed'] = $this->frames->invocations;
			$summary['deep_overhead_ms'] = Clock::ms( $this->frames->overhead_ns );
		}
		if ( $owners ) {
			$summary['top_owner'] = (string) array_key_first( $owners );
		}
		return array( 'summary' => $summary, 'records' => array( 'hooks' => array( $record ) ) );
	}
}
