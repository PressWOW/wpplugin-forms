<?php
/**
 * Form schema parser unit tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Form_Schema_Parser;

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
							'attrs'     => array(
								'fieldKey'     => 'Full Name!',
								'label'        => '<b>Name</b>',
								'placeholder'  => 'Your name',
								'defaultValue' => 'Ada',
							),
						),
						array(
							'blockName' => 'pwforms/textfield',
							'attrs'     => array(
								'fieldKey'      => 'date',
								'label'         => 'Date',
								'inputType'     => 'date',
								'formatPattern' => 'YYYY-MM-DD',
							),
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
							'attrs'     => array(
								'fieldKey'  => 'password',
								'label'     => 'Password',
								'inputType' => 'password',
							),
						),
						array(
							'blockName' => 'pwforms/textarea',
							'attrs'     => array(
								'fieldKey'     => 'message',
								'label'        => 'Message',
								'defaultValue' => "Hello\nWorld",
							),
						),
						array(
							'blockName' => 'pwforms/single-checkbox',
							'attrs'     => array(
								'fieldKey'       => 'agree',
								'label'          => 'I agree',
								'value'          => 'yes',
								'defaultChecked' => true,
							),
						),
						array(
							'blockName' => 'pwforms/multiple-checkboxes',
							'attrs'     => array(
								'fieldKey' => 'topics',
								'label'    => 'Topics',
								'options'  => array(
									array(
										'value'          => 'alpha',
										'label'          => 'Alpha',
										'defaultChecked' => true,
									),
									array(
										'value' => '',
										'label' => 'Skipped',
									),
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
									array(
										'value' => 'basic',
										'label' => 'Basic',
									),
									array(
										'value' => 'pro',
										'label' => 'Pro',
									),
								),
							),
						),
						array(
							'blockName' => 'pwforms/dropdown',
							'attrs'     => array(
								'fieldKey'     => 'country',
								'label'        => 'Country',
								'placeholder'  => 'Choose',
								'defaultValue' => 'ch',
								'options'      => array(
									array(
										'value' => 'ch',
										'label' => 'Switzerland',
									),
								),
							),
						),
					),
				),
			)
		);

		$this->assertSame( array( 'fullname', 'date', 'amount', 'password', 'message', 'agree', 'topics', 'plan', 'country' ), array_keys( $schema ) );
		$this->assertSame( 'textfield', $schema['fullname']['type'] );
		$this->assertSame( 'Name', $schema['fullname']['label'] );
		$this->assertSame( 'password', $schema['password']['inputType'] );
		$this->assertSame( 'YYYY-MM-DD', $schema['date']['formatPattern'] );
		$this->assertSame( 'currency', $schema['amount']['inputType'] );
		$this->assertSame( ',', $schema['amount']['decimalSeparator'] );
		$this->assertSame( '.', $schema['amount']['groupingSeparator'] );
		$this->assertSame( 'CHF', $schema['amount']['currencySymbol'] );
		$this->assertSame( 'right', $schema['amount']['currencyPosition'] );
		$this->assertSame( "Hello\nWorld", $schema['message']['defaultValue'] );
		$this->assertTrue( $schema['agree']['defaultChecked'] );
		$this->assertSame(
			array(
				array(
					'value'          => 'alpha',
					'label'          => 'Alpha',
					'defaultChecked' => true,
				),
			),
			$schema['topics']['options']
		);
		$this->assertSame( 'radio-buttons', $schema['plan']['type'] );
		$this->assertSame( 'pro', $schema['plan']['defaultValue'] );
		$this->assertArrayNotHasKey( 'defaultChecked', $schema['plan']['options'][0] );
		$this->assertSame( 'dropdown', $schema['country']['type'] );
		$this->assertSame( 'Choose', $schema['country']['placeholder'] );
	}

	public function test_parse_blocks_ignores_buttons_and_unknown_blocks_but_derives_keys(): void {
		$schema = ( new Form_Schema_Parser() )->parse_blocks(
			array(
				array(
					'blockName' => 'pwforms/submit-button',
					'attrs'     => array( 'label' => 'Send' ),
				),
				array(
					'blockName'   => 'pwforms/buttons',
					'attrs'       => array(),
					'innerBlocks' => array(
						array(
							'blockName' => 'pwforms/button',
							'attrs'     => array(
								'text'   => 'Send',
								'action' => 'submit',
							),
						),
					),
				),
				array(
					'blockName' => 'pwforms/unknown-field',
					'attrs'     => array( 'fieldKey' => 'ignored' ),
				),
				// No stored fieldKey: the key is derived from the label.
				array(
					'blockName' => 'pwforms/textfield',
					'attrs'     => array( 'label' => 'No key' ),
				),
			)
		);

		// Buttons and unknown blocks are excluded; the keyless textfield is
		// included with a key derived from its label.
		$this->assertSame( array( 'no-key' ), array_keys( $schema ) );
		$this->assertSame( 'textfield', $schema['no-key']['type'] );
		$this->assertSame( 'No key', $schema['no-key']['label'] );
	}

	public function test_parse_blocks_derives_unique_keys_for_duplicate_and_empty_labels(): void {
		$schema = ( new Form_Schema_Parser() )->parse_blocks(
			array(
				array(
					'blockName' => 'pwforms/textfield',
					'attrs'     => array( 'label' => 'Email' ),
				),
				array(
					'blockName' => 'pwforms/textfield',
					'attrs'     => array( 'label' => 'Email' ),
				),
				array(
					'blockName' => 'pwforms/textfield',
					'attrs'     => array( 'label' => '' ),
				),
				array(
					'blockName' => 'pwforms/textfield',
					'attrs'     => array( 'label' => '   ' ),
				),
			)
		);

		$this->assertSame( array( 'email', 'email-2', 'field', 'field-2' ), array_keys( $schema ) );
	}

	public function test_parse_blocks_does_not_collide_derived_key_with_legacy_key(): void {
		// A later field stores the legacy key `email`; the earlier derived
		// "Email" field must yield a non-colliding key, and the legacy key is
		// honoured verbatim regardless of document order.
		$schema = ( new Form_Schema_Parser() )->parse_blocks(
			array(
				array(
					'blockName' => 'pwforms/textfield',
					'attrs'     => array( 'label' => 'Email' ),
				),
				array(
					'blockName' => 'pwforms/textfield',
					'attrs'     => array(
						'fieldKey' => 'email',
						'label'    => 'Work address',
					),
				),
			)
		);

		$this->assertContains( 'email', array_keys( $schema ) );
		$this->assertContains( 'email-2', array_keys( $schema ) );
		$this->assertSame( 'Work address', $schema['email']['label'] );
		$this->assertSame( 'Email', $schema['email-2']['label'] );
	}

	public function test_parse_blocks_ignores_invalid_multiple_checkbox_options(): void {
		$schema = ( new Form_Schema_Parser() )->parse_blocks(
			array(
				array(
					'blockName' => 'pwforms/multiple-checkboxes',
					'attrs'     => array(
						'fieldKey' => 'topics',
						'options'  => array(
							array(
								'value' => 'alpha',
								'label' => '',
							),
							array(
								'value' => '',
								'label' => 'Missing value',
							),
							array(
								'value'          => '<b>beta</b>',
								'label'          => '<em>Beta</em>',
								'defaultChecked' => true,
							),
						),
					),
				),
			)
		);

		$this->assertSame(
			array(
				array(
					'value'          => 'beta',
					'label'          => 'Beta',
					'defaultChecked' => true,
				),
			),
			$schema['topics']['options']
		);
	}

	public function test_parse_blocks_omits_incomplete_single_choices_and_clears_their_defaults(): void {
		$schema = ( new Form_Schema_Parser() )->parse_blocks(
			array(
				array(
					'blockName' => 'pwforms/radio-buttons',
					'attrs'     => array(
						'fieldKey'     => 'plan',
						'label'        => 'Plan',
						'defaultValue' => 'hidden',
						'options'      => array(
							array(
								'value' => 'visible',
								'label' => 'Visible',
							),
							array(
								'value' => 'hidden',
								'label' => '<br>',
							),
						),
					),
				),
				array(
					'blockName' => 'pwforms/dropdown',
					'attrs'     => array(
						'fieldKey'     => 'country',
						'label'        => 'Country',
						'defaultValue' => 'missing-label',
						'options'      => array(
							array(
								'value' => 'ch',
								'label' => 'Switzerland',
							),
							array(
								'value' => 'missing-label',
								'label' => '   ',
							),
						),
					),
				),
				array(
					'blockName' => 'pwforms/radio-buttons',
					'attrs'     => array(
						'fieldKey'     => 'valuefirst',
						'label'        => 'Value first',
						'defaultValue' => 'target',
						'options'      => array(
							array(
								'value' => 'target',
								'label' => 'Different label',
							),
							array(
								'value' => 'other',
								'label' => 'target',
							),
						),
					),
				),
			)
		);

		$this->assertSame(
			array(
				array(
					'value' => 'visible',
					'label' => 'Visible',
				),
			),
			$schema['plan']['options']
		);
		$this->assertSame( '', $schema['plan']['defaultValue'] );
		$this->assertTrue( $schema['plan']['defaultUnmatched'] );
		$this->assertSame(
			array(
				array(
					'value' => 'ch',
					'label' => 'Switzerland',
				),
			),
			$schema['country']['options']
		);
		$this->assertSame( '', $schema['country']['defaultValue'] );
		$this->assertTrue( $schema['country']['defaultUnmatched'] );
		$this->assertSame( 'target', $schema['valuefirst']['defaultValue'] );
	}

	public function test_omitted_identity_cannot_alias_a_surviving_legacy_label_default(): void {
		$schema = ( new Form_Schema_Parser() )->parse_blocks(
			array(
				array(
					'blockName' => 'pwforms/radio-buttons',
					'attrs'     => array(
						'fieldKey'     => 'plan',
						'label'        => 'Plan',
						'defaultValue' => 'hidden',
						'options'      => array(
							array(
								'value' => 'other',
								'label' => 'hidden',
							),
							array(
								'value' => 'hidden',
								'label' => "\u{00a0}",
							),
						),
					),
				),
				array(
					'blockName' => 'pwforms/dropdown',
					'attrs'     => array(
						'fieldKey'     => 'legacy',
						'label'        => 'Legacy',
						'defaultValue' => 'Presentation',
						'options'      => array(
							array(
								'value' => 'canonical',
								'label' => 'Presentation',
							),
						),
					),
				),
			)
		);

		$this->assertSame( '', $schema['plan']['defaultValue'] );
		$this->assertTrue( $schema['plan']['defaultUnmatched'] );
		$this->assertSame( 'canonical', $schema['legacy']['defaultValue'] );
	}

	public function test_choice_default_matches_the_canonical_unicode_space_identity(): void {
		$schema = ( new Form_Schema_Parser() )->parse_blocks(
			array(
				array(
					'blockName' => 'pwforms/radio-buttons',
					'attrs'     => array(
						'fieldKey'     => 'plan',
						'label'        => 'Plan',
						'defaultValue' => "team\u{00a0}\u{2003}plan",
						'options'      => array(
							array(
								'value' => "team\u{00a0}\u{2003}plan",
								'label' => 'Team plan',
							),
						),
					),
				),
				array(
					'blockName' => 'pwforms/dropdown',
					'attrs'     => array(
						'fieldKey'     => 'country',
						'label'        => 'Country',
						'defaultValue' => "swiss\u{202f}team",
						'options'      => array(
							array(
								'value' => "swiss\u{202f}team",
								'label' => 'Swiss team',
							),
						),
					),
				),
			)
		);

		$this->assertSame( 'team plan', $schema['plan']['options'][0]['value'] );
		$this->assertSame( 'team plan', $schema['plan']['defaultValue'] );
		$this->assertFalse( $schema['plan']['defaultUnmatched'] );
		$this->assertSame( 'swiss team', $schema['country']['options'][0]['value'] );
		$this->assertSame( 'swiss team', $schema['country']['defaultValue'] );
		$this->assertFalse( $schema['country']['defaultUnmatched'] );
	}
}
