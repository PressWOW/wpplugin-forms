<?php
/**
 * Shared JSON-safety and deterministic canonicalization helpers.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/** Validates JSON-safe nested values and canonicalizes array key order. */
final class Schema_Value_Guard {

	/** Verify that a value contains only finite JSON-safe UTF-8 scalars and arrays. */
	public static function is_json_safe( mixed $value, int $depth = 0, int $max_depth = 16 ): bool {
		if ( null === $value || is_bool( $value ) || is_int( $value ) ) {
			return true;
		}
		if ( is_string( $value ) ) {
			return 1 === preg_match( '//u', $value );
		}
		if ( is_float( $value ) ) {
			return is_finite( $value );
		}
		if ( ! is_array( $value ) || $depth > $max_depth ) {
			return false;
		}

		foreach ( $value as $key => $item ) {
			if ( ( is_string( $key ) && 1 !== preg_match( '//u', $key ) ) || ! self::is_json_safe( $item, $depth + 1, $max_depth ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Recursively sort associative array keys for deterministic hashing or comparison.
	 *
	 * @param array<int|string, mixed> $value Input array.
	 * @return array<int|string, mixed>
	 */
	public static function canonicalize( array $value ): array {
		foreach ( $value as $key => $item ) {
			if ( is_array( $item ) ) {
				$value[ $key ] = self::canonicalize( $item );
			}
		}

		if ( ! array_is_list( $value ) ) {
			ksort( $value );
		}

		return $value;
	}
}
