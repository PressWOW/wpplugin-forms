<?php
/**
 * Form schema parser.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

use PressWOW\Forms\Domain\Field_Semantic_Purpose;

use PressWOW\Forms\Integrations\Multilingual_Facade;
use PressWOW\Forms\Integrations\Multilingual_Provider;
use PressWOW\Forms\Services\Formulas\Field_Default_Resolver;
use PressWOW\Forms\Services\Validation\Validation_Rule_Compiler;
use PressWOW\Forms\Services\Validation\Validation_Rule_Registry;
use PressWOW\Forms\Services\Validation\Validation_Rule_Schema;
use PressWOW\Forms\Services\Validation\Validation_Value;

/**
 * Parses form block content into a submission schema.
 */
final class Form_Schema_Parser {

	private Field_Default_Resolver $default_resolver;
	private Validation_Rule_Compiler $validation_compiler;
	private Multilingual_Provider $multilingual;
	private Form_Document_Structure_Validator $structure_validator;

	public function __construct(
		?Field_Default_Resolver $default_resolver = null,
		?Validation_Rule_Compiler $validation_compiler = null,
		?Multilingual_Provider $multilingual = null,
		?Form_Document_Structure_Validator $structure_validator = null
	) {
		$this->default_resolver    = $default_resolver ?? new Field_Default_Resolver();
		$this->multilingual        = $multilingual ?? new Multilingual_Facade();
		$this->structure_validator = $structure_validator ?? new Form_Document_Structure_Validator();
		if ( null === $validation_compiler ) {
			$registry = new Validation_Rule_Registry();
			$registry->freeze();
			$validation_compiler = new Validation_Rule_Compiler( $registry, new Validation_Rule_Schema( $registry ) );
		}
		$this->validation_compiler = $validation_compiler;
	}

	/**
	 * Parse a form post into schema fields.
	 *
	 * @param int $form_id Form post ID.
	 * @return array<string, array<string, mixed>>
	 */
	public function parse_form( int $form_id ): array {
		$post = get_post( $form_id );
		if ( ! $post instanceof \WP_Post ) {
			return array();
		}

		return $this->parse_blocks( $this->parse_form_blocks( $form_id ) );
	}

	/**
	 * Describe a saved form's fields with server-assigned keys.
	 *
	 * @param int $form_id Form post ID.
	 * @return array<int, array{key: string, name: string, label: string, inputType: string}>
	 */
	public function describe_form( int $form_id ): array {
		$post = get_post( $form_id );
		if ( ! $post instanceof \WP_Post ) {
			return array();
		}

		return $this->describe_blocks( $this->parse_form_blocks( $form_id ) );
	}

	/**
	 * Assign keys to ordered field descriptors.
	 *
	 * @param array<int, array{name?: string, label?: string, inputType?: string, fieldKey?: string}> $fields Fields.
	 * @return array<int, array{key: string, name: string, label: string, inputType: string}>
	 */
	public function describe_fields( array $fields ): array {
		$keys = Field_Key::assign( $fields );

		return array_map(
			static fn( array $field, int $index ): array => array(
				'key'       => $keys[ $index ],
				'name'      => (string) ( $field['name'] ?? '' ),
				'label'     => sanitize_text_field( (string) ( $field['label'] ?? '' ) ),
				'inputType' => (string) ( $field['inputType'] ?? '' ),
			),
			$fields,
			array_keys( $fields )
		);
	}

	/**
	 * Describe parsed field blocks in document order.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @return array<int, array{key: string, name: string, label: string, inputType: string}>
	 */
	public function describe_blocks( array $blocks ): array {
		$fields = array_map(
			fn( array $field ): array => array(
				'name'      => $field['name'],
				'label'     => (string) ( $field['attr']['label'] ?? '' ),
				'inputType' => 'pwforms/textfield' === $field['name']
					? $this->normalize_input_type( (string) ( $field['attr']['inputType'] ?? 'text' ) )
					: '',
				'fieldKey'  => (string) ( $field['attr']['fieldKey'] ?? '' ),
			),
			$this->collect_field_blocks( $blocks )
		);

		return $this->describe_fields( $fields );
	}

