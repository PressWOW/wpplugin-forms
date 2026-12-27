<?php
/**
 * MailerLite action integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Admin\Settings_Page;
use PressWOW\Forms\Options\Settings_Repository;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Actions\MailerLite_Action;
use PressWOW\Forms\Services\Formulas\Formula_Source_Validator;

final class MailerLiteActionIntegrationTest extends WP_UnitTestCase {

	/** @var array<string, mixed>|null */
	private ?array $request = null;

	public function set_up(): void {
		parent::set_up();
		$this->request = null;
		$this->save_settings();
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		delete_option( Settings_Page::OPTION_NAME );
		parent::tear_down();
	}

	public function test_definition_uses_configured_groups_and_fields(): void {
		$definition = $this->action()->definition();

		$this->assertSame( 'MailerLite Subscribe', $definition['label'] );
		$this->assertSame( array( 'email' ), $definition['controls'][0]['inputTypes'] );
		$this->assertSame( array( '', 'group-1' ), array_column( $definition['controls'][1]['options'], 'value' ) );
		$this->assertSame( array( 'emailField', 'groupId', 'fieldMappings' ), array_column( $definition['controls'], 'key' ) );
		$this->assertSame( array( 'name', 'company' ), array_column( $definition['controls'][2]['keyOptions'], 'value' ) );
		$this->assertTrue( $definition['controls'][2]['valuePlaceholders'] );
		$this->assertTrue( $definition['controls'][2]['formulas'] );
		$this->assertSame( array( 'name', 'company' ), array_column( $definition['defaults']['fieldMappings'], 'key' ) );
	}

	public function test_settings_sanitizer_retains_clears_and_normalizes(): void {
		$action = $this->action();
		$clean  = $action->sanitize_settings(
			array(
				'apiKey' => '',
				'groups' => array(
					array(
						'name' => '<b>Readers</b>',
						'id'   => ' group-1 ',
					),
					array(
						'name' => 'Duplicate',
						'id'   => 'group-1',
					),
				),
				'fields' => array(
					array(
						'name' => 'Email duplicate',
						'key'  => 'email',
					),
					array(
						'name' => 'First name',
						'key'  => 'First Name',
					),
				),
			),
			array( 'apiKey' => 'existing' )
		);

		$this->assertSame( 'existing', $clean['apiKey'] );
		$this->assertSame(
			array(
				array(
					'name' => 'Readers',
					'id'   => 'group-1',
				),
			),
			$clean['groups']
		);
		$this->assertSame(
			array(
				array(
					'name' => 'First name',
					'key'  => 'firstname',
				),
			),
			$clean['fields']
		);

		$cleared = $action->sanitize_settings(
			array(
				'apiKey'       => '',
				'clear_apiKey' => '1',
			),
			array( 'apiKey' => 'existing' )
		);
		$this->assertSame( '', $cleared['apiKey'] );
	}

	public function test_reuses_an_injected_formula_source_validator(): void {
		$validator = new Formula_Source_Validator();
		$action    = new MailerLite_Action( new Settings_Repository(), $validator );
		$clean     = $action->sanitize(
			array(
				'fieldMappings' => array(
					array(
						'key'   => 'name',
						'value' => 'Name: (=%first-name%)',
					),
				),
			)
		);

		$this->assertSame( 'Name: (=%first-name%)', $clean['fieldMappings'][0]['value'] );
		$property = new ReflectionProperty( $action, 'source_validator' );
		$this->assertSame( $validator, $property->getValue( $action ) );
	}

	public function test_run_posts_upsert_with_group_literals_and_placeholders(): void {
		$this->intercept( 201, '{"data":{"id":"subscriber"}}' );
		$action = $this->action();
		$result = $action->run(
			$action->sanitize(
				array(
					'emailField'    => 'email',
					'groupId'       => 'group-1',
					'fieldMappings' => array(
						array(
							'key'   => 'name',
							'value' => '%First name%',
						),
						array(
							'key'   => 'company',
							'value' => 'PressWOW',
						),
					),
				)
			),
			$this->context()
		);

		$this->assertTrue( $result->success );
		$this->assertSame( 201, $result->meta['responseStatus'] );
		$this->assertSame( 'group-1', $result->meta['groupId'] );
		$this->assertSame( 'https://connect.mailerlite.com/api/subscribers', $this->request['url'] );
		$body = json_decode( (string) $this->request['args']['body'], true );
		$this->assertSame( 'ada@example.org', $body['email'] );
		$this->assertSame( array( 'group-1' ), $body['groups'] );
		$this->assertSame(
			array(
				'name'    => 'Ada',
				'company' => 'PressWOW',
			),
			$body['fields']
		);
		$this->assertArrayNotHasKey( 'resubscribe', $body );
		$this->assertStringNotContainsString( 'secret-key', wp_json_encode( $result->to_storage() ) );
	}

	public function test_run_omits_group_and_empty_mappings(): void {
		$this->intercept( 200, '{}' );
		$action = $this->action();
		$result = $action->run(
			$action->sanitize(
				array(
					'emailField'    => 'email',
					'groupId'       => '',
					'fieldMappings' => array(
						array(
							'key'   => 'name',
							'value' => '%Missing%',
						),
					),
				)
			),
			$this->context()
		);

		$this->assertTrue( $result->success );
		$body = json_decode( (string) $this->request['args']['body'], true );
		$this->assertArrayNotHasKey( 'groups', $body );
		$this->assertArrayNotHasKey( 'fields', $body );
	}

	public function test_run_rejects_local_configuration_before_http(): void {
		$action = $this->action();
		$this->assertSame(
			'mailerlite_invalid_email',
			$action->run(
				array(
					'emailField' => 'missing',
					'groupId'    => '',
				),
				$this->context()
			)->code
		);
		$this->assertSame(
			'mailerlite_invalid_group',
			$action->run(
				array(
					'emailField' => 'email',
					'groupId'    => 'stale',
				),
				$this->context()
			)->code
		);
		$this->assertNull( $this->request );
	}

	public function test_run_normalizes_transport_and_http_errors(): void {
		add_filter( 'pre_http_request', static fn() => new WP_Error( 'transport', 'Connection failed' ) );
		$action = $this->action();
		$result = $action->run(
			array(
				'emailField' => 'email',
				'groupId'    => '',
			),
			$this->context()
		);
		$this->assertSame( 'mailerlite_request_failed', $result->code );

		remove_all_filters( 'pre_http_request' );
		$this->intercept( 422, '{"message":"Invalid subscriber"}' );
		$result = $action->run(
			array(
				'emailField' => 'email',
				'groupId'    => '',
			),
			$this->context()
		);
		$this->assertSame( 'mailerlite_http_error', $result->code );
		$this->assertSame( 'Invalid subscriber', $result->message );
		$this->assertSame( 422, $result->meta['responseStatus'] );
	}

	public function test_canonical_action_envelope_runs_through_the_shared_pipeline(): void {
		$this->intercept( 200, '{}' );
		$action   = $this->action();
		$registry = new Action_Type_Registry( array( $action ) );
		$registry->freeze();
		$resolver = new Action_Resolver( $registry );
		$runner   = new Action_Runner( $registry );
		$actions  = $resolver->sanitize_for_persistence(
			array(
				array(
					'id'       => '11111111-1111-4111-8111-111111111111',
					'type'     => 'mailerlite',
					'settings' => array(
						'emailField'    => 'email',
						'groupId'       => 'group-1',
						'fieldMappings' => array(
							array(
								'key'   => 'name',
								'value' => '%First name%',
							),
						),
					),
				),
			)
		);

		$results = $runner->run_all( $actions, $this->context() );
		$entries = $results->all();

		$this->assertCount( 1, $entries );
		$this->assertSame( 'mailerlite', $entries[0]['type'] );
		$this->assertTrue( $entries[0]['result']->success );
		$body = json_decode( (string) $this->request['args']['body'], true );
		$this->assertSame( 'Ada', $body['fields']['name'] );
	}

	private function action(): MailerLite_Action {
		return new MailerLite_Action( new Settings_Repository() );
	}

	private function save_settings(): void {
		update_option(
			Settings_Page::OPTION_NAME,
			array(
				'actions' => array(
					'mailerlite' => array(
						'apiKey' => 'secret-key',
						'groups' => array(
							array(
								'name' => 'Readers',
								'id'   => 'group-1',
							),
						),
						'fields' => array(
							array(
								'name' => 'First name',
								'key'  => 'name',
							),
							array(
								'name' => 'Company',
								'key'  => 'company',
							),
							array(
								'name' => 'Email',
								'key'  => 'email',
							),
						),
					),
				),
			)
		);
	}

	private function context(): Action_Context {
		return new Action_Context(
			1,
			2,
			array(
				'email'      => 'ada@example.org',
				'first-name' => 'Ada',
			),
			array(
				'email'      => 'Email',
				'first-name' => 'First name',
			),
			'https://example.org/form/'
		);
	}

	private function intercept( int $status, string $body ): void {
		add_filter(
			'pre_http_request',
			function ( $preempt, array $args, string $url ) use ( $status, $body ): array {
				$this->request = array(
					'url'  => $url,
					'args' => $args,
				);
				return array(
					'headers'  => array(),
					'body'     => $body,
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
}
