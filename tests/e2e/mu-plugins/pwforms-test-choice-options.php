<?php
/**
 * Test-only raw form-content fixture for invalid choice-option recovery.
 *
 * @package PressWOW\Forms\Tests
 */

add_action(
	'rest_api_init',
	static function (): void {
		register_rest_route(
			'pwforms-test/v1',
			'/raw-form-content/(?P<id>\d+)',
			array(
				'methods'             => 'POST',
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'callback'            => static function ( WP_REST_Request $request ) {
					global $wpdb;
					$form_id = absint( $request['id'] );
					$content = $request->get_param( 'content' );

					if ( 'pwforms_form' !== get_post_type( $form_id ) || ! is_string( $content ) ) {
						return new WP_Error( 'pwforms_test_invalid_form', 'Invalid raw form fixture.', array( 'status' => 400 ) );
					}

					$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						$wpdb->posts,
						array( 'post_content' => $content ),
						array( 'ID' => $form_id ),
						array( '%s' ),
						array( '%d' )
					);
					clean_post_cache( $form_id );

					if ( false === $updated ) {
						return new WP_Error( 'pwforms_test_fixture_failed', 'Could not write raw form fixture.', array( 'status' => 500 ) );
					}

					return array( 'updated' => true );
				},
			)
		);

		register_rest_route(
			'pwforms-test/v1',
			'/raw-post-content/(?P<id>\d+)',
			array(
				'methods'             => 'POST',
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'callback'            => static function ( WP_REST_Request $request ) {
					global $wpdb;
					$post_id = absint( $request['id'] );
					$content = $request->get_param( 'content' );

					if ( 'page' !== get_post_type( $post_id ) || ! is_string( $content ) ) {
						return new WP_Error( 'pwforms_test_invalid_post', 'Invalid raw post fixture.', array( 'status' => 400 ) );
					}

					$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						$wpdb->posts,
						array( 'post_content' => $content ),
						array( 'ID' => $post_id ),
						array( '%s' ),
						array( '%d' )
					);
					clean_post_cache( $post_id );

					if ( false === $updated ) {
						return new WP_Error( 'pwforms_test_fixture_failed', 'Could not write raw post fixture.', array( 'status' => 500 ) );
					}

					return array( 'updated' => true );
				},
			)
		);
	}
);
