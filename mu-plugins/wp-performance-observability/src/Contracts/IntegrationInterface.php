<?php
/**
 * Integration contract (traffic matcher for external systems such as Odoo).
 *
 * @package WPO
 */

namespace WPO\Contracts;

/**
 * An integration recognises requests made by an external system.
 */
interface IntegrationInterface {

	/**
	 * Stable name, e.g. "odoo".
	 */
	public function name(): string;

	/**
	 * Does the request belong to this integration?
	 *
	 * @param array $server $_SERVER.
	 * @param array $classified Result of RequestClassifier::classify().
	 */
	public function matches( array $server, array $classified ): bool;

	/**
	 * Late check once the user is known (e.g. REST API user id). Return null to keep the early decision.
	 *
	 * @param int $user_id Current user id.
	 */
	public function matches_user( int $user_id ): ?bool;
}
