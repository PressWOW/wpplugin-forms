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
 * The single source of truth shared by the email `to`/`subject` and the webhook
 * `url`. Resolution happens ONLY against the server-normalized payload/labels,
 * so a visitor can never inject a placeholder target that is not a real field.
 *
 * Matching rules (PressWOW convention):
 *   1. An identifier matches a field KEY first (primary), then its display
 *      LABEL (fallback). Comparison is case-insensitive after trimming, so
 *      `%Email%`, `% email %`, and `%email%` all resolve the same.
 *   2. Array values (multi-checkbox) join with `, `.
 *   3. An unknown identifier resolves to an EMPTY string — never the literal
 *      `%X%` token (so a URL never carries an unresolved placeholder and an
 *      unresolvable email `to` becomes empty, a recorded no-op).
 *   4. `url_encode = true` rawurlencodes each value (webhook); `false` returns
 *      the raw value for email headers (the header CRLF guard is applied by the
 *      email action, not here).
 */
final class Placeholder_Resolver {

	/**
	 * Sanitize a stored template without corrupting percent-delimited tokens.
	 *
	 * WordPress text sanitizers remove percent-encoded octets. That corrupts
	 * both valid tokens such as `%Ada%` and literal content such as `%20`.
	 * Protect both forms with collision-free ASCII markers while sanitizing the
	 * complete string so whitespace around tokens is retained.
	 *
	 * @param string $template Raw placeholder-bearing text template.
	 * @return string
	 */
	public static function sanitize_template( string $template ): string {
		$marker    = self::unique_marker( $template ) . 'PERCENT';
		$protected = str_replace( '%', $marker, $template );
		$sanitized = sanitize_text_field( $protected );

		return str_replace( $marker, '%', $sanitized );
	}

	/**
	 * Sanitize a raw template without stripping markup or line breaks.
	 *
	 * @param string $template Raw placeholder-bearing body.
	 * @return string
	 */
	public static function sanitize_raw_template( string $template ): string {
		$template = wp_check_invalid_utf8( $template, true );
		$clean    = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $template );

