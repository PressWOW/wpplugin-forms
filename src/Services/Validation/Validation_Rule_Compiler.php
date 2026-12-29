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
use PressWOW\Forms\Services\Formulas\Template_Resolver;
use Throwable;

final class Validation_Rule_Compiler {

	public const RESERVED               = array( 'value', 'empty', 'parsevalid' );
	public const SERVER_ONLY_PREDICATES = array(
		'wordpress_username_available' => '=isWordPressUsernameAvailable(%value%)',
		'wordpress_email_available'    => '=isWordPressEmailAvailable(%value%)',
	);

	public function __construct(
		private Validation_Rule_Registry $registry,
		private Validation_Rule_Schema $schema,
		private Formula_Engine $engine = new Formula_Engine()
	) {}

	/** Build the formula-safe variable alias for a stable dependency field key. */
	public static function dependency_alias( string $key ): string {
		return 'pwdep_' . bin2hex( $key );
	}

	/** Whether a compiled rule type and predicate require server-only capabilities. */
	public static function is_server_only( string $type, string $predicate ): bool {
		return ( self::SERVER_ONLY_PREDICATES[ $type ] ?? null ) === $predicate;
	}

	/**
	 * @param array<int, string> $dependencies Inspected dependencies.
	 * @return array<int, string>
	 */
	public static function external_dependencies( array $dependencies ): array {
		$result = array();
		foreach ( $dependencies as $dependency ) {
			if ( ! in_array( Formula_Variables::fold_identifier( $dependency ), self::RESERVED, true ) && ! in_array( $dependency, $result, true ) ) {
				$result[] = $dependency;
			}
		}
		return $result;
	}

	/** Shared fallback error message for invalid or malformed rules. */
	public static function generic_message(): string {
		return __( 'This validation rule is invalid.', 'presswow-forms' );
	}

	/**
	 * @param array<string, mixed> $field Field descriptor.
	 * @return array<int, array<string, mixed>>
	 */
	public function normalize( array $field ): array {
		return $this->schema->normalize( $field );
	}

	/**
	 * @param array<string, mixed>                  $field            Current field descriptor.
	 * @param array<int, array<string, mixed>>      $descriptors      All fields in document order.
	 * @param array<int, array<string, mixed>>|null $normalized_rules Pre-normalized rules.
	 * @return array<int, array<string, mixed>>
	 */
	public function compile( array $field, array $descriptors, ?array $normalized_rules = null ): array {
		$rules = $normalized_rules ?? $this->schema->normalize( $field );
		$pairs = array();
		foreach ( $rules as $rule ) {
			if ( true !== ( $rule['invalid'] ?? false ) && 1 === preg_match( '/^(minimum|maximum)_(date|time)$/', (string) ( $rule['type'] ?? '' ), $m ) ) {
				$pairs[ $m[2] ][ $m[1] ] = is_array( $rule['parameters'] ?? null ) ? $rule['parameters'] : array();
			}
		}
		$records = array();
		foreach ( $rules as $rule ) {
			$records[] = $this->compile_rule( $rule, $field, $descriptors, $pairs );
		}
		return $records;
	}

