<?php
/**
 * PressWOW Forms uninstall cleanup.
 *
 * Data is intentionally preserved. Uninstall only removes scheduled execution
 * and ephemeral client-ID abuse-control metadata; erasing forms or submissions
 * requires a separate approved policy.
 *
 * @package PressWOW\Forms
 */

declare( strict_types=1 );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$pwforms_cleanup_ephemeral_data = static function (): void {
	wp_clear_scheduled_hook( 'pwforms_cleanup_expired_drafts' );
	wp_clear_scheduled_hook( 'pwforms_cleanup_submission_client_ids' );
	delete_post_meta_by_key( '_pwforms_client_id' );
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
