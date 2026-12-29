<?php
/**
 * Type-aware structural validation evidence.
 *
 * @package PressWOW\Forms\Services\Validation
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Validation;

final readonly class Validation_Value {

	private const ASCII_WS   = " \t\n\r\x0B\x0C";
	private const UNICODE_WS = '\x{0009}-\x{000D}\x{0020}\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}';

	public mixed $raw;
	public bool $empty;

	public function __construct(
		mixed $raw,
		public mixed $normalized,
		public bool $parse_valid,
		public string $type
	) {
		$invalid_scalar = 'multiple-checkboxes' !== $type && ! is_scalar( $raw ) && null !== $raw;
		$this->raw      = self::sanitize_raw( $raw, $type );
		$this->empty    = $invalid_scalar ? false : self::is_empty( $this->raw, $type );
	}

	/** @return array{value: string, valid_shape: bool} */
	public static function scalar_evidence( mixed $raw, string $type ): array {
		if ( ! is_scalar( $raw ) && null !== $raw ) {
			return array(
				'value'       => '',
				'valid_shape' => false,
			);
		}
		$value = (string) ( $raw ?? '' );
		return array(
			'value'       => 'password' === $type
				? wp_check_invalid_utf8( $value, true )
				: self::unicode_edge_trim( Validation_Rule_Registry::sanitize_plain_text( $value, 'textarea' === $type ) ),
			'valid_shape' => true,
		);
	}

	/** Trim the explicit Unicode White_Space edge set without touching interiors. */
	public static function unicode_edge_trim( string $value ): string {
		if ( '' === $value ) {
			return '';
		}
		$trimmed = trim( $value, self::ASCII_WS );
		if ( '' === $trimmed || ( ord( $trimmed[0] ) < 0x80 && ord( $trimmed[ strlen( $trimmed ) - 1 ] ) < 0x80 ) ) {
			return $trimmed;
		}
		return (string) preg_replace( '/^[' . self::UNICODE_WS . ']+|[' . self::UNICODE_WS . ']+$/u', '', $value );
	}

	private static function sanitize_raw( mixed $raw, string $type ): mixed {
		if ( is_string( $raw ) ) {
			return self::scalar_evidence( $raw, $type )['value'];
		}
		if ( is_bool( $raw ) || is_int( $raw ) || is_float( $raw ) || null === $raw ) {
			return $raw;
		}
		if ( ! is_array( $raw ) ) {
			return '';
		}
		$sanitized = array();
		foreach ( $raw as $item ) {
			if ( is_string( $item ) ) {
				$sanitized[] = 'password' === $type ? wp_check_invalid_utf8( $item, true ) : Validation_Rule_Registry::sanitize_plain_text( $item, 'textarea' === $type );
			} elseif ( is_bool( $item ) || is_int( $item ) || is_float( $item ) || null === $item ) {
				$sanitized[] = $item;
			}
		}
		return $sanitized;
	}

	private static function is_empty( mixed $raw, string $type ): bool {
		if ( is_array( $raw ) ) {
			foreach ( $raw as $item ) {
				if ( ! self::is_empty( $item, $type ) ) {
					return false;
				}
			}
			return true;
		}
		return null === $raw || false === $raw || '' === $raw || ( is_string( $raw ) && 'password' !== $type && '' === trim( $raw ) );
	}
}
