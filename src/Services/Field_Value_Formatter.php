<?php
/**
 * Deterministic typed field-value formatting.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/** Serializes supported action field values consistently across consumers. */
final class Field_Value_Formatter {

	/** Format a supported scalar or scalar list for display. */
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

	private static function format_scalar( mixed $value ): ?string {
		if ( is_string( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) ) {
			return (string) $value;
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( is_float( $value ) && is_finite( $value ) ) {
			$encoded = wp_json_encode( $value, JSON_PRESERVE_ZERO_FRACTION );
			return is_string( $encoded ) ? $encoded : null;
		}

		return null;
	}
}
