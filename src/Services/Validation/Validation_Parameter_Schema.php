<?php
/**
 * JSON-safe validation rule parameter schemas.
 *
 * @package PressWOW\Forms\Services\Validation
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Validation;

use PressWOW\Forms\Services\Field_Key;

/**
 * Validates and applies the parameter contract shared with the editor.
 */
final class Validation_Parameter_Schema {

	private const PROPERTY_TYPES   = array( 'boolean', 'integer', 'string' );
	private const STRING_FORMATS   = array( 'canonical_decimal', 'date', 'key', 'time' );
	private const MAX_SAFE_INTEGER = 9007199254740991;

	/** @param array<string, mixed> $schema Parameter schema candidate. */
	public static function is_valid( array $schema ): bool {
		$allowed_keys = array( 'properties', 'required', 'additionalProperties', 'discriminator' );
		if (
			! self::is_json_safe( $schema ) ||
			array() !== array_diff( array_keys( $schema ), $allowed_keys ) ||
			! isset( $schema['properties'], $schema['required'], $schema['additionalProperties'] ) ||
			! is_array( $schema['properties'] ) ||
			! is_array( $schema['required'] ) ||
			false !== $schema['additionalProperties']
		) {
			return false;
		}

		if ( ! self::valid_properties( $schema['properties'] ) || ! self::valid_required( $schema['required'], $schema['properties'] ) ) {
			return false;
		}

		if ( ! array_key_exists( 'discriminator', $schema ) ) {
			return true;
		}

		return self::valid_discriminator( $schema['discriminator'], $schema['properties'] );
	}

	/**
	 * @param array<string, mixed> $parameters Authored parameters.
	 * @param array<string, mixed> $schema     Valid parameter schema.
	 * @return array<string, mixed>|null
	 */
	public static function normalize( array $parameters, array $schema ): ?array {
		if ( ! self::is_valid( $schema ) ) {
			return null;
		}

		$normalized = self::normalize_properties( $parameters, $schema['properties'], $schema['required'] );
		if ( null === $normalized ) {
			return null;
		}

		if ( ! isset( $schema['discriminator'] ) ) {
			return $normalized;
		}

		$discriminator = $schema['discriminator'];
		$property      = $discriminator['property'];
		$value         = $normalized[ $property ] ?? null;
		$branch        = is_string( $value ) ? ( $discriminator['mapping'][ $value ] ?? null ) : null;
		if ( ! is_array( $branch ) ) {
			return null;
		}

		$branch_values = self::normalize_properties( $parameters, $branch['properties'], $branch['required'] );
		return null === $branch_values ? null : array_merge( $normalized, $branch_values );
	}

	/**
	 * @param array<string, mixed> $parameters Raw parameters.
	 * @param array<string, mixed> $properties Property schemas.
	 * @param array<int, string>   $required   Required property names.
	 * @return array<string, mixed>|null
	 */
	private static function normalize_properties( array $parameters, array $properties, array $required ): ?array {
		$normalized = array();
		foreach ( $properties as $key => $property_schema ) {
			$has_value = array_key_exists( $key, $parameters );
			if ( ! $has_value && array_key_exists( 'default', $property_schema ) ) {
				$value     = $property_schema['default'];
				$has_value = true;
			} elseif ( $has_value ) {
				$value = $parameters[ $key ];
			} elseif ( in_array( $key, $required, true ) ) {
				return null;
			} else {
				continue;
			}

			$clean = self::normalize_value( $value, $property_schema );
			if ( ! $clean['valid'] ) {
				return null;
			}
			$normalized[ $key ] = $clean['value'];
		}

		return $normalized;
	}

