<?php
/**
 * Form renderer.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

use PressWOW\Forms\Blocks\Button_Accessibility;
use PressWOW\Forms\Blocks\Field_Markup;
use PressWOW\Forms\Frontend\Asset_Loader;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Formulas\Field_Default_Resolver;
use PressWOW\Forms\Services\Visibility\Visibility_Schema;

/**
 * Renders form posts.
 */
final class Form_Renderer {

	/** @var array<string, array<string, mixed>> */
	private array $render_fields           = array();
	private ?string $nested_label_position = null;

	private Field_Default_Resolver $default_resolver;
	private Render_Generation_Token $render_generation;

	/** @var array<int, array<string, mixed>> */
	private array $visibility_descriptors = array();

	/**
	 * Unique prefix for the form instance currently being rendered.
	 *
	 * @var string
	 */
	private string $error_id_prefix = 'pwforms';

	/** Number of authored pages in the current render. */
	private int $render_page_count = 1;

	/** Document-order page position whose child blocks are being rendered. */
	private ?int $render_page_position = null;

	/**
	 * Constructor.
	 *
	 * @param Form_Schema_Parser         $schema_parser   Form schema parser.
	 * @param Field_Default_Resolver|null $default_resolver Formula resolver.
	 */
	public function __construct(
		private Form_Schema_Parser $schema_parser,
		?Field_Default_Resolver $default_resolver = null,
		?Render_Generation_Token $render_generation = null
	) {
		$this->default_resolver  = $default_resolver ?? new Field_Default_Resolver();
		$this->render_generation = $render_generation ?? new Render_Generation_Token(
			new Response_Schema_Snapshot( $this->schema_parser ),
			new Embed_Settings_Resolver()
		);
	}

