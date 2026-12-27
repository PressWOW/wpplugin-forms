<?php
/**
 * Canonical structured text parsing and display formatting.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

use PressWOW\Forms\Services\Validation\Validation_Value;

/** Parses visitor-authored structured values without floats. */
final class Structured_Text_Value {

	private const PARSED_TYPES  = array( 'number', 'date', 'time', 'decimal', 'currency' );
	private const DISPLAY_TYPES = array( 'date', 'time', 'decimal', 'currency' );

	/** Whether an input type has structural parsing. */
	public static function supports( string $input_type ): bool {
		return self::supports_parsing( $input_type );
	}

	/** Whether an input type has structural parsing. */
	public static function supports_parsing( string $input_type ): bool {
		return in_array( $input_type, self::PARSED_TYPES, true );
	}

	/** Whether a control needs structured display, mask, datasets, and help. */
	public static function supports_display( string $input_type ): bool {
		return in_array( $input_type, self::DISPLAY_TYPES, true );
	}

	/**
	 * Parse a non-empty value to its exact canonical representation.
	 *
	 * @param array<string, mixed> $field Field schema.
	 */
	public static function parse( string $value, array $field ): ?string {
		$value = Validation_Value::unicode_edge_trim( $value );
		if ( '' === $value ) {
			return '';
		}

		return match ( (string) ( $field['inputType'] ?? '' ) ) {
			'number'   => self::parse_integer( $value ),
			'date'     => self::parse_date( $value, (string) ( $field['formatPattern'] ?? 'DD.MM.YYYY' ) ),
			'time'     => self::parse_time( $value, (string) ( $field['formatPattern'] ?? 'HH:MM' ) ),
			'decimal',
			'currency' => self::parse_decimal( $value, $field ),
			default    => null,
		};
	}

	/**
	 * Build the raw/normalized/parse-valid evidence consumed by mandatory rules.
	 *
	 * @param mixed                $value Raw request value.
	 * @param array<string, mixed> $field Field schema.
	 */
	public static function validation_value( mixed $value, array $field ): Validation_Value {
		$input_type = (string) ( $field['inputType'] ?? 'text' );
		$evidence   = Validation_Value::scalar_evidence( $value, $input_type );
		$raw        = $evidence['value'];
		$canonical  = $evidence['valid_shape'] ? self::parse( $raw, $field ) : null;
		$empty      = $evidence['valid_shape'] && '' === $raw;

		return new Validation_Value( $value, null === $canonical ? '' : $canonical, $evidence['valid_shape'] && ( $empty || null !== $canonical ), $input_type );
	}

	/**
	 * Normalize for persistence while preserving invalid non-empty evidence.
	 *
	 * @param array<string, mixed> $field Field schema.
	 */
	public static function normalize( string $value, array $field ): string {
		$value     = Validation_Value::unicode_edge_trim( $value );
		$canonical = self::parse( $value, $field );
		return null === $canonical ? $value : $canonical;
	}

	/**
	 * Legacy single-message seam. Semantic bounds deliberately do not live here.
	 *
	 * @param array<string, mixed> $field Field schema.
	 */
	public static function validation_error( string $value, array $field ): string {
		$input_type = (string) ( $field['inputType'] ?? '' );
		if ( ! self::supports_parsing( $input_type ) || '' === Validation_Value::unicode_edge_trim( $value ) || null !== self::parse( $value, $field ) ) {
			return '';
		}

		return match ( $input_type ) {
			'number'   => __( 'Enter a valid integer.', 'presswow-forms' ),
			'date'     => __( 'Enter a valid date.', 'presswow-forms' ),
			'time'     => __( 'Enter a valid time.', 'presswow-forms' ),
			'decimal'  => __( 'Enter a valid decimal value.', 'presswow-forms' ),
			'currency' => __( 'Enter a valid currency amount.', 'presswow-forms' ),
			default    => '',
		};
	}

