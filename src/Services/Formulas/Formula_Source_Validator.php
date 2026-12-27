<?php
/**
 * Exact-source formula validation.
 *
 * @package PressWOW\Forms\Services\Formulas
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Formulas;

/**
 * Rejects unsafe source without removing or rewriting authored bytes.
 */
final class Formula_Source_Validator {

	public const EXPRESSION_LENGTH = 4096;
	public const TEMPLATE_LENGTH   = 20000;

	/**
	 * Validate expression source.
	 *
	 * @param mixed $source Candidate source.
	 * @return Formula_Result
	 */
	public function validate_expression( mixed $source ): Formula_Result {
		return $this->validate( $source, self::EXPRESSION_LENGTH );
	}

	/**
	 * Validate template source.
	 *
	 * @param mixed $source Candidate source.
	 * @return Formula_Result
	 */
	public function validate_template( mixed $source ): Formula_Result {
		return $this->validate( $source, self::TEMPLATE_LENGTH );
	}

	/**
	 * Return the exact string when valid.
	 *
	 * @param mixed $source         Candidate source.
	 * @param int   $maximum_length Maximum Unicode code-point count.
	 * @return Formula_Result
	 */
	public function validate( mixed $source, int $maximum_length ): Formula_Result {
		if ( ! is_string( $source ) || 1 !== preg_match( '//u', $source ) ) {
			return Formula_Result::error( 'formula_invalid_source' );
		}

		if ( 1 === preg_match( '/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}-\x{009F}]/u', $source ) ) {
			return Formula_Result::error( 'formula_invalid_source' );
		}

		if ( mb_strlen( $source, 'UTF-8' ) > $maximum_length ) {
			return Formula_Result::error( 'formula_source_too_long' );
		}

		return Formula_Result::success( $source, 'string' );
	}
}
