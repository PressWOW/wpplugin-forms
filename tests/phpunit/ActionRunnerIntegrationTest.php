<?php
/**
 * Action_Runner / Email_Action integration tests.
 *
 * Proves multiple email actions both fire with correct to/subject (incl. a
 * `%Email%`-resolved recipient), unknown types fail without blocking others,
 * unresolvable recipients fail, and pwforms_action_run fires per action.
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

final class ActionRunnerIntegrationTest extends WP_UnitTestCase {

	/**
	 * Captured wp_mail args.
	 *
	 * @var array<int, array{to: mixed, subject: string, message: string}>
	 */
	private array $mails = array();

	public function set_up(): void {
		parent::set_up();

		$this->mails = array();
		add_filter(
			'pre_wp_mail',
			function ( $short_circuit, array $atts ) {
				$this->mails[] = array(
					'to'      => $atts['to'],
					'subject' => (string) $atts['subject'],
					'message' => (string) $atts['message'],
				);
				return true;
			},
			10,
			2
		);
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_wp_mail' );
		remove_all_filters( 'pre_http_request' );
		remove_all_actions( 'pwforms_action_run' );
		remove_all_filters( 'pwforms_action_types' );
		remove_all_filters( 'pwforms_action_deadline_seconds' );

		parent::tear_down();
	}

	private function runner(): Action_Runner {
		return new Action_Runner( array( new Email_Action( new Email_Service() ), $this->webhook() ) );
	}

	private function webhook(): Webhook_Action {
		return new Webhook_Action(
			static function ( string $host ): array {
				unset( $host );
				return array( '93.184.216.34', '2606:4700:4700::1111' );
			}
		);
	}

	private function context(): Action_Context {
		return new Action_Context(
			0,
			0,
			array( 'name' => 'Ada', 'email' => 'ada@example.org' ),
			array( 'name' => 'Name', 'email' => 'Email' ),
			'https://example.org/contact/'
		);
	}

	public function test_two_email_actions_both_fire_with_correct_recipients(): void {
		$actions = array(
			array( 'type' => 'email', 'to' => 'admin@example.org', 'subject' => 'Admin copy' ),
			array( 'type' => 'email', 'to' => '%Email%', 'subject' => 'Thanks %Name%' ),
		);

		$run_events = array();
		add_action(
			'pwforms_action_run',
			static function ( string $type, array $config, $result ) use ( &$run_events ): void {
				$run_events[] = array( 'type' => $type, 'success' => $result->success );
			},
			10,
			3
		);

		$results = $this->runner()->run_all( $actions, $this->context() );

		// Both emails captured.
		$this->assertCount( 2, $this->mails );
		$recipients = array_map( static fn( array $m ) => $m['to'], $this->mails );
		$this->assertContains( array( 'admin@example.org' ), $recipients );
		$this->assertContains( array( 'ada@example.org' ), $recipients );

		// Subject placeholder resolved on the second.
		$subjects = array_map( static fn( array $m ) => $m['subject'], $this->mails );
		$this->assertContains( 'Admin copy', $subjects );
		$this->assertContains( 'Thanks Ada', $subjects );

		// Both results ok; hook fired once per action.
		$entries = $results->all();
		$this->assertCount( 2, $entries );
		$this->assertTrue( $entries[0]['result']->success );
		$this->assertTrue( $entries[1]['result']->success );
		$this->assertSame(
			array(
				array( 'type' => 'email', 'success' => true ),
				array( 'type' => 'email', 'success' => true ),
			),
			$run_events
		);
	}

	public function test_envelope_email_and_webhook_execute_nested_settings(): void {
		$requests = array();
		add_filter(
			'pre_http_request',
			static function ( $preempt, $args, $url ) use ( &$requests ) {
				$requests[] = (string) $url;

				return array(
					'headers'  => array(),
					'body'     => '',
					'response' => array(
						'code'    => 200,
						'message' => '',
					),
					'cookies'  => array(),
					'filename' => '',
				);
			},
			10,
			3
		);

		$results = $this->runner()->run_all(
			array(
				array(
					'id'       => 'd0e96f3f-d72c-4218-bc60-93dc5459ac78',
					'type'     => 'email',
					'settings' => array(
						'to'      => '%Email%',
						'subject' => 'Envelope for %Name%',
					),
				),
				array(
					'id'       => '73731a5d-a266-4a57-bd49-aa62f294100f',
					'type'     => 'webhook',
					'settings' => array(
						'url' => 'https://hooks.example.org/?email=%Email%',
					),
				),
			),
			$this->context()
		);

		$this->assertCount( 1, $this->mails );
		$this->assertSame( array( 'ada@example.org' ), $this->mails[0]['to'] );
		$this->assertSame( 'Envelope for Ada', $this->mails[0]['subject'] );
		$this->assertSame( array( 'https://hooks.example.org/?email=ada%40example.org' ), $requests );
		$this->assertTrue( $results->all()[0]['result']->success );
		$this->assertTrue( $results->all()[1]['result']->success );
		$stored = $results->to_storage();
		$this->assertSame( 'Email', $stored[0]['label'] );
		$this->assertSame(
			array(
				'recipients' => array( 'ada@example.org' ),
				'subject'    => 'Envelope for Ada',
			),
			$stored[0]['meta']
		);
		$this->assertSame( 'Webhook', $stored[1]['label'] );
		$this->assertSame( 'GET', $stored[1]['meta']['method'] );
		$this->assertSame( 'https://hooks.example.org/?email=ada%40example.org', $stored[1]['meta']['url'] );
		$this->assertSame( 200, $stored[1]['meta']['status'] );
		$this->assertArrayNotHasKey( 'headers', $stored[1]['meta'] );
		$this->assertArrayNotHasKey( 'body', $stored[1]['meta'] );
	}

	public function test_submission_details_resolve_for_actions_but_stay_out_of_webhook_json_fields(): void {
		update_option( 'date_format', 'j F Y' );
		update_option( 'time_format', 'H:i' );
		$request = array();
		add_filter(
			'pre_http_request',
			static function ( $preempt, array $args, string $url ) use ( &$request ): array {
				$request = array(
					'url'  => $url,
					'args' => $args,
				);
				return array(
					'headers'  => array(),
					'body'     => '',
					'response' => array( 'code' => 200, 'message' => '' ),
					'cookies'  => array(),
					'filename' => '',
				);
			},
			10,
			3
		);
		$details = new Submission_Details( 'https://example.org/form/', '2026-07-18 14:35:00' );
		$context = new Action_Context(
			0,
			0,
			array( 'name' => 'Ada' ),
			array( 'name' => 'Name' ),
			$details->source_url,
			$details
		);

		$results = $this->runner()->run_all(
			array(
				array(
					'type'     => 'webhook',
					'settings' => array(
						'method'   => 'POST',
						'url'      => 'https://hooks.example.org/%Submission Date%/(=%Submission Time%)',
						'bodyMode' => 'json',
					),
				),
			),
			$context
		);

		$this->assertTrue( $results->all()[0]['result']->success );
		$this->assertSame( 'https://hooks.example.org/18%20July%202026/14%3A35', $request['url'] );
		$this->assertSame( array( 'name' => 'Ada' ), json_decode( (string) $request['args']['body'], true ) );
		$this->assertSame( array( 'name' ), array_keys( $results->final_fields()->payload() ) );
	}

	public function test_webhook_failures_keep_method_and_url_without_request_secrets(): void {
		add_filter(
			'pre_http_request',
			static fn() => new WP_Error( 'transport_failed', 'Connection failed.' )
		);
		$transport = $this->runner()->run_all(
			array(
				array(
					'type'     => 'webhook',
					'settings' => array(
						'method'  => 'PATCH',
						'url'     => 'https://hooks.example.org/fail',
						'headers' => array( array( 'key' => 'Authorization', 'value' => 'secret' ) ),
						'bodyMode' => 'raw',
						'body'     => 'secret body',
					),
				),
			),
			$this->context()
		)->to_storage()[0];

		$this->assertSame( 'webhook_request_failed', $transport['code'] );
		$this->assertSame( array( 'method' => 'PATCH', 'url' => 'https://hooks.example.org/fail' ), $transport['meta'] );

		remove_all_filters( 'pre_http_request' );
		add_filter(
			'pre_http_request',
			static fn(): array => array(
				'headers'  => array(),
				'body'     => '',
				'response' => array( 'code' => 503, 'message' => 'Unavailable' ),
				'cookies'  => array(),
				'filename' => '',
			)
		);
		$http = $this->runner()->run_all(
			array( array( 'type' => 'webhook', 'settings' => array( 'method' => 'DELETE', 'url' => 'https://hooks.example.org/http' ) ) ),
			$this->context()
		)->to_storage()[0];

		$this->assertSame( 'webhook_http_error', $http['code'] );
		$this->assertSame( array( 'method' => 'DELETE', 'url' => 'https://hooks.example.org/http', 'status' => 503 ), $http['meta'] );
		$this->assertArrayNotHasKey( 'headers', $http['meta'] );
		$this->assertArrayNotHasKey( 'body', $http['meta'] );
	}

	public function test_shared_registry_filters_once_and_runner_uses_frozen_handler(): void {
		$filter_calls = 0;
		$handler      = new class() extends Action_Type {
			public int $runs = 0;

			public function type(): string {
				return 'shared-noop';
			}

			public function sanitize( array $config ): array {
				return array(
					'type'  => 'shared-noop',
					'value' => sanitize_text_field( (string) ( $config['value'] ?? '' ) ),
				);
			}

			public function run( array $config, Action_Context $context ): Action_Result {
				++$this->runs;

				return Action_Result::ok( array( 'value' => $config['value'] ?? '' ) );
			}
		};

		add_filter(
			'pwforms_action_types',
			static function ( array $types ) use ( &$filter_calls, $handler ): array {
				++$filter_calls;
				$types['shared-noop'] = $handler;

				return $types;
			}
		);

		$registry = new Action_Type_Registry( array() );
		$registry->freeze();
		$resolver = new Action_Resolver( $registry );
		$runner   = new Action_Runner( $registry );
		$actions  = $resolver->sanitize(
			array(
				array(
					'type'  => 'shared-noop',
					'value' => 'same handler',
				),
			)
		);

		$results = $runner->run_all( $actions, $this->context() );

		$this->assertSame( 1, $filter_calls );
		$this->assertSame( $handler, $registry->get( 'shared-noop' ) );
		$this->assertSame( 1, $handler->runs );
		$this->assertTrue( $results->all()[0]['result']->success );
		$this->assertSame( 'same handler', $results->all()[0]['result']->meta['value'] );
	}

	public function test_injected_registry_is_not_frozen_early_and_throwing_filter_falls_back(): void {
		$filter_calls = 0;
		add_filter(
			'pwforms_action_types',
			static function () use ( &$filter_calls ): array {
				++$filter_calls;

				throw new RuntimeException( 'Registration failed.' );
			}
		);

		$registry = new Action_Type_Registry( array( new Email_Action( new Email_Service() ) ) );
		$runner   = new Action_Runner( $registry );

		$this->assertSame( 0, $filter_calls, 'Runner construction must not freeze an injected production registry.' );
		$registry->freeze();
		$this->assertSame( 1, $filter_calls );

		$results = $runner->run_all(
			array(
				array(
					'type' => 'email',
					'to'   => 'fallback@example.org',
				),
			),
			$this->context()
		);

		$this->assertTrue( $results->all()[0]['result']->success );
		$this->assertSame( array( 'fallback@example.org' ), $this->mails[0]['to'] );
	}

	public function test_unknown_type_is_skipped_but_other_actions_still_run(): void {
		$actions = array(
			array( 'type' => 'mystery' ),
			array( 'type' => 'email', 'to' => 'admin@example.org' ),
		);

		$results = $this->runner()->run_all( $actions, $this->context() );
		$entries = $results->all();
		$unknown = array_values( array_filter( $entries, static fn( array $entry ): bool => 'mystery' === $entry['type'] ) )[0];
		$email   = array_values( array_filter( $entries, static fn( array $entry ): bool => 'email' === $entry['type'] ) )[0];

		$this->assertCount( 2, $entries );
		$this->assertFalse( $unknown['result']->success );
		$this->assertSame( 'skipped', $unknown['result']->status );
		$this->assertSame( 'action_type_unavailable', $unknown['result']->code );
		$this->assertTrue( $email['result']->success );
		$this->assertCount( 1, $this->mails, 'The email action still fired.' );
	}

	public function test_email_action_with_unresolvable_recipient_fails_preflight_without_mail(): void {
		$actions = array(
			array( 'type' => 'email', 'to' => '%Nonexistent%', 'subject' => 'X' ),
		);

		$results = $this->runner()->run_all( $actions, $this->context() );

		$this->assertSame( array(), $results->all() );
		$this->assertInstanceOf( WP_Error::class, $results->blocking_error() );
		$this->assertCount( 0, $this->mails, 'No mail when the recipient is unresolvable.' );
	}

	public function test_email_sanitize_preserves_hex_leading_placeholders_through_delivery(): void {
		$context = new Action_Context(
			0,
			0,
			array(
				'ada'  => 'hex@example.org',
				'dad'  => 'Subject',
				'face' => 'Value',
			),
			array(
				'ada'  => 'Ada',
				'dad'  => 'Dad',
				'face' => 'face',
			),
			'https://example.org/'
		);
		$action  = new Email_Action( new Email_Service() );
		$config  = $action->sanitize(
			array(
				'to'      => '%Ada%',
				'subject' => '%Dad%%20%face%',
			)
		);

		$this->assertSame( '%Ada%', $config['to'] );
		$this->assertSame( '%Dad%%20%face%', $config['subject'] );

		$result = $action->run( $config, $context );

		$this->assertTrue( $result->success );
		$this->assertSame( array( 'hex@example.org' ), $this->mails[0]['to'] );
		$this->assertSame( 'Subject%20Value', $this->mails[0]['subject'] );
	}

	public function test_to_storage_serializes_each_result(): void {
		$results = $this->runner()->run_all(
			array(
				array( 'type' => 'email', 'to' => 'a@example.org' ),
				array( 'type' => 'mystery' ),
			),
			$this->context()
		);

		$storage = $results->to_storage();
		$this->assertCount( 2, $storage );
		$this->assertSame( 'email', $storage[0]['type'] );
		$this->assertSame( 'Email', $storage[0]['label'] );
		$this->assertTrue( $storage[0]['success'] );
		$this->assertSame( 'mystery', $storage[1]['type'] );
		$this->assertSame( 'mystery', $storage[1]['label'] );
		$this->assertFalse( $storage[1]['success'] );
		$this->assertSame( 'skipped', $storage[1]['status'] );
		$this->assertSame( 'action_type_unavailable', $storage[1]['code'] );
		$this->assertStringStartsWith( 'legacy-', $storage[0]['id'] );
		$this->assertStringStartsWith( 'legacy-', $storage[1]['id'] );
	}

	public function test_storage_label_falls_back_to_type_when_registered_label_sanitizes_empty(): void {
		$handler = $this->configurable_action(
			'markup-label',
			array(
				'label'    => '<b></b>',
				'controls' => array(),
				'outputs'  => array(),
			),
			static fn( array $config ): array => array( 'type' => 'markup-label' ),
			static fn(): Action_Result => Action_Result::ok()
		);
		$registry = new Action_Type_Registry( array( $handler ) );
		$registry->freeze();

		$stored = ( new Action_Runner( $registry ) )->run_all(
			array( array( 'type' => 'markup-label' ) ),
			$this->context()
		)->to_storage()[0];

		$this->assertSame( 'markup-label', $stored['label'] );
	}

	public function test_webhook_early_results_always_include_normalized_method_and_safe_url_when_resolved(): void {
		$action = $this->webhook();
		$cases  = array(
			'authority' => $action->run(
				array( 'method' => 'patch', 'url' => 'https://%Name%.example.org/hook' ),
				$this->context()
			),
			'template'  => $action->run(
				array( 'method' => 'invalid', 'url' => 'https://hooks.example.org/(=%Missing%)' ),
				$this->context()
			),
			'invalid URL' => $action->run(
				array( 'method' => 'DELETE', 'url' => '%Unknown%' ),
				$this->context()
			),
			'private destination' => $action->run(
				array( 'method' => 'POST', 'url' => 'http://127.0.0.1/private' ),
				$this->context()
			),
			'deadline' => $action->run(
				array( 'method' => 'PUT', 'url' => 'https://hooks.example.org/deadline' ),
				$this->context()->with_deadline( 0.0, static fn(): float => 1.0 )
			),
			'header' => $action->run(
				array(
					'method'  => 'PATCH',
					'url'     => 'https://hooks.example.org/header',
					'headers' => array( array( 'key' => 'X-Value', 'value' => '(=%Missing%)' ) ),
				),
				$this->context()
			),
		);

		$this->assertSame( array( 'method' => 'PATCH' ), $cases['authority']->meta );
		$this->assertSame( array( 'method' => 'GET' ), $cases['template']->meta );
		$this->assertSame( array( 'method' => 'DELETE' ), $cases['invalid URL']->meta );
		$this->assertSame( array( 'method' => 'POST', 'url' => 'http://127.0.0.1/private' ), $cases['private destination']->meta );
		$this->assertSame( array( 'method' => 'PUT', 'url' => 'https://hooks.example.org/deadline' ), $cases['deadline']->meta );
		$this->assertSame( array( 'method' => 'PATCH', 'url' => 'https://hooks.example.org/header' ), $cases['header']->meta );
		foreach ( $cases as $result ) {
			$this->assertArrayNotHasKey( 'headers', $result->meta );
			$this->assertArrayNotHasKey( 'body', $result->meta );
		}
	}

	public function test_custom_action_type_registers_via_filter(): void {
		add_filter(
			'pwforms_action_types',
			static function ( array $types ): array {
				$types['noop'] = new class() extends \PressWOW\Forms\Services\Actions\Action_Type {
					public function type(): string {
						return 'noop';
					}
					public function sanitize( array $config ): array {
						return array( 'type' => 'noop' );
					}
					public function run( array $config, Action_Context $context ): \PressWOW\Forms\Services\Actions\Action_Result {
						return \PressWOW\Forms\Services\Actions\Action_Result::ok(
							array( 'ran' => true ),
							array( 'result' => 'raw provider output' )
						);
					}
				};
				return $types;
			}
		);

		$results = ( new Action_Runner() )->run_all( array( array( 'type' => 'noop' ) ), $this->context() );
		$entry   = $results->all()[0];

		$this->assertTrue( $entry['result']->success );
		$this->assertSame( array( 'ran' => true ), $entry['result']->meta );
		$this->assertSame( array(), $entry['result']->outputs );
		$this->assertSame( array(), $results->to_storage()[0]['outputs'] );
	}

	public function test_configurable_outputs_flow_to_later_actions_email_webhook_and_storage(): void {
		$fixture  = $this->pipeline_fixture();
		$registry = new Action_Type_Registry(
			array(
				$fixture,
				new Email_Action( new Email_Service() ),
				$this->webhook(),
			)
		);
		$registry->freeze();

		$requests = array();
		add_filter(
			'pre_http_request',
			static function ( $preempt, $args, $url ) use ( &$requests ) {
				$requests[] = (string) $url;

				return array(
					'headers'  => array(),
					'body'     => '',
					'response' => array( 'code' => 200, 'message' => '' ),
					'cookies'  => array(),
					'filename' => '',
				);
			},
			10,
			3
		);

		$events = array();
		add_action(
			'pwforms_action_run',
			static function ( string $type, array $config, Action_Result $result, Action_Context $context ) use ( &$events ): void {
				$events[] = array(
					'type'    => $type,
					'config'  => $config,
					'result'  => $result,
					'payload' => $context->payload,
				);
			},
			10,
			4
		);

		$actions = array(
			array(
				'id'       => '3ed5c2e5-20f1-45bf-8e92-9a9252ebdc5d',
				'type'     => 'fixture-ai',
				'settings' => array(
					'prompt'      => '%Name%||',
					'outputField' => 'Sentiment',
					'result'      => 'positive',
				),
			),
			array(
				'id'       => 'a98050c0-4cc0-4786-aa70-ce4e15c0846c',
				'type'     => 'fixture-ai',
				'settings' => array(
					'prompt'      => '%Sentiment%',
					'outputField' => 'Future',
					'result'      => 'ready',
				),
			),
			array(
				'id'       => '33c8b381-d826-46d8-9cbc-c279907ee7a1',
				'type'     => 'email',
				'settings' => array( 'to' => 'admin@example.org', 'subject' => '(=toUpper(%Sentiment%))/%Future%' ),
			),
			array(
				'id'       => 'b75c85b9-a5b1-44ef-b118-03de54c91e5a',
				'type'     => 'webhook',
				'settings' => array( 'url' => 'https://hooks.example.org/%Sentiment%/%Future%' ),
			),
		);

		$results = ( new Action_Runner( $registry ) )->run_all( $actions, $this->context() );
		$entries = $results->all();
		$stored  = $results->to_storage();

		$this->assertSame( 'Ada||', $entries[0]['result']->meta['prompt'] );
		$this->assertSame( 'positive', $entries[1]['result']->meta['prompt'] );
		$this->assertSame( 'POSITIVE/ready', $this->mails[0]['subject'] );
		$this->assertStringContainsString( 'Sentiment', $this->mails[0]['message'] );
		$this->assertStringContainsString( 'positive', $this->mails[0]['message'] );
		$this->assertSame( array( 'https://hooks.example.org/positive/ready' ), $requests );
		$this->assertSame( array( 'name', 'email' ), array_keys( $events[0]['payload'] ) );
		$this->assertSame( 'positive', $events[1]['payload']['sentiment'] );
		$this->assertArrayNotHasKey( 'future', $events[1]['payload'] );
		$this->assertSame( 'positive', $events[2]['payload']['sentiment'] );
		$this->assertSame( 'ready', $events[2]['payload']['future'] );
		$this->assertSame( 'fixture-ai', $events[0]['config']['type'] );
		$this->assertSame( 'Classify %Message%', $events[0]['config']['unusedDefault'] );
		$this->assertSame( 'positive', $results->final_fields()->payload()['sentiment'] );
		$this->assertSame( 'ready', $results->final_fields()->payload()['future'] );
		$this->assertSame( $actions[0]['id'], $entries[0]['id'] );
		$this->assertSame( $actions[0]['id'], $stored[0]['id'] );
		$this->assertSame( 'success', $stored[0]['status'] );
		$this->assertSame( array( 'result' ), array_column( $stored[0]['outputs'], 'slot' ) );
		$this->assertSame( 'positive', $stored[0]['outputs'][0]['value'] );
		$this->assertSame( $stored[0]['outputs'], $entries[0]['result']->outputs );
		$this->assertNotContains( 'undeclared', array_column( $stored[0]['outputs'], 'slot' ) );
		$this->assertSame( $stored[0]['outputs'], $events[0]['result']->outputs );
	}

	public function test_runner_output_does_not_replace_submitted_key_or_label(): void {
		$fixture  = $this->pipeline_fixture();
		$registry = new Action_Type_Registry( array( $fixture ) );
		$registry->freeze();
		$context = new Action_Context(
			0,
			0,
			array( 'name' => 'Ada', 'sentiment-code' => 'old' ),
			array( 'name' => 'Name', 'sentiment-code' => ' sentiment ' ),
			'https://example.org/contact/'
		);

		$results = ( new Action_Runner( $registry ) )->run_all(
			array(
				array( 'type' => 'fixture-ai', 'settings' => array( 'outputField' => 'Name', 'result' => 'Grace' ) ),
				array( 'type' => 'fixture-ai', 'settings' => array( 'outputField' => 'SENTIMENT', 'result' => 'positive' ) ),
			),
			$context
		);

		$this->assertSame(
			array( 'name' => 'Ada', 'sentiment-code' => 'old' ),
			$results->final_fields()->payload()
		);
		$this->assertSame( array( 'name', 'sentiment-code' ), array_keys( $results->final_fields()->payload() ) );
		$this->assertSame( ' sentiment ', $results->final_fields()->labels()['sentiment-code'] );
	}

	public function test_output_types_limits_names_and_definition_order_are_enforced(): void {
		$definition = array(
			'label'    => 'Typed fixture',
			'defaults' => array(),
			'controls' => array(),
			'outputs'  => array(),
		);
		$outputs    = array(
			'text'    => array( 'nameSetting' => 'textName', 'type' => 'string', 'maxLength' => 12 ),
			'number'  => array( 'nameSetting' => 'numberName', 'type' => 'number', 'min' => 1, 'max' => 10 ),
			'boolean' => array( 'nameSetting' => 'booleanName', 'type' => 'boolean' ),
			'strings' => array( 'nameSetting' => 'stringsName', 'type' => 'list<string>', 'maxItems' => 3, 'itemMaxLength' => 8 ),
			'numbers' => array( 'nameSetting' => 'numbersName', 'type' => 'list<number>', 'maxItems' => 3, 'itemMin' => 0, 'itemMax' => 5 ),
			'flags'   => array( 'nameSetting' => 'flagsName', 'type' => 'list<boolean>', 'maxItems' => 3 ),
			'first'   => array( 'nameSetting' => 'firstName', 'type' => 'string' ),
			'second'  => array( 'nameSetting' => 'secondName', 'type' => 'string' ),
		);
		foreach ( $outputs as $output ) {
			$definition['controls'][] = array(
				'key'   => $output['nameSetting'],
				'type'  => 'output_name',
				'label' => $output['nameSetting'],
			);
		}
		$definition['outputs'] = $outputs;

		$handler = $this->configurable_action(
			'typed-fixture',
			$definition,
			static function ( array $config ): array {
				return $config;
			},
			static function ( array $config, Action_Context $context ): Action_Result {
				unset( $context );

				return Action_Result::ok( array(), $config['raw'] ?? array() );
			}
		);
		$registry = new Action_Type_Registry( array( $handler ) );
		$registry->freeze();

		$long_name = str_repeat( 'Ä', 201 );
		$settings  = array(
			'textName'    => $long_name,
			'numberName'  => 'Score',
			'booleanName' => 'Enabled',
			'stringsName' => 'Tags',
			'numbersName' => 'Values',
			'flagsName'   => 'Flags',
			'firstName'   => 'Duplicate',
			'secondName'  => 'Duplicate',
			'raw'         => array(
				'text'       => '<b>clean</b>',
				'number'     => 2.5,
				'boolean'    => false,
				'strings'    => array( 'one', '<i>two</i>' ),
				'numbers'    => array( 0, 2.5, 5 ),
				'flags'      => array( true, false ),
				'first'      => 'first',
				'second'     => 'second',
				'undeclared' => new stdClass(),
			),
		);
		$results   = ( new Action_Runner( $registry ) )->run_all(
			array( array( 'type' => 'typed-fixture', 'settings' => $settings ) ),
			$this->context()
		);
		$records   = $results->to_storage()[0]['outputs'];
		$payload   = $results->final_fields()->payload();

		$this->assertSame( array_keys( $outputs ), array_column( $records, 'slot' ) );
		$this->assertSame( 200, mb_strlen( $records[0]['label'], 'UTF-8' ) );
		$this->assertSame( 'clean', $records[0]['value'] );
		$this->assertSame( 2.5, $payload['score'] );
		$this->assertFalse( $payload['enabled'] );
		$this->assertSame( array( 'one', 'two' ), $payload['tags'] );
		$this->assertSame( array( 0, 2.5, 5 ), $payload['values'] );
		$this->assertSame( array( true, false ), $payload['flags'] );
		$this->assertSame( 'second', $payload['duplicate'] );
		$this->assertSame( array( 'first', 'second' ), array_slice( array_column( $records, 'value' ), -2 ) );

		$invalid_settings = $settings;
		$invalid_settings['textName'] = '';
		$invalid_settings['raw']      = array(
			'text'    => str_repeat( 'x', 13 ),
			'number'  => INF,
			'boolean' => 1,
			'strings' => array( 'one', str_repeat( 'x', 9 ) ),
			'numbers' => array( 1, 6 ),
			'flags'   => array( true, 0 ),
			'first'   => array( 'nested' ),
		);
		$invalid = ( new Action_Runner( $registry ) )->run_all(
			array( array( 'type' => 'typed-fixture', 'settings' => $invalid_settings ) ),
			$this->context()
		);

		$this->assertSame( array(), $invalid->to_storage()[0]['outputs'] );
		$this->assertSame( $this->context()->payload, $invalid->final_fields()->payload() );
	}

	public function test_failures_skips_invalid_definitions_and_exceptions_continue(): void {
		$events = array();
		add_action(
			'pwforms_action_run',
			static function ( string $type, array $config, Action_Result $result ) use ( &$events ): void {
				$events[] = compact( 'type', 'config', 'result' );
			},
			10,
			3
		);
		$sanitize_throw = $this->configurable_action(
			'sanitize-throw',
			$this->single_output_definition(),
			static function (): array {
				throw new RuntimeException( 'Sanitizer exploded.' );
			},
			static fn(): Action_Result => Action_Result::ok()
		);
		$run_throw = $this->configurable_action(
			'run-throw',
			$this->single_output_definition(),
			static fn( array $config ): array => $config,
			static function (): Action_Result {
				throw new RuntimeException( 'Runner exploded.' );
			}
		);
		$invalid_definition = $this->configurable_action(
			'invalid-definition',
			array( 'label' => 'Invalid', 'controls' => array(), 'outputs' => array( 'bad' => array( 'type' => 'object' ) ) ),
			static fn( array $config ): array => $config,
			static fn(): Action_Result => Action_Result::ok( array( 'ran' => true ), array( 'result' => 'discarded' ) )
		);
		$after = new class() extends Action_Type {
			public int $runs = 0;
			public function type(): string { return 'after'; }
			public function sanitize( array $config ): array { return array( 'type' => 'after' ); }
			public function run( array $config, Action_Context $context ): Action_Result {
				++$this->runs;
				return Action_Result::ok( array(), array( 'raw' => 'discarded' ) );
			}
		};
		$registry = new Action_Type_Registry( array( $sanitize_throw, $run_throw, $invalid_definition, $after ) );
		$registry->freeze();

		$results = ( new Action_Runner( $registry ) )->run_all(
			array(
				array( 'type' => 'unavailable', 'settings' => array( 'kept' => '<b>yes</b>' ) ),
				array( 'type' => 'sanitize-throw', 'settings' => array( 'outputField' => 'One' ) ),
				array( 'type' => 'run-throw', 'settings' => array( 'outputField' => 'Two' ) ),
				array( 'type' => 'invalid-definition', 'settings' => array( 'outputField' => 'Three' ) ),
				array( 'type' => 'after' ),
			),
			$this->context()
		);
		$entries = $results->all();

		$this->assertSame( array( 'skipped', 'failed', 'failed', 'success', 'success' ), array_map( static fn( array $entry ): string => $entry['result']->status, $entries ) );
		$this->assertSame( 'action_type_unavailable', $entries[0]['result']->code );
		$this->assertSame( 'action_sanitize_exception', $entries[1]['result']->code );
		$this->assertSame( 'action_exception', $entries[2]['result']->code );
		$this->assertSame( array( 'ran' => true ), $entries[3]['result']->meta );
		$this->assertSame( array(), $results->to_storage()[3]['outputs'] );
		$this->assertSame( array(), $results->to_storage()[4]['outputs'] );
		$this->assertSame( 1, $after->runs );
		$this->assertCount( 5, $events );
		$this->assertSame( '<b>yes</b>', $events[0]['config']['kept'] );
		$this->assertSame( 'unavailable', $events[0]['config']['type'] );
		$this->assertSame( 'skipped', $events[0]['result']->status );
	}

	public function test_unsafe_direct_database_formula_fails_preflight_before_actions(): void {
		$unsafe  = "Subject: (=toUpper(%Name%))\0";
		$results = $this->runner()->run_all(
			array(
				array(
					'type'     => 'email',
					'settings' => array( 'to' => 'first@example.org', 'subject' => $unsafe ),
				),
				array(
					'type'     => 'email',
					'settings' => array( 'to' => 'second@example.org', 'subject' => 'Still runs' ),
				),
			),
			$this->context()
		);

		$this->assertSame( array(), $results->all() );
		$this->assertInstanceOf( WP_Error::class, $results->blocking_error() );
		$this->assertCount( 0, $this->mails );
	}

	public function test_static_missing_action_formula_reference_fails_preflight_before_actions(): void {
		$results = $this->runner()->run_all(
			array(
				array(
					'type'     => 'email',
					'settings' => array(
						'to'      => 'first@example.org',
						'subject' => 'Result: (=if(true, 7, %Missing%))',
					),
				),
				array(
					'type'     => 'email',
					'settings' => array( 'to' => 'second@example.org', 'subject' => 'Still runs' ),
				),
			),
			$this->context()
		);

		$this->assertSame( array(), $results->all() );
		$this->assertInstanceOf( WP_Error::class, $results->blocking_error() );
		$this->assertCount( 0, $this->mails );
	}

	public function test_third_party_control_without_formula_capability_cannot_bypass_normalization(): void {
		$handler = $this->configurable_action(
			'plain-third-party',
			array(
				'label'    => 'Plain third party',
				'controls' => array( array( 'key' => 'value', 'type' => 'textarea', 'label' => 'Value' ) ),
				'outputs'  => array(),
			),
			static fn( array $config ): array => $config,
			static fn( array $config ): Action_Result => Action_Result::ok( array( 'value' => $config['value'] ?? '' ) )
		);
		$registry = new Action_Type_Registry( array( $handler ) );
		$registry->freeze();
		$source  = '(=1)' . str_repeat( 'x', 20_100 );
		$results = ( new Action_Runner( $registry ) )->run_all(
			array( array( 'type' => 'plain-third-party', 'settings' => array( 'value' => $source ) ) ),
			$this->context()
		);

		$this->assertSame( 20_000, mb_strlen( $results->all()[0]['result']->meta['value'], 'UTF-8' ) );
	}

	public function test_active_sanitizers_run_exactly_once_and_first_throw_never_runs(): void {
		$counting = new class() extends Action_Type {
			public int $sanitize_calls = 0;
			public int $runs           = 0;
			public function type(): string { return 'counting'; }
			public function sanitize( array $config ): array {
				++$this->sanitize_calls;
				return array( 'type' => 'counting' );
			}
			public function run( array $config, Action_Context $context ): Action_Result {
				++$this->runs;
				return Action_Result::ok();
			}
		};
		$throw_first = new class() extends Action_Type {
			public int $sanitize_calls = 0;
			public int $runs           = 0;
			public function type(): string { return 'throw-first'; }
			public function sanitize( array $config ): array {
				++$this->sanitize_calls;
				if ( 1 === $this->sanitize_calls ) {
					throw new RuntimeException( 'First sanitizer call failed.' );
				}

				return array( 'type' => 'throw-first' );
			}
			public function run( array $config, Action_Context $context ): Action_Result {
				++$this->runs;
				return Action_Result::ok();
			}
		};
		$registry = new Action_Type_Registry( array( $counting, $throw_first ) );
		$registry->freeze();

		$results = ( new Action_Runner( $registry ) )->run_all(
			array( array( 'type' => 'counting' ), array( 'type' => 'throw-first' ) ),
			$this->context()
		);

		$this->assertSame( 1, $counting->sanitize_calls );
		$this->assertSame( 1, $counting->runs );
		$this->assertSame( 1, $throw_first->sanitize_calls );
		$this->assertSame( 0, $throw_first->runs );
		$this->assertSame( 'action_sanitize_exception', $results->all()[1]['result']->code );
	}

	public function test_requirements_gate_before_provider_lookup_sanitize_and_run_and_fire_hook(): void {
		$sanitize_calls = 0;
		$runs           = 0;
		$provider_saw_requirement = false;
		$handler = new class( $sanitize_calls, $runs, $provider_saw_requirement ) extends Action_Type {
			public function __construct( private int &$sanitize_calls, private int &$runs, private bool &$saw_requirement ) {}
			public function type(): string { return 'requirement-counting'; }
			public function sanitize( array $config ): array {
				++$this->sanitize_calls;
				$this->saw_requirement = $this->saw_requirement || array_key_exists( 'requirement', $config );
				return array( 'type' => 'requirement-counting' );
			}
			public function run( array $config, Action_Context $context ): Action_Result {
				++$this->runs;
				return Action_Result::ok();
			}
		};
		$registry = new Action_Type_Registry( array( $handler ) );
		$registry->freeze();
		$events = array();
		add_action(
			'pwforms_action_run',
			static function ( string $type, array $config, Action_Result $result ) use ( &$events ): void {
				$events[] = array( $type, $config, $result->code, $result->status );
			},
			10,
			3
		);

		$results = ( new Action_Runner( $registry ) )->run_all(
			array(
				array( 'type' => 'requirement-counting', 'requirement' => '', 'settings' => array() ),
				array( 'type' => 'requirement-counting', 'requirement' => '=true', 'settings' => array() ),
				array( 'type' => 'requirement-counting', 'requirement' => '=false', 'settings' => array() ),
				array( 'type' => 'requirement-counting', 'requirement' => '=1 +', 'settings' => array() ),
				array( 'type' => 'requirement-counting', 'requirement' => '=%Missing% == "yes"', 'settings' => array() ),
				array( 'type' => 'requirement-counting', 'requirement' => '=1', 'settings' => array() ),
				array( 'type' => 'requirement-counting', 'requirement' => '=today() == "2026-01-01"', 'settings' => array() ),
				array( 'type' => 'provider-unavailable', 'requirement' => '=false', 'settings' => array() ),
				array( 'type' => 'provider-unavailable', 'requirement' => '=true', 'settings' => array() ),
				array(
					'type'        => 'requirement-counting',
					'requirement' => '=true',
					'settings'    => array(),
				),
				array( 'type' => 'requirement-counting', 'requirement' => array( '=true' ), 'settings' => array() ),
				array( 'type' => 'requirement-counting', 'requirement' => "=true\0", 'settings' => array() ),
				array( 'type' => 'requirement-counting', 'requirement' => '=' . str_repeat( 'x', 4096 ), 'settings' => array() ),
				array( 'type' => 'requirement-counting', 'requirement' => "=\xC3", 'settings' => array() ),
			),
			$this->context()
		);
		$stored = $results->to_storage();

		$this->assertSame( 3, $sanitize_calls );
		$this->assertSame( 3, $runs );
		$this->assertFalse( $provider_saw_requirement );
		$this->assertSame(
			array(
				'',
				'',
				'action_requirement_false',
				'action_requirement_invalid',
				'action_requirement_invalid',
				'action_requirement_invalid',
				'action_requirement_invalid',
				'action_requirement_false',
				'action_type_unavailable',
				'',
				'action_requirement_invalid',
				'action_requirement_invalid',
				'action_requirement_invalid',
				'action_requirement_invalid',
			),
			array_column( $stored, 'code' )
		);
		$this->assertCount( 14, $events );
		$this->assertSame( 'skipped', $stored[2]['status'] );
		$this->assertSame( 'skipped', $stored[3]['status'] );
		$this->assertArrayNotHasKey( 'requirement', $events[2][1] );
	}

	public function test_requirement_can_use_unique_labels_and_outputs_from_earlier_successful_actions(): void {
		$after_runs = 0;
		$after = new class( $after_runs ) extends Action_Type {
			public function __construct( private int &$runs ) {}
			public function type(): string { return 'after-requirement'; }
			public function sanitize( array $config ): array { return array( 'type' => 'after-requirement' ); }
			public function run( array $config, Action_Context $context ): Action_Result {
				++$this->runs;
				return Action_Result::ok();
			}
		};
		$registry = new Action_Type_Registry( array( $this->pipeline_fixture(), $after ) );
		$registry->freeze();
		$results = ( new Action_Runner( $registry ) )->run_all(
			array(
				array(
					'type'     => 'fixture-ai',
					'settings' => array( 'outputField' => 'Sentiment', 'result' => 'positive' ),
				),
				array(
					'type'        => 'after-requirement',
					'requirement' => '=%Name% == "Ada" && %Sentiment% == "positive"',
					'settings'    => array(),
				),
			),
			$this->context()
		);

		$this->assertTrue( $results->all()[0]['result']->success );
		$this->assertTrue( $results->all()[1]['result']->success );
		$this->assertSame( 1, $after_runs );
	}

	public function test_resolved_form_actions_do_not_sanitize_before_runner_deadline_boundary(): void {
		$handler = new class() extends Action_Type {
			public int $sanitize_calls = 0;
			public int $runs           = 0;
			public function type(): string { return 'resolved-throw-first'; }
			public function sanitize( array $config ): array {
				++$this->sanitize_calls;
				if ( 1 === $this->sanitize_calls ) {
					throw new RuntimeException( 'First and only sanitizer call failed.' );
				}

				return array( 'type' => 'resolved-throw-first' );
			}
			public function run( array $config, Action_Context $context ): Action_Result {
				++$this->runs;
				return Action_Result::ok();
			}
		};
		$registry = new Action_Type_Registry( array( $handler ) );
		$registry->freeze();
		$resolver = new Action_Resolver( $registry );
		$form_id  = self::factory()->post->create();
		update_post_meta(
			$form_id,
			Meta_Keys::ACTIONS,
			array(
				array(
					'id'       => '33cd9f9e-80fb-419a-8378-c3559313f29c',
					'type'     => 'resolved-throw-first',
					'settings' => array( 'value' => 'structural' ),
				),
			)
		);

		$actions = $resolver->resolve_form_actions( $form_id );
		$this->assertSame( 0, $handler->sanitize_calls );

		$results = ( new Action_Runner( $registry ) )->run_all( $actions, $this->context() );

		$this->assertSame( 1, $handler->sanitize_calls );
		$this->assertSame( 0, $handler->runs );
		$this->assertSame( 'action_sanitize_exception', $results->all()[0]['result']->code );
	}

	public function test_throwing_action_run_hook_does_not_abort_later_actions_or_change_results(): void {
		$handler = new class() extends Action_Type {
			public int $runs = 0;
			public function type(): string { return 'hook-continuation'; }
			public function sanitize( array $config ): array { return array( 'type' => 'hook-continuation' ); }
			public function run( array $config, Action_Context $context ): Action_Result {
				++$this->runs;
				return Action_Result::ok( array( 'run' => $this->runs ) );
			}
		};
		$registry = new Action_Type_Registry( array( $handler ) );
		$registry->freeze();
		$hook_calls = 0;
		add_action(
			'pwforms_action_run',
			static function () use ( &$hook_calls ): void {
				++$hook_calls;
				if ( 1 === $hook_calls ) {
					throw new RuntimeException( 'Hook failed.' );
				}
			}
		);

		$results = ( new Action_Runner( $registry ) )->run_all(
			array( array( 'type' => 'hook-continuation' ), array( 'type' => 'hook-continuation' ) ),
			$this->context()
		);

		$this->assertSame( 2, $handler->runs );
		$this->assertSame( 2, $hook_calls );
		$this->assertCount( 2, $results->all() );
		$this->assertSame( array( 'success', 'success' ), array_map( static fn( array $entry ): string => $entry['result']->status, $results->all() ) );
		$this->assertSame( array( 1, 2 ), array_map( static fn( array $row ): int => $row['meta']['run'], $results->to_storage() ) );
	}

	public function test_failed_blocking_action_is_recorded_and_stops_later_actions(): void {
		$later_runs = 0;
		$blocker    = new class() extends Action_Type {
			public function is_blocking(): bool {
				return true;
			}
			public function type(): string { return 'blocking-fixture'; }
			public function sanitize( array $config ): array { return array( 'type' => $this->type() ); }
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::fail( 'fixture_blocked', 'Blocked safely.', array( 'field' => 'email' ) );
			}
			public function blocking_error( Action_Result $result ): WP_Error {
				return new WP_Error(
					'pwforms_validation_failed',
					'Please correct the highlighted fields.',
					array( 'status' => 400, 'field_errors' => array( 'email' => array( $result->message ) ) )
				);
			}
		};
		$later = new class( $later_runs ) extends Action_Type {
			public function __construct( private int &$runs ) {}
			public function type(): string { return 'later-fixture'; }
			public function sanitize( array $config ): array { return array( 'type' => $this->type() ); }
			public function run( array $config, Action_Context $context ): Action_Result {
				++$this->runs;
				return Action_Result::ok();
			}
		};

		$results = ( new Action_Runner( array( $blocker, $later ) ) )->run_all(
			array( array( 'type' => 'blocking-fixture' ), array( 'type' => 'later-fixture' ) ),
			$this->context()
		);

		$this->assertSame( 0, $later_runs );
		$this->assertCount( 1, $results->all() );
		$this->assertSame( 'fixture_blocked', $results->all()[0]['result']->code );
		$this->assertInstanceOf( WP_Error::class, $results->blocking_error() );
		$this->assertSame( array( 'Blocked safely.' ), $results->blocking_error()->get_error_data()['field_errors']['email'] );
	}

	public function test_later_blocker_runs_before_unrelated_irreversible_side_effect(): void {
		$events   = array();
		$ordinary = new class( $events ) extends Action_Type {
			public function __construct( private array &$events ) {}
			public function type(): string { return 'ordinary-side-effect'; }
			public function sanitize( array $config ): array { return array( 'type' => $this->type() ); }
			public function run( array $config, Action_Context $context ): Action_Result { $this->events[] = 'ordinary'; return Action_Result::ok(); }
		};
		$blocker = new class( $events ) extends Action_Type {
			public function is_blocking(): bool {
				return true;
			}
			public function __construct( private array &$events ) {}
			public function type(): string { return 'later-blocker'; }
			public function sanitize( array $config ): array { return array( 'type' => $this->type() ); }
			public function run( array $config, Action_Context $context ): Action_Result { $this->events[] = 'blocker'; return Action_Result::fail( 'blocked' ); }
			public function blocking_error( Action_Result $result ): WP_Error { return new WP_Error( 'pwforms_validation_failed' ); }
		};

		$results = ( new Action_Runner( array( $ordinary, $blocker ) ) )->run_all(
			array( array( 'type' => 'ordinary-side-effect' ), array( 'type' => 'later-blocker' ) ),
			$this->context()
		);

		$this->assertSame( array( 'blocker' ), $events );
		$this->assertCount( 1, $results->all() );
		$this->assertInstanceOf( WP_Error::class, $results->blocking_error() );
	}

	public function test_blocking_deadline_exhaustion_blocks_confirmation(): void {
		$now     = 0.0;
		$blocker = new class( $now ) extends Action_Type {
			public function is_blocking(): bool {
				return true;
			}
			public function __construct( private float &$now ) {}
			public function type(): string { return 'deadline-blocker'; }
			public function sanitize( array $config ): array { $this->now = 2.0; return array( 'type' => $this->type() ); }
			public function run( array $config, Action_Context $context ): Action_Result { return Action_Result::ok(); }
			public function blocking_error( Action_Result $result ): WP_Error { return new WP_Error( 'unused' ); }
		};
		add_filter( 'pwforms_action_deadline_seconds', static fn(): float => 1.0 );
		$runner  = new Action_Runner( array( $blocker ), static function () use ( &$now ): float { return $now; } );
		$results = $runner->run_all( array( array( 'type' => 'deadline-blocker' ) ), $this->context() );

		$this->assertSame( 'action_deadline_exceeded', $results->all()[0]['result']->code );
		$this->assertInstanceOf( WP_Error::class, $results->blocking_error() );
	}

	public function test_successful_blocker_and_ordinary_failure_allow_later_actions(): void {
		$later_runs = 0;
		$successful_blocker = new class() extends Action_Type {
			public function is_blocking(): bool {
				return true;
			}
			public function type(): string { return 'successful-blocker'; }
			public function sanitize( array $config ): array { return array( 'type' => $this->type() ); }
			public function run( array $config, Action_Context $context ): Action_Result { return Action_Result::ok(); }
			public function blocking_error( Action_Result $result ): WP_Error { return new WP_Error( 'unused' ); }
		};
		$ordinary_failure = new class() extends Action_Type {
			public function type(): string { return 'ordinary-failure'; }
			public function sanitize( array $config ): array { return array( 'type' => $this->type() ); }
			public function run( array $config, Action_Context $context ): Action_Result { return Action_Result::fail( 'ordinary_failed' ); }
		};
		$later = new class( $later_runs ) extends Action_Type {
			public function __construct( private int &$runs ) {}
			public function type(): string { return 'later-after-failure'; }
			public function sanitize( array $config ): array { return array( 'type' => $this->type() ); }
			public function run( array $config, Action_Context $context ): Action_Result { ++$this->runs; return Action_Result::ok(); }
		};

		$results = ( new Action_Runner( array( $successful_blocker, $ordinary_failure, $later ) ) )->run_all(
			array( array( 'type' => 'successful-blocker' ), array( 'type' => 'ordinary-failure' ), array( 'type' => 'later-after-failure' ) ),
			$this->context()
		);

		$this->assertSame( 1, $later_runs );
		$this->assertCount( 3, $results->all() );
		$this->assertNull( $results->blocking_error() );
	}

	public function test_expired_action_is_not_sanitized_and_hook_receives_structural_config(): void {
		$now     = 10.0;
		$advance = new class( $now ) extends Action_Type {
			public function __construct( private float &$now ) {}
			public function type(): string { return 'advance-clock'; }
			public function sanitize( array $config ): array { return array( 'type' => 'advance-clock' ); }
			public function run( array $config, Action_Context $context ): Action_Result {
				$this->now += 15.0;
				return Action_Result::ok();
			}
		};
		$sanitize_calls = 0;
		$runs           = 0;
		$expired = $this->configurable_action(
			'expired-fixture',
			array(
				'label'    => 'Expired fixture',
				'defaults' => array( 'addedDefault' => 'must not appear' ),
				'controls' => array(),
			),
			static function ( array $config ) use ( &$sanitize_calls ): array {
				++$sanitize_calls;
				return array( 'type' => 'expired-fixture', 'value' => strtoupper( (string) ( $config['value'] ?? '' ) ) );
			},
			static function () use ( &$runs ): Action_Result {
				++$runs;
				return Action_Result::ok();
			}
		);
		$registry = new Action_Type_Registry( array( $advance, $expired ) );
		$registry->freeze();
		$event = array();
		add_action(
			'pwforms_action_run',
			static function ( string $type, array $config, Action_Result $result ) use ( &$event ): void {
				if ( 'expired-fixture' === $type ) {
					$event = compact( 'config', 'result' );
				}
			},
			10,
			3
		);

		$results = ( new Action_Runner( $registry, static function () use ( &$now ): float { return $now; } ) )->run_all(
			array(
				array( 'type' => 'advance-clock' ),
				array(
					'type'        => 'expired-fixture',
					'requirement' => '=false',
					'settings'    => array( 'value' => '<b>raw</b>' ),
				),
			),
			$this->context()
		);

		$this->assertSame( 0, $sanitize_calls );
		$this->assertSame( 0, $runs );
		$this->assertSame( 'action_deadline_exceeded', $results->all()[1]['result']->code );
		$this->assertSame( array( 'value' => '<b>raw</b>', 'type' => 'expired-fixture' ), $event['config'] );
		$this->assertSame( 'skipped', $event['result']->status );
	}

	public function test_handler_context_mutation_does_not_change_hook_snapshot(): void {
		$handler_context = null;
		$hook_context    = null;
		$handler = new class( $handler_context ) extends Action_Type {
			public function __construct( private ?Action_Context &$seen ) {}
			public function type(): string { return 'mutate-context'; }
			public function sanitize( array $config ): array { return array( 'type' => 'mutate-context' ); }
			public function run( array $config, Action_Context $context ): Action_Result {
				$this->seen              = $context;
				$context->payload['name'] = 'Mutated';
				$context->labels['name']  = 'Mutated label';
				return Action_Result::ok();
			}
		};
		$registry = new Action_Type_Registry( array( $handler ) );
		$registry->freeze();
		add_action(
			'pwforms_action_run',
			static function ( string $type, array $config, Action_Result $result, Action_Context $context ) use ( &$hook_context ): void {
				$hook_context = $context;
			},
			10,
			4
		);

		( new Action_Runner( $registry ) )->run_all( array( array( 'type' => 'mutate-context' ) ), $this->context() );

		$this->assertInstanceOf( Action_Context::class, $handler_context );
		$this->assertInstanceOf( Action_Context::class, $hook_context );
		$this->assertNotSame( $handler_context, $hook_context );
		$this->assertSame( 'Mutated', $handler_context->payload['name'] );
		$this->assertSame( 'Ada', $hook_context->payload['name'] );
		$this->assertSame( 'Name', $hook_context->labels['name'] );
	}

	public function test_total_deadline_defaults_clamps_falls_back_and_skips_later_actions(): void {
		$now      = 100.0;
		$observed = array();
		$handler  = new class( $now, $observed ) extends Action_Type {
			/** @param array<int, float> $observed */
			public function __construct( private float &$now, private array &$observed ) {}
			public function type(): string { return 'clock'; }
			public function sanitize( array $config ): array { return array( 'type' => 'clock', 'advance' => (float) ( $config['advance'] ?? 0 ) ); }
			public function run( array $config, Action_Context $context ): Action_Result {
				$this->observed[] = $context->remaining_time();
				$this->now       += $config['advance'];
				return Action_Result::ok();
			}
		};
		$registry = new Action_Type_Registry( array( $handler ) );
		$registry->freeze();
		$clock = static function () use ( &$now ): float { return $now; };

		$results = ( new Action_Runner( $registry, $clock ) )->run_all(
			array( array( 'type' => 'clock', 'advance' => 15 ), array( 'type' => 'clock' ) ),
			$this->context()
		);
		$this->assertSame( 15.0, $observed[0] );
		$this->assertSame( 'success', $results->all()[0]['result']->status );
		$this->assertSame( 'skipped', $results->all()[1]['result']->status );
		$this->assertSame( 'action_deadline_exceeded', $results->all()[1]['result']->code );

		$cases = array(
			'high clamp'       => array( 1000, 60.0 ),
			'low clamp'        => array( -2, 1.0 ),
			'non numeric'      => array( 'invalid', 15.0 ),
			'non finite'       => array( INF, 15.0 ),
		);
		foreach ( $cases as $case => $values ) {
			list( $filtered, $expected ) = $values;
			remove_all_filters( 'pwforms_action_deadline_seconds' );
			add_filter( 'pwforms_action_deadline_seconds', static fn() => $filtered );
			$now      = 200.0;
			$observed = array();
			( new Action_Runner( $registry, $clock ) )->run_all( array( array( 'type' => 'clock' ) ), $this->context() );
			$this->assertSame( $expected, $observed[0], $case );
		}

		remove_all_filters( 'pwforms_action_deadline_seconds' );
		add_filter(
			'pwforms_action_deadline_seconds',
			static function (): float {
				throw new RuntimeException( 'Filter failed.' );
			}
		);
		$now      = 300.0;
		$observed = array();
		( new Action_Runner( $registry, $clock ) )->run_all( array( array( 'type' => 'clock' ) ), $this->context() );
		$this->assertSame( 15.0, $observed[0] );
	}

	private function pipeline_fixture(): Action_Type {
		return $this->configurable_action(
			'fixture-ai',
			array(
				'label'    => 'Fixture AI',
				'defaults' => array(
					'prompt'        => '%Message%',
					'outputField'   => 'Sentiment',
					'result'        => 'positive',
					'unusedDefault' => 'Classify %Message%',
				),
				'controls' => array(
					array( 'key' => 'prompt', 'type' => 'textarea', 'label' => 'Prompt', 'placeholders' => true ),
					array( 'key' => 'outputField', 'type' => 'output_name', 'label' => 'Output field' ),
				),
				'outputs'  => array(
					'result' => array( 'nameSetting' => 'outputField', 'type' => 'string', 'maxLength' => 100 ),
				),
			),
			static function ( array $config ): array {
				return array(
					'type'          => 'fixture-ai',
					'prompt'        => sanitize_textarea_field( (string) ( $config['prompt'] ?? '' ) ),
					'outputField'   => sanitize_text_field( (string) ( $config['outputField'] ?? '' ) ),
					'result'        => sanitize_text_field( (string) ( $config['result'] ?? '' ) ),
					'unusedDefault' => sanitize_text_field( (string) ( $config['unusedDefault'] ?? '' ) ),
				);
			},
			static function ( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok(
					array( 'prompt' => $context->resolve_placeholders( (string) $config['prompt'] ) ),
					array(
						'result'     => $config['result'],
						'undeclared' => 'must not be stored',
					)
				);
			}
		);
	}

	/** @return array<string, mixed> */
	private function single_output_definition(): array {
		return array(
			'label'    => 'Fixture',
			'controls' => array( array( 'key' => 'outputField', 'type' => 'output_name', 'label' => 'Output field' ) ),
			'outputs'  => array( 'result' => array( 'nameSetting' => 'outputField', 'type' => 'string' ) ),
		);
	}

	/**
	 * @param array<string, mixed> $definition Definition.
	 */
	private function configurable_action( string $type, array $definition, callable $sanitize, callable $run ): Action_Type {
		return new class( $type, $definition, $sanitize, $run ) extends Action_Type {
			private Closure $sanitize_callback;
			private Closure $run_callback;
			/** @param array<string, mixed> $definition */
			public function __construct( private string $type, private array $definition, callable $sanitize, callable $run ) {
				$this->sanitize_callback = Closure::fromCallable( $sanitize );
				$this->run_callback      = Closure::fromCallable( $run );
			}
			public function type(): string { return $this->type; }
			public function definition(): array { return $this->definition; }
			public function sanitize( array $config ): array { return ( $this->sanitize_callback )( $config ); }
			public function run( array $config, Action_Context $context ): Action_Result { return ( $this->run_callback )( $config, $context ); }
		};
	}
}
