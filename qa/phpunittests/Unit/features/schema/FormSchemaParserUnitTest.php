<?php
/**
 * Form schema parser unit tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Formulas\Field_Default_Resolver;

final class FormSchemaParserUnitTest extends TestCase {

	public function test_parse_blocks_normalizes_all_supported_field_types(): void {
		$schema = ( new Form_Schema_Parser() )->parse_blocks(
			array(
				array(
					'blockName'   => 'core/group',
					'attrs'       => array(),
					'innerBlocks' => array(
						array(
							'blockName' => 'pwforms/textfield',
							'attrs'     => array( 'fieldKey' => 'Full Name!', 'label' => '<b>Name</b>', 'placeholder' => 'Your name', 'defaultValue' => 'Ada' ),
						),
						array(
							'blockName' => 'pwforms/textfield',
							'attrs'     => array( 'fieldKey' => 'date', 'label' => 'Date', 'inputType' => 'date', 'formatPattern' => 'YYYY-MM-DD' ),
						),
						array(
							'blockName' => 'pwforms/textfield',
							'attrs'     => array(
								'fieldKey'          => 'amount',
								'label'             => 'Amount',
								'inputType'         => 'currency',
								'decimalPlaces'     => 2,
								'decimalSeparator'  => ',',
								'groupingSeparator' => '.',
								'currencySymbol'    => 'CHF',
								'currencyPosition'  => 'right',
							),
						),
						array(
							'blockName' => 'pwforms/textfield',
							'attrs'     => array( 'fieldKey' => 'password', 'label' => 'Password', 'inputType' => 'password', 'defaultValue' => '=%other%', 'autocomplete' => 'hostile-token' ),
						),
						array(
							'blockName' => 'pwforms/textarea',
							'attrs'     => array( 'fieldKey' => 'message', 'label' => 'Message', 'defaultValue' => "Hello\nWorld" ),
						),
						array(
							'blockName' => 'pwforms/single-checkbox',
							'attrs'     => array( 'fieldKey' => 'agree', 'label' => 'I agree', 'value' => 'yes', 'defaultChecked' => true ),
						),
						array(
							'blockName' => 'pwforms/multiple-checkboxes',
							'attrs'     => array(
								'fieldKey' => 'topics',
								'label'    => 'Topics',
								'options'  => array(
									array( 'value' => 'alpha', 'label' => 'Alpha', 'defaultChecked' => true ),
									array( 'value' => '', 'label' => 'Skipped' ),
									'not an option',
								),
							),
						),
						array(
							'blockName' => 'pwforms/radio-buttons',
							'attrs'     => array(
								'fieldKey'     => 'plan',
								'label'        => 'Plan',
								'defaultValue' => 'pro',
								'options'      => array(
									array( 'value' => 'basic', 'label' => 'Basic' ),
									array( 'value' => 'pro', 'label' => 'Pro' ),
								),
							),
						),
						array(
							'blockName' => 'pwforms/dropdown',
							'attrs'     => array(
								'fieldKey'        => 'country',
								'label'           => 'Country',
								'placeholder'     => 'Choose',
								'showPlaceholder' => false,
								'defaultValue'    => 'ch',
								'options'         => array( array( 'value' => 'ch', 'label' => 'Switzerland' ) ),
							),
						),
					),
				),
			)
		);

		$this->assertSame( array( 'fullname', 'date', 'amount', 'password', 'message', 'agree', 'topics', 'plan', 'country' ), array_keys( $schema ) );
		$this->assertSame( 'Name', $schema['fullname']['label'] );
		$this->assertSame( 'YYYY-MM-DD', $schema['date']['formatPattern'] );
		$this->assertSame( 'CHF', $schema['amount']['currencySymbol'] );
		$this->assertSame( 'right', $schema['amount']['currencyPosition'] );
		$this->assertSame( '', $schema['password']['defaultValue'] );
		$this->assertFalse( $schema['password']['calculated'] );
		$this->assertSame( 'off', $schema['password']['autocomplete'] );
		$this->assertSame( "Hello\nWorld", $schema['message']['defaultValue'] );
		$this->assertTrue( $schema['agree']['defaultChecked'] );
		$this->assertSame( array( array( 'value' => 'alpha', 'label' => 'Alpha', 'defaultChecked' => true ) ), $schema['topics']['options'] );
		$this->assertSame( 'pro', $schema['plan']['defaultValue'] );
		$this->assertArrayNotHasKey( 'defaultChecked', $schema['plan']['options'][0] );
		$this->assertFalse( $schema['country']['showPlaceholder'] );
		$this->assertSame( 'Choose', $schema['country']['placeholder'] );
	}

	public function test_parse_blocks_ignores_buttons_and_unknown_blocks_and_assigns_unique_keys(): void {
		$parser = new Form_Schema_Parser();

		$filtered = $parser->parse_blocks(
			array(
				array(
					'blockName'   => 'pwforms/buttons',
					'attrs'       => array(),
					'innerBlocks' => array(
						array( 'blockName' => 'pwforms/button', 'attrs' => array( 'text' => 'Send', 'action' => 'submit' ) ),
					),
				),
				array( 'blockName' => 'pwforms/unknown-field', 'attrs' => array( 'fieldKey' => 'ignored' ) ),
				array( 'blockName' => 'pwforms/textfield', 'attrs' => array( 'label' => 'No key' ) ),
			)
		);
		$this->assertSame( array( 'no-key' ), array_keys( $filtered ) );

		$dedup = $parser->parse_blocks(
			array(
				array( 'blockName' => 'pwforms/textfield', 'attrs' => array( 'label' => 'Email' ) ),
				array( 'blockName' => 'pwforms/textfield', 'attrs' => array( 'label' => 'Email' ) ),
				array( 'blockName' => 'pwforms/textfield', 'attrs' => array( 'label' => '' ) ),
				array( 'blockName' => 'pwforms/textfield', 'attrs' => array( 'label' => '   ' ) ),
			)
		);
		$this->assertSame( array( 'email', 'email-2', 'field', 'field-2' ), array_keys( $dedup ) );

		$legacy = $parser->parse_blocks(
			array(
				array( 'blockName' => 'pwforms/textfield', 'attrs' => array( 'label' => 'Email' ) ),
				array( 'blockName' => 'pwforms/textfield', 'attrs' => array( 'fieldKey' => 'email', 'label' => 'Work address' ) ),
			)
		);
		$this->assertSame( 'Work address', $legacy['email']['label'] );
		$this->assertSame( 'Email', $legacy['email-2']['label'] );

		// describe_fields() assigns keys and sanitizes labels cleanly.
		$described = $parser->describe_fields(
			array(
				array( 'name' => 'pwforms/textfield', 'label' => '<b>Email</b>', 'inputType' => 'email' ),
				array( 'name' => 'pwforms/textfield', 'label' => 'Email', 'inputType' => 'email' ),
			)
		);
		$this->assertSame( array( 'email', 'email-2' ), array_column( $described, 'key' ) );
		$this->assertSame( 'Email', $described[0]['label'] );
	}

	public function test_choice_normalization_omits_incomplete_options_and_matches_canonical_unicode_defaults(): void {
		$schema = ( new Form_Schema_Parser() )->parse_blocks(
			array(
				array(
					'blockName' => 'pwforms/multiple-checkboxes',
					'attrs'     => array(
						'fieldKey' => 'topics',
						'options'  => array(
							array( 'value' => 'alpha', 'label' => '' ),
							array( 'value' => '', 'label' => 'Missing value' ),
							array( 'value' => '<b>beta</b>', 'label' => '<em>Beta</em>', 'defaultChecked' => true ),
						),
					),
				),
				array(
					'blockName' => 'pwforms/radio-buttons',
					'attrs'     => array(
						'fieldKey'     => 'plan',
						'label'        => 'Plan',
						'defaultValue' => 'hidden',
						'options'      => array(
							array( 'value' => 'other', 'label' => 'hidden' ),
							array( 'value' => 'hidden', 'label' => "\u{00a0}" ),
						),
					),
				),
				array(
					'blockName' => 'pwforms/dropdown',
					'attrs'     => array(
						'fieldKey'     => 'legacy',
						'label'        => 'Legacy',
						'defaultValue' => 'Presentation',
						'options'      => array( array( 'value' => 'canonical', 'label' => 'Presentation' ) ),
					),
				),
				array(
					'blockName' => 'pwforms/radio-buttons',
					'attrs'     => array(
						'fieldKey'     => 'unicode-radio',
						'label'        => 'Unicode radio',
						'defaultValue' => "team\u{00a0}\u{2003}plan",
						'options'      => array( array( 'value' => "team\u{00a0}\u{2003}plan", 'label' => 'Team plan' ) ),
					),
				),
				array(
					'blockName' => 'pwforms/dropdown',
					'attrs'     => array(
						'fieldKey'     => 'unicode-drop',
						'label'        => 'Unicode drop',
						'defaultValue' => "swiss\u{202f}team",
						'options'      => array( array( 'value' => "swiss\u{202f}team", 'label' => 'Swiss team' ) ),
					),
				),
			)
		);

		$this->assertSame( array( array( 'value' => 'beta', 'label' => 'Beta', 'defaultChecked' => true ) ), $schema['topics']['options'] );
		$this->assertSame( '', $schema['plan']['defaultValue'] );
		$this->assertTrue( $schema['plan']['defaultUnmatched'] );
		$this->assertSame( 'canonical', $schema['legacy']['defaultValue'] );
		$this->assertSame( 'team plan', $schema['unicode-radio']['defaultValue'] );
		$this->assertFalse( $schema['unicode-radio']['defaultUnmatched'] );
		$this->assertSame( 'swiss team', $schema['unicode-drop']['defaultValue'] );
		$this->assertFalse( $schema['unicode-drop']['defaultUnmatched'] );
		$this->assertTrue( $schema['unicode-drop']['showPlaceholder'] );
	}

	public function test_single_checkbox_repairs_blank_values_and_preserves_custom_value(): void {
		$schema = ( new Form_Schema_Parser() )->parse_blocks(
			array(
				array( 'blockName' => 'pwforms/single-checkbox', 'attrs' => array( 'fieldKey' => 'missing', 'label' => 'Missing' ) ),
				array( 'blockName' => 'pwforms/single-checkbox', 'attrs' => array( 'fieldKey' => 'empty', 'label' => 'Empty', 'value' => '' ) ),
				array( 'blockName' => 'pwforms/single-checkbox', 'attrs' => array( 'fieldKey' => 'ws', 'label' => 'WS', 'value' => " \t " ) ),
				array( 'blockName' => 'pwforms/single-checkbox', 'attrs' => array( 'fieldKey' => 'custom', 'label' => 'Custom', 'value' => 'accepted' ) ),
			)
		);

		$this->assertSame( 'yes', $schema['missing']['value'] );
		$this->assertSame( 'yes', $schema['empty']['value'] );
		$this->assertSame( 'yes', $schema['ws']['value'] );
		$this->assertSame( 'accepted', $schema['custom']['value'] );
	}

	public function test_formula_defaults_lazy_branches_unsafe_sources_and_visibility_conditions(): void {
		$blocks = array(
			array(
				'blockName'   => 'pwforms/page',
				'attrs'       => array( 'pageIndex' => 0, 'visibilityCondition' => '=%prior% == "yes"' ),
				'innerBlocks' => array(
					array( 'blockName' => 'pwforms/textfield', 'attrs' => array( 'fieldKey' => 'quantity', 'label' => 'Quantity', 'defaultValue' => '2', 'visibilityCondition' => '=true' ) ),
					array( 'blockName' => 'pwforms/textfield', 'attrs' => array( 'fieldKey' => 'double', 'label' => 'Double', 'defaultValue' => '=%quantity% * 2', 'visibilityCondition' => '' ) ),
					array( 'blockName' => 'pwforms/textfield', 'attrs' => array( 'fieldKey' => 'clock', 'label' => 'Clock', 'defaultValue' => '=today()' ) ),
					array( 'blockName' => 'pwforms/textfield', 'attrs' => array( 'fieldKey' => 'path', 'label' => 'Path', 'defaultValue' => 'fixed%2Fpath?q=%quantity%' ) ),
				),
			),
			array(
				'blockName'   => 'pwforms/page',
				'attrs'       => array( 'pageIndex' => 1, 'pageKey' => 'details' ),
				'innerBlocks' => array(
					array( 'blockName' => 'pwforms/textarea', 'attrs' => array( 'fieldKey' => 'summary', 'label' => 'Summary', 'defaultValue' => 'Total: (=%double% + 1)' ) ),
					array( 'blockName' => 'pwforms/radio-buttons', 'attrs' => array( 'fieldKey' => 'plan', 'label' => 'Plan', 'defaultValue' => 'Pro', 'options' => array( array( 'value' => 'pro', 'label' => 'Pro' ) ) ) ),
					array( 'blockName' => 'pwforms/dropdown', 'attrs' => array( 'fieldKey' => 'copy', 'label' => 'Copy', 'defaultValue' => '%plan%', 'options' => array( array( 'value' => 'pro', 'label' => 'Professional' ) ) ) ),
				),
			),
		);

		$parser = new Form_Schema_Parser();
		$schema = $parser->parse_blocks( $blocks );

		$this->assertSame( '4', $schema['double']['defaultValue'] );
		$this->assertSame( '=%quantity% * 2', $schema['double']['authoredDefault'] );
		$this->assertSame( array( 'quantity' ), $schema['double']['dependencies'] );
		$this->assertTrue( $schema['double']['calculated'] );
		$this->assertSame( 1, $schema['double']['position'] );
		$this->assertSame( 'formula_unknown_function', $schema['clock']['formulaError'] );
		$this->assertSame( 'fixed%2Fpath?q=2', $schema['path']['defaultValue'] );
		$this->assertSame( 'Total: 5', $schema['summary']['defaultValue'] );
		$this->assertSame( 1, $schema['summary']['page'] );
		$this->assertSame( 'pro', $schema['copy']['defaultValue'] );
		$this->assertSame( '=true', $schema['quantity']['visibilityCondition'] );
		$this->assertArrayNotHasKey( 'visibilityCondition', $schema['double'] );

		// Paged view matches document-order keys and omits empty visibility conditions.
		$pages = $parser->parse_pages_blocks( $blocks );
		$this->assertCount( 2, $pages );
		$this->assertSame( array( 'index', 'page_key', 'field_keys', 'visibilityCondition' ), array_keys( $pages[0] ) );
		$this->assertSame( 'details', $pages[1]['page_key'] );
		$this->assertArrayNotHasKey( 'visibilityCondition', $pages[1] );
		$this->assertSame( array_keys( $schema ), array_merge( $pages[0]['field_keys'], $pages[1]['field_keys'] ) );

		// Unpaged blocks synthesize one implicit page.
		$implicit = $parser->parse_pages_blocks(
			array( array( 'blockName' => 'pwforms/textfield', 'attrs' => array( 'fieldKey' => 'only', 'label' => 'Only' ) ) )
		);
		$this->assertSame( array( array( 'index' => 0, 'page_key' => 'page-0', 'field_keys' => array( 'only' ) ) ), $implicit );
	}

	public function test_inert_references_lazy_branches_and_unsafe_sources(): void {
		$blocks = array(
			array( 'blockName' => 'pwforms/textfield', 'attrs' => array( 'fieldKey' => 'forward', 'defaultValue' => '=%later%' ) ),
			array( 'blockName' => 'pwforms/textfield', 'attrs' => array( 'fieldKey' => 'unknown', 'defaultValue' => '=(%missing%)' ) ),
			array( 'blockName' => 'pwforms/textfield', 'attrs' => array( 'fieldKey' => 'self', 'defaultValue' => '=%self% + 1' ) ),
			array( 'blockName' => 'pwforms/textfield', 'attrs' => array( 'fieldKey' => 'lazy-bad', 'defaultValue' => '=if(true, 7, %missing%)' ) ),
			array( 'blockName' => 'pwforms/textfield', 'attrs' => array( 'fieldKey' => 'lazy-runtime', 'defaultValue' => '=if(true, 7, 1 / 0)' ) ),
			array( 'blockName' => 'pwforms/textfield', 'attrs' => array( 'fieldKey' => 'later', 'defaultValue' => '10' ) ),
			array( 'blockName' => 'pwforms/textarea', 'attrs' => array( 'fieldKey' => 'nul', 'defaultValue' => "=\"bad\0source\"" ) ),
			array( 'blockName' => 'pwforms/textfield', 'attrs' => array( 'fieldKey' => 'utf8', 'defaultValue' => "=\"\xC3\x28\"" ) ),
			array( 'blockName' => 'pwforms/textfield', 'attrs' => array( 'fieldKey' => 'invalid-literal', 'defaultValue' => "literal\0source" ) ),
			array(
				'blockName' => 'pwforms/dropdown',
				'attrs'     => array(
					'fieldKey'     => 'country',
					'defaultValue' => "=\"bad\0source\"",
					'options'      => array( array( 'value' => 'ch', 'label' => 'Switzerland' ) ),
				),
			),
		);

		$schema   = ( new Form_Schema_Parser() )->parse_blocks( $blocks );
		$resolver = new Field_Default_Resolver();

		$this->assertSame( 'formula_forward_reference', $schema['forward']['referenceError'] );
		$this->assertSame( 'formula_unknown_variable', $schema['unknown']['referenceError'] );
		$this->assertSame( 'formula_self_reference', $schema['self']['referenceError'] );
		$this->assertSame( 'formula_unknown_variable', $schema['lazy-bad']['referenceError'] );
		$this->assertSame( '', $resolver->calculate_value( $schema['lazy-bad'], array(), array() ) );
		$this->assertNull( $schema['lazy-runtime']['referenceError'] );
		$this->assertSame( '7', $schema['lazy-runtime']['defaultValue'] );
		$this->assertSame( '7', $resolver->calculate_value( $schema['lazy-runtime'], array(), array() ) );

		foreach ( array( 'nul', 'utf8', 'country' ) as $key ) {
			$this->assertTrue( $schema[ $key ]['calculated'], $key );
			$this->assertSame( '', $schema[ $key ]['authoredDefault'], $key );
			$this->assertSame( 'formula_invalid_source', $schema[ $key ]['formulaError'], $key );
		}
		$this->assertTrue( $schema['country']['defaultUnmatched'] );
		$this->assertFalse( $schema['invalid-literal']['calculated'] );
		$this->assertSame( 'formula_invalid_source', $schema['invalid-literal']['formulaError'] );
	}

	/**
	 * @dataProvider structured_dependency_provider
	 *
	 * @param array<string, mixed> $source Source field attrs.
	 * @param array<string, mixed> $target Target field attrs.
	 */
	public function test_structured_defaults_canonicalize_before_dependent_formulas( array $source, array $target, string $expected ): void {
		$schema = ( new Form_Schema_Parser() )->parse_blocks(
			array(
				array( 'blockName' => 'pwforms/textfield', 'attrs' => array_merge( array( 'fieldKey' => 'source', 'label' => 'Source' ), $source ) ),
				array( 'blockName' => 'pwforms/textfield', 'attrs' => array_merge( array( 'fieldKey' => 'copy', 'label' => 'Copy', 'defaultValue' => '=(%Source%)' ), $target ) ),
			)
		);

		$this->assertSame( $expected, $schema['source']['defaultValue'] );
		$this->assertSame( $expected, $schema['copy']['defaultValue'] );
	}

	/** @return array<string, array{array<string, mixed>, array<string, mixed>, string}> */
	public static function structured_dependency_provider(): array {
		return array(
			'decimal'  => array(
				array( 'inputType' => 'decimal', 'decimalSeparator' => ',', 'defaultValue' => '1,5' ),
				array( 'inputType' => 'decimal' ),
				'1.5',
			),
			'currency' => array(
				array( 'inputType' => 'currency', 'decimalSeparator' => ',', 'groupingSeparator' => ' ', 'currencySymbol' => 'CHF', 'defaultValue' => 'CHF 1 234,50' ),
				array( 'inputType' => 'currency', 'decimalSeparator' => ',', 'groupingSeparator' => ' ', 'currencySymbol' => 'CHF' ),
				'1234.5',
			),
			'date'     => array(
				array( 'inputType' => 'date', 'formatPattern' => 'DD.MM.YYYY', 'defaultValue' => '29.02.2024' ),
				array( 'inputType' => 'date', 'formatPattern' => 'DD/MM/YYYY' ),
				'2024-02-29',
			),
			'time'     => array(
				array( 'inputType' => 'time', 'formatPattern' => 'HH:MM AM/PM', 'defaultValue' => '0930PM' ),
				array( 'inputType' => 'time', 'formatPattern' => 'HH.MM' ),
				'21:30',
			),
		);
	}

	public function test_invalid_structured_defaults_preserve_sanitized_format_evidence(): void {
		$schema = ( new Form_Schema_Parser() )->parse_blocks(
			array(
				array( 'blockName' => 'pwforms/textfield', 'attrs' => array( 'fieldKey' => 'ordinary', 'label' => 'Ordinary', 'inputType' => 'decimal', 'decimalPlaces' => 2, 'defaultValue' => '<b>1.234</b>' ) ),
				array( 'blockName' => 'pwforms/textfield', 'attrs' => array( 'fieldKey' => 'calculated', 'label' => 'Calculated', 'inputType' => 'date', 'formatPattern' => 'YYYY-MM-DD', 'defaultValue' => '="not-a-date"' ) ),
			)
		);

		$this->assertSame( '1.234', $schema['ordinary']['defaultValue'] );
		$this->assertSame( 'not-a-date', $schema['calculated']['defaultValue'] );
	}
}
