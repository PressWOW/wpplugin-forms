<?php
/**
 * Type-aware structural validation evidence.
 *
 * @package PressWOW\Forms\Services\Validation
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Validation;

final readonly class Validation_Value {

	public mixed $raw;
	public bool $empty;

	public function __construct(
		mixed $raw,
		public mixed $normalized,
		public bool $parse_valid,
		public string $type
	) {
		$invalid_scalar_shape = self::scalar_type( $type ) && ! is_scalar( $raw ) && null !== $raw;
		$this->raw            = self::sanitize_raw( $raw, $type );
		$this->empty          = $invalid_scalar_shape ? false : self::is_empty( $this->raw, $type );
	}

	/**
	 * Sanitize one scalar exactly once before parsing or persistence.
	 *
	 * @return array{value: string, valid_shape: bool}
	 */
	public static function scalar_evidence( mixed $raw, string $type ): array {
		if ( ! is_scalar( $raw ) && null !== $raw ) {
			return array(
				'value'       => '',
				'valid_shape' => false,
			);
		}

		$value = (string) ( $raw ?? '' );
		if ( 'password' === $type ) {
			return array(
				'value'       => wp_check_invalid_utf8( $value, true ),
				'valid_shape' => true,
			);
		}

		$value = Validation_Rule_Registry::sanitize_plain_text( $value, 'textarea' === $type );
		return array(
			'value'       => self::unicode_edge_trim( $value ),
			'valid_shape' => true,
		);
	}

	/** Trim the explicit Unicode White_Space edge set without touching interiors. */
	public static function unicode_edge_trim( string $value ): string {
		$space = '\\x{0009}-\\x{000D}\\x{0020}\\x{0085}\\x{00A0}\\x{1680}\\x{2000}-\\x{200A}\\x{2028}\\x{2029}\\x{202F}\\x{205F}\\x{3000}';
		return (string) preg_replace( '/^[' . $space . ']+|[' . $space . ']+$/u', '', $value );
	}

	private static function sanitize_raw( mixed $raw, string $type ): mixed {
		if ( is_array( $raw ) ) {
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
		if ( is_string( $raw ) ) {
			return self::scalar_evidence( $raw, $type )['value'];
		}
		if ( is_bool( $raw ) || is_int( $raw ) || is_float( $raw ) || null === $raw ) {
			return $raw;
		}
		return '';
	}

	private static function scalar_type( string $type ): bool {
		return 'multiple-checkboxes' !== $type;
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
		if ( null === $raw || false === $raw || '' === $raw ) {
			return true;
		}
		if ( is_string( $raw ) && 'password' !== $type ) {
			return '' === trim( $raw );
		}
		return false;
	}
}
