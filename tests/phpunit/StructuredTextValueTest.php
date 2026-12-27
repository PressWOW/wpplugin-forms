<?php
/** Tests for exact structured field parsing. */

declare( strict_types=1 );

use PressWOW\Forms\Services\Structured_Text_Value;

final class StructuredTextValueTest extends WP_UnitTestCase {

	/** @dataProvider canonical_provider */
	public function test_canonicalizes_supported_values( string $type, string $raw, array $field, string $expected ): void {
		$field['inputType'] = $type;
		$this->assertSame( $expected, Structured_Text_Value::parse( $raw, $field ) );
	}

	public static function canonical_provider(): array {
		return array(
			'integer sign and zeros' => array( 'number', '-00042', array(), '-42' ),
			'integer negative zero'  => array( 'number', '-0', array(), '0' ),
			'leap date'              => array( 'date', '29.02.2000', array( 'formatPattern' => 'DD.MM.YYYY' ), '2000-02-29' ),
			'US date'                => array( 'date', '12/31/2026', array( 'formatPattern' => 'MM/DD/YYYY' ), '2026-12-31' ),
			'12 hour midnight'       => array( 'time', '12:00 AM', array( 'formatPattern' => 'HH:MM AM/PM' ), '00:00' ),
			'12 hour noon'           => array( 'time', '12:00 PM', array( 'formatPattern' => 'HH:MM AM/PM' ), '12:00' ),
			'compact 12 hour'        => array( 'time', '0930PM', array( 'formatPattern' => 'HH:MM AM/PM' ), '21:30' ),
			'lowercase 12 hour'      => array( 'time', '9:30pm', array( 'formatPattern' => 'HH:MM AM/PM' ), '21:30' ),
			'12 hour ordinary space' => array( 'time', '09:30 PM', array( 'formatPattern' => 'HH:MM AM/PM' ), '21:30' ),
			'compact ordinary space' => array( 'time', '0930 PM', array( 'formatPattern' => 'HH:MM AM/PM' ), '21:30' ),
			'12 hour NBSP'           => array( 'time', "09:30\u{00A0}PM", array( 'formatPattern' => 'HH:MM AM/PM' ), '21:30' ),
			'compact NBSP'           => array( 'time', "0930\u{00A0}PM", array( 'formatPattern' => 'HH:MM AM/PM' ), '21:30' ),
			'12 hour narrow NBSP'    => array( 'time', "09:30\u{202F}PM", array( 'formatPattern' => 'HH:MM AM/PM' ), '21:30' ),
			'compact narrow NBSP'    => array( 'time', "0930\u{202F}PM", array( 'formatPattern' => 'HH:MM AM/PM' ), '21:30' ),
			'grouped decimal'        => array( 'decimal', "1'234.50", array( 'decimalPlaces' => 2, 'decimalSeparator' => '.', 'groupingSeparator' => "'" ), '1234.5' ),
			'currency'               => array( 'currency', 'CHF 1 234,50', array( 'decimalPlaces' => 2, 'decimalSeparator' => ',', 'groupingSeparator' => ' ', 'currencySymbol' => 'CHF' ), '1234.5' ),
		);
	}

	/** @dataProvider invalid_provider */
	public function test_rejects_hostile_structural_values( string $type, string $raw, array $field ): void {
		$field['inputType'] = $type;
		$this->assertNull( Structured_Text_Value::parse( $raw, $field ) );
		$evidence = Structured_Text_Value::validation_value( $raw, $field );
		$this->assertFalse( $evidence->parse_valid );
		$this->assertFalse( $evidence->empty );
		$this->assertSame( '', $evidence->normalized );
	}

