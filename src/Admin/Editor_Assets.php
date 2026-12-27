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

/**
 * Enqueues block editor assets.
 */
final class Editor_Assets {

	/**
	 * Frozen action registry shared with resolver and runner in production.
	 */
	private Action_Type_Registry $action_types;

	/**
	 * Frozen semantic validation rule registry.
	 */
	private Validation_Rule_Registry $validation_rules;

	/**
	 * Constructor.
	 *
	 * Direct callers receive isolated built-in registries for compatibility. The
	 * production container injects its request-scoped registries, which freeze at
	 * init priority 5 before block editor assets are enqueued.
	 *
	 * @param Action_Type_Registry|null      $action_types     Shared action registry.
	 * @param Validation_Rule_Registry|null $validation_rules Shared validation rule registry.
	 */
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

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue' ) );
	}

	/**
	 * Enqueue editor assets.
	 *
	 * @return void
	 */
	public function enqueue(): void {
		$asset_path = PWFORMS_PATH . 'build/editor/index.asset.php';
		if ( ! file_exists( $asset_path ) ) {
			return;
		}

		$asset        = require $asset_path;
		$action_types = $this->action_types->editor_definitions();
		foreach ( $action_types as $type => &$definition ) {
			if ( ! isset( $definition['globalSettings'] ) || ! is_array( $definition['globalSettings'] ) ) {
				continue;
			}

			$definition['globalSettings']['url'] = add_query_arg(
				array(
					'post_type' => Form_Post_Type::POST_TYPE,
					'page'      => Settings_Page::MENU_SLUG,
				),
				admin_url( 'edit.php' )
			) . '#pwforms-action-settings-' . $type;
		}
		unset( $definition );

		$config = array(
			'restNamespace'             => '/pwforms/v1',
			'formPostType'              => Form_Post_Type::POST_TYPE,
			'metaKeys'                  => array(
				'redirectUrl'    => Meta_Keys::REDIRECT_URL,
				'recipientEmail' => Meta_Keys::RECIPIENT_EMAIL,
				'emailSubject'   => Meta_Keys::EMAIL_SUBJECT,
				'labelPosition'  => Meta_Keys::LABEL_POSITION,
				'fromName'       => Meta_Keys::FROM_NAME,
				'replyToField'   => Meta_Keys::REPLY_TO_FIELD,
				'actions'        => Meta_Keys::ACTIONS,
			),
			'labelPositions'            => array( 'left', 'top', 'inside' ),
			// Definitions remain in frozen registry order. The site email values below
			// are seed data only; action-owned defaults come from these definitions.
			'actionTypes'               => $action_types,
			'validationRuleDefinitions' => $this->validation_rules->editor_definitions(),
			'siteAdminEmail'            => sanitize_email( (string) get_option( 'admin_email' ) ),
			'defaultSubject'            => __( 'New submission', 'presswow-forms' ),
		);

		wp_register_script(
			'pwforms-editor-config',
			false,
			array(),
			PWFORMS_VERSION,
			true
		);
		wp_enqueue_script( 'pwforms-editor-config' );
		wp_add_inline_script(
			'pwforms-editor-config',
			'window.pwformsEditorConfig = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT ) . ';',
			'before'
		);

		wp_enqueue_script(
			'pwforms-editor',
			PWFORMS_URL . 'build/editor/index.js',
			array_merge( array( 'pwforms-editor-config' ), $asset['dependencies'] ),
			$asset['version'],
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_set_script_translations( 'pwforms-editor', 'presswow-forms' );

		// The `pwforms-editor` style handle is registered on `init` by
		// Asset_Loader and declared as each block's `editorStyle` so WordPress
		// injects it into the canvas iframe. Enqueuing the already-registered
		// handle here covers the editor app shell and is idempotent (no double
		// file load). Fall back to registering inline if `init` has not run.
		if ( wp_style_is( 'pwforms-editor', 'registered' ) ) {
			wp_enqueue_style( 'pwforms-editor' );
		} elseif ( file_exists( PWFORMS_PATH . 'build/editor/index.css' ) ) {
			wp_enqueue_style(
				'pwforms-editor',
				PWFORMS_URL . 'build/editor/index.css',
				array( 'wp-edit-blocks', 'wp-theme' ),
				$asset['version']
			);
			wp_style_add_data( 'pwforms-editor', 'rtl', 'replace' );
		}
	}
}
