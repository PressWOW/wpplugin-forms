<?php
/**
 * Sensitive Password channel integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Actions\Email_Action;
use PressWOW\Forms\Services\Actions\Sensitive_Action_Context;
use PressWOW\Forms\Services\Actions\Sensitive_Action_Type;
use PressWOW\Forms\Services\Actions\Webhook_Action;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Embed_Settings_Resolver;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Sensitive_Values;
use PressWOW\Forms\Services\Submission_Details;
use PressWOW\Forms\Services\Submission_Service;

final class SensitiveValuesIntegrationTest extends Integration_Test_Case {

	/** @return array<string, array<string, string>> */
	private function schema(): array {
		return array(
			'name'     => array( 'type' => 'textfield', 'inputType' => 'text', 'label' => 'Name' ),
			'password' => array( 'type' => 'textfield', 'inputType' => 'password', 'label' => 'Password' ),
			'other'    => array( 'type' => 'textfield', 'inputType' => 'password', 'label' => 'Other password' ),
		);
	}

	public function test_separation_bounds_closing_and_key_filtering(): void {
		$secret = "  pa\xE2\x84\xABss  ";
		$values = Sensitive_Values::from_request( array( 'password' => $secret ), $this->schema(), array( 'password' ) );
		$this->assertInstanceOf( Sensitive_Values::class, $values );
		$this->assertSame( $secret, $values->get( 'password' ) );
		$this->assertNull( $values->get( 'missing' ) );

		foreach ( array( "bad\0value", "bad\x7Fvalue", str_repeat( 'a', 4097 ), str_repeat( '😀', 1025 ) ) as $invalid ) {
			$result = Sensitive_Values::from_request( array( 'password' => $invalid ), $this->schema(), array( 'password' ) );
			$this->assertWPError( $result );
			$this->assertSame( 'pwforms_invalid_sensitive_values', $result->get_error_code() );
			$this->assertStringNotContainsString( 'bad', $result->get_error_message() );
		}

		foreach ( array( 'unknown', 'name' ) as $bad_key ) {
			$this->assertWPError( Sensitive_Values::from_request( array( $bad_key => 'secret' ), $this->schema(), array( 'password' ) ) );
		}
		$inactive = Sensitive_Values::from_request( array( 'other' => 'secret' ), $this->schema(), array( 'password' ) );
		$this->assertInstanceOf( Sensitive_Values::class, $inactive );
		$this->assertSame( array(), $inactive->values() );

		$values->close();
		$this->assertSame( array(), $values->values() );
		$this->assertNull( $values->get( 'password' ) );
	}

	public function test_label_scoping_selects_unique_password_and_rejects_ambiguous_labels(): void {
		$values = new Sensitive_Values(
			array( 'password' => 'selected-secret', 'other' => 'other-secret' ),
			array( 'password' => 'Password', 'other' => 'Other password' )
		);
		$scoped = $values->scope( array( 'Password' ) );
		$this->assertSame( 'selected-secret', $scoped->get( 'password' ) );
		$this->assertNull( $scoped->get( 'other' ) );

		$ambiguous = Sensitive_Values::from_request(
			array( 'first' => 'first-secret' ),
			array(
				'first'  => array( 'type' => 'textfield', 'inputType' => 'password', 'label' => 'Password' ),
				'second' => array( 'type' => 'textfield', 'inputType' => 'password', 'label' => 'Password' ),
			),
			array( 'first', 'second' )
		);
		$this->assertInstanceOf( Sensitive_Values::class, $ambiguous );
		$this->assertNull( $ambiguous->scope( array( 'Password' ) )->get( 'first' ) );
		$this->assertSame( 'first-secret', $ambiguous->scope( array( 'first' ) )->get( 'first' ) );
	}

	public function test_sensitive_handler_scoping_public_hook_safety_and_leaky_result_redaction(): void {
		$seen    = array();
		$handler = new class( $seen ) extends Action_Type implements Sensitive_Action_Type {
			public function __construct( private array &$seen ) {}
			public function type(): string { return 'sensitive-test'; }
			public function sanitize( array $config ): array { return $config; }
			public function run( array $config, Action_Context $context ): Action_Result { return Action_Result::fail( 'unsafe_legacy_path' ); }
			public function sensitive_field_references( array $config ): array { return (array) ( $config['selected'] ?? array() ); }
			public function run_sensitive( array $config, Action_Context $safe_context, Sensitive_Action_Context $sensitive_context ): Action_Result {
				$this->seen = array(
					'payload'  => $safe_context->payload,
					'password' => $sensitive_context->get( 'password' ),
					'other'    => $sensitive_context->get( 'other' ),
				);
				$secret     = (string) $sensitive_context->get( 'password' );
				return ! empty( $config['leak'] )
					? Action_Result::fail( $secret, 'Leaked ' . $secret, array( $secret => 'v', 'body' => $secret ) )
					: Action_Result::ok();
			}
		};

		$hook = array();
		$this->track_filter(
			'pwforms_action_run',
			static function ( string $type, array $config, Action_Result $result, Action_Context $context ) use ( &$hook ): void {
				$hook = compact( 'type', 'config', 'result', 'context' );
			},
			10,
			4
		);

		$sensitive = Sensitive_Values::from_request( array( 'password' => 'secret-one', 'other' => 'secret-two' ), $this->schema(), array( 'password', 'other' ) );
		$this->assertInstanceOf( Sensitive_Values::class, $sensitive );

		$runner = new Action_Runner( $this->action_registry( array( $handler ) ) );
		$runner->run_all( array( $this->action_envelope( 'sensitive-test', array( 'selected' => array( 'password' ) ) ) ), new Action_Context( 1, 2, array( 'name' => 'Ada' ), array( 'name' => 'Name' ), '' ), $sensitive );

		$this->assertSame( array( 'name' => 'Ada' ), $seen['payload'] );
		$this->assertSame( 'secret-one', $seen['password'] );
		$this->assertNull( $seen['other'] );
		$this->assertStringNotContainsString( 'secret-one', (string) wp_json_encode( $hook['config'] ) );
		$this->assertStringNotContainsString( 'secret-one', (string) wp_json_encode( $hook['result']->to_storage() ) );

		$leaked = $runner->run_all( array( $this->action_envelope( 'sensitive-test', array( 'selected' => array( 'password' ), 'leak' => true ) ) ), new Action_Context( 0, 0, array(), array(), '' ), $sensitive )->to_storage();
		$this->assertStringNotContainsString( 'secret-one', (string) wp_json_encode( $leaked ) );
		$this->assertSame( 'action_result_redacted', $leaked[0]['code'] );
		$this->assertSame( '[redacted]', $leaked[0]['meta']['body'] );
	}

	public function test_email_and_webhook_receive_only_explicit_passwords_and_preserve_server_details(): void {
		$this->capture_wp_mail();
		$requests = array();
		$this->stub_webhook_http( $requests );

		$registry = new Action_Type_Registry(
			array(
				new Email_Action( new Email_Service() ),
				new Webhook_Action( static fn( string $host ): array => array( '93.184.216.34' ) ),
			)
		);
		$registry->freeze();
		$resolver = new Action_Resolver( $registry );
		$runner   = new Action_Runner( $registry );
		$secret   = ' exact (=upper("hostile")) %Name% bytes ';
		$values   = Sensitive_Values::from_request( array( 'password' => $secret, 'other' => 'other-secret' ), $this->schema(), array( 'password', 'other' ) );
		$this->assertInstanceOf( Sensitive_Values::class, $values );
		$details = new Submission_Details( 'https://example.org/contact/', '2026-08-13 04:30:00', 'Contact page' );
		$context = new Action_Context( 1, 2, array( 'name' => 'Ada' ), array( 'name' => 'Name' ), $details->source_url, $details );

		$actions = $resolver->sanitize_for_persistence(
			array(
				$this->action_envelope( 'email', array( 'to' => 'editor@example.org', 'subject' => 'Notice', 'fromName' => '', 'additionalContent' => 'Page:%Page Title%;Value:%password%' ) ),
				$this->action_envelope( 'webhook', array( 'method' => 'POST', 'url' => 'https://example.org/', 'headers' => array( array( 'key' => 'X-Test', 'value' => '' ) ), 'bodyMode' => 'raw', 'body' => 'Name:%name%;Value:%password%' ) ),
			)
		);

		$empty_res = $runner->run_all( array( $actions[0] ), $context, new Sensitive_Values() );
		$this->assertInstanceOf( WP_Error::class, $empty_res->blocking_error() );
		$this->assertCount( 0, $this->captured_mails() );

		$results = $runner->run_all( $actions, $context, $values );
		$this->assertCount( 1, $this->captured_mails() );
		$this->assertStringContainsString( 'Page:Contact page;Value:' . esc_html( $secret ), (string) $this->captured_mails()[0]['message'] );
		$this->assertStringNotContainsString( 'other-secret', (string) $this->captured_mails()[0]['message'] );
		$this->assertSame( 'Name:Ada;Value:' . $secret, $requests[0]['args']['body'] );
		$this->assertStringNotContainsString( $secret, (string) wp_json_encode( $results->to_storage() ) );
	}

	public function test_direct_and_response_sensitive_email_and_webhook_preflight_never_persist_secrets(): void {
		$this->capture_wp_mail();
		$requests = array();
		$this->stub_webhook_http( $requests );

		// Direct & response Email.
		$email_form = $this->sensitive_action_form(
			'email',
			array( 'to' => 'editor@example.org', 'subject' => 'Notice', 'fromName' => '', 'replyToField' => '', 'additionalContent' => 'Value:%password%' )
		);
		$services   = $this->sensitive_services();
		$schema     = $services['parser']->parse_form( $email_form );
		$pages      = $services['parser']->parse_pages( $email_form );

		$secret    = 'direct-sensitive-secret';
		$sensitive = Sensitive_Values::from_request( array( 'password' => $secret ), $schema, array( 'password' ) );
		$this->assertInstanceOf( Sensitive_Values::class, $sensitive );
		$direct = $services['submission']->submit( $email_form, array(), 'https://example.org/', sensitive_values: $sensitive );
		$this->assertIsArray( $direct );
		$this->assertStringContainsString( esc_html( $secret ), (string) $this->captured_mails()[0]['message'] );
		$sub_id = max( $this->submission_ids() );
		$this->assertStringNotContainsString( $secret, (string) wp_json_encode( get_post_meta( $sub_id ) ) );
		$this->assertWPError( $services['submission']->submit( $email_form, array(), 'https://example.org/' ) );

		$draft = $services['submission']->create_draft( $email_form, 'https://example.org/' );
		$this->assertIsArray( $services['submission']->save_page( (int) $draft['response_id'], 0, array(), array(), $pages ) );
		$this->assertWPError( $services['submission']->complete_response( (int) $draft['response_id'] ) );
		$this->assertSame( 'draft', get_post_status( (int) $draft['response_id'] ) );

		$resp_secret    = 'response-sensitive-secret';
		$resp_sensitive = Sensitive_Values::from_request( array( 'password' => $resp_secret ), $schema, array( 'password' ) );
		$this->assertIsArray( $services['submission']->complete_response( (int) $draft['response_id'], array(), null, $resp_sensitive ) );
		$this->assertSame( 'publish', get_post_status( (int) $draft['response_id'] ) );
		$this->assertStringNotContainsString( $resp_secret, (string) wp_json_encode( get_post_meta( (int) $draft['response_id'] ) ) );

		// Direct & response Webhook + forged destinations + inactive modes.
		$webhook_form = $this->sensitive_action_form(
			'webhook',
			array( 'method' => 'POST', 'url' => 'https://example.org/capture', 'headers' => array(), 'bodyMode' => 'raw', 'body' => 'Value:%password%' )
		);
		$wh_secret    = 'direct-webhook-secret';
		$wh_sensitive = Sensitive_Values::from_request( array( 'password' => $wh_secret ), $services['parser']->parse_form( $webhook_form ), array( 'password' ) );
		$this->assertIsArray( $services['submission']->submit( $webhook_form, array(), 'https://example.org/', sensitive_values: $wh_sensitive ) );
		$this->assertSame( 'Value:' . $wh_secret, $requests[0]['args']['body'] );
		$this->assertStringNotContainsString( $wh_secret, (string) wp_json_encode( get_post_meta( max( $this->submission_ids() ) ) ) );

		foreach ( array( 'url', 'headers', 'body_formula' ) as $target ) {
			$bad_settings = array( 'method' => 'POST', 'url' => 'https://example.org/capture', 'headers' => array(), 'bodyMode' => 'raw', 'body' => 'Safe' );
			if ( 'url' === $target ) {
				$bad_settings['url'] = 'https://example.org/%password%';
			} elseif ( 'headers' === $target ) {
				$bad_settings['headers'] = array( array( 'key' => 'X-Secret', 'value' => '%password%' ) );
			} else {
				$bad_settings['body'] = '(=%password%)';
			}
			$bad_form = $this->sensitive_action_form( 'webhook', $bad_settings );
			$bad_sens = Sensitive_Values::from_request( array( 'password' => 'forged' ), $services['parser']->parse_form( $bad_form ), array( 'password' ) );
			$err      = $services['submission']->submit( $bad_form, array(), 'https://example.org/', sensitive_values: $bad_sens );
			$this->assertWPError( $err, $target );
			$this->assertSame( 'pwforms_validation_failed', $err->get_error_code(), $target );
		}

		foreach ( array( 'json', 'none' ) as $mode ) {
			$inactive_form = $this->sensitive_action_form( 'webhook', array( 'method' => 'POST', 'url' => 'https://example.org/capture', 'headers' => array(), 'bodyMode' => $mode, 'body' => '%Missing Password%' ) );
			$this->assertIsArray( $services['submission']->submit( $inactive_form, array(), 'https://example.org/' ) );
		}
	}

	public function test_sensitive_values_rescope_against_current_and_locked_schema_snapshots(): void {
		$this->capture_wp_mail();
		$form_id  = $this->sensitive_action_form( 'email', array( 'to' => 'editor@example.org', 'subject' => 'Notice', 'fromName' => '', 'replyToField' => '', 'additionalContent' => 'Value:%password%' ) );
		$services = $this->sensitive_services();
		$foreign  = new Sensitive_Values( array( 'password' => 'foreign-secret' ), array( 'password' => 'Foreign' ) );
		wp_update_post( array( 'ID' => $form_id, 'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"text"} /-->' ) );
		clean_post_cache( $form_id );

		$result = $services['submission']->submit( $form_id, array( 'password' => 'ordinary-value' ), 'https://example.org/', sensitive_values: $foreign );
		$this->assertIsArray( $result );
		$this->assertStringContainsString( 'ordinary-value', (string) $this->captured_mails()[0]['message'] );
		$this->assertStringNotContainsString( 'foreign-secret', (string) $this->captured_mails()[0]['message'] );

		// Locked draft snapshot keeps password field even if live form converts it to text.
		$seen    = array();
		$handler = new class( $seen ) extends Action_Type implements Sensitive_Action_Type {
			public function __construct( private array &$seen ) {}
			public function type(): string { return 'stale-sensitive'; }
			public function sanitize( array $config ): array { return $config; }
			public function run( array $config, Action_Context $context ): Action_Result { return Action_Result::fail( 'legacy' ); }
			public function sensitive_field_references( array $config ): array { return array( 'password' ); }
			public function run_sensitive( array $config, Action_Context $safe, Sensitive_Action_Context $sens ): Action_Result {
				$this->seen = array( 'password' => $sens->get( 'password' ), 'other' => $sens->get( 'other' ) );
				return Action_Result::ok();
			}
		};
		$locked_form = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password"} /--><!-- wp:pwforms/textfield {"fieldKey":"other","label":"Other","inputType":"password"} /--><!-- /wp:pwforms/page -->',
			array( Meta_Keys::ACTIONS => array( $this->action_envelope( 'stale-sensitive' ) ) )
		);
		$custom = $this->sensitive_services( array( $handler ) );
		$draft  = $custom['submission']->create_draft( $locked_form, 'https://example.org/' );
		$rid    = (int) $draft['response_id'];
		$custom['submission']->save_page( $rid, 0, array(), array(), $custom['parser']->parse_pages( $locked_form ) );
		$stale  = Sensitive_Values::from_request( array( 'password' => 'frozen-secret', 'other' => 'unscoped' ), $custom['parser']->parse_form( $locked_form ), array( 'password', 'other' ) );
		wp_update_post( array( 'ID' => $locked_form, 'post_content' => '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"text"} /--><!-- /wp:pwforms/page -->' ) );

		$this->assertIsArray( $custom['submission']->complete_response( $rid, array(), null, $stale ) );
		$this->assertSame( 'frozen-secret', $seen['password'] );
		$this->assertNull( $seen['other'] );
		$this->assertStringNotContainsString( 'frozen-secret', (string) get_post_field( 'post_content', $rid ) . (string) wp_json_encode( get_post_meta( $rid ) ) );
	}

	public function test_rest_direct_and_paged_password_validation_never_stores_or_echoes_secret(): void {
		$this->as_user( $this->create_user_with_role( 'administrator' ) );
		$this->capture_wp_mail();

		// Direct combined completion.
		$direct_form = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"confirm","label":"Confirm","inputType":"password","validationRules":[{"id":"574f3a54-bf58-4c3b-aa40-90fa7e75f782","type":"equals_field","parameters":{"fieldKey":"password","caseInsensitive":false},"messageMode":"custom","message":"Must match."}]} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password","validationRules":[{"id":"b9ab0ef7-ce80-4c1e-aa5e-5791e372fc57","type":"required","parameters":[],"messageMode":"custom","message":"Password is required."}]} /-->'
			. '<!-- /wp:pwforms/page -->'
		);
		$missing = $this->dispatch_rest( 'POST', '/pwforms/v1/responses', array( 'form_id' => $direct_form, 'generation_token' => $this->rendered_generation_token( $direct_form, 0, '' ), 'complete' => true, 'page_index' => 0, 'values' => array( 'name' => 'Ada', 'password' => 'ordinary-leak' ), 'sensitive_values' => array() ) );
		$this->assertSame( 400, $missing->get_status() );
		$this->assertStringNotContainsString( 'ordinary-leak', (string) wp_json_encode( $missing->get_data() ) );

		$secret = " exact \xE2\x84\xAB value ";
		$ok     = $this->dispatch_rest( 'POST', '/pwforms/v1/responses', array( 'form_id' => $direct_form, 'generation_token' => $this->rendered_generation_token( $direct_form, 0, '' ), 'complete' => true, 'page_index' => 0, 'values' => array( 'name' => 'Ada', 'password' => 'ordinary-leak' ), 'sensitive_values' => array( 'confirm' => $secret, 'password' => $secret ) ) );
		$this->assertSame( 200, $ok->get_status() );
		$sub_id = max( $this->submission_ids() );
		$this->assertSame( array( 'name' => 'Ada' ), get_post_meta( $sub_id, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertStringNotContainsString( $secret, (string) get_post_field( 'post_content', $sub_id ) . (string) wp_json_encode( get_post_meta( $sub_id ) ) );
		$this->assertStringNotContainsString( 'ordinary-leak', (string) wp_json_encode( get_post_meta( $sub_id ) ) );

		// Multi-page requires resent prior-page password without storing it in draft.
		$paged_form = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password","validationRules":[{"id":"267fc4a4-f8df-4816-a0f7-94e018540a83","type":"required","parameters":[],"messageMode":"custom","message":"Password required"}]} /--><!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"fieldKey":"confirm","label":"Confirm","inputType":"password","validationRules":[{"id":"4ef72773-265e-46f6-94b0-e3c5ffb7cc32","type":"equals_field","parameters":{"fieldKey":"password","caseInsensitive":false},"messageMode":"custom","message":"Must match"}]} /--><!-- /wp:pwforms/page -->'
		);
		$created = $this->dispatch_rest( 'POST', '/pwforms/v1/responses', array( 'form_id' => $paged_form, 'generation_token' => $this->rendered_generation_token( $paged_form, 0, '' ) ) )->get_data();
		$rid     = (int) $created['response_id'];
		$headers = array( 'X-PWForms-Token' => (string) $created['token'] );
		$p_sec   = ' prior exact ';

		$this->assertSame( 200, $this->dispatch_rest( 'PATCH', '/pwforms/v1/responses/' . $rid, array( 'page_index' => 0, 'values' => array( 'password' => 'leak' ), 'sensitive_values' => array( 'password' => $p_sec ) ), $headers )->get_status() );
		$this->assertSame( array(), get_post_meta( $rid, Meta_Keys::SUBMISSION_PAYLOAD, true ) );
		$this->assertSame( 400, $this->dispatch_rest( 'PATCH', '/pwforms/v1/responses/' . $rid, array( 'page_index' => 1, 'values' => array(), 'sensitive_values' => array( 'confirm' => $p_sec ) ), $headers )->get_status() );
		$this->assertSame( 200, $this->dispatch_rest( 'PATCH', '/pwforms/v1/responses/' . $rid, array( 'page_index' => 1, 'values' => array(), 'sensitive_values' => array( 'password' => $p_sec, 'confirm' => $p_sec ) ), $headers )->get_status() );
		$this->assertSame( 400, $this->dispatch_rest( 'POST', '/pwforms/v1/responses/' . $rid . '/complete', array( 'sensitive_values' => array() ), $headers )->get_status() );
		$this->assertSame( 200, $this->dispatch_rest( 'POST', '/pwforms/v1/responses/' . $rid . '/complete', array( 'sensitive_values' => array( 'password' => $p_sec, 'confirm' => $p_sec ) ), $headers )->get_status() );
		$this->assertStringNotContainsString( $p_sec, (string) wp_json_encode( get_post_meta( $rid ) ) );
	}

	/** @param array<string, mixed> $settings */
	private function sensitive_action_form( string $type, array $settings ): int {
		return $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password"} /-->',
			array( Meta_Keys::ACTIONS => array( $this->action_envelope( $type, $settings ) ) )
		);
	}

	/**
	 * @param array<int, Action_Type>|null $handlers
	 * @return array{submission: Submission_Service, parser: Form_Schema_Parser}
	 */
	private function sensitive_services( ?array $handlers = null ): array {
		$email    = new Email_Service();
		$registry = new Action_Type_Registry(
			$handlers ?? array(
				new Email_Action( $email ),
				new Webhook_Action( static fn( string $host ): array => array( '93.184.216.34' ) ),
			)
		);
		$registry->freeze();
		$resolver   = new Action_Resolver( $registry );
		$embed      = new Embed_Settings_Resolver( $resolver );
		$parser     = new Form_Schema_Parser();
		$submission = new Submission_Service( $parser, $email, action_runner: new Action_Runner( $registry ), action_resolver: $resolver, embed_resolver: $embed );
		return compact( 'submission', 'parser' );
	}

	/** @param array<int, array{args: array<string, mixed>, url: string}> $requests */
	private function stub_webhook_http( array &$requests ): void {
		$this->stub_http_response(
			static function ( mixed $preempt, array $args, string $url ) use ( &$requests ): array {
				$requests[] = array( 'args' => $args, 'url' => $url );
				return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => '' );
			}
		);
	}

	/** @return array<int, int> */
	private function submission_ids(): array {
		return array_map( 'intval', get_posts( array( 'post_type' => Submission_Post_Type::POST_TYPE, 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => -1 ) ) );
	}

	/** @param array<string, mixed> $settings */
	private function action_envelope( string $type, array $settings = array() ): array {
		return array( 'id' => wp_generate_uuid4(), 'type' => $type, 'requirement' => '', 'settings' => $settings );
	}
}
