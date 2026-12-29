<?php
/**
 * Evaluates server-compiled validation records.
 *
 * @package PressWOW\Forms\Services\Validation
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Validation;

use PressWOW\Forms\Services\Formulas\Formula_Engine;
use PressWOW\Forms\Services\Formulas\Formula_Source_Validator;
use PressWOW\Forms\Services\Formulas\Formula_Variables;

final class Field_Validation {

	private const VERIFY_CACHE_LIMIT = 512;
	private const BASE_KEYS          = array( 'id', 'type', 'predicate', 'message', 'dependencies' );
	private const SERVER_KEYS        = array( 'id', 'type', 'predicate', 'message', 'dependencies', 'serverOnly' );

	/** @var array<string, array<string, string>|false> */
	private static array $verified_records = array();

	/** @var array<string, bool> */
	private static array $valid_types = array();

	public function __construct( private Formula_Engine $engine = new Formula_Engine() ) {}

	/**
	 * @param array<int, mixed>    $records            Compiled records.
	 * @param array<string, mixed> $normalized_context Dependency values keyed by stable field key.
	 * @param array<string, mixed> $formula_context    Timezone and server timestamp.
	 * @return array<int, string>
	 */
	public function validate( array $records, Validation_Value $value, array $normalized_context = array(), array $formula_context = array() ): array {
		$base_vars = null;
		$primary   = array();
		$secondary = array();
		$matched   = 0;

		foreach ( $records as $record ) {
			$is_valid = $this->valid_record( $record );
			if ( $value->empty ) {
				if ( ! $is_valid ) {
					$primary[] = Validation_Rule_Compiler::generic_message();
				} elseif ( 'required' === $record['type'] ) {
					$msg = $this->evaluate_valid_record( $record, $value, $normalized_context, $formula_context, $base_vars );
					if ( null !== $msg ) {
						$primary[] = $msg;
					}
				}
			} elseif ( $is_valid && in_array( $record['type'], Validation_Rule_Schema::BUILTIN_MANDATORY_TYPES, true ) ) {
				++$matched;
				$msg = $this->evaluate_valid_record( $record, $value, $normalized_context, $formula_context, $base_vars );
				if ( null !== $msg ) {
					$primary[] = $msg;
				}
			} elseif ( ! $value->parse_valid ) {
				if ( ! $is_valid ) {
					++$matched;
					$primary[] = Validation_Rule_Compiler::generic_message();
				}
			} else {
				$secondary[] = array( $record, $is_valid );
			}
		}

		if ( $value->empty || array() !== $primary ) {
			return array_slice( $primary, 0, 20 );
		}
		if ( ! $value->parse_valid ) {
			return 0 === $matched ? array( Validation_Rule_Compiler::generic_message() ) : array();
		}

		$messages = array();
		foreach ( $secondary as [ $record, $is_valid ] ) {
			$msg = $is_valid ? $this->evaluate_valid_record( $record, $value, $normalized_context, $formula_context, $base_vars ) : Validation_Rule_Compiler::generic_message();
			if ( null !== $msg ) {
				$messages[] = $msg;
			}
		}
		return array_slice( $messages, 0, 20 );
	}

	/**
	 * @param array<string, mixed> $record          Validated record.
	 * @param array<string, mixed> $context         Normalized dependency context.
	 * @param array<string, mixed> $formula_context Formula clock context.
	 */
	private function evaluate_valid_record( array $record, Validation_Value $value, array $context, array $formula_context, ?Formula_Variables &$base_vars ): ?string {
		$server_only  = true === ( $record['serverOnly'] ?? false );
		$capabilities = $server_only ? Formula_Engine::SERVER_VALIDATION_CAPABILITIES : Formula_Engine::VALIDATION_CAPABILITIES;
		$aliases      = $this->verified_aliases( $record['predicate'], $record['dependencies'], $server_only, $capabilities );
		if ( false === $aliases ) {
			return Validation_Rule_Compiler::generic_message();
		}

		$base = array(
			'value'      => $value->normalized,
			'empty'      => $value->empty,
			'parseValid' => $value->parse_valid,
		);
		if ( array() === $aliases ) {
			$base_vars ??= Formula_Variables::from_values( $base );
			$variables   = $base_vars;
		} else {
			foreach ( $aliases as $dep => $alias ) {
				if ( ! array_key_exists( $dep, $context ) ) {
					return Validation_Rule_Compiler::generic_message();
				}
				$base[ $alias ] = $context[ $dep ];
			}
			$variables = Formula_Variables::from_values( $base );
		}

		$result = $this->engine->evaluate( substr( $record['predicate'], 1 ), $variables, $formula_context, $capabilities );
		return $result->success && 'boolean' === $result->type && true === $result->value ? null : $record['message'];
	}

	/**
	 * @param array<int, string>  $dependencies Declared dependencies.
	 * @param array<string, bool> $capabilities Engine capabilities.
	 * @return array<string, string>|false
	 */
	private function verified_aliases( string $predicate, array $dependencies, bool $server_only, array $capabilities ): array|false {
		$cache_key = ( $server_only ? "1\0" : "0\0" ) . $predicate . "\0" . implode( "\0", $dependencies );
		if ( array_key_exists( $cache_key, self::$verified_records ) ) {
			return self::$verified_records[ $cache_key ];
		}
		$aliases = false;
		if ( strlen( $predicate ) <= Formula_Source_Validator::EXPRESSION_LENGTH || mb_strlen( $predicate, 'UTF-8' ) <= Formula_Source_Validator::EXPRESSION_LENGTH ) {
			$inspection = $this->engine->inspect( substr( $predicate, 1 ), $capabilities );
			if ( null === $inspection['error'] ) {
				$map = array();
				foreach ( $dependencies as $dep ) {
					$map[ $dep ] = Validation_Rule_Compiler::dependency_alias( $dep );
				}
				if ( Validation_Rule_Compiler::external_dependencies( $inspection['dependencies'] ) === array_values( $map ) ) {
					$aliases = $map;
				}
			}
		}
		if ( count( self::$verified_records ) >= self::VERIFY_CACHE_LIMIT ) {
			unset( self::$verified_records[ array_key_first( self::$verified_records ) ] );
		}
		self::$verified_records[ $cache_key ] = $aliases;
		return $aliases;
	}

	/** @phpstan-assert-if-true array<string, mixed> $record */
	private function valid_record( mixed $record ): bool {
		if ( ! is_array( $record ) ) {
			return false;
		}
		$server_only = true === ( $record['serverOnly'] ?? false );
		if (
			array_keys( $record ) !== ( $server_only ? self::SERVER_KEYS : self::BASE_KEYS )
			|| ! is_string( $record['id'] ) || ! is_string( $record['type'] )
			|| ! is_string( $record['predicate'] ) || ! str_starts_with( $record['predicate'], '=' )
			|| ! is_string( $record['message'] )
			|| ! is_array( $record['dependencies'] ) || ! array_is_list( $record['dependencies'] )
		) {
			return false;
		}
		$type = $record['type'];
		if ( ! isset( self::$valid_types[ $type ] ) ) {
			self::$valid_types[ $type ] = 1 === preg_match( '/^[a-z][a-z0-9_-]*$/', $type );
		}
		if ( ! self::$valid_types[ $type ] ) {
			return false;
		}
		$dep_count = count( $record['dependencies'] );
		if ( $dep_count > 0 ) {
			$seen = array();
			foreach ( $record['dependencies'] as $dep ) {
				if ( ! is_string( $dep ) || '' === $dep || isset( $seen[ $dep ] ) ) {
					return false;
				}
				$seen[ $dep ] = true;
			}
		}
		$server_predicate = Validation_Rule_Compiler::SERVER_ONLY_PREDICATES[ $type ] ?? null;
		return $server_only ? $server_predicate === $record['predicate'] && 0 === $dep_count : null === $server_predicate;
	}
}
