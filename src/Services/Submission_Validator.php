<?php
/**
 * Field normalization, calculation, and validation core.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

use PressWOW\Forms\Services\Formulas\Field_Default_Resolver;
use PressWOW\Forms\Services\Validation\Field_Validation;
use PressWOW\Forms\Services\Validation\Validation_Value;
use PressWOW\Forms\Services\Visibility\Visibility_Result;

/**
 * Pure server-authoritative field normalization, calculation, and validation.
 */
final class Submission_Validator {

	private const SCALAR_TYPES = array(
		'textfield'       => true,
		'textarea'        => true,
		'single-checkbox' => true,
		'radio-buttons'   => true,
		'dropdown'        => true,
	);

	private const CHOICE_TYPES = array(
		'single-checkbox' => true,
		'radio-buttons'   => true,
		'dropdown'        => true,
	);

	private const NUMERIC_INPUT_TYPES = array(
		'number'   => true,
		'decimal'  => true,
		'currency' => true,
	);

	private Field_Default_Resolver $default_resolver;
	private Field_Validation $field_validation;

	public function __construct(
		?Field_Default_Resolver $default_resolver = null,
		?Field_Validation $field_validation = null,
		private ?\Closure $validation_clock_factory = null
	) {
		$this->default_resolver = $default_resolver ?? new Field_Default_Resolver();
		$this->field_validation = $field_validation ?? new Field_Validation();
	}

	/** @return array{timezone: string, serverTimestamp: string} */
	public function validation_clock(): array {
		if ( null !== $this->validation_clock_factory ) {
			return ( $this->validation_clock_factory )();
		}

		static $iana_zones = null;
		$iana_zones      ??= array_fill_keys( timezone_identifiers_list( \DateTimeZone::ALL_WITH_BC ), true );

		$timezone = wp_timezone_string();
		if ( ( 'Factory' === $timezone || ! isset( $iana_zones[ $timezone ] ) ) && 1 !== preg_match( '/^[+-](?:[01]\d|2[0-3]):[0-5]\d$/D', $timezone ) ) {
			$timezone = 'UTC';
		}

		return array(
			'timezone'        => $timezone,
			'serverTimestamp' => current_datetime()->format( DATE_RFC3339 ),
		);
	}

	/** @param array<string, mixed> $field */
	public function normalize_field_value( mixed $value, array $field ): mixed {
		$type = (string) ( $field['type'] ?? '' );
		if ( isset( self::SCALAR_TYPES[ $type ] ) && ! is_scalar( $value ) && null !== $value ) {
			return '';
		}

		if ( 'textfield' === $type ) {
			$input_type = (string) ( $field['inputType'] ?? 'text' );

			return Structured_Text_Value::supports_parsing( $input_type )
				? Structured_Text_Value::normalize( Validation_Value::scalar_evidence( $value, $input_type )['value'], $field )
				: sanitize_text_field( (string) $value );
		}
		if ( 'single-checkbox' === $type ) {
			$expected = (string) ( $field['value'] ?? 'yes' );

			return $expected === (string) $value ? $expected : '';
		}
		if ( 'radio-buttons' === $type || 'dropdown' === $type ) {
			$clean = sanitize_text_field( (string) $value );

			return isset( $this->allowed_option_map( $field )[ $clean ] ) ? $clean : '';
		}

		return match ( $type ) {
			'textarea'            => sanitize_textarea_field( (string) $value ),
			'multiple-checkboxes' => $this->parse_checkbox_list( $value, $field, false ) ?? array(),
			default               => '',
		};
	}

	/**
	 * Normalize, recalculate, and validate a complete payload against the schema.
	 *
	 * @param array<string, mixed>                $values
	 * @param array<string, array<string, mixed>> $schema
	 * @param array<int, string>                  $touched_fields
	 * @param array<string, mixed>|null           $raw_values
	 * @param array<string, mixed>|null           $formula_clock
	 * @param array<string, string>               $sensitive_values
	 * @return array{payload: array<string, mixed>, labels: array<string, string>, touched: array<int, string>}|\WP_Error
	 */
	public function normalize_values(
		array $values,
		array $schema,
		array $touched_fields = array(),
		?Visibility_Result $visibility = null,
		?array $raw_values = null,
		?array $formula_clock = null,
		array $sensitive_values = array()
	): array|\WP_Error {
		$safe_values = Sensitive_Values::safe_values( $values, $schema );
		$normalized  = $this->normalize_schema_pass( $safe_values, $schema, null, array(), $touched_fields, $visibility );
		if ( is_wp_error( $normalized ) ) {
			return $normalized;
		}

		$visible_schema     = null === $visibility ? $schema : array_intersect_key( $schema, array_fill_keys( $visibility->visible_field_keys(), true ) );
		$validation_payload = array_merge( $normalized['payload'], $sensitive_values );
		$validation_raw     = array_merge( $raw_values ?? $safe_values, $sensitive_values );
		$validation         = $this->validate_fields( $validation_payload, $visible_schema, $validation_raw, $this->validation_context( $validation_payload, $schema, $visibility ), $formula_clock ?? $this->validation_clock() );

		return is_wp_error( $validation ) ? $validation : $normalized;
	}