	/**
	 * Build an ordered, page-aware view of a form.
	 *
	 * Each `pwforms/page` block at the document root becomes one page, in
	 * document order, carrying its title/description/button config + the keys of
	 * the fields nested inside it. An un-paged (legacy) form yields a single
	 * implicit page containing every field, so the unified flow runs for every
	 * form, paged or not.
	 *
	 * Field-key derivation is identical to parse_form(): keys are assigned once
	 * by Field_Key::assign over the whole document in the same depth-first order,
	 * then consumed per page in that order. A field therefore keeps the exact
	 * same key whether the form is paged or flat (the key-stability guarantee).
	 *
	 * @param int $form_id Form post ID.
	 * @return array<int, array<string, mixed>>
	 */
	public function parse_pages( int $form_id ): array {
		$post = get_post( $form_id );
		if ( ! $post instanceof \WP_Post ) {
			return array();
		}

		return $this->parse_pages_blocks( $this->parse_form_blocks( $form_id ) );
	}

	/**
	 * Build the page view from one already-captured parsed block generation.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed form blocks.
	 * @return array<int, array<string, mixed>>
	 */
	public function parse_pages_blocks( array $blocks ): array {

		// Assign every field key once over the whole document in depth-first
		// order — the same pass parse_form()/inject_field_keys() make — so the
		// keys never drift when fields are grouped into pages.
		$all_fields = $this->collect_field_blocks( $blocks );
		$all_keys   = Field_Key::assign(
			array_map(
				static fn( array $field ): array => array(
					'label'    => (string) ( $field['attr']['label'] ?? '' ),
					'fieldKey' => (string) ( $field['attr']['fieldKey'] ?? '' ),
				),
				$all_fields
			)
		);

		$keys_by_path = array();
		foreach ( $all_fields as $position => $field ) {
			$keys_by_path[ $field['path'] ] = $all_keys[ $position ] ?? Field_Key::EMPTY_LABEL_KEY;
		}
		$pages = array();
		$index = 0;
		foreach ( $blocks as $root_index => $block ) {
			if ( 'pwforms/page' !== $this->block_name_of( $block ) ) {
				continue;
			}

			$inner       = $this->inner_blocks_of( $block );
			$page_fields = $this->collect_field_blocks( $inner, (string) $root_index );
			$field_keys  = array_map(
				static fn( array $field ): string => $keys_by_path[ $field['path'] ] ?? Field_Key::EMPTY_LABEL_KEY,
				$page_fields
			);

			$pages[] = $this->extract_page( $block, $index, $field_keys );
			++$index;
		}

		if ( empty( $pages ) ) {
			// Implicit single page: every field, document order. The flat schema
			// keys are already in document order, so reuse them verbatim.
			$pages[] = array(
				'index'           => 0,
				'page_key'        => 'page-0',
				'branching_rules' => array(),
				'field_keys'      => $all_keys,
			);
		}

		return $pages;
	}

	/** Return the serialized form content through the selected multilingual boundary. */
	public function get_form_content( int $form_id ): string {
		return $this->multilingual->get_form_content( $form_id );
	}

	/**
	 * Parse and resolve one serialized Form document through the structural
	 * authority shared with persistence validation.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function parse_content_blocks( string $content ): array {
		$blocks = $this->structure_validator->resolve_and_validate_content( $content );
		if ( is_wp_error( $blocks ) ) {
			throw new \RuntimeException( esc_html( $blocks->get_error_message() ) );
		}

		return $blocks;
	}

	/** @return array<int, array<string, mixed>> */
	public function parse_form_blocks( int $form_id ): array {
		return $this->parse_content_blocks( $this->get_form_content( $form_id ) );
	}

