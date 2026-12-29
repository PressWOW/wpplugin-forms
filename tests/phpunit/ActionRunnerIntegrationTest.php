<?php
/**
 * Action_Runner execution, outputs, requirements, blocking, and deadline integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Actions\Email_Action;
use PressWOW\Forms\Services\Actions\Webhook_Action;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Submission_Details;

final class ActionRunnerIntegrationTest extends Integration_Test_Case {

	public function set_up(): void {
		parent::set_up();
		$this->capture_wp_mail();
	}

	private function webhook(): Webhook_Action {
		return new Webhook_Action( static fn(): array => array( '93.184.216.34', '2606:4700:4700::1111' ) );
	}

	private function runner(): Action_Runner {
		return new Action_Runner( $this->action_registry( array( new Email_Action( new Email_Service() ), $this->webhook() ) ) );
	}

	private function context(): Action_Context {
		return new Action_Context( 0, 0, array( 'name' => 'Ada', 'email' => 'ada@example.org' ), array( 'name' => 'Name', 'email' => 'Email' ), 'https://example.org/contact/' );
	}

	public function test_email_webhook_envelopes_submission_details_and_safe_audit_metadata(): void {
		update_option( 'date_format', 'j F Y' );
		update_option( 'time_format', 'H:i' );
		$requests = array();
		$this->stub_http_response(
			static function ( $preempt, array $args, string $url ) use ( &$requests ): array {
				$requests[] = array( 'url' => $url, 'args' => $args );
				return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => '' ), 'cookies' => array(), 'filename' => '' );
			}
		);
		$events = array();
		$this->track_filter( 'pwforms_action_run', static function ( string $t, array $c, Action_Result $r ) use ( &$events ): void { $events[] = array( $t, $r->success ); }, 10, 3 );

		$details = new Submission_Details( 'https://example.org/form/', '2026-07-18 14:35:00' );
		$ctx     = new Action_Context( 0, 0, array( 'name' => 'Ada', 'email' => 'ada@example.org' ), array( 'name' => 'Name', 'email' => 'Email' ), $details->source_url, $details );

		$results = $this->runner()->run_all(
			array(
				array( 'id' => 'd0e96f3f-d72c-4218-bc60-93dc5459ac78', 'type' => 'email', 'settings' => array( 'to' => 'admin@example.org', 'subject' => 'Admin copy' ) ),
				array( 'id' => '73731a5d-a266-4a57-bd49-aa62f294100f', 'type' => 'email', 'settings' => array( 'to' => '%Email%', 'subject' => 'Thanks %Name%' ) ),
				array( 'id' => '84841a5d-a266-4a57-bd49-aa62f294100f', 'type' => 'webhook', 'settings' => array( 'method' => 'POST', 'url' => 'https://hooks.example.org/%Submission Date%/(=%Submission Time%)?email=%Email%', 'bodyMode' => 'json' ) ),
			),
			$ctx
		);

		$this->assertCount( 2, $this->captured_mails() );
		$this->assertSame( 'Thanks Ada', $this->captured_mails()[1]['subject'] );
		$this->assertSame( 'https://hooks.example.org/18%20July%202026/14%3A35?email=ada%40example.org', $requests[0]['url'] );
		$this->assertSame( array( 'name' => 'Ada', 'email' => 'ada@example.org' ), json_decode( (string) $requests[0]['args']['body'], true ) );
		$this->assertSame( array( array( 'email', true ), array( 'email', true ), array( 'webhook', true ) ), $events );

		$stored = $results->to_storage();
		$this->assertSame( array( 'recipients' => array( 'ada@example.org' ), 'subject' => 'Thanks Ada' ), $stored[1]['meta'] );
		$this->assertSame( 200, $stored[2]['meta']['status'] );
		$this->assertArrayNotHasKey( 'headers', $stored[2]['meta'] );
		$this->assertArrayNotHasKey( 'body', $stored[2]['meta'] );

		// Hex-leading placeholders in Email_Action survive sanitization and delivery.
		$hex_action = new Email_Action( new Email_Service() );
		$hex_cfg    = $hex_action->sanitize( array( 'to' => '%Ada%', 'subject' => '%Dad%%20%face%' ) );
		$hex_res    = $hex_action->run( $hex_cfg, new Action_Context( 0, 0, array( 'ada' => 'hex@example.org', 'dad' => 'Sub', 'face' => 'Val' ), array( 'ada' => 'Ada', 'dad' => 'Dad', 'face' => 'face' ), '' ) );
		$this->assertTrue( $hex_res->success );
		$this->assertSame( 'Sub%20Val', $this->captured_mails()[2]['subject'] );
	}

	public function test_registry_sharing_filter_registration_and_throwing_filter_fallback(): void {
		$filter_calls = 0;
		$handler      = new class() extends Action_Type {
			public int $runs = 0;
			public function type(): string { return 'shared-noop'; }
			public function sanitize( array $config ): array { return array( 'type' => 'shared-noop', 'value' => sanitize_text_field( (string) ( $config['value'] ?? '' ) ) ); }
			public function run( array $config, Action_Context $context ): Action_Result { ++$this->runs; return Action_Result::ok( array( 'value' => $config['value'] ?? '' ), array( 'raw' => 'ignored' ) ); }
		};
		$this->track_filter(
			'pwforms_action_types',
			static function ( array $types ) use ( &$filter_calls, $handler ): array {
				++$filter_calls;
				$types['shared-noop'] = $handler;
				return $types;
			}
		);

		$registry = new Action_Type_Registry( array( new Email_Action( new Email_Service() ) ) );
		$runner   = new Action_Runner( $registry );
		$this->assertSame( 0, $filter_calls, 'Runner construction must not freeze an injected registry.' );
		$registry->freeze();
		$this->assertSame( 1, $filter_calls );

		$actions = ( new Action_Resolver( $registry ) )->sanitize(
			array(
				array(
					'id'          => '3ed5c2e5-20f1-45bf-8e92-9a9252ebdc51',
					'type'        => 'shared-noop',
					'requirement' => '',
					'settings'    => array( 'value' => 'same' ),
				),
			)
		);
		$results = $runner->run_all( $actions, $this->context() );
		$this->assertSame( 1, $handler->runs );
		$this->assertSame( array(), $results->to_storage()[0]['outputs'] );

		// Throwing filter falls back to builtins.
		$this->track_filter( 'pwforms_action_types', static function (): array { throw new RuntimeException( 'boom' ); }, 20 );
		$fallback_reg = new Action_Type_Registry( array( new Email_Action( new Email_Service() ) ) );
		$fallback_reg->freeze();
		$this->assertTrue( ( new Action_Runner( $fallback_reg ) )->run_all( array( array( 'type' => 'email', 'settings' => array( 'to' => 'fb@example.org' ) ) ), $this->context() )->all()[0]['result']->success );
	}

	public function test_configurable_outputs_flow_through_pipeline_enforce_types_and_protect_submitted_fields(): void {
		$requests = array();
		$this->stub_http_response(
			static function ( $preempt, array $args, string $url ) use ( &$requests ): array {
				$requests[] = $url;
				return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => '' ), 'cookies' => array(), 'filename' => '' );
			}
		);
		$registry = new Action_Type_Registry( array( $this->pipeline_fixture(), new Email_Action( new Email_Service() ), $this->webhook() ) );
		$registry->freeze();

		$results = ( new Action_Runner( $registry ) )->run_all(
			array(
				array( 'id' => '3ed5c2e5-20f1-45bf-8e92-9a9252ebdc5d', 'type' => 'fixture-ai', 'settings' => array( 'prompt' => '%Name%', 'outputField' => 'Sentiment', 'result' => 'positive' ) ),
				array( 'type' => 'fixture-ai', 'settings' => array( 'outputField' => 'Name', 'result' => 'CannotOverwriteSubmitted' ) ),
				array( 'type' => 'email', 'settings' => array( 'to' => 'admin@example.org', 'subject' => '(=toUpper(%Sentiment%))' ) ),
				array( 'type' => 'webhook', 'settings' => array( 'url' => 'https://hooks.example.org/%Sentiment%' ) ),
			),
			$this->context()
		);

		$this->assertSame( 'Ada', $results->final_fields()->payload()['name'] );
		$this->assertSame( 'positive', $results->final_fields()->payload()['sentiment'] );
		$this->assertSame( 'POSITIVE', $this->captured_mails()[0]['subject'] );
		$this->assertSame( array( 'https://hooks.example.org/positive' ), $requests );
		$this->assertSame( array( 'result' ), array_column( $results->to_storage()[0]['outputs'], 'slot' ) );

		// Typed output limits, label truncation, and rejection of out-of-range/invalid types.
		$outputs = array(
			'text'    => array( 'nameSetting' => 'tName', 'type' => 'string', 'maxLength' => 12 ),
			'number'  => array( 'nameSetting' => 'nName', 'type' => 'number', 'min' => 1, 'max' => 10 ),
			'boolean' => array( 'nameSetting' => 'bName', 'type' => 'boolean' ),
			'strings' => array( 'nameSetting' => 'sName', 'type' => 'list<string>', 'maxItems' => 3, 'itemMaxLength' => 8 ),
			'numbers' => array( 'nameSetting' => 'numName', 'type' => 'list<number>', 'maxItems' => 3, 'itemMin' => 0, 'itemMax' => 5 ),
			'flags'   => array( 'nameSetting' => 'fName', 'type' => 'list<boolean>', 'maxItems' => 3 ),
		);
		$def = array( 'label' => 'Typed', 'controls' => array_map( static fn( array $o ): array => array( 'key' => $o['nameSetting'], 'type' => 'output_name', 'label' => $o['nameSetting'] ), array_values( $outputs ) ), 'outputs' => $outputs );
		$typed_handler = $this->configurable_action( 'typed-fx', $def, static fn( array $c ): array => $c, static fn( array $c ): Action_Result => Action_Result::ok( array(), $c['raw'] ?? array() ) );
		$typed_reg     = new Action_Type_Registry( array( $typed_handler ) );
		$typed_reg->freeze();

		$ok = ( new Action_Runner( $typed_reg ) )->run_all(
			array(
				array(
					'type'     => 'typed-fx',
					'settings' => array(
						'tName'   => str_repeat( 'Ä', 201 ),
						'nName'   => 'Score',
						'bName'   => 'Enabled',
						'sName'   => 'Tags',
						'numName' => 'Nums',
						'fName'   => 'Flags',
						'raw'     => array( 'text' => '<b>clean</b>', 'number' => 2.5, 'boolean' => false, 'strings' => array( 'one', '<i>two</i>' ), 'numbers' => array( 0, 2.5, 5 ), 'flags' => array( true, false ) ),
					),
				),
			),
			$this->context()
		);
		$this->assertSame( 200, mb_strlen( $ok->to_storage()[0]['outputs'][0]['label'], 'UTF-8' ) );
		$this->assertSame( 'clean', $ok->to_storage()[0]['outputs'][0]['value'] );
		$this->assertSame( 2.5, $ok->final_fields()->payload()['score'] );

		$bad = ( new Action_Runner( $typed_reg ) )->run_all(
			array(
				array(
					'type'     => 'typed-fx',
					'settings' => array(
						'tName'   => 'T',
						'nName'   => 'Score',
						'bName'   => 'Enabled',
						'sName'   => 'Tags',
						'numName' => 'Nums',
						'fName'   => 'Flags',
						'raw'     => array( 'text' => str_repeat( 'x', 13 ), 'number' => INF, 'boolean' => 1, 'strings' => array( str_repeat( 'x', 9 ) ), 'numbers' => array( 6 ), 'flags' => array( 0 ) ),
					),
				),
			),
			$this->context()
		);
		$this->assertSame( array(), $bad->to_storage()[0]['outputs'] );
	}

	public function test_failures_exceptions_unavailable_types_and_hooks_continue_safely(): void {
		$sanitize_calls = 0;
		$after_runs     = 0;
		$hook_calls     = 0;
		$this->track_filter(
			'pwforms_action_run',
			static function () use ( &$hook_calls ): void {
				++$hook_calls;
				if ( 1 === $hook_calls ) {
					throw new RuntimeException( 'Hook failure must not abort pipeline.' );
				}
			}
		);

		$sanitize_throw = $this->configurable_action(
			'sanitize-throw',
			array( 'label' => '<b></b>', 'controls' => array() ),
			static function () use ( &$sanitize_calls ): array { ++$sanitize_calls; throw new RuntimeException( 'boom' ); },
			static fn(): Action_Result => Action_Result::ok()
		);
		$run_throw = $this->configurable_action(
			'run-throw',
			array( 'label' => 'RunThrow', 'controls' => array() ),
			static fn( array $c ): array => $c,
			static function (): Action_Result { throw new RuntimeException( 'boom' ); }
		);
		$after = $this->configurable_action(
			'after',
			array( 'label' => 'After', 'controls' => array() ),
			static fn( array $c ): array => $c,
			static function () use ( &$after_runs ): Action_Result { ++$after_runs; return Action_Result::ok(); }
		);
		$reg = new Action_Type_Registry( array( $sanitize_throw, $run_throw, $after ) );
		$reg->freeze();

		$results = ( new Action_Runner( $reg ) )->run_all(
			array(
				array( 'type' => 'unavailable', 'settings' => array( 'kept' => 'yes' ) ),
				array( 'type' => 'sanitize-throw' ),
				array( 'type' => 'run-throw' ),
				array( 'type' => 'after' ),
			),
			$this->context()
		);
		$entries = $results->all();

		$this->assertSame( array( 'action_type_unavailable', 'action_sanitize_exception', 'action_exception', '' ), array_map( static fn( array $e ): string => $e['result']->code, $entries ) );
		$this->assertSame( 1, $sanitize_calls );
		$this->assertSame( 1, $after_runs );
		$this->assertSame( 4, $hook_calls );
		// Empty sanitized label falls back to action type slug.
		$this->assertSame( 'sanitize-throw', $results->to_storage()[1]['label'] );

		// Unresolvable email recipient / unsafe formula / static missing formula fail preflight before any mail.
		foreach ( array(
			array( 'type' => 'email', 'settings' => array( 'to' => '%Nonexistent%', 'subject' => 'X' ) ),
			array( 'type' => 'email', 'settings' => array( 'to' => 'a@example.org', 'subject' => "(=toUpper(%Name%))\0" ) ),
			array( 'type' => 'email', 'settings' => array( 'to' => 'a@example.org', 'subject' => '(=if(true, 7, %Missing%))' ) ),
		) as $bad_email ) {
			$preflight_res = $this->runner()->run_all( array( $bad_email ), $this->context() );
			$this->assertSame( array(), $preflight_res->all() );
			$this->assertInstanceOf( WP_Error::class, $preflight_res->blocking_error() );
		}
		$this->assertCount( 0, $this->captured_mails() );

		// Handler mutating its Action_Context does not mutate hook snapshot.
		$hook_ctx = null;
		$this->track_filter( 'pwforms_action_run', static function ( $t, $c, $r, Action_Context $ctx ) use ( &$hook_ctx ): void { $hook_ctx = $ctx; }, 20, 4 );
		$mutator = $this->configurable_action(
			'mutator',
			array( 'label' => 'Mutator', 'controls' => array() ),
			static fn( array $c ): array => $c,
			static function ( array $c, Action_Context $ctx ): Action_Result {
				$ctx->payload['name'] = 'Mutated';
				return Action_Result::ok();
			}
		);
		( new Action_Runner( $this->action_registry( array( $mutator ) ) ) )->run_all( array( array( 'type' => 'mutator' ) ), $this->context() );
		$this->assertSame( 'Ada', $hook_ctx->payload['name'] );
	}

	public function test_requirements_gating_and_earlier_output_references(): void {
		$runs           = 0;
		$sanitize_calls = 0;
		$handler        = $this->configurable_action(
			'req-count',
			array( 'label' => 'Req', 'controls' => array() ),
			static function ( array $c ) use ( &$sanitize_calls ): array { ++$sanitize_calls; return $c; },
			static function () use ( &$runs ): Action_Result { ++$runs; return Action_Result::ok(); }
		);
		$reg = new Action_Type_Registry( array( $this->pipeline_fixture(), $handler ) );
		$reg->freeze();

		$stored = ( new Action_Runner( $reg ) )->run_all(
			array(
				array( 'type' => 'fixture-ai', 'settings' => array( 'outputField' => 'Sentiment', 'result' => 'positive' ) ),
				array( 'type' => 'req-count', 'requirement' => '=%Name% == "Ada" && %Sentiment% == "positive"', 'settings' => array() ),
				array( 'type' => 'req-count', 'requirement' => '=false', 'settings' => array() ),
				array( 'type' => 'req-count', 'requirement' => '=1 +', 'settings' => array() ),
				array( 'type' => 'req-count', 'requirement' => '=%Missing% == "yes"', 'settings' => array() ),
				array( 'type' => 'req-count', 'requirement' => '=1', 'settings' => array() ),
				array( 'type' => 'provider-unavailable', 'requirement' => '=false', 'settings' => array() ),
				array( 'type' => 'provider-unavailable', 'requirement' => '=true', 'settings' => array() ),
				array( 'type' => 'req-count', 'requirement' => "=true\0", 'settings' => array() ),
			),
			$this->context()
		)->to_storage();

		$this->assertSame( 1, $sanitize_calls );
		$this->assertSame( 1, $runs );
		$this->assertSame(
			array( '', '', 'action_requirement_false', 'action_requirement_invalid', 'action_requirement_invalid', 'action_requirement_invalid', 'action_requirement_false', 'action_type_unavailable', 'action_requirement_invalid' ),
			array_column( $stored, 'code' )
		);
	}

	public function test_blocking_ordering_failure_and_success_continuation(): void {
		$events = array();
		$ordinary = $this->configurable_action( 'ord', array( 'label' => 'Ord', 'controls' => array() ), static fn( array $c ): array => $c, static function () use ( &$events ): Action_Result { $events[] = 'ord'; return Action_Result::ok(); } );
		$fail_blocker = new class( $events ) extends Action_Type {
			public function __construct( private array &$events ) {}
			public function is_blocking(): bool { return true; }
			public function type(): string { return 'fail-blocker'; }
			public function sanitize( array $config ): array { return array( 'type' => 'fail-blocker' ); }
			public function run( array $config, Action_Context $context ): Action_Result { $this->events[] = 'blocker'; return Action_Result::fail( 'blocked', 'Bad email.', array( 'field' => 'email' ) ); }
			public function blocking_error( Action_Result $result ): WP_Error { return new WP_Error( 'pwforms_validation_failed', 'Err', array( 'status' => 400, 'field_errors' => array( 'email' => array( $result->message ) ) ) ); }
		};

		// Later blocker runs before unrelated ordinary action and stops it on failure.
		$blocked = ( new Action_Runner( $this->action_registry( array( $ordinary, $fail_blocker ) ) ) )->run_all(
			array( array( 'type' => 'ord' ), array( 'type' => 'fail-blocker' ) ),
			$this->context()
		);
		$this->assertSame( array( 'blocker' ), $events );
		$this->assertSame( array( 'Bad email.' ), $blocked->blocking_error()->get_error_data()['field_errors']['email'] );

		// Successful blocker + ordinary failure still run later actions without blocking_error.
		$events = array();
		$ok_blocker = new class( $events ) extends Action_Type {
			public function __construct( private array &$events ) {}
			public function is_blocking(): bool { return true; }
			public function type(): string { return 'ok-blocker'; }
			public function sanitize( array $config ): array { return array( 'type' => 'ok-blocker' ); }
			public function run( array $config, Action_Context $context ): Action_Result { $this->events[] = 'ok-blocker'; return Action_Result::ok(); }
		};
		$ord_fail = $this->configurable_action( 'ord-fail', array( 'label' => 'Fail', 'controls' => array() ), static fn( array $c ): array => $c, static function () use ( &$events ): Action_Result { $events[] = 'ord-fail'; return Action_Result::fail( 'err' ); } );
		$ok_res = ( new Action_Runner( $this->action_registry( array( $ok_blocker, $ord_fail, $ordinary ) ) ) )->run_all(
			array( array( 'type' => 'ok-blocker' ), array( 'type' => 'ord-fail' ), array( 'type' => 'ord' ) ),
			$this->context()
		);
		$this->assertSame( array( 'ok-blocker', 'ord-fail', 'ord' ), $events );
		$this->assertNull( $ok_res->blocking_error() );
	}

	public function test_deadlines_clamping_fallback_skip_without_sanitize_and_blocking_exhaustion(): void {
		$now      = 100.0;
		$observed = array();
		$clock_fn = static function () use ( &$now ): float { return $now; };
		$clock_h  = $this->configurable_action(
			'clock',
			array( 'label' => 'Clock', 'controls' => array() ),
			static fn( array $c ): array => array( 'type' => 'clock', 'advance' => (float) ( $c['advance'] ?? 0 ) ),
			static function ( array $c, Action_Context $ctx ) use ( &$now, &$observed ): Action_Result {
				$observed[] = $ctx->remaining_time();
				$now       += $c['advance'];
				return Action_Result::ok();
			}
		);
		$san_calls = 0;
		$expired_h = $this->configurable_action(
			'expired',
			array( 'label' => 'Expired', 'controls' => array() ),
			static function ( array $c ) use ( &$san_calls ): array { ++$san_calls; return $c; },
			static fn(): Action_Result => Action_Result::ok()
		);
		$reg = new Action_Type_Registry( array( $clock_h, $expired_h ) );
		$reg->freeze();

		// Exhausting deadline skips subsequent action without calling its sanitizer.
		$res = ( new Action_Runner( $reg, null, $clock_fn ) )->run_all(
			array( array( 'type' => 'clock', 'settings' => array( 'advance' => 15 ) ), array( 'type' => 'expired', 'settings' => array( 'v' => 1 ) ) ),
			$this->context()
		);
		$this->assertSame( 15.0, $observed[0] );
		$this->assertSame( 0, $san_calls );
		$this->assertSame( 'action_deadline_exceeded', $res->all()[1]['result']->code );

		// Deadline filter clamps [1, 60] and falls back to 15 on non-numeric/INF/exception.
		foreach ( array( array( 1000, 60.0 ), array( -2, 1.0 ), array( 'bad', 15.0 ), array( INF, 15.0 ) ) as [ $val, $expected ] ) {
			$filter = static fn() => $val;
			add_filter( 'pwforms_action_deadline_seconds', $filter );
			$observed = array();
			( new Action_Runner( $reg, null, $clock_fn ) )->run_all( array( array( 'type' => 'clock' ) ), $this->context() );
			remove_filter( 'pwforms_action_deadline_seconds', $filter );
			$this->assertSame( $expected, $observed[0] );
		}

		// Blocking deadline exhaustion sets blocking_error.
		$blocker_now = 0.0;
		$d_blocker   = new class( $blocker_now ) extends Action_Type {
			public function __construct( private float &$now ) {}
			public function is_blocking(): bool { return true; }
			public function type(): string { return 'deadline-blocker'; }
			public function sanitize( array $config ): array { $this->now = 2.0; return array( 'type' => 'deadline-blocker' ); }
			public function run( array $config, Action_Context $context ): Action_Result { return Action_Result::ok(); }
		};
		$this->track_filter( 'pwforms_action_deadline_seconds', static fn(): float => 1.0 );
		$b_res = ( new Action_Runner( $this->action_registry( array( $d_blocker ) ), null, static function () use ( &$blocker_now ): float { return $blocker_now; } ) )->run_all(
			array( array( 'type' => 'deadline-blocker' ) ),
			$this->context()
		);
		$this->assertSame( 'action_deadline_exceeded', $b_res->all()[0]['result']->code );
		$this->assertInstanceOf( WP_Error::class, $b_res->blocking_error() );
	}

	private function pipeline_fixture(): Action_Type {
		return $this->configurable_action(
			'fixture-ai',
			array(
				'label'    => 'Fixture AI',
				'defaults' => array( 'prompt' => '%Message%', 'outputField' => 'Sentiment', 'result' => 'positive' ),
				'controls' => array(
					array( 'key' => 'prompt', 'type' => 'textarea', 'label' => 'Prompt', 'placeholders' => true ),
					array( 'key' => 'outputField', 'type' => 'output_name', 'label' => 'Output field' ),
				),
				'outputs'  => array( 'result' => array( 'nameSetting' => 'outputField', 'type' => 'string', 'maxLength' => 100 ) ),
			),
			static fn( array $c ): array => $c,
			static fn( array $c, Action_Context $ctx ): Action_Result => Action_Result::ok(
				array( 'prompt' => $ctx->resolve_placeholders( (string) ( $c['prompt'] ?? '' ) ) ),
				array( 'result' => $c['result'] ?? 'positive', 'undeclared' => 'ignored' )
			)
		);
	}

	/** @param array<string, mixed> $definition */
	private function configurable_action( string $type, array $definition, callable $sanitize, callable $run ): Action_Type {
		return new class( $type, $definition, $sanitize, $run ) extends Action_Type {
			private Closure $san;
			private Closure $fn;
			/** @param array<string, mixed> $definition */
			public function __construct( private string $type, private array $definition, callable $sanitize, callable $run ) {
				$this->san = Closure::fromCallable( $sanitize );
				$this->fn  = Closure::fromCallable( $run );
			}
			public function type(): string { return $this->type; }
			public function definition(): array { return $this->definition; }
			public function sanitize( array $config ): array { return ( $this->san )( $config ); }
			public function run( array $config, Action_Context $context ): Action_Result { return ( $this->fn )( $config, $context ); }
		};
	}
}
