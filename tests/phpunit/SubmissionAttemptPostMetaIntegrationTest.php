<?php
/**
 * WordPress-native submission attempt replay behavior.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Plugin;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Render_Generation_Token;

final class SubmissionAttemptPostMetaIntegrationTest extends WP_UnitTestCase {

	private const ATTEMPT_ID = '12345678-1234-4abc-8def-1234567890ab';

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter( 'pre_wp_mail', '__return_true' );
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_wp_mail' );
		remove_all_actions( 'pwforms_submission_stored' );
		remove_all_actions( 'pwforms_submission_attempt_diagnostic' );
		parent::tear_down();
	}

	public function test_direct_retry_reuses_submission_post_result_and_protected_meta(): void {
		$form_id = $this->create_single_page_form();
		$stored  = 0;
		add_action( 'pwforms_submission_stored', static function () use ( &$stored ): void { ++$stored; } );

		$first  = $this->submit( $form_id, self::ATTEMPT_ID, array( 'name' => 'Ada' ) );
		$second = $this->submit( $form_id, self::ATTEMPT_ID, array( 'name' => 'Ada' ) );

		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( $first->get_data(), $second->get_data() );
		$this->assertSame( 1, $stored );
		$ids = $this->submission_ids();
		$this->assertCount( 1, $ids );
		$this->assertSame( self::ATTEMPT_ID, get_post_meta( $ids[0], Meta_Keys::SUBMISSION_ATTEMPT_ID, true ) );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', (string) get_post_meta( $ids[0], Meta_Keys::SUBMISSION_PAYLOAD_HASH, true ) );
		$this->assertSame( 'completed', get_post_meta( $ids[0], Meta_Keys::SUBMISSION_LIFECYCLE_STATE, true ) );
		$this->assertNotEmpty( get_post_meta( $ids[0], Meta_Keys::SUBMISSION_ACTION_RESULTS, true ) );
		$this->assertNotEmpty( get_post_meta( $ids[0], Meta_Keys::SUBMISSION_PUBLIC_RESPONSE, true ) );
	}

	public function test_changed_payload_for_same_attempt_returns_typed_conflict(): void {
		$form_id = $this->create_single_page_form();
		$this->assertSame( 200, $this->submit( $form_id, self::ATTEMPT_ID, array( 'name' => 'Ada' ) )->get_status() );

		$conflict = $this->submit( $form_id, self::ATTEMPT_ID, array( 'name' => 'Grace' ) );
		$this->assertSame( 409, $conflict->get_status() );
		$this->assertSame( 'pwforms_attempt_payload_conflict', $conflict->get_data()['code'] );
		$this->assertCount( 1, $this->submission_ids() );
	}

	public function test_direct_retry_compares_the_normalized_canonical_payload(): void {
		$form_id = $this->create_single_page_form();
		$first   = $this->submit( $form_id, self::ATTEMPT_ID, array( 'name' => '<b>Ada</b>' ) );
		$retry   = $this->submit( $form_id, self::ATTEMPT_ID, array( 'name' => '<b>Ada</b>' ) );

		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( $first->get_data(), $retry->get_data() );
		$this->assertCount( 1, $this->submission_ids() );
	}

	public function test_combined_response_retry_rejects_changed_payload(): void {
		$form_id = $this->create_single_page_form();
		$first   = $this->complete_single_page_response( $form_id, self::ATTEMPT_ID, array( 'name' => 'Ada' ) );
		$changed = $this->complete_single_page_response( $form_id, self::ATTEMPT_ID, array( 'name' => 'Grace' ) );

		$this->assertSame( 200, $first->get_status(), wp_json_encode( $first->get_data() ) );
		$this->assertSame( 409, $changed->get_status() );
		$this->assertSame( 'pwforms_attempt_payload_conflict', $changed->get_data()['code'] );
		$this->assertCount( 1, $this->submission_ids() );
	}

	public function test_combined_response_replays_frozen_result_after_form_edit(): void {
		$form_id    = $this->create_single_page_form();
		$generation = $this->generation_token( $form_id );
		$first      = $this->complete_single_page_response( $form_id, self::ATTEMPT_ID, array( 'name' => 'Ada' ), $generation );
		wp_update_post(
			array(
				'ID'           => $form_id,
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"changed","label":"Changed"} /-->',
			)
		);
		$retry = $this->complete_single_page_response( $form_id, self::ATTEMPT_ID, array( 'name' => 'Ada' ), $generation );

		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( $first->get_data(), $retry->get_data() );
		$this->assertCount( 1, $this->submission_ids() );
	}

	public function test_terminal_attempt_scrubs_frozen_action_settings(): void {
		$form_id = $this->create_single_page_form();
		$result  = $this->submit( $form_id, self::ATTEMPT_ID, array( 'name' => 'Ada' ) );
		$this->assertSame( 200, $result->get_status() );
		$submission_id = $this->submission_ids()[0];

		$this->assertFalse( metadata_exists( 'post', $submission_id, Meta_Keys::EFFECTIVE_SETTINGS ) );
		$this->assertFalse( metadata_exists( 'post', $submission_id, Meta_Keys::EFFECTIVE_SETTINGS_VERSION ) );
	}

	public function test_trashed_attempt_remains_authoritative_until_permanent_deletion(): void {
		$form_id = $this->create_single_page_form();
		$this->assertSame( 200, $this->submit( $form_id, self::ATTEMPT_ID, array( 'name' => 'Ada' ) )->get_status() );
		$submission_id = $this->submission_ids()[0];
		$this->assertInstanceOf( WP_Post::class, wp_trash_post( $submission_id ) );

		$retry = $this->submit( $form_id, self::ATTEMPT_ID, array( 'name' => 'Ada' ) );
		$this->assertSame( 409, $retry->get_status() );
		$this->assertSame( 'pwforms_attempt_inconsistent', $retry->get_data()['code'] );
		$this->assertSame( $submission_id, (int) $this->submission_ids( true )[0] );
	}

	public function test_legacy_requests_without_attempt_id_remain_one_shot(): void {
		$form_id = $this->create_single_page_form();
		$this->assertSame( 200, $this->submit( $form_id, '', array( 'name' => 'Ada' ) )->get_status() );
		$this->assertSame( 200, $this->submit( $form_id, '', array( 'name' => 'Ada' ) )->get_status() );
		$this->assertCount( 2, $this->submission_ids() );
		foreach ( $this->submission_ids() as $submission_id ) {
			$this->assertFalse( metadata_exists( 'post', $submission_id, Meta_Keys::SUBMISSION_ATTEMPT_ID ) );
		}
	}

	public function test_attempt_hash_never_persists_plaintext_sensitive_values(): void {
		$secret  = 'not-in-postmeta-7M!';
		$form_id = (int) self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Sensitive attempt',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password"} /-->',
			)
		);
		$result = $this->submit( $form_id, self::ATTEMPT_ID, array( 'name' => 'Ada' ), array( 'password' => $secret ) );
		$this->assertSame( 200, $result->get_status(), wp_json_encode( $result->get_data() ) );
		$submission_id = $this->submission_ids()[0];
		$this->assertStringNotContainsString( $secret, serialize( get_post_meta( $submission_id ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Negative persistence assertion over test-owned metadata.
	}

	public function test_multi_page_create_and_completion_retry_reuse_one_submission(): void {
		$form_id = $this->create_two_page_form();
		$first   = $this->create_draft( $form_id, self::ATTEMPT_ID );
		$retry   = $this->create_draft( $form_id, self::ATTEMPT_ID );
		$this->assertSame( 201, $first->get_status() );
		$this->assertSame( $first->get_data(), $retry->get_data() );

		$data = $first->get_data();
		$this->assertSame( 200, $this->patch( (int) $data['response_id'], (string) $data['token'], 0, array( 'name' => 'Ada' ) )->get_status() );
		$this->assertSame( 200, $this->patch( (int) $data['response_id'], (string) $data['token'], 1, array( 'message' => 'Hello' ) )->get_status() );
		$completed = $this->complete( (int) $data['response_id'], (string) $data['token'] );
		$replayed  = $this->complete( (int) $data['response_id'], (string) $data['token'] );
		$this->assertSame( 200, $completed->get_status(), wp_json_encode( $completed->get_data() ) );
		$this->assertSame( $completed->get_data(), $replayed->get_data() );
		$this->assertCount( 1, $this->submission_ids() );
		$this->assertSame( 'publish', get_post_status( (int) $data['response_id'] ) );
	}

	public function test_multi_page_completion_rejects_changed_sensitive_retry(): void {
		$form_id = $this->create_two_page_password_form();
		$draft   = $this->create_draft( $form_id, self::ATTEMPT_ID )->get_data();
		$this->assertSame( 200, $this->patch( (int) $draft['response_id'], (string) $draft['token'], 0, array( 'name' => 'Ada' ) )->get_status() );
		$this->assertSame( 200, $this->patch( (int) $draft['response_id'], (string) $draft['token'], 1, array() )->get_status() );

		$first = $this->complete( (int) $draft['response_id'], (string) $draft['token'], array( 'password' => 'first-secret' ) );
		$same  = $this->complete( (int) $draft['response_id'], (string) $draft['token'], array( 'password' => 'first-secret' ) );
		$other = $this->complete( (int) $draft['response_id'], (string) $draft['token'], array( 'password' => 'changed-secret' ) );

		$this->assertSame( 200, $first->get_status(), wp_json_encode( $first->get_data() ) );
		$this->assertSame( $first->get_data(), $same->get_data() );
		$this->assertSame( 409, $other->get_status() );
		$this->assertSame( 'pwforms_attempt_payload_conflict', $other->get_data()['code'] );
	}

	public function test_duplicate_attempt_matches_fail_closed_with_bounded_diagnostic(): void {
		$form_id = $this->create_single_page_form();
		$this->assertSame( 200, $this->submit( $form_id, self::ATTEMPT_ID, array( 'name' => 'Ada' ) )->get_status() );
		$original = $this->submission_ids()[0];
		$duplicate = self::factory()->post->create(
			array(
				'post_type'   => Submission_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		foreach ( array( Meta_Keys::SUBMISSION_ATTEMPT_ID, Meta_Keys::SUBMISSION_PAYLOAD_HASH, Meta_Keys::SUBMISSION_FORM_ID, Meta_Keys::SUBMISSION_SOURCE_ID, Meta_Keys::SUBMISSION_EMBED_ID ) as $meta_key ) {
			update_post_meta( $duplicate, $meta_key, get_post_meta( $original, $meta_key, true ) );
		}
		$diagnostics = array();
		add_action( 'pwforms_submission_attempt_diagnostic', static function ( array $diagnostic ) use ( &$diagnostics ): void { $diagnostics[] = $diagnostic; } );

		$result = $this->submit( $form_id, self::ATTEMPT_ID, array( 'name' => 'Ada' ) );
		$this->assertSame( 409, $result->get_status() );
		$this->assertSame( 'pwforms_attempt_inconsistent', $result->get_data()['code'] );
		$this->assertCount( 1, $diagnostics );
		$this->assertSame( 'duplicate', $diagnostics[0]['reason'] );
		$this->assertSame( '12345678', $diagnostics[0]['attempt_prefix'] );
		$this->assertCount( 2, $diagnostics[0]['submission_ids'] );
	}

	private function create_single_page_form(): int {
		return (int) self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Attempt form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			)
		);
	}

	private function create_two_page_form(): int {
		return (int) self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Attempt pages',
				'post_content' => '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- /wp:pwforms/page --><!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /--><!-- /wp:pwforms/page -->',
			)
		);
	}

	private function create_two_page_password_form(): int {
		return (int) self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Attempt password pages',
				'post_content' => '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- /wp:pwforms/page --><!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password"} /--><!-- /wp:pwforms/page -->',
			)
		);
	}

	private function generation_token( int $form_id ): string {
		$tokens = Plugin::instance()->get_service( 'render_generation' );
		$this->assertInstanceOf( Render_Generation_Token::class, $tokens );
		return $tokens->issue( $form_id );
	}

	private function submit( int $form_id, string $attempt_id, array $values, array $sensitive = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
		$request->set_body_params(
			array_filter(
				array(
					'form_id'          => $form_id,
					'generation_token' => $this->generation_token( $form_id ),
					'attempt_id'       => $attempt_id,
					'values'           => $values,
					'sensitive_values' => $sensitive,
				),
				static fn( mixed $value ): bool => '' !== $value
			)
		);
		return rest_do_request( $request );
	}

	private function create_draft( int $form_id, string $attempt_id ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->generation_token( $form_id ),
				'attempt_id'       => $attempt_id,
			)
		);
		return rest_do_request( $request );
	}

	private function complete_single_page_response( int $form_id, string $attempt_id, array $values, string $generation = '' ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => '' !== $generation ? $generation : $this->generation_token( $form_id ),
				'attempt_id'       => $attempt_id,
				'complete'         => true,
				'page_index'       => 0,
				'values'           => $values,
			)
		);
		return rest_do_request( $request );
	}

	private function patch( int $response_id, string $token, int $page, array $values ): WP_REST_Response {
		$request = new WP_REST_Request( 'PATCH', '/pwforms/v1/responses/' . $response_id );
		$request->set_header( 'X-PWForms-Token', $token );
		$request->set_body_params( array( 'page_index' => $page, 'values' => $values ) );
		return rest_do_request( $request );
	}

	private function complete( int $response_id, string $token, array $sensitive = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses/' . $response_id . '/complete' );
		$request->set_header( 'X-PWForms-Token', $token );
		if ( array() !== $sensitive ) {
			$request->set_body_params( array( 'sensitive_values' => $sensitive ) );
		}
		return rest_do_request( $request );
	}

	/** @return array<int, int> */
	private function submission_ids( bool $include_trash = false ): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => Submission_Post_Type::POST_TYPE,
					'post_status'    => $include_trash ? array( 'draft', 'pending', 'publish', 'private', 'trash' ) : 'any',
					'posts_per_page' => -1,
					'fields'         => 'ids',
				)
			)
		);
	}
}
