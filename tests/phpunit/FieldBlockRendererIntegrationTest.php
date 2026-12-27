<?php
/**
 * Field block renderer integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Blocks\Field_Block_Renderer;

final class FieldBlockRendererIntegrationTest extends WP_UnitTestCase {
	/**
	 * @dataProvider provide_single_checkbox_values
	 */
	public function test_single_checkbox_preview_normalizes_its_checked_value( array $attributes, string $expected ): void {
		$html = $this->render_registered_block(
			'pwforms/single-checkbox',
			array_merge(
				array(
					'fieldKey' => 'consent',
					'label'    => 'Consent',
				),
				$attributes
			)
		);

		$this->assertStringContainsString( 'value="' . esc_attr( $expected ) . '"', $html );
	}

	/**
	 * @return array<string, array{0:array<string, string>, 1:string}>
	 */
	public function provide_single_checkbox_values(): array {
		return array(
			'missing'         => array( array(), 'yes' ),
			'blank'           => array( array( 'value' => '' ), 'yes' ),
			'whitespace-only' => array( array( 'value' => " \t " ), 'yes' ),
			'custom'          => array( array( 'value' => 'accepted' ), 'accepted' ),
		);
	}

	public function test_contact_field_previews_render_semantic_input_hints(): void {
		$email = $this->render_registered_block(
			'pwforms/textfield',
			array(
				'label'     => 'Email',
				'inputType' => 'email',
			)
		);
		$url   = $this->render_registered_block(
			'pwforms/textfield',
			array(
				'label'     => 'Website',
				'inputType' => 'url',
			)
		);
		$phone = $this->render_registered_block(
			'pwforms/textfield',
			array(
				'label'     => 'Phone',
				'inputType' => 'tel',
			)
		);

		$this->assertMatchesRegularExpression( '/type="text"\s+inputmode="email"\s+autocomplete="email"/', $email );
		$this->assertMatchesRegularExpression( '/type="text"\s+inputmode="url"\s+autocomplete="url"/', $url );
		$this->assertStringContainsString( 'type="tel"', $phone );
		$this->assertStringNotContainsString( 'inputmode=', $phone );
	}

	public function test_password_preview_discards_defaults_and_renders_normalized_autocomplete(): void {
		$password = $this->render_registered_block(
			'pwforms/textfield',
			array(
				'label'        => 'Password',
				'inputType'    => 'password',
				'defaultValue' => 'secret',
			)
		);

		$this->assertStringContainsString( 'type="password"', $password );
		$this->assertStringContainsString( 'value=""', $password );
		$this->assertStringNotContainsString( 'secret', $password );
		$this->assertStringNotContainsString( 'inputmode=', $password );
		$this->assertStringContainsString( 'autocomplete="off"', $password );
	}

	public function test_structured_field_previews_keep_text_inputs_and_format_metadata(): void {
		$date     = $this->render_registered_block(
			'pwforms/textfield',
			array(
				'fieldKey'      => 'date',
				'label'         => 'Date',
				'inputType'     => 'date',
				'formatPattern' => 'DD/MM/YYYY',
			)
		);
		$currency = $this->render_registered_block(
			'pwforms/textfield',
			array(
				'fieldKey'          => 'amount',
				'label'             => 'Amount',
				'inputType'         => 'currency',
				'decimalPlaces'     => 2,
				'decimalSeparator'  => '.',
				'groupingSeparator' => "'",
				'currencySymbol'    => 'CHF',
				'currencyPosition'  => 'left',
				'defaultValue'      => '1000.5',
			)
		);

		$this->assertStringContainsString( 'type="text"', $date );
		$this->assertStringContainsString( 'inputmode="numeric"', $date );
		$this->assertStringContainsString(
			'data-pwforms-type="date" data-pwforms-format-pattern="DD/MM/YYYY" data-pwforms-mask="__/__/____" data-pwforms-decimal-places="2" data-pwforms-decimal-separator="." data-pwforms-grouping-separator="" data-pwforms-currency-symbol="" data-pwforms-currency-position="left"',
			$date
		);
		$this->assertStringContainsString( 'Enter the date in the format DD/MM/YYYY.', $date );
		$this->assertStringContainsString( 'inputmode="decimal"', $currency );
		$this->assertStringContainsString( 'value="1&#039;000.50"', $currency );
		$this->assertMatchesRegularExpression( '/CHF<\/span>\s*<input/', $currency );
	}

	public function test_integer_preview_uses_semantic_validation_only(): void {
		$integer = $this->render_registered_block(
			'pwforms/textfield',
			array(
				'fieldKey'  => 'qty',
				'label'     => 'Qty',
				'inputType' => 'number',
			)
		);

		$this->assertStringContainsString( 'data-pwforms-type="number"', $integer );
		$this->assertStringNotContainsString( 'minlength=', $integer );
		$this->assertStringNotContainsString( 'maxlength=', $integer );
	}

	public function test_standalone_choice_defaults_match_value_before_label_and_support_formulas(): void {
		$options  = array(
			array(
				'value' => 'basic',
				'label' => 'pro',
			),
			array(
				'value' => 'pro',
				'label' => 'Professional',
			),
		);
		$radio    = $this->render_registered_block(
			'pwforms/radio-buttons',
			array(
				'label'        => 'Plan',
				'defaultValue' => 'pro',
				'options'      => $options,
			)
		);
		$dropdown = $this->render_registered_block(
			'pwforms/dropdown',
			array(
				'label'        => 'Plan',
				'defaultValue' => '="Professional"',
				'options'      => $options,
			)
		);

		$this->assertMatchesRegularExpression( '/value="pro"\s+checked/', $radio );
		$this->assertDoesNotMatchRegularExpression( '/value="basic"\s+checked/', $radio );
		$this->assertMatchesRegularExpression( '/value="pro"\s+selected/', $dropdown );
	}

	public function test_standalone_choice_previews_omit_incomplete_rows_and_their_defaults(): void {
		$options  = array(
			array(
				'value'          => 'visible',
				'label'          => 'Visible',
				'defaultChecked' => false,
			),
			array(
				'value'          => 'blank-label',
				'label'          => ' ',
				'defaultChecked' => true,
			),
			array(
				'value'          => '',
				'label'          => 'Blank value',
				'defaultChecked' => true,
			),
		);
		$multiple = $this->render_registered_block(
			'pwforms/multiple-checkboxes',
			array(
				'fieldKey' => 'topics',
				'label'    => 'Topics',
				'options'  => $options,
			)
		);
		$radio    = $this->render_registered_block(
			'pwforms/radio-buttons',
			array(
				'fieldKey'     => 'plan',
				'label'        => 'Plan',
				'defaultValue' => 'blank-label',
				'options'      => $options,
			)
		);
		$dropdown = $this->render_registered_block(
			'pwforms/dropdown',
			array(
				'fieldKey'     => 'plan',
				'label'        => 'Plan',
				'defaultValue' => 'blank-label',
				'options'      => $options,
			)
		);

		foreach ( array( $multiple, $radio, $dropdown ) as $markup ) {
			$this->assertStringContainsString( 'value="visible"', $markup );
			$this->assertStringNotContainsString( 'blank-label', $markup );
			$this->assertStringNotContainsString( 'Blank value', $markup );
		}
		$this->assertStringNotContainsString( 'checked', $multiple . $radio );
		$this->assertStringNotContainsString( 'value="visible" selected', $dropdown );
	}

	public function test_standalone_choice_default_rejects_omitted_identity_alias_but_keeps_legacy_label_fallback(): void {
		$aliased     = array(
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
		);
		$legacy      = array(
			'fieldKey'     => 'legacy',
			'label'        => 'Legacy',
			'defaultValue' => 'Presentation',
			'options'      => array(
				array(
					'value' => 'canonical',
					'label' => 'Presentation',
				),
			),
		);
		$value_first = array(
			'fieldKey'     => 'value-first',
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
		);

		$radio       = $this->render_registered_block( 'pwforms/radio-buttons', $aliased );
		$dropdown    = $this->render_registered_block( 'pwforms/dropdown', $aliased );
		$compatible  = $this->render_registered_block( 'pwforms/radio-buttons', $legacy );
		$value_match = $this->render_registered_block( 'pwforms/radio-buttons', $value_first );

		$this->assertStringNotContainsString( 'checked', $radio );
		$this->assertStringNotContainsString( 'value="other" selected', $dropdown );
		$compatible_input = new WP_HTML_Tag_Processor( $compatible );
		$this->assertTrue( $compatible_input->next_tag( 'INPUT' ) );
		$this->assertSame( 'canonical', $compatible_input->get_attribute( 'value' ) );
		$this->assertSame( 'checked', $compatible_input->get_attribute( 'checked' ) );

		$value_inputs = new WP_HTML_Tag_Processor( $value_match );
		$checked      = array();
		while ( $value_inputs->next_tag( 'INPUT' ) ) {
			$checked[ (string) $value_inputs->get_attribute( 'value' ) ] = $value_inputs->get_attribute( 'checked' );
		}
		$this->assertSame( 'checked', $checked['target'] );
		$this->assertNull( $checked['other'] );
	}

	public function test_standalone_dropdown_honors_placeholder_toggle_and_generic_text(): void {
		$options = array(
			array(
				'value' => 'ch',
				'label' => 'Switzerland',
			),
		);
		$shown   = $this->render_registered_block(
			'pwforms/dropdown',
			array(
				'label'   => 'Country',
				'options' => $options,
			)
		);
		$hidden  = $this->render_registered_block(
			'pwforms/dropdown',
			array(
				'label'           => 'Country',
				'placeholder'     => 'Must not render',
				'showPlaceholder' => false,
				'options'         => $options,
			)
		);

		$this->assertStringContainsString( '<option value="">Choose an option</option>', $shown );
		$this->assertStringNotContainsString( '<option value="">', $hidden );
		$this->assertStringNotContainsString( 'Must not render', $hidden );
	}

	public function test_standalone_dropdown_uses_inert_sentinel_for_unmatched_default_without_placeholder(): void {
		$html = $this->render_registered_block(
			'pwforms/dropdown',
			array(
				'label'           => 'Country',
				'defaultValue'    => 'missing',
				'showPlaceholder' => false,
				'options'         => array(
					array(
						'value' => 'ch',
						'label' => 'Switzerland',
					),
				),
			)
		);

		$this->assertStringContainsString( '<option value="" hidden disabled selected data-pwforms-empty-selection></option>', $html );
		$this->assertDoesNotMatchRegularExpression( '/value="ch"\s+selected/', $html );
		$this->assertStringNotContainsString( 'Choose an option', $html );

		$invalid = $this->render_parsed_block(
			'pwforms/dropdown',
			array(
				'label'           => 'Country',
				'defaultValue'    => "=\"bad\0source\"",
				'showPlaceholder' => false,
				'options'         => array(
					array(
						'value' => 'ch',
						'label' => 'Switzerland',
					),
				),
			)
		);
		$this->assertStringContainsString( '<option value="" hidden disabled selected data-pwforms-empty-selection></option>', $invalid );
		$this->assertDoesNotMatchRegularExpression( '/value="ch"\s+selected/', $invalid );
	}

	public function test_standalone_choice_formulas_keep_invalid_sources_inert(): void {
		$options = array(
			array(
				'value' => 'x',
				'label' => 'X',
			),
		);
		$sources = array( '=("unterminated)', "=\"bad\0source\"", "=\"\xC3\x28\"" );

		foreach ( $sources as $source ) {
			$radio    = $this->render_parsed_block(
				'pwforms/radio-buttons',
				array(
					'label'        => 'Radio',
					'defaultValue' => $source,
					'options'      => $options,
				)
			);
			$dropdown = $this->render_parsed_block(
				'pwforms/dropdown',
				array(
					'label'        => 'Dropdown',
					'defaultValue' => $source,
					'options'      => $options,
				)
			);

			$this->assertStringNotContainsString( 'checked', $radio );
			$this->assertStringNotContainsString( "selected='selected'", $dropdown );
			$this->assertStringNotContainsString( $source, $radio . $dropdown );
		}
	}

	public function test_standalone_previews_escape_formula_source_by_control_context(): void {
		$source = '=("</textarea><img src=x onerror=alert(1)> & \'quote\'")';
		$text   = $this->render_registered_block(
			'pwforms/textfield',
			array(
				'label'        => 'Text',
				'defaultValue' => $source,
			)
		);
		$area   = $this->render_registered_block(
			'pwforms/textarea',
			array(
				'label'        => 'Area',
				'defaultValue' => $source,
			)
		);
		$radio  = $this->render_parsed_block(
			'pwforms/radio-buttons',
			array(
				'label'        => 'Radio',
				'defaultValue' => $source,
				'options'      => array(
					array(
						'value' => 'x',
						'label' => '<img onerror=evil>Visible & safe',
					),
				),
			)
		);

		$this->assertStringNotContainsString( '<img src=x', $text );
		$this->assertStringContainsString( '&lt;img src=x onerror=alert(1)&gt;', $text );
		$this->assertStringNotContainsString( '</textarea><img', $area );
		$this->assertStringContainsString( '&lt;/textarea&gt;&lt;img src=x onerror=alert(1)&gt;', $area );
		$this->assertStringNotContainsString( 'checked', $radio );
		$radio_tags = new WP_HTML_Tag_Processor( $radio );
		$this->assertFalse( $radio_tags->next_tag( 'IMG' ) );
		$this->assertStringContainsString( 'Visible &amp; safe', $radio );
	}

	/**
	 * @dataProvider provide_field_block_slugs
	 */
	public function test_dynamic_field_wrapper_applies_core_font_size_support( string $slug ): void {
		$attributes = array( 'label' => 'Test' );
		if ( in_array( $slug, array( 'multiple-checkboxes', 'radio-buttons', 'dropdown' ), true ) ) {
			$attributes['options'] = array(
				array(
					'value' => 'alpha',
					'label' => 'Alpha',
				),
			);
		}

		$preset_attributes             = $attributes;
		$preset_attributes['fontSize'] = 'large';
		$custom_attributes             = $attributes;
		$custom_attributes['style']    = array(
			'typography' => array( 'fontSize' => '30px' ),
		);

		$preset = do_blocks(
			sprintf(
				'<!-- wp:pwforms/%1$s %2$s /-->',
				$slug,
				wp_json_encode( $preset_attributes )
			)
		);
		$custom = do_blocks(
			sprintf(
				'<!-- wp:pwforms/%1$s %2$s /-->',
				$slug,
				wp_json_encode( $custom_attributes )
			)
		);

		$this->assertStringContainsString( 'wp-block-pwforms-' . $slug, $preset );
		$this->assertStringContainsString( 'has-large-font-size', $preset );
		$this->assertStringContainsString( 'wp-block-pwforms-' . $slug, $custom );
		$this->assertMatchesRegularExpression( '/style="[^"]*font-size:[^"]+"/', $custom );
	}

	/**
	 * @return array<string, array{0:string}>
	 */
	public function provide_field_block_slugs(): array {
		return array(
			'textfield'           => array( 'textfield' ),
			'textarea'            => array( 'textarea' ),
			'single-checkbox'     => array( 'single-checkbox' ),
			'multiple-checkboxes' => array( 'multiple-checkboxes' ),
			'radio-buttons'       => array( 'radio-buttons' ),
			'dropdown'            => array( 'dropdown' ),
		);
	}

	public function test_render_callback_outputs_supported_field_previews(): void {
		$cases = array(
			'pwforms/textfield'           => array(
				'fieldKey'     => 'name',
				'label'        => 'Name',
				'placeholder'  => 'Your name',
				'defaultValue' => 'Ada',
			),
			'pwforms/textarea'            => array(
				'fieldKey'     => 'message',
				'label'        => 'Message',
				'placeholder'  => 'Your message',
				'defaultValue' => "Hello\nWorld",
			),
			'pwforms/single-checkbox'     => array(
				'fieldKey'       => 'agree',
				'label'          => 'I agree',
				'value'          => 'yes',
				'defaultChecked' => true,
			),
			'pwforms/multiple-checkboxes' => array(
				'fieldKey' => 'topics',
				'label'    => 'Topics',
				'options'  => array(
					array(
						'value'          => 'alpha',
						'label'          => 'Alpha',
						'defaultChecked' => true,
					),
				),
			),
			'pwforms/radio-buttons'       => array(
				'fieldKey'     => 'plan',
				'label'        => 'Plan',
				'defaultValue' => 'pro',
				'options'      => array(
					array(
						'value' => 'pro',
						'label' => 'Pro',
					),
				),
			),
			'pwforms/dropdown'            => array(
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
			'pwforms/submit-button'       => array(
				'label' => 'Send',
				'align' => 'right',
			),
			'pwforms/button'              => array(
				'text'   => 'Clear',
				'action' => 'reset',
			),
		);

		foreach ( $cases as $block_name => $attributes ) {
			$html = $this->render_registered_block( $block_name, $attributes );

			$this->assertNotSame( '', $html, $block_name );
			$this->assertStringContainsString( 'pwforms-', $html, $block_name );
		}
	}

	public function test_dropdown_default_value_selects_only_the_matching_option(): void {
		$attributes = array(
			'fieldKey'     => 'country',
			'label'        => 'Country',
			'defaultValue' => 'de',
			'options'      => array(
				array(
					'value' => 'ch',
					'label' => 'Switzerland',
				),
				array(
					'value' => 'de',
					'label' => 'Germany',
				),
			),
		);

		$selected_html = $this->render_registered_block( 'pwforms/dropdown', $attributes );

		$this->assertSame(
			1,
			substr_count( $selected_html, "selected='selected'" )
		);
		$this->assertMatchesRegularExpression(
			'/<option value="de"\s+selected=\'selected\'>/',
			$selected_html
		);
		$this->assertDoesNotMatchRegularExpression(
			'/<option value="ch"\s+selected=\'selected\'>/',
			$selected_html
		);

		$attributes['defaultValue'] = '';
		$empty_html                 = $this->render_registered_block( 'pwforms/dropdown', $attributes );

		$this->assertSame(
			0,
			substr_count( $empty_html, "selected='selected'" )
		);
	}

	public function test_render_callback_derives_key_from_label_when_field_key_absent(): void {
		// No stored fieldKey: the preview derives the name from the label.
		$html = $this->render_registered_block( 'pwforms/textfield', array( 'label' => 'Full Name' ) );

		$this->assertStringContainsString( 'name="full-name"', $html );

		// Empty label still renders with the `field` fallback name.
		$blank = $this->render_registered_block( 'pwforms/textfield', array( 'label' => '' ) );

		$this->assertStringContainsString( 'name="field"', $blank );
	}

	public function test_render_callback_honours_stored_legacy_field_key(): void {
		$html = $this->render_registered_block(
			'pwforms/textfield',
			array(
				'fieldKey' => 'legacy_key',
				'label'    => 'Different Label',
			)
		);

		$this->assertStringContainsString( 'name="legacy_key"', $html );
	}

	public function test_render_callback_returns_empty_for_unknown_block(): void {
		$renderer = new Field_Block_Renderer();

		$this->assertSame(
			'',
			$renderer->render_callback(
				array(),
				'',
				new WP_Block(
					array(
						'blockName' => 'core/paragraph',
						'attrs'     => array(),
					)
				)
			)
		);
	}

	public function test_empty_buttons_parent_does_not_add_an_implicit_submit_button(): void {
		$html = do_blocks(
			'<!-- wp:pwforms/buttons --><!-- /wp:pwforms/buttons -->'
		);

		$this->assertStringContainsString( 'wp-block-buttons', $html );
		$this->assertSame( 1, substr_count( $html, 'data-pwforms-validation-message' ) );
		$this->assertLessThan(
			strpos( $html, 'class="wp-block-buttons"' ),
			strpos( $html, 'data-pwforms-validation-message' )
		);
		$this->assertStringNotContainsString( 'data-pwforms-action=', $html );
		$this->assertStringNotContainsString( '>Submit<', $html );
	}

	public function test_unknown_button_action_renders_as_submit_without_rewriting_source(): void {
		$content = '<!-- wp:pwforms/buttons -->'
			. '<!-- wp:pwforms/button {"text":"Send","action":"unexpected"} /-->'
			. '<!-- /wp:pwforms/buttons -->';
		$html    = do_blocks( $content );
		$blocks  = parse_blocks( $content );

		$this->assertStringContainsString(
			'<div class="wp-block-button"><button class="wp-block-button__link wp-element-button pwforms-submit__button" type="submit" data-pwforms-action="submit">Send</button></div>',
			$html
		);
		$this->assertSame(
			'unexpected',
			$blocks[0]['innerBlocks'][0]['attrs']['action']
		);
	}

	/**
	 * Render a registered dynamic block through Core so block-support state exists.
	 *
	 * @param string               $block_name Block name.
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return string Rendered block markup.
	 */
	private function render_registered_block( string $block_name, array $attributes ): string {
		$serialized = serialize_block(
			array(
				'blockName'    => $block_name,
				'attrs'        => $attributes,
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);

		return do_blocks( $serialized );
	}

	/**
	 * Render parsed attributes without JSON serialization rewriting source bytes.
	 *
	 * @param string               $block_name Block name.
	 * @param array<string, mixed> $attributes Block attributes.
	 */
	private function render_parsed_block( string $block_name, array $attributes ): string {
		return render_block(
			array(
				'blockName'    => $block_name,
				'attrs'        => $attributes,
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
	}
}