	/**
	 * @param array<string, mixed>                               $rule        Normalized semantic rule.
	 * @param array<string, mixed>                               $field       Current field.
	 * @param array<int, array<string, mixed>>                   $descriptors Ordered form fields.
	 * @param array<string, array<string, array<string, mixed>>> $pairs       Date/time bound pairs.
	 * @return array<string, mixed>
	 */
	private function compile_rule( array $rule, array $field, array $descriptors, array $pairs ): array {
		$id      = is_string( $rule['id'] ?? null ) ? $rule['id'] : '';
		$type    = is_string( $rule['type'] ?? null ) ? $rule['type'] : '';
		$invalid = array(
			'id'           => $id,
			'type'         => $type,
			'predicate'    => '=false',
			'message'      => self::generic_message(),
			'dependencies' => array(),
		);
		if ( true === ( $rule['invalid'] ?? false ) ) {
			return $invalid;
		}
		$definition = $this->registry->get( $type );
		$compiler   = is_string( $rule['compiler'] ?? null ) ? sanitize_key( $rule['compiler'] ) : '';
		if ( null === $definition || '' === $compiler || sanitize_key( (string) $definition['compiler'] ) !== $compiler ) {
			return $invalid;
		}

		try {
			$compiled = $this->predicate( $compiler, $rule, $field, $descriptors, $pairs );
			if ( null === $compiled ) {
				return $invalid;
			}
			list( $predicate, $deps ) = $compiled;
			$server_only              = self::is_server_only( $type, $predicate );
			$capabilities             = $server_only ? Formula_Engine::SERVER_VALIDATION_CAPABILITIES : Formula_Engine::VALIDATION_CAPABILITIES;
			$inspection               = $this->engine->inspect( substr( $predicate, 1 ), $capabilities );
			if ( null !== $inspection['error'] || array_map( array( self::class, 'dependency_alias' ), $deps ) !== self::external_dependencies( $inspection['dependencies'] ) ) {
				return $invalid;
			}
			if ( 'custom' === ( $rule['messageMode'] ?? 'default' ) && '' !== (string) ( $rule['message'] ?? '' ) ) {
				$msg = Validation_Rule_Registry::sanitize_message( (string) $rule['message'] );
			} else {
				try {
					$raw = ( $definition['defaultMessage'] )();
					$msg = is_string( $raw ) && '' !== $raw ? Validation_Rule_Registry::sanitize_message( $raw ) : self::generic_message();
				} catch ( Throwable ) {
					$msg = self::generic_message();
				}
			}
			$record = array(
				'id'           => $id,
				'type'         => $type,
				'predicate'    => $predicate,
				'message'      => $msg,
				'dependencies' => $deps,
			);
			if ( $server_only ) {
				$record['serverOnly'] = true;
			}
			return $record;
		} catch ( Throwable ) {
			return $invalid;
		}
	}

	/**
	 * @param array<string, mixed>                               $rule        Normalized semantic rule.
	 * @param array<string, mixed>                               $field       Current field.
	 * @param array<int, array<string, mixed>>                   $descriptors Ordered form fields.
	 * @param array<string, array<string, array<string, mixed>>> $pairs       Date/time bound pairs.
	 * @return array{0: string, 1: array<int, string>}|null
	 */
	private function predicate( string $compiler, array $rule, array $field, array $descriptors, array $pairs ): ?array {
		$params = is_array( $rule['parameters'] ?? null ) ? $rule['parameters'] : array();
		$simple = match ( $compiler ) {
			'required'                     => '=!%empty%',
			'minimum_length'               => '=length(%value%) >= ' . (string) ( $params['length'] ?? '' ),
			'maximum_length'               => '=length(%value%) <= ' . (string) ( $params['length'] ?? '' ),
			'minimum_value'                => '=%value% >= ' . $this->literal( (string) ( $params['value'] ?? '' ) ),
			'maximum_value'                => '=%value% <= ' . $this->literal( (string) ( $params['value'] ?? '' ) ),
			'email_format'                 => '=%parseValid% && isEmail(%value%)',
			'wordpress_username_format'    => '=isWordPressUsername(%value%)',
			'wordpress_username_available' => self::SERVER_ONLY_PREDICATES['wordpress_username_available'],
			'wordpress_email_available'    => self::SERVER_ONLY_PREDICATES['wordpress_email_available'],
			'phone_format'                 => '=%parseValid% && isPhone(%value%)',
			'url_format'                   => '=%parseValid% && isUrl(%value%)',
			'integer_format', 'date_format', 'time_format', 'decimal_format', 'currency_format' => '=%parseValid%',
			default                        => null,
		};
		if ( null !== $simple ) {
			return array( $simple, array() );
		}
		if ( 'equals_field' === $compiler ) {
			$target = is_string( $params['fieldKey'] ?? null ) ? $params['fieldKey'] : '';
			if ( '' === $target || (string) ( $field['key'] ?? '' ) === $target ) {
				return null;
			}
			$page = (int) ( $field['page'] ?? 0 );
			foreach ( $descriptors as $d ) {
				if ( ( $d['key'] ?? null ) === $target ) {
					return (int) ( $d['page'] ?? 0 ) > $page ? null : array( '=equals(%value%, %' . self::dependency_alias( $target ) . '%, ' . ( ! empty( $params['caseInsensitive'] ) ? 'true' : 'false' ) . ')', array( $target ) );
				}
			}
			return null;
		}
		return 'custom_formula' === $compiler
			? $this->custom_predicate( $params, $field, $descriptors )
			: ( in_array( $compiler, array( 'minimum_date', 'maximum_date', 'minimum_time', 'maximum_time' ), true ) ? $this->bound_predicate( $compiler, $params, $pairs, $field, $descriptors ) : null );
	}

