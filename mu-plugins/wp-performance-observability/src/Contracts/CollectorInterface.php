<?php
/**
 * Collector contract.
 *
 * @package WPO
 */

namespace WPO\Contracts;

use WPO\Core\RequestContext;

/**
 * A collector observes one aspect of a request. It must never change behaviour.
 *
 * Lifecycle: available() → supports() → start() (register hooks) → collect() at shutdown.
 * Exceptions thrown by start() or collect() are caught by the registry and suspend the collector.
 */
interface CollectorInterface {

	/**
	 * Stable id (used in config: collectors.<id>.enabled).
	 */
	public function id(): string;

	/**
	 * Human label.
	 */
	public function label(): string;

	/**
	 * Optional dependencies present (e.g. WooCommerce)?
	 */
	public function available(): bool;

	/**
	 * Should it run for this request?
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function supports( RequestContext $ctx ): bool;

	/**
	 * Register hooks. Called at MU-plugin time for fully sampled requests.
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function start( RequestContext $ctx ): void;

	/**
	 * Produce data at shutdown.
	 *
	 * @param RequestContext $ctx Context.
	 * @return array{summary?:array,records?:array<string,array<int,array>>,state?:string} Optional state overrides "ok" (e.g. "unavailable").
	 *         summary: merged into the request record under the collector id;
	 *         records: extra records per stream.
	 */
	public function collect( RequestContext $ctx ): array;
}
