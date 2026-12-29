<?php
/**
 * Synced-pattern form document authority integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Form_Document_Structure_Validator;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Revision_Restore_Guard;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Response_Schema_Snapshot;

final class FormReusableBlockAuthorityIntegrationTest extends Integration_Test_Case {

	private int $administrator;

	public function set_up(): void {
		parent::set_up();
		$this->administrator = $this->create_user_with_role( 'administrator' );
		$this->as_user( $this->administrator );
	}

	public function test_validator_rejects_invalid_structures_cycles_overrides_and_unavailable_patterns(): void {
		$nested_page = $this->create_pattern( '<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"label":"Hidden"} /--><!-- /wp:pwforms/page -->' );
		$orphan      = $this->create_pattern( '<!-- wp:pwforms/textfield {"label":"Orphan"} /-->' );
		$first       = $this->create_pattern( '' );
		$second      = $this->create_pattern( $this->ref( $first ) );
		wp_update_post( array( 'ID' => $first, 'post_content' => $this->ref( $second ) ) );

		$draft = (int) self::factory()->post->create( array( 'post_type' => 'wp_block', 'post_status' => 'draft', 'post_content' => '<!-- wp:paragraph --><p>Draft</p><!-- /wp:paragraph -->' ) );
		$protected = (int) self::factory()->post->create( array( 'post_type' => 'wp_block', 'post_status' => 'publish', 'post_password' => 'secret', 'post_content' => '<!-- wp:paragraph --><p>Protected</p><!-- /wp:paragraph -->' ) );

		$deep = $this->create_pattern( '<!-- wp:paragraph --><p>Leaf</p><!-- /wp:paragraph -->' );
		for ( $i = 0; $i < 100; ++$i ) {
			$deep = $this->create_pattern( $this->ref( $deep ) );
		}

		$validator = new Form_Document_Structure_Validator();
		$cases     = array(
			'<!-- wp:group --><div class="wp-block-group">' . $this->ref( $nested_page ) . '</div><!-- /wp:group -->',
			$this->ref( $orphan ) . '<!-- wp:pwforms/page {"pageIndex":0} /-->',
			$this->ref( $first ),
			'<!-- wp:block {"ref":' . $first . ',"content":{"field":"changed"}} /-->',
			$this->ref( PHP_INT_MAX ),
			$this->ref( $draft ),
			$this->ref( $protected ),
			$this->ref( $deep ),
		);

		foreach ( $cases as $content ) {
			$error = $validator->validate_content( $content );
			$this->assertWPError( $error );
			$this->assertSame( 'pwforms_invalid_form_structure', $error->get_error_code() );
			$this->assertSame( 400, $error->get_error_data()['status'] );
		}
	}

	public function test_valid_pattern_compiles_immutable_v2_snapshot_and_preserves_nested_children(): void {
		$pattern_id = $this->create_pattern(
			'<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"label":"Referenced Name"} /-->'
			. '<!-- wp:paragraph --><p>Referenced explanation</p><!-- /wp:paragraph -->'
			. '<!-- /wp:pwforms/page -->'
		);
		$content = $this->ref( $pattern_id );
		$form_id = $this->create_form( $content );

		$this->assertNull( ( new Form_Document_Structure_Validator() )->validate_content( $content ) );

		$parser    = new Form_Schema_Parser();
		$snapshots = new Response_Schema_Snapshot( $parser );
		$snapshot  = $snapshots->capture( $form_id );
		$key       = (string) array_key_first( $snapshot['schema'] );

		$this->assertSame( Response_Schema_Snapshot::VERSION, $snapshot['version'] );
		$this->assertSame( 'pwforms/page', $snapshot['blocks'][0]['blockName'] );
		$this->assertSame( array( $key ), $snapshot['pages'][0]['field_keys'] );

		// Legacy version 1 and live core/block references must be rejected by verify().
		$v1            = $snapshot;
		$v1['version'] = 1;
		$this->assertWPError( $snapshots->verify( $v1 ) );

		$live_body       = array( 'schema' => array(), 'pages' => array( array( 'index' => 0, 'page_key' => 'page-0', 'field_keys' => array() ) ), 'blocks' => parse_blocks( $content ) );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$live_serialized = serialize( $live_body );
		$this->assertWPError(
			$snapshots->verify(
				$live_body + array(
					'version' => Response_Schema_Snapshot::VERSION,
					'digest'  => hash( 'sha256', $live_serialized ),
					'size'    => strlen( $live_serialized ),
				)
			)
		);

		$renderer = new Form_Renderer( $parser );
		$this->assertSame( 1, substr_count( $renderer->render( $form_id ), 'name="' . $key . '"' ) );

		// Mutating pattern updates live render while keeping existing snapshot immutable.
		wp_update_post(
			array(
				'ID'           => $pattern_id,
				'post_content' => '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"label":"Changed Later"} /--><!-- /wp:pwforms/page -->',
			)
		);
		$this->assertStringContainsString( 'Referenced Name', $renderer->render_snapshot_page( $form_id, 0, $snapshot ) );
		$this->assertStringNotContainsString( 'Changed Later', $renderer->render_snapshot_page( $form_id, 0, $snapshot ) );
		$this->assertStringContainsString( 'Changed Later', $renderer->render( $form_id ) );

		// Multiple children inside a core container survive expansion.
		$multi_child = $this->create_pattern( '<!-- wp:paragraph --><p>Child A</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Child B</p><!-- /wp:paragraph -->' );
		$nested_form = $this->create_form( '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:group --><div class="wp-block-group">' . $this->ref( $multi_child ) . '</div><!-- /wp:group --><!-- /wp:pwforms/page -->' );
		$nested_html = $renderer->render_snapshot_page( $nested_form, 0, $snapshots->capture( $nested_form ) );
		$this->assertStringContainsString( 'Child A', $nested_html );
		$this->assertStringContainsString( 'Child B', $nested_html );
	}

	public function test_post_save_invalid_or_fanout_mutation_fails_closed_at_runtime(): void {
		$pattern_id = $this->create_pattern( '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"label":"Valid"} /--><!-- /wp:pwforms/page -->' );
		$form_id    = $this->create_form( $this->ref( $pattern_id ) );
		$parser     = new Form_Schema_Parser();
		$snapshots  = new Response_Schema_Snapshot( $parser );
		$renderer   = new Form_Renderer( $parser );

		$this->assertStringContainsString( 'data-pwforms-generation-token', $renderer->render( $form_id ) );

		wp_update_post(
			array(
				'ID'           => $pattern_id,
				'post_content' => '<!-- wp:group --><div class="wp-block-group"><!-- wp:pwforms/page {"pageIndex":0} /--></div><!-- /wp:group -->',
			)
		);

		$this->expect_runtime_exception( static fn() => $parser->parse_form_blocks( $form_id ) );
		$this->expect_runtime_exception( static fn() => $snapshots->capture( $form_id ) );
		$public = $renderer->render( $form_id );
		$this->assertStringContainsString( 'data-pwforms-form-unavailable', $public );
		$this->assertStringNotContainsString( '<form', $public );

		// Acyclic exponential fan-out is bounded before materialization and fails closed after mutation.
		$root = $this->create_pattern( '<!-- wp:paragraph --><p>Leaf</p><!-- /wp:paragraph -->' );
		for ( $d = 0; $d < 12; ++$d ) {
			$root = $this->create_pattern( $this->ref( $root ) . $this->ref( $root ) );
		}
		$this->assertWPError( ( new Form_Document_Structure_Validator() )->validate_content( $this->ref( $root ) ) );

		wp_update_post( array( 'ID' => $pattern_id, 'post_content' => $this->ref( $root ) ) );
		$fanout_html = $renderer->render( $form_id );
		$this->assertStringContainsString( 'data-pwforms-form-unavailable', $fanout_html );
		$this->assertStringNotContainsString( '<form', $fanout_html );
	}

	public function test_rest_autosave_and_revision_restore_reject_invalid_referenced_patterns(): void {
		$orphan_pattern = $this->create_pattern( '<!-- wp:pwforms/textfield {"label":"Orphan"} /-->' );
		$nested_pattern = $this->create_pattern( '<!-- wp:pwforms/page {"pageIndex":1} /-->' );
		$original       = '<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"label":"Current"} /--><!-- /wp:pwforms/page -->';
		$form_id        = $this->create_form( $original, array(), array( 'post_status' => 'draft', 'post_author' => $this->administrator ) );
		$invalid_orphan = $this->ref( $orphan_pattern ) . '<!-- wp:pwforms/page {"pageIndex":0} /-->';

		foreach ( array( '', '/autosaves' ) as $suffix ) {
			$res = $this->dispatch_rest(
				'POST',
				'/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $form_id . $suffix,
				array( 'status' => 'publish', 'content' => array( 'raw' => $invalid_orphan ) )
			);
			$this->assertSame( 400, $res->get_status() );
			$this->assertSame( 'pwforms_invalid_form_structure', $res->get_data()['code'] );
			$this->assertSame( $original, get_post_field( 'post_content', $form_id ) );
		}

		// Guarded revision restore rejects referenced nested page before mutation.
		$revision  = (int) wp_insert_post(
			array(
				'post_type'    => 'revision',
				'post_status'  => 'inherit',
				'post_parent'  => $form_id,
				'post_author'  => $this->administrator,
				'post_content' => '<!-- wp:group --><div class="wp-block-group">' . $this->ref( $nested_pattern ) . '</div><!-- /wp:group -->',
			)
		);
		$rejection = null;
		$this->track_filter(
			'pwforms_form_revision_restore_rejected',
			static function ( WP_Error $error, int $post_id ) use ( &$rejection, $form_id ): void {
				if ( $form_id === $post_id ) {
					$rejection = $error;
				}
			},
			10,
			2
		);

		$this->assertSame( 0, ( new Form_Revision_Restore_Guard() )->restore_revision( $revision ) );
		$this->assertInstanceOf( WP_Error::class, $rejection );
		$this->assertSame( 'pwforms_invalid_form_structure', $rejection->get_error_code() );
		$this->assertSame( $original, get_post_field( 'post_content', $form_id ) );
	}

	private function create_pattern( string $content ): int {
		return (int) self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_author'  => $this->administrator,
				'post_content' => $content,
			)
		);
	}

	private function ref( int $post_id ): string {
		return '<!-- wp:block {"ref":' . $post_id . '} /-->';
	}

	private function expect_runtime_exception( callable $fn ): void {
		try {
			$fn();
			$this->fail( 'Expected RuntimeException was not thrown.' );
		} catch ( RuntimeException ) {
			$this->addToAssertionCount( 1 );
		}
	}
}
