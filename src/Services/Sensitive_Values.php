<?php
/**
 * Schema-validated request Password values.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

use PressWOW\Forms\Services\Actions\Sensitive_Action_Context;

/** Holds exact Password strings outside every persistable field collection. */
final class Sensitive_Values {

	public const MAX_CODE_POINTS = 1024;
	public const MAX_BYTES       = 4096;

	private bool $closed = false;

	/**
	 * @param array<string, string> $values Exact values.
	 * @param array<string, string> $labels Safe schema labels.
	 */
	public function __construct(
		private array $values = array(),
		private array $labels = array()
	) {}

	/** @return array<string, mixed> */
	public function __serialize(): array {
		throw new \LogicException( 'Sensitive_Values cannot be serialized.' );
	}

	/**
	 * Validate exact Password strings against authoritative schema and route keys.
	 *
	 * @param array<array-key, mixed>             $raw          Sensitive request object.
	 * @param array<string, array<string, mixed>> $schema       Authoritative form schema.
	 * @param array<int, string>                  $allowed_keys Current and authoritative prior-route keys.
	 */
	public static function from_request( array $raw, array $schema, array $allowed_keys ): self|\WP_Error {
		$allowed = array_fill_keys( $allowed_keys, true );
		$labels  = self::allowed_password_labels( $schema, $allowed );
		$values  = array();

		foreach ( $raw as $key => $value ) {
			if ( ! is_string( $key ) || ! self::is_password_field( $schema[ $key ] ?? null ) ) {
				return self::invalid_error();
			}
			if ( ! isset( $allowed[ $key ] ) ) {
				continue;
			}
			if (
				! is_string( $value )
				|| strlen( $value ) > self::MAX_BYTES
				|| 0 !== preg_match( '/[\x00-\x1F\x7F]/u', $value )
				|| mb_strlen( $value, 'UTF-8' ) > self::MAX_CODE_POINTS
			) {
				return self::invalid_error();
			}
			$values[ $key ] = $value;
		}

		return new self( $values, $labels );
	}

	/**
	 * Remove every Password key from ordinary request values.
	 *
	 * @param array<string, mixed>                $values Ordinary request values.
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
		return $this->closed ? null : ( $this->values[ $key ] ?? null );
	}

	/** @return array<string, string> */
	public function values(): array {
		return $this->closed ? array() : $this->values;
	}

	/** @return array<string, string> Value-free authoritative Password presence mapped to safe labels. */
	public function preflight_labels(): array {
		if ( $this->closed ) {
			return array();
		}
		$present = array();
		foreach ( array_keys( $this->values ) as $key ) {
			if ( '' !== trim( (string) $key ) ) {
				$present[ $key ] = $this->labels[ $key ] ?? '';
			}
		}
		return $present;
	}

	/**
	 * Return a least-privilege resolver containing only explicitly selected fields.
	 *
	 * @param array<int, string> $references Explicit stable keys or unique authored labels.
	 */
	public function scope( array $references ): Sensitive_Action_Context {
		if ( $this->closed || array() === $references ) {
			return new Sensitive_Action_Context( array(), array() );
		}

		$by_key   = array();
		$by_label = array();
		foreach ( array_keys( $this->labels + $this->values ) as $key ) {
			$key_str = (string) $key;
			$by_key[ mb_convert_case( trim( $key_str ), MB_CASE_FOLD, 'UTF-8' ) ] ??= $key_str;
		}
		foreach ( $this->labels as $key => $label ) {
			$folded              = mb_convert_case( trim( $label ), MB_CASE_FOLD, 'UTF-8' );
			$by_label[ $folded ] = array_key_exists( $folded, $by_label ) ? null : (string) $key;
		}

		$allowed = array();
		foreach ( $references as $reference ) {
			$needle = mb_convert_case( trim( $reference ), MB_CASE_FOLD, 'UTF-8' );
			$key    = $by_key[ $needle ] ?? $by_label[ $needle ] ?? null;
			if ( null !== $key ) {
				$allowed[ $key ] = true;
			}
		}

		return new Sensitive_Action_Context(
			array_intersect_key( $this->values, $allowed ),
			array_intersect_key( $this->labels, $allowed )
		);
	}

	/**
	 * Re-scope validated values to one authoritative locked schema/route snapshot.
	 *
	 * @param array<string, array<string, mixed>> $schema       Authoritative schema.
	 * @param array<int, string>                  $allowed_keys Authoritative visible-route keys.
	 */
	public function rescope( array $schema, array $allowed_keys ): self {
		$labels = self::allowed_password_labels( $schema, array_fill_keys( $allowed_keys, true ) );
		return new self( array_intersect_key( $this->values(), $labels ), $labels );
	}

	/** Clear references at the end of the owning request. */
	public function close(): void {
		$this->values = array();
		$this->labels = array();
		$this->closed = true;
	}

	/**
	 * @param array<string, array<string, mixed>> $schema  Authoritative schema.
	 * @param array<string, true>                 $allowed Allowed route keys.
	 * @return array<string, string>
	 */
	private static function allowed_password_labels( array $schema, array $allowed ): array {
		$labels = array();
		foreach ( $schema as $key => $field ) {
			if ( isset( $allowed[ $key ] ) && self::is_password_field( $field ) ) {
				$labels[ $key ] = (string) ( $field['label'] ?? $key );
			}
		}
		return $labels;
	}

	private static function invalid_error(): \WP_Error {
		return new \WP_Error(
			'pwforms_invalid_sensitive_values',
			__( 'The sensitive field data is invalid.', 'presswow-forms' ),
			array( 'status' => 400 )
		);
	}
}
