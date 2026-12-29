<?php
/**
 * Editor assets.
 *
 * @package PressWOW\Forms\Admin
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Admin;

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Validation\Validation_Rule_Registry;

/** Enqueues block editor assets. */
final class Editor_Assets {

	private Action_Type_Registry $action_types;
	private Validation_Rule_Registry $validation_rules;

	public function __construct(
		?Action_Type_Registry $action_types = null,
		?Validation_Rule_Registry $validation_rules = null
	) {
		$this->action_types     = $action_types ?? Action_Type_Registry::default_frozen();
		$this->validation_rules = $validation_rules ?? new Validation_Rule_Registry();
		if ( null === $validation_rules ) {
			$this->validation_rules->freeze();
		}
	}

	public function register_hooks(): void {
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue' ) );
	}

	public function enqueue(): void {
		$asset_path = PWFORMS_PATH . 'build/editor/index.asset.php';
		if ( ! file_exists( $asset_path ) ) {
			return;
		}

		$asset        = require $asset_path;
		$action_types = $this->action_types->editor_definitions();
		$settings_url = add_query_arg(
			array(
				'post_type' => Form_Post_Type::POST_TYPE,
				'page'      => Settings_Page::MENU_SLUG,
			),
			admin_url( 'edit.php' )
		);

		foreach ( $action_types as $type => &$definition ) {
			if ( is_array( $definition['globalSettings'] ?? null ) ) {
				$definition['globalSettings']['url'] = $settings_url . '#pwforms-action-settings-' . $type;
			}
		}
		unset( $definition );

		$config = array(
			'restNamespace'             => '/pwforms/v1',
			'formPostType'              => Form_Post_Type::POST_TYPE,
			'metaKeys'                  => array(
				'redirectUrl'   => Meta_Keys::REDIRECT_URL,
				'labelPosition' => Meta_Keys::LABEL_POSITION,
				'actions'       => Meta_Keys::ACTIONS,
			),
			'labelPositions'            => array( 'left', 'top', 'inside' ),
			'actionTypes'               => $action_types,
			'validationRuleDefinitions' => $this->validation_rules->editor_definitions(),
			'siteAdminEmail'            => sanitize_email( (string) get_option( 'admin_email' ) ),
			'defaultSubject'            => __( 'New submission', 'presswow-forms' ),
		);

		wp_enqueue_script(
			'pwforms-editor',
			PWFORMS_URL . 'build/editor/index.js',
			$asset['dependencies'],
			$asset['version'],
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_add_inline_script(
			'pwforms-editor',
			'window.pwformsEditorConfig = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT ) . ';',
			'before'
		);
		wp_set_script_translations( 'pwforms-editor', 'presswow-forms' );

		if ( wp_style_is( 'pwforms-editor', 'registered' ) ) {
			wp_enqueue_style( 'pwforms-editor' );
		} elseif ( file_exists( PWFORMS_PATH . 'build/editor/index.css' ) ) {
			wp_enqueue_style( 'pwforms-editor', PWFORMS_URL . 'build/editor/index.css', array( 'wp-edit-blocks', 'wp-theme' ), $asset['version'] );
			wp_style_add_data( 'pwforms-editor', 'rtl', 'replace' );
		}
	}
}
