<?php
/**
 * Submission-backed rate limiter and lifecycle integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Admin\Meta_Registrar;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Client_IP;
use PressWOW\Forms\Services\Submission_Rate_Limiter;

/** @covers \PressWOW\Forms\Services\Submission_Rate_Limiter */
final class SubmissionRateLimiterIntegrationTest extends Integration_Test_Case {

	private const TEST_IP = '203.0.113.90';

	/** @var array<string, mixed> */
	private array $original_server = array();

	public function set_up(): void {
		parent::set_up();
		$this->original_server  = $_SERVER;
		$_SERVER['REMOTE_ADDR'] = self::TEST_IP;
		unset( $_SERVER['HTTP_CF_CONNECTING_IP'], $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_X_REAL_IP'] );
		$this->as_user( 0 );
		$this->capture_wp_mail();
	}

	public function tear_down(): void {
		$_SERVER = $this->original_server;
		wp_clear_scheduled_hook( Submission_Rate_Limiter::CRON_HOOK );
		parent::tear_down();
	}

	public function test_client_identity_hashing_logged_in_exemption_and_private_meta_storage(): void {
		Submission_Post_Type::register_post_type();
		( new Meta_Registrar() )->register_meta();
		$limiter = new Submission_Rate_Limiter( new Client_IP() );

		$expected = hash_hmac( 'sha256', self::TEST_IP, wp_salt( 'auth' ) );
		$this->assertSame( $expected, $limiter->current_client_id() );

		unset( $_SERVER['REMOTE_ADDR'] );
		$this->assertSame( hash_hmac( 'sha256', '', wp_salt( 'auth' ) ), $limiter->current_client_id() );
		$_SERVER['REMOTE_ADDR'] = self::TEST_IP;

		$id = $this->seed_submission( 'draft', time() );
		$this->assertTrue( $limiter->store_client_id( $id, $expected ) );
		$this->assertTrue( $limiter->store_client_id( $id, $expected ) );
		$this->assertFalse( (bool) get_registered_meta_keys( 'post', Submission_Post_Type::POST_TYPE )[ Meta_Keys::SUBMISSION_CLIENT_ID ]['show_in_rest'] );

		// Failed write with mismatching readback returns false.
		$reject = static fn( mixed $check, int $oid, string $key ): mixed => $id === $oid && Meta_Keys::SUBMISSION_CLIENT_ID === $key ? false : $check;
		add_filter( 'update_post_metadata', $reject, 10, 3 );
		try {
			$this->assertFalse( $limiter->store_client_id( $id, str_repeat( 'b', 64 ) ) );
		} finally {
			remove_filter( 'update_post_metadata', $reject, 10 );
		}

		$this->as_user( $this->create_user_with_role( 'subscriber' ) );
		$this->assertNull( $limiter->current_client_id() );
	}

	public function test_rolling_window_counts_only_recent_published_submissions_and_fails_open_on_db_error(): void {
		global $wpdb;

		$limiter  = new Submission_Rate_Limiter();
		$identity = (string) $limiter->current_client_id();
		$now      = time();

		for ( $i = 0; $i < 10; ++$i ) {
			$this->seed_identified( 'draft', $now, $identity );
			$this->seed_identified( 'publish', $now - HOUR_IN_SECONDS - 1, $identity );
			$this->seed_identified( 'publish', $now, hash( 'sha256', 'other-' . $i ) );
		}
		$this->assertFalse( $limiter->is_limited( $identity, $now ) );

		for ( $i = 0; $i < 9; ++$i ) {
			$this->seed_identified( 'publish', $now - $i, $identity );
		}
		$this->assertFalse( $limiter->is_limited( $identity, $now ) );
		$this->seed_identified( 'publish', $now, $identity );
		$this->assertTrue( $limiter->is_limited( $identity, $now ) );

		$orig_posts  = $wpdb->posts;
		$wpdb->posts = $wpdb->prefix . 'missing_submission_posts';
		$prev        = $wpdb->suppress_errors( true );
		try {
			$this->assertFalse( $limiter->is_limited( $identity, $now ) );
		} finally {
			$wpdb->posts = $orig_posts;
			$wpdb->suppress_errors( $prev );
		}
	}

	public function test_ten_per_hour_anonymous_cap_silent_receipt_validation_non_consumption_and_logged_in_exemption(): void {
		$first_form  = $this->make_required_form( 'First' );
		$second_form = $this->make_required_form( 'Second' );
		$stored      = 0;
		$this->track_filter( 'pwforms_submission_stored', static function () use ( &$stored ): void { ++$stored; } );

		// Validation failure does not consume capacity.
		$invalid = $this->direct_request( $first_form, '' );
		$this->assertSame( 400, $invalid->get_status() );
		$this->assertSame( 'pwforms_validation_failed', $invalid->get_data()['code'] );

		$accepted_data = null;
		for ( $i = 0; $i < 10; ++$i ) {
			$res = $this->direct_request( 0 === $i % 2 ? $first_form : $second_form, 'Accepted ' . $i );
			$this->assertSame( 200, $res->get_status() );
			$this->assertArrayNotHasKey( 'spam_detected', $res->get_data() );
			$this->assertArrayNotHasKey( 'submission_id', $res->get_data() );
			$accepted_data ??= $res->get_data();
		}

		// 11th anonymous submission receives identical non-disclosing HTTP 200 receipt.
		$limited = $this->direct_request( $first_form, 'Eleventh' );
		$this->assertSame( 200, $limited->get_status() );
		$this->assertSame( $accepted_data, $limited->get_data() );
		$this->assertSame( 10, $stored );
		$this->assertSame( 10, $this->submission_count( 'publish' ) );

		// Logged-in user is exempt and stores no client_id.
		$this->as_user( $this->create_user_with_role( 'editor' ) );
		$this->assertSame( 200, $this->direct_request( $first_form, 'Auth user' )->get_status() );
		$this->assertSame( 11, $this->submission_count( 'publish' ) );
		$latest = (int) get_posts( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => 1, 'fields' => 'ids' ) )[0];
		$this->assertFalse( metadata_exists( 'post', $latest, Meta_Keys::SUBMISSION_CLIENT_ID ) );

		// Expiring the oldest anonymous submission frees a slot.
		$this->as_user( 0 );
		$oldest = (int) get_posts( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => 1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC' ) )[0];
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS - 1 ) ), array( 'ID' => $oldest ), array( '%s' ), array( '%d' ) );
		clean_post_cache( $oldest );
		$this->assertSame( 200, $this->direct_request( $first_form, 'After expiry' )->get_status() );
		$this->assertSame( 12, $this->submission_count( 'publish' ) );
	}

	public function test_draft_over_limit_completion_deletes_draft_while_allowed_stores_current_identity(): void {
		$single = $this->make_required_form( 'Cap' );
		for ( $i = 0; $i < 10; ++$i ) {
			$this->direct_request( $single, 'Fill ' . $i );
		}

		$multi   = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /--><!-- /wp:pwforms/page -->'
		);
		$created = $this->dispatch_rest( 'POST', '/pwforms/v1/responses', array( 'form_id' => $multi, 'generation_token' => $this->rendered_generation_token( $multi, 0, '' ) ) );
		$this->assertSame( 201, $created->get_status() );
		$id      = (int) $created->get_data()['response_id'];
		$headers = array( 'X-PWForms-Token' => (string) $created->get_data()['token'] );
		$orig_id = get_post_meta( $id, Meta_Keys::SUBMISSION_CLIENT_ID, true );

		$_SERVER['HTTP_CF_CONNECTING_IP'] = '203.0.113.141';
		$this->assertSame( 200, $this->dispatch_rest( 'PATCH', '/pwforms/v1/responses/' . $id, array( 'page_index' => 0, 'values' => array( 'name' => 'Patched' ) ), $headers )->get_status() );
		$this->assertNotSame( $orig_id, get_post_meta( $id, Meta_Keys::SUBMISSION_CLIENT_ID, true ) );

		// Completing under the exhausted IP deletes the draft and returns silent HTTP 200.
		unset( $_SERVER['HTTP_CF_CONNECTING_IP'] );
		$this->dispatch_rest( 'PATCH', '/pwforms/v1/responses/' . $id, array( 'page_index' => 1, 'values' => array( 'email' => 'ada@example.org' ) ), $headers );
		$completed = $this->dispatch_rest( 'POST', '/pwforms/v1/responses/' . $id . '/complete', array(), $headers );
		$this->assertSame( 200, $completed->get_status() );
		$this->assertTrue( $completed->get_data()['success'] );
		$this->assertNull( get_post( $id ) );
		$this->assertSame( 10, $this->submission_count( 'publish' ) );

		// Completing under a fresh IP succeeds and records the current IP hash.
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '203.0.113.199';
		$created2 = $this->dispatch_rest( 'POST', '/pwforms/v1/responses', array( 'form_id' => $multi, 'generation_token' => $this->rendered_generation_token( $multi, 0, '' ) ) )->get_data();
		$id2      = (int) $created2['response_id'];
		$h2       = array( 'X-PWForms-Token' => (string) $created2['token'] );
		$this->dispatch_rest( 'PATCH', '/pwforms/v1/responses/' . $id2, array( 'page_index' => 0, 'values' => array( 'name' => 'Ada' ) ), $h2 );
		$this->dispatch_rest( 'PATCH', '/pwforms/v1/responses/' . $id2, array( 'page_index' => 1, 'values' => array( 'email' => 'ada@example.org' ) ), $h2 );
		$this->assertSame( 200, $this->dispatch_rest( 'POST', '/pwforms/v1/responses/' . $id2 . '/complete', array(), $h2 )->get_status() );
		$this->assertSame( 'publish', get_post_status( $id2 ) );
		$this->assertSame( hash_hmac( 'sha256', '203.0.113.199', wp_salt( 'auth' ) ), get_post_meta( $id2, Meta_Keys::SUBMISSION_CLIENT_ID, true ) );
	}

	public function test_cleanup_expired_deletes_only_expired_client_ids_with_zero_wp_options_like_scans(): void {
		global $wpdb;

		$now      = time();
		$identity = str_repeat( 'a', 64 );
		$old      = $this->seed_identified( 'publish', $now - HOUR_IN_SECONDS - 1, $identity );
		$recent   = $this->seed_identified( 'draft', $now - HOUR_IN_SECONDS + 1, $identity );

		$run = $this->count_db_queries( static fn(): int => ( new Submission_Rate_Limiter() )->cleanup_expired( $now ) );

		$this->assertSame( 1, $run['result'] );
		$this->assertFalse( metadata_exists( 'post', $old, Meta_Keys::SUBMISSION_CLIENT_ID ) );
		$this->assertTrue( metadata_exists( 'post', $recent, Meta_Keys::SUBMISSION_CLIENT_ID ) );
		$this->assertInstanceOf( WP_Post::class, get_post( $old ) );

		$options_like_scans = array_filter(
			$run['queries'],
			static fn( string $sql ): bool => 1 === preg_match( '/\b' . preg_quote( $wpdb->options, '/' ) . '\b.*\bLIKE\b/is', $sql )
		);
		$this->assertSame( array(), array_values( $options_like_scans ), 'cleanup_expired() must never execute wp_options LIKE scans.' );
	}

	public function test_schedule_is_idempotent_attaches_to_admin_init_and_clears_on_deactivate(): void {
		$limiter = new Submission_Rate_Limiter();
		$limiter->register_hooks();
		try {
			$this->assertFalse( has_action( 'init', array( $limiter, 'ensure_scheduled' ) ) );
			$this->assertNotFalse( has_action( 'admin_init', array( $limiter, 'ensure_scheduled' ) ) );
			$this->assertNotFalse( has_action( Submission_Rate_Limiter::CRON_HOOK, array( $limiter, 'cleanup_expired' ) ) );

			$limiter->ensure_scheduled();
			$first = wp_next_scheduled( Submission_Rate_Limiter::CRON_HOOK );
			$this->assertIsInt( $first );
			$limiter->ensure_scheduled();
			$this->assertSame( $first, wp_next_scheduled( Submission_Rate_Limiter::CRON_HOOK ) );

			Submission_Rate_Limiter::deactivate();
			$this->assertFalse( wp_next_scheduled( Submission_Rate_Limiter::CRON_HOOK ) );
		} finally {
			remove_action( 'admin_init', array( $limiter, 'ensure_scheduled' ) );
			remove_action( Submission_Rate_Limiter::CRON_HOOK, array( $limiter, 'cleanup_expired' ) );
		}
	}

	private function make_required_form( string $title ): int {
		return $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","validationRules":[{"id":"d28e1600-ae89-4000-8000-000000000001","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->',
			array(),
			array( 'post_title' => $title )
		);
	}

	private function direct_request( int $form_id, string $name ): WP_REST_Response {
		return $this->dispatch_rest( 'POST', '/pwforms/v1/submissions', array( 'form_id' => $form_id, 'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ), 'values' => array( 'name' => $name ) ) );
	}

	private function seed_identified( string $status, int $modified, string $identity ): int {
		$id = $this->seed_submission( $status, $modified );
		update_post_meta( $id, Meta_Keys::SUBMISSION_CLIENT_ID, $identity );
		return $id;
	}

	private function seed_submission( string $status, int $modified ): int {
		$date = gmdate( 'Y-m-d H:i:s', $modified );
		return (int) self::factory()->post->create(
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

	private function submission_count( string $status ): int {
		return count( get_posts( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'post_status' => $status, 'posts_per_page' => -1, 'fields' => 'ids' ) ) );
	}
}