	public static function invalid_provider(): array {
		return array(
			'plus integer'              => array( 'number', '+1', array() ),
			'Unicode digits'            => array( 'number', '１２', array() ),
			'internal Unicode space'    => array( 'number', "1\u{00A0}000", array() ),
			'named HTML entity'         => array( 'number', '&nbsp;42', array() ),
			'decimal HTML entity'       => array( 'number', '&#52;2', array() ),
			'hexadecimal HTML entity'   => array( 'number', '&#x34;2', array() ),
			'tagged decimal entity'     => array( 'number', '<b>&#52;2</b>', array() ),
			'12 hour em-space separator' => array( 'time', "0930\u{2003}PM", array( 'formatPattern' => 'HH:MM AM/PM' ) ),
			'sixteen integer digits'    => array( 'number', '1000000000000000', array() ),
			'year zero'                 => array( 'date', '0000-01-01', array( 'formatPattern' => 'YYYY-MM-DD' ) ),
			'non-leap century'          => array( 'date', '1900-02-29', array( 'formatPattern' => 'YYYY-MM-DD' ) ),
			'impossible date'           => array( 'date', '31.04.2026', array( 'formatPattern' => 'DD.MM.YYYY' ) ),
			'24 hour overflow'          => array( 'time', '24:00', array( 'formatPattern' => 'HH:MM' ) ),
			'12 hour zero'              => array( 'time', '00:30 AM', array( 'formatPattern' => 'HH:MM AM/PM' ) ),
			'fraction before trimming'  => array( 'decimal', '1.230', array( 'decimalPlaces' => 2 ) ),
			'sixteen fractional digits' => array( 'decimal', '0.0000000000000001', array( 'decimalPlaces' => 15 ) ),
			'sixteen significant digits' => array( 'decimal', '9999999999999999', array( 'decimalPlaces' => 2 ) ),
			'duplicate currency symbol' => array( 'currency', 'CHF 10.00 CHF', array( 'decimalPlaces' => 2, 'currencySymbol' => 'CHF' ) ),
			'embedded currency symbol'  => array( 'currency', '10 CHF 00', array( 'decimalPlaces' => 2, 'currencySymbol' => 'CHF' ) ),
			'wrong currency symbol'     => array( 'currency', 'EUR 10.00', array( 'decimalPlaces' => 2, 'currencySymbol' => 'CHF' ) ),
		);
	}

	public function test_formats_canonical_values_back_to_authored_display(): void {
		$this->assertSame( '29/02/2024', Structured_Text_Value::format_for_display( '2024-02-29', array( 'inputType' => 'date', 'formatPattern' => 'DD/MM/YYYY' ) ) );
		$this->assertSame( '12:05 AM', Structured_Text_Value::format_for_display( '00:05', array( 'inputType' => 'time', 'formatPattern' => 'HH:MM AM/PM' ) ) );
		$this->assertFalse( Structured_Text_Value::supports_display( 'number' ) );
		$this->assertTrue( Structured_Text_Value::supports_parsing( 'number' ) );
	}

	public function test_validation_evidence_sanitizes_once_before_parsing(): void {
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

	public function test_validation_evidence_preserves_html_entity_bytes(): void {
		$cases = array(
			'&nbsp;42'         => '&nbsp;42',
			'&#52;2'           => '&#52;2',
			'&#x34;2'          => '&#x34;2',
			'<b>&nbsp;42</b>'  => '&nbsp;42',
			'<b>&#52;2</b>'    => '&#52;2',
			'<b>&#x34;2</b>'   => '&#x34;2',
		);

		foreach ( $cases as $raw => $expected ) {
			$evidence = Structured_Text_Value::validation_value( $raw, array( 'inputType' => 'number' ) );
			$this->assertSame( $expected, $evidence->raw );
			$this->assertFalse( $evidence->parse_valid );
		}
	}

	/** @dataProvider unicode_edge_whitespace_provider */
	public function test_unicode_edge_whitespace_policy_matches_structured_parsing( string $raw, array $field, string $expected ): void {
		$this->assertSame( $expected, Structured_Text_Value::parse( $raw, $field ) );
	}

	public static function unicode_edge_whitespace_provider(): array {
		return array(
			'number NBSP'       => array( "\u{00A0}-0007\u{00A0}", array( 'inputType' => 'number' ), '-7' ),
			'date narrow NBSP'  => array( "\u{202F}29.02.2024\u{202F}", array( 'inputType' => 'date', 'formatPattern' => 'DD.MM.YYYY' ), '2024-02-29' ),
			'time ideographic'  => array( "\u{3000}0930PM\u{3000}", array( 'inputType' => 'time', 'formatPattern' => 'HH:MM AM/PM' ), '21:30' ),
			'decimal em space'  => array( "\u{2003}1,5\u{2003}", array( 'inputType' => 'decimal', 'decimalSeparator' => ',', 'decimalPlaces' => 2 ), '1.5' ),
			'currency grouping' => array( "\u{00A0}CHF 1\u{202F}234,50\u{00A0}", array( 'inputType' => 'currency', 'decimalSeparator' => ',', 'groupingSeparator' => ' ', 'decimalPlaces' => 2, 'currencySymbol' => 'CHF' ), '1234.5' ),
		);
	}
}
