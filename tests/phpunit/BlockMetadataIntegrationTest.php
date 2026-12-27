<?php
/**
 * Block metadata integration tests (W6).
 *
 * Asserts the block.json containment, supports, and style/editorStyle wiring
 * the editor UX parity work depends on, and that the retired submit-button
 * still renders server-side after dropping its `align` attribute.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Blocks\Block_Registrar;
use PressWOW\Forms\Blocks\Field_Block_Renderer;
use PressWOW\Forms\Blocks\Form_Block;
use PressWOW\Forms\Frontend\Asset_Loader;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Schema_Parser;

final class BlockMetadataIntegrationTest extends WP_UnitTestCase {

	/**
	 * Field blocks scoped to the form editor.
	 *
	 * @var string[]
	 */
	private const FIELD_BLOCKS = array(
		'pwforms/textfield',
		'pwforms/textarea',
		'pwforms/single-checkbox',
		'pwforms/multiple-checkboxes',
		'pwforms/radio-buttons',
		'pwforms/dropdown',
	);

	public function set_up(): void {
		parent::set_up();
		$this->unregister_presswow_form_blocks();
		$this->register_blocks();
	}

	public function tear_down(): void {
		wp_deregister_style( 'pwforms-frontend' );
		wp_deregister_style( 'pwforms-editor' );
		parent::tear_down();
	}

	/**
	 * Saved-tree correctness now rests on the block model (field/buttons blocks
	 * declare `ancestor: ["pwforms/page"]`, and the page declares `allowedBlocks`).
	 * The `allowed_block_types_all` filter is reduced to inserter hygiene: it
	 * keeps the page + field blocks out of non-form inserters, and the recursive
	 * `pwforms/form` embed out of the form editor. Both branches are asserted.
	 */
	public function test_field_blocks_are_scoped_out_of_normal_post_inserter(): void {
		$registrar = $this->make_registrar();
		$allowed   = $registrar->scope_form_blocks_to_form_editor( true, $this->context_for( 'post' ) );

		$this->assertIsArray( $allowed );
		foreach ( self::FIELD_BLOCKS as $block_name ) {
			$this->assertNotContains( $block_name, $allowed, $block_name );
		}
		$this->assertNotContains( 'pwforms/buttons', $allowed );
		$this->assertNotContains( 'pwforms/submit-button', $allowed );
		// The page container is also hidden outside the form editor.
		$this->assertNotContains( 'pwforms/page', $allowed );
		// The embed block stays available on normal posts.
		$this->assertContains( 'pwforms/form', $allowed );
	}

	public function test_field_blocks_are_available_inside_the_form_editor(): void {
		$registrar = $this->make_registrar();
		$allowed   = $registrar->scope_form_blocks_to_form_editor( true, $this->context_for( Form_Post_Type::POST_TYPE ) );

		$this->assertIsArray( $allowed );
		foreach ( self::FIELD_BLOCKS as $block_name ) {
			$this->assertContains( $block_name, $allowed, $block_name );
		}
		$this->assertContains( 'pwforms/buttons', $allowed );
		$this->assertContains( 'pwforms/submit-button', $allowed );
		// The page container is available inside the form editor.
		$this->assertContains( 'pwforms/page', $allowed );
		// The recursive embed block is removed inside the form editor.
		$this->assertNotContains( 'pwforms/form', $allowed );
	}

	public function test_field_blocks_declare_page_ancestor(): void {
		$registry = WP_Block_Type_Registry::get_instance();

		foreach ( self::FIELD_BLOCKS as $block_name ) {
			$type = $registry->get_registered( $block_name );
			$this->assertNotNull( $type, $block_name );
			$this->assertSame( array( 'pwforms/page' ), (array) $type->ancestor, $block_name );
		}

		// The buttons group is also confined to a page.
		$buttons = $registry->get_registered( 'pwforms/buttons' );
		$this->assertSame( array( 'pwforms/page' ), (array) $buttons->ancestor );
	}

	public function test_page_block_registers_with_context_and_allowed_blocks(): void {
		$type = WP_Block_Type_Registry::get_instance()->get_registered( 'pwforms/page' );

		$this->assertNotNull( $type );
		$this->assertSame(
			array( 'pwforms/pageIndex' => 'pageIndex' ),
			(array) $type->provides_context
		);
		$allowed = (array) $type->allowed_blocks;
		$this->assertContains( 'pwforms/textfield', $allowed );
		$this->assertContains( 'pwforms/buttons', $allowed );
		$this->assertContains( 'core/group', $allowed );

		// The page exposes only the seams the parser/renderer read; the page
		// title is now an H2 heading and buttons are authored via pwforms/buttons,
		// so the title/description/button attributes are gone.
		$attributes = $type->get_attributes();
		$this->assertArrayHasKey( 'pageIndex', $attributes );
		$this->assertArrayHasKey( 'pageKey', $attributes );
		$this->assertArrayHasKey( 'branchingRules', $attributes );
		$this->assertArrayNotHasKey( 'pageTitle', $attributes );
		$this->assertArrayNotHasKey( 'pageDescription', $attributes );
		$this->assertArrayNotHasKey( 'showBackButton', $attributes );
		$this->assertArrayNotHasKey( 'backButtonText', $attributes );
		$this->assertArrayNotHasKey( 'showNextButton', $attributes );
		$this->assertArrayNotHasKey( 'nextButtonText', $attributes );
		$this->assertArrayNotHasKey( 'submitButtonText', $attributes );
	}

	public function test_button_keeps_buttons_parent_not_ancestor(): void {
		$type = WP_Block_Type_Registry::get_instance()->get_registered( 'pwforms/button' );

		$this->assertNotNull( $type );
		$this->assertContains( 'pwforms/buttons', (array) $type->parent );
		$this->assertEmpty( (array) $type->ancestor );
	}

	public function test_field_blocks_expose_conservative_supports(): void {
		$registry = WP_Block_Type_Registry::get_instance();

		foreach ( self::FIELD_BLOCKS as $block_name ) {
			$supports = $registry->get_registered( $block_name )->supports;

			$this->assertSame(
				array( 'top', 'bottom' ),
				$supports['spacing']['margin'] ?? null,
				$block_name
			);
			$this->assertTrue( $supports['typography']['fontSize'] ?? false, $block_name );
			$this->assertFalse( $supports['reusable'] ?? true, $block_name );
		}
	}

	public function test_buttons_block_exposes_block_gap_support(): void {
		$supports = WP_Block_Type_Registry::get_instance()
			->get_registered( 'pwforms/buttons' )
			->supports;

		$this->assertSame(
			array( 'horizontal', 'vertical' ),
			$supports['spacing']['blockGap'] ?? null
		);
	}

	public function test_button_mirrors_core_button_supports(): void {
		$type     = WP_Block_Type_Registry::get_instance()->get_registered( 'pwforms/button' );
		$supports = $type->supports;

		$this->assertFalse( $supports['reusable'] ?? true );
		$this->assertTrue( ( $supports['color']['__experimentalSkipSerialization'] ?? false ) );
		$this->assertSame(
			array( 'horizontal', 'vertical' ),
			$supports['spacing']['padding'] ?? null
		);
		$this->assertTrue( ( $supports['__experimentalBorder']['radius'] ?? false ) );
	}

	public function test_submit_button_drops_align_attribute(): void {
		$attributes = WP_Block_Type_Registry::get_instance()
			->get_registered( 'pwforms/submit-button' )
			->get_attributes();

		$this->assertArrayHasKey( 'label', $attributes );
		$this->assertArrayNotHasKey( 'align', $attributes );
	}

	public function test_every_block_declares_example_preview(): void {
		$registry = WP_Block_Type_Registry::get_instance();
		$blocks   = array_merge(
			self::FIELD_BLOCKS,
			array( 'pwforms/form', 'pwforms/buttons', 'pwforms/button', 'pwforms/submit-button' )
		);

		foreach ( $blocks as $block_name ) {
			$example = $registry->get_registered( $block_name )->example;
			$this->assertIsArray( $example, $block_name );
			$this->assertArrayHasKey( 'viewportWidth', $example, $block_name );
		}
	}

	public function test_form_block_declares_style_and_editor_style_handles(): void {
		$type = WP_Block_Type_Registry::get_instance()->get_registered( 'pwforms/form' );

		$this->assertContains( 'pwforms-frontend', (array) $type->style_handles );
		// The embed block loads BOTH editor chrome and frontend styles into the
		// canvas so the SSR readonly preview matches the front end (UX-B).
		$this->assertContains( 'pwforms-editor', (array) $type->editor_style_handles );
		$this->assertContains( 'pwforms-frontend', (array) $type->editor_style_handles );
	}

	public function test_form_embed_overrides_are_disabled_by_default(): void {
		$attributes = WP_Block_Type_Registry::get_instance()
			->get_registered( 'pwforms/form' )
			->get_attributes();

		$this->assertFalse( $attributes['overrideLabelPosition']['default'] );
		$this->assertFalse( $attributes['overrideActions']['default'] );
		$this->assertFalse( $attributes['overrideRedirect']['default'] );
	}

	public function test_form_block_render_callback_renders_form_for_ssr_preview(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => 'pwforms_form',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:pwforms/textfield {"label":"Full name"} /-->',
			)
		);

		$block = new Form_Block( new Form_Renderer( new Form_Schema_Parser() ) );

		// The SSR readonly preview hits this render callback (the block is
		// dynamic). It must emit the frontend form markup with the field control
		// class and a known label so the editor preview matches the front end.
		$html = $block->render_callback( array( 'formId' => $form_id ) );

		$this->assertStringContainsString( 'pwforms-form', $html );
		$this->assertStringContainsString( 'pwforms-field__control', $html );
		$this->assertStringContainsString( 'Full name', $html );
	}

	public function test_form_block_render_callback_handles_missing_form_in_preview_gracefully(): void {
		$renderer = new Form_Renderer( new Form_Schema_Parser() );

		// A deleted/missing form in preview context must produce a graceful
		// message (never a fatal), which the SSR preview surfaces readonly.
		$preview = $renderer->render( 999999, true );
		$this->assertStringContainsString( 'Select a published form.', $preview );

		// On the front end the same missing form renders to an empty string so
		// SSR shows its own empty-response placeholder.
		$this->assertSame( '', $renderer->render( 999999, false ) );
	}

	public function test_form_block_constrains_align_to_wide_and_full(): void {
		$supports = WP_Block_Type_Registry::get_instance()
			->get_registered( 'pwforms/form' )
			->supports;

		$this->assertSame( array( 'wide', 'full' ), $supports['align'] ?? null );
	}

	public function test_field_blocks_declare_editor_style_handle(): void {
		$registry = WP_Block_Type_Registry::get_instance();

		foreach ( self::FIELD_BLOCKS as $block_name ) {
			$type = $registry->get_registered( $block_name );
			$this->assertContains(
				'pwforms-editor',
				(array) $type->editor_style_handles,
				$block_name
			);
		}
	}

	public function test_editor_style_handle_registers_real_canvas_stylesheet(): void {
		( new Asset_Loader() )->register_styles();

		$this->assertTrue(
			wp_style_is( 'pwforms-editor', 'registered' ),
			'editorStyle handle must resolve to a registered stylesheet so it reaches the canvas.'
		);

		$styles = wp_styles();
		$this->assertStringEndsWith(
			'build/editor/index.css',
			(string) $styles->registered['pwforms-editor']->src
		);
	}

	public function test_submit_button_renders_without_align_attribute(): void {
		$renderer = new Field_Block_Renderer();

		$html = $renderer->render_callback(
			array( 'label' => 'Send' ),
			'',
			new WP_Block(
				array(
					'blockName' => 'pwforms/submit-button',
					'attrs'     => array( 'label' => 'Send' ),
				)
			)
		);

		$this->assertStringContainsString( 'wp-block-button', $html );
		$this->assertStringContainsString( 'Send', $html );
	}

	private function register_blocks(): void {
		$this->make_registrar()->register_blocks();
	}

	private function make_registrar(): Block_Registrar {
		return new Block_Registrar(
			new Form_Block( new Form_Renderer( new Form_Schema_Parser() ) ),
			new Field_Block_Renderer()
		);
	}

	private function context_for( string $post_type ): WP_Block_Editor_Context {
		$post = self::factory()->post->create_and_get( array( 'post_type' => 'post' ) );
		$post->post_type = $post_type;

		return new WP_Block_Editor_Context( array( 'post' => $post ) );
	}

	private function unregister_presswow_form_blocks(): void {
		foreach ( array_keys( WP_Block_Type_Registry::get_instance()->get_all_registered() ) as $block_name ) {
			if ( 0 === strpos( $block_name, 'pwforms/' ) ) {
				unregister_block_type( $block_name );
			}
		}
	}
}