	/**
	 * @param mixed                $value  Raw value.
	 * @param array<string, mixed> $schema Property schema.
	 * @return array{valid: bool, value?: mixed}
	 */
	private static function normalize_value( mixed $value, array $schema ): array {
		switch ( $schema['type'] ) {
			case 'boolean':
				if ( 'php_boolean' !== ( $schema['coerce'] ?? '' ) && ! is_bool( $value ) ) {
					return array( 'valid' => false );
				}
				return array(
					'valid' => true,
					'value' => 'php_boolean' === ( $schema['coerce'] ?? '' ) ? (bool) $value : $value,
				);
			case 'integer':
				if ( is_int( $value ) ) {
					$integer = $value;
				} elseif ( 'digit_string' === ( $schema['coerce'] ?? '' ) && is_string( $value ) && 1 === preg_match( '/^\d+$/', $value ) ) {
					$integer = (int) $value;
				} else {
					return array( 'valid' => false );
				}
				if (
					( isset( $schema['minimum'] ) && $integer < $schema['minimum'] ) ||
					( isset( $schema['maximum'] ) && $integer > $schema['maximum'] )
				) {
					return array( 'valid' => false );
				}
				return array(
					'valid' => true,
					'value' => $integer,
				);
			case 'string':
				if ( ! is_string( $value ) ) {
					return array( 'valid' => false );
				}
				$string = true === ( $schema['scrubInvalidUtf8'] ?? false ) ? wp_check_invalid_utf8( $value, true ) : $value;
				$string = true === ( $schema['trim'] ?? false ) ? trim( $string ) : $string;
				if ( isset( $schema['enum'] ) && ! in_array( $string, $schema['enum'], true ) ) {
					return array( 'valid' => false );
				}
				$length = self::string_length( $string );
				if (
					( isset( $schema['minCodePoints'] ) && $length < $schema['minCodePoints'] ) ||
					( isset( $schema['maxCodePoints'] ) && $length > $schema['maxCodePoints'] ) ||
					( isset( $schema['format'] ) && ! self::valid_format( $string, $schema['format'] ) )
				) {
					return array( 'valid' => false );
				}
				if ( 'key' === ( $schema['format'] ?? '' ) ) {
					$string = Field_Key::sanitize_reference( $string );
					if ( '' === $string ) {
						return array( 'valid' => false );
					}
				}
				return array(
					'valid' => true,
					'value' => $string,
				);
		}

		return array( 'valid' => false );
	}

	/** @param array<string, mixed> $properties Property schema map. */
	private static function valid_properties( array $properties ): bool {
		foreach ( $properties as $key => $property ) {
			if ( 1 !== preg_match( '/^[A-Za-z][A-Za-z0-9]*$/', (string) $key ) || ! is_array( $property ) || ! self::valid_property( $property ) ) {
				return false;
			}
		}

		return true;
	}

	/** @param array<string, mixed> $schema Property schema. */
	private static function valid_property( array $schema ): bool {
		if (
			! isset( $schema['type'] ) ||
			! in_array( $schema['type'], self::PROPERTY_TYPES, true )
		) {
			return false;
		}

		if ( 'boolean' === $schema['type'] ) {
			$allowed_keys = array( 'type', 'coerce', 'default' );
			$valid        = ( ! array_key_exists( 'coerce', $schema ) || 'php_boolean' === $schema['coerce'] );
		} elseif ( 'integer' === $schema['type'] ) {
			$allowed_keys = array( 'type', 'coerce', 'default', 'minimum', 'maximum' );
			$valid        = ( ! array_key_exists( 'coerce', $schema ) || 'digit_string' === $schema['coerce'] )
				&& isset( $schema['minimum'], $schema['maximum'] )
				&& is_int( $schema['minimum'] )
				&& is_int( $schema['maximum'] )
				&& abs( $schema['minimum'] ) <= self::MAX_SAFE_INTEGER
				&& abs( $schema['maximum'] ) <= self::MAX_SAFE_INTEGER
				&& $schema['minimum'] <= $schema['maximum'];
		} else {
			$allowed_keys = array( 'type', 'default', 'trim', 'scrubInvalidUtf8', 'enum', 'minCodePoints', 'maxCodePoints', 'format' );
			$valid        = ( ! array_key_exists( 'trim', $schema ) || is_bool( $schema['trim'] ) )
				&& ( ! array_key_exists( 'scrubInvalidUtf8', $schema ) || is_bool( $schema['scrubInvalidUtf8'] ) )
				&& ( ! array_key_exists( 'enum', $schema ) || self::valid_string_list( $schema['enum'] ) )
				&& ( ! array_key_exists( 'minCodePoints', $schema ) || ( is_int( $schema['minCodePoints'] ) && $schema['minCodePoints'] >= 0 ) )
				&& ( ! array_key_exists( 'maxCodePoints', $schema ) || ( is_int( $schema['maxCodePoints'] ) && $schema['maxCodePoints'] >= 0 ) )
				&& ( ! isset( $schema['minCodePoints'], $schema['maxCodePoints'] ) || $schema['minCodePoints'] <= $schema['maxCodePoints'] )
				&& ( ! array_key_exists( 'format', $schema ) || in_array( $schema['format'], self::STRING_FORMATS, true ) );
		}

		if ( ! $valid || array() !== array_diff( array_keys( $schema ), $allowed_keys ) ) {
			return false;
		}

		return ! array_key_exists( 'default', $schema ) || (
			self::is_json_safe( $schema['default'] ) &&
			self::normalize_value( $schema['default'], $schema )['valid']
		);
	}

