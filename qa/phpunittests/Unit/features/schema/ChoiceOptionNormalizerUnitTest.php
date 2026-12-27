<?php
/** Choice option normalizer unit tests. */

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
				array(
					'value' => 'option-1',
					'label' => 'Visible',
				),
				array(
					'value' => 'custom-identity',
					'label' => 'Custom label',
				),
			),
			Choice_Option_Normalizer::normalize( $source )
		);
		$this->assertSame( 'stable-value', Choice_Option_Normalizer::normalize_text( ' stable-value ' ) );
		$this->assertSame( '', Choice_Option_Normalizer::normalize_text( "\u{00a0}\u{2003}\u{FEFF}" ) );
		$this->assertSame( 'same value', Choice_Option_Normalizer::normalize_text( "same\u{00a0}\u{2003}value" ) );
		$this->assertSame(
			array(
				'options'        => array(
					array(
						'value' => 'visible',
						'label' => 'Visible',
					),
				),
				'omitted_values' => array( 'hidden' ),
			),
			Choice_Option_Normalizer::normalize_with_context(
				array(
					array(
						'value' => 'visible',
						'label' => 'Visible',
					),
					array(
						'value' => 'hidden',
						'label' => "\u{00a0}",
					),
				)
			)
		);
	}
}
