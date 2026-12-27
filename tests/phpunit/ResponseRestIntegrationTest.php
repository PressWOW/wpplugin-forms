<?php
/**
 * Draft/response (multi-page) REST integration tests.
 *
 * Proves the unified lazy-draft flow end to end: lazy create, per-page
 * persistence, per-page validation, token enforcement, completion + email
 * (ONLY on complete), the single-page combined fast path (no lingering draft),
 * abandoned-draft has no email, back-then-edit history pruning, and the legacy
 * /submissions alias.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Admin\Meta_Registrar;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Plugin;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\REST\Response_Controller;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Actions\Email_Action;
use PressWOW\Forms\Services\Actions\Webhook_Action;
use PressWOW\Forms\Services\Branching_Service;
use PressWOW\Forms\Services\Client_IP;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Embed_Settings_Resolver;
use PressWOW\Forms\Services\Field_Page_Validator;
use PressWOW\Forms\Services\Field_Key;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Response_Service;
use PressWOW\Forms\Services\Response_Schema_Snapshot;
use PressWOW\Forms\Services\Render_Generation_Token;
use PressWOW\Forms\Services\Submission_Details;
use PressWOW\Forms\Services\Submission_Service;

/**
 * @covers \PressWOW\Forms\REST\Response_Controller
 * @covers \PressWOW\Forms\Services\Response_Service
 * @covers \PressWOW\Forms\Services\Field_Page_Validator
 */
final class ResponseRestIntegrationTest extends WP_UnitTestCase {
	private const OVERRIDE_EMBED_ID = '40000000-0000-4000-8000-000000000001';

	private const TEST_IP = '203.0.113.55';

	private bool $remote_addr_was_set = false;

	private string $previous_remote_addr = '';

	/**
	 * Number of wp_mail calls captured this test.
	 *
	 * @var int
	 */
	private int $mail_count = 0;

	public function set_up(): void {
		parent::set_up();

		$this->remote_addr_was_set  = isset( $_SERVER['REMOTE_ADDR'] );
		$this->previous_remote_addr = $this->remote_addr_was_set ? (string) $_SERVER['REMOTE_ADDR'] : '';
		$_SERVER['REMOTE_ADDR']     = self::TEST_IP;
		$this->mail_count           = 0;
		if ( class_exists( 'Akismet' ) ) {
			\Akismet::$api_key  = '';
			\Akismet::$response = array( '', 'false' );
		}
		delete_option( \PressWOW\Forms\Admin\Settings_Page::OPTION_NAME );

		add_filter(
			'pre_wp_mail',
			function ( $short_circuit ) {
				unset( $short_circuit );
				++$this->mail_count;
				return true;
			}
		);
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_wp_mail' );
		remove_all_actions( 'pwforms_submission_stored' );
		remove_all_actions( 'pwforms_spam_detected' );
		remove_all_actions( 'pwforms_actions_completed' );
		remove_all_actions( 'pwforms_action_run' );
		remove_all_filters( 'wp_insert_post_empty_content' );
		if ( class_exists( 'Akismet' ) ) {
			\Akismet::$api_key  = '';
			\Akismet::$response = array( '', 'false' );
		}
		if ( $this->remote_addr_was_set ) {
			$_SERVER['REMOTE_ADDR'] = $this->previous_remote_addr;
		} else {
			unset( $_SERVER['REMOTE_ADDR'] );
		}

		parent::tear_down();
	}

	/**
	 * Create a two-page form: page 0 = name (required), page 1 = message.
	 *
	 * @return int Form ID.
	 */
	private function create_two_page_form(): int {
		$content =
			'<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","validationRules":[{"id":"6f657049-8620-4217-841e-a9c6e73863f7","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
			. '<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- /wp:pwforms/buttons -->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} -->'
			. '<!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /-->'
			. '<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Back","action":"previous"} /--><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->'
			. '<!-- /wp:pwforms/page -->';

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Two Page Form',
				'post_content' => $content,
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );
		update_post_meta( $form_id, Meta_Keys::REDIRECT_URL, 'https://example.org/thanks/' );

