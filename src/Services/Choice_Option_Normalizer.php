<?php
/**
 * Choice option normalization.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/** Normalizes authored choice rows for every authoritative runtime consumer. */
final class Choice_Option_Normalizer {

	/** Normalize one authored label or submitted identity. */
	public static function normalize_text( mixed $value ): string {
		$value      = sanitize_text_field( is_scalar( $value ) ? (string) $value : '' );
		$normalized = preg_replace( '/[\p{Z}\s\x{FEFF}]+/u', ' ', $value );
		return is_string( $normalized ) ? trim( $normalized ) : '';
	}

	/**
	 * Normalize options without allocating, merging, or changing identities.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function normalize( mixed $options, bool $include_default_checked = false ): array {
		return self::normalize_with_context( $options, $include_default_checked )['options'];
	}

	/**
	 * Normalize options and retain identities omitted because their row was incomplete.
	 *
	 * @return array{options: array<int, array<string, mixed>>, omitted_values: array<int, string>}
	 */
	public static function normalize_with_context( mixed $options, bool $include_default_checked = false ): array {
		$clean   = array();
		$omitted = array();
		if ( ! is_array( $options ) ) {
			return array(
				'options'        => $clean,
				'omitted_values' => $omitted,
			);
		}

		foreach ( $options as $option ) {
			if ( ! is_array( $option ) ) {
				continue;
			}
			$value = self::normalize_text( $option['value'] ?? '' );
			$label = self::normalize_text( $option['label'] ?? '' );
			if ( '' === $value || '' === $label ) {
				if ( '' !== $value ) {
					$omitted[ $value ] = $value;
				}
				continue;
			}

			$row = array(
				'value' => $value,
				'label' => $label,
			);
			if ( $include_default_checked ) {
				$row['defaultChecked'] = (bool) ( $option['defaultChecked'] ?? false );
			}
			$clean[] = $row;
		}

		return array(
			'options'        => $clean,
			'omitted_values' => array_values( $omitted ),
		);
	}
}
