<?php
/**
 * Choice option normalizer unit tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Choice_Option_Normalizer;

final class ChoiceOptionNormalizerUnitTest extends TestCase {

	public function test_normalize_omits_incomplete_rows_without_reallocating_valid_identity_or_defaults(): void {
		$source = array(
			array(
				'value'          => ' option-1 ',
				'label'          => ' Visible ',
				'defaultChecked' => true,
			),
			array(
				'value'          => 'option-2',
				'label'          => '   ',
				'defaultChecked' => true,
			),
			array(
				'value'          => '',
				'label'          => 'Missing identity',
				'defaultChecked' => true,
			),
			array(
				'value'          => 'custom-identity',
				'label'          => '<b>Custom label</b>',
				'defaultChecked' => false,
			),
		);

		$this->assertSame(
			array(
				array(
					'value'          => 'option-1',
					'label'          => 'Visible',
					'defaultChecked' => true,
				),
				array(
					'value'          => 'custom-identity',
					'label'          => 'Custom label',
					'defaultChecked' => false,
				),
			),
			Choice_Option_Normalizer::normalize( $source, true )
		);
		$this->assertSame(
			array(
				array( 'value' => 'option-1', 'label' => 'Visible' ),
				array( 'value' => 'custom-identity', 'label' => 'Custom label' ),
			),
			Choice_Option_Normalizer::normalize( $source )
		);
	}

	/** @dataProvider unicode_text_provider */
	public function test_normalize_text_canonicalizes_unicode_whitespace( mixed $raw, string $expected ): void {
		$this->assertSame( $expected, Choice_Option_Normalizer::normalize_text( $raw ) );
	}

	/** @return array<string, array{mixed, string}> */
	public static function unicode_text_provider(): array {
		return array(
			'ascii edge trim'   => array( ' stable-value ', 'stable-value' ),
			'unicode blank'     => array( "\u{00a0}\u{2003}\u{FEFF}", '' ),
			'nbsp + em space'   => array( "team\u{00a0}\u{2003}plan", 'team plan' ),
			'narrow nbsp'       => array( "swiss\u{202f}team", 'swiss team' ),
			'non-scalar'        => array( array( 'x' ), '' ),
		);
	}

	public function test_normalize_with_context_records_omitted_values_and_canonicalizes_unicode_options(): void {
		$result = Choice_Option_Normalizer::normalize_with_context(
			array(
				array( 'value' => "team\u{00a0}\u{2003}plan", 'label' => 'Team plan' ),
				array( 'value' => "swiss\u{202f}team", 'label' => 'Swiss team' ),
				array( 'value' => 'hidden', 'label' => "\u{00a0}" ),
			)
		);

		$this->assertSame(
			array(
				'options'        => array(
					array( 'value' => 'team plan', 'label' => 'Team plan' ),
					array( 'value' => 'swiss team', 'label' => 'Swiss team' ),
				),
				'omitted_values' => array( 'hidden' ),
			),
			$result
		);
	}
}
