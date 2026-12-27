<?php
/**
 * Server-only semantic validation rule compiler.
 *
 * @package PressWOW\Forms\Services\Validation
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Validation;

use PressWOW\Forms\Services\Formulas\Formula_Engine;
use PressWOW\Forms\Services\Formulas\Formula_Variables;
use Throwable;

final class Validation_Rule_Compiler {

	private const RESERVED = array( 'value', 'empty', 'parsevalid' );

	public function __construct(
		private Validation_Rule_Registry $registry,
		private Validation_Rule_Schema $schema,
		private Formula_Engine $engine = new Formula_Engine()
	) {}

	/**
	 * Build the formula-safe variable alias for a stable dependency field key.
	 */
	public static function dependency_alias( string $key ): string {
		return 'pwdep_' . bin2hex( $key );
	}

	/**
	 * @param array<string, mixed> $field Field descriptor.
	 * @return array<int, array<string, mixed>>
	 */
	public function normalize( array $field ): array {
		return $this->schema->normalize( $field );
	}

	/**
	 * @param array<string, mixed>             $field       Current field descriptor.
	 * @param array<int, array<string, mixed>> $descriptors All fields in document order.
	 * @return array<int, array<string, mixed>>
	 */
	public function compile( array $field, array $descriptors ): array {
		$rules = $this->schema->normalize( $field );
		$pairs = $this->bound_pairs( $rules );
		return array_map(
			fn( array $rule ): array => $this->compile_rule( $rule, $field, $descriptors, $pairs ),
			$rules
		);
	}

	/**
	 * @param array<string, mixed>                              $rule        Normalized semantic rule.
	 * @param array<string, mixed>                              $field       Current field.
	 * @param array<int, array<string, mixed>>                  $descriptors Ordered form fields.
	 * @param array<string, array<string, array<string, mixed>>> $pairs       Date/time bound pairs.
	 * @return array<string, mixed>
	 */
	private function compile_rule( array $rule, array $field, array $descriptors, array $pairs ): array {
		$id      = is_string( $rule['id'] ?? null ) ? $rule['id'] : '';
		$type    = is_string( $rule['type'] ?? null ) ? $rule['type'] : '';
		$invalid = fn(): array => $this->invalid_record( $id, $type );
		if ( true === ( $rule['invalid'] ?? false ) ) {
			return $invalid();
		}

		$definition = $this->registry->get( $type );
		$compiler   = is_string( $rule['compiler'] ?? null ) ? sanitize_key( $rule['compiler'] ) : '';
		if ( null === $definition || '' === $compiler || sanitize_key( (string) $definition['compiler'] ) !== $compiler ) {
			return $invalid();
		}

		try {
			$compiled = $this->predicate( $compiler, $rule, $field, $descriptors, $pairs );
			if ( null === $compiled ) {
				return $invalid();
			}
			$server_only  = $this->server_only_record( $type, $compiled['predicate'] );
			$capabilities = $server_only ? Formula_Engine::SERVER_VALIDATION_CAPABILITIES : Formula_Engine::VALIDATION_CAPABILITIES;
			$inspection   = $this->engine->inspect( substr( $compiled['predicate'], 1 ), $capabilities );
			if ( null !== $inspection['error'] ) {
				return $invalid();
			}
			$external = $this->external_dependencies( $inspection['dependencies'] );
			if ( array_map( array( self::class, 'dependency_alias' ), $compiled['dependencies'] ) !== $external ) {
				return $invalid();
			}
			$record = array(
				'id'           => $id,
				'type'         => $type,
				'predicate'    => $compiled['predicate'],
				'message'      => $this->message( $rule, $definition ),
				'dependencies' => $compiled['dependencies'],
			);
			if ( $server_only ) {
				$record['serverOnly'] = true;
			}
			return $record;
		} catch ( Throwable ) {
			return $invalid();
		}
	}

	/**
	 * @param array<string, mixed>                              $rule        Normalized semantic rule.
	 * @param array<string, mixed>                              $field       Current field.
	 * @param array<int, array<string, mixed>>                  $descriptors Ordered form fields.
	 * @param array<string, array<string, array<string, mixed>>> $pairs       Date/time bound pairs.
	 * @return array{predicate: string, dependencies: array<int, string>}|null
	 */
	private function predicate( string $compiler, array $rule, array $field, array $descriptors, array $pairs ): ?array {
		$parameters = is_array( $rule['parameters'] ?? null ) ? $rule['parameters'] : array();
		$simple     = match ( $compiler ) {
			'required'         => '=!%empty%',
			'minimum_length'   => '=length(%value%) >= ' . (string) ( $parameters['length'] ?? '' ),
			'maximum_length'   => '=length(%value%) <= ' . (string) ( $parameters['length'] ?? '' ),
			'minimum_value'    => '=%value% >= ' . $this->literal( (string) ( $parameters['value'] ?? '' ) ),
			'maximum_value'    => '=%value% <= ' . $this->literal( (string) ( $parameters['value'] ?? '' ) ),
			'email_format'     => '=%parseValid% && isEmail(%value%)',
			'wordpress_username_format'    => '=isWordPressUsername(%value%)',
			'wordpress_username_available' => '=isWordPressUsernameAvailable(%value%)',
			'wordpress_email_available'    => '=isWordPressEmailAvailable(%value%)',
			'phone_format'     => '=%parseValid% && isPhone(%value%)',
			'url_format'       => '=%parseValid% && isUrl(%value%)',
			'integer_format', 'date_format', 'time_format', 'decimal_format', 'currency_format' => '=%parseValid%',
			default            => null,
		};
		if ( null !== $simple ) {
			return array(
				'predicate'    => $simple,
				'dependencies' => array(),
			);
		}
		if ( 'equals_field' === $compiler ) {
			return $this->equals_predicate( $parameters, $field, $descriptors );
		}
		if ( 'custom_formula' === $compiler ) {
			return $this->custom_predicate( $parameters, $field, $descriptors );
		}
		if ( in_array( $compiler, array( 'minimum_date', 'maximum_date', 'minimum_time', 'maximum_time' ), true ) ) {
			return $this->bound_predicate( $compiler, $parameters, $pairs, $field, $descriptors );
		}
		return null;
	}

	/**
	 * @param array<string, mixed>             $parameters  Sanitized parameters.
	 * @param array<string, mixed>             $field       Current field.
	 * @param array<int, array<string, mixed>> $descriptors Ordered form fields.
	 * @return array{predicate: string, dependencies: array<int, string>}|null
	 */
	private function equals_predicate( array $parameters, array $field, array $descriptors ): ?array {
		$target_key        = is_string( $parameters['fieldKey'] ?? null ) ? $parameters['fieldKey'] : '';
		$current_key       = (string) ( $field['key'] ?? '' );
		$current_page      = (int) ( $field['page'] ?? 0 );
		$target_descriptor = null;
		foreach ( $descriptors as $descriptor ) {
			if ( ( $descriptor['key'] ?? null ) === $target_key ) {
				$target_descriptor = $descriptor;
				break;
			}
		}
		if ( null === $target_descriptor || $target_key === $current_key || (int) ( $target_descriptor['page'] ?? 0 ) > $current_page ) {
			return null;
		}
		return array(
			'predicate'    => '=equals(%value%, %' . self::dependency_alias( $target_key ) . '%, ' . ( ! empty( $parameters['caseInsensitive'] ) ? 'true' : 'false' ) . ')',
			'dependencies' => array( $target_key ),
		);
	}

	/**
	 * @param array<string, mixed>             $parameters  Sanitized parameters.
	 * @param array<string, mixed>             $field       Current field.
	 * @param array<int, array<string, mixed>> $descriptors Ordered form fields.
	 * @return array{predicate: string, dependencies: array<int, string>}|null
	 */
	private function custom_predicate( array $parameters, array $field, array $descriptors ): ?array {
		$source = is_string( $parameters['formula'] ?? null ) ? $parameters['formula'] : '';
		if ( ! str_starts_with( $source, '=' ) ) {
			return null;
		}
		$inspection = $this->engine->inspect( substr( $source, 1 ), Formula_Engine::VALIDATION_CAPABILITIES );
		if ( null !== $inspection['error'] ) {
			return null;
		}
		$position = (int) ( $field['position'] ?? array_search( $field, $descriptors, true ) );
		$resolver = new Formula_Variables( $descriptors, array(), $position );
		$keys     = array();
		$replace  = array();
		foreach ( $inspection['dependencies'] as $identifier ) {
			$folded = Formula_Variables::fold_identifier( $identifier );
			if ( in_array( $folded, self::RESERVED, true ) ) {
				$replace[ $identifier ] = 'parsevalid' === $folded ? 'parseValid' : $folded;
				continue;
			}
			$resolved  = $resolver->resolve( $identifier );
			$alias_key = $this->resolve_reserved_dependency_alias( $identifier, $descriptors, $position );
			if ( $resolved['found'] && is_string( $resolved['key'] ) ) {
				$key = $resolved['key'];
				if ( null !== $alias_key && $alias_key !== $key ) {
					return null;
				}
			} elseif ( null !== $alias_key ) {
				$key = $alias_key;
			} else {
				return null;
			}
			$replace[ $identifier ] = self::dependency_alias( $key );
			if ( ! in_array( $key, $keys, true ) ) {
				$keys[] = $key;
			}
		}
		$canonical = $this->rewrite_variables( $source, $replace );
		return null !== $canonical ? array(
			'predicate'    => $canonical,
			'dependencies' => $keys,
		) : null;
	}

	/**
	 * Resolve an explicit formula-safe alias to one preceding reserved-name field key.
	 *
	 * @param array<int, array<string, mixed>> $descriptors Ordered form fields.
	 */
	private function resolve_reserved_dependency_alias( string $identifier, array $descriptors, int $before_position ): ?string {
		if ( 1 !== preg_match( '/^pwdep_(?:[0-9a-f]{2})+$/', $identifier ) ) {
			return null;
		}
		$decoded = hex2bin( substr( $identifier, 6 ) );
		if ( false === $decoded || ! in_array( $decoded, self::RESERVED, true ) ) {
			return null;
		}
		$matches = array();
		foreach ( $descriptors as $index => $descriptor ) {
			$key = is_string( $descriptor['key'] ?? null ) ? $descriptor['key'] : '';
			if ( $decoded === $key ) {
				$matches[] = array(
					'index' => $index,
					'key'   => $key,
				);
			}
		}
		return 1 === count( $matches ) && $matches[0]['index'] < $before_position ? $matches[0]['key'] : null;
	}

	/**
	 * Rewrite only formula variable tokens, preserving quoted source byte-for-byte.
	 *
	 * @param array<string, string> $replacements Identifier-to-alias map.
	 */
	private function rewrite_variables( string $source, array $replacements ): ?string {
		$output = '';
		$length = strlen( $source );
		for ( $cursor = 0; $cursor < $length; ++$cursor ) {
			$character = $source[ $cursor ];
			if ( '"' === $character || "'" === $character ) {
				$quote = $character;
				$start = $cursor;
				for ( $scan = $cursor + 1; $scan < $length; ++$scan ) {
					if ( '\\' === $source[ $scan ] ) {
						++$scan;
						continue;
					}
					if ( $quote === $source[ $scan ] ) {
						break;
					}
				}
				if ( $scan >= $length ) {
					return null;
				}
				$output .= substr( $source, $start, $scan - $start + 1 );
				$cursor  = $scan;
				continue;
			}
			if ( '%' !== $character ) {
				$output .= $character;
				continue;
			}
			$end = strpos( $source, '%', $cursor + 1 );
			if ( false === $end ) {
				return null;
			}
			$identifier = Formula_Variables::trim_identifier( substr( $source, $cursor + 1, $end - $cursor - 1 ) );
			$output    .= '%' . ( $replacements[ $identifier ] ?? $identifier ) . '%';
			$cursor     = $end;
		}
		return $output;
	}

	/**
	 * @param array<string, mixed>                              $parameters  Sanitized parameters.
	 * @param array<string, array<string, array<string, mixed>>> $pairs       Date/time bound pairs.
	 * @param array<string, mixed>                              $field       Current field.
	 * @param array<int, array<string, mixed>>                  $descriptors Ordered form fields.
	 * @return array{predicate: string, dependencies: array<int, string>}|null
	 */
	private function bound_predicate( string $compiler, array $parameters, array $pairs, array $field, array $descriptors ): ?array {
		$is_date = str_ends_with( $compiler, '_date' );
		$kind    = $is_date ? 'date' : 'time';
		$bound   = $this->bound_expression( $parameters, $field, $descriptors );
		if ( null === $bound ) {
			return null;
		}
		$minimum = str_starts_with( $compiler, 'minimum_' );
		$pair    = $pairs[ $kind ] ?? array();
		if ( isset( $pair['minimum'], $pair['maximum'] ) ) {
			$min = $this->bound_expression( $pair['minimum'], $field, $descriptors );
			$max = $this->bound_expression( $pair['maximum'], $field, $descriptors );
			if ( null === $min || null === $max ) {
				return null;
			}
			$compare = $is_date ? 'compareDates' : 'compareTimes';
			$valid   = $is_date ? 'isDate' : 'isTime';
			if ( $is_date ) {
				$dependencies = array_values( array_unique( array_merge( $min['dependencies'], $max['dependencies'] ) ) );
				$owned        = $minimum ? $min['expression'] : $max['expression'];
				$operator     = $minimum ? '>=' : '<=';
				$predicate    = sprintf( '=%1$s(%2$s) && %1$s(%3$s) && %4$s(%2$s, %3$s) <= 0 && %4$s(%%value%%, %5$s) %6$s 0', $valid, $min['expression'], $max['expression'], $compare, $owned, $operator );
			} else {
				$own          = $minimum ? $min : $max;
				$counterpart  = $minimum ? $max : $min;
				$dependencies = array_values( array_unique( array_merge( $own['dependencies'], $counterpart['dependencies'] ) ) );
				$range        = sprintf( '((%1$s(%2$s, %3$s) <= 0 && %1$s(%%value%%, %2$s) >= 0 && %1$s(%%value%%, %3$s) <= 0) || (%1$s(%2$s, %3$s) > 0 && (%1$s(%%value%%, %2$s) >= 0 || %1$s(%%value%%, %3$s) <= 0)))', $compare, $min['expression'], $max['expression'] );
				$owned        = $own['expression'];
				$other        = $counterpart['expression'];
				$operator     = $minimum ? '>=' : '<=';
				$paired       = sprintf( '((%1$s(%2$s, %3$s) <= 0 && %1$s(%%value%%, %4$s) %5$s 0) || (%1$s(%2$s, %3$s) > 0 && %6$s))', $compare, $min['expression'], $max['expression'], $owned, $operator, $range );
				$predicate    = sprintf( '=%1$s(%2$s) && ((!%1$s(%3$s) && %4$s(%%value%%, %2$s) %5$s 0) || (%1$s(%3$s) && %6$s))', $valid, $owned, $other, $compare, $operator, $paired );
			}
		} else {
			$dependencies = $bound['dependencies'];
			$compare      = $is_date ? 'compareDates' : 'compareTimes';
			$valid        = $is_date ? 'isDate' : 'isTime';
			$operator     = $minimum ? '>=' : '<=';
			$predicate    = sprintf( '=%1$s(%2$s) && %3$s(%%value%%, %2$s) %4$s 0', $valid, $bound['expression'], $compare, $operator );
		}
		$inspection = $this->engine->inspect( substr( $predicate, 1 ), Formula_Engine::VALIDATION_CAPABILITIES );
		return null === $inspection['error'] && array_map( array( self::class, 'dependency_alias' ), $dependencies ) === $this->external_dependencies( $inspection['dependencies'] )
			? array(
				'predicate'    => $predicate,
				'dependencies' => $dependencies,
			)
			: null;
	}

	/**
	 * @param array<string, mixed>             $parameters  Sanitized parameters.
	 * @param array<string, mixed>             $field       Current field.
	 * @param array<int, array<string, mixed>> $descriptors Ordered form fields.
	 * @return array{expression: string, dependencies: array<int, string>}|null
	 */
	private function bound_expression( array $parameters, array $field, array $descriptors ): ?array {
		if ( 'formula' === ( $parameters['mode'] ?? 'fixed' ) ) {
			$formula  = is_string( $parameters['formula'] ?? null ) ? $parameters['formula'] : '';
			$compiled = $this->custom_predicate( array( 'formula' => $formula ), $field, $descriptors );
			return null === $compiled
				? null
				: array(
					'expression'   => '(' . substr( $compiled['predicate'], 1 ) . ')',
					'dependencies' => $compiled['dependencies'],
				);
		}
		return is_string( $parameters['value'] ?? null )
			? array(
				'expression'   => $this->literal( $parameters['value'] ),
				'dependencies' => array(),
			)
			: null;
	}

	/**
	 * @param array<int, array<string, mixed>> $rules Normalized rules.
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	private function bound_pairs( array $rules ): array {
		$pairs = array();
		foreach ( $rules as $rule ) {
			if ( true === ( $rule['invalid'] ?? false ) ) {
				continue;
			}
			$type = (string) ( $rule['type'] ?? '' );
			if ( preg_match( '/^(minimum|maximum)_(date|time)$/', $type, $matches ) ) {
				$pairs[ $matches[2] ][ $matches[1] ] = is_array( $rule['parameters'] ?? null ) ? $rule['parameters'] : array();
			}
		}
		return $pairs;
	}

	/**
	 * @param array<int, string> $dependencies Inspected dependencies.
	 * @return array<int, string>
	 */
	private function external_dependencies( array $dependencies ): array {
		$result = array();
		foreach ( $dependencies as $dependency ) {
			if ( in_array( Formula_Variables::fold_identifier( $dependency ), self::RESERVED, true ) ) {
				continue;
			}
			if ( ! in_array( $dependency, $result, true ) ) {
				$result[] = $dependency;
			}
		}
		return $result;
	}

	/**
	 * @param array<string, mixed> $rule       Normalized rule.
	 * @param array<string, mixed> $definition Frozen definition.
	 */
	private function message( array $rule, array $definition ): string {
		if ( 'custom' === ( $rule['messageMode'] ?? 'default' ) && '' !== (string) ( $rule['message'] ?? '' ) ) {
			return Validation_Rule_Registry::sanitize_message( (string) $rule['message'] );
		}
		try {
			$message = ( $definition['defaultMessage'] )();
		} catch ( \Throwable ) {
			return $this->generic_message();
		}
		return is_string( $message ) && '' !== $message ? Validation_Rule_Registry::sanitize_message( $message ) : $this->generic_message();
	}

	private function literal( string $value ): string {
		return '"' . str_replace( array( '\\', '"' ), array( '\\\\', '\\"' ), $value ) . '"';
	}

	private function server_only_record( string $type, string $predicate ): bool {
		return match ( $type ) {
			'wordpress_username_available' => '=isWordPressUsernameAvailable(%value%)' === $predicate,
			'wordpress_email_available'    => '=isWordPressEmailAvailable(%value%)' === $predicate,
			default                        => false,
		};
	}

	/** @return array{id: string, type: string, predicate: string, message: string, dependencies: array<int, string>} */
	private function invalid_record( string $id, string $type ): array {
		return array(
			'id'           => $id,
			'type'         => $type,
			'predicate'    => '=false',
			'message'      => $this->generic_message(),
			'dependencies' => array(),
		);
	}

	private function generic_message(): string {
		return __( 'This validation rule is invalid.', 'presswow-forms' );
	}
}
