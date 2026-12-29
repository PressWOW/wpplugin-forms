<?php
/**
 * Draft expiry and fail-closed retention integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Draft_Retention;
use PressWOW\Forms\Services\Submission_Rate_Limiter;

/**
 * @covers \PressWOW\Forms\Services\Draft_Retention
 * @covers \PressWOW\Forms\Services\Submission_Service
 * @covers \PressWOW\Forms\REST\Response_Controller
 */
final class ResponseRetentionIntegrationTest extends Integration_Test_Case {

	private const TTL = 604800;

	private function make_form(): int {
		return $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"private_name","label":"Private name"} /--><!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textarea {"fieldKey":"notes","label":"Notes"} /--><!-- /wp:pwforms/page -->',
			array(),
			array( 'post_title' => 'Retention form' )
		);
	}

	/** @return array{response_id:int, token:string} */
	private function create_draft(): array {
		$form_id  = $this->make_form();
		$response = $this->dispatch_rest(
			'POST',
			'/pwforms/v1/responses',
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ),
				'source_url'       => 'https://example.org/private/',
			),
			array( 'User-Agent' => 'Retention test agent' )
		);
		$this->assertSame( 201, $response->get_status() );
		return $response->get_data();
	}

	private function token_request( string $method, int $id, string $token, string $suffix = '' ): WP_REST_Response {
		return $this->dispatch_rest(
			$method,
			'/pwforms/v1/responses/' . $id . $suffix,
			'PATCH' === $method ? array( 'page_index' => 0, 'values' => array( 'private_name' => 'expired write' ) ) : array(),
			array( 'X-PWForms-Token' => $token )
		);
	}

	private function seed_response( string $status, mixed $expires_at, string $marker ): int {
		$id = (int) self::factory()->post->create(
			array(
				'post_type'    => Submission_Post_Type::POST_TYPE,
				'post_status'  => $status,
				'post_title'   => 'Retention seed',
				'post_content' => $marker,
			)
		);
		if ( null !== $expires_at ) {
			update_post_meta( $id, Meta_Keys::EXPIRES_AT, $expires_at );
		}
		update_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, array( 'private' => $marker ) );
		update_post_meta( $id, Meta_Keys::TOKEN, wp_hash( 'seed-token-' . $id ) );
		return $id;
	}

	private function scheduled_hook_count( string $hook ): int {
		$count = 0;
		foreach ( (array) _get_cron_array() as $hooks ) {
			$count += isset( $hooks[ $hook ] ) ? count( $hooks[ $hook ] ) : 0;
		}
		return $count;
	}

	public function test_new_draft_gets_explicit_ttl_and_default_policy_schedules_once(): void {
		$before = time();
		$draft  = $this->create_draft();
		$expiry = (int) get_post_meta( $draft['response_id'], Meta_Keys::EXPIRES_AT, true );
		$this->assertGreaterThanOrEqual( $before + self::TTL, $expiry );
		$this->assertLessThanOrEqual( time() + self::TTL + 2, $expiry );

		$expired   = $this->seed_response( 'draft', time() - 1, 'default-expired' );
		$retention = new Draft_Retention();
		$retention->ensure_scheduled();
		$first = wp_next_scheduled( Draft_Retention::CRON_HOOK );
		$retention->ensure_scheduled();

		$this->assertIsInt( $first );
		$this->assertSame( $first, wp_next_scheduled( Draft_Retention::CRON_HOOK ) );
		$this->assertSame( 1, $retention->cleanup_expired()['deleted'] );
		$this->assertNull( get_post( $expired ) );
	}

	/** @dataProvider fail_closed_expiry_provider */
	public function test_missing_non_positive_and_invalid_expiry_fail_closed_across_guard_preflight_and_cleanup( mixed $raw_expiry ): void {
		$draft = $this->create_draft();
		$id    = $draft['response_id'];
		if ( null === $raw_expiry ) {
			delete_post_meta( $id, Meta_Keys::EXPIRES_AT );
		} else {
			update_post_meta( $id, Meta_Keys::EXPIRES_AT, $raw_expiry );
		}

		$retention = new Draft_Retention();
		$error     = $retention->expiry_error( $id );
		$this->assertWPError( $error );
		$this->assertSame( 'pwforms_expired_response', $error->get_error_code() );
		$this->assertSame( 403, $error->get_error_data()['status'] );

		foreach ( array( array( 'PATCH', '' ), array( 'POST', '/complete' ), array( 'DELETE', '' ) ) as $op ) {
			$response = $this->token_request( $op[0], $id, $draft['token'], $op[1] );
			$this->assertSame( 403, $response->get_status() );
			$this->assertSame( 'pwforms_expired_response', $response->get_data()['code'] ?? '' );
		}

		$inventory = $retention->preflight();
		$this->assertSame( 1, $inventory['expired'] );
		$this->assertSame( 0, $inventory['active'] );

		$report = $retention->cleanup_expired();
		$this->assertSame( 1, $report['deleted'] );
		$this->assertNull( get_post( $id ) );
	}

	/** @return array<string, array{mixed}> */
	public static function fail_closed_expiry_provider(): array {
		return array(
			'missing meta'   => array( null ),
			'zero timestamp' => array( '0' ),
			'negative'       => array( '-5' ),
			'non-numeric'    => array( 'not-a-timestamp' ),
			'past timestamp' => array( 1 ),
		);
	}

	public function test_preflight_is_non_mutating_and_returns_exact_governance_shape(): void {
		$active   = $this->seed_response( 'draft', time() + HOUR_IN_SECONDS, 'active' );
		$expired  = $this->seed_response( 'draft', time() - 1, 'expired' );
		$missing  = $this->seed_response( 'draft', null, 'missing-expiry' );
		$complete = $this->seed_response( 'publish', time() - 1, 'complete' );
		self::factory()->post->create( array( 'post_type' => 'revision', 'post_parent' => $complete, 'post_status' => 'inherit' ) );
		$retention = new Draft_Retention();

		$first  = $retention->preflight();
		$second = $retention->preflight();

		$this->assertSame( $first, $second );
		$this->assertSame(
			array(
				'active'    => 1,
				'expired'   => 2,
				'completed' => 1,
				'revisions' => 1,
				'status'    => 'dry-run',
			),
			$first
		);
		$this->assertArrayNotHasKey( 'quarantined', $first );
		foreach ( array( $active, $expired, $missing, $complete ) as $id ) {
			$this->assertNotNull( get_post( $id ) );
		}
		$this->assertSame( '', get_option( Draft_Retention::LAST_REPORT_OPTION, '' ) );
	}

	public function test_cleanup_is_bounded_resumable_and_sweeps_only_drafts(): void {
		$now       = time();
		$expired_a = $this->seed_response( 'draft', $now - 10, 'expired-a' );
		$expired_b = $this->seed_response( 'draft', $now - 5, 'expired-b' );
		$active    = $this->seed_response( 'draft', $now + 3600, 'active' );
		$complete  = $this->seed_response( 'publish', $now - 20, 'complete' );
		$pending   = $this->seed_response( 'pending', $now - 20, 'pending-untouched' );
		$this->track_filter( 'pwforms_draft_retention_batch_size', static fn(): int => 1 );
		$retention = new Draft_Retention();

		$first = $retention->cleanup_expired();
		$this->assertSame( 1, $first['deleted'] );
		$this->assertSame( 2, $first['inventory']['expired'] );

		$second = $retention->cleanup_expired();
		$this->assertSame( 1, $second['deleted'] );
		$this->assertNull( get_post( $expired_a ) );
		$this->assertNull( get_post( $expired_b ) );
		$this->assertNotNull( get_post( $active ) );
		$this->assertSame( 'publish', get_post_status( $complete ) );
		$this->assertSame( 'pending', get_post_status( $pending ) );
	}

	public function test_disabled_filter_and_global_lock_skip_preflight_queries_and_keep_expiry_enforcement(): void {
		global $wpdb;

		$draft = $this->create_draft();
		$id    = $draft['response_id'];
		update_post_meta( $id, Meta_Keys::EXPIRES_AT, time() - 1 );

		$this->track_filter( 'pwforms_draft_retention_cleanup_enabled', '__return_false' );
		$disabled = $this->count_db_queries( static fn(): array => ( new Draft_Retention() )->cleanup_expired() );
		$this->assertSame( 'disabled', $disabled['result']['status'] );
		$this->assertCount( 0, array_filter( $disabled['queries'], static fn( string $sql ): bool => str_contains( $sql, 'SELECT COUNT(' ) && str_contains( $sql, $wpdb->posts ) ) );
		$this->assertNotNull( get_post( $id ) );
		$this->assertSame( 403, $this->token_request( 'PATCH', $id, $draft['token'] )->get_status() );
		remove_filter( 'pwforms_draft_retention_cleanup_enabled', '__return_false' );

		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock  = Draft_Retention::lock_name();
		try {
			$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock ) ) );
			$locked = $this->count_db_queries( static fn(): array => ( new Draft_Retention() )->cleanup_expired() );
			$this->assertSame( 'locked', $locked['result']['status'] );
			$this->assertCount( 0, array_filter( $locked['queries'], static fn( string $sql ): bool => str_contains( $sql, 'SELECT COUNT(' ) && str_contains( $sql, $wpdb->posts ) ) );
			$this->assertNotNull( get_post( $id ) );
		} finally {
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
			$other->close();
		}
	}

	public function test_expiry_persistence_failure_and_throwing_delete_reconcile_without_usable_token(): void {
		$form_id = $this->make_form();
		$token   = $this->rendered_generation_token( $form_id, 0, '' );
		$block   = static fn( mixed $check, int $id, string $key ): mixed => Meta_Keys::EXPIRES_AT === $key ? false : $check;
		$throw   = static function (): void { throw new RuntimeException( 'Synthetic delete failure.' ); };
		add_filter( 'update_post_metadata', $block, 10, 3 );
		add_action( 'before_delete_post', $throw );
		try {
			$response = $this->dispatch_rest( 'POST', '/pwforms/v1/responses', array( 'form_id' => $form_id, 'generation_token' => $token ) );
		} finally {
			remove_filter( 'update_post_metadata', $block, 10 );
			remove_action( 'before_delete_post', $throw );
		}

		$this->assertSame( 500, $response->get_status() );
		$ids = get_posts( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'post_status' => 'draft', 'fields' => 'ids', 'posts_per_page' => -1 ) );
		$this->assertCount( 1, $ids );
		$this->assertSame( '', get_post_meta( (int) $ids[0], Meta_Keys::TOKEN, true ) );
		$this->assertSame( Draft_Retention::STATE_CREATION_FAILED, get_post_meta( (int) $ids[0], Meta_Keys::RETENTION_STATE, true ) );
		$this->assertSame( 1, ( new Draft_Retention() )->cleanup_expired()['deleted'] );
		$this->assertNull( get_post( (int) $ids[0] ) );
	}

	public function test_lock_name_is_prefix_scoped_and_cron_lifecycle_preserves_records(): void {
		global $wpdb;

		$default_lock = Draft_Retention::lock_name();
		$this->assertLessThanOrEqual( 64, strlen( $default_lock ) );
		$this->assertMatchesRegularExpression( '/^pwforms_dr_[0-9a-f]{40}$/', $default_lock );
		$original_prefix = $wpdb->prefix;
		try {
			$wpdb->prefix = $original_prefix . 'tenant2_';
			$this->assertNotSame( $default_lock, Draft_Retention::lock_name() );
		} finally {
			$wpdb->prefix = $original_prefix;
		}

		$draft     = $this->create_draft();
		$retention = new Draft_Retention();
		$retention->register_hooks();
		try {
			$this->assertFalse( has_action( 'init', array( $retention, 'ensure_scheduled' ) ) );
			$this->assertNotFalse( has_action( 'admin_init', array( $retention, 'ensure_scheduled' ) ) );
			$retention->ensure_scheduled();
			$this->assertIsInt( wp_next_scheduled( Draft_Retention::CRON_HOOK ) );

			pwforms_deactivate( false );
			$this->assertFalse( wp_next_scheduled( Draft_Retention::CRON_HOOK ) );
			$this->assertFalse( wp_next_scheduled( Submission_Rate_Limiter::CRON_HOOK ) );

			$retention->ensure_scheduled();
			if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
				define( 'WP_UNINSTALL_PLUGIN', true );
			}
			require dirname( __DIR__, 2 ) . '/uninstall.php';
			$this->assertFalse( wp_next_scheduled( Draft_Retention::CRON_HOOK ) );
			$this->assertSame( 'draft', get_post_status( $draft['response_id'] ) );
		} finally {
			remove_action( 'admin_init', array( $retention, 'ensure_scheduled' ) );
			remove_action( Draft_Retention::CRON_HOOK, array( $retention, 'cleanup_expired' ) );
		}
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
			wp_clear_scheduled_hook( Draft_Retention::CRON_HOOK );
			wp_clear_scheduled_hook( Submission_Rate_Limiter::CRON_HOOK );
			restore_current_blog();
		}

		Draft_Retention::activate( true );
		Submission_Rate_Limiter::activate( true );
		Draft_Retention::activate( true );
		Submission_Rate_Limiter::activate( true );
		$this->assertSame( $original_blog_id, get_current_blog_id() );
		foreach ( $blog_ids as $blog_id ) {
			switch_to_blog( $blog_id );
			$this->assertSame( 1, $this->scheduled_hook_count( Draft_Retention::CRON_HOOK ) );
			$this->assertSame( 1, $this->scheduled_hook_count( Submission_Rate_Limiter::CRON_HOOK ) );
			restore_current_blog();
		}

		Draft_Retention::deactivate( true );
		Submission_Rate_Limiter::deactivate( true );
		$ephemeral = array();
		foreach ( $blog_ids as $blog_id ) {
			switch_to_blog( $blog_id );
			$this->assertFalse( wp_next_scheduled( Draft_Retention::CRON_HOOK ) );
			$this->assertFalse( wp_next_scheduled( Submission_Rate_Limiter::CRON_HOOK ) );
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', Draft_Retention::CRON_HOOK );
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', Submission_Rate_Limiter::CRON_HOOK );
			$ephemeral[ $blog_id ] = (int) wp_insert_post( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'post_status' => 'publish', 'post_title' => 'Ephemeral' ) );
			update_post_meta( $ephemeral[ $blog_id ], Meta_Keys::SUBMISSION_CLIENT_ID, str_repeat( 'a', 64 ) );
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
			$this->assertInstanceOf( WP_Post::class, get_post( $ephemeral[ $blog_id ] ) );
			$this->assertFalse( metadata_exists( 'post', $ephemeral[ $blog_id ], Meta_Keys::SUBMISSION_CLIENT_ID ) );
			restore_current_blog();
		}
		$this->assertSame( $original_blog_id, get_current_blog_id() );
	}
}