	/**
	 * Normalize and authoritatively recalculate one page in document order.
	 *
	 * @param array<string, mixed>                $values
	 * @param array<string, array<string, mixed>> $schema
	 * @param array<int, string>                  $field_keys
	 * @param array<string, mixed>                $stored_payload
	 * @param array<int, string>                  $touched_fields
	 * @param array<string, string>               $sensitive_values
	 * @return array{payload: array<string, mixed>, labels: array<string, string>, touched: array<int, string>}|\WP_Error
	 */
	public function normalize_page_values(
		array $values,
		array $schema,
		array $field_keys,
		array $stored_payload,
		array $touched_fields = array(),
		?Visibility_Result $visibility = null,
		array $sensitive_values = array()
	): array|\WP_Error {
		unset( $sensitive_values );

		return $this->normalize_schema_pass( Sensitive_Values::safe_values( $values, $schema ), $schema, $field_keys, $stored_payload, $touched_fields, $visibility );
	}

	/**
	 * Validate one page of submitted values against the form schema.
	 *
	 * @param array<string, mixed>                      $values
	 * @param array<string, array<string, mixed>>       $schema
	 * @param array<string, mixed>                      $page
	 * @param array<int, string>|Visibility_Result|null $visibility
	 * @param array<string, mixed>                      $authoritative_values
	 * @param array<string, mixed>|null                 $formula_context
	 * @param array<string, string>                     $sensitive_values
	 */
	public function validate_page(
		array $values,
		array $schema,
		array $page,
		array|Visibility_Result|null $visibility = null,
		array $authoritative_values = array(),
		?array $formula_context = null,
		array $sensitive_values = array()
	): true|\WP_Error {
		$values     = Sensitive_Values::safe_values( $values, $schema );
		$field_keys = array_values( (array) ( $page['field_keys'] ?? array() ) );
		if ( array() !== array_diff_key( $values, array_fill_keys( $field_keys, true ) ) ) {
			return $this->unknown_fields_error();
		}

		$visible_map  = array_fill_keys(
			$visibility instanceof Visibility_Result
				? $visibility->visible_field_keys()
				: ( is_array( $visibility ) ? array_filter( $visibility, 'is_string' ) : $field_keys ),
			true
		);
		$page_schema  = array();
		$page_payload = array();
		$page_raw     = array();
		foreach ( $field_keys as $key ) {
			$field = isset( $visible_map[ $key ] ) ? ( $schema[ $key ] ?? null ) : null;
			if ( null === $field ) {
				continue;
			}
			$is_password          = Sensitive_Values::is_password_field( $field );
			$page_schema[ $key ]  = $field;
			$page_payload[ $key ] = $is_password
				? ( $sensitive_values[ $key ] ?? '' )
				: ( ! empty( $field['calculated'] ) && array_key_exists( $key, $authoritative_values )
					? $authoritative_values[ $key ]
					: $this->normalize_field_value( $values[ $key ] ?? null, $field ) );
			$page_raw[ $key ]     = $is_password ? ( $sensitive_values[ $key ] ?? null ) : ( $values[ $key ] ?? null );
		}

		$context = array() !== $authoritative_values || array() !== $sensitive_values
			? $this->validation_context( array_merge( $authoritative_values, $sensitive_values ), $schema, $visibility instanceof Visibility_Result ? $visibility : null )
			: array();

		return $this->validate_fields( $page_payload, $page_schema, $page_raw, $context, $formula_context );
	}

