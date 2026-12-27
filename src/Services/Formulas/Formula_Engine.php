<?php
/**
 * Restricted server-side formula parser and evaluator.
 *
 * @package PressWOW\Forms\Services\Formulas
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Formulas;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Evaluates the closed formula grammar without executing authored code.
 *
 * @phpstan-type FormulaString array{type: 'string', value: string, stringIntent: bool, numericScalar: bool}
 * @phpstan-type FormulaNumber array{type: 'number', value: float|int, stringIntent: false, numericScalar: false}
 * @phpstan-type FormulaBoolean array{type: 'boolean', value: bool, stringIntent: false, numericScalar: false}
 * @phpstan-type FormulaScalar FormulaString|FormulaNumber|FormulaBoolean
 * @phpstan-type FormulaValue FormulaScalar|array{type: 'list', value: list<FormulaScalar>, stringIntent: false, numericScalar: false}|array{type: 'invalid', value: null, stringIntent: false, numericScalar: false}
 */
final class Formula_Engine {
	public const VALIDATION_CAPABILITIES        = array( 'temporal' => true );
	public const SERVER_VALIDATION_CAPABILITIES = array(
		'temporal'          => true,
		'server_validation' => true,
	);

	private const TOKEN_LIMIT         = 512;
	private const NESTING_LIMIT       = 32;
	private const ARGUMENT_LIMIT      = 50;
	private const OUTPUT_LENGTH       = 100000;
	private const ROUND_PRECISION_MIN = -12;
	private const ROUND_PRECISION_MAX = 12;
	private const MAX_SAFE_INTEGER    = 9007199254740991;
	private const PARSE_CACHE_LIMIT   = 512;

	/** @var array<int, array{type: string, value: mixed}> */
	private array $tokens = array();

	private int $token_position = 0;

	/** @var array<int, string> */
	private array $parsed_dependencies = array();

	/**
	 * Immutable parse results for this request-scoped engine.
	 *
	 * @var array<string, array{success: bool, ast: array<string, mixed>|null, error: string|null, dependencies: array<int, string>}>
	 */
	private array $parse_cache = array();

	/**
	 * @param Formula_Source_Validator|null $source_validator Exact-source validator.
	 */
	public function __construct( private ?Formula_Source_Validator $source_validator = null ) {
		$this->source_validator ??= new Formula_Source_Validator();
	}

	/**
	 * Evaluate formula source against scalar values or a prepared resolver.
	 *
	 * @param mixed                                  $source    Formula source.
	 * @param array<string, mixed>|Formula_Variables $variables Variables.
	 * @param array<string, mixed>                   $context      Injected timezone and server timestamp.
	 * @param array<string, bool>                    $capabilities Explicit formula capabilities.
	 * @return Formula_Result
	 */
	public function evaluate( mixed $source, array|Formula_Variables $variables = array(), array $context = array(), array $capabilities = array() ): Formula_Result {
		$parsed = $this->parse( $source, $capabilities );
		if ( ! $parsed['success'] ) {
			return Formula_Result::error( $parsed['error'], $parsed['dependencies'] );
		}

		$resolver     = $variables instanceof Formula_Variables ? $variables : Formula_Variables::from_values( $variables );
		$dependencies = array();
		foreach ( $parsed['dependencies'] as $identifier ) {
			$resolved = $resolver->resolve( $identifier );
			$key      = $resolved['found'] && is_string( $resolved['key'] ) ? $resolved['key'] : $identifier;
			if ( ! in_array( $key, $dependencies, true ) ) {
				$dependencies[] = $key;
			}
		}

		try {
			$value = $this->evaluate_node( $parsed['ast'], $resolver, $dependencies, $context );
			if ( 'list' === $value['type'] ) {
				throw new Formula_Exception( 'formula_invalid_result_type' );
			}
			if ( 'invalid' === $value['type'] ) {
				throw new Formula_Exception( 'formula_non_numeric' );
			}
			if ( 'string' === $value['type'] ) {
				$this->checked_string( $value['value'] );
			}
			return Formula_Result::success( $value['value'], $value['type'], $dependencies );
		} catch ( Formula_Exception $exception ) {
			return Formula_Result::error(
				$exception->getMessage(),
				array() !== $dependencies ? $dependencies : $parsed['dependencies']
			);
		} catch ( \Throwable ) {
			return Formula_Result::error(
				'formula_syntax_error',
				array() !== $dependencies ? $dependencies : $parsed['dependencies']
			);
		}
	}

	/**
	 * Evaluate an authored boolean condition.
	 *
	 * Conditions retain the leading equals sign at the persistence boundary so
	 * plain text cannot be mistaken for executable formula source.
	 *
	 * @param mixed                                  $source    Authored condition source.
	 * @param array<string, mixed>|Formula_Variables $variables Variables.
	 * @param array<string, mixed>                   $context      Injected timezone and server timestamp.
	 * @param array<string, bool>                    $capabilities Explicit formula capabilities.
	 * @return Formula_Result
	 */
	public function evaluate_condition( mixed $source, array|Formula_Variables $variables = array(), array $context = array(), array $capabilities = array() ): Formula_Result {
		$validation = $this->source_validator->validate_expression( $source );
		if ( ! $validation->success ) {
			return $validation;
		}
		if ( ! str_starts_with( $validation->value, '=' ) ) {
			return Formula_Result::error( 'formula_syntax_error' );
		}

		$result = $this->evaluate( substr( $validation->value, 1 ), $variables, $context, $capabilities );
		if ( $result->success && 'boolean' !== $result->type ) {
			return Formula_Result::error( 'formula_invalid_result_type', $result->dependencies );
		}
		return $result;
	}

	/**
	 * Inspect syntax and authored dependency order without evaluating.
	 *
	 * @param mixed               $source       Formula source.
	 * @param array<string, bool> $capabilities Explicit formula capabilities.
	 * @return array{dependencies: array<int, string>, error: string|null}
	 */
	public function inspect( mixed $source, array $capabilities = array() ): array {
		$parsed = $this->parse( $source, $capabilities );
		return array(
			'dependencies' => $parsed['dependencies'],
			'error'        => $parsed['error'],
		);
	}

	/**
	 * @param mixed               $source       Formula source.
	 * @param array<string, bool> $capabilities Explicit formula capabilities.
	 * @return array{success: bool, ast: array<string, mixed>|null, error: string|null, dependencies: array<int, string>}
	 */
	private function parse( mixed $source, array $capabilities = array() ): array {
		$cache_key = $this->parse_cache_key( $source, $capabilities );
		if ( null !== $cache_key && array_key_exists( $cache_key, $this->parse_cache ) ) {
			return $this->parse_cache[ $cache_key ];
		}
		$this->parsed_dependencies = array();
		$validation                = $this->source_validator->validate_expression( $source );
		if ( ! $validation->success ) {
			$result = array(
				'success'      => false,
				'ast'          => null,
				'error'        => $validation->error,
				'dependencies' => array(),
			);
			return $this->cache_parse_result( $cache_key, $result );
		}

		try {
			$this->tokens         = $this->tokenize( $validation->value );
			$this->token_position = 0;
			if ( array() === $this->tokens ) {
				throw new Formula_Exception( 'formula_syntax_error' );
			}
			$ast = $this->parse_expression( 0, 0 );
			if ( 'end' !== $this->current()['type'] ) {
				throw new Formula_Exception( 'formula_syntax_error' );
			}
			$this->validate_calls( $ast, $capabilities );
			$result = array(
				'success'      => true,
				'ast'          => $ast,
				'error'        => null,
				'dependencies' => $this->parsed_dependencies,
			);
			return $this->cache_parse_result( $cache_key, $result );
		} catch ( Formula_Exception $exception ) {
			$result = array(
				'success'      => false,
				'ast'          => null,
				'error'        => $exception->getMessage(),
				'dependencies' => $this->parsed_dependencies,
			);
			return $this->cache_parse_result( $cache_key, $result );
		} catch ( \Throwable ) {
			$result = array(
				'success'      => false,
				'ast'          => null,
				'error'        => 'formula_syntax_error',
				'dependencies' => $this->parsed_dependencies,
			);
			return $this->cache_parse_result( $cache_key, $result );
		}
	}

