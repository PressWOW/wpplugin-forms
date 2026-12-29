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
 * @phpstan-type FormulaString array{0: 'string', 1: string, 2: int}
 * @phpstan-type FormulaNumber array{0: 'number', 1: float|int, 2: 0}
 * @phpstan-type FormulaBoolean array{0: 'boolean', 1: bool, 2: 0}
 * @phpstan-type FormulaScalar FormulaString|FormulaNumber|FormulaBoolean
 * @phpstan-type FormulaValue FormulaScalar|array{0: 'list', 1: list<FormulaScalar>, 2: 0}|array{0: 'invalid', 1: null, 2: 0}
 */
final class Formula_Engine {
	public const VALIDATION_CAPABILITIES        = array( 'temporal' => true );
	public const SERVER_VALIDATION_CAPABILITIES = array(
		'temporal'          => true,
		'server_validation' => true,
	);

	private const TOKEN_LIMIT       = 512;
	private const NESTING_LIMIT     = 32;
	private const ARGUMENT_LIMIT    = 50;
	private const OUTPUT_LENGTH     = 100000;
	private const MAX_SAFE_INTEGER  = 9007199254740991;
	private const PARSE_CACHE_LIMIT = 512;

	private const F_STR        = 1;
	private const F_NUM        = 2;
	private const V_TRUE       = array( 'boolean', true, 0 );
	private const V_FALSE      = array( 'boolean', false, 0 );
	private const V_INVALID    = array( 'invalid', null, 0 );
	private const ASCII_WS     = " \t\n\r\x0B\x0C";
	private const ASCII_DIGITS = '0123456789';
	private const ASCII_IDENT  = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_';
	private const MONTH_DAYS   = array( 0, 31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31 );
	private const PRECEDENCE   = array(
		'||' => 1,
		'&&' => 5,
		'==' => 10,
		'!=' => 10,
		'<'  => 10,
		'<=' => 10,
		'>'  => 10,
		'>=' => 10,
		'+'  => 20,
		'-'  => 20,
		'*'  => 30,
		'/'  => 30,
	);

	/** @var array<string, array{0: int, 1: int, 2?: string}> */
	private const FUNCTIONS = array(
		'max'                          => array( 1, 50 ),
		'min'                          => array( 1, 50 ),
		'round'                        => array( 1, 2 ),
		'floor'                        => array( 1, 1 ),
		'ceil'                         => array( 1, 1 ),
		'avg'                          => array( 1, 50 ),
		'sum'                          => array( 1, 50 ),
		'abs'                          => array( 1, 1 ),
		'tolower'                      => array( 1, 1 ),
		'toupper'                      => array( 1, 1 ),
		'if'                           => array( 3, 3 ),
		'contains'                     => array( 2, 2 ),
		'notcontains'                  => array( 2, 2 ),
		'isempty'                      => array( 1, 1 ),
		'isnotempty'                   => array( 1, 1 ),
		'startswith'                   => array( 2, 2 ),
		'endswith'                     => array( 2, 2 ),
		'length'                       => array( 1, 1 ),
		'equals'                       => array( 3, 3 ),
		'isemail'                      => array( 1, 1 ),
		'isphone'                      => array( 1, 1 ),
		'isurl'                        => array( 1, 1 ),
		'isinteger'                    => array( 1, 1 ),
		'isdate'                       => array( 1, 1 ),
		'istime'                       => array( 1, 1 ),
		'isdecimal'                    => array( 1, 1 ),
		'comparedates'                 => array( 2, 2 ),
		'comparetimes'                 => array( 2, 2 ),
		'today'                        => array( 0, 0, 'temporal' ),
		'now'                          => array( 0, 0, 'temporal' ),
		'adddays'                      => array( 2, 2 ),
		'addweeks'                     => array( 2, 2 ),
		'addmonths'                    => array( 2, 2 ),
		'addyears'                     => array( 2, 2 ),
		'addminutes'                   => array( 2, 2 ),
		'addhours'                     => array( 2, 2 ),
		'iswordpressusername'          => array( 1, 1 ),
		'iswordpressusernameavailable' => array( 1, 1, 'server_validation' ),
		'iswordpressemailavailable'    => array( 1, 1, 'server_validation' ),
	);

	/** @var array<string, true>|null */
	private static ?array $timezones = null;

	/** @var array<string, array{date: string, time: string}> */
	private static array $context_cache = array();

	/** @var array<string, array{success: bool, ast: array<int, mixed>|null, error: string|null, dependencies: array<int, string>}> */
	private static array $parse_cache = array();

	/** @var array<int, array{0: string, 1: mixed}> */
	private array $tokens = array();

	private int $pos = 0;

	/** @var array<int, string> */
	private array $parsed_dependencies = array();

	public function __construct( private ?Formula_Source_Validator $source_validator = null ) {
		$this->source_validator ??= new Formula_Source_Validator();
	}

	/** Serialize a finite number with JavaScript Number::toString thresholds. */
	public static function format_number( float|int $value ): string {
		if ( is_int( $value ) || ( floor( $value ) === $value && abs( $value ) < 1.0e15 ) ) {
			return (string) (int) $value;
		}
		$encoded = wp_json_encode( $value, JSON_PRESERVE_ZERO_FRACTION );
		if ( ! is_string( $encoded ) ) {
			throw new Formula_Exception( 'formula_non_finite' );
		}
		$encoded = strtolower( $encoded );
		if ( ! str_contains( $encoded, 'e' ) ) {
			return str_ends_with( $encoded, '.0' ) ? substr( $encoded, 0, -2 ) : $encoded;
		}
		list( $coeff, $exp ) = explode( 'e', $encoded, 2 );
		$sign                = '-' === $coeff[0] ? '-' : '';
		$parts               = explode( '.', ltrim( $coeff, '+-' ), 2 );
		$digits              = $parts[0] . rtrim( $parts[1] ?? '', '0' );
		$dec_pos             = strlen( $parts[0] ) + (int) $exp;
		$abs                 = abs( $value );
		if ( $abs >= 0.000001 && $abs < 1.0e21 ) {
			return $sign . self::expand_decimal( $digits, $dec_pos );
		}
		$sci_exp = $dec_pos - 1;
		$frac    = rtrim( substr( $digits, 1 ), '0' );
		return $sign . $digits[0] . ( '' !== $frac ? '.' . $frac : '' ) . 'e' . ( $sci_exp >= 0 ? '+' : '' ) . (string) $sci_exp;
	}

