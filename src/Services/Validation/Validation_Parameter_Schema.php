<?php
/**
 * JSON-safe validation rule parameter schemas.
 *
 * @package PressWOW\Forms\Services\Validation
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Validation;

use PressWOW\Forms\Services\Field_Key;
use PressWOW\Forms\Services\Schema_Value_Guard;

/** Validates and applies the parameter contract shared with the editor. */
final class Validation_Parameter_Schema {

	private const STRING_FORMATS   = array( 'canonical_decimal', 'date', 'key', 'time' );
	private const MAX_SAFE_INTEGER = 9007199254740991;
	private const ROOT_KEYS        = array( 'properties', 'required', 'additionalProperties', 'discriminator' );
	private const ALLOWED_BY_TYPE  = array(
		'boolean' => array( 'type', 'coerce', 'default' ),
		'integer' => array( 'type', 'coerce', 'default', 'minimum', 'maximum' ),
		'string'  => array( 'type', 'default', 'trim', 'scrubInvalidUtf8', 'enum', 'minCodePoints', 'maxCodePoints', 'format' ),
	);

	/** @param array<string, mixed> $schema Parameter schema candidate. */
	public static function is_valid( array $schema ): bool {
		return Schema_Value_Guard::is_json_safe( $schema, 0, 20 )
			&& array() === array_diff( array_keys( $schema ), self::ROOT_KEYS )
			&& isset( $schema['properties'], $schema['required'], $schema['additionalProperties'] )
			&& is_array( $schema['properties'] ) && is_array( $schema['required'] ) && false === $schema['additionalProperties']
			&& self::valid_properties( $schema['properties'] )
			&& self::valid_required( $schema['required'], $schema['properties'] )
			&& ( ! array_key_exists( 'discriminator', $schema ) || self::valid_discriminator( $schema['discriminator'], $schema['properties'] ) );
	}