	/**
	 * Key a parse by exact source and the enabled capability set.
	 *
	 * False capabilities are equivalent to omission. Sorting makes caller key
	 * order irrelevant while retaining unknown enabled capabilities as part of
	 * the explicit runtime contract.
	 *
	 * @param mixed               $source       Formula source.
	 * @param array<string, bool> $capabilities Explicit formula capabilities.
	 */
	private function parse_cache_key( mixed $source, array $capabilities ): ?string {
		if ( ! is_string( $source ) ) {
			return null;
		}

		$enabled = array_keys(
			array_filter(
				$capabilities,
				static fn( mixed $value ): bool => true === $value
			)
		);
		sort( $enabled, SORT_STRING );

		$key = '';
		foreach ( $enabled as $capability ) {
			$capability = (string) $capability;
			$key       .= strlen( $capability ) . ':' . $capability;
		}

		return $key . "\0" . $source;
	}

	/**
	 * Store one parse result when the source has a stable cache key.
	 *
	 * @param string|null $cache_key Cache key.
	 * @param array{success: bool, ast: array<string, mixed>|null, error: string|null, dependencies: array<int, string>} $result Parse result.
	 * @return array{success: bool, ast: array<string, mixed>|null, error: string|null, dependencies: array<int, string>}
	 */
	private function cache_parse_result( ?string $cache_key, array $result ): array {
		if ( null !== $cache_key ) {
			if ( count( $this->parse_cache ) >= self::PARSE_CACHE_LIMIT ) {
				$oldest = array_key_first( $this->parse_cache );
				unset( $this->parse_cache[ $oldest ] );
			}
			$this->parse_cache[ $cache_key ] = $result;
		}

		return $result;
	}

	/**
	 * @return array<int, array{type: string, value: mixed}>
	 */
	private function tokenize( string $source ): array {
		$tokens   = array();
		$position = 0;
		$length   = strlen( $source );
		while ( $position < $length ) {
			if ( preg_match( '/\G[\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+/u', $source, $match, 0, $position ) ) {
				$position += strlen( $match[0] );
				continue;
			}

			$character = $source[ $position ];
			if ( '%' === $character ) {
				$end = strpos( $source, '%', $position + 1 );
				if ( false === $end ) {
					throw new Formula_Exception( 'formula_syntax_error' );
				}
				$identifier = Formula_Variables::trim_identifier( substr( $source, $position + 1, $end - $position - 1 ) );
				if ( '' === $identifier ) {
					throw new Formula_Exception( 'formula_syntax_error' );
				}
				if ( ! in_array( $identifier, $this->parsed_dependencies, true ) ) {
					$this->parsed_dependencies[] = $identifier;
				}
				$this->add_token( $tokens, 'variable', $identifier );
				$position = $end + 1;
				continue;
			}

			if ( "'" === $character || '"' === $character ) {
				$quote  = $character;
				$value  = '';
				$closed = false;
				++$position;
				while ( $position < $length ) {
					$current = $source[ $position ];
					if ( $quote === $current ) {
						$closed = true;
						++$position;
						break;
					}
					if ( '\\' === $current ) {
						$escaped = $source[ $position + 1 ] ?? '';
						if ( $quote !== $escaped && '\\' !== $escaped ) {
							throw new Formula_Exception( 'formula_syntax_error' );
						}
						$value    .= $escaped;
						$position += 2;
						continue;
					}
					$value .= $current;
					++$position;
				}
				if ( ! $closed ) {
					throw new Formula_Exception( 'formula_syntax_error' );
				}
				$this->add_token( $tokens, 'string', $value );
				continue;
			}

			if ( preg_match( '/\G(?:\d+(?:\.\d*)?|\.\d+)/u', $source, $match, 0, $position ) ) {
				$this->add_token( $tokens, 'number', $match[0] );
				$position += strlen( $match[0] );
				continue;
			}

			if ( preg_match( '/\G[\p{L}_][\p{L}\p{N}_]*/u', $source, $match, 0, $position ) ) {
				$this->add_token( $tokens, 'identifier', $match[0] );
				$position += strlen( $match[0] );
				continue;
			}

			$pair = substr( $source, $position, 2 );
			if ( in_array( $pair, array( '==', '!=', '<=', '>=', '&&', '||' ), true ) ) {
				$this->add_token( $tokens, 'operator', $pair );
				$position += 2;
				continue;
			}
			if ( str_contains( '+-*/<>!', $character ) ) {
				$this->add_token( $tokens, 'operator', $character );
				++$position;
				continue;
			}
			$punctuation = array(
				'(' => 'leftParen',
				')' => 'rightParen',
				',' => 'comma',
			);
			if ( array_key_exists( $character, $punctuation ) ) {
				$this->add_token( $tokens, $punctuation[ $character ], null );
				++$position;
				continue;
			}
			throw new Formula_Exception( 'formula_syntax_error' );
		}
		return $tokens;
	}

	/** @param array<int, array{type: string, value: mixed}> $tokens */
	private function add_token( array &$tokens, string $type, mixed $value ): void {
		$tokens[] = array(
			'type'  => $type,
			'value' => $value,
		);
		if ( count( $tokens ) > self::TOKEN_LIMIT ) {
			throw new Formula_Exception( 'formula_too_many_tokens' );
		}
	}

	/**
	 * @return array{type: string, value: mixed}
	 */
	private function current(): array {
		return $this->tokens[ $this->token_position ] ?? array(
			'type'  => 'end',
			'value' => null,
		);
	}

	/**
	 * @phpstan-impure
	 * @return array{type: string, value: mixed}
	 */
	private function take(): array {
		$token = $this->current();
		++$this->token_position;
		return $token;
	}

	/** @return array{type: string, value: mixed} */
	private function expect( string $type ): array {
		if ( $type !== $this->current()['type'] ) {
			throw new Formula_Exception( 'formula_syntax_error' );
		}
		return $this->take();
	}

	/** @return array<string, mixed> */
	private function parse_expression( int $minimum_precedence, int $depth ): array {
		if ( $depth > self::NESTING_LIMIT ) {
			throw new Formula_Exception( 'formula_nesting_too_deep' );
		}
		$left = $this->parse_prefix( $depth );
		while ( 'operator' === $this->current()['type'] ) {
			$operator   = $this->current()['value'];
			$precedence = match ( $operator ) {
				'||' => 1,
				'&&' => 5,
				'==', '!=', '<', '<=', '>', '>=' => 10,
				'+', '-' => 20,
				'*', '/' => 30,
				default => -1,
			};
			if ( $precedence < $minimum_precedence ) {
				break;
			}
			$this->take();
			$left = array(
				'type'     => $precedence < 10 ? 'logical' : ( 10 === $precedence ? 'comparison' : 'binary' ),
				'operator' => $operator,
				'left'     => $left,
				'right'    => $this->parse_expression( $precedence + 1, $depth ),
			);
		}
		return $left;
	}

