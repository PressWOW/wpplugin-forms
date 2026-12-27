<?php
/** Form document structural persistence boundary tests. */

declare( strict_types=1 );

use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Form_Document_Structure_Validator;

final class FormDocumentStructureIntegrationTest extends WP_UnitTestCase {
	public function test_rejects_a_page_nested_directly_inside_a_root_page(): void {
		$content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"label":"Hidden required"} /--><!-- /wp:pwforms/page -->'
			. '<!-- /wp:pwforms/page -->';

		$result = $this->validate( $content );

		$this->assertWPError( $result );
		$this->assertSame( 'pwforms_invalid_form_structure', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertStringContainsString( 'top-level', $result->get_error_message() );
	}

	public function test_rejects_a_page_nested_inside_a_group(): void {
		$content = '<!-- wp:group --><div class="wp-block-group">'
			. '<!-- wp:pwforms/page {"pageIndex":0} /-->'
			. '</div><!-- /wp:group -->';

		$result = $this->validate( $content );

		$this->assertWPError( $result );
		$this->assertSame( 'pwforms_invalid_form_structure', $result->get_error_code() );
	}

	public function test_rejects_a_form_control_outside_root_pages_but_accepts_legacy_flat_forms(): void {
		$paged = '<!-- wp:pwforms/textfield {"label":"Unreachable"} /-->'
			. '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/buttons /--><!-- /wp:pwforms/page -->';

		$paged_result = $this->validate( $paged );
		$flat_result  = $this->validate( '<!-- wp:pwforms/textfield {"label":"Legacy reachable"} /--><!-- wp:pwforms/buttons /-->' );

		$this->assertWPError( $paged_result );
		$this->assertStringContainsString( 'inside a top-level Form Page', $paged_result->get_error_message() );
		$this->assertIsObject( $flat_result );
	}

	public function test_rejects_an_orphan_legacy_submit_button_outside_root_pages(): void {
		$result = $this->validate(
			'<!-- wp:pwforms/submit-button {"label":"Legacy send"} /-->'
				. '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"label":"Name"} /--><!-- /wp:pwforms/page -->'
		);

		$this->assertWPError( $result );
		$this->assertSame( 'pwforms_invalid_form_structure', $result->get_error_code() );
		$this->assertStringContainsString( 'inside a top-level Form Page', $result->get_error_message() );
	}

	public function test_accepts_multiple_root_pages_with_nested_layout_blocks(): void {
		$content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:group --><div class="wp-block-group"><!-- wp:pwforms/textfield {"label":"Name"} /--></div><!-- /wp:group -->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/buttons /--><!-- /wp:pwforms/page -->';

		$this->assertIsObject( $this->validate( $content ) );
	}

	public function test_registered_rest_boundary_preserves_last_valid_content_and_status(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$original = '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"label":"Name"} /--><!-- /wp:pwforms/page -->';
		$form_id  = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'draft',
				'post_content' => $original,
			)
		);
		$request  = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form/' . $form_id );
		$request->set_param( 'id', $form_id );
		$request->set_param( 'status', 'publish' );
		$request->set_param(
			'content',
			array(
				'raw' => '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/page {"pageIndex":1} /--><!-- /wp:pwforms/page -->',
			)
		);

		$response = rest_do_request( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pwforms_invalid_form_structure', $response->get_data()['code'] );
		$this->assertSame( 'draft', get_post_status( $form_id ) );
		$this->assertSame( $original, get_post_field( 'post_content', $form_id ) );
		$this->assertCount( 0, wp_get_post_revisions( $form_id ) );
	}

	public function test_registered_rest_boundary_rejects_orphan_legacy_submit_and_preserves_the_form(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$original = '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/submit-button {"label":"Send"} /--><!-- /wp:pwforms/page -->';
		$form_id  = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'draft',
				'post_content' => $original,
			)
		);
		$request  = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form/' . $form_id );
		$request->set_param( 'id', $form_id );
		$request->set_param( 'status', 'publish' );
		$request->set_param(
			'content',
			array(
				'raw' => '<!-- wp:pwforms/submit-button {"label":"Stranded"} /--><!-- wp:pwforms/page {"pageIndex":0} /-->',
			)
		);

		$response = rest_do_request( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pwforms_invalid_form_structure', $response->get_data()['code'] );
		$this->assertSame( 'draft', get_post_status( $form_id ) );
		$this->assertSame( $original, get_post_field( 'post_content', $form_id ) );
	}

	public function test_autosave_route_rejects_invalid_structure_without_mutating_a_locked_published_form_or_revision(): void {
		$administrator = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$other_user    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $administrator );
		$original = '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"label":"Name"} /--><!-- /wp:pwforms/page -->';
		$form_id  = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_author'  => $administrator,
				'post_content' => $original,
			)
		);
		update_post_meta( $form_id, '_edit_lock', time() . ':' . $other_user );

		$valid_request = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form/' . $form_id . '/autosaves' );
		$valid_request->set_param( 'id', $form_id );
		$valid_request->set_param(
			'content',
			array(
				'raw' => '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"label":"Valid autosave"} /--><!-- /wp:pwforms/page -->',
			)
		);
		$valid_response = rest_do_request( $valid_request );
		$this->assertSame( 200, $valid_response->get_status(), (string) wp_json_encode( $valid_response->get_data() ) );

		$revision_ids_before = array_keys( wp_get_post_revisions( $form_id, array( 'check_enabled' => false ) ) );
		$this->assertNotEmpty( $revision_ids_before );
		$revision_content_before = array_map(
			static fn( int $revision_id ): string => (string) get_post_field( 'post_content', $revision_id ),
			$revision_ids_before
		);

		$invalid_request = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form/' . $form_id . '/autosaves' );
		$invalid_request->set_param( 'id', $form_id );
		$invalid_request->set_param(
			'content',
			array(
				'raw' => '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/page {"pageIndex":1} /--><!-- /wp:pwforms/page -->',
			)
		);
		$invalid_response = rest_do_request( $invalid_request );

		$this->assertSame( 400, $invalid_response->get_status() );
		$this->assertSame( 'pwforms_invalid_form_structure', $invalid_response->get_data()['code'] );
		$this->assertSame( 'publish', get_post_status( $form_id ) );
		$this->assertSame( $original, get_post_field( 'post_content', $form_id ) );
		$this->assertSame( $revision_ids_before, array_keys( wp_get_post_revisions( $form_id, array( 'check_enabled' => false ) ) ) );
		$this->assertSame(
			$revision_content_before,
			array_map(
				static fn( int $revision_id ): string => (string) get_post_field( 'post_content', $revision_id ),
				$revision_ids_before
			)
		);
	}

	private function validate( string $content ): mixed {
		$request = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form' );
		$request->set_param( 'content', array( 'raw' => $content ) );

		return ( new Form_Document_Structure_Validator() )->validate_request( (object) array(), $request );
	}
}
