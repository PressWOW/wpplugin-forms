<?php
/**
 * Form schema parser.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

use PressWOW\Forms\Blocks\Field_Markup;
use PressWOW\Forms\Domain\Field_Semantic_Purpose;
use PressWOW\Forms\Integrations\Multilingual_Facade;
use PressWOW\Forms\Integrations\Multilingual_Provider;
use PressWOW\Forms\Services\Formulas\Field_Default_Resolver;
use PressWOW\Forms\Services\Validation\Validation_Rule_Compiler;
use PressWOW\Forms\Services\Validation\Validation_Rule_Registry;
use PressWOW\Forms\Services\Validation\Validation_Rule_Schema;
use PressWOW\Forms\Services\Validation\Validation_Value;

/** Parses form block content into a submission schema. */
final class Form_Schema_Parser {

	private const INPUT_TYPES   = array( 'text', 'email', 'tel', 'url', 'number', 'password', 'date', 'time', 'decimal', 'currency' );
	private const DATE_PATTERNS = array( 'DD.MM.YYYY', 'DD/MM/YYYY', 'MM/DD/YYYY', 'YYYY-MM-DD' );
	private const TIME_PATTERNS = array( 'HH.MM', 'HH:MM', 'HH:MM AM/PM' );
	private const GROUPING_SEPS = array( '', ',', '.', ' ', "'" );
	private const PW_AUTOCOMP   = array( 'current-password', 'new-password', 'off' );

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

	/** @return array<string, array<string, mixed>> */
	public function parse_form( int $form_id ): array {
		return get_post( $form_id ) instanceof \WP_Post ? $this->parse_blocks( $this->parse_form_blocks( $form_id ) ) : array();
	}

	/** @return array<int, array{key: string, name: string, label: string, inputType: string}> */
	public function describe_form( int $form_id ): array {
		return get_post( $form_id ) instanceof \WP_Post ? $this->describe_blocks( $this->parse_form_blocks( $form_id ) ) : array();
	}

	/**
	 * @param array<int, array{name?: string, label?: string, inputType?: string, fieldKey?: string}> $fields Fields.
	 * @return array<int, array{key: string, name: string, label: string, inputType: string}>
	 */
	public function describe_fields( array $fields ): array {
		$keys = Field_Key::assign( $fields );
		$out  = array();
		foreach ( $fields as $index => $field ) {
			$out[] = array(
				'key'       => $keys[ $index ],
				'name'      => (string) ( $field['name'] ?? '' ),
				'label'     => sanitize_text_field( (string) ( $field['label'] ?? '' ) ),
				'inputType' => (string) ( $field['inputType'] ?? '' ),
			);
		}

		return $out;
	}

	/**
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @return array<int, array{key: string, name: string, label: string, inputType: string}>
	 */
	public function describe_blocks( array $blocks ): array {
		$collected = array();
		$this->collect_field_blocks( $blocks, $collected );
		$fields = array();
		foreach ( $collected as $field ) {
			$fields[] = array(
				'name'      => $field['name'],
				'label'     => (string) ( $field['attr']['label'] ?? '' ),
				'inputType' => 'pwforms/textfield' === $field['name']
					? $this->normalize_input_type( (string) ( $field['attr']['inputType'] ?? 'text' ) )
					: '',
				'fieldKey'  => (string) ( $field['attr']['fieldKey'] ?? '' ),
			);
		}

		return $this->describe_fields( $fields );
	}

	/** @return array<int, array<string, mixed>> */
	public function parse_pages( int $form_id ): array {
		return get_post( $form_id ) instanceof \WP_Post ? $this->parse_pages_blocks( $this->parse_form_blocks( $form_id ) ) : array();
	}

	/**
	 * @param array<int, array<string, mixed>> $blocks Parsed form blocks.
	 * @return array<int, array<string, mixed>>
	 */
	public function parse_pages_blocks( array $blocks ): array {
		$all_fields = array();
		$this->collect_field_blocks( $blocks, $all_fields );
		$all_keys = $this->assign_collected_keys( $all_fields );

		$keys_by_root = array();
		foreach ( $all_fields as $position => $field ) {
			$keys_by_root[ $field['root'] ][] = $all_keys[ $position ] ?? Field_Key::EMPTY_LABEL_KEY;
		}

		$pages = array();
		$index = 0;
		foreach ( $blocks as $root_index => $block ) {
			if ( 'pwforms/page' !== (string) ( $block['blockName'] ?? '' ) ) {
				continue;
			}

			$attr     = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			$page_key = sanitize_key( (string) ( $attr['pageKey'] ?? '' ) );
			$page     = array(
				'index'      => $index,
				'page_key'   => '' !== $page_key ? $page_key : 'page-' . $index,
				'field_keys' => $keys_by_root[ $root_index ] ?? array(),
			);
			if ( is_string( $attr['visibilityCondition'] ?? null ) && '' !== $attr['visibilityCondition'] ) {
				$page['visibilityCondition'] = $attr['visibilityCondition'];
			}
			$pages[] = $page;
			++$index;
		}

		if ( array() === $pages ) {
			$pages[] = array(
				'index'      => 0,
				'page_key'   => 'page-0',
				'field_keys' => $all_keys,
			);
		}

		return $pages;
	}

