<?php
/**
 * Settings-modal meta and editor config integration tests.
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

final class SettingsModalMetaIntegrationTest extends Integration_Test_Case {

	public function tear_down(): void {
		wp_dequeue_script( 'pwforms-editor' );
		wp_deregister_script( 'pwforms-editor' );
		delete_option( Settings_Page::OPTION_NAME );

		parent::tear_down();
	}

	public function test_current_form_meta_keys_and_actions_schema_are_rest_visible(): void {
		Form_Post_Type::register_post_type();
		( new Meta_Registrar() )->register_meta();

		$registered = get_registered_meta_keys( 'post', Form_Post_Type::POST_TYPE );

		foreach ( array( Meta_Keys::REDIRECT_URL, Meta_Keys::LABEL_POSITION, Meta_Keys::ACTIONS ) as $meta_key ) {
			$this->assertArrayHasKey( $meta_key, $registered );
			$this->assertTrue( (bool) $registered[ $meta_key ]['show_in_rest'] );
		}

		foreach ( array(
			'_pwforms_recipient_email',
			'_pwforms_email_subject',
			'_pwforms_from_name',
			'_pwforms_reply_to_field',
			'_pwforms_confirmation_mode',
			'_pwforms_success_message',
		) as $removed ) {
			$this->assertArrayNotHasKey( $removed, $registered );
		}

		$schema = $registered[ Meta_Keys::ACTIONS ]['show_in_rest']['schema'] ?? array();
		$this->assertSame( 'array', $schema['type'] ?? null );
		$this->assertSame( 'object', $schema['items']['type'] ?? null );
		$this->assertFalse( $schema['items']['additionalProperties'] ?? null );
		$this->assertSame( array( 'id', 'type', 'requirement', 'settings' ), array_keys( $schema['items']['properties'] ?? array() ) );
		$this->assertTrue( $schema['items']['properties']['settings']['additionalProperties'] ?? false );
	}

	public function test_editor_config_exposes_current_meta_keys_and_actions_ui_values(): void {
		update_option( 'admin_email', 'site-admin@example.com' );

		( new Editor_Assets() )->enqueue();
		$this->assertTrue( wp_script_is( 'pwforms-editor', 'enqueued' ) );

		$inline = wp_scripts()->get_data( 'pwforms-editor', 'before' );
		$source = is_array( $inline ) ? implode( '', $inline ) : (string) $inline;
		$prefix = 'window.pwformsEditorConfig = ';
		$start  = strrpos( $source, $prefix );
		$this->assertIsInt( $start );
		$config = json_decode( substr( $source, $start + strlen( $prefix ), -1 ), true );

		$this->assertSame(
			array(
				'redirectUrl'   => Meta_Keys::REDIRECT_URL,
				'labelPosition' => Meta_Keys::LABEL_POSITION,
				'actions'       => Meta_Keys::ACTIONS,
			),
			$config['metaKeys'] ?? null
		);
		$this->assertSame( 'site-admin@example.com', $config['siteAdminEmail'] ?? null );
		$this->assertArrayHasKey( 'defaultSubject', $config );
		$this->assertArrayHasKey( 'email', $config['actionTypes'] ?? array() );
		$this->assertArrayHasKey( 'webhook', $config['actionTypes'] ?? array() );
		$this->assertArrayNotHasKey( 'confirmationMode', $config['metaKeys'] ?? array() );
		$this->assertArrayNotHasKey( 'successMessage', $config['metaKeys'] ?? array() );
	}

	public function test_actions_round_trip_through_rest_including_unicode_keys_and_unavailable_providers(): void {
		Form_Post_Type::register_post_type();
		$resolver = new Action_Resolver(
			$this->action_registry( array( new Email_Action( new Email_Service() ), new Webhook_Action() ) )
		);
		( new Meta_Registrar( action_resolver: $resolver ) )->register_meta();
		do_action( 'rest_api_init' );

		$admin_id = $this->create_user_with_role( 'administrator' );
		$this->as_user( $admin_id );

		$reply_to_key = 'uber-e-mail-%e5%90%8d%e5%89%8d';
		$form_id      = $this->create_form(
			wp_slash(
				'<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->'
				. '<!-- wp:pwforms/textfield '
				. wp_json_encode(
					array(
						'label'     => 'Über E-Mail 名前',
						'inputType' => 'email',
					)
				)
				. ' /-->'
			),
			array(),
			array( 'post_author' => $admin_id )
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
					'replyToField' => $reply_to_key,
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
			array(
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
			),
		);

		$response = $this->dispatch_rest(
			'POST',
			'/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $form_id,
			array( 'meta' => array( Meta_Keys::ACTIONS => $actions ) )
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$saved = $response->get_data()['meta'][ Meta_Keys::ACTIONS ] ?? array();
		$this->assertCount( 3, $saved );
		$this->assertSame( $reply_to_key, $saved[0]['settings']['replyToField'] );
		$this->assertSame( $actions[2], $saved[2] );

		$resolved = $resolver->resolve_form_actions( $form_id );
		$this->assertCount( 3, $resolved );
		$this->assertSame( $reply_to_key, $resolved[0]['settings']['replyToField'] );
		$this->assertSame( '%email%', $resolved[1]['settings']['to'] );
		$this->assertSame( $actions[2], $resolved[2] );
	}
}
