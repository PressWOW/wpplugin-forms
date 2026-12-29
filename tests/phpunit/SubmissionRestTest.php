<?php
/**
 * Submission REST endpoint integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Plugin;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\REST\Submission_Controller;

/**
 * @covers \PressWOW\Forms\REST\Submission_Controller
 * @covers \PressWOW\Forms\Services\Submission_Service
 */
final class SubmissionRestTest extends Integration_Test_Case {

	private const EMBED_ID = '50000000-0000-4000-8000-000000000001';

	public function set_up(): void {
		parent::set_up();
		$this->capture_wp_mail();
	}

	public function test_valid_submission_is_stored_and_returns_canonical_public_payload(): void {
		$form_id  = $this->make_form();
		$response = $this->dispatch_rest(
			'POST',
			'/pwforms/v1/submissions',
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ),
				'values'           => array( 'name' => 'Ada Lovelace', 'topics' => array( 'alpha' ), 'plan' => 'pro', 'country' => 'ch' ),
				'source_url'       => 'https://example.org/contact/',
			)
		);
		$data = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $data['success'] );
		$this->assertSame( array( 'redirect_url' => 'https://example.org/thanks/' ), $data['confirmation'] );
		$this->assertArrayNotHasKey( 'submission_id', $data );
		$this->assertArrayNotHasKey( 'spam_detected', $data );

		$ids = get_posts( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'posts_per_page' => 1, 'fields' => 'ids' ) );
		$this->assertCount( 1, $ids );
		$sub_id  = (int) $ids[0];
		$payload = get_post_meta( $sub_id, Meta_Keys::SUBMISSION_PAYLOAD, true );
		$results = get_post_meta( $sub_id, Meta_Keys::SUBMISSION_ACTION_RESULTS, true );
		$this->assertSame( $form_id, (int) get_post_meta( $sub_id, Meta_Keys::SUBMISSION_FORM_ID, true ) );
		$this->assertSame( 'https://example.org/contact/', get_post_meta( $sub_id, Meta_Keys::SUBMISSION_SOURCE_URL, true ) );
		$this->assertSame( 'pro', $payload['plan'] );
		$this->assertSame( 'ch', $payload['country'] );
		$this->assertTrue( $results[0]['success'] );
	}

	public function test_unknown_fields_validation_errors_multipage_and_draft_form_rejections(): void {
		$form_id = $this->make_form();

		$unknown = $this->dispatch_rest(
			'POST',
			'/pwforms/v1/submissions',
			array( 'form_id' => $form_id, 'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ), 'values' => array( 'name' => 'Ada', 'unexpected' => 'nope' ) )
		);
		$this->assertSame( 400, $unknown->get_status() );
		$this->assertSame( 'pwforms_unknown_fields', $unknown->get_data()['code'] );

		// Non-string touched_fields rejected at REST schema boundary.
		$bad_touched = $this->dispatch_rest( 'POST', '/pwforms/v1/submissions', array( 'form_id' => $form_id, 'values' => array( 'name' => 'Ada' ), 'touched_fields' => array( 'name', array( 'bad' ) ) ) );
		$this->assertSame( 400, $bad_touched->get_status() );
		$this->assertSame( 'rest_invalid_param', $bad_touched->get_data()['code'] );

		// Draft form cannot be submitted even with a previously issued token.
		$unpublished_form = $this->make_form( 'publish' );
		$valid_token      = $this->rendered_generation_token( $unpublished_form, 0, '' );
		wp_update_post( array( 'ID' => $unpublished_form, 'post_status' => 'draft' ) );
		$draft_res = $this->dispatch_rest( 'POST', '/pwforms/v1/submissions', array( 'form_id' => $unpublished_form, 'generation_token' => $valid_token, 'values' => array( 'name' => 'Ada' ) ) );
		$this->assertSame( 409, $draft_res->get_status() );
		$this->assertSame( 'pwforms_render_generation_conflict', $draft_res->get_data()['code'] );

		// Non-object values rejected by controller.
		$controller = Plugin::instance()->get_service( 'submission_controller' );
		$this->assertInstanceOf( Submission_Controller::class, $controller );
		$req = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
		$req->set_param( 'form_id', 123 );
		$req->set_param( 'values', 'not-an-object' );
		$err = $controller->create_submission( $req );
		$this->assertWPError( $err );
		$this->assertSame( 'pwforms_invalid_values', $err->get_error_code() );

		// Validation failure returns 400 with field_errors.
		$email_form = $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email","validationRules":[{"id":"412ce5a1-998d-4a3a-83bc-e0eac3fcd8a6","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->'
		);
		$invalid = $this->dispatch_rest( 'POST', '/pwforms/v1/submissions', array( 'form_id' => $email_form, 'generation_token' => $this->rendered_generation_token( $email_form, 0, '' ), 'values' => array( 'email' => 'not-an-email' ) ) );
		$this->assertSame( 400, $invalid->get_status() );
		$this->assertSame( 'pwforms_validation_failed', $invalid->get_data()['code'] );
		$this->assertArrayHasKey( 'email', $invalid->get_data()['data']['field_errors'] );

		// Multipage form rejected on direct /submissions route without leaking sensitive value.
		$multi = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password"} /--><!-- /wp:pwforms/page -->'
		);
		$multi_res = $this->dispatch_rest( 'POST', '/pwforms/v1/submissions', array( 'form_id' => $multi, 'generation_token' => $this->rendered_generation_token( $multi, 0, '' ), 'values' => array( 'name' => 'Ada' ), 'sensitive_values' => array( 'password' => 'future-secret' ) ) );
		$this->assertSame( 409, $multi_res->get_status() );
		$this->assertSame( 'pwforms_direct_submission_requires_single_page', $multi_res->get_data()['code'] );
		$this->assertStringNotContainsString( 'future-secret', (string) wp_json_encode( $multi_res->get_data() ) );
	}

	/** @dataProvider malformed_sensitive_provider */
	public function test_malformed_sensitive_values_return_redacted_400( array $sensitive, string $secret ): void {
		$form_id = $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"public","label":"Public"} /-->'
		);
		$res = $this->dispatch_rest(
			'POST',
			'/pwforms/v1/submissions',
			array( 'form_id' => $form_id, 'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ), 'values' => array( 'public' => 'Safe' ), 'sensitive_values' => $sensitive )
		);
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'pwforms_invalid_sensitive_values', $res->get_data()['code'] );
		$this->assertStringNotContainsString( $secret, (string) wp_json_encode( $res->get_data() ) );
	}

	/** @return array<string, array{array<string, mixed>, string}> */
	public static function malformed_sensitive_provider(): array {
		$s = 'invalid-sensitive-secret';
		return array(
			'unknown key'  => array( array( 'unknown' => $s ), $s ),
			'non-password' => array( array( 'public' => $s ), $s ),
			'array value'  => array( array( 'password' => array( $s ) ), $s ),
			'control byte' => array( array( 'password' => $s . "\x01" ), $s ),
			'overlong'     => array( array( 'password' => str_repeat( 'x', 4097 ) ), 'xxxx' ),
		);
	}

	public function test_touched_calculated_fields_preserve_visitor_override(): void {
		$form_id = $this->create_form(
			wp_slash(
				'<!-- wp:pwforms/textfield {"fieldKey":"source","label":"Source"} /-->'
				. '<!-- wp:pwforms/textfield {"fieldKey":"result","label":"Result","defaultValue":"=%source% + %source%"} /-->'
			)
		);
		$res = $this->dispatch_rest(
			'POST',
			'/pwforms/v1/submissions',
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ),
				'values'           => array( 'source' => '3', 'result' => 'visitor override' ),
				'touched_fields'   => array( 'source', 'result', 'unknown' ),
			)
		);
		$this->assertSame( 200, $res->get_status() );
		$ids     = get_posts( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'posts_per_page' => 1, 'orderby' => 'ID', 'order' => 'DESC', 'fields' => 'ids' ) );
		$payload = get_post_meta( (int) $ids[0], Meta_Keys::SUBMISSION_PAYLOAD, true );
		$this->assertSame( 'visitor override', $payload['result'] );
	}

	public function test_tamper_safe_overrides_ignore_body_injections_and_apply_trusted_embed_overrides(): void {
		$webhook_calls = array();
		$this->stub_http_response(
			static function ( mixed $pre, array $args, string $url ) use ( &$webhook_calls ): array {
				$webhook_calls[] = $url;
				return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
			}
		);

		$form_id = $this->make_form();
		$host_id = $this->create_landing_page( $form_id, array( 'embedId' => self::EMBED_ID ), array( 'post_title' => 'Contact Page' ) );

		$tampered = $this->dispatch_rest(
			'POST',
			'/pwforms/v1/submissions',
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->rendered_generation_token( $form_id, $host_id, self::EMBED_ID ),
				'values'           => array( 'name' => 'Mallory', 'topics' => array( 'alpha' ), 'plan' => 'pro', 'country' => 'ch' ),
				'source_id'        => $host_id,
				'embed_id'         => self::EMBED_ID,
				'to'               => 'attacker@evil.example',
				'redirect_url'     => 'https://evil.example/phish/',
				'actions'          => array(
					array( 'id' => '50000000-0000-4000-8000-000000000001', 'type' => 'email', 'requirement' => '', 'settings' => array( 'to' => 'attacker@evil.example' ) ),
					array( 'id' => '50000000-0000-4000-8000-000000000002', 'type' => 'webhook', 'requirement' => '', 'settings' => array( 'url' => 'https://evil.example/exfil' ) ),
				),
			)
		);
		$this->assertSame( 200, $tampered->get_status() );
		$this->assertSame( 'https://example.org/thanks/', $tampered->get_data()['confirmation']['redirect_url'] );
		$recipients = array_merge( ...array_map( static fn( array $m ): array => (array) $m['to'], $this->captured_mails() ) );
		$this->assertContains( 'editor@example.org', $recipients );
		$this->assertNotContains( 'attacker@evil.example', $recipients );
		$this->assertSame( array(), $webhook_calls );

		// Embed pointing at another form fails closed with 409 even when a valid token for form_id is supplied.
		$other_host = $this->create_landing_page(
			$this->make_form(),
			array(
				'embedId'         => self::EMBED_ID,
				'overrideActions' => true,
				'actions'         => array(
					array( 'id' => '50000000-0000-4000-8000-000000000003', 'type' => 'email', 'requirement' => '', 'settings' => array( 'to' => 'other@example.org' ) ),
				),
			)
		);
		$this->assertSame(
			409,
			$this->dispatch_rest(
				'POST',
				'/pwforms/v1/submissions',
				array(
					'form_id'          => $form_id,
					'generation_token' => $this->rendered_generation_token( $form_id, $host_id, self::EMBED_ID ),
					'values'           => array( 'name' => 'Ada' ),
					'source_id'        => $other_host,
					'embed_id'         => self::EMBED_ID,
				)
			)->get_status()
		);

		// Trusted post-content override applies.
		$override_host = $this->create_landing_page(
			$form_id,
			array(
				'embedId'         => self::EMBED_ID,
				'overrideActions' => true,
				'actions'         => array(
					array(
						'id'          => '22222222-2222-4222-8222-222222222222',
						'type'        => 'email',
						'requirement' => '',
						'settings'    => array( 'to' => 'security-test@example.com', 'subject' => 'Overridden', 'fromName' => '', 'replyToField' => '' ),
					),
				),
			)
		);
		$this->capture_wp_mail();
		$overridden = $this->dispatch_rest(
			'POST',
			'/pwforms/v1/submissions',
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->rendered_generation_token( $form_id, $override_host, self::EMBED_ID ),
				'values'           => array( 'name' => 'Ada', 'topics' => array(), 'plan' => 'pro', 'country' => 'ch' ),
				'source_id'        => $override_host,
				'embed_id'         => self::EMBED_ID,
			)
		);
		$this->assertSame( 200, $overridden->get_status() );
		$override_recipients = array_merge( ...array_map( static fn( array $m ): array => (array) $m['to'], $this->captured_mails() ) );
		$this->assertContains( 'security-test@example.com', $override_recipients );
		$this->assertNotContains( 'editor@example.org', $override_recipients );
	}

	private function make_form( string $status = 'publish' ): int {
		return $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->'
			. '<!-- wp:pwforms/multiple-checkboxes {"fieldKey":"topics","options":[{"value":"alpha","label":"Alpha"},{"value":"beta","label":"Beta"}]} /-->'
			. '<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","options":[{"value":"basic","label":"Basic"},{"value":"pro","label":"Pro"}]} /-->'
			. '<!-- wp:pwforms/dropdown {"fieldKey":"country","label":"Country","options":[{"value":"ch","label":"Switzerland"},{"value":"de","label":"Germany"}]} /-->',
			array(
				Meta_Keys::ACTIONS      => array(
					array( 'id' => '50000000-0000-4000-8000-000000000099', 'type' => 'email', 'requirement' => '', 'settings' => array( 'to' => 'editor@example.org', 'subject' => 'Submission' ) ),
				),
				Meta_Keys::REDIRECT_URL => 'https://example.org/thanks/',
			),
			array( 'post_status' => $status, 'post_title' => 'Submission Form' )
		);
	}
}
