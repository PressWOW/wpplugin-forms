<?php
/**
 * Per-page field validator.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

use PressWOW\Forms\Services\Visibility\Visibility_Result;
use PressWOW\Forms\Services\Validation\Field_Validation;

/**
 * Validates one page of submitted values against the form schema.
 *
 * Mirrors questionnaire's Answer_Validator: it guards a page's values before
 * they are persisted, producing the same `field_errors` contract the frontend
 * already renders. Request integrity and ordered compiled-rule evaluation live
 * once in Submission_Service, so single-shot and multi-page validation cannot
 * diverge.
 */
final class Field_Page_Validator {
	private Field_Validation $field_validation;

	/**
	 * Constructor.
	 *
	 * @param Submission_Service $submission Holds the shared validation core.
	 */
	public function __construct(
		private Submission_Service $submission,
		?Field_Validation $field_validation = null
	) {
		$this->field_validation = $field_validation ?? new Field_Validation();
	}

	/**
	 * Validate one page of submitted values.
	 *
	 * Only the page's own fields are validated. A value submitted for a key that
	 * does not belong to this page is rejected (scoped unknown-field rejection),
	 * mirroring the single-shot path's unknown-field guard.
	 *
	 * @param array<string, mixed>                 $values Submitted values for this page.
	 * @param array<string, array<string, mixed>>  $schema Full field schema.
	 * @param array<string, mixed>                 $page   Page descriptor from parse_pages().
	 * @param array<int, string>|Visibility_Result|null $visibility Optional visible keys/result.
	 * @param array<string, mixed>                 $authoritative_values Canonical page and dependency values.
	 * @param array<string, mixed>|null            $formula_context Shared formula clock.
	 * @param array<string, string>                $sensitive_values Exact request Password values.
	 * @return true|\WP_Error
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
		$values       = Sensitive_Values::safe_values( $values, $schema );
		$field_keys   = array_values( (array) ( $page['field_keys'] ?? array() ) );
		$visible_keys = $visibility instanceof Visibility_Result
			? $visibility->visible_field_keys()
			: ( is_array( $visibility ) ? array_values( array_filter( $visibility, 'is_string' ) ) : $field_keys );
		$visible_map  = array_fill_keys( $visible_keys, true );

		// Scoped unknown-field rejection: a value for a key not on this page is
		// invalid (matches the single-shot unknown-field contract).
		$unknown = array_diff( array_keys( $values ), $field_keys );
		if ( ! empty( $unknown ) ) {
			return new \WP_Error(
				'pwforms_unknown_fields',
				__( 'The submission contains unknown fields.', 'presswow-forms' ),
				array( 'status' => 400 )
			);
		}

		$field_errors    = array();
		$context         = array() !== $authoritative_values || array() !== $sensitive_values
			? $this->submission->validation_context( array_merge( $authoritative_values, $sensitive_values ), $schema, $visibility instanceof Visibility_Result ? $visibility : null )
			: array();
		$formula_context = $formula_context ?? $this->submission->validation_clock();

		foreach ( $field_keys as $key ) {
			if ( ! isset( $visible_map[ $key ] ) ) {
				continue;
			}
			$field = $schema[ $key ] ?? null;
			if ( null === $field ) {
				continue;
			}

			// Sanitize first so the value the visitor would actually store is the
			// value that is validated (identical to the single-shot ordering).
			$value  = Sensitive_Values::is_password_field( $field )
				? ( $sensitive_values[ $key ] ?? '' )
				: ( ! empty( $field['calculated'] ) && array_key_exists( $key, $authoritative_values )
				? $authoritative_values[ $key ]
				: $this->submission->normalize_field_value( $values[ $key ] ?? null, $field ) );
			$raw    = Sensitive_Values::is_password_field( $field )
				? ( $sensitive_values[ $key ] ?? null )
				: ( ! empty( $field['calculated'] ) ? $value : ( $values[ $key ] ?? null ) );
			$errors = $this->submission->validate_field( $field, $value, $raw, $context, $formula_context, $this->field_validation );
			if ( array() !== $errors ) {
				$field_errors[ $key ] = $errors;
			}
		}

		if ( ! empty( $field_errors ) ) {
			return new \WP_Error(
				'pwforms_validation_failed',
				__( 'Please correct the highlighted fields.', 'presswow-forms' ),
				array(
					'status'       => 400,
					'field_errors' => $field_errors,
				)
			);
		}

		return true;
	}
}