	/**
	 * @param array<string, mixed>|Formula_Variables $variables    Variables.
	 * @param array<string, mixed>                   $context      Timezone and server timestamp.
	 * @param array<string, bool>                    $capabilities Explicit formula capabilities.
	 */
	public function evaluate( mixed $source, array|Formula_Variables $variables = array(), array $context = array(), array $capabilities = array() ): Formula_Result {
		$parsed = $this->parse( $source, $capabilities );
		if ( ! $parsed['success'] || null === $parsed['ast'] ) {
			return Formula_Result::error( (string) $parsed['error'], $parsed['dependencies'] );
		}

		$dependencies  = array();
		$resolved_vars = array();
		if ( array() !== $parsed['dependencies'] ) {
			$resolver = $variables instanceof Formula_Variables ? $variables : Formula_Variables::from_values( $variables );
			foreach ( $parsed['dependencies'] as $id ) {
				$resolved             = $resolver->resolve( $id );
				$resolved_vars[ $id ] = $resolved;
				$key                  = $resolved['found'] && is_string( $resolved['key'] ) ? $resolved['key'] : $id;
				if ( ! in_array( $key, $dependencies, true ) ) {
					$dependencies[] = $key;
				}
			}
		}

		try {
			$value = $this->evaluate_node( $parsed['ast'], $resolved_vars, $context );
			if ( 'list' === $value[0] || 'invalid' === $value[0] ) {
				return Formula_Result::error( 'list' === $value[0] ? 'formula_invalid_result_type' : 'formula_non_numeric', $dependencies );
			}
			if ( 'string' === $value[0] ) {
				$this->checked_string( $value[1] );
			}
			return Formula_Result::success( $value[1], $value[0], $dependencies );
		} catch ( Formula_Exception $exception ) {
			return Formula_Result::error( $exception->getMessage(), array() !== $dependencies ? $dependencies : $parsed['dependencies'] );
		} catch ( \Throwable ) {
			return Formula_Result::error( 'formula_syntax_error', array() !== $dependencies ? $dependencies : $parsed['dependencies'] );
		}
	}

	/**
	 * @param array<string, mixed>|Formula_Variables $variables    Variables.
	 * @param array<string, mixed>                   $context      Timezone and server timestamp.
	 * @param array<string, bool>                    $capabilities Explicit formula capabilities.
	 */
	public function evaluate_condition( mixed $source, array|Formula_Variables $variables = array(), array $context = array(), array $capabilities = array() ): Formula_Result {
		$validation = $this->source_validator->validate_expression( $source );
		if ( ! $validation->success ) {
			return $validation;
		}
		if ( ! is_string( $validation->value ) || ! str_starts_with( $validation->value, '=' ) ) {
			return Formula_Result::error( 'formula_syntax_error' );
		}
		$result = $this->evaluate( substr( $validation->value, 1 ), $variables, $context, $capabilities );
		return $result->success && 'boolean' !== $result->type ? Formula_Result::error( 'formula_invalid_result_type', $result->dependencies ) : $result;
	}

	/**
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
	 * @param array<string, bool> $capabilities Explicit formula capabilities.
	 * @return array{success: bool, ast: array<int, mixed>|null, error: string|null, dependencies: array<int, string>}
	 */
	private function parse( mixed $source, array $capabilities = array() ): array {
		$cache_key = null;
		if ( is_string( $source ) ) {
			if ( array() === $capabilities ) {
				$cache_key = "\0" . $source;
			} elseif ( self::VALIDATION_CAPABILITIES === $capabilities ) {
				$cache_key = "8:temporal\0" . $source;
			} elseif ( self::SERVER_VALIDATION_CAPABILITIES === $capabilities ) {
				$cache_key = "17:server_validation8:temporal\0" . $source;
			} else {
				$enabled = array_map( 'strval', array_keys( array_filter( $capabilities, static fn( mixed $flag ): bool => true === $flag ) ) );
				sort( $enabled, SORT_STRING );
				$prefix = '';
				foreach ( $enabled as $cap ) {
					$prefix .= strlen( $cap ) . ':' . $cap;
				}
				$cache_key = $prefix . "\0" . $source;
			}
			if ( isset( self::$parse_cache[ $cache_key ] ) ) {
				return self::$parse_cache[ $cache_key ];
			}
		}

		$this->parsed_dependencies = array();
		$ast                       = null;
		$error                     = null;
		$validation                = $this->source_validator->validate_expression( $source );
		if ( ! $validation->success || ! is_string( $validation->value ) ) {
			$error = $validation->error;
		} else {
			try {
				$this->tokens = $this->tokenize( $validation->value );
				$this->pos    = 0;
				if ( 'e' === $this->tokens[0][0] ) {
					throw new Formula_Exception( 'formula_syntax_error' );
				}
				$parsed_ast = $this->parse_expression( 0, 0 );
				if ( 'e' !== $this->tokens[ $this->pos ][0] ) {
					throw new Formula_Exception( 'formula_syntax_error' );
				}
				$arity_error = false;
				$this->validate_node_calls( $parsed_ast, $capabilities, $arity_error );
				if ( $arity_error ) {
					throw new Formula_Exception( 'formula_invalid_arity' );
				}
				$ast = $parsed_ast;
			} catch ( Formula_Exception $exception ) {
				$error = $exception->getMessage();
			} catch ( \Throwable ) {
				$error = 'formula_syntax_error';
			}
		}

		$result = array(
			'success'      => null === $error,
			'ast'          => $ast,
			'error'        => $error,
			'dependencies' => $this->parsed_dependencies,
		);
		if ( null !== $cache_key ) {
			if ( count( self::$parse_cache ) >= self::PARSE_CACHE_LIMIT ) {
				unset( self::$parse_cache[ array_key_first( self::$parse_cache ) ] );
			}
			self::$parse_cache[ $cache_key ] = $result;
		}
		return $result;
	}

