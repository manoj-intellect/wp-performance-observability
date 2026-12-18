<?php
/**
 * Coarse device classification (server side and RUM tiers).
 *
 * @package WPO
 */

namespace WPO\Support;

/**
 * Device helpers. The user agent is used once and never stored.
 */
final class Device {

	/**
	 * Coarse category from a user agent.
	 *
	 * @param string $ua User agent.
	 * @return string mobile|tablet|desktop|bot|unknown
	 */
	public static function category( string $ua ): string {
		if ( '' === trim( $ua ) ) {
			return 'unknown';
		}
		if ( preg_match( '/bot\b|crawl|spider|slurp|lighthouse|pagespeed|headless|gtmetrix|pingdom|uptime|monitor|curl\/|wget|python-requests|go-http|java\/|okhttp|axios|node-fetch|wordpress\/|woocommerce\/|facebookexternalhit|preview/i', $ua ) ) {
			return 'bot';
		}
		if ( preg_match( '/ipad|tablet|kindle|silk\/|playbook|nexus (7|9|10)|sm-t\d|tab [a-z0-9]/i', $ua ) || ( preg_match( '/android/i', $ua ) && ! preg_match( '/mobile/i', $ua ) ) ) {
			return 'tablet';
		}
		if ( preg_match( '/mobi|iphone|ipod|android.*mobile|blackberry|bb10|opera mini|iemobile|windows phone/i', $ua ) ) {
			return 'mobile';
		}
		return 'desktop';
	}

	/**
	 * Capability tier from coarse RUM hints. Rules are documented in docs/browser-rum.md.
	 *
	 * @param int|null    $cores Logical cores (navigator.hardwareConcurrency).
	 * @param float|null  $memory Device memory GB (navigator.deviceMemory, capped at 8 by browsers).
	 * @param string|null $ect Effective connection type.
	 * @return array{tier:string,basis:string}
	 */
	public static function tier( ?int $cores, ?float $memory, ?string $ect ): array {
		$slow_net = in_array( $ect, array( 'slow-2g', '2g' ), true );
		if ( null === $cores && null === $memory ) {
			return array( 'tier' => $slow_net ? 'low' : 'unknown', 'basis' => $slow_net ? 'network' : 'none' );
		}
		if ( null !== $memory && null !== $cores ) {
			if ( $memory <= 2 || $cores <= 2 || ( $memory <= 3 && $cores <= 4 ) || $slow_net ) {
				return array( 'tier' => 'low', 'basis' => 'memory+cores' );
			}
			if ( $memory >= 8 && $cores >= 8 ) {
				return array( 'tier' => 'high', 'basis' => 'memory+cores' );
			}
			return array( 'tier' => 'medium', 'basis' => 'memory+cores' );
		}
		if ( null !== $memory ) {
			if ( $memory <= 2 || $slow_net ) {
				return array( 'tier' => 'low', 'basis' => 'memory' );
			}
			return array( 'tier' => $memory >= 8 ? 'high' : 'medium', 'basis' => 'memory' );
		}
		// Cores only (Safari/Firefox do not expose deviceMemory): lower confidence.
		if ( $cores <= 2 || $slow_net ) {
			return array( 'tier' => 'low', 'basis' => 'cores' );
		}
		return array( 'tier' => $cores >= 8 ? 'high' : 'medium', 'basis' => 'cores' );
	}
}