	/** @return array<string, mixed> */
	private function parse_prefix( int $depth ): array {
		$token = $this->take();
		if ( 'number' === $token['type'] ) {
			return array(
				'type'        => 'literal',
				'value'       => (float) $token['value'],
				'literalType' => 'number',
			);
		}
		if ( 'string' === $token['type'] ) {
			return array(
				'type'        => 'literal',
				'value'       => $token['value'],
				'literalType' => 'string',
			);
		}
		if ( 'variable' === $token['type'] ) {
			return array(
				'type'       => 'variable',
				'identifier' => $token['value'],
			);
		}
		if ( 'operator' === $token['type'] && in_array( $token['value'], array( '+', '-', '!' ), true ) ) {
			return array(
				'type'     => 'unary',
				'operator' => $token['value'],
				'argument' => $this->parse_expression( 40, $depth + 1 ),
			);
		}
		if ( 'leftParen' === $token['type'] ) {
			$expression = $this->parse_expression( 0, $depth + 1 );
			$this->expect( 'rightParen' );
			return $expression;
		}
		if ( 'identifier' === $token['type'] ) {
			$name = mb_strtolower( $token['value'], 'UTF-8' );
			if ( in_array( $name, array( 'true', 'false' ), true ) ) {
				return array(
					'type'        => 'literal',
					'value'       => 'true' === $name,
					'literalType' => 'boolean',
				);
			}
			if ( 'leftParen' !== $this->current()['type'] ) {
				throw new Formula_Exception( 'formula_syntax_error' );
			}
			$this->take();
			$arguments = array();
			if ( 'rightParen' !== $this->current()['type'] ) {
				do {
					$arguments[] = $this->parse_expression( 0, $depth + 1 );
					if ( count( $arguments ) > self::ARGUMENT_LIMIT ) {
						throw new Formula_Exception( 'formula_too_many_arguments' );
					}
					if ( 'comma' !== $this->current()['type'] ) {
						break;
					}
					$this->take();
				} while ( true );
			}
			$this->expect( 'rightParen' );
			return array(
				'type'      => 'call',
				'name'      => $name,
				'arguments' => $arguments,
			);
		}
		throw new Formula_Exception( 'formula_syntax_error' );
	}

	/**
	 * @param array<string, mixed> $ast          Parsed abstract syntax tree.
	 * @param array<string, bool>  $capabilities Explicit formula capabilities.
	 */
	private function validate_calls( array $ast, array $capabilities ): void {
		$calls = array();
		$this->collect_calls( $ast, $calls );
		$functions = array(
			'max'          => array( 1, 50 ),
			'min'          => array( 1, 50 ),
			'round'        => array( 1, 2 ),
			'floor'        => array( 1, 1 ),
			'ceil'         => array( 1, 1 ),
			'avg'          => array( 1, 50 ),
			'sum'          => array( 1, 50 ),
			'abs'          => array( 1, 1 ),
			'tolower'      => array( 1, 1 ),
			'toupper'      => array( 1, 1 ),
			'if'           => array( 3, 3 ),
			'contains'     => array( 2, 2 ),
			'notcontains'  => array( 2, 2 ),
			'isempty'      => array( 1, 1 ),
			'isnotempty'   => array( 1, 1 ),
			'startswith'   => array( 2, 2 ),
			'endswith'     => array( 2, 2 ),
			'length'       => array( 1, 1 ),
			'equals'       => array( 3, 3 ),
			'isemail'      => array( 1, 1 ),
			'isphone'      => array( 1, 1 ),
			'isurl'        => array( 1, 1 ),
			'isinteger'    => array( 1, 1 ),
			'isdate'       => array( 1, 1 ),
			'istime'       => array( 1, 1 ),
			'isdecimal'    => array( 1, 1 ),
			'comparedates' => array( 2, 2 ),
			'comparetimes' => array( 2, 2 ),
			'today'        => array( 0, 0 ),
			'now'          => array( 0, 0 ),
			'adddays'      => array( 2, 2 ),
			'addweeks'     => array( 2, 2 ),
			'addmonths'    => array( 2, 2 ),
			'addyears'     => array( 2, 2 ),
			'addminutes'   => array( 2, 2 ),
			'addhours'     => array( 2, 2 ),
		);

		$server_functions = array(
			'iswordpressusername'          => array( 1, 1 ),
			'iswordpressusernameavailable' => array( 1, 1 ),
			'iswordpressemailavailable'    => array( 1, 1 ),
		);
		$functions        = array_merge( $functions, $server_functions );
		foreach ( $calls as $call ) {
			$server_function = in_array( $call['name'], array( 'iswordpressusernameavailable', 'iswordpressemailavailable' ), true );
			if (
				! array_key_exists( $call['name'], $functions )
				|| ( in_array( $call['name'], array( 'today', 'now' ), true ) && true !== ( $capabilities['temporal'] ?? false ) )
				|| ( $server_function && true !== ( $capabilities['server_validation'] ?? false ) )
			) {
				throw new Formula_Exception( 'formula_unknown_function' );
			}
		}
		foreach ( $calls as $call ) {
			list( $minimum, $maximum ) = $functions[ $call['name'] ];
			$count                     = count( $call['arguments'] );
			if ( $count < $minimum || $count > $maximum ) {
				throw new Formula_Exception( 'formula_invalid_arity' );
			}
		}
	}

	/**
	 * @param array<string, mixed>              $node  AST node.
	 * @param array<int, array<string, mixed>> $calls Calls.
	 */
	private function collect_calls( array $node, array &$calls ): void {
		if ( 'call' === $node['type'] ) {
			$calls[] = $node;
			foreach ( $node['arguments'] as $argument ) {
				$this->collect_calls( $argument, $calls );
			}
			return;
		}
		if ( 'unary' === $node['type'] ) {
			$this->collect_calls( $node['argument'], $calls );
			return;
		}
		if ( in_array( $node['type'], array( 'binary', 'comparison', 'logical' ), true ) ) {
			$this->collect_calls( $node['left'], $calls );
			$this->collect_calls( $node['right'], $calls );
		}
	}

