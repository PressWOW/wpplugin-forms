<?php
/**
 * Empty field and button accessible-name integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Schema_Parser;

final class AccessibleNameIntegrationTest extends Integration_Test_Case {

	public function test_full_form_empty_fields_use_resolved_keys_without_visible_fallbacks(): void {
		$form_id = $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"billing-email","label":""} /-->'
			. '<!-- wp:pwforms/textarea {"fieldKey":"support_notes","label":""} /-->'
			. '<!-- wp:pwforms/single-checkbox {"fieldKey":"consent-choice","label":"","value":"yes"} /-->'
			. '<!-- wp:pwforms/multiple-checkboxes {"fieldKey":"topic_group","label":"","options":[{"value":"strategy","label":"Strategy"}]} /-->'
			. '<!-- wp:pwforms/radio-buttons {"fieldKey":"contact-method","label":"","options":[{"value":"email","label":"Email"}]} /-->'
			. '<!-- wp:pwforms/dropdown {"fieldKey":"home_country","label":"","options":[{"value":"ch","label":"Switzerland"}]} /-->'
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertMatchesRegularExpression( '/<input(?=[^>]*name="billing-email")(?=[^>]*aria-label="billing email")[^>]*>/', $html );
		$this->assertMatchesRegularExpression( '/<textarea(?=[^>]*name="support_notes")(?=[^>]*aria-label="support notes")[^>]*>/', $html );
		$this->assertMatchesRegularExpression( '/<input(?=[^>]*name="consent-choice")(?=[^>]*aria-label="consent choice")[^>]*>/', $html );
		$this->assertMatchesRegularExpression( '/<fieldset(?=[^>]*pwforms-field--multiple-checkboxes)(?=[^>]*aria-label="topic group")[^>]*>/', $html );
		$this->assertMatchesRegularExpression( '/<fieldset(?=[^>]*pwforms-field--radio-buttons)(?=[^>]*aria-label="contact method")[^>]*>/', $html );
		$this->assertMatchesRegularExpression( '/<select(?=[^>]*name="home_country")(?=[^>]*aria-label="home country")[^>]*>/', $html );
		$this->assertStringContainsString( '<legend class="pwforms-field__label"></legend>', $html );
		$this->assertStringContainsString( '<span class="pwforms-field__label"></span>', $html );
	}

	/**
	 * @dataProvider empty_field_provider
	 *
	 * @param array<string, mixed> $attributes
	 */
	public function test_standalone_empty_field_uses_field_key_as_accessible_name( string $block_name, array $attributes, string $selector ): void {
		$html = $this->render_registered_block( $block_name, $attributes );

		$this->assertStringContainsString( $selector, $html );
		$this->assertStringContainsString( 'aria-label="customer note"', $html );
		$this->assertStringNotContainsString( '>Customer note<', $html );
	}

	/** @return array<string, array{string, array<string, mixed>, string}> */
	public static function empty_field_provider(): array {
		$base = array( 'fieldKey' => 'customer_note', 'label' => '' );

		return array(
			'textfield'         => array( 'pwforms/textfield', $base, 'name="customer_note"' ),
			'textarea'          => array( 'pwforms/textarea', $base, '<textarea' ),
			'single checkbox'   => array( 'pwforms/single-checkbox', $base, 'type="checkbox"' ),
			'multiple checkbox' => array( 'pwforms/multiple-checkboxes', $base + array( 'options' => array() ), '<fieldset' ),
			'radio buttons'     => array( 'pwforms/radio-buttons', $base + array( 'options' => array() ), '<fieldset' ),
			'dropdown'          => array( 'pwforms/dropdown', $base + array( 'options' => array() ), '<select' ),
		);
	}

	public function test_visible_field_label_omits_redundant_aria_label(): void {
		$html = $this->render_registered_block(
			'pwforms/textfield',
			array( 'fieldKey' => 'translated_name', 'label' => 'Nom' )
		);

		$this->assertStringNotContainsString( 'aria-label=', $html );
		$this->assertStringContainsString( '>Nom</span>', $html );
	}

	public function test_empty_buttons_deduplicate_names_honor_translations_and_preserve_content(): void {
		$content = '<!-- wp:pwforms/buttons -->'
			. '<!-- wp:pwforms/button {"text":"","action":"previous"} /-->'
			. '<!-- wp:pwforms/button {"text":"","action":"next"} /-->'
			. '<!-- wp:pwforms/button {"text":"Next 1","action":"next"} /-->'
			. '<!-- wp:pwforms/button {"text":"","action":"next"} /-->'
			. '<!-- wp:pwforms/button {"text":"","action":"submit"} /-->'
			. '<!-- wp:pwforms/button {"text":"","action":"reset"} /-->'
			. '<!-- /wp:pwforms/buttons -->';
		$form_id = $this->create_form( $content );

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );
		foreach ( array( 'Previous', 'Next 2', 'Next 3', 'Submit', 'Reset' ) as $name ) {
			$this->assertStringContainsString( 'aria-label="' . $name . '"', $html );
		}
		$this->assertSame( 5, substr_count( $html, '></button>' ) );
		$this->assertSame( 5, substr_count( $html, 'type="button"' ) );
		$this->assertSame( 1, substr_count( $html, 'type="submit"' ) );
		$this->assertSame( $content, get_post_field( 'post_content', $form_id ) );

		// Single empty action beside differently named button keeps base name without numbering.
		$single = do_blocks(
			'<!-- wp:pwforms/buttons -->'
			. '<!-- wp:pwforms/button {"text":"","action":"next"} /-->'
			. '<!-- wp:pwforms/button {"text":"Continue","action":"next"} /-->'
			. '<!-- /wp:pwforms/buttons -->'
		);
		$this->assertSame( 1, substr_count( $single, 'aria-label="Next"' ) );
		$this->assertStringNotContainsString( 'aria-label="Next 1"', $single );

		// Standalone known and unknown empty buttons receive fallback names.
		$standalone = $this->render_registered_block( 'pwforms/button', array( 'text' => '', 'action' => 'previous' ) );
		$unknown    = $this->render_registered_block( 'pwforms/button', array( 'text' => '', 'action' => 'unexpected' ) );
		$this->assertStringContainsString( 'aria-label="Previous"', $standalone );
		$this->assertStringContainsString( 'aria-label="Submit"', $unknown );
		$this->assertStringContainsString( 'data-pwforms-action="submit"', $unknown );

		// Runtime gettext translations drive fallback names and collision numbering.
		$this->track_filter(
			'gettext_presswow-forms',
			static fn( string $translation, string $text, string $domain ): string => 'presswow-forms' !== $domain
				? $translation
				: match ( $text ) {
					'Next'   => 'Weiter',
					'Reset'  => 'Zurücksetzen',
					'Submit' => 'Absenden',
					default  => $translation,
				},
			10,
			3
		);
		$translated = do_blocks(
			'<!-- wp:pwforms/buttons -->'
			. '<!-- wp:pwforms/button {"text":"","action":"next"} /-->'
			. '<!-- wp:pwforms/button {"text":"Weiter 1","action":"reset"} /-->'
			. '<!-- wp:pwforms/button {"text":"","action":"next"} /-->'
			. '<!-- wp:pwforms/button {"text":"","action":"reset"} /-->'
			. '<!-- wp:pwforms/button {"text":"","action":"unexpected"} /-->'
			. '<!-- /wp:pwforms/buttons -->'
		);
		foreach ( array( 'Weiter 2', 'Weiter 3', 'Zurücksetzen', 'Absenden' ) as $name ) {
			$this->assertStringContainsString( 'aria-label="' . $name . '"', $translated );
		}
	}

	/** @param array<string, mixed> $attributes */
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
