<?php
/**
 * Unified form and standalone field block renderer integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Response_Schema_Snapshot;

final class FormRendererIntegrationTest extends Integration_Test_Case {

	public function test_render_stays_within_bounded_db_queries_regardless_of_field_or_page_count(): void {
		$small_form = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->'
			. '<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->'
			. '<!-- /wp:pwforms/page -->'
		);

		$pages = '';
		for ( $page = 0; $page < 3; ++$page ) {
			$pages .= '<!-- wp:pwforms/page {"pageIndex":' . $page . '} -->';
			for ( $f = 0; $f < 4; ++$f ) {
				$key    = sprintf( 'field_%d_%d', $page, $f );
				$pages .= '<!-- wp:pwforms/textfield {"fieldKey":"' . $key . '","label":"Field ' . $key . '"} /-->';
			}
			$pages .= '<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- /wp:pwforms/buttons -->';
			$pages .= '<!-- /wp:pwforms/page -->';
		}
		$large_form = $this->create_form( $pages );

		$renderer = new Form_Renderer( new Form_Schema_Parser() );
		// Warm up post/meta caches before comparing query counts.
		$renderer->render( $small_form );
		$renderer->render( $large_form );

		$small = $this->count_db_queries( static fn(): string => $renderer->render( $small_form ) );
		$large = $this->count_db_queries( static fn(): string => $renderer->render( $large_form ) );

		$this->assertStringContainsString( 'name="email"', $small['result'] );
		$this->assertStringContainsString( 'name="field_2_3"', $large['result'] );
		$this->assertLessThanOrEqual(
			$small['count'] + 2,
			$large['count'],
			'Form_Renderer::render() must not issue per-field or per-page DB queries.'
		);
	}

	public function test_pagination_buttons_disable_only_impossible_directions_and_normalize_unknown_actions(): void {
		$multi = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":7} --><!-- wp:pwforms/buttons -->'
			. '<!-- wp:pwforms/button {"text":"First Back","action":"previous"} /-->'
			. '<!-- wp:pwforms/button {"text":"First Next","action":"next"} /-->'
			. '<!-- wp:pwforms/button {"text":"Send","action":"submit"} /-->'
			. '<!-- wp:pwforms/button {"text":"Clear","action":"reset","className":"is-style-outline"} /-->'
			. '<!-- /wp:pwforms/buttons --><!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":3} --><!-- wp:pwforms/buttons -->'
			. '<!-- wp:pwforms/button {"text":"Last Back","action":"previous"} /-->'
			. '<!-- wp:pwforms/button {"text":"Last Next","action":"next"} /-->'
			. '<!-- wp:pwforms/button {"text":"Unknown","action":"unexpected"} /-->'
			. '<!-- /wp:pwforms/buttons --><!-- /wp:pwforms/page -->'
		);

		$renderer = new Form_Renderer( new Form_Schema_Parser() );
		$html     = $renderer->render( $multi );

		$this->assertStringContainsString( 'data-pwforms-action="previous" disabled aria-disabled="true" data-pwforms-action-unavailable="no-previous-page">First Back</button>', $html );
		$this->assertStringContainsString( 'data-pwforms-action="next">First Next</button>', $html );
		$this->assertStringContainsString( 'data-pwforms-action="previous">Last Back</button>', $html );
		$this->assertStringContainsString( 'data-pwforms-action="next" disabled aria-disabled="true" data-pwforms-action-unavailable="no-next-page">Last Next</button>', $html );
		$this->assertStringContainsString( 'class="wp-block-button is-style-outline"', $html );
		$this->assertStringContainsString( 'type="submit" data-pwforms-action="submit">Unknown</button>', $html );
		$this->assertStringNotContainsString( 'type="reset"', $html );
		$this->assertStringNotContainsString( 'type="next"', $html );

		// Single authored page disables both previous and next; empty buttons group adds no implicit submit.
		$single = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/buttons -->'
			. '<!-- wp:pwforms/button {"text":"Only Back","action":"previous"} /-->'
			. '<!-- wp:pwforms/button {"text":"Only Next","action":"next"} /-->'
			. '<!-- /wp:pwforms/buttons --><!-- /wp:pwforms/page -->'
		);
		$single_html = $renderer->render( $single );
		$this->assertStringContainsString( 'data-pwforms-action-unavailable="no-previous-page">Only Back</button>', $single_html );
		$this->assertStringContainsString( 'data-pwforms-action-unavailable="no-next-page">Only Next</button>', $single_html );

		$empty_buttons = $this->create_form( '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/buttons --><!-- /wp:pwforms/buttons --><!-- /wp:pwforms/page -->' );
		$empty_html    = $renderer->render( $empty_buttons );
		$this->assertStringContainsString( 'wp-block-buttons', $empty_html );
		$this->assertStringNotContainsString( 'data-pwforms-action=', $empty_html );
	}

	public function test_accessible_form_and_page_naming_with_headings_and_malformed_fallback(): void {
		$form_id = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:core/heading {"placeholder":"Form Page Title"} --><h2 class="wp-block-heading"></h2><!-- /wp:core/heading -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->'
			. '<!-- wp:core/heading {"level":3} --><h3 class="wp-block-heading">Subheading</h3><!-- /wp:core/heading -->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} -->'
			. '<!-- wp:core/heading {"level":2,"anchor":"details-anchor"} --><h2 class="wp-block-heading" id="details-anchor" title="1 > 0">Your details</h2><!-- /wp:core/heading -->'
			. '<!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":2} -->'
			. '<!-- wp:core/heading {"level":2} --><h2 title="Incomplete">Unclosed<!-- /wp:core/heading -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"note","label":"Note"} /-->'
			. '<!-- /wp:pwforms/page -->',
			array(),
			array( 'post_title' => 'Contact & Support' )
		);

		$parser   = new Form_Schema_Parser();
		$renderer = new Form_Renderer( $parser );
		$html     = $renderer->render( $form_id );

		$this->assertStringContainsString( 'aria-label="Contact &amp; Support"', $html );
		$this->assertStringNotContainsString( 'aria-labelledby="pwforms-form', $html );

		// Blank managed H2 omitted; authored H2 with anchor kept and linked via unique label span; malformed H2 falls back to step label.
		$page_tags  = new WP_HTML_Tag_Processor( $html );
		$page_attrs = array();
		while ( $page_tags->next_tag( array( 'tag_name' => 'DIV', 'class_name' => 'pwforms-page' ) ) ) {
			$page_attrs[] = array(
				'role'         => $page_tags->get_attribute( 'role' ),
				'tabindex'     => $page_tags->get_attribute( 'tabindex' ),
				'label_source' => $page_tags->get_attribute( 'data-pwforms-page-label-source' ),
				'labelled_by'  => $page_tags->get_attribute( 'aria-labelledby' ),
				'aria_label'   => $page_tags->get_attribute( 'aria-label' ),
			);
		}
		$this->assertCount( 3, $page_attrs );
		$this->assertSame( 'step', $page_attrs[0]['label_source'] );
		$this->assertSame( 'heading', $page_attrs[1]['label_source'] );
		$this->assertNotSame( '', (string) $page_attrs[1]['labelled_by'] );
		$this->assertNotSame( 'details-anchor', $page_attrs[1]['labelled_by'] );
		$this->assertStringContainsString( 'id="' . $page_attrs[1]['labelled_by'] . '"', $html );
		$this->assertStringContainsString( 'id="details-anchor"', $html );
		$this->assertSame( 'step', $page_attrs[2]['label_source'] );
		$this->assertNull( $page_attrs[2]['labelled_by'] );
		$this->assertNotSame( '', (string) $page_attrs[2]['aria_label'] );

		// Projected title filter is respected in first-page preview.
		$this->track_filter( 'the_title', static fn( string $title, int $id ): string => $form_id === $id ? 'Kontakt' : $title, 10, 2 );
		$this->assertStringContainsString( 'aria-label="Kontakt"', $renderer->render( $form_id, true, true ) );
	}

	public function test_validation_schema_escaping_nested_layout_parity_and_instance_isolation(): void {
		global $wpdb;

		$required = array(
			array( 'id' => '00000000-0000-4000-8000-000000000001', 'type' => 'required', 'parameters' => array(), 'messageMode' => 'default', 'message' => '' ),
		);
		$content  = '<!-- wp:core/group --><div class="wp-block-group">'
			. '<!-- wp:pwforms/textfield ' . wp_json_encode(
				array(
					'fieldKey'        => 'quote',
					'label'           => 'Quote',
					'validationRules' => array(
						$required[0],
						array(
							'id'          => '00000000-0000-4000-8000-000000000002',
							'type'        => 'custom_formula',
							'parameters'  => array( 'formula' => '=%value% == "</script>\\\\quoted"' ),
							'messageMode' => 'custom',
							'message'     => '</script><script>alert(1)</script>',
						),
						array(
							'id'          => '00000000-0000-4000-8000-000000000003',
							'type'        => 'minimum_length',
							'parameters'  => array( 'length' => 3 ),
							'messageMode' => 'default',
							'message'     => '',
						),
					),
				)
			) . ' /-->'
			. '<!-- wp:pwforms/textarea ' . wp_json_encode( array( 'fieldKey' => 'area', 'label' => 'Area', 'validationRules' => $required ) ) . ' /-->'
			. '<!-- wp:pwforms/single-checkbox ' . wp_json_encode( array( 'fieldKey' => 'consent', 'label' => 'Consent', 'validationRules' => $required ) ) . ' /-->'
			. '<!-- wp:pwforms/multiple-checkboxes ' . wp_json_encode( array( 'fieldKey' => 'topics', 'label' => 'Topics', 'options' => array( array( 'value' => 'a', 'label' => 'A' ) ), 'validationRules' => $required ) ) . ' /-->'
			. '<!-- wp:pwforms/radio-buttons ' . wp_json_encode( array( 'fieldKey' => 'plan', 'label' => 'Plan', 'options' => array( array( 'value' => 'pro', 'label' => 'Pro' ) ), 'validationRules' => $required ) ) . ' /-->'
			. '<!-- wp:pwforms/dropdown ' . wp_json_encode( array( 'fieldKey' => 'country', 'label' => 'Country', 'options' => array( array( 'value' => 'ch', 'label' => 'Switzerland' ) ), 'validationRules' => $required ) ) . ' /-->'
			. '</div><!-- /wp:core/group -->';

		$form_id = $this->create_form( '' );
		$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $form_id ), array( '%s' ), array( '%d' ) );
		clean_post_cache( $form_id );

		$renderer = new Form_Renderer( new Form_Schema_Parser() );
		$first    = $renderer->render( $form_id );
		$second   = $renderer->render( $form_id );

		$this->assertMatchesRegularExpression( '/<form\b[^>]*\snovalidate/', $first );
		$this->assertStringContainsString( '\\u003C\\/script\\u003E', $first );
		$this->assertStringNotContainsString( '</script><script>alert(1)</script>', $first );
		$this->assertSame( 6, substr_count( $first, 'class="pwforms-field__error"' ) );
		$this->assertSame( 6, substr_count( $first, 'aria-invalid="false"' ) );
		$this->assertSame( 6, substr_count( $first, 'aria-required="true"' ) );
		$this->assertDoesNotMatchRegularExpression( '/<(?:input|select|textarea)[^>]*\srequired(?:\s|=|\/?>)/', $first );
		$this->assertStringNotContainsString( ' minlength=', $first );
		$this->assertStringNotContainsString( ' maxlength=', $first );
		$this->assertStringNotContainsString( ' pattern=', $first );

		// Repeated embeds have distinct per-instance prefixes and isolated schemas.
		preg_match( '/data-pwforms-instance="([^"]+)"/', $first, $first_id );
		preg_match( '/data-pwforms-instance="([^"]+)"/', $second, $second_id );
		$this->assertNotSame( $first_id[1], $second_id[1] );
		$this->assertStringContainsString( 'aria-describedby="' . $first_id[1] . '-error-quote"', $first );
	}

	public function test_formulas_defaults_timezones_and_snapshot_page_runtime_recalculation(): void {
		global $wpdb;

		$content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield ' . wp_json_encode( array( 'fieldKey' => 'source', 'label' => 'Source', 'defaultValue' => '2' ) ) . ' /-->'
			. '<!-- wp:pwforms/textfield ' . wp_json_encode( array( 'fieldKey' => 'total', 'label' => 'Total', 'defaultValue' => '=%source% * 3' ) ) . ' /-->'
			. '<!-- wp:pwforms/textarea ' . wp_json_encode( array( 'fieldKey' => 'markup', 'label' => 'Markup', 'defaultValue' => '=("</script><script>alert(1)</script> & \\"quote\\"")' ) ) . ' /-->'
			. '<!-- wp:pwforms/textfield ' . wp_json_encode( array( 'fieldKey' => 'broken', 'label' => 'Broken', 'defaultValue' => '=if(true, 7, %missing%)' ) ) . ' /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} -->'
			. '<!-- wp:pwforms/textfield ' . wp_json_encode( array( 'fieldKey' => 'double', 'label' => 'Double', 'defaultValue' => '=%source% * 4' ) ) . ' /-->'
			. '<!-- /wp:pwforms/page -->';

		$form_id = $this->create_form( '' );
		$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $form_id ), array( '%s' ), array( '%d' ) );
		clean_post_cache( $form_id );

		$parser   = new Form_Schema_Parser();
		$renderer = new Form_Renderer( $parser );
		$html     = $renderer->render( $form_id );

		$this->assertMatchesRegularExpression( '/name="total"[\s\S]*?value="6"/', $html );
		$this->assertStringContainsString( '&lt;/script&gt;&lt;script&gt;alert(1)&lt;/script&gt;', $html );
		$this->assertMatchesRegularExpression( '/name="broken"[^>]*value=""/', $html );
		$this->assertStringContainsString( '"referenceError":"formula_unknown_variable"', $html );

		// Snapshot page rendering isolates the requested page, recalculates forward defaults, and returns '' out of range.
		$snapshot = ( new Response_Schema_Snapshot( $parser ) )->capture( $form_id );
		$page1    = $renderer->render_snapshot_page( $form_id, 1, $snapshot, array( 'source' => '5' ) );
		$this->assertStringContainsString( 'data-page-index="1"', $page1 );
		$this->assertMatchesRegularExpression( '/name="double"[\s\S]*?value="20"/', $page1 );
		$this->assertStringNotContainsString( 'name="source"', $page1 );
		$this->assertSame( '', $renderer->render_snapshot_page( $form_id, 5, $snapshot ) );

		// Formula context preserves fixed-offset and IANA compatibility timezones.
		$orig_tz     = get_option( 'timezone_string' );
		$orig_offset = get_option( 'gmt_offset' );
		try {
			update_option( 'timezone_string', '' );
			update_option( 'gmt_offset', 5.75 );
			preg_match( '#<script type="application/json" data-pwforms-formula-context>(.*?)</script>#s', $renderer->render( $form_id ), $m );
			$ctx = json_decode( $m[1], true, 512, JSON_THROW_ON_ERROR );
			$this->assertSame( '+05:45', $ctx['timezone'] );
			$this->assertMatchesRegularExpression( '/\+05:45$/', $ctx['serverTimestamp'] );

			update_option( 'timezone_string', 'US/Eastern' );
			update_option( 'gmt_offset', 0 );
			preg_match( '#<script type="application/json" data-pwforms-formula-context>(.*?)</script>#s', $renderer->render( $form_id ), $m2 );
			$this->assertSame( 'US/Eastern', json_decode( $m2[1], true, 512, JSON_THROW_ON_ERROR )['timezone'] );
		} finally {
			update_option( 'timezone_string', $orig_tz );
			update_option( 'gmt_offset', $orig_offset );
		}
	}

	/**
	 * @dataProvider provide_textfield_input_types
	 */
	public function test_whitelisted_input_types_and_contact_hints( string $input_type, string $expected_type, ?string $expected_inputmode ): void {
		$form_id = $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"typed","label":"Typed","inputType":"' . $input_type . '"} /-->'
		);
		$html    = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$input = new WP_HTML_Tag_Processor( $html );
		$this->assertTrue( $input->next_tag( 'INPUT' ) );
		$this->assertSame( $expected_type, $input->get_attribute( 'type' ) );
		$this->assertSame( $expected_inputmode, $input->get_attribute( 'inputmode' ) );
	}

	/** @return array<string, array{0: string, 1: string, 2: ?string}> */
	public static function provide_textfield_input_types(): array {
		return array(
			'text'     => array( 'text', 'text', null ),
			'email'    => array( 'email', 'text', 'email' ),
			'tel'      => array( 'tel', 'tel', null ),
			'url'      => array( 'url', 'text', 'url' ),
			'number'   => array( 'number', 'text', 'numeric' ),
			'password' => array( 'password', 'password', null ),
			'date'     => array( 'date', 'text', 'numeric' ),
			'time'     => array( 'time', 'text', 'numeric' ),
			'decimal'  => array( 'decimal', 'text', 'decimal' ),
			'currency' => array( 'currency', 'text', 'decimal' ),
			'unknown'  => array( 'color', 'text', null ),
		);
	}

	public function test_structured_currency_date_time_and_password_security(): void {
		$form_id = $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"date","label":"Date","inputType":"date","formatPattern":"YYYY-MM-DD"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"time","label":"Time","inputType":"time","formatPattern":"HH:MM AM/PM"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"amount","label":"Amount","inputType":"currency","decimalPlaces":2,"decimalSeparator":",","groupingSeparator":".","currencySymbol":"CHF","currencyPosition":"right","defaultValue":"1000.5"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password","defaultValue":"secret","autocomplete":"new-password"} /-->'
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertStringContainsString( 'data-pwforms-type="date" data-pwforms-format-pattern="YYYY-MM-DD" data-pwforms-mask="____-__-__"', $html );
		$this->assertMatchesRegularExpression( '/aria-describedby="[^"]+-help-date [^"]+-error-date"/', $html );
		$this->assertStringContainsString( 'data-pwforms-mask="__:__ AM/PM"', $html );
		$this->assertStringContainsString( 'value="1.000,50"', $html );
		$this->assertMatchesRegularExpression( '/<span class="pwforms-field__currency-symbol" aria-hidden="true">CHF<\/span>\s*<\/span>/', $html );
		$this->assertMatchesRegularExpression( '/type="password"[^>]*autocomplete="new-password"[^>]*value=""/', $html );
		$this->assertStringNotContainsString( 'secret', $html );
	}

	public function test_label_positions_columns_override_and_embed_placement_overrides(): void {
		$embed_id = '68000000-0000-4000-8000-000000000001';
		$form_id  = $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","placeholder":"Your name"} /-->'
			. '<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","options":[{"value":"basic","label":"Basic"}]} /-->'
			. '<!-- wp:pwforms/dropdown {"fieldKey":"country","label":"Country","options":[{"value":"ch","label":"Switzerland"}]} /-->'
			. '<!-- wp:columns {"pwformsRole":"form-columns","pwformsLabelPosition":"inside","className":"pwforms-form-columns"} --><div class="wp-block-columns pwforms-form-columns"><!-- wp:column --><div class="wp-block-column"><!-- wp:pwforms/textfield {"fieldKey":"col","label":"Column Field","placeholder":"Col placeholder"} /--></div><!-- /wp:column --></div><!-- /wp:columns -->',
			array( Meta_Keys::LABEL_POSITION => 'top' )
		);
		$source_id = $this->create_landing_page(
			$form_id,
			array(
				'embedId'               => $embed_id,
				'overrideLabelPosition' => true,
				'labelPosition'         => 'inside',
			)
		);

		$renderer = new Form_Renderer( new Form_Schema_Parser() );

		// Without active override, form default 'top' applies and column override scopes to the column only.
		$inherited = $renderer->render( $form_id, false, false, 0, '', array( 'overrideLabelPosition' => false, 'labelPosition' => 'left' ) );
		$this->assertStringContainsString( 'pwforms-form--label-top', $inherited );
		$this->assertStringContainsString( 'pwforms-form-columns--label-inside', $inherited );
		$this->assertStringContainsString( 'placeholder="Column Field"', $inherited );

		// Trusted embed placement overrides form default to 'inside' on public frontend; choice legends stay visible.
		$overridden = $renderer->render( $form_id, false, false, $source_id, $embed_id );
		$this->assertStringContainsString( 'pwforms-form--label-inside', $overridden );
		$this->assertStringNotContainsString( 'pwforms-form--label-top', $overridden );
		$this->assertStringContainsString( 'placeholder="Name"', $overridden );
		$this->assertStringContainsString( '<legend class="pwforms-field__label">Plan</legend>', $overridden );
		$this->assertStringContainsString( '<span class="pwforms-field__label">Country', $overridden );
		$this->assertSame( 2, substr_count( $overridden, 'pwforms-field__label--screen-reader' ) );
	}

	public function test_form_columns_preserves_core_layout_supports_nesting_conditions_and_preview_styles(): void {
		$theme_filter = static fn( \WP_Theme_JSON_Data $theme_json ): \WP_Theme_JSON_Data => $theme_json->update_with(
			array(
				'version'  => 3,
				'settings' => array(
					'spacing' => array(
						'blockGap'     => true,
						'spacingSizes' => array(
							array(
								'slug' => '60',
								'size' => '3rem',
								'name' => 'Large',
							),
						),
					),
				),
			)
		);
		add_filter( 'wp_theme_json_data_theme', $theme_filter );
		wp_clean_theme_json_cache();

		try {
			$form_id = $this->create_form(
				'<!-- wp:pwforms/page {"pageIndex":0} -->'
				. '<!-- wp:columns {"pwformsRole":"form-columns","pwformsLabelPosition":"top","isStackedOnMobile":false,"className":"pwforms-form-columns custom-cols","visibilityCondition":"=true","style":{"spacing":{"blockGap":{"left":"48px"}}}} -->'
				. '<div class="wp-block-columns is-not-stacked-on-mobile pwforms-form-columns custom-cols">'
				. '<!-- wp:column {"width":"33.33%"} --><div class="wp-block-column" style="flex-basis:33.33%">'
				. '<!-- wp:pwforms/textfield {"fieldKey":"first_name","label":"First name"} /-->'
				. '</div><!-- /wp:column -->'
				. '<!-- wp:column {"width":"66.66%"} --><div class="wp-block-column" style="flex-basis:66.66%">'
				. '<!-- wp:pwforms/textfield {"fieldKey":"last_name","label":"Last name"} /-->'
				. '</div><!-- /wp:column -->'
				. '</div><!-- /wp:columns -->'
				. '<!-- wp:columns {"pwformsRole":"form-columns","pwformsLabelPosition":"inherit","className":"pwforms-form-columns inherit-cols"} -->'
				. '<div class="wp-block-columns pwforms-form-columns inherit-cols"><!-- wp:column --><div class="wp-block-column">'
				. '<!-- wp:pwforms/textfield {"fieldKey":"inherit_field","label":"Inherit field"} /-->'
				. '</div><!-- /wp:column --></div><!-- /wp:columns -->'
				. '<!-- wp:group --><div class="wp-block-group">'
				. '<!-- wp:columns {"pwformsRole":"form-columns","pwformsLabelPosition":"inside","className":"pwforms-form-columns nested-cols","style":{"spacing":{"blockGap":"var:preset|spacing|60"}}} -->'
				. '<div class="wp-block-columns pwforms-form-columns nested-cols"><!-- wp:column --><div class="wp-block-column">'
				. '<!-- wp:pwforms/textfield {"fieldKey":"nested_field","label":"Nested field","placeholder":"Nested"} /-->'
				. '</div><!-- /wp:column --></div><!-- /wp:columns -->'
				. '</div><!-- /wp:group -->'
				. '<!-- wp:columns {"pwformsRole":"form-columns","pwformsLabelPosition":"top","isStackedOnMobile":false,"className":"fallback-cols"} -->'
				. '<!-- wp:column {"width":"40%"} --><!-- wp:pwforms/textfield {"fieldKey":"fallback_col","label":"Fallback col"} /--><!-- /wp:column -->'
				. '<!-- /wp:columns -->'
				. '<!-- wp:pwforms/buttons {"style":{"spacing":{"blockGap":"24px"}}} -->'
				. '<!-- wp:pwforms/button {"text":"Reset","action":"reset"} /-->'
				. '<!-- wp:pwforms/button {"text":"Submit","action":"submit"} /-->'
				. '<!-- /wp:pwforms/buttons -->'
				. '<!-- /wp:pwforms/page -->',
				array( Meta_Keys::LABEL_POSITION => 'left' )
			);

			$renderer = new Form_Renderer( new Form_Schema_Parser() );

			$nested_plugin_renders = 0;
			$count_plugin_renders  = static function ( string $block_content, array $block ) use ( &$nested_plugin_renders ): string {
				if ( str_starts_with( (string) ( $block['blockName'] ?? '' ), 'pwforms/' ) ) {
					++$nested_plugin_renders;
				}
				return $block_content;
			};
			add_filter( 'render_block', $count_plugin_renders, 1, 2 );
			try {
				$html = $renderer->render( $form_id );
			} finally {
				remove_filter( 'render_block', $count_plugin_renders, 1 );
			}
			$this->assertSame( 0, $nested_plugin_renders );
			$this->assertStringNotContainsString( 'data-pwforms-preview-styles', $html );

			// Subsequent unrelated Core Columns rendering outside the form stays untouched (no leaked render hooks).
			$unrelated = do_blocks(
				'<!-- wp:columns {"className":"outside-cols"} --><div class="wp-block-columns outside-cols">'
				. '<!-- wp:column --><div class="wp-block-column"><p>Plain</p></div><!-- /wp:column -->'
				. '</div><!-- /wp:columns -->'
			);
			$this->assertStringNotContainsString( 'pwforms-form-columns', $unrelated );
			$this->assertStringNotContainsString( 'pwforms-condition', $unrelated );

			// Primary Form Columns keeps Core layout classes, custom gap container class, mobile stacking flag, custom class, condition, and label override.
			$cols_tag = new WP_HTML_Tag_Processor( $html );
			$this->assertTrue( $cols_tag->next_tag( array( 'class_name' => 'custom-cols' ) ) );
			$this->assertTrue( $cols_tag->has_class( 'wp-block-columns' ) );
			$this->assertTrue( $cols_tag->has_class( 'is-layout-flex' ) );
			$this->assertTrue( $cols_tag->has_class( 'wp-block-columns-is-layout-flex' ) );
			$this->assertTrue( $cols_tag->has_class( 'is-not-stacked-on-mobile' ) );
			$this->assertTrue( $cols_tag->has_class( 'pwforms-form-columns' ) );
			$this->assertTrue( $cols_tag->has_class( 'pwforms-form-columns--label-top' ) );
			$this->assertTrue( $cols_tag->has_class( 'pwforms-condition' ) );
			$this->assertNotNull( $cols_tag->get_attribute( 'data-pwforms-condition-id' ) );
			$this->assertMatchesRegularExpression( '/wp-container-core-columns-is-layout-[a-z0-9]+/', (string) $cols_tag->get_attribute( 'class' ) );

			// Inherit Form Columns adopts the form-level 'left' label position.
			$inherit_tag = new WP_HTML_Tag_Processor( $html );
			$this->assertTrue( $inherit_tag->next_tag( array( 'class_name' => 'inherit-cols' ) ) );
			$this->assertTrue( $inherit_tag->has_class( 'is-layout-flex' ) );
			$this->assertTrue( $inherit_tag->has_class( 'pwforms-form-columns--label-left' ) );

			// Column widths and Core flow layout classes are preserved.
			$this->assertStringContainsString( 'style="flex-basis:33.33%"', $html );
			$this->assertStringContainsString( 'style="flex-basis:66.66%"', $html );
			$this->assertStringContainsString( 'wp-block-column-is-layout-flow', $html );

			// Nested Form Columns inside core/group preserves Core layout, preset blockGap container class, and 'inside' label override.
			$nested_tag = new WP_HTML_Tag_Processor( $html );
			$this->assertTrue( $nested_tag->next_tag( array( 'class_name' => 'nested-cols' ) ) );
			$this->assertTrue( $nested_tag->has_class( 'wp-block-columns' ) );
			$this->assertTrue( $nested_tag->has_class( 'is-layout-flex' ) );
			$this->assertTrue( $nested_tag->has_class( 'wp-block-columns-is-layout-flex' ) );
			$this->assertTrue( $nested_tag->has_class( 'pwforms-form-columns' ) );
			$this->assertTrue( $nested_tag->has_class( 'pwforms-form-columns--label-inside' ) );
			$this->assertMatchesRegularExpression( '/wp-container-core-columns-is-layout-[a-z0-9]+/', (string) $nested_tag->get_attribute( 'class' ) );
			$this->assertStringContainsString( 'placeholder="Nested field"', $html );

			// Hand-authored Form Columns without saved wrapper HTML still renders through Core Columns with flex-basis & mobile flag.
			$fallback_tag = new WP_HTML_Tag_Processor( $html );
			$this->assertTrue( $fallback_tag->next_tag( array( 'class_name' => 'fallback-cols' ) ) );
			$this->assertTrue( $fallback_tag->has_class( 'wp-block-columns' ) );
			$this->assertTrue( $fallback_tag->has_class( 'is-layout-flex' ) );
			$this->assertTrue( $fallback_tag->has_class( 'wp-block-columns-is-layout-flex' ) );
			$this->assertTrue( $fallback_tag->has_class( 'is-not-stacked-on-mobile' ) );
			$this->assertTrue( $fallback_tag->has_class( 'pwforms-form-columns' ) );
			$this->assertTrue( $fallback_tag->has_class( 'pwforms-form-columns--label-top' ) );
			$this->assertStringContainsString( 'style="flex-basis:40%"', $html );

			// Reverse override: 'left' Form Columns inside a 'top'-label form emits pwforms-form-columns--label-left.
			$top_form_id = $this->create_form(
				'<!-- wp:columns {"pwformsRole":"form-columns","pwformsLabelPosition":"left","className":"pwforms-form-columns left-override-cols"} -->'
				. '<div class="wp-block-columns pwforms-form-columns left-override-cols"><!-- wp:column --><div class="wp-block-column">'
				. '<!-- wp:pwforms/textfield {"fieldKey":"left_col","label":"Left col"} /-->'
				. '</div><!-- /wp:column --></div><!-- /wp:columns -->',
				array( Meta_Keys::LABEL_POSITION => 'top' )
			);
			$top_form_html = $renderer->render( $top_form_id );
			$left_tag      = new WP_HTML_Tag_Processor( $top_form_html );
			$this->assertTrue( $left_tag->next_tag( array( 'class_name' => 'left-override-cols' ) ) );
			$this->assertTrue( $left_tag->has_class( 'pwforms-form-columns--label-left' ) );
			$this->assertTrue( $left_tag->has_class( 'is-layout-flex' ) );

			// Embed first-page preview emits scoped block-supports CSS whose selectors match the preview's actual container classes (including repeated renders and spacing presets).
			foreach ( array( 1, 2 ) as $pass ) {
				$preview = $renderer->render( $form_id, true, true );
				$this->assertSame( 1, preg_match( '/<style data-pwforms-preview-styles>(.*?)<\/style>/s', $preview, $style_match ), "Preview pass {$pass} must emit scoped style tag." );
				$preview_css = $style_match[1];

				$preview_custom = new WP_HTML_Tag_Processor( $preview );
				$this->assertTrue( $preview_custom->next_tag( array( 'class_name' => 'custom-cols' ) ) );
				$this->assertSame( 1, preg_match( '/(wp-container-core-columns-is-layout-[a-z0-9]+)/', (string) $preview_custom->get_attribute( 'class' ), $custom_container ) );
				$this->assertStringContainsString( '.' . $custom_container[1], $preview_css );
				$this->assertMatchesRegularExpression( '/\.' . preg_quote( $custom_container[1], '/' ) . '[^}]*48px/', $preview_css );

				$preview_nested = new WP_HTML_Tag_Processor( $preview );
				$this->assertTrue( $preview_nested->next_tag( array( 'class_name' => 'nested-cols' ) ) );
				$this->assertSame( 1, preg_match( '/(wp-container-core-columns-is-layout-[a-z0-9]+)/', (string) $preview_nested->get_attribute( 'class' ), $nested_container ) );
				$this->assertMatchesRegularExpression( '/\.' . preg_quote( $nested_container[1], '/' ) . '[^}]*var\(--wp--preset--spacing--60\)/', $preview_css );

				$preview_buttons = new WP_HTML_Tag_Processor( $preview );
				$this->assertTrue( $preview_buttons->next_tag( array( 'class_name' => 'wp-block-buttons' ) ) );
				$this->assertSame( 1, preg_match( '/(wp-container-pwforms-buttons-is-layout-[a-z0-9]+)/', (string) $preview_buttons->get_attribute( 'class' ), $buttons_container ) );
				$this->assertMatchesRegularExpression( '/\.' . preg_quote( $buttons_container[1], '/' ) . '[^}]*24px/', $preview_css );
			}

			// Plain preview without container-scoped block-support rules emits no empty preview style tag.
			$plain_form = $this->create_form( '<!-- wp:pwforms/textfield {"fieldKey":"plain","label":"Plain"} /-->' );
			$this->assertStringNotContainsString( 'data-pwforms-preview-styles', $renderer->render( $plain_form, true, true ) );
		} finally {
			remove_filter( 'wp_theme_json_data_theme', $theme_filter );
			wp_clean_theme_json_cache();
		}
	}

	public function test_field_keys_choices_dropdown_sentinels_and_typography(): void {
		$form_id = $this->create_form(
			'<!-- wp:pwforms/textfield {"label":"Email","fontSize":"large"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Work","fontSize":[]} /-->'
			. '<!-- wp:pwforms/single-checkbox {"fieldKey":"blank_cb","label":"Blank","value":" "} /-->'
			. '<!-- wp:pwforms/single-checkbox {"fieldKey":"custom_cb","label":"Custom","value":"accepted","defaultChecked":true} /-->'
			. '<!-- wp:pwforms/multiple-checkboxes {"fieldKey":"topics","label":"Topics","options":[{"value":"alpha","label":"Alpha","defaultChecked":true},{"value":"beta","label":"Beta","defaultChecked":false}]} /-->'
			. '<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","defaultValue":"pro","options":[{"value":"basic","label":"Basic"},{"value":"pro","label":"Pro"}]} /-->'
			. '<!-- wp:pwforms/dropdown {"fieldKey":"country","label":"Country","showPlaceholder":false,"defaultValue":"missing","style":{"typography":{"fontSize":"30px"}},"options":[{"value":"ch","label":"Switzerland"}]} /-->'
			. '<!-- wp:pwforms/dropdown {"fieldKey":"with_placeholder","label":"With Placeholder","placeholder":"Pick one","defaultValue":"ch","options":[{"value":"ch","label":"Switzerland"}]} /-->'
		);

		$parser = new Form_Schema_Parser();
		$schema = $parser->parse_form( $form_id );
		$html   = ( new Form_Renderer( $parser ) )->render( $form_id );

		// Legacy fieldKey 'email' reserves its slot; keyless 'Email' derives 'email-2'.
		$this->assertSame( 'email-2', array_keys( $schema )[0] );
		$this->assertSame( 'email', array_keys( $schema )[1] );
		$this->assertMatchesRegularExpression( '/name="blank_cb"\s+value="yes"/', $html );
		$this->assertMatchesRegularExpression( '/name="custom_cb"\s+value="accepted"/', $html );
		$this->assertMatchesRegularExpression( '/value="alpha"\s+checked/', $html );
		$this->assertDoesNotMatchRegularExpression( '/value="beta"\s+checked/', $html );
		$this->assertMatchesRegularExpression( '/value="pro"\s+checked/', $html );
		$this->assertStringContainsString( '<option value="" hidden disabled selected data-pwforms-empty-selection></option>', $html );
		$this->assertStringContainsString( '<option value="">Pick one</option>', $html );
		$this->assertMatchesRegularExpression( '/wp-block-pwforms-textfield[^"]*has-large-font-size/', $html );
		$this->assertMatchesRegularExpression( '/<label(?=[^>]*wp-block-pwforms-dropdown)(?=[^>]*style="[^"]*font-size:[^"]+")[^>]*>/', $html );
		$this->assertArrayNotHasKey( 'fontSize', $schema['email-2'] );
	}

	public function test_preview_modes_draft_visibility_and_missing_or_empty_forms(): void {
		$multi = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"p1","label":"P1"} /--><!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textarea {"fieldKey":"p2","label":"P2"} /--><!-- /wp:pwforms/page -->'
		);
		$single = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"only","label":"Only"} /--><!-- /wp:pwforms/page -->'
		);
		$draft = $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			array(),
			array( 'post_status' => 'draft' )
		);
		$empty = $this->create_form( '' );

		$renderer = new Form_Renderer( new Form_Schema_Parser() );

		// First-page preview renders only page 0 with badge for multi-page and no badge for single-page.
		$preview_multi = $renderer->render( $multi, true, true );
		$this->assertSame( 1, substr_count( $preview_multi, 'class="pwforms-page"' ) );
		$this->assertStringContainsString( 'name="p1"', $preview_multi );
		$this->assertStringNotContainsString( 'name="p2"', $preview_multi );
		$this->assertStringContainsString( 'pwforms-form__page-badge', $preview_multi );
		$this->assertStringContainsString( '"key":"p2"', $preview_multi );

		$preview_single = $renderer->render( $single, true, true );
		$this->assertStringNotContainsString( 'pwforms-form__page-badge', $preview_single );

		// Frontend always renders every page without preview modifiers.
		$full_multi = $renderer->render( $multi );
		$this->assertSame( 2, substr_count( $full_multi, 'class="pwforms-page"' ) );
		$this->assertStringContainsString( 'name="p2"', $full_multi );
		$this->assertStringNotContainsString( 'pwforms-form--preview', $full_multi );

		// Draft and missing forms stay hidden on frontend, visible/graceful in preview; empty form renders fallback without badge.
		$this->assertSame( '', $renderer->render( $draft ) );
		$this->assertStringContainsString( 'pwforms-form--preview', $renderer->render( $draft, true ) );
		$this->assertSame( '', $renderer->render( 999999 ) );
		$this->assertNotSame( '', trim( $renderer->render( 999999, true ) ) );
		$this->assertStringNotContainsString( 'pwforms-form__page-badge', $renderer->render( $empty, true, true ) );
	}

	public function test_visibility_schema_decorates_nested_roots_cleans_up_hooks_and_blocks_spoofed_ids(): void {
		global $wpdb;

		$page_source = '=contains("</script><script>alert(1)</script>", "x")';
		$content     = '<!-- wp:pwforms/page ' . wp_json_encode( array( 'pageIndex' => 0, 'visibilityCondition' => $page_source ) ) . ' -->'
			. '<!-- wp:pwforms/textfield ' . wp_json_encode( array( 'fieldKey' => 'name', 'label' => 'Name', 'visibilityCondition' => '=true' ) ) . ' /-->'
			. '<!-- wp:core/group ' . wp_json_encode( array( 'className' => 'kept-group', 'visibilityCondition' => '=%name% == "Ada"' ) ) . ' -->'
			. '<div class="wp-block-group kept-group"><!-- wp:core/paragraph ' . wp_json_encode( array( 'visibilityCondition' => '=true' ) ) . ' --><p>Copy</p><!-- /wp:core/paragraph --></div>'
			. '<!-- /wp:core/group -->'
			. '<!-- wp:core/code ' . wp_json_encode( array( 'pwformsConditionId' => 'pwforms-condition-0-0-pwforms-textfield', 'visibilityCondition' => '=true' ) ) . ' -->'
			. '<pre class="wp-block-code"><code>Safe</code></pre><!-- /wp:core/code -->'
			. '<!-- /wp:pwforms/page -->';

		$form_id = $this->create_form( '' );
		$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $form_id ), array( '%s' ), array( '%d' ) );
		clean_post_cache( $form_id );

		$renderer = new Form_Renderer( new Form_Schema_Parser() );
		$this->assertFalse( has_filter( 'render_block', array( $renderer, 'decorate_rendered_block' ) ) );
		$html = $renderer->render( $form_id );
		$this->assertFalse( has_filter( 'render_block', array( $renderer, 'decorate_rendered_block' ) ) );

		$this->assertStringContainsString( '\\u003C\\/script\\u003E', $html );
		$this->assertStringNotContainsString( $page_source, $html );
		$this->assertSame( 4, substr_count( $html, 'data-pwforms-condition-id=' ) );
		$this->assertSame( 1, substr_count( $html, 'data-pwforms-condition-id="pwforms-condition-0-0-pwforms-textfield"' ) );
		$this->assertDoesNotMatchRegularExpression( '/<pre[^>]*pwforms-condition/', $html );

		preg_match( '#<script type="application/json" data-pwforms-visibility-schema>(.*?)</script>#s', $html, $matches );
		$descriptors = json_decode( $matches[1], true, 512, JSON_THROW_ON_ERROR );
		$this->assertSame( array( 'pwforms-condition-0-pwforms-page', 'pwforms-condition-0-1-core-group' ), $descriptors[3]['ancestorIds'] );

		// Empty conditions leave markup unmarked.
		$plain_id = $this->create_form( '<!-- wp:pwforms/page {"visibilityCondition":""} --><!-- wp:pwforms/textfield {"fieldKey":"n","label":"N"} /--><!-- /wp:pwforms/page -->' );
		$plain    = $renderer->render( $plain_id );
		$this->assertStringNotContainsString( 'data-pwforms-condition-id', $plain );
		$this->assertStringContainsString( '<script type="application/json" data-pwforms-visibility-schema>[]</script>', $plain );
	}

	/**
	 * @dataProvider provide_standalone_field_slugs
	 */
	public function test_standalone_dynamic_field_blocks_render_preview_and_core_font_size( string $slug ): void {
		$attrs = array( 'label' => 'Preview Label' );
		if ( in_array( $slug, array( 'multiple-checkboxes', 'radio-buttons', 'dropdown' ), true ) ) {
			$attrs['options'] = array( array( 'value' => 'alpha', 'label' => 'Alpha' ) );
		}

		$preset = do_blocks( sprintf( '<!-- wp:pwforms/%s %s /-->', $slug, wp_json_encode( $attrs + array( 'fontSize' => 'large' ) ) ) );
		$custom = do_blocks( sprintf( '<!-- wp:pwforms/%s %s /-->', $slug, wp_json_encode( $attrs + array( 'style' => array( 'typography' => array( 'fontSize' => '30px' ) ) ) ) ) );

		$this->assertStringContainsString( 'wp-block-pwforms-' . $slug, $preset );
		$this->assertStringContainsString( 'has-large-font-size', $preset );
		$this->assertMatchesRegularExpression( '/style="[^"]*font-size:[^"]+"/', $custom );
	}

	/** @return array<string, array{0: string}> */
	public static function provide_standalone_field_slugs(): array {
		return array(
			'textfield'           => array( 'textfield' ),
			'textarea'            => array( 'textarea' ),
			'single-checkbox'     => array( 'single-checkbox' ),
			'multiple-checkboxes' => array( 'multiple-checkboxes' ),
			'radio-buttons'       => array( 'radio-buttons' ),
			'dropdown'            => array( 'dropdown' ),
		);
	}

	public function test_standalone_block_previews_handle_choice_defaults_omitted_rows_and_escaping(): void {
		// Value beats label; incomplete rows and their omitted value aliases are rejected; invalid formula sources stay inert.
		$aliased = $this->render_parsed_block(
			'pwforms/radio-buttons',
			array(
				'fieldKey'     => 'plan',
				'label'        => 'Plan',
				'defaultValue' => 'hidden',
				'options'      => array(
					array( 'value' => 'other', 'label' => 'hidden' ),
					array( 'value' => 'hidden', 'label' => "\u{00a0}" ),
				),
			)
		);
		$this->assertStringNotContainsString( 'checked', $aliased );

		$formula_dropdown = $this->render_parsed_block(
			'pwforms/dropdown',
			array(
				'label'        => 'Plan',
				'defaultValue' => '="Professional"',
				'options'      => array(
					array( 'value' => 'basic', 'label' => 'Basic' ),
					array( 'value' => 'pro', 'label' => 'Professional' ),
				),
			)
		);
		$this->assertMatchesRegularExpression( '/value="pro"\s+selected/', $formula_dropdown );

		$sentinel = $this->render_parsed_block(
			'pwforms/dropdown',
			array(
				'label'           => 'Country',
				'defaultValue'    => "=\"bad\0source\"",
				'showPlaceholder' => false,
				'options'         => array( array( 'value' => 'ch', 'label' => 'Switzerland' ) ),
			)
		);
		$this->assertStringContainsString( '<option value="" hidden disabled selected data-pwforms-empty-selection></option>', $sentinel );
		$this->assertDoesNotMatchRegularExpression( '/value="ch"\s+selected/', $sentinel );

		// XSS escaping in standalone formula defaults and password secret stripping.
		$hostile = '=("</textarea><img src=x onerror=alert(1)>")';
		$area    = $this->render_parsed_block( 'pwforms/textarea', array( 'label' => 'Area', 'defaultValue' => $hostile ) );
		$this->assertStringNotContainsString( '</textarea><img', $area );
		$this->assertStringContainsString( '&lt;/textarea&gt;&lt;img src=x onerror=alert(1)&gt;', $area );

		$pw = $this->render_parsed_block( 'pwforms/textfield', array( 'label' => 'Password', 'inputType' => 'password', 'defaultValue' => 'secret' ) );
		$this->assertStringContainsString( 'value=""', $pw );
		$this->assertStringNotContainsString( 'secret', $pw );

		// Key derivation fallback when fieldKey is omitted vs preserved legacy fieldKey.
		$this->assertStringContainsString( 'name="full-name"', $this->render_parsed_block( 'pwforms/textfield', array( 'label' => 'Full Name' ) ) );
		$this->assertStringContainsString( 'name="legacy_key"', $this->render_parsed_block( 'pwforms/textfield', array( 'fieldKey' => 'legacy_key', 'label' => 'Other' ) ) );
	}

	public function test_block_supports_render_on_form_buttons_button_and_all_six_field_blocks(): void {
		$field_style = array(
			'className' => 'custom-field-class',
			'style'     => array(
				'spacing' => array(
					'margin' => array(
						'top'    => '1.25rem',
						'bottom' => '2.25rem',
					),
				),
			),
		);
		$form_id     = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield ' . wp_json_encode( $field_style + array( 'fieldKey' => 'tf', 'label' => 'Text' ) ) . ' /-->'
			. '<!-- wp:pwforms/textarea ' . wp_json_encode( $field_style + array( 'fieldKey' => 'ta', 'label' => 'Area' ) ) . ' /-->'
			. '<!-- wp:pwforms/single-checkbox ' . wp_json_encode( $field_style + array( 'fieldKey' => 'sc', 'label' => 'Consent' ) ) . ' /-->'
			. '<!-- wp:pwforms/multiple-checkboxes ' . wp_json_encode( $field_style + array( 'fieldKey' => 'mc', 'label' => 'Checks', 'options' => array( array( 'value' => 'a', 'label' => 'A' ) ) ) ) . ' /-->'
			. '<!-- wp:pwforms/radio-buttons ' . wp_json_encode( $field_style + array( 'fieldKey' => 'rb', 'label' => 'Radio', 'options' => array( array( 'value' => 'a', 'label' => 'A' ) ) ) ) . ' /-->'
			. '<!-- wp:pwforms/dropdown ' . wp_json_encode( $field_style + array( 'fieldKey' => 'dd', 'label' => 'Drop', 'options' => array( array( 'value' => 'a', 'label' => 'A' ) ) ) ) . ' /-->'
			. '<!-- wp:pwforms/buttons ' . wp_json_encode(
				array(
					'anchor'    => 'form-actions',
					'className' => 'custom-buttons-class',
					'layout'    => array(
						'type'           => 'flex',
						'justifyContent' => 'center',
						'orientation'    => 'vertical',
						'flexWrap'       => 'nowrap',
					),
					'style'     => array(
						'spacing' => array(
							'blockGap' => '1.75rem',
							'margin'   => array(
								'top'    => '1.5rem',
								'bottom' => '2.5rem',
							),
						),
					),
				)
			) . ' -->'
			. '<!-- wp:pwforms/button ' . wp_json_encode(
				array(
					'text'            => 'Styled Submit',
					'action'          => 'submit',
					'className'       => 'is-style-outline custom-btn-wrap',
					'textColor'       => 'base',
					'backgroundColor' => 'contrast',
					'borderColor'     => 'primary',
					'style'           => array(
						'spacing' => array(
							'padding' => array(
								'top'    => '10px',
								'right'  => '24px',
								'bottom' => '10px',
								'left'   => '24px',
							),
						),
						'border'  => array(
							'width'  => '2px',
							'radius' => '0px',
						),
					),
				)
			) . ' /-->'
			. '<!-- wp:pwforms/button ' . wp_json_encode(
				array(
					'text'   => 'Custom Gradient Reset',
					'action' => 'reset',
					'style'  => array(
						'color'   => array(
							'text'     => '#ffffff',
							'gradient' => 'linear-gradient(90deg, #111111 0%, #333333 100%)',
						),
						'spacing' => array(
							'padding' => array(
								'top' => 'var:preset|spacing|40',
							),
						),
						'border'  => array(
							'color'  => '#ff0000',
							'width'  => '3px',
							'radius' => '12px',
						),
					),
				)
			) . ' /-->'
			. '<!-- /wp:pwforms/buttons -->'
			. '<!-- /wp:pwforms/page -->'
		);

		$html = do_blocks(
			'<!-- wp:pwforms/form ' . wp_json_encode(
				array(
					'formId'    => $form_id,
					'align'     => 'wide',
					'anchor'    => 'contact-form',
					'className' => 'custom-form-class',
					'style'     => array(
						'spacing' => array(
							'margin' => array(
								'top'    => '2rem',
								'bottom' => '3rem',
							),
						),
					),
				)
			) . ' /-->'
		);

		// Form block wrapper supports.
		$form_tag = new WP_HTML_Tag_Processor( $html );
		$this->assertTrue( $form_tag->next_tag( 'FORM' ) );
		$this->assertSame( 'contact-form', $form_tag->get_attribute( 'id' ) );
		$this->assertTrue( $form_tag->has_class( 'alignwide' ) );
		$this->assertTrue( $form_tag->has_class( 'custom-form-class' ) );
		$this->assertStringContainsString( 'margin-top:2rem', (string) $form_tag->get_attribute( 'style' ) );
		$this->assertStringContainsString( 'margin-bottom:3rem', (string) $form_tag->get_attribute( 'style' ) );

		// Validation summary stays clean; layout/spacing/anchor/class land on .wp-block-buttons.
		$validation_tag = new WP_HTML_Tag_Processor( $html );
		$this->assertTrue( $validation_tag->next_tag( array( 'class_name' => 'pwforms-form__validation-message' ) ) );
		$this->assertNull( $validation_tag->get_attribute( 'id' ) );
		$this->assertFalse( $validation_tag->has_class( 'is-layout-flex' ) );

		$buttons_tag = new WP_HTML_Tag_Processor( $html );
		$this->assertTrue( $buttons_tag->next_tag( array( 'class_name' => 'wp-block-buttons' ) ) );
		$this->assertSame( 'form-actions', $buttons_tag->get_attribute( 'id' ) );
		$this->assertTrue( $buttons_tag->has_class( 'custom-buttons-class' ) );
		$this->assertTrue( $buttons_tag->has_class( 'is-layout-flex' ) );
		$this->assertTrue( $buttons_tag->has_class( 'is-content-justification-center' ) );
		$this->assertTrue( $buttons_tag->has_class( 'is-vertical' ) );
		$this->assertTrue( $buttons_tag->has_class( 'is-nowrap' ) );
		$this->assertStringContainsString( 'margin-top:1.5rem', (string) $buttons_tag->get_attribute( 'style' ) );
		$this->assertStringContainsString( 'margin-bottom:2.5rem', (string) $buttons_tag->get_attribute( 'style' ) );
		$this->assertMatchesRegularExpression( '/wp-container-pwforms-buttons-is-layout-[a-z0-9]+/', (string) $buttons_tag->get_attribute( 'class' ) );

		// Form Button preset and custom color, padding, and border styles apply to <button>.
		$button_tags = new WP_HTML_Tag_Processor( $html );
		$this->assertTrue( $button_tags->next_tag( 'BUTTON' ) );
		$this->assertTrue( $button_tags->has_class( 'has-base-color' ) );
		$this->assertTrue( $button_tags->has_class( 'has-text-color' ) );
		$this->assertTrue( $button_tags->has_class( 'has-contrast-background-color' ) );
		$this->assertTrue( $button_tags->has_class( 'has-background' ) );
		$this->assertTrue( $button_tags->has_class( 'has-primary-border-color' ) );
		$this->assertTrue( $button_tags->has_class( 'has-border-color' ) );
		$this->assertTrue( $button_tags->has_class( 'no-border-radius' ) );
		$btn1_style = (string) $button_tags->get_attribute( 'style' );
		$this->assertStringContainsString( 'padding-top:10px', $btn1_style );
		$this->assertStringContainsString( 'padding-right:24px', $btn1_style );
		$this->assertStringContainsString( 'border-width:2px', $btn1_style );
		$this->assertStringContainsString( 'border-radius:0px', $btn1_style );

		$this->assertTrue( $button_tags->next_tag( 'BUTTON' ) );
		$this->assertTrue( $button_tags->has_class( 'has-text-color' ) );
		$this->assertTrue( $button_tags->has_class( 'has-background' ) );
		$btn2_style = (string) $button_tags->get_attribute( 'style' );
		$this->assertStringContainsString( 'color:#ffffff', $btn2_style );
		$this->assertStringContainsString( 'linear-gradient(', $btn2_style );
		$this->assertStringContainsString( 'padding-top:var(--wp--preset--spacing--40)', $btn2_style );
		$this->assertStringContainsString( 'border-color:#ff0000', $btn2_style );
		$this->assertStringContainsString( 'border-width:3px', $btn2_style );
		$this->assertStringContainsString( 'border-radius:12px', $btn2_style );

		// All six field blocks preserve margin and additional CSS classes inside rendered forms.
		foreach ( array( 'textfield', 'textarea', 'single-checkbox', 'multiple-checkboxes', 'radio-buttons', 'dropdown' ) as $slug ) {
			$field_tag = new WP_HTML_Tag_Processor( $html );
			$this->assertTrue( $field_tag->next_tag( array( 'class_name' => 'pwforms-field--' . $slug ) ), $slug );
			$this->assertTrue( $field_tag->has_class( 'custom-field-class' ), $slug );
			$this->assertStringContainsString( 'margin-top:1.25rem', (string) $field_tag->get_attribute( 'style' ), $slug );
			$this->assertStringContainsString( 'margin-bottom:2.25rem', (string) $field_tag->get_attribute( 'style' ), $slug );
		}
	}

	/** @param array<string, mixed> $attributes */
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
