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

	private const DATE_PATTERNS = array(
		'DD.MM.YYYY' => '/^(\d{2})\.(\d{2})\.(\d{4})$/D',
		'DD/MM/YYYY' => '/^(\d{2})\/(\d{2})\/(\d{4})$/D',
		'MM/DD/YYYY' => '/^(\d{2})\/(\d{2})\/(\d{4})$/D',
		'YYYY-MM-DD' => '/^(\d{4})-(\d{2})-(\d{2})$/D',
	);

	/** Whether an input type has structural parsing. */
	public static function supports_parsing( string $input_type ): bool {
		return 'number' === $input_type || self::supports_display( $input_type );
	}

	/** Whether a control needs structured display, mask, datasets, and help. */
	public static function supports_display( string $input_type ): bool {
		return in_array( $input_type, array( 'date', 'time', 'decimal', 'currency' ), true );
	}

	/** @param array<string, mixed> $field Field schema. */
	public static function parse( string $value, array $field ): ?string {
		$value = Validation_Value::unicode_edge_trim( $value );
		if ( '' === $value ) {
			return '';
		}

		return match ( (string) ( $field['inputType'] ?? '' ) ) {
			'number'              => self::parse_integer( $value ),
			'date'                => self::parse_date( $value, (string) ( $field['formatPattern'] ?? 'DD.MM.YYYY' ) ),
			'time'                => self::parse_time( $value, (string) ( $field['formatPattern'] ?? 'HH:MM' ) ),
			'decimal', 'currency' => self::parse_decimal( $value, $field ),
			default               => null,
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
		return new Validation_Value( $value, $canonical ?? '', $evidence['valid_shape'] && ( '' === $raw || null !== $canonical ), $input_type );
	}

	/** @param array<string, mixed> $field Field schema. */
	public static function normalize( string $value, array $field ): string {
		return self::parse( $value, $field ) ?? Validation_Value::unicode_edge_trim( $value );
	}

	/** @param array<string, mixed> $field Field schema. */
	public static function format_for_display( string $value, array $field ): string {
		$input_type = (string) ( $field['inputType'] ?? '' );
		if ( ! self::supports_display( $input_type ) ) {
			return $value;
		}
		$canonical = self::parse( $value, $field );
		if ( null === $canonical || '' === $canonical ) {
			return $value;
		}
		if ( 'date' === $input_type ) {
			list( $year, $month, $day ) = explode( '-', $canonical );
			return match ( (string) ( $field['formatPattern'] ?? 'DD.MM.YYYY' ) ) {
				'DD/MM/YYYY' => "$day/$month/$year",
				'MM/DD/YYYY' => "$month/$day/$year",
				'YYYY-MM-DD' => $canonical,
				default      => "$day.$month.$year",
			};
		}
		if ( 'time' === $input_type ) {
			list( $hour, $minute ) = array_map( 'intval', explode( ':', $canonical ) );
			$pattern               = (string) ( $field['formatPattern'] ?? 'HH:MM' );
			return 'HH:MM AM/PM' === $pattern
				? sprintf( '%02d:%02d %s', 0 === $hour % 12 ? 12 : $hour % 12, $minute, $hour < 12 ? 'AM' : 'PM' )
				: sprintf( 'HH.MM' === $pattern ? '%02d.%02d' : '%02d:%02d', $hour, $minute );
		}

		$negative                   = str_starts_with( $canonical, '-' );
		list( $integer, $fraction ) = array_pad( explode( '.', $negative ? substr( $canonical, 1 ) : $canonical, 2 ), 2, '' );
		$fraction                   = 'currency' === $input_type ? str_pad( $fraction, self::decimal_places( $field ), '0' ) : rtrim( $fraction, '0' );
		$grouping                   = (string) ( $field['groupingSeparator'] ?? '' );
		if ( '' !== $grouping && strlen( $integer ) > 3 ) {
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
		$separator   = ',' === ( $field['decimalSeparator'] ?? '.' ) ? __( 'comma', 'presswow-forms' ) : __( 'dot', 'presswow-forms' );
		$description = sprintf( /* translators: 1: decimal separator name, 2: fractional digit count. */ __( 'Use a %1$s as the decimal separator and up to %2$d fractional digits.', 'presswow-forms' ), $separator, self::decimal_places( $field ) );
		if ( 'currency' !== $input_type ) {
			return $description;
		}
		$position = 'right' === ( $field['currencyPosition'] ?? 'left' ) ? __( 'after', 'presswow-forms' ) : __( 'before', 'presswow-forms' );
		return sprintf( /* translators: 1: numeric guidance, 2: currency symbol, 3: before or after. */ __( '%1$s The currency symbol is %2$s and appears %3$s the amount.', 'presswow-forms' ), $description, (string) ( $field['currencySymbol'] ?? '' ), $position );
	}

	private static function parse_integer( string $value ): ?string {
		if ( 1 !== preg_match( '/^(-?)0*([0-9]+)$/D', $value, $matches ) || strlen( $matches[2] ) > 15 ) {
			return null;
		}
		return '0' === $matches[2] ? '0' : $matches[1] . $matches[2];
	}

	private static function parse_date( string $value, string $pattern ): ?string {
		$regex = self::DATE_PATTERNS[ $pattern ] ?? self::DATE_PATTERNS['DD.MM.YYYY'];
		if ( 1 !== preg_match( $regex, $value, $matches ) ) {
			if ( 'YYYY-MM-DD' === $pattern || 1 !== preg_match( self::DATE_PATTERNS['YYYY-MM-DD'], $value, $matches ) ) {
				return null;
			}
			$pattern = 'YYYY-MM-DD';
		}
		list( $year, $month, $day ) = match ( $pattern ) {
			'YYYY-MM-DD' => array( (int) $matches[1], (int) $matches[2], (int) $matches[3] ),
			'MM/DD/YYYY' => array( (int) $matches[3], (int) $matches[1], (int) $matches[2] ),
			default      => array( (int) $matches[3], (int) $matches[2], (int) $matches[1] ),
		};
		return $year >= 1 && $year <= 9999 && checkdate( $month, $day, $year ) ? sprintf( '%04d-%02d-%02d', $year, $month, $day ) : null;
	}

	private static function parse_time( string $value, string $pattern ): ?string {
		if ( 1 === preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/D', $value, $m ) ) {
			return $m[1] . ':' . $m[2];
		}
		if ( 'HH:MM AM/PM' === $pattern && 1 === preg_match( '/^(0?[1-9]|1[0-2]):?([0-5]\d)[\x{0020}\x{00A0}\x{202F}]*(AM|PM)$/iuD', $value, $m ) ) {
			return sprintf( '%02d:%s', (int) $m[1] % 12 + ( 'PM' === strtoupper( $m[3] ) ? 12 : 0 ), $m[2] );
		}
		return ( 'HH.MM' === $pattern && 1 === preg_match( '/^([01]\d|2[0-3])\.([0-5]\d)$/D', $value, $m ) ) ? $m[1] . ':' . $m[2] : null;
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
		if ( 1 !== preg_match( '/^(-?)([0-9.,\' ]+)$/D', $value, $signed ) ) {
			return null;
		}
		$places = self::decimal_places( $field );
		$dec    = ',' === ( $field['decimalSeparator'] ?? '.' ) ? ',' : '.';
		$parts  = self::parse_with_separators( $signed[2], $dec, (string) ( $field['groupingSeparator'] ?? '' ), $places )
			?? self::parse_flexible( $signed[2], $dec, $places );
		if ( null === $parts || strlen( $parts[1] ) > $places ) {
			return null;
		}
		$integer  = ltrim( $parts[0], '0' );
		$integer  = '' === $integer ? '0' : $integer;
		$fraction = rtrim( $parts[1], '0' );
		if ( strlen( ltrim( $integer . $fraction, '0' ) ) > 15 ) {
			return null;
		}
		$canonical = $integer . ( '' === $fraction ? '' : '.' . $fraction );
		return '-' === $signed[1] && '0' !== $canonical ? '-' . $canonical : $canonical;
	}

	private static function strip_currency_symbol( string $value, string $symbol ): ?string {
		if ( '' === $symbol || ! str_contains( $value, $symbol ) ) {
			return $value;
		}
		if ( 1 !== substr_count( $value, $symbol ) ) {
			return null;
		}
		$len = strlen( $symbol );
		if ( str_starts_with( $value, $symbol ) ) {
			$rest = trim( substr( $value, $len ) );
			return '' !== $rest ? $rest : null;
		}
		if ( str_ends_with( $value, $symbol ) ) {
			$rest = trim( substr( $value, 0, -$len ) );
			return '' !== $rest ? $rest : null;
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
	private static function parse_flexible( string $value, string $configured_decimal, int $places ): ?array {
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
