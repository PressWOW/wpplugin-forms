<?php
/**
 * Test-only client IP inspection endpoint.
 *
 * @package PressWOW\Forms\Tests
 */

add_action(
	'rest_api_init',
	static function (): void {
		register_rest_route(
			'pwforms-test/v1',
			'/client-ip',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static function (): array {
					$forwarded_override = $_SERVER['HTTP_X_PWFORMS_TEST_FORWARDED_FOR'] ?? null;
					$original_forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null;
					if ( is_string( $forwarded_override ) ) {
						$_SERVER['HTTP_X_FORWARDED_FOR'] = $forwarded_override;
					}
					$peer = isset( $_SERVER['REMOTE_ADDR'] ) ? filter_var( $_SERVER['REMOTE_ADDR'], FILTER_VALIDATE_IP ) : false;
					$result = array(
						'peer'   => false === $peer ? '' : $peer,
						'client' => ( new \PressWOW\Forms\Services\Client_IP() )->get(),
					);
					if ( is_string( $original_forwarded ) ) {
						$_SERVER['HTTP_X_FORWARDED_FOR'] = $original_forwarded;
					} else {
						unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
					}
					return $result;
				},
			)
		);
	}
);
