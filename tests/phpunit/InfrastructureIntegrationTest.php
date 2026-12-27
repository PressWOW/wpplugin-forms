<?php
/**
 * Infrastructure integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Admin\Editor_Assets;
use PressWOW\Forms\Admin\Meta_Registrar;
use PressWOW\Forms\Blocks\Block_Registrar;
use PressWOW\Forms\Blocks\Field_Block_Renderer;
use PressWOW\Forms\Blocks\Form_Block;
use PressWOW\Forms\Frontend\Asset_Loader;
use PressWOW\Forms\Plugin;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\REST\Form_Controller;
use PressWOW\Forms\REST\Submission_Controller;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Form_Query_Service;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Submission_Service;

final class InfrastructureIntegrationTest extends WP_UnitTestCase {

	public function tear_down(): void {
		wp_dequeue_script( 'pwforms-editor-config' );
		wp_deregister_script( 'pwforms-editor-config' );
		wp_dequeue_script( 'pwforms-editor' );
		wp_deregister_script( 'pwforms-editor' );
		wp_dequeue_style( 'pwforms-editor' );
		wp_deregister_style( 'pwforms-editor' );

		parent::tear_down();
	}

	public function test_post_type_classes_register_expected_objects(): void {
		Form_Post_Type::register_post_type();
		Submission_Post_Type::register_post_type();

		$form_type       = get_post_type_object( Form_Post_Type::POST_TYPE );
		$submission_type = get_post_type_object( Submission_Post_Type::POST_TYPE );

		$this->assertInstanceOf( WP_Post_Type::class, $form_type );
		$this->assertInstanceOf( WP_Post_Type::class, $submission_type );
		$this->assertSame( 'pwforms_form', $form_type->rest_base );
		$this->assertSame( 'edit.php?post_type=pwforms_form', $submission_type->show_in_menu );
	}

	public function test_form_post_type_starts_with_contact_form_template(): void {
		Form_Post_Type::register_post_type();

		$form_type = get_post_type_object( Form_Post_Type::POST_TYPE );

		$this->assertInstanceOf( WP_Post_Type::class, $form_type );
		$this->assertFalse( $form_type->template_lock );
		$this->assertSame( Form_Post_Type::get_default_template(), $form_type->template );

		// New forms start as a single-page form: one pwforms/page wraps an H2
		// heading (the visible page title), the starter fields, an empty paragraph
		// (an "add a control here" insertion point), then the submit button.
		$this->assertSame( array( 'pwforms/page' ), array_column( $form_type->template, 0 ) );
		$this->assertSame( 0, $form_type->template[0][1]['pageIndex'] );

		$page_inner = $form_type->template[0][2];
		$this->assertSame(
			array(
				'core/heading',
				'pwforms/textfield',
				'pwforms/textfield',
				'pwforms/textfield',
				'pwforms/textfield',
				'pwforms/textarea',
				'core/paragraph',
				'pwforms/buttons',
			),
			array_column( $page_inner, 0 )
		);
		$this->assertSame( 2, $page_inner[0][1]['level'] );
		foreach ( array( 1, 2, 3, 4, 5 ) as $field_index ) {
			$this->assertArrayNotHasKey( 'fieldKey', $page_inner[ $field_index ][1] );
		}
		$this->assertSame( 'email', $page_inner[3][1]['inputType'] );
		$this->assertSame( 'tel', $page_inner[4][1]['inputType'] );
		$this->assertSame( 'pwforms/button', $page_inner[7][2][0][0] );
		$this->assertSame( 'submit', $page_inner[7][2][0][1]['action'] );
	}

	public function test_block_registrar_adds_category_and_registers_blocks(): void {
		$this->unregister_presswow_form_blocks();

		$registrar = new Block_Registrar(
			new Form_Block( new Form_Renderer( new Form_Schema_Parser() ) ),
			new Field_Block_Renderer()
		);

		$categories = $registrar->register_block_category(
			array(
				array(
					'slug'  => 'text',
					'title' => 'Text',
				),
			)
		);
		$this->assertSame( 'pwforms', $categories[0]['slug'] );

		$registrar->register_blocks();

		$this->assertTrue( WP_Block_Type_Registry::get_instance()->is_registered( 'pwforms/form' ) );
		$this->assertTrue( WP_Block_Type_Registry::get_instance()->is_registered( 'pwforms/textfield' ) );
		$this->assertTrue( WP_Block_Type_Registry::get_instance()->is_registered( 'pwforms/radio-buttons' ) );
		$this->assertTrue( WP_Block_Type_Registry::get_instance()->is_registered( 'pwforms/dropdown' ) );
		$this->assertTrue( WP_Block_Type_Registry::get_instance()->is_registered( 'pwforms/buttons' ) );
		$this->assertTrue( WP_Block_Type_Registry::get_instance()->is_registered( 'pwforms/button' ) );
	}

	public function test_block_registrar_removes_form_embed_block_from_form_editor(): void {
		Form_Post_Type::register_post_type();

		$this->unregister_presswow_form_blocks();

		$registrar = new Block_Registrar(
			new Form_Block( new Form_Renderer( new Form_Schema_Parser() ) ),
			new Field_Block_Renderer()
		);
		$registrar->register_blocks();

		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'draft',
			)
		);
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => 'post',
				'post_status' => 'draft',
			)
		);

		$form_context = new WP_Block_Editor_Context( array( 'post' => get_post( $form_id ) ) );
		$post_context = new WP_Block_Editor_Context( array( 'post' => get_post( $post_id ) ) );

		$allowed_blocks = $registrar->scope_form_blocks_to_form_editor(
			array( 'core/paragraph', 'pwforms/form', 'pwforms/textfield' ),
			$form_context
		);

		// In the form editor the embed block is dropped, fields kept.
		$this->assertSame( array( 'core/paragraph', 'pwforms/textfield' ), $allowed_blocks );
		$this->assertFalse( in_array( 'pwforms/form', $registrar->scope_form_blocks_to_form_editor( true, $form_context ), true ) );
		$this->assertTrue( in_array( 'pwforms/textfield', $registrar->scope_form_blocks_to_form_editor( true, $form_context ), true ) );

		// On a normal post the field blocks are removed but the embed stays.
		$post_allowed = $registrar->scope_form_blocks_to_form_editor( true, $post_context );
		$this->assertIsArray( $post_allowed );
		$this->assertContains( 'pwforms/form', $post_allowed );
		$this->assertNotContains( 'pwforms/textfield', $post_allowed );
		$this->assertNotContains( 'pwforms/buttons', $post_allowed );

		$this->assertFalse( $registrar->scope_form_blocks_to_form_editor( false, $form_context ) );
	}

	public function test_service_hook_registration_methods_attach_expected_callbacks(): void {
		$form_post_type        = new Form_Post_Type();
		$submission_post_type  = new Submission_Post_Type();
		$meta_registrar        = new Meta_Registrar();
		$block_registrar       = new Block_Registrar(
			new Form_Block( new Form_Renderer( new Form_Schema_Parser() ) ),
			new Field_Block_Renderer()
		);
		$form_controller       = new Form_Controller( new Form_Query_Service() );
		$submission            = new Submission_Service( new Form_Schema_Parser(), new Email_Service() );
		$submission_controller = new Submission_Controller( $submission );
		$editor_assets         = new Editor_Assets();
		$asset_loader          = new Asset_Loader();

		$form_post_type->register_hooks();
		$submission_post_type->register_hooks();
		$meta_registrar->register_hooks();
		$block_registrar->register_hooks();
		$form_controller->register_hooks();
		$submission_controller->register_hooks();
		$editor_assets->register_hooks();
		$asset_loader->register_hooks();

		$this->assertNotFalse( has_action( 'init', array( Form_Post_Type::class, 'register_post_type' ) ) );
		$this->assertNotFalse( has_action( 'init', array( Submission_Post_Type::class, 'register_post_type' ) ) );
		$this->assertNotFalse( has_action( 'init', array( $meta_registrar, 'register_meta' ) ) );
		$this->assertNotFalse( has_action( 'init', array( $block_registrar, 'register_blocks' ) ) );
		$this->assertNotFalse( has_filter( 'allowed_block_types_all', array( $block_registrar, 'scope_form_blocks_to_form_editor' ) ) );
		$this->assertNotFalse( has_action( 'rest_api_init', array( $form_controller, 'register_routes' ) ) );
		$this->assertNotFalse( has_action( 'rest_api_init', array( $submission_controller, 'register_routes' ) ) );
		$this->assertNotFalse( has_action( 'enqueue_block_editor_assets', array( $editor_assets, 'enqueue' ) ) );
	}

	public function test_editor_assets_enqueue_config_script_and_built_assets(): void {
		( new Editor_Assets() )->enqueue();

		$this->assertTrue( wp_script_is( 'pwforms-editor-config', 'enqueued' ) );
		$this->assertTrue( wp_script_is( 'pwforms-editor', 'enqueued' ) );
		$this->assertSame( 'defer', wp_scripts()->get_data( 'pwforms-editor', 'strategy' ) );
	}

	public function test_meta_registrar_registers_label_position_with_default(): void {
		Form_Post_Type::register_post_type();

		$registrar = new Meta_Registrar();
		$registrar->register_meta();

		$registered = get_registered_meta_keys( 'post', Form_Post_Type::POST_TYPE );
		$this->assertArrayHasKey( '_pwforms_label_position', $registered );
		$this->assertSame( 'left', $registered['_pwforms_label_position']['default'] );
		$this->assertSame( 'left', $registrar->sanitize_label_position( 'invalid' ) );
		$this->assertSame( 'inside', $registrar->sanitize_label_position( 'inside' ) );
	}

	public function test_form_block_delegates_to_form_renderer(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Embedded Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			)
		);

		$html = ( new Form_Block( new Form_Renderer( new Form_Schema_Parser() ) ) )->render_callback(
			array( 'formId' => $form_id )
		);

		$this->assertStringContainsString( 'data-form-id="' . (string) $form_id . '"', $html );
		$this->assertStringContainsString( 'name="name"', $html );
	}

	public function test_plugin_container_exposes_core_services_after_bootstrap(): void {
		$plugin = Plugin::instance();

		$this->assertInstanceOf( Form_Schema_Parser::class, $plugin->get_service( 'schema_parser' ) );
		$this->assertInstanceOf( Form_Renderer::class, $plugin->get_service( 'form_renderer' ) );
		$this->assertNull( $plugin->get_service( 'missing' ) );
	}

	private function unregister_presswow_form_blocks(): void {
		foreach ( array_keys( WP_Block_Type_Registry::get_instance()->get_all_registered() ) as $block_name ) {
			if ( 0 === strpos( $block_name, 'pwforms/' ) ) {
				unregister_block_type( $block_name );
			}
		}
	}
}