	/**
	 * Build the structured page entry for a single `pwforms/page` block.
	 *
	 * @param array<string, mixed> $block      Parsed page block.
	 * @param int                  $index      0-based document index.
	 * @param array<int, string>   $field_keys Field keys nested in this page, document order.
	 * @return array<string, mixed>
	 */
	private function extract_page( array $block, int $index, array $field_keys ): array {
		$attr = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();

		$page_key = sanitize_key( (string) ( $attr['pageKey'] ?? '' ) );
		if ( '' === $page_key ) {
			$page_key = 'page-' . $index;
		}

		$rules = is_array( $attr['branchingRules'] ?? null ) ? $attr['branchingRules'] : array();

		$page = array(
			'index'           => $index,
			'page_key'        => $page_key,
			'branching_rules' => $rules,
			'field_keys'      => array_values( $field_keys ),
		);

		if ( is_string( $attr['visibilityCondition'] ?? null ) && '' !== $attr['visibilityCondition'] ) {
			$page['visibilityCondition'] = $attr['visibilityCondition'];
		}

		return $page;
	}

	/**
	 * Parse blocks recursively.
	 *
	 * Field keys are derived from labels (never authored). The blocks are first
	 * flattened into document order, then keyed once via Field_Key::assign so a
	 * derived key never collides with a stored legacy key. The renderer feeds
	 * fields in the SAME document order, so the keys match exactly.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @return array<string, array<string, mixed>>
	 */
	public function parse_blocks( array $blocks ): array {
		$fields = $this->collect_field_blocks( $blocks );
		if ( empty( $fields ) ) {
			return array();
		}

		$keys = Field_Key::assign(
			array_map(
				static fn( array $field ): array => array(
					'label'    => (string) ( $field['attr']['label'] ?? '' ),
					'fieldKey' => (string) ( $field['attr']['fieldKey'] ?? '' ),
				),
				$fields
			)
		);

		$page_map = $this->root_page_map( $blocks );
		$schema   = array();
		foreach ( $fields as $index => $field ) {
			$item = $this->schema_for_block( $field['name'], $field['attr'], $keys[ $index ] );
			if ( null !== $item ) {
				if ( 'password' === ( $item['inputType'] ?? '' ) ) {
					$item['defaultValue']    = '';
					$item['authoredDefault'] = '';
				}
				if (
					Structured_Text_Value::supports_parsing( (string) ( $item['inputType'] ?? '' ) )
					&& ! $this->looks_calculated_default( (string) ( $item['defaultValue'] ?? '' ) )
				) {
					$evidence                = Validation_Value::scalar_evidence( $item['defaultValue'] ?? '', (string) $item['inputType'] );
					$item['defaultValue']    = Structured_Text_Value::normalize( $evidence['value'], $item );
					$item['authoredDefault'] = $item['defaultValue'];
				}
				$item['validationRules'] = is_array( $field['attr']['validationRules'] ?? null )
					? $field['attr']['validationRules']
					: array();
				if ( is_string( $field['attr']['visibilityCondition'] ?? null ) && '' !== $field['attr']['visibilityCondition'] ) {
					$item['visibilityCondition'] = $field['attr']['visibilityCondition'];
				}
				$root                   = (int) explode( '.', $field['path'], 2 )[0];
				$item['position']       = $index;
				$item['page']           = $page_map[ $root ] ?? 0;
				$schema[ $item['key'] ] = $item;
			}
		}

		$schema = $this->default_resolver->resolve( $schema );
		foreach ( $schema as &$field ) {
			$input_type = (string) ( $field['inputType'] ?? '' );
			if ( 'password' === $input_type ) {
				$field['defaultValue']       = '';
				$field['authoredDefault']    = '';
				$field['hasAuthoredDefault'] = false;
				$field['calculated']         = false;
				$field['dependencies']       = array();
				continue;
			}
			if ( Structured_Text_Value::supports_parsing( $input_type ) ) {
				$evidence              = Validation_Value::scalar_evidence( $field['defaultValue'] ?? '', $input_type );
				$field['defaultValue'] = Structured_Text_Value::normalize( $evidence['value'], $field );
			}
		}
		unset( $field );

		$descriptors = array_values( $schema );
		foreach ( $schema as $key => $field ) {
			$schema[ $key ]['validationRules']         = $this->validation_compiler->normalize( $field );
			$schema[ $key ]['compiledValidationRules'] = $this->validation_compiler->compile( $field, $descriptors );
		}

		return $schema;
	}

