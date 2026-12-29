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

/** Scans authored text once and evaluates only explicit formula segments. */
final class Template_Resolver {

	private const SEGMENT_LIMIT = 100;
	private const OUTPUT_LIMIT  = 100000;

	public function __construct(
		private Formula_Engine $engine = new Formula_Engine(),
		private Formula_Source_Validator $source_validator = new Formula_Source_Validator()
	) {}

	/**
	 * Scan a template into alternating literal and `(=...)` formula segments.
	 *
	 * @return array{segments: array<int, array{type: 'literal'|'formula'|'unclosed', value: string}>, error: string|null}
	 */
	public static function scan_segments( string $template, ?int $segment_limit = null ): array {
		$segments = array();
		$offset   = 0;
		$length   = strlen( $template );
		while ( $offset < $length ) {
			$start = strpos( $template, '(=', $offset );
			if ( false === $start ) {
				$segments[] = self::segment( 'literal', substr( $template, $offset ) );
				break;
			}
			if ( $start > $offset ) {
				$segments[] = self::segment( 'literal', substr( $template, $offset, $start - $offset ) );
			}
			$end = self::find_formula_end( $template, $start + 2, $length );
			if ( null === $end ) {
				$segments[] = self::segment( 'unclosed', substr( $template, $start + 2 ) );
				return array(
					'segments' => $segments,
					'error'    => 'formula_syntax_error',
				);
			}
			$segments[] = self::segment( 'formula', substr( $template, $start + 2, $end - $start - 2 ) );
			if ( null !== $segment_limit && count( $segments ) > $segment_limit ) {
				return array(
					'segments' => $segments,
					'error'    => 'formula_too_many_segments',
				);
			}
			$offset = $end + 1;
		}
		if ( array() === $segments ) {
			$segments[] = self::segment( 'literal', '' );
		}
		return array(
			'segments' => $segments,
			'error'    => null !== $segment_limit && count( $segments ) > $segment_limit ? 'formula_too_many_segments' : null,
		);
	}

	/** Advance past a quoted string literal starting at `$start`, respecting `\` escapes. */
	public static function skip_quoted( string $text, int $start, int $length ): int {
		$quote = $text[ $start ];
		$pos   = $start + 1;
		while ( $pos < $length ) {
			$pos += strcspn( $text, $quote . '\\', $pos );
			if ( $pos >= $length ) {
				return $length;
			}
			if ( '\\' === $text[ $pos ] ) {
				$pos += 2;
				continue;
			}
			return $pos + 1;
		}
		return $length;
	}

	/**
	 * Resolve literals, legacy placeholders, and `(=...)` formula segments.
	 *
	 * @param array<string, mixed>  $payload          Normalized values and accepted action outputs.
	 * @param array<string, string> $labels           Key-to-label map.
	 * @param array<string, mixed>  $resolver_payload Resolver-only values.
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
		if ( $allow_whole_formula && str_starts_with( $template, '=' ) ) {
			return $this->evaluate_segment( substr( $template, 1 ), $this->variables( $payload, $labels, $resolver_payload, $resolver_labels ), $encode_formula_segments, $strict_formula_references );
		}
		if ( ! str_contains( $template, '(=' ) ) {
			$plain = Placeholder_Resolver::scan( $template, $payload, $labels, $encode_plain_placeholders, $resolver_payload, $resolver_labels );
			if ( '' !== $plain['resolved'] && ! ctype_print( $plain['resolved'] ) && ! mb_check_encoding( $plain['resolved'], 'UTF-8' ) ) {
				return Template_Result::error( 'formula_invalid_source', $plain['dependencies'] );
			}
			if ( strlen( $plain['resolved'] ) > self::OUTPUT_LIMIT && mb_strlen( $plain['resolved'], 'UTF-8' ) > self::OUTPUT_LIMIT ) {
				return Template_Result::error( 'formula_output_too_long', $plain['dependencies'] );
			}
			return Template_Result::success( $plain['resolved'], $plain['dependencies'] );
		}

		$scanned = self::scan_segments( $template, self::SEGMENT_LIMIT );
		if ( null !== $scanned['error'] ) {
			return Template_Result::error( $scanned['error'] );
		}

		$variables    = null;
		$output       = '';
		$dependencies = array();
		foreach ( $scanned['segments'] as $segment ) {
			if ( 'formula' === $segment['type'] ) {
				$variables  ??= $this->variables( $payload, $labels, $resolver_payload, $resolver_labels );
				$result       = $this->evaluate_segment( $segment['value'], $variables, $encode_formula_segments, $strict_formula_references );
				$dependencies = array_values( array_unique( array_merge( $dependencies, $result->dependencies ) ) );
				if ( ! $result->success ) {
					return Template_Result::error( (string) $result->code, $dependencies );
				}
				$chunk = (string) $result->value;
			} else {
				$plain        = Placeholder_Resolver::scan( $segment['value'], $payload, $labels, $encode_plain_placeholders, $resolver_payload, $resolver_labels );
				$dependencies = array_values( array_unique( array_merge( $dependencies, $plain['dependencies'] ) ) );
				$chunk        = $plain['resolved'];
			}
			if ( '' !== $chunk && ! ctype_print( $chunk ) && ! mb_check_encoding( $chunk, 'UTF-8' ) ) {
				return Template_Result::error( 'formula_invalid_source', $dependencies );
			}
			$output .= $chunk;
			if ( strlen( $output ) > self::OUTPUT_LIMIT && mb_strlen( $output, 'UTF-8' ) > self::OUTPUT_LIMIT ) {
				return Template_Result::error( 'formula_output_too_long', $dependencies );
			}
		}

		return Template_Result::success( $output, $dependencies );
	}

	/**
	 * @param array<string, mixed>  $payload          Values.
	 * @param array<string, string> $labels           Labels.
	 * @param array<string, mixed>  $resolver_payload Resolver-only values.
	 * @param array<string, string> $resolver_labels  Resolver-only labels.
	 * @return array<int, string>
	 */
	public function inspect_plain_dependencies( string $source, array $payload, array $labels, array $resolver_payload = array(), array $resolver_labels = array() ): array {
		return Placeholder_Resolver::scan( $source, $payload, $labels, false, $resolver_payload, $resolver_labels )['dependencies'];
	}

