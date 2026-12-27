<?php
/**
 * Schema-validated request Password values.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

use PressWOW\Forms\Services\Actions\Transient_Field_Bag;

final class Sensitive_Values {

	public const MAX_CODE_POINTS = 1024;
	public const MAX_BYTES       = 4096;

	private Transient_Field_Bag $bag;

	/**
	 * @param array<string, string> $values Exact values.
	 * @param array<string, string> $labels Safe schema labels.
	 */
	private function __construct( array $values, array $labels ) {
		$this->bag = new Transient_Field_Bag( $values, $labels );
	}

	/**
	 * Validate exact Password strings against authoritative schema and route keys.
	 *
	 * @param array<array-key, mixed>             $raw Sensitive request object.
	 * @param array<string, array<string, mixed>> $schema Authoritative form schema.
	 * @param array<int, string>                  $allowed_keys Current and authoritative prior-route keys.
	 */
	public static function from_request( array $raw, array $schema, array $allowed_keys ): self|\WP_Error {
		$allowed = array_fill_keys( $allowed_keys, true );
		$values  = array();
		$labels  = array();
		foreach ( $schema as $key => $field ) {
			if ( isset( $allowed[ $key ] ) && self::is_password_field( $field ) ) {
				$labels[ $key ] = (string) ( $field['label'] ?? $key );
			}
		}

		foreach ( $raw as $key => $value ) {
			if ( ! is_string( $key ) || ! self::is_password_field( $schema[ $key ] ?? null ) ) {
				return self::invalid_error();
			}
			if ( ! isset( $allowed[ $key ] ) ) {
				continue;
			}
			if ( ! is_string( $value ) || ! self::valid_string( $value ) ) {
				return self::invalid_error();
			}
			$values[ $key ] = $value;
		}

		return new self( $values, $labels );
	}

	/** Remove every Password key from ordinary request values. */
	/**
	 * @param array<string, mixed> $values Ordinary request values.
	 * @param array<string, array<string, mixed>> $schema Authoritative schema.
	 * @return array<string, mixed>
	 */
	public static function safe_values( array $values, array $schema ): array {
		foreach ( $schema as $key => $field ) {
			if ( self::is_password_field( $field ) ) {
				unset( $values[ $key ] );
			}
		}
		return $values;
	}

	public static function is_password_field( mixed $field ): bool {
		return is_array( $field ) && 'textfield' === ( $field['type'] ?? '' ) && 'password' === ( $field['inputType'] ?? '' );
	}

	public function get( string $key ): ?string {
		return $this->bag->get( $key );
	}

	/** @return array<string, string> */
	public function values(): array {
		return $this->bag->values();
	}

	public function transient_bag(): Transient_Field_Bag {
		return $this->bag;
	}

	/**
	 * Return value-free authoritative Password presence mapped to safe labels for action preflight.
	 *
	 * @return array<string, string>
	 */
	public function preflight_labels(): array {
		return $this->bag->preflight_labels();
	}

	/**
	 * Re-scope validated values to one authoritative locked schema/route snapshot.
	 *
	 * @param array<string, array<string, mixed>> $schema Authoritative schema.
	 * @param array<int, string> $allowed_keys Authoritative visible-route keys.
	 */
	public function rescope( array $schema, array $allowed_keys ): self {
		$allowed = array_fill_keys( $allowed_keys, true );
		$values  = array();
		$labels  = array();
		foreach ( $schema as $key => $field ) {
			if ( isset( $allowed[ $key ] ) && self::is_password_field( $field ) ) {
				$labels[ $key ] = (string) ( $field['label'] ?? $key );
			}
		}
		foreach ( $this->values() as $key => $value ) {
			if ( ! isset( $allowed[ $key ] ) || ! self::is_password_field( $schema[ $key ] ?? null ) ) {
				continue;
			}
			$values[ $key ] = $value;
		}
		return new self( $values, $labels );
	}

	public function close(): void {
		$this->bag->close();
	}

	private static function valid_string( string $value ): bool {
		return 1 === preg_match( '//u', $value )
			&& 0 === preg_match( '/[\x00-\x1F\x7F]/u', $value )
			&& strlen( $value ) <= self::MAX_BYTES
			&& mb_strlen( $value, 'UTF-8' ) <= self::MAX_CODE_POINTS;
	}

	private static function invalid_error(): \WP_Error {
		return new \WP_Error(
			'pwforms_invalid_sensitive_values',
			__( 'The sensitive field data is invalid.', 'presswow-forms' ),
			array( 'status' => 400 )
		);
	}
}
