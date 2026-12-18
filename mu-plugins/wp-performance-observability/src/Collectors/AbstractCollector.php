<?php
/**
 * Base collector.
 *
 * @package WPO
 */

namespace WPO\Collectors;

use WPO\Contracts\CollectorInterface;
use WPO\Core\RequestContext;
use WPO\Core\Services;

/**
 * Shared defaults for collectors.
 */
abstract class AbstractCollector implements CollectorInterface {

	/** @var Services */
	protected $s;

	/**
	 * Constructor.
	 *
	 * @param Services $services Services.
	 */
	public function __construct( Services $services ) {
		$this->s = $services;
	}

	/**
	 * {@inheritDoc}
	 */
	public function available(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function supports( RequestContext $ctx ): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function start( RequestContext $ctx ): void {
	}

	/**
	 * Max list size.
	 */
	protected function max_items(): int {
		return (int) $this->s->config->get( 'limits.max_list_items', 50 );
	}

	/**
	 * Round to 3 decimals.
	 *
	 * @param float $v Value.
	 */
	protected static function r( float $v ): float {
		return round( $v, 3 );
	}
}
