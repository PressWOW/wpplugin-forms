<?php
/**
 * Restricted formula-template resolver.
 *
 * @package PressWOW\Forms\Services\Formulas
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Formulas;

use PressWOW\Forms\Services\Field_Value_Formatter;
use PressWOW\Forms\Services\Placeholder_Resolver;

/**
 * Scans authored text once and evaluates only explicit formula segments.
 */
final class Template_Resolver {

	private const SEGMENT_LIMIT = 100;
	private const OUTPUT_LIMIT  = 100000;

	public function __construct(
		private Formula_Engine $engine = new Formula_Engine(),
		private Formula_Source_Validator $source_validator = new Formula_Source_Validator()
	) {}

	/**
	 * Resolve literals, legacy placeholders, and `(=...)` formula segments.
	 *
	 * Resolved output is appended as data and is never scanned again.
	 *
	 * @param array<string, mixed>  $payload Normalized values and accepted action outputs.
	 * @param array<string, string> $labels  Key-to-label map.
	 * @param array<string, mixed>  $resolver_payload Resolver-only values excluded from action payloads.
	 * @param array<string, string> $resolver_labels  Resolver-only labels.
	 */
	public function resolve(
		string $template,
		array $payload,
		array $labels = array(),
		bool $encode_plain_placeholders = false,
		bool $encode_formula_segments = false,
		bool $allow_whole_formula = true,
		bool $strict_formula_references = false,
		array $resolver_payload = array(),
		array $resolver_labels = array()
	): Template_Result {
		$validation = $this->source_validator->validate_template( $template );
		if ( ! $validation->success ) {
			return Template_Result::error( (string) $validation->error );
		}

		$variables = $this->variables( $payload, $labels, $resolver_payload, $resolver_labels );
		if ( $allow_whole_formula && str_starts_with( $template, '=' ) ) {
			return $this->evaluate_segment( substr( $template, 1 ), $variables, $encode_formula_segments, $strict_formula_references );
		}
		$segments = $this->scan( $template );
		if ( is_string( $segments ) ) {
			return Template_Result::error( $segments );
		}

		$output = '';
		/** @var array<int, string> $dependencies */
		$dependencies = array();
		foreach ( $segments as $segment ) {
			if ( 'formula' === $segment['type'] ) {
				$result = $this->evaluate_segment( $segment['value'], $variables, $encode_formula_segments, $strict_formula_references );
				$this->merge_dependencies( $dependencies, $result->dependencies );
				if ( ! $result->success ) {
					return Template_Result::error( (string) $result->code, $dependencies );
				}
				$output .= $result->value;
			} else {
				$output .= Placeholder_Resolver::resolve( $segment['value'], $payload, $labels, $encode_plain_placeholders, $resolver_payload, $resolver_labels );
				$this->merge_dependencies( $dependencies, $this->inspect_plain_dependencies( $segment['value'], $payload, $labels, $resolver_payload, $resolver_labels ) );
			}
			if ( 1 !== preg_match( '//u', $output ) ) {
				return Template_Result::error( 'formula_invalid_source', $dependencies );
			}
			if ( mb_strlen( $output, 'UTF-8' ) > self::OUTPUT_LIMIT ) {
				return Template_Result::error( 'formula_output_too_long', $dependencies );
			}
		}

		return Template_Result::success( $output, $dependencies );
	}

	/**
	 * @param array<string, mixed>  $payload Values.
	 * @param array<string, string> $labels  Labels.
	 * @param array<string, mixed>  $resolver_payload Resolver-only values.
	 * @param array<string, string> $resolver_labels  Resolver-only labels.
	 */
	private function variables( array $payload, array $labels, array $resolver_payload, array $resolver_labels ): Formula_Variables {
		$descriptors = array();
		$values      = array();
		foreach ( $payload as $key => $value ) {
			$key            = (string) $key;
			$descriptors[]  = array(
				'key'   => $key,
				'label' => (string) ( $labels[ $key ] ?? '' ),
			);
			$values[ $key ] = Field_Value_Formatter::format( $value );
		}
		foreach ( $resolver_payload as $key => $value ) {
			$key = (string) $key;
			if ( array_key_exists( $key, $values ) ) {
				continue;
			}
			$descriptors[]  = array(
				'key'   => $key,
				'label' => (string) ( $resolver_labels[ $key ] ?? '' ),
			);
			$values[ $key ] = Field_Value_Formatter::format( $value );
		}
		return new Formula_Variables( $descriptors, $values );
	}

