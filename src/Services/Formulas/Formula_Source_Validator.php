<?php
/**
 * Exact-source formula validation.
 *
 * @package PressWOW\Forms\Services\Formulas
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Formulas;

/** Rejects unsafe source without removing or rewriting authored bytes. */
final class Formula_Source_Validator {

	public const EXPRESSION_LENGTH = 4096;
	public const TEMPLATE_LENGTH   = 20000;

	private const FORBIDDEN_CHARS = '/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}-\x{009F}]/u';

	public function validate_expression( mixed $source ): Formula_Result {
		return $this->validate( $source, self::EXPRESSION_LENGTH );
	}

	public function validate_template( mixed $source ): Formula_Result {
		return $this->validate( $source, self::TEMPLATE_LENGTH );
	}

	/** Return the exact string when valid. */
	public function validate( mixed $source, int $maximum_length ): Formula_Result {
		if ( ! is_string( $source ) || 0 !== preg_match( self::FORBIDDEN_CHARS, $source ) ) {
			return Formula_Result::error( 'formula_invalid_source' );
		}
		if ( strlen( $source ) > $maximum_length && mb_strlen( $source, 'UTF-8' ) > $maximum_length ) {
			return Formula_Result::error( 'formula_source_too_long' );
		}
		return Formula_Result::success( $source, 'string' );
	}
}