	/** @return array<int, array{0: string, 1: mixed}> */
	private function tokenize( string $source ): array {
		$tokens = array();
		$count  = 0;
		$pos    = 0;
		$len    = strlen( $source );

		while ( $pos < $len ) {
			$ch = $source[ $pos ];
			if ( $ch <= ' ' ) {
				$span = strspn( $source, self::ASCII_WS, $pos );
				if ( $span > 0 ) {
					$pos += $span;
					continue;
				}
			}

			if ( '%' === $ch ) {
				$end = strpos( $source, '%', $pos + 1 );
				if ( false === $end ) {
					throw new Formula_Exception( 'formula_syntax_error' );
				}
				$id = Formula_Variables::trim_identifier( substr( $source, $pos + 1, $end - $pos - 1 ) );
				if ( '' === $id ) {
					throw new Formula_Exception( 'formula_syntax_error' );
				}
				if ( ! in_array( $id, $this->parsed_dependencies, true ) ) {
					$this->parsed_dependencies[] = $id;
				}
				$token = array( 'v', $id );
				$pos   = $end + 1;
			} elseif ( "'" === $ch || '"' === $ch ) {
				$value = '';
				++$pos;
				while ( $pos < $len ) {
					$span   = strcspn( $source, $ch . '\\', $pos );
					$value .= substr( $source, $pos, $span );
					$pos   += $span;
					if ( $pos >= $len ) {
						throw new Formula_Exception( 'formula_syntax_error' );
					}
					if ( $ch === $source[ $pos ] ) {
						++$pos;
						break;
					}
					$esc = $source[ $pos + 1 ] ?? '';
					if ( $ch !== $esc && '\\' !== $esc ) {
						throw new Formula_Exception( 'formula_syntax_error' );
					}
					$value .= $esc;
					$pos   += 2;
					if ( $pos >= $len ) {
						throw new Formula_Exception( 'formula_syntax_error' );
					}
				}
				if ( $pos > $len || $ch !== $source[ $pos - 1 ] ) {
					throw new Formula_Exception( 'formula_syntax_error' );
				}
				$token = array( 's', $value );
			} elseif ( ( $ch >= '0' && $ch <= '9' ) || '.' === $ch ) {
				$span = '.' === $ch ? 1 + strspn( $source, self::ASCII_DIGITS, $pos + 1 ) : strspn( $source, self::ASCII_DIGITS, $pos );
				if ( '.' === $ch && 1 === $span ) {
					throw new Formula_Exception( 'formula_syntax_error' );
				}
				if ( '.' !== $ch && $pos + $span < $len && '.' === $source[ $pos + $span ] ) {
					$span += 1 + strspn( $source, self::ASCII_DIGITS, $pos + $span + 1 );
				}
				$token = array( 'n', (float) substr( $source, $pos, $span ) );
				$pos  += $span;
			} elseif ( ( $ch >= 'a' && $ch <= 'z' ) || ( $ch >= 'A' && $ch <= 'Z' ) || '_' === $ch ) {
				$span = strspn( $source, self::ASCII_IDENT, $pos );
				if ( $pos + $span < $len && ord( $source[ $pos + $span ] ) >= 0x80 && 1 === preg_match( '/\G[\p{L}_][\p{L}\p{N}_]*/u', $source, $m, 0, $pos ) ) {
					$span = strlen( $m[0] );
				}
				$token = array( 'i', substr( $source, $pos, $span ) );
				$pos  += $span;
			} elseif ( ord( $ch ) >= 0x80 ) {
				if ( 1 === preg_match( '/\G[' . Formula_Variables::UNICODE_WHITESPACE . ']+/u', $source, $m, 0, $pos ) ) {
					$pos += strlen( $m[0] );
					continue;
				}
				if ( 1 !== preg_match( '/\G[\p{L}_][\p{L}\p{N}_]*/u', $source, $m, 0, $pos ) ) {
					throw new Formula_Exception( 'formula_syntax_error' );
				}
				$token = array( 'i', $m[0] );
				$pos  += strlen( $m[0] );
			} elseif ( $pos + 1 < $len && isset( self::PRECEDENCE[ $ch . $source[ $pos + 1 ] ] ) ) {
				$token = array( 'o', $ch . $source[ $pos + 1 ] );
				$pos  += 2;
			} elseif ( isset( self::PRECEDENCE[ $ch ] ) || '!' === $ch ) {
				$token = array( 'o', $ch );
				++$pos;
			} elseif ( '(' === $ch || ')' === $ch || ',' === $ch ) {
				$token = array( $ch, null );
				++$pos;
			} else {
				throw new Formula_Exception( 'formula_syntax_error' );
			}

			$tokens[] = $token;
			if ( ++$count > self::TOKEN_LIMIT ) {
				throw new Formula_Exception( 'formula_too_many_tokens' );
			}
		}

		$tokens[] = array( 'e', null );
		return $tokens;
	}

	/** @return array<int, mixed> */
	private function parse_expression( int $min_prec, int $depth ): array {
		if ( $depth > self::NESTING_LIMIT ) {
			throw new Formula_Exception( 'formula_nesting_too_deep' );
		}
		$left = $this->parse_prefix( $depth );
		while ( 'o' === $this->tokens[ $this->pos ][0] ) {
			$op   = (string) $this->tokens[ $this->pos ][1];
			$prec = self::PRECEDENCE[ $op ] ?? -1;
			if ( $prec < $min_prec ) {
				break;
			}
			++$this->pos;
			$left = array( $prec < 10 ? 'log' : ( 10 === $prec ? 'cmp' : 'bin' ), $op, $left, $this->parse_expression( $prec + 1, $depth ) );
		}
		return $left;
	}

	/** @return array<int, mixed> */
	private function parse_prefix( int $depth ): array {
		$token = $this->tokens[ $this->pos++ ];
		if ( '(' === $token[0] ) {
			$expr = $this->parse_expression( 0, $depth + 1 );
			if ( ')' !== $this->tokens[ $this->pos++ ][0] ) {
				throw new Formula_Exception( 'formula_syntax_error' );
			}
			return $expr;
		}
		if ( 'i' === $token[0] ) {
			$raw  = (string) $token[1];
			$name = ctype_print( $raw ) ? strtolower( $raw ) : mb_strtolower( $raw, 'UTF-8' );
			if ( 'true' === $name || 'false' === $name ) {
				return array( 'bool', 'true' === $name );
			}
			if ( '(' !== $this->tokens[ $this->pos++ ][0] ) {
				throw new Formula_Exception( 'formula_syntax_error' );
			}
			$args = array();
			if ( ')' !== $this->tokens[ $this->pos ][0] ) {
				do {
					$args[] = $this->parse_expression( 0, $depth + 1 );
					if ( count( $args ) > self::ARGUMENT_LIMIT ) {
						throw new Formula_Exception( 'formula_too_many_arguments' );
					}
					if ( ',' !== $this->tokens[ $this->pos ][0] ) {
						break;
					}
					++$this->pos;
				} while ( true );
			}
			if ( ')' !== $this->tokens[ $this->pos++ ][0] ) {
				throw new Formula_Exception( 'formula_syntax_error' );
			}
			return array( 'call', $name, $args );
		}
		return match ( $token[0] ) {
			'n'     => array( 'num', $token[1] ),
			's'     => array( 'str', $token[1] ),
			'v'     => array( 'var', $token[1] ),
			'o'     => ( '+' === $token[1] || '-' === $token[1] || '!' === $token[1] )
				? array( 'un', $token[1], $this->parse_expression( 40, $depth + 1 ) )
				: throw new Formula_Exception( 'formula_syntax_error' ),
			default => throw new Formula_Exception( 'formula_syntax_error' ),
		};
	}

	/**
	 * @param array<int, mixed>   $node         AST node.
	 * @param array<string, bool> $capabilities Explicit formula capabilities.
	 */
	private function validate_node_calls( array $node, array $capabilities, bool &$arity_error ): void {
		if ( 'call' === $node[0] ) {
			$spec = self::FUNCTIONS[ $node[1] ] ?? null;
			if ( null === $spec || ( isset( $spec[2] ) && true !== ( $capabilities[ $spec[2] ] ?? false ) ) ) {
				throw new Formula_Exception( 'formula_unknown_function' );
			}
			$count = count( $node[2] );
			if ( $count < $spec[0] || $count > $spec[1] ) {
				$arity_error = true;
			}
			foreach ( $node[2] as $arg ) {
				$this->validate_node_calls( $arg, $capabilities, $arity_error );
			}
		} elseif ( 'un' === $node[0] ) {
			$this->validate_node_calls( $node[2], $capabilities, $arity_error );
		} elseif ( 'bin' === $node[0] || 'cmp' === $node[0] || 'log' === $node[0] ) {
			$this->validate_node_calls( $node[2], $capabilities, $arity_error );
			$this->validate_node_calls( $node[3], $capabilities, $arity_error );
		}
	}

