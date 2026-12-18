<?php
/**
 * WordPress lifecycle profiler.
 *
 * Hook boundary timings are approximate: markers sit at PHP_INT_MIN/PHP_INT_MAX
 * and include every callback at that hook (including other monitors that
 * also use extreme priorities).
 *
 * @package WPO
 */

namespace WPO\Profilers;

use WPO\Collectors\AbstractCollector;
use WPO\Core\Clock;
use WPO\Core\RequestContext;

/**
 * Lifecycle stage timings, segments between stages, unattributed time.
 */
final class LifecycleProfiler extends AbstractCollector {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'lifecycle';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return 'WordPress lifecycle';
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
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function start( RequestContext $ctx ): void {
		foreach ( (array) $this->s->config->get( 'lifecycle.stages', array() ) as $hook ) {
			$this->s->tracker->watch( (string) $hook, true );
		}
	}

	/**
	 * Stage names.
	 */
	private function stages(): array {
		return array_map( 'strval', (array) $this->s->config->get( 'lifecycle.stages', array() ) );
	}

	/**
	 * Build segments between consecutive top-level frames.
	 *
	 * @param RequestContext $ctx Context.
	 * @param array          $timeline Timeline.
	 * @return array{segments:array,measured_ms:float}
	 */
	public static function segments( RequestContext $ctx, array $timeline ): array {
		$segments = array();
		$measured = 0;
		$prev_end = $ctx->boot_end_ns ? $ctx->boot_end_ns : $ctx->loader_ns;
		$prev     = 'wpo_bootstrap';
		foreach ( $timeline as $t ) {
			if ( null === $t['end'] ) {
				continue;
			}
			$gap = $t['start'] - $prev_end;
			if ( $gap > 0 ) {
				$segments[] = array( 'from' => $prev, 'to' => $t['hook'], 'kind' => 'between', 'ms' => Clock::ms( $gap ) );
			}
			$dur        = $t['end'] - $t['start'];
			$measured  += $dur;
			$segments[] = array( 'from' => $t['hook'], 'to' => $t['hook'], 'kind' => 'hook', 'ms' => Clock::ms( $dur ) );
			$prev_end   = $t['end'];
			$prev       = $t['hook'];
		}
		return array( 'segments' => $segments, 'measured_ms' => Clock::ms( $measured ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function collect( RequestContext $ctx ): array {
		$tracker = $this->s->tracker;
		$stages  = array();
		foreach ( $this->stages() as $hook ) {
			$s = $tracker->summary( $hook );
			if ( null !== $s ) {
				$stages[ $hook ] = $s;
			}
		}
		$seg      = self::segments( $ctx, $tracker->timeline() );
		$observed = $ctx->elapsed_ms();
		$named    = array();
		// Theme files (functions.php) load between setup_theme and after_setup_theme.
		if ( isset( $stages['setup_theme']['end_ms'], $stages['after_setup_theme']['start_ms'] ) ) {
			$named['theme_files_ms'] = round( $stages['after_setup_theme']['start_ms'] - $stages['setup_theme']['end_ms'], 3 );
		}
		// Plugin includes happen between muplugins_loaded and plugins_loaded.
		if ( isset( $stages['muplugins_loaded']['end_ms'], $stages['plugins_loaded']['start_ms'] ) ) {
			$named['plugin_files_ms'] = round( $stages['plugins_loaded']['start_ms'] - $stages['muplugins_loaded']['end_ms'], 3 );
		}
		// Template rendering after template_include returns (outside any lifecycle hook).
		if ( isset( $stages['template_include']['end_ms'] ) ) {
			$end                         = $stages['shutdown']['start_ms'] ?? $observed;
			$named['template_render_ms'] = round( $end - $stages['template_include']['end_ms'], 3 );
		}
		$top_segments = $seg['segments'];
		usort(
			$top_segments,
			static function ( $a, $b ) {
				return $b['ms'] <=> $a['ms'];
			}
		);
		$summary = array(
			'observed_ms'   => $observed,
			'measured_ms'   => $seg['measured_ms'],
			'unattributed_ms' => round( max( 0, $observed - $seg['measured_ms'] ), 3 ),
			'stages_seen'   => count( $stages ),
			'approximate'   => true,
		) + $named;
		$record  = array(
			'stages'   => $stages,
			'named'    => $named,
			'segments' => array_slice( $top_segments, 0, 25 ),
			'observed_ms' => $observed,
			'measured_ms' => $seg['measured_ms'],
			'overhead' => $tracker->overhead(),
		);
		return array( 'summary' => $summary, 'records' => array( 'lifecycle' => array( $record ) ) );
	}
}
