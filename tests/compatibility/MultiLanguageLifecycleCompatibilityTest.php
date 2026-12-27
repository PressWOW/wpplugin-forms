<?php
/** Real Multi-Language inactive-membership and lifecycle cache behavior. */

declare( strict_types=1 );

use PressWOW\Forms\Integrations\Multi_Language_Integration;
use PressWOW\Forms\PostTypes\Form_Post_Type;

final class MultiLanguageLifecycleCompatibilityTest extends WP_UnitTestCase {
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
			$this->provider->assert_isolated();
			$this->provider->configure();
			$this->ensure_italian_is_active();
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

	public function test_exact_repair_retains_a_legitimate_inactive_member_for_reactivation(): void {
		$english = $this->form( 'English lifecycle form' );
		$this->provider->assign_language( $english, 'en' );
		$german  = $this->translation( $english, 'de' );
		$italian = $this->translation( $english, 'it' );
		$complete = array( 'de' => $german, 'en' => $english, 'it' => $italian );
		$active   = array( 'de' => $german, 'en' => $english );

		$this->settings_action( array( 'action' => 'activate_language', 'code' => 'it', 'active' => false ) );
		foreach ( array( $english, $german, $italian ) as $form_id ) {
			update_post_meta( $form_id, Multi_Language_Integration::LANGUAGE_MAP_META, $active );
		}

		$this->assertSame( $active, $this->normalized_map( pwmlang_get_post_translations( $english ) ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$this->assertSame( array(), pwmlang_get_authoritative_post_translations( $english ) );
		( new Multi_Language_Integration() )->get_form_translation_ids( $english );
		$this->assertSame( $active, get_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );

		wp_set_current_user( $this->administrator_id );
		$this->assertSame( $complete, $this->normalized_map( pwmlang_get_authoritative_post_translations( $english ) ) );
		$ids = ( new Multi_Language_Integration() )->get_form_translation_ids( $english );
		sort( $ids, SORT_NUMERIC );
		$expected_active_ids = array( $english, $german );
		sort( $expected_active_ids, SORT_NUMERIC );
		$this->assertSame( $expected_active_ids, $ids );
		foreach ( array( $english, $german, $italian ) as $form_id ) {
			$this->assertSame( $complete, get_post_meta( $form_id, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		}

		$this->settings_action( array( 'action' => 'activate_language', 'code' => 'it', 'active' => true ) );
		wp_set_current_user( 0 );
		$resolved = $this->provider->with_language(
			'it',
			static fn(): int => ( new Multi_Language_Integration() )->resolve_form_id( $english )
		);
		$this->assertSame( $italian, $resolved );
	}

	public function test_creation_lifecycle_removes_an_inactive_stale_other_group_member(): void {
		$english = $this->form( 'English repair form' );
		$stale   = $this->form( 'Unrelated Italian form' );
		$this->provider->assign_language( $english, 'en' );
		$this->provider->assign_language( $stale, 'it' );
		$this->settings_action( array( 'action' => 'activate_language', 'code' => 'it', 'active' => false ) );
		$poisoned = array( 'en' => $english, 'it' => $stale );
		update_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, $poisoned );
		update_post_meta( $stale, Multi_Language_Integration::LANGUAGE_MAP_META, $poisoned );

		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$this->assertSame( array(), pwmlang_get_authoritative_post_translations( $english ) );
		( new Multi_Language_Integration() )->get_form_translation_ids( $english );
		$this->assertSame( $poisoned, get_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );

		wp_set_current_user( $this->administrator_id );
		$german   = $this->translation( $english, 'de' );
		$repaired = array( 'de' => $german, 'en' => $english );
		$this->assertSame( $repaired, get_post_meta( $english, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertSame( $repaired, get_post_meta( $german, Multi_Language_Integration::LANGUAGE_MAP_META, true ) );
		$this->assertFalse( metadata_exists( 'post', $stale, Multi_Language_Integration::LANGUAGE_MAP_META ) );

		$this->settings_action( array( 'action' => 'activate_language', 'code' => 'it', 'active' => true ) );
		wp_set_current_user( 0 );
		$resolved = $this->provider->with_language(
			'it',
			static fn(): int => ( new Multi_Language_Integration() )->resolve_form_id( $english )
		);
		$this->assertSame( $english, $resolved );
	}

	private function form( string $title ): int {
		$post_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => '<!-- wp:pwforms/textfield {"label":"' . esc_attr( $title ) . '"} /-->',
			)
		);
		$this->created_post_ids[] = $post_id;
		return $post_id;
	}

	private function translation( int $source_id, string $language ): int {
		$target_id = $this->provider->create_translation( $source_id, $language );
		$this->created_post_ids[] = $target_id;
		$this->assertSame( $target_id, wp_update_post( array( 'ID' => $target_id, 'post_status' => 'publish' ) ) );
		return $target_id;
	}

	private function ensure_italian_is_active(): void {
		$italian = pwmlang_get_language( 'it' );
		if ( null === $italian ) {
			$this->settings_action(
				array(
					'action'   => 'add_language',
					'language' => array(
						'code'        => 'it',
						'locale'      => 'it_IT',
						'name'        => 'Italiano',
						'native_name' => 'Italiano',
						'direction'   => 'ltr',
						'position'    => 2,
						'active'      => true,
						'flag'        => 'it',
					),
				)
			);
			return;
		}
		if ( empty( $italian['active'] ) ) {
			$this->settings_action( array( 'action' => 'activate_language', 'code' => 'it', 'active' => true ) );
		}
	}

	/** @param array<string, mixed> $parameters */
	private function settings_action( array $parameters ): void {
		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/settings' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params( $parameters );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
	}

	/** @param array<string, int> $map */
	private function normalized_map( array $map ): array {
		$map = array_map( 'absint', $map );
		ksort( $map );
		return $map;
	}
}