	/**
	 * @param array<int, mixed>                                                                    $node          AST node.
	 * @param array<string, array{found: bool, key: string|null, value: mixed, error: string|null}> $resolved_vars Pre-resolved variables.
	 * @param array<string, mixed>                                                                 $context       Clock context.
	 * @return FormulaValue
	 */
	private function evaluate_node( array $node, array $resolved_vars, array $context ): array {
		switch ( $node[0] ) {
			case 'num':
				return array( 'number', $this->checked_number( (float) $node[1] ), 0 );
			case 'str':
				return array( 'string', (string) $node[1], self::F_STR );
			case 'bool':
				return $node[1] ? self::V_TRUE : self::V_FALSE;
			case 'var':
				$resolved = $resolved_vars[ (string) $node[1] ] ?? null;
				if ( null === $resolved || ! $resolved['found'] ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable internal code; never rendered here.
					throw new Formula_Exception( null !== $resolved && is_string( $resolved['error'] ) ? $resolved['error'] : 'formula_unknown_variable' );
				}
				return $this->scalar( $resolved['value'] );
			case 'un':
				$arg = $this->evaluate_node( $node[2], $resolved_vars, $context );
				if ( '!' === $node[1] ) {
					return $this->truthy( $arg ) ? self::V_FALSE : self::V_TRUE;
				}
				$num = $this->numeric( $arg );
				return array( 'number', $this->checked_number( '-' === $node[1] ? -$num : $num ), 0 );
			case 'cmp':
				return $this->compare( (string) $node[1], $this->evaluate_node( $node[2], $resolved_vars, $context ), $this->evaluate_node( $node[3], $resolved_vars, $context ) ) ? self::V_TRUE : self::V_FALSE;
			case 'log':
				$left = $this->truthy( $this->evaluate_node( $node[2], $resolved_vars, $context ) );
				if ( ( '&&' === $node[1] && ! $left ) || ( '||' === $node[1] && $left ) ) {
					return $left ? self::V_TRUE : self::V_FALSE;
				}
				return $this->truthy( $this->evaluate_node( $node[3], $resolved_vars, $context ) ) ? self::V_TRUE : self::V_FALSE;
			case 'bin':
				$left  = $this->evaluate_node( $node[2], $resolved_vars, $context );
				$right = $this->evaluate_node( $node[3], $resolved_vars, $context );
				if ( '+' === $node[1] ) {
					$this->reject_list( $left );
					$this->reject_list( $right );
					if ( self::F_STR !== $left[2] && self::F_STR !== $right[2] ) {
						$a = $this->try_numeric( $left );
						$b = null !== $a ? $this->try_numeric( $right ) : null;
						if ( null !== $a && null !== $b ) {
							return array( 'number', $this->checked_number( $a + $b ), 0 );
						}
					}
					return array( 'string', $this->checked_string( $this->canonical( $left ) . $this->canonical( $right ) ), self::F_STR );
				}
				$a = $this->numeric( $left );
				$b = $this->numeric( $right );
				if ( '/' === $node[1] && 0.0 === $b ) {
					throw new Formula_Exception( 'formula_division_by_zero' );
				}
				$val = match ( $node[1] ) {
					'-'     => $a - $b,
					'*'     => $a * $b,
					'/'     => $a / $b,
					default => throw new Formula_Exception( 'formula_syntax_error' ),
				};
				return array( 'number', $this->checked_number( $val ), 0 );
			default:
				return $this->evaluate_call( (string) $node[1], $node[2], $resolved_vars, $context );
		}
	}

	/**
	 * @param array<int, array<int, mixed>>                                                        $raw_args      Argument AST nodes.
	 * @param array<string, array{found: bool, key: string|null, value: mixed, error: string|null}> $resolved_vars Pre-resolved variables.
	 * @param array<string, mixed>                                                                 $context       Clock context.
	 * @return FormulaValue
	 */
	private function evaluate_call( string $name, array $raw_args, array $resolved_vars, array $context ): array {
		if ( 'if' === $name ) {
			return $this->evaluate_node( $raw_args[ $this->truthy( $this->evaluate_node( $raw_args[0], $resolved_vars, $context ) ) ? 1 : 2 ], $resolved_vars, $context );
		}
		$args = array();
		foreach ( $raw_args as $arg ) {
			$args[] = $this->evaluate_node( $arg, $resolved_vars, $context );
		}

		return match ( $name ) {
			'length' => match ( true ) {
				'string' === $args[0][0] && self::F_NUM !== $args[0][2] => array( 'number', ( '' === $args[0][1] || ctype_print( $args[0][1] ) ) ? strlen( $args[0][1] ) : mb_strlen( $args[0][1], 'UTF-8' ), 0 ),
				'list' === $args[0][0]                                  => array( 'number', count( $args[0][1] ), 0 ),
				default                                                 => throw new Formula_Exception( 'formula_invalid_type' ),
			},
			'equals' => $this->eval_equals( $args[0], $args[1], $args[2] ),
			'isemail', 'isphone', 'isurl', 'isinteger', 'isdate', 'istime', 'isdecimal',
			'iswordpressusername', 'iswordpressusernameavailable', 'iswordpressemailavailable'
				=> $this->eval_string_pred( $name, $args[0] ),
			'comparedates', 'comparetimes' => $this->eval_compare_temporal( $name, $args[0], $args[1] ),
			'today', 'now'                 => array( 'string', $this->context_parts( $context )[ 'today' === $name ? 'date' : 'time' ], self::F_STR ),
			'adddays', 'addweeks', 'addmonths', 'addyears' => $this->eval_add_date( $name, $args[0], $args[1] ),
			'addminutes', 'addhours'       => $this->eval_add_time( $name, $args[0], $args[1] ),
			'isempty', 'isnotempty'        => 'invalid' === $args[0][0]
				? throw new Formula_Exception( 'formula_invalid_type' )
				: ( ( ( 'isempty' === $name ) === ( 'list' === $args[0][0] ? array() === $args[0][1] : ( 'string' === $args[0][0] && '' === $args[0][1] ) ) ) ? self::V_TRUE : self::V_FALSE ),
			'contains', 'notcontains'      => $this->eval_contains( $name, $args[0], $args[1] ),
			'startswith', 'endswith'       => 'string' === $args[0][0] && 'string' === $args[1][0]
				? ( ( 'startswith' === $name ? str_starts_with( $args[0][1], $args[1][1] ) : str_ends_with( $args[0][1], $args[1][1] ) ) ? self::V_TRUE : self::V_FALSE )
				: throw new Formula_Exception( 'formula_invalid_type' ),
			'tolower', 'toupper'           => $this->eval_case( $name, $args[0] ),
			'round', 'floor', 'ceil', 'abs', 'max', 'min', 'sum', 'avg' => $this->eval_math( $name, $args ),
			default => throw new Formula_Exception( 'formula_unknown_function' ),
		};
	}

