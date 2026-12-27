<?php
/**
 * Form controller integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\REST\Form_Controller;
use PressWOW\Forms\Services\Form_Query_Service;

final class FormControllerIntegrationTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
	}

	public function tear_down(): void {
		remove_all_filters( 'pwforms_form_picker_forms' );
		wp_set_current_user( 0 );

		global $wp_rest_server;
		$wp_rest_server = null;

		parent::tear_down();
	}

	public function test_form_query_returns_published_forms_sorted_by_title(): void {
		self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Beta Form',
			)
		);
		self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'draft',
				'post_title'  => 'Draft Form',
			)
		);
		self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Alpha Form',
			)
		);

		$forms = ( new Form_Query_Service() )->get_published_forms();

		$this->assertSame( array( 'Alpha Form', 'Beta Form' ), wp_list_pluck( $forms, 'title' ) );
	}

	public function test_form_query_applies_picker_filter_and_uses_no_title_fallback(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => '',
			)
		);

		add_filter(
			'pwforms_form_picker_forms',
			static function ( array $forms ) use ( $form_id ): array {
				$forms[] = array(
					'id'    => $form_id + 1000,
					'title' => 'Injected Form',
				);

				return $forms;
			}
		);

		$forms = ( new Form_Query_Service() )->get_published_forms();

		$this->assertSame(
			array( '(no title)', 'Injected Form' ),
			wp_list_pluck( $forms, 'title' )
		);
	}

	public function test_form_controller_requires_edit_posts_and_returns_forms(): void {
		$controller = new Form_Controller( new Form_Query_Service() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( $controller->can_read_forms() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( $controller->can_read_forms() );

		self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Contact Form',
			)
		);

		$response = $controller->get_forms();
		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( array( 'Contact Form' ), wp_list_pluck( $response->get_data(), 'title' ) );
	}

	public function test_forms_rest_route_denies_subscribers_and_allows_editors(): void {
		self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Editor Visible Form',
			)
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$denied = rest_do_request( new WP_REST_Request( 'GET', '/pwforms/v1/forms' ) );

		$this->assertSame( 403, $denied->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$allowed = rest_do_request( new WP_REST_Request( 'GET', '/pwforms/v1/forms' ) );

		$this->assertSame( 200, $allowed->get_status() );
		$this->assertSame( array( 'Editor Visible Form' ), wp_list_pluck( $allowed->get_data(), 'title' ) );
	}

	/**
	 * GET /forms/{id} returns the form's effective settings — label position +
	 * redirect URL + actions — so the embed override modal can SEED each control
	 * from the form's CURRENT value when its override toggle is turned on.
	 */
	public function test_get_form_returns_effective_label_redirect_and_actions(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Seed Source Form',
			)
		);

		update_post_meta( $form_id, Meta_Keys::LABEL_POSITION, 'inside' );
		update_post_meta( $form_id, Meta_Keys::REDIRECT_URL, 'https://thanks.example/done' );
		update_post_meta(
			$form_id,
			Meta_Keys::ACTIONS,
			array(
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
			)
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$request = new WP_REST_Request( 'GET', '/pwforms/v1/forms/' . $form_id );
		$request->set_param( 'id', $form_id );

		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();

		$this->assertSame( $form_id, $data['id'] );
		$this->assertSame( 'inside', $data['labelPosition'] );
		$this->assertSame( 'https://thanks.example/done', $data['redirectUrl'] );
		$this->assertIsArray( $data['actions'] );
		$this->assertSame( array( 'id', 'type', 'requirement', 'settings' ), array_keys( $data['actions'][0] ) );
		$this->assertSame( '27fa35dd-a9d3-4c51-a1f4-5aaad41eb457', $data['actions'][0]['id'] );
		$this->assertSame( 'email', $data['actions'][0]['type'] );
		$this->assertSame( '', $data['actions'][0]['requirement'] );
		$this->assertSame( 'team@example.com', $data['actions'][0]['settings']['to'] );
		$this->assertSame( 'New lead', $data['actions'][0]['settings']['subject'] );
	}

	/**
	 * A form with no stored settings falls back to safe effective values: the
	 * `left` default label position, an empty redirect, and the seeded single
	 * admin-email action — so an override toggled on for a bare form still seeds a
	 * usable starting point rather than blanks.
	 */
	public function test_get_form_defaults_label_to_left_and_seeds_default_action(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Bare Form',
			)
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$request = new WP_REST_Request( 'GET', '/pwforms/v1/forms/' . $form_id );
		$request->set_param( 'id', $form_id );

		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();

		$this->assertSame( 'left', $data['labelPosition'] );
		$this->assertSame( '', $data['redirectUrl'] );
		$this->assertIsArray( $data['actions'] );
		$this->assertNotEmpty( $data['actions'], 'A bare form seeds a default email action.' );
		$this->assertSame( 'default-email:' . $form_id, $data['actions'][0]['id'] );
		$this->assertSame( 'email', $data['actions'][0]['type'] );
		$this->assertArrayHasKey( 'settings', $data['actions'][0] );
	}

	/**
	 * The single-form read is gated by edit_post on the specific form: a
	 * subscriber (no edit capability) is denied, an editor is allowed. This guards
	 * the author-only `actions` payload (recipients / webhook URLs).
	 */
	public function test_get_form_requires_edit_capability_on_the_form(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Gated Form',
			)
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$denied = rest_do_request( new WP_REST_Request( 'GET', '/pwforms/v1/forms/' . $form_id ) );
		$this->assertSame( 403, $denied->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$allowed = rest_do_request( new WP_REST_Request( 'GET', '/pwforms/v1/forms/' . $form_id ) );
		$this->assertSame( 200, $allowed->get_status() );
	}

	public function test_field_descriptors_route_requires_edit_posts_and_returns_server_keys(): void {
		$fields = array(
			array(
				'name'      => 'pwforms/textfield',
				'label'     => 'E-mail ä',
				'inputType' => 'email',
				'fieldKey'  => '',
			),
			array(
				'name'      => 'pwforms/textfield',
				'label'     => 'E-mail ä',
				'inputType' => 'email',
				'fieldKey'  => '',
			),
			array(
				'name'      => 'pwforms/textfield',
				'label'     => '',
				'inputType' => 'text',
				'fieldKey'  => '',
			),
			array(
				'name'      => 'pwforms/textfield',
				'label'     => '名前',
				'inputType' => 'email',
				'fieldKey'  => '',
			),
			array(
				'name'      => 'pwforms/textfield',
				'label'     => 'Renamed',
				'inputType' => 'email',
				'fieldKey'  => 'legacy-email',
			),
			array(
				'name'      => 'pwforms/textfield',
				'label'     => 'Password',
				'inputType' => 'password',
				'fieldKey'  => '',
			),
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$denied = new WP_REST_Request( 'POST', '/pwforms/v1/forms/field-descriptors' );
		$denied->set_param( 'fields', $fields );
		$this->assertSame( 403, rest_do_request( $denied )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$request = new WP_REST_Request( 'POST', '/pwforms/v1/forms/field-descriptors' );
		$request->set_param( 'fields', $fields );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array( 'e-mail-a', 'e-mail-a-2', 'field', '%e5%90%8d%e5%89%8d', 'legacy-email', 'password' ),
			wp_list_pluck( $response->get_data()['fields'], 'key' )
		);
		$this->assertSame( wp_list_pluck( $fields, 'name' ), wp_list_pluck( $response->get_data()['fields'], 'name' ) );
		$this->assertSame( wp_list_pluck( $fields, 'label' ), wp_list_pluck( $response->get_data()['fields'], 'label' ) );
		$this->assertSame( wp_list_pluck( $fields, 'inputType' ), wp_list_pluck( $response->get_data()['fields'], 'inputType' ) );
	}

	public function test_field_descriptors_route_rejects_disallowed_fields_and_caps_the_list(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$invalid = new WP_REST_Request( 'POST', '/pwforms/v1/forms/field-descriptors' );
		$invalid->set_param(
			'fields',
			array(
				array(
					'name'      => 'core/paragraph',
					'label'     => 'No',
					'inputType' => 'email',
					'fieldKey'  => '',
				),
			)
		);
		$this->assertSame( 400, rest_do_request( $invalid )->get_status() );

		$too_many = new WP_REST_Request( 'POST', '/pwforms/v1/forms/field-descriptors' );
		$too_many->set_param(
			'fields',
			array_fill(
				0,
				Form_Controller::MAX_FIELD_DESCRIPTORS + 1,
				array(
					'name'      => 'pwforms/textfield',
					'label'     => 'Email',
					'inputType' => 'email',
					'fieldKey'  => '',
				)
			)
		);
		$this->assertSame( 400, rest_do_request( $too_many )->get_status() );
	}

	public function test_get_form_adds_saved_field_descriptors_without_changing_existing_fields(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Descriptor Form',
				'post_content' => '<!-- wp:pwforms/textfield {"label":"Renamed email","inputType":"email","fieldKey":"legacy-email"} /--><!-- wp:pwforms/textarea {"label":"Message"} /-->',
			)
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/pwforms/v1/forms/' . $form_id ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $form_id, $data['id'] );
		$this->assertSame( 'Descriptor Form', $data['title'] );
		$this->assertSame(
			array( 'id', 'title', 'actions', 'labelPosition', 'redirectUrl', 'fields' ),
			array_keys( $data ),
			'Form detail retains every legacy response member and adds only fields.'
		);
		$this->assertSame(
			array(
				array(
					'key'       => 'legacy-email',
					'name'      => 'pwforms/textfield',
					'label'     => 'Renamed email',
					'inputType' => 'email',
				),
				array(
					'key'       => 'message',
					'name'      => 'pwforms/textarea',
					'label'     => 'Message',
					'inputType' => '',
				),
			),
			$data['fields']
		);
	}
}
