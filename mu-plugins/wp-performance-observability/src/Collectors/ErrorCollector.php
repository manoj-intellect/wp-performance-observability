<?php
/**
 * PHP fatal error summary (no error handler is installed: behaviour unchanged).
 *
 * @package WPO
 */

namespace WPO\Collectors;

use WPO\Core\RequestContext;

/**
 * Error collector.
 */
final class ErrorCollector extends AbstractCollector {

	public const FATAL = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR );

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'errors';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return 'PHP errors (fatal, sanitised)';
	}

	/**
	 * Sanitised description of the last fatal error, or null.
	 *
	 * @param \WPO\Security\Redactor   $redactor Redactor.
	 * @param \WPO\Support\Ownership   $ownership Ownership.
	 * @param array|null               $err error_get_last().
	 */
	public static function describe( $redactor, $ownership, ?array $err ): ?array {
		if ( ! $err || ! in_array( (int) ( $err['type'] ?? 0 ), self::FATAL, true ) ) {
			return null;
		}
		$file = (string) ( $err['file'] ?? '' );
		$msg  = (string) ( $err['message'] ?? '' );
		// Only the first line (stack traces follow).
		$msg = strtok( $msg, "\n" );
		return array(
			'type'      => (int) $err['type'],
			'component' => $ownership->owner_of_file( $file ),
			'file'      => $redactor->relative( $file ),
			'line'      => (int) ( $err['line'] ?? 0 ),
			'message'   => $redactor->message( (string) $msg ),
			'memory'    => false !== stripos( (string) $msg, 'allowed memory size' ),
			'timeout'   => false !== stripos( (string) $msg, 'maximum execution time' ),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param RequestContext $ctx Context.
	 */
	public function collect( RequestContext $ctx ): array {
		$e = self::describe( $this->s->redactor, $this->s->ownership, error_get_last() );
		if ( null === $e ) {
			return array();
		}
		return array( 'summary' => array( 'fatal' => true, 'component' => $e['component'] ), 'records' => array( 'errors' => array( $e ) ) );
	}
}