	/**
	 * @param array<string, mixed>  $payload          Values.
	 * @param array<string, string> $labels           Labels.
	 * @param array<string, mixed>  $resolver_payload Resolver-only values.
	 * @param array<string, string> $resolver_labels  Resolver-only labels.
	 * @return array<int, int>
	 */
	public function inspect_plain_dependency_offsets( string $source, array $payload, array $labels, array $resolver_payload = array(), array $resolver_labels = array() ): array {
		return array_column( Placeholder_Resolver::scan( $source, $payload, $labels, false, $resolver_payload, $resolver_labels )['tokens'], 'offset' );
	}

	/**
	 * @param array<string, mixed>  $payload          Values.
	 * @param array<string, string> $labels           Labels.
	 * @param array<string, mixed>  $resolver_payload Resolver-only values.
	 * @param array<string, string> $resolver_labels  Resolver-only labels.
	 */
	private function variables( array $payload, array $labels, array $resolver_payload, array $resolver_labels ): Formula_Variables {
		$descriptors = array();
		$values      = array();
		foreach ( array( array( $payload, $labels ), array( $resolver_payload, $resolver_labels ) ) as [ $source, $source_labels ] ) {
			foreach ( $source as $key => $value ) {
				$key = (string) $key;
				if ( array_key_exists( $key, $values ) ) {
					continue;
				}
				$descriptors[]  = array(
					'key'   => $key,
					'label' => (string) ( $source_labels[ $key ] ?? '' ),
				);
				$values[ $key ] = Field_Value_Formatter::format( $value );
			}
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
			foreach ( $inspection['dependencies'] as $id ) {
				$resolved = $variables->resolve( $id );
				$key      = $resolved['found'] ? (string) $resolved['key'] : $id;
				if ( ! in_array( $key, $dependencies, true ) ) {
					$dependencies[] = $key;
				}
				if ( ! $resolved['found'] ) {
					return Template_Result::error( $resolved['error'] ?? 'formula_unknown_variable', $dependencies );
				}
			}
		}
		$result       = $this->engine->evaluate( $source, $variables );
		$dependencies = array_values( array_unique( array_merge( $dependencies, $result->dependencies ) ) );
		if ( ! $result->success ) {
			return Template_Result::error( (string) $result->error, $dependencies );
		}
		$value = match ( $result->type ) {
			'boolean' => $result->value ? 'true' : 'false',
			'number'  => is_int( $result->value ) || is_float( $result->value ) ? Formula_Engine::format_number( $result->value ) : '',
			default   => (string) $result->value,
		};
		if ( '' !== $value && ! ctype_print( $value ) && ! mb_check_encoding( $value, 'UTF-8' ) ) {
			return Template_Result::error( 'formula_invalid_source', $dependencies );
		}
		return Template_Result::success( $encode ? rawurlencode( $value ) : $value, $dependencies );
	}

	/**
	 * @param 'literal'|'formula'|'unclosed' $type  Segment type.
	 * @param string                         $value Segment value.
	 * @return array{type: 'literal'|'formula'|'unclosed', value: string}
	 */
	private static function segment( string $type, string $value ): array {
		return array(
			'type'  => $type,
			'value' => $value,
		);
	}

	private static function find_formula_end( string $template, int $start, int $length ): ?int {
		$depth = 1;
		$pos   = $start;
		while ( $pos < $length ) {
			$pos += strcspn( $template, "'\"()", $pos );
			if ( $pos >= $length ) {
				return null;
			}
			$ch = $template[ $pos ];
			if ( "'" === $ch || '"' === $ch ) {
				$pos = self::skip_quoted( $template, $pos, $length );
				continue;
			}
			if ( '(' === $ch ) {
				++$depth;
			} elseif ( 0 === --$depth ) {
				return $pos;
			}
			++$pos;
		}
		return null;
	}
}