	/**
	 * Format a canonical value for the selected visible pattern.
	 *
	 * @param array<string, mixed> $field Field schema.
	 */
	public static function format_for_display( string $value, array $field ): string {
		$input_type = (string) ( $field['inputType'] ?? '' );
		if ( ! self::supports_display( $input_type ) || '' === Validation_Value::unicode_edge_trim( $value ) ) {
			return $value;
		}

		$canonical = self::parse( $value, $field );
		if ( null === $canonical ) {
			return $value;
		}
		if ( 'date' === $input_type ) {
			list( $year, $month, $day ) = explode( '-', $canonical );
			return match ( (string) ( $field['formatPattern'] ?? 'DD.MM.YYYY' ) ) {
				'DD/MM/YYYY' => $day . '/' . $month . '/' . $year,
				'MM/DD/YYYY' => $month . '/' . $day . '/' . $year,
				'YYYY-MM-DD' => $canonical,
				default      => $day . '.' . $month . '.' . $year,
			};
		}
		if ( 'time' === $input_type ) {
			list( $hour, $minute ) = array_map( 'intval', explode( ':', $canonical ) );
			$pattern               = (string) ( $field['formatPattern'] ?? 'HH:MM' );
			if ( 'HH:MM AM/PM' === $pattern ) {
				$period  = $hour < 12 ? 'AM' : 'PM';
				$display = 0 === $hour % 12 ? 12 : $hour % 12;
				return sprintf( '%02d:%02d %s', $display, $minute, $period );
			}
			return sprintf( 'HH.MM' === $pattern ? '%02d.%02d' : '%02d:%02d', $hour, $minute );
		}

		$negative                   = str_starts_with( $canonical, '-' );
		$unsigned                   = $negative ? substr( $canonical, 1 ) : $canonical;
		list( $integer, $fraction ) = array_pad( explode( '.', $unsigned, 2 ), 2, '' );
		$places                     = self::decimal_places( $field );
		$fraction                   = 'currency' === $input_type
			? str_pad( $fraction, $places, '0' )
			: rtrim( $fraction, '0' );
		$grouping                   = (string) ( $field['groupingSeparator'] ?? '' );
		if ( '' !== $grouping ) {
			$integer = preg_replace( '/\B(?=(\d{3})+(?!\d))/', $grouping, $integer ) ?? $integer;
		}
		return ( $negative ? '-' : '' ) . $integer . ( '' === $fraction ? '' : (string) ( $field['decimalSeparator'] ?? '.' ) . $fraction );
	}

	/** @param array<string, mixed> $field Field schema. */
	public static function mask( array $field ): string {
		$pattern = (string) ( $field['formatPattern'] ?? '' );
		return 'HH:MM AM/PM' === $pattern ? '__:__ AM/PM' : (string) preg_replace( '/[DMYH]/', '_', $pattern );
	}

	/** @param array<string, mixed> $field Field schema. */
	public static function accessible_description( array $field ): string {
		$input_type = (string) ( $field['inputType'] ?? '' );
		$pattern    = (string) ( $field['formatPattern'] ?? '' );
		if ( 'date' === $input_type ) {
			return sprintf( /* translators: %s: configured date pattern. */ __( 'Enter the date in the format %s.', 'presswow-forms' ), $pattern );
		}
		if ( 'time' === $input_type ) {
			return sprintf( /* translators: %s: configured time pattern. */ __( 'Enter the time in the format %s.', 'presswow-forms' ), $pattern );
		}
		$places      = self::decimal_places( $field );
		$separator   = ',' === ( $field['decimalSeparator'] ?? '.' ) ? __( 'comma', 'presswow-forms' ) : __( 'dot', 'presswow-forms' );
		$description = sprintf( /* translators: 1: decimal separator name, 2: fractional digit count. */ __( 'Use a %1$s as the decimal separator and up to %2$d fractional digits.', 'presswow-forms' ), $separator, $places );
		if ( 'currency' !== $input_type ) {
			return $description;
		}
		$position = 'right' === ( $field['currencyPosition'] ?? 'left' ) ? __( 'after', 'presswow-forms' ) : __( 'before', 'presswow-forms' );
		return sprintf( /* translators: 1: numeric guidance, 2: currency symbol, 3: before or after. */ __( '%1$s The currency symbol is %2$s and appears %3$s the amount.', 'presswow-forms' ), $description, (string) ( $field['currencySymbol'] ?? '' ), $position );
	}

