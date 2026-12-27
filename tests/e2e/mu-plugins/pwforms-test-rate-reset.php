<?php
/**
 * Test-only REST helper to reset PressWOW Forms submission client identifiers.
 *
 * Completed submissions persist across E2E specs in wp-env. This authenticated
 * helper removes their short-lived client metadata so each spec starts with an
 * empty rolling-hour count without deleting submission records.
 *
 * @package PressWOW\Forms\Tests
 */

add_action(
	'rest_api_init',
	static function (): void {
		register_rest_route(
			'pwforms-test/v1',
			'/reset-rate-limit',
			array(
				'methods'             => 'POST',
				'permission_callback' => static function (): bool {
					return current_user_can( 'manage_options' );
				},
				'callback'            => static function () {
					delete_post_meta_by_key( '_pwforms_client_id' );
					wp_cache_flush();

					return array( 'reset' => true );
				},
			)
		);
	}
);
