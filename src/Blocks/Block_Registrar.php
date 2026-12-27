<?php
/**
 * Block registrar.
 *
 * @package PressWOW\Forms\Blocks
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Blocks;

use PressWOW\Forms\PostTypes\Form_Post_Type;

/**
 * Registers plugin blocks.
 */
final class Block_Registrar {

	public const CATEGORY_SLUG = 'pwforms';

	/**
	 * Constructor.
	 *
	 * @param Form_Block           $form_block     Form block renderer.
	 * @param Field_Block_Renderer $field_renderer Field block renderer.
	 */
	public function __construct(
		private Form_Block $form_block,
		private Field_Block_Renderer $field_renderer
	) {}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_blocks' ) );
		add_filter( 'block_categories_all', array( $this, 'register_block_category' ), 10, 2 );
		add_filter( 'allowed_block_types_all', array( $this, 'scope_form_blocks_to_form_editor' ), 100, 2 );
	}

	/**
	 * Register plugin blocks.
	 *
	 * @return void
	 */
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
				} elseif ( in_array( $block_name, Field_Block_Renderer::FIELD_BLOCKS, true ) ) {
					$args['render_callback'] = array( $this->field_renderer, 'render_callback' );
				}

				register_block_type( $collection_path . $block_name, $args );
			}
		}
	}

	/**
	 * Validate one generated collection descriptor before using its paths.
	 *
	 * @param mixed $collection Collection descriptor.
	 */
	private function is_valid_collection( mixed $collection ): bool {
		if ( ! is_array( $collection ) || ! is_string( $collection['path'] ?? null ) || ! is_string( $collection['manifest'] ?? null ) || ! is_file( PWFORMS_PATH . $collection['manifest'] ) || ! is_array( $collection['blocks'] ?? null ) ) {
			return false;
		}

		foreach ( $collection['blocks'] as $block ) {
			if ( ! is_array( $block ) || ! is_string( $block['directory'] ?? null ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Register the Forms block category.
	 *
	 * @param mixed $categories Existing categories.
	 * @param mixed $context    Editor context.
	 * @return array<array<string, mixed>>
	 */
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
	 * Form-only block slugs that may only appear inside the form editor.
	 *
	 * The `pwforms/form` embed block is the inverse: usable everywhere except
	 * inside the form editor (to prevent recursive embeds). The `pwforms/page`
	 * container is added separately so the same list can stay focused on the
	 * field/button blocks for the supports/example contracts that reuse it.
	 *
	 * @var string[]
	 */
	private const FORM_ONLY_BLOCKS = array(
		'pwforms/textfield',
		'pwforms/textarea',
		'pwforms/single-checkbox',
		'pwforms/multiple-checkboxes',
		'pwforms/radio-buttons',
		'pwforms/dropdown',
		'pwforms/buttons',
		'pwforms/button',
		'pwforms/submit-button',
	);

	/**
	 * Scope the page + field blocks to the form editor and hide them elsewhere.
	 *
	 * Saved-tree correctness now rests on the block model: field blocks declare
	 * `ancestor: ["pwforms/page"]` and the page declares `allowedBlocks`, so a
	 * field can never be nested outside a page regardless of how the editor was
	 * reached (this fixes the in-place "Edit form" switch bug at the block level).
	 *
	 * This filter is therefore reduced to inserter hygiene — the canonical core
	 * mechanism for context-scoped inserter contents. Inside the form editor the
	 * page + field blocks are available (and the recursive `pwforms/form` embed is
	 * removed); on every other post, page, or template the `pwforms/page` block
	 * and the form-only blocks are removed from the inserter so they only surface
	 * in a valid context.
	 *
	 * @param mixed $allowed_block_types  Allowed block type slugs, or a boolean for all/none.
	 * @param mixed $block_editor_context Current block editor context.
	 * @return bool|string[]
	 */
	public function scope_form_blocks_to_form_editor( mixed $allowed_block_types, mixed $block_editor_context = null ): bool|array {
		// Nothing to do when the context already disallows every block.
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

		if ( $is_form_editor ) {
			// In the form editor, keep the page + field blocks but drop the
			// recursive embed block.
			return array_values( array_diff( $allowed_block_types, array( 'pwforms/form' ) ) );
		}

		// Everywhere else, hide the page container and the form-only blocks from
		// the inserter.
		return array_values(
			array_diff(
				$allowed_block_types,
				array_merge( array( 'pwforms/page' ), self::FORM_ONLY_BLOCKS )
			)
		);
	}
}