	/**
	 * @param FormulaValue $a Left.
	 * @param FormulaValue $b Right.
	 * @param FormulaValue $i Insensitive flag.
	 * @return FormulaBoolean
	 */
	private function eval_equals( array $a, array $b, array $i ): array {
		if ( 'boolean' !== $i[0] ) {
			throw new Formula_Exception( 'formula_invalid_type' );
		}
		if ( ! $i[1] ) {
			return $this->exact_equals( $a, $b ) ? self::V_TRUE : self::V_FALSE;
		}
		if ( 'string' !== $a[0] || self::F_NUM === $a[2] || 'string' !== $b[0] || self::F_NUM === $b[2] ) {
			throw new Formula_Exception( 'formula_invalid_type' );
		}
		$eq = ( '' === $a[1] || ctype_print( $a[1] ) ) && ( '' === $b[1] || ctype_print( $b[1] ) )
			? 0 === strcasecmp( $a[1], $b[1] )
			: mb_convert_case( $a[1], MB_CASE_FOLD, 'UTF-8' ) === mb_convert_case( $b[1], MB_CASE_FOLD, 'UTF-8' );
		return $eq ? self::V_TRUE : self::V_FALSE;
	}

	/**
	 * @param FormulaValue $candidate Candidate string.
	 * @return FormulaBoolean
	 */
	private function eval_string_pred( string $name, array $candidate ): array {
		if ( 'string' !== $candidate[0] || self::F_NUM === $candidate[2] ) {
			return self::V_FALSE;
		}
		$v  = $candidate[1];
		$ok = match ( $name ) {
			'isemail'                      => 1 === preg_match( '/^[^\s@]+@[^\s@.]+(?:\.[^\s@.]+)+$/u', $v ),
			'isphone'                      => strlen( (string) preg_replace( '/\D+/', '', $v ) ) >= 5,
			'isurl'                        => $this->looks_like_url( $v ),
			'isinteger'                    => 1 === preg_match( '/^(?:0|-?[1-9]\d*)$/D', $v ) && strlen( ltrim( $v, '-' ) ) <= 15,
			'isdate'                       => null !== $this->date_parts( $v ),
			'istime'                       => null !== $this->time_minutes( $v ),
			'isdecimal'                    => 1 === preg_match( '/^(?:0|-?[1-9]\d*(?:\.\d*[1-9])?|0\.\d*[1-9])$/D', $v ) && strlen( ltrim( str_replace( array( '-', '.' ), '', $v ), '0' ) ) <= 15 && strlen( explode( '.', $v, 2 )[1] ?? '' ) <= 15,
			'iswordpressusername'          => strlen( $v ) <= 60 && 1 === preg_match( '/^[A-Za-z0-9_.@-]+(?: [A-Za-z0-9_.@-]+)*$/D', $v ),
			'iswordpressusernameavailable' => false === username_exists( $v ),
			default                        => false === email_exists( $v ),
		};
		return $ok ? self::V_TRUE : self::V_FALSE;
	}

	/**
	 * @param FormulaValue $left  Left date/time.
	 * @param FormulaValue $right Right date/time.
	 * @return FormulaNumber
	 */
	private function eval_compare_temporal( string $name, array $left, array $right ): array {
		if ( 'string' !== $left[0] || 'string' !== $right[0] ) {
			throw new Formula_Exception( 'formula_invalid_type' );
		}
		$a = 'comparedates' === $name ? ( null !== $this->date_parts( $left[1] ) ? $left[1] : null ) : $this->time_minutes( $left[1] );
		$b = 'comparedates' === $name ? ( null !== $this->date_parts( $right[1] ) ? $right[1] : null ) : $this->time_minutes( $right[1] );
		if ( null === $a || null === $b ) {
			throw new Formula_Exception( 'formula_invalid_type' );
		}
		return array( 'number', $a <=> $b, 0 );
	}

	/**
	 * @param FormulaValue $source Date string.
	 * @param FormulaValue $delta  Integral delta.
	 * @return FormulaString
	 */
	private function eval_add_date( string $name, array $source, array $delta ): array {
		$date = 'string' === $source[0] ? $this->date_parts( $source[1] ) : null;
		if ( null === $date ) {
			throw new Formula_Exception( 'formula_invalid_type' );
		}
		$step = $this->integral_delta( $delta );
		if ( 'adddays' === $name || 'addweeks' === $name ) {
			$days = 'addweeks' === $name ? $step * 7 : $step;
			$y    = $date[0] - ( $date[1] <= 2 ? 1 : 0 );
			$era  = (int) floor( $y / 400 );
			$yoe  = $y - $era * 400;
			$doy  = intdiv( 153 * ( $date[1] + ( $date[1] > 2 ? -3 : 9 ) ) + 2, 5 ) + $date[2] - 1;
			$ser  = $era * 146097 + $yoe * 365 + intdiv( $yoe, 4 ) - intdiv( $yoe, 100 ) + $doy + $days;
			if ( abs( $days ) > self::MAX_SAFE_INTEGER || abs( $ser ) > self::MAX_SAFE_INTEGER ) {
				throw new Formula_Exception( 'formula_invalid_type' );
			}
			$era   = (int) floor( $ser / 146097 );
			$doe   = $ser - $era * 146097;
			$yoe   = intdiv( $doe - intdiv( $doe, 1460 ) + intdiv( $doe, 36524 ) - intdiv( $doe, 146096 ), 365 );
			$doy   = $doe - ( 365 * $yoe + intdiv( $yoe, 4 ) - intdiv( $yoe, 100 ) );
			$mp    = intdiv( 5 * $doy + 2, 153 );
			$day   = $doy - intdiv( 153 * $mp + 2, 5 ) + 1;
			$month = $mp + ( $mp < 10 ? 3 : -9 );
			$year  = $yoe + $era * 400 + ( $month <= 2 ? 1 : 0 );
		} else {
			$md = 'addyears' === $name ? $step * 12 : $step;
			$mi = $date[0] * 12 + $date[1] - 1 + $md;
			if ( abs( $md ) > self::MAX_SAFE_INTEGER || abs( $mi ) > self::MAX_SAFE_INTEGER ) {
				throw new Formula_Exception( 'formula_invalid_type' );
			}
			$year  = (int) floor( $mi / 12 );
			$month = ( ( $mi % 12 ) + 12 ) % 12 + 1;
			$leap  = 2 === $month && 0 === $year % 4 && ( 0 !== $year % 100 || 0 === $year % 400 );
			$day   = min( $date[2], self::MONTH_DAYS[ $month ] + ( $leap ? 1 : 0 ) );
		}
		if ( $year < 1 || $year > 9999 ) {
			throw new Formula_Exception( 'formula_invalid_type' );
		}
		return array( 'string', sprintf( '%04d-%02d-%02d', $year, $month, $day ), self::F_STR );
	}