		return null === $clean ? '' : $clean;
	}

	/**
	 * Resolve every `%Identifier%` in the template.
	 *
	 * @param string                $template   Template with `%Identifier%` tokens.
	 * @param array<string, mixed>  $payload    Field key => value map.
	 * @param array<string, string> $labels     Field key => label map.
	 * @param bool                  $url_encode      Whether to rawurlencode each value.
	 * @param array<string, mixed>  $resolver_payload Resolver-only key => value map.
	 * @param array<string, string> $resolver_labels  Resolver-only key => label map.
	 * @return string
	 */
	public static function resolve(
		string $template,
		array $payload,
		array $labels,
		bool $url_encode,
		array $resolver_payload = array(),
		array $resolver_labels = array()
	): string {
		$lookups      = self::build_lookups( $payload, $labels, $resolver_payload, $resolver_labels );
		$key_lookup   = $lookups['keys'];
		$label_lookup = $lookups['labels'];
		$resolved     = '';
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
				$folded     = self::fold_identifier( $identifier );
				$known      = array_key_exists( $folded, $key_lookup ) || array_key_exists( $folded, $label_lookup );

				if ( $known ) {
					$value     = array_key_exists( $folded, $key_lookup ) ? $key_lookup[ $folded ] : $label_lookup[ $folded ];
					$resolved .= $url_encode ? rawurlencode( $value ) : $value;
					$offset    = $end + 1;
					continue;
				}

				if ( ! self::looks_like_percent_octet_context( $template, $start, $end, $identifier, $key_lookup, $label_lookup ) ) {
					$offset = $end + 1;
					continue;
				}
			}

			if ( self::is_percent_octet_at( $template, $start ) ) {
				$resolved .= substr( $template, $start, 3 );
				$offset    = $start + 3;
				continue;
			}

			$resolved .= '%';
			$offset    = $start + 1;
		}

		return $resolved;
	}

	/**
	 * Determine whether a percent pair begins a literal encoded octet context.
	 *
	 * The grammar is inherently ambiguous when a hex-leading unknown token and
	 * a percent octet share the same prefix. Resolution follows this stable rule:
	 * an exact known field token always wins; an unknown complete `%Identifier%`
	 * is empty; `%xx` is literal when the apparent identifier contains URL
	 * structure, its apparent closing percent starts a following known token or
	 * the final unclosed octet in a sequence, or `%xx` itself has no closing token
	 * delimiter. A longer complete token never becomes an octet merely because it
	 * starts with hex characters. This preserves encoded URL/text sequences while
	 * making `%Ada%submission` and `%2Fa%submission` consistently unknown-empty.
	 *
	 * @param array<string, string> $key_lookup   Known field keys.
	 * @param array<string, string> $label_lookup Known field labels.
	 */
	private static function looks_like_percent_octet_context(
		string $template,
		int $start,
		int $end,
		string $identifier,
		array $key_lookup,
		array $label_lookup
	): bool {
		if ( ! self::is_percent_octet_at( $template, $start ) ) {
			return false;
		}

		if ( false !== strpbrk( $identifier, "/?&=#\r\n" ) ) {
			return true;
		}

		$next_end = strpos( $template, '%', $end + 1 );
		if ( false === $next_end && self::is_percent_octet_at( $template, $end ) ) {
			return true;
		}

		if ( false === $next_end ) {
			return false;
		}

		$next_identifier = self::fold_identifier( substr( $template, $end + 1, $next_end - $end - 1 ) );

		return array_key_exists( $next_identifier, $key_lookup ) || array_key_exists( $next_identifier, $label_lookup );
	}

	/**
	 * Determine whether the template contains `%xx` at the byte offset.
	 */
	private static function is_percent_octet_at( string $template, int $offset ): bool {
		return 1 === preg_match( '/\A%[a-fA-F0-9]{2}/', substr( $template, $offset, 3 ) );
	}

	/**
	 * Build an ASCII marker guaranteed not to collide with the template.
	 */
	private static function unique_marker( string $template ): string {
		$marker = 'PWFORMSPLACEHOLDERMARKER';
		while ( str_contains( $template, $marker ) ) {
			$marker .= 'X';
		}

		return $marker;
	}

	/**
	 * Build separate case-insensitive key and label lookups.
	 *
	 * Keeping the maps separate ensures a field key always wins over another
	 * field's colliding label. Empty identifiers are omitted.
	 *
	 * @param array<string, mixed>  $payload Field key => value map.
	 * @param array<string, string> $labels  Field key => label map.
	 * @param array<string, mixed>  $resolver_payload Resolver-only values.
	 * @param array<string, string> $resolver_labels  Resolver-only labels.
	 * @return array{keys: array<string, string>, labels: array<string, string>}
	 */
	private static function build_lookups(
		array $payload,
		array $labels,
		array $resolver_payload = array(),
		array $resolver_labels = array()
	): array {
		$key_lookup   = array();
		$label_lookup = array();

		foreach ( $payload as $key => $value ) {
			$display = Field_Value_Formatter::format( $value );

			$label_id = self::fold_identifier( (string) ( $labels[ $key ] ?? '' ) );
			$key_id   = self::fold_identifier( (string) $key );

			if ( '' !== $key_id ) {
				$key_lookup[ $key_id ] = $display;
			}
			if ( '' !== $label_id && ! array_key_exists( $label_id, $label_lookup ) ) {
				$label_lookup[ $label_id ] = $display;
			}
		}

		// Resolver-only identifiers are reserved after exact submitted keys but
		// before submitted labels. This keeps them out of action payloads while
		// making a colliding field label available through its derived key.
		foreach ( $resolver_payload as $key => $value ) {
			$key_id = self::fold_identifier( (string) $key );
			if ( '' !== $key_id && ! array_key_exists( $key_id, $key_lookup ) ) {
				$key_lookup[ $key_id ] = Field_Value_Formatter::format( $value );
			}
		}

		foreach ( $resolver_payload as $key => $value ) {
			$label_id = self::fold_identifier( (string) ( $resolver_labels[ $key ] ?? '' ) );
			if ( '' !== $label_id && ! array_key_exists( $label_id, $label_lookup ) ) {
				$label_lookup[ $label_id ] = Field_Value_Formatter::format( $value );
			}
		}

		return array(
			'keys'   => $key_lookup,
			'labels' => $label_lookup,
		);
	}

	/**
	 * Normalize an identifier for Unicode-aware case-insensitive matching.
	 *
	 * @param string $identifier Placeholder identifier, field key, or label.
	 * @return string
	 */
	private static function fold_identifier( string $identifier ): string {
		return mb_convert_case( trim( $identifier ), MB_CASE_FOLD, 'UTF-8' );
	}
}
