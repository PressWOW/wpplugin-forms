<?php
/**
 * Form REST controller and query service integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\REST\Form_Controller;
use PressWOW\Forms\Services\Form_Query_Service;

final class FormControllerIntegrationTest extends Integration_Test_Case {

	public function set_up(): void {
		parent::set_up();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;

		parent::tear_down();
	}

	public function test_form_query_returns_sorted_published_forms_with_fallback_and_filter(): void {
		$this->create_form( '', array(), array( 'post_title' => 'Beta Form' ) );
		$this->create_form( '', array(), array( 'post_status' => 'draft', 'post_title' => 'Draft Form' ) );
		$this->create_form( '', array(), array( 'post_title' => 'Alpha Form' ) );
		$untitled = $this->create_form( '', array(), array( 'post_title' => '' ) );

		$this->track_filter(
			'pwforms_form_picker_forms',
			static function ( array $forms ) use ( $untitled ): array {
				$forms[] = array(
					'id'    => $untitled + 1000,
					'title' => 'Injected Form',
				);
				return $forms;
			}
		);

		$forms = ( new Form_Query_Service() )->get_published_forms();
		$this->assertSame(
			array( '(no title)', 'Alpha Form', 'Beta Form', 'Injected Form' ),
			wp_list_pluck( $forms, 'title' )
		);
	}

	public function test_forms_list_route_enforces_edit_posts_and_stays_within_query_budget(): void {
		$editor_id = $this->create_user_with_role( 'editor' );
		$this->create_form( '', array(), array( 'post_title' => 'Form 01' ) );
		$this->create_form( '', array(), array( 'post_title' => 'Form 02' ) );

		$this->as_user( $this->create_user_with_role( 'subscriber' ) );
		$this->assertSame( 403, $this->dispatch_rest( 'GET', '/pwforms/v1/forms' )->get_status() );

		$this->as_user( $editor_id );
		// Prime REST/user caches before measuring query scaling across form counts.
		$warmup = $this->dispatch_rest( 'GET', '/pwforms/v1/forms' );
		$this->assertSame( 200, $warmup->get_status() );
		$this->assertCount( 2, $warmup->get_data() );

		wp_cache_flush();
		$two_forms = $this->count_db_queries( fn() => $this->dispatch_rest( 'GET', '/pwforms/v1/forms' ) );
		$this->assertSame( 200, $two_forms['result']->get_status() );
		$this->assertCount( 2, $two_forms['result']->get_data() );

		for ( $i = 3; $i <= 10; ++$i ) {
			$this->create_form( '', array(), array( 'post_title' => sprintf( 'Form %02d', $i ) ) );
		}

		wp_cache_flush();
		$ten_forms = $this->count_db_queries( fn() => $this->dispatch_rest( 'GET', '/pwforms/v1/forms' ) );
		$this->assertSame( 200, $ten_forms['result']->get_status() );
		$this->assertCount( 10, $ten_forms['result']->get_data() );
		$this->assertLessThanOrEqual(
			$two_forms['count'] + 1,
			$ten_forms['count'],
			'GET /pwforms/v1/forms must not issue per-form N+1 database queries.'
		);
	}

	public function test_get_form_enforces_edit_post_and_returns_effective_settings_and_fields(): void {
		$form_id = $this->create_form(
			'<!-- wp:pwforms/textfield {"label":"Renamed email","inputType":"email","fieldKey":"legacy-email"} /--><!-- wp:pwforms/textarea {"label":"Message"} /-->',
			array(
				Meta_Keys::LABEL_POSITION => 'inside',
				Meta_Keys::REDIRECT_URL   => 'https://thanks.example/done',
				Meta_Keys::ACTIONS        => array(
					array(
						'id'       => '27fa35dd-a9d3-4c51-a1f4-5aaad41eb457',
						'type'     => 'email',
						'settings' => array(
							'to'           => 'team@example.com',
							'subject'      => 'New lead',
							'fromName'     => '',
							'replyToField' => '',
						),
					),
				),
			),
			array( 'post_title' => 'Seed Source Form' )
		);

		$this->as_user( $this->create_user_with_role( 'subscriber' ) );
		$this->assertSame( 403, $this->dispatch_rest( 'GET', '/pwforms/v1/forms/' . $form_id )->get_status() );

		$this->as_user( $this->create_user_with_role( 'editor' ) );
		$response = $this->dispatch_rest( 'GET', '/pwforms/v1/forms/' . $form_id );
		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertSame( array( 'id', 'title', 'actions', 'labelPosition', 'redirectUrl', 'fields' ), array_keys( $data ) );
		$this->assertSame( 'inside', $data['labelPosition'] );
		$this->assertSame( 'https://thanks.example/done', $data['redirectUrl'] );
		$this->assertSame( '27fa35dd-a9d3-4c51-a1f4-5aaad41eb457', $data['actions'][0]['id'] );
		$this->assertSame( 'team@example.com', $data['actions'][0]['settings']['to'] );
		$this->assertSame( array( 'legacy-email', 'message' ), wp_list_pluck( $data['fields'], 'key' ) );

		// A newly created form without custom meta uses left label position and seeded canonical email action.
		$bare_id   = $this->create_form( '', array(), array( 'post_title' => 'Bare Form' ) );
		$bare_data = $this->dispatch_rest( 'GET', '/pwforms/v1/forms/' . $bare_id )->get_data();
		$this->assertSame( 'left', $bare_data['labelPosition'] );
		$this->assertSame( '', $bare_data['redirectUrl'] );
		$this->assertCount( 1, $bare_data['actions'] );
		$this->assertTrue( wp_is_uuid( (string) ( $bare_data['actions'][0]['id'] ?? '' ), 4 ) );
		$this->assertSame( 'email', $bare_data['actions'][0]['type'] );
	}

	public function test_field_descriptors_route_enforces_caps_derives_keys_and_validates_bounds(): void {
		$fields = array(
			array( 'name' => 'pwforms/textfield', 'label' => 'E-mail ä', 'inputType' => 'email', 'fieldKey' => '' ),
			array( 'name' => 'pwforms/textfield', 'label' => 'E-mail ä', 'inputType' => 'email', 'fieldKey' => '' ),
			array( 'name' => 'pwforms/textfield', 'label' => '', 'inputType' => 'text', 'fieldKey' => '' ),
			array( 'name' => 'pwforms/textfield', 'label' => '名前', 'inputType' => 'email', 'fieldKey' => '' ),
			array( 'name' => 'pwforms/textfield', 'label' => 'Renamed', 'inputType' => 'email', 'fieldKey' => 'legacy-email' ),
			array( 'name' => 'pwforms/textfield', 'label' => 'Password', 'inputType' => 'password', 'fieldKey' => '' ),
		);

		$this->as_user( $this->create_user_with_role( 'subscriber' ) );
		$this->assertSame(
			403,
			$this->dispatch_rest( 'POST', '/pwforms/v1/forms/field-descriptors', array( 'fields' => $fields ) )->get_status()
		);

		$this->as_user( $this->create_user_with_role( 'editor' ) );
		$ok = $this->dispatch_rest( 'POST', '/pwforms/v1/forms/field-descriptors', array( 'fields' => $fields ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertSame(
			array( 'e-mail-a', 'e-mail-a-2', 'field', '%e5%90%8d%e5%89%8d', 'legacy-email', 'password' ),
			wp_list_pluck( $ok->get_data()['fields'], 'key' )
		);

		$disallowed = $this->dispatch_rest(
			'POST',
			'/pwforms/v1/forms/field-descriptors',
			array(
				'fields' => array(
					array( 'name' => 'core/paragraph', 'label' => 'No', 'inputType' => 'email', 'fieldKey' => '' ),
				),
			)
		);
		$this->assertSame( 400, $disallowed->get_status() );

		$too_many = $this->dispatch_rest(
			'POST',
			'/pwforms/v1/forms/field-descriptors',
			array(
				'fields' => array_fill(
					0,
					Form_Controller::MAX_FIELD_DESCRIPTORS + 1,
					array( 'name' => 'pwforms/textfield', 'label' => 'Email', 'inputType' => 'email', 'fieldKey' => '' )
				),
			)
		);
		$this->assertSame( 400, $too_many->get_status() );
	}
}
