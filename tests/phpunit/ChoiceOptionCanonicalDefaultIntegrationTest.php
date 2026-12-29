<?php
/**
 * Choice default canonicalization integration tests (WordPress dynamic block rendering).
 *
 * Pure normalization and schema-default tests live in qa/phpunittests/Unit/features/schema/.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

final class ChoiceOptionCanonicalDefaultIntegrationTest extends Integration_Test_Case {

	public function test_standalone_choices_select_unicode_space_values_after_canonicalization(): void {
		$radio    = $this->render_registered_block(
			'pwforms/radio-buttons',
			array(
				'fieldKey'     => 'plan',
				'label'        => 'Plan',
				'defaultValue' => "team\u{00a0}\u{2003}plan",
				'options'      => array(
					array(
						'value' => "team\u{00a0}\u{2003}plan",
						'label' => 'Team plan',
					),
				),
			)
		);
		$dropdown = $this->render_registered_block(
			'pwforms/dropdown',
			array(
				'fieldKey'     => 'country',
				'label'        => 'Country',
				'defaultValue' => "swiss\u{202f}team",
				'options'      => array(
					array(
						'value' => "swiss\u{202f}team",
						'label' => 'Swiss team',
					),
				),
			)
		);

		$this->assertMatchesRegularExpression( '/value="team plan"\s+checked/', $radio );
		$this->assertMatchesRegularExpression( '/value="swiss team"\s+selected/', $dropdown );
	}

	/**
	 * @param array<string, mixed> $attributes Block attributes.
	 */
	private function render_registered_block( string $block_name, array $attributes ): string {
		return do_blocks(
			serialize_block(
				array(
					'blockName'    => $block_name,
					'attrs'        => $attributes,
					'innerBlocks'  => array(),
					'innerHTML'    => '',
					'innerContent' => array(),
				)
			)
		);
	}
}