	/**
	 * @param FormulaValue $source Time string.
	 * @param FormulaValue $delta  Integral delta.
	 * @return FormulaString
	 */
	private function eval_add_time( string $name, array $source, array $delta ): array {
		$minutes = 'string' === $source[0] ? $this->time_minutes( $source[1] ) : null;
		if ( null === $minutes ) {
			throw new Formula_Exception( 'formula_invalid_type' );
		}
		$delta_min = $this->integral_delta( $delta ) * ( 'addhours' === $name ? 60 : 1 );
		if ( abs( $delta_min ) > self::MAX_SAFE_INTEGER || abs( $minutes + $delta_min ) > self::MAX_SAFE_INTEGER ) {
			throw new Formula_Exception( 'formula_invalid_type' );
		}
		$wrapped = ( ( ( $minutes + $delta_min ) % 1440 ) + 1440 ) % 1440;
		return array( 'string', sprintf( '%02d:%02d', intdiv( $wrapped, 60 ), $wrapped % 60 ), self::F_STR );
	}

	/**
	 * @param FormulaValue $haystack List or string.
	 * @param FormulaValue $needle   Search value.
	 * @return FormulaBoolean
	 */
	private function eval_contains( string $name, array $haystack, array $needle ): array {
		if ( 'list' === $haystack[0] ) {
			$this->reject_list( $needle );
			$found = false;
			foreach ( $haystack[1] as $item ) {
				if ( $this->compare( '==', $item, $needle ) ) {
					$found = true;
					break;
				}
			}
		} elseif ( 'string' === $haystack[0] && 'string' === $needle[0] ) {
			$found = str_contains( $haystack[1], $needle[1] );
		} else {
			throw new Formula_Exception( 'formula_invalid_type' );
		}
		return ( 'contains' === $name ? $found : ! $found ) ? self::V_TRUE : self::V_FALSE;
	}

	/**
	 * @param FormulaValue $arg Input value.
	 * @return FormulaString
	 */
	private function eval_case( string $name, array $arg ): array {
		$text = $this->canonical( $arg );
		$out  = ( '' === $text || ctype_print( $text ) )
			? ( 'tolower' === $name ? strtolower( $text ) : strtoupper( $text ) )
			: ( 'tolower' === $name ? mb_strtolower( $text, 'UTF-8' ) : mb_strtoupper( $text, 'UTF-8' ) );
		return array( 'string', $this->checked_string( $out ), self::F_STR );
	}

	/**
	 * @param array<int, FormulaValue> $args Arguments.
	 * @return FormulaNumber
	 */
	private function eval_math( string $name, array $args ): array {
		$nums = array();
		foreach ( $args as $item ) {
			$nums[] = $this->numeric( $item );
		}
		if ( array() === $nums ) {
			throw new Formula_Exception( 'formula_invalid_arity' );
		}
		if ( 'round' === $name ) {
			$prec = $nums[1] ?? 0.0;
			if ( floor( $prec ) !== $prec || $prec < -12 || $prec > 12 ) {
				throw new Formula_Exception( 'formula_invalid_round_precision' );
			}
			return array( 'number', $this->round_half_away( $nums[0], (int) $prec ), 0 );
		}
		if ( 'sum' === $name || 'avg' === $name ) {
			$total = 0.0;
			foreach ( $nums as $n ) {
				$total = (float) $this->checked_number( $total + $n );
			}
			return array( 'number', $this->checked_number( 'sum' === $name ? $total : $total / count( $nums ) ), 0 );
		}
		$val = match ( $name ) {
			'floor' => floor( $nums[0] ),
			'ceil'  => ceil( $nums[0] ),
			'abs'   => abs( $nums[0] ),
			'max'   => max( $nums ),
			default => min( $nums ),
		};
		return array( 'number', $this->checked_number( $val ), 0 );
	}

	/** @return FormulaValue */
	private function scalar( mixed $value ): array {
		if ( is_string( $value ) || null === $value ) {
			return array( 'string', (string) $value, 0 );
		}
		if ( is_bool( $value ) ) {
			return $value ? self::V_TRUE : self::V_FALSE;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return array( 'number', $this->checked_number( (float) $value ), 0 );
		}
		if ( is_array( $value ) ) {
			if ( array_is_list( $value ) ) {
				$items = array();
				foreach ( $value as $item ) {
					if ( is_string( $item ) ) {
						$items[] = array( 'string', $item, 0 );
					} elseif ( is_bool( $item ) ) {
						$items[] = $item ? self::V_TRUE : self::V_FALSE;
					} elseif ( is_int( $item ) || ( is_float( $item ) && is_finite( $item ) ) ) {
						$items[] = array( 'number', $this->checked_number( (float) $item ), 0 );
					} else {
						throw new Formula_Exception( 'formula_invalid_type' );
					}
				}
				return array( 'list', $items, 0 );
			}
			if ( 2 === count( $value ) && 'numeric' === ( $value['type'] ?? null ) && is_string( $value['value'] ?? null ) && null !== $this->parse_numeric_string( $value['value'] ) ) {
				return array( 'string', $value['value'], self::F_NUM );
			}
			return self::V_INVALID;
		}
		return is_object( $value ) ? self::V_INVALID : throw new Formula_Exception( 'formula_non_numeric' );
	}

