<?php
/**
 * Evaluates server-compiled validation records.
 *
 * @package PressWOW\Forms\Services\Validation
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Validation;

use PressWOW\Forms\Services\Formulas\Formula_Engine;
use PressWOW\Forms\Services\Formulas\Formula_Variables;

final class Field_Validation {

	private const FORMAT_TYPES = array( 'email_format', 'phone_format', 'url_format', 'integer_format', 'date_format', 'time_format', 'decimal_format', 'currency_format' );
	private const RESERVED     = array( 'value', 'empty', 'parsevalid' );

	private const SERVER_ONLY_PREDICATES = array(
		'wordpress_username_available' => '=isWordPressUsernameAvailable(%value%)',
		'wordpress_email_available'    => '=isWordPressEmailAvailable(%value%)',
	);

	public function __construct( private Formula_Engine $engine = new Formula_Engine() ) {}

	/**
	 * @param array<int, mixed>    $records            Compiled records.
	 * @param array<string, mixed> $normalized_context Dependency values keyed by stable field key.
	 * @param array<string, mixed> $formula_context    Timezone and server timestamp.
	 * @return array<int, string>
	 */
	public function validate( array $records, Validation_Value $value, array $normalized_context = array(), array $formula_context = array() ): array {
		$selected = $records;
		if ( $value->empty ) {
			$selected = array_values( array_filter( $records, fn( mixed $record ): bool => ! $this->valid_record( $record ) || 'required' === $record['type'] ) );
		} elseif ( ! $value->parse_valid ) {
			$selected = array_values( array_filter( $records, fn( mixed $record ): bool => ! $this->valid_record( $record ) || in_array( $record['type'], self::FORMAT_TYPES, true ) ) );
			if ( array() === $selected ) {
				return array( $this->generic_message() );
			}
		}
		if ( ! $value->empty && $value->parse_valid ) {
			$format_messages = array();
			foreach ( $records as $record ) {
				if ( $this->valid_record( $record ) && in_array( $record['type'], self::FORMAT_TYPES, true ) ) {
					$message = $this->evaluate_record( $record, $value, $normalized_context, $formula_context );
					if ( null !== $message ) {
						$format_messages[] = $message;
					}
				}
			}
			if ( array() !== $format_messages ) {
				return array_slice( $format_messages, 0, 20 );
			}
		}

		$messages = array();
		foreach ( $selected as $record ) {
			$message = $this->evaluate_record( $record, $value, $normalized_context, $formula_context );
			if ( null !== $message ) {
				$messages[] = $message;
			}
		}
		return array_slice( $messages, 0, 20 );
	}

	/**
	 * @param array<string, mixed> $context         Normalized dependency context.
	 * @param array<string, mixed> $formula_context Formula clock context.
	 */
	private function evaluate_record( mixed $record, Validation_Value $value, array $context, array $formula_context ): ?string {
		if ( ! $this->valid_record( $record ) ) {
			return $this->generic_message();
		}
		$server_only  = true === ( $record['serverOnly'] ?? false );
		$capabilities = $server_only ? Formula_Engine::SERVER_VALIDATION_CAPABILITIES : Formula_Engine::VALIDATION_CAPABILITIES;
		$inspection   = $this->engine->inspect( substr( $record['predicate'], 1 ), $capabilities );
		if ( null !== $inspection['error'] ) {
			return $this->generic_message();
		}
		$external = array_values(
			array_filter(
				$inspection['dependencies'],
				static fn( string $dependency ): bool => ! in_array( Formula_Variables::fold_identifier( $dependency ), self::RESERVED, true )
			)
		);
		$expected = array_map( array( Validation_Rule_Compiler::class, 'dependency_alias' ), $record['dependencies'] );
		if ( $external !== $expected ) {
			return $this->generic_message();
		}

		$values = array(
			'value'      => $value->normalized,
			'empty'      => $value->empty,
			'parseValid' => $value->parse_valid,
		);
		foreach ( $record['dependencies'] as $dependency ) {
			if ( ! array_key_exists( $dependency, $context ) ) {
				return $this->generic_message();
			}
			$values[ Validation_Rule_Compiler::dependency_alias( $dependency ) ] = $context[ $dependency ];
		}
		$resolver = Formula_Variables::from_values( $values );
		$result   = $this->engine->evaluate_condition( $record['predicate'], $resolver, $formula_context, $capabilities );
		return $result->success && true === $result->value ? null : $record['message'];
	}

	private function valid_record( mixed $record ): bool {
		if ( ! is_array( $record ) ) {
			return false;
		}
		$server_only   = true === ( $record['serverOnly'] ?? false );
		$expected_keys = $server_only
			? array( 'id', 'type', 'predicate', 'message', 'dependencies', 'serverOnly' )
			: array( 'id', 'type', 'predicate', 'message', 'dependencies' );
		if ( array_keys( $record ) !== $expected_keys ) {
			return false;
		}
		if ( ! is_string( $record['id'] ) || ! is_string( $record['type'] ) || 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/', $record['type'] ) || ! is_string( $record['predicate'] ) || ! str_starts_with( $record['predicate'], '=' ) || ! is_string( $record['message'] ) || ! is_array( $record['dependencies'] ) || ! array_is_list( $record['dependencies'] ) ) {
			return false;
		}
		foreach ( $record['dependencies'] as $dependency ) {
			if ( ! is_string( $dependency ) || '' === $dependency ) {
				return false;
			}
		}
		if ( count( $record['dependencies'] ) !== count( array_unique( $record['dependencies'] ) ) ) {
			return false;
		}
		$server_predicate = self::SERVER_ONLY_PREDICATES[ $record['type'] ] ?? null;
		return $server_only
			? $server_predicate === $record['predicate'] && array() === $record['dependencies']
			: null === $server_predicate;
	}

	private function generic_message(): string {
		return __( 'This validation rule is invalid.', 'presswow-forms' );
	}
}
