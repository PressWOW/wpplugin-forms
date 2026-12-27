<?php
/** Polylang integration tests. */

declare( strict_types=1 );

namespace PressWOW\Forms\Tests;

use PressWOW\Forms\Blocks\Form_Block;
use PressWOW\Forms\Integrations\Polylang_Integration;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Form_Query_Service;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Schema_Parser;

final class PolylangIntegrationTest extends \WP_UnitTestCase {
	private Polylang_Integration $integration;

	public static function set_up_before_class(): void {
		require_once dirname( __DIR__ ) . '/fixtures/polylang-functions.php';
		parent::set_up_before_class();
	}

	public function set_up(): void {
		parent::set_up();
		$GLOBALS['pwforms_pll_translations'] = array();
		$GLOBALS['pwforms_pll_languages']    = array();
		$GLOBALS['pwforms_pll_current']      = '';
		$this->integration                   = new Polylang_Integration();
	}

	public function test_registers_private_forms_and_hides_setting(): void {
		$this->assertSame( array( Form_Post_Type::POST_TYPE => Form_Post_Type::POST_TYPE ), $this->integration->register_translatable_post_type( array(), false ) );
		$this->assertSame( array(), $this->integration->register_translatable_post_type( array( Form_Post_Type::POST_TYPE => Form_Post_Type::POST_TYPE ), true ) );
	}

	public function test_resolves_only_published_translation_for_context_language(): void {
		$english                                   = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$german                                    = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$page                                      = self::factory()->post->create();
		$GLOBALS['pwforms_pll_languages'][ $page ] = 'de';
		$GLOBALS['pwforms_pll_translations'][ $english ] = array(
			'en' => $english,
			'de' => $german,
		);

		$this->assertSame( $german, $this->integration->resolve_form_id( $english, $page ) );
		wp_update_post(
			array(
				'ID'          => $german,
				'post_status' => 'draft',
			)
		);
		$this->assertSame( $english, $this->integration->resolve_form_id( $english, $page ) );
	}

	public function test_uses_current_language_without_context_and_falls_back_when_missing(): void {
		$english                        = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$german                         = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$GLOBALS['pwforms_pll_current'] = 'de';
		$GLOBALS['pwforms_pll_translations'][ $english ] = array( 'de' => $german );
		$this->assertSame( $german, $this->integration->resolve_form_id( $english ) );
		$GLOBALS['pwforms_pll_current'] = 'fr';
		$this->assertSame( $english, $this->integration->resolve_form_id( $english ) );
	}

	public function test_embed_uses_the_resolved_translation_title_as_its_accessible_name(): void {
		$english = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Contact',
				'post_content' => '<!-- wp:pwforms/textfield {"label":"Name"} /-->',
			)
		);
		$german  = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Kontakt',
				'post_content' => '<!-- wp:pwforms/textfield {"label":"Name"} /-->',
			)
		);
		$GLOBALS['pwforms_pll_current']                 = 'de';
		$GLOBALS['pwforms_pll_translations'][ $english ] = array(
			'en' => $english,
			'de' => $german,
		);

		$parser = new Form_Schema_Parser( null, null, $this->integration );
		$block  = new Form_Block(
			new Form_Renderer( $parser ),
			null,
			$this->integration
		);

		$html = $block->render_callback( array( 'formId' => $english ) );

		$this->assertStringContainsString( 'data-form-id="' . (string) $german . '"', $html );
		$this->assertStringContainsString( 'aria-label="Kontakt"', $html );
		$this->assertStringNotContainsString( 'aria-label="Contact"', $html );
	}

	public function test_copies_form_meta_once_and_accepts_compatibility_arguments(): void {
		$form = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE ) );
		$copy = $this->integration->copy_form_metas( array(), false, $form );
		$this->assertContains( Meta_Keys::ACTIONS, $copy );
		$this->assertContains( Meta_Keys::REDIRECT_URL, $copy );
		$this->assertSame( array( 'existing' ), $this->integration->copy_form_metas( array( 'existing' ), true, $form ) );
		$this->assertSame( array(), $this->integration->copy_form_metas( array(), false ) );
	}

	public function test_picker_deduplicates_a_translation_group(): void {
		$english = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'English form',
			)
		);
		$german  = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'German form',
			)
		);
		$GLOBALS['pwforms_pll_translations'][ $english ] = array(
			'en' => $english,
			'de' => $german,
		);
		$GLOBALS['pwforms_pll_translations'][ $german ]  = array(
			'en' => $english,
			'de' => $german,
		);

		$forms = ( new Form_Query_Service( $this->integration ) )->get_published_forms();

		$this->assertCount( 1, $forms );
		$this->assertSame( array( $english, $german ), $forms[0]['translationIds'] );
	}
}
