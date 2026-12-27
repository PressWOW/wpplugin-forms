<?php
/**
 * Runtime validation for configurable action outputs.
 *
 * @package PressWOW\Forms\Services\Actions
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Actions;

/**
 * Enforces the public output contract before values enter the field bag.
 */
final class Action_Output_Validator {

	private const MAX_NAME_LENGTH   = 200;
	private const MAX_STRING_LENGTH = 100_000;
	private const MAX_LIST_ITEMS    = 100;

	/**
	 * Validate one declared output and its configured field name.
	 *
	 * @param array<string, mixed> $slot_definition Normalized output definition.
	 * @param mixed                $raw_name        Configured output field name.
	 * @param mixed                $raw_value       Raw provider value.
	 * @return array{name: string, type: string, value: mixed}|null
	 */
	public static function validate( array $slot_definition, mixed $raw_name, mixed $raw_value ): ?array {
		$name = self::sanitize_name( $raw_name );
		$type = $slot_definition['type'] ?? null;

		if ( '' === $name || ! is_string( $type ) ) {
			return null;
		}

		$validated = match ( $type ) {
			'string'        => self::validate_string( $raw_value, $slot_definition['maxLength'] ?? self::MAX_STRING_LENGTH ),
			'number'        => self::validate_number( $raw_value, $slot_definition['min'] ?? null, $slot_definition['max'] ?? null ),
			'boolean'       => self::validate_boolean( $raw_value ),
			'list<string>'  => self::validate_string_list( $raw_value, $slot_definition ),
			'list<number>'  => self::validate_number_list( $raw_value, $slot_definition ),
			'list<boolean>' => self::validate_boolean_list( $raw_value, $slot_definition ),
			default         => null,
		};

		if ( null === $validated ) {
			return null;
		}

		return array(
			'name'  => $name,
			'type'  => $type,
			'value' => $validated['value'],
		);
	}

	private static function sanitize_name( mixed $raw_name ): string {
		if ( ! is_string( $raw_name ) ) {
			return '';
		}

		$name = trim( sanitize_text_field( $raw_name ) );

		return self::limit_string( $name, self::MAX_NAME_LENGTH );
	}

	/**
	 * @return array{value: string}|null
	 */
	private static function validate_string( mixed $value, mixed $maximum ): ?array {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$value   = sanitize_textarea_field( $value );
		$maximum = is_int( $maximum ) ? min( self::MAX_STRING_LENGTH, $maximum ) : self::MAX_STRING_LENGTH;

		return self::string_length( $value ) <= $maximum ? array( 'value' => $value ) : null;
	}

	/**
	 * @return array{value: int|float}|null
	 */
	private static function validate_number( mixed $value, mixed $minimum, mixed $maximum ): ?array {
		if ( ! self::is_finite_number( $value ) ) {
			return null;
		}

		if ( self::is_finite_number( $minimum ) && $value < $minimum ) {
			return null;
		}

		if ( self::is_finite_number( $maximum ) && $value > $maximum ) {
			return null;
		}

		return array( 'value' => $value );
	}

	/**
	 * @return array{value: bool}|null
	 */
	private static function validate_boolean( mixed $value ): ?array {
		return is_bool( $value ) ? array( 'value' => $value ) : null;
	}

	/**
	 * @param array<string, mixed> $definition Output definition.
	 * @return array{value: array<int, string>}|null
	 */
	private static function validate_string_list( mixed $value, array $definition ): ?array {
		if ( ! self::is_valid_list( $value, $definition['maxItems'] ?? self::MAX_LIST_ITEMS ) ) {
			return null;
		}

		$maximum = $definition['itemMaxLength'] ?? self::MAX_STRING_LENGTH;
		$clean   = array();

		foreach ( $value as $item ) {
			$validated = self::validate_string( $item, $maximum );
			if ( null === $validated ) {
				return null;
			}

			$clean[] = $validated['value'];
		}

		return array( 'value' => $clean );
	}

	/**
	 * @param array<string, mixed> $definition Output definition.
	 * @return array{value: array<int, int|float>}|null
	 */
	private static function validate_number_list( mixed $value, array $definition ): ?array {
		if ( ! self::is_valid_list( $value, $definition['maxItems'] ?? self::MAX_LIST_ITEMS ) ) {
			return null;
		}

		$clean = array();
		foreach ( $value as $item ) {
			$validated = self::validate_number( $item, $definition['itemMin'] ?? null, $definition['itemMax'] ?? null );
			if ( null === $validated ) {
				return null;
			}

			$clean[] = $validated['value'];
		}

		return array( 'value' => $clean );
	}

	/**
	 * @param array<string, mixed> $definition Output definition.
	 * @return array{value: array<int, bool>}|null
	 */
	private static function validate_boolean_list( mixed $value, array $definition ): ?array {
		if ( ! self::is_valid_list( $value, $definition['maxItems'] ?? self::MAX_LIST_ITEMS ) ) {
			return null;
		}

		foreach ( $value as $item ) {
			if ( ! is_bool( $item ) ) {
				return null;
			}
		}

		return array( 'value' => $value );
	}

	private static function is_valid_list( mixed $value, mixed $maximum ): bool {
		$maximum = is_int( $maximum ) ? min( self::MAX_LIST_ITEMS, $maximum ) : self::MAX_LIST_ITEMS;

		return is_array( $value ) && array_is_list( $value ) && count( $value ) <= $maximum;
	}

	private static function is_finite_number( mixed $value ): bool {
		return is_int( $value ) || ( is_float( $value ) && is_finite( $value ) );
	}

	private static function string_length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
	}

	private static function limit_string( string $value, int $maximum ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $maximum, 'UTF-8' ) : substr( $value, 0, $maximum );
	}
}
