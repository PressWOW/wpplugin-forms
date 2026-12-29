<?php
/**
 * PressWOW Multi-Language integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Tests;

use PressWOW\Forms\Integrations\Multi_Language_Integration;
use PressWOW\Forms\Integrations\Multilingual_Facade;
use PressWOW\Forms\Integrations\Multilingual_Provider;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Form_Query_Service;

/**
 * @runClassInSeparateProcess
 * @preserveGlobalState disabled
 */
final class MultiLanguageIntegrationTest extends \Integration_Test_Case {
	private Multi_Language_Integration $integration;

	public static function set_up_before_class(): void {
		require_once dirname( __DIR__ ) . '/fixtures/pwmlang-functions.php';
		parent::set_up_before_class();
	}

	public function set_up(): void {
		parent::set_up();
		$GLOBALS['pwforms_pwmlang_current']                    = '';
		$GLOBALS['pwforms_pwmlang_languages']                  = array();
		$GLOBALS['pwforms_pwmlang_translations']               = array();
		$GLOBALS['pwforms_pwmlang_authoritative_translations'] = array();
		$GLOBALS['pwforms_pwmlang_modes']                      = array( Form_Post_Type::POST_TYPE => 'linked' );
		$this->integration                                     = new Multi_Language_Integration();
	}

	public function test_declares_forms_eligible_and_registers_current_settings_fields(): void {
		$this->assertSame( array( Form_Post_Type::POST_TYPE ), $this->integration->register_supported_post_type( array(), true ) );
		$this->assertSame( array(), $this->integration->register_supported_post_type( array(), false ) );

		$fields = $this->integration->register_post_fields( array(), Form_Post_Type::POST_TYPE );
		$this->assertSame( array( 'pwforms.redirect_url', 'pwforms.label_position', 'pwforms.actions' ), array_keys( $fields ) );
		$this->assertSame( 'post_meta', $fields['pwforms.actions']['storage'] );
		$this->assertSame( Meta_Keys::ACTIONS, $fields['pwforms.actions']['meta_key'] );
		$this->assertTrue( $fields['pwforms.actions']['copy'] );
		$this->assertTrue( $fields['pwforms.actions']['link'] );
		$this->assertSame(
			array( 'existing' => array( 'key' => 'existing' ) ),
			$this->integration->register_post_fields( array( 'existing' => array( 'key' => 'existing' ) ), 'post' )
		);
	}

	public function test_linked_mode_resolution_picker_deduplication_and_deleted_target_filtering(): void {
		$english = $this->create_form( '', array(), array( 'post_title' => 'English' ) );
		$german  = $this->create_form( '', array(), array( 'post_title' => 'German' ) );
		$page    = (int) self::factory()->post->create();

		$GLOBALS['pwforms_pwmlang_languages'] = array( $english => 'en', $german => 'de', $page => 'de' );
		$GLOBALS['pwforms_pwmlang_current']   = 'en';
		$this->integration->translation_created( 'post', $english, $german, 'de', '' );

		$this->assertSame( $german, $this->integration->resolve_form_id( $english, $page ) );
		$this->assertSame( $english, $this->integration->resolve_form_id( $german ) );
		$this->assertSame( array( $english, $german ), $this->integration->get_form_translation_ids( $english ) );
		$this->assertSame( 'de', $this->integration->add_language_query_arg( array(), $page )['language'] );

		$GLOBALS['pwforms_pwmlang_current'] = 'de';
		$forms                              = ( new Form_Query_Service( $this->integration ) )->get_published_forms( $page );
		$this->assertCount( 1, $forms );
		$this->assertSame( $english, $forms[0]['id'] );
		$this->assertSame( array( $english, $german ), $forms[0]['translationIds'] );

		wp_delete_post( $german, true );
		$this->assertSame( array( $english ), $this->integration->get_form_translation_ids( $english ) );
	}

	public function test_integrated_mode_ignores_stale_map_and_scopes_projected_content(): void {
		$content  = '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"[en]English name[/en][de]Deutscher Name[/de]"} /-->';
		$expected = '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Deutscher Name"} /-->';
		$form     = $this->create_form( $content );
		$other    = $this->create_form( '[de]Andere[/de]' );
		update_post_meta( $form, Multi_Language_Integration::LANGUAGE_MAP_META, array( 'de' => $other, 'en' => $form ) );
		$GLOBALS['pwforms_pwmlang_languages']                         = array( $form => 'en', $other => 'de' );
		$GLOBALS['pwforms_pwmlang_current']                           = 'de';
		$GLOBALS['pwforms_pwmlang_modes'][ Form_Post_Type::POST_TYPE ] = 'integrated';

		$this->track_filter( 'pwmlang_can_read_projected_post_content', array( $this->integration, 'can_read_projected_form_content' ), 10, 4 );

		$this->assertSame( $form, $this->integration->resolve_form_id( $form ) );
		$this->assertSame( array(), $this->integration->get_form_translation_ids( $form ) );
		$this->assertSame( $expected, $this->integration->get_form_content( $form ) );
		$this->assertSame( '', pwmlang_get_projected_post_content( $other ) );
	}

