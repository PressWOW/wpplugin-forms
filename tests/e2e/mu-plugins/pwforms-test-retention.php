<?php
/**
 * Test-only response-retention controls.
 *
 * @package PressWOW\Forms\Tests
 */

add_action(
	'rest_api_init',
	static function (): void {
		register_rest_route(
			'pwforms-test/v1',
			'/retention/expire/(?P<id>\d+)',
			array(
				'methods'             => 'POST',
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'callback'            => static function ( WP_REST_Request $request ) {
					$response_id = absint( $request['id'] );
					if ( 'pwforms_submission' !== get_post_type( $response_id ) || 'draft' !== get_post_status( $response_id ) ) {
						return new WP_Error( 'pwforms_test_invalid_draft', 'Unknown draft.', array( 'status' => 404 ) );
					}
					update_post_meta( $response_id, '_pwforms_expires_at', time() - 1 );
					return array( 'expired' => true );
				},
			)
		);

		register_rest_route(
			'pwforms-test/v1',
			'/retention/cleanup',
			array(
				'methods'             => 'POST',
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'callback'            => static function () {
					return ( new \PressWOW\Forms\Services\Draft_Retention() )->cleanup_expired();
				},
			)
		);

		register_rest_route(
			'pwforms-test/v1',
			'/retention/reset',
			array(
				'methods'             => 'POST',
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'callback'            => static function (): array {
					delete_option( \PressWOW\Forms\Services\Draft_Retention::EXPIRED_CURSOR_OPTION );
					delete_option( \PressWOW\Forms\Services\Draft_Retention::EXPIRED_CEILING_OPTION );
					delete_option( \PressWOW\Forms\Services\Draft_Retention::LEGACY_CURSOR_OPTION );
					delete_option( \PressWOW\Forms\Services\Draft_Retention::LEGACY_CEILING_OPTION );
					return array( 'reset' => true );
				},
			)
		);

		register_rest_route(
			'pwforms-test/v1',
			'/retention/response/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'callback'            => static function ( WP_REST_Request $request ): array {
					global $wpdb;
					$response_id = absint( $request['id'] );
					return array(
						'exists'     => null !== $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d", $response_id ) ),
						'meta_count' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d", $response_id ) ),
					);
				},
			)
		);
	}
);
