<?php
/**
 * Fast single-request E2E state reset endpoint for PressWOW Forms.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

add_action(
	'rest_api_init',
	static function (): void {
		register_rest_route(
			'pwforms-test/v1',
			'/reset',
			array(
				'methods'             => 'POST',
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'callback'            => static function ( WP_REST_Request $request ): array {
					global $wpdb;

					// 1. Hard-delete all test post types and revisions without leaving orphaned postmeta.
					$post_ids = array_map(
						'intval',
						(array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
							"SELECT ID FROM {$wpdb->posts}
							WHERE post_type IN ( 'pwforms_form', 'pwforms_submission', 'page', 'wp_block', 'revision' )"
						)
					);

					if ( array() !== $post_ids ) {
						$id_list = implode( ',', $post_ids );
						// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ( {$id_list} )" );
						$wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ( {$id_list} )" );
						$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ( {$id_list} )" );
						// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

						foreach ( $post_ids as $post_id ) {
							clean_post_cache( $post_id );
						}
					}

					// 2. Delete non-administrator test users (excluding user ID 1) unless opted out.
					$reset_users = $request->get_param( 'reset_users' );
					if ( null === $reset_users || rest_sanitize_boolean( $reset_users ) ) {
						if ( ! function_exists( 'wp_delete_user' ) ) {
							require_once ABSPATH . 'wp-admin/includes/user.php';
						}
						$user_ids = get_users(
							array(
								'fields'       => 'ID',
								'role__not_in' => array( 'administrator' ),
								'exclude'      => array( 1 ),
							)
						);
						foreach ( $user_ids as $user_id ) {
							wp_delete_user( (int) $user_id );
						}
					}

					// 3. Delete test capture and plugin options.
					$options = array(
						'pwforms_test_captured_mail',
						'pwforms_test_captured_webhooks',
						'pwforms_test_capture_probe',
						'pwforms_test_action_events',
						'pwforms_settings',
						'pwforms_auto_enable_akismet',
						'pwforms_draft_retention_last_report',
						'pwforms_draft_retention_expired_cursor',
						'pwforms_draft_retention_expired_ceiling',
					);
					foreach ( $options as $option ) {
						delete_option( $option );
					}

					// 4. Clear short-lived client rate-limit postmeta and pwforms_* transients.
					delete_post_meta_by_key( '_pwforms_client_id' );
					$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						$wpdb->prepare(
							"DELETE FROM {$wpdb->options}
							WHERE option_name LIKE %s
								OR option_name LIKE %s
								OR option_name LIKE %s
								OR option_name LIKE %s",
							$wpdb->esc_like( '_transient_pwforms_' ) . '%',
							$wpdb->esc_like( '_transient_timeout_pwforms_' ) . '%',
							$wpdb->esc_like( '_site_transient_pwforms_' ) . '%',
							$wpdb->esc_like( '_site_transient_timeout_pwforms_' ) . '%'
						)
					);

					// 5. Restore default locale if modified by RTL tests.
					if ( '' !== (string) get_option( 'WPLANG', '' ) ) {
						update_option( 'WPLANG', '' );
					}

					wp_cache_flush();

					return array( 'reset' => true );
				},
			)
		);
	}
);
