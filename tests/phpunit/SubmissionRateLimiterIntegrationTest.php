<?php
/**
 * Submission-backed rate limiter integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Admin\Meta_Registrar;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Client_IP;
use PressWOW\Forms\Services\Submission_Rate_Limiter;

final class SubmissionRateLimiterIntegrationTest extends WP_UnitTestCase {

	/** @var array<string, mixed> */
	private array $original_server = array();

	public function set_up(): void {
		parent::set_up();
		$this->original_server  = $_SERVER;
		$_SERVER['REMOTE_ADDR'] = '203.0.113.90';
		unset( $_SERVER['HTTP_CF_CONNECTING_IP'], $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_X_REAL_IP'] );
		wp_set_current_user( 0 );
	}

	public function tear_down(): void {
		$_SERVER = $this->original_server;
		wp_set_current_user( 0 );
		wp_clear_scheduled_hook( Submission_Rate_Limiter::CRON_HOOK );
		parent::tear_down();
	}

	public function test_client_id_is_a_wordpress_salted_sha256_hmac(): void {
		$limiter = new Submission_Rate_Limiter( new Client_IP() );

		$this->assertSame(
			hash_hmac( 'sha256', '203.0.113.90', wp_salt( 'auth' ) ),
			$limiter->current_client_id()
		);
	}

	public function test_logged_in_users_have_no_rate_limit_identity(): void {
		wp_set_current_user( self::factory()->user->create() );

		$this->assertNull( ( new Submission_Rate_Limiter() )->current_client_id() );
	}

	public function test_empty_ip_is_hashed_as_one_shared_identity(): void {
		unset( $_SERVER['REMOTE_ADDR'] );
		$this->assertSame(
			hash_hmac( 'sha256', '', wp_salt( 'auth' ) ),
			( new Submission_Rate_Limiter() )->current_client_id()
		);
	}

	public function test_client_id_round_trips_through_private_submission_meta(): void {
		Submission_Post_Type::register_post_type();
		( new Meta_Registrar() )->register_meta();
		$id       = $this->submission( 'draft', time() );
		$limiter  = new Submission_Rate_Limiter();
		$identity = (string) $limiter->current_client_id();

		$this->assertTrue( $limiter->store_client_id( $id, $identity ) );
		$this->assertSame( $identity, get_post_meta( $id, Meta_Keys::SUBMISSION_CLIENT_ID, true ) );
		$this->assertTrue( $limiter->store_client_id( $id, $identity ), 'A no-op write succeeds when exact readback already matches.' );
		$this->assertFalse( (bool) get_registered_meta_keys( 'post', Submission_Post_Type::POST_TYPE )[ Meta_Keys::SUBMISSION_CLIENT_ID ]['show_in_rest'] );
	}

	public function test_failed_write_with_mismatching_readback_fails_safely(): void {
		$id       = $this->submission( 'draft', time() );
		$limiter  = new Submission_Rate_Limiter();
		$original = str_repeat( 'a', 64 );
		$changed  = str_repeat( 'b', 64 );
		update_post_meta( $id, Meta_Keys::SUBMISSION_CLIENT_ID, $original );
		$reject = static function ( mixed $check, int $object_id, string $meta_key ) use ( $id ): mixed {
			return $id === $object_id && Meta_Keys::SUBMISSION_CLIENT_ID === $meta_key ? false : $check;
		};
		add_filter( 'update_post_metadata', $reject, 10, 3 );
		try {
			$this->assertFalse( $limiter->store_client_id( $id, $changed ) );
		} finally {
			remove_filter( 'update_post_metadata', $reject, 10 );
		}
		$this->assertSame( $original, get_post_meta( $id, Meta_Keys::SUBMISSION_CLIENT_ID, true ) );
	}

	public function test_tenth_recent_published_submission_reaches_limit_site_wide(): void {
		$limiter  = new Submission_Rate_Limiter();
		$identity = (string) $limiter->current_client_id();
		$now      = time();

		for ( $index = 0; $index < 9; ++$index ) {
			$this->identified_submission( 'publish', $now - $index, $identity, 100 + $index );
		}
		$this->assertFalse( $limiter->is_limited( $identity, $now ) );

		$this->identified_submission( 'publish', $now, $identity, 999 );
		$this->assertTrue( $limiter->is_limited( $identity, $now ) );
	}

	public function test_drafts_old_records_and_other_identities_do_not_count(): void {
		$limiter  = new Submission_Rate_Limiter();
		$identity = (string) $limiter->current_client_id();
		$now      = time();

		for ( $index = 0; $index < 10; ++$index ) {
			$this->identified_submission( 'draft', $now, $identity );
			$this->identified_submission( 'publish', $now - HOUR_IN_SECONDS - 1, $identity );
			$this->identified_submission( 'publish', $now, hash( 'sha256', 'other-' . $index ) );
		}

		$this->assertFalse( $limiter->is_limited( $identity, $now ) );
	}

	public function test_failed_count_query_fails_open(): void {
		global $wpdb;
		$limiter        = new Submission_Rate_Limiter();
		$original_posts = $wpdb->posts;
		$wpdb->posts    = $wpdb->prefix . 'missing_submission_posts';
		$previous       = $wpdb->suppress_errors( true );
		try {
			$this->assertFalse( $limiter->is_limited( str_repeat( 'a', 64 ), time() ) );
		} finally {
			$wpdb->posts = $original_posts;
			$wpdb->suppress_errors( $previous );
		}
	}

	public function test_daily_schedule_is_idempotent_and_deactivation_clears_it(): void {
		$limiter = new Submission_Rate_Limiter();
		$limiter->ensure_scheduled();
		$first = wp_next_scheduled( Submission_Rate_Limiter::CRON_HOOK );
		$this->assertIsInt( $first );

		$limiter->ensure_scheduled();
		$this->assertSame( $first, wp_next_scheduled( Submission_Rate_Limiter::CRON_HOOK ) );
		Submission_Rate_Limiter::deactivate();
		$this->assertFalse( wp_next_scheduled( Submission_Rate_Limiter::CRON_HOOK ) );
	}

	public function test_cleanup_removes_only_expired_client_ids_and_preserves_posts(): void {
		$now      = time();
		$identity = str_repeat( 'a', 64 );
		$old      = $this->identified_submission( 'publish', $now - HOUR_IN_SECONDS - 1, $identity );
		$recent   = $this->identified_submission( 'draft', $now - HOUR_IN_SECONDS + 1, $identity );

		$this->assertSame( 1, ( new Submission_Rate_Limiter() )->cleanup_expired( $now ) );
		$this->assertFalse( metadata_exists( 'post', $old, Meta_Keys::SUBMISSION_CLIENT_ID ) );
		$this->assertTrue( metadata_exists( 'post', $recent, Meta_Keys::SUBMISSION_CLIENT_ID ) );
		$this->assertInstanceOf( WP_Post::class, get_post( $old ) );
		$this->assertInstanceOf( WP_Post::class, get_post( $recent ) );
	}

	public function test_cleanup_purges_all_legacy_rate_limit_storage_only(): void {
		$submission_id = $this->submission( 'draft', time() );
		update_post_meta( $submission_id, '_pwforms_rate_limit_reservation', array( 'obsolete' => true ) );
		update_option( 'pwforms_rate_limit_identity_secret', str_repeat( 's', 64 ), false );
		update_option( 'pwforms_rate_window_deadbeef', 'old', false );
		update_option( 'pwforms_rate_window_v2_deadbeef', 'old', false );
		update_option( '_transient_pwforms_rate_deadbeef', 'old', false );
		update_option( '_transient_timeout_pwforms_rate_deadbeef', time() + 60, false );
		update_option( 'pwforms_unrelated_option', 'keep', false );

		( new Submission_Rate_Limiter() )->cleanup_expired();

		$this->assertFalse( get_option( 'pwforms_rate_limit_identity_secret' ) );
		$this->assertFalse( get_option( 'pwforms_rate_window_deadbeef' ) );
		$this->assertFalse( get_option( 'pwforms_rate_window_v2_deadbeef' ) );
		$this->assertFalse( get_option( '_transient_pwforms_rate_deadbeef' ) );
		$this->assertFalse( get_option( '_transient_timeout_pwforms_rate_deadbeef' ) );
		$this->assertFalse( metadata_exists( 'post', $submission_id, '_pwforms_rate_limit_reservation' ) );
		$this->assertSame( 'keep', get_option( 'pwforms_unrelated_option' ) );
		$this->assertInstanceOf( WP_Post::class, get_post( $submission_id ) );
		delete_option( 'pwforms_unrelated_option' );
	}

	private function identified_submission( string $status, int $modified, string $identity, int $form_id = 1 ): int {
		$id = $this->submission( $status, $modified );
		update_post_meta( $id, Meta_Keys::SUBMISSION_FORM_ID, $form_id );
		update_post_meta( $id, Meta_Keys::SUBMISSION_CLIENT_ID, $identity );
		return $id;
	}

	private function submission( string $status, int $modified ): int {
		$date = gmdate( 'Y-m-d H:i:s', $modified );
		return self::factory()->post->create(
			array(
				'post_type'         => Submission_Post_Type::POST_TYPE,
				'post_status'       => $status,
				'post_date'         => get_date_from_gmt( $date ),
				'post_date_gmt'     => $date,
				'post_modified'     => get_date_from_gmt( $date ),
				'post_modified_gmt' => $date,
			)
		);
	}
}