	/** Return the serialized form content through the selected multilingual boundary. */
	public function get_form_content( int $form_id ): string {
		return $this->multilingual->get_form_content( $form_id );
	}

	/**
	 * Parse and resolve one serialized Form document through the structural authority.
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
	 * Parse blocks recursively into a keyed, formula- and validation-compiled schema.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @return array<string, array<string, mixed>>
	 */
	public function parse_blocks( array $blocks ): array {
		$fields = array();
		$this->collect_field_blocks( $blocks, $fields );
		if ( array() === $fields ) {
			return array();
		}

		$keys       = $this->assign_collected_keys( $fields );
		$page_map   = array();
		$page_index = 0;
		foreach ( $blocks as $root_index => $block ) {
			if ( 'pwforms/page' === (string) ( $block['blockName'] ?? '' ) ) {
				$page_map[ $root_index ] = $page_index++;
			}
		}

		$schema = array();
		foreach ( $fields as $index => $field ) {
			$item = $this->schema_for_block( $field['name'], $field['attr'], $keys[ $index ] );
			if ( null === $item ) {
				continue;
			}

			$input_type = (string) ( $item['inputType'] ?? '' );
			if ( 'password' === $input_type ) {
				$item['defaultValue']    = '';
				$item['authoredDefault'] = '';
			} elseif (
				Structured_Text_Value::supports_parsing( $input_type )
				&& ! $this->looks_calculated_default( (string) ( $item['defaultValue'] ?? '' ) )
			) {
				$evidence                = Validation_Value::scalar_evidence( $item['defaultValue'] ?? '', $input_type );
				$item['defaultValue']    = Structured_Text_Value::normalize( $evidence['value'], $item );
				$item['authoredDefault'] = $item['defaultValue'];
			}

			$item['validationRules'] = is_array( $field['attr']['validationRules'] ?? null ) ? $field['attr']['validationRules'] : array();
			if ( is_string( $field['attr']['visibilityCondition'] ?? null ) && '' !== $field['attr']['visibilityCondition'] ) {
				$item['visibilityCondition'] = $field['attr']['visibilityCondition'];
			}

			$item['position']       = $index;
			$item['page']           = $page_map[ $field['root'] ] ?? 0;
			$schema[ $item['key'] ] = $item;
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
			} elseif ( Structured_Text_Value::supports_parsing( $input_type ) ) {
				$evidence              = Validation_Value::scalar_evidence( $field['defaultValue'] ?? '', $input_type );
				$field['defaultValue'] = Structured_Text_Value::normalize( $evidence['value'], $field );
			}
		}
		unset( $field );

		$descriptors = array_values( $schema );
		foreach ( $schema as $key => $field ) {
			$normalized                                = $this->validation_compiler->normalize( $field );
			$schema[ $key ]['validationRules']         = $normalized;
			$schema[ $key ]['compiledValidationRules'] = array() === $normalized
				? array()
				: $this->validation_compiler->compile( $field, $descriptors );
		}

