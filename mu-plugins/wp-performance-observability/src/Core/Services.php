<?php
/**
 * Shared services passed to collectors (simple dependency injection).
 *
 * @package WPO
 */

namespace WPO\Core;

use WPO\Profilers\BoundaryTracker;
use WPO\Sampling\RequestClassifier;
use WPO\Security\Redactor;
use WPO\Storage\StorageManager;
use WPO\Support\Ownership;

/**
 * Service container.
 */
final class Services {

	/** @var Config */
	public $config;

	/** @var StorageManager */
	public $storage;

	/** @var Redactor */
	public $redactor;

	/** @var Ownership */
	public $ownership;

	/** @var BoundaryTracker|null */
	public $tracker;

	/** @var RequestClassifier */
	public $classifier;

	/**
	 * Constructor.
	 *
	 * @param Config            $config Config.
	 * @param StorageManager    $storage Storage.
	 * @param Redactor          $redactor Redactor.
	 * @param Ownership         $ownership Ownership.
	 * @param RequestClassifier $classifier Classifier.
	 * @param BoundaryTracker   $tracker Tracker.
	 */
	public function __construct( Config $config, StorageManager $storage, Redactor $redactor, Ownership $ownership, RequestClassifier $classifier, ?BoundaryTracker $tracker = null ) {
		$this->config     = $config;
		$this->storage    = $storage;
		$this->redactor   = $redactor;
		$this->ownership  = $ownership;
		$this->classifier = $classifier;
		$this->tracker    = $tracker;
	}
}