	private function evaluate_segment( string $source, Formula_Variables $variables, bool $encode, bool $strict_references ): Template_Result {
		$dependencies = array();
		if ( $strict_references ) {
			$inspection = $this->engine->inspect( $source );
			if ( null !== $inspection['error'] ) {
				return Template_Result::error( $inspection['error'], $inspection['dependencies'] );
			}
			foreach ( $inspection['dependencies'] as $identifier ) {
				$resolved   = $variables->resolve( $identifier );
				$dependency = $resolved['found'] ? (string) $resolved['key'] : $identifier;
				$this->merge_dependencies( $dependencies, array( $dependency ) );
				if ( ! $resolved['found'] ) {
					return Template_Result::error( $resolved['error'] ?? 'formula_unknown_variable', $dependencies );
				}
			}
		}
		$result = $this->engine->evaluate( $source, $variables );
		$this->merge_dependencies( $dependencies, $result->dependencies );
		if ( ! $result->success ) {
			return Template_Result::error( (string) $result->error, $dependencies );
		}
		$value = $this->canonical( $result );
		if ( 1 !== preg_match( '//u', $value ) ) {
			return Template_Result::error( 'formula_invalid_source', $dependencies );
		}
		if ( $encode ) {
			$value = rawurlencode( $value );
		}
		return Template_Result::success( $value, $dependencies );
	}

	private function canonical( Formula_Result $result ): string {
		if ( 'boolean' === $result->type ) {
			return $result->value ? 'true' : 'false';
		}
		if ( 'number' !== $result->type ) {
			return (string) $result->value;
		}
		$value = $result->value;
		if ( is_int( $value ) ) {
			return (string) $value;
		}
		if ( ! is_float( $value ) ) {
			return '';
		}
		$encoded = wp_json_encode( $value, JSON_PRESERVE_ZERO_FRACTION );
		if ( ! is_string( $encoded ) ) {
			return '';
		}
		$encoded = strtolower( $encoded );
		if ( ! str_contains( $encoded, 'e' ) ) {
			return str_ends_with( $encoded, '.0' ) ? substr( $encoded, 0, -2 ) : $encoded;
		}

		list( $coefficient, $exponent_text ) = explode( 'e', $encoded, 2 );
		$negative                            = str_starts_with( $coefficient, '-' );
		$coefficient                         = ltrim( $coefficient, '+-' );
		$parts                               = explode( '.', $coefficient, 2 );
		$whole                               = $parts[0];
		$fraction                            = rtrim( $parts[1] ?? '', '0' );
		$digits                              = $whole . $fraction;
		$decimal_position                    = strlen( $whole ) + (int) $exponent_text;
		$sign                                = $negative ? '-' : '';
		$absolute                            = abs( $value );

		if ( $absolute >= 0.000001 && $absolute < 1.0e21 ) {
			if ( $decimal_position <= 0 ) {
				return $sign . '0.' . str_repeat( '0', -$decimal_position ) . $digits;
			}
			if ( $decimal_position >= strlen( $digits ) ) {
				return $sign . $digits . str_repeat( '0', $decimal_position - strlen( $digits ) );
			}
			return $sign . substr( $digits, 0, $decimal_position ) . '.' . substr( $digits, $decimal_position );
		}

		$scientific_exponent = $decimal_position - 1;
		$fraction_digits     = rtrim( substr( $digits, 1 ), '0' );
		$scientific          = $sign . $digits[0] . ( '' !== $fraction_digits ? '.' . $fraction_digits : '' );
		return $scientific . 'e' . ( $scientific_exponent >= 0 ? '+' : '' ) . (string) $scientific_exponent;
	}

