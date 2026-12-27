<?php
/**
 * Submission REST tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Plugin;
use PressWOW\Forms\REST\Submission_Controller;

/**
 * @covers \PressWOW\Forms\REST\Submission_Controller
 * @covers \PressWOW\Forms\Services\Submission_Service
 */
final class SubmissionRestTest extends WP_UnitTestCase {
	use Rendered_Generation;

	private const EMBED_ID = '50000000-0000-4000-8000-000000000001';

	public function set_up(): void {
		parent::set_up();

		add_filter( 'pre_wp_mail', '__return_true' );
	}

	public function tear_down(): void {
		remove_filter( 'pre_wp_mail', '__return_true' );

		parent::tear_down();
	}

	public function test_valid_submission_is_stored_and_returns_public_payload(): void {
		$form_id = $this->create_form();

		$request = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ),
				'values'           => array(
					'name'    => 'Ada Lovelace',
					'topics'  => array( 'alpha' ),
					'plan'    => 'pro',
					'country' => 'ch',
				),
				'source_url'       => 'https://example.org/contact/',
			)
		);

		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'success'      => true,
				'redirect_url' => 'https://example.org/thanks/',
				'confirmation' => array(
					'redirect_url' => 'https://example.org/thanks/',
				),
			),
			$data
		);
		$this->assertArrayNotHasKey( 'submission_id', $data );

		$submissions = get_posts(
			array(
				'post_type'      => Submission_Post_Type::POST_TYPE,
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);

		$this->assertCount( 1, $submissions );
		$submission_id = (int) $submissions[0];
		$this->assertSame( $form_id, (int) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_FORM_ID, true ) );
		$this->assertTrue( (bool) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_EMAIL_SENT, true ) );
		$this->assertSame( 'https://example.org/contact/', get_post_meta( $submission_id, Meta_Keys::SUBMISSION_SOURCE_URL, true ) );
		$payload = get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, true );
		$this->assertSame( 'pro', $payload['plan'] );
		$this->assertSame( 'ch', $payload['country'] );
	}

	public function test_unknown_fields_are_rejected(): void {
		$form_id = $this->create_form();

		$request = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ),
				'values'           => array(
					'name'       => 'Ada',
					'unexpected' => 'nope',
				),
			)
		);

		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pwforms_unknown_fields', $data['code'] );
	}

	public function test_legacy_direct_endpoint_rejects_multipage_sensitive_submission(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Multipage direct bypass',
				'post_content' => '<!-- wp:pwforms/page {"pageIndex":0} -->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->'
					. '<!-- /wp:pwforms/page -->'
					. '<!-- wp:pwforms/page {"pageIndex":1} -->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password"} /-->'
					. '<!-- /wp:pwforms/page -->',
			)
		);

		$request = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ),
				'values'           => array( 'name' => 'Ada' ),
				'sensitive_values' => array( 'password' => 'future-page-secret' ),
			)
		);

		$response = rest_do_request( $request );
		$data     = $response->get_data();
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'pwforms_direct_submission_requires_single_page', $data['code'] );
		$this->assertStringNotContainsString( 'future-page-secret', wp_json_encode( $data ) );
	}

	public function test_malformed_direct_sensitive_values_return_redacted_client_errors(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Sensitive request errors',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password"} /-->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"public","label":"Public"} /-->',
			)
		);
		$secret  = 'invalid-sensitive-secret';
		$cases   = array(
			array( 'unknown' => $secret ),
			array( 'public' => $secret ),
			array( 'password' => array( $secret ) ),
			array( 'password' => $secret . "\x01" ),
			array( 'password' => str_repeat( 'x', 4097 ) ),
		);

		foreach ( $cases as $sensitive ) {
			$request = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
			$request->set_body_params(
				array(
					'form_id'          => $form_id,
					'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ),
					'values'           => array( 'public' => 'Safe' ),
					'sensitive_values' => $sensitive,
				)
			);
			$response = rest_do_request( $request );
			$data     = $response->get_data();
			$this->assertSame( 400, $response->get_status(), wp_json_encode( $data ) );
			$this->assertSame( 'pwforms_invalid_sensitive_values', $data['code'] );
			$this->assertStringNotContainsString( $secret, wp_json_encode( $data ) );
		}
	}

	public function test_validation_failure_returns_400_with_field_errors(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Validation REST Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email","validationRules":[{"id":"412ce5a1-998d-4a3a-83bc-e0eac3fcd8a6","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );

		$request = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ),
				'values'           => array( 'email' => 'not-an-email' ),
			)
		);

		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pwforms_validation_failed', $data['code'] );
		$this->assertArrayHasKey( 'field_errors', $data['data'] );
		$this->assertArrayHasKey( 'email', $data['data']['field_errors'] );
	}

	public function test_touched_calculated_fields_use_normalized_visitor_values(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Calculated REST Form',
				'post_content' => wp_slash(
					'<!-- wp:pwforms/textfield {"fieldKey":"source","label":"Source"} /-->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"result","label":"Result","defaultValue":"=%source% + %source%"} /-->'
				),
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );

		$request = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ),
				'values'           => array(
					'source' => '3',
					'result' => 'visitor override',
				),
				'touched_fields'   => array( 'source', 'result', 'unknown' ),
			)
		);

		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );

		$submissions = get_posts(
			array(
				'post_type'      => Submission_Post_Type::POST_TYPE,
				'posts_per_page' => 1,
				'orderby'        => 'ID',
				'order'          => 'DESC',
				'fields'         => 'ids',
			)
		);
		$this->assertNotEmpty( $submissions );
		$payload = get_post_meta( (int) $submissions[0], Meta_Keys::SUBMISSION_PAYLOAD, true );
		$this->assertSame( '3', $payload['source'] );
		$this->assertSame( 'visitor override', $payload['result'] );
	}

	public function test_touched_fields_rejects_non_string_items_at_the_rest_boundary(): void {
		$form_id = $this->create_form();
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
		$request->set_body_params(
			array(
				'form_id'        => $form_id,
				'values'         => array(
					'name'    => 'Ada',
					'topics'  => array(),
					'plan'    => 'pro',
					'country' => 'ch',
				),
				'touched_fields' => array( 'name', array( 'not-a-string' ) ),
			)
		);

		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $data['code'] );
	}

	public function test_draft_forms_cannot_be_submitted(): void {
		$form_id = $this->create_form( 'draft' );

		$request = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
		$request->set_body_params(
			array(
				'form_id' => $form_id,
				'values'  => array(
					'name' => 'Ada',
				),
			)
		);

		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'pwforms_render_generation_conflict', $data['code'] );
	}

	public function test_values_must_be_an_object(): void {
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
		$request->set_param( 'form_id', 123 );
		$request->set_param( 'values', 'not-an-object' );

		$controller = Plugin::instance()->get_service( 'submission_controller' );
		$this->assertInstanceOf( Submission_Controller::class, $controller );

		$response = $controller->create_submission( $request );

		$this->assertWPError( $response );
		$this->assertSame( 'pwforms_invalid_values', $response->get_error_code() );
	}

	/* -------------------------------------------------------------- */
	/* WX-3 tamper-safe override tests (the SECURITY proof).          */
	/* The submission endpoint is public; these prove the server      */
	/* IGNORES every client-sent override value and resolves the      */
	/* effective recipient/redirect/webhook from trusted post content */
	/* (source_id + immutable embed_id) only.                         */
	/* -------------------------------------------------------------- */

	/**
	 * Capture each notification email's `to`, swallowing the send.
	 *
	 * @return array<int, mixed> The shared capture buffer (by reference).
	 */
	private function &capture_mail(): array {
		static $captured = array();
		$captured        = array();

		remove_filter( 'pre_wp_mail', '__return_true' );
		add_filter(
			'pre_wp_mail',
			static function ( $short_circuit, array $atts ) use ( &$captured ) {
				$captured[] = $atts['to'];
				return true;
			},
			10,
			2
		);

		return $captured;
	}

	public function test_tampered_body_cannot_change_recipient_redirect_or_webhook(): void {
		$captured = &$this->capture_mail();

		$webhook_calls = array();
		add_filter(
			'pre_http_request',
			static function ( $preempt, array $args, string $url ) use ( &$webhook_calls ) {
				$webhook_calls[] = $url;
				return array(
					'headers'  => array(),
					'body'     => '',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);

		// Form A: admin recipient default + configured redirect, NO overrides.
		$form_id = $this->create_form();
		$host_id = self::factory()->post->create(
			array(
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_title'   => 'Contact Page',
				'post_content' => '<!-- wp:pwforms/form ' . wp_json_encode(
					array(
						'formId'  => $form_id,
						'embedId' => self::EMBED_ID,
					)
				) . ' /-->',
			)
		);

		$request = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->rendered_generation_token( $form_id, $host_id, self::EMBED_ID ),
				'values'           => array(
					'name'    => 'Mallory',
					'topics'  => array( 'alpha' ),
					'plan'    => 'pro',
					'country' => 'ch',
				),
				'source_id'        => $host_id,
				'embed_id'         => self::EMBED_ID,
				// Hostile injected fields the server MUST ignore entirely.
				'to'               => 'attacker@evil.example',
				'recipient_email'  => 'attacker@evil.example',
				'redirect_url'     => 'https://evil.example/phish/',
				'actions'          => array(
					array(
						'type' => 'email',
						'to'   => 'attacker@evil.example',
					),
					array(
						'type' => 'webhook',
						'url'  => 'https://evil.example/exfil',
					),
				),
			)
		);

		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );

		// Redirect is the FORM's configured one, never the injected body value.
		$this->assertSame( 'https://example.org/thanks/', $data['redirect_url'] );
		$this->assertSame( 'https://example.org/thanks/', $data['confirmation']['redirect_url'] );
		$submission_ids = get_posts(
			array(
				'post_type'      => Submission_Post_Type::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		$this->assertCount( 1, $submission_ids );
		$this->assertSame( $host_id, (int) get_post_meta( (int) $submission_ids[0], Meta_Keys::SUBMISSION_SOURCE_ID, true ) );
		$this->assertSame( 'Contact Page', get_post_meta( (int) $submission_ids[0], Meta_Keys::SUBMISSION_PAGE_TITLE, true ) );

		// The notification went to the TRUSTED admin default recipient, NOT the
		// attacker address injected in the body.
		$this->assertNotEmpty( $captured, 'No notification email was captured.' );
		$flat = array();
		foreach ( $captured as $to ) {
			$flat = array_merge( $flat, (array) $to );
		}
		$this->assertContains( 'editor@example.org', $flat );
		$this->assertNotContains( 'attacker@evil.example', $flat );

		// No webhook fired: the form has no webhook action and the injected one was
		// ignored.
		$this->assertSame( array(), $webhook_calls, 'A webhook fired from a body-injected action.' );

		remove_all_filters( 'pre_http_request' );
	}

	public function test_embed_identity_pointing_at_other_form_fails_closed(): void {
		$captured = &$this->capture_mail();

		$form_id  = $this->create_form();
		$other_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Other Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			)
		);
		// An embed of the OTHER form, overriding the recipient.
		$host_id = self::factory()->post->create(
			array(
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:pwforms/form ' . wp_json_encode(
					array(
						'formId'          => $other_id,
						'embedId'         => self::EMBED_ID,
						'overrideActions' => true,
						'actions'         => array(
							array(
								'type'         => 'email',
								'to'           => 'other-form-override@example.org',
								'subject'      => '',
								'fromName'     => '',
								'replyToField' => '',
							),
						),
					)
				) . ' /-->',
			)
		);

		$request = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
		$request->set_body_params(
			array(
				'form_id'   => $form_id,
				'values'    => array(
					'name'    => 'Ada',
					'topics'  => array(),
					'plan'    => 'pro',
					'country' => 'ch',
				),
				'source_id' => $host_id,
				'embed_id'  => self::EMBED_ID, // Names the OTHER form's embed.
			)
		);

		$response = rest_do_request( $request );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'pwforms_render_generation_conflict', $response->get_data()['code'] );
		$this->assertSame( array(), $captured );
	}

	public function test_overriding_embed_changes_recipient_for_that_placement(): void {
		$captured = &$this->capture_mail();

		$form_id = $this->create_form();
		$host_id = self::factory()->post->create(
			array(
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:pwforms/form ' . wp_json_encode(
					array(
						'formId'          => $form_id,
						'embedId'         => self::EMBED_ID,
						'overrideActions' => true,
						'actions'         => array(
							array(
								'type'         => 'email',
								'to'           => 'security-test@example.com',
								'subject'      => 'Overridden',
								'fromName'     => '',
								'replyToField' => '',
							),
						),
					)
				) . ' /-->',
			)
		);

		$request = new WP_REST_Request( 'POST', '/pwforms/v1/submissions' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->rendered_generation_token( $form_id, $host_id, self::EMBED_ID ),
				'values'           => array(
					'name'    => 'Ada',
					'topics'  => array(),
					'plan'    => 'pro',
					'country' => 'ch',
				),
				'source_id'        => $host_id,
				'embed_id'         => self::EMBED_ID,
			)
		);

		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );

		// The TRUSTED post-content override applies: mail goes to the overridden
		// recipient, not the admin default.
		$flat = array();
		foreach ( $captured as $to ) {
			$flat = array_merge( $flat, (array) $to );
		}
		$this->assertContains( 'security-test@example.com', $flat );
		$this->assertNotContains( 'editor@example.org', $flat );
	}

	private function create_form( string $status = 'publish' ): int {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => $status,
				'post_title'   => 'Submission Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- wp:pwforms/multiple-checkboxes {"fieldKey":"topics","options":[{"value":"alpha","label":"Alpha","defaultChecked":false},{"value":"beta","label":"Beta","defaultChecked":false}]} /--><!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","options":[{"value":"basic","label":"Basic"},{"value":"pro","label":"Pro"}]} /--><!-- wp:pwforms/dropdown {"fieldKey":"country","label":"Country","options":[{"value":"ch","label":"Switzerland"},{"value":"de","label":"Germany"}]} /--><!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
			)
		);

		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );
		update_post_meta( $form_id, Meta_Keys::REDIRECT_URL, 'https://example.org/thanks/' );

		return $form_id;
	}
}
