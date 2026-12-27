<?php
/** Stable field-key persistence tests. */

declare( strict_types=1 );

use PressWOW\Forms\Services\Field_Key_Persistence;

final class FieldKeyPersistenceIntegrationTest extends WP_UnitTestCase {
	public function test_persists_nested_unique_keys_and_repairs_duplicates(): void {
		$prepared = (object) array(
			'post_content' => '<!-- wp:group --><div class="wp-block-group"><!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email"} /--><!-- wp:pwforms/textfield {"fieldKey":"email","label":"Translated"} /--><!-- wp:pwforms/textarea {"label":"Message"} /--></div><!-- /wp:group -->',
		);
		$result   = ( new Field_Key_Persistence() )->persist_keys( $prepared, new WP_REST_Request() );
		$blocks   = parse_blocks( $result->post_content );
		$fields   = $blocks[0]['innerBlocks'];

		$this->assertSame( 'email', $fields[0]['attrs']['fieldKey'] );
		$this->assertSame( 'email-2', $fields[1]['attrs']['fieldKey'] );
		$this->assertSame( 'message', $fields[2]['attrs']['fieldKey'] );
	}

	public function test_persists_contiguous_page_indexes_in_root_document_order(): void {
		$prepared = (object) array(
			'post_content' => '<!-- wp:pwforms/page {"pageIndex":9} /--><!-- wp:heading {"level":3} /--><!-- wp:pwforms/page {"pageIndex":0} /-->',
		);
		$result   = ( new Field_Key_Persistence() )->persist_keys( $prepared, new WP_REST_Request() );
		$blocks   = parse_blocks( $result->post_content );

		$this->assertSame( 0, $blocks[0]['attrs']['pageIndex'] );
		$this->assertArrayNotHasKey( 'pageIndex', $blocks[1]['attrs'] );
		$this->assertSame( 1, $blocks[2]['attrs']['pageIndex'] );
	}
}
