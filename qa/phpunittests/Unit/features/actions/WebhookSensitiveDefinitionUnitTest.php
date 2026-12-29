<?php
/**
 * Webhook sensitive-placeholder definition and preflight tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Actions\Action_Definition_Validator;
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
		$this->assertSame( array(), $handler->sensitive_field_references( array( 'bodyMode' => 'json', 'body' => '%Password%' ) ) );
		$this->assertSame( array(), $handler->sensitive_field_references( array( 'bodyMode' => 'none', 'body' => '%Password%' ) ) );
	}

	public function test_preflight_allows_only_present_unambiguous_raw_body_secrets_and_blocks_url_headers_or_formulas(): void {
		$registry = new Action_Type_Registry( array( new Webhook_Action() ) );
		$registry->freeze();
		$planner   = new Action_Planner( $registry );
		$namespace = array( 'password' => 'Password' );

		$valid     = $planner->preflight( array( $this->action( 'raw', 'https://example.org/', array(), '%Password%' ) ), array(), array(), array(), array(), array(), $namespace );
		$missing   = $planner->preflight( array( $this->action( 'raw', 'https://example.org/', array(), '%Missing Password%' ) ), array(), array(), array(), array(), array(), $namespace );
		$ambiguous = $planner->preflight( array( $this->action( 'raw', 'https://example.org/', array(), '%Password%' ) ), array(), array(), array(), array(), array(), array( 'first' => 'Password', 'confirm' => 'Password' ) );
		$inactive  = $planner->preflight( array( $this->action( 'json', 'https://example.org/', array(), '%Missing Password%' ) ), array(), array(), array(), array(), array(), $namespace );
		$url_leak  = $planner->preflight( array( $this->action( 'json', 'https://example.org/%Password%', array(), '' ) ), array(), array(), array(), array(), array(), $namespace );
		$hdr_leak  = $planner->preflight( array( $this->action( 'json', 'https://example.org/', array( array( 'key' => 'X-Secret', 'value' => '%Password%' ) ), '' ) ), array(), array(), array(), array(), array(), $namespace );
		$formula   = $planner->preflight( array( $this->action( 'raw', 'https://example.org/', array(), '(=%Password%)' ) ), array(), array(), array(), array(), array(), $namespace );

		$this->assertNull( $valid->blocking_error );
		$this->assertNotNull( $missing->blocking_error );
		$this->assertNotNull( $ambiguous->blocking_error );
		$this->assertNull( $inactive->blocking_error );
		$this->assertNotNull( $url_leak->blocking_error );
		$this->assertNotNull( $hdr_leak->blocking_error );
		$this->assertNotNull( $formula->blocking_error );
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
