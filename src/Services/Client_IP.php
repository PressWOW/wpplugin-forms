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
	/**
	 * Get the first valid client IP in the configured header precedence.
	 *
	 * @return string Client IP address or empty string.
	 */
	public function get(): string {
		foreach ( array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP' ) as $header ) {
			if ( 'HTTP_X_FORWARDED_FOR' === $header ) {
				foreach ( explode( ',', $this->server_value( $header ) ) as $value ) {
					$ip = $this->validate_single_ip( trim( $value ) );
					if ( '' !== $ip ) {
						return $ip;
					}
				}
				continue;
			}

			$ip = $this->validate_single_ip( $this->server_value( $header ) );
			if ( '' !== $ip ) {
				return $ip;
			}
		}

		return $this->validate_single_ip( $this->server_value( 'REMOTE_ADDR' ) );
	}

	private function server_value( string $header ): string {
		if ( ! isset( $_SERVER[ $header ] ) || ! is_scalar( $_SERVER[ $header ] ) ) {
			return '';
		}

		return trim( (string) wp_unslash( $_SERVER[ $header ] ) );
	}

	private function validate_single_ip( string $value ): string {
		return false !== filter_var( $value, FILTER_VALIDATE_IP ) ? $value : '';
	}
}