	/**
	 * @param array<string, mixed> $node         AST node.
	 * @param array<int, string>   $dependencies Canonical dependencies.
	 * @param array<string, mixed> $context      Injected timezone and server timestamp.
	 * @return FormulaValue
	 */
	private function evaluate_node( array $node, Formula_Variables $resolver, array &$dependencies, array $context ): array {
		if ( 'literal' === $node['type'] ) {
			return $this->scalar( $node['value'], 'string' === $node['literalType'] );
		}
		if ( 'variable' === $node['type'] ) {
			$identifier = is_string( $node['identifier'] ) ? $node['identifier'] : '';
			$resolved   = $resolver->resolve( $identifier );
			if ( ! $resolved['found'] ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable internal code; never rendered here.
				throw new Formula_Exception( $resolved['error'] ?? 'formula_unknown_variable' );
			}
			$key = is_string( $resolved['key'] ) ? $resolved['key'] : $identifier;
			if ( ! in_array( $key, $dependencies, true ) ) {
				$dependencies[] = $key;
			}
			return $this->scalar( $resolved['value'] );
		}
		if ( 'unary' === $node['type'] ) {
			$argument = $this->evaluate_node( $node['argument'], $resolver, $dependencies, $context );
			if ( '!' === $node['operator'] ) {
				return $this->scalar( ! $this->truthy( $argument ) );
			}
			$value = $this->numeric( $argument );
			return $this->scalar( $this->checked_number( '-' === $node['operator'] ? -$value : $value ) );
		}
		if ( 'comparison' === $node['type'] ) {
			return $this->scalar( $this->compare( $node['operator'], $this->evaluate_node( $node['left'], $resolver, $dependencies, $context ), $this->evaluate_node( $node['right'], $resolver, $dependencies, $context ) ) );
		}
		if ( 'logical' === $node['type'] ) {
			$left        = $this->evaluate_node( $node['left'], $resolver, $dependencies, $context );
			$left_truthy = $this->truthy( $left );
			if ( '&&' === $node['operator'] && ! $left_truthy ) {
				return $this->scalar( false );
			}
			if ( '||' === $node['operator'] && $left_truthy ) {
				return $this->scalar( true );
			}
			return $this->scalar( $this->truthy( $this->evaluate_node( $node['right'], $resolver, $dependencies, $context ) ) );
		}
		if ( 'binary' === $node['type'] ) {
			$left  = $this->evaluate_node( $node['left'], $resolver, $dependencies, $context );
			$right = $this->evaluate_node( $node['right'], $resolver, $dependencies, $context );
			if ( '+' === $node['operator'] ) {
				if ( ! $left['stringIntent'] && ! $right['stringIntent'] && $this->can_be_numeric( $left ) && $this->can_be_numeric( $right ) ) {
					return $this->scalar( $this->checked_number( $this->numeric( $left ) + $this->numeric( $right ) ) );
				}
				return $this->scalar( $this->checked_string( $this->canonical( $left ) . $this->canonical( $right ) ), true );
			}
			$left_number  = $this->numeric( $left );
			$right_number = $this->numeric( $right );
			if ( '/' === $node['operator'] && 0.0 === $right_number ) {
				throw new Formula_Exception( 'formula_division_by_zero' );
			}
			$result = match ( $node['operator'] ) {
				'-' => $left_number - $right_number,
				'*' => $left_number * $right_number,
				'/' => $left_number / $right_number,
				default => throw new Formula_Exception( 'formula_syntax_error' ),
			};
			return $this->scalar( $this->checked_number( $result ) );
		}

		if ( 'if' === $node['name'] ) {
			$condition = $this->evaluate_node( $node['arguments'][0], $resolver, $dependencies, $context );
			return $this->evaluate_node( $node['arguments'][ $this->truthy( $condition ) ? 1 : 2 ], $resolver, $dependencies, $context );
		}

		$arguments = array();
		foreach ( $node['arguments'] as $argument ) {
			$arguments[] = $this->evaluate_node( $argument, $resolver, $dependencies, $context );
		}
		if ( 'length' === $node['name'] ) {
			if ( 'string' === $arguments[0]['type'] && ! $arguments[0]['numericScalar'] ) {
				return $this->scalar( mb_strlen( $arguments[0]['value'], 'UTF-8' ) );
			}
			if ( 'list' === $arguments[0]['type'] ) {
				return $this->scalar( count( $arguments[0]['value'] ) );
			}
			throw new Formula_Exception( 'formula_invalid_type' );
		}
		if ( 'equals' === $node['name'] ) {
			list( $left, $right, $insensitive ) = $arguments;
			if ( 'boolean' !== $insensitive['type'] ) {
				throw new Formula_Exception( 'formula_invalid_type' );
			}
			if ( $insensitive['value'] ) {
				if ( 'string' !== $left['type'] || $left['numericScalar'] || 'string' !== $right['type'] || $right['numericScalar'] ) {
					throw new Formula_Exception( 'formula_invalid_type' );
				}
				return $this->scalar( mb_convert_case( $left['value'], MB_CASE_FOLD, 'UTF-8' ) === mb_convert_case( $right['value'], MB_CASE_FOLD, 'UTF-8' ) );
			}
			return $this->scalar( $this->exact_equals( $left, $right ) );
		}
		if ( in_array( $node['name'], array( 'isemail', 'isphone', 'isurl', 'isinteger', 'isdate', 'istime', 'isdecimal' ), true ) ) {
			$candidate = $arguments[0];
			if ( 'string' !== $candidate['type'] || $candidate['numericScalar'] ) {
				return $this->scalar( false );
			}
			return match ( $node['name'] ) {
				'isemail'   => $this->scalar( $this->looks_like_email( $candidate['value'] ) ),
				'isphone'   => $this->scalar( strlen( (string) preg_replace( '/\D+/', '', $candidate['value'] ) ) >= 5 ),
				'isurl'     => $this->scalar( $this->looks_like_url( $candidate['value'] ) ),
				'isinteger' => $this->scalar( $this->is_canonical_integer( $candidate['value'] ) ),
				'isdate'    => $this->scalar( null !== $this->date_parts( $candidate['value'] ) ),
				'istime'    => $this->scalar( null !== $this->time_minutes( $candidate['value'] ) ),
				default     => $this->scalar( $this->is_canonical_decimal( $candidate['value'] ) ),
			};
		}
		if ( in_array( $node['name'], array( 'iswordpressusername', 'iswordpressusernameavailable', 'iswordpressemailavailable' ), true ) ) {
			$candidate = $arguments[0];
			if ( 'string' !== $candidate['type'] || $candidate['numericScalar'] ) {
				return $this->scalar( false );
			}
			if ( 'iswordpressusername' === $node['name'] ) {
				$value = $candidate['value'];
				return $this->scalar( strlen( $value ) <= 60 && 1 === preg_match( '/^[A-Za-z0-9_.@-]+(?: [A-Za-z0-9_.@-]+)*$/D', $value ) );
			}
			return $this->scalar(
				'iswordpressusernameavailable' === $node['name']
					? false === username_exists( $candidate['value'] )
					: false === email_exists( $candidate['value'] )
			);
		}
		if ( 'comparedates' === $node['name'] || 'comparetimes' === $node['name'] ) {
			if ( 'string' !== $arguments[0]['type'] || 'string' !== $arguments[1]['type'] ) {
				throw new Formula_Exception( 'formula_invalid_type' );
			}
			$left_value  = 'comparedates' === $node['name'] ? ( null !== $this->date_parts( $arguments[0]['value'] ) ? $arguments[0]['value'] : null ) : $this->time_minutes( $arguments[0]['value'] );
			$right_value = 'comparedates' === $node['name'] ? ( null !== $this->date_parts( $arguments[1]['value'] ) ? $arguments[1]['value'] : null ) : $this->time_minutes( $arguments[1]['value'] );
			if ( null === $left_value || null === $right_value ) {
				throw new Formula_Exception( 'formula_invalid_type' );
			}
			return $this->scalar( $left_value <=> $right_value );
		}
		if ( 'today' === $node['name'] || 'now' === $node['name'] ) {
			$parts = $this->context_parts( $context );
			return $this->scalar( 'today' === $node['name'] ? $parts['date'] : $parts['time'], true );
		}
		if ( in_array( $node['name'], array( 'adddays', 'addweeks', 'addmonths', 'addyears' ), true ) ) {
			$date = 'string' === $arguments[0]['type'] ? $this->date_parts( $arguments[0]['value'] ) : null;
			if ( null === $date ) {
				throw new Formula_Exception( 'formula_invalid_type' );
			}
			$delta = $this->integral_delta( $arguments[1] );
			if ( 'adddays' === $node['name'] || 'addweeks' === $node['name'] ) {
				$days = 'addweeks' === $node['name'] ? $delta * 7 : $delta;
				if ( abs( $days ) > self::MAX_SAFE_INTEGER ) {
					throw new Formula_Exception( 'formula_invalid_type' );
				}
				$serial = $this->days_from_civil( $date['year'], $date['month'], $date['day'] ) + $days;
				if ( abs( $serial ) > self::MAX_SAFE_INTEGER ) {
					throw new Formula_Exception( 'formula_invalid_type' );
				}
				$result = $this->civil_from_days( $serial );
			} else {
				$month_delta = 'addyears' === $node['name'] ? $delta * 12 : $delta;
				if ( abs( $month_delta ) > self::MAX_SAFE_INTEGER ) {
					throw new Formula_Exception( 'formula_invalid_type' );
				}
				$month_index = $date['year'] * 12 + $date['month'] - 1 + $month_delta;
				if ( abs( $month_index ) > self::MAX_SAFE_INTEGER ) {
					throw new Formula_Exception( 'formula_invalid_type' );
				}
				$year       = (int) floor( $month_index / 12 );
				$month      = ( ( $month_index % 12 ) + 12 ) % 12 + 1;
				$next_year  = 12 === $month ? $year + 1 : $year;
				$next_month = 12 === $month ? 1 : $month + 1;
				$last_day   = $this->civil_from_days( $this->days_from_civil( $next_year, $next_month, 1 ) - 1 )['day'];
				$result     = array(
					'year'  => $year,
					'month' => $month,
					'day'   => min( $date['day'], $last_day ),
				);
			}
			if ( $result['year'] < 1 || $result['year'] > 9999 ) {
				throw new Formula_Exception( 'formula_invalid_type' );
			}
			return $this->scalar( $this->format_date( $result ), true );
		}
		if ( 'addminutes' === $node['name'] || 'addhours' === $node['name'] ) {
			$minutes = 'string' === $arguments[0]['type'] ? $this->time_minutes( $arguments[0]['value'] ) : null;
			if ( null === $minutes ) {
				throw new Formula_Exception( 'formula_invalid_type' );
			}
			$delta        = $this->integral_delta( $arguments[1] );
			$minute_delta = 'addhours' === $node['name'] ? $delta * 60 : $delta;
			if ( abs( $minute_delta ) > self::MAX_SAFE_INTEGER ) {
				throw new Formula_Exception( 'formula_invalid_type' );
			}
			$result = $minutes + $minute_delta;
			if ( abs( $result ) > self::MAX_SAFE_INTEGER ) {
				throw new Formula_Exception( 'formula_invalid_type' );
			}
			return $this->scalar( $this->format_time( $result ), true );
		}
		if ( 'isempty' === $node['name'] || 'isnotempty' === $node['name'] ) {
			if ( 'invalid' === $arguments[0]['type'] ) {
				throw new Formula_Exception( 'formula_invalid_type' );
			}
			$empty = 'list' === $arguments[0]['type'] ? array() === $arguments[0]['value'] : ( 'string' === $arguments[0]['type'] && '' === $arguments[0]['value'] );
			return $this->scalar( 'isempty' === $node['name'] ? $empty : ! $empty );
		}
		if ( 'contains' === $node['name'] || 'notcontains' === $node['name'] ) {
			$haystack = $arguments[0];
			$needle   = $arguments[1];
			if ( 'list' === $haystack['type'] ) {
				$this->reject_list( $needle );
				$contains = false;
				foreach ( $haystack['value'] as $item ) {
					if ( $this->compare( '==', $item, $needle ) ) {
						$contains = true;
						break;
					}
				}
			} elseif ( 'string' === $haystack['type'] && 'string' === $needle['type'] ) {
				$contains = str_contains( $haystack['value'], $needle['value'] );
			} else {
				throw new Formula_Exception( 'formula_invalid_type' );
			}
			return $this->scalar( 'contains' === $node['name'] ? $contains : ! $contains );
		}
		if ( 'startswith' === $node['name'] || 'endswith' === $node['name'] ) {
			if ( 'string' !== $arguments[0]['type'] || 'string' !== $arguments[1]['type'] ) {
				throw new Formula_Exception( 'formula_invalid_type' );
			}
			return $this->scalar( 'startswith' === $node['name'] ? str_starts_with( $arguments[0]['value'], $arguments[1]['value'] ) : str_ends_with( $arguments[0]['value'], $arguments[1]['value'] ) );
		}
		if ( 'tolower' === $node['name'] || 'toupper' === $node['name'] ) {
			$value = 'tolower' === $node['name'] ? mb_strtolower( $this->canonical( $arguments[0] ), 'UTF-8' ) : mb_strtoupper( $this->canonical( $arguments[0] ), 'UTF-8' );
			return $this->scalar( $this->checked_string( $value ), true );
		}
		$numbers = array_map( fn( array $item ): float => $this->numeric( $item ), $arguments );
		if ( 'round' === $node['name'] ) {
			$precision = $numbers[1] ?? 0.0;
			if ( floor( $precision ) !== $precision || $precision < self::ROUND_PRECISION_MIN || $precision > self::ROUND_PRECISION_MAX ) {
				throw new Formula_Exception( 'formula_invalid_round_precision' );
			}
			return $this->scalar( $this->round_half_away( $numbers[0], (int) $precision ) );
		}
		return match ( $node['name'] ) {
			'floor' => $this->scalar( $this->checked_number( floor( $numbers[0] ) ) ),
			'ceil'  => $this->scalar( $this->checked_number( ceil( $numbers[0] ) ) ),
			'abs'   => $this->scalar( $this->checked_number( abs( $numbers[0] ) ) ),
			'max'   => $this->scalar( $this->checked_number( max( $numbers ) ) ),
			'min'   => $this->scalar( $this->checked_number( min( $numbers ) ) ),
			'sum'   => $this->scalar( $this->checked_number( $this->sum( $numbers ) ) ),
			'avg'   => $this->scalar( $this->checked_number( $this->sum( $numbers ) / count( $numbers ) ) ),
			default => throw new Formula_Exception( 'formula_unknown_function' ),
		};
	}