		return $schema;
	}

	/**
	 * @param array<int, array{name: string, attr: array<string, mixed>, root: int}> $fields Collected fields.
	 * @return array<int, string>
	 */
	private function assign_collected_keys( array $fields ): array {
		$descriptors = array();
		foreach ( $fields as $field ) {
			$descriptors[] = array(
				'label'    => (string) ( $field['attr']['label'] ?? '' ),
				'fieldKey' => (string) ( $field['attr']['fieldKey'] ?? '' ),
			);
		}

		return Field_Key::assign( $descriptors );
	}

	/**
	 * @param array<int, array<string, mixed>>                                       $blocks     Parsed blocks.
	 * @param array<int, array{name: string, attr: array<string, mixed>, root: int}> $fields     Collected fields.
	 * @param int|null                                                               $root_index Top-level block index.
	 */
	private function collect_field_blocks( array $blocks, array &$fields, ?int $root_index = null ): void {
		foreach ( $blocks as $index => $block ) {
			$root = $root_index ?? $index;
			$name = (string) ( $block['blockName'] ?? '' );

			if ( Field_Markup::is_field_block( $name ) ) {
				/** @var array<string, mixed> $attr */
				$attr     = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
				$fields[] = array(
					'name' => $name,
					'attr' => $attr,
					'root' => $root,
				);
			}

			$inner = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			if ( array() !== $inner ) {
				$this->collect_field_blocks( $inner, $fields, $root );
			}
		}
	}

	/**
	 * @param array<string, mixed> $attr Block attributes.
	 * @return array<string, mixed>|null
	 */
	private function schema_for_block( string $block_name, array $attr, string $key ): ?array {
		$default = (string) ( $attr['defaultValue'] ?? '' );

		if ( 'pwforms/textfield' === $block_name ) {
			$raw_type   = (string) ( $attr['inputType'] ?? 'text' );
			$input_type = $this->normalize_input_type( $raw_type );
			$raw_dec    = (string) ( $attr['decimalSeparator'] ?? '.' );
			$grouping   = (string) ( $attr['groupingSeparator'] ?? '' );
			$pattern    = (string) ( $attr['formatPattern'] ?? '' );
			$auto       = (string) ( $attr['autocomplete'] ?? 'off' );

			return array(
				'type'              => 'textfield',
				'key'               => $key,
				'label'             => sanitize_text_field( (string) ( $attr['label'] ?? __( 'Text', 'presswow-forms' ) ) ),
				'placeholder'       => sanitize_text_field( (string) ( $attr['placeholder'] ?? '' ) ),
				'defaultValue'      => $default,
				'authoredDefault'   => $default,
				'inputType'         => $input_type,
				'autocomplete'      => in_array( $auto, self::PW_AUTOCOMP, true ) ? $auto : 'off',
				'formatPattern'     => 'time' === $raw_type
					? ( in_array( $pattern, self::TIME_PATTERNS, true ) ? $pattern : 'HH:MM' )
					: ( in_array( $pattern, self::DATE_PATTERNS, true ) ? $pattern : 'DD.MM.YYYY' ),
				'decimalPlaces'     => min( 15, max( 0, (int) ( $attr['decimalPlaces'] ?? 2 ) ) ),
				'decimalSeparator'  => ',' === $raw_dec ? ',' : '.',
				'groupingSeparator' => in_array( $grouping, self::GROUPING_SEPS, true ) && $grouping !== $raw_dec ? $grouping : '',
				'currencySymbol'    => mb_substr( sanitize_text_field( (string) ( $attr['currencySymbol'] ?? '' ) ), 0, 20 ),
				'currencyPosition'  => 'right' === ( $attr['currencyPosition'] ?? 'left' ) ? 'right' : 'left',
			) + $this->semantic_purpose_fields( $attr, 'textfield', $input_type );
		}

		if ( 'pwforms/textarea' === $block_name ) {
			return array(
				'type'            => 'textarea',
				'key'             => $key,
				'label'           => sanitize_text_field( (string) ( $attr['label'] ?? __( 'Message', 'presswow-forms' ) ) ),
				'placeholder'     => sanitize_text_field( (string) ( $attr['placeholder'] ?? '' ) ),
				'defaultValue'    => $default,
				'authoredDefault' => $default,
			) + $this->semantic_purpose_fields( $attr, 'textarea', 'textarea' );
		}

		if ( 'pwforms/single-checkbox' === $block_name ) {
			return array(
				'type'           => 'single-checkbox',
				'key'            => $key,
				'label'          => sanitize_text_field( (string) ( $attr['label'] ?? __( 'I agree', 'presswow-forms' ) ) ),
				'value'          => Field_Markup::normalize_single_checkbox_value( $attr['value'] ?? 'yes' ),
				'defaultChecked' => (bool) ( $attr['defaultChecked'] ?? false ),
			);
		}

		$choice_options = Choice_Option_Normalizer::normalize_with_context(
			$attr['options'] ?? array(),
			'pwforms/multiple-checkboxes' === $block_name
		);

		return match ( $block_name ) {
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
				'defaultValue'        => $default,
				'authoredDefault'     => $default,
			),
			'pwforms/dropdown' => array(
				'type'                => 'dropdown',
				'key'                 => $key,
				'label'               => sanitize_text_field( (string) ( $attr['label'] ?? __( 'Choose one', 'presswow-forms' ) ) ),
				'placeholder'         => sanitize_text_field( (string) ( $attr['placeholder'] ?? '' ) ),
				'showPlaceholder'     => ! isset( $attr['showPlaceholder'] ) || (bool) $attr['showPlaceholder'],
				'options'             => $choice_options['options'],
				'omittedOptionValues' => $choice_options['omitted_values'],
				'defaultValue'        => $default,
				'authoredDefault'     => $default,
			),
			default => null,
		};
	}

	/**
	 * @param array<string, mixed> $attr Block attributes.
	 * @return array<string, mixed>
	 */
	private function semantic_purpose_fields( array $attr, string $block_type, string $input_type ): array {
		$authored = (string) ( $attr['semanticPurpose'] ?? '' );
		$purpose  = Field_Semantic_Purpose::effective( $authored, $block_type, $input_type );
		$source   = ! array_key_exists( 'semanticPurpose', $attr )
			? 'legacy_inherited'
			: ( '' === $authored || Field_Semantic_Purpose::INHERIT === $authored
				? 'inherited'
				: ( Field_Semantic_Purpose::is_valid_for( $authored, $block_type, $input_type ) ? 'authored' : 'invalid' ) );

		return array(
			'semanticPurpose'       => $purpose,
			'semanticPurposeSource' => $source,
			'semanticPolicy'        => Field_Semantic_Purpose::policy( $purpose ),
		);
	}

	private function normalize_input_type( string $type ): string {
		return in_array( $type, self::INPUT_TYPES, true ) ? $type : 'text';
	}

	private function looks_calculated_default( string $value ): bool {
		return str_starts_with( $value, '=' ) || str_contains( $value, '(=' ) || 1 === preg_match( '/%[^%]+%/u', $value );
	}
}
