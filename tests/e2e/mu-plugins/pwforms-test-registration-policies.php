<?php
/**
 * Test-only WordPress registration policies for browser regressions.
 *
 * @package PressWOW\Forms\Tests
 */

add_filter(
	'registration_errors',
	static function ( WP_Error $errors, string $login, string $email ): WP_Error {
		unset( $login );
		if ( 'blocked-by-registration-policy@example.org' === $email ) {
			$errors->add( 'pwforms_test_registration_policy', 'Registration blocked by the site policy.' );
		}
		return $errors;
	},
	10,
	3
);