	/** @return FormulaValue */
	private function scalar( mixed $value, bool $string_intent = false ): array {
		if ( null === $value ) {
			return array(
				'type'          => 'string',
				'value'         => '',
				'stringIntent'  => false,
				'numericScalar' => false,
			);
		}
		if ( is_bool( $value ) ) {
			return array(
				'type'          => 'boolean',
				'value'         => $value,
				'stringIntent'  => false,
				'numericScalar' => false,
			);
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return array(
				'type'          => 'number',
				'value'         => $this->checked_number( (float) $value ),
				'stringIntent'  => false,
				'numericScalar' => false,
			);
		}
		if ( is_string( $value ) ) {
			return array(
				'type'          => 'string',
				'value'         => $value,
				'stringIntent'  => $string_intent,
				'numericScalar' => false,
			);
		}
		if ( is_array( $value ) && array_is_list( $value ) ) {
			$items = array();
			foreach ( $value as $item ) {
				if ( ! is_string( $item ) && ! is_int( $item ) && ! is_float( $item ) && ! is_bool( $item ) ) {
					throw new Formula_Exception( 'formula_invalid_type' );
				}
				if ( is_float( $item ) && ! is_finite( $item ) ) {
					throw new Formula_Exception( 'formula_invalid_type' );
				}
				$items[] = $this->scalar( $item );
			}
			return array(
				'type'          => 'list',
				'value'         => $items,
				'stringIntent'  => false,
				'numericScalar' => false,
			);
		}
		if ( is_array( $value ) && 2 === count( $value ) && 'numeric' === ( $value['type'] ?? null ) && is_string( $value['value'] ?? null ) && $this->numeric_string( $value['value'] ) ) {
			return array(
				'type'          => 'string',
				'value'         => $value['value'],
				'stringIntent'  => false,
				'numericScalar' => true,
			);
		}
		if ( is_array( $value ) || is_object( $value ) ) {
			return array(
				'type'          => 'invalid',
				'value'         => null,
				'stringIntent'  => false,
				'numericScalar' => false,
			);
		}
		throw new Formula_Exception( 'formula_non_numeric' );
	}

