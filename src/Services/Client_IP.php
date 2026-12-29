<?php
/**
 * Client IP resolver.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/** Resolves the request client IP from proxy headers and the socket peer. */
final class Client_IP {

	/** Get the first valid client IP in the configured header precedence. */
	public function get(): string {
		foreach ( array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'REMOTE_ADDR' ) as $header ) {
			if ( ! isset( $_SERVER[ $header ] ) || ! is_scalar( $_SERVER[ $header ] ) ) {
				continue;
			}

			$raw = trim( (string) wp_unslash( $_SERVER[ $header ] ) );
			if ( '' === $raw ) {
				continue;
			}

			foreach ( 'HTTP_X_FORWARDED_FOR' === $header ? explode( ',', $raw ) : array( $raw ) as $candidate ) {
				$ip = trim( $candidate );
				if ( false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) {
					return $ip;
				}
			}
		}

		return '';
	}
}