		return (int) $form_id;
	}

	/** Create a route with hidden first/last pages and a conditional middle page. */
	private function create_visible_route_form(): int {
		$content =
			'<!-- wp:pwforms/page {"pageIndex":0,"visibilityCondition":"=false"} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"hidden_first","label":"Hidden first","validationRules":[{"id":"c736a91c-191c-44c1-87a3-0d975b854d65","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"gate","label":"Gate"} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page ' . wp_json_encode(
				array(
					'pageIndex'           => 2,
					'visibilityCondition' => '=isNotEmpty(%gate%)',
				),
				JSON_HEX_QUOT
			) . ' -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"details","label":"Details","validationRules":[{"id":"52978982-ffb4-4de3-879c-748b6f5f316a","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":3,"visibilityCondition":"=false"} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"hidden_last","label":"Hidden last","validationRules":[{"id":"f7b35012-8626-4708-8249-fdfcb2fc5bd8","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
			. '<!-- /wp:pwforms/page -->';

		return (int) self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Visible Route Form',
				'post_content' => $content,
			)
		);
	}

	/**
	 * Create a single-page form.
	 *
	 * @return int Form ID.
	 */
	private function create_single_page_form(): int {
		$content =
			'<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","validationRules":[{"id":"da592b1f-3c90-4936-826e-4531ccc4c578","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->'
			. '<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->'
			. '<!-- /wp:pwforms/page -->';

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Single Page Form',
				'post_content' => $content,
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );
		update_post_meta( $form_id, Meta_Keys::REDIRECT_URL, 'https://example.org/thanks/' );

		return (int) $form_id;
	}

	private function create_single_page_formula_form(): int {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Single Page Formula Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"source","label":"Source"} /-->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"double","label":"Double","defaultValue":"=%source% + %source%"} /-->',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );

		return (int) $form_id;
	}

	/** Create a single-page form whose required content is effectively hidden. */
	private function create_all_hidden_form(): int {
		return (int) self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'All Hidden Form',
				'post_content' => '<!-- wp:pwforms/page {"pageIndex":0,"visibilityCondition":"=false"} -->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"secret","label":"Secret","validationRules":[{"id":"b1186cbd-0dc7-4a3d-8628-227bbbe425c6","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
					. '<!-- /wp:pwforms/page -->',
			)
		);
	}

	/**
	 * Create a three-page calculated chain: source -> double -> summary.
	 */
	private function create_formula_page_form(): int {
		$content =
			'<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"source","label":"Source","validationRules":[{"id":"de10a8cd-5fcf-48dc-8432-df800b22891d","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"double","label":"Double","defaultValue":"=%source% + %source%","validationRules":[{"id":"4816daf5-5ee9-41b3-8b6c-28e098c68e60","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":2} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"summary","label":"Summary","defaultValue":"Result: (=%double%)","validationRules":[{"id":"97de8eb1-4dfd-4cab-8b62-34c5c6eda5ae","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
			. '<!-- /wp:pwforms/page -->';

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Formula Page Form',
				'post_content' => $content,
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );

		return (int) $form_id;
	}

	/**
	 * Create a calculated chain whose derived keys are percent-encoded UTF-8.
	 */
	private function create_encoded_formula_page_form(): int {
		$content =
			'<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield ' . wp_json_encode(
				array(
					'label'           => '数量',
					'validationRules' => array(
						array(
							'id'          => '00000000-0000-4000-8000-000000000201',
							'type'        => 'required',
							'parameters'  => array(),
							'messageMode' => 'default',
							'message'     => '',
						),
					),
				),
				JSON_UNESCAPED_UNICODE
			) . ' /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} -->'
			. '<!-- wp:pwforms/textfield ' . wp_json_encode(
				array(
					'label'           => '合計',
					'defaultValue'    => '=%数量% + %数量%',
					'validationRules' => array(
						array(
							'id'          => '00000000-0000-4000-8000-000000000202',
							'type'        => 'required',
							'parameters'  => array(),
							'messageMode' => 'default',
							'message'     => '',
						),
					),
				),
				JSON_UNESCAPED_UNICODE
			) . ' /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":2} -->'
			. '<!-- wp:pwforms/textfield ' . wp_json_encode(
				array(
					'label'           => '概要',
					'defaultValue'    => 'Result: (=%合計%)',
					'validationRules' => array(
						array(
							'id'          => '00000000-0000-4000-8000-000000000203',
							'type'        => 'required',
							'parameters'  => array(),
							'messageMode' => 'default',
							'message'     => '',
						),
					),
				),
				JSON_UNESCAPED_UNICODE
			) . ' /-->'
			. '<!-- /wp:pwforms/page -->';

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Encoded Formula Page Form',
				'post_content' => $content,
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );

		return (int) $form_id;
	}

	private function count_submissions( string $status = 'any' ): int {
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

	private function create_draft( int $form_id, int $source_id = 0, string $embed_id = '', string $attempt_id = '' ): array {
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$params  = array(
			'form_id'          => $form_id,
			'generation_token' => $this->generation_token( $form_id, $source_id, $embed_id ),
		);
		if ( $source_id > 0 ) {
			$params['source_id'] = $source_id;
			$params['embed_id']  = $embed_id;
		}
		if ( '' !== $attempt_id ) {
			$params['attempt_id'] = $attempt_id;
		}
		$request->set_body_params( $params );

		$response = rest_do_request( $request );

		return array( $response, $response->get_data() );
	}

	private function generation_token( int $form_id, int $source_id = 0, string $embed_id = '' ): string {
		$tokens = Plugin::instance()->get_service( 'render_generation' );
		$this->assertInstanceOf( Render_Generation_Token::class, $tokens );
		$token = $tokens->issue( $form_id, $source_id, $embed_id );
		$this->assertNotSame( '', $token );

		return $token;
	}

	/**
	 * Create a public host post embedding a two-page form, overriding the actions.
	 *
	 * @param int    $form_id   Form ID.
	 * @param string $recipient Overridden recipient email.
	 * @return int Host post ID.
	 */
	private function create_overriding_host( int $form_id, string $recipient ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_title'   => 'Embedded Form Page',
				'post_content' => '<!-- wp:pwforms/form ' . wp_json_encode(
					array(
						'formId'          => $form_id,
						'embedId'         => self::OVERRIDE_EMBED_ID,
						'overrideActions' => true,
						'actions'         => array(
							array(
								'type'         => 'email',
								'to'           => $recipient,
								'subject'      => 'Overridden draft',
								'fromName'     => '',
								'replyToField' => '',
							),
						),
					)
				) . ' /-->',
			)
		);
	}

	private function patch_page( int $id, string $token, int $page_index, array $values, array $touched_fields = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'PATCH', '/pwforms/v1/responses/' . $id );
		if ( '' !== $token ) {
			$request->set_header( 'X-PWForms-Token', $token );
		}
		$request->set_body_params(
			array(
				'page_index'     => $page_index,
				'values'         => $values,
				'touched_fields' => $touched_fields,
			)
		);

		return rest_do_request( $request );
	}

	public function test_page_save_failure_stays_private_and_converges_on_retry(): void {
		$form_id       = $this->create_two_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$token         = (string) $created['token'];
		$blocked       = false;
		$stored_count  = 0;
		$action_count  = 0;
		$block_once    = static function ( mixed $check, int $object_id, string $meta_key ) use ( $id, &$blocked ): mixed {
			if ( ! $blocked && $id === $object_id && Meta_Keys::SUBMISSION_LABELS === $meta_key ) {
				$blocked = true;
				return false;
			}

			return $check;
		};
		add_filter( 'update_post_metadata', $block_once, 10, 3 );
		add_action(
			'pwforms_submission_stored',
			static function () use ( &$stored_count ): void {
				++$stored_count;
			}
		);
		add_action(
			'pwforms_action_run',
			static function () use ( &$action_count ): void {
				++$action_count;
			}
		);

		try {
			$failed = $this->patch_page( $id, $token, 0, array( 'name' => 'Ada' ) );
		} finally {
			remove_filter( 'update_post_metadata', $block_once, 10 );
		}

		$this->assertTrue( $blocked );
		$this->assertSame( 500, $failed->get_status() );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( 0, $stored_count );
		$this->assertSame( 0, $action_count );

		$retried = $this->patch_page( $id, $token, 0, array( 'name' => 'Ada' ) );
		$this->assertSame( 200, $retried->get_status(), wp_json_encode( $retried->get_data() ) );
		$this->assertSame( array( 'name' => 'Ada' ), get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( array( 'name' => 'Name' ), get_post_meta( $id, Meta_Keys::SUBMISSION_LABELS, true ) );
		$this->assertSame( array( 0 ), get_post_meta( $id, Meta_Keys::PAGE_HISTORY, true ) );
		$this->assertSame( 0, (int) get_post_meta( $id, Meta_Keys::CURRENT_PAGE, true ) );
		$this->assertStringContainsString( '<strong>Name:</strong><br>Ada', (string) get_post_field( 'post_content', $id ) );
		$this->assertSame( 0, $stored_count );
		$this->assertSame( 0, $action_count );
	}

	private function complete( int $id, string $token ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses/' . $id . '/complete' );
		if ( '' !== $token ) {
			$request->set_header( 'X-PWForms-Token', $token );
		}

		return rest_do_request( $request );
	}

	// --- Create ----------------------------------------------------------

	public function test_create_returns_draft_token_and_page_count(): void {
		$form_id             = $this->create_two_page_form();
		[ $response, $data ] = $this->create_draft( $form_id );

		$this->assertSame( 201, $response->get_status() );
		$generation = get_post_meta( (int) $data['response_id'], Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, true );
		$this->assertIsArray( $generation );
		$this->assertSame( Response_Schema_Snapshot::VERSION, $generation['version'] );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $generation['digest'] );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- The test independently reconstructs the inert snapshot body size; it never unserializes data.
		$this->assertSame( strlen( serialize( array_intersect_key( $generation, array_flip( array( 'schema', 'pages', 'blocks' ) ) ) ) ), $generation['size'] );
		$this->assertLessThanOrEqual( 524288, $generation['size'] );
		$this->assertArrayHasKey( 'response_id', $data );
		$this->assertArrayHasKey( 'token', $data );
		$this->assertSame( 2, $data['page_count'] );
		$this->assertSame( 32, strlen( $data['token'] ) );

		$draft = get_post( $data['response_id'] );
		$this->assertInstanceOf( WP_Post::class, $draft );
		$this->assertSame( 'draft', $draft->post_status );
		$this->assertSame( 0, $this->mail_count, 'Create must not send email.' );
		$this->assertEmpty( get_post_meta( $data['response_id'], Meta_Keys::SUBMISSION_FINAL_PAYLOAD, true ) );
		$this->assertEmpty( get_post_meta( $data['response_id'], Meta_Keys::SUBMISSION_FINAL_LABELS, true ) );
	}

	public function test_response_creation_rejects_missing_tampered_and_stale_generation_tokens_without_drafts(): void {
		$missing_form = $this->create_two_page_form();
		$missing      = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$missing->set_body_params( array( 'form_id' => $missing_form ) );

		$tampered_form = $this->create_two_page_form();
		$tampered      = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$tampered->set_body_params(
			array(
				'form_id'          => $tampered_form,
				'generation_token' => $this->generation_token( $tampered_form ) . 'x',
			)
		);

		$stale_form = $this->create_two_page_form();
		$stale      = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$stale->set_body_params(
			array(
				'form_id'          => $stale_form,
				'generation_token' => $this->generation_token( $stale_form ),
			)
		);
		wp_update_post(
			array(
				'ID'           => $stale_form,
				'post_content' => str_replace( '"label":"Name"', '"label":"Changed name"', (string) get_post_field( 'post_content', $stale_form ) ),
			)
		);

		foreach ( array( $missing, $tampered, $stale ) as $request ) {
			$response = rest_do_request( $request );
			$this->assertSame( 409, $response->get_status() );
			$this->assertSame( 'pwforms_render_generation_conflict', $response->get_data()['code'] );
		}
		$this->assertSame( 0, $this->count_submissions( 'draft' ) );
	}

	public function test_draft_creation_is_not_rate_limited(): void {
		$form_id = $this->create_two_page_form();

		[ $response, $data ] = $this->create_draft( $form_id );

		$this->assertSame( 201, $response->get_status() );
		$this->assertArrayHasKey( 'response_id', $data );
		$this->assertArrayHasKey( 'token', $data );
		$this->assertSame( 1, $this->count_submissions( 'draft' ) );
	}

	// --- Per-page save + persistence ------------------------------------

	public function test_patch_persists_values_and_returns_next_page(): void {
		$form_id       = $this->create_two_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];

		$response = $this->patch_page( $id, $created['token'], 0, array( 'name' => 'Ada Lovelace' ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $data['success'] );
		$this->assertSame( 0, $data['page_index'] );
		$this->assertSame( 1, $data['next_page_index'] );
		$this->assertFalse( $data['is_last_page'] );
		$this->assertStringContainsString( 'pwforms-page', $data['next_page_html'] );

		// Values persisted to the draft on the page switch.
		$payload = get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true );
		$this->assertSame( 'Ada Lovelace', $payload['name'] );
		$this->assertSame( 0, (int) get_post_meta( $id, Meta_Keys::CURRENT_PAGE, true ) );
		$this->assertSame( 0, $this->mail_count, 'Saving a page must not send email.' );
	}

	public function test_structured_values_are_canonical_in_page_drafts_and_final_payload(): void {
		$content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"qty","label":"Qty","inputType":"number"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"date","label":"Date","inputType":"date","formatPattern":"DD.MM.YYYY"} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"time","label":"Time","inputType":"time","formatPattern":"HH:MM AM/PM"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"amount","label":"Amount","inputType":"currency","decimalPlaces":2,"decimalSeparator":",","groupingSeparator":" ","currencySymbol":"CHF"} /-->'
			. '<!-- /wp:pwforms/page -->';
		$form_id = (int) self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Structured Page Form',
				'post_content' => $content,
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );

		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$token         = (string) $created['token'];

		$first = $this->patch_page(
			$id,
			$token,
			0,
			array(
				'qty'  => '-0007',
				'date' => '29.02.2024',
			)
		);
		$this->assertSame( 200, $first->get_status() );
		$this->assertSame(
			array(
				'qty'  => '-7',
				'date' => '2024-02-29',
			),
			get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true )
		);

		$second = $this->patch_page(
			$id,
			$token,
			1,
			array(
				'time'   => '12:05 AM',
				'amount' => 'CHF 1 234,50',
			)
		);
		$this->assertSame( 200, $second->get_status() );
		$this->assertSame(
			array(
				'qty'    => '-7',
				'date'   => '2024-02-29',
				'time'   => '00:05',
				'amount' => '1234.5',
			),
			get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true )
		);

		$completed = $this->complete( $id, $token );
		$this->assertSame( 200, $completed->get_status() );
		$this->assertSame(
			array(
				'qty'    => '-7',
				'date'   => '2024-02-29',
				'time'   => '00:05',
				'amount' => '1234.5',
			),
			get_post_meta( $id, Meta_Keys::SUBMISSION_FINAL_PAYLOAD, true )
		);
	}

	public function test_visible_route_enforces_first_page_and_skips_hidden_pages(): void {
		$form_id       = $this->create_visible_route_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];

		$skipped = $this->patch_page( $id, $created['token'], 0, array( 'hidden_first' => 'tampered' ) );
		$this->assertSame( 409, $skipped->get_status() );
		$this->assertSame( 'pwforms_invalid_page_route', $skipped->get_data()['code'] );

		$first = $this->patch_page( $id, $created['token'], 1, array( 'gate' => 'yes' ) );
		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( 2, $first->get_data()['next_page_index'] );
		$this->assertSame( array( 1, 2 ), $first->get_data()['visible_page_indexes'] );
		$this->assertStringContainsString( 'data-page-index="2"', $first->get_data()['next_page_html'] );
		$this->assertStringContainsString( 'name="details"', $first->get_data()['next_page_html'] );

		$last = $this->patch_page( $id, $created['token'], 2, array( 'details' => 'Visible' ) );
		$this->assertSame( 200, $last->get_status() );
		$this->assertTrue( $last->get_data()['is_last_page'] );
		$this->assertSame( array( 1, 2 ), get_post_meta( $id, Meta_Keys::PAGE_HISTORY, true ) );
		$this->assertSame(
			array(
				'gate'    => 'yes',
				'details' => 'Visible',
			),
			get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true )
		);

		$complete = $this->complete( $id, $created['token'] );
		$this->assertSame( 200, $complete->get_status() );
	}

	public function test_rejects_a_visible_page_that_is_not_first_visited_or_authoritative_next(): void {
		$form_id       = $this->create_formula_page_form();
		[ , $created ] = $this->create_draft( $form_id );

		$response = $this->patch_page(
			(int) $created['response_id'],
			$created['token'],
			2,
			array( 'summary' => 'Forged visible page' )
		);

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'pwforms_invalid_page_route', $response->get_data()['code'] );
		$this->assertSame( 0, $this->count_submissions( 'publish' ) );
		$this->assertEmpty(
			get_post_meta( (int) $created['response_id'], Meta_Keys::PAGE_HISTORY, true )
		);
	}

	public function test_changed_visibility_prunes_forward_page_values_and_history(): void {
		$form_id       = $this->create_visible_route_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];

		$this->patch_page( $id, $created['token'], 1, array( 'gate' => 'yes' ) );
		$this->patch_page( $id, $created['token'], 2, array( 'details' => 'Stale' ) );
		$edited = $this->patch_page( $id, $created['token'], 1, array( 'gate' => '' ) );

		$this->assertSame( 200, $edited->get_status() );
		$this->assertTrue( $edited->get_data()['is_last_page'] );
		$this->assertNull( $edited->get_data()['next_page_index'] );
		$this->assertSame( array( 1 ), $edited->get_data()['visible_page_indexes'] );
		$this->assertSame( array( 1 ), get_post_meta( $id, Meta_Keys::PAGE_HISTORY, true ) );
		$this->assertSame( array( 'gate' => '' ), get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( array( 'gate' => 'Gate' ), get_post_meta( $id, Meta_Keys::SUBMISSION_LABELS, true ) );
	}

	public function test_page_save_recalculates_untouched_fields_from_earlier_pages(): void {
		$form_id       = $this->create_formula_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];

		$page_zero = $this->patch_page( $id, $created['token'], 0, array( 'source' => '4' ) );
		$this->assertMatchesRegularExpression( '/name="double"[\s\S]*?value="8"/', $page_zero->get_data()['next_page_html'] );
		$response = $this->patch_page( $id, $created['token'], 1, array( 'double' => 'client tampering' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '8', get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true )['double'] );
		$this->assertSame( array(), get_post_meta( $id, Meta_Keys::TOUCHED_FIELDS, true ) );
	}

	public function test_direct_retry_accepts_the_same_touched_calculated_payload(): void {
		$form_id    = $this->create_single_page_formula_form();
		$attempt_id = '13000000-0000-4000-8000-000000000001';
		$request    = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->generation_token( $form_id ),
				'attempt_id'       => $attempt_id,
				'values'           => array( 'source' => '4', 'double' => '9' ),
				'touched_fields'   => array( 'double' ),
			)
		);

		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$submissions = get_posts( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'posts_per_page' => -1, 'fields' => 'ids' ) );
		$this->assertCount( 1, $submissions );
		$this->assertSame( '9', get_post_meta( (int) $submissions[0], Meta_Keys::SUBMISSION_PAYLOAD, true )['double'] );
	}

	public function test_page_save_keeps_the_pinned_schema_labels_after_a_live_label_and_formula_edit(): void {
		$form_id       = $this->create_formula_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];

		$this->patch_page( $id, $created['token'], 0, array( 'source' => '4' ) );

		$updated_content =
			'<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"source","label":"Amount","validationRules":[{"id":"53fbf7d8-6992-49b8-8d07-c92dc46ffc56","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"double","label":"Double","defaultValue":"=%Amount% + %Amount%","validationRules":[{"id":"70181694-ea8f-4c5c-85d3-b7c1f9ec2258","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":2} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"summary","label":"Summary","defaultValue":"Result: (=%double%)","validationRules":[{"id":"4d0f95fa-edca-4bd2-84eb-103fa0087dad","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
			. '<!-- /wp:pwforms/page -->';
		wp_update_post(
			array(
				'ID'           => $form_id,
				'post_content' => $updated_content,
			)
		);

		$response = $this->patch_page( $id, $created['token'], 1, array( 'double' => 'client tampering' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'source' => '4',
				'double' => '8',
			),
			get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true )
		);
		$labels = get_post_meta( $id, Meta_Keys::SUBMISSION_LABELS, true );
		$this->assertSame( 'Source', $labels['source'] );
		$this->assertSame( 'Double', $labels['double'] );
		$this->assertSame( array( 0, 1 ), get_post_meta( $id, Meta_Keys::PAGE_HISTORY, true ) );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}

	/**
	 * @dataProvider response_generation_mutations
	 */
	public function test_schema_page_and_consumer_drift_complete_against_the_pinned_generation( string $mutation ): void {
		$form_id       = $this->create_formula_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$token         = $created['token'];

		$this->assertSame( 200, $this->patch_page( $id, $token, 0, array( 'source' => '4' ) )->get_status() );
		$content = (string) get_post_field( 'post_content', $form_id );
		wp_update_post(
			array(
				'ID'           => $form_id,
				'post_content' => $this->mutate_generation_content( $mutation, $content ),
			)
		);

		$patch = $this->patch_page( $id, $token, 1, array( 'double' => '8' ) );
		$this->assertSame( 200, $patch->get_status() );
		$this->assertSame( 200, $this->patch_page( $id, $token, 2, array( 'summary' => 'ignored' ) )->get_status() );
		$complete = $this->complete( $id, $token );
		$this->assertSame( 200, $complete->get_status() );
		$this->assertSame(
			array(
				'source'  => '4',
				'double'  => '8',
				'summary' => 'Result: 8',
			),
			get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true )
		);
		$this->assertSame(
			array(
				'source'  => 'Source',
				'double'  => 'Double',
				'summary' => 'Summary',
			),
			get_post_meta( $id, Meta_Keys::SUBMISSION_LABELS, true )
		);
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( 1, $this->mail_count );
		$this->assertStringContainsString( '<strong>Source:</strong><br>4', (string) get_post_field( 'post_content', $id ) );
	}

	/** @return array<string, array{string}> */
	public static function response_generation_mutations(): array {
		return array(
			'remove accepted field' => array( 'remove_field' ),
			'rename field key'      => array( 'rename_field' ),
			'retype field'          => array( 'retype_field' ),
			'reorder pages'         => array( 'reorder_pages' ),
			'remove a page'         => array( 'remove_page' ),
			'change required rule'  => array( 'required' ),
			'change visibility'     => array( 'visibility' ),
			'change formula'        => array( 'formula' ),
		);
	}

	private function mutate_generation_content( string $mutation, string $content ): string {
		if ( 'reorder_pages' === $mutation || 'remove_page' === $mutation ) {
			preg_match_all( '/<!-- wp:pwforms\/page .*?<!-- \/wp:pwforms\/page -->/s', $content, $matches );
			$this->assertCount( 3, $matches[0] );

			return 'reorder_pages' === $mutation
				? $matches[0][1] . $matches[0][0] . $matches[0][2]
				: $matches[0][0] . $matches[0][1];
		}

		return match ( $mutation ) {
			'remove_field' => preg_replace( '/<!-- wp:pwforms\/textfield \{"fieldKey":"source".*?\/-->/s', '', $content, 1 ) ?? $content,
			'rename_field' => str_replace( '"fieldKey":"source"', '"fieldKey":"renamed_source"', $content ),
			'retype_field' => str_replace( 'wp:pwforms/textfield {"fieldKey":"double"', 'wp:pwforms/textarea {"fieldKey":"double"', $content ),
			'required' => str_replace( '"type":"required"', '"type":"email_format"', $content ),
			'visibility' => str_replace( '<!-- wp:pwforms/page {"pageIndex":1}', '<!-- wp:pwforms/page {"pageIndex":1,"visibilityCondition":"=false"}', $content ),
			'formula' => str_replace( '=%source% + %source%', '=%source% + 100', $content ),
			default => $content,
		};
	}

	public function test_completion_uses_the_pinned_payload_for_actions_summaries_and_hooks_after_drift(): void {
		$form_id       = $this->create_two_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$token         = $created['token'];

		$this->assertSame( 200, $this->patch_page( $id, $token, 0, array( 'name' => 'Accepted first page' ) )->get_status() );
		$this->assertSame( 200, $this->patch_page( $id, $token, 1, array( 'message' => 'Accepted second page' ) )->get_status() );
		$before_payload = get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true );
		$content        = (string) get_post_field( 'post_content', $form_id );
		wp_update_post(
			array(
				'ID'           => $form_id,
				'post_content' => str_replace( '"fieldKey":"name"', '"fieldKey":"renamed_name"', $content ),
			)
		);

		$stored_fired           = 0;
		$action_context_payload = null;
		add_action(
			'pwforms_submission_stored',
			static function () use ( &$stored_fired ): void {
				++$stored_fired;
				throw new RuntimeException( 'Synthetic response stored observer failure.' );
			}
		);
		add_action(
			'pwforms_action_run',
			static function ( string $type, array $config, Action_Result $result, Action_Context $context ) use ( &$action_context_payload ): void {
				unset( $type, $config, $result );
				$action_context_payload = $context->payload;
			},
			10,
			4
		);
		$response = $this->complete( $id, $token );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $before_payload, get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( 1, $stored_fired );
		$this->assertSame( 1, $this->mail_count );
		$this->assertSame( $before_payload, $action_context_payload );
		$this->assertStringContainsString( '<strong>Name:</strong><br>Accepted first page', (string) get_post_field( 'post_content', $id ) );
	}

	public function test_snapshot_is_private_bounded_integrity_checked_and_contains_no_password_default(): void {
		$secret        = 'Never persist this Password default';
		$content       = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password","defaultValue":"' . esc_attr( $secret ) . '"} /-->'
			. '<!-- /wp:pwforms/page -->';
		$form_id       = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Snapshot privacy',
				'post_content' => $content,
			)
		);
		[ , $created ] = $this->create_draft( (int) $form_id );
		$id            = (int) $created['response_id'];
		$snapshot      = get_post_meta( $id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, true );

		$this->assertIsArray( $snapshot );
		$this->assertLessThanOrEqual( 524288, (int) $snapshot['size'] );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Whole inert snapshot scan proves no authored password default survives in any nested member.
		$this->assertStringNotContainsString( $secret, serialize( $snapshot ) );
		$this->assertFalse( $this->meta_is_rest_visible( Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT ) );

		$snapshot['schema']['password']['label'] = 'Tampered';
		update_post_meta( $id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, $snapshot );
		$response = $this->patch_page( $id, $created['token'], 0, array() );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'pwforms_response_schema_unavailable', $response->get_data()['code'] );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}

	public function test_legacy_draft_without_generation_keeps_the_compatibility_path(): void {
		$form_id       = $this->create_two_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$modified_gmt  = get_gmt_from_date( (string) get_post_field( 'post_modified', $form_id ) );
		$started_at    = get_date_from_gmt( gmdate( 'Y-m-d H:i:s', strtotime( $modified_gmt . ' UTC' ) + 1 ) );
		update_post_meta( $id, Meta_Keys::STARTED_AT, $started_at );

		delete_post_meta( $id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT );
		$this->assertSame( 200, $this->patch_page( $id, $created['token'], 0, array( 'name' => 'Legacy Ada' ) )->get_status() );
		$this->assertSame( 200, $this->patch_page( $id, $created['token'], 1, array( 'message' => 'Legacy path' ) )->get_status() );
		$this->assertSame( 200, $this->complete( $id, $created['token'] )->get_status() );
		$this->assertSame(
			array(
				'name'    => 'Legacy Ada',
				'message' => 'Legacy path',
			),
			get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true )
		);
	}

	public function test_page_touched_subset_is_replaced_and_empty_list_restores_calculation(): void {
		$form_id       = $this->create_formula_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];

		$this->patch_page( $id, $created['token'], 0, array( 'source' => '4' ) );
		$this->patch_page( $id, $created['token'], 1, array( 'double' => 'visitor override' ), array( 'source', 'double', 'unknown' ) );
		$this->assertSame( array( 'double' => true ), get_post_meta( $id, Meta_Keys::TOUCHED_FIELDS, true ) );
		$this->assertSame( 'visitor override', get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true )['double'] );

		$this->patch_page( $id, $created['token'], 1, array( 'double' => '' ), array() );
		$this->assertSame( array(), get_post_meta( $id, Meta_Keys::TOUCHED_FIELDS, true ) );
		$this->assertSame( '8', get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true )['double'] );
	}

	public function test_back_navigation_prunes_forward_touched_authority_and_recalculates_retained_calculated_values(): void {
		$form_id       = $this->create_formula_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$token         = $created['token'];

		$this->patch_page( $id, $token, 0, array( 'source' => '4' ) );
		$this->patch_page( $id, $token, 1, array( 'double' => '9' ), array( 'double' ) );
		$this->patch_page( $id, $token, 2, array( 'summary' => 'visitor summary' ), array( 'summary' ) );
		$revisit = $this->patch_page( $id, $token, 0, array( 'source' => '5' ) );

		$this->assertSame( array( 0 ), get_post_meta( $id, Meta_Keys::PAGE_HISTORY, true ) );
		$this->assertSame(
			array(
				'source'  => '5',
				'double'  => '10',
				'summary' => 'Result: 10',
			),
			get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true )
		);
		$this->assertSame(
			array(
				'source'  => 'Source',
				'double'  => 'Double',
				'summary' => 'Summary',
			),
			get_post_meta( $id, Meta_Keys::SUBMISSION_LABELS, true )
		);
		$this->assertSame( array(), get_post_meta( $id, Meta_Keys::TOUCHED_FIELDS, true ) );
		$this->assertMatchesRegularExpression( '/name="double"[\s\S]*?value="10"/', $revisit->get_data()['next_page_html'] );
	}

	public function test_hidden_calculated_touched_value_has_no_authority_or_persisted_state(): void {
		$content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"source","label":"Source"} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"hidden-total","label":"Hidden total","defaultValue":"=%source% + %source%","visibilityCondition":"=false"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"downstream","label":"Downstream","visibilityCondition":"=isNotEmpty(%hidden-total%)"} /-->'
			. '<!-- /wp:pwforms/page -->';
		$form_id = (int) self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => $content,
			)
		);
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$snapshot      = get_post_meta( $id, Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT, true );
		$this->assertSame( array( 'source', 'hidden-total', 'downstream' ), array_keys( $snapshot['schema'] ) );

		$this->assertSame( 200, $this->patch_page( $id, $created['token'], 0, array( 'source' => '4' ) )->get_status() );
		$this->assertSame( 200, $this->patch_page( $id, $created['token'], 1, array( 'hidden-total' => 'visitor override' ), array( 'hidden-total' ) )->get_status() );
		$this->assertSame( array( 'source' => '4' ), get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( array(), get_post_meta( $id, Meta_Keys::TOUCHED_FIELDS, true ) );
	}

	public function test_out_of_page_touched_calculated_claim_has_no_authority_or_persisted_state(): void {
		$form_id       = $this->create_formula_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];

		$this->assertSame( 200, $this->patch_page( $id, $created['token'], 0, array( 'source' => '4' ) )->get_status() );
		$response = $this->patch_page( $id, $created['token'], 0, array( 'source' => '5' ), array( 'double' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'source' => '5' ), get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( array(), get_post_meta( $id, Meta_Keys::TOUCHED_FIELDS, true ) );
		$this->assertMatchesRegularExpression( '/name="double"[\s\S]*?value="10"/', $response->get_data()['next_page_html'] );
	}

	public function test_completion_preserves_explicitly_edited_calculated_value_and_recalculates_untouched_descendants(): void {
		$form_id       = $this->create_formula_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$token         = $created['token'];

		$this->patch_page( $id, $token, 0, array( 'source' => '4' ) );
		$this->patch_page( $id, $token, 1, array( 'double' => '9' ), array( 'double' ) );
		$this->patch_page( $id, $token, 2, array( 'summary' => 'tampered' ) );
		update_post_meta(
			$id,
			Meta_Keys::SUBMISSION_PAYLOAD,
			array(
				'source'  => '5',
				'double'  => '9',
				'summary' => 'stale',
			)
		);

		$response = $this->complete( $id, $token );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'source'  => '5',
				'double'  => '9',
				'summary' => 'Result: 9',
			),
			get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true )
		);
	}

	public function test_completion_recomputes_every_untouched_calculated_field_in_document_order(): void {
		$form_id       = $this->create_formula_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$token         = $created['token'];

		$this->patch_page( $id, $token, 0, array( 'source' => '4' ) );
		$this->patch_page( $id, $token, 1, array( 'double' => 'ignored' ) );
		$this->patch_page( $id, $token, 2, array( 'summary' => 'ignored' ) );
		update_post_meta(
			$id,
			Meta_Keys::SUBMISSION_PAYLOAD,
			array(
				'source'  => '5',
				'double'  => 'stale',
				'summary' => 'stale',
			)
		);

		$response = $this->complete( $id, $token );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'source'  => '5',
				'double'  => '10',
				'summary' => 'Result: 10',
			),
			get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true )
		);
	}

	public function test_completion_replay_accepts_the_same_touched_calculated_payload(): void {
		$form_id    = $this->create_formula_page_form();
		$attempt_id = '12000000-0000-4000-8000-000000000001';
		[ , $created ] = $this->create_draft( $form_id, 0, '', $attempt_id );
		$id            = (int) $created['response_id'];
		$token         = $created['token'];

		$this->assertSame( 200, $this->patch_page( $id, $token, 0, array( 'source' => '4' ) )->get_status() );
		$this->assertSame( 200, $this->patch_page( $id, $token, 1, array( 'double' => '9' ), array( 'double' ) )->get_status() );
		$this->assertSame( 200, $this->patch_page( $id, $token, 2, array( 'summary' => 'ignored' ) )->get_status() );
		$this->assertSame( 200, $this->complete( $id, $token )->get_status() );

		$replay = $this->complete( $id, $token );
		$this->assertSame( 200, $replay->get_status() );
		$this->assertSame( $attempt_id, $replay->get_data()['attempt_id'] );
		$this->assertSame( '9', get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true )['double'] );
	}

	public function test_invalid_required_formula_is_empty_and_blocks_page_save(): void {
		$content       = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"broken","label":"Broken","defaultValue":"=max(","validationRules":[{"id":"3e6deb9e-abce-4d03-8280-c23e8cdf8fc9","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
			. '<!-- /wp:pwforms/page -->';
		$form_id       = (int) self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => $content,
			)
		);
		[ , $created ] = $this->create_draft( $form_id );

		$response = $this->patch_page( (int) $created['response_id'], $created['token'], 0, array( 'broken' => 'tampered' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pwforms_validation_failed', $response->get_data()['code'] );
		$this->assertEmpty( get_post_meta( (int) $created['response_id'], Meta_Keys::SUBMISSION_PAYLOAD, true ) );
	}

	public function test_touched_fields_meta_is_protected_from_rest(): void {
		$this->assertFalse( $this->meta_is_rest_visible( Meta_Keys::TOUCHED_FIELDS ) );
	}

	public function test_encoded_field_keys_survive_page_formulas_touched_completion_and_pruning(): void {
		$form_id       = $this->create_encoded_formula_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$token         = $created['token'];
		$source_key    = Field_Key::base_from_label( '数量' );
		$total_key     = Field_Key::base_from_label( '合計' );
		$summary_key   = Field_Key::base_from_label( '概要' );

		$this->assertStringContainsString( '%', $source_key );
		$this->patch_page( $id, $token, 0, array( $source_key => '4' ) );
		$this->patch_page( $id, $token, 1, array( $total_key => 'tampered' ) );
		$this->assertSame( '8', get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true )[ $total_key ] );

		$this->patch_page( $id, $token, 1, array( $total_key => '9' ), array( $total_key ) );
		$this->patch_page( $id, $token, 2, array( $summary_key => 'ignored' ) );
		$completed = $this->complete( $id, $token );

		$this->assertSame( 200, $completed->get_status() );
		$this->assertSame(
			array(
				$source_key  => '4',
				$total_key   => '9',
				$summary_key => 'Result: 9',
			),
			get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true )
		);
		$this->assertSame( array( $total_key => true ), get_post_meta( $id, Meta_Keys::TOUCHED_FIELDS, true ) );

		[ , $prune_created ] = $this->create_draft( $form_id );
		$prune_id            = (int) $prune_created['response_id'];
		$prune_token         = $prune_created['token'];
		$this->patch_page( $prune_id, $prune_token, 0, array( $source_key => '4' ) );
		$this->patch_page( $prune_id, $prune_token, 1, array( $total_key => '9' ), array( $total_key ) );
		$this->patch_page( $prune_id, $prune_token, 2, array( $summary_key => 'manual' ), array( $summary_key ) );
		$this->patch_page( $prune_id, $prune_token, 0, array( $source_key => '5' ) );

		$this->assertSame(
			array(
				$source_key  => '5',
				$total_key   => '10',
				$summary_key => 'Result: 10',
			),
			get_post_meta( $prune_id, Meta_Keys::SUBMISSION_PAYLOAD, true )
		);
		$this->assertSame(
			array(
				$source_key  => '数量',
				$total_key   => '合計',
				$summary_key => '概要',
			),
			get_post_meta( $prune_id, Meta_Keys::SUBMISSION_LABELS, true )
		);
		$this->assertSame( array(), get_post_meta( $prune_id, Meta_Keys::TOUCHED_FIELDS, true ) );
	}

	public function test_field_keyed_meta_sanitizers_reject_malformed_encoded_keys(): void {
		$registrar = new Meta_Registrar();
		$encoded   = strtoupper( Field_Key::base_from_label( '数量' ) );

		$this->assertSame(
			array( strtolower( $encoded ) => 'safe' ),
			$registrar->sanitize_field_payload_meta(
				array(
					$encoded => '<b>safe</b>',
					'%zz'    => 'invalid',
					''       => 'empty',
				)
			)
		);
		$this->assertSame(
			array( strtolower( $encoded ) => true ),
			$registrar->sanitize_touched_fields_meta(
				array(
					$encoded => true,
					'%zz'    => true,
				)
			)
		);
	}

	public function test_two_page_flow_merges_payload_and_emails_only_on_complete(): void {
		$form_id       = $this->create_two_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$token         = $created['token'];
		$started_at    = '2020-01-02 03:04:05';
		update_post_meta( $id, Meta_Keys::STARTED_AT, $started_at );

		$this->patch_page( $id, $token, 0, array( 'name' => 'Ada' ) );
		$this->assertSame( 0, $this->mail_count, 'No email after page 0.' );
		$draft_blocks = parse_blocks( (string) get_post_field( 'post_content', $id ) );
		$this->assertStringContainsString( mysql2date( (string) get_option( 'date_format' ), $started_at ), $draft_blocks[3]['innerHTML'] );
		$this->assertStringContainsString( mysql2date( (string) get_option( 'time_format' ), $started_at ), $draft_blocks[3]['innerHTML'] );

		$last = $this->patch_page( $id, $token, 1, array( 'message' => 'Hello pages' ) );
		$this->assertTrue( $last->get_data()['is_last_page'] );
		$this->assertSame( 0, $this->mail_count, 'No email after the last page save.' );

		// Both pages' values are merged into the draft payload before complete.
		$payload = get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true );
		$this->assertSame( 'Ada', $payload['name'] );
		$this->assertSame( 'Hello pages', $payload['message'] );

		$stored_fired = 0;
		add_action(
			'pwforms_submission_stored',
			static function () use ( &$stored_fired ): void {
				++$stored_fired;
			}
		);

		$completed      = array();
		$action_details = null;
		$action_context = null;
		add_action(
			'pwforms_action_run',
			static function ( string $type, array $config, Action_Result $result, Action_Context $context ) use ( &$action_details, &$action_context ): void {
				unset( $type, $config, $result );
				$action_details = $context->details;
				$action_context = $context;
			},
			10,
			4
		);
		add_action(
			'pwforms_actions_completed',
			static function ( int $submission_id, int $completed_form_id, array $submitted, array $final_payload, $results ) use ( &$completed ): void {
				$completed = array(
					'submission_id' => $submission_id,
					'form_id'       => $completed_form_id,
					'submitted'     => $submitted,
					'final'         => $final_payload,
					'results'       => $results,
					'persisted'     => array(
						'payload' => get_post_meta( $submission_id, Meta_Keys::SUBMISSION_FINAL_PAYLOAD, true ),
						'labels'  => get_post_meta( $submission_id, Meta_Keys::SUBMISSION_FINAL_LABELS, true ),
						'results' => get_post_meta( $submission_id, Meta_Keys::SUBMISSION_ACTION_RESULTS, true ),
						'content' => (string) get_post_field( 'post_content', $submission_id ),
					),
				);
			},
			10,
			5
		);

		$complete = $this->complete( $id, $token );
		$data     = $complete->get_data();

		$this->assertSame( 200, $complete->get_status() );
		$this->assertTrue( $data['success'] );
		$this->assertArrayNotHasKey( 'submission_id', $data );
		// Confirmation is always a redirect (decision #3): shape is `{ redirect_url }`.
		$this->assertSame( array( 'redirect_url' => 'https://example.org/thanks/' ), $data['confirmation'] );

		$this->assertSame( 1, $this->mail_count, 'Email fires exactly once — on complete.' );
		$this->assertSame( 1, $stored_fired, 'pwforms_submission_stored fires on completion.' );

		$draft = get_post( $id );
		$this->assertSame( 'publish', $draft->post_status, 'Draft flips to publish on complete.' );
		$this->assertTrue( (bool) get_post_meta( $id, Meta_Keys::SUBMISSION_EMAIL_SENT, true ) );
		$submitted_at = (string) get_post_meta( $id, Meta_Keys::SUBMISSION_SUBMITTED_AT, true );
		$this->assertNotEmpty( $submitted_at );
		$this->assertInstanceOf( Submission_Details::class, $action_details );
		$this->assertInstanceOf( Action_Context::class, $action_context );
		$this->assertSame( $submitted_at, $action_details->submitted_at );
		$this->assertStringContainsString( $submitted_at, $draft->post_title );
		$completed_blocks = parse_blocks( $completed['persisted']['content'] );
		$this->assertStringContainsString( $action_details->variables()['Submission Date'], $completed_blocks[3]['innerHTML'] );
		$this->assertStringContainsString( $action_details->variables()['Submission Time'], $completed_blocks[3]['innerHTML'] );
		$this->assertSame( $id, $completed['submission_id'] );
		$this->assertSame( $form_id, $completed['form_id'] );
		$this->assertSame( $payload, $completed['submitted'] );
		$this->assertSame( $payload, $completed['final'] );
		$this->assertSame( $payload, $completed['persisted']['payload'] );
		$this->assertSame(
			array(
				'name'    => 'Name',
				'message' => 'Message',
			),
			$completed['persisted']['labels']
		);
		$this->assertCount( 1, $completed['persisted']['results'] );
		$this->assertTrue( $completed['persisted']['results'][0]['success'] );
		$this->assertStringContainsString( '<strong>Message:</strong><br>Hello pages', $completed['persisted']['content'] );
		$this->assertSame( $payload, get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( $payload, $completed['results']->final_fields()->payload() );
	}

	public function test_existing_legacy_submission_content_is_not_rewritten_by_new_response_lifecycle(): void {
		$legacy_id     = self::factory()->post->create(
			array(
				'post_type'    => Submission_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Legacy submission',
				'post_content' => "Name: Legacy Ada\nMessage: Original content",
			)
		);
		$form_id       = $this->create_two_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];

		$this->patch_page( $id, $created['token'], 0, array( 'name' => 'New Ada' ) );
		$this->patch_page( $id, $created['token'], 1, array( 'message' => 'New content' ) );
		$this->complete( $id, $created['token'] );

		$this->assertSame( "Name: Legacy Ada\nMessage: Original content", (string) get_post_field( 'post_content', $legacy_id ) );
		$this->assertCount( 1, parse_blocks( (string) get_post_field( 'post_content', $legacy_id ) ) );
	}

	public function test_complete_rejects_a_draft_with_no_saved_pages(): void {
		$form_id       = $this->create_two_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];

		$response = $this->complete( $id, $created['token'] );
		$data     = $response->get_data();

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'pwforms_incomplete_response', $data['code'] );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( 0, $this->mail_count );
		$this->assertEmpty( get_post_meta( $id, Meta_Keys::SUBMISSION_ACTION_RESULTS, true ) );
		$this->assertEmpty( get_post_meta( $id, Meta_Keys::SUBMISSION_FINAL_PAYLOAD, true ) );
		$this->assertEmpty( get_post_meta( $id, Meta_Keys::SUBMISSION_FINAL_LABELS, true ) );
	}

	public function test_complete_rejects_a_draft_with_only_the_first_page_saved(): void {
		$form_id       = $this->create_two_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];

		$this->patch_page( $id, $created['token'], 0, array( 'name' => 'Ada' ) );
		$response = $this->complete( $id, $created['token'] );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'pwforms_incomplete_response', $response->get_data()['code'] );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( 0, $this->mail_count );
	}

	public function test_complete_revalidates_the_accumulated_payload(): void {
		$form_id       = $this->create_two_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];

		$this->patch_page( $id, $created['token'], 0, array( 'name' => 'Ada' ) );
		$this->patch_page( $id, $created['token'], 1, array( 'message' => 'Hello' ) );

		// Simulate stale or externally modified draft meta after the page was saved.
		update_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, array( 'message' => 'Hello' ) );

		$response = $this->complete( $id, $created['token'] );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pwforms_validation_failed', $data['code'] );
		$this->assertSame( array( 'This field is required.' ), $data['data']['field_errors']['name'] );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( 0, $this->mail_count );
	}

	public function test_username_availability_matches_page_and_completion_validation(): void {
		$content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"username","label":"Username","validationRules":[{"id":"00000000-0000-4000-8000-000000000051","type":"wordpress_username_available","parameters":[],"messageMode":"custom","message":"Username taken"}]} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"message","label":"Message"} /-->'
			. '<!-- /wp:pwforms/page -->';
		$form_id = (int) self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => $content,
			)
		);
		$taken   = 'taken-page-' . wp_generate_password( 8, false );
		self::factory()->user->create( array( 'user_login' => $taken ) );
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];

		$page_response = $this->patch_page( $id, $created['token'], 0, array( 'username' => $taken ) );
		$this->assertSame( 400, $page_response->get_status() );
		$this->assertSame( array( 'Username taken' ), $page_response->get_data()['data']['field_errors']['username'] );

		$became_taken = 'taken-complete-' . wp_generate_password( 8, false );
		$this->assertSame( 200, $this->patch_page( $id, $created['token'], 0, array( 'username' => $became_taken ) )->get_status() );
		$this->assertSame( 200, $this->patch_page( $id, $created['token'], 1, array( 'message' => 'Hello' ) )->get_status() );
		self::factory()->user->create( array( 'user_login' => $became_taken ) );

		$completion = $this->complete( $id, $created['token'] );
		$this->assertSame( 400, $completion->get_status() );
		$this->assertSame( 'pwforms_validation_failed', $completion->get_data()['code'] );
		$this->assertSame( array( 'Username taken' ), $completion->get_data()['data']['field_errors']['username'] );
	}

	public function test_failed_completion_does_not_persist_visibility_pruning_or_normalization(): void {
		$content       = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","validationRules":[{"id":"00000000-0000-4000-8000-000000000001","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"hidden","label":"Hidden","visibilityCondition":"=false"} /-->'
			. '<!-- /wp:pwforms/page -->';
		$form_id       = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => $content,
			)
		);
		[ , $created ] = $this->create_draft( (int) $form_id );
		$id            = (int) $created['response_id'];
		$before        = array(
			'payload' => array( 'hidden' => 'keep me' ),
			'labels'  => array( 'hidden' => 'Hidden' ),
			'touched' => array( 'hidden' => true ),
			'history' => array( 0 ),
		);
		update_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, $before['payload'] );
		update_post_meta( $id, Meta_Keys::SUBMISSION_LABELS, $before['labels'] );
		update_post_meta( $id, Meta_Keys::TOUCHED_FIELDS, $before['touched'] );
		update_post_meta( $id, Meta_Keys::PAGE_HISTORY, $before['history'] );

		$response = $this->complete( $id, $created['token'] );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( $before['payload'], get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( $before['labels'], get_post_meta( $id, Meta_Keys::SUBMISSION_LABELS, true ) );
		$this->assertSame( $before['touched'], get_post_meta( $id, Meta_Keys::TOUCHED_FIELDS, true ) );
		$this->assertSame( $before['history'], get_post_meta( $id, Meta_Keys::PAGE_HISTORY, true ) );
	}

	public function test_completion_endpoint_creates_exactly_one_validation_clock(): void {
		$form_id     = $this->create_two_page_form();
		$parser      = new Form_Schema_Parser();
		$email       = new Email_Service();
		$clock_calls = 0;
		$submission  = new Submission_Service(
			$parser,
			$email,
			validation_clock_factory: static function () use ( &$clock_calls ): array {
				++$clock_calls;
				return array(
					'timezone'        => 'Europe/Zurich',
					'serverTimestamp' => '2026-08-02T12:00:00+02:00',
				);
			}
		);
		$validator   = new Field_Page_Validator( $submission );
		$service     = new Response_Service( $email, $submission, $parser, $validator );
		$pages       = $parser->parse_pages( $form_id );
		$draft       = $service->create_draft( $form_id, 'https://example.org/' );
		$id          = (int) $draft['response_id'];
		$service->save_page( $id, 0, array( 'name' => 'Ada' ), array( 'name' => 'Name' ), $pages );
		$service->save_page( $id, 1, array( 'message' => 'Hello' ), array( 'message' => 'Message' ), $pages );
		$controller = new Response_Controller(
			$service,
			$submission,
			$parser,
			new Form_Renderer( $parser ),
			$validator,
			new Branching_Service(),
			new Client_IP()
		);
		$request    = new WP_REST_Request( 'POST', '/pwforms/v1/responses/' . $id . '/complete' );
		$request->set_param( 'id', $id );

		$response = $controller->complete_item( $request );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $clock_calls );
	}

	public function test_back_then_edit_requires_forward_pages_to_be_saved_again(): void {
		$form_id       = $this->create_two_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$token         = $created['token'];

		$this->patch_page( $id, $token, 0, array( 'name' => 'Ada' ) );
		$this->patch_page( $id, $token, 1, array( 'message' => 'Hello' ) );
		$this->patch_page( $id, $token, 0, array( 'name' => 'Grace' ) );

		$incomplete = $this->complete( $id, $token );
		$this->assertSame( 409, $incomplete->get_status() );

		$this->patch_page( $id, $token, 1, array( 'message' => 'Updated' ) );
		$complete = $this->complete( $id, $token );

		$this->assertSame( 200, $complete->get_status() );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( 1, $this->mail_count );
	}

	/**
	 * A draft shows its partial answers in post_content after each page save, and
	 * the completed submission's post_content contains ALL pages' fields as a
	 * readable "Label: value" summary.
	 *
	 * @return void
	 */
	public function test_draft_post_content_mirrors_partial_then_full_answers(): void {
		$form_id       = $this->create_two_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$token         = $created['token'];

		// Page 0: the draft post_content shows page-1 fields filled so far.
		$this->patch_page( $id, $token, 0, array( 'name' => 'Ada' ) );

		$after_page0 = (string) get_post_field( 'post_content', $id );
		$this->assertStringContainsString( '<strong>Name:</strong><br>Ada', $after_page0, 'Draft shows page-0 answer.' );
		$this->assertStringNotContainsString( 'Message:', $after_page0, 'Message not yet filled.' );

		// Page 1: now both fields are present.
		$this->patch_page( $id, $token, 1, array( 'message' => 'Hello pages' ) );
		$after_page1 = (string) get_post_field( 'post_content', $id );
		$this->assertStringContainsString( '<strong>Name:</strong><br>Ada', $after_page1 );
		$this->assertStringContainsString( '<strong>Message:</strong><br>Hello pages', $after_page1 );

		// Complete: the published submission carries the full readable summary.
		$this->complete( $id, $token );

		$completed = (string) get_post_field( 'post_content', $id );
		$this->assertStringContainsString( '<strong>Name:</strong><br>Ada', $completed );
		$this->assertStringContainsString( '<strong>Message:</strong><br>Hello pages', $completed );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	/**
	 * A back-then-edit preserves a still-routable forward page's field in the
	 * draft post_content mirror.
	 *
	 * @return void
	 */
	public function test_draft_post_content_preserves_still_visible_forward_page_fields(): void {
		$form_id       = $this->create_two_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$token         = $created['token'];

		$this->patch_page( $id, $token, 0, array( 'name' => 'Ada' ) );
		$this->patch_page( $id, $token, 1, array( 'message' => 'Hello pages' ) );
		$this->assertStringContainsString( '<strong>Message:</strong><br>Hello pages', (string) get_post_field( 'post_content', $id ) );

		// Go back to page 0 and re-save: page 1 leaves history but remains visible.
		$this->patch_page( $id, $token, 0, array( 'name' => 'Grace' ) );

		$preserved = (string) get_post_field( 'post_content', $id );
		$this->assertStringContainsString( '<strong>Name:</strong><br>Grace', $preserved );
		$this->assertStringContainsString(
			'<strong>Message:</strong><br>Hello pages',
			$preserved,
			'Still-visible page-1 field remains in the mirror.'
		);
	}

	public function test_complete_runs_actions_once_and_stores_action_results(): void {
		$form_id       = $this->create_two_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$token         = $created['token'];

		$this->patch_page( $id, $token, 0, array( 'name' => 'Ada' ) );
		$this->patch_page( $id, $token, 1, array( 'message' => 'Hello' ) );

		// No actions ran during page saves.
		$this->assertEmpty(
			get_post_meta( $id, Meta_Keys::SUBMISSION_ACTION_RESULTS, true ),
			'Actions must not run on per-page saves.'
		);

		$run_count = 0;
		add_action(
			'pwforms_action_run',
			static function () use ( &$run_count ): void {
				++$run_count;
			}
		);

		$this->complete( $id, $token );

		// The default (legacy recipient) single email action ran exactly once.
		$this->assertSame( 1, $run_count, 'pwforms_action_run fires once at completion.' );
		$this->assertSame( 1, $this->mail_count, 'Email fires exactly once on complete.' );

		$results = get_post_meta( $id, Meta_Keys::SUBMISSION_ACTION_RESULTS, true );
		$this->assertIsArray( $results );
		$this->assertCount( 1, $results );
		$this->assertSame( 'email', $results[0]['type'] );
		$this->assertTrue( $results[0]['success'] );

		remove_all_actions( 'pwforms_action_run' );
	}

	public function test_multi_page_configurable_output_persists_separately_from_submitted_fields(): void {
		[ $service, $submission_id, $form_id ] = $this->prepared_output_response();

		$result = $service->complete( $submission_id );

		$this->assertIsArray( $result );
		$this->assertSame( $submission_id, $result['submission_id'] );
		$this->assertSame(
			array(
				'name'    => 'Ada',
				'message' => 'A useful product',
			),
			get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, true )
		);
		$this->assertSame(
			array(
				'name'    => 'Name',
				'message' => 'Message',
			),
			get_post_meta( $submission_id, Meta_Keys::SUBMISSION_LABELS, true )
		);
		$this->assertSame(
			array(
				'name'      => 'Ada',
				'message'   => 'A useful product',
				'sentiment' => 'positive',
			),
			get_post_meta( $submission_id, Meta_Keys::SUBMISSION_FINAL_PAYLOAD, true )
		);
		$this->assertSame(
			array(
				'name'      => 'Name',
				'message'   => 'Message',
				'sentiment' => 'Sentiment',
			),
			get_post_meta( $submission_id, Meta_Keys::SUBMISSION_FINAL_LABELS, true )
		);

		$results = get_post_meta( $submission_id, Meta_Keys::SUBMISSION_ACTION_RESULTS, true );
		$this->assertCount( 2, $results );
		$output_result = array_values( array_filter( $results, static fn( array $result ): bool => '33333333-3333-4333-8333-333333333333' === ( $result['id'] ?? '' ) ) )[0];
		$this->assertTrue( $output_result['success'] );
		$this->assertSame(
			array(
				'slot'   => 'result',
				'key'    => 'sentiment',
				'label'  => 'Sentiment',
				'type'   => 'string',
				'value'  => 'positive',
				'source' => array(
					'actionId'   => '33333333-3333-4333-8333-333333333333',
					'actionType' => 'fixture-multi-output',
				),
			),
			$output_result['outputs'][0]
		);
		$this->assertTrue( $results[0]['success'] );
		$this->assertStringContainsString( 'Sentiment: positive', (string) get_post_field( 'post_content', $submission_id ) );
		$this->assertSame( $form_id, (int) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_FORM_ID, true ) );
	}

	public function test_multi_page_completion_confirms_but_suppresses_hook_when_summary_persistence_fails(): void {
		[ $service, $submission_id ] = $this->prepared_output_response();

		$updates      = 0;
		$fail_summary = static function ( bool $maybe_empty, array $postarr ) use ( $submission_id, &$updates ): bool {
			if ( (int) ( $postarr['ID'] ?? 0 ) !== $submission_id ) {
				return $maybe_empty;
			}
			++$updates;
			return 2 === $updates ? true : $maybe_empty;
		};
		add_filter(
			'wp_insert_post_empty_content',
			$fail_summary,
			10,
			2
		);

		$completed = 0;
		add_action(
			'pwforms_actions_completed',
			static function () use ( &$completed ): void {
				++$completed;
			}
		);

		try {
			$service->complete( $submission_id );
			$this->fail( 'Expected terminal action projection persistence to fail.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'The submission could not be saved.', $exception->getMessage() );
		}
		$this->assertSame( 2, $updates );
		$this->assertSame( 0, $completed );
		$this->assertSame( 'publish', get_post_status( $submission_id ) );
		$this->assertArrayHasKey(
			'sentiment',
			get_post_meta( $submission_id, Meta_Keys::SUBMISSION_FINAL_PAYLOAD, true )
		);
		$this->assertCount( 2, get_post_meta( $submission_id, Meta_Keys::SUBMISSION_ACTION_RESULTS, true ) );
		$this->assertTrue( (bool) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_EMAIL_SENT, true ) );
		$this->assertStringNotContainsString( 'Sentiment: positive', (string) get_post_field( 'post_content', $submission_id ) );
	}

	public function test_completion_retries_after_a_publication_hook_throws_before_publish(): void {
		[ $service, $submission_id ] = $this->prepared_output_response();
		$throw_once                  = true;
		$stored_count                = 0;
		$action_count                = 0;

		$throwing_filter = static function ( array $data, array $postarr ) use ( $submission_id, &$throw_once ): array {
			if ( true === $throw_once && (int) ( $postarr['ID'] ?? 0 ) === $submission_id && 'publish' === ( $data['post_status'] ?? '' ) ) {
				$throw_once = false;
				throw new RuntimeException( 'Publication hook failed.' );
			}

			return $data;
		};
		add_filter( 'wp_insert_post_data', $throwing_filter, 10, 2 );
		add_action(
			'pwforms_submission_stored',
			static function () use ( &$stored_count ): void {
				++$stored_count;
			}
		);
		add_action(
			'pwforms_action_run',
			static function () use ( &$action_count ): void {
				++$action_count;
			}
		);

		$thrown = null;
		try {
			$service->complete( $submission_id );
		} catch ( Throwable $throwable ) {
			$thrown = $throwable;
		} finally {
			remove_filter( 'wp_insert_post_data', $throwing_filter, 10 );
		}

		$this->assertInstanceOf( RuntimeException::class, $thrown );
		$this->assertSame( 'draft', get_post_status( $submission_id ) );
		$this->assertSame( 0, $stored_count );
		$this->assertSame( 0, $action_count );

		$result = $service->complete( $submission_id );
		$this->assertIsArray( $result );
		$this->assertSame( 'publish', get_post_status( $submission_id ) );
		$this->assertSame( 1, $stored_count );
		$this->assertSame( 2, $action_count );
	}

	public function test_prepublication_failure_stays_private_and_converges_to_the_canonical_payload_on_retry(): void {
		$content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","validationRules":[{"id":"00000000-0000-4000-8000-000000000301","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password","validationRules":[{"id":"00000000-0000-4000-8000-000000000302","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"hidden","label":"Hidden","visibilityCondition":"=false"} /-->'
			. '<!-- /wp:pwforms/page -->';
		$form_id = (int) self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => $content,
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );
		$email      = new Email_Service();
		$parser     = new Form_Schema_Parser();
		$submission = new Submission_Service( $parser, $email );
		$service    = new Response_Service( $email, $submission, $parser, new Field_Page_Validator( $submission ) );
		$draft      = $service->create_draft( $form_id, 'https://example.org/' );
		$id         = (int) $draft['response_id'];
		$token      = (string) $draft['token'];
		$sentinel   = 'failed-response-password-sentinel';
		$pages      = $parser->parse_pages( $form_id );
		$service->save_page(
			$id,
			0,
			array(
				'name'   => 'Ada',
				'hidden' => 'preserve',
			),
			array(
				'name'   => 'Name',
				'hidden' => 'Hidden',
			),
			$pages,
			array( 'hidden' )
		);
		update_post_meta(
			$id,
			Meta_Keys::SUBMISSION_PAYLOAD,
			array(
				'name'   => 'Ada',
				'hidden' => 'preserve',
			)
		);
		update_post_meta(
			$id,
			Meta_Keys::SUBMISSION_LABELS,
			array(
				'name'   => 'Name',
				'hidden' => 'Hidden',
			)
		);
		update_post_meta( $id, Meta_Keys::TOUCHED_FIELDS, array( 'hidden' => true ) );
		$stored_count    = 0;
		$action_count    = 0;
		$stored_payloads = array();
		$action_payloads = array();
		$action_results  = array();
		$diagnostics     = array();
		add_action(
			'pwforms_submission_stored',
			static function ( int $submission_id, int $completed_form_id, array $payload ) use ( &$stored_count, &$stored_payloads ): void {
				unset( $submission_id, $completed_form_id );
				++$stored_count;
				$stored_payloads[] = $payload;
			},
			10,
			3
		);
		add_action(
			'pwforms_action_run',
			static function ( string $type, array $config, Action_Result $action_result, Action_Context $context ) use ( &$action_count, &$action_payloads, &$action_results ): void {
				unset( $type, $config );
				++$action_count;
				$action_payloads[] = $context->payload;
				$action_results[]  = $action_result->to_storage();
			},
			10,
			4
		);
		add_action(
			'pwforms_submission_observer_failed',
			static function ( int $submission_id, string $reason ) use ( &$diagnostics ): void {
				$diagnostics[] = array(
					'submission_id' => $submission_id,
					'reason'        => $reason,
				);
			},
			10,
			2
		);

		$throwing_filter = static function ( array $data, array $postarr ) use ( $id ): array {
			if ( (int) ( $postarr['ID'] ?? 0 ) === $id && 'publish' === ( $data['post_status'] ?? '' ) ) {
				throw new RuntimeException( 'Publication failed.' );
			}

			return $data;
		};
		add_filter( 'wp_insert_post_data', $throwing_filter, 10, 2 );
		$complete = new WP_REST_Request( 'POST', '/pwforms/v1/responses/' . $id . '/complete' );
		$complete->set_header( 'X-PWForms-Token', $token );
		$complete->set_body_params( array( 'sensitive_values' => array( 'password' => $sentinel ) ) );
		try {
			$failed = rest_do_request( $complete );
		} finally {
			remove_filter( 'wp_insert_post_data', $throwing_filter, 10 );
		}

		$this->assertSame( 500, $failed->get_status() );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( 0, $stored_count );
		$this->assertSame( 0, $action_count );
		$this->assertSame( array(), $stored_payloads );
		$this->assertSame( array(), $action_payloads );
		$this->assertSame( array(), $action_results );
		$this->assertSame( array(), $diagnostics );
		$failed_post   = get_post( $id );
		$action_errors = array(
			'response' => $failed->get_data(),
			'email'    => get_post_meta( $id, Meta_Keys::SUBMISSION_EMAIL_ERROR, true ),
		);
		$this->assertInstanceOf( WP_Post::class, $failed_post );
		$this->assertStringNotContainsString( $sentinel, wp_json_encode( $failed_post->to_array() ), 'Post fields must not retain the Password.' );
		$this->assertStringNotContainsString( $sentinel, wp_json_encode( get_post_meta( $id ) ), 'No post meta may retain the Password.' );
		$this->assertStringNotContainsString( $sentinel, wp_json_encode( $stored_payloads ), 'Stored-hook payloads must not expose the Password.' );
		$this->assertStringNotContainsString( $sentinel, wp_json_encode( $action_payloads ), 'Action payloads must not expose the Password.' );
		$this->assertStringNotContainsString( $sentinel, wp_json_encode( $action_results ), 'Action results must not expose the Password.' );
		$this->assertStringNotContainsString( $sentinel, wp_json_encode( $action_errors ), 'Errors must not expose the Password.' );
		$this->assertStringNotContainsString( $sentinel, wp_json_encode( $diagnostics ), 'Diagnostics must not expose the Password.' );

		$retry = new WP_REST_Request( 'POST', '/pwforms/v1/responses/' . $id . '/complete' );
		$retry->set_header( 'X-PWForms-Token', $token );
		$retry->set_body_params( array( 'sensitive_values' => array( 'password' => $sentinel ) ) );
		$result = rest_do_request( $retry );
		$this->assertSame( 200, $result->get_status(), wp_json_encode( $result->get_data() ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( array( 'name' => 'Ada' ), get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( array( 'name' => 'Name' ), get_post_meta( $id, Meta_Keys::SUBMISSION_LABELS, true ) );
		$this->assertSame( array(), get_post_meta( $id, Meta_Keys::TOUCHED_FIELDS, true ) );
		$this->assertSame( array( 0 ), get_post_meta( $id, Meta_Keys::PAGE_HISTORY, true ) );
		$this->assertStringNotContainsString( 'preserve', serialize( get_post_meta( $id ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Whole-meta scan proves pruned request data is absent.
		$this->assertSame( 1, $stored_count );
		$this->assertSame( 1, $action_count );
		$this->assertStringNotContainsString( $sentinel, wp_json_encode( $stored_payloads ) );
		$this->assertStringNotContainsString( $sentinel, wp_json_encode( $action_payloads ) );
		$this->assertStringNotContainsString( $sentinel, wp_json_encode( $action_results ) );
	}

	public function test_required_completion_meta_failure_stays_private_and_converges_on_retry(): void {
		$content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"hidden","label":"Hidden","visibilityCondition":"=false"} /-->'
			. '<!-- /wp:pwforms/page -->';
		$form_id = (int) self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => $content,
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );
		$email      = new Email_Service();
		$parser     = new Form_Schema_Parser();
		$submission = new Submission_Service( $parser, $email );
		$service    = new Response_Service( $email, $submission, $parser, new Field_Page_Validator( $submission ) );
		$draft      = $service->create_draft( $form_id, 'https://example.org/' );
		$id         = (int) $draft['response_id'];
		$service->save_page(
			$id,
			0,
			array(
				'name'   => 'Ada',
				'hidden' => 'preserve',
			),
			array(
				'name'   => 'Name',
				'hidden' => 'Hidden',
			),
			$parser->parse_pages( $form_id )
		);
		update_post_meta(
			$id,
			Meta_Keys::SUBMISSION_PAYLOAD,
			array(
				'name'   => 'Ada',
				'hidden' => 'preserve',
			)
		);
		update_post_meta(
			$id,
			Meta_Keys::SUBMISSION_LABELS,
			array(
				'name'   => 'Name',
				'hidden' => 'Hidden',
			)
		);
		$blocked      = false;
		$stored_count = 0;
		$action_count = 0;
		$filter       = static function ( mixed $check, int $object_id, string $meta_key ) use ( $id, &$blocked ): mixed {
			if ( ! $blocked && $id === $object_id && Meta_Keys::SUBMISSION_LABELS === $meta_key ) {
				$blocked = true;
				return false;
			}

			return $check;
		};
		add_filter( 'update_post_metadata', $filter, 10, 3 );
		add_action(
			'pwforms_submission_stored',
			static function () use ( &$stored_count ): void {
				++$stored_count;
			}
		);
		add_action(
			'pwforms_action_run',
			static function () use ( &$action_count ): void {
				++$action_count;
			}
		);

		try {
			$service->complete( $id );
			$this->fail( 'Expected the required meta write to fail completion.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'The submission could not be saved.', $exception->getMessage() );
		} finally {
			remove_filter( 'update_post_metadata', $filter, 10 );
		}

		$this->assertTrue( $blocked );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( 0, $stored_count );
		$this->assertSame( 0, $action_count );

		$result = $service->complete( $id );
		$this->assertIsArray( $result );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( array( 'name' => 'Ada' ), get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( array( 'name' => 'Name' ), get_post_meta( $id, Meta_Keys::SUBMISSION_LABELS, true ) );
		$this->assertSame( array(), get_post_meta( $id, Meta_Keys::TOUCHED_FIELDS, true ) );
		$this->assertSame( array( 0 ), get_post_meta( $id, Meta_Keys::PAGE_HISTORY, true ) );
		$this->assertStringNotContainsString( 'preserve', serialize( get_post_meta( $id ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Whole-meta scan proves pruned request data is absent.
		$this->assertSame( 1, $stored_count );
		$this->assertSame( 1, $action_count );
	}

	public function test_completion_finalizes_once_when_a_post_publication_hook_throws(): void {
		[ $service, $submission_id ] = $this->prepared_output_response();
		$throw_once                  = true;
		$stored_count                = 0;
		$action_count                = 0;

		$throwing_hook = static function ( int $post_id ) use ( $submission_id, &$throw_once ): void {
			if ( true === $throw_once && $submission_id === $post_id && 'publish' === get_post_status( $post_id ) ) {
				$throw_once = false;
				throw new RuntimeException( 'Post-publication hook failed.' );
			}
		};
		add_action( 'save_post_' . Submission_Post_Type::POST_TYPE, $throwing_hook );
		add_action(
			'pwforms_submission_stored',
			static function () use ( &$stored_count ): void {
				++$stored_count;
			}
		);
		add_action(
			'pwforms_action_run',
			static function () use ( &$action_count ): void {
				++$action_count;
			}
		);

		$result = $service->complete( $submission_id );
		remove_action( 'save_post_' . Submission_Post_Type::POST_TYPE, $throwing_hook );

		$this->assertIsArray( $result );
		$this->assertSame( 'publish', get_post_status( $submission_id ) );
		$this->assertEmpty( get_post_meta( $submission_id, Meta_Keys::TOKEN, true ) );
		$this->assertSame( 1, $stored_count );
		$this->assertSame( 2, $action_count );

		$repeat = $service->complete( $submission_id );
		$this->assertInstanceOf( WP_Error::class, $repeat );
		$this->assertSame( 'pwforms_response_not_editable', $repeat->get_error_code() );
		$this->assertSame( 1, $stored_count );
		$this->assertSame( 2, $action_count );
	}

	public function test_per_page_validation_blocks_advance_with_field_errors(): void {
		$form_id       = $this->create_two_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];

		// Page 0 requires "name"; submit empty.
		$response = $this->patch_page( $id, $created['token'], 0, array( 'name' => '' ) );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pwforms_validation_failed', $data['code'] );
		$this->assertSame( array( 'This field is required.' ), $data['data']['field_errors']['name'] );

		// Invalid page is NOT persisted.
		$payload = get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true );
		$this->assertArrayNotHasKey( 'name', is_array( $payload ) ? $payload : array() );
	}

	// --- Token enforcement ----------------------------------------------

	public function test_patch_without_token_is_401(): void {
		$form_id       = $this->create_two_page_form();
		[ , $created ] = $this->create_draft( $form_id );

		$response = $this->patch_page( (int) $created['response_id'], '', 0, array( 'name' => 'Ada' ) );
		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'pwforms_missing_token', $response->get_data()['code'] );
	}

	public function test_patch_with_invalid_token_is_403(): void {
		$form_id       = $this->create_two_page_form();
		[ , $created ] = $this->create_draft( $form_id );

		$response = $this->patch_page( (int) $created['response_id'], 'wrong-token', 0, array( 'name' => 'Ada' ) );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'pwforms_invalid_token', $response->get_data()['code'] );
	}

	public function test_complete_without_token_is_401(): void {
		$form_id       = $this->create_two_page_form();
		[ , $created ] = $this->create_draft( $form_id );

		$response = $this->complete( (int) $created['response_id'], '' );
		$this->assertSame( 401, $response->get_status() );
	}

	// --- Single-page combined fast path ---------------------------------

	public function test_single_page_combined_creates_one_published_post_and_emails(): void {
		$form_id = $this->create_single_page_form();

		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->generation_token( $form_id ),
				'complete'         => true,
				'page_index'       => 0,
				'values'           => array(
					'name'  => 'Grace Hopper',
					'email' => 'grace@example.org',
				),
				'source_url'       => 'https://example.org/contact/',
			)
		);

		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $data['success'] );
		$this->assertArrayNotHasKey( 'submission_id', $data );
		$this->assertSame( array( 'redirect_url' => 'https://example.org/thanks/' ), $data['confirmation'] );

		$this->assertSame( 1, $this->mail_count, 'Single-page combined path emails once.' );
		$this->assertSame( 1, $this->count_submissions( 'publish' ), 'One published submission.' );
		$this->assertSame( 0, $this->count_submissions( 'draft' ), 'No lingering draft.' );

		$submission_id = (int) get_posts(
			array(
				'post_type'      => Submission_Post_Type::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		)[0];
		$payload       = get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, true );
		$this->assertSame( 'Grace Hopper', $payload['name'] );
		$this->assertSame( 'grace@example.org', $payload['email'] );
	}

	public function test_all_hidden_combined_completion_ignores_hidden_required_data_and_accepts_the_empty_route(): void {
		$form_id = $this->create_all_hidden_form();
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->generation_token( $form_id ),
				'complete'         => true,
				'page_index'       => 0,
				'values'           => array( 'secret' => 'must not persist' ),
			)
		);

		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $data['success'] );
		$this->assertArrayNotHasKey( 'submission_id', $data );
		$submission_id = (int) get_posts(
			array(
				'post_type'      => Submission_Post_Type::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		)[0];
		$this->assertSame(
			array(),
			get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, true )
		);
		$this->assertSame(
			array(),
			get_post_meta( $submission_id, Meta_Keys::PAGE_HISTORY, true )
		);
		$this->assertSame( 0, $this->count_submissions( 'draft' ) );
	}

	public function test_combined_completion_rejects_a_multi_page_form(): void {
		$form_id = $this->create_two_page_form();

		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->generation_token( $form_id ),
				'complete'         => true,
				'page_index'       => 0,
				'values'           => array( 'name' => 'Ada' ),
			)
		);

		$response = rest_do_request( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pwforms_invalid_completion', $response->get_data()['code'] );
		$this->assertSame( 0, $this->count_submissions() );
		$this->assertSame( 0, $this->mail_count );
	}

	public function test_single_page_combined_validation_failure_creates_no_post(): void {
		$form_id = $this->create_single_page_form();

		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->generation_token( $form_id ),
				'complete'         => true,
				'page_index'       => 0,
				'values'           => array(
					'name'  => '',
					'email' => '',
				),
			)
		);

		$response = rest_do_request( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pwforms_validation_failed', $response->get_data()['code'] );
		$this->assertSame( 0, $this->count_submissions(), 'Invalid combined submit creates no post.' );
		$this->assertSame( 0, $this->mail_count );
	}

	public function test_single_page_combined_exception_deletes_its_transient_draft(): void {
		$form_id      = $this->create_single_page_form();
		$transient_id = 0;
		$capture      = static function ( int $post_id, WP_Post $post ) use ( &$transient_id ): void {
			if ( Submission_Post_Type::POST_TYPE === $post->post_type && 'draft' === $post->post_status ) {
				$transient_id = $post_id;
			}
		};
		$throwing     = static function ( array $data, array $postarr ) use ( &$transient_id ): array {
			if ( 0 < $transient_id && (int) ( $postarr['ID'] ?? 0 ) === $transient_id && 'publish' === ( $data['post_status'] ?? '' ) ) {
				throw new RuntimeException( 'Combined publication failed.' );
			}

			return $data;
		};
		add_action( 'wp_insert_post', $capture, 10, 2 );
		add_filter( 'wp_insert_post_data', $throwing, 10, 2 );

		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->generation_token( $form_id ),
				'complete'         => true,
				'page_index'       => 0,
				'values'           => array(
					'name'  => 'Grace Hopper',
					'email' => 'grace@example.org',
				),
			)
		);

		try {
			$response = rest_do_request( $request );
		} finally {
			remove_action( 'wp_insert_post', $capture, 10 );
			remove_filter( 'wp_insert_post_data', $throwing, 10 );
		}

		$this->assertSame( 500, $response->get_status() );
		$this->assertGreaterThan( 0, $transient_id );
		$this->assertNull( get_post( $transient_id ) );
		$this->assertSame( 0, $this->count_submissions() );
		$this->assertSame( 0, $this->mail_count );
	}

	// --- Akismet on complete --------------------------------------------

	public function test_complete_spam_hard_deletes_draft_fires_hook_and_sends_no_email(): void {
		if ( ! class_exists( 'Akismet' ) ) {
			$this->markTestSkipped( 'Akismet stub not loaded in this run.' );
		}

		$form_id       = $this->create_single_page_form_with_email_field();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$token         = $created['token'];

		$this->patch_page(
			$id,
			$token,
			0,
			array(
				'name'  => 'Spammy',
				'email' => 'spam@example.org',
			)
		);

		\Akismet::$api_key  = 'test-key';
		\Akismet::$response = array( '', 'true' );
		update_option( \PressWOW\Forms\Admin\Settings_Page::OPTION_NAME, array( 'akismet_enabled' => true ) );

		$spam_fired   = 0;
		$stored_fired = 0;
		add_action(
			'pwforms_spam_detected',
			static function () use ( &$spam_fired ): void {
				++$spam_fired;
			}
		);
		add_action(
			'pwforms_submission_stored',
			static function () use ( &$stored_fired ): void {
				++$stored_fired;
			}
		);

		add_filter( 'pre_delete_post', '__return_false' );
		$failed = $this->complete( $id, $token );
		remove_filter( 'pre_delete_post', '__return_false' );
		$this->assertSame( 500, $failed->get_status() );
		$this->assertSame( 0, $spam_fired );
		$this->assertNotNull( get_post( $id ), 'A rejected WordPress deletion keeps the private draft retryable.' );

		$response = $this->complete( $id, $token );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'success'      => true,
				'redirect_url' => '',
				'confirmation' => array( 'redirect_url' => '' ),
			),
			$data
		);
		$this->assertSame( 1, $spam_fired );
		$this->assertSame( 0, $stored_fired, 'Spam must not fire the accepted-submission hook.' );
		$this->assertNull( get_post( $id ), 'Spam draft is hard-deleted.' );
		$this->assertSame( 0, $this->mail_count, 'Spam never emails.' );
	}

	private function create_single_page_form_with_email_field(): int {
		$content =
			'<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->'
			. '<!-- /wp:pwforms/page -->';

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Spam Draft Form',
				'post_content' => $content,
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );

		return (int) $form_id;
	}

	// --- Abandoned draft -------------------------------------------------

	public function test_abandoned_draft_stays_draft_and_never_emails(): void {
		$form_id       = $this->create_two_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];

		$this->patch_page( $id, $created['token'], 0, array( 'name' => 'Ada' ) );

		// No complete call. The draft lingers, status draft, no email.
		$draft = get_post( $id );
		$this->assertSame( 'draft', $draft->post_status );
		$this->assertSame( 0, $this->mail_count, 'Abandoned draft must not email.' );
		$this->assertEmpty( get_post_meta( $id, Meta_Keys::SUBMISSION_SUBMITTED_AT, true ) );
		$this->assertEmpty( get_post_meta( $id, Meta_Keys::SUBMISSION_FINAL_PAYLOAD, true ) );
		$this->assertEmpty( get_post_meta( $id, Meta_Keys::SUBMISSION_FINAL_LABELS, true ) );
	}

	public function test_existing_completed_submission_is_not_revalidated_or_changed(): void {
		$form_id       = $this->create_two_page_form();
		$submission_id = self::factory()->post->create(
			array(
				'post_type'    => Submission_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Legacy completed submission',
				'post_content' => 'Name: Ada',
			)
		);
		$payload       = array(
			'name'                  => 'Ada',
			'legacy_orphaned_value' => 'keep this',
		);
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_FORM_ID, $form_id );
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, $payload );
		update_post_meta( $submission_id, Meta_Keys::TOKEN, wp_hash( 'legacy-completed-token' ) );

		// A forged repeat-complete reaches the lifecycle guard, but published
		// records never enter the new completion validation path.
		$response = $this->complete( $submission_id, 'legacy-completed-token' );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pwforms_response_not_editable', $response->get_data()['code'] );
		$this->assertSame( 'publish', get_post_status( $submission_id ) );
		$this->assertSame( $payload, get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( 'Name: Ada', get_post_field( 'post_content', $submission_id ) );
		$this->assertSame( 0, $this->mail_count );
	}

	// --- Back-then-edit history rewind ----------------------------------

	public function test_back_then_edit_rewinds_history_and_preserves_forward_values(): void {
		$form_id       = $this->create_two_page_form();
		[ , $created ] = $this->create_draft( $form_id );
		$id            = (int) $created['response_id'];
		$token         = $created['token'];

		$this->patch_page( $id, $token, 0, array( 'name' => 'Ada' ) );
		$this->patch_page( $id, $token, 1, array( 'message' => 'First message' ) );

		$payload = get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true );
		$this->assertSame( 'First message', $payload['message'] );

		// Re-save page 0 (back-then-edit): history rewinds, but page 1 remains routed.
		$this->patch_page( $id, $token, 0, array( 'name' => 'Ada Updated' ) );

		$payload = get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true );
		$this->assertSame( 'Ada Updated', $payload['name'] );
		$this->assertSame( 'First message', $payload['message'], 'Still-visible forward values remain available.' );

		$history = get_post_meta( $id, Meta_Keys::PAGE_HISTORY, true );
		$this->assertSame( array( 0 ), array_values( (array) $history ) );
	}

	// --- Legacy alias ----------------------------------------------------

	public function test_legacy_submissions_endpoint_still_works(): void {
		$form_id = $this->create_single_page_form();

		$request = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->generation_token( $form_id ),
				'values'           => array(
					'name'  => 'Legacy User',
					'email' => 'legacy@example.org',
				),
			)
		);

		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $data['success'] );
		$this->assertSame( 1, $this->mail_count, 'Legacy endpoint emails once.' );
		$this->assertSame( 1, $this->count_submissions( 'publish' ) );
		$this->assertSame( 0, $this->count_submissions( 'draft' ) );
	}

	// --- WX-3 multi-page frozen effective settings -----------------------

	/**
	 * Capture each notification email's `to`, swallowing the send.
	 *
	 * @return array<int, mixed> The shared capture buffer (by reference).
	 */
	private function &capture_recipients(): array {
		static $captured = array();
		$captured        = array();

		remove_all_filters( 'pre_wp_mail' );
		add_filter(
			'pre_wp_mail',
			static function ( $short_circuit, array $atts ) use ( &$captured ) {
				$captured = array_merge( $captured, (array) $atts['to'] );
				return true;
			},
			10,
			2
		);

		return $captured;
	}

	public function test_multi_page_draft_freezes_override_at_create_and_runs_it_on_complete(): void {
		$captured = &$this->capture_recipients();

		$form_id = $this->create_two_page_form();
		$host_id = $this->create_overriding_host( $form_id, 'frozen-override@example.org' );

		// Create the draft THROUGH the overriding embed.
		[ , $created ] = $this->create_draft( $form_id, $host_id, self::OVERRIDE_EMBED_ID );
		$id            = (int) $created['response_id'];
		$token         = (string) $created['token'];

		// The effective settings were frozen onto the draft as private meta.
		$frozen = get_post_meta( $id, Meta_Keys::EFFECTIVE_SETTINGS, true );
		$this->assertIsArray( $frozen );
		$this->assertSame( 'frozen-override@example.org', $frozen['actions'][0]['settings']['to'] );
		$this->assertSame( $host_id, (int) get_post_meta( $id, Meta_Keys::SUBMISSION_SOURCE_ID, true ) );
		$this->assertSame( self::OVERRIDE_EMBED_ID, get_post_meta( $id, Meta_Keys::SUBMISSION_EMBED_ID, true ) );
		$this->assertSame( 'Embedded Form Page', get_post_meta( $id, Meta_Keys::SUBMISSION_PAGE_TITLE, true ) );

		// Frozen meta is NOT REST-visible (server-only, like the token).
		$this->assertFalse(
			$this->meta_is_rest_visible( Meta_Keys::EFFECTIVE_SETTINGS ),
			'Frozen effective settings must not be REST-visible.'
		);

		// Walk the flow and complete; the OVERRIDDEN recipient must receive the mail.
		$this->patch_page( $id, $token, 0, array( 'name' => 'Ada' ) );
		$this->patch_page( $id, $token, 1, array( 'message' => 'Complete' ) );
		$response = $this->complete( $id, $token );

		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( 'frozen-override@example.org', $captured );
		$this->assertNotContains( 'editor@example.org', $captured );
	}

	public function test_forged_complete_body_cannot_change_frozen_actions(): void {
		$captured = &$this->capture_recipients();

		$form_id = $this->create_two_page_form();
		$host_id = $this->create_overriding_host( $form_id, 'frozen-override@example.org' );

		[ , $created ] = $this->create_draft( $form_id, $host_id, self::OVERRIDE_EMBED_ID );
		$id            = (int) $created['response_id'];
		$token         = (string) $created['token'];

		$this->patch_page( $id, $token, 0, array( 'name' => 'Ada' ) );
		$this->patch_page( $id, $token, 1, array( 'message' => 'Complete' ) );

		// A forged complete that tries to inject a different recipient/source.
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses/' . $id . '/complete' );
		$request->set_header( 'X-PWForms-Token', $token );
		$request->set_body_params(
			array(
				'actions'   => array(
					array(
						'type' => 'email',
						'to'   => 'attacker@evil.example',
					),
				),
				'to'        => 'attacker@evil.example',
				'source_id' => 0,
				'embed_id'  => '40000000-0000-4000-8000-000000000099',
			)
		);
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		// The FROZEN override wins; the body injection is ignored.
		$this->assertContains( 'frozen-override@example.org', $captured );
		$this->assertNotContains( 'attacker@evil.example', $captured );
	}

	/**
	 * Build a completed two-page draft using an isolated configurable output action.
	 *
	 * @return array{Response_Service, int, int}
	 */
	private function prepared_output_response(): array {
		$form_id = $this->create_two_page_form();
		update_post_meta(
			$form_id,
			Meta_Keys::ACTIONS,
			array(
				array(
					'id'       => '33333333-3333-4333-8333-333333333333',
					'type'     => 'fixture-multi-output',
					'settings' => array( 'outputName' => 'Sentiment' ),
				),
				array(
					'id'       => '44444444-4444-4444-8444-444444444444',
					'type'     => 'email',
					'settings' => array(
						'to'           => 'editor@example.org',
						'subject'      => 'Multi-page output',
						'fromName'     => '',
						'replyToField' => '',
					),
				),
			)
		);

		$email    = new Email_Service();
		$registry = new Action_Type_Registry(
			array(
				new class() extends Action_Type {
					public function type(): string {
						return 'fixture-multi-output';
					}

					public function definition(): array {
						return array(
							'label'       => 'Multi-page fixture output',
							'description' => 'Publishes a deterministic sentiment field.',
							'icon'        => 'admin-generic',
							'defaults'    => array( 'outputName' => 'Sentiment' ),
							'controls'    => array(
								array(
									'key'   => 'outputName',
									'type'  => 'output_name',
									'label' => 'Output field',
								),
							),
							'outputs'     => array(
								'result' => array(
									'nameSetting' => 'outputName',
									'type'        => 'string',
								),
							),
						);
					}

					public function sanitize( array $config ): array {
						return array(
							'type'       => $this->type(),
							'outputName' => sanitize_text_field( (string) ( $config['outputName'] ?? '' ) ),
						);
					}

					public function run( array $config, Action_Context $context ): Action_Result {
						unset( $config, $context );

						return Action_Result::ok( array(), array( 'result' => 'positive' ) );
					}
				},
				new Email_Action( $email ),
				new Webhook_Action(),
			)
		);
		$registry->freeze();

		$resolver   = new Action_Resolver( $registry );
		$embed      = new Embed_Settings_Resolver( $resolver );
		$parser     = new Form_Schema_Parser();
		$submission = new Submission_Service(
			$parser,
			$email,
			action_runner: new Action_Runner( $registry ),
			action_resolver: $resolver,
			embed_resolver: $embed
		);
		$service    = new Response_Service(
			$email,
			$submission,
			$parser,
			new Field_Page_Validator( $submission ),
			$embed
		);

		$draft         = $service->create_draft( $form_id, 'https://example.org/contact/' );
		$submission_id = (int) $draft['response_id'];
		$pages         = $parser->parse_pages( $form_id );
		$service->save_page(
			$submission_id,
			0,
			array( 'name' => 'Ada' ),
			array( 'name' => 'Name' ),
			$pages
		);
		$service->save_page(
			$submission_id,
			1,
			array( 'message' => 'A useful product' ),
			array( 'message' => 'Message' ),
			$pages
		);

		return array( $service, $submission_id, $form_id );
	}

	/**
	 * Whether a submission meta key is exposed in REST (object-meta registry).
	 *
	 * @param string $meta_key Meta key.
	 * @return bool
	 */
	private function meta_is_rest_visible( string $meta_key ): bool {
		$registered = get_registered_meta_keys( 'post', Submission_Post_Type::POST_TYPE );

		return ! empty( $registered[ $meta_key ]['show_in_rest'] );
	}
}
