<?php
/**
 * Structured text value tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Structured_Text_Value;

final class StructuredTextValueUnitTest extends TestCase {

	public function test_date_and_time_values_require_semantic_validity_and_canonicalize(): void {
		$date = array( 'inputType' => 'date', 'formatPattern' => 'DD.MM.YYYY' );
		$time = array( 'inputType' => 'time', 'formatPattern' => 'HH:MM AM/PM' );

		$this->assertSame( '2024-02-29', Structured_Text_Value::normalize( '29.02.2024', $date ) );
		$this->assertSame( 'Enter a valid date.', Structured_Text_Value::validation_error( '29.02.1900', $date ) );
		$this->assertSame( '21:30', Structured_Text_Value::normalize( '9:30 pm', $time ) );
		$this->assertSame( '', Structured_Text_Value::validation_error( '9:30 PM', $time ) );
		$this->assertSame( 'Enter a valid time.', Structured_Text_Value::validation_error( '13:30 PM', $time ) );
	}

	public function test_decimal_accepts_common_grouping_and_stores_canonical_value(): void {
		$field = array(
			'inputType'          => 'decimal',
			'decimalPlaces'      => 2,
			'decimalSeparator'   => ',',
			'groupingSeparator'  => ' ',
		);

		foreach ( array( '1,000.01', '1 000,01', "1'000.01", '1’000.01' ) as $value ) {
			$this->assertSame( '1000.01', Structured_Text_Value::normalize( $value, $field ), $value );
			$this->assertSame( '', Structured_Text_Value::validation_error( $value, $field ), $value );
		}
		$this->assertSame( '1 000,01', Structured_Text_Value::format_for_display( '1000.01', $field ) );
	}

	public function test_decimal_rejects_fraction_overflow_but_leaves_bounds_to_compiled_rules(): void {
		$field = array(
			'inputType'         => 'decimal',
			'decimalPlaces'     => 2,
			'decimalSeparator'  => '.',
			'groupingSeparator' => ',',
		);

		$this->assertSame( 'Enter a valid decimal value.', Structured_Text_Value::validation_error( '1.234', $field ) );
		$this->assertSame( '', Structured_Text_Value::validation_error( '-10.50', $field ) );
		$this->assertSame( '', Structured_Text_Value::validation_error( '-10.51', $field ) );
		$this->assertSame( '', Structured_Text_Value::validation_error( '20.25', $field ) );
		$this->assertSame( '', Structured_Text_Value::validation_error( '20.26', $field ) );
	}

	public function test_currency_strips_only_the_configured_symbol_and_pads_display_digits(): void {
		$field = array(
			'inputType'          => 'currency',
			'decimalPlaces'      => 2,
			'decimalSeparator'   => '.',
			'groupingSeparator'  => "'",
			'currencySymbol'     => 'CHF',
			'currencyPosition'   => 'left',
		);

		$this->assertSame( '1000.5', Structured_Text_Value::normalize( 'CHF 1,000.50', $field ) );
		$this->assertSame( "1'000.50", Structured_Text_Value::format_for_display( '1000.5', $field ) );
		$this->assertSame( 'Enter a valid currency amount.', Structured_Text_Value::validation_error( 'EUR 10.00', $field ) );
		$this->assertSame( 'Enter a valid currency amount.', Structured_Text_Value::validation_error( 'CHF 10.00 CHF', $field ) );
	}

	public function test_masks_and_accessible_descriptions_follow_configuration(): void {
		$date = array( 'inputType' => 'date', 'formatPattern' => 'YYYY-MM-DD' );
		$time = array( 'inputType' => 'time', 'formatPattern' => 'HH:MM AM/PM' );

		$this->assertSame( '____-__-__', Structured_Text_Value::mask( $date ) );
		$this->assertSame( '__:__ AM/PM', Structured_Text_Value::mask( $time ) );
		$this->assertSame( 'Enter the date in the format YYYY-MM-DD.', Structured_Text_Value::accessible_description( $date ) );
	}
}
