<?php
/** Test-only revision fixture endpoint. */

declare( strict_types=1 );

add_action(
	'rest_api_init',
	static function (): void {
		register_rest_route(
			'pwforms-test/v1',
			'/revisions',
			array(
				'methods'             => 'POST',
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'callback'            => static function ( WP_REST_Request $request ): WP_REST_Response|WP_Error {
					$parent_id = absint( $request->get_param( 'post_id' ) );
					$parent    = get_post( $parent_id );
					$content   = $request->get_param( 'content' );
					if ( ! $parent || 'pwforms_form' !== $parent->post_type || ! is_string( $content ) ) {
						return new WP_Error( 'pwforms_test_invalid_revision', 'A Form parent and string content are required.', array( 'status' => 400 ) );
					}

					$revision_id = wp_insert_post(
						array(
							'post_type'     => 'revision',
							'post_status'   => 'inherit',
							'post_parent'   => $parent_id,
							'post_author'   => get_current_user_id(),
							'post_date'     => '2000-01-01 00:00:00',
							'post_date_gmt' => '2000-01-01 00:00:00',
							'post_title'    => $parent->post_title,
							'post_name'     => $parent_id . '-revision-' . wp_generate_uuid4(),
							'post_content'  => $content,
						),
						true
					);
					if ( is_wp_error( $revision_id ) ) {
						return $revision_id;
					}

					return new WP_REST_Response( array( 'id' => (int) $revision_id ), 201 );
				},
			)
		);
	}
);