	/**
	 * @param FormulaValue $item Evaluated value.
	 * @phpstan-assert FormulaScalar $item
	 */
	private function reject_list( array $item ): void {
		if ( 'list' === $item[0] || 'invalid' === $item[0] ) {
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
		if ( floor( $value ) === $value ) {
			if ( abs( $value ) > self::MAX_SAFE_INTEGER ) {
				throw new Formula_Exception( 'formula_unsafe_integer' );
			}
			return (int) $value;
		}
		return $value;
	}

	private function round_half_away( float $value, int $precision ): float|int {
		if ( 0 === $precision && floor( $value ) === $value ) {
			return $this->checked_number( $value );
		}
		$serialized = wp_json_encode( abs( $value ), JSON_PRESERVE_ZERO_FRACTION );
		if ( ! is_string( $serialized ) ) {
			throw new Formula_Exception( 'formula_non_finite' );
		}
		$parts  = explode( 'e', strtolower( $serialized ) );
		$dec    = explode( '.', $parts[0], 2 );
		$whole  = $dec[0];
		$frac   = $dec[1] ?? '';
		$digits = ltrim( $whole . $frac, '0' );
		$digits = '' === $digits ? '0' : $digits;
		$exp    = strlen( $whole ) + ( isset( $parts[1] ) ? (int) $parts[1] : 0 ) - strlen( $whole . $frac ) + $precision;

		if ( $exp >= 0 ) {
			$rounded = $digits . str_repeat( '0', $exp );
		} else {
			$cut     = strlen( $digits ) + $exp;
			$rounded = $cut > 0 ? substr( $digits, 0, $cut ) : '0';
			if ( ( $cut >= 0 ? ( $digits[ $cut ] ?? '0' ) : '0' ) >= '5' ) {
				$pos = strlen( $rounded ) - 1;
				while ( $pos >= 0 && '9' === $rounded[ $pos ] ) {
					$rounded[ $pos ] = '0';
					--$pos;
				}
				$rounded = $pos < 0 ? '1' . $rounded : substr_replace( $rounded, (string) ( (int) $rounded[ $pos ] + 1 ), $pos, 1 );
			}
		}
		$result = (float) ( $rounded . 'e' . (string) -$precision );
		return $this->checked_number( $value < 0 ? -$result : $result );
	}

	/** @param FormulaValue $item Evaluated value. */
	private function try_numeric( array $item ): ?float {
		if ( 'number' === $item[0] ) {
			return (float) $item[1];
		}
		if ( 'string' !== $item[0] ) {
			return null;
		}
		if ( '' === $item[1] ) {
			return 0.0;
		}
		$trimmed = $this->parse_numeric_string( $item[1] );
		return null === $trimmed ? null : (float) $this->checked_number( (float) $trimmed );
	}

	/** @param FormulaValue $item Evaluated value. */
	private function numeric( array $item ): float {
		$this->reject_list( $item );
		$num = $this->try_numeric( $item );
		return null !== $num ? $num : throw new Formula_Exception( 'formula_non_numeric' );
	}

	private function parse_numeric_string( string $value ): ?string {
		$trimmed = Formula_Variables::trim_identifier( $value );
		return '' !== $trimmed && ( ctype_digit( $trimmed ) || 1 === preg_match( '/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/D', $trimmed ) ) ? $trimmed : null;
	}

	/** @param FormulaValue $item Evaluated value. */
	private function canonical( array $item ): string {
		$this->reject_list( $item );
		return match ( $item[0] ) {
			'boolean' => $item[1] ? 'true' : 'false',
			'number'  => self::format_number( $item[1] ),
			default   => $item[1],
		};
	}

	private function checked_string( string $value ): string {
		if ( strlen( $value ) > self::OUTPUT_LENGTH && mb_strlen( $value, 'UTF-8' ) > self::OUTPUT_LENGTH ) {
			throw new Formula_Exception( 'formula_output_too_long' );
		}
		return $value;
	}

	/** @param FormulaValue $item Evaluated value. */
	private function truthy( array $item ): bool {
		$this->reject_list( $item );
		if ( 'boolean' === $item[0] ) {
			return $item[1];
		}
		if ( 'number' === $item[0] ) {
			return 0.0 !== (float) $item[1];
		}
		$trimmed = '' !== $item[1] ? $this->parse_numeric_string( $item[1] ) : null;
		return '' !== $item[1] && ( null === $trimmed || 0.0 !== (float) $trimmed );
	}

	/**
	 * @param FormulaValue $left  Left value.
	 * @param FormulaValue $right Right value.
	 */
	private function compare( string $operator, array $left, array $right ): bool {
		$this->reject_list( $left );
		$this->reject_list( $right );
		if ( ( 'number' === $left[0] && 'number' === $right[0] ) || ( 'boolean' === $left[0] && 'boolean' === $right[0] ) ) {
			$cmp = $left[1] <=> $right[1];
		} elseif (
			( 'number' === $left[0] || ( 'string' === $left[0] && ( '' === $left[1] || null !== $this->parse_numeric_string( $left[1] ) ) ) )
			&& ( 'number' === $right[0] || ( 'string' === $right[0] && ( '' === $right[1] || null !== $this->parse_numeric_string( $right[1] ) ) ) )
		) {
			$cmp = $this->compare_canonical_decimals( $left, $right );
		} else {
			$a = $this->canonical( $left );
			$b = $this->canonical( $right );
			if ( '==' === $operator || '!=' === $operator ) {
				return '==' === $operator ? $a === $b : $a !== $b;
			}
			$cmp = $this->compare_utf16( $a, $b );
		}
		return match ( $operator ) {
			'=='    => 0 === $cmp,
			'!='    => 0 !== $cmp,
			'<'     => $cmp < 0,
			'<='    => $cmp <= 0,
			'>'     => $cmp > 0,
			'>='    => $cmp >= 0,
			default => throw new Formula_Exception( 'formula_syntax_error' ),
		};
	}

	/**
	 * @param FormulaValue $left  Left value.
	 * @param FormulaValue $right Right value.
	 */
	private function compare_canonical_decimals( array $left, array $right ): int {
		list( $a_neg, $a_int, $a_frac ) = $this->canonical_decimal_parts( $left );
		list( $b_neg, $b_int, $b_frac ) = $this->canonical_decimal_parts( $right );
		if ( $a_neg !== $b_neg ) {
			return $a_neg ? -1 : 1;
		}
		$cmp = strlen( $a_int ) <=> strlen( $b_int );
		if ( 0 === $cmp ) {
			$cmp = strcmp( $a_int, $b_int ) <=> 0;
		}
		if ( 0 === $cmp ) {
			$w   = max( strlen( $a_frac ), strlen( $b_frac ) );
			$cmp = strcmp( str_pad( $a_frac, $w, '0' ), str_pad( $b_frac, $w, '0' ) ) <=> 0;
		}
		return $a_neg ? -$cmp : $cmp;
	}

	/**
	 * @param FormulaValue $item Evaluated numeric value.
	 * @return array{0: bool, 1: string, 2: string}
	 */
	private function canonical_decimal_parts( array $item ): array {
		if ( 'number' === $item[0] ) {
			$source = self::format_number( $item[1] );
		} elseif ( 'string' === $item[0] ) {
			$source = '' === $item[1] ? '0' : ( $this->parse_numeric_string( $item[1] ) ?? throw new Formula_Exception( 'formula_non_numeric' ) );
		} else {
			throw new Formula_Exception( 'formula_non_numeric' );
		}
		$negative = '-' === $source[0];
		$source   = strtolower( ltrim( $source, '+-' ) );
		if ( str_contains( $source, 'e' ) && 1 === preg_match( '/^(\d+)(?:\.(\d*))?e([+-]?\d+)$/D', $source, $sci ) ) {
			$source = self::expand_decimal( $sci[1] . $sci[2], strlen( $sci[1] ) + (int) $sci[3] );
		}
		$parts = explode( '.', $source, 2 );
		$int   = ltrim( '' === $parts[0] ? '0' : $parts[0], '0' );
		$int   = '' === $int ? '0' : $int;
		$frac  = rtrim( $parts[1] ?? '', '0' );
		return array( $negative && ( '0' !== $int || '' !== $frac ), $int, $frac );
	}

	private static function expand_decimal( string $digits, int $decimal_pos ): string {
		if ( $decimal_pos <= 0 ) {
			return '0.' . str_repeat( '0', -$decimal_pos ) . $digits;
		}
		return $decimal_pos >= strlen( $digits )
			? $digits . str_repeat( '0', $decimal_pos - strlen( $digits ) )
			: substr( $digits, 0, $decimal_pos ) . '.' . substr( $digits, $decimal_pos );
	}

	/**
	 * @param FormulaValue $left  Left value.
	 * @param FormulaValue $right Right value.
	 */
	private function exact_equals( array $left, array $right ): bool {
		if ( 'number' === $left[0] && 'number' === $right[0] ) {
			return (float) $left[1] === (float) $right[1];
		}
		if ( ( 'number' === $left[0] || self::F_NUM === $left[2] ) && ( 'number' === $right[0] || self::F_NUM === $right[2] ) ) {
			return 0 === $this->compare_canonical_decimals( $left, $right );
		}
		if ( $left[0] !== $right[0] ) {
			return false;
		}
		if ( 'list' !== $left[0] ) {
			return $left[1] === $right[1];
		}
		if ( count( $left[1] ) !== count( $right[1] ) ) {
			return false;
		}
		foreach ( $left[1] as $index => $item ) {
			if ( ! $this->exact_equals( $item, $right[1][ $index ] ) ) {
				return false;
			}
		}
		return true;
	}

	/** @return array{0: int, 1: int, 2: int}|null */
	private function date_parts( string $value ): ?array {
		if ( 10 !== strlen( $value ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m ) ) {
			return null;
		}
		return (int) $m[1] >= 1 && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? array( (int) $m[1], (int) $m[2], (int) $m[3] ) : null;
	}

	private function time_minutes( string $value ): ?int {
		if ( 5 !== strlen( $value ) || 1 !== preg_match( '/^(\d{2}):(\d{2})$/D', $value, $m ) ) {
			return null;
		}
		return (int) $m[1] < 24 && (int) $m[2] < 60 ? (int) $m[1] * 60 + (int) $m[2] : null;
	}

	/** @param FormulaValue $item Delta value. */
	private function integral_delta( array $item ): int {
		$value = $this->numeric( $item );
		return floor( $value ) === $value && abs( $value ) <= self::MAX_SAFE_INTEGER ? (int) $value : throw new Formula_Exception( 'formula_invalid_type' );
	}

	private function looks_like_url( string $value ): bool {
		if ( 1 === preg_match( '/\s/u', $value ) ) {
			return false;
		}
		if ( 1 === preg_match( '#^https?://#i', $value ) ) {
			$candidate = $value;
		} elseif ( str_contains( $value, '://' ) || ( 1 === preg_match( '/^([a-z][a-z0-9+.-]*):/i', $value, $s ) && ! str_contains( $s[1], '.' ) ) ) {
			return false;
		} else {
			$candidate = 'https://' . $value;
		}
		if ( 1 !== preg_match( '~^https?://([^/?#]*)~i', $candidate, $m ) ) {
			return false;
		}
		$at        = strrpos( $m[1], '@' );
		$host_port = false === $at ? $m[1] : substr( $m[1], $at + 1 );
		if ( '' === $host_port || '[' === $host_port[0] ) {
			return false;
		}
		$colon = strrpos( $host_port, ':' );
		$host  = false !== $colon ? substr( $host_port, 0, $colon ) : $host_port;
		$port  = false !== $colon ? substr( $host_port, $colon + 1 ) : null;
		if ( '' === $host || ! ctype_print( $host ) || ( null !== $port && ( ! ctype_digit( $port ) || (int) $port < 1 || (int) $port > 65535 ) ) ) {
			return false;
		}
		$valid_host = 1 === preg_match( '/^[0-9.]+$/D', $host )
			? false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 )
			: 1 === preg_match( '#^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$#iD', $host );
		$parsed     = $valid_host ? wp_parse_url( $candidate ) : false;
		return is_array( $parsed ) && isset( $parsed['scheme'], $parsed['host'] ) && in_array( strtolower( (string) $parsed['scheme'] ), array( 'http', 'https' ), true );
	}

