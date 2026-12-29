<?php
/**
 * Plugin boot, CPT, and core service wiring smoke test.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Blocks\Form_Block;
use PressWOW\Forms\Plugin;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Embed_Settings_Resolver;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Submission_Service;

final class PluginBootIntegrationTest extends Integration_Test_Case {

	public function test_plugin_singleton_and_core_services_resolve(): void {
		$plugin = Plugin::instance();

		$this->assertSame( $plugin, Plugin::instance() );
		$this->assertInstanceOf( Form_Schema_Parser::class, $plugin->get_service( 'schema_parser' ) );
		$this->assertInstanceOf( Form_Renderer::class, $plugin->get_service( 'form_renderer' ) );
		$this->assertInstanceOf( Form_Block::class, $plugin->get_service( 'form_block' ) );
		$this->assertInstanceOf( Embed_Settings_Resolver::class, $plugin->get_service( 'embed_resolver' ) );
		$this->assertInstanceOf( Submission_Service::class, $plugin->get_service( 'submission' ) );
		$this->assertNull( $plugin->get_service( 'nonexistent_service' ) );
	}

	public function test_post_types_and_embed_resolver_are_active_after_boot(): void {
		$this->assertInstanceOf( WP_Post_Type::class, get_post_type_object( Form_Post_Type::POST_TYPE ) );
		$this->assertInstanceOf( WP_Post_Type::class, get_post_type_object( Submission_Post_Type::POST_TYPE ) );

		$resolver = Plugin::instance()->get_service( 'embed_resolver' );
		$this->assertInstanceOf( Embed_Settings_Resolver::class, $resolver );

		$form_id   = $this->create_form( '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->' );
		$effective = $resolver->resolve( $form_id );

		$this->assertIsArray( $effective['actions'] ?? null );
		$this->assertArrayHasKey( 'redirect_url', $effective );
		$this->assertArrayHasKey( 'label_position', $effective );
	}

	public function test_widened_render_callbacks_reject_malformed_inputs_safely(): void {
		$plugin   = Plugin::instance();
		$block    = $plugin->get_service( 'form_block' );
		$renderer = $plugin->get_service( 'form_renderer' );

		$this->assertInstanceOf( Form_Block::class, $block );
		$this->assertInstanceOf( Form_Renderer::class, $renderer );
		$this->assertSame( '', $block->render_callback( 'not-an-array', null, 'not-block' ) );
		$this->assertSame( '', $renderer->decorate_rendered_block( 123, null ) );
	}
}
