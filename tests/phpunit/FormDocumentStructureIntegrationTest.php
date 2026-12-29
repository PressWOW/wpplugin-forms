<?php
/**
 * Form document structural persistence boundary tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Form_Document_Structure_Validator;

final class FormDocumentStructureIntegrationTest extends Integration_Test_Case {

	/** @dataProvider invalid_structure_provider */
	public function test_validator_rejects_invalid_form_structures( string $content ): void {
		$request = new WP_REST_Request( 'POST', '/wp/v2/' . Form_Post_Type::POST_TYPE );
		$request->set_param( 'content', array( 'raw' => $content ) );

		$result = ( new Form_Document_Structure_Validator() )->validate_request( (object) array(), $request );

		$this->assertWPError( $result );
		$this->assertSame( 'pwforms_invalid_form_structure', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}

	/** @return array<string, array{0: string}> */
	public static function invalid_structure_provider(): array {
		return array(
			'page inside page'      => array(
				'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"label":"Hidden"} /--><!-- /wp:pwforms/page --><!-- /wp:pwforms/page -->',
			),
			'page inside group'     => array(
				'<!-- wp:group --><div class="wp-block-group"><!-- wp:pwforms/page {"pageIndex":0} /--></div><!-- /wp:group -->',
			),
			'control outside pages' => array(
				'<!-- wp:pwforms/textfield {"label":"Unreachable"} /--><!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/buttons /--><!-- /wp:pwforms/page -->',
			),
		);
	}

	/** @dataProvider valid_structure_provider */
	public function test_validator_accepts_valid_paged_and_legacy_flat_forms( string $content ): void {
		$request = new WP_REST_Request( 'POST', '/wp/v2/' . Form_Post_Type::POST_TYPE );
		$request->set_param( 'content', array( 'raw' => $content ) );

		$this->assertIsObject( ( new Form_Document_Structure_Validator() )->validate_request( (object) array(), $request ) );
	}

	/** @return array<string, array{0: string}> */
	public static function valid_structure_provider(): array {
		return array(
			'legacy flat form'      => array( '<!-- wp:pwforms/textfield {"label":"Name"} /--><!-- wp:pwforms/buttons /-->' ),
			'multi-page with group' => array(
				'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:group --><div class="wp-block-group"><!-- wp:pwforms/textfield {"label":"Name"} /--></div><!-- /wp:group --><!-- /wp:pwforms/page -->'
				. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/buttons /--><!-- /wp:pwforms/page -->',
			),
		);
	}

	public function test_rest_save_and_autosave_reject_invalid_structure_without_mutating_form_or_revisions(): void {
		$admin_id   = $this->create_user_with_role( 'administrator' );
		$other_user = $this->create_user_with_role( 'administrator' );
		$this->as_user( $admin_id );

		$original = '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"label":"Name"} /--><!-- /wp:pwforms/page -->';
		$invalid  = '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/page {"pageIndex":1} /--><!-- /wp:pwforms/page -->';
		$form_id  = $this->create_form( $original, array(), array( 'post_status' => 'draft', 'post_author' => $admin_id ) );

		$save = $this->dispatch_rest(
			'POST',
			'/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $form_id,
			array( 'status' => 'publish', 'content' => array( 'raw' => $invalid ) )
		);
		$this->assertSame( 400, $save->get_status() );
		$this->assertSame( 'pwforms_invalid_form_structure', $save->get_data()['code'] );
		$this->assertSame( 'draft', get_post_status( $form_id ) );
		$this->assertSame( $original, get_post_field( 'post_content', $form_id ) );
		$this->assertCount( 0, wp_get_post_revisions( $form_id ) );

		// Locked published form accepts valid autosave and rejects invalid autosave without mutating revisions.
		$published_id = $this->create_form( $original, array(), array( 'post_status' => 'publish', 'post_author' => $admin_id ) );
		update_post_meta( $published_id, '_edit_lock', time() . ':' . $other_user );

		$valid_autosave = $this->dispatch_rest(
			'POST',
			'/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $published_id . '/autosaves',
			array( 'content' => array( 'raw' => '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"label":"Valid"} /--><!-- /wp:pwforms/page -->' ) )
		);
		$this->assertSame( 200, $valid_autosave->get_status() );

		$revs_before    = array_keys( wp_get_post_revisions( $published_id, array( 'check_enabled' => false ) ) );
		$content_before = array_map( static fn( int $id ): string => (string) get_post_field( 'post_content', $id ), $revs_before );

		$bad_autosave = $this->dispatch_rest(
			'POST',
			'/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $published_id . '/autosaves',
			array( 'content' => array( 'raw' => $invalid ) )
		);
		$this->assertSame( 400, $bad_autosave->get_status() );
		$this->assertSame( 'pwforms_invalid_form_structure', $bad_autosave->get_data()['code'] );
		$this->assertSame( $original, get_post_field( 'post_content', $published_id ) );
		$this->assertSame( $revs_before, array_keys( wp_get_post_revisions( $published_id, array( 'check_enabled' => false ) ) ) );
		$this->assertSame(
			$content_before,
			array_map( static fn( int $id ): string => (string) get_post_field( 'post_content', $id ), $revs_before )
		);
	}
}