	/**
	 * @param array<string, mixed> $parameters Authored parameters.
	 * @param array<string, mixed> $schema     Valid parameter schema.
	 * @param bool                 $trusted    Skip schema re-validation for frozen registry definitions.
	 * @return array<string, mixed>|null
	 */
	public static function normalize( array $parameters, array $schema, bool $trusted = false ): ?array {
		if ( ! $trusted && ! self::is_valid( $schema ) ) {
			return null;
		}
		$normalized = self::normalize_properties( $parameters, $schema['properties'], $schema['required'] );
		if ( null === $normalized || ! isset( $schema['discriminator'] ) ) {
			return $normalized;
		}
		$disc   = $schema['discriminator'];
		$value  = $normalized[ $disc['property'] ] ?? null;
		$branch = is_string( $value ) ? ( $disc['mapping'][ $value ] ?? null ) : null;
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
			if ( array_key_exists( $key, $parameters ) ) {
				$value = $parameters[ $key ];
			} elseif ( array_key_exists( 'default', $property_schema ) ) {
				$value = $property_schema['default'];
			} elseif ( in_array( $key, $required, true ) ) {
				return null;
			} else {
				continue;
			}
			$valid = false;
			$clean = self::normalize_value( $value, $property_schema, $valid );
			if ( ! $valid ) {
				return null;
			}
			$normalized[ $key ] = $clean;
		}
		return $normalized;
	}

	/** @param array<string, mixed> $schema Property schema. */
	private static function normalize_value( mixed $value, array $schema, bool &$valid ): mixed {
		$valid = false;
		$type  = $schema['type'] ?? '';
		if ( 'boolean' === $type ) {
			$coerce = 'php_boolean' === ( $schema['coerce'] ?? '' );
			if ( ! $coerce && ! is_bool( $value ) ) {
				return null;
			}
			$valid = true;
			return $coerce ? (bool) $value : $value;
		}
		if ( 'integer' === $type ) {
			$int = is_int( $value ) ? $value : ( 'digit_string' === ( $schema['coerce'] ?? '' ) && is_string( $value ) && ctype_digit( $value ) ? (int) $value : null );
			if ( null === $int || ( isset( $schema['minimum'] ) && $int < $schema['minimum'] ) || ( isset( $schema['maximum'] ) && $int > $schema['maximum'] ) ) {
				return null;
			}
			$valid = true;
			return $int;
		}
		if ( 'string' !== $type || ! is_string( $value ) ) {
			return null;
		}
		$str = true === ( $schema['scrubInvalidUtf8'] ?? false ) ? wp_check_invalid_utf8( $value, true ) : $value;
		$str = true === ( $schema['trim'] ?? false ) ? trim( $str ) : $str;
		if ( isset( $schema['enum'] ) && ! in_array( $str, $schema['enum'], true ) ) {
			return null;
		}
		if ( isset( $schema['minCodePoints'] ) || isset( $schema['maxCodePoints'] ) ) {
			$len = ( '' === $str || ctype_print( $str ) ) ? strlen( $str ) : mb_strlen( $str, 'UTF-8' );
			if ( ( isset( $schema['minCodePoints'] ) && $len < $schema['minCodePoints'] ) || ( isset( $schema['maxCodePoints'] ) && $len > $schema['maxCodePoints'] ) ) {
				return null;
			}
		}
		if ( isset( $schema['format'] ) ) {
			if ( 'key' === $schema['format'] ) {
				$str = Field_Key::sanitize_reference( $str );
				if ( '' === $str ) {
					return null;
				}
			} elseif ( ! self::valid_format( $str, $schema['format'] ) ) {
				return null;
			}
		}
		$valid = true;
		return $str;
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
		$type = $schema['type'] ?? null;
		if ( ! is_string( $type ) || ! isset( self::ALLOWED_BY_TYPE[ $type ] ) || array() !== array_diff( array_keys( $schema ), self::ALLOWED_BY_TYPE[ $type ] ) ) {
			return false;
		}
		$valid = match ( $type ) {
			'boolean' => ! array_key_exists( 'coerce', $schema ) || 'php_boolean' === $schema['coerce'],
			'integer' => ( ! array_key_exists( 'coerce', $schema ) || 'digit_string' === $schema['coerce'] )
				&& isset( $schema['minimum'], $schema['maximum'] )
				&& is_int( $schema['minimum'] ) && is_int( $schema['maximum'] )
				&& abs( $schema['minimum'] ) <= self::MAX_SAFE_INTEGER && abs( $schema['maximum'] ) <= self::MAX_SAFE_INTEGER
				&& $schema['minimum'] <= $schema['maximum'],
			default   => ( ! array_key_exists( 'trim', $schema ) || is_bool( $schema['trim'] ) )
				&& ( ! array_key_exists( 'scrubInvalidUtf8', $schema ) || is_bool( $schema['scrubInvalidUtf8'] ) )
				&& ( ! array_key_exists( 'enum', $schema ) || ( is_array( $schema['enum'] ) && array_is_list( $schema['enum'] ) && array() !== $schema['enum'] && count( array_filter( $schema['enum'], 'is_string' ) ) === count( $schema['enum'] ) && count( array_unique( $schema['enum'] ) ) === count( $schema['enum'] ) ) )
				&& ( ! array_key_exists( 'minCodePoints', $schema ) || ( is_int( $schema['minCodePoints'] ) && $schema['minCodePoints'] >= 0 ) )
				&& ( ! array_key_exists( 'maxCodePoints', $schema ) || ( is_int( $schema['maxCodePoints'] ) && $schema['maxCodePoints'] >= 0 ) )
				&& ( ! isset( $schema['minCodePoints'], $schema['maxCodePoints'] ) || $schema['minCodePoints'] <= $schema['maxCodePoints'] )
				&& ( ! array_key_exists( 'format', $schema ) || in_array( $schema['format'], self::STRING_FORMATS, true ) ),
		};
		if ( ! $valid || ! array_key_exists( 'default', $schema ) ) {
			return $valid;
		}
		if ( ! Schema_Value_Guard::is_json_safe( $schema['default'], 0, 20 ) ) {
			return false;
		}
		$ok = false;
		self::normalize_value( $schema['default'], $schema, $ok );
		return $ok;
	}

	/**
	 * @param array<int, mixed>    $required   Required property names.
	 * @param array<string, mixed> $properties Property schemas.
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
			! is_array( $discriminator ) || array( 'property', 'mapping' ) !== array_keys( $discriminator )
			|| ! is_string( $discriminator['property'] ) || 'string' !== ( $properties[ $discriminator['property'] ]['type'] ?? null )
			|| ! isset( $properties[ $discriminator['property'] ]['enum'] )
			|| ! is_array( $discriminator['mapping'] ) || array_keys( $discriminator['mapping'] ) !== $properties[ $discriminator['property'] ]['enum']
		) {
			return false;
		}
		foreach ( $discriminator['mapping'] as $branch ) {
			if (
				! is_array( $branch ) || array( 'properties', 'required' ) !== array_keys( $branch )
				|| ! is_array( $branch['properties'] ) || ! is_array( $branch['required'] )
				|| ! self::valid_properties( $branch['properties'] ) || ! self::valid_required( $branch['required'], $branch['properties'] )
			) {
				return false;
			}
		}
		return true;
	}

	private static function valid_format( string $value, string $format ): bool {
		if ( 'canonical_decimal' === $format ) {
			if ( 1 !== preg_match( '/^-?(?:0|[1-9]\d*)(?:\.\d+)?$/', $value ) ) {
				return false;
			}
			$parts = explode( '.', ltrim( $value, '-' ), 2 );
			return strlen( ltrim( implode( '', $parts ), '0' ) ) <= 15 && strlen( $parts[1] ?? '' ) <= 15;
		}
		return match ( $format ) {
			'date'  => 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) && (int) $m[1] >= 1 && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ),
			'time'  => 1 === preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value ),
			default => false,
		};
	}
}
