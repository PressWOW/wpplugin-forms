<?php
/**
 * Frontend assets.
 *
 * @package PressWOW\Forms\Frontend
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Frontend;

/** Registers and enqueues frontend styles and the native ESM Script Module. */
final class Asset_Loader {

	public const SCRIPT_MODULE_ID = 'pwforms-frontend';

	/** @var array{dependencies: array<int, string>, version: string}|false|null */
	private static array|false|null $frontend_asset = null;

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_styles' ) );
		add_action( 'init', array( $this, 'register_script_modules' ) );
		add_filter( 'script_module_data_' . self::SCRIPT_MODULE_ID, array( self::class, 'filter_script_module_data' ) );
	}

	/** Register the frontend and editor stylesheets for block auto-enqueueing. */
	public function register_styles(): void {
		$version = defined( 'PWFORMS_VERSION' ) ? PWFORMS_VERSION : false;
		self::register_style_asset( self::SCRIPT_MODULE_ID, 'build/frontend/style-index.css', self::frontend_style_dependencies(), $version );
		self::register_style_asset( 'pwforms-editor', 'build/editor/index.css', array( 'wp-edit-blocks', 'wp-theme' ), $version );
	}

	/** Register the frontend native ESM script module. */
	public function register_script_modules(): void {
		$asset = self::read_frontend_asset();
		if ( null === $asset ) {
			return;
		}

		wp_register_script_module( self::SCRIPT_MODULE_ID, PWFORMS_URL . 'build/frontend/index.js', $asset['dependencies'], $asset['version'] );
	}

	/**
	 * Provide REST configuration and translated frontend copy via WP Script Module data.
	 *
	 * @return array<string, mixed>
	 */
	public static function filter_script_module_data( mixed $data ): array {
		return array_merge(
			is_array( $data ) ? $data : array(),
			array(
				'restUrl'     => esc_url_raw( rest_url( 'pwforms/v1/' ) ),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				'tokenHeader' => 'X-PWForms-Token',
				'i18n'        => array(
					/* translators: 1: current step number, 2: total steps. */
					'stepOf'            => __( 'Step %1$d of %2$d', 'presswow-forms' ),
					'submitSuccess'     => __( 'Thanks. Your submission was sent.', 'presswow-forms' ),
					'validationSummary' => __( 'Please correct the highlighted fields.', 'presswow-forms' ),
					'submitError'       => __( 'The form could not be submitted.', 'presswow-forms' ),
					'confirmReset'      => __( 'Are you sure you want to empty all fields?', 'presswow-forms' ),
					'abandonDraftError' => __( 'The saved draft could not be erased. Your form has not been reset.', 'presswow-forms' ),
					'invalidRule'       => __( 'This validation rule is invalid.', 'presswow-forms' ),
				),
			)
		);
	}

	/** Enqueue frontend assets (idempotent fallback for the renderer path). */
	public static function enqueue_assets(): void {
		$asset = self::read_frontend_asset();
		if ( null === $asset ) {
			return;
		}

		if ( ! has_filter( 'script_module_data_' . self::SCRIPT_MODULE_ID, array( self::class, 'filter_script_module_data' ) ) ) {
			add_filter( 'script_module_data_' . self::SCRIPT_MODULE_ID, array( self::class, 'filter_script_module_data' ) );
		}

		wp_enqueue_script_module( self::SCRIPT_MODULE_ID, PWFORMS_URL . 'build/frontend/index.js', $asset['dependencies'], $asset['version'] );

		if ( ! wp_style_is( self::SCRIPT_MODULE_ID, 'registered' ) ) {
			self::register_style_asset( self::SCRIPT_MODULE_ID, 'build/frontend/style-index.css', self::frontend_style_dependencies(), $asset['version'] );
		}
		if ( wp_style_is( self::SCRIPT_MODULE_ID, 'registered' ) ) {
			wp_enqueue_style( self::SCRIPT_MODULE_ID );
		}
	}

	/** @param array<int, string> $deps Style dependencies. */
	private static function register_style_asset( string $handle, string $relative_path, array $deps, string|false $version ): void {
		if ( ! file_exists( PWFORMS_PATH . $relative_path ) ) {
			return;
		}
		wp_register_style( $handle, PWFORMS_URL . $relative_path, $deps, $version );
		wp_style_add_data( $handle, 'rtl', 'replace' );
	}

	/** @return array<int, string> */
	private static function frontend_style_dependencies(): array {
		if ( wp_style_is( 'wp-block-buttons', 'registered' ) && wp_style_is( 'wp-block-button', 'registered' ) ) {
			return array( 'wp-block-buttons', 'wp-block-button' );
		}

		return wp_style_is( 'wp-block-library', 'registered' ) ? array( 'wp-block-library' ) : array();
	}

	/** @return array{dependencies: array<int, string>, version: string}|null */
	private static function read_frontend_asset(): ?array {
		if ( null !== self::$frontend_asset ) {
			return false === self::$frontend_asset ? null : self::$frontend_asset;
		}

		$asset_path = PWFORMS_PATH . 'build/frontend/index.asset.php';
		if ( ! file_exists( $asset_path ) || ! file_exists( PWFORMS_PATH . 'build/frontend/index.js' ) ) {
			self::$frontend_asset = false;
			return null;
		}

		$asset = require $asset_path;
		if ( ! is_array( $asset ) || ! is_array( $asset['dependencies'] ?? null ) || ! is_string( $asset['version'] ?? null ) ) {
			self::$frontend_asset = false;
			return null;
		}

		self::$frontend_asset = array(
			'dependencies' => array_values( array_filter( $asset['dependencies'], 'is_string' ) ),
			'version'      => $asset['version'],
		);

		return self::$frontend_asset;
	}
}
