<?php
/**
 * Destructive draft-abandonment REST integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;

/**
 * @covers \PressWOW\Forms\REST\Response_Controller
 * @covers \PressWOW\Forms\Services\Response_Service
 */
final class ResponseAbandonmentRestIntegrationTest extends WP_UnitTestCase {
	use Rendered_Generation;

	public function tear_down(): void {
		remove_all_filters( 'pwforms_store_abandonment_receipt' );
		parent::tear_down();
	}

	/** Create a published two-page form that persists page-one PII. */
	private function create_form(): int {
		$content =
			'<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"private_name","label":"Private name"} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} -->'
			. '<!-- wp:pwforms/textarea {"fieldKey":"notes","label":"Notes"} /-->'
			. '<!-- /wp:pwforms/page -->';

		return (int) self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Abandonment privacy form',
				'post_content' => $content,
			)
		);
	}

	/** @return array{response_id:int, token:string} */
	private function create_draft( int $form_id, string $attempt_id = '' ): array {
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ),
				...( '' !== $attempt_id ? array( 'attempt_id' => $attempt_id ) : array() ),
			)
		);
		$response = rest_do_request( $request );

		$this->assertSame( 201, $response->get_status() );
		/** @var array{response_id:int, token:string} $data */
		$data = $response->get_data();
		return $data;
	}

	private function save_private_page( int $response_id, string $token, string $private_value ): void {
		$request = new WP_REST_Request( 'PATCH', '/pwforms/v1/responses/' . $response_id );
		$request->set_header( 'X-PWForms-Token', $token );
		$request->set_body_params(
			array(
				'page_index' => 0,
				'values'     => array( 'private_name' => $private_value ),
			)
		);

		$this->assertSame( 200, rest_do_request( $request )->get_status() );
	}

	private function abandon( int $response_id, string $token = '' ): WP_REST_Response {
		$request = new WP_REST_Request( 'DELETE', '/pwforms/v1/responses/' . $response_id );
		if ( '' !== $token ) {
			$request->set_header( 'X-PWForms-Token', $token );
		}

		return rest_do_request( $request );
	}

	private function receipt_key( int $response_id, string $token ): string {
		return 'pwforms_abandoned_' . hash_hmac( 'sha256', $response_id . "\0" . $token, wp_salt( 'auth' ) );
	}

	public function test_abandonment_requires_the_draft_bearer_token(): void {
		$draft = $this->create_draft( $this->create_form() );

		$this->assertSame( 401, $this->abandon( $draft['response_id'] )->get_status() );
		$this->assertSame( 403, $this->abandon( $draft['response_id'], 'wrong-token' )->get_status() );
		$this->assertSame( 'draft', get_post_status( $draft['response_id'] ) );
		$this->assertFalse( get_transient( $this->receipt_key( $draft['response_id'], 'wrong-token' ) ) );
	}

	public function test_abandonment_erases_payload_summary_token_and_post_then_replays_idempotently(): void {
		global $wpdb;

		$private_value = 'PII MUST BE ERASED 7c80a58c';
		$attempt_id    = '97000000-0000-4000-8000-000000000001';
		$draft         = $this->create_draft( $this->create_form(), $attempt_id );
		$response_id   = $draft['response_id'];
		$token         = $draft['token'];
		$delete_hooks  = 0;
		$count_delete  = static function ( int $deleted_id ) use ( $response_id, &$delete_hooks ): void {
			if ( $response_id === $deleted_id ) {
				++$delete_hooks;
			}
		};
		add_action( 'before_delete_post', $count_delete );
		$this->save_private_page( $response_id, $token, $private_value );

		$this->assertSame(
			array( 'private_name' => $private_value ),
			get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAYLOAD, true )
		);
		$this->assertStringContainsString( $private_value, (string) get_post_field( 'post_content', $response_id ) );
		$this->assertNotSame( '', get_post_meta( $response_id, Meta_Keys::TOKEN, true ) );
		$this->assertSame( $attempt_id, get_post_meta( $response_id, Meta_Keys::SUBMISSION_ATTEMPT_ID, true ) );

		$this->assertSame( 204, $this->abandon( $response_id, $token )->get_status() );
		$this->assertNull( get_post( $response_id ) );
		$this->assertSame( '', get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( '', get_post_meta( $response_id, Meta_Keys::TOKEN, true ) );
		$this->assertSame( '', get_post_meta( $response_id, Meta_Keys::SUBMISSION_ATTEMPT_ID, true ) );
		$this->assertSame( '', get_post_meta( $response_id, Meta_Keys::SUBMISSION_PUBLIC_RESPONSE, true ) );
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $response_id ) ) );
		$this->assertSame( 1, $delete_hooks );

		$this->assertSame( 204, $this->abandon( $response_id, $token )->get_status() );
		$this->assertSame( 1, $delete_hooks, 'An idempotent replay must not fire deletion hooks again.' );
		$this->assertSame( 403, $this->abandon( $response_id, 'wrong-token' )->get_status() );
		remove_action( 'before_delete_post', $count_delete );
	}

	public function test_receipt_storage_failure_does_not_misreport_or_repeat_successful_erasure(): void {
		$draft           = $this->create_draft( $this->create_form() );
		$response_id     = $draft['response_id'];
		$token           = $draft['token'];
		$delete_hooks    = 0;
		$count_delete    = static function ( int $deleted_id ) use ( $response_id, &$delete_hooks ): void {
			if ( $response_id === $deleted_id ) {
				++$delete_hooks;
			}
		};
		$disable_receipt = '__return_false';
		add_action( 'before_delete_post', $count_delete );
		add_filter( 'pwforms_store_abandonment_receipt', $disable_receipt );

		$this->assertSame( 204, $this->abandon( $response_id, $token )->get_status() );
		$this->assertNull( get_post( $response_id ) );
		$this->assertFalse( get_transient( $this->receipt_key( $response_id, $token ) ) );
		$this->assertSame( 1, $delete_hooks );
		$this->assertSame( 403, $this->abandon( $response_id, $token )->get_status() );
		$this->assertSame( 1, $delete_hooks );

		remove_filter( 'pwforms_store_abandonment_receipt', $disable_receipt );
		remove_action( 'before_delete_post', $count_delete );
	}

	public function test_throwing_post_delete_hook_still_reports_confirmed_erasure_as_success(): void {
		$draft          = $this->create_draft( $this->create_form() );
		$response_id    = $draft['response_id'];
		$token          = $draft['token'];
		$deleted_events = 0;
		$throw_after    = static function ( int $deleted_id ) use ( $response_id, &$deleted_events ): void {
			if ( $response_id === $deleted_id ) {
				++$deleted_events;
				throw new RuntimeException( 'Synthetic post-delete observer failure.' );
			}
		};
		add_action( 'deleted_post', $throw_after );

		try {
			$this->assertSame( 204, $this->abandon( $response_id, $token )->get_status() );
			$this->assertNull( get_post( $response_id ) );
			$this->assertSame( 1, $deleted_events );
		} finally {
			remove_action( 'deleted_post', $throw_after );
		}

		$this->assertSame( 204, $this->abandon( $response_id, $token )->get_status() );
		$this->assertSame( 1, $deleted_events );
	}

	public function test_throwing_receipt_seam_cannot_turn_confirmed_erasure_into_failure(): void {
		$draft       = $this->create_draft( $this->create_form() );
		$response_id = $draft['response_id'];
		$token       = $draft['token'];
		$throw_store = static function (): never {
			throw new RuntimeException( 'Synthetic external-cache receipt failure.' );
		};
		add_filter( 'pwforms_store_abandonment_receipt', $throw_store );

		try {
			$this->assertSame( 204, $this->abandon( $response_id, $token )->get_status() );
			$this->assertNull( get_post( $response_id ) );
			$this->assertFalse( get_transient( $this->receipt_key( $response_id, $token ) ) );
		} finally {
			remove_filter( 'pwforms_store_abandonment_receipt', $throw_store );
		}

		$this->assertSame( 403, $this->abandon( $response_id, $token )->get_status() );
	}

	public function test_abandonment_receipt_cannot_authorize_patch_or_completion(): void {
		$draft       = $this->create_draft( $this->create_form() );
		$response_id = $draft['response_id'];
		$token       = $draft['token'];

		$this->assertSame( 204, $this->abandon( $response_id, $token )->get_status() );

		$patch = new WP_REST_Request( 'PATCH', '/pwforms/v1/responses/' . $response_id );
		$patch->set_header( 'X-PWForms-Token', $token );
		$patch->set_body_params(
			array(
				'page_index' => 0,
				'values'     => array(),
			)
		);
		$this->assertSame( 403, rest_do_request( $patch )->get_status() );

		$complete = new WP_REST_Request( 'POST', '/pwforms/v1/responses/' . $response_id . '/complete' );
		$complete->set_header( 'X-PWForms-Token', $token );
		$this->assertSame( 403, rest_do_request( $complete )->get_status() );
	}

	public function test_expired_receipt_no_longer_authorizes_replay_and_is_removed(): void {
		$draft       = $this->create_draft( $this->create_form() );
		$response_id = $draft['response_id'];
		$token       = $draft['token'];
		$key         = $this->receipt_key( $response_id, $token );

		$this->assertSame( 204, $this->abandon( $response_id, $token )->get_status() );
		$this->assertSame( 1, get_transient( $key ) );
		update_option( '_transient_timeout_' . $key, time() - 1, false );
		wp_cache_delete( '_transient_timeout_' . $key, 'options' );
		wp_cache_delete( '_transient_' . $key, 'options' );

		$this->assertSame( 403, $this->abandon( $response_id, $token )->get_status() );
		$this->assertFalse( get_transient( $key ) );
	}

	public function test_published_submission_cannot_be_abandoned(): void {
		$draft = $this->create_draft( $this->create_form() );
		wp_update_post(
			array(
				'ID'          => $draft['response_id'],
				'post_status' => 'publish',
			)
		);

		$this->assertSame( 409, $this->abandon( $draft['response_id'], $draft['token'] )->get_status() );
		$this->assertSame( 'publish', get_post_status( $draft['response_id'] ) );
	}
}
