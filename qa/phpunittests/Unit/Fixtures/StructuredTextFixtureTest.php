<?php
/**
 * Shared structured-text fixture parity tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads local test fixture.

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Structured_Text_Value;

final class StructuredTextFixtureTest extends TestCase {

	/**
	 * @dataProvider canonical_provider
	 *
	 * @param array<string, mixed> $case Fixture case.
	 */
	public function test_canonical_cases( array $case ): void {
		$field              = is_array( $case['field'] ?? null ) ? $case['field'] : array();
		$field['inputType'] = (string) $case['type'];
		$evidence           = Structured_Text_Value::validation_value( $case['raw'], $field );

		$this->assertTrue( $evidence->parse_valid, $case['name'] );
		$this->assertSame( $case['expected'], $evidence->normalized, $case['name'] );
		if ( ! str_contains( (string) $case['raw'], '<' ) ) {
			$this->assertSame( $case['expected'], Structured_Text_Value::parse( (string) $case['raw'], $field ), $case['name'] );
		}
	}

	/**
	 * @dataProvider invalid_provider
	 *
	 * @param array<string, mixed> $case Fixture case.
	 */
	public function test_invalid_cases( array $case ): void {
		$field              = is_array( $case['field'] ?? null ) ? $case['field'] : array();
		$field['inputType'] = (string) $case['type'];
		$evidence           = Structured_Text_Value::validation_value( $case['raw'], $field );

		$this->assertNull( Structured_Text_Value::parse( (string) $case['raw'], $field ), $case['name'] );
		$this->assertFalse( $evidence->parse_valid, $case['name'] );
		$this->assertFalse( $evidence->empty, $case['name'] );
		$this->assertSame( '', $evidence->normalized, $case['name'] );
		if ( array_key_exists( 'sanitizedRaw', $case ) ) {
			$this->assertSame( $case['sanitizedRaw'], $evidence->raw, $case['name'] );
		}
	}

	/**
	 * @dataProvider display_provider
	 *
	 * @param array<string, mixed> $case Fixture case.
	 */
	public function test_display_cases( array $case ): void {
		$field              = is_array( $case['field'] ?? null ) ? $case['field'] : array();
		$field['inputType'] = (string) $case['type'];

		$this->assertSame(
			$case['expected'],
			Structured_Text_Value::format_for_display( (string) $case['canonical'], $field ),
			$case['name']
		);
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function canonical_provider(): iterable {
		foreach ( self::fixture()['canonical'] as $case ) {
			yield $case['name'] => array( $case );
		}
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function invalid_provider(): iterable {
		foreach ( self::fixture()['invalid'] as $case ) {
			yield $case['name'] => array( $case );
		}
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function display_provider(): iterable {
		foreach ( self::fixture()['display'] as $case ) {
			yield $case['name'] => array( $case );
		}
	}

	/** @return array<string, array<int, array<string, mixed>>> */
	private static function fixture(): array {
		static $fixture;
		if ( is_array( $fixture ) ) {
			return $fixture;
		}
		$json    = (string) file_get_contents( dirname( __DIR__, 4 ) . '/tests/fixtures/structured-text.json' );
		$fixture = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		return $fixture;
	}
}
