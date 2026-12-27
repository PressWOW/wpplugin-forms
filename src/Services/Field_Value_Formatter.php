<?php
/**
 * Deterministic typed field-value formatting.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/**
 * Serializes supported action field values consistently across consumers.
 */
final class Field_Value_Formatter {

	/**
	 * Format a supported scalar or scalar list for display.
	 *
	 * Unsupported values, associative arrays, nested arrays, and non-finite
	 * numbers are omitted without warnings.
	 *
	 * @param mixed $value Typed field value.
	 * @return string
	 */
	public static function format( mixed $value ): string {
		$scalar = self::format_scalar( $value );
		if ( null !== $scalar ) {
			return $scalar;
		}

		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			return '';
		}

		$items = array();
		foreach ( $value as $item ) {
			$formatted = self::format_scalar( $item );
			if ( null !== $formatted ) {
				$items[] = $formatted;
			}
		}

		return implode( ', ', $items );
	}

	/**
	 * Format one supported scalar, distinguishing unsupported from empty text.
	 *
	 * @param mixed $value Candidate scalar.
	 * @return string|null Formatted scalar, or null when unsupported.
	 */
	private static function format_scalar( mixed $value ): ?string {
		if ( is_string( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) ) {
			return (string) $value;
		}

		if ( is_float( $value ) ) {
			if ( ! is_finite( $value ) ) {
				return null;
			}

			$encoded = wp_json_encode( $value, JSON_PRESERVE_ZERO_FRACTION );

			return is_string( $encoded ) ? $encoded : null;
		}

		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}

		return null;
	}
}