	/**
	 * @param FormulaValue $item Evaluated value.
	 * @phpstan-assert FormulaScalar $item
	 */
	private function reject_list( array $item ): void {
		if ( 'list' === $item['type'] || 'invalid' === $item['type'] ) {
			throw new Formula_Exception( 'formula_invalid_type' );
		}
	}

	private function checked_number( float $value ): float|int {
		if ( ! is_finite( $value ) ) {
			throw new Formula_Exception( 'formula_non_finite' );
		}
		if ( 0.0 === $value ) {
			return 0;
		}
		if ( floor( $value ) === $value && abs( $value ) > self::MAX_SAFE_INTEGER ) {
			throw new Formula_Exception( 'formula_unsafe_integer' );
		}
		return floor( $value ) === $value ? (int) $value : $value;
	}

	/**
	 * Round the shortest decimal representation instead of a scaled binary float.
	 *
	 * This mirrors the JavaScript engine's digit algorithm and avoids moving a
	 * representable value that is immediately below a decimal half boundary.
	 */
	private function round_half_away( float $value, int $precision ): float|int {
		$serialized = wp_json_encode( abs( $value ), JSON_PRESERVE_ZERO_FRACTION );
		if ( ! is_string( $serialized ) ) {
			throw new Formula_Exception( 'formula_non_finite' );
		}
		$parts           = explode( 'e', strtolower( $serialized ) );
		$coefficient     = $parts[0];
		$source_exponent = isset( $parts[1] ) ? (int) $parts[1] : 0;
		$decimal_parts   = explode( '.', $coefficient, 2 );
		$whole           = $decimal_parts[0];
		$fraction        = $decimal_parts[1] ?? '';
		$digits          = ltrim( $whole . $fraction, '0' );
		$digits          = '' === $digits ? '0' : $digits;
		$decimal_index   = strlen( $whole ) + $source_exponent;
		$scaled_exponent = $decimal_index - strlen( $whole . $fraction ) + $precision;

		if ( $scaled_exponent >= 0 ) {
			$rounded = $digits . str_repeat( '0', $scaled_exponent );
		} else {
			$discarded = -$scaled_exponent;
			$cut       = strlen( $digits ) - $discarded;
			$rounded   = $cut > 0 ? substr( $digits, 0, $cut ) : '0';
			$next      = $cut >= 0 ? ( $digits[ $cut ] ?? '0' ) : '0';
			if ( $next >= '5' ) {
				$rounded = $this->increment_decimal_digits( $rounded );
			}
		}

		$result = (float) ( $rounded . 'e' . (string) -$precision );
		return $this->checked_number( $value < 0 ? -$result : $result );
	}

	private function increment_decimal_digits( string $digits ): string {
		$position = strlen( $digits ) - 1;
		while ( $position >= 0 && '9' === $digits[ $position ] ) {
			$digits[ $position ] = '0';
			--$position;
		}
		if ( $position < 0 ) {
			return '1' . $digits;
		}
		$digits[ $position ] = (string) ( (int) $digits[ $position ] + 1 );
		return $digits;
	}

	/** @param FormulaValue $item Evaluated value. */
	private function numeric( array $item ): float {
		$this->reject_list( $item );
		if ( 'boolean' === $item['type'] ) {
			throw new Formula_Exception( 'formula_non_numeric' );
		}
		if ( 'number' === $item['type'] ) {
			return (float) $this->checked_number( (float) $item['value'] );
		}
		if ( '' === $item['value'] ) {
			return 0.0;
		}
		if ( ! $this->numeric_string( $item['value'] ) ) {
			throw new Formula_Exception( 'formula_non_numeric' );
		}
		return (float) $this->checked_number( (float) Formula_Variables::trim_identifier( $item['value'] ) );
	}

	private function numeric_string( string $value ): bool {
		return 1 === preg_match( '/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/u', Formula_Variables::trim_identifier( $value ) );
	}

	/** @param FormulaValue $item Evaluated value. */
	private function can_be_numeric( array $item ): bool {
		$this->reject_list( $item );
		return 'boolean' !== $item['type'] && ( 'number' === $item['type'] || '' === $item['value'] || $this->numeric_string( $item['value'] ) );
	}

	/** @param FormulaValue $item Evaluated value. */
	private function canonical( array $item ): string {
		$this->reject_list( $item );
		if ( 'boolean' === $item['type'] ) {
			return $item['value'] ? 'true' : 'false';
		}
		if ( 'number' === $item['type'] ) {
			return $this->number_to_string( $item['value'] );
		}
		return $item['value'];
	}

	private function checked_string( string $value ): string {
		if ( mb_strlen( $value, 'UTF-8' ) > self::OUTPUT_LENGTH ) {
			throw new Formula_Exception( 'formula_output_too_long' );
		}
		return $value;
	}

	/** @param FormulaValue $item Evaluated value. */
	private function truthy( array $item ): bool {
		$this->reject_list( $item );
		if ( 'boolean' === $item['type'] ) {
			return $item['value'];
		}
		if ( 'number' === $item['type'] ) {
			return 0.0 !== (float) $item['value'];
		}
		if ( '' === $item['value'] ) {
			return false;
		}
		return $this->numeric_string( $item['value'] ) ? 0.0 !== (float) Formula_Variables::trim_identifier( $item['value'] ) : true;
	}

