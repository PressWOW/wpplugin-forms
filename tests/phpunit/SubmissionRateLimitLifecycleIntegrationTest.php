<?php
/**
 * Completed-submission rate-limit lifecycle tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Plugin;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Render_Generation_Token;
use PressWOW\Forms\Services\Submission_Rate_Limiter;

final class SubmissionRateLimitLifecycleIntegrationTest extends WP_UnitTestCase {

	private const TEST_IP = '203.0.113.140';

	/** @var array<string, mixed> */
	private array $original_server = array();

	public function set_up(): void {
		parent::set_up();
		$this->original_server  = $_SERVER;
		$_SERVER['REMOTE_ADDR'] = self::TEST_IP;
		unset( $_SERVER['HTTP_CF_CONNECTING_IP'], $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_X_REAL_IP'] );
		wp_set_current_user( 0 );
		add_filter( 'pre_wp_mail', '__return_true' );
	}

	public function tear_down(): void {
		$_SERVER = $this->original_server;
		wp_set_current_user( 0 );
		remove_all_filters( 'pre_wp_mail' );
		remove_all_actions( 'pwforms_submission_stored' );
		parent::tear_down();
	}

	public function test_ten_direct_submissions_are_stored_and_the_eleventh_is_silent(): void {
		$first_form    = $this->create_form( 'First form' );
		$second_form   = $this->create_form( 'Second form' );
		$stored        = 0;
		$accepted_data = null;
		add_action(
			'pwforms_submission_stored',
			static function () use ( &$stored ): void {
				++$stored;
			}
		);

		for ( $index = 0; $index < 10; ++$index ) {
			$form_id  = 0 === $index % 2 ? $first_form : $second_form;
			$response = $this->direct_request( $form_id, 'Accepted ' . $index );
			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( true, $response->get_data()['success'] );
			$this->assertArrayNotHasKey( 'spam_detected', $response->get_data() );
			$this->assertArrayNotHasKey( 'submission_id', $response->get_data() );
			$accepted_data ??= $response->get_data();
		}

		$limited = $this->direct_request( $first_form, 'Eleventh' );
		$this->assertSame( 200, $limited->get_status() );
		$this->assertSame( true, $limited->get_data()['success'] );
		$this->assertArrayNotHasKey( 'spam_detected', $limited->get_data() );
		$this->assertArrayNotHasKey( 'submission_id', $limited->get_data() );
		$this->assertSame( $accepted_data, $limited->get_data() );
		$this->assertSame( 10, $stored );
		$this->assertSame( 10, $this->submission_count( 'publish' ) );

		$client_ids = get_posts(
			array(
				'post_type'      => Submission_Post_Type::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);
		foreach ( $client_ids as $submission_id ) {
			$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/D', (string) get_post_meta( (int) $submission_id, Meta_Keys::SUBMISSION_CLIENT_ID, true ) );
		}
	}

	public function test_validation_failures_do_not_consume_capacity_and_old_records_expire(): void {
		$form_id = $this->create_form( 'Validation form' );
		$invalid = $this->direct_request( $form_id, '' );
		$this->assertSame( 400, $invalid->get_status() );
		$this->assertSame( 'pwforms_validation_failed', $invalid->get_data()['code'] );

		for ( $index = 0; $index < 10; ++$index ) {
			$this->assertSame( 200, $this->direct_request( $form_id, 'Accepted ' . $index )->get_status() );
		}
		$this->assertSame( 10, $this->submission_count( 'publish' ) );

		$oldest = (int) get_posts(
			array(
				'post_type'      => Submission_Post_Type::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'order'          => 'ASC',
			)
		)[0];
		$old    = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS - 1 );
		global $wpdb;
		$wpdb->update(
			$wpdb->posts,
			array( 'post_modified_gmt' => $old ),
			array( 'ID' => $oldest ),
			array( '%s' ),
			array( '%d' )
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		clean_post_cache( $oldest );

		$this->assertSame( 200, $this->direct_request( $form_id, 'After expiry' )->get_status() );
		$this->assertSame( 11, $this->submission_count( 'publish' ) );
	}

	public function test_logged_in_users_are_exempt_and_store_no_client_id(): void {
		$form_id = $this->create_form( 'Exemption form' );
		for ( $index = 0; $index < 10; ++$index ) {
			$this->direct_request( $form_id, 'Anonymous ' . $index );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$response = $this->direct_request( $form_id, 'Authenticated' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 11, $this->submission_count( 'publish' ) );
		$latest = (int) get_posts(
			array(
				'post_type'      => Submission_Post_Type::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		)[0];
		$this->assertFalse( metadata_exists( 'post', $latest, Meta_Keys::SUBMISSION_CLIENT_ID ) );
	}

	public function test_draft_identity_changes_on_patch_and_over_limit_completion_deletes_draft(): void {
		$single = $this->create_form( 'Capacity form' );
		for ( $index = 0; $index < 10; ++$index ) {
			$this->direct_request( $single, 'Accepted ' . $index );
		}

		$form_id = $this->create_multi_page_form();
		$created = $this->create_draft( $form_id );
		$this->assertSame( 201, $created->get_status(), 'Draft creation is never rate-limited.' );
		$data = $created->get_data();
		$id   = (int) $data['response_id'];
		$this->assertSame( 1, $this->submission_count( 'draft' ) );
		$initial_id = get_post_meta( $id, Meta_Keys::SUBMISSION_CLIENT_ID, true );

		$_SERVER['HTTP_CF_CONNECTING_IP'] = '203.0.113.141';
		$patched                          = $this->patch_page( $id, (string) $data['token'], 0, array( 'name' => 'Patched' ) );
		$this->assertSame( 200, $patched->get_status() );
		$this->assertNotSame( $initial_id, get_post_meta( $id, Meta_Keys::SUBMISSION_CLIENT_ID, true ) );

		unset( $_SERVER['HTTP_CF_CONNECTING_IP'] );
		$this->patch_page( $id, (string) $data['token'], 1, array( 'email' => 'ada@example.org' ) );
		$completed = $this->complete_response( $id, (string) $data['token'] );
		$this->assertSame( 200, $completed->get_status() );
		$this->assertSame( true, $completed->get_data()['success'] );
		$this->assertArrayNotHasKey( 'spam_detected', $completed->get_data() );
		$this->assertArrayNotHasKey( 'submission_id', $completed->get_data() );
		$this->assertNull( get_post( $id ) );
		$this->assertSame( 10, $this->submission_count( 'publish' ) );
	}

	public function test_allowed_completion_stores_the_current_request_identity(): void {
		$form_id = $this->create_multi_page_form();
		$created = $this->create_draft( $form_id )->get_data();
		$id      = (int) $created['response_id'];
		$token   = (string) $created['token'];
		$this->patch_page( $id, $token, 0, array( 'name' => 'Ada' ) );

		$_SERVER['HTTP_CF_CONNECTING_IP'] = '203.0.113.199';
		$this->patch_page( $id, $token, 1, array( 'email' => 'ada@example.org' ) );
		$response = $this->complete_response( $id, $token );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame(
			hash_hmac( 'sha256', '203.0.113.199', wp_salt( 'auth' ) ),
			get_post_meta( $id, Meta_Keys::SUBMISSION_CLIENT_ID, true )
		);
	}

	public function test_rate_limiter_self_healing_attaches_to_admin_init_and_not_frontend_init(): void {
		$limiter = new Submission_Rate_Limiter();
		$limiter->register_hooks();

		try {
			$this->assertFalse( has_action( 'init', array( $limiter, 'ensure_scheduled' ) ) );
			$this->assertNotFalse( has_action( 'admin_init', array( $limiter, 'ensure_scheduled' ) ) );
			$this->assertNotFalse( has_action( Submission_Rate_Limiter::CRON_HOOK, array( $limiter, 'cleanup_expired' ) ) );
		} finally {
			remove_action( 'admin_init', array( $limiter, 'ensure_scheduled' ) );
			remove_action( Submission_Rate_Limiter::CRON_HOOK, array( $limiter, 'cleanup_expired' ) );
		}
	}

	private function create_form( string $title ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","validationRules":[{"id":"d28e1600-ae89-4000-8000-000000000001","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
					. '<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Submit","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
			)
		);
	}

	private function create_multi_page_form(): int {
		return self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Multi-page limit form',
				'post_content' => '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- /wp:pwforms/page -->'
					. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /--><!-- /wp:pwforms/page -->',
			)
		);
	}

	private function direct_request( int $form_id, string $name ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->generation_token( $form_id ),
				'values'           => array( 'name' => $name ),
			)
		);
		return rest_do_request( $request );
	}

	private function create_draft( int $form_id ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->generation_token( $form_id ),
			)
		);
		return rest_do_request( $request );
	}

	/** @param array<string, mixed> $values */
	private function patch_page( int $id, string $token, int $page, array $values ): WP_REST_Response {
		$request = new WP_REST_Request( 'PATCH', '/pwforms/v1/responses/' . $id );
		$request->set_header( 'X-PWForms-Token', $token );
		$request->set_body_params(
			array(
				'page_index' => $page,
				'values'     => $values,
			)
		);
		return rest_do_request( $request );
	}

	private function complete_response( int $id, string $token ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses/' . $id . '/complete' );
		$request->set_header( 'X-PWForms-Token', $token );
		return rest_do_request( $request );
	}

	private function generation_token( int $form_id ): string {
		$tokens = Plugin::instance()->get_service( 'render_generation' );
		$this->assertInstanceOf( Render_Generation_Token::class, $tokens );
		return $tokens->issue( $form_id );
	}

	private function submission_count( string $status ): int {
		return count(
			get_posts(
				array(
					'post_type'      => Submission_Post_Type::POST_TYPE,
					'post_status'    => $status,
					'posts_per_page' => -1,
					'fields'         => 'ids',
				)
			)
		);
	}
}