	/**
	 * @param array<string, mixed> $context Evaluation clock context.
	 * @return array{date: string, time: string}
	 */
	private function context_parts( array $context ): array {
		$timezone  = $context['timezone'] ?? null;
		$timestamp = $context['serverTimestamp'] ?? null;
		if ( ! is_string( $timezone ) || ! is_string( $timestamp ) ) {
			throw new Formula_Exception( 'formula_invalid_type' );
		}
		$cache_key = $timezone . "\0" . $timestamp;
		if ( isset( self::$context_cache[ $cache_key ] ) ) {
			return self::$context_cache[ $cache_key ];
		}
		if ( null === self::$timezones ) {
			self::$timezones = array_fill_keys( timezone_identifiers_list( DateTimeZone::ALL_WITH_BC ), true );
			unset( self::$timezones['Factory'] );
		}
		if (
			( ! isset( self::$timezones[ $timezone ] ) && 1 !== preg_match( '/^[+-](?:[01]\d|2[0-3]):[0-5]\d$/D', $timezone ) )
			|| 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(Z|[+-](\d{2}):(\d{2}))$/D', $timestamp, $m )
			|| null === $this->date_parts( $m[1] . '-' . $m[2] . '-' . $m[3] )
			|| (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59
			|| ( 'Z' !== $m[7] && ( (int) $m[8] > 23 || (int) $m[9] > 59 ) )
		) {
			throw new Formula_Exception( 'formula_invalid_type' );
		}
		try {
			$local = ( new DateTimeImmutable( $timestamp ) )->setTimezone( new DateTimeZone( $timezone ) );
		} catch ( \Throwable ) {
			throw new Formula_Exception( 'formula_invalid_type' );
		}
		$year = (int) $local->format( 'Y' );
		if ( $year < 1 || $year > 9999 ) {
			throw new Formula_Exception( 'formula_invalid_type' );
		}
		if ( count( self::$context_cache ) >= 32 ) {
			unset( self::$context_cache[ array_key_first( self::$context_cache ) ] );
		}
		self::$context_cache[ $cache_key ] = array(
			'date' => $local->format( 'Y-m-d' ),
			'time' => $local->format( 'H:i' ),
		);
		return self::$context_cache[ $cache_key ];
	}

	private function compare_utf16( string $left, string $right ): int {
		if ( ( '' === $left || ctype_print( $left ) ) && ( '' === $right || ctype_print( $right ) ) ) {
			return strcmp( $left, $right ) <=> 0;
		}
		if ( ! mb_check_encoding( $left, 'UTF-8' ) || ! mb_check_encoding( $right, 'UTF-8' ) ) {
			throw new Formula_Exception( 'formula_invalid_source' );
		}
		return strcmp( mb_convert_encoding( $left, 'UTF-16BE', 'UTF-8' ), mb_convert_encoding( $right, 'UTF-16BE', 'UTF-8' ) ) <=> 0;
	}
}
