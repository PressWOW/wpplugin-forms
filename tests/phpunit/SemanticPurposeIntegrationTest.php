<?php
/**
 * Semantic field-purpose integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Domain\Field_Semantic_Purpose;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Schema_Parser;

final class SemanticPurposeIntegrationTest extends WP_UnitTestCase {

	public function test_registered_defaults_and_allow_list_do_not_guess_labels(): void {
		$this->assertSame( 'none', Field_Semantic_Purpose::effective( '', 'textfield', 'text' ) );
		$this->assertSame( 'none', Field_Semantic_Purpose::effective( 'inherit', 'textfield', 'text' ) );
		$this->assertSame( 'email', Field_Semantic_Purpose::effective( '', 'textfield', 'email' ) );
		$this->assertSame( 'tel', Field_Semantic_Purpose::effective( '', 'textfield', 'tel' ) );
		$this->assertSame( 'message', Field_Semantic_Purpose::effective( '', 'textarea', 'textarea' ) );
		$this->assertSame( 'name', Field_Semantic_Purpose::effective( 'name', 'textfield', 'text' ) );
		$this->assertSame( 'none', Field_Semantic_Purpose::effective( 'hostile-token', 'textfield', 'text' ) );
		$this->assertSame( 'none', Field_Semantic_Purpose::effective( 'name', 'textfield', 'password' ) );
	}

	public function test_starter_template_persists_contact_purposes_without_label_inference(): void {
		$page   = Form_Post_Type::get_default_template()[0][2];
		$fields = array_values(
			array_filter(
				$page,
				static fn ( array $block ): bool => in_array( $block[0], array( 'pwforms/textfield', 'pwforms/textarea' ), true )
			)
		);

		$this->assertSame( 'name', $fields[0][1]['semanticPurpose'] );
		$this->assertSame( 'organization', $fields[1][1]['semanticPurpose'] );
		$this->assertSame( 'email', $fields[2][1]['semanticPurpose'] );
		$this->assertSame( 'tel', $fields[3][1]['semanticPurpose'] );
		$this->assertSame( 'message', $fields[4][1]['semanticPurpose'] );
	}

	public function test_parser_compiles_effective_purpose_and_legacy_diagnostic(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"renamed","label":"Anything","semanticPurpose":"organization"} /-->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"inherited","label":"Anything","inputType":"email","semanticPurpose":"inherit"} /-->'
					. '<!-- wp:pwforms/textarea {"fieldKey":"transformed","label":"Anything","semanticPurpose":"inherit"} /-->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"legacy","label":"Email","inputType":"text"} /-->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"invalid","label":"Phone","semanticPurpose":"hostile-token"} /-->',
			)
		);

		$schema = ( new Form_Schema_Parser() )->parse_form( $form_id );

		$this->assertSame( 'organization', $schema['renamed']['semanticPurpose'] );
		$this->assertSame( 'authored', $schema['renamed']['semanticPurposeSource'] );
		$this->assertSame(
			array(
				'purpose'             => 'organization',
				'sensitivity'         => 'personal',
				'exportEligible'      => true,
				'integrationEligible' => true,
				'autocomplete'        => 'organization',
			),
			$schema['renamed']['semanticPolicy']
		);
		$this->assertSame( 'none', $schema['legacy']['semanticPurpose'] );
		$this->assertSame( 'legacy_inherited', $schema['legacy']['semanticPurposeSource'] );
		$this->assertSame( 'email', $schema['inherited']['semanticPurpose'] );
		$this->assertSame( 'inherited', $schema['inherited']['semanticPurposeSource'] );
		$this->assertSame( 'message', $schema['transformed']['semanticPurpose'] );
		$this->assertSame( 'inherited', $schema['transformed']['semanticPurposeSource'] );
		$this->assertSame( 'none', $schema['invalid']['semanticPurpose'] );
		$this->assertSame( 'invalid', $schema['invalid']['semanticPurposeSource'] );
	}

	public function test_renderer_emits_purpose_tokens_and_never_emits_invalid_values(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"person","label":"Renamed","semanticPurpose":"name"} /-->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"company","label":"Renamed","semanticPurpose":"organization"} /-->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"phone","label":"Renamed","inputType":"tel","semanticPurpose":"tel"} /-->'
					. '<!-- wp:pwforms/textarea {"fieldKey":"message","label":"Renamed","semanticPurpose":"message"} /-->'
					. '<!-- wp:pwforms/textfield {"fieldKey":"bad","label":"Email","semanticPurpose":"hostile-token"} /-->',
			)
		);

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertMatchesRegularExpression( '/autocomplete="name"[^>]*name="person"/', $html );
		$this->assertMatchesRegularExpression( '/autocomplete="organization"[^>]*name="company"/', $html );
		$this->assertMatchesRegularExpression( '/autocomplete="tel"[^>]*name="phone"/', $html );
		$this->assertMatchesRegularExpression( '/<textarea[^>]*name="message"/', $html );
		$this->assertStringNotContainsString( 'autocomplete="message"', $html );
		$this->assertStringNotContainsString( 'hostile-token', $html );
	}
}
