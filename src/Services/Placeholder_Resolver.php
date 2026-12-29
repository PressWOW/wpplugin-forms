<?php
/**
 * %Identifier% placeholder resolution.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/**
 * Resolves percent-delimited `%Identifier%` tokens against a submission.
 *
 * Precedence: submitted field key > reserved details key > submitted field label
 * > reserved details label. Unknown identifiers resolve to an empty string;
 * percent-encoded octets remain literal when not an exact known token.
 */
final class Placeholder_Resolver {

	/** Sanitize a stored template without corrupting percent-delimited tokens. */
	public static function sanitize_template( string $template ): string {
		if ( ! str_contains( $template, '%' ) ) {
			return sanitize_text_field( $template );
		}
		$marker = 'PWFORMSPLACEHOLDERMARKER';
		while ( str_contains( $template, $marker ) ) {
			$marker .= 'X';
		}
		$marker .= 'PERCENT';
		return str_replace( $marker, '%', sanitize_text_field( str_replace( '%', $marker, $template ) ) );
	}

	/** Sanitize a raw template without stripping markup or line breaks. */
	public static function sanitize_raw_template( string $template ): string {
		return preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', wp_check_invalid_utf8( $template, true ) ) ?? '';
	}

	/**
	 * Resolve every `%Identifier%` in the template.
	 *
	 * @param array<string, mixed>  $payload          Field key => value map.
	 * @param array<string, string> $labels           Field key => label map.
	 * @param array<string, mixed>  $resolver_payload Resolver-only key => value map.
	 * @param array<string, string> $resolver_labels  Resolver-only key => label map.
	 */
	public static function resolve(
		string $template,
		array $payload,
		array $labels,
		bool $url_encode,
		array $resolver_payload = array(),
		array $resolver_labels = array()
	): string {
		return self::scan( $template, $payload, $labels, $url_encode, $resolver_payload, $resolver_labels )['resolved'];
	}

	/**
	 * Scan a template in a single pass, resolving placeholders and collecting tokens.
	 *
	 * @param array<string, mixed>  $payload          Field key => value map.
	 * @param array<string, string> $labels           Field key => label map.
	 * @param array<string, mixed>  $resolver_payload Resolver-only key => value map.
	 * @param array<string, string> $resolver_labels  Resolver-only key => label map.
	 * @return array{resolved: string, tokens: array<int, array{key: string, offset: int}>, dependencies: array<int, string>}
	 */
	public static function scan(
		string $template,
		array $payload,
		array $labels = array(),
		bool $url_encode = false,
		array $resolver_payload = array(),
		array $resolver_labels = array()
	): array {
		if ( ! str_contains( $template, '%' ) ) {
			return array(
				'resolved'     => $template,
				'tokens'       => array(),
				'dependencies' => array(),
			);
		}

		$key_lookup   = array();
		$label_lookup = array();
		foreach ( array( array( $payload, $labels ), array( $resolver_payload, $resolver_labels ) ) as [ $source, $source_labels ] ) {
			foreach ( $source as $key => $value ) {
				$canonical = (string) $key;
				$entry     = array(
					'key' => $canonical,
					'raw' => $value,
				);
				$key_id    = self::fold_identifier( $canonical );
				if ( '' !== $key_id ) {
					$key_lookup[ $key_id ] ??= $entry;
				}
				$label_id = self::fold_identifier( (string) ( $source_labels[ $key ] ?? '' ) );
				if ( '' !== $label_id ) {
					$label_lookup[ $label_id ] ??= $entry;
				}
			}
		}

		$resolved     = '';
		$tokens       = array();
		$dependencies = array();
		$seen_deps    = array();
		$formatted    = array();
		$offset       = 0;
		$length       = strlen( $template );

		while ( $offset < $length ) {
			$start = strpos( $template, '%', $offset );
			if ( false === $start ) {
				$resolved .= substr( $template, $offset );
				break;
			}

			$resolved .= substr( $template, $offset, $start - $offset );
			$end       = strpos( $template, '%', $start + 1 );

			if ( false !== $end ) {
				$identifier = substr( $template, $start + 1, $end - $start - 1 );
				$trimmed    = trim( $identifier );
				$folded     = self::fold_identifier( $trimmed );
				$entry      = $key_lookup[ $folded ] ?? $label_lookup[ $folded ] ?? null;

				if ( null !== $entry || ! self::looks_like_percent_octet_context( $template, $start, $end, $length, $identifier, $key_lookup, $label_lookup ) ) {
					if ( null !== $entry ) {
						$dep       = $entry['key'];
						$value     = $formatted[ $dep ] ??= Field_Value_Formatter::format( $entry['raw'] );
						$resolved .= $url_encode ? rawurlencode( $value ) : $value;
					} else {
						$dep = $trimmed;
					}
					if ( '' !== $dep ) {
						$tokens[] = array(
							'key'    => $dep,
							'offset' => $start,
						);
						if ( ! isset( $seen_deps[ $dep ] ) ) {
							$seen_deps[ $dep ] = true;
							$dependencies[]    = $dep;
						}
					}
					$offset = $end + 1;
					continue;
				}
			}

			$step      = self::is_percent_octet_at( $template, $start, $length ) ? 3 : 1;
			$resolved .= substr( $template, $start, $step );
			$offset    = $start + $step;
		}

		return array(
			'resolved'     => $resolved,
			'tokens'       => $tokens,
			'dependencies' => $dependencies,
		);
	}

	/**
	 * @param array<string, array{key: string, raw: mixed}> $key_lookup   Known field and reserved keys.
	 * @param array<string, array{key: string, raw: mixed}> $label_lookup Known field and reserved labels.
	 */
	private static function looks_like_percent_octet_context(
		string $template,
		int $start,
		int $end,
		int $length,
		string $identifier,
		array $key_lookup,
		array $label_lookup
	): bool {
		if ( ! self::is_percent_octet_at( $template, $start, $length ) ) {
			return false;
		}
		if ( false !== strpbrk( $identifier, "/?&=#\r\n" ) ) {
			return true;
		}

		$next_end = strpos( $template, '%', $end + 1 );
		if ( false === $next_end ) {
			return self::is_percent_octet_at( $template, $end, $length );
		}

		$next_folded = self::fold_identifier( substr( $template, $end + 1, $next_end - $end - 1 ) );
		return isset( $key_lookup[ $next_folded ] ) || isset( $label_lookup[ $next_folded ] );
	}

	private static function is_percent_octet_at( string $template, int $offset, int $length ): bool {
		return $offset + 2 < $length && '%' === $template[ $offset ] && 2 === strspn( $template, '0123456789abcdefABCDEF', $offset + 1, 2 );
	}

	private static function fold_identifier( string $identifier ): string {
		$trimmed = trim( $identifier );
		return '' === $trimmed ? '' : mb_convert_case( $trimmed, MB_CASE_FOLD, 'UTF-8' );
	}
}
