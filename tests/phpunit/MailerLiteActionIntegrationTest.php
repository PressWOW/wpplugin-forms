<?php
/**
 * MailerLite action integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Admin\Settings_Page;
use PressWOW\Forms\Options\Settings_Repository;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Actions\MailerLite_Action;
use PressWOW\Forms\Services\Submission_Summary;
use PressWOW\Forms\Services\Formulas\Formula_Source_Validator;

final class MailerLiteActionIntegrationTest extends Integration_Test_Case {

	/** @var array<string, mixed>|null */
	private ?array $request = null;

	public function set_up(): void {
		parent::set_up();
		$this->request = null;
		update_option(
			Settings_Page::OPTION_NAME,
			array(
				'actions' => array(
					'mailerlite' => array(
						'apiKey' => 'secret-key',
						'groups' => array( array( 'name' => 'Readers', 'id' => 'group-1' ) ),
						'fields' => array(
							array( 'name' => 'First name', 'key' => 'name' ),
							array( 'name' => 'Company', 'key' => 'company' ),
							array( 'name' => 'Email', 'key' => 'email' ),
						),
					),
				),
			)
		);
	}

	public function tear_down(): void {
		delete_option( Settings_Page::OPTION_NAME );
		parent::tear_down();
	}

	public function test_definition_and_settings_sanitizer_contracts(): void {
		$action = new MailerLite_Action( new Settings_Repository(), new Formula_Source_Validator() );
		$def    = $action->definition();

		$this->assertSame( array( 'email' ), $def['controls'][0]['inputTypes'] );
		$this->assertSame( array( '', 'group-1' ), array_column( $def['controls'][1]['options'], 'value' ) );
		$this->assertSame( array( 'name', 'company' ), array_column( $def['controls'][2]['keyOptions'], 'value' ) );
		$this->assertTrue( $def['controls'][2]['formulas'] );

		// Settings sanitizer preserves secret when blank, deduplicates groups, excludes reserved 'email' field, and clears on flag.
		$clean = $action->sanitize_settings(
			array(
				'apiKey' => '',
				'groups' => array(
					array( 'name' => '<b>Readers</b>', 'id' => ' group-1 ' ),
					array( 'name' => 'Duplicate', 'id' => 'group-1' ),
				),
				'fields' => array(
					array( 'name' => 'Email dup', 'key' => 'email' ),
					array( 'name' => 'First name', 'key' => 'First Name' ),
				),
			),
			array( 'apiKey' => 'existing' )
		);
		$this->assertSame( 'existing', $clean['apiKey'] );
		$this->assertSame( array( array( 'name' => 'Readers', 'id' => 'group-1' ) ), $clean['groups'] );
		$this->assertSame( array( array( 'name' => 'First name', 'key' => 'firstname' ) ), $clean['fields'] );
		$this->assertSame( '', $action->sanitize_settings( array( 'apiKey' => '', 'clear_apiKey' => '1' ), array( 'apiKey' => 'existing' ) )['apiKey'] );

		// Action sanitizer accepts valid formula mapping and drops invalid source bytes.
		$sanitized = $action->sanitize(
			array(
				'fieldMappings' => array(
					array( 'key' => 'name', 'value' => 'Name: (=%first-name%)' ),
					array( 'key' => 'company', 'value' => "bad\0source" ),
				),
			)
		);
		$this->assertSame( array( array( 'key' => 'name', 'value' => 'Name: (=%first-name%)' ) ), $sanitized['fieldMappings'] );
	}

	public function test_upsert_request_payload_omits_empty_values_and_runs_in_pipeline(): void {
		$this->intercept( 201, '{"data":{"id":"subscriber"}}' );
		$action = new MailerLite_Action( new Settings_Repository() );

		$res = $action->run(
			$action->sanitize(
				array(
					'emailField'    => 'email',
					'groupId'       => 'group-1',
					'fieldMappings' => array(
						array( 'key' => 'name', 'value' => '%First name%' ),
						array( 'key' => 'company', 'value' => 'PressWOW' ),
					),
				)
			),
			$this->context()
		);
		$this->assertTrue( $res->success );
		$this->assertSame( 201, $res->meta['responseStatus'] );
		$this->assertSame( 'https://connect.mailerlite.com/api/subscribers', $this->request['url'] );
		$this->assertSame( 'Bearer secret-key', $this->request['args']['headers']['Authorization'] ?? null );
		$body = json_decode( (string) $this->request['args']['body'], true );
		$this->assertSame( 'ada@example.org', $body['email'] );
		$this->assertSame( array( 'group-1' ), $body['groups'] );
		$this->assertSame( array( 'name' => 'Ada', 'company' => 'PressWOW' ), $body['fields'] );
		$this->assertArrayNotHasKey( 'resubscribe', $body );
		$this->assertStringNotContainsString( 'secret-key', (string) wp_json_encode( $res->to_storage() ) );

		// Blank group and empty resolved mappings are omitted from JSON body.
		$action->run(
			$action->sanitize( array( 'emailField' => 'email', 'groupId' => '', 'fieldMappings' => array( array( 'key' => 'name', 'value' => '%Missing%' ) ) ) ),
			$this->context()
		);
		$minimal = json_decode( (string) $this->request['args']['body'], true );
		$this->assertArrayNotHasKey( 'groups', $minimal );
		$this->assertArrayNotHasKey( 'fields', $minimal );

		// Canonical envelope runs cleanly through Action_Resolver + Action_Runner.
		$registry = new Action_Type_Registry( array( $action ) );
		$registry->freeze();
		$actions = ( new Action_Resolver( $registry ) )->sanitize_for_persistence(
			array(
				array(
					'id'       => '11111111-1111-4111-8111-111111111111',
					'type'     => 'mailerlite',
					'settings' => array( 'emailField' => 'email', 'groupId' => 'group-1', 'fieldMappings' => array( array( 'key' => 'name', 'value' => '%First name%' ) ) ),
				),
			)
		);
		$this->assertTrue( ( new Action_Runner( $registry ) )->run_all( $actions, $this->context() )->all()[0]['result']->success );
	}

	public function test_local_validation_and_http_or_transport_error_normalization(): void {
		$action = new MailerLite_Action( new Settings_Repository() );

		$this->assertSame( 'mailerlite_invalid_email', $action->run( array( 'emailField' => 'missing', 'groupId' => '' ), $this->context() )->code );
		$this->assertSame( 'mailerlite_invalid_group', $action->run( array( 'emailField' => 'email', 'groupId' => 'stale' ), $this->context() )->code );
		$this->assertNull( $this->request );

		$this->stub_http_response( static fn() => new WP_Error( 'transport', 'Connection failed' ) );
		$this->assertSame( 'mailerlite_request_failed', $action->run( array( 'emailField' => 'email', 'groupId' => '' ), $this->context() )->code );

		$this->intercept( 422, '{"message":"Invalid subscriber"}' );
		$err = $action->run( array( 'emailField' => 'email', 'groupId' => '' ), $this->context() );
		$this->assertSame( 'mailerlite_http_error', $err->code );
		$this->assertSame( 'Invalid subscriber', $err->message );
		$this->assertSame( 422, $err->meta['responseStatus'] );

		// Submissions Results summary includes the HTTP status for both succeeded and failed MailerLite runs.
		$this->intercept( 201, '{"data":{"id":"sub-1"}}' );
		$ok      = $action->run( array( 'emailField' => 'email', 'groupId' => '' ), $this->context() );
		$summary = Submission_Summary::build(
			array( 'email' => 'ada@example.org' ),
			array( 'email' => 'Email' ),
			null,
			array(
				array(
					'type'    => 'mailerlite',
					'label'   => 'MailerLite Subscribe',
					'status'  => 'success',
					'success' => true,
					'meta'    => $ok->meta,
				),
				array(
					'type'    => 'mailerlite',
					'label'   => 'MailerLite Subscribe',
					'status'  => 'failed',
					'success' => false,
					'message' => $err->message,
					'meta'    => $err->meta,
				),
			)
		);
		$post_id = (int) self::factory()->post->create(
			array(
				'post_type'    => Submission_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => $summary,
			)
		);
		ob_start();
		Submission_Post_Type::render_results_column( 'pwforms_results', $post_id );
		$column_html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Succeeded; Status: 201', $column_html );
		$this->assertStringContainsString( 'Failed; Status: 422; Invalid subscriber', $column_html );
	}

	private function context(): Action_Context {
		return new Action_Context( 1, 2, array( 'email' => 'ada@example.org', 'first-name' => 'Ada' ), array( 'email' => 'Email', 'first-name' => 'First name' ), 'https://example.org/form/' );
	}

	private function intercept( int $status, string $body ): void {
		$this->stub_http_response(
			function ( $preempt, array $args, string $url ) use ( $status, $body ): array {
				$this->request = array( 'url' => $url, 'args' => $args );
				return array(
					'headers'  => array(),
					'body'     => $body,
					'response' => array( 'code' => $status, 'message' => '' ),
					'cookies'  => array(),
					'filename' => '',
				);
			}
		);
	}
}
