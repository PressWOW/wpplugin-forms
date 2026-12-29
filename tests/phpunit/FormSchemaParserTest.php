<?php
/**
 * WordPress post-backed Form_Schema_Parser integration tests.
 *
 * Pure parse_blocks()/describe_fields() tests live in
 * qa/phpunittests/Unit/features/schema/FormSchemaParserUnitTest.php.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Services\Form_Schema_Parser;

final class FormSchemaParserTest extends Integration_Test_Case {

	public function test_parser_carries_dropdown_show_placeholder_from_saved_post(): void {
		$form_id = $this->create_form(
			wp_slash(
				'<!-- wp:pwforms/dropdown {"fieldKey":"a","label":"A","options":[{"value":"x","label":"X"}]} /-->'
				. '<!-- wp:pwforms/dropdown {"fieldKey":"b","label":"B","showPlaceholder":false,"defaultValue":"y","options":[{"value":"y","label":"Y"}]} /-->'
				. '<!-- wp:pwforms/dropdown {"fieldKey":"c","label":"C","showPlaceholder":true,"options":[{"value":"z","label":"Z"}]} /-->'
			)
		);

		$schema = ( new Form_Schema_Parser() )->parse_form( $form_id );

		$this->assertTrue( $schema['a']['showPlaceholder'] );
		$this->assertFalse( $schema['b']['showPlaceholder'] );
		$this->assertSame( 'y', $schema['b']['defaultValue'] );
		$this->assertTrue( $schema['c']['showPlaceholder'] );
	}

	public function test_parse_pages_returns_explicit_and_implicit_page_descriptors(): void {
		$paged_id = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0,"visibilityCondition":"=true"} -->'
			. '<!-- wp:core/heading {"level":2} --><h2>Contact</h2><!-- /wp:core/heading -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email"} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1,"pageKey":"details"} -->'
			. '<!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /-->'
			. '<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->'
			. '<!-- /wp:pwforms/page -->'
		);

		$pages = ( new Form_Schema_Parser() )->parse_pages( $paged_id );

		$this->assertCount( 2, $pages );
		$this->assertSame( 0, $pages[0]['index'] );
		$this->assertSame( 'page-0', $pages[0]['page_key'] );
		$this->assertSame( '=true', $pages[0]['visibilityCondition'] );
		$this->assertSame( array( 'name', 'email' ), $pages[0]['field_keys'] );
		$this->assertSame( array( 'index', 'page_key', 'field_keys', 'visibilityCondition' ), array_keys( $pages[0] ) );

		$this->assertSame( 1, $pages[1]['index'] );
		$this->assertSame( 'details', $pages[1]['page_key'] );
		$this->assertSame( array( 'message' ), $pages[1]['field_keys'] );
		$this->assertSame( array( 'index', 'page_key', 'field_keys' ), array_keys( $pages[1] ) );

		$unpaged_id    = $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->'
			. '<!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /-->'
		);
		$unpaged_pages = ( new Form_Schema_Parser() )->parse_pages( $unpaged_id );

		$this->assertCount( 1, $unpaged_pages );
		$this->assertSame( array( 'name', 'message' ), $unpaged_pages[0]['field_keys'] );
		$this->assertSame( array( 'index', 'page_key', 'field_keys' ), array_keys( $unpaged_pages[0] ) );
	}

	public function test_field_keys_are_identical_paged_vs_unpaged_and_preserve_unicode_keys(): void {
		$fields        = '<!-- wp:pwforms/textfield {"label":"Email"} /-->'
			. '<!-- wp:pwforms/textfield {"label":"Email"} /-->'
			. '<!-- wp:pwforms/textfield {"label":"Name"} /-->'
			. '<!-- wp:pwforms/textarea {"label":"Message"} /-->'
			. '<!-- wp:pwforms/dropdown {"label":"Country","options":[{"value":"ch","label":"Switzerland"}]} /-->';
		$paged_content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"label":"Email"} /-->'
			. '<!-- wp:pwforms/textfield {"label":"Email"} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} -->'
			. '<!-- wp:pwforms/textfield {"label":"Name"} /-->'
			. '<!-- wp:pwforms/textarea {"label":"Message"} /-->'
			. '<!-- wp:pwforms/dropdown {"label":"Country","options":[{"value":"ch","label":"Switzerland"}]} /-->'
			. '<!-- /wp:pwforms/page -->';

		$flat_id  = $this->create_form( $fields );
		$paged_id = $this->create_form( $paged_content );
		$parser   = new Form_Schema_Parser();

		$flat_keys = array_keys( $parser->parse_form( $flat_id ) );
		$this->assertSame( array( 'email', 'email-2', 'name', 'message', 'country' ), $flat_keys );
		$this->assertSame( $flat_keys, array_keys( $parser->parse_form( $paged_id ) ) );

		$pages = $parser->parse_pages( $paged_id );
		$this->assertSame( $flat_keys, array_merge( ...array_map( static fn( array $p ): array => $p['field_keys'], $pages ) ) );

		$unicode_id = $this->create_form(
			wp_slash(
				'<!-- wp:pwforms/page {"pageIndex":0} -->'
				. '<!-- wp:pwforms/textfield {"label":"Stored root","fieldKey":"legacy-root"} /-->'
				. '<!-- wp:pwforms/textfield {"label":"Email"} /-->'
				. '<!-- wp:pwforms/textfield {"label":"Stored email","fieldKey":"legacy-email"} /-->'
				. '<!-- /wp:pwforms/page -->'
				. '<!-- wp:pwforms/page {"pageIndex":1} -->'
				. '<!-- wp:pwforms/textarea {"label":"Derived between"} /-->'
				. '<!-- wp:pwforms/textfield {"label":"Email"} /-->'
				. '<!-- wp:pwforms/textfield {"label":"名前"} /-->'
				. '<!-- /wp:pwforms/page -->'
			)
		);

		$unicode_pages = $parser->parse_pages( $unicode_id );
		$this->assertSame( array( 'legacy-root', 'email', 'legacy-email' ), $unicode_pages[0]['field_keys'] );
		$this->assertSame( array( 'derived-between', 'email-2', '%e5%90%8d%e5%89%8d' ), $unicode_pages[1]['field_keys'] );
	}
}
