<?php
/**
 * Server-authoritative form visibility evaluation.
 *
 * @package PressWOW\Forms\Services\Visibility
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Visibility;

use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Formulas\Field_Default_Resolver;
use PressWOW\Forms\Services\Formulas\Formula_Engine;
use PressWOW\Forms\Services\Formulas\Formula_Variables;

/** Evaluates trusted saved conditions in one deterministic document-order pass. */
final class Visibility_Evaluator {

	public function __construct(
		private Form_Schema_Parser $schema_parser = new Form_Schema_Parser(),
		private Formula_Engine $engine = new Formula_Engine(),
		private Field_Default_Resolver $default_resolver = new Field_Default_Resolver()
	) {}

	/**
	 * @param array<string, mixed> $values         Submitted source values.
	 * @param array<int, string>   $touched_fields Touched calculated keys.
	 */
	public function evaluate_form( int $form_id, array $values = array(), array $touched_fields = array(), ?callable $normalizer = null, bool $use_authored_defaults = true ): Visibility_Result {
		$post   = get_post( $form_id );
		$blocks = $post instanceof \WP_Post ? $this->schema_parser->parse_form_blocks( $form_id ) : array();
		$schema = $post instanceof \WP_Post ? $this->schema_parser->parse_blocks( $blocks ) : array();
		return $this->evaluate_blocks( $blocks, $schema, $values, $touched_fields, $normalizer, $use_authored_defaults );
	}

	/**
	 * @param array<int, array<string, mixed>>    $blocks         Parsed saved blocks.
	 * @param array<string, array<string, mixed>> $schema         Resolved ordered fields.
	 * @param array<string, mixed>                $values         Submitted source values.
	 * @param array<int, string>                  $touched_fields Touched calculated keys.
	 */
	public function evaluate_blocks( array $blocks, array $schema, array $values = array(), array $touched_fields = array(), ?callable $normalizer = null, bool $use_authored_defaults = true ): Visibility_Result {
		$visibility  = new Visibility_Schema( $blocks, $schema );
		$descriptors = array();
		foreach ( $schema as $field ) {
			$descriptors[] = array(
				'key'   => (string) ( $field['key'] ?? '' ),
				'label' => (string) ( $field['label'] ?? '' ),
			);
		}
		$touched = array();
		foreach ( $touched_fields as $k ) {
			if ( is_string( $k ) && ! empty( $schema[ $k ]['calculated'] ) ) {
				$touched[ $k ] = true;
			}
		}

		$by_boundary = array();
		foreach ( $visibility->descriptors() as $condition ) {
			$by_boundary[ (int) $condition['fieldBoundary'] ][] = $condition;
		}

		$condition_values = array();
		$condition_errors = array();
		$field_values     = array();
		$field_labels     = array();
		$field_visibility = array();
		$field_mappings   = array_column( $visibility->fields(), null, 'position' );
		$schema_keys      = array_keys( $schema );
		$field_count      = count( $schema_keys );

		for ( $boundary = 0; $boundary <= $field_count; ++$boundary ) {
			if ( isset( $by_boundary[ $boundary ] ) ) {
				$variables = new Formula_Variables( $descriptors, $field_values, $boundary );
				foreach ( $by_boundary[ $boundary ] as $condition ) {
					$result                  = $this->engine->evaluate_condition( $condition['source'], $variables );
					$id                      = (string) $condition['id'];
					$condition_values[ $id ] = $result->success && true === $result->value
						&& $this->all_conditions_true( (array) ( $condition['ancestorIds'] ?? array() ), $condition_values );
					$condition_errors[ $id ] = $result->success ? null : $result->error;
				}
			}
			if ( $boundary >= $field_count ) {
				continue;
			}

			$key                      = (string) $schema_keys[ $boundary ];
			$field                    = $schema[ $key ];
			$visible                  = $this->all_conditions_true( (array) ( $field_mappings[ $boundary ]['conditionIds'] ?? array() ), $condition_values );
			$field_visibility[ $key ] = $visible;

			if ( ! $visible ) {
				$value = 'multiple-checkboxes' === ( $field['type'] ?? '' ) ? array() : '';
			} elseif ( ! empty( $field['calculated'] ) && ! isset( $touched[ $key ] ) ) {
				$value = $this->default_resolver->calculate_value( $field, $field_values, $field_labels );
				$value = null !== $normalizer ? $normalizer( $value, $field ) : $value;
			} else {
				$source = array_key_exists( $key, $values )
					? $values[ $key ]
					: ( $use_authored_defaults ? $this->default_source( $field ) : ( 'multiple-checkboxes' === ( $field['type'] ?? '' ) ? array() : '' ) );
				$value  = null !== $normalizer ? $normalizer( $source, $field ) : $source;
			}

			$field_values[ $key ] = $value;
			$field_labels[ $key ] = (string) ( $field['label'] ?? $key );
		}

		$page_visibility = array();
		foreach ( $visibility->pages() as $page ) {
			$page_visibility[ (int) $page['index'] ] = $this->all_conditions_true( (array) ( $page['conditionIds'] ?? array() ), $condition_values );
		}
		if ( array() === $page_visibility ) {
			$page_visibility[0] = true;
		}
		return new Visibility_Result( $condition_values, $condition_errors, $field_visibility, $page_visibility, $field_values );
	}

	/**
	 * @param array<int, string>  $ids     Condition IDs.
	 * @param array<string, bool> $results Condition results by runtime ID.
	 */
	private function all_conditions_true( array $ids, array $results ): bool {
		foreach ( $ids as $id ) {
			if ( true !== ( $results[ (string) $id ] ?? false ) ) {
				return false;
			}
		}
		return true;
	}

	/** @param array<string, mixed> $field */
	private function default_source( array $field ): mixed {
		return match ( $field['type'] ?? '' ) {
			'single-checkbox'     => ! empty( $field['defaultChecked'] ) ? (string) ( $field['value'] ?? 'yes' ) : '',
			'multiple-checkboxes' => array_values( array_map( static fn( array $o ): string => (string) ( $o['value'] ?? '' ), array_filter( (array) ( $field['options'] ?? array() ), static fn( mixed $o ): bool => is_array( $o ) && ! empty( $o['defaultChecked'] ) ) ) ),
			default               => $field['defaultValue'] ?? '',
		};
	}
}
