<?php
/**
 * Form renderer integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Schema_Parser;

final class FormRendererIntegrationTest extends WP_UnitTestCase {
	public function test_render_uses_document_order_to_disable_only_impossible_pagination_actions_and_preserve_labels(): void {
		$content = '<!-- wp:pwforms/page {"pageIndex":7} -->'
			. '<!-- wp:pwforms/buttons -->'
			. '<!-- wp:pwforms/button {"text":"First Back","action":"previous"} /-->'
			. '<!-- wp:pwforms/button {"text":"First Continue","action":"next"} /-->'
			. '<!-- wp:pwforms/button {"text":"First Send","action":"submit"} /-->'
			. '<!-- wp:pwforms/button {"text":"First Clear","action":"reset"} /-->'
			. '<!-- /wp:pwforms/buttons -->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":3} -->'
			. '<!-- wp:pwforms/buttons -->'
			. '<!-- wp:pwforms/button {"text":"Last Back","action":"previous"} /-->'
			. '<!-- wp:pwforms/button {"text":"Last Continue","action":"next"} /-->'
			. '<!-- wp:pwforms/button {"text":"Last Send","action":"submit"} /-->'
			. '<!-- /wp:pwforms/buttons -->'
			. '<!-- /wp:pwforms/page -->';
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => $content,
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertStringContainsString( 'data-pwforms-action="previous" disabled aria-disabled="true" data-pwforms-action-unavailable="no-previous-page">First Back</button>', $html );
		$this->assertStringContainsString( 'data-pwforms-action="next">First Continue</button>', $html );
		$this->assertStringContainsString( 'data-pwforms-action="previous">Last Back</button>', $html );
		$this->assertStringContainsString( 'data-pwforms-action="next" disabled aria-disabled="true" data-pwforms-action-unavailable="no-next-page">Last Continue</button>', $html );
		$this->assertStringContainsString( 'data-pwforms-action="submit">First Send</button>', $html );
		$this->assertStringContainsString( 'data-pwforms-action="reset">First Clear</button>', $html );
		$this->assertStringContainsString( 'data-pwforms-action="submit">Last Send</button>', $html );
	}

	public function test_render_disables_next_and_previous_on_single_authored_page(): void {
		$content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/buttons -->'
			. '<!-- wp:pwforms/button {"text":"Only Back","action":"previous"} /-->'
			. '<!-- wp:pwforms/button {"text":"Only Continue","action":"next"} /-->'
			. '<!-- /wp:pwforms/buttons -->'
			. '<!-- /wp:pwforms/page -->';
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => $content,
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertStringContainsString( 'data-pwforms-action="previous" disabled aria-disabled="true" data-pwforms-action-unavailable="no-previous-page">Only Back</button>', $html );
		$this->assertStringContainsString( 'data-pwforms-action="next" disabled aria-disabled="true" data-pwforms-action-unavailable="no-next-page">Only Continue</button>', $html );
	}

	public function test_render_names_each_form_from_its_saved_title_without_label_reference_ids(): void {
		$contact_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Contact & Support',
				'post_content' => '<!-- wp:pwforms/textfield {"label":"Name"} /-->',
			)
		);
		$quote_id   = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Request "A Quote"',
				'post_content' => '<!-- wp:pwforms/textfield {"label":"Email"} /-->',
			)
		);
		$renderer   = new Form_Renderer( new Form_Schema_Parser() );

		$html = $renderer->render( $contact_id ) . $renderer->render( $quote_id );

		$this->assertStringContainsString( 'aria-label="Contact &amp; Support"', $html );
		$this->assertStringContainsString( 'aria-label="Request &#8220;A Quote&#8221;"', $html );
		$this->assertStringNotContainsString( 'aria-labelledby=', $html );
		$this->assertSame( 2, substr_count( $html, '<form' ) );
	}

	public function test_render_uses_the_projected_title_for_first_page_preview(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => '[de]Kontakt[/de][en]Contact[/en]',
				'post_content' => '<!-- wp:pwforms/textfield {"label":"Name"} /-->',
			)
		);
		$project_title = static fn( string $title, int $post_id ): string => $form_id === $post_id ? 'Kontakt' : $title;
		add_filter( 'the_title', $project_title, 10, 2 );

		try {
			$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id, true, true );
		} finally {
			remove_filter( 'the_title', $project_title, 10 );
		}

		$this->assertStringContainsString( 'aria-label="Kontakt"', $html );
		$this->assertStringNotContainsString( '[de]Kontakt[/de]', $html );
	}

	public function test_render_emits_semantic_and_compiled_validation_rules_without_executable_markup(): void {
		global $wpdb;

		$content = '<!-- wp:pwforms/textfield ' . wp_json_encode(
			array(
				'fieldKey'        => 'quote',
				'label'           => 'Quote',
				'validationRules' => array(
					array(
						'id'          => '00000000-0000-4000-8000-000000000001',
						'type'        => 'custom_formula',
						'parameters'  => array( 'formula' => '=%value% == "</script>\\\\quoted"' ),
						'messageMode' => 'custom',
						'message'     => '</script><script>alert(1)</script>',
					),
				),
			)
		) . ' /-->';
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => '',
			)
		);
		$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $form_id ), array( '%s' ), array( '%d' ) );
		clean_post_cache( $form_id );

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertStringContainsString( '"validationRules"', $html );
		$this->assertStringContainsString( '"compiledValidationRules"', $html );
		$this->assertStringContainsString( '\\u003C\\/script\\u003E', $html );
		$this->assertStringNotContainsString( '</script><script>alert(1)</script>', $html );
		$this->assertSame( 1, preg_match( '#<script type="application/json" data-pwforms-schema>(.*?)</script>#s', $html, $matches ) );
		$schema = json_decode( $matches[1], true, 512, JSON_THROW_ON_ERROR );
		$this->assertSame( array( 'id', 'type', 'predicate', 'message', 'dependencies' ), array_keys( $schema[0]['compiledValidationRules'][0] ) );
		$this->assertStringContainsString( '<div class="pwforms-field__error"', $html );
		$this->assertStringNotContainsString( '<span class="pwforms-field__error"', $html );
		$this->assertStringNotContainsString( '<ul class="pwforms-field__errors"', $html );
	}

	public function test_nested_core_layout_fields_use_the_same_validation_markup_as_direct_fields(): void {
		$required = array(
			array(
				'id'          => '00000000-0000-4000-8000-000000000001',
				'type'        => 'required',
				'parameters'  => array(),
				'messageMode' => 'default',
				'message'     => '',
			),
		);
		$field    = static fn( string $key, string $label ): string => wp_json_encode(
			array(
				'fieldKey'        => $key,
				'label'           => $label,
				'validationRules' => $required,
			)
		);
		$content  = '<!-- wp:core/group --><div class="wp-block-group">'
			. '<!-- wp:pwforms/textfield ' . $field( 'nested-text', 'Text' ) . ' /-->'
			. '<!-- wp:pwforms/textarea ' . $field( 'nested-area', 'Area' ) . ' /-->'
			. '<!-- wp:pwforms/single-checkbox ' . $field( 'nested-consent', 'Consent' ) . ' /-->'
			. '</div><!-- /wp:core/group -->'
			. '<!-- wp:core/columns --><div class="wp-block-columns">'
			. '<!-- wp:core/column --><div class="wp-block-column"><!-- wp:pwforms/multiple-checkboxes ' . wp_json_encode(
				array(
					'fieldKey'        => 'nested-topics',
					'label'           => 'Topics',
					'options'         => array(
						array(
							'value' => 'a',
							'label' => 'A',
						),
					),
					'validationRules' => $required,
				)
			) . ' /--></div><!-- /wp:core/column -->'
			. '<!-- wp:core/column --><div class="wp-block-column"><!-- wp:pwforms/radio-buttons ' . wp_json_encode(
				array(
					'fieldKey'        => 'nested-plan',
					'label'           => 'Plan',
					'options'         => array(
						array(
							'value' => 'pro',
							'label' => 'Pro',
						),
					),
					'validationRules' => $required,
				)
			) . ' /--></div><!-- /wp:core/column -->'
			. '<!-- wp:core/column --><div class="wp-block-column"><!-- wp:pwforms/dropdown ' . wp_json_encode(
				array(
					'fieldKey'        => 'nested-country',
					'label'           => 'Country',
					'options'         => array(
						array(
							'value' => 'ch',
							'label' => 'Switzerland',
						),
					),
					'validationRules' => $required,
				)
			) . ' /--></div><!-- /wp:core/column -->'
			. '</div><!-- /wp:core/columns -->';
		$form_id  = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => wp_slash( $content ),
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertSame( 6, substr_count( $html, 'class="pwforms-field__error"' ) );
		$this->assertSame( 6, substr_count( $html, 'aria-invalid="false"' ) );
		$this->assertSame( 6, substr_count( $html, 'pwforms-field__required' ) );
		$this->assertSame( 6, substr_count( $html, 'aria-required="true"' ) );
		$this->assertSame( 6, preg_match_all( '/aria-describedby="[^"]*error-nested-[^"]*"/', $html ) );
		$this->assertDoesNotMatchRegularExpression( '/<(?:input|select|textarea)[^>]*\srequired(?:\s|=|\/?>)/', $html );
		$this->assertStringNotContainsString( ' minlength=', $html );
		$this->assertStringNotContainsString( ' maxlength=', $html );
	}

	public function test_render_resolves_chained_defaults_and_emits_one_hex_encoded_schema(): void {
		global $wpdb;

		$content = '<!-- wp:pwforms/textfield ' . wp_json_encode(
			array(
				'fieldKey'     => 'source',
				'label'        => 'Source',
				'defaultValue' => '2',
			)
		) . ' /-->'
			. '<!-- wp:pwforms/textfield ' . wp_json_encode(
				array(
					'fieldKey'     => 'total',
					'label'        => 'Total',
					'defaultValue' => '=%source% * 3',
				)
			) . ' /-->'
			. '<!-- wp:pwforms/textarea ' . wp_json_encode(
				array(
					'fieldKey'     => 'markup',
					'label'        => 'Markup',
					'defaultValue' => '=("</script><script>alert(1)</script> & \\"quote\\" onerror=evil")',
				)
			) . ' /-->'
			. '<!-- wp:pwforms/radio-buttons ' . wp_json_encode(
				array(
					'fieldKey'     => 'plan',
					'label'        => 'Plan',
					'defaultValue' => '="Pro"',
					'options'      => array(
						array(
							'value' => 'pro',
							'label' => 'Pro',
						),
					),
				)
			) . ' /-->'
			. '<!-- wp:pwforms/dropdown ' . wp_json_encode(
				array(
					'fieldKey'        => 'country',
					'label'           => 'Country',
					'showPlaceholder' => true,
					'placeholder'     => 'Choose',
					'defaultValue'    => '="Switzerland"',
					'options'         => array(
						array(
							'value' => 'ch',
							'label' => 'Switzerland',
						),
					),
				)
			) . ' /-->';
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => '',
			)
		);
		// Bypass editor persistence deliberately: runtime rendering must remain
		// safe even when a database writer inserts hostile but valid source.
		$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $form_id ), array( '%s' ), array( '%d' ) );
		clean_post_cache( $form_id );

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertStringContainsString( 'name="total"', $html );
		$this->assertMatchesRegularExpression( '/name="total"[\s\S]*?value="6"/', $html );
		$this->assertStringContainsString( '&lt;/script&gt;&lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;quote&quot; onerror=evil', $html );
		$this->assertMatchesRegularExpression( '/value="pro"\s+checked/', $html );
		$this->assertMatchesRegularExpression( '/value="ch"\s+selected/', $html );
		$this->assertSame( 1, substr_count( $html, 'data-pwforms-schema' ) );
		$this->assertSame( 1, substr_count( $html, 'data-pwforms-formula-context' ) );
		$this->assertStringContainsString( '\\u003C\\/script\\u003E', $html );
		$this->assertStringNotContainsString( '</script><script>alert(1)</script>', $html );
		$this->assertSame( 1, preg_match( '#<script type="application/json" data-pwforms-schema>(.*?)</script>#s', $html, $matches ) );
		$descriptors = json_decode( $matches[1], true, 512, JSON_THROW_ON_ERROR );
		$this->assertCount( 5, $descriptors );
		$this->assertSame( array( 'source' ), $descriptors[1]['dependencies'] );
		$this->assertSame( 1, $descriptors[1]['position'] );
		$this->assertSame( 0, $descriptors[1]['page'] );
		$this->assertSame(
			array(
				array(
					'value' => 'pro',
					'label' => 'Pro',
				),
			),
			$descriptors[3]['options']
		);
		$this->assertSame( 1, preg_match( '#<script type="application/json" data-pwforms-formula-context>(.*?)</script>#s', $html, $context_matches ) );
		$context       = json_decode( $context_matches[1], true, 512, JSON_THROW_ON_ERROR );
		$site_timezone = wp_timezone_string();
		$this->assertSame( $site_timezone, $context['timezone'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $context['serverTimestamp'] );
	}

	public function test_repeated_embeds_have_isolated_schema_elements(): void {
		$form_id  = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","defaultValue":"Ada"} /-->',
			)
		);
		$renderer = new Form_Renderer( new Form_Schema_Parser() );
		$html     = $renderer->render( $form_id ) . $renderer->render( $form_id );

		$this->assertSame( 2, substr_count( $html, 'data-pwforms-schema' ) );
		$this->assertSame( 2, substr_count( $html, '"authoredDefault":"Ada"' ) );
	}

	public function test_formula_context_preserves_a_fixed_offset_site_timezone(): void {
		$original_timezone = get_option( 'timezone_string' );
		$original_offset   = get_option( 'gmt_offset' );
		update_option( 'timezone_string', '' );
		update_option( 'gmt_offset', 5.75 );

		try {
			$form_id = self::factory()->post->create(
				array(
					'post_type'    => Form_Post_Type::POST_TYPE,
					'post_status'  => 'publish',
					'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
				)
			);
			$html    = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

			$this->assertSame( 1, preg_match( '#<script type="application/json" data-pwforms-formula-context>(.*?)</script>#s', $html, $matches ) );
			$context = json_decode( $matches[1], true, 512, JSON_THROW_ON_ERROR );
			$this->assertSame( '+05:45', $context['timezone'] );
			$this->assertMatchesRegularExpression( '/\+05:45$/', $context['serverTimestamp'] );
		} finally {
			update_option( 'timezone_string', $original_timezone );
			update_option( 'gmt_offset', $original_offset );
		}
	}

	public function test_formula_context_preserves_iana_compatibility_identifiers(): void {
		$original_timezone = get_option( 'timezone_string' );
		$original_offset   = get_option( 'gmt_offset' );

		try {
			foreach ( array( 'US/Eastern', 'Etc/GMT+5' ) as $timezone ) {
				update_option( 'timezone_string', $timezone );
				update_option( 'gmt_offset', 0 );
				$form_id = self::factory()->post->create(
					array(
						'post_type'    => Form_Post_Type::POST_TYPE,
						'post_status'  => 'publish',
						'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
					)
				);
				$html    = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

				$this->assertSame( 1, preg_match( '#<script type="application/json" data-pwforms-formula-context>(.*?)</script>#s', $html, $matches ) );
				$context = json_decode( $matches[1], true, 512, JSON_THROW_ON_ERROR );
				$this->assertSame( $timezone, $context['timezone'] );
			}
		} finally {
			update_option( 'timezone_string', $original_timezone );
			update_option( 'gmt_offset', $original_offset );
		}
	}

	public function test_render_keeps_lazy_static_reference_failures_empty_and_marks_schema(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"invalid","label":"Invalid","defaultValue":"=if(true, 7, %missing%)"} /-->',
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertMatchesRegularExpression( '/name="invalid"[^>]*value=""/', $html );
		$this->assertStringContainsString( '"referenceError":"formula_unknown_variable"', $html );
	}

	public function test_render_keeps_unmatched_choice_defaults_unselected(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","defaultValue":"missing","options":[{"value":"pro","label":"Pro"}]} /-->'
					. '<!-- wp:pwforms/dropdown {"fieldKey":"country","label":"Country","defaultValue":"missing","showPlaceholder":true,"options":[{"value":"ch","label":"Switzerland"}]} /-->',
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertDoesNotMatchRegularExpression( '/value="pro"\s+checked/', $html );
		$this->assertDoesNotMatchRegularExpression( '/value="ch"\s+selected/', $html );
		$this->assertStringContainsString( '<option value="">Choose an option</option>', $html );
	}

	public function test_render_uses_inert_empty_sentinel_for_unmatched_dropdown_without_placeholder(): void {
		$flat    = '<!-- wp:pwforms/dropdown ' . wp_json_encode(
			array(
				'fieldKey'        => 'country',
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
		) . ' /-->';
		$nested  = '<!-- wp:core/group --><div class="wp-block-group"><!-- wp:pwforms/dropdown ' . wp_json_encode(
			array(
				'fieldKey'        => 'nested-country',
				'label'           => 'Nested country',
				'defaultValue'    => '=("unterminated)',
				'showPlaceholder' => false,
				'options'         => array(
					array(
						'value' => 'de',
						'label' => 'Germany',
					),
				),
			)
		) . ' /--></div><!-- /wp:core/group -->';
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => wp_slash( $flat . $nested ),
			)
		);

		$parser = new Form_Schema_Parser();
		$html   = ( new Form_Renderer( $parser ) )->render( $form_id );
		$schema = $parser->parse_form( $form_id );

		$this->assertSame( 2, substr_count( $html, '<option value="" hidden disabled selected data-pwforms-empty-selection></option>' ) );
		$this->assertDoesNotMatchRegularExpression( '/value="ch"\s+selected/', $html );
		$this->assertDoesNotMatchRegularExpression( '/value="de"\s+selected/', $html );
		$this->assertStringNotContainsString( 'Choose an option', $html );
		$this->assertTrue( $schema['country']['defaultUnmatched'] );
		$this->assertTrue( $schema['nested-country']['hasAuthoredDefault'] );
		$this->assertTrue( $schema['nested-country']['defaultUnmatched'] );
	}

	public function test_render_applies_field_typography_to_all_field_types(): void {
		$content = '<!-- wp:pwforms/textfield {"label":"Text","fontSize":"large"} /-->'
			. '<!-- wp:pwforms/single-checkbox {"label":"Consent","fontSize":"large"} /-->'
			. '<!-- wp:pwforms/multiple-checkboxes {"label":"Topics","fontSize":"large","options":[{"value":"alpha","label":"Alpha"}]} /-->'
			. '<!-- wp:pwforms/textarea {"label":"Message","style":{"typography":{"fontSize":"30px"}}} /-->'
			. '<!-- wp:core/group --><div class="wp-block-group"><!-- wp:pwforms/radio-buttons {"label":"Plan","style":{"typography":{"fontSize":"30px"}},"options":[{"value":"pro","label":"Pro"}]} /--></div><!-- /wp:core/group -->'
			. '<!-- wp:pwforms/dropdown {"label":"Country","style":{"typography":{"fontSize":"30px"}},"options":[{"value":"ch","label":"Switzerland"}]} /-->';
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Typography Form',
				'post_content' => $content,
			)
		);

		$parser = new Form_Schema_Parser();
		$schema = $parser->parse_form( $form_id );
		$html   = ( new Form_Renderer( $parser ) )->render( $form_id );

		foreach ( array( 'textfield', 'single-checkbox', 'multiple-checkboxes' ) as $slug ) {
			$this->assertMatchesRegularExpression(
				'/class="[^"]*wp-block-pwforms-' . preg_quote( $slug, '/' ) . '[^"]*has-large-font-size[^"]*"/',
				$html
			);
		}

		foreach ( array( 'textarea', 'radio-buttons', 'dropdown' ) as $slug ) {
			$this->assertMatchesRegularExpression(
				'/<(?:label|fieldset)(?=[^>]*class="[^"]*wp-block-pwforms-' . preg_quote( $slug, '/' ) . '[^"]*")(?=[^>]*style="[^"]*font-size:[^"]+")[^>]*>/',
				$html
			);
		}

		$this->assertStringContainsString( 'name="plan"', $html );
		foreach ( $schema as $field ) {
			$this->assertArrayNotHasKey( 'fontSize', $field );
			$this->assertArrayNotHasKey( 'style', $field );
		}
	}

	public function test_full_form_render_normalizes_single_checkbox_checked_values_from_schema(): void {
		$content = '';
		foreach (
			array(
				array(
					'fieldKey' => 'missing',
					'label'    => 'Missing',
				),
				array(
					'fieldKey' => 'blank',
					'label'    => 'Blank',
					'value'    => '',
				),
				array(
					'fieldKey' => 'whitespace',
					'label'    => 'Whitespace',
					'value'    => " \t ",
				),
				array(
					'fieldKey' => 'custom',
					'label'    => 'Custom',
					'value'    => 'accepted',
				),
			) as $attributes
		) {
			$content .= serialize_block(
				array(
					'blockName'    => 'pwforms/single-checkbox',
					'attrs'        => $attributes,
					'innerBlocks'  => array(),
					'innerHTML'    => '',
					'innerContent' => array(),
				)
			);
		}
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Single Checkbox Values',
				'post_content' => wp_slash( $content ),
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		foreach ( array( 'missing', 'blank', 'whitespace' ) as $key ) {
			$this->assertMatchesRegularExpression(
				'/name="' . $key . '"\s+value="yes"/',
				$html
			);
		}
		$this->assertMatchesRegularExpression( '/name="custom"\s+value="accepted"/', $html );
	}

	public function test_render_ignores_malformed_field_typography_values(): void {
		$content = '<!-- wp:pwforms/textfield {"label":"Malformed preset","fontSize":[]} /-->'
			. '<!-- wp:pwforms/textarea {"label":"Malformed custom","style":{"typography":{"fontSize":{"value":"30px"}}}} /-->';
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Malformed Typography Form',
				'post_content' => $content,
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertMatchesRegularExpression(
			'/<label(?=[^>]*wp-block-pwforms-textfield)(?![^>]*(?:has-[^" ]+-font-size|style=))[^>]*>/',
			$html
		);
		$this->assertMatchesRegularExpression(
			'/<label(?=[^>]*wp-block-pwforms-textarea)(?![^>]*(?:has-[^" ]+-font-size|style=))[^>]*>/',
			$html
		);
	}

	public function test_render_outputs_published_form_fields_and_form_buttons(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Contact Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","placeholder":"Your name","defaultValue":"Ada"} /--><!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message","placeholder":"Your message","defaultValue":"Hello"} /--><!-- wp:pwforms/single-checkbox {"fieldKey":"consent","label":"I agree","value":"yes","defaultChecked":true} /--><!-- wp:pwforms/multiple-checkboxes {"fieldKey":"topics","label":"Topics","options":[{"value":"alpha","label":"Alpha","defaultChecked":true},{"value":"beta","label":"Beta","defaultChecked":false}]} /--><!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","defaultValue":"pro","options":[{"value":"basic","label":"Basic"},{"value":"pro","label":"Pro"}]} /--><!-- wp:pwforms/dropdown {"fieldKey":"country","label":"Country","placeholder":"Choose","defaultValue":"ch","options":[{"value":"ch","label":"Switzerland"}]} /--><!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- wp:pwforms/button {"text":"Clear","action":"reset","className":"is-style-outline"} /--><!-- /wp:pwforms/buttons -->',
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertStringContainsString( 'class="pwforms-form pwforms-form--label-left"', $html );
		$this->assertStringContainsString( 'data-form-id="' . (string) $form_id . '"', $html );
		$this->assertStringContainsString( 'name="name"', $html );
		$this->assertStringContainsString( 'name="message"', $html );
		$this->assertStringContainsString( 'name="consent"', $html );
		$this->assertStringContainsString( 'name="topics[]"', $html );
		$this->assertStringContainsString( 'name="plan"', $html );
		$this->assertStringContainsString( 'name="country"', $html );
		$this->assertStringContainsString( 'value="pro"', $html );
			$this->assertStringContainsString( 'Switzerland', $html );
			$this->assertStringContainsString( 'class="wp-block-buttons"', $html );
			$this->assertStringContainsString( 'class="wp-block-button is-style-outline"', $html );
			$this->assertSame( 1, substr_count( $html, 'data-pwforms-status-message' ) );
			$this->assertSame( 1, substr_count( $html, 'data-pwforms-validation-message' ) );
			$this->assertLessThan(
				strpos( $html, 'class="wp-block-buttons"' ),
				strpos( $html, 'data-pwforms-validation-message' )
			);
			// The submit button stays a native submit button so the single-shot flow
		// works without JS; the reset button is an inert type=button carrying its
		// action in data-pwforms-action (the Phase 2 controller binds clicks).
			$this->assertStringContainsString( 'data-pwforms-action="submit"', $html );
			$this->assertStringContainsString( 'data-pwforms-action="reset"', $html );
			$this->assertStringNotContainsString( 'pwforms-submit__button--secondary', $html );
			$this->assertStringNotContainsString( 'type="reset"', $html );
		$this->assertStringContainsString( '>Send</button>', $html );
	}

	public function test_render_preserves_an_authored_empty_buttons_parent(): void {
		$content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/buttons --><!-- /wp:pwforms/buttons -->'
			. '<!-- /wp:pwforms/page -->';
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Empty Buttons Form',
				'post_content' => $content,
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertStringContainsString( 'class="wp-block-buttons"', $html );
		$this->assertStringNotContainsString( 'data-pwforms-action=', $html );
		$this->assertStringNotContainsString( '>Submit<', $html );
	}

	public function test_render_normalizes_unknown_button_action_without_rewriting_post_content(): void {
		$content = '<!-- wp:pwforms/buttons -->'
			. '<!-- wp:pwforms/button {"text":"Send","action":"unexpected"} /-->'
			. '<!-- /wp:pwforms/buttons -->';
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Unknown Button Action Form',
				'post_content' => $content,
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertStringContainsString(
			'<div class="wp-block-button"><button class="wp-block-button__link wp-element-button pwforms-submit__button" type="submit" data-pwforms-action="submit">Send</button></div>',
			$html
		);
		$this->assertSame( $content, get_post_field( 'post_content', $form_id ) );
	}

	public function test_render_scopes_descriptions_and_assertive_summary_per_form_instance(): void {
		$form_id  = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Repeated Embed Form',
				'post_content' => '<!-- wp:pwforms/textfield {"label":"Email","inputType":"email"} /-->',
			)
		);
		$renderer = new Form_Renderer( new Form_Schema_Parser() );
		$first    = $renderer->render( $form_id );
		$second   = $renderer->render( $form_id );

		$this->assertMatchesRegularExpression( '/data-pwforms-instance="([^"]+)"/', $first );
		$this->assertMatchesRegularExpression( '/data-pwforms-instance="([^"]+)"/', $second );
		preg_match( '/data-pwforms-instance="([^"]+)"/', $first, $first_instance );
		preg_match( '/data-pwforms-instance="([^"]+)"/', $second, $second_instance );
		$this->assertNotSame( $first_instance[1], $second_instance[1] );
		$this->assertStringContainsString( 'role="status" aria-live="polite"', $first );
		$this->assertStringNotContainsString( 'data-pwforms-validation-message', $first );
		$this->assertStringContainsString( 'data-pwforms-error-for="email"', $first );
		$this->assertStringContainsString( 'aria-describedby="' . $first_instance[1] . '-error-email"', $first );
		$this->assertStringNotContainsString( 'class="pwforms-field__error" id="pwforms-error-email"', $first );
		$this->assertStringNotContainsString( 'pwforms-field__error" role="alert"', $first );
	}

	/**
	 * @dataProvider provide_textfield_input_types
	 */
	public function test_render_emits_each_whitelisted_input_type( string $input_type, string $expected ): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Typed Field Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"typed","label":"Typed","inputType":"' . $input_type . '"} /-->',
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertStringContainsString( 'type="' . $expected . '"', $html );
		$this->assertStringContainsString( 'name="typed"', $html );
	}

	/**
	 * @return array<string, array{0:string,1:string}>
	 */
	public function provide_textfield_input_types(): array {
		return array(
			'text'               => array( 'text', 'text' ),
			'email'              => array( 'email', 'text' ),
			'tel'                => array( 'tel', 'tel' ),
			'url'                => array( 'url', 'text' ),
			// Point 17: number renders type="text" (no native spinners), not type="number".
			'number'             => array( 'number', 'text' ),
			'password'           => array( 'password', 'password' ),
			'date'               => array( 'date', 'text' ),
			'time'               => array( 'time', 'text' ),
			'decimal'            => array( 'decimal', 'text' ),
			'currency'           => array( 'currency', 'text' ),
			'unknown-falls-back' => array( 'color', 'text' ),
		);
	}

	public function test_structured_fields_render_text_controls_configuration_and_accessible_help(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Structured Fields Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"date","label":"Date","inputType":"date","formatPattern":"YYYY-MM-DD"} /-->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"time","label":"Time","inputType":"time","formatPattern":"HH:MM AM/PM"} /-->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"amount","label":"Amount","inputType":"currency","decimalPlaces":2,"decimalSeparator":",","groupingSeparator":".","currencySymbol":"CHF","currencyPosition":"right","defaultValue":"1000.5"} /-->',
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertStringContainsString( 'data-pwforms-type="date"', $html );
		$this->assertStringContainsString(
			'data-pwforms-type="date" data-pwforms-format-pattern="YYYY-MM-DD" data-pwforms-mask="____-__-__" data-pwforms-decimal-places="2" data-pwforms-decimal-separator="." data-pwforms-grouping-separator="" data-pwforms-currency-symbol="" data-pwforms-currency-position="left"',
			$html
		);
		$this->assertStringContainsString( 'inputmode="numeric"', $html );
		$this->assertStringContainsString( 'data-pwforms-type="time"', $html );
		$this->assertStringContainsString( 'data-pwforms-mask="__:__ AM/PM"', $html );
		$this->assertMatchesRegularExpression( '/data-pwforms-type="time"[^>]*?(?!inputmode=)[^>]*>/', $html );
		$this->assertStringContainsString( 'class="pwforms-field__currency-control"', $html );
		$this->assertStringContainsString( 'value="1.000,50"', $html );
		$this->assertMatchesRegularExpression( '/<span class="pwforms-field__currency-symbol" aria-hidden="true">CHF<\/span>\s*<\/span>/', $html );
		$this->assertStringContainsString( 'Enter the date in the format YYYY-MM-DD.', $html );
		$this->assertMatchesRegularExpression( '/aria-describedby="[^"]+-help-date [^"]+-error-date"/', $html );
	}

	public function test_contact_fields_render_text_types_with_semantic_hints(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Contact Field Hints Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"website","label":"Website","inputType":"url"} /-->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"phone","label":"Phone","inputType":"tel"} /-->',
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$inputs    = new WP_HTML_Tag_Processor( $html );
		$semantics = array();
		while ( $inputs->next_tag( 'INPUT' ) ) {
			$name = (string) $inputs->get_attribute( 'name' );
			if ( in_array( $name, array( 'email', 'website', 'phone' ), true ) ) {
				$semantics[ $name ] = array(
					'type'         => $inputs->get_attribute( 'type' ),
					'inputmode'    => $inputs->get_attribute( 'inputmode' ),
					'autocomplete' => $inputs->get_attribute( 'autocomplete' ),
				);
			}
		}

		$this->assertSame( array( 'type' => 'text', 'inputmode' => 'email', 'autocomplete' => 'email' ), $semantics['email'] );
		$this->assertSame( array( 'type' => 'text', 'inputmode' => 'url', 'autocomplete' => 'url' ), $semantics['website'] );
		$this->assertSame( array( 'type' => 'tel', 'inputmode' => null, 'autocomplete' => 'tel' ), $semantics['phone'] );
	}

	public function test_number_field_renders_text_with_numeric_inputmode(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Number Field Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"qty","label":"Qty","inputType":"number"} /-->',
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		// Point 17: no native number input; text + numeric keypad hint instead.
		$this->assertStringContainsString( 'type="text"', $html );
		$this->assertStringContainsString( 'inputmode="numeric"', $html );
		$this->assertDoesNotMatchRegularExpression( '/<input\b[^>]*\stype="number"/', $html );
		$this->assertStringContainsString( 'data-pwforms-type="number"', $html );
		$this->assertStringNotContainsString( 'data-pwforms-mask=', $html );
		$this->assertStringNotContainsString( 'data-pwforms-minimum-value=', $html );
		$this->assertStringNotContainsString( 'data-pwforms-maximum-value=', $html );
		$this->assertStringNotContainsString( 'minlength=', $html );
		$this->assertStringNotContainsString( 'maxlength=', $html );
		$this->assertStringNotContainsString( 'Enter the date in the format', $html );
	}

	public function test_render_keeps_length_rules_in_compiled_schema_without_native_constraints(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Length Constraints Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"code","label":"Code","validationRules":[{"id":"3fa222a2-3ae7-4c5b-8cde-2b406895c280","type":"minimum_length","parameters":{"length":3},"messageMode":"default","message":""},{"id":"22f29266-a770-4bee-8fe1-bf6d5f8d9aaa","type":"maximum_length","parameters":{"length":10},"messageMode":"default","message":""}]} /-->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"nick","label":"Nick","validationRules":[{"id":"2bd03548-ba7d-475a-8ea4-292d9a083405","type":"minimum_length","parameters":{"length":1},"messageMode":"default","message":""}]} /-->',
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertStringNotContainsString( 'minlength=', $html );
		$this->assertStringNotContainsString( 'maxlength=', $html );
		$this->assertStringContainsString( '"type":"minimum_length"', $html );
		$this->assertStringContainsString( '"type":"maximum_length"', $html );
		$this->assertStringNotContainsString( 'pattern=', $html );
	}

	public function test_render_uses_inside_label_position_as_placeholder(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Inside Labels',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","placeholder":"Your name"} /-->',
			)
		);
		update_post_meta( $form_id, Meta_Keys::LABEL_POSITION, 'inside' );

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertStringContainsString( 'pwforms-form--label-inside', $html );
		$this->assertStringContainsString( 'pwforms-field__label--screen-reader', $html );
		$this->assertStringContainsString( 'placeholder="Name"', $html );
		$this->assertStringNotContainsString( 'placeholder="Your name"', $html );
	}

	public function test_render_inside_keeps_choice_group_and_select_labels_visible(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Inside Choice Labels',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","placeholder":"Your name"} /--><!-- wp:pwforms/multiple-checkboxes {"fieldKey":"topics","label":"Topics","options":[{"value":"alpha","label":"Alpha"}]} /--><!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","options":[{"value":"basic","label":"Basic"}]} /--><!-- wp:pwforms/single-checkbox {"fieldKey":"consent","label":"I agree","value":"yes"} /--><!-- wp:pwforms/dropdown {"fieldKey":"country","label":"Country","options":[{"value":"ch","label":"Switzerland"}]} /-->',
			)
		);
		update_post_meta( $form_id, Meta_Keys::LABEL_POSITION, 'inside' );

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		// The textfield still uses placeholder-as-label (its visible span is hidden).
		$this->assertStringContainsString( 'placeholder="Name"', $html );

		// Choice-group legends and the select label stay VISIBLE: they carry the
		// plain `.pwforms-field__label` class, never the screen-reader modifier.
		$this->assertStringContainsString( '<legend class="pwforms-field__label">Topics</legend>', $html );
		$this->assertStringContainsString( '<legend class="pwforms-field__label">Plan</legend>', $html );
		$this->assertStringContainsString( '<span class="pwforms-field__label">Country', $html );

		// The single-checkbox label is always visible too.
		$this->assertStringContainsString( '<span class="pwforms-field__label">I agree', $html );

		// The select's prompt option must NOT merely duplicate the visible label.
		$this->assertStringNotContainsString( '<option value="">Country</option>', $html );

		// Exactly one screen-reader label remains (the textfield), proving the
		// choice groups + select did NOT get the screen-reader treatment.
		$this->assertSame( 1, substr_count( $html, 'pwforms-field__label--screen-reader' ) );
	}

	public function test_render_emits_novalidate_form_and_boxed_choice_groups(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Novalidate Form',
				'post_content' => '<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","options":[{"value":"basic","label":"Basic"}]} /-->',
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		// The form opts out of native validation so the plugin's styled errors win.
		$this->assertMatchesRegularExpression( '/<form\b[^>]*\snovalidate/', $html );

		// Choice groups render as a <fieldset> carrying the type BEM class (the CSS
		// resets the default border and applies the token-driven box).
		$this->assertStringContainsString( 'class="pwforms-field pwforms-field--radio-buttons', $html );
	}

	public function test_render_form_columns_override_label_position(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Column Labels',
				'post_content' => '<!-- wp:columns {"className":"pwforms-form-columns pwforms-label-position-inside"} --><div class="wp-block-columns pwforms-form-columns pwforms-label-position-inside"><!-- wp:column --><div class="wp-block-column"><!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","placeholder":"Your name"} /--></div><!-- /wp:column --></div><!-- /wp:columns -->',
			)
		);
		update_post_meta( $form_id, Meta_Keys::LABEL_POSITION, 'left' );

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertStringContainsString( 'pwforms-form--label-left', $html );
		$this->assertStringContainsString( 'pwforms-form-columns--label-inside', $html );
		$this->assertStringContainsString( 'placeholder="Name"', $html );
	}

	public function test_render_keeps_legacy_submit_button_without_alignment_class(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Legacy Contact Form',
				'post_content' => '<!-- wp:pwforms/submit-button {"label":"Send","align":"right"} /-->',
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertStringContainsString( 'class="wp-block-buttons"', $html );
		$this->assertStringContainsString( 'class="wp-block-button"', $html );
		$this->assertStringContainsString( '>Send</button>', $html );
		$this->assertStringNotContainsString( 'pwforms-submit--right', $html );
	}

	public function test_render_hides_unpublished_form_on_frontend_but_shows_preview(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'draft',
				'post_title'   => 'Draft Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			)
		);

		$renderer = new Form_Renderer( new Form_Schema_Parser() );

		$this->assertSame( '', $renderer->render( $form_id ) );

		$preview = $renderer->render( $form_id, true );
		$this->assertStringContainsString( 'pwforms-form--preview', $preview );
		$this->assertStringContainsString( 'name="name"', $preview );
	}

	public function test_render_derives_input_names_from_labels_matching_the_schema(): void {
		// No fieldKey attributes anywhere: keys are derived from labels. The
		// input `name` the renderer emits must equal the schema key the parser
		// derives for every field — they walk the same tree in the same order.
		$content = '<!-- wp:pwforms/textfield {"label":"Full Name"} /-->'
			. '<!-- wp:pwforms/textfield {"label":"Email","inputType":"email"} /-->'
			. '<!-- wp:pwforms/textarea {"label":"Message"} /-->'
			. '<!-- wp:pwforms/dropdown {"label":"Country","options":[{"value":"ch","label":"Switzerland"}]} /-->';

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Derived Keys Form',
				'post_content' => $content,
			)
		);

		$parser = new Form_Schema_Parser();
		$schema = $parser->parse_form( $form_id );
		$html   = ( new Form_Renderer( $parser ) )->render( $form_id );

		$this->assertSame( array( 'full-name', 'email', 'message', 'country' ), array_keys( $schema ) );

		foreach ( array_keys( $schema ) as $key ) {
			$needle = 'multiple-checkboxes' === $schema[ $key ]['type'] ? 'name="' . $key . '[]"' : 'name="' . $key . '"';
			$this->assertStringContainsString( $needle, $html, $key );
		}
	}

	public function test_render_derives_unique_names_for_duplicate_labels(): void {
		$content = '<!-- wp:pwforms/textfield {"label":"Email"} /-->'
			. '<!-- wp:pwforms/textfield {"label":"Email"} /-->';

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Duplicate Labels Form',
				'post_content' => $content,
			)
		);

		$parser = new Form_Schema_Parser();
		$schema = $parser->parse_form( $form_id );
		$html   = ( new Form_Renderer( $parser ) )->render( $form_id );

		$this->assertSame( array( 'email', 'email-2' ), array_keys( $schema ) );
		$this->assertStringContainsString( 'name="email"', $html );
		$this->assertStringContainsString( 'name="email-2"', $html );
	}

	public function test_render_honours_legacy_field_key_without_colliding_with_derived_key(): void {
		// First field has no key (derives `email`), second carries the legacy
		// key `email`. Legacy wins its slot; the derived field becomes `email-2`.
		$content = '<!-- wp:pwforms/textfield {"label":"Email"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Work"} /-->';

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Legacy Key Form',
				'post_content' => $content,
			)
		);

		$parser = new Form_Schema_Parser();
		$schema = $parser->parse_form( $form_id );
		$html   = ( new Form_Renderer( $parser ) )->render( $form_id );

		// Keys are keyed by document order of the producing field: field 1
		// (the keyless "Email") yields `email-2` because the legacy `email` key
		// is reserved first; field 2 keeps its stored `email`.
		$this->assertSame( array( 'email-2', 'email' ), array_keys( $schema ) );
		$this->assertSame( 'Work', $schema['email']['label'] );
		$this->assertSame( 'Email', $schema['email-2']['label'] );
		$this->assertStringContainsString( 'name="email"', $html );
		$this->assertStringContainsString( 'name="email-2"', $html );
	}

	public function test_render_handles_missing_or_empty_forms(): void {
		$renderer = new Form_Renderer( new Form_Schema_Parser() );

		$this->assertSame( '', $renderer->render( 999999 ) );
		$this->assertStringContainsString( 'Select a published form.', $renderer->render( 999999, true ) );

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Empty Form',
				'post_content' => '',
			)
		);

		$this->assertStringContainsString( 'This form has no fields yet.', $renderer->render( $form_id ) );
	}

	public function test_render_wraps_paged_form_fields_in_visible_page_containers(): void {
		// The page title is now an H2 heading inside the page content, not a page
		// attribute. The wrapper emits only data-page-index/-key/-branching-rules.
		$content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:core/heading {"level":2} --><h2>Your details</h2><!-- /wp:core/heading -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} -->'
			. '<!-- wp:core/heading {"level":2} --><h2>Your message</h2><!-- /wp:core/heading -->'
			. '<!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /-->'
			. '<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->'
			. '<!-- /wp:pwforms/page -->';

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Paged Form',
				'post_content' => $content,
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		// Both pages render and are VISIBLE in Phase 1 (no inline display:none).
		$this->assertSame( 2, substr_count( $html, 'class="pwforms-page"' ) );
		$this->assertStringNotContainsString( 'display:none', $html );
		$this->assertStringContainsString( 'data-page-index="0"', $html );
		$this->assertStringContainsString( 'data-page-index="1"', $html );
		// The wrapper no longer emits the removed page-button data attributes or a
		// server-built page header; the H2 heading renders via the core block.
		$this->assertStringNotContainsString( 'data-show-back', $html );
		$this->assertStringNotContainsString( 'data-submit-text', $html );
		$this->assertStringNotContainsString( 'pwforms-page__header', $html );
		// The page title now renders via the core/heading block (core adds its own
		// markup/classes), so assert the heading text and an <h2> are present.
		$this->assertStringContainsString( 'Your details', $html );
		$this->assertStringContainsString( 'Your message', $html );
		$this->assertStringContainsString( '<h2', $html );
		// Field names + the submit button still render exactly as a flat form.
		$this->assertStringContainsString( 'name="name"', $html );
		$this->assertStringContainsString( 'name="message"', $html );
		$this->assertStringContainsString( 'data-pwforms-action="submit"', $html );
	}

	public function test_render_omits_a_blank_managed_page_heading_and_preserves_authored_headings(): void {
		$content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:core/heading {"placeholder":"Form Page Title"} --><h2 class="wp-block-heading"></h2><!-- /wp:core/heading -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->'
			. '<!-- wp:core/heading {"level":3} --><h3 class="wp-block-heading">Additional information</h3><!-- /wp:core/heading -->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} -->'
			. '<!-- wp:core/heading {"level":2,"placeholder":"Form Page Title"} --><h2 class="wp-block-heading">Your message</h2><!-- /wp:core/heading -->'
			. '<!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /-->'
			. '<!-- /wp:pwforms/page -->';

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Page heading accessibility',
				'post_content' => $content,
			)
		);

		$renderer = new Form_Renderer( new Form_Schema_Parser() );
		$html     = $renderer->render( $form_id );

		$headings = new WP_HTML_Tag_Processor( $html );
		$this->assertTrue( $headings->next_tag( 'H2' ) );
		$heading_id = (string) $headings->get_attribute( 'id' );
		$this->assertNotSame( '', $heading_id );
		$this->assertFalse( $headings->next_tag( 'H2' ), 'The blank managed heading must be omitted.' );
		$this->assert_element_text( $html, 'h2', 'Your message', $heading_id );
		$this->assert_element_text( $html, 'h3', 'Additional information' );

		$pages             = new WP_HTML_Tag_Processor( $html );
		$heading_reference = '';
		while ( $pages->next_tag( array( 'tag_name' => 'DIV', 'class_name' => 'pwforms-page' ) ) ) {
			if ( 'heading' === $pages->get_attribute( 'data-pwforms-page-label-source' ) ) {
				$heading_reference = (string) $pages->get_attribute( 'aria-labelledby' );
				break;
			}
		}
		$this->assertNotSame( '', $heading_reference );
		$this->assertNotSame( $heading_id, $heading_reference );
		$labels      = new WP_HTML_Tag_Processor( $html );
		$label_found = false;
		while ( $labels->next_tag( 'SPAN' ) ) {
			if ( $heading_reference === $labels->get_attribute( 'id' ) ) {
				$label_found = true;
				break;
			}
		}
		$this->assertTrue( $label_found, 'The page label reference must resolve inside the rendered form.' );

		$page_zero = $renderer->render_page( $form_id, 0 );
		$page_zero_h2 = new WP_HTML_Tag_Processor( $page_zero );
		$page_zero_h3 = new WP_HTML_Tag_Processor( $page_zero );
		$this->assertFalse( $page_zero_h2->next_tag( 'H2' ) );
		$this->assertTrue( $page_zero_h3->next_tag( 'H3' ) );
		$this->assert_element_text( $page_zero, 'h3', 'Additional information' );
	}

	public function test_render_page_returns_only_the_requested_page(): void {
		$content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} -->'
			. '<!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /-->'
			. '<!-- /wp:pwforms/page -->';

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Render Page Form',
				'post_content' => $content,
			)
		);

		$renderer = new Form_Renderer( new Form_Schema_Parser() );

		$page0 = $renderer->render_page( $form_id, 0 );
		$this->assertSame( 1, substr_count( $page0, 'class="pwforms-page"' ) );
		$this->assertStringContainsString( 'data-page-index="0"', $page0 );
		$this->assertStringContainsString( 'name="name"', $page0 );
		$this->assertStringNotContainsString( 'name="message"', $page0 );

		$page1 = $renderer->render_page( $form_id, 1 );
		$this->assertStringContainsString( 'data-page-index="1"', $page1 );
		$this->assertStringContainsString( 'name="message"', $page1 );
		$this->assertStringNotContainsString( 'name="name"', $page1 );

		// Out-of-range page index renders nothing.
		$this->assertSame( '', $renderer->render_page( $form_id, 5 ) );
	}

	public function test_page_wrappers_are_named_programmatic_focus_targets(): void {
		$content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:core/heading {"level":2,"anchor":"details-anchor"} --><h2 class="wp-block-heading" id="details-anchor">Your details</h2><!-- /wp:core/heading -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} -->'
			. '<!-- wp:pwforms/buttons -->'
			. '<!-- wp:pwforms/button {"text":"Back","action":"previous"} /-->'
			. '<!-- wp:pwforms/button {"text":"Send","action":"submit"} /-->'
			. '<!-- /wp:pwforms/buttons -->'
			. '<!-- /wp:pwforms/page -->';
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => $content,
			)
		);

		$renderer = new Form_Renderer( new Form_Schema_Parser() );
		$html     = $renderer->render( $form_id );

		$page_tags  = new WP_HTML_Tag_Processor( $html );
		$page_attrs = array();
		while ( $page_tags->next_tag( array( 'tag_name' => 'DIV', 'class_name' => 'pwforms-page' ) ) ) {
			$page_attrs[] = array(
				'index'          => $page_tags->get_attribute( 'data-page-index' ),
				'role'           => $page_tags->get_attribute( 'role' ),
				'tabindex'       => $page_tags->get_attribute( 'tabindex' ),
				'label_source'   => $page_tags->get_attribute( 'data-pwforms-page-label-source' ),
				'labelled_by'    => $page_tags->get_attribute( 'aria-labelledby' ),
				'fallback_label' => $page_tags->get_attribute( 'aria-label' ),
			);
		}
		$this->assertCount( 2, $page_attrs );
		$this->assertSame( array( 'index' => '0', 'role' => 'group', 'tabindex' => '-1', 'label_source' => 'heading' ), array_diff_key( $page_attrs[0], array( 'labelled_by' => true, 'fallback_label' => true ) ) );
		$heading_reference = (string) $page_attrs[0]['labelled_by'];
		$this->assertNotSame( '', $heading_reference );
		$this->assertNotSame( 'details-anchor', $heading_reference );
		$this->assertSame( '1', $page_attrs[1]['index'] );
		$this->assertSame( 'group', $page_attrs[1]['role'] );
		$this->assertSame( '-1', $page_attrs[1]['tabindex'] );
		$this->assertSame( 'step', $page_attrs[1]['label_source'] );
		$this->assertSame( 'Step 2 of 2', $page_attrs[1]['fallback_label'] );

		$heading = new WP_HTML_Tag_Processor( $html );
		$this->assertTrue( $heading->next_tag( 'H2' ) );
		$this->assertSame( 'details-anchor', $heading->get_attribute( 'id' ) );
		$this->assertNull( $heading->get_attribute( 'data-pwforms-generated-heading-id' ) );
		$label      = new WP_HTML_Tag_Processor( $html );
		$label_seen = false;
		while ( $label->next_tag( 'SPAN' ) ) {
			if ( $heading_reference === $label->get_attribute( 'id' ) ) {
				$this->assertNotNull( $label->get_attribute( 'data-pwforms-page-heading-label' ) );
				$label_seen = true;
				break;
			}
		}
		$this->assertTrue( $label_seen );
		$this->assert_element_text( $html, 'span', 'Your details', $heading_reference );

		$authored_page = $renderer->render_page( $form_id, 0 );
		$authored_page_tag = new WP_HTML_Tag_Processor( $authored_page );
		$this->assertTrue( $authored_page_tag->next_tag( array( 'tag_name' => 'DIV', 'class_name' => 'pwforms-page' ) ) );
		$authored_reference = (string) $authored_page_tag->get_attribute( 'aria-labelledby' );
		$this->assertNotSame( '', $authored_reference );
		$this->assertNotSame( 'details-anchor', $authored_reference );
		$this->assertSame( 'heading', $authored_page_tag->get_attribute( 'data-pwforms-page-label-source' ) );
		$this->assertStringContainsString( 'id="details-anchor"', $authored_page );
		$this->assertStringContainsString( 'id="' . $authored_reference . '"', $authored_page );

		$second_embed = $renderer->render( $form_id );
		$second_page = new WP_HTML_Tag_Processor( $second_embed );
		$this->assertTrue( $second_page->next_tag( array( 'tag_name' => 'DIV', 'class_name' => 'pwforms-page' ) ) );
		$second_reference = (string) $second_page->get_attribute( 'aria-labelledby' );
		$this->assertNotSame( '', $second_reference );
		$this->assertNotSame( $heading_reference, $second_reference );
		$this->assertSame( 1, substr_count( $second_embed, 'id="details-anchor"' ) );
		$this->assertStringContainsString( 'id="' . $second_reference . '"', $second_embed );

		$page = $renderer->render_page( $form_id, 1 );
		$this->assertStringContainsString( 'role="group"', $page );
		$this->assertStringContainsString( 'tabindex="-1"', $page );
		$this->assertStringContainsString( 'aria-label="Step 2 of 2"', $page );
		$this->assertStringContainsString( 'data-pwforms-page-label-source="step"', $page );
	}

	public function test_managed_heading_labels_require_one_safe_complete_heading(): void {
		$renderer = new Form_Renderer( new Form_Schema_Parser() );
		$method   = new \ReflectionMethod( Form_Renderer::class, 'identify_managed_page_heading' );

		[ $labelled_markup, $label_id ] = $method->invoke(
			$renderer,
			'<h2 title="1 > 0">Review</h2>',
			'pwforms-instance-page-0-heading'
		);
		$this->assertSame( 'pwforms-instance-page-0-heading-label', $label_id );
		$this->assertStringContainsString( 'title="1 > 0"', $labelled_markup );
		$this->assertStringContainsString(
			'<span data-pwforms-page-heading-label="" id="pwforms-instance-page-0-heading-label">Review</span>',
			$labelled_markup
		);

		[ $malformed_markup, $malformed_label_id ] = $method->invoke(
			$renderer,
			'<h2 title="Incomplete">Review',
			'pwforms-instance-page-0-heading'
		);
		$this->assertSame( '', $malformed_label_id );
		$this->assertStringNotContainsString( 'data-pwforms-page-heading-label', $malformed_markup );

		$wrap_page = new \ReflectionMethod( Form_Renderer::class, 'wrap_page' );
		$fallback  = $wrap_page->invoke( $renderer, $malformed_markup, array(), 0, $malformed_label_id );
		$this->assertStringContainsString( 'aria-label="Step 1 of 1"', $fallback );
		$this->assertStringNotContainsString( 'aria-labelledby=', $fallback );
	}

	public function test_render_page_recalculates_forward_defaults_from_runtime_values(): void {
		$content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"quantity","label":"Quantity","defaultValue":"2"} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"double","label":"Double","defaultValue":"=%quantity% * 2"} /-->'
			. '<!-- /wp:pwforms/page -->';
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => $content,
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render_page(
			$form_id,
			1,
			array( 'quantity' => '4' )
		);

		$this->assertMatchesRegularExpression( '/name="double"[\s\S]*?value="8"/', $html );
	}

	public function test_render_page_wraps_legacy_unpaged_form_as_implicit_page_zero(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Legacy Unpaged Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			)
		);

		$renderer = new Form_Renderer( new Form_Schema_Parser() );

		$page0 = $renderer->render_page( $form_id, 0 );
		$this->assertStringContainsString( 'class="pwforms-page"', $page0 );
		$this->assertStringContainsString( 'name="name"', $page0 );

		// There is no second page for a legacy form.
		$this->assertSame( '', $renderer->render_page( $form_id, 1 ) );
	}

	public function test_render_emits_next_and_previous_button_actions(): void {
		$content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->'
			. '<!-- wp:pwforms/buttons -->'
			. '<!-- wp:pwforms/button {"text":"Back","action":"previous"} /-->'
			. '<!-- wp:pwforms/button {"text":"Continue","action":"next"} /-->'
			. '<!-- /wp:pwforms/buttons -->'
			. '<!-- /wp:pwforms/page -->';

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Nav Buttons Form',
				'post_content' => $content,
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		// Authored next/previous buttons render as inert type=button with their
		// action attribute (Phase 2 wires the navigation behaviour).
		$this->assertStringContainsString( 'data-pwforms-action="next"', $html );
		$this->assertStringContainsString( 'data-pwforms-action="previous"', $html );
		$this->assertStringNotContainsString( 'type="next"', $html );
		$this->assertStringNotContainsString( 'type="previous"', $html );
	}

	/**
	 * Point 12b: choice groups wrap their options in `.pwforms-field__choices`
	 * so the fieldset can become a legend+choices grid that follows the label
	 * position. The wrapper must appear for both checkbox and radio groups.
	 */
	public function test_render_wraps_choice_group_options_in_choices_container(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Choice Groups Form',
				'post_content' => '<!-- wp:pwforms/multiple-checkboxes {"fieldKey":"topics","label":"Topics","options":[{"value":"alpha","label":"Alpha"},{"value":"beta","label":"Beta"}]} /-->'
					. '<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","options":[{"value":"basic","label":"Basic"},{"value":"pro","label":"Pro"}]} /-->',
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		// Two choice groups → two `.pwforms-field__choices` wrappers, each nested
		// inside its fieldset (the legend immediately precedes the wrapper). The
		// fieldset opening tag spans multiple lines, so match the legend→choices
		// adjacency rather than the whole tag.
		$this->assertSame( 2, substr_count( $html, '<div class="pwforms-field__choices">' ) );
		$this->assertStringContainsString( 'pwforms-field--multiple-checkboxes', $html );
		$this->assertStringContainsString( 'pwforms-field--radio-buttons', $html );
		$this->assertMatchesRegularExpression(
			'/<legend[^>]*>Topics<\/legend>\s*<div class="pwforms-field__choices">/s',
			$html
		);
		$this->assertMatchesRegularExpression(
			'/<legend[^>]*>Plan<\/legend>\s*<div class="pwforms-field__choices">/s',
			$html
		);
	}

	/**
	 * Point 12b: the left label position is carried on the form root so the CSS
	 * grid aligns choice-group legends in the label column. Assert the structural
	 * class (the layout itself is CSS, exercised visually in e2e).
	 */
	public function test_render_left_position_class_present_with_choice_groups(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Left Choice Groups',
				'post_content' => '<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","options":[{"value":"basic","label":"Basic"}]} /-->',
			)
		);
		update_post_meta( $form_id, Meta_Keys::LABEL_POSITION, 'left' );

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertStringContainsString( 'pwforms-form--label-left', $html );
		$this->assertStringContainsString( 'class="pwforms-field pwforms-field--radio-buttons', $html );
		$this->assertStringContainsString( '<legend class="pwforms-field__label">Plan</legend>', $html );
		$this->assertStringContainsString( '<div class="pwforms-field__choices">', $html );
	}

	/**
	 * Point 12: a default-selected option renders selected/checked in every
	 * choice control type (checkbox `checked`, radio `checked`, select
	 * `selected`).
	 */
	public function test_render_marks_default_options_selected(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Defaults Form',
				'post_content' => '<!-- wp:pwforms/multiple-checkboxes {"fieldKey":"topics","label":"Topics","options":[{"value":"alpha","label":"Alpha","defaultChecked":true},{"value":"beta","label":"Beta","defaultChecked":false}]} /-->'
					. '<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","defaultValue":"pro","options":[{"value":"basic","label":"Basic"},{"value":"pro","label":"Pro"}]} /-->'
					. '<!-- wp:pwforms/dropdown {"fieldKey":"country","label":"Country","defaultValue":"de","options":[{"value":"ch","label":"Switzerland"},{"value":"de","label":"Germany"}]} /-->',
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		// Checkbox: alpha checked, beta not.
		$this->assertMatchesRegularExpression( '/value="alpha"\s+checked/', $html );
		$this->assertDoesNotMatchRegularExpression( '/value="beta"\s+checked/', $html );
		// Radio: pro checked.
		$this->assertMatchesRegularExpression( '/value="pro"\s+checked/', $html );
		// Select: Germany selected.
		$this->assertMatchesRegularExpression( '/value="de"\s+selected/', $html );
	}

	/**
	 * Point 13: the dropdown placeholder option is INDEPENDENT of the default
	 * value. With `showPlaceholder` true (the default), a leading empty option
	 * renders using the configured text.
	 */
	public function test_render_dropdown_shows_placeholder_when_enabled(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Dropdown Placeholder On',
				'post_content' => '<!-- wp:pwforms/dropdown {"fieldKey":"country","label":"Country","placeholder":"Pick a country","options":[{"value":"ch","label":"Switzerland"}]} /-->',
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertStringContainsString( '<option value="">Pick a country</option>', $html );
	}

	/**
	 * Point 13: with `showPlaceholder` false the leading prompt option is
	 * absent even when a default value pre-selects a real option, proving the
	 * two concerns are decoupled.
	 */
	public function test_render_dropdown_hides_placeholder_when_disabled_independent_of_default(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Dropdown Placeholder Off',
				'post_content' => '<!-- wp:pwforms/dropdown {"fieldKey":"country","label":"Country","showPlaceholder":false,"defaultValue":"de","options":[{"value":"ch","label":"Switzerland"},{"value":"de","label":"Germany"}]} /-->',
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		// No empty/prompt option at all.
		$this->assertStringNotContainsString( '<option value="">', $html );
		$this->assertStringNotContainsString( 'Choose an option', $html );
		// The default still pre-selects its real option.
		$this->assertMatchesRegularExpression( '/value="de"\s+selected/', $html );
	}

	/**
	 * Point 13: a required dropdown with `showPlaceholder` false and no default
	 * renders no prompt option (the first real option becomes the implicit
	 * default), and never emits an empty <option>.
	 */
	public function test_render_required_dropdown_no_placeholder_no_default(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Required Dropdown No Placeholder',
				'post_content' => '<!-- wp:pwforms/dropdown {"fieldKey":"country","label":"Country","showPlaceholder":false,"options":[{"value":"ch","label":"Switzerland"},{"value":"de","label":"Germany"}],"validationRules":[{"id":"e51b86ac-8e53-4129-8d1f-ac888e60965e","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->',
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertStringContainsString( 'required', $html );
		$this->assertStringNotContainsString( '<option value="">', $html );
	}

	/**
	 * Point 5: the embed editor preview (is_preview + first_page_only) renders
	 * ONLY the first page. A page-2 field must be absent, the buttons render, and
	 * a multi-page form shows the "Page 1 of N" badge.
	 */
	public function test_first_page_preview_renders_only_first_page_with_badge(): void {
		$content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:core/heading {"level":2} --><h2>Your details</h2><!-- /wp:core/heading -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"first-name","label":"First name"} /-->'
			. '<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- /wp:pwforms/buttons -->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} -->'
			. '<!-- wp:pwforms/textarea {"fieldKey":"secret-message","label":"Secret message"} /-->'
			. '<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->'
			. '<!-- /wp:pwforms/page -->';

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Multi Page Preview Form',
				'post_content' => $content,
			)
		);

		$renderer = new Form_Renderer( new Form_Schema_Parser() );
		$preview  = $renderer->render( $form_id, true, true );

		// Exactly ONE page wrapper, and it is page 0.
		$this->assertSame( 1, substr_count( $preview, 'class="pwforms-page"' ) );
		$this->assertStringContainsString( 'data-page-index="0"', $preview );
		$this->assertStringContainsString( 'data-pwforms-preview="first-page"', $preview );
		$this->assertStringContainsString( 'pwforms-form--preview-page', $preview );

		// Page 1's field is present; page 2's field is NOT.
		$this->assertStringContainsString( 'name="first-name"', $preview );
		$this->assertStringNotContainsString( 'name="secret-message"', $preview );

		// The first page's buttons render (so they can be spaced in CSS).
		$this->assertStringContainsString( 'class="wp-block-buttons"', $preview );
		$this->assertStringContainsString( '>Next</button>', $preview );

		// Multi-page badge announces the hidden pages.
		$this->assertStringContainsString( 'pwforms-form__page-badge', $preview );
		$this->assertStringContainsString( 'Page 1 of 2', $preview );
		$this->assertSame( 1, substr_count( $preview, 'data-pwforms-schema' ) );
		$this->assertStringContainsString( '"key":"secret-message"', $preview );
	}

	/**
	 * Point 5: a single-page (paged) form previews without the multi-page badge —
	 * only one page exists, so there is nothing to count beyond it.
	 */
	public function test_first_page_preview_single_page_has_no_badge(): void {
		$content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->'
			. '<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->'
			. '<!-- /wp:pwforms/page -->';

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Single Page Preview Form',
				'post_content' => $content,
			)
		);

		$renderer = new Form_Renderer( new Form_Schema_Parser() );
		$preview  = $renderer->render( $form_id, true, true );

		$this->assertSame( 1, substr_count( $preview, 'class="pwforms-page"' ) );
		$this->assertStringContainsString( 'name="name"', $preview );
		$this->assertStringNotContainsString( 'pwforms-form__page-badge', $preview );
		$this->assertStringNotContainsString( 'Page 1 of', $preview );
	}

	/**
	 * Point 5: an un-paged (legacy) form previews its implicit single page with
	 * no badge — the same shape it submits with.
	 */
	public function test_first_page_preview_unpaged_form_wraps_implicit_page(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Unpaged Preview Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->'
					. '<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
			)
		);

		$renderer = new Form_Renderer( new Form_Schema_Parser() );
		$preview  = $renderer->render( $form_id, true, true );

		$this->assertSame( 1, substr_count( $preview, 'class="pwforms-page"' ) );
		$this->assertStringContainsString( 'name="name"', $preview );
		$this->assertStringNotContainsString( 'pwforms-form__page-badge', $preview );
	}

	/**
	 * Point 5: the FRONTEND (non-preview) render is unchanged — it always renders
	 * ALL pages. Asserts the full multi-page form still renders both pages and
	 * carries NO preview markup.
	 */
	public function test_frontend_render_unchanged_renders_all_pages(): void {
		$content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"first-name","label":"First name"} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} -->'
			. '<!-- wp:pwforms/textarea {"fieldKey":"secret-message","label":"Secret message"} /-->'
			. '<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->'
			. '<!-- /wp:pwforms/page -->';

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Frontend Full Form',
				'post_content' => $content,
			)
		);

		$renderer = new Form_Renderer( new Form_Schema_Parser() );
		$html     = $renderer->render( $form_id );

		$this->assertSame( 2, substr_count( $html, 'class="pwforms-page"' ) );
		$this->assertStringContainsString( 'name="first-name"', $html );
		$this->assertStringContainsString( 'name="secret-message"', $html );
		$this->assertStringNotContainsString( 'pwforms-form--preview', $html );
		$this->assertStringNotContainsString( 'pwforms-form__page-badge', $html );
	}

	/**
	 * Point 5: an empty form preview keeps the "no fields yet" message rather than
	 * a bare page wrapper.
	 */
	public function test_first_page_preview_empty_form_shows_message(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Empty Preview Form',
				'post_content' => '',
			)
		);

		$renderer = new Form_Renderer( new Form_Schema_Parser() );
		$preview  = $renderer->render( $form_id, true, true );

		$this->assertStringContainsString( 'This form has no fields yet.', $preview );
		$this->assertStringNotContainsString( 'pwforms-form__page-badge', $preview );
	}

	/**
	 * WX-3 fix: a per-embed label-position override is applied on the PUBLIC
	 * FRONTEND render (not just the editor preview). The form default is 'top';
	 * the embed overrides it to 'left', so the rendered `.pwforms-form` must carry
	 * `--label-left`, NOT the form's `--label-top` default.
	 *
	 * This is the regression guard for the reported bug: the override reached the
	 * editor preview but was dropped on the published page, leaving labels in the
	 * form's default position.
	 */
	public function test_frontend_render_applies_embed_label_position_override(): void {
		$embed_id = '68000000-0000-4000-8000-000000000001';
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Override Frontend Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","placeholder":"Your name"} /-->',
			)
		);
		update_post_meta( $form_id, Meta_Keys::LABEL_POSITION, 'top' );
		$source_id = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:pwforms/form {"formId":' . $form_id . ',"embedId":"' . $embed_id . '","overrideLabelPosition":true,"labelPosition":"left"} /-->',
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render(
			$form_id,
			false,
			false,
			$source_id,
			$embed_id
		);

		$form = new WP_HTML_Tag_Processor( $html );
		$this->assertTrue( $form->next_tag( 'FORM' ) );
		$this->assertTrue( $form->has_class( 'pwforms-form--label-left' ) );
		$this->assertFalse( $form->has_class( 'pwforms-form--label-top' ) );
		// Not a preview render: no preview modifier leaks onto the public page.
		$this->assertStringNotContainsString( 'pwforms-form--preview', $html );
	}

	/**
	 * WX-3 fix: the 'inside' override is honoured on the frontend too, including
	 * its placeholder-as-label behaviour (proving the override drives the same
	 * rendering branch as a form-level 'inside' position).
	 */
	public function test_frontend_render_applies_inside_label_position_override(): void {
		$embed_id = '69000000-0000-4000-8000-000000000001';
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Inside Override Frontend Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","placeholder":"Your name"} /-->',
			)
		);
		update_post_meta( $form_id, Meta_Keys::LABEL_POSITION, 'top' );
		$source_id = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:pwforms/form {"formId":' . $form_id . ',"embedId":"' . $embed_id . '","overrideLabelPosition":true,"labelPosition":"inside"} /-->',
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render(
			$form_id,
			false,
			false,
			$source_id,
			$embed_id
		);

		$form = new WP_HTML_Tag_Processor( $html );
		$this->assertTrue( $form->next_tag( 'FORM' ) );
		$this->assertTrue( $form->has_class( 'pwforms-form--label-inside' ) );
		$this->assertFalse( $form->has_class( 'pwforms-form--label-top' ) );
		// 'inside' moves the label into the placeholder and hides the visible span.
		$this->assertStringContainsString( 'pwforms-field__label--screen-reader', $html );
		$this->assertStringContainsString( 'placeholder="Name"', $html );
	}

	/**
	 * WX-3 fix: a NON-overriding embed (overrideLabelPosition false / absent) still
	 * INHERITS the form's own label position on the frontend. No regression: the
	 * form default 'top' must win when the placement does not override.
	 */
	public function test_frontend_render_without_override_inherits_form_label_position(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Inherit Frontend Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","placeholder":"Your name"} /-->',
			)
		);
		update_post_meta( $form_id, Meta_Keys::LABEL_POSITION, 'top' );

		// Embed carries a labelPosition value but the override toggle is OFF, so the
		// value must be IGNORED and the form default ('top') used.
		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render(
			$form_id,
			false,
			false,
			0,
			'',
			array(
				'overrideLabelPosition' => false,
				'labelPosition'         => 'left',
			)
		);

		$this->assertStringContainsString( 'class="pwforms-form pwforms-form--label-top"', $html );
		$this->assertStringNotContainsString( 'pwforms-form--label-left', $html );
	}

	public function test_render_emits_hex_encoded_visibility_schema_and_decorates_existing_roots(): void {
		global $wpdb;

		$page_source      = '=contains("</script><script>alert(1)</script>", "x")';
		$field_source     = '=true';
		$group_source     = '=%name% == "Ada"';
		$paragraph_source = '=true';
		$content          = '<!-- wp:pwforms/page ' . wp_json_encode(
			array(
				'pageIndex'           => 0,
				'visibilityCondition' => $page_source,
			)
		) . ' -->'
			. '<!-- wp:pwforms/textfield ' . wp_json_encode(
				array(
					'fieldKey'            => 'name',
					'label'               => 'Name',
					'visibilityCondition' => $field_source,
				)
			)
			. ' /-->'
			. '<!-- wp:core/group ' . wp_json_encode(
				array(
					'className'           => 'kept-group-class',
					'visibilityCondition' => $group_source,
				)
			)
			. ' --><div class="wp-block-group kept-group-class">'
			. '<!-- wp:core/paragraph ' . wp_json_encode( array( 'visibilityCondition' => $paragraph_source ) ) . ' -->'
			. '<p class="kept-paragraph-class">Copy</p><!-- /wp:core/paragraph -->'
			. '</div><!-- /wp:core/group -->'
			. '<!-- /wp:pwforms/page -->';
		$form_id          = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => '',
			)
		);
		$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $form_id ), array( '%s' ), array( '%d' ) );
		clean_post_cache( $form_id );
		$renderer = new Form_Renderer( new Form_Schema_Parser() );

		$this->assertFalse( has_filter( 'render_block', array( $renderer, 'decorate_rendered_block' ) ) );
		$html = $renderer->render( $form_id );
		$this->assertFalse( has_filter( 'render_block', array( $renderer, 'decorate_rendered_block' ) ) );

		$this->assertSame( 1, substr_count( $html, 'data-pwforms-visibility-schema' ) );
		$this->assertStringContainsString( '\\u003C\/script\\u003E', $html );
		$this->assertStringNotContainsString( $page_source, $html );
		$this->assertMatchesRegularExpression(
			'/<div(?=[^>]*class="[^"]*pwforms-page[^"]*pwforms-condition[^"]*")(?=[^>]*data-pwforms-condition-id="pwforms-condition-0-pwforms-page")[^>]*><div class="pwforms-page__content">/',
			$html
		);
		$this->assertMatchesRegularExpression(
			'/<label(?=[^>]*class="[^"]*pwforms-field[^"]*pwforms-condition[^"]*")(?=[^>]*data-pwforms-condition-id="pwforms-condition-0-0-pwforms-textfield")[^>]*>/',
			$html
		);
		$this->assertMatchesRegularExpression(
			'/<div(?=[^>]*class="[^"]*wp-block-group[^"]*kept-group-class[^"]*pwforms-condition[^"]*")(?=[^>]*data-pwforms-condition-id="pwforms-condition-0-1-core-group")[^>]*>/',
			$html
		);
		$this->assertMatchesRegularExpression(
			'/<p(?=[^>]*class="[^"]*kept-paragraph-class[^"]*pwforms-condition[^"]*")(?=[^>]*data-pwforms-condition-id="pwforms-condition-0-1-0-core-paragraph")[^>]*>Copy<\/p>/',
			$html
		);
		$this->assertSame( 4, substr_count( $html, 'data-pwforms-condition-id=' ) );

		$this->assertSame( 1, preg_match( '#<script type="application/json" data-pwforms-visibility-schema>(.*?)</script>#s', $html, $matches ) );
		$descriptors = json_decode( $matches[1], true, 512, JSON_THROW_ON_ERROR );
		$this->assertSame( $page_source, $descriptors[0]['source'] );
		$this->assertSame( array( 0, 0, 1, 1 ), array_column( $descriptors, 'fieldBoundary' ) );
		$this->assertSame( 'name', $descriptors[1]['fieldKey'] );
		$this->assertSame(
			array( 'pwforms-condition-0-pwforms-page', 'pwforms-condition-0-1-core-group' ),
			$descriptors[3]['ancestorIds']
		);

		$page_html = $renderer->render_page( $form_id, 0 );
		$this->assertStringContainsString( 'data-pwforms-condition-id="pwforms-condition-0-pwforms-page"', $page_html );
		$this->assertStringContainsString( 'data-pwforms-condition-id="pwforms-condition-0-1-core-group"', $page_html );
		$this->assertFalse( has_filter( 'render_block', array( $renderer, 'decorate_rendered_block' ) ) );

		$unrelated = render_block(
			array(
				'blockName'    => 'core/paragraph',
				'attrs'        => array(),
				'innerHTML'    => '<p>Unrelated</p>',
				'innerContent' => array( '<p>Unrelated</p>' ),
			)
		);
		$this->assertStringNotContainsString( 'pwforms-condition', $unrelated );
	}

	public function test_empty_conditions_keep_existing_markup_unmarked(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:pwforms/page {"visibilityCondition":""} -->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","visibilityCondition":""} /-->'
					. '<!-- /wp:pwforms/page -->',
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertStringNotContainsString( 'data-pwforms-condition-id', $html );
		$this->assertStringContainsString( '<script type="application/json" data-pwforms-visibility-schema>[]</script>', $html );
	}

	public function test_unpaged_nested_core_conditions_decorate_original_roots_and_schema(): void {
		$content = '<!-- wp:core/group {"className":"legacy-group","visibilityCondition":"=true"} -->'
			. '<div class="wp-block-group legacy-group">'
			. '<!-- wp:core/paragraph {"visibilityCondition":"=true"} --><p>Intro</p><!-- /wp:core/paragraph -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","visibilityCondition":"=false"} /-->'
			. '</div><!-- /wp:core/group -->';
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => wp_slash( $content ),
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertMatchesRegularExpression(
			'/<div(?=[^>]*class="[^"]*wp-block-group[^"]*legacy-group[^"]*pwforms-condition[^"]*")(?=[^>]*data-pwforms-condition-id="pwforms-condition-0-core-group")[^>]*><div class="wp-block-group__inner-container/',
			$html
		);
		$this->assertStringContainsString( 'data-pwforms-condition-id="pwforms-condition-0-0-core-paragraph"', $html );
		$this->assertStringContainsString( 'data-pwforms-condition-id="pwforms-condition-0-1-pwforms-textfield"', $html );
		$this->assertSame( 3, substr_count( $html, 'data-pwforms-condition-id=' ) );

		$this->assertSame( 1, preg_match( '#<script type="application/json" data-pwforms-visibility-schema>(.*?)</script>#s', $html, $matches ) );
		$descriptors = json_decode( $matches[1], true, 512, JSON_THROW_ON_ERROR );
		$this->assertSame(
			array(
				'pwforms-condition-0-core-group',
				'pwforms-condition-0-0-core-paragraph',
				'pwforms-condition-0-1-pwforms-textfield',
			),
			array_column( $descriptors, 'id' )
		);
		$this->assertSame( array( 'pwforms-condition-0-core-group' ), $descriptors[2]['ancestorIds'] );
		$this->assertSame( 0, $descriptors[2]['fieldBoundary'] );
	}

	public function test_saved_runtime_id_on_unsupported_block_cannot_duplicate_a_valid_marker(): void {
		$valid_id = 'pwforms-condition-0-pwforms-textfield';
		$content  = '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","visibilityCondition":"=true"} /-->'
			. '<!-- wp:core/code {"pwformsConditionId":"' . $valid_id . '","visibilityCondition":"=true"} -->'
			. '<pre class="wp-block-code"><code>Example</code></pre><!-- /wp:core/code -->';
		$form_id  = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => wp_slash( $content ),
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertSame( 1, substr_count( $html, 'data-pwforms-condition-id="' . $valid_id . '"' ) );
		$this->assertSame( 1, preg_match( '#<script type="application/json" data-pwforms-visibility-schema>(.*?)</script>#s', $html, $matches ) );
		$descriptors = json_decode( $matches[1], true, 512, JSON_THROW_ON_ERROR );
		$this->assertCount( 1, $descriptors );
		$this->assertSame( $valid_id, $descriptors[0]['id'] );
		$this->assertStringContainsString( '<pre class="wp-block-code"><code>Example</code></pre>', $html );
		$this->assertDoesNotMatchRegularExpression( '/<pre[^>]*pwforms-condition/', $html );
	}

	public function test_password_render_never_emits_default_and_normalizes_autocomplete(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password","defaultValue":"secret","autocomplete":"new-password"} /-->',
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertMatchesRegularExpression( '/type="password"[^>]*autocomplete="new-password"[^>]*value=""/', $html );
		$this->assertStringNotContainsString( 'value="secret"', $html );
		$this->assertStringNotContainsString( 'data-pwforms-type="password"', $html );
	}

	/** Assert the exact text content inside one bounded rendered element. */
	private function assert_element_text( string $html, string $tag, string $expected, ?string $id = null ): void {
		$tag_pattern = preg_quote( $tag, '/' );
		$id_pattern  = null === $id ? '' : '(?=[^>]*\bid="' . preg_quote( $id, '/' ) . '")';
		$matched     = preg_match( '/<' . $tag_pattern . '\b' . $id_pattern . '[^>]*>(.*?)<\/' . $tag_pattern . '>/is', $html, $matches );

		$this->assertSame( 1, $matched, sprintf( 'Expected a matching <%s> element.', $tag ) );
		if ( 1 !== $matched ) {
			return;
		}

		$text = html_entity_decode( wp_strip_all_tags( $matches[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$this->assertSame( $expected, trim( $text ) );
	}
}