	private static function parse_integer( string $value ): ?string {
		if ( 1 !== preg_match( '/^-?[0-9]+$/D', $value ) ) {
			return null;
		}
		$negative = str_starts_with( $value, '-' );
		$digits   = ltrim( $negative ? substr( $value, 1 ) : $value, '0' );
		$digits   = '' === $digits ? '0' : $digits;
		if ( strlen( $digits ) > 15 ) {
			return null;
		}
		return $negative && '0' !== $digits ? '-' . $digits : $digits;
	}

	private static function parse_date( string $value, string $pattern ): ?string {
		$patterns = array(
			'DD.MM.YYYY' => '/^(\d{2})\.(\d{2})\.(\d{4})$/D',
			'DD/MM/YYYY' => '/^(\d{2})\/(\d{2})\/(\d{4})$/D',
			'MM/DD/YYYY' => '/^(\d{2})\/(\d{2})\/(\d{4})$/D',
			'YYYY-MM-DD' => '/^(\d{4})-(\d{2})-(\d{2})$/D',
		);
		$regex    = $patterns[ $pattern ] ?? $patterns['DD.MM.YYYY'];
		if ( 1 !== preg_match( $regex, $value, $matches ) ) {
			if ( 'YYYY-MM-DD' === $pattern || 1 !== preg_match( $patterns['YYYY-MM-DD'], $value, $matches ) ) {
				return null;
			}
			$pattern = 'YYYY-MM-DD';
		}
		if ( 'YYYY-MM-DD' === $pattern ) {
			list( $year, $month, $day ) = array_map( 'intval', array_slice( $matches, 1 ) );
		} elseif ( 'MM/DD/YYYY' === $pattern ) {
			list( $month, $day, $year ) = array_map( 'intval', array_slice( $matches, 1 ) );
		} else {
			list( $day, $month, $year ) = array_map( 'intval', array_slice( $matches, 1 ) );
		}
		return $year >= 1 && $year <= 9999 && checkdate( $month, $day, $year ) ? sprintf( '%04d-%02d-%02d', $year, $month, $day ) : null;
	}

	private static function parse_time( string $value, string $pattern ): ?string {
		if ( 1 === preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/D', $value, $canonical ) ) {
			return $canonical[1] . ':' . $canonical[2];
		}
		if ( 'HH:MM AM/PM' === $pattern ) {
			if ( 1 !== preg_match( '/^(0?[1-9]|1[0-2]):?([0-5]\d)[\x{0020}\x{00A0}\x{202F}]*(AM|PM)$/iuD', $value, $matches ) ) {
				return null;
			}
			$hour = (int) $matches[1] % 12 + ( 'PM' === strtoupper( $matches[3] ) ? 12 : 0 );
			return sprintf( '%02d:%s', $hour, $matches[2] );
		}
		$separator = 'HH.MM' === $pattern ? '\\.' : ':';
		return 1 === preg_match( '/^([01]\d|2[0-3])' . $separator . '([0-5]\d)$/D', $value, $matches ) ? $matches[1] . ':' . $matches[2] : null;
	}

