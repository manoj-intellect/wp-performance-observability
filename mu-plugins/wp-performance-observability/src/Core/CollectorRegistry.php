<?php
/**
 * Collector registry with fail-open execution and budgets.
 *
 * @package WPO
 */

namespace WPO\Core;

use WPO\Contracts\CollectorInterface;
use WPO\Storage\StorageManager;

/**
 * Holds collectors, runs them defensively, suspends misbehaving ones.
 */
final class CollectorRegistry {

	/** @var array<string,CollectorInterface> */
	private $collectors = array();

	/** @var array<string,CollectorInterface> */
	private $started = array();

	/** @var array<string,array> id => status */
	private $status = array();

	/** @var Config */
	private $config;

	/** @var StorageManager */
	private $storage;

	/** @var array */
	private $suspended;

	/**
	 * Constructor.
	 *
	 * @param Config         $config Config.
	 * @param StorageManager $storage Storage.
	 */
	public function __construct( Config $config, StorageManager $storage ) {
		$this->config    = $config;
		$this->storage   = $storage;
		$this->suspended = $storage->suspensions();
	}

	/**
	 * Register a collector.
	 *
	 * @param CollectorInterface $c Collector.
	 */
	public function add( CollectorInterface $c ): void {
		$this->collectors[ $c->id() ] = $c;
	}

	/**
	 * All registered collectors.
	 *
	 * @return array<string,CollectorInterface>
	 */
	public function all(): array {
		return $this->collectors;
	}

	/**
	 * Collector by id.
	 *
	 * @param string $id Id.
	 */
	public function get( string $id ): ?CollectorInterface {
		return $this->collectors[ $id ] ?? null;
	}

	/**
	 * Was a collector started on this request?
	 *
	 * @param string $id Id.
	 */
	public function is_started( string $id ): bool {
		return isset( $this->started[ $id ] );
	}

	/**
	 * Static description for CLI/dashboard.
	 */
	public function describe(): array {
		$rows = array();
		foreach ( $this->collectors as $id => $c ) {
			$available = false;
			try {
				$available = $c->available();
			} catch ( \Throwable $e ) {
				$available = false;
			}
			$rows[] = array(
				'id'        => $id,
				'label'     => $c->label(),
				'enabled'   => $this->config->collector_enabled( $id ),
				'available' => $available,
				'suspended' => isset( $this->suspended[ $id ] ) ? ( $this->suspended[ $id ]['reason'] ?? 'yes' ) : '',
			);
		}
		return $rows;
	}

	/**
	 * Start every enabled, available, supporting, non-suspended collector.
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function start( RequestContext $ctx ): void {
		foreach ( $this->collectors as $id => $c ) {
			if ( isset( $this->status[ $id ] ) ) {
				continue; // Already handled (start() runs again for late registrations).
			}
			if ( ! $this->config->collector_enabled( $id ) ) {
				$this->status[ $id ] = array( 'state' => 'disabled' );
				continue;
			}
			if ( isset( $this->suspended[ $id ] ) ) {
				$this->status[ $id ] = array( 'state' => 'suspended' );
				continue;
			}
			try {
				if ( ! $c->available() ) {
					$this->status[ $id ] = array( 'state' => 'unavailable' );
					continue;
				}
				if ( ! $c->supports( $ctx ) ) {
					$this->status[ $id ] = array( 'state' => 'not_applicable' );
					continue;
				}
				$c->start( $ctx );
				$this->started[ $id ] = $c;
				$this->status[ $id ]  = array( 'state' => 'started' );
			} catch ( \Throwable $e ) {
				$this->status[ $id ] = array( 'state' => 'failed', 'error' => get_class( $e ) );
				$this->storage->suspend( $id, 'start: ' . get_class( $e ) . ': ' . substr( $e->getMessage(), 0, 200 ) );
			}
		}
	}

	/**
	 * Collect from started collectors with per-collector timing and budget.
	 *
	 * @param RequestContext $ctx Context.
	 * @return array{summary:array,records:array,status:array,collect_ms:float}
	 */
	public function collect( RequestContext $ctx ): array {
		$summary = array();
		$records = array();
		$budget  = (float) $this->config->get( 'limits.collector_budget_ms', 25 );
		$total   = 0.0;
		foreach ( $this->started as $id => $c ) {
			$t0 = Clock::ns();
			try {
				$out = $c->collect( $ctx );
				if ( isset( $out['summary'] ) && is_array( $out['summary'] ) && $out['summary'] ) {
					$summary[ $id ] = $out['summary'];
				}
				foreach ( (array) ( $out['records'] ?? array() ) as $stream => $list ) {
					foreach ( (array) $list as $rec ) {
						if ( is_array( $rec ) ) {
							$records[ (string) $stream ][] = $rec;
						}
					}
				}
				$ms                          = Clock::ms( Clock::ns() - $t0 );
				$total                      += $ms;
				// A collector may report its own state, e.g. "unavailable" when the
				// software it observes turned out not to be loaded on this request.
				$this->status[ $id ]['state'] = isset( $out['state'] ) && is_string( $out['state'] ) ? $out['state'] : 'ok';
				$this->status[ $id ]['ms']    = $ms;
				if ( $ms > $budget ) {
					// Over budget is recorded; a collector is suspended only when it is far over (4x),
					// so one slow request on a busy server does not switch collection off.
					$this->status[ $id ]['state'] = 'over_budget';
					if ( $ms > 4 * $budget ) {
						$this->storage->suspend( $id, sprintf( 'collect took %.1f ms (budget %.1f ms)', $ms, $budget ) );
					}
				}
			} catch ( \Throwable $e ) {
				$this->status[ $id ] = array( 'state' => 'failed', 'error' => get_class( $e ) );
				$this->storage->suspend( $id, 'collect: ' . get_class( $e ) . ': ' . substr( $e->getMessage(), 0, 200 ) );
			}
		}
		return array( 'summary' => $summary, 'records' => $records, 'status' => $this->status, 'collect_ms' => round( $total, 3 ) );
	}

	/**
	 * Current status map.
	 */
	public function status(): array {
		return $this->status;
	}
}
