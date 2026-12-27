<?php
/**
 * PressWOW Forms uninstall cleanup.
 *
 * Data is intentionally preserved. Uninstall only removes scheduled execution;
 * erasing forms or submissions requires a separate approved policy.
 *
 * @package PressWOW\Forms
 */

declare( strict_types=1 );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$pwforms_cleanup_ephemeral_data = static function (): void {
	global $wpdb;

	wp_clear_scheduled_hook( 'pwforms_cleanup_expired_drafts' );
	wp_clear_scheduled_hook( 'pwforms_cleanup_submission_client_ids' );
	delete_post_meta_by_key( '_pwforms_client_id' );
	delete_post_meta_by_key( '_pwforms_rate_limit_reservation' );
	delete_option( 'pwforms_rate_limit_identity_secret' );

	$pwforms_option_names = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options}
			WHERE option_name LIKE %s
				OR option_name LIKE %s
				OR option_name LIKE %s",
			$wpdb->esc_like( 'pwforms_rate_window_' ) . '%',
			$wpdb->esc_like( '_transient_pwforms_rate_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_pwforms_rate_' ) . '%'
		)
	); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
	foreach ( is_array( $pwforms_option_names ) ? $pwforms_option_names : array() as $pwforms_option_name ) {
		delete_option( (string) $pwforms_option_name );
	}
};

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $pwforms_site_id ) {
		switch_to_blog( (int) $pwforms_site_id );
		try {
			$pwforms_cleanup_ephemeral_data();
		} finally {
			restore_current_blog();
		}
	}
} else {
	$pwforms_cleanup_ephemeral_data();
}