	private static function is_json_safe( mixed $value, int $depth = 0 ): bool {
		if ( $depth > 20 || is_resource( $value ) || is_object( $value ) ) {
			return false;
		}
		if ( is_string( $value ) ) {
			return wp_check_invalid_utf8( $value ) === $value;
		}
		if ( null === $value || is_bool( $value ) || is_int( $value ) ) {
			return true;
		}
		if ( is_float( $value ) ) {
			return is_finite( $value );
		}
		if ( ! is_array( $value ) ) {
			return false;
		}
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && wp_check_invalid_utf8( $key ) !== $key ) {
				return false;
			}
			if ( ! self::is_json_safe( $item, $depth + 1 ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<int, mixed>   $required   Required property names.
	 * @param array<string,mixed> $properties Property schemas.
	 */
	private static function valid_required( array $required, array $properties ): bool {
		if ( ! array_is_list( $required ) ) {
			return false;
		}

		$seen = array();
		foreach ( $required as $property ) {
			if ( ! is_string( $property ) || ! array_key_exists( $property, $properties ) || isset( $seen[ $property ] ) ) {
				return false;
			}
			$seen[ $property ] = true;
		}

		return true;
	}

	/**
	 * @param mixed                $discriminator Discriminator candidate.
	 * @param array<string, mixed> $properties    Base property schemas.
	 */
	private static function valid_discriminator( mixed $discriminator, array $properties ): bool {
		if (
			! is_array( $discriminator ) ||
			array( 'property', 'mapping' ) !== array_keys( $discriminator ) ||
			! is_string( $discriminator['property'] ) ||
			'string' !== ( $properties[ $discriminator['property'] ]['type'] ?? null ) ||
			! isset( $properties[ $discriminator['property'] ]['enum'] ) ||
			! is_array( $discriminator['mapping'] )
		) {
			return false;
		}

		$enum = $properties[ $discriminator['property'] ]['enum'];
		if ( array_keys( $discriminator['mapping'] ) !== $enum ) {
			return false;
		}
		foreach ( $discriminator['mapping'] as $branch ) {
			if (
				! is_array( $branch ) ||
				array( 'properties', 'required' ) !== array_keys( $branch ) ||
				! is_array( $branch['properties'] ) ||
				! is_array( $branch['required'] ) ||
				! self::valid_properties( $branch['properties'] ) ||
				! self::valid_required( $branch['required'], $branch['properties'] )
			) {
				return false;
			}
		}

		return true;
	}

	private static function valid_format( string $value, string $format ): bool {
		switch ( $format ) {
			case 'canonical_decimal':
				if ( 1 !== preg_match( '/^-?(?:0|[1-9]\d*)(?:\.\d+)?$/', $value ) ) {
					return false;
				}
				$unsigned    = ltrim( $value, '-' );
				$parts       = explode( '.', $unsigned, 2 );
				$significant = strlen( ltrim( implode( '', $parts ), '0' ) );
				$fractional  = isset( $parts[1] ) ? strlen( $parts[1] ) : 0;
				return $significant <= 15 && $fractional <= 15;
			case 'date':
				if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches ) ) {
					return false;
				}
				$year = (int) $matches[1];
				return $year >= 1 && checkdate( (int) $matches[2], (int) $matches[3], $year );
			case 'key':
				return '' !== Field_Key::sanitize_reference( $value );
			case 'time':
				return 1 === preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value );
		}

		return false;
	}

	private static function valid_string_list( mixed $value ): bool {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || array() === $value ) {
			return false;
		}
		foreach ( $value as $item ) {
			if ( ! is_string( $item ) ) {
				return false;
			}
		}

		return count( $value ) === count( array_unique( $value ) );
	}

	private static function string_length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
	}
}
