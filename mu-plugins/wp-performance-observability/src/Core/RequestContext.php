<?php
/**
 * Per-request context shared by collectors.
 *
 * @package WPO
 */

namespace WPO\Core;

/**
 * Request context. Public properties keep collector code short; only the
 * monitor writes them during bootstrap and classification.
 */
final class RequestContext {

	/** @var string Unique request id (16 hex). */
	public $id = '';

	/** @var float Unix time of PHP request start (REQUEST_TIME_FLOAT or loader time). */
	public $request_start = 0.0;

	/** @var bool Whether REQUEST_TIME_FLOAT was available. */
	public $request_start_known = false;

	/** @var float Unix time at loader. */
	public $loader_wall = 0.0;

	/** @var int Monotonic ns at loader. */
	public $loader_ns = 0;

	/** @var int Memory at loader. */
	public $loader_mem = 0;

	/** @var int|null Queries already run when the loader ran. */
	public $loader_queries = null;

	/** @var int|null CPU microseconds at loader. */
	public $loader_cpu_us = null;

	/** @var int Number of files included before the loader. */
	public $loader_files = 0;

	/** @var int Monotonic ns when bootstrap finished. */
	public $boot_end_ns = 0;

	/** @var string Request class (frontend, wc_ajax, ajax, rest, ...). */
	public $class = 'other';

	/** @var string HTTP method. */
	public $method = 'GET';

	/** @var string Sanitised path (no query string). */
	public $path = '/';

	/** @var string Normalised route. */
	public $route = '/';

	/** @var string AJAX / wc-ajax action. */
	public $action = '';

	/** @var string REST route pattern. */
	public $rest_route = '';

	/** @var string Page type (frontend only, set at template_redirect). */
	public $page_type = '';

	/** @var string Ajax family. */
	public $family = '';

	/** @var string Integration name, if matched. */
	public $integration = '';

	/** @var string Coarse device: mobile|tablet|desktop|bot|unknown. */
	public $device = 'unknown';

	/** @var string full|summary|integration */
	public $mode = 'summary';

	/** @var float Sampling probability that applied. */
	public $sample_rate = 0.0;

	/** @var bool Deep hook profiling on this request. */
	public $deep = false;

	/** @var bool Detailed DB profiling on this request. */
	public $db_detailed = false;

	/** @var int Blog id. */
	public $blog_id = 1;

	/** @var array Free-form flags (e.g. other_monitors). */
	public $flags = array();

	/** @var array<string,int> Counters shared by collectors. */
	public $counters = array();

	/**
	 * Monotonic ms elapsed since the loader.
	 */
	public function elapsed_ms(): float {
		return Clock::ms( Clock::ns() - $this->loader_ns );
	}

	/**
	 * Offset (ms) of a monotonic timestamp from the loader.
	 *
	 * @param int $ns Nanoseconds.
	 */
	public function offset_ms( int $ns ): float {
		return Clock::ms( $ns - $this->loader_ns );
	}

	/**
	 * Small header added to every record so each stream can be reported on alone.
	 */
	public function header(): array {
		$h = array(
			'rid'   => $this->id,
			'class' => $this->class,
			'route' => $this->route,
			'sr'    => $this->sample_rate,
			'mode'  => $this->mode,
			'dev'   => $this->device,
		);
		if ( '' !== $this->page_type ) {
			$h['pt'] = $this->page_type;
		}
		if ( '' !== $this->integration ) {
			$h['int'] = $this->integration;
		}
		if ( $this->blog_id > 1 ) {
			$h['blog'] = $this->blog_id;
		}
		return $h;
	}
}
