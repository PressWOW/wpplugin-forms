<?php
/**
 * Ordered field-default resolution.
 *
 * @package PressWOW\Forms\Services\Formulas
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Formulas;

use PressWOW\Forms\Services\Choice_Option_Normalizer;

/** Resolves authored defaults against preceding fields only. */
final class Field_Default_Resolver {

	public function __construct(
		private Template_Resolver $templates = new Template_Resolver(),
		private Formula_Engine $engine = new Formula_Engine(),
		private Formula_Source_Validator $source_validator = new Formula_Source_Validator()
	) {}

	/**
	 * @param array<string, array<string, mixed>> $schema Ordered schema.
	 * @return array<string, array<string, mixed>>
	 */
	public function resolve( array $schema ): array {
		$descriptors = array();
		$all_values  = array();
		$all_labels  = array();
		foreach ( $schema as $field ) {
			$k                = (string) ( $field['key'] ?? '' );
			$l                = (string) ( $field['label'] ?? '' );
			$descriptors[]    = array(
				'key'   => $k,
				'label' => $l,
			);
			$all_values[ $k ] = '';
			$all_labels[ $k ] = $l;
		}
		$all_vars = null;
		$values   = array();
		$labels   = array();

		foreach ( $schema as $key => &$field ) {
			$authored                    = (string) ( $field['authoredDefault'] ?? $field['defaultValue'] ?? '' );
			$field['authoredDefault']    = $authored;
			$field['hasAuthoredDefault'] = '' !== $authored;
			$field['defaultUnmatched']   = false;
			$field['calculated']         = false;
			$field['dependencies']       = array();
			$field['formulaError']       = null;
			$field['referenceError']     = null;
			$labels[ $key ]              = (string) ( $field['label'] ?? '' );

			if ( ! $this->formula_capable_field( $field ) ) {
				$values[ $key ] = match ( $field['type'] ?? '' ) {
					'single-checkbox'     => ! empty( $field['defaultChecked'] ) ? (string) ( $field['value'] ?? '' ) : '',
					'multiple-checkboxes' => array_values( array_map( static fn( array $o ): string => (string) $o['value'], array_filter( $field['options'] ?? array(), static fn( mixed $o ): bool => is_array( $o ) && ! empty( $o['defaultChecked'] ) ) ) ),
					default               => '',
				};
				continue;
			}
			if ( '' === $authored ) {
				$field['defaultValue'] = $this->match_choice( $field, '' );
				$values[ $key ]        = $field['defaultValue'];
				continue;
			}

			$all_vars ??= new Formula_Variables( $descriptors, array(), PHP_INT_MAX );
			$validation = $this->source_validator->validate_template( $authored );
			$is_choice  = 'radio-buttons' === ( $field['type'] ?? '' ) || 'dropdown' === ( $field['type'] ?? '' );
			if ( ! $validation->success ) {
				$field['calculated']       = $this->calculated_shape( $authored, $all_vars );
				$field['authoredDefault']  = '';
				$field['defaultValue']     = '';
				$field['defaultUnmatched'] = $is_choice;
				$field['formulaError']     = $validation->error;
				$values[ $key ]            = '';
				continue;
			}

			list( $calculated, $deps, $error ) = $this->inspect_default( $authored, $all_vars, $all_values, $all_labels );
			if ( ! $calculated ) {
				$field['defaultValue']     = $this->match_choice( $field, $authored );
				$field['defaultUnmatched'] = $is_choice && '' === $field['defaultValue'];
				$values[ $key ]            = $field['defaultValue'];
				continue;
			}

			$field['calculated']   = true;
			$canonical             = ( new Formula_Variables( $descriptors, $values, (int) ( $field['position'] ?? 0 ) ) )->canonicalize_dependencies( $deps );
			$field['dependencies'] = $canonical['keys'];
			$field['formulaError'] = $error;
			if ( array() !== $canonical['errors'] ) {
				$field['referenceError'] = $canonical['errors'][0]['error'] ?? 'formula_unknown_variable';
			}

			$field['defaultValue'] = '';
			if ( null === $error && array() === $canonical['errors'] ) {
				$result = $this->templates->resolve( $authored, $values, $labels );
				if ( $result->success ) {
					$field['defaultValue'] = $this->match_choice( $field, (string) $result->value );
				} else {
					$field['formulaError'] = $result->code;
				}
			}
			$field['defaultUnmatched'] = $is_choice && '' === $field['defaultValue'];
			$values[ $key ]            = (string) $field['defaultValue'];
		}
		unset( $field );

		return $schema;
	}

