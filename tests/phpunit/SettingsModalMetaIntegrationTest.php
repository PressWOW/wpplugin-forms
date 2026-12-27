<?php
/**
 * Settings-modal meta + editor config integration tests (W1).
 *
 * Asserts that the post meta the Preferences-style settings modal binds to is
 * registered and REST-visible, and that the editor config the modal consumes
 * exposes the metaKeys map plus the read-only Akismet state for the Spam tab.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Admin\Editor_Assets;
use PressWOW\Forms\Admin\Meta_Registrar;
use PressWOW\Forms\Admin\Settings_Page;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Email_Action;
use PressWOW\Forms\Services\Actions\Webhook_Action;
use PressWOW\Forms\Services\Email_Service;

final class SettingsModalMetaIntegrationTest extends WP_UnitTestCase {

	public function tear_down(): void {
		wp_dequeue_script( 'pwforms-editor-config' );
		wp_deregister_script( 'pwforms-editor-config' );
		wp_dequeue_script( 'pwforms-editor' );
		wp_deregister_script( 'pwforms-editor' );
		delete_option( Settings_Page::OPTION_NAME );

		parent::tear_down();
	}

	/**
	 * Every meta key the modal binds to must be registered and REST-visible.
	 *
	 * @return void
	 */
	public function test_settings_modal_meta_keys_are_registered_and_rest_visible(): void {
		Form_Post_Type::register_post_type();

		( new Meta_Registrar() )->register_meta();

		$registered = get_registered_meta_keys( 'post', Form_Post_Type::POST_TYPE );

		$expected = array(
			Meta_Keys::REDIRECT_URL,
			Meta_Keys::RECIPIENT_EMAIL,
			Meta_Keys::EMAIL_SUBJECT,
			Meta_Keys::LABEL_POSITION,
			Meta_Keys::FROM_NAME,
			Meta_Keys::REPLY_TO_FIELD,
		);

		foreach ( $expected as $meta_key ) {
			$this->assertArrayHasKey( $meta_key, $registered, "Missing meta key: {$meta_key}" );
			$this->assertTrue( (bool) $registered[ $meta_key ]['show_in_rest'], "Not REST-visible: {$meta_key}" );
		}

		// Confirmation is always a redirect (UX overhaul, decision #3): the
		// mode/message meta were removed and must no longer be registered.
		$this->assertArrayNotHasKey( '_pwforms_confirmation_mode', $registered, 'confirmation_mode meta must be removed.' );
		$this->assertArrayNotHasKey( '_pwforms_success_message', $registered, 'success_message meta must be removed.' );
	}

	/**
	 * Recipient sanitizer keeps a valid comma list and drops invalid addresses.
	 *
	 * @return void
	 */
	public function test_recipient_sanitizer_keeps_valid_comma_list(): void {
		$registrar = new Meta_Registrar();

		$this->assertSame(
			'a@example.com, b@example.com',
			$registrar->sanitize_recipient_emails( 'a@example.com, b@example.com, not-an-email' )
		);
		$this->assertSame(
			'one@example.com',
			$registrar->sanitize_recipient_emails( 'one@example.com, one@example.com' )
		);
		$this->assertSame( '', $registrar->sanitize_recipient_emails( 'nope' ) );
	}

	/**
	 * The editor config the modal consumes exposes the metaKeys map plus the
	 * read-only Akismet state and a settings URL for the Spam tab.
	 *
	 * @return void
	 */
	public function test_editor_config_exposes_meta_keys(): void {
		( new Editor_Assets() )->enqueue();

		$this->assertTrue( wp_script_is( 'pwforms-editor-config', 'enqueued' ) );

		$inline = wp_scripts()->get_data( 'pwforms-editor-config', 'before' );
		$json   = is_array( $inline ) ? implode( '', $inline ) : (string) $inline;

		$this->assertStringContainsString( '"fromName"', $json );
		$this->assertStringContainsString( '"replyToField"', $json );

		// The removed confirmation-mode/message config keys must not leak.
		$this->assertStringNotContainsString( '"confirmationMode"', $json );
		$this->assertStringNotContainsString( '"successMessage"', $json );
		$this->assertStringNotContainsString( '"confirmationModes"', $json );
	}

	/**
	 * The `_pwforms_actions` form meta is registered REST-visible as an array of
	 * objects (the shape editPost round-trips for the Actions UI).
	 *
	 * @return void
	 */
	public function test_actions_meta_is_registered_rest_visible_as_array_of_objects(): void {
		Form_Post_Type::register_post_type();
		( new Meta_Registrar() )->register_meta();

		$registered = get_registered_meta_keys( 'post', Form_Post_Type::POST_TYPE );

		$this->assertArrayHasKey( Meta_Keys::ACTIONS, $registered );
		$args = $registered[ Meta_Keys::ACTIONS ];

		$this->assertSame( 'array', $args['type'] );
		$this->assertTrue( (bool) $args['single'] );

		// show_in_rest carries the array<object> schema.
		$schema = $args['show_in_rest']['schema'] ?? array();
		$this->assertSame( 'array', $schema['type'] ?? null );
		$this->assertSame( 'object', $schema['items']['type'] ?? null );
		$this->assertFalse( $schema['items']['additionalProperties'] ?? null );
		$this->assertSame( array( 'id', 'type', 'requirement', 'settings' ), array_keys( $schema['items']['properties'] ?? array() ) );
		$this->assertSame( 'string', $schema['items']['properties']['requirement']['type'] ?? null );
		$this->assertSame( '', $schema['items']['properties']['requirement']['default'] ?? null );
		$this->assertSame( 'object', $schema['items']['properties']['settings']['type'] ?? null );
		$this->assertTrue( $schema['items']['properties']['settings']['additionalProperties'] ?? false );
	}

	/**
	 * The editor config exposes the Actions UI needs: the actions meta key, the
	 * action-type allow-list, the site admin email, and a default subject.
	 *
	 * @return void
	 */
	public function test_editor_config_exposes_actions_ui_values(): void {
		update_option( 'admin_email', 'site-admin@example.com' );

		( new Editor_Assets() )->enqueue();

		$inline = wp_scripts()->get_data( 'pwforms-editor-config', 'before' );
		$json   = is_array( $inline ) ? implode( '', $inline ) : (string) $inline;

		$this->assertStringContainsString( '"actions"', $json );
		$this->assertStringContainsString( '"actionTypes"', $json );
		$this->assertStringContainsString( '"siteAdminEmail"', $json );
		$this->assertStringContainsString( '"defaultSubject"', $json );
		$this->assertStringContainsString( 'site-admin@example.com', $json );
		$this->assertStringContainsString( '"email"', $json );
		$this->assertStringContainsString( '"webhook"', $json );
	}

	/**
	 * Saving a two-email actions array through the post-meta REST endpoint
	 * round-trips and is read back by Action_Resolver — i.e. a form configured
	 * through the modal returns BOTH actions at resolve time.
	 *
	 * @return void
	 */
	public function test_actions_saved_via_rest_meta_round_trip_through_resolver(): void {
		Form_Post_Type::register_post_type();

		// The registrar's action gate must know the built-in action types, exactly
		// as Plugin::init_services() wires it; a typeless resolver would drop every
		// action as "unknown type". Register the form meta through this gate so the
		// REST save exercises the real sanitizer.
		$resolver = new Action_Resolver(
			array( new Email_Action( new Email_Service() ), new Webhook_Action() )
		);
		( new Meta_Registrar( action_resolver: $resolver ) )->register_meta();
		// Build the CPT's /wp/v2/pwforms_form routes so the meta endpoint exists.
		do_action( 'rest_api_init' );

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_author'  => $admin_id,
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->',
			)
		);

		$actions = array(
			array(
				'id'          => '0233b16c-e2c2-4bc3-bc52-b7c0ec504688',
				'type'        => 'email',
				'requirement' => '',
				'settings'    => array(
					'to'           => 'admin@example.org',
					'subject'      => 'Admin copy',
					'fromName'     => 'Acme',
					'replyToField' => 'email',
				),
			),
			array(
				'id'          => '0f689f12-ac92-454e-98aa-67df8e9e94f1',
				'type'        => 'email',
				'requirement' => '',
				'settings'    => array(
					'to'      => '%email%',
					'subject' => 'Thanks',
				),
			),
		);

		// Write through the SAME REST route the editor uses (per-post meta on the
		// CPT), exercising registration + the sanitize_callback gate.
		$request = new WP_REST_Request( 'POST', '/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $form_id );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode( array( 'meta' => array( Meta_Keys::ACTIONS => $actions ) ) )
		);
		$response = rest_do_request( $request );

		$this->assertSame(
			200,
			$response->get_status(),
			'Meta save via REST should succeed: ' . wp_json_encode( $response->get_data() )
		);

		// The REST response echoes the saved meta as an array of objects.
		$data = $response->get_data();
		$this->assertIsArray( $data['meta'][ Meta_Keys::ACTIONS ] ?? null );
		$this->assertCount( 2, $data['meta'][ Meta_Keys::ACTIONS ] );

		// Round-trips through stored meta.
		$stored = get_post_meta( $form_id, Meta_Keys::ACTIONS, true );
		$this->assertIsArray( $stored );
		$this->assertCount( 2, $stored );

		// Read back by the resolver: BOTH actions returned (modern path, legacy
		// meta ignored), each carrying the full email config shape.
		$resolver = new Action_Resolver(
			array( new Email_Action( new Email_Service() ), new Webhook_Action() )
		);
		$resolved = $resolver->resolve_form_actions( (int) $form_id );

		$this->assertCount( 2, $resolved );
		$this->assertSame( 'email', $resolved[0]['type'] );
		$this->assertSame( '0233b16c-e2c2-4bc3-bc52-b7c0ec504688', $resolved[0]['id'] );
		$this->assertSame( '', $resolved[0]['requirement'] );
		$this->assertSame( 'admin@example.org', $resolved[0]['settings']['to'] );
		$this->assertSame( 'Admin copy', $resolved[0]['settings']['subject'] );
		$this->assertSame( 'email', $resolved[1]['type'] );
		$this->assertSame( '%email%', $resolved[1]['settings']['to'] );
	}

	public function test_unicode_reply_to_key_round_trips_without_identity_loss(): void {
		Form_Post_Type::register_post_type();

		$resolver = new Action_Resolver(
			array( new Email_Action( new Email_Service() ), new Webhook_Action() )
		);
		( new Meta_Registrar( action_resolver: $resolver ) )->register_meta();
		do_action( 'rest_api_init' );

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );
		$reply_to_key = 'uber-e-mail-%e5%90%8d%e5%89%8d';
		$form_id      = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_author'  => $admin_id,
				'post_content' => wp_slash(
					'<!-- wp:pwforms/textfield '
					. wp_json_encode(
						array(
							'label'     => 'Über E-Mail 名前',
							'inputType' => 'email',
						)
					)
					. ' /-->'
				),
			)
		);

		$request = new WP_REST_Request( 'POST', '/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $form_id );
		$request->set_param(
			'meta',
			array(
				Meta_Keys::ACTIONS => array(
					array(
						'id'          => 'ca4ddd4e-e82a-47fd-9807-278096991b41',
						'type'        => 'email',
						'requirement' => '',
						'settings'    => array(
							'to'           => 'admin@example.org',
							'subject'      => 'Unicode key',
							'fromName'     => '',
							'replyToField' => $reply_to_key,
						),
					),
				),
			)
		);

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			$reply_to_key,
			$response->get_data()['meta'][ Meta_Keys::ACTIONS ][0]['settings']['replyToField']
		);
		$this->assertSame(
			$reply_to_key,
			$resolver->resolve_form_actions( $form_id )[0]['settings']['replyToField']
		);
	}

	public function test_rest_meta_preserves_arbitrary_unavailable_provider_settings(): void {
		Form_Post_Type::register_post_type();
		$resolver = new Action_Resolver( array() );
		( new Meta_Registrar( action_resolver: $resolver ) )->register_meta();
		do_action( 'rest_api_init' );

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );
		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_author' => $admin_id,
			)
		);

		$action  = array(
			'id'          => 'b83e37a9-7677-405e-a978-454acb92dadc',
			'type'        => 'provider-custom',
			'requirement' => '',
			'settings'    => array(
				'apiTokenName'       => 'Primary token',
				'provider.option/v2' => array(
					'enabled' => true,
					'limit'   => 3,
				),
			),
		);
		$request = new WP_REST_Request( 'POST', '/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $form_id );
		$request->set_param( 'meta', array( Meta_Keys::ACTIONS => array( $action ) ) );

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$expected = array(
			'id'          => $action['id'],
			'type'        => $action['type'],
			'requirement' => '',
			'settings'    => $action['settings'],
		);
		$this->assertSame( $expected, $response->get_data()['meta'][ Meta_Keys::ACTIONS ][0] );
		$this->assertSame( array( $expected ), $resolver->resolve_form_actions( $form_id ) );
	}
}