	/**
	 * Render a form by ID.
	 *
	 * @param int                  $form_id         Form post ID.
	 * @param bool                 $is_preview      Whether this is editor/admin preview.
	 * @param bool                 $first_page_only Whether to render ONLY the first page. Honoured
	 *                                              only in preview (point 5): the embed editor
	 *                                              preview shows a single, clear page instead of
	 *                                              every page stacked. The public frontend ignores
	 *                                              it, so the full multi-step form always renders.
	 * @param int                  $source_id       Host post ID this embed lives on (WX-3, non-secret),
	 *                                              emitted as data-pwforms-source-id. 0 = omit.
	 * @param string               $embed_id        This embed's persisted UUID (WX-3), emitted as
	 *                                              data-pwforms-embed-id. '' = omit.
	 * @param array<string, mixed> $attributes      The embed block's OWN (trusted, saved) attributes.
	 *                                              When `overrideLabelPosition` is set, its `labelPosition`
	 *                                              replaces the form default for the rendered
	 *                                              `.pwforms-form--label-*` class on BOTH the editor preview
	 *                                              AND the public frontend (WX-3). Visual only; the
	 *                                              submission round-trip is resolved separately server-side.
	 * @param bool                 $allow_rendered_host Whether public host provenance may fall back to the
	 *                                              rendered WordPress post when the block was injected via
	 *                                              template parts or theme filters without saved post content.
	 * @return string
	 */
	public function render(
		int $form_id,
		bool $is_preview = false,
		bool $first_page_only = false,
		int $source_id = 0,
		string $embed_id = '',
		array $attributes = array(),
		bool $allow_rendered_host = false
	): string {
		$form = get_post( $form_id );
		if ( ! $form instanceof \WP_Post || Form_Post_Type::POST_TYPE !== $form->post_type ) {
			return $is_preview ? $this->preview_message( __( 'Select a published form.', 'presswow-forms' ) ) : '';
		}

		if ( 'publish' !== $form->post_status && ! $is_preview ) {
			return '';
		}

		Asset_Loader::enqueue_assets();
		$this->error_id_prefix = wp_unique_id( 'pwforms-' . $form_id . '-' );

		$label_position = $this->normalize_label_position( (string) get_post_meta( $form_id, Meta_Keys::LABEL_POSITION, true ) );

		// Per-embed label-position override (WX-3): when this placement overrides
		// the label position, the rendered `.pwforms-form--label-*` class — which is
		// what positions the labels visually — must reflect the OVERRIDE on BOTH the
		// editor preview AND the public frontend, otherwise the published page keeps
		// the form's default position (the reported bug). The override attributes
		// come from the embed block's OWN attributes, which are saved post content
		// authored by an edit_post-capable user (block.json save attributes), so they
		// are trusted editor content — fine to read directly at render time. This is
		// purely visual; the submission round-trip (recipients/redirect/actions) is
		// still resolved separately and server-side via Embed_Settings_Resolver from
		// the trusted source_id/embed_id, never from the request body. The value is
		// re-clamped through normalize_label_position() (left/top/inside).
		if ( ! empty( $attributes['overrideLabelPosition'] ) ) {
			$label_position = $this->normalize_label_position( (string) ( $attributes['labelPosition'] ?? 'left' ) );
		}

		// Embed editor preview (point 5): render ONLY the first page so authors see
		// one compact page with a badge rather than every page stacked together. A
		// single-page or un-paged form previews exactly as it submits (render_page()
		// wraps the implicit page 0). The frontend never sets $first_page_only, so
		// the real form always renders in full.
		if ( $is_preview && $first_page_only ) {
			return $this->render_first_page_preview( $form_id, $label_position );
		}

		$public_generation = $is_preview ? null : $this->render_generation->capture( $form_id, $source_id, $embed_id, '', $allow_rendered_host );
		if ( ! $is_preview && ! $public_generation instanceof Verified_Render_Generation ) {
			return $this->unavailable_message();
		}
		if ( $public_generation instanceof Verified_Render_Generation ) {
			$this->render_fields = $public_generation->snapshot['schema'];
			$blocks              = $public_generation->snapshot['blocks'];
			$label_position      = $public_generation->placement->effective_settings['label_position'];
		} else {
			try {
				$blocks              = $this->schema_parser->parse_form_blocks( $form_id );
				$this->render_fields = $this->schema_parser->parse_blocks( $blocks );
			} catch ( \RuntimeException ) {
				return $this->preview_message( __( 'This form contains an unavailable synced pattern.', 'presswow-forms' ) );
			}
		}

		// Derive each field's key from its label and write it back into the
		// parsed block tree BEFORE rendering. The same Field_Key::assign pass
		// keys the submission schema in Form_Schema_Parser, in the same document
		// order, so the input `name` emitted here always equals the schema key.
		// Injecting the key (rather than tracking a cursor) keeps fields nested
		// in core blocks — e.g. a core/group rendered via render_block() —
		// consistent too, because those carry the injected key as well.
		$blocks                       = $this->apply_resolved_defaults( $this->inject_field_keys( $blocks ) );
		$visibility_schema            = new Visibility_Schema( $blocks );
		$blocks                       = $visibility_schema->blocks();
		$this->visibility_descriptors = $visibility_schema->descriptors();
		$page_blocks                  = array_values(
			array_filter(
				$blocks,
				static fn( array $block ): bool => 'pwforms/page' === (string) ( $block['blockName'] ?? '' )
			)
		);
		$this->render_page_count      = empty( $page_blocks ) ? 1 : count( $page_blocks );
		$this->render_page_position   = empty( $page_blocks ) ? 0 : null;
		$html                         = $this->render_blocks( $blocks, $label_position );
		$this->render_page_count      = 1;
		$this->render_page_position   = null;

		if ( '' === trim( $html ) ) {
			$html = $this->preview_message( __( 'This form has no fields yet.', 'presswow-forms' ) );
		}

		$classes = 'pwforms-form pwforms-form--label-' . $label_position;
		if ( $is_preview ) {
			$classes .= ' pwforms-form--preview';
		}
		$generation_token = $public_generation instanceof Verified_Render_Generation
			? $this->render_generation->issue_verified( $form_id, $source_id, $embed_id, $public_generation )
			: '';

		ob_start();
		?>
		<form
			class="<?php echo esc_attr( $classes ); ?>"
			aria-label="<?php echo esc_attr( $this->form_accessible_name( $form_id ) ); ?>"
			data-pwforms-form
			data-form-id="<?php echo esc_attr( (string) $form_id ); ?>"
			data-pwforms-instance="<?php echo esc_attr( $this->error_id_prefix ); ?>"
			<?php
			if ( '' !== $generation_token ) :
				?>
				data-pwforms-generation-token="<?php echo esc_attr( $generation_token ); ?>"<?php endif; ?>
			<?php echo $this->embed_identifier_attrs( $source_id, $embed_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each attribute escaped in builder. ?>
			novalidate
		>
			<div class="pwforms-form__message" data-pwforms-message data-pwforms-status-message role="status" aria-live="polite"></div>
			<div class="pwforms-form__content">
				<?php echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered block HTML is escaped per block renderer. ?>
			</div>
			<?php echo $this->render_formula_schema(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Encoded with every JSON_HEX flag. ?>
			<?php echo $this->render_formula_context(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Encoded with every JSON_HEX flag. ?>
			<?php echo $this->render_visibility_schema(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Encoded with every JSON_HEX flag. ?>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Render the first-page-only embed editor preview (point 5).
	 *
	 * Reuses render_page() so the previewed page 0 is byte-for-byte the page a
	 * visitor sees first (same `.pwforms-page` wrapper, fields, and buttons). A
	 * multi-page form gets a small "Page 1 of N" badge so the author knows more
	 * pages exist; a single-page/un-paged form omits it. An empty form keeps the
	 * standard "no fields yet" message. The `.pwforms-form--preview` and
	 * `.pwforms-form--preview-page` modifiers identify this read-only editor
	 * state without changing the authored page geometry.
	 *
	 * @param int    $form_id        Form post ID.
	 * @param string $label_position Normalized label position.
	 * @return string
	 */
	private function render_first_page_preview( int $form_id, string $label_position ): string {
		try {
			$blocks = $this->schema_parser->parse_form_blocks( $form_id );
			$schema = $this->schema_parser->parse_blocks( $blocks );
		} catch ( \RuntimeException ) {
			return $this->preview_message( __( 'This form contains an unavailable synced pattern.', 'presswow-forms' ) );
		}

		$page_html = $this->render_compiled_page( $form_id, 0, $schema, $blocks, null, $label_position );

		// render_page() always returns a `.pwforms-page` wrapper (even an un-paged
		// empty form wraps an empty implicit page 0), so a non-empty wrapper is not
		// proof of content. Treat the preview as empty when the page's content area
		// is blank, matching render()'s own "no fields yet" emptiness test.
		if ( '' === trim( $page_html ) || $this->is_empty_page( $page_html ) ) {
			$page_html = $this->preview_message( __( 'This form has no fields yet.', 'presswow-forms' ) );
			$badge     = '';
		} else {
			$total = count(
				array_filter(
					$blocks,
					static fn( array $block ): bool => 'pwforms/page' === (string) ( $block['blockName'] ?? '' )
				)
			);
			$total = max( 1, $total );
			$badge = $total > 1
				? sprintf(
					'<p class="pwforms-form__page-badge">%s</p>',
					esc_html(
						sprintf(
							/* translators: %d: total number of pages in the form. */
							__( 'Page 1 of %d', 'presswow-forms' ),
							$total
						)
					)
				)
				: '';
		}

		$classes = 'pwforms-form pwforms-form--label-' . $label_position . ' pwforms-form--preview pwforms-form--preview-page';

		ob_start();
		?>
		<form
			class="<?php echo esc_attr( $classes ); ?>"
			aria-label="<?php echo esc_attr( $this->form_accessible_name( $form_id ) ); ?>"
			data-pwforms-form
			data-form-id="<?php echo esc_attr( (string) $form_id ); ?>"
			data-pwforms-instance="<?php echo esc_attr( $this->error_id_prefix ); ?>"
			data-pwforms-preview="first-page"
			novalidate
		>
			<div class="pwforms-form__message" data-pwforms-message data-pwforms-status-message role="status" aria-live="polite"></div>
			<?php echo $badge; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static escaped markup. ?>
			<div class="pwforms-form__content">
				<?php echo $page_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered block HTML is escaped per block renderer. ?>
			</div>
			<?php echo $this->render_formula_schema(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Encoded with every JSON_HEX flag. ?>
			<?php echo $this->render_formula_context(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Encoded with every JSON_HEX flag. ?>
			<?php echo $this->render_visibility_schema(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Encoded with every JSON_HEX flag. ?>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/** Return the resolved saved form title as a plain-text accessible name. */
	private function form_accessible_name( int $form_id ): string {
		return trim( wp_strip_all_tags( get_the_title( $form_id ) ) );
	}

	/**
	 * Whether a rendered page wrapper has no content inside `.pwforms-page__content`.
	 *
	 * render_page() always emits the page wrapper, so an empty form (or an empty
	 * un-paged form wrapped as implicit page 0) still returns a non-empty string.
	 * This detects that case by checking the inner content area is blank.
	 *
	 * @param string $page_html Rendered page wrapper HTML.
	 * @return bool
	 */
	private function is_empty_page( string $page_html ): bool {
		if ( 1 !== preg_match( '#<div class="pwforms-page__content">(.*)</div></div>\s*$#s', $page_html, $matches ) ) {
			return false;
		}

		return '' === trim( $matches[1] );
	}

	/**
	 * Derive and inject a field key into every field block of the parsed tree.
	 *
	 * Flattens fields into document order, keys them once via Field_Key::assign
	 * (the same call the parser makes), then writes the resolved key back into
	 * each field block's `fieldKey` attribute. Because both the renderer and the
	 * parser flatten depth-first in document order, the injected keys match the
	 * schema keys exactly. A `$cursor` passed by reference keeps the recursion
	 * aligned with the flattened order.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @return array<int, array<string, mixed>>
	 */
	private function inject_field_keys( array $blocks ): array {
		$fields = $this->flatten_field_blocks( $blocks );
		if ( empty( $fields ) ) {
			return $blocks;
		}

		$keys = Field_Key::assign(
			array_map(
				static fn( array $attr ): array => array(
					'label'    => (string) ( $attr['label'] ?? '' ),
					'fieldKey' => (string) ( $attr['fieldKey'] ?? '' ),
				),
				$fields
			)
		);

		$cursor = 0;

		return $this->apply_field_keys( $blocks, $keys, $cursor );
	}

	/**
	 * Flatten the block tree into ordered field-block attribute arrays.
	 *
	 * Depth-first in document order, mirroring Form_Schema_Parser exactly.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @return array<int, array<string, mixed>>
	 */
	private function flatten_field_blocks( array $blocks ): array {
		$fields = array();

		foreach ( $blocks as $block ) {
			$name = (string) ( $block['blockName'] ?? '' );
			$attr = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();

			if ( $this->is_keyed_field_block( $name ) ) {
				$fields[] = $attr;
			}

			$inner_blocks = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			if ( ! empty( $inner_blocks ) ) {
				$fields = array_merge( $fields, $this->flatten_field_blocks( $inner_blocks ) );
			}
		}

		return $fields;
	}

	/**
	 * Write the resolved keys back into the parsed block tree.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @param array<int, string>               $keys   Keys in document order.
	 * @param int                              $cursor Position into $keys (by reference).
	 * @return array<int, array<string, mixed>>
	 */
	private function apply_field_keys( array $blocks, array $keys, int &$cursor ): array {
		foreach ( $blocks as $index => $block ) {
			$name = (string) ( $block['blockName'] ?? '' );

			if ( $this->is_keyed_field_block( $name ) ) {
				$attr                      = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
				$attr['fieldKey']          = $keys[ $cursor ] ?? Field_Key::EMPTY_LABEL_KEY;
				$blocks[ $index ]['attrs'] = $attr;
				++$cursor;
			}

			$inner_blocks = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			if ( ! empty( $inner_blocks ) ) {
				$blocks[ $index ]['innerBlocks'] = $this->apply_field_keys( $inner_blocks, $keys, $cursor );
			}
		}

		return $blocks;
	}

	/**
	 * Inject resolved defaults so fields rendered through nested Core blocks use
	 * the same inert values as fields rendered directly by this service.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @return array<int, array<string, mixed>>
	 */
	private function apply_resolved_defaults( array $blocks ): array {
		foreach ( $blocks as $index => $block ) {
			$attr = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			$key  = (string) ( $attr['fieldKey'] ?? '' );
			if ( '' !== $key && isset( $this->render_fields[ $key ]['defaultValue'] ) ) {
				$attr['defaultValue']              = 'password' === ( $this->render_fields[ $key ]['inputType'] ?? '' ) ? '' : (string) $this->render_fields[ $key ]['defaultValue'];
				$attr['autocomplete']              = (string) ( $this->render_fields[ $key ]['autocomplete'] ?? 'off' );
				$attr['pwformsHasAuthoredDefault'] = (bool) ( $this->render_fields[ $key ]['hasAuthoredDefault'] ?? false );
				$attr['pwformsDefaultUnmatched']   = (bool) ( $this->render_fields[ $key ]['defaultUnmatched'] ?? false );
				$blocks[ $index ]['attrs']         = $attr;
			}

			$inner = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			if ( array() !== $inner ) {
				$blocks[ $index ]['innerBlocks'] = $this->apply_resolved_defaults( $inner );
			}
		}
		return $blocks;
	}

	/**
	 * Whether a block name is a submittable field block (gets a derived key).
	 *
	 * @param string $name Block name.
	 * @return bool
	 */
	private function is_keyed_field_block( string $name ): bool {
		return in_array(
			$name,
			array(
				'pwforms/textfield',
				'pwforms/textarea',
				'pwforms/single-checkbox',
				'pwforms/multiple-checkboxes',
				'pwforms/radio-buttons',
				'pwforms/dropdown',
			),
			true
		);
	}

	/**
	 * Render parsed blocks recursively.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @return string
	 */
	private function render_blocks( array $blocks, string $label_position ): string {
		$html          = '';
		$page_position = 0;

		foreach ( $blocks as $block ) {
			$name = (string) ( $block['blockName'] ?? '' );
			$attr = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();

			if ( 'pwforms/page' === $name ) {
				$html .= $this->render_page_block( $block, $label_position, null, $page_position );
				++$page_position;
				continue;
			}

			if ( str_starts_with( $name, 'pwforms/' ) ) {
				$html .= $this->render_plugin_block( $block, $label_position );
				continue;
			}

			if ( 'core/columns' === $name && $this->is_form_columns_block( $attr ) ) {
				$html .= $this->render_form_columns( $block, $label_position );
				continue;
			}

			$html .= $this->render_core_block( $block, $label_position );
		}

		return $html;
	}

	/**
	 * Server-render one page of a form.
	 *
	 * Mirrors questionnaire's render_page(): returns the standalone HTML for a
	 * single `pwforms/page` (by document index) including its `.pwforms-page`
	 * wrapper. Phase 2 uses this for the per-page navigation response; Phase 1
	 * ships the method so the seam exists. An un-paged form has one implicit page
	 * (index 0) whose HTML is the rendered field list wrapped in a page.
	 *
	 * @param int                       $form_id        Form post ID.
	 * @param int                       $page_index     0-based page index.
	 * @param array<string, mixed>|null $runtime_values Accumulated draft values, or null for authored defaults.
	 * @return string
	 */
	public function render_page( int $form_id, int $page_index, ?array $runtime_values = null ): string {
		$form = get_post( $form_id );
		if ( ! $form instanceof \WP_Post || Form_Post_Type::POST_TYPE !== $form->post_type ) {
			return '';
		}

		$this->error_id_prefix = wp_unique_id( 'pwforms-' . $form_id . '-' );

		$label_position = $this->normalize_label_position( (string) get_post_meta( $form_id, Meta_Keys::LABEL_POSITION, true ) );
		try {
			$blocks              = $this->schema_parser->parse_form_blocks( $form_id );
			$this->render_fields = $this->schema_parser->parse_blocks( $blocks );
		} catch ( \RuntimeException ) {
			return '';
		}

		return $this->render_compiled_page( $form_id, $page_index, $this->render_fields, $blocks, $runtime_values, $label_position );
	}

	/**
	 * Render a response page from its immutable compiled generation.
	 *
	 * @param array<string, mixed> $snapshot Verified response schema snapshot.
	 * @param array<string, mixed>|null $runtime_values Accumulated response values.
	 */
	public function render_snapshot_page( int $form_id, int $page_index, array $snapshot, ?array $runtime_values = null, string $label_position = 'left' ): string {
		$schema = is_array( $snapshot['schema'] ?? null ) ? $snapshot['schema'] : array();
		$blocks = is_array( $snapshot['blocks'] ?? null ) ? $snapshot['blocks'] : array();

		return $this->render_compiled_page( $form_id, $page_index, $schema, $blocks, $runtime_values, $this->normalize_label_position( $label_position ) );
	}

	/**
	 * Render one page from an already compiled schema and parsed block tree.
	 *
	 * @param array<string, array<string, mixed>> $schema Ordered field schema.
	 * @param array<int, array<string, mixed>> $blocks Parsed form blocks.
	 * @param array<string, mixed>|null $runtime_values Accumulated response values.
	 */
	private function render_compiled_page( int $form_id, int $page_index, array $schema, array $blocks, ?array $runtime_values, string $label_position ): string {
		$this->error_id_prefix = wp_unique_id( 'pwforms-' . $form_id . '-' );
		$this->render_fields   = $schema;
		if ( null !== $runtime_values ) {
			$this->render_fields = $this->resolve_runtime_defaults( $this->render_fields, $runtime_values );
		}
		$blocks                       = $this->apply_resolved_defaults( $this->inject_field_keys( $blocks ) );
		$visibility_schema            = new Visibility_Schema( $blocks );
		$blocks                       = $visibility_schema->blocks();
		$this->visibility_descriptors = $visibility_schema->descriptors();

		$pages                   = array_values(
			array_filter(
				$blocks,
				static fn( array $block ): bool => 'pwforms/page' === (string) ( $block['blockName'] ?? '' )
			)
		);
		$this->render_page_count = empty( $pages ) ? 1 : count( $pages );

		// Paged form: render the requested page wrapper.
		if ( ! empty( $pages ) ) {
			if ( ! isset( $pages[ $page_index ] ) ) {
				$this->render_page_count    = 1;
				$this->render_page_position = null;
				return '';
			}

			$html                       = $this->render_page_block( $pages[ $page_index ], $label_position, $page_index, $page_index );
			$this->render_page_count    = 1;
			$this->render_page_position = null;
			return $html;
		}

		// Implicit single page (legacy form): only page 0 exists. Wrap the whole
		// flat field list in a synthetic page so the HTML shape matches a paged
		// form's page.
		if ( 0 !== $page_index ) {
			$this->render_page_count    = 1;
			$this->render_page_position = null;
			return '';
		}

		$this->render_page_position = 0;
		$inner                      = $this->render_blocks( $blocks, $label_position );
		$this->render_page_count    = 1;
		$this->render_page_position = null;

		return $this->wrap_page( $inner, array(), 0 );
	}

	/**
	 * Recalculate absent forward fields from the authoritative draft context.
	 *
	 * @param array<string, array<string, mixed>> $schema         Ordered resolved schema.
	 * @param array<string, mixed>                 $runtime_values Accumulated normalized draft values.
	 * @return array<string, array<string, mixed>>
	 */
	private function resolve_runtime_defaults( array $schema, array $runtime_values ): array {
		$context = array();
		$labels  = array();

		foreach ( $schema as $key => &$field ) {
			if ( 'password' === ( $field['inputType'] ?? '' ) ) {
				$value = '';
			} elseif ( array_key_exists( $key, $runtime_values ) ) {
				$value = $runtime_values[ $key ];
			} elseif ( ! empty( $field['calculated'] ) ) {
				$value = $this->default_resolver->calculate_value( $field, $context, $labels );
			} else {
				$value = $field['defaultValue'] ?? '';
			}

			if ( is_scalar( $value ) || null === $value ) {
				$field['defaultValue'] = (string) ( $value ?? '' );
			}
			$context[ $key ] = $value;
			$labels[ $key ]  = (string) ( $field['label'] ?? $key );
		}
		unset( $field );

		return $schema;
	}

	/**
	 * Render a `pwforms/page` container block and its inner blocks.
	 *
	 * @param array<string, mixed> $block                 Parsed page block.
	 * @param string               $label_position        Inherited label position.
	 * @param int|null             $forced_index          Optional override for the rendered page index.
	 * @param int|null             $availability_position Optional document-order position for actions.
	 * @return string
	 */
	private function render_page_block( array $block, string $label_position, ?int $forced_index = null, ?int $availability_position = null ): string {
		$attr                       = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		$inner                      = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
		$inner                      = $this->without_blank_managed_page_heading( $inner );
		$managed_heading            = $this->has_managed_page_heading( $inner );
		$previous_position          = $this->render_page_position;
		$this->render_page_position = null !== $availability_position
			? $availability_position
			: ( null !== $forced_index ? $forced_index : (int) ( $attr['pageIndex'] ?? 0 ) );
		$markup                     = $this->render_blocks( $inner, $label_position );
		$heading_id                 = '';
		if ( $managed_heading ) {
			$heading_id              = sanitize_html_class( $this->error_id_prefix . 'page-' . $this->render_page_position . '-heading' );
			[ $markup, $heading_id ] = $this->identify_managed_page_heading( $markup, $heading_id );
		}
		$this->render_page_position = $previous_position;

		return $this->decorate_condition_root( $this->wrap_page( $markup, $attr, $forced_index, $heading_id ), $attr );
	}

	/**
	 * Whether the page begins with the editor-managed, meaningful H2.
	 *
	 * @param array<int, array<string, mixed>> $blocks Page inner blocks after placeholder pruning.
	 */
	private function has_managed_page_heading( array $blocks ): bool {
		$first = $blocks[0] ?? null;
		if ( ! is_array( $first ) || 'core/heading' !== (string) ( $first['blockName'] ?? '' ) ) {
			return false;
		}

		$attrs = is_array( $first['attrs'] ?? null ) ? $first['attrs'] : array();

		return 2 === (int) ( $attrs['level'] ?? 2 );
	}

	/**
	 * Give the rendered managed H2 a per-form-instance labelling target.
	 *
	 * The wrapper references a child that contains the real heading content.
	 * Authored Core Heading anchors remain on the H2 for links and CSS, but are
	 * never reused as the page group's accessible-name relationship. The browser
	 * replaces the request-local child ID with document-local identity while
	 * binding both initial markup and later REST fragments.
	 *
	 * @return array{0:string,1:string} Updated markup and the label-target ID.
	 */
	private function identify_managed_page_heading( string $markup, string $generated_id ): array {
		$tag = new \WP_HTML_Tag_Processor( $markup );
		if ( ! $tag->next_tag( array( 'tag_name' => 'H2' ) ) ) {
			return array( $markup, '' );
		}

		$heading_id = $tag->get_attribute( 'id' );
		if ( ! is_string( $heading_id ) || '' === trim( $heading_id ) ) {
			$tag->set_attribute( 'id', $generated_id );
			$tag->set_attribute( 'data-pwforms-generated-heading-id', '' );
		}

		$label_id          = $generated_id . '-label';
		$updated_markup    = $tag->get_updated_html();
		$replacement_count = 0;
		$labelled_markup   = preg_replace_callback(
			'/<h2\b((?:[^>"\']+|"[^"]*"|\'[^\']*\')*)>([\s\S]*?)<\/h2\s*>/i',
			static function ( array $matches ) use ( $label_id ): string {
				return sprintf(
					'<h2%1$s><span data-pwforms-page-heading-label="" id="%2$s">%3$s</span></h2>',
					$matches[1],
					esc_attr( $label_id ),
					$matches[2]
				);
			},
			$updated_markup,
			1,
			$replacement_count
		);
		if ( ! is_string( $labelled_markup ) || 1 !== $replacement_count ) {
			return array( $updated_markup, '' );
		}

		return array( $labelled_markup, $label_id );
	}

	/**
	 * Remove a placeholder-only managed page heading from public rendering.
	 *
	 * Gutenberg persists a newly inserted, empty Core Heading as a real `<h2>`.
	 * The page Inspector manages only a direct-child H2 at position zero, so an
	 * empty block in that position is editor placeholder state rather than an
	 * authored heading. Rendering it would add an unnamed heading to assistive
	 * technology navigation. Later headings and any non-empty first H2 remain
	 * ordinary authored content.
	 *
	 * @param array<int, array<string, mixed>> $blocks Page inner blocks.
	 * @return array<int, array<string, mixed>>
	 */
	private function without_blank_managed_page_heading( array $blocks ): array {
		$first = $blocks[0] ?? null;
		if ( ! is_array( $first ) || 'core/heading' !== (string) ( $first['blockName'] ?? '' ) ) {
			return $blocks;
		}

		$attrs = is_array( $first['attrs'] ?? null ) ? $first['attrs'] : array();
		if ( 2 !== (int) ( $attrs['level'] ?? 2 ) ) {
			return $blocks;
		}

		$html = (string) ( $first['innerHTML'] ?? '' );
		$tag  = new \WP_HTML_Tag_Processor( $html );
		if ( $tag->next_tag( array( 'tag_name' => 'H2' ) ) ) {
			$aria_label       = $tag->get_attribute( 'aria-label' );
			$aria_labelled_by = $tag->get_attribute( 'aria-labelledby' );
			if (
				( is_string( $aria_label ) && '' !== trim( $aria_label ) ) ||
				( is_string( $aria_labelled_by ) && '' !== trim( $aria_labelled_by ) )
			) {
				return $blocks;
			}
		}

		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', '', $text );
		if ( null === $text || '' !== $text ) {
			return $blocks;
		}

		array_shift( $blocks );

		return array_values( $blocks );
	}

	/**
	 * Wrap rendered inner-block HTML in the `.pwforms-page` container.
	 *
	 * Phase 1 renders pages VISIBLE (no `display:none`): submission stays
	 * single-shot and every page is shown. The data attributes mirror page.php so
	 * the Phase 2 controller can drive navigation without re-rendering.
	 *
	 * @param string               $inner_html   Rendered inner block HTML.
	 * @param array<string, mixed> $attr         Page block attributes.
	 * @param int|null             $forced_index Optional override for the page index.
	 * @param string               $heading_id   Managed H2 ID used to name the page group.
	 * @return string
	 */
	private function wrap_page( string $inner_html, array $attr, ?int $forced_index = null, string $heading_id = '' ): string {
		$page_index = null !== $forced_index ? $forced_index : (int) ( $attr['pageIndex'] ?? 0 );
		$position   = null !== $this->render_page_position ? $this->render_page_position : $page_index;
		$page_count = max( 1, $this->render_page_count );
		$label_attr = '';
		$source     = 'heading';
		if ( '' !== $heading_id ) {
			$label_attr = sprintf( ' aria-labelledby="%s"', esc_attr( $heading_id ) );
		} else {
			$label = sprintf(
				/* translators: 1: current step number, 2: total steps. */
				__( 'Step %1$d of %2$d', 'presswow-forms' ),
				$position + 1,
				$page_count
			);
			$label_attr = sprintf( ' aria-label="%s"', esc_attr( $label ) );
			$source     = 'step';
		}

		$page_key = sanitize_key( (string) ( $attr['pageKey'] ?? '' ) );
		if ( '' === $page_key ) {
			$page_key = 'page-' . $page_index;
		}

		$rules      = is_array( $attr['branchingRules'] ?? null ) ? $attr['branchingRules'] : array();
		$rules_json = wp_json_encode( $rules, JSON_HEX_TAG );
		if ( false === $rules_json ) {
			$rules_json = '[]';
		}

		return sprintf(
			'<div class="pwforms-page" data-page-index="%1$s" data-page-key="%2$s" data-branching-rules="%3$s" role="group" tabindex="-1"%4$s data-pwforms-page-label-source="%5$s"><div class="pwforms-page__content">%6$s</div></div>',
			esc_attr( (string) $page_index ),
			esc_attr( $page_key ),
			esc_attr( $rules_json ),
			$label_attr,
			esc_attr( $source ),
			$inner_html
		);
	}

	/**
	 * Render a PressWOW Forms block.
	 *
	 * @param array<string, mixed> $block Parsed block.
	 * @return string
	 */
	private function render_plugin_block( array $block, string $label_position ): string {
		$name = (string) ( $block['blockName'] ?? '' );
		$attr = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();

		if ( 'pwforms/buttons' === $name ) {
			$inner_blocks = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();

			return $this->render_buttons( $inner_blocks );
		}

		if ( 'pwforms/button' === $name ) {
			return $this->render_button( $attr );
		}

		if ( 'pwforms/submit-button' === $name ) {
			return $this->render_submit_button( $attr );
		}

		// Keys were already derived and injected into $attr['fieldKey'] by
		// inject_field_keys(), so parsing this single block reproduces the exact
		// schema entry (and key) the submission pipeline uses.
		$key   = (string) ( $attr['fieldKey'] ?? '' );
		$field = $this->render_fields[ $key ] ?? null;
		if ( ! is_array( $field ) ) {
			$schema = $this->schema_parser->parse_blocks(
				array(
					array(
						'blockName' => $name,
						'attrs'     => $attr,
					),
				)
			);
			$field  = reset( $schema );
		}

		if ( ! is_array( $field ) ) {
			return '';
		}

		$base_class         = 'pwforms-field pwforms-field--' . (string) $field['type'];
		$wrapper_attributes = $this->field_wrapper_attributes( $name, $attr, $base_class );

		$html = match ( $field['type'] ) {
			'textfield'           => $this->render_textfield( $field, $label_position, $wrapper_attributes ),
			'textarea'            => $this->render_textarea( $field, $label_position, $wrapper_attributes ),
			'single-checkbox'     => $this->render_single_checkbox( $field, $wrapper_attributes ),
			'multiple-checkboxes' => $this->render_multiple_checkboxes( $field, $wrapper_attributes ),
			'radio-buttons'       => $this->render_radio_buttons( $field, $wrapper_attributes ),
			'dropdown'            => $this->render_dropdown( $field, $wrapper_attributes ),
			default               => '',
		};

		return $this->decorate_condition_root( $html, $attr );
	}

	/**
	 * Render one inert form-level schema for the browser controller.
	 */
	private function render_formula_schema(): string {
		$json = wp_json_encode(
			array_values( $this->render_fields ),
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);
		if ( ! is_string( $json ) ) {
			$json = '[]';
		}
		return '<script type="application/json" data-pwforms-schema>' . $json . '</script>';
	}

	/**
	 * Render the inert clock context separately from the field-schema array.
	 */
	private function render_formula_context(): string {
		$timezone = wp_timezone_string();
		$iana     = 'Factory' !== $timezone && in_array( $timezone, timezone_identifiers_list( \DateTimeZone::ALL_WITH_BC ), true );
		if ( ! $iana && 1 !== preg_match( '/^[+-](?:[01]\d|2[0-3]):[0-5]\d$/D', $timezone ) ) {
			$timezone = 'UTC';
		}
		$json = wp_json_encode(
			array(
				'timezone'        => $timezone,
				'serverTimestamp' => current_datetime()->format( DATE_RFC3339 ),
			),
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);
		if ( ! is_string( $json ) ) {
			$json = '{}';
		}
		return '<script type="application/json" data-pwforms-formula-context>' . $json . '</script>';
	}

	/**
	 * Render the inert, ordered visibility schema for the browser controller.
	 */
	private function render_visibility_schema(): string {
		$json = wp_json_encode(
			$this->visibility_descriptors,
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);
		if ( ! is_string( $json ) ) {
			$json = '[]';
		}

		return '<script type="application/json" data-pwforms-visibility-schema>' . $json . '</script>';
	}

	/**
	 * Render a Core tree while decorating every conditioned descendant root.
	 *
	 * @param array<string, mixed> $block Parsed Core block.
	 */
	private function render_core_block( array $block, string $label_position ): string {
		$previous                    = $this->nested_label_position;
		$this->nested_label_position = $label_position;
		add_filter( 'render_block', array( $this, 'decorate_rendered_block' ), 10, 2 );

		try {
			return render_block( $block );
		} finally {
			remove_filter( 'render_block', array( $this, 'decorate_rendered_block' ), 10 );
			$this->nested_label_position = $previous;
		}
	}

	/**
	 * Decorate a nested block rendered by WordPress.
	 *
	 * @param mixed $html  Rendered block HTML.
	 * @param mixed $block Parsed block.
	 */
	public function decorate_rendered_block( mixed $html, mixed $block ): string {
		$html = is_string( $html ) ? $html : '';
		if ( ! is_array( $block ) ) {
			return $html;
		}

		$name = (string) ( $block['blockName'] ?? '' );
		if ( null !== $this->nested_label_position && str_starts_with( $name, 'pwforms/' ) ) {
			return $this->render_plugin_block( $block, $this->nested_label_position );
		}
		$attr = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();

		return $this->decorate_condition_root( $html, $attr );
	}

	/**
	 * Add runtime metadata to an existing first element without adding wrappers.
	 *
	 * @param string               $html Rendered block HTML.
	 * @param array<string, mixed> $attr Parsed block attributes.
	 */
	private function decorate_condition_root( string $html, array $attr ): string {
		$id = is_string( $attr['pwformsConditionId'] ?? null ) ? $attr['pwformsConditionId'] : '';
		if ( '' === $id || '' === $html ) {
			return $html;
		}

		$processor = new \WP_HTML_Tag_Processor( $html );
		if ( ! $processor->next_tag() ) {
			return $html;
		}

		$processor->set_attribute( 'data-pwforms-condition-id', $id );
		$processor->add_class( 'pwforms-condition' );

		return $processor->get_updated_html();
	}

	/**
	 * Build typography attributes for a field rendered outside the Core block stack.
	 *
	 * @param string               $block_name Full block name.
	 * @param array<string, mixed> $attributes Original parsed attributes.
	 * @param string               $base_class Existing BEM classes.
	 * @return string Escaped HTML attributes.
	 */
	private function field_wrapper_attributes( string $block_name, array $attributes, string $base_class ): string {
		$font_size   = '';
		$preset_size = $attributes['fontSize'] ?? null;
		$preset_slug = is_string( $preset_size ) ? sanitize_key( $preset_size ) : '';
		$style       = is_array( $attributes['style'] ?? null ) ? $attributes['style'] : array();
		$typography  = is_array( $style['typography'] ?? null ) ? $style['typography'] : array();
		$custom_size = $typography['fontSize'] ?? null;

		if ( '' !== $preset_slug ) {
			$font_size = 'var:preset|font-size|' . $preset_slug;
		} elseif ( is_string( $custom_size ) || is_int( $custom_size ) || is_float( $custom_size ) ) {
			$font_size = (string) wp_get_typography_font_size_value(
				array( 'size' => $custom_size )
			);
		}

		$styles = '' === $font_size
			? array()
			: wp_style_engine_get_styles(
				array( 'typography' => array( 'fontSize' => $font_size ) ),
				array( 'convert_vars_to_classnames' => true )
			);

		$classes = trim(
			$base_class . ' wp-block-' . str_replace( '/', '-', $block_name ) . ' ' . (string) ( $styles['classnames'] ?? '' )
		);
		$html    = 'class="' . esc_attr( $classes ) . '"';
		if ( '' !== (string) ( $styles['css'] ?? '' ) ) {
			$html .= ' style="' . esc_attr( (string) $styles['css'] ) . '"';
		}

		return $html;
	}

	/**
	 * Build the deterministic error-node id for a field key.
	 *
	 * @param string $key Field key.
	 * @return string
	 */
	private function field_error_id( string $key ): string {
		return $this->error_id_prefix . '-error-' . sanitize_html_class( $key );
	}

	/**
	 * Build the per-field accessible error node markup.
	 *
	 * @param string $key Field key.
	 * @return string
	 */
	private function field_error_node( string $key ): string {
		return sprintf(
			'<div class="pwforms-field__error" id="%1$s" data-pwforms-error-for="%2$s" hidden></div>',
			esc_attr( $this->field_error_id( $key ) ),
			esc_attr( $key )
		);
	}

	/**
	 * Build the required indicator markup for a field label.
	 *
	 * @param array<string, mixed> $field Field schema.
	 * @return string
	 */
	private function field_required_indicator( array $field ): string {
		if ( ! $this->field_has_rule( $field, 'required' ) ) {
			return '';
		}

		return sprintf(
			' <span class="pwforms-field__required" aria-hidden="true">%s</span>',
			esc_html__( '*', 'presswow-forms' )
		);
	}

	/**
	 * Build semantic accessibility attributes for a control.
	 *
	 * @param array<string, mixed> $field Field schema.
	 * @return string
	 */
	private function field_constraint_attrs( array $field ): string {
		return $this->field_has_rule( $field, 'required' ) ? 'aria-required="true"' : '';
	}

	/** @param array<string, mixed> $field Field schema. */
	private function field_has_rule( array $field, string $type ): bool {
		foreach ( (array) ( $field['validationRules'] ?? array() ) as $rule ) {
			if ( is_array( $rule ) && ( $rule['type'] ?? null ) === $type ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Render a textfield.
	 *
	 * @param array<string, mixed> $field              Field schema.
	 * @param string               $label_position     Label position.
	 * @param string               $wrapper_attributes Escaped block wrapper attributes.
	 * @return string
	 */
	private function render_textfield( array $field, string $label_position, string $wrapper_attributes ): string {
		$inside       = 'inside' === $label_position;
		$label_class  = $inside ? 'pwforms-field__label pwforms-field__label--screen-reader' : 'pwforms-field__label';
		$placeholder  = $inside ? (string) $field['label'] : (string) $field['placeholder'];
		$key          = (string) $field['key'];
		$accessible   = Field_Markup::accessible_label_attr( (string) $field['label'], $key );
		$error_id     = $this->field_error_id( $key );
		$raw_type     = (string) ( $field['inputType'] ?? 'text' );
		$input_type   = Field_Markup::html_input_type( $raw_type );
		$input_mode   = Field_Markup::input_mode_attr( $raw_type, $field );
		$autocomplete = Field_Markup::autocomplete_attr( $raw_type, $field );
		$constraints  = $this->field_constraint_attrs( $field );
		$structured   = Structured_Text_Value::supports_display( $raw_type );
		$help_id      = $this->error_id_prefix . '-help-' . sanitize_html_class( $key );
		$described_by = $structured ? $help_id . ' ' . $error_id : $error_id;
		$data_attrs   = Field_Markup::structured_data_attrs( $field );
		$value        = $structured
			? Structured_Text_Value::format_for_display( (string) $field['defaultValue'], $field )
			: (string) $field['defaultValue'];
		$currency     = 'currency' === $raw_type;
		$symbol       = (string) ( $field['currencySymbol'] ?? '' );
		$symbol_left  = $currency && 'right' !== ( $field['currencyPosition'] ?? 'left' );

		ob_start();
		?>
		<label <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped field wrapper attributes. ?>>
			<span class="<?php echo esc_attr( $label_class ); ?>"><?php echo esc_html( (string) $field['label'] ); ?><?php echo $this->field_required_indicator( $field ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static escaped markup. ?></span>
			<?php if ( $currency ) : ?>
			<span class="pwforms-field__currency-control">
				<?php
				if ( $symbol_left ) :
					?>
					<span class="pwforms-field__currency-symbol" aria-hidden="true"><?php echo esc_html( $symbol ); ?></span><?php endif; ?>
			<?php endif; ?>
			<input
				class="pwforms-field__control"
				type="<?php echo esc_attr( $input_type ); ?>"
				<?php echo $input_mode; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static literal attribute. ?>
				<?php echo $autocomplete; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static literal attribute. ?>
				name="<?php echo esc_attr( $key ); ?>"
				placeholder="<?php echo esc_attr( $placeholder ); ?>"
				value="<?php echo esc_attr( $value ); ?>"
				<?php echo $accessible; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in builder. ?>
				aria-invalid="false"
				aria-describedby="<?php echo esc_attr( $described_by ); ?>"
				<?php echo $data_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Values are escaped in builder. ?>
				<?php echo $constraints; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each attribute escaped in builder. ?>
			/>
			<?php if ( $currency ) : ?>
				<?php
				if ( ! $symbol_left ) :
					?>
					<span class="pwforms-field__currency-symbol" aria-hidden="true"><?php echo esc_html( $symbol ); ?></span><?php endif; ?>
			</span>
			<?php endif; ?>
			<?php if ( $structured ) : ?>
				<span class="screen-reader-text" id="<?php echo esc_attr( $help_id ); ?>"><?php echo esc_html( Structured_Text_Value::accessible_description( $field ) ); ?></span>
			<?php endif; ?>
			<?php echo $this->field_error_node( $key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static escaped markup. ?>
		</label>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Render a textarea.
	 *
	 * @param array<string, mixed> $field              Field schema.
	 * @param string               $label_position     Label position.
	 * @param string               $wrapper_attributes Escaped block wrapper attributes.
	 * @return string
	 */
	private function render_textarea( array $field, string $label_position, string $wrapper_attributes ): string {
		$inside       = 'inside' === $label_position;
		$label_class  = $inside ? 'pwforms-field__label pwforms-field__label--screen-reader' : 'pwforms-field__label';
		$placeholder  = $inside ? (string) $field['label'] : (string) $field['placeholder'];
		$key          = (string) $field['key'];
		$accessible   = Field_Markup::accessible_label_attr( (string) $field['label'], $key );
		$error_id     = $this->field_error_id( $key );
		$constraints  = $this->field_constraint_attrs( $field );
		$autocomplete = Field_Markup::autocomplete_attr( 'textarea', $field );

		ob_start();
		?>
		<label <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped field wrapper attributes. ?>>
			<span class="<?php echo esc_attr( $label_class ); ?>"><?php echo esc_html( (string) $field['label'] ); ?><?php echo $this->field_required_indicator( $field ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static escaped markup. ?></span>
			<textarea
				class="pwforms-field__control"
				name="<?php echo esc_attr( $key ); ?>"
				placeholder="<?php echo esc_attr( $placeholder ); ?>"
				<?php echo $accessible; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in builder. ?>
				aria-invalid="false"
				aria-describedby="<?php echo esc_attr( $error_id ); ?>"
				<?php echo $autocomplete; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Allow-listed semantic token. ?>
				<?php echo $constraints; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each attribute escaped in builder. ?>
			><?php echo esc_textarea( (string) $field['defaultValue'] ); ?></textarea>
			<?php echo $this->field_error_node( $key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static escaped markup. ?>
		</label>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Render a single checkbox.
	 *
	 * @param array<string, mixed> $field              Field schema.
	 * @param string               $wrapper_attributes Escaped block wrapper attributes.
	 * @return string
	 */
	private function render_single_checkbox( array $field, string $wrapper_attributes ): string {
		$key         = (string) $field['key'];
		$error_id    = $this->field_error_id( $key );
		$constraints = $this->field_constraint_attrs( $field );
		$accessible  = Field_Markup::accessible_label_attr( (string) $field['label'], $key );

		ob_start();
		?>
		<label <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped field wrapper attributes. ?>>
			<input
				type="checkbox"
				name="<?php echo esc_attr( $key ); ?>"
				value="<?php echo esc_attr( (string) $field['value'] ); ?>"
				aria-invalid="false"
				aria-describedby="<?php echo esc_attr( $error_id ); ?>"
				<?php echo $accessible; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in builder. ?>
				<?php checked( true, (bool) $field['defaultChecked'] ); ?>
				<?php echo $constraints; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each attribute escaped in builder. ?>
			/>
			<span class="pwforms-field__label"><?php echo esc_html( (string) $field['label'] ); ?><?php echo $this->field_required_indicator( $field ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static escaped markup. ?></span>
			<?php echo $this->field_error_node( $key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static escaped markup. ?>
		</label>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Render multiple checkboxes.
	 *
	 * @param array<string, mixed> $field              Field schema.
	 * @param string               $wrapper_attributes Escaped block wrapper attributes.
	 * @return string
	 */
	private function render_multiple_checkboxes( array $field, string $wrapper_attributes ): string {
		$options    = is_array( $field['options'] ?? null ) ? $field['options'] : array();
		$key        = (string) $field['key'];
		$error_id   = $this->field_error_id( $key );
		$required   = $this->field_has_rule( $field, 'required' );
		$accessible = Field_Markup::accessible_label_attr( (string) $field['label'], $key );

		// Choice-group legends FOLLOW the form label position (point 12b): the
		// form-root `--label-{left,top,inside}` class drives the fieldset grid in
		// CSS — left puts the legend in the label column beside the options, top
		// stacks it above. The legend stays VISIBLE in every position (including
		// `inside`) because a grouped control has no placeholder substitute. The
		// options live in a `.pwforms-field__choices` wrapper so the fieldset can
		// be a two-track grid (legend + choices) reliably across browsers.
		$legend_class = 'pwforms-field__label';

		ob_start();
		?>
		<fieldset
			<?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped field wrapper attributes. ?>
			aria-invalid="false"
			aria-describedby="<?php echo esc_attr( $error_id ); ?>"
			<?php echo $accessible; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in builder. ?>
			<?php echo $required ? 'aria-required="true"' : ''; ?>
		>
			<legend class="<?php echo esc_attr( $legend_class ); ?>"><?php echo esc_html( (string) $field['label'] ); ?><?php echo $this->field_required_indicator( $field ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static escaped markup. ?></legend>
			<div class="pwforms-field__choices">
				<?php foreach ( $options as $option ) : ?>
					<?php if ( is_array( $option ) ) : ?>
						<label class="pwforms-field__choice">
							<input
								type="checkbox"
								name="<?php echo esc_attr( $key ); ?>[]"
								value="<?php echo esc_attr( (string) ( $option['value'] ?? '' ) ); ?>"
								<?php checked( true, (bool) ( $option['defaultChecked'] ?? false ) ); ?>
							/>
							<span><?php echo esc_html( (string) ( $option['label'] ?? '' ) ); ?></span>
						</label>
					<?php endif; ?>
				<?php endforeach; ?>
			</div>
			<?php echo $this->field_error_node( $key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static escaped markup. ?>
		</fieldset>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Render radio buttons.
	 *
	 * @param array<string, mixed> $field              Field schema.
	 * @param string               $wrapper_attributes Escaped block wrapper attributes.
	 * @return string
	 */
	private function render_radio_buttons( array $field, string $wrapper_attributes ): string {
		$options       = is_array( $field['options'] ?? null ) ? $field['options'] : array();
		$default_value = (string) ( $field['defaultValue'] ?? '' );
		$key           = (string) $field['key'];
		$error_id      = $this->field_error_id( $key );
		$required      = $this->field_has_rule( $field, 'required' );
		$accessible    = Field_Markup::accessible_label_attr( (string) $field['label'], $key );

		// Choice-group legends FOLLOW the form label position (point 12b), driven
		// by the form-root `--label-*` class in CSS. The legend stays VISIBLE in
		// every position; options live in `.pwforms-field__choices` so the
		// fieldset can be a two-track grid (legend column + choices column) in
		// left mode and stacked in top/inside mode.
		$legend_class = 'pwforms-field__label';

		ob_start();
		?>
		<fieldset
			<?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped field wrapper attributes. ?>
			aria-invalid="false"
			aria-describedby="<?php echo esc_attr( $error_id ); ?>"
			<?php echo $accessible; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in builder. ?>
			<?php echo $required ? 'aria-required="true"' : ''; ?>
		>
			<legend class="<?php echo esc_attr( $legend_class ); ?>"><?php echo esc_html( (string) $field['label'] ); ?><?php echo $this->field_required_indicator( $field ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static escaped markup. ?></legend>
			<div class="pwforms-field__choices">
				<?php foreach ( $options as $option ) : ?>
					<?php if ( is_array( $option ) ) : ?>
						<?php $value = (string) ( $option['value'] ?? '' ); ?>
						<label class="pwforms-field__choice">
							<input
								type="radio"
								name="<?php echo esc_attr( $key ); ?>"
								value="<?php echo esc_attr( $value ); ?>"
								<?php checked( $default_value, $value ); ?>
							/>
							<span><?php echo esc_html( (string) ( $option['label'] ?? '' ) ); ?></span>
						</label>
					<?php endif; ?>
				<?php endforeach; ?>
			</div>
			<?php echo $this->field_error_node( $key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static escaped markup. ?>
		</fieldset>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Render a dropdown.
	 *
	 * @param array<string, mixed> $field              Field schema.
	 * @param string               $wrapper_attributes Escaped block wrapper attributes.
	 * @return string
	 */
	private function render_dropdown( array $field, string $wrapper_attributes ): string {
		$options       = is_array( $field['options'] ?? null ) ? $field['options'] : array();
		$default_value = (string) ( $field['defaultValue'] ?? '' );
		$key           = (string) $field['key'];
		$error_id      = $this->field_error_id( $key );
		$constraints   = $this->field_constraint_attrs( $field );
		$accessible    = Field_Markup::accessible_label_attr( (string) $field['label'], $key );

		// A <select> has no placeholder text, so its visible label stays in every
		// label position (including `inside`).
		//
		// Point 13: the leading prompt option is INDEPENDENT of the default
		// value. It renders only when `showPlaceholder` is true (default), using
		// the configured placeholder text or a generic "Choose an option"
		// fallback. When false, no prompt option renders — the first real option
		// is the implicit default unless `defaultValue` pre-selects another. A
		// Required-state guidance comes from the semantic rule indicator and
		// aria-required, without a competing native validation branch.
		$label_class       = 'pwforms-field__label';
		$show_placeholder  = ! isset( $field['showPlaceholder'] ) || (bool) $field['showPlaceholder'];
		$unmatched_default = ! $show_placeholder && (bool) ( $field['defaultUnmatched'] ?? false );
		$placeholder       = (string) ( $field['placeholder'] ?? '' );
		if ( '' === $placeholder ) {
			$placeholder = __( 'Choose an option', 'presswow-forms' );
		}

		ob_start();
		?>
		<label <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped field wrapper attributes. ?>>
			<span class="<?php echo esc_attr( $label_class ); ?>"><?php echo esc_html( (string) $field['label'] ); ?><?php echo $this->field_required_indicator( $field ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static escaped markup. ?></span>
			<select
				class="pwforms-field__control"
				name="<?php echo esc_attr( $key ); ?>"
				<?php echo $accessible; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in builder. ?>
				aria-invalid="false"
				aria-describedby="<?php echo esc_attr( $error_id ); ?>"
				<?php echo $constraints; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each attribute escaped in builder. ?>
			>
				<?php if ( $unmatched_default ) : ?>
					<option value="" hidden disabled selected data-pwforms-empty-selection></option>
				<?php endif; ?>
				<?php if ( $show_placeholder ) : ?>
					<option value=""><?php echo esc_html( $placeholder ); ?></option>
				<?php endif; ?>
				<?php foreach ( $options as $option ) : ?>
					<?php if ( is_array( $option ) ) : ?>
						<?php $value = (string) ( $option['value'] ?? '' ); ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $default_value, $value ); ?>>
							<?php echo esc_html( (string) ( $option['label'] ?? '' ) ); ?>
						</option>
					<?php endif; ?>
				<?php endforeach; ?>
			</select>
			<?php echo $this->field_error_node( $key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static escaped markup. ?>
		</label>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Render a marked core Columns block with PressWOW label-position context.
	 *
	 * @param array<string, mixed> $block          Parsed block.
	 * @param string               $label_position Inherited label position.
	 * @return string
	 */
	private function render_form_columns( array $block, string $label_position ): string {
		$attr          = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		$override      = $this->form_columns_label_position( $attr );
		$next_position = 'inherit' === $override ? $label_position : $override;
		$inner_blocks  = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
		$classes       = array(
			'wp-block-columns',
			'pwforms-form-columns',
			'pwforms-form-columns--label-' . $next_position,
		);

		if ( ! empty( $attr['className'] ) ) {
			$classes[] = $this->sanitize_class_list( (string) $attr['className'] );
		}

		$html = '';
		foreach ( $inner_blocks as $inner_block ) {
			if ( ! is_array( $inner_block ) ) {
				continue;
			}

			$name = (string) ( $inner_block['blockName'] ?? '' );
			if ( 'core/column' === $name ) {
				$html .= $this->render_form_column( $inner_block, $next_position );
				continue;
			}

			$html .= $this->render_blocks( array( $inner_block ), $next_position );
		}

		$markup = sprintf(
			'<div class="%1$s">%2$s</div>',
			esc_attr( trim( implode( ' ', array_filter( $classes ) ) ) ),
			$html
		);

		return $this->decorate_condition_root( $markup, $attr );
	}

	/**
	 * Render a core Column child inside Form Columns.
	 *
	 * @param array<string, mixed> $block          Parsed block.
	 * @param string               $label_position Inherited label position.
	 * @return string
	 */
	private function render_form_column( array $block, string $label_position ): string {
		$attr         = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		$inner_blocks = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
		$classes      = array( 'wp-block-column' );

		if ( ! empty( $attr['className'] ) ) {
			$classes[] = $this->sanitize_class_list( (string) $attr['className'] );
		}

		$markup = sprintf(
			'<div class="%1$s">%2$s</div>',
			esc_attr( trim( implode( ' ', array_filter( $classes ) ) ) ),
			$this->render_blocks( $inner_blocks, $label_position )
		);

		return $this->decorate_condition_root( $markup, $attr );
	}

	/**
	 * Render submit button.
	 *
	 * @param array<string, mixed> $attr Attributes.
	 * @return string
	 */
	private function render_submit_button( array $attr ): string {
		$label = sanitize_text_field( (string) ( $attr['label'] ?? __( 'Submit', 'presswow-forms' ) ) );
		$name  = '' === $label ? Button_Accessibility::fallback_name( 'submit' ) : '';

		return '<div class="wp-block-buttons">' . Field_Markup::button( $label, 'submit', '', '', $name ) . '</div>';
	}

	/**
	 * Render form buttons.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed child button blocks.
	 * @return string
	 */
	private function render_buttons( array $blocks ): string {
		$html       = '';
		$attributes = array();

		foreach ( $blocks as $block ) {
			$name = (string) ( $block['blockName'] ?? '' );
			$attr = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();

			if ( 'pwforms/button' !== $name ) {
				continue;
			}

			$attributes[] = $attr;
		}

		$names = Button_Accessibility::group_fallback_names( $attributes );
		foreach ( $attributes as $index => $attr ) {
			$html .= $this->render_button( $attr, $names[ $index ] );
		}

		return '<div class="pwforms-form__validation-message" data-pwforms-validation-message role="alert" aria-live="assertive"></div>'
			. '<div class="wp-block-buttons">' . $html . '</div>';
	}

	/**
	 * Render a form action button.
	 *
	 * @param array<string, mixed> $attr            Attributes.
	 * @param string|null          $accessible_name Group-assigned accessible name.
	 * @return string
	 */
	private function render_button( array $attr, ?string $accessible_name = null ): string {
		$text   = sanitize_text_field( (string) ( $attr['text'] ?? __( 'Submit', 'presswow-forms' ) ) );
		$action = (string) ( $attr['action'] ?? 'submit' );
		$reason = '';
		if ( null !== $this->render_page_position ) {
			if ( 'previous' === $action && 0 === $this->render_page_position ) {
				$reason = 'no-previous-page';
			} elseif ( 'next' === $action && $this->render_page_position >= $this->render_page_count - 1 ) {
				$reason = 'no-next-page';
			}
		}
		$name = null !== $accessible_name
			? $accessible_name
			: ( '' === $text ? Button_Accessibility::fallback_name( $action ) : '' );

		return Field_Markup::button( $text, $action, (string) ( $attr['className'] ?? '' ), $reason, $name );
	}

	/**
	 * Build the non-secret embed-identifier data attributes (WX-3).
	 *
	 * Emits `data-pwforms-source-id` (host post ID) and `data-pwforms-embed-id`
	 * (this embed's persisted UUID) so the frontend
	 * can echo them back on submit; the server re-derives the trusted overrides
	 * from those identifiers. They are NOT secrets and NOT capabilities — at worst
	 * a tampered pair makes the server fall back to the form's own settings. Each
	 * attribute is omitted when its value is absent (direct form-CPT view / non-embed
	 * render), and each value is escaped.
	 *
	 * @param int    $source_id Host post ID. <= 0 omits the attribute.
	 * @param string $embed_id Persisted UUID. '' omits the attribute.
	 * @return string Pre-escaped attribute string (may be empty).
	 */
	private function embed_identifier_attrs( int $source_id, string $embed_id ): string {
		$attrs = array();

		if ( $source_id > 0 ) {
			$attrs[] = sprintf( 'data-pwforms-source-id="%s"', esc_attr( (string) $source_id ) );
		}

		if ( '' !== $embed_id ) {
			$attrs[] = sprintf( 'data-pwforms-embed-id="%s"', esc_attr( $embed_id ) );
		}

		return implode( ' ', $attrs );
	}

	/**
	 * Normalize a label position.
	 *
	 * @param string $position      Raw position.
	 * @param bool   $allow_inherit Whether inherit is allowed.
	 * @return string
	 */
	private function normalize_label_position( string $position, bool $allow_inherit = false ): string {
		$allowed = array( 'left', 'top', 'inside' );
		if ( $allow_inherit ) {
			$allowed[] = 'inherit';
		}

		return in_array( $position, $allowed, true ) ? $position : 'left';
	}

	/**
	 * Whether core Columns is marked as Form Columns.
	 *
	 * @param array<string, mixed> $attr Block attributes.
	 * @return bool
	 */
	private function is_form_columns_block( array $attr ): bool {
		return 'form-columns' === (string) ( $attr['pwformsRole'] ?? '' )
			|| str_contains( ' ' . (string) ( $attr['className'] ?? '' ) . ' ', ' pwforms-form-columns ' );
	}

	/**
	 * Get Form Columns label-position override.
	 *
	 * @param array<string, mixed> $attr Block attributes.
	 * @return string
	 */
	private function form_columns_label_position( array $attr ): string {
		$position = (string) ( $attr['pwformsLabelPosition'] ?? '' );
		if ( '' !== $position ) {
			return $this->normalize_label_position( $position, true );
		}

		$class_name = (string) ( $attr['className'] ?? '' );
		$parts      = preg_split( '/\s+/', $class_name );
		if ( ! is_array( $parts ) ) {
			return 'inherit';
		}

		foreach ( $parts as $part ) {
			if ( str_starts_with( $part, 'pwforms-label-position-' ) ) {
				return $this->normalize_label_position( str_replace( 'pwforms-label-position-', '', $part ), true );
			}
		}

		return 'inherit';
	}

	/**
	 * Sanitize a space-separated class list.
	 *
	 * @param string $classes Raw class list.
	 * @return string
	 */
	private function sanitize_class_list( string $classes ): string {
		$parts = preg_split( '/\s+/', $classes );
		if ( ! is_array( $parts ) ) {
			return '';
		}

		$clean = array_filter( array_map( 'sanitize_html_class', $parts ) );

		return implode( ' ', $clean );
	}

	/**
	 * Render an editor preview message.
	 *
	 * @param string $message Message.
	 * @return string
	 */
	private function preview_message( string $message ): string {
		return '<div class="pwforms-form__preview-message">' . esc_html( $message ) . '</div>';
	}

	/** Render a non-interactive public failure when no generation can be proven. */
	private function unavailable_message(): string {
		return '<div class="pwforms-form__unavailable" data-pwforms-form-unavailable role="alert">'
			. esc_html__( 'This form is temporarily unavailable. Reload the page to try again.', 'presswow-forms' )
			. '</div>';
	}
}