	/**
	 * @param array<string, mixed>             $parameters  Sanitized parameters.
	 * @param array<string, mixed>             $field       Current field.
	 * @param array<int, array<string, mixed>> $descriptors Ordered form fields.
	 * @return array{0: string, 1: array<int, string>}|null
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
		foreach ( $inspection['dependencies'] as $id ) {
			$folded = Formula_Variables::fold_identifier( $id );
			if ( in_array( $folded, self::RESERVED, true ) ) {
				$replace[ $id ] = 'parsevalid' === $folded ? 'parseValid' : $folded;
				continue;
			}
			$resolved  = $resolver->resolve( $id );
			$alias_key = $this->resolve_reserved_alias( $id, $descriptors, $position );
			if ( $resolved['found'] && is_string( $resolved['key'] ) ) {
				if ( null !== $alias_key && $alias_key !== $resolved['key'] ) {
					return null;
				}
				$key = $resolved['key'];
			} elseif ( null !== $alias_key ) {
				$key = $alias_key;
			} else {
				return null;
			}
			$replace[ $id ] = self::dependency_alias( $key );
			if ( ! in_array( $key, $keys, true ) ) {
				$keys[] = $key;
			}
		}
		$canonical = $this->rewrite_variables( $source, $replace );
		return null !== $canonical ? array( $canonical, $keys ) : null;
	}

	/** @param array<int, array<string, mixed>> $descriptors Ordered form fields. */
	private function resolve_reserved_alias( string $identifier, array $descriptors, int $before_position ): ?string {
		if ( 1 !== preg_match( '/^pwdep_(?:[0-9a-f]{2})+$/', $identifier ) ) {
			return null;
		}
		$decoded = hex2bin( substr( $identifier, 6 ) );
		if ( false === $decoded || ! in_array( $decoded, self::RESERVED, true ) ) {
			return null;
		}
		$match = null;
		foreach ( $descriptors as $index => $descriptor ) {
			if ( ( $descriptor['key'] ?? null ) !== $decoded ) {
				continue;
			}
			if ( null !== $match ) {
				return null;
			}
			$match = $index;
		}
		return null !== $match && $match < $before_position ? $decoded : null;
	}

	/** @param array<string, string> $replacements Identifier-to-alias map. */
	private function rewrite_variables( string $source, array $replacements ): ?string {
		if ( array() === $replacements ) {
			return $source;
		}
		$output = '';
		$cursor = 0;
		$length = strlen( $source );
		while ( $cursor < $length ) {
			$span = strcspn( $source, "'\"%", $cursor );
			if ( $span > 0 ) {
				$output .= substr( $source, $cursor, $span );
				$cursor += $span;
				if ( $cursor >= $length ) {
					break;
				}
			}
			if ( '%' !== $source[ $cursor ] ) {
				$end = Template_Resolver::skip_quoted( $source, $cursor, $length );
				if ( $end > $length || $source[ $end - 1 ] !== $source[ $cursor ] ) {
					return null;
				}
				$output .= substr( $source, $cursor, $end - $cursor );
				$cursor  = $end;
				continue;
			}
			$end = strpos( $source, '%', $cursor + 1 );
			if ( false === $end ) {
				return null;
			}
			$id      = Formula_Variables::trim_identifier( substr( $source, $cursor + 1, $end - $cursor - 1 ) );
			$output .= '%' . ( $replacements[ $id ] ?? $id ) . '%';
			$cursor  = $end + 1;
		}
		return $output;
	}

