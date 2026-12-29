<?php
/**
 * Webhook_Action and SSRF hardening integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Actions\Email_Action;
use PressWOW\Forms\Services\Actions\Webhook_Action;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Formulas\Formula_Engine;
use PressWOW\Forms\Services\Formulas\Formula_Source_Validator;
use PressWOW\Forms\Services\Formulas\Template_Resolver;
use PressWOW\Forms\Services\Placeholder_Resolver;

final class WebhookActionIntegrationTest extends Integration_Test_Case {

	/** @var array<int, string> */
	private array $requests = array();

	/** @var array<int, array<string, mixed>> */
	private array $request_args = array();

	public function set_up(): void {
		parent::set_up();
		$this->requests     = array();
		$this->request_args = array();
	}

	private function intercept_http( int $status = 200, array $headers = array() ): void {
		$this->stub_http_response(
			function ( $preempt, $args, $url ) use ( $status, $headers ): array {
				$this->requests[]     = (string) $url;
				$this->request_args[] = $args;
				return array(
					'headers'  => $headers,
					'body'     => '',
					'response' => array( 'code' => $status, 'message' => '' ),
					'cookies'  => array(),
					'filename' => '',
				);
			}
		);
	}

	private function fail_if_http_invoked(): void {
		$this->stub_http_response(
			function (): array {
				$this->fail( 'Unsafe webhook URL reached the WordPress HTTP layer.' );
			}
		);
	}

	private function action(): Webhook_Action {
		return new Webhook_Action( static fn( string $host ): array => array( '93.184.216.34', '2606:4700:4700::1111' ) );
	}

	private function context(): Action_Context {
		return new Action_Context(
			0,
			0,
			array( 'name' => 'Ada Lovelace', 'email' => 'ada+test@example.org' ),
			array( 'name' => 'Full Name', 'email' => 'Email' ),
			'https://example.org/contact/'
		);
	}

	public function test_built_in_email_and_webhook_definitions_and_sanitization(): void {
		$email_def   = ( new Email_Action( new Email_Service() ) )->definition();
		$webhook_def = $this->action()->definition();

		$this->assertSame( array( 'to', 'subject', 'fromName', 'replyToField', 'additionalContent' ), array_column( $email_def['controls'], 'key' ) );
		$this->assertSame( array( 'method', 'url', 'headers', 'bodyMode', 'body' ), array_column( $webhook_def['controls'], 'key' ) );
		$this->assertTrue( $webhook_def['controls'][4]['sensitivePlaceholders'] );
		$this->assertArrayNotHasKey( 'sensitivePlaceholders', $webhook_def['controls'][1] );

		$clean = $this->action()->sanitize(
			array(
				'method'   => 'post',
				'url'      => " https://hooks.example.org/%Name%\n",
				'headers'  => array( array( 'key' => "X-Test\r\nInjected", 'value' => "Hello %Name%\r\nInjected" ) ),
				'bodyMode' => 'raw',
				'body'     => str_repeat( 'ä', 20_001 ),
			)
		);
		$this->assertSame( 'POST', $clean['method'] );
		$this->assertSame( 'https://hooks.example.org/%Name%', $clean['url'] );
		$this->assertSame( 'X-TestInjected', $clean['headers'][0]['key'] );
		$this->assertSame( 'Hello %Name%Injected', $clean['headers'][0]['value'] );
		$this->assertSame( 20_000, mb_strlen( $clean['body'], 'UTF-8' ) );

		// Formula-bearing URL preserves raw bytes for runtime validation; invalid method/bodyMode fall back.
		$formula_url = " https://hooks.example.org/(=%Name%)\n";
		$this->assertSame( $formula_url, $this->action()->sanitize( array( 'url' => $formula_url ) )['url'] );
		$fallback = $this->action()->sanitize( array( 'method' => 'TRACE', 'bodyMode' => 'xml' ) );
		$this->assertSame( 'GET', $fallback['method'] );
		$this->assertSame( 'none', $fallback['bodyMode'] );
	}

	public function test_placeholder_encoding_percent_literals_and_xml_raw_body_lifecycle(): void {
		$this->intercept_http( 200 );
		$action = $this->action();

		// Hex-leading placeholders, %0a% tokens, and literal %2F/%20 survive sanitization and resolution.
		$clean = $action->sanitize(
			array(
				'method'   => 'POST',
				'url'      => 'https://hooks.example.org/fixed%2Fpath/%Ada%/%0a%?q=(=%Name% + " & Co")&x=%Unknown%',
				'headers'  => array(
					array( 'key' => 'X-Hex', 'value' => '%Ada%|%0a%|hello%20world' ),
				),
				'bodyMode' => 'raw',
				'body'     => "<event>\n\t<name>%Name%</name>\n</event>",
			)
		);
		$ctx = new Action_Context(
			0,
			0,
			array( 'name' => 'Ada Lovelace', 'ada' => 'A da', '0a' => 'first' ),
			array( 'name' => 'Name', 'ada' => 'Ada', '0a' => '0a' ),
			''
		);
		$res = $action->run( $clean, $ctx );

		$this->assertTrue( $res->success );
		$this->assertSame( 'https://hooks.example.org/fixed%2Fpath/A%20da/first?q=Ada%20Lovelace%20%26%20Co&x=', $this->requests[0] );
		$this->assertSame( 'A da|first|hello%20world', $this->request_args[0]['headers']['X-Hex'] );
		$this->assertSame( "<event>\n\t<name>Ada Lovelace</name>\n</event>", $this->request_args[0]['body'] );

		// Adjacent identifier characters & unknown hex-leading placeholders.
		$this->assertSame( 'Ada Lovelacesubmission', Placeholder_Resolver::resolve( '%Name%submission', $ctx->payload, $ctx->labels, false ) );
		$this->assertSame( 'submission|fixed%2Fpath', Placeholder_Resolver::resolve( '%Face%submission|fixed%2Fpath', $ctx->payload, $ctx->labels, false ) );

		// Raw XML survives full persistence -> resolution -> Action_Runner lifecycle.
		$registry = new Action_Type_Registry( array( $action ) );
		$registry->freeze();
		$resolver = new Action_Resolver( $registry );
		$xml_body = " <event>\n\t<name>%Name%</name>\n</event> ";
		$saved    = $resolver->sanitize_for_persistence(
			array( array( 'id' => '6ee69f8c-b42d-4b9a-b2f1-2cf8a0586555', 'type' => 'webhook', 'settings' => array( 'method' => 'POST', 'url' => 'https://hooks.example.org/xml', 'bodyMode' => 'raw', 'body' => $xml_body ) ) )
		);
		$form_id = $this->create_form( '', array( Meta_Keys::ACTIONS => $saved ) );
		$results = ( new Action_Runner( $registry ) )->run_all( $resolver->resolve_form_actions( $form_id ), $ctx );
		$this->assertTrue( $results->all()[0]['result']->success );
		$this->assertSame( " <event>\n\t<name>Ada Lovelace</name>\n</event> ", $this->request_args[1]['body'] );
	}

	/** @dataProvider method_provider */
	public function test_http_methods_body_modes_deadlines_and_error_handling( string $method ): void {
		$this->intercept_http( 204 );
		$result = $this->action()->run( array( 'method' => $method, 'url' => 'https://hooks.example.org/m', 'bodyMode' => 'none' ), $this->context() );
		$this->assertTrue( $result->success );
		$this->assertSame( $method, $this->request_args[0]['method'] );
		$this->assertSame( 0, $this->request_args[0]['redirection'] );
		$this->assertTrue( $this->request_args[0]['blocking'] );
	}

	/** @return array<string, array{0: string}> */
	public static function method_provider(): array {
		return array(
			'GET'    => array( 'GET' ),
			'POST'   => array( 'POST' ),
			'PUT'    => array( 'PUT' ),
			'PATCH'  => array( 'PATCH' ),
			'DELETE' => array( 'DELETE' ),
		);
	}

	public function test_json_raw_get_suppression_timeout_and_error_codes(): void {
		$this->intercept_http( 200 );

		// JSON body adds Content-Type when absent and preserves custom case when present; GET suppresses raw body.
		$this->action()->run( array( 'method' => 'POST', 'url' => 'https://hooks.example.org/j1', 'bodyMode' => 'json' ), $this->context() );
		$this->assertSame( 'application/json', $this->request_args[0]['headers']['Content-Type'] );
		$this->assertSame( $this->context()->payload, json_decode( (string) $this->request_args[0]['body'], true ) );

		$this->action()->run(
			array( 'method' => 'POST', 'url' => 'https://hooks.example.org/j2', 'headers' => array( array( 'key' => 'content-type', 'value' => 'application/problem+json' ) ), 'bodyMode' => 'json' ),
			$this->context()
		);
		$this->assertSame( 'application/problem+json', $this->request_args[1]['headers']['content-type'] );
		$this->assertArrayNotHasKey( 'Content-Type', $this->request_args[1]['headers'] );

		$this->action()->run( array( 'method' => 'GET', 'url' => 'https://hooks.example.org/g', 'bodyMode' => 'raw', 'body' => 'suppressed' ), $this->context() );
		$this->assertEmpty( $this->request_args[2]['body'] );

		// Formula raw body keeps script/spreadsheet text verbatim as request data.
		$raw_payload = "</script><img src=x onerror=alert(1)>\n=HYPERLINK(\"https://attacker.invalid\")";
		$this->action()->run(
			array( 'method' => 'POST', 'url' => 'https://hooks.example.org/raw', 'bodyMode' => 'raw', 'body' => '(=%Body%)' ),
			new Action_Context( 0, 0, array( 'body' => $raw_payload ), array( 'body' => 'Body' ), '' )
		);
		$this->assertSame( $raw_payload, $this->request_args[3]['body'] );

		// Timeout clamps to remaining deadline; expired deadline skips without request.
		$this->action()->run( array( 'url' => 'https://hooks.example.org/t' ), $this->context()->with_deadline( 12.25, static fn(): float => 10.0 ) );
		$this->assertSame( 2.25, $this->request_args[4]['timeout'] );

		$skipped = $this->action()->run( array( 'url' => 'https://hooks.example.org/t' ), $this->context()->with_deadline( 10.0, static fn(): float => 10.0 ) );
		$this->assertSame( 'skipped', $skipped->status );
		$this->assertSame( 'action_deadline_exceeded', $skipped->code );

		// Recursive JSON encode failure does not send request.
		$rec        = array();
		$rec['self'] = &$rec;
		$json_err   = $this->action()->run( array( 'method' => 'POST', 'url' => 'https://hooks.example.org/rec', 'bodyMode' => 'json' ), new Action_Context( 0, 0, $rec, array(), '' ) );
		$this->assertSame( 'webhook_json_encode_failed', $json_err->code );
		$this->assertCount( 5, $this->requests );

		// Non-2xx/3xx and transport errors map to canonical codes.
		$this->stub_http_response( static fn(): array => array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 500, 'message' => '' ), 'cookies' => array(), 'filename' => '' ) );
		$this->assertSame( 'webhook_http_error', $this->action()->run( array( 'url' => 'https://hooks.example.org/err' ), $this->context() )->code );

		$this->stub_http_response( static fn() => new WP_Error( 'transport', 'Down' ) );
		$this->assertSame( 'webhook_request_failed', $this->action()->run( array( 'url' => 'https://hooks.example.org/down' ), $this->context() )->code );
	}

	public function test_ssrf_redirects_disabled_and_public_destinations_allowed(): void {
		// 302 pointing to cloud metadata is NOT followed and redirection=0 is passed to wp_safe_remote_request.
		$calls         = 0;
		$redirect_stub = function ( $preempt, array $args, string $url ) use ( &$calls ): array {
			++$calls;
			$this->assertSame( 1, $calls );
			$this->assertSame( 0, $args['redirection'] );
			return array(
				'headers'  => array( 'location' => 'http://169.254.169.254/latest/meta-data/' ),
				'body'     => '',
				'response' => array( 'code' => 302, 'message' => 'Found' ),
				'cookies'  => array(),
				'filename' => '',
			);
		};
		add_filter( 'pre_http_request', $redirect_stub, 10, 3 );
		try {
			$redirect = $this->action()->run( array( 'url' => 'https://hooks.example.org/redirect' ), $this->context() );
		} finally {
			remove_filter( 'pre_http_request', $redirect_stub, 10 );
		}
		$this->assertTrue( $redirect->success );
		$this->assertSame( 302, $redirect->meta['status'] );
		$this->assertSame( 1, $calls );

		// Public IP literal reaches transport without DNS resolution.
		$this->stub_http_response(
			static fn(): array => array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => '' )
		);
		$dns_called = false;
		$ip_action  = new Webhook_Action( static function () use ( &$dns_called ): array { $dns_called = true; return array(); } );
		$this->assertTrue( $ip_action->run( array( 'url' => 'https://93.184.216.34/hook' ), $this->context() )->success );
		$this->assertFalse( $dns_called );
	}

	/** @dataProvider blocked_url_provider */
	public function test_ssrf_blocks_disallowed_schemes_private_ips_userinfo_and_dynamic_authority( string $url ): void {
		$this->fail_if_http_invoked();
		$ctx = new Action_Context(
			0,
			0,
			array( 'scheme' => 'https', 'user' => 'ada', 'host' => 'hooks.example.org', 'port' => '443', 'url' => 'https://hooks.example.org/lead' ),
			array(),
			'',
			null,
			new Template_Resolver( new Formula_Engine(), new Formula_Source_Validator() )
		);

		$result = $this->action()->run( array( 'url' => $url ), $ctx );
		$this->assertFalse( $result->success );
		$this->assertSame( 'webhook_invalid_url', $result->code );
	}

	/** @return array<string, array{0: string}> */
	public static function blocked_url_provider(): array {
		return array(
			'empty resolved'     => array( '%Unknown%' ),
			'ftp scheme'         => array( 'ftp://hooks.example.org/x' ),
			'file scheme'        => array( 'file:///etc/passwd' ),
			'gopher scheme'      => array( 'gopher://hooks.example.org/x' ),
			'data scheme'        => array( 'data:text/plain,unsafe' ),
			'javascript scheme'  => array( 'javascript:alert(1)' ),
			'userinfo'           => array( 'https://user:pass@hooks.example.org/x' ),
			'localhost'          => array( 'http://localhost/internal' ),
			'sub.localhost'      => array( 'http://sub.localhost/internal' ),
			'loopback v4'        => array( 'http://127.0.0.1:80/internal' ),
			'RFC1918 10/8'       => array( 'http://10.0.0.1/internal' ),
			'RFC1918 172.16/12'  => array( 'http://172.16.0.1/internal' ),
			'RFC1918 192.168/16' => array( 'http://192.168.0.1/internal' ),
			'CGNAT 100.64/10'    => array( 'http://100.64.0.1/internal' ),
			'metadata linklocal' => array( 'http://169.254.169.254/latest/meta-data/' ),
			'IPv4 doc range'     => array( 'http://192.0.2.1/internal' ),
			'IPv4 benchmark'     => array( 'http://198.18.0.1/internal' ),
			'IPv6 loopback'      => array( 'http://[::1]/internal' ),
			'IPv6 link-local'    => array( 'http://[fe80::1]/internal' ),
			'IPv6 unique-local'  => array( 'http://[fc00::1]/internal' ),
			'IPv6 site-local'    => array( 'http://[fec0::1]/internal' ),
			'IPv6 doc range'     => array( 'http://[2001:db8::1]/internal' ),
			'dynamic whole URL'  => array( '%Url%' ),
			'dynamic scheme'     => array( '%Scheme%://hooks.example.org/lead' ),
			'dynamic host'       => array( 'https://%Host%/lead' ),
			'dynamic port'       => array( 'https://hooks.example.org:%Port%/lead' ),
			'formula host'       => array( 'https://(="hooks.example.org")/lead' ),
			'formula whole URL'  => array( '(="https://hooks.example.org/lead")' ),
		);
	}

	/**
	 * @dataProvider unsafe_dns_answer_provider
	 *
	 * @param mixed $addresses
	 */
	public function test_ssrf_multi_a_aaaa_dns_rejects_if_any_address_is_not_public( mixed $addresses ): void {
		$this->fail_if_http_invoked();
		// Even a permissive destination filter MUST NOT override a rejected private/invalid DNS answer.
		$this->track_filter( 'pwforms_webhook_destination_allowed', '__return_true', 10, 4 );

		$action = new Webhook_Action( static fn( string $host ): mixed => 'mixed.example' === $host ? $addresses : array() );
		$result = $action->run( array( 'url' => 'https://mixed.example/hook' ), $this->context() );

		$this->assertFalse( $result->success );
		$this->assertSame( 'webhook_invalid_url', $result->code );
	}

	/** @return array<string, array{0: mixed}> */
	public static function unsafe_dns_answer_provider(): array {
		return array(
			'public A + metadata A'      => array( array( '93.184.216.34', '169.254.169.254' ) ),
			'public A + RFC1918 A'       => array( array( '93.184.216.34', '10.0.0.5' ) ),
			'public A + IPv6 loopback'   => array( array( '93.184.216.34', '::1' ) ),
			'public AAAA + IPv6 private' => array( array( '2606:4700:4700::1111', 'fc00::1' ) ),
			'IPv6 link-local AAAA'       => array( array( 'fe80::1' ) ),
			'IPv6 site-local AAAA'       => array( array( 'fec0::1' ) ),
			'malformed IP'               => array( array( 'not-an-ip' ) ),
			'empty DNS answer'           => array( array() ),
			'resolver failure null'      => array( null ),
		);
	}

	public function test_ssrf_destination_policy_filter_can_deny_or_fail_closed_on_exception_but_never_allow_private(): void {
		$this->fail_if_http_invoked();

		// Policy filter receives validated public destination and can deny it.
		$seen = array();
		$deny = static function ( bool $allowed, string $host, string $url, array $addresses ) use ( &$seen ): bool {
			$seen = compact( 'allowed', 'host', 'url', 'addresses' );
			return false;
		};
		add_filter( 'pwforms_webhook_destination_allowed', $deny, 10, 4 );
		try {
			$denied = $this->action()->run( array( 'url' => 'https://hooks.example.org/denied' ), $this->context() );
		} finally {
			remove_filter( 'pwforms_webhook_destination_allowed', $deny, 10 );
		}
		$this->assertSame( 'webhook_invalid_url', $denied->code );
		$this->assertSame( 'hooks.example.org', $seen['host'] );
		$this->assertSame( array( '93.184.216.34', '2606:4700:4700::1111' ), $seen['addresses'] );

		// Throwing inside the policy filter fails closed.
		$throw = static function (): bool {
			throw new RuntimeException( 'Policy error' );
		};
		add_filter( 'pwforms_webhook_destination_allowed', $throw, 10 );
		try {
			$this->assertSame( 'webhook_invalid_url', $this->action()->run( array( 'url' => 'https://hooks.example.org/boom' ), $this->context() )->code );
		} finally {
			remove_filter( 'pwforms_webhook_destination_allowed', $throw, 10 );
		}

		// Explicit permissive filter still cannot permit private or metadata IP literals.
		$this->track_filter( 'pwforms_webhook_destination_allowed', '__return_true', 10 );
		$this->assertSame( 'webhook_invalid_url', $this->action()->run( array( 'url' => 'http://169.254.169.254/latest/meta-data/' ), $this->context() )->code );
		$this->assertSame( 'webhook_invalid_url', $this->action()->run( array( 'url' => 'http://127.0.0.1/internal' ), $this->context() )->code );
	}

	/** @dataProvider unsafe_header_provider */
	public function test_unsafe_header_keys_and_values_are_rejected_before_request( string $key, string $value, string $expected_code ): void {
		$this->fail_if_http_invoked();
		$ctx = new Action_Context( 0, 0, array( 'value' => $value ), array( 'value' => 'Value' ), '' );

		$result = $this->action()->run(
			array(
				'url'     => 'https://hooks.example.org/header',
				'headers' => array( array( 'key' => $key, 'value' => '(=%Value%)' ) ),
			),
			$ctx
		);
		$this->assertFalse( $result->success );
		$this->assertSame( $expected_code, $result->code );
	}

	/** @return array<string, array{0: string, 1: string, 2: string}> */
	public static function unsafe_header_provider(): array {
		return array(
			'CRLF value'       => array( 'X-Test', "safe\r\nInjected: yes", 'webhook_invalid_header_value' ),
			'NUL value'        => array( 'X-Test', "safe\0unsafe", 'webhook_invalid_header_value' ),
			'US control value' => array( 'X-Test', "safe\x1Funsafe", 'webhook_invalid_header_value' ),
			'DEL value'        => array( 'X-Test', "safe\x7Funsafe", 'webhook_invalid_header_value' ),
			'C1 control value' => array( 'X-Test', "safe\xC2\x9Funsafe", 'webhook_invalid_header_value' ),
			'invalid UTF-8'    => array( 'X-Test', "safe\xED\xA0\x80unsafe", 'formula_invalid_source' ),
			'DEL header key'   => array( "X-Test\x7F", 'safe', 'webhook_invalid_header_name' ),
		);
	}
}