	/**
	 * Map top-level page blocks to their sequential page index.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @return array<int, int>
	 */
	private function root_page_map( array $blocks ): array {
		$map        = array();
		$page_index = 0;
		foreach ( $blocks as $root_index => $block ) {
			if ( 'pwforms/page' === $this->block_name_of( $block ) ) {
				$map[ $root_index ] = $page_index;
				++$page_index;
			}
		}
		return $map;
	}

	/**
	 * Read a parsed block's name, tolerating freeform blocks (null name).
	 *
	 * @param array<string, mixed> $block Parsed block.
	 * @return string
	 */
	private function block_name_of( array $block ): string {
		return (string) ( $block['blockName'] ?? '' );
	}

	/**
	 * Read a parsed block's inner blocks as a plain list.
	 *
	 * @param array<string, mixed> $block Parsed block.
	 * @return array<int, array<string, mixed>>
	 */
	private function inner_blocks_of( array $block ): array {
		return is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
	}

	/**
	 * Flatten the block tree into an ordered list of field blocks.
	 *
	 * Depth-first in document order, mirroring the renderer's traversal so the
	 * derived keys align. Non-field PressWOW blocks and arbitrary core blocks
	 * are skipped, but their inner blocks are still descended into.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @param string $parent_path Parent block path.
	 * @return array<int, array{name: string, attr: array<string, mixed>, path: string}>
	 */
	private function collect_field_blocks( array $blocks, string $parent_path = '' ): array {
		$fields = array();

		foreach ( $blocks as $index => $block ) {
			$name = (string) ( $block['blockName'] ?? '' );
			$attr = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			$path = '' === $parent_path ? (string) $index : $parent_path . '.' . $index;

			if ( str_starts_with( $name, 'pwforms/' ) && ! $this->is_non_field_block( $name ) ) {
				$fields[] = array(
					'name' => $name,
					'attr' => $attr,
					'path' => $path,
				);
			}

			$inner_blocks = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			if ( ! empty( $inner_blocks ) ) {
				$fields = array_merge( $fields, $this->collect_field_blocks( $inner_blocks, $path ) );
			}
		}

		return $fields;
	}

