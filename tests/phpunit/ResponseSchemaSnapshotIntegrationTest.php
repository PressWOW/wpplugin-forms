<?php
/**
 * Response schema-generation pinning regressions.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Integrations\Multilingual_Provider;
use PressWOW\Forms\Plugin;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Field_Page_Validator;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Render_Generation_Token;
use PressWOW\Forms\Services\Response_Service;
use PressWOW\Forms\Services\Response_Schema_Snapshot;
use PressWOW\Forms\Services\Submission_Service;

final class ResponseSchemaSnapshotIntegrationTest extends WP_UnitTestCase {

	private int $user_id;

	public function set_up(): void {
		parent::set_up();
		$this->user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->user_id );
		add_filter( 'pre_wp_mail', '__return_true' );
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_wp_mail' );
		remove_all_actions( 'pwforms_action_run' );
		remove_all_actions( 'pwforms_submission_stored' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/** @return array<string, array{string}> */
	public function schema_mutation_provider(): array {
		$unchanged = $this->original_content();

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

	/**
	 * @dataProvider schema_mutation_provider
	 */
	public function test_draft_generation_drives_patch_completion_summary_hooks_and_actions( string $mutated_content ): void {
		$form_id = $this->create_form();
		$created = $this->create_draft( $form_id );
		$id      = (int) $created['response_id'];
		$token   = (string) $created['token'];

		$this->assertSame(
			200,
			$this->patch(
				$id,
				$token,
				0,
				array(
					'name'    => 'Ada',
					'company' => 'Analytical Engines',
				)
			)->get_status()
		);
		wp_update_post(
			array(
				'ID'           => $form_id,
				'post_content' => $mutated_content,
			)
		);

		$action_context = null;
		$stored_payload = null;
		add_action(
			'pwforms_action_run',
			static function ( string $type, array $config, object $result, Action_Context $context ) use ( &$action_context ): void {
				unset( $type, $config, $result );
				$action_context = $context;
			},
			10,
			4
		);
		add_action(
			'pwforms_submission_stored',
			static function ( int $submission_id, int $stored_form_id, array $payload ) use ( &$stored_payload ): void {
				unset( $submission_id, $stored_form_id );
				$stored_payload = $payload;
			},
			10,
			3
		);

		$page_two = $this->patch(
			$id,
			$token,
			1,
			array(
				'message' => 'Hello',
				'summary' => 'forged',
			)
		);
		$this->assertSame( 200, $page_two->get_status(), wp_json_encode( $page_two->get_data() ) );
		$completed = $this->complete( $id, $token );
		$this->assertSame( 200, $completed->get_status(), wp_json_encode( $completed->get_data() ) );

		$expected = array(
			'name'    => 'Ada',
			'company' => 'Analytical Engines',
			'message' => 'Hello',
			'summary' => 'Ada',
		);
		$this->assertSame( $expected, get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( $expected, $stored_payload );
		$this->assertInstanceOf( Action_Context::class, $action_context );
		$this->assertSame( $expected, $action_context->payload );
		$this->assertSame(
			array(
				'name'    => 'Name',
				'company' => 'Company',
				'message' => 'Message',
				'summary' => 'Summary',
			),
			get_post_meta( $id, Meta_Keys::SUBMISSION_LABELS, true )
		);
		$summary = (string) get_post_field( 'post_content', $id );
		$this->assertStringContainsString( '<strong>Name:</strong><br>Ada', $summary );
		$this->assertStringContainsString( '<strong>Summary:</strong><br>Ada', $summary );
	}

	public function test_snapshot_is_private_bounded_integrity_checked_and_non_secret(): void {
		$form_id  = $this->create_form( true );
		$created  = $this->create_draft( $form_id );
		$id       = (int) $created['response_id'];
		$snapshot = get_post_meta( $id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, true );

		$this->assertIsArray( $snapshot );
		$this->assertSame( Response_Schema_Snapshot::VERSION, $snapshot['version'] );
		$this->assertLessThanOrEqual( Response_Schema_Snapshot::MAX_BYTES, $snapshot['size'] );
		$this->assertSame( '', $snapshot['schema']['password']['defaultValue'] );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Whole inert snapshot scan proves no secret survives in any nested member.
		$this->assertStringNotContainsString( 'must-not-freeze', serialize( $snapshot ) );
		$registered = get_registered_meta_keys( 'post', Submission_Post_Type::POST_TYPE );
		$this->assertFalse( ! empty( $registered[ Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT ]['show_in_rest'] ) );

		$snapshot['schema']['name']['label'] = 'Tampered';
		update_post_meta( $id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, $snapshot );
		$failed = $this->patch(
			$id,
			(string) $created['token'],
			0,
			array(
				'name'    => 'Ada',
				'company' => 'Analytical Engines',
			)
		);
		$this->assertSame( 409, $failed->get_status() );
		$this->assertSame( 'pwforms_response_schema_unavailable', $failed->get_data()['code'] );
	}

	public function test_snapshot_compiles_every_projection_from_one_content_read(): void {
		$generation_a = '<!-- wp:pwforms/page {"pageKey":"page-a"} --><!-- wp:pwforms/textfield {"fieldKey":"source","label":"Source A"} /--><!-- /wp:pwforms/page -->';
		$generation_b = '<!-- wp:pwforms/page {"pageKey":"page-b"} --><!-- wp:pwforms/textfield {"fieldKey":"replacement","label":"Source B"} /--><!-- /wp:pwforms/page -->';
		$provider     = new class( array( $generation_a, $generation_b ) ) implements Multilingual_Provider {
			public int $reads = 0;

			/** @param list<string> $contents */
			public function __construct( private array $contents ) {}
			public function register_hooks(): void {}
			public function resolve_form_id( int $form_id, int $context_post_id = 0 ): int {
				unset( $context_post_id );
				return $form_id;
			}
			public function get_form_translation_ids( int $form_id ): array {
				unset( $form_id );
				return array();
			}
			public function get_form_content( int $form_id ): string {
				unset( $form_id );
				$content = $this->contents[ $this->reads ] ?? end( $this->contents );
				++$this->reads;
				return (string) $content;
			}
			public function add_language_query_arg( array $query_args, int $context_post_id = 0 ): array {
				unset( $context_post_id );
				return $query_args;
			}
		};
		$snapshot     = ( new Response_Schema_Snapshot( new Form_Schema_Parser( null, null, $provider ) ) )->capture( 123 );

		$this->assertSame( 1, $provider->reads );
		$this->assertSame( array( 'source' ), array_keys( $snapshot['schema'] ) );
		$this->assertSame( 'Source A', $snapshot['schema']['source']['label'] );
		$this->assertSame( 'page-a', $snapshot['pages'][0]['page_key'] );
		$this->assertSame( array( 'source' ), $snapshot['pages'][0]['field_keys'] );
		$this->assertSame( 'Source A', $snapshot['blocks'][0]['innerBlocks'][0]['attrs']['label'] );
		$this->assertIsArray( ( new Response_Schema_Snapshot( new Form_Schema_Parser() ) )->verify( $snapshot ) );
	}

	public function test_unchanged_legacy_draft_without_snapshot_migrates_once_and_completes(): void {
		$form_id = $this->create_form();
		$created = $this->create_draft( $form_id );
		$id      = (int) $created['response_id'];
		$token   = (string) $created['token'];
		$this->set_form_modified_at( $form_id, gmdate( 'Y-m-d H:i:s', strtotime( (string) get_post_meta( $id, Meta_Keys::STARTED_AT, true ) ) - 1 ) );

		$this->assertSame(
			200,
			$this->patch(
				$id,
				$token,
				0,
				array(
					'name'    => 'Ada',
					'company' => 'Analytical Engines',
				)
			)->get_status()
		);
		delete_post_meta( $id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT );

		$patch = $this->patch(
			$id,
			$token,
			1,
			array(
				'message' => 'Hello',
				'summary' => '',
			)
		);
		$this->assertSame( 200, $patch->get_status(), wp_json_encode( $patch->get_data() ) );
		$migrated = get_post_meta( $id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, true );
		$this->assertIsArray( $migrated );
		$service = Plugin::instance()->get_service( 'response' );
		$this->assertInstanceOf( Response_Service::class, $service );
		$this->assertSame( $migrated, $service->get_schema_snapshot( $id ) );
		$this->assertCount( 1, get_post_meta( $id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, false ) );
		$this->assertSame( 200, $this->complete( $id, $token )->get_status() );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_ambiguous_legacy_draft_fails_closed_and_preserves_answers(): void {
		$form_id = $this->create_form();
		$created = $this->create_draft( $form_id );
		$id      = (int) $created['response_id'];
		$token   = (string) $created['token'];

		$this->assertSame(
			200,
			$this->patch(
				$id,
				$token,
				0,
				array(
					'name'    => 'Ada',
					'company' => 'Analytical Engines',
				)
			)->get_status()
		);
		$payload = get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true );
		$history = get_post_meta( $id, Meta_Keys::PAGE_HISTORY, true );
		delete_post_meta( $id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT );
		wp_update_post(
			array(
				'ID'            => $form_id,
				'post_content'  => '<!-- wp:pwforms/textarea {"fieldKey":"replacement","label":"Replacement"} /-->',
				'post_modified' => gmdate( 'Y-m-d H:i:s', time() + 5 ),
			)
		);

		$patch = $this->patch(
			$id,
			$token,
			1,
			array(
				'message' => 'Hello',
				'summary' => '',
			)
		);
		$this->assertSame( 409, $patch->get_status() );
		$this->assertSame( 'pwforms_response_schema_unavailable', $patch->get_data()['code'] );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( $payload, get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( $history, get_post_meta( $id, Meta_Keys::PAGE_HISTORY, true ) );
	}

	public function test_same_timestamp_legacy_mutation_fails_closed_and_preserves_answers(): void {
		$form_id = $this->create_form();
		$created = $this->create_draft( $form_id );
		$id      = (int) $created['response_id'];
		$token   = (string) $created['token'];

		$this->assertSame(
			200,
			$this->patch(
				$id,
				$token,
				0,
				array(
					'name'    => 'Ada',
					'company' => 'Analytical Engines',
				)
			)->get_status()
		);
		$payload = get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true );
		$history = get_post_meta( $id, Meta_Keys::PAGE_HISTORY, true );
		delete_post_meta( $id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT );
		wp_update_post(
			array(
				'ID'           => $form_id,
				'post_content' => '<!-- wp:pwforms/textarea {"fieldKey":"replacement","label":"Replacement"} /-->',
			)
		);
		$this->set_form_modified_at( $form_id, (string) get_post_meta( $id, Meta_Keys::STARTED_AT, true ) );

		$patch = $this->patch(
			$id,
			$token,
			1,
			array(
				'message' => 'Hello',
				'summary' => '',
			)
		);
		$this->assertSame( 409, $patch->get_status() );
		$this->assertSame( 'pwforms_response_schema_unavailable', $patch->get_data()['code'] );
		$this->assertSame( $payload, get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( $history, get_post_meta( $id, Meta_Keys::PAGE_HISTORY, true ) );
	}

	public function test_present_empty_or_scalar_snapshot_never_migrates_and_preserves_answers(): void {
		foreach ( array( 'empty', 'scalar' ) as $corruption ) {
			$form_id = $this->create_form();
			$created = $this->create_draft( $form_id );
			$id      = (int) $created['response_id'];
			$token   = (string) $created['token'];

			$this->assertSame(
				200,
				$this->patch(
					$id,
					$token,
					0,
					array(
						'name'    => 'Ada',
						'company' => 'Analytical Engines',
					)
				)->get_status()
			);
			$payload = get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true );
			$history = get_post_meta( $id, Meta_Keys::PAGE_HISTORY, true );
			if ( 'empty' === $corruption ) {
				update_post_meta( $id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, array() );
			} else {
				$this->set_raw_snapshot_meta( $id, 'not-a-snapshot' );
			}

			$this->assertTrue( metadata_exists( 'post', $id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT ), $corruption );
			$patch = $this->patch(
				$id,
				$token,
				1,
				array(
					'message' => 'Hello',
					'summary' => '',
				)
			);
			$this->assertSame( 409, $patch->get_status(), $corruption );
			$this->assertSame( 'pwforms_response_schema_unavailable', $patch->get_data()['code'], $corruption );
			$this->assertSame( $payload, get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ), $corruption );
			$this->assertSame( $history, get_post_meta( $id, Meta_Keys::PAGE_HISTORY, true ), $corruption );
		}
	}

	/** @dataProvider legacy_migration_race_provider */
	public function test_legacy_migration_rejects_drift_and_accepts_a_stable_projected_generation( string $mutation_phase, bool $stable ): void {
		$form_id = $this->create_form();
		$created = $this->create_draft( $form_id );
		$id      = (int) $created['response_id'];
		$before  = $this->original_content();
		$after   = str_replace( '"fieldKey":"message","label":"Message"', '"fieldKey":"replacement","label":"Replacement"', $before );
		delete_post_meta( $id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT );
		$this->set_form_modified_at( $form_id, gmdate( 'Y-m-d H:i:s', strtotime( (string) get_post_meta( $id, Meta_Keys::STARTED_AT, true ) ) - 1 ) );

		$provider   = new class( $mutation_phase, $before, $after ) implements Multilingual_Provider {
			private int $reads    = 0;
			private bool $mutated = false;

			public function __construct( private string $phase, private string $before, private string $after ) {}
			public function register_hooks(): void {}
			public function resolve_form_id( int $form_id, int $context_post_id = 0 ): int {
				unset( $context_post_id );
				return $form_id;
			}
			public function get_form_translation_ids( int $form_id ): array {
				unset( $form_id );
				return array();
			}
			public function get_form_content( int $form_id ): string {
				++$this->reads;
				if ( 'stable-projection' === $this->phase ) {
					return $this->after;
				}
				$mutate = ( 'capture' === $this->phase && 1 === $this->reads ) || ( 'after-capture' === $this->phase && 2 === $this->reads );
				if ( ! $mutate ) {
					return $this->mutated ? $this->after : $this->before;
				}

				global $wpdb;
				$wpdb->update(
					$wpdb->posts,
					array( 'post_content' => $this->after ),
					array( 'ID' => $form_id ),
					array( '%s' ),
					array( '%d' )
				);
				clean_post_cache( $form_id );
				$this->mutated = true;

				return $this->after;
			}
			public function add_language_query_arg( array $query_args, int $context_post_id = 0 ): array {
				unset( $context_post_id );
				return $query_args;
			}
		};
		$parser     = new Form_Schema_Parser( null, null, $provider );
		$email      = new Email_Service();
		$submission = new Submission_Service( $parser, $email );
		$service    = new Response_Service(
			$email,
			$submission,
			$parser,
			new Field_Page_Validator( $submission ),
			schema_snapshot: new Response_Schema_Snapshot( $parser )
		);
		$payload    = get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true );
		$history    = get_post_meta( $id, Meta_Keys::PAGE_HISTORY, true );

		$result = $service->get_schema_snapshot( $id );
		if ( $stable ) {
			$this->assertIsArray( $result );
			$this->assertArrayHasKey( 'replacement', $result['schema'] );
			$this->assertCount( 1, get_post_meta( $id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, false ) );
		} else {
			$this->assertWPError( $result );
			$this->assertSame( 'pwforms_response_schema_unavailable', $result->get_error_code() );
			$this->assertFalse( metadata_exists( 'post', $id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT ) );
		}
		$this->assertSame( $payload, get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( $history, get_post_meta( $id, Meta_Keys::PAGE_HISTORY, true ) );
	}

	/** @return array<string, array{string,bool}> */
	public function legacy_migration_race_provider(): array {
		return array(
			'mutation on capture read'       => array( 'capture', false ),
			'mutation after capture compile' => array( 'after-capture', false ),
			'stable external projection'     => array( 'stable-projection', true ),
		);
	}

	public function test_stored_payload_outside_the_pinned_schema_is_never_silently_intersected(): void {
		$form_id = $this->create_form();
		$created = $this->create_draft( $form_id );
		$id      = (int) $created['response_id'];
		$token   = (string) $created['token'];

		$this->assertSame(
			200,
			$this->patch(
				$id,
				$token,
				0,
				array(
					'name'    => 'Ada',
					'company' => 'Analytical Engines',
				)
			)->get_status()
		);
		$payload               = get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true );
		$payload['unexpected'] = 'must survive the conflict';
		update_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, $payload );

		$patch = $this->patch(
			$id,
			$token,
			1,
			array(
				'message' => 'Hello',
				'summary' => '',
			)
		);
		$this->assertSame( 409, $patch->get_status() );
		$this->assertSame( 'pwforms_response_schema_mismatch', $patch->get_data()['code'] );
		$this->assertSame( $payload, get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}

	private function create_form( bool $with_password = false ): int {
		$content = $this->original_content();
		if ( $with_password ) {
			$content = str_replace(
				'<!-- /wp:pwforms/page -->',
				'<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password","defaultValue":"must-not-freeze"} /--><!-- /wp:pwforms/page -->',
				$content,
				$count
			);
		}

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Pinned generation form',
				'post_content' => $content,
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );

		return (int) $form_id;
	}

	private function original_content(): string {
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
		$tokens = Plugin::instance()->get_service( 'render_generation' );
		if ( ! $tokens instanceof Render_Generation_Token ) {
			throw new RuntimeException( 'The render-generation service is unavailable.' );
		}
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $tokens->issue( $form_id ),
			)
		);

		return rest_do_request( $request )->get_data();
	}

	private function patch( int $id, string $token, int $page, array $values ): WP_REST_Response {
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

	private function complete( int $id, string $token ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses/' . $id . '/complete' );
		$request->set_header( 'X-PWForms-Token', $token );

		return rest_do_request( $request );
	}

	private function set_form_modified_at( int $form_id, string $timestamp ): void {
		global $wpdb;

		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => $timestamp,
				'post_modified_gmt' => $timestamp,
			),
			array( 'ID' => $form_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
		clean_post_cache( $form_id );
	}

	private function set_raw_snapshot_meta( int $response_id, string $value ): void {
		global $wpdb;

		$wpdb->update(
			$wpdb->postmeta,
			array( 'meta_value' => $value ),
			array(
				'post_id'  => $response_id,
				'meta_key' => Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT,
			),
			array( '%s' ),
			array( '%d', '%s' )
		);
		wp_cache_delete( $response_id, 'post_meta' );
	}
}