	public function test_translation_creation_leaves_meta_copy_to_provider_and_builds_anonymous_map(): void {
		$source = $this->create_form( '', array( Meta_Keys::REDIRECT_URL => 'https://example.com/done' ) );
		$target = $this->create_form( '' );
		$GLOBALS['pwforms_pwmlang_languages'] = array( $source => 'en', $target => 'de' );
		$GLOBALS['pwforms_pwmlang_current']   = 'en';

		$this->integration->translation_created( 'post', $source, $target, 'de', '' );

		$this->assertFalse( metadata_exists( 'post', $target, Meta_Keys::REDIRECT_URL ) );
		$this->assertSame( array( 'de' => $target, 'en' => $source ), get_post_meta( $source, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( $source, $this->integration->resolve_form_id( $target, 0 ) );
	}

	public function test_facade_selects_multi_language_and_defers_until_selection_hook(): void {
		$available = false;
		$provider  = new class() implements Multilingual_Provider {
			public bool $registered = false;
			public function register_hooks(): void { $this->registered = true; }
			public function resolve_form_id( int $form_id, int $context_post_id = 0 ): int { return $form_id; }
			public function get_form_translation_ids( int $form_id ): array { return array(); }
			public function get_form_content( int $form_id ): string { return (string) get_post_field( 'post_content', $form_id, 'raw' ); }
			public function add_language_query_arg( array $query_args, int $context_post_id = 0 ): array { return $query_args; }
		};
		$facade    = new Multilingual_Facade(
			multi_language_available: static function () use ( &$available ): bool { return $available; },
			multi_language_factory: static fn(): Multilingual_Provider => $provider,
			selection_hook: 'pwforms_test_multilingual_ready'
		);

		$facade->register_hooks();
		$this->assertFalse( $provider->registered );
		$available = true;
		do_action( 'pwforms_test_multilingual_ready' );
		$this->assertTrue( $provider->registered );
		remove_action( 'pwforms_test_multilingual_ready', array( $facade, 'register_selected_hooks' ), PHP_INT_MAX );

		// Default facade selects Multi_Language_Integration when pwmlang is active.
		$GLOBALS['pwforms_pwmlang_current'] = 'de';
		$default_facade                     = new Multilingual_Facade();
		$this->assertSame( array( 'language' => 'de' ), $default_facade->add_language_query_arg( array(), 0 ) );
	}

	public function test_admin_read_repair_clears_stale_members_and_preserves_unrelated_or_inactive_groups(): void {
		$english       = $this->create_form( '' );
		$german        = $this->create_form( '' );
		$italian       = $this->create_form( '' );
		$stale         = $this->create_form( '' );
		$stale_sibling = $this->create_form( '' );
		$real_map      = array( 'de' => $german, 'en' => $english );
		$stale_map     = array( 'es' => $stale, 'pt' => $stale_sibling );

		$GLOBALS['pwforms_pwmlang_languages']    = array( $english => 'en', $german => 'de', $italian => 'it', $stale => 'es', $stale_sibling => 'pt' );
		$GLOBALS['pwforms_pwmlang_translations'] = array( $english => $real_map, $german => $real_map );
		$GLOBALS['pwforms_pwmlang_authoritative_translations'][ $english ] = $real_map;

		// Stale member from another self-consistent group keeps its own cache; poisoned inactive member is evicted.
		update_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, array( 'de' => $german, 'en' => $english, 'es' => $stale, 'it' => $italian ) );
		update_post_meta( $italian, Multi_Language_Integration::LANGUAGE_MAP_META, array( 'de' => $german, 'en' => $english, 'it' => $italian ) );
		update_post_meta( $stale, Multi_Language_Integration::LANGUAGE_MAP_META, $stale_map );
		update_post_meta( $stale_sibling, Multi_Language_Integration::LANGUAGE_MAP_META, $stale_map );

		$this->as_user( $this->create_user_with_role( 'administrator' ) );
		$this->assertSame( array( $english, $german ), $this->integration->get_form_translation_ids( $english ) );
		$this->assertSame( $real_map, get_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( $real_map, get_post_meta( $german, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( '', get_post_meta( $italian, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( $stale_map, get_post_meta( $stale, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );

		// Anonymous visitor cannot resolve the evicted inactive member.
		$GLOBALS['pwforms_pwmlang_current'] = 'it';
		$this->as_user( 0 );
		$this->assertSame( $english, $this->integration->resolve_form_id( $english ) );

		// Legitimate inactive member present in authoritative map is preserved.
		$complete = array( 'de' => $german, 'en' => $english, 'it' => $italian );
		$GLOBALS['pwforms_pwmlang_authoritative_translations'] = array( $english => $complete, $italian => $complete );
		foreach ( array( $english, $german, $italian ) as $id ) {
			update_post_meta( $id, Multi_Language_Integration::LANGUAGE_MAP_META, $complete );
		}
		$this->as_user( $this->create_user_with_role( 'administrator' ) );
		$this->assertSame( array( $english, $german ), $this->integration->get_form_translation_ids( $english ) );
		$this->assertSame( $complete, get_post_meta( $italian, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
	}

	public function test_lifecycle_mutations_repair_and_postpone_safely(): void {
		$english = $this->create_form( '' );
		$german  = $this->create_form( '' );
		$removed = $this->create_form( '' );
		$stale   = $this->create_form( '' );
		$real    = array( 'de' => $german, 'en' => $english );
		$cached  = array( 'de' => $german, 'en' => $english, 'fr' => $stale );

		$GLOBALS['pwforms_pwmlang_languages']                  = array( $english => 'en', $german => 'de', $removed => 'it', $stale => 'fr' );
		$GLOBALS['pwforms_pwmlang_translations']               = array( $english => $real, $german => $real );
		$GLOBALS['pwforms_pwmlang_authoritative_translations'] = array( $english => $real, $german => $real );
		$this->as_user( $this->create_user_with_role( 'administrator' ) );

		foreach ( array( $english, $german, $stale ) as $id ) {
			update_post_meta( $id, Multi_Language_Integration::LANGUAGE_MAP_META, $cached );
		}
		$this->integration->translation_linked( 'post', 'group:a8f4', $english, 'en', '' );
		$this->assertSame( $real, get_post_meta( $german, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( '', get_post_meta( $stale, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );

		// Unlink selects strongest remaining exact group.
		foreach ( array( $english, $german, $removed ) as $id ) {
			update_post_meta( $id, Multi_Language_Integration::LANGUAGE_MAP_META, array( 'de' => $german, 'en' => $english, 'fr' => $stale, 'it' => $removed ) );
		}
		$this->integration->translation_unlinked( 'post', 'group:a8f4', $removed, 'it', '' );
		$this->assertSame( $real, get_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( '', get_post_meta( $removed, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );

		// Tied exact groups postpone repair without clobbering separate caches.
		$GLOBALS['pwforms_pwmlang_authoritative_translations'] = array(
			$english => array( 'en' => $english ),
			$german  => array( 'de' => $german ),
		);
		update_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, array( 'en' => $english ) );
		update_post_meta( $german, Multi_Language_Integration::LANGUAGE_MAP_META, array( 'de' => $german ) );
		update_post_meta( $removed, Multi_Language_Integration::LANGUAGE_MAP_META, array( 'de' => $german, 'en' => $english, 'it' => $removed ) );
		$this->integration->translation_unlinked( 'post', 'group:tie', $removed, 'it', '' );
		$this->assertSame( array( 'en' => $english ), get_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( array( 'de' => $german ), get_post_meta( $german, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );

		// Empty exact map postpones destructive repair.
		$GLOBALS['pwforms_pwmlang_authoritative_translations'] = array();
		update_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, $cached );
		$this->integration->translation_linked( 'post', 'group:empty', $english, 'en', '' );
		$this->assertSame( $cached, get_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
	}

	public function test_limited_author_reads_public_membership_without_mutating_cache_and_language_changes_rebuild(): void {
		$author   = $this->create_user_with_role( 'author' );
		$english  = $this->create_form( '', array(), array( 'post_author' => $author ) );
		$german   = $this->create_form( '' );
		$complete = array( 'de' => $german, 'en' => $english );

		$GLOBALS['pwforms_pwmlang_languages']    = array( $english => 'en', $german => 'de' );
		$GLOBALS['pwforms_pwmlang_translations'] = array( $english => array( 'en' => $english ) );
		$GLOBALS['pwforms_pwmlang_current']      = 'de';
		update_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, $complete );
		update_post_meta( $german, Multi_Language_Integration::LANGUAGE_MAP_META, $complete );

		$this->as_user( $author );
		$this->assertSame( array( $english ), $this->integration->get_form_translation_ids( $english ) );
		$this->assertSame( $complete, get_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );

		// Non-admin lifecycle rebuild propagates language change and unlink cleanly.
		$GLOBALS['pwforms_pwmlang_languages'][ $german ] = 'fr';
		$this->integration->language_changed( 'post', $german, 'de', 'fr', '' );
		$this->assertSame( array( 'en' => $english, 'fr' => $german ), get_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
	}
}