	/**
	 * Build a field schema item from block attributes.
	 *
	 * @param string               $block_name Block name.
	 * @param array<string, mixed> $attr       Block attributes.
	 * @param string               $key        Derived (or honoured legacy) field key.
	 * @return array<string, mixed>|null
	 */
	private function schema_for_block( string $block_name, array $attr, string $key ): ?array {
		$semantic_block_type = 'pwforms/textarea' === $block_name ? 'textarea' : 'textfield';
		$semantic_input_type = 'pwforms/textarea' === $block_name
			? 'textarea'
			: $this->normalize_input_type( (string) ( $attr['inputType'] ?? 'text' ) );
		$authored_purpose    = (string) ( $attr['semanticPurpose'] ?? '' );
		$semantic_purpose    = Field_Semantic_Purpose::effective( $authored_purpose, $semantic_block_type, $semantic_input_type );
		$purpose_source      = ! array_key_exists( 'semanticPurpose', $attr )
			? 'legacy_inherited'
			: ( '' === $authored_purpose || Field_Semantic_Purpose::INHERIT === $authored_purpose
				? 'inherited'
				: ( Field_Semantic_Purpose::is_valid_for( $authored_purpose, $semantic_block_type, $semantic_input_type ) ? 'authored' : 'invalid' ) );
		$choice_options      = Choice_Option_Normalizer::normalize_with_context(
			$attr['options'] ?? array(),
			'pwforms/multiple-checkboxes' === $block_name
		);

		return match ( $block_name ) {
			'pwforms/textfield' => array(
				'type'                  => 'textfield',
				'key'                   => $key,
				'label'                 => sanitize_text_field( (string) ( $attr['label'] ?? __( 'Text', 'presswow-forms' ) ) ),
				'placeholder'           => sanitize_text_field( (string) ( $attr['placeholder'] ?? '' ) ),
				'defaultValue'          => (string) ( $attr['defaultValue'] ?? '' ),
				'authoredDefault'       => (string) ( $attr['defaultValue'] ?? '' ),
				'inputType'             => $this->normalize_input_type( (string) ( $attr['inputType'] ?? 'text' ) ),
				'autocomplete'          => $this->normalize_password_autocomplete( (string) ( $attr['autocomplete'] ?? 'off' ) ),
				'semanticPurpose'       => $semantic_purpose,
				'semanticPurposeSource' => $purpose_source,
				'semanticPolicy'        => Field_Semantic_Purpose::policy( $semantic_purpose ),
				'formatPattern'         => $this->normalize_format_pattern( (string) ( $attr['inputType'] ?? 'text' ), (string) ( $attr['formatPattern'] ?? '' ) ),
				'decimalPlaces'         => min( 15, max( 0, (int) ( $attr['decimalPlaces'] ?? 2 ) ) ),
				'decimalSeparator'      => ',' === ( $attr['decimalSeparator'] ?? '.' ) ? ',' : '.',
				'groupingSeparator'     => $this->normalize_grouping_separator( (string) ( $attr['groupingSeparator'] ?? '' ), (string) ( $attr['decimalSeparator'] ?? '.' ) ),
				'currencySymbol'        => mb_substr( sanitize_text_field( (string) ( $attr['currencySymbol'] ?? '' ) ), 0, 20 ),
				'currencyPosition'      => 'right' === ( $attr['currencyPosition'] ?? 'left' ) ? 'right' : 'left',
			),
			'pwforms/textarea' => array(
				'type'                  => 'textarea',
				'key'                   => $key,
				'label'                 => sanitize_text_field( (string) ( $attr['label'] ?? __( 'Message', 'presswow-forms' ) ) ),
				'placeholder'           => sanitize_text_field( (string) ( $attr['placeholder'] ?? '' ) ),
				'defaultValue'          => (string) ( $attr['defaultValue'] ?? '' ),
				'authoredDefault'       => (string) ( $attr['defaultValue'] ?? '' ),
				'semanticPurpose'       => $semantic_purpose,
				'semanticPurposeSource' => $purpose_source,
				'semanticPolicy'        => Field_Semantic_Purpose::policy( $semantic_purpose ),
			),
			'pwforms/single-checkbox' => array(
				'type'           => 'single-checkbox',
				'key'            => $key,
				'label'          => sanitize_text_field( (string) ( $attr['label'] ?? __( 'I agree', 'presswow-forms' ) ) ),
				'value'          => $this->normalize_single_checkbox_value( $attr['value'] ?? 'yes' ),
				'defaultChecked' => (bool) ( $attr['defaultChecked'] ?? false ),
			),
			'pwforms/multiple-checkboxes' => array(
				'type'    => 'multiple-checkboxes',
				'key'     => $key,
				'label'   => sanitize_text_field( (string) ( $attr['label'] ?? __( 'Options', 'presswow-forms' ) ) ),
				'options' => $choice_options['options'],
			),
			'pwforms/radio-buttons' => array(
				'type'                => 'radio-buttons',
				'key'                 => $key,
				'label'               => sanitize_text_field( (string) ( $attr['label'] ?? __( 'Choose one', 'presswow-forms' ) ) ),
				'options'             => $choice_options['options'],
				'omittedOptionValues' => $choice_options['omitted_values'],
				'defaultValue'        => (string) ( $attr['defaultValue'] ?? '' ),
				'authoredDefault'     => (string) ( $attr['defaultValue'] ?? '' ),
			),
			'pwforms/dropdown' => array(
				'type'                => 'dropdown',
				'key'                 => $key,
				'label'               => sanitize_text_field( (string) ( $attr['label'] ?? __( 'Choose one', 'presswow-forms' ) ) ),
				'placeholder'         => sanitize_text_field( (string) ( $attr['placeholder'] ?? '' ) ),
				// Default true: a missing attribute means "show the placeholder".
				// Only an explicit false suppresses the leading prompt option.
				'showPlaceholder'     => ! isset( $attr['showPlaceholder'] ) || (bool) $attr['showPlaceholder'],
				'options'             => $choice_options['options'],
				'omittedOptionValues' => $choice_options['omitted_values'],
				'defaultValue'        => (string) ( $attr['defaultValue'] ?? '' ),
				'authoredDefault'     => (string) ( $attr['defaultValue'] ?? '' ),
			),
			default => null,
		};
	}

