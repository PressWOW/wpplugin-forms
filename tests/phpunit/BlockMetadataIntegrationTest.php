<?php
/**
 * Block metadata, registration, and inserter scoping integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Blocks\Block_Registrar;
use PressWOW\Forms\Blocks\Form_Block;
use PressWOW\Forms\Frontend\Asset_Loader;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Schema_Parser;

final class BlockMetadataIntegrationTest extends Integration_Test_Case {

	private const FIELD_BLOCKS = array(
		'pwforms/textfield',
		'pwforms/textarea',
		'pwforms/single-checkbox',
		'pwforms/multiple-checkboxes',
		'pwforms/radio-buttons',
		'pwforms/dropdown',
	);

	private const ALL_BLOCKS = array(
		'pwforms/button',
		'pwforms/buttons',
		'pwforms/dropdown',
		'pwforms/form',
		'pwforms/multiple-checkboxes',
		'pwforms/page',
		'pwforms/radio-buttons',
		'pwforms/single-checkbox',
		'pwforms/textarea',
		'pwforms/textfield',
	);

	public function set_up(): void {
		parent::set_up();
		foreach ( array_keys( WP_Block_Type_Registry::get_instance()->get_all_registered() ) as $block_name ) {
			if ( str_starts_with( $block_name, 'pwforms/' ) ) {
				unregister_block_type( $block_name );
			}
		}
		$this->make_registrar()->register_blocks();
	}

	public function tear_down(): void {
		wp_deregister_style( 'pwforms-frontend' );
		wp_deregister_style( 'pwforms-editor' );
		parent::tear_down();
	}

	public function test_exactly_ten_blocks_are_registered_and_match_generated_manifest(): void {
		$registered = array_values(
			array_filter(
				array_keys( WP_Block_Type_Registry::get_instance()->get_all_registered() ),
				static fn( string $name ): bool => str_starts_with( $name, 'pwforms/' )
			)
		);
		sort( $registered );

		$this->assertCount( 10, $registered );
		$this->assertSame( self::ALL_BLOCKS, $registered );

		$manifest       = require PWFORMS_PATH . 'generated/block-metadata/blocks.php';
		$manifest_names = array_values( array_map( static fn( array $entry ): string => (string) $entry['name'], $manifest ) );
		sort( $manifest_names );
		$this->assertSame( self::ALL_BLOCKS, $manifest_names );

		$block_dirs = array_map( 'basename', glob( PWFORMS_PATH . 'blocks/*', GLOB_ONLYDIR ) ?: array() );
		sort( $block_dirs );
		$this->assertCount( 10, $block_dirs );
	}

	public function test_inserter_scoping_separates_form_editor_from_normal_posts(): void {
		$registrar = $this->make_registrar();

		$post_allowed = $registrar->scope_form_blocks_to_form_editor( true, $this->context_for( 'post' ) );
		$this->assertIsArray( $post_allowed );
		foreach ( array_merge( self::FIELD_BLOCKS, array( 'pwforms/page', 'pwforms/buttons', 'pwforms/button' ) ) as $block_name ) {
			$this->assertNotContains( $block_name, $post_allowed, $block_name );
		}
		$this->assertContains( 'pwforms/form', $post_allowed );

		$form_allowed = $registrar->scope_form_blocks_to_form_editor( true, $this->context_for( Form_Post_Type::POST_TYPE ) );
		$this->assertIsArray( $form_allowed );
		foreach ( array_merge( self::FIELD_BLOCKS, array( 'pwforms/page', 'pwforms/buttons', 'pwforms/button' ) ) as $block_name ) {
			$this->assertContains( $block_name, $form_allowed, $block_name );
		}
		$this->assertNotContains( 'pwforms/form', $form_allowed );
	}

	public function test_containment_context_and_supports_contracts(): void {
		$registry = WP_Block_Type_Registry::get_instance();

		foreach ( array_merge( self::FIELD_BLOCKS, array( 'pwforms/buttons' ) ) as $block_name ) {
			$type = $registry->get_registered( $block_name );
			$this->assertNotNull( $type, $block_name );
			$this->assertSame( array( 'pwforms/page' ), (array) $type->ancestor, $block_name );
		}

		foreach ( self::FIELD_BLOCKS as $block_name ) {
			$type     = $registry->get_registered( $block_name );
			$supports = $type->supports;
			$this->assertSame( array( 'top', 'bottom' ), $supports['spacing']['margin'] ?? null, $block_name );
			$this->assertTrue( $supports['typography']['fontSize'] ?? false, $block_name );
			$this->assertFalse( $supports['reusable'] ?? true, $block_name );
			$this->assertContains( 'pwforms-editor', (array) $type->editor_style_handles, $block_name );
		}

		$page = $registry->get_registered( 'pwforms/page' );
		$this->assertSame( array( 'pwforms/pageIndex' => 'pageIndex' ), (array) $page->provides_context );
		$this->assertContains( 'pwforms/textfield', (array) $page->allowed_blocks );
		$this->assertContains( 'pwforms/buttons', (array) $page->allowed_blocks );
		$this->assertContains( 'core/group', (array) $page->allowed_blocks );
		$page_attrs = $page->get_attributes();
		$this->assertArrayHasKey( 'pageIndex', $page_attrs );
		$this->assertArrayHasKey( 'pageKey', $page_attrs );
		$this->assertArrayHasKey( 'visibilityCondition', $page_attrs );
		$this->assertArrayNotHasKey( 'branchingRules', $page_attrs );

		$button = $registry->get_registered( 'pwforms/button' );
		$this->assertContains( 'pwforms/buttons', (array) $button->parent );
		$this->assertEmpty( (array) $button->ancestor );
		$this->assertFalse( $button->supports['reusable'] ?? true );
		$this->assertTrue( $button->supports['color']['__experimentalSkipSerialization'] ?? false );
		$this->assertSame( array( 'horizontal', 'vertical' ), $button->supports['spacing']['padding'] ?? null );
		$this->assertTrue( $button->supports['__experimentalBorder']['radius'] ?? false );

		$buttons = $registry->get_registered( 'pwforms/buttons' );
		$this->assertSame( array( 'horizontal', 'vertical' ), $buttons->supports['spacing']['blockGap'] ?? null );

		foreach ( self::ALL_BLOCKS as $block_name ) {
			$example = $registry->get_registered( $block_name )->example;
			$this->assertIsArray( $example, $block_name );
			$this->assertArrayHasKey( 'viewportWidth', $example, $block_name );
		}
	}

	public function test_form_embed_block_metadata_styles_and_render_callback(): void {
		$form_type = WP_Block_Type_Registry::get_instance()->get_registered( 'pwforms/form' );
		$this->assertContains( 'pwforms-frontend', (array) $form_type->style_handles );
		$this->assertContains( 'pwforms-editor', (array) $form_type->editor_style_handles );
		$this->assertContains( 'pwforms-frontend', (array) $form_type->editor_style_handles );
		$this->assertSame( array( 'wide', 'full' ), $form_type->supports['align'] ?? null );

		$attrs = $form_type->get_attributes();
		$this->assertFalse( $attrs['overrideLabelPosition']['default'] );
		$this->assertFalse( $attrs['overrideActions']['default'] );
		$this->assertFalse( $attrs['overrideRedirect']['default'] );

		( new Asset_Loader() )->register_styles();
		$this->assertTrue( wp_style_is( 'pwforms-editor', 'registered' ) );
		$this->assertStringEndsWith( 'build/editor/index.css', (string) wp_styles()->registered['pwforms-editor']->src );

		$form_id  = $this->create_form( '<!-- wp:pwforms/textfield {"label":"Full name"} /-->' );
		$renderer = new Form_Renderer( new Form_Schema_Parser() );
		$html     = ( new Form_Block( $renderer ) )->render_callback( array( 'formId' => $form_id ) );
		$this->assertStringContainsString( 'pwforms-form', $html );
		$this->assertStringContainsString( 'pwforms-field__control', $html );
		$this->assertStringContainsString( 'Full name', $html );

		// Missing form renders non-empty preview fallback and empty string on frontend.
		$this->assertNotSame( '', trim( $renderer->render( 999999, true ) ) );
		$this->assertSame( '', $renderer->render( 999999, false ) );
	}

	private function make_registrar(): Block_Registrar {
		return new Block_Registrar( new Form_Block( new Form_Renderer( new Form_Schema_Parser() ) ) );
	}

	private function context_for( string $post_type ): WP_Block_Editor_Context {
		$post            = self::factory()->post->create_and_get( array( 'post_type' => 'post' ) );
		$post->post_type = $post_type;

		return new WP_Block_Editor_Context( array( 'post' => $post ) );
	}
}
