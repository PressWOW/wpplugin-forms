<?php
/**
 * WordPress-native submission attempt replay behavior.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Submission_Post_Type;

final class SubmissionAttemptPostMetaIntegrationTest extends Integration_Test_Case {

	private const ATTEMPT_ID = '12345678-1234-4abc-8def-1234567890ab';

	public function set_up(): void {
		parent::set_up();
		$this->as_user( $this->create_user_with_role( 'administrator' ) );
		$this->capture_wp_mail();
	}

	public function test_direct_retry_reuses_result_scrubs_settings_and_rejects_payload_conflict(): void {
		$form_id = $this->create_form( '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->' );
		$stored  = 0;
		$this->track_filter( 'pwforms_submission_stored', static function () use ( &$stored ): void { ++$stored; } );

		$first = $this->submit( $form_id, self::ATTEMPT_ID, array( 'name' => '<b>Ada</b>' ) );
		$retry = $this->submit( $form_id, self::ATTEMPT_ID, array( 'name' => '<b>Ada</b>' ) );
		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( $first->get_data(), $retry->get_data() );
		$this->assertSame( 1, $stored );

		$ids = $this->submission_ids();
		$this->assertCount( 1, $ids );
		$this->assertSame( self::ATTEMPT_ID, get_post_meta( $ids[0], Meta_Keys::SUBMISSION_ATTEMPT_ID, true ) );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', (string) get_post_meta( $ids[0], Meta_Keys::SUBMISSION_PAYLOAD_HASH, true ) );
		$this->assertSame( 'completed', get_post_meta( $ids[0], Meta_Keys::SUBMISSION_LIFECYCLE_STATE, true ) );
		$this->assertFalse( metadata_exists( 'post', $ids[0], Meta_Keys::EFFECTIVE_SETTINGS ) );
		$this->assertFalse( metadata_exists( 'post', $ids[0], Meta_Keys::EFFECTIVE_SETTINGS_VERSION ) );

		$conflict = $this->submit( $form_id, self::ATTEMPT_ID, array( 'name' => 'Grace' ) );
		$this->assertSame( 409, $conflict->get_status() );
		$this->assertSame( 'pwforms_attempt_payload_conflict', $conflict->get_data()['code'] );
		$this->assertCount( 1, $this->submission_ids() );
	}

	public function test_combined_response_replays_after_form_edit_and_rejects_changed_payload(): void {
		$form_id = $this->create_form( '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->' );
		$token   = $this->rendered_generation_token( $form_id, 0, '' );
		$first   = $this->complete_single_page( $form_id, self::ATTEMPT_ID, array( 'name' => 'Ada' ), $token );
		wp_update_post( array( 'ID' => $form_id, 'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"changed","label":"Changed"} /-->' ) );

		$retry   = $this->complete_single_page( $form_id, self::ATTEMPT_ID, array( 'name' => 'Ada' ), $token );
		$changed = $this->complete_single_page( $form_id, self::ATTEMPT_ID, array( 'name' => 'Grace' ), $token );

		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( $first->get_data(), $retry->get_data() );
		$this->assertSame( 409, $changed->get_status() );
		$this->assertSame( 'pwforms_attempt_payload_conflict', $changed->get_data()['code'] );
		$this->assertCount( 1, $this->submission_ids() );
	}

	public function test_trashed_and_duplicate_attempts_fail_closed_with_diagnostic_and_legacy_stays_one_shot(): void {
		$form_id = $this->create_form( '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->' );

		// Requests without attempt_id remain one-shot.
		$this->assertSame( 200, $this->submit( $form_id, '', array( 'name' => 'Ada' ) )->get_status() );
		$this->assertSame( 200, $this->submit( $form_id, '', array( 'name' => 'Ada' ) )->get_status() );
		$this->assertCount( 2, $this->submission_ids() );

		// Trashed attempt fails closed until permanent deletion.
		$this->assertSame( 200, $this->submit( $form_id, self::ATTEMPT_ID, array( 'name' => 'Ada' ) )->get_status() );
		$ids      = $this->submission_ids();
		$original = max( $ids );
		$this->assertInstanceOf( WP_Post::class, wp_trash_post( $original ) );
		$trashed_retry = $this->submit( $form_id, self::ATTEMPT_ID, array( 'name' => 'Ada' ) );
		$this->assertSame( 409, $trashed_retry->get_status() );
		$this->assertSame( 'pwforms_attempt_inconsistent', $trashed_retry->get_data()['code'] );

		// Duplicate attempt emits bounded diagnostic.
		wp_untrash_post( $original );
		$duplicate = (int) self::factory()->post->create( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		foreach ( array( Meta_Keys::SUBMISSION_ATTEMPT_ID, Meta_Keys::SUBMISSION_PAYLOAD_HASH, Meta_Keys::SUBMISSION_FORM_ID, Meta_Keys::SUBMISSION_SOURCE_ID, Meta_Keys::SUBMISSION_EMBED_ID ) as $key ) {
			update_post_meta( $duplicate, $key, get_post_meta( $original, $key, true ) );
		}
		$diagnostics = array();
		$this->track_filter( 'pwforms_submission_attempt_diagnostic', static function ( array $d ) use ( &$diagnostics ): void { $diagnostics[] = $d; } );
		$dup_retry = $this->submit( $form_id, self::ATTEMPT_ID, array( 'name' => 'Ada' ) );
		$this->assertSame( 409, $dup_retry->get_status() );
		$this->assertSame( 'duplicate', $diagnostics[0]['reason'] );
		$this->assertSame( '12345678', $diagnostics[0]['attempt_prefix'] );
	}

	public function test_sensitive_attempt_hash_never_stores_plaintext_and_multi_page_replays_safely(): void {
		$secret  = 'not-in-postmeta-7M!';
		$form_id = $this->create_form( '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password"} /-->' );
		$this->assertSame( 200, $this->submit( $form_id, self::ATTEMPT_ID, array( 'name' => 'Ada' ), array( 'password' => $secret ) )->get_status() );
		$this->assertStringNotContainsString( $secret, serialize( get_post_meta( $this->submission_ids()[0] ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize

		// Multi-page create + completion retry + changed sensitive value conflict.
		$attempt2  = '22345678-1234-4abc-8def-1234567890ab';
		$multi_id  = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password"} /--><!-- /wp:pwforms/page -->'
		);
		$first = $this->dispatch_rest( 'POST', '/pwforms/v1/responses', array( 'form_id' => $multi_id, 'generation_token' => $this->rendered_generation_token( $multi_id, 0, '' ), 'attempt_id' => $attempt2 ) );
		$retry = $this->dispatch_rest( 'POST', '/pwforms/v1/responses', array( 'form_id' => $multi_id, 'generation_token' => $this->rendered_generation_token( $multi_id, 0, '' ), 'attempt_id' => $attempt2 ) );
		$this->assertSame( 201, $first->get_status() );
		$this->assertSame( $first->get_data(), $retry->get_data() );

		$rid     = (int) $first->get_data()['response_id'];
		$headers = array( 'X-PWForms-Token' => (string) $first->get_data()['token'] );
		$this->assertSame( 200, $this->dispatch_rest( 'PATCH', '/pwforms/v1/responses/' . $rid, array( 'page_index' => 0, 'values' => array( 'name' => 'Ada' ) ), $headers )->get_status() );
		$this->assertSame( 200, $this->dispatch_rest( 'PATCH', '/pwforms/v1/responses/' . $rid, array( 'page_index' => 1, 'values' => array() ), $headers )->get_status() );

		$done = $this->dispatch_rest( 'POST', '/pwforms/v1/responses/' . $rid . '/complete', array( 'sensitive_values' => array( 'password' => 'first-secret' ) ), $headers );
		$same = $this->dispatch_rest( 'POST', '/pwforms/v1/responses/' . $rid . '/complete', array( 'sensitive_values' => array( 'password' => 'first-secret' ) ), $headers );
		$diff = $this->dispatch_rest( 'POST', '/pwforms/v1/responses/' . $rid . '/complete', array( 'sensitive_values' => array( 'password' => 'other-secret' ) ), $headers );
		$this->assertSame( 200, $done->get_status() );
		$this->assertSame( $done->get_data(), $same->get_data() );
		$this->assertSame( 409, $diff->get_status() );
		$this->assertSame( 'pwforms_attempt_payload_conflict', $diff->get_data()['code'] );
	}

	/** @param array<string, mixed> $values @param array<string, string> $sensitive */
	private function submit( int $form_id, string $attempt_id, array $values, array $sensitive = array() ): WP_REST_Response {
		$body = array(
			'form_id'          => $form_id,
			'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ),
			'values'           => $values,
		);
		if ( '' !== $attempt_id ) {
			$body['attempt_id'] = $attempt_id;
		}
		if ( array() !== $sensitive ) {
			$body['sensitive_values'] = $sensitive;
		}
		return $this->dispatch_rest( 'POST', '/pwforms/v1/submissions', $body );
	}

	/** @param array<string, mixed> $values */
	private function complete_single_page( int $form_id, string $attempt_id, array $values, string $token ): WP_REST_Response {
		return $this->dispatch_rest(
			'POST',
			'/pwforms/v1/responses',
			array( 'form_id' => $form_id, 'generation_token' => $token, 'attempt_id' => $attempt_id, 'complete' => true, 'page_index' => 0, 'values' => $values )
		);
	}

	/** @return array<int, int> */
	private function submission_ids(): array {
		return array_map( 'intval', get_posts( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids' ) ) );
	}
}