	/**
	 * @param array<string, mixed>                               $parameters  Sanitized parameters.
	 * @param array<string, array<string, array<string, mixed>>> $pairs       Date/time bound pairs.
	 * @param array<string, mixed>                               $field       Current field.
	 * @param array<int, array<string, mixed>>                   $descriptors Ordered form fields.
	 * @return array{0: string, 1: array<int, string>}|null
	 */
	private function bound_predicate( string $compiler, array $parameters, array $pairs, array $field, array $descriptors ): ?array {
		$is_date  = str_ends_with( $compiler, '_date' );
		$minimum  = str_starts_with( $compiler, 'minimum_' );
		$compare  = $is_date ? 'compareDates' : 'compareTimes';
		$valid    = $is_date ? 'isDate' : 'isTime';
		$operator = $minimum ? '>=' : '<=';
		$pair     = $pairs[ $is_date ? 'date' : 'time' ] ?? array();
		$expr     = function ( array $p ) use ( $field, $descriptors ): ?array {
			if ( 'formula' === ( $p['mode'] ?? 'fixed' ) ) {
				$c = $this->custom_predicate( array( 'formula' => is_string( $p['formula'] ?? null ) ? $p['formula'] : '' ), $field, $descriptors );
				return null === $c ? null : array( '(' . substr( $c[0], 1 ) . ')', $c[1] );
			}
			return is_string( $p['value'] ?? null ) ? array( $this->literal( $p['value'] ), array() ) : null;
		};

		if ( isset( $pair['minimum'], $pair['maximum'] ) ) {
			$min = $expr( $pair['minimum'] );
			$max = $expr( $pair['maximum'] );
			if ( null === $min || null === $max ) {
				return null;
			}
			$own   = $minimum ? $min : $max;
			$other = $minimum ? $max : $min;
			$deps  = array_values( array_unique( array_merge( $is_date ? $min[1] : $own[1], $is_date ? $max[1] : $other[1] ) ) );
			if ( $is_date ) {
				return array( sprintf( '=%1$s(%2$s) && %1$s(%3$s) && %4$s(%2$s, %3$s) <= 0 && %4$s(%%value%%, %5$s) %6$s 0', $valid, $min[0], $max[0], $compare, $own[0], $operator ), $deps );
			}
			$range  = sprintf( '((%1$s(%2$s, %3$s) <= 0 && %1$s(%%value%%, %2$s) >= 0 && %1$s(%%value%%, %3$s) <= 0) || (%1$s(%2$s, %3$s) > 0 && (%1$s(%%value%%, %2$s) >= 0 || %1$s(%%value%%, %3$s) <= 0)))', $compare, $min[0], $max[0] );
			$paired = sprintf( '((%1$s(%2$s, %3$s) <= 0 && %1$s(%%value%%, %4$s) %5$s 0) || (%1$s(%2$s, %3$s) > 0 && %6$s))', $compare, $min[0], $max[0], $own[0], $operator, $range );
			return array( sprintf( '=%1$s(%2$s) && ((!%1$s(%3$s) && %4$s(%%value%%, %2$s) %5$s 0) || (%1$s(%3$s) && %6$s))', $valid, $own[0], $other[0], $compare, $operator, $paired ), $deps );
		}

		$bound = $expr( $parameters );
		return null === $bound ? null : array( sprintf( '=%1$s(%2$s) && %3$s(%%value%%, %2$s) %4$s 0', $valid, $bound[0], $compare, $operator ), $bound[1] );
	}

	private function literal( string $value ): string {
		return '"' . str_replace( array( '\\', '"' ), array( '\\\\', '\\"' ), $value ) . '"';
	}
}
