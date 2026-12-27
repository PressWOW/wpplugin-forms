<?php
/** PressWOW Multi-Language integration tests. */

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
final class MultiLanguageIntegrationTest extends \WP_UnitTestCase {
	private Multi_Language_Integration $integration;

	public static function set_up_before_class(): void {
		require_once dirname( __DIR__ ) . '/fixtures/pwmlang-functions.php';
		require_once dirname( __DIR__ ) . '/fixtures/polylang-functions.php';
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

	public function test_declares_forms_eligible_without_forcing_a_mode(): void {
		$this->assertSame(
			array( Form_Post_Type::POST_TYPE ),
			$this->integration->register_supported_post_type( array(), true )
		);
		$this->assertSame( array(), $this->integration->register_supported_post_type( array(), false ) );
	}

	public function test_registers_form_settings_for_copy_and_linked_sync(): void {
		$fields = $this->integration->register_post_fields( array(), Form_Post_Type::POST_TYPE );

		$this->assertArrayHasKey( 'pwforms.actions', $fields );
		$this->assertSame( 'pwforms.actions', $fields['pwforms.actions']['key'] );
		$this->assertSame( 'post_meta', $fields['pwforms.actions']['storage'] );
		$this->assertSame( Meta_Keys::ACTIONS, $fields['pwforms.actions']['meta_key'] );
		$this->assertTrue( $fields['pwforms.actions']['copy'] );
		$this->assertTrue( $fields['pwforms.actions']['link'] );
		$this->assertCount( 7, $fields );
		$this->assertSame( array( 'existing' => array( 'key' => 'existing' ) ), $this->integration->register_post_fields( array( 'existing' => array( 'key' => 'existing' ) ), 'post' ) );
	}

	public function test_linked_mode_resolves_from_host_then_current_language_and_returns_ids(): void {
		$english = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$german  = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$page    = self::factory()->post->create();

		$GLOBALS['pwforms_pwmlang_languages'] = array( $english => 'en', $german => 'de', $page => 'de' );
		$GLOBALS['pwforms_pwmlang_current']   = 'en';
		$this->integration->translation_created( 'post', $english, $german, 'de', '' );

		$this->assertSame( $german, $this->integration->resolve_form_id( $english, $page ) );
		$this->assertSame( $english, $this->integration->resolve_form_id( $german ) );
		$this->assertSame( array( $english, $german ), $this->integration->get_form_translation_ids( $english ) );
		$this->assertSame( 'de', $this->integration->add_language_query_arg( array(), $page )['language'] );
	}

	public function test_integrated_mode_ignores_a_stale_map_and_has_no_translation_ids(): void {
		$form = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$fake = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		update_post_meta( $form, Multi_Language_Integration::LANGUAGE_MAP_META, array( 'de' => $fake, 'en' => $form ) );
		$GLOBALS['pwforms_pwmlang_languages'] = array( $form => 'en', $fake => 'de' );
		$GLOBALS['pwforms_pwmlang_current']   = 'de';
		$GLOBALS['pwforms_pwmlang_modes'][ Form_Post_Type::POST_TYPE ] = 'integrated';

		$this->assertSame( $form, $this->integration->resolve_form_id( $form ) );
		$this->assertSame( array(), $this->integration->get_form_translation_ids( $form ) );
	}

	public function test_integrated_content_projection_is_narrowly_scoped_to_the_requested_published_form(): void {
		$content  = '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"[en]English name[/en][de]Deutscher Name[/de]"} /-->';
		$expected = '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Deutscher Name"} /-->';
		$form = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => $content,
			)
		);
		$other = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish', 'post_content' => '[de]Andere[/de]' ) );
		$GLOBALS['pwforms_pwmlang_current'] = 'de';
		$GLOBALS['pwforms_pwmlang_modes'][ Form_Post_Type::POST_TYPE ] = 'integrated';
		$this->integration->register_hooks();

