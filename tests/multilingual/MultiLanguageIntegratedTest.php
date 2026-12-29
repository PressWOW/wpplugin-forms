<?php
/** Real Multi-Language integrated-mode and off-mode behavior. */

declare( strict_types=1 );

use PressWOW\Forms\Blocks\Form_Block;
use PressWOW\Forms\Integrations\Multi_Language_Integration;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Form_Query_Service;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Schema_Parser;

final class MultiLanguageIntegratedTest extends WP_UnitTestCase {
	private PWForms_Provider_Behavior_Adapter $provider;

	/** @var list<int> */
	private array $created_post_ids = array();

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->provider = pwforms_multilingual_behavior_adapter();
		$this->provider->begin_request();
		try {
			$this->provider->assert_isolated();
			$this->provider->configure();
		} catch ( Throwable $error ) {
			$this->provider->end_request();
			throw $error;
		}
	}

	public function tear_down(): void {
		try {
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

	public function test_integrated_mode_uses_one_record_without_artificial_siblings(): void {
		$this->set_form_mode( 'integrated' );

		$form = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Integrated form',
				'post_content' => '<!-- wp:pwforms/textfield {"label":"[en]English field[/en][de]Deutsches Feld[/de]"} /-->',
			)
		);
		$this->created_post_ids[] = $form;
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		$this->created_post_ids[] = $page;
		$this->provider->assign_language( $page, 'de' );
		$stale = self::factory()->post->create( array( 'post_type' => Form_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$this->created_post_ids[] = $stale;
		update_post_meta( $form, Multi_Language_Integration::LANGUAGE_MAP_META, array( 'de' => $stale ) );
		wp_delete_post( $stale, true );

		$forms = ( new Form_Query_Service() )->get_published_forms( $page );
		$this->assertCount( 1, $forms );
		$integrated = array_values( array_filter( $forms, static fn( array $record ): bool => $form === $record['id'] ) );
		$this->assertCount( 1, $integrated );
		$this->assertSame( array(), $integrated[0]['translationIds'] );

		$adapter = new Multi_Language_Integration();
		$this->assertSame( $form, $adapter->resolve_form_id( $form, $page ) );
		$this->assertSame( array(), $adapter->get_form_translation_ids( $form ) );
		wp_set_current_user( 0 );
		$GLOBALS['post'] = get_post( $page );
		setup_postdata( $GLOBALS['post'] );
		$html = pwmlang_with_language(
			'de',
			static function () use ( $form ): string {
				$parser = new Form_Schema_Parser();
				$schema = $parser->parse_form( $form );
				$field  = reset( $schema );
				self::assertIsArray( $field );
				self::assertSame( 'Deutsches Feld', $field['label'] ?? '' );
				return ( new Form_Block( new Form_Renderer( $parser ) ) )->render_callback( array( 'formId' => $form ) );
			}
		);
		wp_reset_postdata();
		$this->assertStringContainsString( 'data-form-id="' . $form . '"', $html );
		$this->assertStringContainsString( 'Deutsches Feld', $html );
		$this->assertStringNotContainsString( 'English field', $html );
	}

	public function test_off_mode_keeps_the_saved_form_raw_and_visible_to_pickers(): void {
		$this->set_form_mode( 'off' );
		$raw  = '<!-- wp:pwforms/textfield {"label":"[en]Raw English[/en][de]Raw Deutsch[/de]"} /-->';
		$form = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Off-mode form',
				'post_content' => $raw,
			)
		);
		$this->created_post_ids[] = $form;

		$adapter = new Multi_Language_Integration();
		$this->assertSame( $form, $adapter->resolve_form_id( $form ) );
		$this->assertSame( array(), $adapter->get_form_translation_ids( $form ) );
		$this->assertSame( $raw, $adapter->get_form_content( $form ) );

		$picker_ids = $this->provider->with_language(
			'de',
			static fn(): array => array_column( ( new Form_Query_Service() )->get_published_forms(), 'id' )
		);
		$this->assertContains( $form, $picker_ids );
	}

	private function set_form_mode( string $mode ): void {
		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/settings' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params( array( 'action' => 'set_post_type_mode', 'object_type' => Form_Post_Type::POST_TYPE, 'mode' => $mode ) );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
	}
}
