<?php
/**
 * Destructive draft-abandonment REST integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;

/**
 * @covers \PressWOW\Forms\REST\Response_Controller
 * @covers \PressWOW\Forms\Services\Submission_Service
 */
final class ResponseAbandonmentRestIntegrationTest extends Integration_Test_Case {

	private function make_form(): int {
		return $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"private_name","label":"Private name"} /--><!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textarea {"fieldKey":"notes","label":"Notes"} /--><!-- /wp:pwforms/page -->',
			array(),
			array( 'post_title' => 'Abandonment privacy form' )
		);
	}

	/** @return array{response_id:int, token:string} */
	private function create_draft( int $form_id, string $attempt_id = '' ): array {
		$body = array(
			'form_id'          => $form_id,
			'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ),
		);
		if ( '' !== $attempt_id ) {
			$body['attempt_id'] = $attempt_id;
		}
		$response = $this->dispatch_rest( 'POST', '/pwforms/v1/responses', $body );
		$this->assertSame( 201, $response->get_status() );
		return $response->get_data();
	}

	private function abandon( int $response_id, string $token = '' ): WP_REST_Response {
		return $this->dispatch_rest(
			'DELETE',
			'/pwforms/v1/responses/' . $response_id,
			array(),
			'' !== $token ? array( 'X-PWForms-Token' => $token ) : array()
		);
	}

	private function receipt_key( int $response_id, string $token ): string {
		return 'pwforms_abandoned_' . hash_hmac( 'sha256', $response_id . "\0" . $token, wp_salt( 'auth' ) );
	}

	public function test_abandonment_requires_valid_draft_bearer_token(): void {
		$draft = $this->create_draft( $this->make_form() );

		$this->assertSame( 401, $this->abandon( $draft['response_id'] )->get_status() );
		$this->assertSame( 403, $this->abandon( $draft['response_id'], 'wrong-token' )->get_status() );
		$this->assertSame( 'draft', get_post_status( $draft['response_id'] ) );
		$this->assertFalse( get_transient( $this->receipt_key( $draft['response_id'], 'wrong-token' ) ) );
	}

	public function test_abandonment_erases_all_pii_and_replays_idempotently(): void {
		global $wpdb;

		$private_value = 'PII MUST BE ERASED 7c80a58c';
		$attempt_id    = '97000000-0000-4000-8000-000000000001';
		$draft         = $this->create_draft( $this->make_form(), $attempt_id );
		$id            = $draft['response_id'];
		$token         = $draft['token'];
		$delete_hooks  = 0;
		$this->track_filter(
			'before_delete_post',
			static function ( int $deleted_id ) use ( $id, &$delete_hooks ): void {
				if ( $id === $deleted_id ) {
					++$delete_hooks;
				}
			}
		);

		$this->assertSame(
			200,
			$this->dispatch_rest( 'PATCH', '/pwforms/v1/responses/' . $id, array( 'page_index' => 0, 'values' => array( 'private_name' => $private_value ) ), array( 'X-PWForms-Token' => $token ) )->get_status()
		);
		$this->assertStringContainsString( $private_value, (string) get_post_field( 'post_content', $id ) );

		$this->assertSame( 204, $this->abandon( $id, $token )->get_status() );
		$this->assertNull( get_post( $id ) );
		$this->assertSame( '', get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( '', get_post_meta( $id, Meta_Keys::TOKEN, true ) );
		$this->assertSame( '', get_post_meta( $id, Meta_Keys::SUBMISSION_ATTEMPT_ID, true ) );
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $id ) ) );
		$this->assertSame( 1, $delete_hooks );

		$this->assertSame( 204, $this->abandon( $id, $token )->get_status() );
		$this->assertSame( 1, $delete_hooks );
		$this->assertSame( 403, $this->abandon( $id, 'wrong-token' )->get_status() );
	}

	/** @dataProvider receipt_failure_provider */
	public function test_receipt_storage_failure_or_exception_still_reports_confirmed_erasure( callable $receipt_filter ): void {
		$draft        = $this->create_draft( $this->make_form() );
		$id           = $draft['response_id'];
		$token        = $draft['token'];
		$delete_hooks = 0;
		$this->track_filter( 'before_delete_post', static function ( int $deleted_id ) use ( $id, &$delete_hooks ): void {
			if ( $id === $deleted_id ) {
				++$delete_hooks;
			}
		} );
		$this->track_filter( 'pwforms_store_abandonment_receipt', $receipt_filter );

		$this->assertSame( 204, $this->abandon( $id, $token )->get_status() );
		$this->assertNull( get_post( $id ) );
		$this->assertFalse( get_transient( $this->receipt_key( $id, $token ) ) );
		$this->assertSame( 1, $delete_hooks );
		$this->assertSame( 403, $this->abandon( $id, $token )->get_status() );
		$this->assertSame( 1, $delete_hooks );
	}

	/** @return array<string, array{callable}> */
	public static function receipt_failure_provider(): array {
		return array(
			'returns false' => array( '__return_false' ),
			'throws'        => array( static function (): never { throw new RuntimeException( 'Synthetic receipt failure.' ); } ),
		);
	}

	public function test_throwing_post_delete_hook_still_confirms_erasure_and_replays(): void {
		$draft = $this->create_draft( $this->make_form() );
		$id    = $draft['response_id'];
		$token = $draft['token'];
		$fires = 0;
		$hook  = static function ( int $deleted_id ) use ( $id, &$fires ): void {
			if ( $id === $deleted_id ) {
				++$fires;
				throw new RuntimeException( 'Synthetic post-delete failure.' );
			}
		};
		add_action( 'deleted_post', $hook );
		try {
			$this->assertSame( 204, $this->abandon( $id, $token )->get_status() );
			$this->assertNull( get_post( $id ) );
			$this->assertSame( 1, $fires );
		} finally {
			remove_action( 'deleted_post', $hook );
		}

		$this->assertSame( 204, $this->abandon( $id, $token )->get_status() );
		$this->assertSame( 1, $fires );
	}

	public function test_receipt_cannot_authorize_mutations_expires_cleanly_and_published_cannot_abandon(): void {
		$draft = $this->create_draft( $this->make_form() );
		$id    = $draft['response_id'];
		$token = $draft['token'];
		$key   = $this->receipt_key( $id, $token );

		$this->assertSame( 204, $this->abandon( $id, $token )->get_status() );
		$this->assertSame( 403, $this->dispatch_rest( 'PATCH', '/pwforms/v1/responses/' . $id, array( 'page_index' => 0, 'values' => array() ), array( 'X-PWForms-Token' => $token ) )->get_status() );
		$this->assertSame( 403, $this->dispatch_rest( 'POST', '/pwforms/v1/responses/' . $id . '/complete', array(), array( 'X-PWForms-Token' => $token ) )->get_status() );

		update_option( '_transient_timeout_' . $key, time() - 1, false );
		wp_cache_delete( '_transient_timeout_' . $key, 'options' );
		wp_cache_delete( '_transient_' . $key, 'options' );
		$this->assertSame( 403, $this->abandon( $id, $token )->get_status() );
		$this->assertFalse( get_transient( $key ) );

		$published = $this->create_draft( $this->make_form() );
		wp_update_post( array( 'ID' => $published['response_id'], 'post_status' => 'publish' ) );
		$this->assertSame( 409, $this->abandon( $published['response_id'], $published['token'] )->get_status() );
		$this->assertSame( 'publish', get_post_status( $published['response_id'] ) );
	}
}