	/** @param array<string, mixed> $field Field schema. */
	private static function parse_decimal( string $source, array $field ): ?string {
		$value = trim( str_replace( array( "\u{00A0}", "\u{202F}", '’', '‘' ), array( ' ', ' ', "'", "'" ), $source ) );
		if ( 'currency' === ( $field['inputType'] ?? '' ) ) {
			$value = self::strip_currency_symbol( $value, (string) ( $field['currencySymbol'] ?? '' ) );
			if ( null === $value ) {
				return null;
			}
		}
		if ( 1 !== preg_match( '/^-?[0-9.,\' ]+$/D', $value ) ) {
			return null;
		}
		$negative = str_starts_with( $value, '-' );
		$value    = $negative ? substr( $value, 1 ) : $value;
		if ( '' === $value ) {
			return null;
		}
		$places   = self::decimal_places( $field );
		$decimal  = ',' === ( $field['decimalSeparator'] ?? '.' ) ? ',' : '.';
		$grouping = (string) ( $field['groupingSeparator'] ?? '' );
		$parts    = self::parse_with_separators( $value, $decimal, $grouping, $places ) ?? self::parse_flexible( $value, $decimal, $places );
		if ( null === $parts ) {
			return null;
		}
		list( $integer, $fraction ) = $parts;
		if ( strlen( $fraction ) > $places || strlen( $fraction ) > 15 ) {
			return null;
		}
		$integer     = ltrim( $integer, '0' );
		$integer     = '' === $integer ? '0' : $integer;
		$fraction    = rtrim( $fraction, '0' );
		$significant = ltrim( $integer . $fraction, '0' );
		if ( strlen( $significant ) > 15 ) {
			return null;
		}
		$canonical = $integer . ( '' === $fraction ? '' : '.' . $fraction );
		return $negative && '0' !== $canonical ? '-' . $canonical : $canonical;
	}

	private static function strip_currency_symbol( string $value, string $symbol ): ?string {
		if ( '' === $symbol ) {
			return $value;
		}
		if ( substr_count( $value, $symbol ) > 1 ) {
			return null;
		}
		$quoted = preg_quote( $symbol, '/' );
		if ( ! str_contains( $value, $symbol ) ) {
			return $value;
		}
		if ( 1 === preg_match( '/^\s*' . $quoted . '\s*(.+)$/uD', $value, $matches ) || 1 === preg_match( '/^(.+?)\s*' . $quoted . '\s*$/uD', $value, $matches ) ) {
			return trim( $matches[1] );
		}
		return null;
	}

	/** @return array{0: string, 1: string}|null */
	private static function parse_with_separators( string $value, string $decimal, string $grouping, int $places ): ?array {
		$group    = '' === $grouping ? '\\d+' : '(?:\\d+|\\d{1,3}(?:' . preg_quote( $grouping, '/' ) . '\\d{3})+)';
		$fraction = $places > 0 ? '(?:' . preg_quote( $decimal, '/' ) . '(\\d{1,' . $places . '}))?' : '';
		if ( 1 !== preg_match( '/^(' . $group . ')' . $fraction . '$/uD', $value, $matches ) ) {
			return null;
		}
		return array( '' === $grouping ? $matches[1] : str_replace( $grouping, '', $matches[1] ), $matches[2] ?? '' );
	}

	/** @return array{0: string, 1: string}|null */
	private static function parse_flexible( string $source, string $configured_decimal, int $places ): ?array {
		$value = $source;
		foreach ( array( ' ', "'" ) as $separator ) {
			if ( str_contains( $value, $separator ) ) {
				if ( 1 !== preg_match( '/^\d{1,3}(?:' . preg_quote( $separator, '/' ) . '\d{3})+(?:[.,]\d+)?$/D', $value ) ) {
					return null;
				}
				$value = str_replace( $separator, '', $value );
			}
		}
		$comma = strrpos( $value, ',' );
		$dot   = strrpos( $value, '.' );
		if ( false !== $comma && false !== $dot ) {
			$decimal = $comma > $dot ? ',' : '.';
			return self::parse_with_separators( $value, $decimal, ',' === $decimal ? '.' : ',', $places );
		}
		$separator = false !== $comma ? ',' : ( false !== $dot ? '.' : '' );
		if ( '' === $separator ) {
			return ctype_digit( $value ) ? array( $value, '' ) : null;
		}
		if ( $separator !== $configured_decimal && 1 === preg_match( '/^\d{1,3}(?:' . preg_quote( $separator, '/' ) . '\d{3})+$/D', $value ) ) {
			return array( str_replace( $separator, '', $value ), '' );
		}
		return self::parse_with_separators( $value, $separator, '', $places );
	}

	/** @param array<string, mixed> $field Field schema. */
	private static function decimal_places( array $field ): int {
		return min( 15, max( 0, (int) ( $field['decimalPlaces'] ?? 2 ) ) );
	}
}
