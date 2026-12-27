<?php
/**
 * Frontend assets.
 *
 * @package PressWOW\Forms\Frontend
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Frontend;

/**
 * Loads frontend assets.
 */
final class Asset_Loader {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_styles' ) );
	}

	/**
	 * Register the form stylesheets so they can be auto-enqueued by blocks.
	 *
	 * Registered on `init` (before the editor renders). Two handles are exposed:
	 *
	 * - `pwforms-frontend` — declared as the `pwforms/form` block `style` in
	 *   `blocks/form/block.json`, so WordPress enqueues it on the front end
	 *   whenever the embed is present. Its registered dependencies follow core's
	 *   active block-style mode: individual Button block styles when available,
	 *   otherwise the combined block-library stylesheet.
	 * - `pwforms-editor` — declared as each block's `editorStyle`, so WordPress
	 *   injects it into the block-editor canvas iframe (`.editor-styles-wrapper`)
	 *   and the field previews render styled. This is the same emitted
	 *   stylesheet the editor app shell enqueues (`Editor_Assets`), so the
	 *   enqueue is idempotent and there is no double file load.
	 *
	 * @return void
	 */
	public function register_styles(): void {
		$version = defined( 'PWFORMS_VERSION' ) ? PWFORMS_VERSION : false;

		if ( file_exists( PWFORMS_PATH . 'build/frontend/style-index.css' ) ) {
			wp_register_style(
				'pwforms-frontend',
				PWFORMS_URL . 'build/frontend/style-index.css',
				self::frontend_style_dependencies(),
				$version
			);
			wp_style_add_data( 'pwforms-frontend', 'rtl', 'replace' );
		}

		if ( file_exists( PWFORMS_PATH . 'build/editor/index.css' ) ) {
			wp_register_style(
				'pwforms-editor',
				PWFORMS_URL . 'build/editor/index.css',
				array( 'wp-edit-blocks', 'wp-theme' ),
				$version
			);
			wp_style_add_data( 'pwforms-editor', 'rtl', 'replace' );
		}
	}

	/**
	 * Resolve the registered core styles that provide Button block presentation.
	 *
	 * Core registers the individual block handles only when separate core block
	 * assets are enabled. In the combined mode their CSS lives in
	 * `wp-block-library`, so listing the individual handles as dependencies would
	 * leave `pwforms-frontend` with missing dependencies.
	 *
	 * @return array<int, string>
	 */
	private static function frontend_style_dependencies(): array {
		if (
			wp_style_is( 'wp-block-buttons', 'registered' )
			&& wp_style_is( 'wp-block-button', 'registered' )
		) {
			return array( 'wp-block-buttons', 'wp-block-button' );
		}

		if ( wp_style_is( 'wp-block-library', 'registered' ) ) {
			return array( 'wp-block-library' );
		}

		return array();
	}

	/**
	 * Enqueue frontend assets.
	 *
	 * Belt-and-braces fallback for the renderer path. Enqueuing the already
	 * registered `pwforms-frontend` handle is idempotent, so this is safe even
	 * when the block already auto-enqueued the stylesheet.
	 *
	 * @return void
	 */
	public static function enqueue_assets(): void {
		$asset_path = PWFORMS_PATH . 'build/frontend/index.asset.php';
		if ( ! file_exists( $asset_path ) ) {
			return;
		}

		$asset = require $asset_path;

		wp_enqueue_script(
			'pwforms-frontend',
			PWFORMS_URL . 'build/frontend/index.js',
			$asset['dependencies'],
			$asset['version'],
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_set_script_translations( 'pwforms-frontend', 'presswow-forms' );

		// Localize the REST nonce for origin assurance. The submissions endpoint
		// stays public (__return_true); the nonce is sent as X-WP-Nonce so core
		// attaches the logged-in user and asserts same-origin for authenticated
		// users. It never blocks legitimate logged-out submissions.
		wp_localize_script(
			'pwforms-frontend',
			'pwformsSettings',
			array(
				'restUrl'     => esc_url_raw( rest_url( 'pwforms/v1/' ) ),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				'tokenHeader' => 'X-PWForms-Token',
				'i18n'        => array(
					/* translators: 1: current step number, 2: total steps. */
					'stepOf' => __( 'Step %1$d of %2$d', 'presswow-forms' ),
				),
			)
		);

		wp_enqueue_style( 'wp-block-buttons' );
		wp_enqueue_style( 'wp-block-button' );

		if ( wp_style_is( 'pwforms-frontend', 'registered' ) ) {
			wp_enqueue_style( 'pwforms-frontend' );
		} elseif ( file_exists( PWFORMS_PATH . 'build/frontend/style-index.css' ) ) {
			wp_enqueue_style(
				'pwforms-frontend',
				PWFORMS_URL . 'build/frontend/style-index.css',
				self::frontend_style_dependencies(),
				$asset['version']
			);
		}
	}
}
