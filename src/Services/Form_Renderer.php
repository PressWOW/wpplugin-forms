<?php
/**
 * Form renderer.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

use PressWOW\Forms\Blocks\Field_Markup;
use PressWOW\Forms\Frontend\Asset_Loader;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Formulas\Field_Default_Resolver;
use PressWOW\Forms\Services\Visibility\Visibility_Schema;

/** Renders form posts. */
final class Form_Renderer {

	private Field_Default_Resolver $default_resolver;
	private Render_Generation_Token $render_generation;
	private ?Render_Context $active_context = null;

	/** @var array<string, int>|null */
	private static ?array $valid_timezones = null;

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
	 * @param array<string, mixed> $attributes Trusted saved embed block attributes.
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

		$label_position = $this->normalize_label_position(
			! empty( $attributes['overrideLabelPosition'] )
				? (string) ( $attributes['labelPosition'] ?? 'left' )
				: (string) get_post_meta( $form_id, Meta_Keys::LABEL_POSITION, true )
		);

		if ( $is_preview && $first_page_only ) {
			return $this->render_first_page_preview( $form_id, $label_position );
		}

		$public_generation = $is_preview ? null : $this->render_generation->capture( $form_id, $source_id, $embed_id, '', $allow_rendered_host );
		if ( ! $is_preview && ! $public_generation instanceof Verified_Render_Generation ) {
			return '<div class="pwforms-form__unavailable" data-pwforms-form-unavailable role="alert">'
				. esc_html__( 'This form is temporarily unavailable. Reload the page to try again.', 'presswow-forms' )
				. '</div>';
		}

		if ( $public_generation instanceof Verified_Render_Generation ) {
			$schema         = $public_generation->snapshot['schema'];
			$blocks         = $public_generation->snapshot['blocks'];
			$label_position = $public_generation->placement->effective_settings['label_position'];
		} else {
			$loaded = $this->load_preview_schema( $form_id );
			if ( null === $loaded ) {
				return $this->preview_message( __( 'This form contains an unavailable synced pattern.', 'presswow-forms' ) );
			}
			[ $blocks, $schema ] = $loaded;
		}

		$prepared = $this->prepare_render_state( $form_id, $schema, $blocks );
		$context  = array() === $prepared['pages'] ? $prepared['context']->with_page_position( 0 ) : $prepared['context'];
		$html     = $this->render_blocks( $prepared['blocks'], $label_position, $context );
		if ( '' === trim( $html ) ) {
			$html = $this->preview_message( __( 'This form has no fields yet.', 'presswow-forms' ) );
		}

		$extra_attrs = array();
		if ( $public_generation instanceof Verified_Render_Generation ) {
			$token = $this->render_generation->issue_verified( $form_id, $source_id, $embed_id, $public_generation );
			if ( '' !== $token ) {
				$extra_attrs[] = 'data-pwforms-generation-token="' . esc_attr( $token ) . '"';
			}
		}
		if ( $source_id > 0 ) {
			$extra_attrs[] = 'data-pwforms-source-id="' . esc_attr( (string) $source_id ) . '"';
		}
		if ( '' !== $embed_id ) {
			$extra_attrs[] = 'data-pwforms-embed-id="' . esc_attr( $embed_id ) . '"';
		}