	/**
	 * @param FormulaValue $left  Left value.
	 * @param FormulaValue $right Right value.
	 */
	private function compare( string $operator, array $left, array $right ): bool {
		$this->reject_list( $left );
		$this->reject_list( $right );
		if ( $this->can_be_numeric( $left ) && $this->can_be_numeric( $right ) ) {
			$comparison = $this->compare_canonical_decimals( $left, $right );
			return match ( $operator ) {
				'==' => 0 === $comparison,
				'!=' => 0 !== $comparison,
				'<'  => $comparison < 0,
				'<=' => $comparison <= 0,
				'>'  => $comparison > 0,
				'>=' => $comparison >= 0,
				default => throw new Formula_Exception( 'formula_syntax_error' ),
			};
		} elseif ( 'boolean' === $left['type'] && 'boolean' === $right['type'] ) {
			$left_value  = $left['value'];
			$right_value = $right['value'];
		} else {
			$left_value  = $this->canonical( $left );
			$right_value = $this->canonical( $right );
			if ( ! in_array( $operator, array( '==', '!=' ), true ) ) {
				$comparison = $this->compare_utf16( $left_value, $right_value );
				return match ( $operator ) {
					'<'  => $comparison < 0,
					'<=' => $comparison <= 0,
					'>'  => $comparison > 0,
					'>=' => $comparison >= 0,
					default => throw new Formula_Exception( 'formula_syntax_error' ),
				};
			}
		}
		return match ( $operator ) {
			'==' => $left_value === $right_value,
			'!=' => $left_value !== $right_value,
			'<'  => $left_value < $right_value,
			'<=' => $left_value <= $right_value,
			'>'  => $left_value > $right_value,
			'>=' => $left_value >= $right_value,
			default => throw new Formula_Exception( 'formula_syntax_error' ),
		};
	}

	/**
	 * Compare decimal values by canonical digits without binary floats.
	 *
	 * @param FormulaValue $left  Left value.
	 * @param FormulaValue $right Right value.
	 */
	private function compare_canonical_decimals( array $left, array $right ): int {
		$a = $this->canonical_decimal_parts( $left );
		$b = $this->canonical_decimal_parts( $right );
		if ( $a['negative'] !== $b['negative'] ) {
			return $a['negative'] ? -1 : 1;
		}
		$comparison = strlen( $a['integer'] ) <=> strlen( $b['integer'] );
		if ( 0 === $comparison ) {
			$comparison = strcmp( $a['integer'], $b['integer'] ) <=> 0;
		}
		if ( 0 === $comparison ) {
			$width      = max( strlen( $a['fraction'] ), strlen( $b['fraction'] ) );
			$comparison = strcmp( str_pad( $a['fraction'], $width, '0' ), str_pad( $b['fraction'], $width, '0' ) ) <=> 0;
		}
		return $a['negative'] ? -$comparison : $comparison;
	}

	/**
	 * @param FormulaValue $item Evaluated numeric value.
	 * @return array{negative: bool, integer: string, fraction: string}
	 */
	private function canonical_decimal_parts( array $item ): array {
		if ( 'number' === $item['type'] ) {
			$source = $this->number_to_string( $item['value'] );
		} elseif ( 'string' === $item['type'] && '' === $item['value'] ) {
			$source = '0';
		} elseif ( 'string' === $item['type'] && $this->numeric_string( $item['value'] ) ) {
			$source = Formula_Variables::trim_identifier( $item['value'] );
		} else {
			throw new Formula_Exception( 'formula_non_numeric' );
		}
		$negative = str_starts_with( $source, '-' );
		$source   = strtolower( ltrim( $source, '+-' ) );
		if ( 1 === preg_match( '/^(\d+)(?:\.(\d*))?e([+-]?\d+)$/D', $source, $scientific ) ) {
			$digits        = $scientific[1] . $scientific[2];
			$decimal_index = strlen( $scientific[1] ) + (int) $scientific[3];
			if ( $decimal_index <= 0 ) {
				$source = '0.' . str_repeat( '0', -$decimal_index ) . $digits;
			} elseif ( $decimal_index >= strlen( $digits ) ) {
				$source = $digits . str_repeat( '0', $decimal_index - strlen( $digits ) );
			} else {
				$source = substr( $digits, 0, $decimal_index ) . '.' . substr( $digits, $decimal_index );
			}
		}
		$parts    = explode( '.', $source, 2 );
		$integer  = ltrim( '' === $parts[0] ? '0' : $parts[0], '0' );
		$integer  = '' === $integer ? '0' : $integer;
		$fraction = rtrim( $parts[1] ?? '', '0' );
		$zero     = '0' === $integer && '' === $fraction;
		return array(
			'negative' => $negative && ! $zero,
			'integer'  => $integer,
			'fraction' => $fraction,
		);
	}

	/**
	 * Compare exact scalar or list sequences.
	 *
	 * @param FormulaValue $left  Left value.
	 * @param FormulaValue $right Right value.
	 */
	private function exact_equals( array $left, array $right ): bool {
		if ( ( 'number' === $left['type'] || $left['numericScalar'] ) && ( 'number' === $right['type'] || $right['numericScalar'] ) ) {
			return 0 === $this->compare_canonical_decimals( $left, $right );
		}
		if ( $left['type'] !== $right['type'] ) {
			return false;
		}
		if ( 'list' === $left['type'] ) {
			if ( count( $left['value'] ) !== count( $right['value'] ) ) {
				return false;
			}
			foreach ( $left['value'] as $index => $item ) {
				if ( ! $this->exact_equals( $item, $right['value'][ $index ] ) ) {
					return false;
				}
			}
			return true;
		}
		return $left['value'] === $right['value'];
	}

	private function is_canonical_integer( string $value ): bool {
		return 1 === preg_match( '/^(?:0|-[1-9]\d*|[1-9]\d*)$/D', $value ) && strlen( ltrim( $value, '-' ) ) <= 15;
	}

	private function is_canonical_decimal( string $value ): bool {
		if ( 1 !== preg_match( '/^(?:0|-[1-9]\d*(?:\.\d*[1-9])?|[1-9]\d*(?:\.\d*[1-9])?|0\.\d*[1-9])$/D', $value ) ) {
			return false;
		}
		$parts       = explode( '.', ltrim( $value, '-' ), 2 );
		$fraction    = $parts[1] ?? '';
		$significant = ltrim( $parts[0] . $fraction, '0' );
		return strlen( $significant ) <= 15 && strlen( $fraction ) <= 15;
	}

