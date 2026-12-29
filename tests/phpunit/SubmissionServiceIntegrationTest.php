<?php
/**
 * Submission service integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Admin\Meta_Registrar;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Actions\Email_Action;
use PressWOW\Forms\Services\Actions\Webhook_Action;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Sensitive_Values;
use PressWOW\Forms\Services\Submission_Details;
use PressWOW\Forms\Services\Submission_Service;
use PressWOW\Forms\Services\Submission_Summary;

final class SubmissionServiceIntegrationTest extends Integration_Test_Case {

	private function webhook(): Webhook_Action {
		return new Webhook_Action( static fn( string $host ): array => array( '93.184.216.34', '2606:4700:4700::1111' ) );
	}

	private function service(): Submission_Service {
		return new Submission_Service( new Form_Schema_Parser(), new Email_Service() );
	}

	public function test_direct_submit_persists_final_fields_action_results_summary_and_completion_hook(): void {
		( new Meta_Registrar() )->register_meta();
		$registered = get_registered_meta_keys( 'post', Submission_Post_Type::POST_TYPE );
		$this->assertFalse( $registered[ Meta_Keys::SUBMISSION_FINAL_PAYLOAD ]['show_in_rest'] );
		$this->assertFalse( $registered[ Meta_Keys::SUBMISSION_FINAL_LABELS ]['show_in_rest'] );

		$form_id = $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"message","label":"Message"} /-->',
			array(
				Meta_Keys::ACTIONS => array(
					array( 'id' => '11111111-1111-4111-8111-111111111111', 'type' => 'fixture-final-output', 'settings' => array( 'outputName' => 'Sentiment' ) ),
					array( 'id' => '22222222-2222-4222-8222-222222222222', 'type' => 'email', 'settings' => array( 'to' => 'editor@example.org', 'subject' => 'Output', 'fromName' => '', 'replyToField' => '' ) ),
				),
			)
		);
		$this->capture_wp_mail();

		$email    = new Email_Service();
		$registry = new Action_Type_Registry(
			array(
				new class() extends Action_Type {
					public function type(): string { return 'fixture-final-output'; }
					public function definition(): array {
						return array(
							'label' => 'Fixture output', 'description' => 'Publishes one field.', 'icon' => 'admin-generic',
							'defaults' => array( 'outputName' => 'Sentiment' ),
							'controls' => array( array( 'key' => 'outputName', 'type' => 'output_name', 'label' => 'Output field' ) ),
							'outputs'  => array( 'result' => array( 'nameSetting' => 'outputName', 'type' => 'string' ) ),
						);
					}
					public function sanitize( array $config ): array { return array( 'type' => $this->type(), 'outputName' => sanitize_text_field( (string) ( $config['outputName'] ?? '' ) ) ); }
					public function run( array $config, Action_Context $context ): Action_Result { return Action_Result::ok( array(), array( 'result' => 'positive' ) ); }
				},
				new Email_Action( $email ),
				$this->webhook(),
			)
		);
		$registry->freeze();
		$service = new Submission_Service( new Form_Schema_Parser(), $email, action_runner: new Action_Runner( $registry ), action_resolver: new Action_Resolver( $registry ) );

		$completed = array();
		$this->track_filter(
			'pwforms_actions_completed',
			static function ( int $sid, int $fid, array $submitted, array $final, $results ) use ( &$completed ): void {
				$completed = compact( 'sid', 'fid', 'submitted', 'final', 'results' );
			},
			10,
			5
		);

		$response = $service->submit( $form_id, array( 'message' => 'A useful product' ), 'https://example.org/contact/' );
		$this->assertIsArray( $response );
		$this->assertTrue( $response['success'] );
		$this->assertSame( $form_id, $completed['fid'] );
		$this->assertSame( array( 'message' => 'A useful product', 'sentiment' => 'positive' ), $completed['final'] );

		$sid = $completed['sid'];
		$this->assertSame( array( 'message' => 'A useful product' ), get_post_meta( $sid, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( $completed['final'], get_post_meta( $sid, Meta_Keys::SUBMISSION_FINAL_PAYLOAD, true ) );
		$this->assertSame( array( 'message' => 'Message', 'sentiment' => 'Sentiment' ), get_post_meta( $sid, Meta_Keys::SUBMISSION_FINAL_LABELS, true ) );
		$this->assertCount( 2, get_post_meta( $sid, Meta_Keys::SUBMISSION_ACTION_RESULTS, true ) );
		$this->assertStringContainsString( 'Sentiment: positive', (string) get_post_field( 'post_content', $sid ) );
		$this->assertStringNotContainsString( '<strong>Sentiment:</strong>', (string) get_post_field( 'post_content', $sid ) );
	}

	/** @dataProvider required_meta_failure_modes */
	public function test_direct_submit_isolates_required_meta_persistence_failures( bool $should_throw ): void {
		$form_id = $this->create_form( '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->' );
		$this->capture_wp_mail();
		$this->track_filter(
			'update_post_metadata',
			static function ( mixed $check, int $oid, string $key ) use ( $should_throw ): mixed {
				if ( Meta_Keys::SUBMISSION_FINAL_LABELS !== $key ) {
					return $check;
				}
				if ( $should_throw ) {
					throw new RuntimeException( 'Injected failure.' );
				}
				return false;
			},
			10,
			3
		);

		$completed = 0;
		$ran       = 0;
		$this->track_filter( 'pwforms_actions_completed', static function () use ( &$completed ): void { ++$completed; } );
		$this->track_filter( 'pwforms_action_run', static function () use ( &$ran ): void { ++$ran; } );

		$response = $this->service()->submit( $form_id, array( 'name' => 'Ada' ), 'https://example.org/contact/' );
		$this->assertWPError( $response );
		$this->assertSame( 'pwforms_submission_persistence_failed', $response->get_error_code() );
		$this->assertSame( 1, $ran );
		$this->assertSame( 0, $completed );
	}

	/** @return array<string, array{bool}> */
	public static function required_meta_failure_modes(): array {
		return array(
			'false return' => array( false ),
			'throwable'    => array( true ),
		);
	}

	public function test_email_failure_is_non_blocking_and_recorded_in_action_results(): void {
		$form_id = $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			array( Meta_Keys::REDIRECT_URL => 'https://example.org/thanks/' )
		);
		$this->track_filter( 'pre_wp_mail', '__return_false' );
		$this->track_filter( 'pwforms_actions_completed', static function (): void { throw new RuntimeException( 'Observer failed.' ); } );

		$result = $this->service()->submit( $form_id, array( 'name' => 'Ada' ), 'https://example.org/contact/' );
		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame( array( 'redirect_url' => 'https://example.org/thanks/' ), $result['confirmation'] );

		$sid     = $this->latest_submission_id();
		$results = get_post_meta( $sid, Meta_Keys::SUBMISSION_ACTION_RESULTS, true );
		$this->assertCount( 1, $results );
		$this->assertSame( 'email', $results[0]['type'] );
		$this->assertFalse( $results[0]['success'] );
	}

	public function test_summary_blocks_budget_and_action_status_formatting(): void {
		$form_id  = $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name &amp; Role"} /-->'
			. '<!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"empty","label":"Empty field"} /-->'
			. '<!-- wp:pwforms/multiple-checkboxes {"fieldKey":"topics","label":"Topics","options":[{"value":"a","label":"A"},{"value":"b","label":"B"}]} /-->'
		);
		$embed_id = wp_generate_uuid4();
		$host_id  = $this->create_landing_page( $form_id, array( 'embedId' => $embed_id ), array( 'post_title' => 'Summary host' ) );
		$canon    = esc_url_raw( (string) get_permalink( $host_id ) );
		$reported = $canon . '?browser=1#form';
		$this->capture_wp_mail();

		$result = $this->service()->submit(
			$form_id,
			array( 'name' => 'Ada <script>alert(1)</script>', 'message' => 'Hello', 'empty' => '', 'topics' => array( 'a', 'b' ) ),
			$reported,
			$host_id,
			$embed_id
		);
		$this->assertIsArray( $result );
		$sid     = $this->latest_submission_id();
		$content = (string) get_post_field( 'post_content', $sid );

		$this->assertStringContainsString( '<strong>Page Title:</strong><br>Summary host', $content );
		$this->assertStringContainsString( '<a href="' . esc_url( $canon ) . '">', $content );
		$this->assertStringNotContainsString( '<a href="' . esc_url( $reported ) . '"', $content );
		$this->assertStringContainsString( '<strong>Topics:</strong><br>a, b', $content );
		$this->assertStringContainsString( '<strong>Empty field:</strong><br>Empty', $content );
		$this->assertStringNotContainsString( '<script>', $content );
		$this->assertFalse( metadata_exists( 'post', $sid, '_pwforms_ip_address' ) );

		// Budget cap truncates overflow fields.
		$budgeted = Submission_Summary::build(
			array( 'first' => str_repeat( 'a', 20000 ), 'second' => 'Omitted' ),
			array( 'first' => 'First', 'second' => 'Second' ),
			new Submission_Details( 'https://example.org/', '2026-07-18 12:34:56' )
		);
		$this->assertStringContainsString( 'Value omitted from details.', $budgeted );

		// Action paragraph formatting & redaction within normal budget.
		$action_summary = Submission_Summary::build(
			array( 'first' => 'Short value' ),
			array( 'first' => 'First' ),
			new Submission_Details( 'https://example.org/', '2026-07-18 12:34:56' ),
			array(
				array( 'type' => 'fx', 'label' => 'Safe <Fx>', 'status' => 'success', 'meta' => array( 'url' => 'https://example.org/h', 'headers' => array( 'Secret' => 'v' ), 'body' => 'secret' ), 'outputs' => array( array( 'label' => 'Gen', 'value' => 'Ok' ) ) ),
				array( 'type' => 'br', 'label' => 'Broken', 'status' => 'failed', 'message' => 'Failed.' ),
				array( 'type' => 'ms', 'label' => 'missing', 'status' => 'skipped', 'message' => 'Unavailable.' ),
			)
		);
		$this->assertStringContainsString( '<strong>Safe:</strong><br>Succeeded; URL: https://example.org/h; Gen: Ok', $action_summary );
		$this->assertStringNotContainsString( 'Secret', $action_summary );
		$this->assertStringContainsString( '<strong>Broken:</strong><br>Failed; Failed.', $action_summary );
		$this->assertStringContainsString( '<strong>missing:</strong><br>Skipped; Unavailable.', $action_summary );
	}

	public function test_default_admin_email_multiple_email_actions_webhook_url_and_hooks(): void {
		$this->capture_wp_mail();

		// Default site admin email when no custom actions configured.
		$default_form = $this->create_form( '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->' );
		$def_res      = $this->service()->submit( $default_form, array( 'name' => 'Ada' ), 'https://example.org/' );
		$this->assertSame( array( 'redirect_url' => '' ), $def_res['confirmation'] );
		$this->assertSame( array( get_option( 'admin_email' ) ), $this->captured_mails()[0]['to'] );

		// Two email actions: literal + %Email% placeholder.
		$this->capture_wp_mail();
		$two_form = $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->',
			array(
				Meta_Keys::ACTIONS => array(
					array( 'id' => '33333333-3333-4333-8333-333333333331', 'type' => 'email', 'requirement' => '', 'settings' => array( 'to' => 'admin@example.org', 'subject' => 'Admin copy' ) ),
					array( 'id' => '33333333-3333-4333-8333-333333333332', 'type' => 'email', 'requirement' => '', 'settings' => array( 'to' => '%Email%', 'subject' => 'Your copy' ) ),
				),
			)
		);
		$this->assertIsArray( $this->service()->submit( $two_form, array( 'email' => 'visitor@example.org' ), 'https://example.org/' ) );
		$tos = array_map( static fn( array $m ): array => (array) $m['to'], $this->captured_mails() );
		$this->assertCount( 2, $tos );
		$this->assertContains( array( 'admin@example.org' ), $tos );
		$this->assertContains( array( 'visitor@example.org' ), $tos );

		// Webhook placeholder URL encoding.
		$requests = array();
		$this->stub_http_response(
			static function ( mixed $pre, array $args, string $url ) use ( &$requests ): array {
				$requests[] = $url;
				return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => '' ), 'cookies' => array(), 'filename' => '' );
			}
		);
		$wh_form  = $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->',
			array(
				Meta_Keys::ACTIONS => array(
					array(
						'id'          => '33333333-3333-4333-8333-333333333333',
						'type'        => 'webhook',
						'requirement' => '',
						'settings'    => array( 'url' => 'https://hooks.example.org/?email=%Email%' ),
					),
				),
			)
		);
		$email    = new Email_Service();
		$registry = new Action_Type_Registry( array( new Email_Action( $email ), $this->webhook() ) );
		$registry->freeze();
		$wh_svc   = new Submission_Service( new Form_Schema_Parser(), $email, action_runner: new Action_Runner( $registry ), action_resolver: new Action_Resolver( $registry ) );
		$this->assertIsArray( $wh_svc->submit( $wh_form, array( 'email' => 'a+b@example.org' ), 'https://example.org/' ) );
		$this->assertSame( array( 'https://hooks.example.org/?email=a%2Bb%40example.org' ), $requests );

		// Stored hook & success response filter.
		$stored_args = array();
		$this->track_filter( 'pwforms_submission_stored', static function ( int $sid, int $fid, array $p ) use ( &$stored_args ): void { $stored_args = compact( 'sid', 'fid', 'p' ); }, 10, 3 );
		$this->track_filter(
			'pwforms_submission_success_response',
			static function ( array $res, int $sid ): array {
				$res['confirmation']['redirect_url'] = 'https://example.org/filtered/?s=' . $sid;
				return $res;
			},
			10,
			2
		);
		$hook_form = $this->create_form( '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- wp:pwforms/single-checkbox {"fieldKey":"consent","label":"Consent","value":"yes"} /-->' );
		$filtered  = $this->service()->submit( $hook_form, array( 'name' => '<b>Ada</b>', 'consent' => 'yes' ), 'https://example.org/' );
		$this->assertSame( 'https://example.org/filtered/?s=' . $stored_args['sid'], $filtered['confirmation']['redirect_url'] );
		$this->assertSame( array( 'name' => 'Ada', 'consent' => 'yes' ), $stored_args['p'] );
	}

	/** @dataProvider validation_contract_provider */
	public function test_field_validation_rules_and_structured_types( string $blocks, array $invalid_values, array $expected_error_keys, array $valid_values, array $expected_stored = array() ): void {
		$this->capture_wp_mail();
		$form_id = $this->create_form( wp_slash( $blocks ) );
		$service = $this->service();

		if ( array() !== $expected_error_keys ) {
			$failed = $service->submit( $form_id, $invalid_values, 'https://example.org/source/' );
			$this->assertWPError( $failed );
			$this->assertSame( 'pwforms_validation_failed', $failed->get_error_code() );
			foreach ( $expected_error_keys as $key ) {
				$this->assertArrayHasKey( $key, $failed->get_error_data()['field_errors'] );
			}
		}

		$passed = $service->submit( $form_id, $valid_values, 'https://example.org/source/' );
		$this->assertIsArray( $passed );
		$this->assertTrue( $passed['success'] );
		if ( array() !== $expected_stored ) {
			$this->assertSame( $expected_stored, $this->latest_submission_payload() );
		}
	}

	/** @return array<string, array{string, array<string, mixed>, array<int, string>, array<string, mixed>, array<string, mixed>}> */
	public static function validation_contract_provider(): array {
		$req = static fn( string $id ): string => '"validationRules":[{"id":"' . $id . '","type":"required","parameters":[],"messageMode":"default","message":""}]';
		return array(
			'email format'       => array(
				'<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email",' . $req( '9cffe18a-50ca-4599-81e2-b39314b631e5' ) . '} /-->',
				array( 'email' => 'name@example' ),
				array( 'email' ),
				array( 'email' => 'name+tag@example.co.uk' ),
				array( 'email' => 'name+tag@example.co.uk' ),
			),
			'phone 5+ digits'    => array(
				'<!-- wp:pwforms/textfield {"fieldKey":"phone","label":"Phone","inputType":"tel"} /-->',
				array( 'phone' => '12 34' ),
				array( 'phone' ),
				array( 'phone' => '+41 79 123 45 67' ),
				array( 'phone' => '+41 79 123 45 67' ),
			),
			'url protocol-free'  => array(
				'<!-- wp:pwforms/textfield {"fieldKey":"site","label":"Website","inputType":"url"} /-->',
				array( 'site' => 'example' ),
				array( 'site' ),
				array( 'site' => 'example.com/path' ),
				array( 'site' => 'example.com/path' ),
			),
			'signed integer'     => array(
				'<!-- wp:pwforms/textfield {"fieldKey":"qty","label":"Qty","inputType":"number"} /-->',
				array( 'qty' => '4.2' ),
				array( 'qty' ),
				array( 'qty' => '<b>-0007</b>' ),
				array( 'qty' => '-7' ),
			),
			'min & max length'   => array(
				'<!-- wp:pwforms/textfield {"fieldKey":"code","label":"Code","validationRules":[{"id":"8a5da1b6-50ea-4a7d-8bc0-7ad83a5d8705","type":"minimum_length","parameters":{"length":3},"messageMode":"default","message":""},{"id":"3b067c9b-7a7e-4cbe-8149-d97a079fdecc","type":"maximum_length","parameters":{"length":5},"messageMode":"default","message":""}]} /-->',
				array( 'code' => '123456' ),
				array( 'code' ),
				array( 'code' => '12345' ),
				array( 'code' => '12345' ),
			),
			'required choices'   => array(
				'<!-- wp:pwforms/dropdown {"fieldKey":"country","label":"Country","options":[{"value":"ch","label":"Switzerland"}],' . $req( '9cffe18a-50ca-4599-81e2-b39314b631e5' ) . '} /--><!-- wp:pwforms/single-checkbox {"fieldKey":"consent","label":"Consent","value":"yes",' . $req( '5ab36c8c-dd46-4d4c-8bf7-a0ee9d81d8e4' ) . '} /-->',
				array( 'country' => '', 'consent' => '' ),
				array( 'country', 'consent' ),
				array( 'country' => 'ch', 'consent' => 'yes' ),
				array( 'country' => 'ch', 'consent' => 'yes' ),
			),
			'optional empty'     => array(
				'<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->',
				array(),
				array(),
				array( 'email' => '' ),
				array( 'email' => '' ),
			),
			'structured fields'  => array(
				'<!-- wp:pwforms/textfield {"fieldKey":"date","label":"Date","inputType":"date","formatPattern":"DD.MM.YYYY",' . $req( '54107bda-86dc-4a47-87e1-92cce1bd15d4' ) . '} /-->'
				. '<!-- wp:pwforms/textfield {"fieldKey":"time","label":"Time","inputType":"time","formatPattern":"HH:MM AM/PM",' . $req( 'acfb7cf1-0d58-405e-800d-f2f17ae1360f' ) . '} /-->'
				. '<!-- wp:pwforms/textfield {"fieldKey":"ratio","label":"Ratio","inputType":"decimal","decimalPlaces":15,"decimalSeparator":".",' . $req( '264e49fa-8cc8-460e-83cd-533d6ccc97dd' ) . '} /-->'
				. '<!-- wp:pwforms/textfield {"fieldKey":"amount","label":"Amount","inputType":"currency","decimalPlaces":2,"decimalSeparator":",","groupingSeparator":" ","currencySymbol":"CHF","currencyPosition":"left",' . $req( '9f062008-434f-41e7-81a0-95ef4229efe7' ) . '} /-->',
				array( 'date' => '123', 'time' => '13:00 PM', 'ratio' => '0.0000000000000001', 'amount' => 'EUR 10,00' ),
				array( 'date', 'time', 'ratio', 'amount' ),
				array( 'date' => '29.02.2024', 'time' => '9:30 PM', 'ratio' => '90071992547409.1', 'amount' => 'CHF 1,000.50' ),
				array( 'date' => '2024-02-29', 'time' => '21:30', 'ratio' => '90071992547409.1', 'amount' => '1000.5' ),
			),
		);
	}

	public function test_adversarial_shapes_email_availability_single_clock_password_and_page_validator(): void {
		$this->capture_wp_mail();
		$service = $this->service();

		// Adversarial field shapes rejected without leaking values.
		$shape_form = $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->'
			. '<!-- wp:pwforms/single-checkbox {"fieldKey":"consent","label":"Consent","value":"yes"} /-->'
			. '<!-- wp:pwforms/multiple-checkboxes {"fieldKey":"topics","label":"Topics","options":[{"value":"alpha","label":"Alpha"},{"value":"beta","label":"Beta"}]} /-->'
			. '<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","options":[{"value":"basic","label":"Basic"}]} /-->'
			. '<!-- wp:pwforms/dropdown {"fieldKey":"country","label":"Country","options":[{"value":"ch","label":"Switzerland"}]} /-->'
		);
		foreach (
			array(
				array( 'name', array( 'nested' ), 'nested' ),
				array( 'name', (object) array( 'bad' => true ), 'bad' ),
				array( 'consent', 'forged-consent', 'forged-consent' ),
				array( 'plan', array( 'basic' ), 'basic' ),
				array( 'country', 'forged-country', 'forged-country' ),
				array( 'topics', 'alpha', 'alpha' ),
				array( 'topics', array( 'alpha', 'alpha' ), 'alpha' ),
				array( 'topics', array( 'alpha', 'forged-topic' ), 'forged-topic' ),
			) as [ $key, $raw, $secret ]
		) {
			$err = $service->submit( $shape_form, array( $key => $raw ), 'https://example.org/' );
			$this->assertWPError( $err );
			$this->assertSame( array( 'This field contains an invalid value.' ), $err->get_error_data()['field_errors'][ $key ] );
			$this->assertStringNotContainsString( $secret, (string) wp_json_encode( $err->get_error_data() ) );
		}

		// WordPress email availability + ordered duplicate messages + single validation clock.
		$taken_email = 'taken-' . wp_generate_password( 8, false ) . '@example.com';
		self::factory()->user->create( array( 'user_email' => $taken_email ) );
		$clock_calls = 0;
		$clocked_svc = new Submission_Service(
			new Form_Schema_Parser(),
			new Email_Service(),
			validation_clock_factory: static function () use ( &$clock_calls ): array {
				++$clock_calls;
				return array( 'timezone' => 'Europe/Zurich', 'serverTimestamp' => '2026-08-02T12:00:00+02:00' );
			}
		);
		$dup_form = $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email","validationRules":[{"id":"00000000-0000-4000-8000-000000000041","type":"wordpress_email_available","parameters":[],"messageMode":"custom","message":"Email taken"}]} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"code","label":"Code","validationRules":[{"id":"00000000-0000-4000-8000-000000000011","type":"minimum_length","parameters":{"length":5},"messageMode":"custom","message":"Same"},{"id":"00000000-0000-4000-8000-000000000012","type":"custom_formula","parameters":{"formula":"=false"},"messageMode":"custom","message":"Same"}]} /-->'
		);
		$err = $clocked_svc->submit( $dup_form, array( 'email' => $taken_email, 'code' => 'x' ), 'https://example.org/' );
		$this->assertWPError( $err );
		$this->assertSame( 1, $clock_calls );
		$this->assertSame( array( 'Email taken' ), $err->get_error_data()['field_errors']['email'] );
		$this->assertSame( array( 'Same', 'Same' ), $err->get_error_data()['field_errors']['code'] );

		// Transient password validation without storage.
		$pw_form = $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password","validationRules":[{"id":"3f417894-4360-4c66-8df9-11d07955809e","type":"required","parameters":[],"messageMode":"default","message":""},{"id":"cef6de99-eb54-4ed3-8426-973b8f67ed1e","type":"minimum_length","parameters":{"length":3},"messageMode":"default","message":""}]} /-->'
		);
		$schema  = ( new Form_Schema_Parser() )->parse_form( $pw_form );
		$short   = Sensitive_Values::from_request( array( 'password' => 'ab' ), $schema, array( 'password' ) );
		$this->assertWPError( $service->submit( $pw_form, array(), 'https://example.org/', sensitive_values: $short ) );
		$valid_pw = Sensitive_Values::from_request( array( 'password' => ' secret ' ), $schema, array( 'password' ) );
		$this->assertIsArray( $service->submit( $pw_form, array(), 'https://example.org/', sensitive_values: $valid_pw ) );
		$this->assertArrayNotHasKey( 'password', $this->latest_submission_payload() );

		// Submission_Validator::validate_page() parity + unknown out-of-page rejection.
		$validator = $service->validator();
		$pv_schema = array(
			'visible' => array( 'key' => 'visible', 'type' => 'textfield', 'compiledValidationRules' => array() ),
			'hidden'  => array( 'key' => 'hidden', 'type' => 'textfield', 'compiledValidationRules' => array() ),
			'other'   => array( 'key' => 'other', 'type' => 'textfield' ),
		);
		$this->assertTrue( $validator->validate_page( array( 'visible' => 'ok', 'hidden' => '' ), $pv_schema, array( 'field_keys' => array( 'visible', 'hidden' ) ), array( 'visible' ) ) );
		$this->assertWPError( $validator->validate_page( array( 'visible' => 'ok', 'other' => 'forged' ), $pv_schema, array( 'field_keys' => array( 'visible', 'hidden' ) ), array( 'visible' ) ) );
	}

	public function test_derived_keys_and_anonymous_quotes_kses_contract(): void {
		$this->capture_wp_mail();

		// Duplicate labels yield distinct derived keys and render Label: value in email.
		$derived_form = $this->create_form(
			wp_slash(
				'<!-- wp:pwforms/textfield {"label":"Full Name"} /-->'
				. '<!-- wp:pwforms/textfield {"label":"Email","inputType":"email"} /-->'
				. '<!-- wp:pwforms/textfield {"label":"Email","inputType":"email"} /-->'
			)
		);
		$captured_email = array();
		$this->track_filter( 'pwforms_email_notification', static function ( array $e ) use ( &$captured_email ): array { $captured_email = $e; return $e; } );
		$this->assertIsArray( $this->service()->submit( $derived_form, array( 'full-name' => 'Ada', 'email' => 'ada@example.org', 'email-2' => 'work@example.org' ), 'https://example.org/' ) );
		$this->assertSame( array( 'full-name' => 'Full Name', 'email' => 'Email', 'email-2' => 'Email' ), get_post_meta( $this->latest_submission_id(), Meta_Keys::SUBMISSION_LABELS, true ) );
		$this->assertStringContainsString( "Email:\nwork@example.org", (string) $captured_email['text'] );

		// Anonymous submission with quotes & query URL survives KSES byte-identically.
		$this->as_user( 0 );
		$form_id = $this->create_form( '<!-- wp:pwforms/textarea {"fieldKey":"notes","label":"Notes"} /-->' );
		$host_id = $this->create_landing_page( $form_id, array( 'embedId' => '11111111-1111-4111-8111-111111111111' ), array( 'post_title' => 'Quote & "Order" Page' ) );
		$this->track_filter( 'page_link', static fn( string $url, int $pid ): string => $pid === $host_id ? 'https://example.org/order/?plan=pro&ref=home' : $url, 10, 2 );

		$notes = "O'Brien \"Pro\" & Team 100%\r\nLine 2";
		$this->assertIsArray( $this->service()->submit( $form_id, array( 'notes' => $notes ), 'https://example.org/ignored/', $host_id, '11111111-1111-4111-8111-111111111111' ) );
		$this->assertSame( array( 'notes' => $notes ), $this->latest_submission_payload() );
		$summary = Submission_Summary::build( array( 'notes' => $notes ), array( 'notes' => 'Notes' ), new Submission_Details( 'https://example.org/order/?plan=pro&ref=home', '2026-12-05 10:00:00', 'Quote & "Order" Page' ) );
		$this->assertSame( $summary, wp_unslash( wp_filter_post_kses( wp_slash( $summary ) ) ) );
	}

	public function test_calculated_defaults_touched_overrides_currency_rounding_and_visibility_interactions(): void {
		$this->capture_wp_mail();
		$service = $this->service();

		// Untouched recalculation vs touched visitor override + unknown touched keys ignored.
		$calc_form = $this->create_formula_form(
			array(
				array( 'textfield', array( 'fieldKey' => 'source', 'label' => 'Source' ) ),
				array( 'textfield', array( 'fieldKey' => 'double', 'label' => 'Double', 'defaultValue' => '=%source% + %source%' ) ),
				array( 'textfield', array( 'fieldKey' => 'summary', 'label' => 'Summary', 'defaultValue' => 'Result: (=%double%)' ) ),
			)
		);
		$this->assertIsArray( $service->submit( $calc_form, array( 'source' => '4', 'double' => 'tampered', 'summary' => 'tampered' ), 'https://example.org/', 0, '', array( 'source', 'missing' ) ) );
		$this->assertSame( array( 'source' => '4', 'double' => '8', 'summary' => 'Result: 8' ), $this->latest_submission_payload() );

		$this->assertIsArray( $service->submit( $calc_form, array( 'source' => '4', 'double' => '" autofocus onfocus=alert(1)', 'summary' => 'tampered' ), 'https://example.org/', 0, '', array( 'double' ) ) );
		$this->assertSame( array( 'source' => '4', 'double' => '" autofocus onfocus=alert(1)', 'summary' => 'Result: " autofocus onfocus=alert(1)' ), $this->latest_submission_payload() );

		// Rounded currency stays canonical across untouched & touched paths.
		$cur   = static fn( string $k, string $l, string $def ): array => array( 'textfield', array( 'fieldKey' => $k, 'label' => $l, 'inputType' => 'currency', 'defaultValue' => $def, 'decimalPlaces' => 2, 'decimalSeparator' => '.', 'groupingSeparator' => "'", 'currencySymbol' => 'CHF' ) );
		$final = $cur( 'final_total', 'Final Total', '=round(%subtotal% - %discount% + %tax%, 2)' );
		$final[1]['validationRules'] = array( array( 'id' => '00000000-0000-4000-8000-000000000153', 'type' => 'custom_formula', 'parameters' => array( 'formula' => '=%value% == round(%subtotal% - %discount% + %tax%, 2)' ), 'messageMode' => 'custom', 'message' => 'Mismatch' ) );
		$cur_form = $this->create_formula_form(
			array( $cur( 'subtotal', 'Subtotal', '=round(1450 * 2, 2)' ), $cur( 'discount', 'Discount', '=round(%subtotal% * 0.1, 2)' ), $cur( 'tax', 'Tax', '=round((%subtotal% - %discount%) * 0.081, 2)' ), $final, $cur( 'dependent', 'Dependent', '=%final_total%' ) )
		);
		$vals = array( 'subtotal' => '2900', 'discount' => '290', 'tax' => '211.41', 'final_total' => 'tampered', 'dependent' => 'tampered' );
		$this->assertIsArray( $service->submit( $cur_form, $vals, 'https://example.org/' ) );
		$this->assertSame( '2821.41', $this->latest_submission_payload()['final_total'] );
		$vals['final_total'] = "CHF 2'821.41";
		$this->assertIsArray( $service->submit( $cur_form, $vals, 'https://example.org/', 0, '', array( 'final_total' ) ) );
		$this->assertSame( '2821.41', $this->latest_submission_payload()['dependent'] );

		// Transitive calculated validation dependencies fixture.
		$fixture = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/calculated-validation-dependencies.json' ), true, 512, JSON_THROW_ON_ERROR );
		$fields  = array();
		foreach ( $fixture['fields'] as $f ) {
			$attrs = array( 'fieldKey' => $f['key'], 'label' => $f['label'], 'defaultValue' => $f['authoredDefault'] );
			if ( is_array( $f['validation'] ) ) {
				$attrs['validationRules'] = array( array( 'id' => '00000000-0000-4000-8000-' . str_pad( (string) ( count( $fields ) + 1 ), 12, '0', STR_PAD_LEFT ), 'type' => 'equals_field', 'parameters' => array( 'fieldKey' => $f['validation']['fieldKey'], 'caseInsensitive' => false ), 'messageMode' => 'custom', 'message' => $f['validation']['message'] ) );
			}
			$fields[] = array( 'textfield', $attrs );
		}
		$trans_form = $this->create_formula_form( $fields );
		$this->assertWPError( $service->submit( $trans_form, $fixture['initialValues'], 'https://example.org/' ) );
		$accepted = $service->submit( $trans_form, array_merge( $fixture['initialValues'], array( 'source' => $fixture['changedSource'], 'derived' => 'tampered', 'transitive' => 'tampered', 'dormant' => $fixture['changedSource'] ) ), 'https://example.org/' );
		$this->assertIsArray( $accepted );
		$this->assertSame( $fixture['changedSource'], $this->latest_submission_payload()['transitive'] );

		// Static ref failures stay empty even in lazy branches; hidden values discarded; omitted defaultChecked stays unchecked.
		$edge_form = $this->create_formula_form(
			array(
				array( 'textfield', array( 'fieldKey' => 'gate', 'label' => 'Gate' ) ),
				array( 'textfield', array( 'fieldKey' => 'secret', 'label' => 'Secret', 'visibilityCondition' => '=%gate% == "yes"', 'validationRules' => array( array( 'id' => '00000000-0000-4000-8000-000000000103', 'type' => 'required', 'parameters' => array(), 'messageMode' => 'default', 'message' => '' ) ) ) ),
				array( 'textfield', array( 'fieldKey' => 'summary', 'label' => 'Summary', 'defaultValue' => 'Value: (=%secret%)' ) ),
				array( 'textfield', array( 'fieldKey' => 'bad_ref', 'defaultValue' => '=if(true, 7, %missing%)' ) ),
				array( 'textfield', array( 'fieldKey' => 'lazy_ok', 'defaultValue' => '=if(true, 7, 1 / 0)' ) ),
				array( 'single-checkbox', array( 'fieldKey' => 'consent', 'label' => 'Consent', 'value' => 'yes', 'defaultChecked' => true ) ),
				array( 'textfield', array( 'fieldKey' => 'dep', 'label' => 'Dep', 'visibilityCondition' => '=%consent% == "yes"' ) ),
			)
		);
		$this->assertIsArray( $service->submit( $edge_form, array( 'gate' => 'no', 'secret' => 'tampered', 'summary' => 'tampered', 'bad_ref' => 'tampered', 'lazy_ok' => 'tampered', 'dep' => 'tampered' ), 'https://example.org/' ) );
		$payload = $this->latest_submission_payload();
		$this->assertArrayNotHasKey( 'secret', $payload );
		$this->assertArrayNotHasKey( 'dep', $payload );
		$this->assertSame( 'Value:', $payload['summary'] );
		$this->assertSame( '', $payload['bad_ref'] );
		$this->assertSame( '7', $payload['lazy_ok'] );
		$this->assertSame( '', $payload['consent'] );
	}

	/** @param array<int, array{0: string, 1: array<string, mixed>}> $fields */
	private function create_formula_form( array $fields ): int {
		$content = '';
		foreach ( $fields as $f ) {
			$content .= '<!-- wp:pwforms/' . $f[0] . ' ' . wp_json_encode( $f[1] ) . ' /-->';
		}
		return $this->create_form( wp_slash( $content ), array(), array( 'post_title' => 'Calculated Submission Form' ) );
	}

	private function latest_submission_id(): int {
		$ids = get_posts( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'posts_per_page' => 1, 'orderby' => 'ID', 'order' => 'DESC', 'fields' => 'ids' ) );
		$this->assertNotEmpty( $ids );
		return (int) $ids[0];
	}

	/** @return array<string, mixed> */
	private function latest_submission_payload(): array {
		$payload = get_post_meta( $this->latest_submission_id(), Meta_Keys::SUBMISSION_PAYLOAD, true );
		return is_array( $payload ) ? $payload : array();
	}
}