	/**
	 * Validate a sanitized payload against the schema.
	 *
	 * @param array<string, mixed>                $payload
	 * @param array<string, array<string, mixed>> $schema
	 * @param array<string, mixed>                $raw_values
	 * @param array<string, mixed>                $normalized_context
	 * @param array<string, mixed>|null           $formula_context
	 */
	public function validate_fields(
		array $payload,
		array $schema,
		array $raw_values = array(),
		array $normalized_context = array(),
		?array $formula_context = null
	): true|\WP_Error {
		$field_errors    = array();
		$formula_context = $formula_context ?? $this->validation_clock();

		foreach ( $schema as $key => $field ) {
			$raw    = ! empty( $field['calculated'] ) ? ( $payload[ $key ] ?? '' ) : ( $raw_values[ $key ] ?? null );
			$errors = $this->validate_field( $field, $payload[ $key ] ?? '', $raw, $normalized_context, $formula_context );
			if ( array() !== $errors ) {
				$field_errors[ $key ] = $errors;
			}
		}

		return array() !== $field_errors
			? new \WP_Error(
				'pwforms_validation_failed',
				__( 'Please correct the highlighted fields.', 'presswow-forms' ),
				array(
					'status'       => 400,
					'field_errors' => $field_errors,
				)
			)
			: true;
	}

	/**
	 * Validate a single sanitized field value.
	 *
	 * @param array<string, mixed> $field
	 * @param array<string, mixed> $normalized_context
	 * @param array<string, mixed> $formula_context
	 * @return array<int, string>
	 */
	public function validate_field(
		array $field,
		mixed $value,
		mixed $raw_value = null,
		array $normalized_context = array(),
		array $formula_context = array(),
		?Field_Validation $field_validation = null
	): array {
		$integrity = $this->validate_field_integrity( $field, $raw_value );
		if ( array() !== $integrity ) {
			return $integrity;
		}

		$records = is_array( $field['compiledValidationRules'] ?? null ) ? $field['compiledValidationRules'] : array();

		return ( $field_validation ?? $this->field_validation )->validate( $records, $this->validation_value( $raw_value, $value, $field ), $normalized_context, $formula_context );
	}

	/**
	 * Build normalized dependency context for validation expressions.
	 *
	 * @param array<string, mixed>                $payload
	 * @param array<string, array<string, mixed>> $schema
	 * @return array<string, mixed>
	 */
	public function validation_context( array $payload, array $schema, ?Visibility_Result $visibility = null ): array {
		$context = array();
		foreach ( $schema as $key => $field ) {
			$empty           = 'multiple-checkboxes' === ( $field['type'] ?? '' ) ? array() : '';
			$value           = null !== $visibility && ! $visibility->is_field_visible( $key ) ? $empty : ( $payload[ $key ] ?? $empty );
			$context[ $key ] = isset( self::NUMERIC_INPUT_TYPES[ (string) ( $field['inputType'] ?? '' ) ] ) && is_string( $value ) && '' !== $value
				? array(
					'type'  => 'numeric',
					'value' => $value,
				)
				: $value;
		}

		return $context;
	}

	/**
	 * @param array<string, mixed>                $values         Already password-stripped values.
	 * @param array<string, array<string, mixed>> $schema
	 * @param array<int, string>|null             $page_keys
	 * @param array<string, mixed>                $stored_payload
	 * @param array<int, string>                  $touched_fields
	 * @return array{payload: array<string, mixed>, labels: array<string, string>, touched: array<int, string>}|\WP_Error
	 */
	private function normalize_schema_pass(
		array $values,
		array $schema,
		?array $page_keys,
		array $stored_payload,
		array $touched_fields,
		?Visibility_Result $visibility
	): array|\WP_Error {
		$page_key_map = null === $page_keys ? null : array_fill_keys( $page_keys, true );
		if ( array() !== array_diff_key( $values, $page_key_map ?? $schema ) ) {
			return $this->unknown_fields_error();
		}

		$valid_touched = array();
		foreach ( $touched_fields as $key ) {
			if ( isset( $schema[ $key ] ) && ! empty( $schema[ $key ]['calculated'] ) && ( null === $visibility || $visibility->is_field_visible( $key ) ) ) {
				$valid_touched[ $key ] = true;
			}
		}

		$payload     = array();
		$labels      = array();
		$context     = array();
		$c_label     = array();
		$expr_values = $visibility?->expression_values() ?? array();

		foreach ( $schema as $key => $field ) {
			$label = (string) ( $field['label'] ?? $key );
			if ( Sensitive_Values::is_password_field( $field ) ) {
				$context[ $key ] = '';
				$c_label[ $key ] = $label;
				continue;
			}

			$empty = 'multiple-checkboxes' === ( $field['type'] ?? '' ) ? array() : '';
			if ( null === $page_key_map || isset( $page_key_map[ $key ] ) ) {
				$visible = null === $visibility || $visibility->is_field_visible( $key );
				$value   = ! $visible
					? $empty
					: $this->normalize_field_value(
						! empty( $field['calculated'] ) && ! isset( $valid_touched[ $key ] )
							? $this->default_resolver->calculate_value( $field, $context, $c_label )
							: ( $values[ $key ] ?? null ),
						$field
					);
				if ( $visible ) {
					$payload[ $key ] = $value;
					$labels[ $key ]  = $label;
				}
				$context[ $key ] = $value;
				$c_label[ $key ] = $label;
				continue;
			}

			if ( null !== $visibility || array_key_exists( $key, $stored_payload ) ) {
				$context[ $key ] = null !== $visibility ? ( $expr_values[ $key ] ?? $empty ) : $stored_payload[ $key ];
				$c_label[ $key ] = $label;
			}
		}

		return array(
			'payload' => $payload,
			'labels'  => $labels,
			'touched' => null === $page_keys ? array_keys( $valid_touched ) : array_values( array_intersect( array_keys( $valid_touched ), $page_keys ) ),
		);
	}