		$classes       = 'pwforms-form pwforms-form--label-' . $label_position . ( $is_preview ? ' pwforms-form--preview' : '' );
		$wrapper_attrs = $is_preview
			? 'class="' . esc_attr( $classes ) . '"'
			: Field_Markup::block_wrapper_attributes( 'pwforms/form', $attributes, array( 'class' => $classes ) );
		return $this->render_form_shell( $form_id, $wrapper_attrs, $html, $prepared['context'], implode( ' ', $extra_attrs ), '', $is_preview );
	}

	/**
	 * Render a response page from its immutable compiled generation.
	 *
	 * @param array<string, mixed>      $snapshot       Verified response schema snapshot.
	 * @param array<string, mixed>|null $runtime_values Accumulated response values.
	 */
	public function render_snapshot_page( int $form_id, int $page_index, array $snapshot, ?array $runtime_values = null, string $label_position = 'left' ): string {
		$schema = is_array( $snapshot['schema'] ?? null ) ? $snapshot['schema'] : array();
		$blocks = is_array( $snapshot['blocks'] ?? null ) ? $snapshot['blocks'] : array();

		return $this->render_compiled_page( $form_id, $page_index, $schema, $blocks, $runtime_values, $this->normalize_label_position( $label_position ) )['html'];
	}

	/** Intercept nested plugin blocks and Form Columns inside Core containers before WordPress renders them. */
	public function pre_render_nested_block( mixed $pre_render, mixed $block, mixed $parent_block = null ): mixed {
		if ( null !== $pre_render || ! $parent_block instanceof \WP_Block || ! is_array( $block ) ) {
			return $pre_render;
		}

		$context = $this->active_context;
		if ( null === $context || null === $context->nested_label_position ) {
			return $pre_render;
		}

		$name = (string) ( $block['blockName'] ?? '' );
		if ( str_starts_with( $name, 'pwforms/' ) ) {
			return $this->render_plugin_block( $block, $context->nested_label_position, $context );
		}

		if ( 'core/columns' === $name && $this->is_form_columns_block( is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array() ) ) {
			return $this->render_form_columns( $block, $context->nested_label_position, $context );
		}

		return $pre_render;
	}

	/** Decorate a Core block root rendered by WordPress with condition and Form Columns attributes. */
	public function decorate_rendered_block( mixed $html, mixed $block ): string {
		$html = is_string( $html ) ? $html : '';
		if ( '' === $html || ! is_array( $block ) ) {
			return $html;
		}

		$attr    = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		$classes = null !== $this->active_context
			&& null !== $this->active_context->nested_label_position
			&& 'core/columns' === (string) ( $block['blockName'] ?? '' )
			&& $this->is_form_columns_block( $attr )
			? array( 'pwforms-form-columns', 'pwforms-form-columns--label-' . $this->active_context->nested_label_position )
			: array();

		return $this->decorate_condition_root( $html, $attr, $classes );
	}

	/** @return array{0: array<int, array<string, mixed>>, 1: array<string, array<string, mixed>>}|null */
	private function load_preview_schema( int $form_id ): ?array {
		try {
			$blocks = $this->schema_parser->parse_form_blocks( $form_id );
			return array( $blocks, $this->schema_parser->parse_blocks( $blocks ) );
		} catch ( \RuntimeException ) {
			return null;
		}
	}

	private function render_first_page_preview( int $form_id, string $label_position ): string {
		$loaded = $this->load_preview_schema( $form_id );
		if ( null === $loaded ) {
			return $this->preview_message( __( 'This form contains an unavailable synced pattern.', 'presswow-forms' ) );
		}

		[ $blocks, $schema ] = $loaded;
		$compiled            = $this->render_compiled_page( $form_id, 0, $schema, $blocks, null, $label_position );
		$page_html           = $compiled['html'];
		$badge               = '';

		if ( '' === trim( $page_html ) || $compiled['empty'] ) {
			$page_html = $this->preview_message( __( 'This form has no fields yet.', 'presswow-forms' ) );
		} elseif ( $compiled['context']->page_count > 1 ) {
			$badge = sprintf(
				'<p class="pwforms-form__page-badge">%s</p>',
				esc_html(
					sprintf(
						/* translators: %d: total number of pages in the form. */
						__( 'Page 1 of %d', 'presswow-forms' ),
						$compiled['context']->page_count
					)
				)
			);
		}

		return $this->render_form_shell(
			$form_id,
			'class="' . esc_attr( 'pwforms-form pwforms-form--label-' . $label_position . ' pwforms-form--preview pwforms-form--preview-page' ) . '"',
			$page_html,
			$compiled['context'],
			'data-pwforms-preview="first-page"',
			$badge,
			true
		);
	}

	private function render_form_shell(
		int $form_id,
		string $wrapper_attrs,
		string $content_html,
		Render_Context $context,
		string $extra_attrs = '',
		string $before_content = '',
		bool $is_preview = false
	): string {
		return sprintf(
			'<form %1$s aria-label="%2$s" data-pwforms-form data-form-id="%3$s" data-pwforms-instance="%4$s"%5$s novalidate>'
			. '<div class="pwforms-form__message" data-pwforms-message data-pwforms-status-message role="status" aria-live="polite"></div>'
			. '%6$s<div class="pwforms-form__content">%7$s</div>%8$s%9$s%10$s%11$s</form>',
			$wrapper_attrs,
			esc_attr( trim( wp_strip_all_tags( get_the_title( $form_id ) ) ) ),
			esc_attr( (string) $form_id ),
			esc_attr( $context->error_id_prefix ),
			'' !== $extra_attrs ? ' ' . $extra_attrs : '',
			$before_content,
			$content_html,
			$this->render_json_script( 'data-pwforms-schema', array_values( $context->fields ) ),
			$this->render_formula_context(),
			$this->render_json_script( 'data-pwforms-visibility-schema', $context->visibility_descriptors ),
			$is_preview ? $this->render_preview_block_support_styles( $content_html ) : ''
		);
	}

	private function render_preview_block_support_styles( string $content_html ): string {
		$store = '' !== $content_html && class_exists( \WP_Style_Engine::class ) ? \WP_Style_Engine::get_store( 'block-supports' ) : null;
		if ( null === $store ) {
			return '';
		}

		$rules = array_values(
			array_filter(
				$store->get_all_rules(),
				static fn( \WP_Style_Engine_CSS_Rule $rule ): bool => 1 === preg_match( '/\.([a-zA-Z0-9_-]+)/', $rule->get_selector(), $matches ) && str_contains( $content_html, $matches[1] )
			)
		);
		$css   = array() !== $rules ? \WP_Style_Engine::compile_stylesheet_from_css_rules( $rules, array( 'prettify' => false ) ) : '';

		return '' !== $css ? '<style data-pwforms-preview-styles>' . str_ireplace( '</style', '<\/style', $css ) . '</style>' : '';
	}

	/**
	 * Hydrate field keys + resolved defaults in one pass, annotate visibility, and build context.
	 *
	 * @param array<string, array<string, mixed>> $schema Ordered resolved field schema.
	 * @param array<int, array<string, mixed>>    $blocks Parsed block tree.
	 * @return array{blocks: array<int, array<string, mixed>>, pages: array<int, array<string, mixed>>, context: Render_Context}
	 */
	private function prepare_render_state( int $form_id, array $schema, array $blocks ): array {
		$schema_keys = array_map( 'strval', array_keys( $schema ) );
		$cursor      = 0;
		$hydrated    = $this->hydrate_field_blocks( $blocks, $schema, $schema_keys, $cursor );
		if ( count( $schema_keys ) !== $cursor ) {
			$collected = array();
			$this->collect_field_attrs( $blocks, $collected );
			$fallback_keys = Field_Key::assign( $collected );
			$cursor        = 0;
			$hydrated      = $this->hydrate_field_blocks( $blocks, $schema, $fallback_keys, $cursor );
		}

		$visibility_schema = new Visibility_Schema( $hydrated, $schema );
		$annotated         = $visibility_schema->blocks();
		$pages             = array();
		foreach ( $annotated as $block ) {
			if ( is_array( $block ) && 'pwforms/page' === (string) ( $block['blockName'] ?? '' ) ) {
				$pages[] = $block;
			}
		}

		return array(
			'blocks'  => $annotated,
			'pages'   => $pages,
			'context' => new Render_Context(
				wp_unique_id( 'pwforms-' . $form_id . '-' ),
				$schema,
				$visibility_schema->descriptors(),
				array() === $pages ? 1 : count( $pages )
			),
		);
	}

	/**
	 * @param array<string, array<string, mixed>> $schema         Ordered field schema.
	 * @param array<int, array<string, mixed>>    $blocks         Parsed form blocks.
	 * @param array<string, mixed>|null           $runtime_values Accumulated response values.
	 * @return array{html: string, empty: bool, context: Render_Context}
	 */
	private function render_compiled_page(
		int $form_id,
		int $page_index,
		array $schema,
		array $blocks,
		?array $runtime_values,
		string $label_position
	): array {
		if ( null !== $runtime_values ) {
			$schema = $this->resolve_runtime_defaults( $schema, $runtime_values );
		}

		$prepared = $this->prepare_render_state( $form_id, $schema, $blocks );
		$pages    = $prepared['pages'];
		$context  = $prepared['context'];

		if ( array() !== $pages ) {
			if ( ! isset( $pages[ $page_index ] ) ) {
				return array(
					'html'    => '',
					'empty'   => true,
					'context' => $context,
				);
			}
			$rendered = $this->render_page_block( $pages[ $page_index ], $label_position, $context, $page_index, $page_index );
			return $rendered + array( 'context' => $context );
		}

		if ( 0 !== $page_index ) {
			return array(
				'html'    => '',
				'empty'   => true,
				'context' => $context,
			);
		}

		$page_context = $context->with_page_position( 0 );
		$inner        = $this->render_blocks( $prepared['blocks'], $label_position, $page_context );

		return array(
			'html'    => $this->wrap_page( $inner, array(), $page_context, 0 ),
			'empty'   => '' === trim( $inner ),
			'context' => $context,
		);
	}

	/**
	 * Inject resolved keys and defaults into field blocks in a single O(N) pass.
	 *
	 * @param array<int, array<string, mixed>>    $blocks Parsed blocks.
	 * @param array<string, array<string, mixed>> $schema Resolved field schema.
	 * @param array<int, string>                  $keys   Keys in document order.
	 * @return array<int, array<string, mixed>>
	 */
	private function hydrate_field_blocks( array $blocks, array $schema, array $keys, int &$cursor ): array {
		foreach ( $blocks as $index => $block ) {
			$name = (string) ( $block['blockName'] ?? '' );
			if ( Field_Markup::is_field_block( $name ) ) {
				$attr             = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
				$key              = $keys[ $cursor++ ] ?? Field_Key::EMPTY_LABEL_KEY;
				$attr['fieldKey'] = $key;
				if ( isset( $schema[ $key ]['defaultValue'] ) ) {
					$field                             = $schema[ $key ];
					$attr['defaultValue']              = 'password' === ( $field['inputType'] ?? '' ) ? '' : (string) $field['defaultValue'];
					$attr['autocomplete']              = (string) ( $field['autocomplete'] ?? 'off' );
					$attr['pwformsHasAuthoredDefault'] = (bool) ( $field['hasAuthoredDefault'] ?? false );
					$attr['pwformsDefaultUnmatched']   = (bool) ( $field['defaultUnmatched'] ?? false );
				}
				$blocks[ $index ]['attrs'] = $attr;
			}

			$inner = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			if ( array() !== $inner ) {
				$blocks[ $index ]['innerBlocks'] = $this->hydrate_field_blocks( $inner, $schema, $keys, $cursor );
			}
		}

		return $blocks;
	}

	/**
	 * @param array<int, array<string, mixed>>                   $blocks Parsed blocks.
	 * @param array<int, array{label: string, fieldKey: string}> $fields Collected descriptors.
	 */
	private function collect_field_attrs( array $blocks, array &$fields ): void {
		foreach ( $blocks as $block ) {
			if ( Field_Markup::is_field_block( (string) ( $block['blockName'] ?? '' ) ) ) {
				$attr     = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
				$fields[] = array(
					'label'    => (string) ( $attr['label'] ?? '' ),
					'fieldKey' => (string) ( $attr['fieldKey'] ?? '' ),
				);
			}
			$inner = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			if ( array() !== $inner ) {
				$this->collect_field_attrs( $inner, $fields );
			}
		}
	}

	/** @param array<int, array<string, mixed>> $blocks Parsed blocks. */
	private function render_blocks( array $blocks, string $label_position, Render_Context $context ): string {
		$html          = '';
		$page_position = 0;

		foreach ( $blocks as $block ) {
			$name = (string) ( $block['blockName'] ?? '' );
			$attr = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();

			if ( 'pwforms/page' === $name ) {
				$html .= $this->render_page_block( $block, $label_position, $context, null, $page_position++ )['html'];
			} elseif ( str_starts_with( $name, 'pwforms/' ) ) {
				$html .= $this->render_plugin_block( $block, $label_position, $context );
			} elseif ( 'core/columns' === $name && $this->is_form_columns_block( $attr ) ) {
				$html .= $this->render_form_columns( $block, $label_position, $context );
			} else {
				$html .= $this->render_core_block( $block, $label_position, $context );
			}
		}

		return $html;
	}

	/**
	 * @param array<string, array<string, mixed>> $schema         Ordered resolved schema.
	 * @param array<string, mixed>                $runtime_values Accumulated normalized draft values.
	 * @return array<string, array<string, mixed>>
	 */
	private function resolve_runtime_defaults( array $schema, array $runtime_values ): array {
		$context = array();
		$labels  = array();

		foreach ( $schema as $key => &$field ) {
			$value = 'password' === ( $field['inputType'] ?? '' )
				? ''
				: ( array_key_exists( $key, $runtime_values )
					? $runtime_values[ $key ]
					: ( ! empty( $field['calculated'] )
						? $this->default_resolver->calculate_value( $field, $context, $labels )
						: ( $field['defaultValue'] ?? '' ) ) );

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
	 * @param array<string, mixed> $block Parsed page block.
	 * @return array{html: string, empty: bool}
	 */
	private function render_page_block(
		array $block,
		string $label_position,
		Render_Context $context,
		?int $forced_index = null,
		?int $availability_position = null
	): array {
		$attr         = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		$inner        = $this->without_blank_managed_page_heading( is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array() );
		$position     = $availability_position ?? $forced_index ?? (int) ( $attr['pageIndex'] ?? 0 );
		$page_context = $context->with_page_position( $position );
		$markup       = $this->render_blocks( $inner, $label_position, $page_context );
		$heading_id   = '';

		if ( $this->has_managed_page_heading( $inner ) ) {
			[ $markup, $heading_id ] = $this->identify_managed_page_heading(
				$markup,
				sanitize_html_class( $page_context->error_id_prefix . 'page-' . $position . '-heading' )
			);
		}

		return array(
			'html'  => $this->decorate_condition_root( $this->wrap_page( $markup, $attr, $page_context, $forced_index, $heading_id ), $attr ),
			'empty' => '' === trim( $markup ),
		);
	}

	/** @param array<int, array<string, mixed>> $blocks Page inner blocks. */
	private function has_managed_page_heading( array $blocks ): bool {
		$first = $blocks[0] ?? null;
		return is_array( $first )
			&& 'core/heading' === (string) ( $first['blockName'] ?? '' )
			&& 2 === (int) ( is_array( $first['attrs'] ?? null ) ? ( $first['attrs']['level'] ?? 2 ) : 2 );
	}

	/** @return array{0: string, 1: string} */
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

		$label_id = $generated_id . '-label';
		$updated  = $tag->get_updated_html();
		$count    = 0;
		$labelled = preg_replace_callback(
			'/<h2\b((?:[^>"\']+|"[^"]*"|\'[^\']*\')*)>([\s\S]*?)<\/h2\s*>/i',
			static fn( array $m ): string => sprintf( '<h2%1$s><span data-pwforms-page-heading-label="" id="%2$s">%3$s</span></h2>', $m[1], esc_attr( $label_id ), $m[2] ),
			$updated,
			1,
			$count
		);

		return is_string( $labelled ) && 1 === $count ? array( $labelled, $label_id ) : array( $updated, '' );
	}

	/**
	 * @param array<int, array<string, mixed>> $blocks Page inner blocks.
	 * @return array<int, array<string, mixed>>
	 */
	private function without_blank_managed_page_heading( array $blocks ): array {
		if ( ! $this->has_managed_page_heading( $blocks ) ) {
			return $blocks;
		}

		$html = (string) ( $blocks[0]['innerHTML'] ?? '' );
		$tag  = new \WP_HTML_Tag_Processor( $html );
		if ( $tag->next_tag( array( 'tag_name' => 'H2' ) ) ) {
			$aria_label       = $tag->get_attribute( 'aria-label' );
			$aria_labelled_by = $tag->get_attribute( 'aria-labelledby' );
			if ( ( is_string( $aria_label ) && '' !== trim( $aria_label ) ) || ( is_string( $aria_labelled_by ) && '' !== trim( $aria_labelled_by ) ) ) {
				return $blocks;
			}
		}

		$text = preg_replace( '/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', '', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( null === $text || '' !== $text ) {
			return $blocks;
		}

		return array_slice( $blocks, 1 );
	}

	/** @param array<string, mixed> $attr Page block attributes. */
	private function wrap_page( string $inner_html, array $attr, Render_Context $context, ?int $forced_index = null, string $heading_id = '' ): string {
		$page_index = $forced_index ?? (int) ( $attr['pageIndex'] ?? 0 );
		$position   = $context->page_position ?? $page_index;
		$page_key   = sanitize_key( (string) ( $attr['pageKey'] ?? '' ) );
		$label_attr = '' !== $heading_id
			? ' aria-labelledby="' . esc_attr( $heading_id ) . '"'
			: ' aria-label="' . esc_attr(
				sprintf(
					/* translators: 1: current step number, 2: total steps. */
					__( 'Step %1$d of %2$d', 'presswow-forms' ),
					$position + 1,
					max( 1, $context->page_count )
				)
			) . '"';

		return sprintf(
			'<div class="pwforms-page" data-page-index="%1$s" data-page-key="%2$s" role="group" tabindex="-1"%3$s data-pwforms-page-label-source="%4$s"><div class="pwforms-page__content">%5$s</div></div>',
			esc_attr( (string) $page_index ),
			esc_attr( '' !== $page_key ? $page_key : 'page-' . $page_index ),
			$label_attr,
			'' !== $heading_id ? 'heading' : 'step',
			$inner_html
		);
	}

	/** @param array<string, mixed> $block Parsed block. */
	private function render_plugin_block( array $block, string $label_position, Render_Context $context ): string {
		$name = (string) ( $block['blockName'] ?? '' );
		$attr = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();

		if ( 'pwforms/buttons' === $name ) {
			$buttons = array();
			foreach ( is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array() as $inner_block ) {
				if ( is_array( $inner_block ) && 'pwforms/button' === (string) ( $inner_block['blockName'] ?? '' ) ) {
					$buttons[] = is_array( $inner_block['attrs'] ?? null ) ? $inner_block['attrs'] : array();
				}
			}
			return Field_Markup::render_buttons( $buttons, $context->page_position, $context->page_count, $attr );
		}

		if ( 'pwforms/button' === $name ) {
			return Field_Markup::render_button( $attr, null, $context->page_position, $context->page_count );
		}

		$field = $context->fields[ (string) ( $attr['fieldKey'] ?? '' ) ] ?? null;
		if ( ! is_array( $field ) ) {
			$parsed = $this->schema_parser->parse_blocks(
				array(
					array(
						'blockName' => $name,
						'attrs'     => $attr,
					),
				)
			);
			$field  = reset( $parsed );
		}
		if ( ! is_array( $field ) ) {
			return '';
		}

		$wrapper = Field_Markup::block_wrapper_attributes( $name, $attr, array( 'class' => 'pwforms-field pwforms-field--' . (string) $field['type'] ) );
		return $this->decorate_condition_root( Field_Markup::render_field( $field, $wrapper, $label_position, $context->error_id_prefix ), $attr );
	}

	private function render_json_script( string $data_attr, mixed $payload, string $fallback = '[]' ): string {
		$json = wp_json_encode( $payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		return '<script type="application/json" ' . $data_attr . '>' . ( is_string( $json ) ? $json : $fallback ) . '</script>';
	}

	private function render_formula_context(): string {
		self::$valid_timezones ??= array_flip( timezone_identifiers_list( \DateTimeZone::ALL_WITH_BC ) );
		$timezone                = wp_timezone_string();
		if (
			( 'Factory' === $timezone || ! isset( self::$valid_timezones[ $timezone ] ) )
			&& 1 !== preg_match( '/^[+-](?:[01]\d|2[0-3]):[0-5]\d$/D', $timezone )
		) {
			$timezone = 'UTC';
		}

		return $this->render_json_script(
			'data-pwforms-formula-context',
			array(
				'timezone'        => $timezone,
				'serverTimestamp' => current_datetime()->format( DATE_RFC3339 ),
			),
			'{}'
		);
	}

	/** @param array<string, mixed> $block Parsed Core block. */
	private function render_core_block( array $block, string $label_position, Render_Context $context ): string {
		$previous             = $this->active_context;
		$this->active_context = $context->with_nested_label_position( $label_position );
		if ( null === $previous ) {
			add_filter( 'pre_render_block', array( $this, 'pre_render_nested_block' ), 10, 3 );
			add_filter( 'render_block', array( $this, 'decorate_rendered_block' ), 10, 2 );
		}

		try {
			return render_block( $block );
		} finally {
			$this->active_context = $previous;
			if ( null === $previous ) {
				remove_filter( 'pre_render_block', array( $this, 'pre_render_nested_block' ), 10 );
				remove_filter( 'render_block', array( $this, 'decorate_rendered_block' ), 10 );
			}
		}
	}

	/**
	 * @param array<string, mixed> $attr          Parsed block attributes.
	 * @param array<int, string>   $extra_classes Additional classes to add to the root element.
	 */
	private function decorate_condition_root( string $html, array $attr, array $extra_classes = array() ): string {
		$id = is_string( $attr['pwformsConditionId'] ?? null ) ? $attr['pwformsConditionId'] : '';
		if ( ( '' === $id && array() === $extra_classes ) || '' === $html ) {
			return $html;
		}

		$processor = new \WP_HTML_Tag_Processor( $html );
		if ( ! $processor->next_tag() ) {
			return $html;
		}

		if ( '' !== $id ) {
			$processor->set_attribute( 'data-pwforms-condition-id', $id );
			$processor->add_class( 'pwforms-condition' );
		}
		foreach ( $extra_classes as $class ) {
			$processor->add_class( $class );
		}

		return $processor->get_updated_html();
	}

	/** @param array<string, mixed> $block Parsed block. */
	private function render_form_columns( array $block, string $label_position, Render_Context $context ): string {
		$override = $this->form_columns_label_position( is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array() );
		return $this->render_core_block( $this->ensure_columns_wrapper_markup( $block ), 'inherit' === $override ? $label_position : $override, $context );
	}

	/**
	 * Ensure hand-authored columns blocks without saved wrapper HTML still render through Core Columns.
	 *
	 * @param array<string, mixed> $block Parsed `core/columns` or `core/column` block.
	 * @return array<string, mixed>
	 */
	private function ensure_columns_wrapper_markup( array $block ): array {
		$is_column = 'core/column' === (string) ( $block['blockName'] ?? '' );
		$inner     = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
		if ( ! str_contains( (string) ( $block['innerHTML'] ?? '' ), '<' ) ) {
			$attr                  = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			$classes               = array(
				$is_column ? 'wp-block-column' : 'wp-block-columns',
				! $is_column && false === ( $attr['isStackedOnMobile'] ?? null ) ? 'is-not-stacked-on-mobile' : '',
				is_string( $attr['className'] ?? null ) ? Field_Markup::sanitize_class_list( $attr['className'] ) : '',
			);
			$style                 = $is_column && is_string( $attr['width'] ?? null ) && '' !== $attr['width'] ? ' style="flex-basis:' . esc_attr( $attr['width'] ) . '"' : '';
			$open                  = '<div class="' . esc_attr( implode( ' ', array_filter( $classes ) ) ) . '"' . $style . '>';
			$block['innerHTML']    = $open . '</div>';
			$block['innerContent'] = array( $open, ...array_fill( 0, count( $inner ), null ), '</div>' );
		}

		if ( ! $is_column ) {
			foreach ( $inner as $index => $inner_block ) {
				if ( is_array( $inner_block ) && 'core/column' === (string) ( $inner_block['blockName'] ?? '' ) ) {
					$block['innerBlocks'][ $index ] = $this->ensure_columns_wrapper_markup( $inner_block );
				}
			}
		}

		return $block;
	}

	private function normalize_label_position( string $position, bool $allow_inherit = false ): string {
		$allowed = $allow_inherit ? array( 'left', 'top', 'inside', 'inherit' ) : array( 'left', 'top', 'inside' );
		return in_array( $position, $allowed, true ) ? $position : 'left';
	}

	/** @param array<string, mixed> $attr Block attributes. */
	private function is_form_columns_block( array $attr ): bool {
		return 'form-columns' === (string) ( $attr['pwformsRole'] ?? '' )
			|| str_contains( ' ' . (string) ( $attr['className'] ?? '' ) . ' ', ' pwforms-form-columns ' );
	}

	/** @param array<string, mixed> $attr Block attributes. */
	private function form_columns_label_position( array $attr ): string {
		$position = (string) ( $attr['pwformsLabelPosition'] ?? '' );

		return '' !== $position ? $this->normalize_label_position( $position, true ) : 'inherit';
	}

	private function preview_message( string $message ): string {
		return '<div class="pwforms-form__preview-message">' . esc_html( $message ) . '</div>';
	}
}
