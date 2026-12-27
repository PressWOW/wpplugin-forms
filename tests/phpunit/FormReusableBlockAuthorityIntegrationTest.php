<?php
/** Synced-pattern Form document authority regressions. */

declare( strict_types=1 );

use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Form_Document_Structure_Validator;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Revision_Restore_Guard;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Response_Schema_Snapshot;

final class FormReusableBlockAuthorityIntegrationTest extends WP_UnitTestCase {
	private int $administrator;

	public function set_up(): void {
		parent::set_up();
		$this->administrator = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->administrator );
	}

	public function test_validator_rejects_nested_page_and_orphan_controls_reached_through_synced_patterns(): void {
		$nested_page     = $this->create_pattern(
			'<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"label":"Hidden"} /--><!-- /wp:pwforms/page -->'
		);
		$current_control = $this->create_pattern( '<!-- wp:pwforms/textfield {"label":"Orphan current"} /-->' );
		$legacy_control  = $this->create_pattern( '<!-- wp:pwforms/submit-button {"label":"Orphan legacy"} /-->' );
		$validator       = new Form_Document_Structure_Validator();

		$nested_error  = $validator->validate_content(
			'<!-- wp:group --><div class="wp-block-group">' . $this->reference( $nested_page ) . '</div><!-- /wp:group -->'
		);
		$current_error = $validator->validate_content(
			$this->reference( $current_control ) . '<!-- wp:pwforms/page {"pageIndex":0} /-->'
		);
		$legacy_error  = $validator->validate_content(
			$this->reference( $legacy_control ) . '<!-- wp:pwforms/page {"pageIndex":0} /-->'
		);

		foreach ( array( $nested_error, $current_error, $legacy_error ) as $error ) {
			$this->assertWPError( $error );
			$this->assertSame( 'pwforms_invalid_form_structure', $error->get_error_code() );
			$this->assertSame( 400, $error->get_error_data()['status'] );
		}
		$this->assertStringContainsString( 'top-level', $nested_error->get_error_message() );
		$this->assertStringContainsString( 'inside a top-level Form Page', $current_error->get_error_message() );
		$this->assertStringContainsString( 'inside a top-level Form Page', $legacy_error->get_error_message() );
	}

	public function test_valid_published_synced_pattern_is_accepted_and_compiled_rendering_matches_the_snapshot(): void {
		$pattern_id = $this->create_pattern(
			'<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"label":"Referenced Name"} /-->'
			. '<!-- wp:paragraph --><p>Referenced explanation</p><!-- /wp:paragraph -->'
			. '<!-- /wp:pwforms/page -->'
		);
		$content    = $this->reference( $pattern_id );
		$form_id    = $this->create_form( $content, 'publish' );

		$this->assertNull( ( new Form_Document_Structure_Validator() )->validate_content( $content ) );

		$parser   = new Form_Schema_Parser();
		$snapshot = ( new Response_Schema_Snapshot( $parser ) )->capture( $form_id );
		$key      = array_key_first( $snapshot['schema'] );

		$this->assertSame( 'pwforms/page', $snapshot['blocks'][0]['blockName'] );
		$this->assertSame( 2, $snapshot['version'] );
		$this->assertSame( array( $key ), $snapshot['pages'][0]['field_keys'] );
		$this->assertSame( 'Referenced Name', $snapshot['schema'][ $key ]['label'] );
		$legacy_snapshot            = $snapshot;
		$legacy_snapshot['version'] = 1;
		$this->assertIsArray( ( new Response_Schema_Snapshot( $parser ) )->verify( $legacy_snapshot ) );

		$legacy_body = array(
			'schema' => array(),
			'pages'  => array(
				array(
					'index'           => 0,
					'page_key'        => 'page-0',
					'branching_rules' => array(),
					'field_keys'      => array(),
				),
			),
			'blocks' => parse_blocks( $content ),
		);
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Reconstructs the deterministic legacy snapshot envelope for verification.
		$legacy_serialized = serialize( $legacy_body );
		$legacy_live_ref   = array_merge(
			array(
				'version' => 1,
				'digest'  => hash( 'sha256', $legacy_serialized ),
				'size'    => strlen( $legacy_serialized ),
			),
			$legacy_body
		);
		$this->assertWPError( ( new Response_Schema_Snapshot( $parser ) )->verify( $legacy_live_ref ) );
		$legacy_live_ref['version'] = 2;
		$this->assertWPError( ( new Response_Schema_Snapshot( $parser ) )->verify( $legacy_live_ref ) );

		$renderer      = new Form_Renderer( $parser );
		$public_html   = $renderer->render( $form_id );
		$snapshot_html = $renderer->render_snapshot_page( $form_id, 0, $snapshot );

		$this->assertSame( 1, substr_count( $public_html, 'name="' . $key . '"' ) );
		$this->assertSame( 1, substr_count( $snapshot_html, 'name="' . $key . '"' ) );
		$this->assertStringContainsString( 'Referenced explanation', $public_html );

		wp_update_post(
			array(
				'ID'           => $pattern_id,
				'post_content' => '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"label":"Changed Later"} /--><!-- /wp:pwforms/page -->',
			)
		);

		$this->assertStringContainsString( 'Referenced Name', $renderer->render_snapshot_page( $form_id, 0, $snapshot ) );
		$this->assertStringNotContainsString( 'Changed Later', $renderer->render_snapshot_page( $form_id, 0, $snapshot ) );
		$this->assertStringContainsString( 'Changed Later', $renderer->render( $form_id ) );
	}

	public function test_pattern_changed_to_invalid_structure_after_form_save_fails_closed_everywhere(): void {
		$pattern_id = $this->create_pattern(
			'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"label":"Initially valid"} /--><!-- /wp:pwforms/page -->'
		);
		$form_id    = $this->create_form( $this->reference( $pattern_id ), 'publish' );
		$parser     = new Form_Schema_Parser();
		$snapshots  = new Response_Schema_Snapshot( $parser );
		$renderer   = new Form_Renderer( $parser );

		$this->assertStringContainsString( 'data-pwforms-generation-token', $renderer->render( $form_id ) );

		wp_update_post(
			array(
				'ID'           => $pattern_id,
				'post_content' => '<!-- wp:group --><div class="wp-block-group">'
					. '<!-- wp:pwforms/page {"pageIndex":0} /-->'
					. '</div><!-- /wp:group -->',
			)
		);

		try {
			$parser->parse_form_blocks( $form_id );
			$this->fail( 'Runtime parsing must reject a referenced Page that became nested after the Form was saved.' );
		} catch ( RuntimeException $error ) {
			$this->assertStringContainsString( 'top-level', $error->getMessage() );
		}

		try {
			$snapshots->capture( $form_id );
			$this->fail( 'Snapshot capture must reject a referenced Page that became nested after the Form was saved.' );
		} catch ( RuntimeException $error ) {
			$this->assertStringContainsString( 'top-level', $error->getMessage() );
		}

		$public_html = $renderer->render( $form_id );
		$this->assertStringContainsString( 'data-pwforms-form-unavailable', $public_html );
		$this->assertStringNotContainsString( '<form', $public_html );
		$this->assertStringNotContainsString( 'data-pwforms-generation-token', $public_html );
	}

	public function test_reference_expansion_preserves_every_child_inside_a_core_container(): void {
		$pattern_id = $this->create_pattern(
			'<!-- wp:paragraph --><p>First referenced child</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph --><p>Second referenced child</p><!-- /wp:paragraph -->'
		);
		$form_id    = $this->create_form(
			'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:group --><div class="wp-block-group">'
			. $this->reference( $pattern_id )
			. '</div><!-- /wp:group --><!-- /wp:pwforms/page -->',
			'publish'
		);
		$parser     = new Form_Schema_Parser();
		$snapshot   = ( new Response_Schema_Snapshot( $parser ) )->capture( $form_id );
		$group      = $snapshot['blocks'][0]['innerBlocks'][0];

		$this->assertCount( 2, $group['innerBlocks'] );
		$this->assertSame( 2, count( array_filter( $group['innerContent'], static fn( mixed $piece ): bool => null === $piece ) ) );

		$html = ( new Form_Renderer( $parser ) )->render_snapshot_page( $form_id, 0, $snapshot );
		$this->assertStringContainsString( 'First referenced child', $html );
		$this->assertStringContainsString( 'Second referenced child', $html );
	}

	public function test_reference_cycles_and_unsupported_overrides_fail_closed(): void {
		$first  = $this->create_pattern( '' );
		$second = $this->create_pattern( $this->reference( $first ) );
		wp_update_post(
			array(
				'ID'           => $first,
				'post_content' => $this->reference( $second ),
			)
		);
		$validator = new Form_Document_Structure_Validator();

		$cycle_error    = $validator->validate_content( $this->reference( $first ) );
		$override_error = $validator->validate_content(
			'<!-- wp:block {"ref":' . $first . ',"content":{"field":"changed"}} /-->'
		);

		$this->assertWPError( $cycle_error );
		$this->assertSame( 'pwforms_invalid_form_structure', $cycle_error->get_error_code() );
		$this->assertStringContainsString( 'circular', strtolower( $cycle_error->get_error_message() ) );
		$this->assertWPError( $override_error );
		$this->assertStringContainsString( 'override', strtolower( $override_error->get_error_message() ) );
	}

	public function test_missing_unpublished_protected_and_excessively_deep_references_fail_closed(): void {
		$draft       = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'draft',
				'post_author'  => $this->administrator,
				'post_content' => '<!-- wp:paragraph --><p>Draft</p><!-- /wp:paragraph -->',
			)
		);
		$protected   = self::factory()->post->create(
			array(
				'post_type'     => 'wp_block',
				'post_status'   => 'publish',
				'post_password' => 'secret',
				'post_author'   => $this->administrator,
				'post_content'  => '<!-- wp:paragraph --><p>Protected</p><!-- /wp:paragraph -->',
			)
		);
		$validator   = new Form_Document_Structure_Validator();
		$missing     = $validator->validate_content( $this->reference( PHP_INT_MAX ) );
		$unpublished = $validator->validate_content( $this->reference( $draft ) );
		$passworded  = $validator->validate_content( $this->reference( $protected ) );

		foreach ( array( $missing, $unpublished, $passworded ) as $error ) {
			$this->assertWPError( $error );
			$this->assertSame( 'pwforms_invalid_form_structure', $error->get_error_code() );
			$this->assertSame( 400, $error->get_error_data()['status'] );
			$this->assertStringContainsString( 'published, unprotected', $error->get_error_message() );
		}

		$deepest = $this->create_pattern( '<!-- wp:paragraph --><p>Leaf</p><!-- /wp:paragraph -->' );
		for ( $depth = 1; $depth <= 100; ++$depth ) {
			$deepest = $this->create_pattern( $this->reference( $deepest ) );
		}
		$depth_error = $validator->validate_content( $this->reference( $deepest ) );

		$this->assertWPError( $depth_error );
		$this->assertSame( 'pwforms_invalid_form_structure', $depth_error->get_error_code() );
		$this->assertStringContainsString( 'too deeply', $depth_error->get_error_message() );
	}

	public function test_acyclic_fanout_is_bounded_before_materialization_and_public_render_fails_closed_after_mutation(): void {
		$leaf = $this->create_pattern( '<!-- wp:paragraph --><p>Bounded leaf</p><!-- /wp:paragraph -->' );
		$root = $leaf;
		for ( $depth = 0; $depth < 12; ++$depth ) {
			$root = $this->create_pattern( $this->reference( $root ) . $this->reference( $root ) );
		}

		$validator = new Form_Document_Structure_Validator();
		$error     = $validator->validate_content( $this->reference( $root ) );

		$this->assertWPError( $error );
		$this->assertSame( 'pwforms_invalid_form_structure', $error->get_error_code() );
		$this->assertSame( 400, $error->get_error_data()['status'] );
		$this->assertStringContainsString( 'too large', strtolower( $error->get_error_message() ) );

		$mutable_pattern = $this->create_pattern( '<!-- wp:paragraph --><p>Initially bounded</p><!-- /wp:paragraph -->' );
		$form_id         = $this->create_form( $this->reference( $mutable_pattern ), 'publish' );
		$renderer        = new Form_Renderer( new Form_Schema_Parser() );

		$this->assertStringContainsString( 'data-pwforms-generation-token', $renderer->render( $form_id ) );

		wp_update_post(
			array(
				'ID'           => $mutable_pattern,
				'post_content' => $this->reference( $root ),
			)
		);

		$public_html = $renderer->render( $form_id );
		$this->assertStringContainsString( 'data-pwforms-form-unavailable', $public_html );
		$this->assertStringNotContainsString( '<form', $public_html );
		$this->assertStringNotContainsString( 'data-pwforms-generation-token', $public_html );
	}

	public function test_first_page_embed_preview_distinguishes_unavailable_pattern_from_empty_form(): void {
		$missing_reference = $this->create_form( $this->reference( PHP_INT_MAX ), 'publish' );
		$empty_form        = $this->create_form( '', 'publish' );
		$renderer          = new Form_Renderer( new Form_Schema_Parser() );

		$unavailable = $renderer->render( $missing_reference, true, true );
		$this->assertStringContainsString( 'unavailable synced pattern', strtolower( $unavailable ) );
		$this->assertStringNotContainsString( 'no fields yet', strtolower( $unavailable ) );

		$empty = $renderer->render( $empty_form, true, true );
		$this->assertStringContainsString( 'no fields yet', strtolower( $empty ) );
		$this->assertStringNotContainsString( 'unavailable synced pattern', strtolower( $empty ) );
	}

	public function test_rest_and_autosave_reject_referenced_orphan_before_mutation(): void {
		$pattern_id = $this->create_pattern( '<!-- wp:pwforms/textfield {"label":"Referenced orphan"} /-->' );
		$invalid    = $this->reference( $pattern_id ) . '<!-- wp:pwforms/page {"pageIndex":0} /-->';
		$original   = '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"label":"Current"} /--><!-- /wp:pwforms/page -->';
		$form_id    = $this->create_form( $original, 'draft' );

		$rest_request = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form/' . $form_id );
		$rest_request->set_param( 'id', $form_id );
		$rest_request->set_param( 'status', 'publish' );
		$rest_request->set_param( 'content', array( 'raw' => $invalid ) );
		$rest_response = rest_do_request( $rest_request );

		$this->assertSame( 400, $rest_response->get_status() );
		$this->assertSame( 'pwforms_invalid_form_structure', $rest_response->get_data()['code'] );
		$this->assertSame( 'draft', get_post_status( $form_id ) );
		$this->assertSame( $original, get_post_field( 'post_content', $form_id ) );
		$this->assertCount( 0, wp_get_post_revisions( $form_id ) );

		$autosave_request = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form/' . $form_id . '/autosaves' );
		$autosave_request->set_param( 'id', $form_id );
		$autosave_request->set_param( 'content', array( 'raw' => $invalid ) );
		$autosave_response = rest_do_request( $autosave_request );

		$this->assertSame( 400, $autosave_response->get_status() );
		$this->assertSame( 'pwforms_invalid_form_structure', $autosave_response->get_data()['code'] );
		$this->assertSame( $original, get_post_field( 'post_content', $form_id ) );
		$this->assertCount( 0, wp_get_post_revisions( $form_id ) );
	}

	public function test_guarded_revision_restore_rejects_referenced_nested_page_before_mutation(): void {
		$pattern_id          = $this->create_pattern( '<!-- wp:pwforms/page {"pageIndex":1} /-->' );
		$original            = '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"label":"Current"} /--><!-- /wp:pwforms/page -->';
		$invalid             = '<!-- wp:group --><div class="wp-block-group">' . $this->reference( $pattern_id ) . '</div><!-- /wp:group -->';
		$form_id             = $this->create_form( $original, 'publish' );
		$revision            = (int) wp_insert_post(
			array(
				'post_type'    => 'revision',
				'post_status'  => 'inherit',
				'post_parent'  => $form_id,
				'post_author'  => $this->administrator,
				'post_content' => $invalid,
			)
		);
		$revision_ids_before = array_keys( wp_get_post_revisions( $form_id, array( 'check_enabled' => false ) ) );
		$rejection           = null;
		$observer            = static function ( WP_Error $error, int $post_id ) use ( &$rejection, $form_id ): void {
			if ( $form_id === $post_id ) {
				$rejection = $error;
			}
		};
		add_action( 'pwforms_form_revision_restore_rejected', $observer, 10, 2 );

		$result = ( new Form_Revision_Restore_Guard() )->restore_revision( $revision );

		remove_action( 'pwforms_form_revision_restore_rejected', $observer, 10 );
		$this->assertSame( 0, $result );
		$this->assertInstanceOf( WP_Error::class, $rejection );
		$this->assertSame( 'pwforms_invalid_form_structure', $rejection->get_error_code() );
		$this->assertSame( $original, get_post_field( 'post_content', $form_id ) );
		$this->assertSame( $revision_ids_before, array_keys( wp_get_post_revisions( $form_id, array( 'check_enabled' => false ) ) ) );
	}

	private function create_pattern( string $content ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_author'  => $this->administrator,
				'post_content' => $content,
			)
		);
	}

	private function create_form( string $content, string $status ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => $status,
				'post_author'  => $this->administrator,
				'post_title'   => 'Reusable authority fixture',
				'post_content' => $content,
			)
		);
	}

	private function reference( int $post_id ): string {
		return '<!-- wp:block {"ref":' . $post_id . '} /-->';
	}
}
