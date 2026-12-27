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
	 * Incomplete rows are authoring errors and cannot become controls. Stored
	 * legacy rows are therefore omitted at runtime, while valid order, values,
	 * labels, and optional checkbox defaults remain intact.
	 *
	 * @param mixed $options Raw options.
	 * @param bool  $include_default_checked Whether to retain defaultChecked.
	 * @return array<int, array<string, mixed>>
	 */
	public static function normalize( mixed $options, bool $include_default_checked = false ): array {
		return self::normalize_with_context( $options, $include_default_checked )['options'];
	}

	/**
	 * Normalize options and retain identities omitted because their row was incomplete.
	 *
	 * The omitted identities prevent a legacy presentation-label fallback from
	 * silently selecting a different surviving option with the same text.
	 *
	 * @param mixed $options Raw options.
	 * @param bool  $include_default_checked Whether to retain defaultChecked.
	 * @return array{options: array<int, array<string, mixed>>, omitted_values: array<int, string>}
	 */
	public static function normalize_with_context( mixed $options, bool $include_default_checked = false ): array {
		if ( ! is_array( $options ) ) {
			return array(
				'options'        => array(),
				'omitted_values' => array(),
			);
		}

		$clean          = array();
		$omitted_values = array();
		foreach ( $options as $option ) {
			if ( ! is_array( $option ) ) {
				continue;
			}

			$value = self::normalize_text( $option['value'] ?? '' );
			$label = self::normalize_text( $option['label'] ?? '' );
			if ( '' === $value || '' === $label ) {
				if ( '' !== $value && ! in_array( $value, $omitted_values, true ) ) {
					$omitted_values[] = $value;
				}
				continue;
			}

			$clean_option = array(
				'value' => $value,
				'label' => $label,
			);
			if ( $include_default_checked ) {
				$clean_option['defaultChecked'] = (bool) ( $option['defaultChecked'] ?? false );
			}
			$clean[] = $clean_option;
		}

		return array(
			'options'        => $clean,
			'omitted_values' => $omitted_values,
		);
	}
}
