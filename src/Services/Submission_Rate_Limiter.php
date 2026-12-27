<?php
/**
 * Submission-backed anonymous rate limiting.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Submission_Post_Type;

/** Counts recent completed submissions for one private client identity. */
final class Submission_Rate_Limiter {
	public const CRON_HOOK = 'pwforms_cleanup_submission_client_ids';

	private const LIMIT          = 10;
	private const WINDOW_SECONDS = HOUR_IN_SECONDS;
	private const CLEANUP_BATCH  = 500;

	private Client_IP $client_ip;

	public function __construct( ?Client_IP $client_ip = null ) {
		$this->client_ip = $client_ip ?? new Client_IP();
	}

	/** Return the current anonymous identity, or null for an authenticated user. */
	public function current_client_id(): ?string {
		if ( is_user_logged_in() ) {
			return null;
		}

		return hash_hmac( 'sha256', $this->client_ip->get(), wp_salt( 'auth' ) );
	}

	/** Whether ten completed submissions already exist in the rolling hour. */
	public function is_limited( string $client_id, ?int $now = null ): bool {
		global $wpdb;

		$cutoff = gmdate( 'Y-m-d H:i:s', ( $now ?? time() ) - self::WINDOW_SECONDS );
		$found  = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT DISTINCT p.ID
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} client
					ON client.post_id = p.ID AND client.meta_key = %s
				WHERE p.post_type = %s
					AND p.post_status = 'publish'
					AND p.post_modified_gmt >= %s
					AND client.meta_value = %s
				LIMIT 1 OFFSET %d",
				Meta_Keys::SUBMISSION_CLIENT_ID,
				Submission_Post_Type::POST_TYPE,
				$cutoff,
				$client_id,
				self::LIMIT - 1
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery

		return null !== $found;
	}

	/** Store the current anonymous client identity on a submission. */
	public function store_current_client_id( int $submission_id ): bool {
		$client_id = $this->current_client_id();
		if ( null !== $client_id ) {
			return $this->store_client_id( $submission_id, $client_id );
		}

		delete_post_meta( $submission_id, Meta_Keys::SUBMISSION_CLIENT_ID );
		return ! metadata_exists( 'post', $submission_id, Meta_Keys::SUBMISSION_CLIENT_ID );
	}

	/** Store one exact client identity and verify its authoritative readback. */
	public function store_client_id( int $submission_id, string $client_id ): bool {
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_CLIENT_ID, $client_id );

		return metadata_exists( 'post', $submission_id, Meta_Keys::SUBMISSION_CLIENT_ID )
			&& hash_equals( $client_id, (string) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_CLIENT_ID, true ) );
	}

	/** Register daily retention and schedule-repair hooks. */
	public function register_hooks(): void {
		add_action( 'admin_init', array( $this, 'ensure_scheduled' ) );
		add_action( self::CRON_HOOK, array( $this, 'cleanup_expired' ) );
	}

	/** Ensure exactly one daily client-ID cleanup event exists. */
	public function ensure_scheduled(): void {
		if ( false === wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + ( 24 * HOUR_IN_SECONDS ), 'daily', self::CRON_HOOK );
		}
	}

	/** Remove expired client IDs and obsolete storage from the prior mechanism. */
	public function cleanup_expired( ?int $now = null ): int {
		global $wpdb;

		$cutoff     = gmdate( 'Y-m-d H:i:s', ( $now ?? time() ) - self::WINDOW_SECONDS );
		$cursor     = 0;
		$deleted    = 0;
		$batch_size = 0;
		do {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT p.ID
					FROM {$wpdb->posts} p
					INNER JOIN {$wpdb->postmeta} client
						ON client.post_id = p.ID AND client.meta_key = %s
					WHERE p.post_type = %s
						AND p.post_modified_gmt < %s
						AND p.ID > %d
					ORDER BY p.ID ASC
					LIMIT %d",
					Meta_Keys::SUBMISSION_CLIENT_ID,
					Submission_Post_Type::POST_TYPE,
					$cutoff,
					$cursor,
					self::CLEANUP_BATCH
				)
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			if ( ! is_array( $ids ) || array() === $ids ) {
				break;
			}
			$batch_size = count( $ids );
			foreach ( $ids as $id ) {
				$cursor = (int) $id;
				if ( delete_post_meta( $cursor, Meta_Keys::SUBMISSION_CLIENT_ID ) ) {
					++$deleted;
				}
			}
		} while ( self::CLEANUP_BATCH === $batch_size );

		$this->purge_legacy_storage();
		return $deleted;
	}

	/** Delete all option and metadata state used only by the old quota system. */
	public function purge_legacy_storage(): void {
		global $wpdb;

		delete_option( 'pwforms_rate_limit_identity_secret' );
		$names = $wpdb->get_col(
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
		if ( is_array( $names ) ) {
			foreach ( $names as $name ) {
				delete_option( (string) $name );
			}
		}
		delete_post_meta_by_key( '_pwforms_rate_limit_reservation' );
	}

	/** Schedule cleanup for one site or every site in a network activation. */
	public static function activate( bool $network_wide = false ): void {
		self::for_each_site(
			$network_wide,
			static function (): void {
				$service = new self();
				$service->purge_legacy_storage();
				$service->ensure_scheduled();
			}
		);
	}

	/** Clear cleanup scheduling for one site or every site in a network deactivation. */
	public static function deactivate( bool $network_wide = false ): void {
		self::for_each_site(
			$network_wide,
			static function (): void {
				wp_clear_scheduled_hook( self::CRON_HOOK );
			}
		);
	}

	/** Run a lifecycle callback in the relevant site contexts. */
	private static function for_each_site( bool $network_wide, callable $callback ): void {
		if ( ! $network_wide || ! is_multisite() ) {
			$callback();
			return;
		}

		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $site_id ) {
			switch_to_blog( (int) $site_id );
			try {
				$callback();
			} finally {
				restore_current_blog();
			}
		}
	}
}