	/** @return array{year: int, month: int, day: int}|null */
	private function date_parts( string $value ): ?array {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $matches ) ) {
			return null;
		}
		$year  = (int) $matches[1];
		$month = (int) $matches[2];
		$day   = (int) $matches[3];
		if ( $year < 1 || ! checkdate( $month, $day, $year ) ) {
			return null;
		}
		return array(
			'year'  => $year,
			'month' => $month,
			'day'   => $day,
		);
	}

	private function time_minutes( string $value ): ?int {
		if ( 1 !== preg_match( '/^(\d{2}):(\d{2})$/D', $value, $matches ) ) {
			return null;
		}
		$hour   = (int) $matches[1];
		$minute = (int) $matches[2];
		return $hour < 24 && $minute < 60 ? $hour * 60 + $minute : null;
	}

	private function days_from_civil( int $year, int $month, int $day ): int {
		$adjusted_year  = $year - ( $month <= 2 ? 1 : 0 );
		$era            = (int) floor( $adjusted_year / 400 );
		$year_of_era    = $adjusted_year - $era * 400;
		$adjusted_month = $month + ( $month > 2 ? -3 : 9 );
		$day_of_year    = intdiv( 153 * $adjusted_month + 2, 5 ) + $day - 1;
		return $era * 146097 + $year_of_era * 365 + intdiv( $year_of_era, 4 ) - intdiv( $year_of_era, 100 ) + $day_of_year;
	}

	/** @return array{year: int, month: int, day: int} */
	private function civil_from_days( int $serial ): array {
		$era         = (int) floor( $serial / 146097 );
		$day_of_era  = $serial - $era * 146097;
		$year_of_era = intdiv( $day_of_era - intdiv( $day_of_era, 1460 ) + intdiv( $day_of_era, 36524 ) - intdiv( $day_of_era, 146096 ), 365 );
		$year        = $year_of_era + $era * 400;
		$day_of_year = $day_of_era - ( 365 * $year_of_era + intdiv( $year_of_era, 4 ) - intdiv( $year_of_era, 100 ) );
		$month_prime = intdiv( 5 * $day_of_year + 2, 153 );
		$day         = $day_of_year - intdiv( 153 * $month_prime + 2, 5 ) + 1;
		$month       = $month_prime + ( $month_prime < 10 ? 3 : -9 );
		$year       += $month <= 2 ? 1 : 0;
		return array(
			'year'  => $year,
			'month' => $month,
			'day'   => $day,
		);
	}

	/** @param array{year: int, month: int, day: int} $date Date parts. */
	private function format_date( array $date ): string {
		return sprintf( '%04d-%02d-%02d', $date['year'], $date['month'], $date['day'] );
	}

	private function format_time( int $minutes ): string {
		$wrapped = ( ( $minutes % 1440 ) + 1440 ) % 1440;
		return sprintf( '%02d:%02d', intdiv( $wrapped, 60 ), $wrapped % 60 );
	}

	/** @param FormulaValue $item Delta value. */
	private function integral_delta( array $item ): int {
		$value = $this->numeric( $item );
		if ( floor( $value ) !== $value || abs( $value ) > self::MAX_SAFE_INTEGER ) {
			throw new Formula_Exception( 'formula_invalid_type' );
		}
		return (int) $value;
	}

	private function looks_like_email( string $value ): bool {
		return 1 === preg_match( '/^[^\s@]+@[^\s@.]+(?:\.[^\s@.]+)+$/u', $value );
	}

	private function looks_like_url( string $value ): bool {
		if ( 1 === preg_match( '/\s/u', $value ) ) {
			return false;
		}
		if ( 1 === preg_match( '#^https?://#i', $value ) ) {
			$candidate = $value;
		} else {
			if ( str_contains( $value, '://' ) ) {
				return false;
			}
			if ( 1 === preg_match( '/^([a-z][a-z0-9+.-]*):/i', $value, $scheme ) && ! str_contains( $scheme[1], '.' ) ) {
				return false;
			}
			$candidate = 'https://' . $value;
		}
		if ( 1 !== preg_match( '~^https?://([^/?#]*)~i', $candidate, $matches ) ) {
			return false;
		}
		$host_port = $matches[1];
		$at        = strrpos( $host_port, '@' );
		$host_port = false === $at ? $host_port : substr( $host_port, $at + 1 );
		if ( '' === $host_port || str_starts_with( $host_port, '[' ) ) {
			return false;
		}
		$host  = $host_port;
		$port  = null;
		$colon = strrpos( $host_port, ':' );
		if ( false !== $colon ) {
			$host = substr( $host_port, 0, $colon );
			$port = substr( $host_port, $colon + 1 );
		}
		if ( '' === $host || 1 === preg_match( '/[^\x00-\x7F]/', $host ) ) {
			return false;
		}
		if ( null !== $port && ( 1 !== preg_match( '/^\d+$/D', $port ) || (int) $port < 1 || (int) $port > 65535 ) ) {
			return false;
		}
		if ( 1 === preg_match( '/^[0-9.]+$/D', $host ) ) {
			if ( false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
				return false;
			}
		} elseif ( 1 !== preg_match( '#^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$#iD', $host ) ) {
			return false;
		}
		$parsed = wp_parse_url( $candidate );
		return is_array( $parsed ) && isset( $parsed['scheme'], $parsed['host'] ) && in_array( strtolower( (string) $parsed['scheme'] ), array( 'http', 'https' ), true );
	}

	/**
	 * @param array<string, mixed> $context Evaluation clock context.
	 * @return array{date: string, time: string}
	 */
	private function context_parts( array $context ): array {
		$timezone  = $context['timezone'] ?? null;
		$timestamp = $context['serverTimestamp'] ?? null;
		$fixed     = is_string( $timezone ) && 1 === preg_match( '/^[+-](?:[01]\d|2[0-3]):[0-5]\d$/D', $timezone );
		$iana      = is_string( $timezone ) && 'Factory' !== $timezone && in_array( $timezone, timezone_identifiers_list( DateTimeZone::ALL_WITH_BC ), true );
		if ( ! is_string( $timezone ) || ( ! $fixed && ! $iana ) || ! is_string( $timestamp ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(Z|[+-](\d{2}):(\d{2}))$/D', $timestamp, $matches ) ) {
			throw new Formula_Exception( 'formula_invalid_type' );
		}
		$date = $this->date_parts( $matches[1] . '-' . $matches[2] . '-' . $matches[3] );
		if ( null === $date || (int) $matches[4] > 23 || (int) $matches[5] > 59 || (int) $matches[6] > 59 || ( 'Z' !== $matches[7] && ( (int) $matches[8] > 23 || (int) $matches[9] > 59 ) ) ) {
			throw new Formula_Exception( 'formula_invalid_type' );
		}
		try {
			$instant = new DateTimeImmutable( $timestamp );
			$zone    = new DateTimeZone( $timezone );
		} catch ( \Throwable ) {
			throw new Formula_Exception( 'formula_invalid_type' );
		}
		$local = $instant->setTimezone( $zone );
		$year  = (int) $local->format( 'Y' );
		if ( $year < 1 || $year > 9999 ) {
			throw new Formula_Exception( 'formula_invalid_type' );
		}
		return array(
			'date' => $local->format( 'Y-m-d' ),
			'time' => $local->format( 'H:i' ),
		);
	}

	/**
	 * Serialize a checked number with JavaScript Number::toString thresholds.
	 */
	private function number_to_string( float|int $value ): string {
		if ( is_int( $value ) ) {
			return (string) $value;
		}
		$encoded = wp_json_encode( $value, JSON_PRESERVE_ZERO_FRACTION );
		if ( ! is_string( $encoded ) ) {
			throw new Formula_Exception( 'formula_non_finite' );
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
	 * Compare strings in UTF-16 code-unit order like JavaScript relational operators.
	 */
	private function compare_utf16( string $left, string $right ): int {
		if ( 1 !== preg_match( '//u', $left ) || 1 !== preg_match( '//u', $right ) ) {
			throw new Formula_Exception( 'formula_invalid_source' );
		}
		$left_unpacked  = unpack( 'n*', mb_convert_encoding( $left, 'UTF-16BE', 'UTF-8' ) );
		$right_unpacked = unpack( 'n*', mb_convert_encoding( $right, 'UTF-16BE', 'UTF-8' ) );
		$left_units     = false !== $left_unpacked ? array_values( $left_unpacked ) : array();
		$right_units    = false !== $right_unpacked ? array_values( $right_unpacked ) : array();
		$length         = min( count( $left_units ), count( $right_units ) );
		for ( $index = 0; $index < $length; ++$index ) {
			if ( $left_units[ $index ] !== $right_units[ $index ] ) {
				return $left_units[ $index ] <=> $right_units[ $index ];
			}
		}
		return count( $left_units ) <=> count( $right_units );
	}

	/** @param array<int, float> $numbers */
	private function sum( array $numbers ): float {
		$total = 0.0;
		foreach ( $numbers as $number ) {
			$total = (float) $this->checked_number( $total + $number );
		}
		return $total;
	}
}