	/**
	 * @param array<string, mixed>  $field  Resolved schema field.
	 * @param array<string, mixed>  $values Preceding normalized values.
	 * @param array<string, string> $labels Preceding field labels.
	 */
	public function calculate_value( array $field, array $values, array $labels ): string {
		if ( empty( $field['calculated'] ) || ! $this->formula_capable_field( $field ) || ! empty( $field['referenceError'] ) ) {
			return '';
		}
		$result = $this->templates->resolve( (string) ( $field['authoredDefault'] ?? '' ), $values, $labels );
		return $result->success ? $this->match_choice( $field, (string) $result->value ) : '';
	}

	private function calculated_shape( string $source, Formula_Variables $variables ): bool {
		if ( str_starts_with( $source, '=' ) || str_contains( $source, '(=' ) ) {
			return true;
		}
		$offset = 0;
		$length = strlen( $source );
		while ( $offset < $length ) {
			$start = strpos( $source, '%', $offset );
			$end   = false !== $start ? strpos( $source, '%', $start + 1 ) : false;
			if ( false === $end ) {
				break;
			}
			$id = substr( $source, $start + 1, $end - $start - 1 );
			if ( '' !== $id && mb_check_encoding( $id, 'UTF-8' ) && $variables->resolve( $id )['found'] ) {
				return true;
			}
			$offset = $end + 1;
		}
		return false;
	}

	/**
	 * @param array<string, string> $all_values Empty-value map for all fields.
	 * @param array<string, string> $all_labels Label map for all fields.
	 * @return array{0: bool, 1: array<int, string>, 2: string|null}
	 */
	private function inspect_default( string $source, Formula_Variables $all_variables, array $all_values, array $all_labels ): array {
		$dependencies = array();
		$error        = null;
		$calculated   = str_starts_with( $source, '=' ) || str_contains( $source, '(=' );
		$expressions  = array();

		if ( str_starts_with( $source, '=' ) ) {
			$expressions[] = substr( $source, 1 );
		} elseif ( $calculated ) {
			$scanned = Template_Resolver::scan_segments( $source );
			if ( null !== $scanned['error'] ) {
				return array( true, array(), $scanned['error'] );
			}
			foreach ( $scanned['segments'] as $segment ) {
				if ( 'formula' === $segment['type'] ) {
					$expressions[] = $segment['value'];
				}
			}
		}

		foreach ( $expressions as $expression ) {
			$inspection   = $this->engine->inspect( $expression );
			$error      ??= $inspection['error'];
			$dependencies = array_values( array_unique( array_merge( $dependencies, $inspection['dependencies'] ) ) );
		}

		if ( str_contains( $source, '%' ) ) {
			foreach ( $this->templates->inspect_plain_dependencies( $source, $all_values, $all_labels ) as $id ) {
				if ( $all_variables->resolve( $id )['found'] ) {
					$calculated = true;
					if ( ! in_array( $id, $dependencies, true ) ) {
						$dependencies[] = $id;
					}
				}
			}
		}
		return array( $calculated, $dependencies, $error );
	}

	/** @param array<string, mixed> $field */
	private function match_choice( array $field, string $value ): string {
		$type = (string) ( $field['type'] ?? '' );
		if ( 'radio-buttons' !== $type && 'dropdown' !== $type ) {
			return $value;
		}
		$value   = Choice_Option_Normalizer::normalize_text( $value );
		$options = is_array( $field['options'] ?? null ) ? $field['options'] : array();
		foreach ( $options as $option ) {
			if ( is_array( $option ) && (string) ( $option['value'] ?? '' ) === $value ) {
				return (string) $option['value'];
			}
		}
		if ( in_array( $value, is_array( $field['omittedOptionValues'] ?? null ) ? $field['omittedOptionValues'] : array(), true ) ) {
			return '';
		}
		foreach ( $options as $option ) {
			if ( is_array( $option ) && (string) ( $option['label'] ?? '' ) === $value ) {
				return (string) ( $option['value'] ?? '' );
			}
		}
		return '';
	}

	/** @param array<string, mixed> $field Field schema. */
	private function formula_capable_field( array $field ): bool {
		return 'password' !== ( $field['inputType'] ?? '' )
			&& in_array( (string) ( $field['type'] ?? '' ), array( 'textfield', 'textarea', 'radio-buttons', 'dropdown' ), true );
	}
}