	/**
	 * @param array<string, mixed> $field
	 * @return array<int, string>
	 */
	private function validate_field_integrity( array $field, mixed $raw ): array {
		$invalid = array( __( 'This field contains an invalid value.', 'presswow-forms' ) );
		$type    = (string) ( $field['type'] ?? '' );

		if ( 'multiple-checkboxes' === $type ) {
			return null === $raw || null !== $this->parse_checkbox_list( $raw, $field, true ) ? array() : $invalid;
		}

		if ( isset( self::SCALAR_TYPES[ $type ] ) && ! is_scalar( $raw ) && null !== $raw ) {
			return $invalid;
		}
		if ( isset( self::CHOICE_TYPES[ $type ] ) && null !== $raw && '' !== (string) $raw ) {
			$clean = sanitize_text_field( (string) $raw );
			$valid = 'single-checkbox' === $type ? ( (string) ( $field['value'] ?? 'yes' ) ) === $clean : isset( $this->allowed_option_map( $field )[ $clean ] );
			if ( ! $valid ) {
				return $invalid;
			}
		}

		return array();
	}

	/** @param array<string, mixed> $field */
	private function validation_value( mixed $raw, mixed $canonical, array $field ): Validation_Value {
		$input_type = (string) ( $field['inputType'] ?? $field['type'] ?? 'text' );
		if ( 'multiple-checkboxes' === ( $field['type'] ?? '' ) ) {
			return new Validation_Value( $raw, $canonical, true, 'multiple-checkboxes' );
		}
		if ( Structured_Text_Value::supports_parsing( $input_type ) ) {
			$evidence   = Structured_Text_Value::validation_value( $raw, $field );
			$normalized = isset( self::NUMERIC_INPUT_TYPES[ $input_type ] ) && $evidence->parse_valid && ! $evidence->empty
				? array(
					'type'  => 'numeric',
					'value' => (string) $canonical,
				)
				: $canonical;

			return new Validation_Value( $evidence->raw, $normalized, $evidence->parse_valid, $input_type );
		}

		return new Validation_Value( $raw, $canonical, Validation_Value::scalar_evidence( $raw, $input_type )['valid_shape'], $input_type );
	}

	/**
	 * @param array<string, mixed> $field
	 * @return array<int, string>|null
	 */
	private function parse_checkbox_list( mixed $value, array $field, bool $strict ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			return $strict ? null : array();
		}
		$allowed = $this->allowed_option_map( $field );
		$seen    = array();
		$clean   = array();
		foreach ( $value as $raw_value ) {
			$candidate = is_scalar( $raw_value ) && ! is_bool( $raw_value ) ? sanitize_text_field( (string) $raw_value ) : '';
			if ( '' === $candidate || ! isset( $allowed[ $candidate ] ) || isset( $seen[ $candidate ] ) ) {
				if ( $strict ) {
					return null;
				}
				continue;
			}
			$seen[ $candidate ] = true;
			$clean[]            = $candidate;
		}

		return $clean;
	}

	/**
	 * @param array<string, mixed> $field
	 * @return array<string, true>
	 */
	private function allowed_option_map( array $field ): array {
		$allowed = array();
		foreach ( is_array( $field['options'] ?? null ) ? $field['options'] : array() as $option ) {
			$value = is_array( $option ) ? (string) ( $option['value'] ?? '' ) : '';
			if ( '' !== $value ) {
				$allowed[ $value ] = true;
			}
		}

		return $allowed;
	}

	private function unknown_fields_error(): \WP_Error {
		return new \WP_Error( 'pwforms_unknown_fields', __( 'The submission contains unknown fields.', 'presswow-forms' ), array( 'status' => 400 ) );
	}
}
