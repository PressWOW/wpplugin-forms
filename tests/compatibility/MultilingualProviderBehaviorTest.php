<?php
/** Shared real-provider behavior scenario. */

declare( strict_types=1 );

use PressWOW\Forms\Blocks\Form_Block;
use PressWOW\Forms\Integrations\Multilingual_Facade;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Form_Query_Service;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Schema_Parser;

final class MultilingualProviderBehaviorTest extends WP_UnitTestCase {
	private PWForms_Provider_Behavior_Adapter $provider;

	private int $administrator_id;

	/** @var list<int> */
	private array $created_post_ids = array();

	public function set_up(): void {
		parent::set_up();
		$this->administrator_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->administrator_id );
		$this->provider = pwforms_multilingual_behavior_adapter();
		$this->provider->begin_request();
		try {
			$this->provider->configure();
		} catch ( Throwable $error ) {
			$this->provider->end_request();
			throw $error;
		}
	}

	public function tear_down(): void {
		try {
			wp_set_current_user( $this->administrator_id );
			foreach ( array_reverse( $this->created_post_ids ) as $post_id ) {
				wp_delete_post( $post_id, true );
			}
		} finally {
			try {
				$this->provider->end_request();
			} finally {
				parent::tear_down();
			}
		}
	}

	public function test_shared_linked_form_behavior(): void {
		$this->provider->assert_isolated();
		$english = $this->form( 'English form', 'English name' );
		$page    = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		$this->created_post_ids[] = $page;
		$this->provider->assign_language( $english, 'en' );
		$this->provider->assign_language( $page, 'de' );
		update_post_meta( $english, Meta_Keys::REDIRECT_URL, 'https://example.org/initial' );
		$this->assertSame( 'https://example.org/initial', get_post_meta( $english, Meta_Keys::REDIRECT_URL, true ) );

		$german = $this->provider->create_translation( $english, 'de' );
		$this->created_post_ids[] = $german;
		$this->assertSame( 'https://example.org/initial', get_post_meta( $german, Meta_Keys::REDIRECT_URL, true ) );
		wp_update_post(
			array(
				'ID'           => $german,
				'post_status'  => 'publish',
				'post_title'   => 'German form',
				'post_content' => '<!-- wp:pwforms/textfield {"label":"Deutscher Name"} /-->',
			)
		);
		$provider_id = $this->provider->provider_id();
		if ( 'polylang' === $provider_id ) {
			update_post_meta( $german, Meta_Keys::REDIRECT_URL, 'https://example.org/german-only' );
			$this->assertSame( 'https://example.org/initial', get_post_meta( $english, Meta_Keys::REDIRECT_URL, true ) );
		} elseif ( 'presswow-multilanguage' === $provider_id ) {
			$types  = apply_filters( 'pwmlang_supported_post_types', array(), true );
			$fields = apply_filters( 'pwmlang_post_fields', array(), Form_Post_Type::POST_TYPE );
			$this->assertSame( 'linked', pwmlang_get_post_type_mode( Form_Post_Type::POST_TYPE ) );
			$this->assertContains( Form_Post_Type::POST_TYPE, $types );
			$this->assertTrue( $fields['pwforms.redirect_url']['copy'] );
			$this->assertTrue( $fields['pwforms.redirect_url']['link'] );
			update_post_meta( $german, Meta_Keys::REDIRECT_URL, 'https://example.org/linked-change' );
			$this->assertSame( $german, wp_update_post( array( 'ID' => $german ) ) );
			$this->assertSame( 'https://example.org/linked-change', get_post_meta( $english, Meta_Keys::REDIRECT_URL, true ) );
		} else {
			$this->fail( 'The provider adapter returned an unsupported ID.' );
		}
		$hostless = $this->provider->with_language(
			'de',
			static fn(): int => ( new Multilingual_Facade() )->resolve_form_id( $english )
		);
		$this->assertSame( $german, $hostless );

		$forms = ( new Form_Query_Service() )->get_published_forms( $page );
		$this->assertCount( 1, $forms );
		$this->assertSame( $german, $forms[0]['id'] );
		$expected_translation_ids = array( $english, $german );
		$actual_translation_ids   = $forms[0]['translationIds'];
		sort( $expected_translation_ids, SORT_NUMERIC );
		sort( $actual_translation_ids, SORT_NUMERIC );
		$this->assertSame( $expected_translation_ids, $actual_translation_ids );

		$fallback_source = $this->form( 'Fallback source', 'Fallback field' );
		$this->provider->assign_language( $fallback_source, 'en' );
		$fallback_target = $this->provider->create_translation( $fallback_source, 'de' );
		$this->created_post_ids[] = $fallback_target;
		$this->assertSame( 'draft', get_post_status( $fallback_target ) );
		$forms    = ( new Form_Query_Service() )->get_published_forms( $page, $fallback_source );
		$fallback = array_values( array_filter( $forms, static fn( array $form ): bool => true === $form['isFallback'] ) );
		$this->assertCount( 1, $fallback );
		$this->assertSame( $fallback_source, $fallback[0]['id'] );
		$GLOBALS['post'] = get_post( $page );
		setup_postdata( $GLOBALS['post'] );
		$fallback_html = ( new Form_Block( new Form_Renderer( new Form_Schema_Parser() ) ) )->render_callback( array( 'formId' => $fallback_source ) );
		wp_reset_postdata();
		$this->assertStringContainsString( 'data-form-id="' . $fallback_source . '"', $fallback_html );
		$this->assertStringContainsString( 'Fallback field', $fallback_html );

		wp_set_current_user( 0 );
		$GLOBALS['post'] = get_post( $page );
		setup_postdata( $GLOBALS['post'] );
		$html = ( new Form_Block( new Form_Renderer( new Form_Schema_Parser() ) ) )->render_callback( array( 'formId' => $english ) );
		wp_reset_postdata();
		$this->assertStringContainsString( 'data-form-id="' . $german . '"', $html );
		$this->assertStringContainsString( 'Deutscher Name', $html );
	}

	private function form( string $title, string $label ): int {
		$post_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => '<!-- wp:pwforms/textfield {"label":"' . esc_attr( $label ) . '"} /-->',
			)
		);
		$this->created_post_ids[] = $post_id;
		return $post_id;
	}
}
