<?php
/**
 * Webhook sensitive-placeholder definition tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Actions\Action_Definition_Validator;
use PressWOW\Forms\Services\Actions\Action_Field_Reference_Integrity;
use PressWOW\Forms\Services\Actions\Action_Planner;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Actions\Webhook_Action;

final class WebhookSensitiveDefinitionUnitTest extends TestCase {

	private const ACTION_ID = '11111111-1111-4111-8111-111111111111';

	public function test_control_visibility_matches_editor_strict_value_semantics(): void {
		$control = array(
			'visibleWhen' => array(
				'key'      => 'mode',
				'operator' => '=',
				'value'    => null,
			),
		);

		$this->assertFalse( Action_Definition_Validator::is_control_visible( $control, array() ) );
		$this->assertTrue( Action_Definition_Validator::is_control_visible( $control, array( 'mode' => null ) ) );
		$control['visibleWhen']['operator'] = '!=';
		$this->assertTrue( Action_Definition_Validator::is_control_visible( $control, array() ) );
		$this->assertFalse( Action_Definition_Validator::is_control_visible( $control, array( 'mode' => null ) ) );
	}

	public function test_only_the_conditional_raw_body_declares_sensitive_placeholders(): void {
		$definition = $this->definition();
		$controls   = array_column( $definition['controls'], null, 'key' );
		$handler    = new Webhook_Action();

		$this->assertTrue( $controls['body']['sensitivePlaceholders'] );
		$this->assertSame(
			array(
				'key'      => 'bodyMode',
				'operator' => '=',
				'value'    => 'raw',
			),
			$controls['body']['visibleWhen']
		);
		$this->assertArrayNotHasKey( 'sensitivePlaceholders', $controls['url'] );
		$this->assertArrayNotHasKey( 'sensitivePlaceholders', $controls['headers'] );
		$this->assertSame(
			array( 'Name', 'Password' ),
			$handler->sensitive_field_references(
				array(
					'bodyMode' => 'raw',
					'body'     => '%Name%:%Password%:%Password%',
				)
			)
		);
		$this->assertSame(
			array(),
			$handler->sensitive_field_references(
				array(
					'bodyMode' => 'json',
					'body'     => '%Password%',
				)
			)
		);
		$this->assertSame(
			array(),
			$handler->sensitive_field_references(
				array(
					'bodyMode' => 'none',
					'body'     => '%Password%',
				)
			)
		);
	}

	public function test_integrity_allows_only_present_unambiguous_raw_body_secrets(): void {
		$service     = new Action_Field_Reference_Integrity();
		$definitions = array( 'webhook' => $this->definition() );
		$password    = array(
			array(
				'key'       => 'password',
				'label'     => 'Password',
				'inputType' => 'password',
			),
		);

		$valid     = $service->reconcile(
			array( $this->action( 'raw', 'https://example.org/', array(), '%password%' ) ),
			$definitions,
			$password
		);
		$missing   = $service->reconcile(
			array( $this->action( 'raw', 'https://example.org/', array(), '%Missing Password%' ) ),
			$definitions,
			$password
		);
		$ambiguous = $service->reconcile(
			array( $this->action( 'raw', 'https://example.org/', array(), '%Password%' ) ),
			$definitions,
			array(
				array(
					'key'       => 'first',
					'label'     => 'Password',
					'inputType' => 'password',
				),
				array(
					'key'       => 'confirm',
					'label'     => 'Password',
					'inputType' => 'password',
				),
			)
		);

		$this->assertSame( array(), $valid['diagnostics'] );
		$this->assertSame( 'action_field_reference_missing', $missing['diagnostics'][0]['code'] );
		$this->assertSame( 'body', $missing['diagnostics'][0]['controlKey'] );
		$this->assertSame( 'action_field_reference_ambiguous', $ambiguous['diagnostics'][0]['code'] );
	}

	public function test_inactive_raw_body_is_ignored_but_url_and_headers_stay_forbidden(): void {
		$result = ( new Action_Field_Reference_Integrity() )->reconcile(
			array(
				$this->action(
					'json',
					'https://example.org/%Password%',
					array(
						array(
							'key'   => 'X-Secret',
							'value' => '%Password%',
						),
					),
					'%Missing Password%'
				),
			),
			array( 'webhook' => $this->definition() ),
			array(
				array(
					'key'       => 'password',
					'label'     => 'Password',
					'inputType' => 'password',
				),
			)
		);

		$this->assertSame( array( 'url', 'headers' ), array_column( $result['diagnostics'], 'controlKey' ) );
		$this->assertNotContains( 'body', array_column( $result['diagnostics'], 'controlKey' ) );
	}

	public function test_raw_body_formulas_cannot_consume_the_sensitive_namespace(): void {
		$registry = new Action_Type_Registry( array( new Webhook_Action() ) );
		$registry->freeze();
		$planner   = new Action_Planner( $registry );
		$namespace = array( 'password' => 'Password' );
		$plain     = $this->action( 'raw', 'https://example.org/', array(), '%Password%' );
		$formula   = $this->action( 'raw', 'https://example.org/', array(), '(=%Password%)' );

		$allowed = $planner->preflight( array( $plain ), array(), array(), array(), array(), array(), $namespace );
		$blocked = $planner->preflight( array( $formula ), array(), array(), array(), array(), array(), $namespace );

		$this->assertNull( $allowed->blocking_error );
		$this->assertNotNull( $blocked->blocking_error );
	}

	/** @return array<string, mixed> */
	private function definition(): array {
		$registry = new Action_Type_Registry( array( new Webhook_Action() ) );
		$registry->freeze();
		return $registry->editor_definitions()['webhook'];
	}

	/** @param array<int, array<string, string>> $headers */
	private function action( string $mode, string $url, array $headers, string $body ): array {
		return array(
			'id'       => self::ACTION_ID,
			'type'     => 'webhook',
			'settings' => array(
				'method'   => 'POST',
				'url'      => $url,
				'headers'  => $headers,
				'bodyMode' => $mode,
				'body'     => $body,
			),
		);
	}
}
