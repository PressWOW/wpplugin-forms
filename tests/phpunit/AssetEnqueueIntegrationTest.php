<?php
/**
 * Asset enqueue integration tests (W5).
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Admin\Editor_Assets;
use PressWOW\Forms\Frontend\Asset_Loader;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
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

final class AssetEnqueueIntegrationTest extends WP_UnitTestCase {

	public function test_frontend_style_registered_on_init_enqueues_when_rendered(): void {
		( new Asset_Loader() )->register_styles();

		$this->assertTrue(
			wp_style_is( 'pwforms-frontend', 'registered' ),
			'Frontend style handle should be registered on init.'
		);

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Enqueue Form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			)
		);
		update_post_meta( $form_id, Meta_Keys::LABEL_POSITION, 'top' );

		( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertTrue(
			wp_style_is( 'pwforms-frontend', 'enqueued' ),
			'Rendering a published form should enqueue the frontend stylesheet.'
		);

		$styles = wp_styles();
		$this->assertStringEndsWith(
			'build/frontend/style-index.css',
			(string) $styles->registered['pwforms-frontend']->src
		);
	}

	public function test_enqueue_assets_is_idempotent_when_handle_registered(): void {
		( new Asset_Loader() )->register_styles();

		Asset_Loader::enqueue_assets();
		Asset_Loader::enqueue_assets();

		$this->assertTrue( wp_style_is( 'pwforms-frontend', 'enqueued' ) );
		$this->assertTrue( wp_script_is( 'pwforms-frontend', 'enqueued' ) );
		$this->assertSame( 'defer', wp_scripts()->get_data( 'pwforms-frontend', 'strategy' ) );
	}

	public function test_frontend_style_only_declares_registered_button_style_dependencies(): void {
		$styles     = wp_styles();
		$registered = $styles->registered;
		$to_do      = $styles->to_do;
		$done       = $styles->done;

		try {
			wp_deregister_style( 'pwforms-frontend' );
			wp_deregister_style( 'wp-block-buttons' );
			wp_deregister_style( 'wp-block-button' );

			$this->assertTrue( wp_style_is( 'wp-block-library', 'registered' ) );

			( new Asset_Loader() )->register_styles();

			$deps = $styles->registered['pwforms-frontend']->deps;

			$this->assertSame( array( 'wp-block-library' ), $deps );
			$this->assertTrue( $styles->all_deps( array( 'pwforms-frontend' ) ) );
			foreach ( $deps as $dependency ) {
				$this->assertTrue( wp_style_is( $dependency, 'registered' ) );
			}

			wp_deregister_style( 'pwforms-frontend' );
			wp_register_style( 'wp-block-buttons', false, array(), null );
			wp_register_style( 'wp-block-button', false, array(), null );

			( new Asset_Loader() )->register_styles();

			$this->assertSame(
				array( 'wp-block-buttons', 'wp-block-button' ),
				$styles->registered['pwforms-frontend']->deps
			);
			$this->assertTrue( $styles->all_deps( array( 'pwforms-frontend' ) ) );
		} finally {
			$styles->registered = $registered;
			$styles->to_do      = $to_do;
			$styles->done       = $done;
		}
	}

	public function test_editor_assets_enqueue_real_editor_stylesheet(): void {
		( new Editor_Assets() )->enqueue();

		$this->assertTrue(
			wp_style_is( 'pwforms-editor', 'enqueued' ),
			'Editor stylesheet should be enqueued by enqueue_block_editor_assets.'
		);

		$styles = wp_styles();
		$src    = (string) $styles->registered['pwforms-editor']->src;

		$this->assertStringEndsWith(
			'build/editor/index.css',
			$src,
			'Editor stylesheet must point at the emitted build/editor/index.css, not style-index.css.'
		);
		$this->assertStringNotContainsString( 'style-index.css', $src );
	}

	public function test_editor_config_exports_frozen_registry_definitions_in_order(): void {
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

		$config = $this->editor_config();
		$this->assertSame( array( 'webhook', 'fixture-ai', 'email' ), array_keys( $config['actionTypes'] ) );
		$this->assertSame( 'fixture-ai', $config['actionTypes']['fixture-ai']['type'] );
		$this->assertSame( 'Classify %Message%', $config['actionTypes']['fixture-ai']['defaults']['prompt'] );
		$this->assertSame( 'GET', $config['actionTypes']['webhook']['defaults']['method'] );
		$this->assertSame( '', $config['actionTypes']['email']['defaults']['to'] );
		$this->assertArrayHasKey( 'siteAdminEmail', $config );
	}

	public function test_editor_config_exports_json_safe_validation_rule_definitions(): void {
		add_filter(
			'pwforms_validation_rule_definitions',
			static function ( array $definitions ): array {
				$definitions['unsafe'] = array(
					'type'               => 'unsafe',
					'label'              => 'Unsafe',
					'description'        => '',
					'supportedFields'    => array( 'text' ),
					'singleton'          => true,
					'mandatory'          => static fn(): bool => false,
					'parameterSchema'    => array(
						'properties'           => array(),
						'required'             => array(),
						'additionalProperties' => false,
					),
					'compiler'           => 'unsafe',
					'defaultMessage'     => static fn(): string => 'Unsafe.',
					'editor'             => array( 'callback' => static fn() => null ),
				);
				$invalid_utf8_schema                       = $definitions['required'];
				$invalid_utf8_schema['type']               = 'invalid_utf8_schema';
				$invalid_utf8_schema['label']              = 'Invalid UTF-8 schema';
				$invalid_utf8_schema['compiler']           = 'invalid_utf8_schema';
				$invalid_utf8_schema['parameterSchema']    = array(
					'properties'           => array(
						'value' => array(
							'type'    => 'string',
							'enum'    => array( "\xC3\x28" ),
							'default' => "\xC3\x28",
						),
					),
					'required'             => array(),
					'additionalProperties' => false,
				);
				$definitions['invalid_utf8_schema']        = $invalid_utf8_schema;
				$invalid_utf8_key_schema                    = $definitions['required'];
				$invalid_utf8_key_schema['type']            = 'invalid_utf8_key_schema';
				$invalid_utf8_key_schema['label']           = 'Invalid UTF-8 key schema';
				$invalid_utf8_key_schema['compiler']        = 'invalid_utf8_key_schema';
				$invalid_utf8_key_schema['parameterSchema'] = array(
					'properties'           => array(
						'value' => array(
							'type'    => 'boolean',
							'coerce'  => 'php_boolean',
							'default' => array( "\xC3\x28" => true ),
						),
					),
					'required'             => array(),
					'additionalProperties' => false,
				);
				$definitions['invalid_utf8_key_schema'] = $invalid_utf8_key_schema;

				return $definitions;
			}
		);

		$validation_rules = new Validation_Rule_Registry();
		$validation_rules->freeze();

		( new Editor_Assets( validation_rules: $validation_rules ) )->enqueue();

		$config = $this->editor_config();
		$this->assertSame( 'required', $config['validationRuleDefinitions']['required']['type'] );
		$this->assertSame( 'This field is required.', $config['validationRuleDefinitions']['required']['defaultMessage'] );
		$this->assertArrayNotHasKey( 'sanitizeParameters', $config['validationRuleDefinitions']['required'] );
		$this->assertArrayHasKey( 'parameterSchema', $config['validationRuleDefinitions']['required'] );
		$this->assertArrayNotHasKey( 'unsafe', $config['validationRuleDefinitions'] );
		$this->assertArrayNotHasKey( 'invalid_utf8_schema', $config['validationRuleDefinitions'] );
		$this->assertArrayNotHasKey( 'invalid_utf8_key_schema', $config['validationRuleDefinitions'] );
		$this->assertNotFalse( wp_json_encode( $config['validationRuleDefinitions'] ) );

		remove_all_filters( 'pwforms_validation_rule_definitions' );
	}

	/**
	 * Decode the inline editor configuration registered by Editor_Assets.
	 *
	 * @return array<string, mixed>
	 */
	private function editor_config(): array {
		$inline = wp_scripts()->get_data( 'pwforms-editor-config', 'before' );
		$source = is_array( $inline ) ? implode( '', $inline ) : (string) $inline;
		$prefix = 'window.pwformsEditorConfig = ';
		$start  = strrpos( $source, $prefix );
		$this->assertIsInt( $start );
		$json   = substr( $source, $start + strlen( $prefix ) );
		$json   = substr( $json, 0, -1 );
		$config = json_decode( $json, true );

		$this->assertIsArray( $config );

		return $config;
	}
}