	/**
	 * @return array<int, array{type: string, value: string}>|string Segments or error code.
	 */
	private function scan( string $template ): array|string {
		$segments = array();
		$literal  = '';
		$length   = strlen( $template );
		for ( $position = 0; $position < $length; ++$position ) {
			if ( '(=' !== substr( $template, $position, 2 ) ) {
				$literal .= $template[ $position ];
				continue;
			}
			if ( '' !== $literal ) {
				$segments[] = array(
					'type'  => 'literal',
					'value' => $literal,
				);
				$literal    = '';
			}
			$end = $this->formula_end( $template, $position + 2 );
			if ( null === $end ) {
				return 'formula_syntax_error';
			}
			$segments[] = array(
				'type'  => 'formula',
				'value' => substr( $template, $position + 2, $end - $position - 2 ),
			);
			if ( count( $segments ) > self::SEGMENT_LIMIT ) {
				return 'formula_too_many_segments';
			}
			$position = $end;
		}
		if ( '' !== $literal || array() === $segments ) {
			$segments[] = array(
				'type'  => 'literal',
				'value' => $literal,
			);
		}
		return count( $segments ) > self::SEGMENT_LIMIT ? 'formula_too_many_segments' : $segments;
	}

	private function formula_end( string $template, int $start ): ?int {
		$depth   = 1;
		$quote   = '';
		$escaped = false;
		$length  = strlen( $template );
		for ( $position = $start; $position < $length; ++$position ) {
			$character = $template[ $position ];
			if ( '' !== $quote ) {
				if ( $escaped ) {
					$escaped = false;
				} elseif ( '\\' === $character ) {
					$escaped = true;
				} elseif ( $quote === $character ) {
					$quote = '';
				}
				continue;
			}
			if ( "'" === $character || '"' === $character ) {
				$quote = $character;
			} elseif ( '(' === $character ) {
				++$depth;
			} elseif ( ')' === $character && 0 === --$depth ) {
				return $position;
			}
		}
		return null;
	}

	/**
	 * @param array<int, string> $target       Destination list.
	 * @param array<int, string> $dependencies Dependencies to merge.
	 * @param-out array<int, string> $target
	 */
	private function merge_dependencies( array &$target, array $dependencies ): void {
		foreach ( $dependencies as $dependency ) {
			if ( ! in_array( $dependency, $target, true ) ) {
				$target[] = $dependency;
			}
		}
	}

	/**
	 * @param array<string, mixed>  $payload Values.
	 * @param array<string, string> $labels  Labels.
	 * @param array<string, mixed>  $resolver_payload Resolver-only values.
	 * @param array<string, string> $resolver_labels  Resolver-only labels.
	 * @return array<int, string>
	 */
	public function inspect_plain_dependencies(
		string $source,
		array $payload,
		array $labels,
		array $resolver_payload = array(),
		array $resolver_labels = array()
	): array {
		$dependencies = array();
		foreach ( $this->inspect_plain_dependency_tokens( $source, $payload, $labels, $resolver_payload, $resolver_labels ) as $token ) {
			if ( ! in_array( $token['key'], $dependencies, true ) ) {
				$dependencies[] = $token['key'];
			}
		}
		return $dependencies;
	}

	/**
	 * Return byte offsets for recognized legacy placeholders while ignoring
	 * literal percent octets.
	 *
	 * @param array<string, mixed>  $payload Values.
	 * @param array<string, string> $labels  Labels.
	 * @param array<string, mixed>  $resolver_payload Resolver-only values.
	 * @param array<string, string> $resolver_labels  Resolver-only labels.
	 * @return array<int, int>
	 */
	public function inspect_plain_dependency_offsets(
		string $source,
		array $payload,
		array $labels,
		array $resolver_payload = array(),
		array $resolver_labels = array()
	): array {
		return array_column( $this->inspect_plain_dependency_tokens( $source, $payload, $labels, $resolver_payload, $resolver_labels ), 'offset' );
	}

