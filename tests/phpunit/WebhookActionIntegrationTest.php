<?php
/**
 * Webhook_Action integration tests.
 *
 * HTTP is intercepted via the pre_http_request filter — NO real network. Proves
 * placeholder substitution + URL-encoding, single request, unknown placeholder
 * → empty, non-2xx → failure, and the wp_safe_remote_get SSRF guard.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Actions\Email_Action;
use PressWOW\Forms\Services\Actions\Webhook_Action;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Formulas\Formula_Engine;
use PressWOW\Forms\Services\Formulas\Formula_Source_Validator;
use PressWOW\Forms\Services\Formulas\Template_Resolver;
use PressWOW\Forms\Services\Placeholder_Resolver;

final class WebhookActionIntegrationTest extends WP_UnitTestCase {

	/**
	 * Captured request URLs.
	 *
	 * @var array<int, string>
	 */
	private array $requests = array();

	/**
	 * Captured HTTP request arguments.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $request_args = array();

	public function set_up(): void {
		parent::set_up();
		$this->requests     = array();
		$this->request_args = array();
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'pwforms_webhook_destination_allowed' );
		parent::tear_down();
	}

	/**
	 * Intercept HTTP, recording the URL and returning a fake status.
	 *
	 * @param int $status HTTP status to return.
	 */
	private function intercept_http( int $status = 200 ): void {
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $status ) {
				$this->requests[]     = (string) $url;
				$this->request_args[] = $args;
				return array(
					'headers'  => array(),
					'body'     => '',
					'response' => array(
						'code'    => $status,
						'message' => '',
					),
					'cookies'  => array(),
					'filename' => '',
				);
			},
			10,
			3
		);
	}

	/**
	 * Build a webhook whose fixture host resolves to public IPv4 and IPv6.
	 */
	private function action(): Webhook_Action {
		return new Webhook_Action(
			static function ( string $host ): array {
				unset( $host );
				return array( '93.184.216.34', '2606:4700:4700::1111' );
			}
		);
	}

	/**
	 * Make a security test fail if the WordPress HTTP layer is reached.
	 */
	private function fail_if_http_invoked(): void {
		add_filter(
			'pre_http_request',
			function () {
				$this->fail( 'Unsafe webhook URL reached the WordPress HTTP layer.' );
			},
			10,
			3
		);
	}

	public function test_dynamic_authority_scan_uses_the_context_injected_template_runtime_and_legacy_action_constructor(): void {
		$this->fail_if_http_invoked();
		$resolver = new Template_Resolver( new Formula_Engine(), new Formula_Source_Validator() );
		$context  = new Action_Context(
			1,
			2,
			array( 'host' => 'attacker.invalid' ),
			array( 'host' => 'Host' ),
			'',
			null,
			$resolver
		);
		$action   = $this->action();
		$result   = $action->run(
			array(
				'method' => 'GET',
				'url'    => 'https://%host%/hook',
			),
			$context
		);

		$this->assertSame( 'webhook_invalid_url', $result->code );
		$property = new ReflectionProperty( $context, 'template_resolver' );
		$this->assertSame( $resolver, $property->getValue( $context ) );
	}

	public function test_built_in_actions_publish_valid_declarative_definitions(): void {
		$email   = new Email_Action( new Email_Service() );
		$webhook = $this->action();

		$this->assertInstanceOf( Action_Type::class, $email );
		$this->assertInstanceOf( Action_Type::class, $webhook );

		$email_definition = $email->definition();
		$this->assertSame(
			array(
				'to'           => '',
				'subject'      => '',
				'fromName'     => '',
				'replyToField' => '',
				'additionalContent' => '',
			),
			$email_definition['defaults']
		);
		$this->assertSame( array( 'to', 'subject', 'fromName', 'replyToField', 'additionalContent' ), array_column( $email_definition['controls'], 'key' ) );
		$this->assertTrue( $email_definition['controls'][0]['placeholders'] );
		$this->assertTrue( $email_definition['controls'][1]['placeholders'] );
		$this->assertSame( array( 'email' ), $email_definition['controls'][3]['inputTypes'] );
		$this->assertSame( array(), $email_definition['outputs'] );

		$webhook_definition = $webhook->definition();
		$this->assertSame(
			array(
				'method'   => 'GET',
				'url'      => '',
				'headers'  => array(),
				'bodyMode' => 'none',
				'body'     => '',
			),
			$webhook_definition['defaults']
		);
		$this->assertSame( array( 'method', 'url', 'headers', 'bodyMode', 'body' ), array_column( $webhook_definition['controls'], 'key' ) );
		$this->assertSame( array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ), array_column( $webhook_definition['controls'][0]['options'], 'value' ) );
		$this->assertSame(
			array(
				'key'      => 'bodyMode',
				'operator' => '=',
				'value'    => 'raw',
			),
			$webhook_definition['controls'][4]['visibleWhen']
		);
		$this->assertTrue( $webhook_definition['controls'][4]['sensitivePlaceholders'] );
		$this->assertArrayNotHasKey( 'sensitivePlaceholders', $webhook_definition['controls'][1] );
		$this->assertArrayNotHasKey( 'sensitivePlaceholders', $webhook_definition['controls'][2] );
		$this->assertSame( array(), $webhook_definition['outputs'] );
	}

	public function test_sanitize_normalizes_all_webhook_settings(): void {
		$clean = $this->action()->sanitize(
			array(
				'method'   => 'post',
				'url'      => " https://hooks.example.org/%Name%\n",
				'headers'  => array(
					array(
						'key'   => "X-Test\r\nInjected",
						'value' => "Hello %Name%\r\nInjected",
					),
					array(
						'key'   => '',
						'value' => 'ignored later',
					),
				),
				'bodyMode' => 'raw',
				'body'     => "Name: %Name%\nEmail: %Email%",
			)
		);

		$this->assertSame( 'POST', $clean['method'] );
		$this->assertSame( 'https://hooks.example.org/%Name%', $clean['url'] );
		$this->assertSame( 'X-TestInjected', $clean['headers'][0]['key'] );
		$this->assertSame( 'Hello %Name%Injected', $clean['headers'][0]['value'] );
		$this->assertSame( 'raw', $clean['bodyMode'] );
		$this->assertSame( "Name: %Name%\nEmail: %Email%", $clean['body'] );

		$fallback = $this->action()->sanitize(
			array(
				'method'   => 'TRACE',
				'bodyMode' => 'xml',
			)
		);
		$this->assertSame( 'GET', $fallback['method'] );
		$this->assertSame( 'none', $fallback['bodyMode'] );
	}

	public function test_sanitize_preserves_hex_leading_placeholders_through_request(): void {
		$this->intercept_http( 200 );
		$action  = $this->action();
		$clean   = $action->sanitize(
			array(
				'method'   => 'POST',
				'url'      => 'https://hooks.example.org/%Ada%/%Dad%/%face%',
				'headers'  => array(
					array(
						'key'   => 'X-Fixture',
						'value' => '%Ada%|%Dad%|%face%',
					),
				),
				'bodyMode' => 'raw',
				'body'     => '%Ada%|%Dad%|%face%',
			)
		);
		$context = new Action_Context(
			0,
			0,
			array(
				'ada'  => 'A da',
				'dad'  => 'D+ad',
				'face' => 'face@example.org',
			),
			array(
				'ada'  => 'Ada',
				'dad'  => 'Dad',
				'face' => 'face',
			),
			''
		);

		$this->assertSame( 'https://hooks.example.org/%Ada%/%Dad%/%face%', $clean['url'] );
		$this->assertSame( '%Ada%|%Dad%|%face%', $clean['headers'][0]['value'] );
		$this->assertSame( '%Ada%|%Dad%|%face%', $clean['body'] );

		$result = $action->run( $clean, $context );

		$this->assertTrue( $result->success );
		$this->assertSame( 'https://hooks.example.org/A%20da/D%2Bad/face%40example.org', $this->requests[0] );
		$this->assertSame( 'A da|D+ad|face@example.org', $this->request_args[0]['headers']['X-Fixture'] );
		$this->assertSame( 'A da|D+ad|face@example.org', $this->request_args[0]['body'] );
	}

	public function test_sanitize_preserves_formula_bearing_url_bytes_for_runtime_validation(): void {
		$source = " https://hooks.example.org/(=%Name%)\n";
		$clean  = $this->action()->sanitize( array( 'url' => $source ) );

		$this->assertSame( $source, $clean['url'] );
	}

	public function test_header_template_preserves_percent_encoded_looking_placeholder_through_request(): void {
		$this->intercept_http( 200 );
		$action  = $this->action();
		$clean   = $action->sanitize(
			array(
				'url'     => 'https://hooks.example.org/header',
				'headers' => array(
					array(
						'key'   => 'X-Looking-Encoded',
						'value' => '%0a%|%0d%',
					),
				),
			)
		);
		$context = new Action_Context(
			0,
			0,
			array(
				'0a' => 'first value',
				'0d' => 'second value',
			),
			array(
				'0a' => '0a',
				'0d' => '0d',
			),
			''
		);

		$this->assertSame( '%0a%|%0d%', $clean['headers'][0]['value'] );

		$result = $action->run( $clean, $context );

		$this->assertTrue( $result->success );
		$this->assertSame( 'first value|second value', $this->request_args[0]['headers']['X-Looking-Encoded'] );
	}

	public function test_literal_percent_encoded_content_survives_url_header_and_request_resolution(): void {
		$this->intercept_http( 200 );
		$action = $this->action();
		$clean  = $action->sanitize(
			array(
				'url'     => 'https://hooks.example.org/fixed%2Fpath?space=hello%20world&name=%Full Name%',
				'headers' => array(
					array(
						'key'   => 'X-Encoded',
						'value' => 'hello%20world/%Full Name%',
					),
				),
			)
		);

		$this->assertSame( 'https://hooks.example.org/fixed%2Fpath?space=hello%20world&name=%Full Name%', $clean['url'] );
		$this->assertSame( 'hello%20world/%Full Name%', $clean['headers'][0]['value'] );

		$result = $action->run( $clean, $this->context() );

		$this->assertTrue( $result->success );
		$this->assertSame(
			'https://hooks.example.org/fixed%2Fpath?space=hello%20world&name=Ada%20Lovelace',
			$this->requests[0]
		);
		$this->assertSame( 'hello%20world/Ada Lovelace', $this->request_args[0]['headers']['X-Encoded'] );
	}

	public function test_placeholders_resolve_when_immediately_followed_by_identifier_characters(): void {
		$this->assertSame(
			'Ada Lovelacesubmission|Ada Lovelace1|Ada Lovelace_suffix',
			Placeholder_Resolver::resolve(
				'%Name%submission|%Name%1|%Name%_suffix',
				$this->context()->payload,
				$this->context()->labels,
				false
			)
		);
	}

	public function test_unknown_hex_leading_placeholders_with_adjacent_text_resolve_empty(): void {
		$this->assertSame(
			'submission|1',
			Placeholder_Resolver::resolve(
				'%Ada%submission|%Face%1',
				$this->context()->payload,
				$this->context()->labels,
				false
			)
		);
		$this->assertSame(
			'fixed%2Fpath%20x',
			Placeholder_Resolver::resolve(
				'fixed%2Fpath%20x',
				$this->context()->payload,
				$this->context()->labels,
				false
			)
		);
		$this->assertSame(
			'submission|tail',
			Placeholder_Resolver::resolve(
				'%2Fa%submission|%20x%tail',
				$this->context()->payload,
				$this->context()->labels,
				false
			)
		);
	}

	public function test_raw_body_preserves_xml_markup_and_resolves_placeholders(): void {
		$this->intercept_http( 200 );
		$action = $this->action();
		$body   = "<event>\n\t<name>%Full Name%</name>\n</event>";
		$clean  = $action->sanitize(
			array(
				'method'   => 'POST',
				'url'      => 'https://hooks.example.org/xml',
				'bodyMode' => 'raw',
				'body'     => $body,
			)
		);

		$this->assertSame( $body, $clean['body'] );

		$result = $action->run( $clean, $this->context() );

		$this->assertTrue( $result->success );
		$this->assertSame( "<event>\n\t<name>Ada Lovelace</name>\n</event>", $this->request_args[0]['body'] );
	}

	public function test_raw_xml_survives_persistence_resolution_and_runner_lifecycle(): void {
		$this->intercept_http( 200 );
		$registry = new Action_Type_Registry( array( $this->action() ) );
		$registry->freeze();
		$resolver = new Action_Resolver( $registry );
		$runner   = new Action_Runner( $registry );
		$body     = " <event>\n\t<name>%Name%</name>\n</event> ";
		$saved    = $resolver->sanitize_for_persistence(
			array(
				array(
					'id'       => '6ee69f8c-b42d-4b9a-b2f1-2cf8a0586555',
					'type'     => 'webhook',
					'settings' => array(
						'method'   => 'POST',
						'url'      => 'https://hooks.example.org/lifecycle',
						'bodyMode' => 'raw',
						'body'     => $body,
					),
				),
			)
		);
		$form_id  = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $form_id, Meta_Keys::ACTIONS, $saved );
		$resolved = $resolver->resolve_form_actions( $form_id );

		$this->assertSame( $body, $saved[0]['settings']['body'] );
		$this->assertSame( $body, $resolved[0]['settings']['body'] );

		$results = $runner->run_all(
			$resolved,
			new Action_Context(
				$form_id,
				0,
				array( 'name' => 'Ada Lovelace' ),
				array( 'name' => 'Name' ),
				''
			)
		);

		$this->assertTrue( $results->all()[0]['result']->success );
		$this->assertSame( " <event>\n\t<name>Ada Lovelace</name>\n</event> ", $this->request_args[0]['body'] );
	}

	public function test_sanitize_utf8_safely_limits_raw_body_to_twenty_thousand_characters(): void {
		$clean = $this->action()->sanitize(
			array(
				'bodyMode' => 'raw',
				'body'     => str_repeat( 'ä', 20_001 ),
			)
		);

		$this->assertSame( 20_000, mb_strlen( $clean['body'], 'UTF-8' ) );
		$this->assertSame( str_repeat( 'ä', 20_000 ), $clean['body'] );
	}

	private function context(): Action_Context {
		return new Action_Context(
			0,
			0,
			array(
				'name'  => 'Ada Lovelace',
				'email' => 'ada+test@example.org',
			),
			array(
				'name'  => 'Full Name',
				'email' => 'Email',
			),
			'https://example.org/contact/'
		);
	}

	public function test_resolves_and_url_encodes_placeholders_single_request(): void {
		$this->intercept_http( 200 );

		$config = array(
			'url' => 'https://hooks.example.org/new?name=%Full Name%&email=%Email%&x=%Unknown%',
		);

		$result = $this->action()->run( $config, $this->context() );

		$this->assertTrue( $result->success );
		$this->assertCount( 1, $this->requests, 'Exactly one request fires.' );
		$this->assertSame(
			'https://hooks.example.org/new?name=Ada%20Lovelace&email=ada%2Btest%40example.org&x=',
			$this->requests[0]
		);
		$this->assertSame( $this->requests[0], $result->meta['url'] );
		$this->assertSame( 200, $result->meta['status'] );
	}

	public function test_non_2xx_response_is_a_failure(): void {
		$this->intercept_http( 500 );

		$result = $this->action()->run( array( 'url' => 'https://hooks.example.org/x' ), $this->context() );

		$this->assertFalse( $result->success );
		$this->assertSame( 'webhook_http_error', $result->code );
		$this->assertSame( 500, $result->meta['status'] );
	}

	public function test_3xx_response_is_success(): void {
		$this->intercept_http( 302 );

		$result = $this->action()->run( array( 'url' => 'https://hooks.example.org/x' ), $this->context() );

		$this->assertTrue( $result->success );
	}

	public function test_public_redirect_to_private_destination_is_not_followed(): void {
		$calls = 0;
		add_filter(
			'pre_http_request',
			function ( $preempt, array $args, string $url ) use ( &$calls ) {
				unset( $preempt );
				++$calls;
				$this->assertSame( 1, $calls, 'A redirect must not trigger a second request.' );
				$this->assertSame( 0, $args['redirection'] );
				$this->assertSame( 'https://hooks.example.org/redirect', $url );

				return array(
					'headers'  => array( 'location' => 'http://169.254.169.254/latest/meta-data/' ),
					'body'     => '',
					'response' => array(
						'code'    => 302,
						'message' => 'Found',
					),
					'cookies'  => array(),
					'filename' => '',
				);
			},
			10,
			3
		);

		$result = $this->action()->run( array( 'url' => 'https://hooks.example.org/redirect' ), $this->context() );

		$this->assertTrue( $result->success );
		$this->assertSame( 302, $result->meta['status'] );
		$this->assertSame( 1, $calls );
	}

	/**
	 * @dataProvider method_provider
	 */
	public function test_supports_every_declared_http_method( string $method ): void {
		$this->intercept_http( 204 );

		$result = $this->action()->run(
			array(
				'method'   => $method,
				'url'      => 'https://hooks.example.org/method',
				'bodyMode' => 'none',
			),
			$this->context()
		);

		$this->assertTrue( $result->success );
		$this->assertSame( $method, $this->request_args[0]['method'] );
		$this->assertEmpty( $this->request_args[0]['body'] );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function method_provider(): array {
		return array(
			'GET'    => array( 'GET' ),
			'POST'   => array( 'POST' ),
			'PUT'    => array( 'PUT' ),
			'PATCH'  => array( 'PATCH' ),
			'DELETE' => array( 'DELETE' ),
		);
	}

	public function test_resolves_ordered_headers_and_raw_body_without_url_encoding(): void {
		$this->intercept_http( 200 );

		$result = $this->action()->run(
			array(
				'method'   => 'POST',
				'url'      => 'https://hooks.example.org/raw',
				'headers'  => array(
					array(
						'key'   => 'X-Name',
						'value' => '%Full Name%',
					),
					array(
						'key'   => 'X-Email',
						'value' => '%Email%',
					),
				),
				'bodyMode' => 'raw',
				'body'     => 'Name=%Full Name%&email=%Email%',
			),
			$this->context()
		);

		$this->assertTrue( $result->success );
		$this->assertSame(
			array(
				'X-Name'  => 'Ada Lovelace',
				'X-Email' => 'ada+test@example.org',
			),
			$this->request_args[0]['headers']
		);
		$this->assertSame( 'Name=Ada Lovelace&email=ada+test@example.org', $this->request_args[0]['body'] );
	}

	public function test_json_body_uses_current_payload_and_preserves_existing_content_type_case(): void {
		$this->intercept_http( 200 );

		$result = $this->action()->run(
			array(
				'method'   => 'POST',
				'url'      => 'https://hooks.example.org/json',
				'headers'  => array(
					array(
						'key'   => 'content-type',
						'value' => 'application/problem+json',
					),
				),
				'bodyMode' => 'json',
			),
			$this->context()
		);

		$this->assertTrue( $result->success );
		$this->assertSame( 'application/problem+json', $this->request_args[0]['headers']['content-type'] );
		$this->assertArrayNotHasKey( 'Content-Type', $this->request_args[0]['headers'] );
		$this->assertSame( $this->context()->payload, json_decode( (string) $this->request_args[0]['body'], true ) );
	}

	public function test_json_mode_adds_default_content_type(): void {
		$this->intercept_http( 200 );

		$this->action()->run(
			array(
				'method'   => 'POST',
				'url'      => 'https://hooks.example.org/json',
				'bodyMode' => 'json',
			),
			$this->context()
		);

		$this->assertSame( 'application/json', $this->request_args[0]['headers']['Content-Type'] );
	}

	public function test_get_suppresses_configured_raw_body(): void {
		$this->intercept_http( 200 );

		$this->action()->run(
			array(
				'method'   => 'GET',
				'url'      => 'https://hooks.example.org/get',
				'bodyMode' => 'raw',
				'body'     => 'must not be sent',
			),
			$this->context()
		);

		$this->assertEmpty( $this->request_args[0]['body'] );
	}

	public function test_timeout_uses_smaller_of_five_seconds_and_remaining_deadline(): void {
		$this->intercept_http( 200 );
		$now     = 10.0;
		$context = $this->context()->with_deadline(
			12.25,
			static function () use ( &$now ): float {
				return $now;
			}
		);

		$this->action()->run( array( 'url' => 'https://hooks.example.org/timeout' ), $context );

		$this->assertSame( 2.25, $this->request_args[0]['timeout'] );
		$this->assertSame( 0, $this->request_args[0]['redirection'] );
		$this->assertTrue( $this->request_args[0]['blocking'] );
	}

	public function test_expired_deadline_skips_without_request(): void {
		$this->intercept_http( 200 );
		$context = $this->context()->with_deadline( 10.0, static fn(): float => 10.0 );

		$result = $this->action()->run( array( 'url' => 'https://hooks.example.org/timeout' ), $context );

		$this->assertSame( 'skipped', $result->status );
		$this->assertSame( 'action_deadline_exceeded', $result->code );
		$this->assertCount( 0, $this->requests );
	}

	public function test_json_encoding_failure_does_not_send_request(): void {
		$this->intercept_http( 200 );
		$payload              = array();
		$payload['recursive'] = &$payload;
		$context              = new Action_Context( 0, 0, $payload, array( 'recursive' => 'Recursive' ), '' );

		$result = $this->action()->run(
			array(
				'method'   => 'POST',
				'url'      => 'https://hooks.example.org/json',
				'bodyMode' => 'json',
			),
			$context
		);

		$this->assertFalse( $result->success );
		$this->assertSame( 'webhook_json_encode_failed', $result->code );
		$this->assertCount( 0, $this->requests );
	}

	public function test_transport_error_is_recorded(): void {
		add_filter( 'pre_http_request', static fn() => new WP_Error( 'transport', 'Connection failed.' ) );

		$result = $this->action()->run( array( 'url' => 'https://hooks.example.org/fail' ), $this->context() );

		$this->assertFalse( $result->success );
		$this->assertSame( 'webhook_request_failed', $result->code );
		$this->assertSame( 'The webhook request failed.', $result->message );
	}

	public function test_invalid_url_after_resolution_fails_without_request(): void {
		$this->intercept_http( 200 );

		// The whole URL is an unknown placeholder → resolves to empty.
		$result = $this->action()->run( array( 'url' => '%Unknown%' ), $this->context() );

		$this->assertFalse( $result->success );
		$this->assertSame( 'webhook_invalid_url', $result->code );
		$this->assertCount( 0, $this->requests, 'No request for an invalid URL.' );
	}

	/**
	 * @dataProvider unsafe_scheme_provider
	 */
	public function test_non_http_scheme_is_rejected( string $url ): void {
		$this->intercept_http( 200 );

		$result = $this->action()->run( array( 'url' => $url ), $this->context() );

		$this->assertFalse( $result->success );
		$this->assertSame( 'webhook_invalid_url', $result->code );
		$this->assertCount( 0, $this->requests );
	}

	/** @return iterable<string, array{string}> */
	public function unsafe_scheme_provider(): iterable {
		yield 'FTP' => array( 'ftp://hooks.example.org/x' );
		yield 'file' => array( 'file:///etc/passwd' );
		yield 'data' => array( 'data:text/plain,unsafe' );
		yield 'javascript' => array( 'javascript:alert(1)' );
	}

	public function test_ssrf_loopback_url_is_blocked_without_external_call(): void {
		$this->fail_if_http_invoked();
		$result = $this->action()->run(
			array( 'url' => 'http://127.0.0.1:80/internal?email=%Email%' ),
			$this->context()
		);

		$this->assertFalse( $result->success );
		$this->assertSame( 'webhook_invalid_url', $result->code );
		$this->assertCount( 0, $this->requests, 'SSRF target is never reached.' );
	}

	/**
	 * @dataProvider private_host_provider
	 */
	public function test_ssrf_private_and_local_hosts_are_blocked( string $url ): void {
		$this->fail_if_http_invoked();
		$result = $this->action()->run( array( 'url' => $url ), $this->context() );

		$this->assertFalse( $result->success );
		$this->assertSame( 'webhook_invalid_url', $result->code );
		$this->assertCount( 0, $this->requests );
	}

	/** @return iterable<string, array{string}> */
	public function private_host_provider(): iterable {
		yield 'localhost' => array( 'http://localhost/internal' );
		yield 'RFC1918 10/8' => array( 'http://10.0.0.1/internal' );
		yield 'RFC1918 172.16/12' => array( 'http://172.16.0.1/internal' );
		yield 'RFC1918 192.168/16' => array( 'http://192.168.0.1/internal' );
		yield 'carrier-grade NAT' => array( 'http://100.64.0.1/internal' );
		yield 'IPv4 documentation range' => array( 'http://192.0.2.1/internal' );
		yield 'IPv4 benchmark range' => array( 'http://198.18.0.1/internal' );
		yield 'IPv4 metadata link local' => array( 'http://169.254.169.254/latest/meta-data/' );
		yield 'IPv6 loopback' => array( 'http://[::1]/internal' );
		yield 'IPv6 link local' => array( 'http://[fe80::1]/internal' );
		yield 'IPv6 unique local' => array( 'http://[fc00::1]/internal' );
		yield 'IPv6 deprecated site local' => array( 'http://[fec0::1]/internal' );
		yield 'IPv6 documentation range' => array( 'http://[2001:db8::1]/internal' );
	}

	/**
	 * @dataProvider unsafe_dns_answer_provider
	 *
	 * @param mixed $addresses Resolver result.
	 */
	public function test_ssrf_rejects_hostname_when_any_resolved_address_is_not_public( mixed $addresses ): void {
		$this->fail_if_http_invoked();
		$action = new Webhook_Action(
			static fn( string $host ): mixed => 'mixed.example' === $host ? $addresses : array()
		);

		$result = $action->run( array( 'url' => 'https://mixed.example/hook' ), $this->context() );

		$this->assertFalse( $result->success );
		$this->assertSame( 'webhook_invalid_url', $result->code );
	}

	public function test_site_policy_can_deny_validated_public_destination_before_transport(): void {
		$this->fail_if_http_invoked();
		$seen = array();
		add_filter(
			'pwforms_webhook_destination_allowed',
			static function ( bool $allowed, string $host, string $url, array $addresses ) use ( &$seen ): bool {
				$seen = array(
					'allowed'   => $allowed,
					'host'      => $host,
					'url'       => $url,
					'addresses' => $addresses,
				);
				return false;
			},
			10,
			4
		);

		$result = $this->action()->run( array( 'url' => 'https://hooks.example.org/denied' ), $this->context() );

		$this->assertFalse( $result->success );
		$this->assertSame( 'webhook_invalid_url', $result->code );
		$this->assertSame( true, $seen['allowed'] );
		$this->assertSame( 'hooks.example.org', $seen['host'] );
		$this->assertSame( 'https://hooks.example.org/denied', $seen['url'] );
		$this->assertSame( array( '93.184.216.34', '2606:4700:4700::1111' ), $seen['addresses'] );
	}

	/** @return iterable<string, array{mixed}> */
	public function unsafe_dns_answer_provider(): iterable {
		yield 'mixed public and IPv4 metadata' => array( array( '93.184.216.34', '169.254.169.254' ) );
		yield 'IPv6 loopback AAAA' => array( array( '::1' ) );
		yield 'IPv6 link-local AAAA' => array( array( 'fe80::1' ) );
		yield 'IPv6 unique-local AAAA' => array( array( 'fc00::1' ) );
		yield 'IPv6 deprecated site-local AAAA' => array( array( 'fec0::1' ) );
		yield 'malformed address answer' => array( array( 'not-an-ip' ) );
		yield 'empty answer set' => array( array() );
		yield 'resolver failure' => array( null );
	}

	public function test_public_dns_addresses_reach_safe_request_layer_without_real_network(): void {
		$this->intercept_http( 200 );
		$resolved = array();
		$action   = new Webhook_Action(
			static function ( string $host ) use ( &$resolved ): array {
				$resolved[] = $host;
				return array( '93.184.216.34', '2606:4700:4700::1111' );
			}
		);

		$result = $action->run( array( 'url' => 'https://public.example/hook' ), $this->context() );

		$this->assertTrue( $result->success );
		$this->assertSame( array( 'public.example' ), $resolved );
		$this->assertSame( array( 'https://public.example/hook' ), $this->requests );
	}

	public function test_public_ip_literal_reaches_safe_request_layer_without_dns(): void {
		$this->intercept_http( 200 );
		$dns_called = false;
		$action     = new Webhook_Action(
			static function () use ( &$dns_called ): array {
				$dns_called = true;
				return array();
			}
		);

		$result = $action->run( array( 'url' => 'https://93.184.216.34/hook' ), $this->context() );

		$this->assertTrue( $result->success );
		$this->assertFalse( $dns_called );
		$this->assertSame( array( 'https://93.184.216.34/hook' ), $this->requests );
	}

	public function test_path_and_query_dynamic_values_are_component_encoded(): void {
		$this->intercept_http( 200 );
		$formula = $this->action()->run(
			array( 'url' => 'https://hooks.example.org/(=%Name%)/lead?q=(=%Name% + " & Co")' ),
			$this->context()
		);
		$legacy  = $this->action()->run(
			array( 'url' => 'https://hooks.example.org/%Full Name%/lead?email=%Email%' ),
			$this->context()
		);

		$this->assertTrue( $formula->success );
		$this->assertTrue( $legacy->success );
		$this->assertSame(
			'https://hooks.example.org/Ada%20Lovelace/lead?q=Ada%20Lovelace%20%26%20Co',
			$this->requests[0]
		);
		$this->assertSame(
			'https://hooks.example.org/Ada%20Lovelace/lead?email=ada%2Btest%40example.org',
			$this->requests[1]
		);
	}

	/**
	 * @dataProvider dynamic_authority_provider
	 */
	public function test_dynamic_values_cannot_change_url_authority( string $url ): void {
		$this->fail_if_http_invoked();
		$context = new Action_Context(
			0,
			0,
			array(
				'scheme' => 'https',
				'user'   => 'ada',
				'host'   => 'hooks.example.org',
				'port'   => '443',
				'url'    => 'https://hooks.example.org/lead',
			),
			array(),
			''
		);

		$result = $this->action()->run( array( 'url' => $url ), $context );

		$this->assertFalse( $result->success );
		$this->assertSame( 'webhook_invalid_url', $result->code );
	}

	/** @return iterable<string, array{string}> */
	public function dynamic_authority_provider(): iterable {
		yield 'legacy whole URL' => array( '%Url%' );
		yield 'legacy scheme' => array( '%Scheme%://hooks.example.org/lead' );
		yield 'legacy user information' => array( 'https://%User%@hooks.example.org/lead' );
		yield 'legacy host' => array( 'https://%Host%/lead' );
		yield 'legacy port' => array( 'https://hooks.example.org:%Port%/lead' );
		yield 'formula scheme' => array( '(="https")://hooks.example.org/lead' );
		yield 'formula user information' => array( 'https://(="ada")@hooks.example.org/lead' );
		yield 'formula host' => array( 'https://(="hooks.example.org")/lead' );
		yield 'formula port' => array( 'https://hooks.example.org:(=443)/lead' );
		yield 'formula whole URL' => array( '(="https://hooks.example.org/lead")' );
	}

	public function test_formula_header_line_break_is_rejected_before_request(): void {
		$this->intercept_http( 200 );
		$context = new Action_Context( 0, 0, array( 'value' => "safe\r\nInjected: yes" ), array( 'value' => 'Value' ), '' );
		$result  = $this->action()->run(
			array(
				'url'     => 'https://hooks.example.org/header',
				'headers' => array(
					array(
						'key'   => 'X-Test',
						'value' => '(=%Value%)',
					),
				),
			),
			$context
		);

		$this->assertFalse( $result->success );
		$this->assertSame( 'webhook_invalid_header_value', $result->code );
		$this->assertCount( 0, $this->requests );
	}

	public function test_formula_raw_body_keeps_script_and_spreadsheet_text_as_request_data(): void {
		$this->intercept_http( 200 );
		$payload = "</script><img src=x onerror=alert(1)>\n=HYPERLINK(\"https://attacker.invalid\")";
		$result  = $this->action()->run(
			array(
				'method'   => 'POST',
				'url'      => 'https://hooks.example.org/body',
				'bodyMode' => 'raw',
				'body'     => '(=%Body%)',
			),
			new Action_Context( 0, 0, array( 'body' => $payload ), array( 'body' => 'Body' ), '' )
		);

		$this->assertTrue( $result->success );
		$this->assertSame( $payload, $this->request_args[0]['body'] );
	}

	/**
	 * @dataProvider unsafe_header_value_provider
	 */
	public function test_formula_header_controls_and_invalid_unicode_are_rejected_before_request( string $value, string $expected_code ): void {
		$this->intercept_http( 200 );
		$context = new Action_Context( 0, 0, array( 'value' => $value ), array( 'value' => 'Value' ), '' );
		$result  = $this->action()->run(
			array(
				'url'     => 'https://hooks.example.org/header',
				'headers' => array(
					array(
						'key'   => 'X-Test',
						'value' => '(=%Value%)',
					),
				),
			),
			$context
		);

		$this->assertFalse( $result->success );
		$this->assertSame( $expected_code, $result->code );
		$this->assertCount( 0, $this->requests );
	}

	/** @return iterable<string, array{string, string}> */
	public function unsafe_header_value_provider(): iterable {
		yield 'NUL' => array( "safe\0unsafe", 'webhook_invalid_header_value' );
		yield 'unit separator' => array( "safe\x1Funsafe", 'webhook_invalid_header_value' );
		yield 'DEL' => array( "safe\x7Funsafe", 'webhook_invalid_header_value' );
		yield 'C1' => array( "safe\xC2\x9Funsafe", 'webhook_invalid_header_value' );
		yield 'malformed UTF-8' => array( "safe\xED\xA0\x80unsafe", 'formula_invalid_source' );
	}

	public function test_resolved_header_key_controls_are_rejected_before_request(): void {
		$this->intercept_http( 200 );
		$result = $this->action()->run(
			array(
				'url'     => 'https://hooks.example.org/header',
				'headers' => array(
					array(
						'key'   => "X-Test\x7F",
						'value' => 'safe',
					),
				),
			),
			$this->context()
		);

		$this->assertFalse( $result->success );
		$this->assertSame( 'webhook_invalid_header_name', $result->code );
		$this->assertCount( 0, $this->requests );
	}
}
