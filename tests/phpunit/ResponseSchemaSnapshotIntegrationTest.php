<?php
/**
 * Response schema-generation pinning regressions.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Integrations\Multilingual_Provider;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Response_Schema_Snapshot;

final class ResponseSchemaSnapshotIntegrationTest extends Integration_Test_Case {

	public function set_up(): void {
		parent::set_up();
		$this->as_user( $this->create_user_with_role( 'administrator' ) );
		$this->capture_wp_mail();
	}

	/** @return array<string, array{string}> */
	public static function schema_mutation_provider(): array {
		$unchanged = self::original_content();
		return array(
			'field removal'        => array( str_replace( '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","validationRules":[{"id":"00000000-0000-4000-8000-000000000001","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->', '', $unchanged ) ),
			'key replacement'      => array( str_replace( '"fieldKey":"name","label":"Name"', '"fieldKey":"full_name","label":"Full name"', $unchanged ) ),
			'type change'          => array( str_replace( 'wp:pwforms/textfield {"fieldKey":"name"', 'wp:pwforms/single-checkbox {"fieldKey":"name","value":"yes"', $unchanged ) ),
			'field reorder'        => array( str_replace( '<!-- wp:pwforms/textfield {"fieldKey":"name"', '<!-- wp:pwforms/textfield {"fieldKey":"company","label":"Company copy"} /--><!-- wp:pwforms/textfield {"fieldKey":"name"', $unchanged ) ),
			'page replacement'     => array( '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textarea {"fieldKey":"replacement","label":"Replacement"} /--><!-- /wp:pwforms/page -->' ),
			'rule dependencies'    => array( str_replace( '"visibilityCondition":"=isNotEmpty(%name%)"', '"visibilityCondition":"=false"', str_replace( '=%name%', '=%replacement%', $unchanged ) ) ),
			'unchanged generation' => array( $unchanged ),
		);
	}

	/** @dataProvider schema_mutation_provider */
	public function test_draft_generation_drives_patch_completion_summary_hooks_and_actions( string $mutated_content ): void {
		$form_id = $this->make_form();
		$created = $this->create_draft( $form_id );
		$id      = (int) $created['response_id'];
		$token   = (string) $created['token'];

		$this->assertSame( 200, $this->patch( $id, $token, 0, array( 'name' => 'Ada', 'company' => 'Analytical Engines' ) )->get_status() );
		wp_update_post( array( 'ID' => $form_id, 'post_content' => $mutated_content ) );

		$action_context = null;
		$stored_payload = null;
		$this->track_filter( 'pwforms_action_run', static function ( string $t, array $c, object $r, Action_Context $ctx ) use ( &$action_context ): void { $action_context = $ctx; }, 10, 4 );
		$this->track_filter( 'pwforms_submission_stored', static function ( int $sid, int $fid, array $payload ) use ( &$stored_payload ): void { $stored_payload = $payload; }, 10, 3 );

		$this->assertSame( 200, $this->patch( $id, $token, 1, array( 'message' => 'Hello', 'summary' => 'forged' ) )->get_status() );
		$this->assertSame( 200, $this->complete( $id, $token )->get_status() );

		$expected = array( 'name' => 'Ada', 'company' => 'Analytical Engines', 'message' => 'Hello', 'summary' => 'Ada' );
		$this->assertSame( $expected, get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( $expected, $stored_payload );
		$this->assertInstanceOf( Action_Context::class, $action_context );
		$this->assertSame( $expected, $action_context->payload );
		$this->assertSame( array( 'name' => 'Name', 'company' => 'Company', 'message' => 'Message', 'summary' => 'Summary' ), get_post_meta( $id, Meta_Keys::SUBMISSION_LABELS, true ) );
		$this->assertStringContainsString( '<strong>Summary:</strong><br>Ada', (string) get_post_field( 'post_content', $id ) );
	}

	public function test_snapshot_is_private_bounded_integrity_checked_non_secret_and_single_read(): void {
		$form_id  = $this->make_form( true );
		$created  = $this->create_draft( $form_id );
		$id       = (int) $created['response_id'];
		$snapshot = get_post_meta( $id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, true );

		$this->assertIsArray( $snapshot );
		$this->assertSame( Response_Schema_Snapshot::VERSION, $snapshot['version'] );
		$this->assertLessThanOrEqual( Response_Schema_Snapshot::MAX_BYTES, $snapshot['size'] );
		$this->assertSame( '', $snapshot['schema']['password']['defaultValue'] );
		$this->assertStringNotContainsString( 'must-not-freeze', serialize( $snapshot ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$this->assertFalse( ! empty( get_registered_meta_keys( 'post', Submission_Post_Type::POST_TYPE )[ Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT ]['show_in_rest'] ) );

		$snapshot['schema']['name']['label'] = 'Tampered';
		update_post_meta( $id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, $snapshot );
		$failed = $this->patch( $id, (string) $created['token'], 0, array( 'name' => 'Ada', 'company' => 'AE' ) );
		$this->assertSame( 409, $failed->get_status() );
		$this->assertSame( 'pwforms_response_schema_unavailable', $failed->get_data()['code'] );

		// Compiles every projection from one content read.
		$provider = new class() implements Multilingual_Provider {
			public int $reads = 0;
			public function register_hooks(): void {}
			public function resolve_form_id( int $form_id, int $context_post_id = 0 ): int { return $form_id; }
			public function get_form_translation_ids( int $form_id ): array { return array(); }
			public function get_form_content( int $form_id ): string {
				return 0 === $this->reads++
					? '<!-- wp:pwforms/page {"pageKey":"page-a"} --><!-- wp:pwforms/textfield {"fieldKey":"source","label":"Source A"} /--><!-- /wp:pwforms/page -->'
					: '<!-- wp:pwforms/page {"pageKey":"page-b"} --><!-- wp:pwforms/textfield {"fieldKey":"replacement","label":"Source B"} /--><!-- /wp:pwforms/page -->';
			}
			public function add_language_query_arg( array $query_args, int $context_post_id = 0 ): array { return $query_args; }
		};
		$captured = ( new Response_Schema_Snapshot( new Form_Schema_Parser( null, null, $provider ) ) )->capture( 123 );
		$this->assertSame( 1, $provider->reads );
		$this->assertSame( array( 'source' ), array_keys( $captured['schema'] ) );
		$this->assertIsArray( ( new Response_Schema_Snapshot( new Form_Schema_Parser() ) )->verify( $captured ) );
	}

	/** @dataProvider invalid_snapshot_case_provider */
	public function test_missing_corrupted_or_mismatched_snapshot_fails_closed_and_preserves_answers( string $case, string $expected_code ): void {
		$fid    = $this->make_form();
		$draft  = $this->create_draft( $fid );
		$did    = (int) $draft['response_id'];
		$dtoken = (string) $draft['token'];
		$this->assertSame( 200, $this->patch( $did, $dtoken, 0, array( 'name' => 'Ada', 'company' => 'AE' ) )->get_status() );
		$payload = get_post_meta( $did, Meta_Keys::SUBMISSION_PAYLOAD, true );

		if ( 'missing' === $case ) {
			delete_post_meta( $did, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT );
		} elseif ( 'empty' === $case ) {
			update_post_meta( $did, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, array() );
		} elseif ( 'scalar' === $case ) {
			global $wpdb;
			$wpdb->update( $wpdb->postmeta, array( 'meta_value' => 'not-a-snapshot' ), array( 'post_id' => $did, 'meta_key' => Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT ), array( '%s' ), array( '%d', '%s' ) );
			wp_cache_delete( $did, 'post_meta' );
		} elseif ( 'old_version' === $case ) {
			$snap            = get_post_meta( $did, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, true );
			$snap['version'] = 1;
			update_post_meta( $did, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, $snap );
		} else {
			$payload['unexpected'] = 'must survive';
			update_post_meta( $did, Meta_Keys::SUBMISSION_PAYLOAD, $payload );
		}

		$res = $this->patch( $did, $dtoken, 1, array( 'message' => 'Hello', 'summary' => '' ) );
		$this->assertSame( 409, $res->get_status(), $case );
		$this->assertSame( $expected_code, $res->get_data()['code'], $case );
		$this->assertSame( $payload, get_post_meta( $did, Meta_Keys::SUBMISSION_PAYLOAD, true ), $case );
		$this->assertSame( 'draft', get_post_status( $did ), $case );
	}

	/** @return array<string, array{string, string}> */
	public static function invalid_snapshot_case_provider(): array {
		return array(
			'missing snapshot' => array( 'missing', 'pwforms_response_schema_unavailable' ),
			'empty snapshot'   => array( 'empty', 'pwforms_response_schema_unavailable' ),
			'scalar snapshot'  => array( 'scalar', 'pwforms_response_schema_unavailable' ),
			'old version'      => array( 'old_version', 'pwforms_response_schema_unavailable' ),
			'payload mismatch' => array( 'payload_mismatch', 'pwforms_response_schema_mismatch' ),
		);
	}

	private function make_form( bool $with_password = false ): int {
		$content = self::original_content();
		if ( $with_password ) {
			$content = str_replace( '<!-- /wp:pwforms/page -->', '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password","defaultValue":"must-not-freeze"} /--><!-- /wp:pwforms/page -->', $content );
		}
		return $this->create_form( $content, array(), array( 'post_title' => 'Pinned generation form' ) );
	}

	private static function original_content(): string {
		return '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","validationRules":[{"id":"00000000-0000-4000-8000-000000000001","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"company","label":"Company"} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} -->'
			. '<!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message","visibilityCondition":"=isNotEmpty(%name%)","validationRules":[{"id":"00000000-0000-4000-8000-000000000002","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"summary","label":"Summary","defaultValue":"=%name%"} /-->'
			. '<!-- /wp:pwforms/page -->';
	}

	/** @return array<string, mixed> */
	private function create_draft( int $form_id ): array {
		return $this->dispatch_rest( 'POST', '/pwforms/v1/responses', array( 'form_id' => $form_id, 'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ) ) )->get_data();
	}

	/** @param array<string, string> $values */
	private function patch( int $id, string $token, int $page, array $values ): WP_REST_Response {
		return $this->dispatch_rest( 'PATCH', '/pwforms/v1/responses/' . $id, array( 'page_index' => $page, 'values' => $values ), array( 'X-PWForms-Token' => $token ) );
	}

	private function complete( int $id, string $token ): WP_REST_Response {
		return $this->dispatch_rest( 'POST', '/pwforms/v1/responses/' . $id . '/complete', array(), array( 'X-PWForms-Token' => $token ) );
	}
}