	/** Normalize the submitted scalar used when a single checkbox is checked. */
	private function normalize_single_checkbox_value( mixed $value ): string {
		$value = sanitize_text_field( is_scalar( $value ) ? (string) $value : '' );
		return '' === trim( $value ) ? 'yes' : $value;
	}

	/**
	 * Normalize a textfield input type against the server allow-list.
	 *
	 * Never trust the stored attribute value blindly.
	 *
	 * @param string $type Raw input type.
	 * @return string
	 */
	private function normalize_input_type( string $type ): string {
		$allowed = array( 'text', 'email', 'tel', 'url', 'number', 'password', 'date', 'time', 'decimal', 'currency' );

		return in_array( $type, $allowed, true ) ? $type : 'text';
	}

	/** Normalize the only approved Password autocomplete tokens. */
	private function normalize_password_autocomplete( string $value ): string {
		return in_array( $value, array( 'current-password', 'new-password', 'off' ), true ) ? $value : 'off';
	}

	/** Keep formula-bearing defaults byte-exact until the formula resolver runs. */
	private function looks_calculated_default( string $value ): bool {
		return str_starts_with( $value, '=' ) || str_contains( $value, '(=' ) || 1 === preg_match( '/%[^%]+%/u', $value );
	}

	/** Normalize the fixed Date/Time pattern allow-list. */
	private function normalize_format_pattern( string $input_type, string $pattern ): string {
		$allowed = 'time' === $input_type
			? array( 'HH.MM', 'HH:MM', 'HH:MM AM/PM' )
			: array( 'DD.MM.YYYY', 'DD/MM/YYYY', 'MM/DD/YYYY', 'YYYY-MM-DD' );
		$default = 'time' === $input_type ? 'HH:MM' : 'DD.MM.YYYY';

		return in_array( $pattern, $allowed, true ) ? $pattern : $default;
	}

	/** Normalize grouping and prevent a decimal/grouping collision. */
	private function normalize_grouping_separator( string $grouping, string $decimal ): string {
		$allowed  = array( '', ',', '.', ' ', "'" );
		$grouping = in_array( $grouping, $allowed, true ) ? $grouping : '';

		return $grouping === $decimal ? '' : $grouping;
	}

	/**
	 * Whether a PressWOW Forms block is not a submitted field.
	 *
	 * @param string $block_name Block name.
	 * @return bool
	 */
	private function is_non_field_block( string $block_name ): bool {
		return in_array(
			$block_name,
			array(
				'pwforms/form',
				'pwforms/page',
				'pwforms/buttons',
				'pwforms/button',
				'pwforms/submit-button',
			),
			true
		);
	}
}
