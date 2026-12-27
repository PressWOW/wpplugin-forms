<?php
/**
 * Condition evaluator utility.
 *
 * Compares a field value against a target using a comparison operator. Future
 * seam for conditional branching; inert this round beyond the linear fallback in
 * Branching_Service (decision #4). Mirrors questionnaire's Condition_Evaluator.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/**
 * Evaluates conditions for branching and conditional content.
 */
final class Condition_Evaluator {

	/**
	 * Supported operators (ordered longest first to avoid partial matches during parsing).
	 */
	public const OPERATORS = array( 'not_contains', 'contains', '>=', '<=', '!=', '==', '>', '<' );

	/**
	 * Evaluate a condition comparing a field value to a target value.
	 *
	 * @param mixed  $field_value   The submitted field value.
	 * @param string $operator      The comparison operator.
	 * @param string $compare_value The value to compare against.
	 * @return bool Whether the condition is met.
	 */
	public static function evaluate( mixed $field_value, string $operator, string $compare_value ): bool {
		// Array values (multiple choice).
		if ( is_array( $field_value ) ) {
			return match ( $operator ) {
				'==', 'contains'     => in_array( $compare_value, $field_value, true ),
				'!=', 'not_contains' => ! in_array( $compare_value, $field_value, true ),
				default              => false,
			};
		}

		// Numeric comparison when both sides are numeric (except substring checks).
		if (
			! in_array( $operator, array( 'contains', 'not_contains' ), true )
			&& is_numeric( $field_value )
			&& is_numeric( $compare_value )
		) {
			$field_num   = (float) $field_value;
			$compare_num = (float) $compare_value;

			return match ( $operator ) {
				'=='    => $field_num === $compare_num,
				'!='    => $field_num !== $compare_num,
				'>'     => $field_num > $compare_num,
				'<'     => $field_num < $compare_num,
				'>='    => $field_num >= $compare_num,
				'<='    => $field_num <= $compare_num,
				default => false,
			};
		}

		// String comparison.
		$field_str = (string) $field_value;

		return match ( $operator ) {
			'=='           => $field_str === $compare_value,
			'!='           => $field_str !== $compare_value,
			'>'            => strcmp( $field_str, $compare_value ) > 0,
			'<'            => strcmp( $field_str, $compare_value ) < 0,
			'>='           => strcmp( $field_str, $compare_value ) >= 0,
			'<='           => strcmp( $field_str, $compare_value ) <= 0,
			'contains'     => str_contains( $field_str, $compare_value ),
			'not_contains' => ! str_contains( $field_str, $compare_value ),
			default        => false,
		};
	}
}
