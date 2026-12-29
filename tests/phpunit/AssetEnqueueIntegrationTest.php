<?php
/**
 * Asset enqueue and editor config integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Admin\Editor_Assets;
use PressWOW\Forms\Frontend\Asset_Loader;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Actions\Email_Action;
use PressWOW\Forms\Services\Actions\Webhook_Action;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Validation\Validation_Rule_Registry;

final class AssetEnqueueIntegrationTest extends Integration_Test_Case {

	public function test_frontend_assets_register_and_enqueue_script_module_on_form_render(): void {
		$loader = new Asset_Loader();
		$loader->register_styles();
		$loader->register_script_modules();
		$this->assertTrue( wp_style_is( Asset_Loader::SCRIPT_MODULE_ID, 'registered' ) );
		$this->assertSame( 'replace', wp_styles()->get_data( Asset_Loader::SCRIPT_MODULE_ID, 'rtl' ) );

		$form_id = $this->create_form(
			'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			array( Meta_Keys::LABEL_POSITION => 'top' )
		);

		try {
			( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

			$this->assertTrue( wp_style_is( Asset_Loader::SCRIPT_MODULE_ID, 'enqueued' ) );
			$this->assertStringEndsWith( 'build/frontend/style-index.css', (string) wp_styles()->registered[ Asset_Loader::SCRIPT_MODULE_ID ]->src );

			Asset_Loader::enqueue_assets();
			Asset_Loader::enqueue_assets();
			$this->assertContains( Asset_Loader::SCRIPT_MODULE_ID, wp_script_modules()->get_queue() );
			$this->assertFalse( wp_script_is( Asset_Loader::SCRIPT_MODULE_ID, 'enqueued' ) );

			$data = apply_filters( 'script_module_data_' . Asset_Loader::SCRIPT_MODULE_ID, array() );
			$this->assertIsArray( $data );
			$this->assertStringEndsWith( '/pwforms/v1/', (string) ( $data['restUrl'] ?? '' ) );
			$this->assertNotSame( '', (string) ( $data['nonce'] ?? '' ) );
			$this->assertSame( 'X-PWForms-Token', $data['tokenHeader'] ?? null );
			foreach ( array( 'stepOf', 'submitSuccess', 'validationSummary', 'submitError', 'confirmReset', 'abandonDraftError', 'invalidRule' ) as $key ) {
				$this->assertNotSame( '', (string) ( $data['i18n'][ $key ] ?? '' ), "Missing i18n key {$key}" );
			}

			ob_start();
			wp_script_modules()->print_script_module_data();
			$printed = (string) ob_get_clean();
			$this->assertStringContainsString( 'id="wp-script-module-data-pwforms-frontend"', $printed );
		} finally {
			wp_dequeue_script_module( Asset_Loader::SCRIPT_MODULE_ID );
		}
	}

	public function test_frontend_style_declares_only_registered_button_dependencies(): void {
		$styles     = wp_styles();
		$registered = $styles->registered;
		$to_do      = $styles->to_do;
		$done       = $styles->done;

		try {
			wp_deregister_style( 'pwforms-frontend' );
			wp_deregister_style( 'wp-block-buttons' );
			wp_deregister_style( 'wp-block-button' );

			( new Asset_Loader() )->register_styles();
			$this->assertSame( array( 'wp-block-library' ), $styles->registered['pwforms-frontend']->deps );
			$this->assertTrue( $styles->all_deps( array( 'pwforms-frontend' ) ) );

			wp_deregister_style( 'pwforms-frontend' );
			wp_register_style( 'wp-block-buttons', false, array(), null );
			wp_register_style( 'wp-block-button', false, array(), null );

			( new Asset_Loader() )->register_styles();
			$this->assertSame( array( 'wp-block-buttons', 'wp-block-button' ), $styles->registered['pwforms-frontend']->deps );
			$this->assertTrue( $styles->all_deps( array( 'pwforms-frontend' ) ) );
		} finally {
			$styles->registered = $registered;
			$styles->to_do      = $to_do;
			$styles->done       = $done;
		}
	}

	public function test_editor_assets_enqueue_stylesheet_and_frozen_action_definitions(): void {
		$fixture  = new class() extends Action_Type {
			public function type(): string {
				return 'fixture-ai';
			}

			public function definition(): array {
				return array(
					'label'       => 'Fixture AI',
					'description' => 'Produces a sentiment field.',
					'icon'        => 'admin-generic',
					'defaults'    => array(
						'prompt'      => 'Classify %Message%',
						'outputField' => 'Sentiment',
					),
					'controls'    => array(
						array(
							'key'          => 'prompt',
							'type'         => 'textarea',
							'label'        => 'Prompt',
							'placeholders' => true,
						),
						array(
							'key'   => 'outputField',
							'type'  => 'output_name',
							'label' => 'Output field',
						),
					),
					'outputs'     => array(
						'result' => array(
							'nameSetting' => 'outputField',
							'type'        => 'string',
						),
					),
				);
			}

			public function sanitize( array $config ): array {
				return $config;
			}

			public function run( array $config, Action_Context $context ): Action_Result {
				unset( $config, $context );
				return Action_Result::ok();
			}
		};
		$registry = new Action_Type_Registry(
			array(
				new Webhook_Action(),
				$fixture,
				new Email_Action( new Email_Service() ),
			)
		);
		$registry->freeze();

		( new Editor_Assets( $registry ) )->enqueue();

		$this->assertTrue( wp_style_is( 'pwforms-editor', 'enqueued' ) );
		$src = (string) wp_styles()->registered['pwforms-editor']->src;
		$this->assertStringEndsWith( 'build/editor/index.css', $src );
		$this->assertStringNotContainsString( 'style-index.css', $src );

		$config = $this->editor_config();
		$this->assertSame( array( 'webhook', 'fixture-ai', 'email' ), array_keys( $config['actionTypes'] ) );
		$this->assertSame( 'Classify %Message%', $config['actionTypes']['fixture-ai']['defaults']['prompt'] );
		$this->assertSame( 'GET', $config['actionTypes']['webhook']['defaults']['method'] );
		$this->assertArrayHasKey( 'siteAdminEmail', $config );
	}

	public function test_editor_config_exports_json_safe_validation_rules_with_mandatory_ids(): void {
		$this->track_filter(
			'pwforms_validation_rule_definitions',
			static function ( array $definitions ): array {
				$definitions['unsafe']               = array_merge(
					$definitions['required'],
					array(
						'type'     => 'unsafe',
						'compiler' => 'unsafe',
						'editor'   => array( 'callback' => static fn() => null ),
					)
				);
				$definitions['invalid_utf8_schema'] = array_merge(
					$definitions['required'],
					array(
						'type'            => 'invalid_utf8_schema',
						'compiler'        => 'invalid_utf8_schema',
						'parameterSchema' => array(
							'properties'           => array(
								'value' => array(
									'type'    => 'string',
									'enum'    => array( "\xC3\x28" ),
									'default' => "\xC3\x28",
								),
							),
							'required'             => array(),
							'additionalProperties' => false,
						),
					)
				);
				return $definitions;
			}
		);

		$validation_rules = new Validation_Rule_Registry();
		$validation_rules->freeze();

		( new Editor_Assets( validation_rules: $validation_rules ) )->enqueue();

		$rules = $this->editor_config()['validationRuleDefinitions'];
		$this->assertSame( 'required', $rules['required']['type'] );
		$this->assertArrayHasKey( 'parameterSchema', $rules['required'] );
		$this->assertArrayNotHasKey( 'sanitizeParameters', $rules['required'] );
		$this->assertArrayNotHasKey( 'mandatoryId', $rules['required'] );
		$this->assertSame( 'mandatory-email-format', $rules['email_format']['mandatoryId'] ?? null );
		$this->assertArrayNotHasKey( 'unsafe', $rules );
		$this->assertArrayNotHasKey( 'invalid_utf8_schema', $rules );
		$this->assertNotFalse( wp_json_encode( $rules ) );
	}

	/** @return array<string, mixed> */
	private function editor_config(): array {
		$inline = wp_scripts()->get_data( 'pwforms-editor', 'before' );
		$source = is_array( $inline ) ? implode( '', $inline ) : (string) $inline;
		$prefix = 'window.pwformsEditorConfig = ';
		$start  = strrpos( $source, $prefix );
		$this->assertIsInt( $start );
		$json   = substr( $source, $start + strlen( $prefix ), -1 );
		$config = json_decode( $json, true );
		$this->assertIsArray( $config );

		return $config;
	}
}
