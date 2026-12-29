<?php
/**
 * Structured text value unit tests (supplements StructuredTextFixtureTest).
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Structured_Text_Value;

final class StructuredTextValueUnitTest extends TestCase {

	public function test_support_predicates_distinguish_parsing_and_display_types(): void {
		$this->assertTrue( Structured_Text_Value::supports_parsing( 'number' ) );
		$this->assertFalse( Structured_Text_Value::supports_display( 'number' ) );
		$this->assertTrue( Structured_Text_Value::supports_display( 'date' ) );
		$this->assertTrue( Structured_Text_Value::supports_display( 'currency' ) );
		$this->assertFalse( Structured_Text_Value::supports_parsing( 'text' ) );
	}

	public function test_validation_evidence_sanitizes_once_and_rejects_non_scalar_shapes(): void {
		$tagged = Structured_Text_Value::validation_value( '<b>00042</b>', array( 'inputType' => 'number' ) );
		$this->assertSame( '00042', $tagged->raw );
		$this->assertSame( '42', $tagged->normalized );
		$this->assertTrue( $tagged->parse_valid );

		foreach ( array( array(), array( '42' ), (object) array( 'value' => '42' ) ) as $hostile ) {
			$evidence = Structured_Text_Value::validation_value( $hostile, array( 'inputType' => 'number' ) );
			$this->assertFalse( $evidence->parse_valid );
			$this->assertFalse( $evidence->empty );
			$this->assertSame( '', $evidence->normalized );
		}
	}

	public function test_normalize_and_validation_value_leave_bounds_to_compiled_rules(): void {
		$field = array(
			'inputType'         => 'decimal',
			'decimalPlaces'     => 2,
			'decimalSeparator'  => '.',
			'groupingSeparator' => ',',
		);

		$this->assertSame( '-10.51', Structured_Text_Value::normalize( '-10.51', $field ) );
		$this->assertTrue( Structured_Text_Value::validation_value( '-10.51', $field )->parse_valid );
		$this->assertFalse( Structured_Text_Value::validation_value( '1.234', $field )->parse_valid );
		$this->assertSame( '1.234', Structured_Text_Value::normalize( '1.234', $field ) );
	}

	public function test_masks_and_accessible_descriptions_follow_configuration(): void {
		$date = array( 'inputType' => 'date', 'formatPattern' => 'YYYY-MM-DD' );
		$time = array( 'inputType' => 'time', 'formatPattern' => 'HH:MM AM/PM' );

		$this->assertSame( '____-__-__', Structured_Text_Value::mask( $date ) );
		$this->assertSame( '__:__ AM/PM', Structured_Text_Value::mask( $time ) );
		$this->assertStringContainsString( 'YYYY-MM-DD', Structured_Text_Value::accessible_description( $date ) );
	}
}
