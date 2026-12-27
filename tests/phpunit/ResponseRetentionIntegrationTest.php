<?php
/**
 * Draft expiry and retention integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Draft_Retention;
use PressWOW\Forms\Services\Submission_Rate_Limiter;

/**
 * @covers \PressWOW\Forms\Services\Draft_Retention
 * @covers \PressWOW\Forms\Services\Response_Service
 * @covers \PressWOW\Forms\REST\Response_Controller
 */
final class ResponseRetentionIntegrationTest extends WP_UnitTestCase {
	use Rendered_Generation;

	private const TTL   = 604800;
	private const GRACE = 604800;

	public function set_up(): void {
		parent::set_up();
		update_option( Draft_Retention::MIGRATION_STARTED_OPTION, time(), false );
	}

	public function tear_down(): void {
		remove_all_filters( 'pwforms_draft_retention_ttl' );
		remove_all_filters( 'pwforms_draft_retention_legacy_grace' );
		remove_all_filters( 'pwforms_draft_retention_batch_size' );
		remove_all_filters( 'pwforms_draft_retention_cleanup_enabled' );
		parent::tear_down();
	}

	private function create_form(): int {
		return (int) self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Retention form',
				'post_content' => '<!-- wp:pwforms/page {"pageIndex":0} -->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"private_name","label":"Private name"} /-->'
					. '<!-- /wp:pwforms/page -->'
					. '<!-- wp:pwforms/page {"pageIndex":1} -->'
					. '<!-- wp:pwforms/textarea {"fieldKey":"notes","label":"Notes"} /-->'
					. '<!-- /wp:pwforms/page -->',
			)
		);
	}

	/** @return array{response_id:int, token:string} */
	private function create_draft(): array {
		$form_id = $this->create_form();
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ),
				'source_url'       => 'https://example.org/private/',
			)
		);
		$request->set_header( 'User-Agent', 'Retention test agent' );
		$response = rest_do_request( $request );
		$this->assertSame( 201, $response->get_status() );

		/** @var array{response_id:int, token:string} $data */
		$data = $response->get_data();
		return $data;
	}

	private function token_request( string $method, int $id, string $token, string $suffix = '' ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/pwforms/v1/responses/' . $id . $suffix );
		$request->set_header( 'X-PWForms-Token', $token );
		if ( 'PATCH' === $method ) {
			$request->set_body_params(
				array(
					'page_index' => 0,
					'values'     => array( 'private_name' => 'expired write' ),
				)
			);
		}

		return rest_do_request( $request );
	}

	private function seed_response( string $status, int $expires_at, string $marker ): int {
		$id = (int) self::factory()->post->create(
			array(
				'post_type'    => Submission_Post_Type::POST_TYPE,
				'post_status'  => $status,
				'post_title'   => 'Retention seed',
				'post_content' => $marker,
			)
		);
		update_post_meta( $id, Meta_Keys::EXPIRES_AT, $expires_at );
		update_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, array( 'private' => $marker ) );
		update_post_meta( $id, Meta_Keys::TOKEN, wp_hash( 'seed-token-' . $id ) );
		update_post_meta( $id, Meta_Keys::SUBMISSION_SOURCE_URL, 'https://example.org/' . $marker );
		update_post_meta( $id, Meta_Keys::USER_AGENT, 'agent-' . $marker );
		update_post_meta( $id, Meta_Keys::IP_HASH, wp_hash( '192.0.2.' . $id ) );
		return $id;
	}

	private function scheduled_cleanup_count(): int {
		$count = 0;
		foreach ( (array) _get_cron_array() as $hooks ) {
			$count += isset( $hooks[ Draft_Retention::CRON_HOOK ] ) ? count( $hooks[ Draft_Retention::CRON_HOOK ] ) : 0;
		}
		return $count;
	}

	private function scheduled_client_id_cleanup_count(): int {
		$count = 0;
		foreach ( (array) _get_cron_array() as $hooks ) {
			$count += isset( $hooks[ Submission_Rate_Limiter::CRON_HOOK ] ) ? count( $hooks[ Submission_Rate_Limiter::CRON_HOOK ] ) : 0;
		}
		return $count;
	}

	public function test_new_draft_has_an_explicit_default_expiry(): void {
		$before = time();
		$draft  = $this->create_draft();
		$expiry = (int) get_post_meta( $draft['response_id'], Meta_Keys::EXPIRES_AT, true );

		$this->assertGreaterThanOrEqual( $before + self::TTL, $expiry );
		$this->assertLessThanOrEqual( time() + self::TTL + 2, $expiry );
	}

	public function test_approved_default_policy_schedules_once_and_allows_deletion(): void {
		$expired   = $this->seed_response( 'draft', time() - 1, 'default-expired' );
		$retention = new Draft_Retention();
		update_post_meta( $expired, Meta_Keys::SUBMISSION_ATTEMPT_ID, '97000000-0000-4000-8000-000000000002' );
		update_post_meta( $expired, Meta_Keys::SUBMISSION_PUBLIC_RESPONSE, array( 'response' => array( 'success' => true ) ) );

		$retention->ensure_scheduled();
		$first = wp_next_scheduled( Draft_Retention::CRON_HOOK );
		$retention->ensure_scheduled();

		$this->assertIsInt( $first );
		$this->assertSame( $first, wp_next_scheduled( Draft_Retention::CRON_HOOK ) );
		$this->assertSame( 1, $retention->cleanup_expired()['deleted'] );
		$this->assertNull( get_post( $expired ) );
		$this->assertSame( '', get_post_meta( $expired, Meta_Keys::SUBMISSION_ATTEMPT_ID, true ) );
		$this->assertSame( '', get_post_meta( $expired, Meta_Keys::SUBMISSION_PUBLIC_RESPONSE, true ) );
	}

	public function test_preflight_is_non_mutating_and_reports_governance_categories_idempotently(): void {
		$active      = $this->seed_response( 'draft', time() + HOUR_IN_SECONDS, 'active-preflight' );
		$expired     = $this->seed_response( 'draft', time() - 1, 'expired-preflight' );
		$quarantined = $this->seed_response( 'draft', time() + HOUR_IN_SECONDS, 'quarantined-preflight' );
		update_post_meta( $quarantined, Meta_Keys::RETENTION_STATE, Draft_Retention::STATE_QUARANTINED );
		$complete = $this->seed_response( 'publish', time() - 1, 'complete-preflight' );
		self::factory()->post->create(
			array(
				'post_type'   => 'revision',
				'post_parent' => $complete,
				'post_status' => 'inherit',
			)
		);
		$retention = new Draft_Retention();

		$first  = $retention->preflight();
		$second = $retention->preflight();

		$this->assertSame( $first, $second );
		$this->assertSame( 'dry-run', $first['status'] );
		$this->assertSame( 2, $first['active'] );
		$this->assertSame( 1, $first['expired'] );
		$this->assertSame( 1, $first['completed'] );
		$this->assertSame( 1, $first['revisions'] );
		$this->assertSame( 1, $first['quarantined'] );
		foreach ( array( $active, $expired, $quarantined, $complete ) as $id ) {
			$this->assertNotNull( get_post( $id ) );
		}
		$this->assertSame( '', get_option( Draft_Retention::LAST_REPORT_OPTION, '' ) );
		$this->assertSame( 0, (int) get_option( Draft_Retention::LEGACY_CURSOR_OPTION, 0 ) );
		$this->assertSame( 0, (int) get_option( Draft_Retention::EXPIRED_CURSOR_OPTION, 0 ) );
	}

	public function test_expired_token_cannot_patch_complete_or_abandon_and_does_not_mutate(): void {
		$draft = $this->create_draft();
		$id    = $draft['response_id'];
		update_post_meta( $id, Meta_Keys::EXPIRES_AT, time() - 1 );

		foreach ( array( array( 'PATCH', '' ), array( 'POST', '/complete' ), array( 'DELETE', '' ) ) as $operation ) {
			$response = $this->token_request( $operation[0], $id, $draft['token'], $operation[1] );
			$this->assertSame( 403, $response->get_status() );
			$this->assertSame( 'pwforms_expired_response', $response->get_data()['code'] ?? '' );
		}

		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( array(), get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
	}

	public function test_cleanup_is_bounded_resumable_and_never_deletes_completed_submissions(): void {
		$now       = time();
		$expired_a = $this->seed_response( 'draft', $now - 10, 'expired-a' );
		$expired_b = $this->seed_response( 'draft', $now - 5, 'expired-b' );
		$active    = $this->seed_response( 'draft', $now + 3600, 'active' );
		$complete  = $this->seed_response( 'publish', $now - 20, 'complete' );
		add_filter( 'pwforms_draft_retention_batch_size', static fn(): int => 1 );
		$retention = new Draft_Retention();

		$first = $retention->cleanup_expired();
		$this->assertSame( 1, $first['deleted'] );
		$this->assertSame( 2, $first['inventory']['expired'] );
		$this->assertSame( 1, count( array_filter( array( get_post( $expired_a ), get_post( $expired_b ) ) ) ) );

		$second = $retention->cleanup_expired();
		$this->assertSame( 1, $second['deleted'] );
		$this->assertNull( get_post( $expired_a ) );
		$this->assertNull( get_post( $expired_b ) );
		$this->assertNotNull( get_post( $active ) );
		$this->assertSame( 'publish', get_post_status( $complete ) );
		$this->assertSame( array( 'private' => 'complete' ), get_post_meta( $complete, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
	}

	public function test_legacy_records_backfill_from_started_at_and_uncertain_records_are_quarantined_for_grace(): void {
		$migration_started = time();
		update_option( Draft_Retention::MIGRATION_STARTED_OPTION, $migration_started, false );
		$known = $this->seed_response( 'draft', 0, 'known-legacy' );
		delete_post_meta( $known, Meta_Keys::EXPIRES_AT );
		update_post_meta( $known, Meta_Keys::STARTED_AT, gmdate( 'Y-m-d H:i:s', $migration_started - ( 30 * DAY_IN_SECONDS ) ) );
		$uncertain = $this->seed_response( 'draft', 0, 'uncertain-legacy' );
		delete_post_meta( $uncertain, Meta_Keys::EXPIRES_AT );
		delete_post_meta( $uncertain, Meta_Keys::STARTED_AT );
		$retention = new Draft_Retention();

		$report = $retention->cleanup_expired();

		$this->assertSame( 2, $report['migrated'] );
		$this->assertSame( 1, $report['quarantined'] );
		$this->assertSame( $migration_started + self::GRACE, (int) get_post_meta( $known, Meta_Keys::EXPIRES_AT, true ) );
		$this->assertSame( $migration_started + self::GRACE, (int) get_post_meta( $uncertain, Meta_Keys::EXPIRES_AT, true ) );
		$this->assertSame( Draft_Retention::STATE_QUARANTINED, get_post_meta( $uncertain, Meta_Keys::RETENTION_STATE, true ) );
		$this->assertSame( '', get_post_meta( $known, Meta_Keys::RETENTION_STATE, true ) );
		$this->assertNotNull( get_post( $known ) );
		$this->assertNotNull( get_post( $uncertain ) );
	}

	public function test_cleanup_can_be_explicitly_paused_without_removing_expiry_enforcement(): void {
		$draft = $this->create_draft();
		$id    = $draft['response_id'];
		update_post_meta( $id, Meta_Keys::EXPIRES_AT, time() - 1 );
		add_filter( 'pwforms_draft_retention_cleanup_enabled', '__return_false' );

		$report = ( new Draft_Retention() )->cleanup_expired();

		$this->assertSame( 'disabled', $report['status'] );
		$this->assertNotNull( get_post( $id ) );
		$this->assertSame( 403, $this->token_request( 'PATCH', $id, $draft['token'] )->get_status() );
	}

	public function test_cron_lifecycle_is_scheduled_and_unscheduled_without_deleting_records(): void {
		$draft = $this->create_draft();
		wp_clear_scheduled_hook( Draft_Retention::CRON_HOOK );
		$retention = new Draft_Retention();

		$retention->ensure_scheduled();
		$this->assertIsInt( wp_next_scheduled( Draft_Retention::CRON_HOOK ) );
		Draft_Retention::deactivate();

		$this->assertFalse( wp_next_scheduled( Draft_Retention::CRON_HOOK ) );
		$retention->ensure_scheduled();
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', true );
		}
		require dirname( __DIR__, 2 ) . '/uninstall.php';
		$this->assertFalse( wp_next_scheduled( Draft_Retention::CRON_HOOK ) );
		$this->assertSame( 'draft', get_post_status( $draft['response_id'] ) );
	}

	public function test_expiry_persistence_failure_fails_closed_without_leaving_a_draft(): void {
		$form_id      = $this->create_form();
		$token        = $this->rendered_generation_token( $form_id, 0, '' );
		$block_expiry = static function ( mixed $check, int $object_id, string $meta_key ): mixed {
				unset( $object_id );
				return Meta_Keys::EXPIRES_AT === $meta_key ? false : $check;
		};
		add_filter( 'update_post_metadata', $block_expiry, 10, 3 );
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $token,
			)
		);

		$response = rest_do_request( $request );
		remove_filter( 'update_post_metadata', $block_expiry, 10 );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame(
			array(),
			get_posts(
				array(
					'post_type'      => Submission_Post_Type::POST_TYPE,
					'post_status'    => 'draft',
					'fields'         => 'ids',
					'posts_per_page' => -1,
				)
			)
		);
	}

	public function test_poison_legacy_record_does_not_starve_later_records_and_is_retried_after_wrap(): void {
		$poison = $this->seed_response( 'draft', 0, 'legacy-poison' );
		$later  = $this->seed_response( 'draft', 0, 'legacy-later' );
		delete_post_meta( $poison, Meta_Keys::EXPIRES_AT );
		delete_post_meta( $later, Meta_Keys::EXPIRES_AT );
		$block_poison = static function ( mixed $check, int $object_id, string $meta_key ) use ( $poison ): mixed {
			return $poison === $object_id && Meta_Keys::EXPIRES_AT === $meta_key ? false : $check;
		};
		add_filter( 'update_post_metadata', $block_poison, 10, 3 );
		add_filter( 'pwforms_draft_retention_batch_size', static fn(): int => 1 );
		$retention = new Draft_Retention();

		$this->assertSame( 1, $retention->cleanup_expired()['skipped'] );
		$this->assertSame( 1, $retention->cleanup_expired()['migrated'] );
		$this->assertSame( '', get_post_meta( $poison, Meta_Keys::EXPIRES_AT, true ) );
		$this->assertGreaterThan( time(), (int) get_post_meta( $later, Meta_Keys::EXPIRES_AT, true ) );

		remove_filter( 'update_post_metadata', $block_poison, 10 );
		$this->assertSame( 0, $retention->cleanup_expired()['migrated'], 'An exhausted scan wraps its durable cursor.' );
		$this->assertSame( 1, $retention->cleanup_expired()['migrated'], 'The poison record remains retryable after wrap.' );
		$this->assertGreaterThan( time(), (int) get_post_meta( $poison, Meta_Keys::EXPIRES_AT, true ) );
	}

	public function test_negative_and_nonnumeric_expiry_values_are_migrated_then_deleted(): void {
		$migration_started = time() - ( 8 * DAY_IN_SECONDS );
		update_option( Draft_Retention::MIGRATION_STARTED_OPTION, $migration_started, false );
		$negative   = $this->seed_response( 'draft', 1, 'negative-expiry' );
		$nonnumeric = $this->seed_response( 'draft', 1, 'nonnumeric-expiry' );
		update_post_meta( $negative, Meta_Keys::EXPIRES_AT, '-5' );
		update_post_meta( $nonnumeric, Meta_Keys::EXPIRES_AT, 'not-a-timestamp' );
		$started = gmdate( 'Y-m-d H:i:s', time() - ( 30 * DAY_IN_SECONDS ) );
		update_post_meta( $negative, Meta_Keys::STARTED_AT, $started );
		update_post_meta( $nonnumeric, Meta_Keys::STARTED_AT, $started );

		$report = ( new Draft_Retention() )->cleanup_expired();

		$this->assertSame( 2, $report['migrated'] );
		$this->assertSame( 2, $report['deleted'] );
		$this->assertNull( get_post( $negative ) );
		$this->assertNull( get_post( $nonnumeric ) );
	}

	public function test_global_cleanup_lock_contention_returns_without_scanning(): void {
		$expired = $this->seed_response( 'draft', time() - 1, 'globally-locked' );
		$other   = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock    = Draft_Retention::lock_name();
		try {
			$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock ) ) );

			$report = ( new Draft_Retention() )->cleanup_expired();

			$this->assertSame( 'locked', $report['status'] );
			$this->assertNotNull( get_post( $expired ) );
		} finally {
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
			$other->close();
		}
	}

	public function test_throwing_creation_delete_hook_reconciles_to_absence_or_tokenless_quarantine(): void {
		$form_id      = $this->create_form();
		$token        = $this->rendered_generation_token( $form_id, 0, '' );
		$block_expiry = static function ( mixed $check, int $object_id, string $meta_key ): mixed {
			unset( $object_id );
			return Meta_Keys::EXPIRES_AT === $meta_key ? false : $check;
		};
		$throw_delete = static function (): void {
			throw new RuntimeException( 'Synthetic creation cleanup failure.' );
		};
		add_filter( 'update_post_metadata', $block_expiry, 10, 3 );
		add_action( 'before_delete_post', $throw_delete );
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $token,
			)
		);

		$response = rest_do_request( $request );
		remove_filter( 'update_post_metadata', $block_expiry, 10 );
		remove_action( 'before_delete_post', $throw_delete );

		$this->assertSame( 500, $response->get_status() );
		$ids = get_posts(
			array(
				'post_type'      => Submission_Post_Type::POST_TYPE,
				'post_status'    => 'draft',
				'fields'         => 'ids',
				'posts_per_page' => -1,
			)
		);
		if ( array() === $ids ) {
			$this->assertSame( array(), $ids, 'Authoritative fallback deletion removed the never-returned draft.' );
			return;
		}

		$this->assertCount( 1, $ids );
		$response_id = (int) $ids[0];
		$this->assertSame( '', get_post_meta( $response_id, Meta_Keys::TOKEN, true ) );
		$this->assertSame( Draft_Retention::STATE_CREATION_FAILED, get_post_meta( $response_id, Meta_Keys::RETENTION_STATE, true ) );
		update_post_meta( $response_id, Meta_Keys::EXPIRES_AT, time() - 1 );
		$this->assertSame( 1, ( new Draft_Retention() )->cleanup_expired()['deleted'] );
		$this->assertNull( get_post( $response_id ) );
	}

	public function test_network_lifecycle_initializes_and_clears_every_site_once(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite-only lifecycle contract.' );
		}
		$original_blog_id = get_current_blog_id();
		$second_blog_id   = (int) self::factory()->blog->create();
		$blog_ids         = array( $original_blog_id, $second_blog_id );
		foreach ( $blog_ids as $blog_id ) {
			switch_to_blog( $blog_id );
			delete_option( Draft_Retention::MIGRATION_STARTED_OPTION );
			wp_clear_scheduled_hook( Draft_Retention::CRON_HOOK );
			wp_clear_scheduled_hook( Submission_Rate_Limiter::CRON_HOOK );
			restore_current_blog();
		}

		Draft_Retention::activate( true );
		Submission_Rate_Limiter::activate( true );
		$this->assertSame( $original_blog_id, get_current_blog_id() );
		$started = array();
		foreach ( $blog_ids as $blog_id ) {
			switch_to_blog( $blog_id );
			$started[ $blog_id ] = (int) get_option( Draft_Retention::MIGRATION_STARTED_OPTION, 0 );
			$this->assertGreaterThan( 0, $started[ $blog_id ] );
			$this->assertSame( 1, $this->scheduled_cleanup_count() );
			$this->assertSame( 1, $this->scheduled_client_id_cleanup_count() );
			restore_current_blog();
		}
		Draft_Retention::activate( true );
		Submission_Rate_Limiter::activate( true );
		foreach ( $blog_ids as $blog_id ) {
			switch_to_blog( $blog_id );
			$this->assertSame( $started[ $blog_id ], (int) get_option( Draft_Retention::MIGRATION_STARTED_OPTION, 0 ) );
			$this->assertSame( 1, $this->scheduled_cleanup_count() );
			$this->assertSame( 1, $this->scheduled_client_id_cleanup_count() );
			restore_current_blog();
		}
		$this->assertSame( $original_blog_id, get_current_blog_id() );

		Draft_Retention::deactivate( true );
		Submission_Rate_Limiter::deactivate( true );
		$ephemeral_submissions = array();
		foreach ( $blog_ids as $blog_id ) {
			switch_to_blog( $blog_id );
			$this->assertFalse( wp_next_scheduled( Draft_Retention::CRON_HOOK ) );
			$this->assertFalse( wp_next_scheduled( Submission_Rate_Limiter::CRON_HOOK ) );
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', Draft_Retention::CRON_HOOK );
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', Submission_Rate_Limiter::CRON_HOOK );
			$ephemeral_submissions[ $blog_id ] = wp_insert_post(
				array(
					'post_type'   => Submission_Post_Type::POST_TYPE,
					'post_status' => 'publish',
					'post_title'  => 'Ephemeral client identifier',
				)
			);
			update_post_meta( (int) $ephemeral_submissions[ $blog_id ], Meta_Keys::SUBMISSION_CLIENT_ID, str_repeat( 'a', 64 ) );
			restore_current_blog();
		}

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', true );
		}
		require dirname( __DIR__, 2 ) . '/uninstall.php';
		foreach ( $blog_ids as $blog_id ) {
			switch_to_blog( $blog_id );
			$this->assertFalse( wp_next_scheduled( Draft_Retention::CRON_HOOK ) );
			$this->assertFalse( wp_next_scheduled( Submission_Rate_Limiter::CRON_HOOK ) );
			$this->assertInstanceOf( WP_Post::class, get_post( (int) $ephemeral_submissions[ $blog_id ] ) );
			$this->assertFalse( metadata_exists( 'post', (int) $ephemeral_submissions[ $blog_id ], Meta_Keys::SUBMISSION_CLIENT_ID ) );
			restore_current_blog();
		}
		$this->assertSame( $original_blog_id, get_current_blog_id() );
	}

	public function test_valid_post_date_gmt_is_the_legacy_fallback_but_zero_date_is_quarantined(): void {
		$migration_started = time();
		update_option( Draft_Retention::MIGRATION_STARTED_OPTION, $migration_started, false );
		$known     = $this->seed_response( 'draft', 1, 'gmt-fallback' );
		$zero      = $this->seed_response( 'draft', 1, 'gmt-zero' );
		$malformed = $this->seed_response( 'draft', 1, 'gmt-malformed' );
		delete_post_meta( $known, Meta_Keys::EXPIRES_AT );
		delete_post_meta( $known, Meta_Keys::STARTED_AT );
		delete_post_meta( $zero, Meta_Keys::EXPIRES_AT );
		delete_post_meta( $zero, Meta_Keys::STARTED_AT );
		delete_post_meta( $malformed, Meta_Keys::EXPIRES_AT );
		delete_post_meta( $malformed, Meta_Keys::STARTED_AT );
		global $wpdb;
		$known_started = time() - ( 30 * DAY_IN_SECONDS );
		$wpdb->update( $wpdb->posts, array( 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $known_started ) ), array( 'ID' => $known ) );
		$wpdb->update( $wpdb->posts, array( 'post_date_gmt' => '0000-00-00 00:00:00' ), array( 'ID' => $zero ) );
		$wpdb->update( $wpdb->posts, array( 'post_date_gmt' => 'not-a-date' ), array( 'ID' => $malformed ) );
		clean_post_cache( $known );
		clean_post_cache( $zero );
		clean_post_cache( $malformed );

		( new Draft_Retention() )->cleanup_expired();

		$this->assertSame( '', get_post_meta( $known, Meta_Keys::RETENTION_STATE, true ) );
		$this->assertSame( $migration_started + self::GRACE, (int) get_post_meta( $known, Meta_Keys::EXPIRES_AT, true ) );
		$this->assertSame( Draft_Retention::STATE_QUARANTINED, get_post_meta( $zero, Meta_Keys::RETENTION_STATE, true ) );
		$this->assertSame( Draft_Retention::STATE_QUARANTINED, get_post_meta( $malformed, Meta_Keys::RETENTION_STATE, true ) );
	}

	/** @dataProvider strict_timestamp_provider */
	public function test_primary_and_gmt_fallback_require_exact_calendar_timestamps( string $date, bool $valid ): void {
		$previous_timezone = (string) get_option( 'timezone_string', '' );
		update_option( 'timezone_string', 'Europe/Zurich' );
		$retention = new Draft_Retention();

		try {
			foreach ( array( 'primary', 'gmt' ) as $source ) {
				$response_id = $this->seed_response( 'draft', 1, 'strict-' . $source . '-' . md5( $date ) );
				delete_post_meta( $response_id, Meta_Keys::EXPIRES_AT );
				if ( 'primary' === $source ) {
					update_post_meta( $response_id, Meta_Keys::STARTED_AT, $date );
				} else {
					delete_post_meta( $response_id, Meta_Keys::STARTED_AT );
				}

				$post = get_post( $response_id );
				$this->assertInstanceOf( WP_Post::class, $post );
				$post->post_date_gmt = 'gmt' === $source ? $date : 'not-a-timestamp';
				wp_cache_set( $response_id, $post, 'posts' );

				$expires_at = $retention->ensure_expiry( $response_id );
				if ( ! $valid ) {
					$this->assertSame( Draft_Retention::STATE_QUARANTINED, get_post_meta( $response_id, Meta_Keys::RETENTION_STATE, true ), $source . ': ' . $date );
					continue;
				}

				$timezone = new DateTimeZone( 'gmt' === $source ? 'UTC' : 'Europe/Zurich' );
				$started  = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $date, $timezone );
				$this->assertInstanceOf( DateTimeImmutable::class, $started );
				$this->assertSame( $started->getTimestamp() + self::TTL, $expires_at, $source . ': ' . $date );
				$this->assertSame( '', get_post_meta( $response_id, Meta_Keys::RETENTION_STATE, true ) );
			}
		} finally {
			update_option( 'timezone_string', $previous_timezone );
		}
	}

	/** @return array<string, array{string, bool}> */
	public static function strict_timestamp_provider(): array {
		return array(
			'valid leap day'       => array( '2028-02-29 12:34:56', true ),
			'non-leap day'         => array( '2026-02-29 12:34:56', false ),
			'impossible day'       => array( '2026-02-31 12:34:56', false ),
			'month overflow'       => array( '2026-13-01 12:34:56', false ),
			'day overflow'         => array( '2026-01-32 12:34:56', false ),
			'arbitrary expression' => array( 'next Thursday', false ),
		);
	}

	public function test_lock_name_is_bounded_and_scoped_to_database_and_table_prefix(): void {
		global $wpdb;

		$default_lock = Draft_Retention::lock_name();
		$this->assertLessThanOrEqual( 64, strlen( $default_lock ) );
		$this->assertMatchesRegularExpression( '/^pwforms_dr_[0-9a-f]{40}$/', $default_lock );

		$original_prefix = $wpdb->prefix;
		try {
			$wpdb->prefix = $original_prefix . 'tenant2_';
			$other_lock   = Draft_Retention::lock_name();
			$this->assertLessThanOrEqual( 64, strlen( $other_lock ) );
			$this->assertNotSame( $default_lock, $other_lock );
		} finally {
			$wpdb->prefix = $original_prefix;
		}
	}

	public function test_cleanup_skips_preflight_queries_when_disabled_or_locked(): void {
		global $wpdb;

		$preflight_queries = 0;
		$query_counter     = static function ( string $sql ) use ( &$preflight_queries, $wpdb ): string {
			if ( str_contains( $sql, 'SELECT COUNT(' ) && str_contains( $sql, $wpdb->posts ) ) {
				++$preflight_queries;
			}
			return $sql;
		};
		add_filter( 'query', $query_counter );

		try {
			add_filter( 'pwforms_draft_retention_cleanup_enabled', '__return_false' );
			$disabled_report = ( new Draft_Retention() )->cleanup_expired();
			$this->assertSame( 'disabled', $disabled_report['status'] );
			$this->assertSame( 0, $preflight_queries, 'Disabled retention cleanup must not run preflight COUNT queries.' );
			remove_filter( 'pwforms_draft_retention_cleanup_enabled', '__return_false' );

			$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
			$lock  = Draft_Retention::lock_name();
			try {
				$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock ) ) );
				$locked_report = ( new Draft_Retention() )->cleanup_expired();
				$this->assertSame( 'locked', $locked_report['status'] );
				$this->assertSame( 0, $preflight_queries, 'Contended lock must skip preflight COUNT queries before acquiring the lock.' );
			} finally {
				$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
				$other->close();
			}
		} finally {
			remove_filter( 'query', $query_counter );
			remove_filter( 'pwforms_draft_retention_cleanup_enabled', '__return_false' );
		}
	}

	public function test_cron_self_healing_and_deactivation_cleanup(): void {
		$retention = new Draft_Retention();
		$retention->register_hooks();
		try {
			$this->assertFalse( has_action( 'init', array( $retention, 'ensure_scheduled' ) ) );
			$this->assertNotFalse( has_action( 'admin_init', array( $retention, 'ensure_scheduled' ) ) );
			$this->assertNotFalse( has_action( Draft_Retention::CRON_HOOK, array( $retention, 'cleanup_expired' ) ) );
			$this->assertFalse( has_action( 'init', 'pwforms_maybe_enable_akismet' ) );
			$this->assertSame( 25, has_action( 'admin_init', 'pwforms_maybe_enable_akismet' ) );

			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', Draft_Retention::CRON_HOOK );
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', Submission_Rate_Limiter::CRON_HOOK );
			pwforms_deactivate( false );
			$this->assertFalse( wp_next_scheduled( Draft_Retention::CRON_HOOK ) );
			$this->assertFalse( wp_next_scheduled( Submission_Rate_Limiter::CRON_HOOK ) );
		} finally {
			remove_action( 'admin_init', array( $retention, 'ensure_scheduled' ) );
			remove_action( Draft_Retention::CRON_HOOK, array( $retention, 'cleanup_expired' ) );
		}
	}
}
