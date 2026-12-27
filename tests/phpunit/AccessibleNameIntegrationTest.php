<?php
/**
 * Empty field and button accessible-name integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Schema_Parser;

final class AccessibleNameIntegrationTest extends WP_UnitTestCase {

	public function test_full_form_empty_fields_use_resolved_keys_without_visible_fallbacks(): void {
		$content = '<!-- wp:pwforms/textfield {"fieldKey":"billing-email","label":""} /-->'
			. '<!-- wp:pwforms/textarea {"fieldKey":"support_notes","label":""} /-->'
			. '<!-- wp:pwforms/single-checkbox {"fieldKey":"consent-choice","label":"","value":"yes"} /-->'
			. '<!-- wp:pwforms/multiple-checkboxes {"fieldKey":"topic_group","label":"","options":[{"value":"strategy","label":"Strategy"}]} /-->'
			. '<!-- wp:pwforms/radio-buttons {"fieldKey":"contact-method","label":"","options":[{"value":"email","label":"Email"}]} /-->'
			. '<!-- wp:pwforms/dropdown {"fieldKey":"home_country","label":"","options":[{"value":"ch","label":"Switzerland"}]} /-->';
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => $content,
			)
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

	public function test_full_form_empty_buttons_are_named_without_rewriting_content(): void {
		$content = '<!-- wp:pwforms/buttons -->'
			. '<!-- wp:pwforms/button {"text":"","action":"previous"} /-->'
			. '<!-- wp:pwforms/button {"text":"","action":"next"} /-->'
			. '<!-- wp:pwforms/button {"text":"Next 1","action":"next"} /-->'
			. '<!-- wp:pwforms/button {"text":"","action":"next"} /-->'
			. '<!-- wp:pwforms/button {"text":"","action":"submit"} /-->'
			. '<!-- wp:pwforms/button {"text":"","action":"reset"} /-->'
			. '<!-- /wp:pwforms/buttons -->';
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => $content,
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		foreach ( array( 'Previous', 'Next 2', 'Next 3', 'Submit', 'Reset' ) as $name ) {
			$this->assertStringContainsString( 'aria-label="' . $name . '"', $html );
		}
		$this->assertSame( 5, substr_count( $html, '></button>' ) );
		$this->assertStringContainsString( '>Next 1</button>', $html );
		$this->assertSame( $content, get_post_field( 'post_content', $form_id ) );
	}

	public function test_one_empty_action_keeps_its_base_name_beside_a_differently_named_action(): void {
		$content = '<!-- wp:pwforms/buttons -->'
			. '<!-- wp:pwforms/button {"text":"","action":"next"} /-->'
			. '<!-- wp:pwforms/button {"text":"Continue","action":"next"} /-->'
			. '<!-- /wp:pwforms/buttons -->';

		$html = do_blocks( $content );

		$this->assertSame( 1, substr_count( $html, 'aria-label="Next"' ) );
		$this->assertStringNotContainsString( 'aria-label="Next 1"', $html );
		$this->assertStringContainsString( '>Continue</button>', $html );
	}

	public function test_empty_action_names_and_collisions_use_runtime_translations(): void {
		$translator = static function ( string $translation, string $text, string $domain ): string {
			if ( 'presswow-forms' !== $domain ) {
				return $translation;
			}

			return match ( $text ) {
				'Next'   => 'Weiter',
				'Reset'  => 'Zurücksetzen',
				'Submit' => 'Absenden',
				default  => $translation,
			};
		};
		$content    = '<!-- wp:pwforms/buttons -->'
			. '<!-- wp:pwforms/button {"text":"","action":"next"} /-->'
			. '<!-- wp:pwforms/button {"text":"Weiter 1","action":"reset"} /-->'
			. '<!-- wp:pwforms/button {"text":"","action":"next"} /-->'
			. '<!-- wp:pwforms/button {"text":"","action":"reset"} /-->'
			. '<!-- wp:pwforms/button {"text":"","action":"unexpected"} /-->'
			. '<!-- /wp:pwforms/buttons -->';

		add_filter( 'gettext_presswow-forms', $translator, 10, 3 );
		try {
			$html = do_blocks( $content );
		} finally {
			remove_filter( 'gettext_presswow-forms', $translator, 10 );
		}

		foreach ( array( 'Weiter 2', 'Weiter 3', 'Zurücksetzen', 'Absenden' ) as $name ) {
			$this->assertStringContainsString( 'aria-label="' . $name . '"', $html );
		}
	}

	/**
	 * @dataProvider empty_field_provider
	 *
	 * @param string               $block_name Block name.
	 * @param array<string, mixed> $attributes Block attributes.
	 * @param string               $selector   Named element fragment.
	 */
	public function test_empty_field_labels_use_the_stable_field_key_as_an_accessible_name(
		string $block_name,
		array $attributes,
		string $selector
	): void {
		$html = $this->render_registered_block( $block_name, $attributes );

		$this->assertStringContainsString( $selector, $html );
		$this->assertStringContainsString( 'aria-label="customer note"', $html );
		$this->assertStringNotContainsString( '>Customer note<', $html );
	}

	/**
	 * Empty field cases.
	 *
	 * @return array<string, array{string, array<string, mixed>, string}>
	 */
	public function empty_field_provider(): array {
		$base = array(
			'fieldKey' => 'customer_note',
			'label'    => '',
		);

		return array(
			'textfield'         => array( 'pwforms/textfield', $base, 'name="customer_note"' ),
			'textarea'          => array( 'pwforms/textarea', $base, '<textarea' ),
			'single checkbox'   => array( 'pwforms/single-checkbox', $base, 'type="checkbox"' ),
			'multiple checkbox' => array(
				'pwforms/multiple-checkboxes',
				$base + array( 'options' => array() ),
				'<fieldset',
			),
			'radio buttons'     => array(
				'pwforms/radio-buttons',
				$base + array( 'options' => array() ),
				'<fieldset',
			),
			'dropdown'          => array(
				'pwforms/dropdown',
				$base + array( 'options' => array() ),
				'<select',
			),
		);
	}

	public function test_visible_field_labels_do_not_gain_redundant_aria_labels(): void {
		$html = $this->render_registered_block(
			'pwforms/textfield',
			array(
				'fieldKey' => 'translated_name',
				'label'    => 'Nom',
			)
		);

		$this->assertStringNotContainsString( 'aria-label=', $html );
		$this->assertStringContainsString( '>Nom</span>', $html );
	}

	public function test_empty_buttons_have_unique_localized_action_names_and_operable_types(): void {
		$content = '<!-- wp:pwforms/buttons -->'
			. '<!-- wp:pwforms/button {"text":"","action":"next"} /-->'
			. '<!-- wp:pwforms/button {"text":"Next 1","action":"next"} /-->'
			. '<!-- wp:pwforms/button {"text":"","action":"next"} /-->'
			. '<!-- wp:pwforms/button {"text":"","action":"previous"} /-->'
			. '<!-- wp:pwforms/button {"text":"","action":"reset"} /-->'
			. '<!-- wp:pwforms/button {"text":"","action":"submit"} /-->'
			. '<!-- /wp:pwforms/buttons -->';
		$html    = do_blocks( $content );

		foreach ( array( 'Next 2', 'Next 3', 'Previous', 'Reset', 'Submit' ) as $name ) {
			$this->assertStringContainsString( 'aria-label="' . $name . '"', $html );
		}

		$this->assertSame( 5, substr_count( $html, '></button>' ) );
		$this->assertSame( 5, substr_count( $html, 'type="button"' ) );
		$this->assertSame( 1, substr_count( $html, 'type="submit"' ) );
	}

	public function test_standalone_legacy_and_unknown_empty_buttons_get_fallback_names(): void {
		$standalone = $this->render_registered_block(
			'pwforms/button',
			array(
				'text'   => '',
				'action' => 'previous',
			)
		);
		$legacy     = $this->render_registered_block( 'pwforms/submit-button', array( 'label' => '' ) );
		$unknown    = $this->render_registered_block(
			'pwforms/button',
			array(
				'text'   => '',
				'action' => 'unexpected',
			)
		);

		$this->assertStringContainsString( 'aria-label="Previous"', $standalone );
		$this->assertStringContainsString( 'data-pwforms-action="previous"', $standalone );
		$this->assertStringContainsString( 'aria-label="Submit"', $legacy );
		$this->assertStringContainsString( 'aria-label="Submit"', $unknown );
		$this->assertStringContainsString( 'data-pwforms-action="submit"', $unknown );
	}

	/**
	 * Render a registered dynamic block through Core.
	 *
	 * @param string               $block_name Block name.
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return string Rendered markup.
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
