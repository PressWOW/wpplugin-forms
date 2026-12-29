<?php
/**
 * Stable field-key persistence integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Services\Field_Key_Persistence;

final class FieldKeyPersistenceIntegrationTest extends Integration_Test_Case {

	public function test_persists_nested_unique_keys_and_contiguous_page_indexes(): void {
		$persistence = new Field_Key_Persistence();

		$fields_result = $persistence->persist_keys(
			(object) array(
				'post_content' => '<!-- wp:group --><div class="wp-block-group"><!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email"} /--><!-- wp:pwforms/textfield {"fieldKey":"email","label":"Translated"} /--><!-- wp:pwforms/textarea {"label":"Message"} /--></div><!-- /wp:group -->',
			),
			new WP_REST_Request()
		);
		$fields = parse_blocks( $fields_result->post_content )[0]['innerBlocks'];
		$this->assertSame( array( 'email', 'email-2', 'message' ), array_map( static fn( array $b ): string => (string) $b['attrs']['fieldKey'], $fields ) );

		$pages_result = $persistence->persist_keys(
			(object) array(
				'post_content' => '<!-- wp:pwforms/page {"pageIndex":9} /--><!-- wp:heading {"level":3} /--><!-- wp:pwforms/page {"pageIndex":0} /-->',
			),
			new WP_REST_Request()
		);
		$blocks = parse_blocks( $pages_result->post_content );
		$this->assertSame( 0, $blocks[0]['attrs']['pageIndex'] );
		$this->assertArrayNotHasKey( 'pageIndex', $blocks[1]['attrs'] );
		$this->assertSame( 1, $blocks[2]['attrs']['pageIndex'] );
	}
}
