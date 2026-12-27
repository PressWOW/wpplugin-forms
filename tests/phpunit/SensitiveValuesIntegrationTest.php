<?php
/**
 * Sensitive Password channel integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Actions\Sensitive_Action_Context;
use PressWOW\Forms\Services\Actions\Sensitive_Action_Type;
use PressWOW\Forms\Services\Actions\Transient_Field_Bag;
use PressWOW\Forms\Services\Actions\Email_Action;
use PressWOW\Forms\Services\Actions\Webhook_Action;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Embed_Settings_Resolver;
use PressWOW\Forms\Services\Field_Page_Validator;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Response_Service;
use PressWOW\Forms\Services\Sensitive_Values;
use PressWOW\Forms\Services\Submission_Service;
use PressWOW\Forms\Services\Submission_Details;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;

final class SensitiveValuesIntegrationTest extends WP_UnitTestCase {
	use Rendered_Generation;

	public function tear_down(): void {
		remove_all_filters( 'pre_wp_mail' );
		remove_all_filters( 'pre_http_request' );
		remove_all_actions( 'pwforms_action_run' );
		remove_all_actions( 'pwforms_submission_stored' );
		parent::tear_down();
	}

	private function schema(): array {
		return array(
			'name'     => array(
				'type'      => 'textfield',
				'inputType' => 'text',
				'label'     => 'Name',
			),
			'password' => array(
				'type'      => 'textfield',
				'inputType' => 'password',
				'label'     => 'Password',
			),
			'other'    => array(
				'type'      => 'textfield',
				'inputType' => 'password',
				'label'     => 'Other password',
			),
		);
	}

	public function test_exact_password_is_separated_and_bounded_without_echoing_it(): void {
		$secret = "  pa\xE2\x84\xABss  ";
		$values = Sensitive_Values::from_request(
			array( 'password' => $secret ),
			$this->schema(),
			array( 'password' )
		);

		$this->assertInstanceOf( Sensitive_Values::class, $values );
		$this->assertSame( $secret, $values->get( 'password' ) );
		$this->assertNull( $values->get( 'missing' ) );

		foreach ( array( "bad\0value", "bad\x7Fvalue", str_repeat( 'a', 4097 ), str_repeat( '😀', 1025 ) ) as $invalid ) {
			$result = Sensitive_Values::from_request( array( 'password' => $invalid ), $this->schema(), array( 'password' ) );
			$this->assertWPError( $result );
			$this->assertSame( 'pwforms_invalid_sensitive_values', $result->get_error_code() );
			$this->assertStringNotContainsString( 'bad', $result->get_error_message() );
		}

		$bag = $values->transient_bag();
		$values->close();
		$this->assertSame( array(), $bag->values() );
		$this->assertNull( $bag->get( 'password' ) );
	}

	public function test_unknown_and_non_password_keys_are_rejected_while_inactive_passwords_are_discarded(): void {
		foreach ( array( 'unknown', 'name' ) as $key ) {
			$result = Sensitive_Values::from_request( array( $key => 'secret' ), $this->schema(), array( 'password' ) );
			$this->assertWPError( $result );
			$this->assertSame( 'pwforms_invalid_sensitive_values', $result->get_error_code() );
		}
		$inactive = Sensitive_Values::from_request( array( 'other' => 'secret' ), $this->schema(), array( 'password' ) );
		$this->assertInstanceOf( Sensitive_Values::class, $inactive );
		$this->assertSame( array(), $inactive->values() );
	}

	public function test_sensitive_handler_receives_only_declared_keys_and_public_hook_stays_safe(): void {
		$seen    = array();
		$handler = new class( $seen ) extends Action_Type implements Sensitive_Action_Type {
			public function __construct( private array &$seen ) {}
			public function type(): string {
				return 'sensitive-test'; }
			public function sanitize( array $config ): array {
				return $config; }
			public function run( array $config, Action_Context $context ): Action_Result {
				unset( $config, $context );
				return Action_Result::fail( 'unsafe_legacy_path' );
			}
			public function sensitive_field_references( array $config ): array {
				return (array) ( $config['selected'] ?? array() ); }
			public function run_sensitive( array $config, Action_Context $safe_context, Sensitive_Action_Context $sensitive_context ): Action_Result {
				unset( $config );
				$this->seen = array(
					'payload'  => $safe_context->payload,
					'password' => $sensitive_context->get( 'password' ),
					'other'    => $sensitive_context->get( 'other' ),
				);
				return Action_Result::ok();
			}
		};

		$hook = array();
		add_action(
			'pwforms_action_run',
			static function ( string $type, array $config, Action_Result $result, Action_Context $context ) use ( &$hook ): void {
				$hook = array(
					'type'    => $type,
					'config'  => $config,
					'result'  => $result,
					'context' => $context,
				);
			},
			10,
			4
		);

		$sensitive = Sensitive_Values::from_request(
			array(
				'password' => 'secret-one',
				'other'    => 'secret-two',
			),
			$this->schema(),
			array( 'password', 'other' )
		);
		$this->assertInstanceOf( Sensitive_Values::class, $sensitive );

		$runner = new Action_Runner( array( $handler ) );
		$runner->run_all(
			array(
				$this->action_envelope(
					'sensitive-test',
					array(
					'selected' => array( 'password' ),
					)
				),
			),
			new Action_Context( 1, 2, array( 'name' => 'Ada' ), array( 'name' => 'Name' ), '' ),
			$sensitive->transient_bag()
		);

		$this->assertSame( array( 'name' => 'Ada' ), $seen['payload'] );
		$this->assertSame( 'secret-one', $seen['password'] );
		$this->assertNull( $seen['other'] );
		$this->assertSame( array( 'name' => 'Ada' ), $hook['context']->payload );
		$this->assertStringNotContainsString( 'secret-one', wp_json_encode( $hook['config'] ) );
		$this->assertStringNotContainsString( 'secret-one', wp_json_encode( $hook['result']->to_storage() ) );
	}

	public function test_label_references_select_one_password_without_ambiguous_label_widening(): void {
		$bag = new Transient_Field_Bag(
			array(
				'password' => 'selected-secret',
				'other'    => 'other-secret',
			),
			array(
				'password' => 'Password',
				'other'    => 'Other password',
			)
		);

		$selected = $bag->scope( array( 'Password' ) );
		$this->assertSame( 'selected-secret', $selected->get( 'password' ) );
		$this->assertNull( $selected->get( 'other' ) );

		$ambiguous = new Transient_Field_Bag(
			array(
				'first'  => 'first-secret',
				'second' => 'second-secret',
			),
			array(
				'first'  => 'Password',
				'second' => 'Password',
			)
		);
		$scoped    = $ambiguous->scope( array( 'Password' ) );
		$this->assertNull( $scoped->get( 'first' ) );
		$this->assertNull( $scoped->get( 'second' ) );
		$this->assertSame( 'first-secret', $ambiguous->scope( array( 'first' ) )->get( 'first' ) );

		$authoritative = Sensitive_Values::from_request(
			array( 'first' => 'requester-chosen-secret' ),
			array(
				'first'  => array(
					'type'      => 'textfield',
					'inputType' => 'password',
					'label'     => 'Password',
				),
				'second' => array(
					'type'      => 'textfield',
					'inputType' => 'password',
					'label'     => 'Password',
				),
			),
			array( 'first', 'second' )
		);
		$this->assertInstanceOf( Sensitive_Values::class, $authoritative );
		$this->assertNull( $authoritative->transient_bag()->scope( array( 'Password' ) )->get( 'first' ) );
		$this->assertSame( 'requester-chosen-secret', $authoritative->transient_bag()->scope( array( 'first' ) )->get( 'first' ) );
	}

	public function test_email_additional_content_and_webhook_raw_body_receive_only_explicit_passwords(): void {
		$mail = array();
		add_filter(
			'pre_wp_mail',
			static function ( $preempt, array $atts ) use ( &$mail ) {
				$mail = $atts;
				return true;
			},
			10,
			2
		);
		$request = array();
		add_filter(
			'pre_http_request',
			static function ( $preempt, array $args, string $url ) use ( &$request ) {
				$request = array(
					'args' => $args,
					'url'  => $url,
				);
				return array(
					'headers'  => array(),
					'body'     => '',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => '',
				);
			},
			10,
			3
		);

		$email_action = new Email_Action( new Email_Service() );
		$webhook      = new Webhook_Action(
			static function ( string $host ): array {
				unset( $host );
				return array( '93.184.216.34' );
			}
		);
		$registry = new Action_Type_Registry( array( $email_action, $webhook ) );
		$registry->freeze();
		$resolver = new Action_Resolver( $registry );
		$runner   = new Action_Runner( $registry );
		$secret   = ' exact (=upper("hostile")) %Name% bytes ';
		$values   = Sensitive_Values::from_request(
			array(
				'password' => $secret,
				'other'    => 'other-secret',
			),
			$this->schema(),
			array( 'password', 'other' )
		);
		$this->assertInstanceOf( Sensitive_Values::class, $values );
		$context = new Action_Context( 0, 0, array( 'name' => 'Ada' ), array( 'name' => 'Name' ), '' );

		$actions = $resolver->sanitize_for_persistence(
			array(
				$this->action_envelope(
					'email',
					array(
						'to'                => 'editor@example.org',
						'subject'           => 'Notice',
						'fromName'          => '',
						'additionalContent' => 'Value:%password%',
					)
				),
				$this->action_envelope(
					'webhook',
					array(
						'method'   => 'POST',
						'url'      => 'https://example.org/',
						'headers'  => array(
							array(
								'key'   => 'X-Test',
								'value' => '',
							),
						),
						'bodyMode' => 'raw',
						'body'     => 'Name:%name%;Value:%password%',
					)
				),
			)
		);
		$runner->run_all(
			$actions,
			$context,
			$values->transient_bag()
		);

		$this->assertSame( 'Notice', $mail['subject'] );
		$this->assertStringContainsString( 'Value:' . esc_html( $secret ), $mail['message'] );
		$this->assertStringNotContainsString( 'other-secret', $mail['message'] );
		$this->assertSame( 'https://example.org/', $request['url'] );
		$this->assertSame( '', $request['args']['headers']['X-Test'] );
		$this->assertSame( 'Name:Ada;Value:' . $secret, $request['args']['body'] );
	}

	public function test_sensitive_email_preserves_server_details_with_empty_and_populated_secret_scopes(): void {
		$mail = array();
		add_filter(
			'pre_wp_mail',
			static function ( mixed $preempt, array $atts ) use ( &$mail ): bool {
				unset( $preempt );
				$mail[] = $atts;
				return true;
			},
			10,
			2
		);
		$email_action = new Email_Action( new Email_Service() );
		$registry     = new Action_Type_Registry( array( $email_action ) );
		$registry->freeze();
		$resolver = new Action_Resolver( $registry );
		$runner   = new Action_Runner( $registry );
		$details = new Submission_Details( 'https://example.org/contact/', '2026-08-13 04:30:00', 'Contact page' );
		$context = new Action_Context( 1, 2, array( 'name' => 'Ada' ), array( 'name' => 'Name' ), $details->source_url, $details );
		$action  = $this->action_envelope(
			'email',
			array(
				'to'                => 'editor@example.org',
				'subject'           => 'Notice',
				'fromName'          => '',
				'additionalContent' => 'Name:%Name%;Page:%Page Title%;URL:%Page URL%;Secret:%password%',
			)
		);
		$actions = $resolver->sanitize_for_persistence( array( $action ) );

		$empty_results = $runner->run_all( $actions, $context, new Transient_Field_Bag( array() ) );
		$results = $runner->run_all(
			$actions,
			$context,
			new Transient_Field_Bag( array( 'password' => 'request-secret' ), array( 'password' => 'Password' ) )
		);

		$this->assertInstanceOf( WP_Error::class, $empty_results->blocking_error() );
		$this->assertCount( 1, $mail );
		$this->assertStringContainsString( 'Name:Ada;Page:Contact page;URL:https://example.org/contact/;Secret:request-secret', (string) $mail[0]['message'] );
		$this->assertStringNotContainsString( 'request-secret', wp_json_encode( $results->to_storage() ) );
	}

	public function test_direct_sensitive_email_preflight_uses_presence_without_persisting_password(): void {
		$mail   = array();
		$stored = 0;
		add_filter(
			'pre_wp_mail',
			static function ( mixed $preempt, array $atts ) use ( &$mail ): bool {
				unset( $preempt );
				$mail = $atts;
				return true;
			},
			10,
			2
		);
		$form_id = $this->sensitive_email_form();
		add_action(
			'pwforms_submission_stored',
			static function () use ( &$stored ): void {
				++$stored;
			}
		);
		$services   = $this->sensitive_email_services();
		$submission = $services['submission'];
		$schema     = $services['parser']->parse_form( $form_id );
		$secret     = 'direct-sensitive-secret';
		$sensitive  = Sensitive_Values::from_request( array( 'password' => $secret ), $schema, array( 'password' ) );
		$this->assertInstanceOf( Sensitive_Values::class, $sensitive );

		$result = $submission->submit( $form_id, array(), 'https://example.org/', sensitive_values: $sensitive );

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 1, $stored );
		$this->assertStringContainsString( esc_html( $secret ), (string) $mail['message'] );
		$submission_id = max( $this->submission_ids() );
		$this->assertStringNotContainsString( $secret, wp_json_encode( get_post_meta( $submission_id ) ) );
		$this->assertStringNotContainsString( $secret, wp_json_encode( get_post( $submission_id ) ) );

		$mail    = array();
		$before  = $this->submission_ids();
		$missing = $submission->submit( $form_id, array(), 'https://example.org/' );
		$this->assertWPError( $missing );
		$this->assertSame( 'pwforms_validation_failed', $missing->get_error_code() );
		$this->assertSame( $before, $this->submission_ids() );
		$this->assertSame( 1, $stored );
		$this->assertSame( array(), $mail );
	}

	public function test_direct_sensitive_values_are_rescoped_to_the_current_visible_schema(): void {
		$mail = array();
		add_filter(
			'pre_wp_mail',
			static function ( mixed $preempt, array $atts ) use ( &$mail ): bool {
				unset( $preempt );
				$mail = $atts;
				return true;
			},
			10,
			2
		);
		$form_id    = $this->sensitive_email_form();
		$services   = $this->sensitive_email_services();
		$submission = $services['submission'];
		$secret     = 'foreign-schema-secret';
		$foreign    = Sensitive_Values::from_request(
			array( 'password' => $secret ),
			array(
				'password' => array(
					'type'      => 'textfield',
					'inputType' => 'password',
					'label'     => 'Foreign secret',
				),
			),
			array( 'password' )
		);
		$this->assertInstanceOf( Sensitive_Values::class, $foreign );
		wp_update_post(
			array(
				'ID'           => $form_id,
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"text"} /-->',
			)
		);
		clean_post_cache( $form_id );
		$result = $submission->submit( $form_id, array( 'password' => 'ordinary-value' ), 'https://example.org/', sensitive_values: $foreign );

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertStringContainsString( 'ordinary-value', (string) $mail['message'] );
		$this->assertStringNotContainsString( $secret, (string) $mail['message'] );
		$this->assertStringNotContainsString( $secret, wp_json_encode( get_post_meta( max( $this->submission_ids() ) ) ) );
		$this->assertStringNotContainsString( $secret, wp_json_encode( $result ) );
	}

	public function test_response_sensitive_email_preflight_uses_pinned_present_value_before_completion_mutation(): void {
		$mail   = array();
		$stored = 0;
		add_filter(
			'pre_wp_mail',
			static function ( mixed $preempt, array $atts ) use ( &$mail ): bool {
				unset( $preempt );
				$mail = $atts;
				return true;
			},
			10,
			2
		);
		$form_id = $this->sensitive_email_form();
		add_action(
			'pwforms_submission_stored',
			static function () use ( &$stored ): void {
				++$stored;
			}
		);
		$services  = $this->sensitive_email_services();
		$responses = $services['responses'];
		$schema    = $services['parser']->parse_form( $form_id );
		$pages     = $services['parser']->parse_pages( $form_id );
		$secret    = 'response-sensitive-secret';
		$sensitive = Sensitive_Values::from_request( array( 'password' => $secret ), $schema, array( 'password' ) );
		$this->assertInstanceOf( Sensitive_Values::class, $sensitive );
		$draft = $responses->create_draft( $form_id, 'https://example.org/' );
		$this->assertIsArray( $responses->save_page( (int) $draft['response_id'], 0, array(), array(), $pages ) );

		$result = $responses->complete( (int) $draft['response_id'], array(), null, $sensitive );

		$this->assertIsArray( $result );
		$this->assertSame( 'publish', get_post_status( (int) $draft['response_id'] ) );
		$this->assertSame( 1, $stored );
		$this->assertStringContainsString( esc_html( $secret ), (string) $mail['message'] );
		$this->assertStringNotContainsString( $secret, wp_json_encode( get_post_meta( (int) $draft['response_id'] ) ) );

		$mail          = array();
		$missing_draft = $responses->create_draft( $form_id, 'https://example.org/' );
		$missing_id    = (int) $missing_draft['response_id'];
		$this->assertIsArray( $responses->save_page( $missing_id, 0, array(), array(), $pages ) );
		$token_before = get_post_meta( $missing_id, Meta_Keys::TOKEN, true );
		$missing      = $responses->complete( $missing_id );
		$this->assertWPError( $missing );
		$this->assertSame( 'pwforms_validation_failed', $missing->get_error_code() );
		$this->assertSame( 'draft', get_post_status( $missing_id ) );
		$this->assertSame( $token_before, get_post_meta( $missing_id, Meta_Keys::TOKEN, true ) );
		$this->assertSame( 1, $stored );
		$this->assertSame( array(), $mail );
	}

	public function test_direct_sensitive_webhook_preflight_transports_only_the_raw_body_secret(): void {
		$requests = array();
		$hooks    = array();
		$stored   = 0;
		$this->capture_webhook_requests( $requests );
		add_action(
			'pwforms_action_run',
			static function ( string $type, array $config, Action_Result $result, Action_Context $context ) use ( &$hooks ): void {
				$hooks[] = array(
					'type'    => $type,
					'config'  => $config,
					'result'  => $result,
					'context' => $context,
				);
			},
			10,
			4
		);
		add_action(
			'pwforms_submission_stored',
			static function () use ( &$stored ): void {
				++$stored;
			}
		);
		$form_id    = $this->sensitive_webhook_form();
		$services   = $this->sensitive_webhook_services();
		$submission = $services['submission'];
		$schema     = $services['parser']->parse_form( $form_id );
		$secret     = 'direct-webhook-secret';
		$sensitive  = Sensitive_Values::from_request( array( 'password' => $secret ), $schema, array( 'password' ) );
		$this->assertInstanceOf( Sensitive_Values::class, $sensitive );

		$result = $submission->submit( $form_id, array(), 'https://example.org/', sensitive_values: $sensitive );

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertCount( 1, $requests );
		$this->assertSame( 'Value:' . $secret, $requests[0]['args']['body'] );
		$this->assertSame( 1, $stored );
		$this->assertCount( 1, $hooks );
		$this->assertStringNotContainsString( $secret, wp_json_encode( $hooks ) );
		$this->assertStringNotContainsString( $secret, wp_json_encode( $result ) );
		$submission_id = max( $this->submission_ids() );
		$this->assertStringNotContainsString( $secret, get_post_field( 'post_content', $submission_id ) );
		$this->assertStringNotContainsString( $secret, wp_json_encode( get_post_meta( $submission_id ) ) );

		$before  = $this->submission_ids();
		$missing = $submission->submit( $form_id, array(), 'https://example.org/' );
		$this->assertWPError( $missing );
		$this->assertSame( 'pwforms_validation_failed', $missing->get_error_code() );
		$this->assertSame( $before, $this->submission_ids() );
		$this->assertCount( 1, $requests );
		$this->assertSame( 1, $stored );
	}

	public function test_response_sensitive_webhook_uses_the_pinned_secret_without_persisting_it(): void {
		$requests = array();
		$stored   = 0;
		$this->capture_webhook_requests( $requests );
		add_action(
			'pwforms_submission_stored',
			static function () use ( &$stored ): void {
				++$stored;
			}
		);
		$form_id   = $this->sensitive_webhook_form();
		$services  = $this->sensitive_webhook_services();
		$responses = $services['responses'];
		$schema    = $services['parser']->parse_form( $form_id );
		$pages     = $services['parser']->parse_pages( $form_id );
		$secret    = 'response-webhook-secret';
		$sensitive = Sensitive_Values::from_request( array( 'password' => $secret ), $schema, array( 'password' ) );
		$this->assertInstanceOf( Sensitive_Values::class, $sensitive );
		$draft = $responses->create_draft( $form_id, 'https://example.org/' );
		$this->assertIsArray( $responses->save_page( (int) $draft['response_id'], 0, array(), array(), $pages ) );

		$result = $responses->complete( (int) $draft['response_id'], array(), null, $sensitive );

		$this->assertIsArray( $result );
		$this->assertSame( 'publish', get_post_status( (int) $draft['response_id'] ) );
		$this->assertCount( 1, $requests );
		$this->assertSame( 'Value:' . $secret, $requests[0]['args']['body'] );
		$this->assertSame( 1, $stored );
		$this->assertStringNotContainsString( $secret, wp_json_encode( $result ) );
		$this->assertStringNotContainsString( $secret, get_post_field( 'post_content', (int) $draft['response_id'] ) );
		$this->assertStringNotContainsString( $secret, wp_json_encode( get_post_meta( (int) $draft['response_id'] ) ) );
	}

	public function test_forged_sensitive_webhook_destinations_fail_before_persistence_or_transport(): void {
		foreach ( array( 'url', 'headers', 'body_formula' ) as $target ) {
			$requests = array();
			$this->capture_webhook_requests( $requests );
			$settings = array(
				'method'   => 'POST',
				'url'      => 'https://example.org/capture',
				'headers'  => array(),
				'bodyMode' => 'raw',
				'body'     => 'Safe body',
			);
			if ( 'url' === $target ) {
				$settings['url'] = 'https://example.org/%password%';
			} elseif ( 'headers' === $target ) {
				$settings['headers'] = array(
					array(
						'key'   => 'X-Secret',
						'value' => '%password%',
					),
				);
			} else {
				$settings['body'] = '(=%password%)';
			}
			$form_id    = $this->sensitive_webhook_form( $settings );
			$services   = $this->sensitive_webhook_services();
			$submission = $services['submission'];
			$schema     = $services['parser']->parse_form( $form_id );
			$sensitive  = Sensitive_Values::from_request( array( 'password' => 'forged-secret' ), $schema, array( 'password' ) );
			$this->assertInstanceOf( Sensitive_Values::class, $sensitive );
			$before = $this->submission_ids();

			$result = $submission->submit( $form_id, array(), 'https://example.org/', sensitive_values: $sensitive );

			$this->assertWPError( $result );
			$this->assertSame( 'pwforms_validation_failed', $result->get_error_code() );
			$this->assertSame( $before, $this->submission_ids() );
			$this->assertSame( array(), $requests );
			remove_all_filters( 'pre_http_request' );
		}
	}

	public function test_inactive_raw_webhook_body_does_not_require_a_stale_secret(): void {
		foreach ( array( 'json', 'none' ) as $mode ) {
			$requests = array();
			$this->capture_webhook_requests( $requests );
			$form_id  = $this->sensitive_webhook_form(
				array(
					'method'   => 'POST',
					'url'      => 'https://example.org/capture',
					'headers'  => array(),
					'bodyMode' => $mode,
					'body'     => '%Missing Password%',
				)
			);
			$services = $this->sensitive_webhook_services();

			$result = $services['submission']->submit( $form_id, array(), 'https://example.org/' );

			$this->assertIsArray( $result );
			$this->assertTrue( $result['success'] );
			$this->assertCount( 1, $requests );
			$this->assertStringNotContainsString( 'Missing Password', (string) $requests[0]['args']['body'] );
			remove_all_filters( 'pre_http_request' );
		}
	}

	public function test_sensitive_provider_results_and_exceptions_are_redacted(): void {
		$handler = new class() extends Action_Type implements Sensitive_Action_Type {
			public function type(): string {
				return 'leaky'; }
			public function sanitize( array $config ): array {
				return $config; }
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok(); }
			public function sensitive_field_references( array $config ): array {
				return array( 'password' ); }
			public function run_sensitive( array $config, Action_Context $safe_context, Sensitive_Action_Context $sensitive_context ): Action_Result {
				$secret = (string) $sensitive_context->get( 'password' );
				return Action_Result::fail(
					$secret,
					'Leaked ' . $secret,
					array(
						$secret  => 'safe value',
						'nested' => array( 'prefix-' . $secret => 'safe nested value' ),
						'body'   => $secret,
					)
				);
			}
		};
		$values  = Sensitive_Values::from_request( array( 'password' => 'donotstore' ), $this->schema(), array( 'password' ) );
		$this->assertInstanceOf( Sensitive_Values::class, $values );
		$stored = ( new Action_Runner( array( $handler ) ) )->run_all(
			array( $this->action_envelope( 'leaky' ) ),
			new Action_Context( 0, 0, array(), array(), '' ),
			$values->transient_bag()
		)->to_storage();

		$this->assertStringNotContainsString( 'donotstore', wp_json_encode( $stored ) );
		$this->assertSame( 'action_result_redacted', $stored[0]['code'] );
		$this->assertSame( '[redacted]', $stored[0]['meta']['body'] );
		$this->assertSame( 'The action could not be completed.', $stored[0]['message'] );
	}

	public function test_completion_rescopes_stale_sensitive_values_against_locked_schema_snapshot(): void {
		$seen    = array();
		$handler = new class( $seen ) extends Action_Type implements Sensitive_Action_Type {
			public function __construct( private array &$seen ) {}
			public function type(): string {
				return 'stale-sensitive'; }
			public function sanitize( array $config ): array {
				return $config; }
			public function run( array $config, Action_Context $context ): Action_Result {
				unset( $config, $context );
				return Action_Result::fail( 'unsafe_legacy_path' );
			}
			public function sensitive_field_references( array $config ): array {
				return array( 'password' ); }
			public function run_sensitive( array $config, Action_Context $safe_context, Sensitive_Action_Context $sensitive_context ): Action_Result {
				unset( $config, $safe_context );
				$this->seen = array(
					'password' => $sensitive_context->get( 'password' ),
					'other'    => $sensitive_context->get( 'other' ),
				);
				return Action_Result::ok();
			}
		};
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Stale sensitive form',
				'post_content' => '<!-- wp:pwforms/page {"pageIndex":0} -->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password"} /-->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"other","label":"Other password","inputType":"password"} /-->'
					. '<!-- /wp:pwforms/page -->',
			)
		);
		update_post_meta(
			$form_id,
			Meta_Keys::ACTIONS,
			array( $this->action_envelope( 'stale-sensitive' ) )
		);

		$parser      = new Form_Schema_Parser();
		$email       = new Email_Service();
		$resolver    = new Action_Resolver( array( $handler ) );
		$embed       = new Embed_Settings_Resolver( $resolver );
		$submission  = new Submission_Service(
			$parser,
			$email,
			action_runner: new Action_Runner( array( $handler ) ),
			action_resolver: $resolver,
			embed_resolver: $embed
		);
		$service     = new Response_Service( $email, $submission, $parser, new Field_Page_Validator( $submission ), $embed );
		$pages       = $parser->parse_pages( $form_id );
		$draft       = $service->create_draft( $form_id, 'https://example.org/' );
		$response_id = (int) $draft['response_id'];
		$service->save_page( $response_id, 0, array(), array(), $pages );

		$secret       = 'frozen-route-secret';
		$other_secret = 'unscoped-route-secret';
		$stale        = Sensitive_Values::from_request(
			array(
				'password' => $secret,
				'other'    => $other_secret,
			),
			$parser->parse_form( $form_id ),
			array( 'password', 'other' )
		);
		$this->assertInstanceOf( Sensitive_Values::class, $stale );

		wp_update_post(
			array(
				'ID'           => $form_id,
				'post_content' => '<!-- wp:pwforms/page {"pageIndex":0} -->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"text"} /-->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"other","label":"Other password","inputType":"text"} /-->'
					. '<!-- /wp:pwforms/page -->',
			)
		);
		clean_post_cache( $form_id );

		$result = $service->complete( $response_id, array(), null, $stale );
		$this->assertIsArray( $result );
		$this->assertSame( $secret, $seen['password'] );
		$this->assertNull( $seen['other'] );
		$stored_response = get_post_field( 'post_content', $response_id ) . wp_json_encode( get_post_meta( $response_id ) );
		$this->assertStringNotContainsString( $secret, $stored_response );
		$this->assertStringNotContainsString( $other_secret, $stored_response );
	}

	public function test_direct_completion_validates_password_without_persisting_or_echoing_it(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Sensitive direct form',
				'post_content' => '<!-- wp:pwforms/page {"pageIndex":0} -->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"confirm","label":"Confirm","inputType":"password","validationRules":[{"id":"574f3a54-bf58-4c3b-aa40-90fa7e75f782","type":"equals_field","parameters":{"fieldKey":"password","caseInsensitive":false},"messageMode":"custom","message":"Must match."}]} /-->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password","validationRules":[{"id":"b9ab0ef7-ce80-4c1e-aa5e-5791e372fc57","type":"required","parameters":[],"messageMode":"custom","message":"Password is required."}]} /-->'
					. '<!-- /wp:pwforms/page -->',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );

		$missing = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$missing->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ),
				'complete'         => true,
				'page_index'       => 0,
				'values'           => array(
					'name'     => 'Ada',
					'password' => 'ordinary-leak',
				),
				'sensitive_values' => array(),
			)
		);
		$missing_response = rest_do_request( $missing );
		$this->assertSame( 400, $missing_response->get_status() );
		$this->assertSame( array( 'Password is required.' ), $missing_response->get_data()['data']['field_errors']['password'] );
		$this->assertStringNotContainsString( 'ordinary-leak', wp_json_encode( $missing_response->get_data() ) );

		$secret  = " exact \xE2\x84\xAB value ";
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$request->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ),
				'complete'         => true,
				'page_index'       => 0,
				'values'           => array(
					'name'     => 'Ada',
					'password' => 'ordinary-leak',
				),
				'sensitive_values' => array(
					'confirm'  => $secret,
					'password' => $secret,
				),
			)
		);
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertArrayNotHasKey( 'submission_id', $data );
		$submission_ids = $this->submission_ids();
		$this->assertCount( 1, $submission_ids );
		$submission_id = $submission_ids[0];
		$this->assertSame( array( 'name' => 'Ada' ), get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( array( 'name' => 'Name' ), get_post_meta( $submission_id, Meta_Keys::SUBMISSION_LABELS, true ) );
		$this->assertStringNotContainsString( $secret, get_post_field( 'post_content', $submission_id ) );
		$this->assertStringNotContainsString( $secret, wp_json_encode( get_post_meta( $submission_id ) ) );
		$this->assertStringNotContainsString( $secret, wp_json_encode( $data ) );
		$this->assertStringNotContainsString( 'ordinary-leak', wp_json_encode( get_post_meta( $submission_id ) ) );
	}

	public function test_patch_and_completion_require_resent_prior_page_password_without_draft_storage(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Sensitive paged form',
				'post_content' => '<!-- wp:pwforms/page {"pageIndex":0} -->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password","validationRules":[{"id":"267fc4a4-f8df-4816-a0f7-94e018540a83","type":"required","parameters":[],"messageMode":"custom","message":"Password required"}]} /-->'
					. '<!-- /wp:pwforms/page -->'
					. '<!-- wp:pwforms/page {"pageIndex":1} -->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"confirm","label":"Confirm","inputType":"password","validationRules":[{"id":"4ef72773-265e-46f6-94b0-e3c5ffb7cc32","type":"equals_field","parameters":{"fieldKey":"password","caseInsensitive":false},"messageMode":"custom","message":"Must match"}]} /-->'
					. '<!-- /wp:pwforms/page -->',
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );

		$create = new WP_REST_Request( 'POST', '/pwforms/v1/responses' );
		$create->set_body_params(
			array(
				'form_id'          => $form_id,
				'generation_token' => $this->rendered_generation_token( $form_id, 0, '' ),
			)
		);
		$created      = rest_do_request( $create );
		$created_data = $created->get_data();
		$response_id  = (int) $created_data['response_id'];
		$token        = (string) $created_data['token'];
		$secret       = ' prior exact ';

		$page0 = new WP_REST_Request( 'PATCH', '/pwforms/v1/responses/' . $response_id );
		$page0->set_header( 'X-PWForms-Token', $token );
		$page0->set_body_params(
			array(
				'page_index'       => 0,
				'values'           => array( 'password' => 'ordinary-leak' ),
				'sensitive_values' => array( 'password' => $secret ),
			)
		);
		$this->assertSame( 200, rest_do_request( $page0 )->get_status() );
		$this->assertSame( array(), get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertStringNotContainsString( $secret, get_post_field( 'post_content', $response_id ) );

		$page1_missing = new WP_REST_Request( 'PATCH', '/pwforms/v1/responses/' . $response_id );
		$page1_missing->set_header( 'X-PWForms-Token', $token );
		$page1_missing->set_body_params(
			array(
				'page_index'       => 1,
				'values'           => array(),
				'sensitive_values' => array( 'confirm' => $secret ),
			)
		);
		$missing = rest_do_request( $page1_missing );
		$this->assertSame( 400, $missing->get_status() );
		$this->assertSame( array( 'Must match' ), $missing->get_data()['data']['field_errors']['confirm'] );

		$page1 = new WP_REST_Request( 'PATCH', '/pwforms/v1/responses/' . $response_id );
		$page1->set_header( 'X-PWForms-Token', $token );
		$page1->set_body_params(
			array(
				'page_index'       => 1,
				'values'           => array(),
				'sensitive_values' => array(
					'password' => $secret,
					'confirm'  => $secret,
				),
			)
		);
		$this->assertSame( 200, rest_do_request( $page1 )->get_status() );

		$complete_missing = new WP_REST_Request( 'POST', '/pwforms/v1/responses/' . $response_id . '/complete' );
		$complete_missing->set_header( 'X-PWForms-Token', $token );
		$complete_missing->set_body_params( array( 'sensitive_values' => array() ) );
		$this->assertSame( 400, rest_do_request( $complete_missing )->get_status() );
		$this->assertSame( 'draft', get_post_status( $response_id ) );

		$complete = new WP_REST_Request( 'POST', '/pwforms/v1/responses/' . $response_id . '/complete' );
		$complete->set_header( 'X-PWForms-Token', $token );
		$complete->set_body_params(
			array(
				'sensitive_values' => array(
					'password' => $secret,
					'confirm'  => $secret,
				),
			)
		);
		$completed = rest_do_request( $complete );
		$this->assertSame( 200, $completed->get_status(), wp_json_encode( $completed->get_data() ) );
		$this->assertSame( array(), get_post_meta( $response_id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertStringNotContainsString( $secret, wp_json_encode( get_post_meta( $response_id ) ) );
	}

	private function sensitive_email_form(): int {
		$form_id = (int) self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Sensitive action preflight',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password"} /-->',
			)
		);
		update_post_meta(
			$form_id,
			Meta_Keys::ACTIONS,
			array(
				array(
					'id'          => wp_generate_uuid4(),
					'type'        => 'email',
					'requirement' => '',
					'settings'    => array(
						'to'                => 'editor@example.org',
						'subject'           => 'Sensitive notice',
						'fromName'          => '',
						'replyToField'      => '',
						'additionalContent' => 'Value:%password%',
					),
				),
			)
		);
		return $form_id;
	}

	/** @return array{submission: Submission_Service, responses: Response_Service, parser: Form_Schema_Parser} */
	private function sensitive_email_services(): array {
		$email    = new Email_Service();
		$action   = new Email_Action( $email );
		$registry = new Action_Type_Registry( array( $action ) );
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
		$responses  = new Response_Service( $email, $submission, $parser, new Field_Page_Validator( $submission ), $embed );
		return compact( 'submission', 'responses', 'parser' );
	}

	/** @param array<string, mixed>|null $settings */
	private function sensitive_webhook_form( ?array $settings = null ): int {
		$form_id = (int) self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Sensitive Webhook preflight',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password"} /-->',
			)
		);
		update_post_meta(
			$form_id,
			Meta_Keys::ACTIONS,
			array(
				array(
					'id'          => wp_generate_uuid4(),
					'type'        => 'webhook',
					'requirement' => '',
					'settings'    => $settings ?? array(
						'method'   => 'POST',
						'url'      => 'https://example.org/capture',
						'headers'  => array(),
						'bodyMode' => 'raw',
						'body'     => 'Value:%password%',
					),
				),
			)
		);
		return $form_id;
	}

	/** @return array{submission: Submission_Service, responses: Response_Service, parser: Form_Schema_Parser} */
	private function sensitive_webhook_services(): array {
		$email    = new Email_Service();
		$action   = new Webhook_Action(
			static function ( string $host ): array {
				unset( $host );
				return array( '93.184.216.34' );
			}
		);
		$registry = new Action_Type_Registry( array( $action ) );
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
		$responses  = new Response_Service( $email, $submission, $parser, new Field_Page_Validator( $submission ), $embed );
		return compact( 'submission', 'responses', 'parser' );
	}

	/** @param array<int, array{args: array<string, mixed>, url: string}> $requests */
	private function capture_webhook_requests( array &$requests ): void {
		add_filter(
			'pre_http_request',
			static function ( mixed $preempt, array $args, string $url ) use ( &$requests ): array {
				unset( $preempt );
				$requests[] = array(
					'args' => $args,
					'url'  => $url,
				);
				return array(
					'headers'  => array(),
					'body'     => '',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => '',
				);
			},
			10,
			3
		);
	}

	/** @return array<int, int> */
	private function submission_ids(): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => Submission_Post_Type::POST_TYPE,
					'post_status'    => 'any',
					'fields'         => 'ids',
					'posts_per_page' => -1,
				)
			)
		);
	}

	/** @param array<string, mixed> $settings */
	private function action_envelope( string $type, array $settings = array() ): array {
		return array(
			'id'          => wp_generate_uuid4(),
			'type'        => $type,
			'requirement' => '',
			'settings'    => $settings,
		);
	}
}
