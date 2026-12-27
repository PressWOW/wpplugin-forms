<?php
/**
 * Action field-reference definition contract tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Actions\Action_Definition_Validator;

final class Action_Definition_Field_Reference_Test extends TestCase {

	public function test_field_control_accepts_only_an_optional_boolean_required_marker(): void {
		$definition = $this->definition( true );
		$normalized = Action_Definition_Validator::normalize( $definition );

		$this->assertIsArray( $normalized );
		$this->assertTrue( $normalized['controls'][0]['required'] );
		$this->assertNull( Action_Definition_Validator::normalize( $this->definition( 'yes' ) ) );
	}

	public function test_sensitive_placeholder_semantics_survive_definition_normalization(): void {
		$definition = array(
			'label'    => 'Fixture',
			'controls' => array(
				array(
					'key'                   => 'body',
					'type'                  => 'textarea',
					'label'                 => 'Body',
					'placeholders'          => true,
					'sensitivePlaceholders' => true,
				),
			),
		);

		$normalized = Action_Definition_Validator::normalize( $definition );

		$this->assertIsArray( $normalized );
		$this->assertTrue( $normalized['controls'][0]['sensitivePlaceholders'] );
	}

	private function definition( mixed $required ): array {
		return array(
			'label'    => 'Fixture',
			'controls' => array(
				array(
					'key'        => 'field',
					'type'       => 'field',
					'label'      => 'Field',
					'inputTypes' => array( 'email' ),
					'required'   => $required,
				),
			),
			'outputs'  => array(),
		);
	}
}
