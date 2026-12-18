<?php
/**
 * WP-Cron and Action Scheduler.
 *
 * WP-Cron: boundary markers on each event hook that is due when the cron
 * request starts. Action Scheduler: its own before/after/failed actions.
 * Event and action arguments are never read.
 *
 * @package WPO
 */

namespace WPO\Integrations;

use WPO\Collectors\AbstractCollector;
use WPO\Core\Clock;
use WPO\Core\RequestContext;
use WPO\Support\QueryMeter;

/**
 * Cron collector.
 */
final class CronCollector extends AbstractCollector {

	/** @var array<int,array{hook:string,start:int}> */
	private $as_open = array();

	/** @var array<string,array> */
	private $as = array();

	/** @var array<string,bool> */
	private $due = array();

	/** @var int */
	private $batches = 0;

	/** @var array<int,array> individual action executions */
	private $executions = array();

	/** @var int executions beyond the record limit */
	private $dropped = 0;

	/** @var array<string,array<int,float>> due WP-Cron hook => duration of each run */
	private $event_runs = array();

	/** @var int */
	private $batch_start = 0;

	/** @var float */
	private $runner_ms = 0.0;

	/** @var int Actions scheduled during this request. */
	private $stored = 0;

	/** @var RequestContext|null */
	private $ctx = null;

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'cron';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return 'WP-Cron and Action Scheduler';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function supports( RequestContext $ctx ): bool {
		// Any request can schedule actions; admin can also run them from the Tools screen.
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function start( RequestContext $ctx ): void {
		$this->ctx = $ctx;
		if ( 'cron' === $ctx->class && function_exists( '_get_cron_array' ) && null !== $this->s->tracker ) {
			$crons = _get_cron_array();
			$now   = time();
			if ( is_array( $crons ) ) {
				foreach ( $crons as $ts => $hooks ) {
					if ( (int) $ts > $now ) {
						break;
					}
					foreach ( array_keys( (array) $hooks ) as $hook ) {
						if ( count( $this->due ) >= 50 ) {
							break 2;
						}
						$this->due[ (string) $hook ] = true;
						$this->s->tracker->watch( (string) $hook, false );
						$runs = &$this->event_runs;
						$this->s->tracker->listen(
							(string) $hook,
							null,
							static function ( $h, $frame ) use ( &$runs ) {
								if ( count( $runs[ $h ] ?? array() ) < 50 ) {
									$runs[ $h ][] = Clock::ms( $frame['incl_ns'] );
								}
							}
						);
						unset( $runs );
					}
				}
			}
		}
		$self = $this;
		add_action(
			'action_scheduler_before_process_queue',
			static function () use ( $self, $ctx ) {
				$self->batch( $ctx );
			},
			PHP_INT_MIN,
			0
		);
		add_action(
			'action_scheduler_after_process_queue',
			static function () use ( $self ) {
				$self->batch_end();
			},
			PHP_INT_MAX,
			0
		);
		add_action(
			'action_scheduler_stored_action',
			static function () use ( $self ) {
				$self->stored_action();
			},
			PHP_INT_MAX,
			0
		);
		add_action(
			'action_scheduler_before_execute',
			static function ( $action_id = 0, $context = '' ) use ( $self ) {
				$self->as_start( (int) $action_id, is_string( $context ) ? $context : '' );
			},
			PHP_INT_MIN,
			2
		);
		add_action(
			'action_scheduler_after_execute',
			static function ( $action_id = 0, $action = null, $context = '' ) use ( $self ) {
				$self->as_end( (int) $action_id, $action, false );
			},
			PHP_INT_MAX,
			3
		);
		add_action(
			'action_scheduler_failed_execution',
			static function ( $action_id = 0 ) use ( $self ) {
				$self->as_end( (int) $action_id, null, true );
			},
			PHP_INT_MAX,
			1
		);
	}

	/**
	 * Queue batch started; reclassify the request.
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function batch( RequestContext $ctx ): void {
		++$this->batches;
		$this->batch_start = Clock::ns();
		if ( 'action_scheduler' !== $ctx->class ) {
			$ctx->flags['reclassified_from'] = $ctx->class;
			$ctx->class                      = 'action_scheduler';
		}
	}

	/**
	 * Queue batch finished. Runner time is kept apart from action time.
	 */
	public function batch_end(): void {
		if ( $this->batch_start ) {
			$this->runner_ms  += Clock::ms( Clock::ns() - $this->batch_start );
			$this->batch_start = 0;
		}
	}

	/**
	 * An action was scheduled during this request.
	 */
	public function stored_action(): void {
		++$this->stored;
		if ( $this->ctx ) {
			$this->ctx->counters['as_scheduled'] = $this->stored;
		}
	}

	/**
	 * Action start.
	 *
	 * @param int    $id Action id.
	 * @param string $context Runner context given by Action Scheduler.
	 */
	public function as_start( int $id, string $context = '' ): void {
		// The action object is only passed to after_execute; fetching it here would cost a query.
		$q                    = QueryMeter::totals();
		$this->as_open[ $id ] = array(
			'context' => $context,
			'wall'    => microtime( true ),
			'q'       => $q['n'],
			'db'      => $q['ms'],
			'http_n'  => $this->ctx->counters['http_n'] ?? 0,
			'http_us' => $this->ctx->counters['http_us'] ?? 0,
			'mem'     => memory_get_usage(),
			'start'   => Clock::ns(),
		);
	}

	/**
	 * Action end.
	 *
	 * @param int   $id Action id.
	 * @param mixed $action Action.
	 * @param bool  $failed Failed.
	 */
	public function as_end( int $id, $action, bool $failed ): void {
		if ( ! isset( $this->as_open[ $id ] ) ) {
			return;
		}
		$d = Clock::ns() - $this->as_open[ $id ]['start'];
		$o = $this->as_open[ $id ];
		unset( $this->as_open[ $id ] );
		// A failure hands over no action object. Looking it up costs one query, on this path only.
		if ( $failed && ! is_object( $action ) && class_exists( 'ActionScheduler', false ) ) {
			try {
				$action = \ActionScheduler::store()->fetch_action( $id );
				if ( is_object( $action ) && method_exists( $action, 'get_hook' ) && '' === (string) $action->get_hook() ) {
					$action = null;
				}
			} catch ( \Throwable $e ) {
				$action = null;
			}
		}
		$hook = is_object( $action ) && method_exists( $action, 'get_hook' ) ? (string) $action->get_hook() : ( $failed ? '(failed: hook not exposed)' : 'unknown' );
		$hook = substr( (string) preg_replace( '/[^A-Za-z0-9_\-\/.:]/', '', $hook ), 0, 120 );
		$this->add_execution( $id, $hook, $action, $o, Clock::ms( $d ), $failed ? 'failed' : 'complete' );
		$key = isset( $this->as[ $hook ] ) || count( $this->as ) < 50 ? $hook : '(other)';
		if ( ! isset( $this->as[ $key ] ) ) {
			$this->as[ $key ] = array( 'count' => 0, 'ns' => 0, 'max_ns' => 0, 'failed' => 0 );
		}
		++$this->as[ $key ]['count'];
		$this->as[ $key ]['ns']    += $d;
		$this->as[ $key ]['max_ns'] = max( $this->as[ $key ]['max_ns'], $d );
		$this->as[ $key ]['failed'] += $failed ? 1 : 0;
	}

	/**
	 * Record one execution. Action arguments are never read.
	 *
	 * @param int    $id Action id.
	 * @param string $hook Hook.
	 * @param mixed  $action Action object or null.
	 * @param array  $o Open frame.
	 * @param float  $ms Duration.
	 * @param string $status complete|failed|incomplete.
	 */
	private function add_execution( int $id, string $hook, $action, array $o, float $ms, string $status ): void {
		if ( count( $this->executions ) >= (int) $this->s->config->get( 'cron.max_executions', 100 ) ) {
			++$this->dropped;
			return;
		}
		$q   = QueryMeter::totals();
		$row = array(
			'id'      => $id,
			'hook'    => $hook,
			'status'  => $status,
			'start'   => Clock::iso( $o['wall'] ),
			'end'     => Clock::iso( $o['wall'] + $ms / 1000 ),
			'ms'      => $ms,
			'queries' => null !== $q['n'] && null !== $o['q'] ? $q['n'] - $o['q'] : null,
			'db_ms'   => null !== $q['ms'] && null !== $o['db'] ? round( $q['ms'] - $o['db'], 3 ) : null,
			'http_n'  => ( $this->ctx->counters['http_n'] ?? 0 ) - $o['http_n'],
			'http_ms' => round( ( ( $this->ctx->counters['http_us'] ?? 0 ) - $o['http_us'] ) / 1000, 3 ),
			'mem'     => memory_get_usage() - $o['mem'],
			'runner'  => self::runner( $o['context'] ),
		);
		if ( is_object( $action ) ) {
			try {
				if ( method_exists( $action, 'get_group' ) ) {
					$row['group'] = substr( (string) preg_replace( '/[^A-Za-z0-9_\-\/.:]/', '', (string) $action->get_group() ), 0, 80 );
				}
				$schedule = method_exists( $action, 'get_schedule' ) ? $action->get_schedule() : null;
				if ( is_object( $schedule ) ) {
					$row['recurring'] = method_exists( $schedule, 'is_recurring' ) && $schedule->is_recurring();
					$date             = method_exists( $schedule, 'get_date' ) ? $schedule->get_date() : null;
					if ( is_object( $date ) ) {
						$row['scheduled'] = gmdate( 'Y-m-d\TH:i:s\Z', $date->getTimestamp() );
						$row['wait_s']    = round( max( 0, $o['wall'] - $date->getTimestamp() ), 3 );
					}
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		$row['owner']       = $this->owner( $hook );
		$this->executions[] = $row;
	}

	/**
	 * Component that owns the first callback of an action hook.
	 *
	 * @param string $hook Hook.
	 */
	private function owner( string $hook ): string {
		global $wp_filter;
		if ( empty( $wp_filter[ $hook ]->callbacks ) ) {
			return 'unknown';
		}
		foreach ( $wp_filter[ $hook ]->callbacks as $items ) {
			foreach ( $items as $idx => $item ) {
				if ( 0 !== strpos( (string) $idx, 'wpo_' ) && ! ( $this->s->tracker && $this->s->tracker->is_own( $item['function'] ) ) ) {
					return $this->s->ownership->resolve( $item['function'], (string) $idx )['owner'];
				}
			}
		}
		return 'unknown';
	}

	/**
	 * Runner type from the context string.
	 *
	 * @param string $context Context.
	 */
	public static function runner( string $context ): string {
		$c = strtolower( $context );
		if ( false !== strpos( $c, 'cli' ) ) {
			return 'wp-cli';
		}
		if ( false !== strpos( $c, 'async' ) ) {
			return 'async-ajax';
		}
		if ( false !== strpos( $c, 'cron' ) ) {
			return 'wp-cron';
		}
		return '' === $c ? 'unknown' : 'other';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function collect( RequestContext $ctx ): array {
		$events = array();
		foreach ( array_keys( $this->due ) as $hook ) {
			$s = null !== $this->s->tracker ? $this->s->tracker->summary( $hook ) : null;
			if ( $s ) {
				$events[ $hook ] = array( 'count' => $s['count'], 'ms' => $s['ms'], 'max_ms' => $s['max_ms'], 'queries' => $s['queries'], 'runs' => $this->event_runs[ $hook ] ?? array() );
			}
		}
		// Actions still open: the request ended inside them (fatal, timeout, exit).
		foreach ( $this->as_open as $id => $o ) {
			$this->add_execution( (int) $id, 'unknown', null, $o, Clock::ms( Clock::ns() - $o['start'] ), 'incomplete' );
		}
		$this->as_open = array();
		$this->batch_end();
		$actions = array();
		foreach ( $this->as as $hook => $a ) {
			$actions[ $hook ] = array( 'count' => $a['count'], 'ms' => Clock::ms( $a['ns'] ), 'max_ms' => Clock::ms( $a['max_ns'] ), 'failed' => $a['failed'] );
		}
		if ( ! $events && ! $actions && ! $this->batches && ! $this->executions && ! $this->stored ) {
			return array();
		}
		$summary = array(
			'due_events'  => count( $this->due ),
			'events_run'  => count( $events ),
			'as_batches'  => $this->batches,
			'as_actions'  => array_sum( array_column( $actions, 'count' ) ),
			'as_failed'   => array_sum( array_column( $actions, 'failed' ) ),
			'as_scheduled' => $this->stored,
		);
		return array(
			'summary' => $summary,
			'records' => array(
				'cron' => array(
					array(
						'events'     => $events,
						'actions'    => $actions,
						'executions' => $this->executions,
						'dropped'    => $this->dropped,
						'batches'    => $this->batches,
						'runner_ms'  => $this->batches ? round( $this->runner_ms, 3 ) : null,
						'scheduled'  => $this->stored,
					),
				),
			),
		);
	}
}