	/**
	 * @param array<string, mixed>  $payload Values.
	 * @param array<string, string> $labels  Labels.
	 * @param array<string, mixed>  $resolver_payload Resolver-only values.
	 * @param array<string, string> $resolver_labels  Resolver-only labels.
	 * @return array<int, array{key: string, offset: int}>
	 */
	private function inspect_plain_dependency_tokens(
		string $source,
		array $payload,
		array $labels,
		array $resolver_payload,
		array $resolver_labels
	): array {
		$tokens = array();
		$length = strlen( $source );
		for ( $position = 0; $position < $length; ++$position ) {
			if ( '%' !== $source[ $position ] ) {
				continue;
			}
			$end = strpos( $source, '%', $position + 1 );
			if ( false === $end ) {
				if ( $this->percent_octet_at( $source, $position ) ) {
					$position += 2;
				}
				continue;
			}
			$identifier = trim( substr( $source, $position + 1, $end - $position - 1 ) );
			if ( '' === $identifier ) {
				continue;
			}
			$resolved = $this->legacy_dependency( $identifier, $payload, $labels, $resolver_payload, $resolver_labels );
			if ( ! $resolved['found'] && $this->percent_octet_context( $source, $position, $end, $identifier, $payload, $labels, $resolver_payload, $resolver_labels ) ) {
				$position += 2;
				continue;
			}
			$dependency = $resolved['found'] ? $resolved['key'] : $identifier;
			$tokens[]   = array(
				'key'    => $dependency,
				'offset' => $position,
			);
			$position   = $end;
		}
		return $tokens;
	}

	/**
	 * @param array<string, mixed>  $payload Values.
	 * @param array<string, string> $labels  Labels.
	 * @param array<string, mixed>  $resolver_payload Resolver-only values.
	 * @param array<string, string> $resolver_labels  Resolver-only labels.
	 */
	private function percent_octet_context(
		string $source,
		int $start,
		int $end,
		string $identifier,
		array $payload,
		array $labels,
		array $resolver_payload,
		array $resolver_labels
	): bool {
		if ( ! $this->percent_octet_at( $source, $start ) ) {
			return false;
		}
		if ( false !== strpbrk( $identifier, "/?&=#\r\n" ) ) {
			return true;
		}
		$next_end = strpos( $source, '%', $end + 1 );
		if ( false === $next_end ) {
			return $this->percent_octet_at( $source, $end );
		}
		$next_identifier = trim( substr( $source, $end + 1, $next_end - $end - 1 ) );
		return $this->legacy_dependency( $next_identifier, $payload, $labels, $resolver_payload, $resolver_labels )['found'];
	}

	private function percent_octet_at( string $source, int $offset ): bool {
		return 1 === preg_match( '/\A%[0-9a-f]{2}/i', substr( $source, $offset, 3 ) );
	}

	/**
	 * @param array<string, mixed>  $payload Values.
	 * @param array<string, string> $labels  Labels.
	 * @param array<string, mixed>  $resolver_payload Resolver-only values.
	 * @param array<string, string> $resolver_labels  Resolver-only labels.
	 * @return array{found: bool, key: string}
	 */
	private function legacy_dependency(
		string $identifier,
		array $payload,
		array $labels,
		array $resolver_payload,
		array $resolver_labels
	): array {
		$folded = $this->legacy_fold_identifier( $identifier );
		foreach ( $payload as $key => $_value ) {
			if ( $this->legacy_fold_identifier( (string) $key ) === $folded ) {
				return array(
					'found' => true,
					'key'   => (string) $key,
				);
			}
		}
		foreach ( $resolver_payload as $key => $_value ) {
			if ( $this->legacy_fold_identifier( (string) $key ) === $folded ) {
				return array(
					'found' => true,
					'key'   => (string) $key,
				);
			}
		}
		foreach ( $payload as $key => $_value ) {
			if ( $this->legacy_fold_identifier( (string) ( $labels[ $key ] ?? '' ) ) === $folded ) {
				return array(
					'found' => true,
					'key'   => (string) $key,
				);
			}
		}
		foreach ( $resolver_payload as $key => $_value ) {
			if ( $this->legacy_fold_identifier( (string) ( $resolver_labels[ $key ] ?? '' ) ) === $folded ) {
				return array(
					'found' => true,
					'key'   => (string) $key,
				);
			}
		}
		return array(
			'found' => false,
			'key'   => '',
		);
	}

	private function legacy_fold_identifier( string $identifier ): string {
		return mb_convert_case( trim( $identifier ), MB_CASE_FOLD, 'UTF-8' );
	}
}