		$projected = $this->integration->get_form_content( $form );
		$this->assertSame( $expected, $projected );
		$blocks = parse_blocks( $projected );
		$this->assertSame( 'Deutscher Name', $blocks[0]['attrs']['label'] );
		$this->assertSame( '', pwmlang_get_projected_post_content( $other ) );

		remove_filter( 'pwmlang_can_read_projected_post_content', array( $this->integration, 'can_read_projected_form_content' ), 10 );
	}

	public function test_translation_creation_leaves_copy_to_provider_and_builds_anonymous_map(): void {
		$source = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE ) );
		$target = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		update_post_meta( $source, Meta_Keys::REDIRECT_URL, 'https://example.com/done' );
		update_post_meta( $source, Meta_Keys::ACTIONS, array( array( 'type' => 'email' ) ) );
		$GLOBALS['pwforms_pwmlang_languages'] = array( $source => 'en', $target => 'de' );
		$GLOBALS['pwforms_pwmlang_current']   = 'en';

		$this->integration->translation_created( 'post', $source, $target, 'de', '' );

		$this->assertFalse( metadata_exists( 'post', $target, Meta_Keys::REDIRECT_URL ) );
		$this->assertFalse( metadata_exists( 'post', $target, Meta_Keys::ACTIONS ) );
		$this->assertSame( array( 'de' => $target, 'en' => $source ), get_post_meta( $source, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( $source, $this->integration->resolve_form_id( $target, 0 ) );
	}

	public function test_linked_translation_ids_exclude_deleted_cached_forms(): void {
		$source = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE ) );
		$target = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE ) );
		$GLOBALS['pwforms_pwmlang_languages'] = array( $source => 'en', $target => 'de' );
		$this->integration->translation_created( 'post', $source, $target, 'de', '' );
		wp_delete_post( $target, true );

		$this->assertSame( array( $source ), $this->integration->get_form_translation_ids( $source ) );
	}

	public function test_picker_deduplicates_linked_group(): void {
		$english = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish', 'post_title' => 'English' ) );
		$german  = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish', 'post_title' => 'German' ) );
		$page    = self::factory()->post->create();
		$GLOBALS['pwforms_pwmlang_languages'] = array( $english => 'en', $german => 'de', $page => 'de' );
		$GLOBALS['pwforms_pwmlang_current']   = 'de';
		$this->integration->translation_created( 'post', $english, $german, 'de', '' );

		$forms = ( new Form_Query_Service( $this->integration ) )->get_published_forms( $page );

		$this->assertCount( 1, $forms );
		$this->assertSame( $english, $forms[0]['id'] );
		$this->assertSame( array( $english, $german ), $forms[0]['translationIds'] );
	}

	public function test_facade_prefers_multi_language_and_does_not_register_polylang_hooks(): void {
		$facade = new Multilingual_Facade();
		$facade->register_hooks();

		$this->assertNotFalse( has_filter( 'pwmlang_supported_post_types' ) );
		$this->assertFalse( has_filter( 'pll_get_post_types' ) );

		$property = new \ReflectionProperty( $facade, 'provider' );
		$provider = $property->getValue( $facade );
		remove_filter( 'pwmlang_supported_post_types', array( $provider, 'register_supported_post_type' ), 10 );
		remove_filter( 'pwmlang_post_fields', array( $provider, 'register_post_fields' ), 10 );
		remove_filter( 'pwmlang_can_read_projected_post_content', array( $provider, 'can_read_projected_form_content' ), 10 );
		remove_action( 'pwmlang_translation_created', array( $provider, 'translation_created' ), 10 );
		remove_action( 'pwmlang_translation_linked', array( $provider, 'translation_linked' ), 10 );
		remove_action( 'pwmlang_translation_unlinked', array( $provider, 'translation_unlinked' ), 10 );
		remove_action( 'pwmlang_language_changed', array( $provider, 'language_changed' ), 10 );
	}

	public function test_facade_defers_selection_until_provider_functions_are_loaded(): void {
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
	}

	public function test_authorized_picker_hydrates_a_pre_existing_linked_group(): void {
		$english = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$german  = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$stale   = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$GLOBALS['pwforms_pwmlang_languages'] = array( $english => 'en', $german => 'de', $stale => 'fr' );
		$GLOBALS['pwforms_pwmlang_translations'] = array(
			$english => array( 'en' => $english, 'de' => $german ),
			$german  => array( 'en' => $english, 'de' => $german ),
		);
		$GLOBALS['pwforms_pwmlang_authoritative_translations'][ $english ] = array( 'de' => $german, 'en' => $english );
		update_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, array( 'de' => $stale, 'en' => $english, 'fr' => $stale ) );
		update_post_meta( $stale, Multi_Language_Integration::LANGUAGE_MAP_META, array( 'de' => $stale, 'en' => $english, 'fr' => $stale ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( array( $english, $german ), $this->integration->get_form_translation_ids( $english ) );
		$this->assertSame( array( 'de' => $german, 'en' => $english ), get_post_meta( $german, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( array( 'de' => $german, 'en' => $english ), get_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( '', get_post_meta( $stale, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
	}

	public function test_admin_read_repair_preserves_self_consistent_unrelated_former_group_cache(): void {
		$english       = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$german        = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$stale         = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$stale_sibling = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$real_map      = array( 'de' => $german, 'en' => $english );
		$stale_map     = array( 'it' => $stale, 'pt' => $stale_sibling );
		$GLOBALS['pwforms_pwmlang_languages'] = array( $english => 'en', $german => 'de', $stale => 'it', $stale_sibling => 'pt' );
		$GLOBALS['pwforms_pwmlang_translations'][ $english ] = $real_map;
		$GLOBALS['pwforms_pwmlang_authoritative_translations'][ $english ] = $real_map;
		update_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, array( 'de' => $german, 'en' => $english, 'it' => $stale ) );
		update_post_meta( $stale, Multi_Language_Integration::LANGUAGE_MAP_META, $stale_map );
		update_post_meta( $stale_sibling, Multi_Language_Integration::LANGUAGE_MAP_META, $stale_map );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( array( $english, $german ), $this->integration->get_form_translation_ids( $english ) );
		$this->assertSame( $real_map, get_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( $real_map, get_post_meta( $german, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( $stale_map, get_post_meta( $stale, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( $stale_map, get_post_meta( $stale_sibling, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
	}

	public function test_admin_lifecycle_rebuild_removes_active_stale_other_group_members(): void {
		$english = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE ) );
		$german  = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE ) );
		$stale   = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE ) );
		$public  = array( 'de' => $german, 'en' => $english );
		$cached  = array( 'de' => $german, 'en' => $english, 'fr' => $stale );
		$GLOBALS['pwforms_pwmlang_languages'] = array( $english => 'en', $german => 'de', $stale => 'fr' );
		$GLOBALS['pwforms_pwmlang_translations'] = array( $english => $public, $german => $public );
		$GLOBALS['pwforms_pwmlang_authoritative_translations'] = array( $english => $public, $german => $public );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		foreach ( array( $english, $german, $stale ) as $form_id ) {
			update_post_meta( $form_id, Multi_Language_Integration::LANGUAGE_MAP_META, $cached );
		}
		$this->integration->translation_created( 'post', $english, $german, 'de', '' );
		$this->assertSame( $public, get_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( '', get_post_meta( $stale, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );

		foreach ( array( $english, $german, $stale ) as $form_id ) {
			update_post_meta( $form_id, Multi_Language_Integration::LANGUAGE_MAP_META, $cached );
		}
		$this->integration->translation_linked( 'post', 'group-10', $english, 'en', '' );
		$this->assertSame( $public, get_post_meta( $german, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( '', get_post_meta( $stale, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );

		foreach ( array( $english, $german, $stale ) as $form_id ) {
			update_post_meta( $form_id, Multi_Language_Integration::LANGUAGE_MAP_META, $cached );
		}
		$this->integration->language_changed( 'post', $english, 'en', 'en', '' );
		$this->assertSame( $public, get_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( '', get_post_meta( $stale, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
	}

	public function test_admin_read_and_lifecycle_repair_use_exact_map_to_preserve_legitimate_inactive_member(): void {
		$english = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE ) );
		$german  = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE ) );
		$italian = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE ) );
		$complete = array( 'de' => $german, 'en' => $english, 'it' => $italian );
		$GLOBALS['pwforms_pwmlang_languages'] = array( $english => 'en', $german => 'de', $italian => 'it' );
		$GLOBALS['pwforms_pwmlang_translations'][ $english ] = array( 'de' => $german, 'en' => $english );
		$GLOBALS['pwforms_pwmlang_authoritative_translations'] = array( $english => $complete, $italian => $complete );
		foreach ( array( $english, $german, $italian ) as $form_id ) {
			update_post_meta( $form_id, Multi_Language_Integration::LANGUAGE_MAP_META, $complete );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( array( $english, $german ), $this->integration->get_form_translation_ids( $english ) );
		$this->assertSame( $complete, get_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( $complete, get_post_meta( $italian, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( array(), $this->integration->get_form_translation_ids( $italian ) );
		$this->assertSame( $complete, get_post_meta( $italian, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );

		$this->integration->translation_linked( 'post', 'group-10', $english, 'en', '' );
		$this->assertSame( $complete, get_post_meta( $german, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( $complete, get_post_meta( $italian, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
	}

	/**
	 * Exact-map regression: an inactive same-language form from another group
	 * must be removed when authoritative membership excludes it.
	 */
	public function test_reactivated_inactive_cache_member_from_another_group_is_not_resolved_anonymously(): void {
		$english          = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$german           = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$unrelated_italian = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$cached            = array( 'de' => $german, 'en' => $english, 'it' => $unrelated_italian );
		$GLOBALS['pwforms_pwmlang_languages'] = array( $english => 'en', $german => 'de', $unrelated_italian => 'it' );
		$GLOBALS['pwforms_pwmlang_translations'][ $english ] = array( 'de' => $german, 'en' => $english );
		$GLOBALS['pwforms_pwmlang_authoritative_translations'][ $english ] = array( 'de' => $german, 'en' => $english );
		foreach ( array( $english, $german, $unrelated_italian ) as $form_id ) {
			update_post_meta( $form_id, Multi_Language_Integration::LANGUAGE_MAP_META, $cached );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->integration->get_form_translation_ids( $english );

		$GLOBALS['pwforms_pwmlang_current'] = 'it';
		wp_set_current_user( 0 );
		$this->assertSame( $english, $this->integration->resolve_form_id( $english ) );
	}

	public function test_empty_exact_map_postpones_destructive_admin_repair(): void {
		$english = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$german  = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$stale   = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$cached  = array( 'de' => $german, 'en' => $english, 'fr' => $stale );
		$GLOBALS['pwforms_pwmlang_languages'] = array( $english => 'en', $german => 'de', $stale => 'fr' );
		$GLOBALS['pwforms_pwmlang_translations'][ $english ] = array( 'de' => $german, 'en' => $english );
		foreach ( array( $english, $german, $stale ) as $form_id ) {
			update_post_meta( $form_id, Multi_Language_Integration::LANGUAGE_MAP_META, $cached );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( array( $english, $german ), $this->integration->get_form_translation_ids( $english ) );
		$this->assertSame( $cached, get_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( $cached, get_post_meta( $stale, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
	}

	public function test_unlink_selects_unique_exact_group_with_strongest_remaining_seed_overlap(): void {
		$english       = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$german        = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$removed       = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$stale         = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$stale_sibling = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$real_map      = array( 'de' => $german, 'en' => $english );
		$stale_map     = array( 'aa' => $stale, 'es' => $stale_sibling );
		$poisoned      = array( 'aa' => $stale, 'de' => $german, 'en' => $english, 'it' => $removed );
		$poisoned_rejected = array( 'aa' => $stale, 'de' => $german, 'es' => $stale_sibling );
		$GLOBALS['pwforms_pwmlang_languages'] = array(
			$english       => 'en',
			$german        => 'de',
			$removed       => 'it',
			$stale         => 'aa',
			$stale_sibling => 'es',
		);
		$GLOBALS['pwforms_pwmlang_authoritative_translations'] = array(
			$english       => $real_map,
			$german        => $real_map,
			$stale         => $stale_map,
			$stale_sibling => $stale_map,
		);
		foreach ( array( $english, $german, $removed ) as $form_id ) {
			update_post_meta( $form_id, Multi_Language_Integration::LANGUAGE_MAP_META, $poisoned );
		}
		update_post_meta( $stale, Multi_Language_Integration::LANGUAGE_MAP_META, $poisoned_rejected );
		update_post_meta( $stale_sibling, Multi_Language_Integration::LANGUAGE_MAP_META, $stale_map );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->integration->translation_unlinked( 'post', 'group-10', $removed, 'it', '' );

		$this->assertSame( $real_map, get_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( $real_map, get_post_meta( $german, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( '', get_post_meta( $removed, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( '', get_post_meta( $stale, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( $stale_map, get_post_meta( $stale_sibling, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$GLOBALS['pwforms_pwmlang_current'] = 'de';
		wp_set_current_user( 0 );
		$this->assertSame( $german, $this->integration->resolve_form_id( $english ) );
	}

	public function test_unlink_with_tied_exact_groups_postpones_repair_and_preserves_separate_caches(): void {
		$english  = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$german   = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$removed  = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$english_map = array( 'en' => $english );
		$german_map  = array( 'de' => $german );
		$GLOBALS['pwforms_pwmlang_languages'] = array( $english => 'en', $german => 'de', $removed => 'it' );
		$GLOBALS['pwforms_pwmlang_authoritative_translations'] = array( $english => $english_map, $german => $german_map );
		update_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, $english_map );
		update_post_meta( $german, Multi_Language_Integration::LANGUAGE_MAP_META, $german_map );
		update_post_meta( $removed, Multi_Language_Integration::LANGUAGE_MAP_META, array( 'de' => $german, 'en' => $english, 'it' => $removed ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->integration->translation_unlinked( 'post', 'group-10', $removed, 'it', '' );

		$this->assertSame( $english_map, get_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( $german_map, get_post_meta( $german, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( '', get_post_meta( $removed, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$GLOBALS['pwforms_pwmlang_current'] = 'de';
		wp_set_current_user( 0 );
		$this->assertSame( $english, $this->integration->resolve_form_id( $english ) );
	}

	public function test_admin_lifecycle_empty_exact_result_postpones_without_merging_sibling_caches(): void {
		$english     = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$german      = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$english_map = array( 'en' => $english );
		$german_map  = array( 'de' => $german );
		$GLOBALS['pwforms_pwmlang_languages'] = array( $english => 'en', $german => 'de' );
		$GLOBALS['pwforms_pwmlang_translations'][ $english ] = array( 'de' => $german, 'en' => $english );
		update_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, $english_map );
		update_post_meta( $german, Multi_Language_Integration::LANGUAGE_MAP_META, $german_map );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->integration->translation_linked( 'post', 'group-10', $english, 'en', '' );

		$this->assertSame( $english_map, get_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( $german_map, get_post_meta( $german, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$GLOBALS['pwforms_pwmlang_current'] = 'de';
		wp_set_current_user( 0 );
		$this->assertSame( $english, $this->integration->resolve_form_id( $english ) );
	}

	public function test_limited_author_reads_only_public_membership_without_mutating_complete_cache(): void {
		$author   = self::factory()->user->create( array( 'role' => 'author' ) );
		$english  = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish', 'post_author' => $author ) );
		$german   = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$complete = array( 'de' => $german, 'en' => $english );
		$GLOBALS['pwforms_pwmlang_languages'] = array( $english => 'en', $german => 'de' );
		$GLOBALS['pwforms_pwmlang_translations'][ $english ] = array( 'en' => $english );
		$GLOBALS['pwforms_pwmlang_current'] = 'de';
		update_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, $complete );
		update_post_meta( $german, Multi_Language_Integration::LANGUAGE_MAP_META, $complete );
		wp_set_current_user( $author );

		$this->assertSame( array( $english ), $this->integration->get_form_translation_ids( $english ) );
		$this->assertSame( $english, $this->integration->resolve_form_id( $english ) );
		$this->assertSame( $complete, get_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( $complete, get_post_meta( $german, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
	}

	public function test_lifecycle_rebuilds_merge_complete_maps_and_remove_stale_members(): void {
		$english = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE ) );
		$german  = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE ) );
		$italian = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE ) );
		$GLOBALS['pwforms_pwmlang_languages'] = array( $english => 'en', $german => 'de', $italian => 'it' );
		$complete = array( 'de' => $german, 'en' => $english, 'it' => $italian );
		foreach ( array( $english, $german, $italian ) as $form_id ) {
			update_post_meta( $form_id, Multi_Language_Integration::LANGUAGE_MAP_META, $complete );
		}
		$GLOBALS['pwforms_pwmlang_translations'][ $german ] = array( 'de' => $german );

		$this->integration->translation_linked( 'post', 'group-10', $german, 'de', '' );
		$this->assertSame( $complete, get_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );

		$GLOBALS['pwforms_pwmlang_languages'][ $german ] = 'fr';
		$this->integration->language_changed( 'post', $german, 'de', 'fr', '' );
		$changed = array( 'en' => $english, 'fr' => $german, 'it' => $italian );
		$this->assertSame( $changed, get_post_meta( $italian, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );

		$GLOBALS['pwforms_pwmlang_translations'][ $english ] = array( 'en' => $english, 'it' => $italian );
		$GLOBALS['pwforms_pwmlang_translations'][ $italian ] = array( 'en' => $english, 'it' => $italian );
		$this->integration->translation_unlinked( 'post', 'group-10', $german, 'fr', '' );
		$this->assertSame( array( 'en' => $english, 'it' => $italian ), get_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( '', get_post_meta( $german, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
	}

	public function test_documented_string_group_id_dispatches_without_a_type_error(): void {
		$form = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE ) );
		$GLOBALS['pwforms_pwmlang_languages'][ $form ] = 'en';
		$this->integration->register_hooks();

		do_action( 'pwmlang_translation_linked', 'post', 'group:a8f4', $form, 'en', '' );
		do_action( 'pwmlang_translation_unlinked', 'post', 'group:a8f4', $form, 'en', '' );
		$this->assertSame( '', get_post_meta( $form, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );

		remove_filter( 'pwmlang_supported_post_types', array( $this->integration, 'register_supported_post_type' ), 10 );
		remove_filter( 'pwmlang_post_fields', array( $this->integration, 'register_post_fields' ), 10 );
		remove_filter( 'pwmlang_can_read_projected_post_content', array( $this->integration, 'can_read_projected_form_content' ), 10 );
		remove_action( 'pwmlang_translation_created', array( $this->integration, 'translation_created' ), 10 );
		remove_action( 'pwmlang_translation_linked', array( $this->integration, 'translation_linked' ), 10 );
		remove_action( 'pwmlang_translation_unlinked', array( $this->integration, 'translation_unlinked' ), 10 );
		remove_action( 'pwmlang_language_changed', array( $this->integration, 'language_changed' ), 10 );
	}
}
