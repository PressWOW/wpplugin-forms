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

final class SemanticPurposeIntegrationTest extends Integration_Test_Case {

	public function test_defaults_allow_list_and_starter_template_purposes(): void {
		$this->assertSame( 'none', Field_Semantic_Purpose::effective( '', 'textfield', 'text' ) );
		$this->assertSame( 'none', Field_Semantic_Purpose::effective( 'inherit', 'textfield', 'text' ) );
		$this->assertSame( 'email', Field_Semantic_Purpose::effective( '', 'textfield', 'email' ) );
		$this->assertSame( 'tel', Field_Semantic_Purpose::effective( '', 'textfield', 'tel' ) );
		$this->assertSame( 'message', Field_Semantic_Purpose::effective( '', 'textarea', 'textarea' ) );
		$this->assertSame( 'name', Field_Semantic_Purpose::effective( 'name', 'textfield', 'text' ) );
		$this->assertSame( 'none', Field_Semantic_Purpose::effective( 'hostile-token', 'textfield', 'text' ) );
		$this->assertSame( 'none', Field_Semantic_Purpose::effective( 'name', 'textfield', 'password' ) );

		$fields = array_values(
			array_filter(
				Form_Post_Type::get_default_template()[0][2],
				static fn( array $block ): bool => in_array( $block[0], array( 'pwforms/textfield', 'pwforms/textarea' ), true )
			)
		);
		$this->assertSame(
			array( 'name', 'organization', 'email', 'tel', 'message' ),
			array_map( static fn( array $b ): string => (string) $b[1]['semanticPurpose'], $fields )
		);
	}

	public function test_parser_and_renderer_enforce_semantic_policy_without_emitting_invalid_tokens(): void {
		$form_id = $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"person","label":"Renamed","semanticPurpose":"name"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"company","label":"Renamed","semanticPurpose":"organization"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"inherited","label":"Anything","inputType":"email","semanticPurpose":"inherit"} /-->'
			. '<!-- wp:pwforms/textarea {"fieldKey":"message","label":"Renamed","semanticPurpose":"inherit"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"legacy","label":"Email","inputType":"text"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"bad","label":"Phone","semanticPurpose":"hostile-token"} /-->'
		);

		$parser = new Form_Schema_Parser();
		$schema = $parser->parse_form( $form_id );

		$this->assertSame( 'organization', $schema['company']['semanticPurpose'] );
		$this->assertSame( 'authored', $schema['company']['semanticPurposeSource'] );
		$this->assertSame( 'organization', $schema['company']['semanticPolicy']['autocomplete'] );
		$this->assertSame( 'email', $schema['inherited']['semanticPurpose'] );
		$this->assertSame( 'inherited', $schema['inherited']['semanticPurposeSource'] );
		$this->assertSame( 'message', $schema['message']['semanticPurpose'] );
		$this->assertSame( 'none', $schema['legacy']['semanticPurpose'] );
		$this->assertSame( 'legacy_inherited', $schema['legacy']['semanticPurposeSource'] );
		$this->assertSame( 'none', $schema['bad']['semanticPurpose'] );
		$this->assertSame( 'invalid', $schema['bad']['semanticPurposeSource'] );

		$html = ( new Form_Renderer( $parser ) )->render( $form_id );
		$this->assertMatchesRegularExpression( '/autocomplete="name"[^>]*name="person"/', $html );
		$this->assertMatchesRegularExpression( '/autocomplete="organization"[^>]*name="company"/', $html );
		$this->assertStringNotContainsString( 'autocomplete="message"', $html );
		$this->assertStringNotContainsString( 'hostile-token', $html );
	}
}
