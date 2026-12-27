<?php
/**
 * Ordered field-default resolution.
 *
 * @package PressWOW\Forms\Services\Formulas
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Formulas;

use PressWOW\Forms\Services\Choice_Option_Normalizer;

/**
 * Resolves authored defaults against preceding fields only.
 */
final class Field_Default_Resolver {

	public function __construct(
		private Template_Resolver $templates = new Template_Resolver(),
		private Formula_Engine $engine = new Formula_Engine(),
		private Formula_Source_Validator $source_validator = new Formula_Source_Validator()
	) {}

	/**
	 * Resolve an ordered schema and attach inert runtime metadata.
	 *
	 * @param array<string, array<string, mixed>> $schema Ordered schema.
	 * @return array<string, array<string, mixed>>
	 */
	public function resolve( array $schema ): array {
		$descriptors = array_values(
			array_map(
				static fn( array $field ): array => array(
					'key'   => (string) ( $field['key'] ?? '' ),
					'label' => (string) ( $field['label'] ?? '' ),
				),
				$schema
			)
		);
		$values      = array();
		$labels      = array();

		foreach ( $schema as $key => &$field ) {
			$position                    = (int) ( $field['position'] ?? 0 );
			$authored                    = (string) ( $field['authoredDefault'] ?? $field['defaultValue'] ?? '' );
			$field['authoredDefault']    = $authored;
			$field['hasAuthoredDefault'] = '' !== $authored;
			$field['defaultUnmatched']   = false;
			$field['calculated']         = false;
			$field['dependencies']       = array();
			$field['formulaError']       = null;
			$field['referenceError']     = null;

			if ( ! $this->formula_capable_field( $field ) ) {
				$values[ $key ] = $this->initial_non_formula_value( $field );
				$labels[ $key ] = (string) ( $field['label'] ?? '' );
				continue;
			}
			$field['calculated'] = $this->calculated_shape( $authored, $descriptors );

			$validation = $this->source_validator->validate_template( $authored );
			if ( ! $validation->success ) {
				$field['authoredDefault']  = '';
				$field['defaultValue']     = '';
				$field['defaultUnmatched'] = $this->choice_field( $field ) && $field['hasAuthoredDefault'];
				$field['formulaError']     = $validation->error;
				$values[ $key ]            = '';
				$labels[ $key ]            = (string) ( $field['label'] ?? '' );
				continue;
			}

			$inspection = $this->inspect_default( $authored, $descriptors );
			if ( ! $inspection['calculated'] ) {
				$field['defaultValue']     = $this->match_choice( $field, $authored );
				$field['defaultUnmatched'] = $this->choice_field( $field ) && $field['hasAuthoredDefault'] && '' === $field['defaultValue'];
				$values[ $key ]            = $field['defaultValue'];
				$labels[ $key ]            = (string) ( $field['label'] ?? '' );
				continue;
			}

			$field['calculated']   = true;
			$scoped                = new Formula_Variables( $descriptors, $values, $position );
			$canonical             = $scoped->canonicalize_dependencies( $inspection['dependencies'] );
			$field['dependencies'] = $canonical['keys'];
			if ( null !== $inspection['error'] ) {
				$field['defaultValue'] = '';
				$field['formulaError'] = $inspection['error'];
			}
			if ( array() !== $canonical['errors'] ) {
				$field['defaultValue']   = '';
				$field['referenceError'] = $canonical['errors'][0]['error'] ?? 'formula_unknown_variable';
			}
			if ( null === $inspection['error'] && array() === $canonical['errors'] ) {
				$result = $this->templates->resolve( $authored, $values, $labels );
				if ( $result->success ) {
					$field['defaultValue'] = $this->match_choice( $field, (string) $result->value );
				} else {
					$field['defaultValue'] = '';
					$field['formulaError'] = $result->code;
				}
			} else {
				$field['defaultValue'] = '';
			}
			$field['defaultUnmatched'] = $this->choice_field( $field ) && $field['hasAuthoredDefault'] && '' === $field['defaultValue'];

			$values[ $key ] = (string) $field['defaultValue'];
			$labels[ $key ] = (string) ( $field['label'] ?? '' );
		}
		unset( $field );

		return $schema;
	}

