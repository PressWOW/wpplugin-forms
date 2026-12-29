<?php
/**
 * Block registrar.
 *
 * @package PressWOW\Forms\Blocks
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Blocks;

use PressWOW\Forms\PostTypes\Form_Post_Type;

/** Registers plugin blocks. */
final class Block_Registrar {

	public const CATEGORY_SLUG = 'pwforms';

	public function __construct(
		private Form_Block $form_block
	) {}

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_blocks' ) );
		add_filter( 'block_categories_all', array( $this, 'register_block_category' ), 10, 2 );
		add_filter( 'allowed_block_types_all', array( $this, 'scope_form_blocks_to_form_editor' ), 100, 2 );
	}

	public function register_blocks(): void {
		$registry_file = PWFORMS_PATH . 'generated/block-registry.php';
		if ( ! is_file( $registry_file ) ) {
			_doing_it_wrong( __METHOD__, 'The generated block registry is missing. Run scripts/generate-metadata-registries from the engineering workspace.', esc_html( PWFORMS_VERSION ) );
			return;
		}

		$registry = require $registry_file;
		if ( ! is_array( $registry ) || 1 !== ( $registry['version'] ?? null ) || ! is_array( $registry['collections'] ?? null ) ) {
			_doing_it_wrong( __METHOD__, 'The generated block registry is invalid. Run scripts/generate-metadata-registries from the engineering workspace.', esc_html( PWFORMS_VERSION ) );
			return;
		}

		foreach ( $registry['collections'] as $collection ) {
			if ( ! $this->is_valid_collection( $collection ) ) {
				_doing_it_wrong( __METHOD__, 'The generated block registry contains an invalid collection.', esc_html( PWFORMS_VERSION ) );
				return;
			}

			$collection_path = PWFORMS_PATH . trailingslashit( $collection['path'] );
			wp_register_block_metadata_collection( $collection_path, PWFORMS_PATH . $collection['manifest'] );

			foreach ( $collection['blocks'] as $block ) {
				$block_name = $block['directory'];
				$args       = array();

				if ( 'form' === $block_name ) {
					$args['render_callback'] = array( $this->form_block, 'render_callback' );
				} elseif ( in_array( $block_name, Field_Markup::FIELD_BLOCKS, true ) ) {
					$args['render_callback'] = array( Field_Markup::class, 'render_block_callback' );
				}

				register_block_type( $collection_path . $block_name, $args );
			}
		}
	}

	private function is_valid_collection( mixed $collection ): bool {
		if ( ! is_array( $collection ) || ! is_string( $collection['path'] ?? null ) || ! is_string( $collection['manifest'] ?? null ) || ! is_file( PWFORMS_PATH . $collection['manifest'] ) || ! is_array( $collection['blocks'] ?? null ) ) {
			return false;
		}

		return ! array_any(
			$collection['blocks'],
			static fn( mixed $block ): bool => ! is_array( $block ) || ! is_string( $block['directory'] ?? null )
		);
	}

	/** @return array<array<string, mixed>> */
	public function register_block_category( mixed $categories, mixed $context = null ): array {
		unset( $context );

		$categories = is_array( $categories ) ? $categories : array();
		array_unshift(
			$categories,
			array(
				'slug'  => self::CATEGORY_SLUG,
				'title' => __( 'Forms', 'presswow-forms' ),
				'icon'  => 'feedback',
			)
		);

		return $categories;
	}

	/**
	 * Scope the page + field blocks to the form editor and hide them elsewhere.
	 *
	 * @return bool|string[]
	 */
	public function scope_form_blocks_to_form_editor( mixed $allowed_block_types, mixed $block_editor_context = null ): bool|array {
		if ( false === $allowed_block_types ) {
			return false;
		}
		if ( true !== $allowed_block_types && ! is_array( $allowed_block_types ) ) {
			return true;
		}

		$is_form_editor = $block_editor_context instanceof \WP_Block_Editor_Context
			&& ! empty( $block_editor_context->post )
			&& Form_Post_Type::POST_TYPE === $block_editor_context->post->post_type;

		if ( true === $allowed_block_types ) {
			$allowed_block_types = array_keys( \WP_Block_Type_Registry::get_instance()->get_all_registered() );
		}

		$excluded = $is_form_editor
			? array( 'pwforms/form' )
			: array_merge(
				array( 'pwforms/page' ),
				array_map( static fn( string $slug ): string => 'pwforms/' . $slug, Field_Markup::FIELD_BLOCKS )
			);

		return array_values( array_diff( $allowed_block_types, $excluded ) );
	}
}