	/**
	 * Calculate one authored default against already-normalized preceding values.
	 *
	 * This is the server-authority seam used during submission. Callers build the
	 * payload in document order, so a formula can never observe a later field.
	 * The returned value is inert data; callers must still apply the destination
	 * field's ordinary normalization and validation before storage or output.
	 *
	 * @param array<string, mixed>  $field   Resolved schema field.
	 * @param array<string, mixed>  $values  Preceding normalized values.
	 * @param array<string, string> $labels  Preceding field labels.
	 * @return string Calculated scalar value, or an empty string on failure.
	 */
	public function calculate_value( array $field, array $values, array $labels ): string {
		if (
			empty( $field['calculated'] )
			|| ! $this->formula_capable_field( $field )
			|| ! empty( $field['referenceError'] )
		) {
			return '';
		}

		$authored = (string) ( $field['authoredDefault'] ?? '' );
		$result   = $this->templates->resolve( $authored, $values, $labels );
		if ( ! $result->success ) {
			return '';
		}

		return $this->match_choice( $field, (string) $result->value );
	}

	/**
	 * Identify authored formula syntax without evaluating or rewriting it.
	 *
	 * This classification intentionally runs before exact-source validation. An
	 * invalid formula remains calculated, so a submitted value cannot replace it
	 * unless the visitor explicitly touched that calculated field.
	 *
	 * @param array<int, array{key: string, label: string}> $descriptors Descriptors.
	 */
	private function calculated_shape( string $source, array $descriptors ): bool {
		if ( str_starts_with( $source, '=' ) || str_contains( $source, '(=' ) ) {
			return true;
		}

		$variables = new Formula_Variables( $descriptors, array(), PHP_INT_MAX );
		foreach ( $this->plain_dependency_identifiers( $source ) as $identifier ) {
			if ( $variables->resolve( $identifier )['found'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Extract valid UTF-8 placeholder identifiers from otherwise untrusted bytes.
	 *
	 * @return array<int, string>
	 */
	private function plain_dependency_identifiers( string $source ): array {
		$identifiers = array();
		$length      = strlen( $source );
		for ( $position = 0; $position < $length; ++$position ) {
			if ( '%' !== $source[ $position ] ) {
				continue;
			}
			$end = strpos( $source, '%', $position + 1 );
			if ( false === $end ) {
				break;
			}
			$identifier = substr( $source, $position + 1, $end - $position - 1 );
			if ( '' !== $identifier && 1 === preg_match( '//u', $identifier ) ) {
				$identifiers[] = $identifier;
			}
			$position = $end;
		}

		return $identifiers;
	}

	/**
	 * @param array<int, array{key: string, label: string}> $descriptors Descriptors.
	 * @return array{calculated: bool, dependencies: array<int, string>, error: string|null}
	 */
	private function inspect_default( string $source, array $descriptors ): array {
		$dependencies = array();
		$error        = null;
		$calculated   = str_starts_with( $source, '=' ) || str_contains( $source, '(=' );
		$expressions  = array();

		if ( str_starts_with( $source, '=' ) ) {
			$expressions[] = substr( $source, 1 );
		} else {
			$expressions = $this->formula_segments( $source );
			if ( false === $expressions ) {
				return array(
					'calculated'   => true,
					'dependencies' => array(),
					'error'        => 'formula_syntax_error',
				);
			}
		}

		foreach ( $expressions as $expression ) {
			$inspection = $this->engine->inspect( $expression );
			$error    ??= $inspection['error'];
			$this->merge_dependencies( $dependencies, $inspection['dependencies'] );
		}

		$all_variables = new Formula_Variables( $descriptors, array(), PHP_INT_MAX );
		$all_values    = array();
		$all_labels    = array();
		foreach ( $descriptors as $descriptor ) {
			$all_values[ $descriptor['key'] ] = '';
			$all_labels[ $descriptor['key'] ] = $descriptor['label'];
		}
		$plain_dependencies = $this->templates->inspect_plain_dependencies( $source, $all_values, $all_labels );
		foreach ( $plain_dependencies as $identifier ) {
			$resolved = $all_variables->resolve( $identifier );
			if ( $resolved['found'] ) {
				$calculated = true;
				$this->merge_dependencies( $dependencies, array( $identifier ) );
			}
		}

		return compact( 'calculated', 'dependencies', 'error' );
	}

	/** @return array<int, string>|false */
	private function formula_segments( string $source ): array|false {
		$segments = array();
		$length   = strlen( $source );
		for ( $position = 0; $position < $length; ++$position ) {
			if ( '(=' !== substr( $source, $position, 2 ) ) {
				continue;
			}
			$start   = $position + 2;
			$depth   = 1;
			$quote   = '';
			$escaped = false;
			for ( $cursor = $start; $cursor < $length; ++$cursor ) {
				$character = $source[ $cursor ];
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
					$segments[] = substr( $source, $start, $cursor - $start );
					$position   = $cursor;
					continue 2;
				}
			}
			return false;
		}
		return $segments;
	}

	/**
	 * @param array<int, string> $target   Accumulated dependencies.
	 * @param array<int, string> $incoming New dependencies.
	 * @param-out array<int, string> $target
	 */
	private function merge_dependencies( array &$target, array $incoming ): void {
		foreach ( $incoming as $dependency ) {
			if ( ! in_array( $dependency, $target, true ) ) {
				$target[] = $dependency;
			}
		}
	}

	/** @param array<string, mixed> $field */
	private function match_choice( array $field, string $value ): string {
		if ( ! $this->choice_field( $field ) ) {
			return $value;
		}
		$value   = Choice_Option_Normalizer::normalize_text( $value );
		$options = is_array( $field['options'] ?? null ) ? $field['options'] : array();
		foreach ( $options as $option ) {
			if ( is_array( $option ) && (string) ( $option['value'] ?? '' ) === $value ) {
				return (string) $option['value'];
			}
		}
		$omitted_values = is_array( $field['omittedOptionValues'] ?? null ) ? $field['omittedOptionValues'] : array();
		if ( in_array( $value, $omitted_values, true ) ) {
			return '';
		}
		foreach ( $options as $option ) {
			if ( is_array( $option ) && (string) ( $option['label'] ?? '' ) === $value ) {
				return (string) ( $option['value'] ?? '' );
			}
		}
		return '';
	}

	/** @param array<string, mixed> $field */
	private function choice_field( array $field ): bool {
		return in_array( (string) ( $field['type'] ?? '' ), array( 'radio-buttons', 'dropdown' ), true );
	}

	/** @param array<string, mixed> $field */
	private function initial_non_formula_value( array $field ): mixed {
		if ( 'single-checkbox' === ( $field['type'] ?? '' ) ) {
			return ! empty( $field['defaultChecked'] ) ? (string) ( $field['value'] ?? '' ) : '';
		}
		if ( 'multiple-checkboxes' === ( $field['type'] ?? '' ) ) {
			return array_values(
				array_map(
					static fn( array $option ): string => (string) $option['value'],
					array_filter( $field['options'] ?? array(), static fn( mixed $option ): bool => is_array( $option ) && ! empty( $option['defaultChecked'] ) )
				)
			);
		}
		return '';
	}

	private function formula_capable( string $type ): bool {
		return in_array( $type, array( 'textfield', 'textarea', 'radio-buttons', 'dropdown' ), true );
	}

	/** @param array<string, mixed> $field Field schema. */
	private function formula_capable_field( array $field ): bool {
		return 'password' !== ( $field['inputType'] ?? '' ) && $this->formula_capable( (string) ( $field['type'] ?? '' ) );
	}
}
