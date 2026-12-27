/**
 * Restricted formula parser, evaluator, inspector, and template resolver.
 *
 * Formula values are inert scalar data. This module never evaluates source as
 * JavaScript or reads properties from supplied values.
 *
 * @package
 */

import { foldFormulaIdentifier } from './formula-variables';

const LIMITS = Object.freeze( {
	expressionLength: 4096,
	templateLength: 20000,
	tokens: 512,
	nestingDepth: 32,
	argumentsPerCall: 50,
	templateSegments: 100,
	outputLength: 100000,
	roundPrecisionMin: -12,
	roundPrecisionMax: 12,
} );

const FUNCTIONS = new Map( [
	[ 'max', { min: 1, max: LIMITS.argumentsPerCall } ],
	[ 'min', { min: 1, max: LIMITS.argumentsPerCall } ],
	[ 'round', { min: 1, max: 2 } ],
	[ 'floor', { min: 1, max: 1 } ],
	[ 'ceil', { min: 1, max: 1 } ],
	[ 'avg', { min: 1, max: LIMITS.argumentsPerCall } ],
	[ 'sum', { min: 1, max: LIMITS.argumentsPerCall } ],
	[ 'abs', { min: 1, max: 1 } ],
	[ 'tolower', { min: 1, max: 1 } ],
	[ 'toupper', { min: 1, max: 1 } ],
	[ 'if', { min: 3, max: 3 } ],
	[ 'contains', { min: 2, max: 2 } ],
	[ 'notcontains', { min: 2, max: 2 } ],
	[ 'isempty', { min: 1, max: 1 } ],
	[ 'isnotempty', { min: 1, max: 1 } ],
	[ 'startswith', { min: 2, max: 2 } ],
	[ 'endswith', { min: 2, max: 2 } ],
	[ 'length', { min: 1, max: 1 } ],
	[ 'equals', { min: 3, max: 3 } ],
	[ 'isemail', { min: 1, max: 1 } ],
	[ 'isphone', { min: 1, max: 1 } ],
	[ 'isurl', { min: 1, max: 1 } ],
	[ 'isinteger', { min: 1, max: 1 } ],
	[ 'isdate', { min: 1, max: 1 } ],
	[ 'istime', { min: 1, max: 1 } ],
	[ 'isdecimal', { min: 1, max: 1 } ],
	[ 'iswordpressusername', { min: 1, max: 1 } ],
	[ 'comparedates', { min: 2, max: 2 } ],
	[ 'comparetimes', { min: 2, max: 2 } ],
	[ 'today', { min: 0, max: 0 } ],
	[ 'now', { min: 0, max: 0 } ],
	[ 'adddays', { min: 2, max: 2 } ],
	[ 'addweeks', { min: 2, max: 2 } ],
	[ 'addmonths', { min: 2, max: 2 } ],
	[ 'addyears', { min: 2, max: 2 } ],
	[ 'addminutes', { min: 2, max: 2 } ],
	[ 'addhours', { min: 2, max: 2 } ],
] );

const PARSE_CACHE_LIMIT = 512;

const INFIX = new Map( [
	[ '||', { precedence: 1, type: 'logical' } ],
	[ '&&', { precedence: 5, type: 'logical' } ],
	[ '==', { precedence: 10, type: 'comparison' } ],
	[ '!=', { precedence: 10, type: 'comparison' } ],
	[ '<', { precedence: 10, type: 'comparison' } ],
	[ '<=', { precedence: 10, type: 'comparison' } ],
	[ '>', { precedence: 10, type: 'comparison' } ],
	[ '>=', { precedence: 10, type: 'comparison' } ],
	[ '+', { precedence: 20, type: 'binary' } ],
	[ '-', { precedence: 20, type: 'binary' } ],
	[ '*', { precedence: 30, type: 'binary' } ],
	[ '/', { precedence: 30, type: 'binary' } ],
] );

class FormulaError extends Error {
	constructor( code ) {
		super( code );
		this.code = code;
	}
}

const lengthOf = ( value ) => Array.from( value ).length;

const validSource = ( source, limit ) => {
	if ( typeof source !== 'string' ) {
		throw new FormulaError( 'formula_invalid_source' );
	}
	for ( let index = 0; index < source.length; index += 1 ) {
		const code = source.charCodeAt( index );
		const supportedWhitespace = [ 0x09, 0x0a, 0x0d ].includes( code );
		if (
			( code <= 0x1f && ! supportedWhitespace ) ||
			( code >= 0x7f && code <= 0x9f ) ||
			( code >= 0xd800 &&
				code <= 0xdbff &&
				( index + 1 >= source.length ||
					source.charCodeAt( index + 1 ) < 0xdc00 ||
					source.charCodeAt( index + 1 ) > 0xdfff ) ) ||
			( code >= 0xdc00 &&
				code <= 0xdfff &&
				( index === 0 ||
					source.charCodeAt( index - 1 ) < 0xd800 ||
					source.charCodeAt( index - 1 ) > 0xdbff ) )
		) {
			throw new FormulaError( 'formula_invalid_source' );
		}
	}
	if ( lengthOf( source ) > limit ) {
		throw new FormulaError( 'formula_source_too_long' );
	}
	return source;
};

const unique = ( values ) => {
	const seen = new Set();
	return values.filter( ( value ) => {
		if ( seen.has( value ) ) {
			return false;
		}
		seen.add( value );
		return true;
	} );
};

const tokenize = ( source ) => {
	const tokens = [];
	const dependencies = [];
	let position = 0;
	const add = ( type, value = null ) => {
		tokens.push( { type, value } );
		if ( tokens.length > LIMITS.tokens ) {
			throw new FormulaError( 'formula_too_many_tokens' );
		}
	};

	try {
		while ( position < source.length ) {
			const character = source[ position ];
			if ( /\s/u.test( character ) ) {
				position += 1;
				continue;
			}

			if ( character === '%' ) {
				const end = source.indexOf( '%', position + 1 );
				if ( end === -1 ) {
					throw new FormulaError( 'formula_syntax_error' );
				}
				const identifier = source.slice( position + 1, end ).trim();
				if ( ! identifier ) {
					throw new FormulaError( 'formula_syntax_error' );
				}
				dependencies.push( identifier );
				add( 'variable', identifier );
				position = end + 1;
				continue;
			}

			if ( character === "'" || character === '"' ) {
				const quote = character;
				let value = '';
				let closed = false;
				position += 1;
				while ( position < source.length ) {
					const current = source[ position ];
					if ( current === quote ) {
						closed = true;
						position += 1;
						break;
					}
					if ( current === '\\' ) {
						const escaped = source[ position + 1 ];
						if ( escaped !== quote && escaped !== '\\' ) {
							throw new FormulaError( 'formula_syntax_error' );
						}
						value += escaped;
						position += 2;
						continue;
					}
					value += current;
					position += 1;
				}
				if ( ! closed ) {
					throw new FormulaError( 'formula_syntax_error' );
				}
				add( 'string', value );
				continue;
			}

			const number = source
				.slice( position )
				.match( /^(?:\d+(?:\.\d*)?|\.\d+)/u );
			if ( number ) {
				add( 'number', number[ 0 ] );
				position += number[ 0 ].length;
				continue;
			}

			const identifier = source
				.slice( position )
				.match( /^[\p{L}_][\p{L}\p{N}_]*/u );
			if ( identifier ) {
				add( 'identifier', identifier[ 0 ] );
				position += identifier[ 0 ].length;
				continue;
			}

			const pair = source.slice( position, position + 2 );
			if ( [ '==', '!=', '<=', '>=', '&&', '||' ].includes( pair ) ) {
				add( 'operator', pair );
				position += 2;
				continue;
			}
			if ( [ '+', '-', '*', '/', '<', '>', '!' ].includes( character ) ) {
				add( 'operator', character );
				position += 1;
				continue;
			}
			if ( character === '(' ) {
				add( 'leftParen' );
				position += 1;
				continue;
			}
			if ( character === ')' ) {
				add( 'rightParen' );
				position += 1;
				continue;
			}
			if ( character === ',' ) {
				add( 'comma' );
				position += 1;
				continue;
			}
			throw new FormulaError( 'formula_syntax_error' );
		}
	} catch ( error ) {
		if ( error instanceof FormulaError ) {
			error.dependencies = unique( dependencies );
		}
		throw error;
	}

	return { tokens, dependencies: unique( dependencies ) };
};

class Parser {
	constructor( tokens ) {
		this.tokens = tokens;
		this.position = 0;
	}

	current() {
		return this.tokens[ this.position ] || { type: 'end', value: null };
	}

	take() {
		const token = this.current();
		this.position += 1;
		return token;
	}

	expect( type ) {
		if ( this.current().type !== type ) {
			throw new FormulaError( 'formula_syntax_error' );
		}
		return this.take();
	}

	parse() {
		if ( this.tokens.length === 0 ) {
			throw new FormulaError( 'formula_syntax_error' );
		}
		const ast = this.expression( 0, 0 );
		if ( this.current().type !== 'end' ) {
			throw new FormulaError( 'formula_syntax_error' );
		}
		return ast;
	}

	expression( minimumPrecedence, depth ) {
		if ( depth > LIMITS.nestingDepth ) {
			throw new FormulaError( 'formula_nesting_too_deep' );
		}
		let left = this.prefix( depth );
		while ( this.current().type === 'operator' ) {
			const definition = INFIX.get( this.current().value );
			if ( ! definition || definition.precedence < minimumPrecedence ) {
				break;
			}
			const operator = this.take().value;
			const right = this.expression( definition.precedence + 1, depth );
			left = {
				type: definition.type,
				operator,
				left,
				right,
			};
		}
		return left;
	}

	prefix( depth ) {
		const token = this.take();
		if ( token.type === 'number' ) {
			return {
				type: 'literal',
				value: Number( token.value ),
				literalType: 'number',
			};
		}
		if ( token.type === 'string' ) {
			return {
				type: 'literal',
				value: token.value,
				literalType: 'string',
			};
		}
		if ( token.type === 'variable' ) {
			return { type: 'variable', identifier: token.value };
		}
		if (
			token.type === 'operator' &&
			[ '+', '-', '!' ].includes( token.value )
		) {
			return {
				type: 'unary',
				operator: token.value,
				argument: this.expression( 40, depth + 1 ),
			};
		}
		if ( token.type === 'leftParen' ) {
			const expression = this.expression( 0, depth + 1 );
			this.expect( 'rightParen' );
			return expression;
		}
		if ( token.type === 'identifier' ) {
			const normalized = token.value.toLowerCase();
			if ( normalized === 'true' || normalized === 'false' ) {
				return {
					type: 'literal',
					value: normalized === 'true',
					literalType: 'boolean',
				};
			}
			if ( this.current().type !== 'leftParen' ) {
				throw new FormulaError( 'formula_syntax_error' );
			}
			this.take();
			const args = [];
			if ( this.current().type !== 'rightParen' ) {
				do {
					args.push( this.expression( 0, depth + 1 ) );
					if ( args.length > LIMITS.argumentsPerCall ) {
						throw new FormulaError( 'formula_too_many_arguments' );
					}
					if ( this.current().type !== 'comma' ) {
						break;
					}
					this.take();
				} while ( true );
			}
			this.expect( 'rightParen' );
			return { type: 'call', name: normalized, arguments: args };
		}
		throw new FormulaError( 'formula_syntax_error' );
	}
}

const walkCalls = ( node, callback ) => {
	if ( node.type === 'call' ) {
		callback( node );
		node.arguments.forEach( ( argument ) =>
			walkCalls( argument, callback )
		);
		return;
	}
	if ( node.type === 'unary' ) {
		walkCalls( node.argument, callback );
		return;
	}
	if (
		node.type === 'binary' ||
		node.type === 'comparison' ||
		node.type === 'logical'
	) {
		walkCalls( node.left, callback );
		walkCalls( node.right, callback );
	}
};

const validateCalls = ( node, capabilities = {} ) => {
	walkCalls( node, ( call ) => {
		if (
			! FUNCTIONS.has( call.name ) ||
			( [ 'today', 'now' ].includes( call.name ) &&
				capabilities.temporal !== true )
		) {
			throw new FormulaError( 'formula_unknown_function' );
		}
	} );
	walkCalls( node, ( call ) => {
		const definition = FUNCTIONS.get( call.name );
		if (
			call.arguments.length < definition.min ||
			call.arguments.length > definition.max
		) {
			throw new FormulaError( 'formula_invalid_arity' );
		}
	} );
};

const normalizedCapabilityKey = ( capabilities ) =>
	JSON.stringify(
		capabilities && typeof capabilities === 'object'
			? Object.keys( capabilities )
					.filter( ( key ) => capabilities[ key ] === true )
					.sort()
			: []
	);

const deepFreeze = ( value ) => {
	if ( ! value || typeof value !== 'object' || Object.isFrozen( value ) ) {
		return value;
	}
	Object.values( value ).forEach( deepFreeze );
	return Object.freeze( value );
};

const cacheParseResult = ( cache, key, result ) => {
	const immutable = deepFreeze( result );
	if ( cache === null || key === null ) {
		return immutable;
	}
	if ( cache.size >= PARSE_CACHE_LIMIT ) {
		cache.delete( cache.keys().next().value );
	}
	cache.set( key, immutable );
	return immutable;
};

const parseResult = ( source, capabilities = {}, cache = null ) => {
	const cacheKey =
		typeof source === 'string'
			? `${ normalizedCapabilityKey( capabilities ) }\u0000${ source }`
			: null;
	if ( cache !== null && cacheKey !== null && cache.has( cacheKey ) ) {
		return cache.get( cacheKey );
	}

	let dependencies = [];
	try {
		validSource( source, LIMITS.expressionLength );
		const tokenized = tokenize( source );
		dependencies = tokenized.dependencies;
		const ast = new Parser( tokenized.tokens ).parse();
		validateCalls( ast, capabilities );
		return cacheParseResult( cache, cacheKey, {
			success: true,
			ast,
			error: null,
			dependencies,
		} );
	} catch ( error ) {
		if ( error instanceof FormulaError && error.dependencies ) {
			dependencies = error.dependencies;
		}
		return cacheParseResult( cache, cacheKey, {
			success: false,
			ast: null,
			error:
				error instanceof FormulaError
					? error.code
					: 'formula_syntax_error',
			dependencies,
		} );
	}
};

/**
 * Parse formula source into the closed abstract syntax tree.
 *
 * @param {unknown} source       Formula source.
 * @param {Object}  capabilities Explicit formula capabilities.
 * @return {{success: boolean, ast: Object|null, error: string|null, dependencies: string[]}} Parse result.
 */
export const parseFormula = ( source, capabilities = {} ) =>
	parseResult( source, capabilities );

/**
 * Inspect syntax and dependencies without evaluating values.
 *
 * @param {unknown}  source       Formula source.
 * @param {Object}   capabilities Explicit formula capabilities.
 * @param {Map|null} cache        Controller-owned parse cache.
 * @return {{dependencies: string[], error: string|null}} Inspection result.
 */
const inspectFormulaWithCache = ( source, capabilities = {}, cache = null ) => {
	const parsed = parseResult( source, capabilities, cache );
	return { dependencies: parsed.dependencies, error: parsed.error };
};

export const inspectFormula = ( source, capabilities = {} ) =>
	inspectFormulaWithCache( source, capabilities );

const failure = ( error, dependencies = [] ) => ( {
	success: false,
	value: null,
	type: null,
	error,
	dependencies,
} );

const success = ( value, dependencies, type = typeof value ) => ( {
	success: true,
	value,
	type,
	error: null,
	dependencies,
} );

const normalizeNumber = ( value ) => ( Object.is( value, -0 ) ? 0 : value );

const checkedNumber = ( value ) => {
	if ( ! Number.isFinite( value ) ) {
		throw new FormulaError( 'formula_non_finite' );
	}
	const normalized = normalizeNumber( value );
	if (
		Number.isInteger( normalized ) &&
		! Number.isSafeInteger( normalized )
	) {
		throw new FormulaError( 'formula_unsafe_integer' );
	}
	return normalized;
};

const scalar = ( value, stringIntent = false ) => {
	if ( value === null || typeof value === 'undefined' ) {
		return { type: 'string', value: '', stringIntent: false };
	}
	if ( typeof value === 'number' ) {
		return {
			type: 'number',
			value: checkedNumber( value ),
			stringIntent: false,
		};
	}
	if ( typeof value === 'boolean' ) {
		return { type: 'boolean', value, stringIntent: false };
	}
	if ( typeof value === 'string' ) {
		return { type: 'string', value, stringIntent, numericScalar: false };
	}
	if ( Array.isArray( value ) ) {
		const keys = Object.keys( value );
		if (
			keys.length !== value.length ||
			! keys.every( ( key, index ) => key === String( index ) )
		) {
			return { type: 'invalid', value: null, stringIntent: false };
		}
		return {
			type: 'list',
			value: value.map( ( item ) => {
				if (
					typeof item !== 'string' &&
					typeof item !== 'number' &&
					typeof item !== 'boolean'
				) {
					throw new FormulaError( 'formula_invalid_type' );
				}
				if ( typeof item === 'number' && ! Number.isFinite( item ) ) {
					throw new FormulaError( 'formula_invalid_type' );
				}
				return scalar( item );
			} ),
			stringIntent: false,
		};
	}
	if ( typeof value === 'object' ) {
		if (
			Object.keys( value ).length === 2 &&
			value.type === 'numeric' &&
			typeof value.value === 'string' &&
			numericString( value.value )
		) {
			return {
				type: 'string',
				value: value.value,
				stringIntent: false,
				numericScalar: true,
			};
		}
		return { type: 'invalid', value: null, stringIntent: false };
	}
	throw new FormulaError( 'formula_non_numeric' );
};

const rejectList = ( item ) => {
	if ( item.type === 'list' || item.type === 'invalid' ) {
		throw new FormulaError( 'formula_invalid_type' );
	}
	return item;
};

const numericString = ( value ) =>
	/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/u.test( value.trim() );

const numeric = ( item ) => {
	rejectList( item );
	if ( item.type === 'boolean' ) {
		throw new FormulaError( 'formula_non_numeric' );
	}
	if ( item.type === 'number' ) {
		return checkedNumber( item.value );
	}
	if ( item.value === '' ) {
		return 0;
	}
	if ( ! numericString( item.value ) ) {
		throw new FormulaError( 'formula_non_numeric' );
	}
	return checkedNumber( Number( item.value.trim() ) );
};

const canBeNumeric = ( item ) => {
	rejectList( item );
	if ( item.type === 'boolean' ) {
		return false;
	}
	return (
		item.type === 'number' ||
		item.value === '' ||
		numericString( item.value )
	);
};

const canonical = ( item ) => {
	rejectList( item );
	if ( item.type === 'boolean' ) {
		return item.value ? 'true' : 'false';
	}
	if ( item.type === 'number' ) {
		return String( normalizeNumber( item.value ) );
	}
	return item.value;
};

const canonicalDecimal = ( item ) => {
	let source;
	if ( item.type === 'number' ) {
		source = String( normalizeNumber( item.value ) );
	} else if ( item.type === 'string' && item.value === '' ) {
		source = '0';
	} else if ( item.type === 'string' && numericString( item.value ) ) {
		source = item.value.trim();
	} else {
		throw new FormulaError( 'formula_non_numeric' );
	}
	const negative = source.startsWith( '-' );
	source = source.replace( /^[+-]/u, '' ).toLowerCase();
	const scientific = source.match( /^(\d+)(?:\.(\d*))?e([+-]?\d+)$/u );
	if ( scientific ) {
		const digits = `${ scientific[ 1 ] }${ scientific[ 2 ] || '' }`;
		const decimalIndex = scientific[ 1 ].length + Number( scientific[ 3 ] );
		if ( decimalIndex <= 0 ) {
			source = `0.${ '0'.repeat( -decimalIndex ) }${ digits }`;
		} else if ( decimalIndex >= digits.length ) {
			source = `${ digits }${ '0'.repeat(
				decimalIndex - digits.length
			) }`;
		} else {
			source = `${ digits.slice( 0, decimalIndex ) }.${ digits.slice(
				decimalIndex
			) }`;
		}
	}
	let [ integer, fraction = '' ] = source.split( '.' );
	integer = ( integer || '0' ).replace( /^0+(?=\d)/u, '' ) || '0';
	fraction = fraction.replace( /0+$/u, '' );
	const zero = integer === '0' && fraction === '';
	return {
		negative: negative && ! zero,
		integer,
		fraction,
	};
};

const compareCanonicalDecimals = ( left, right ) => {
	const a = canonicalDecimal( left );
	const b = canonicalDecimal( right );
	if ( a.negative !== b.negative ) {
		return a.negative ? -1 : 1;
	}
	let order = Math.sign( a.integer.length - b.integer.length );
	if ( order === 0 ) {
		order = compareDigitStrings( a.integer, b.integer );
	}
	if ( order === 0 ) {
		const width = Math.max( a.fraction.length, b.fraction.length );
		const leftFraction = a.fraction.padEnd( width, '0' );
		const rightFraction = b.fraction.padEnd( width, '0' );
		order = compareDigitStrings( leftFraction, rightFraction );
	}
	return a.negative ? -order : order;
};

const compareDigitStrings = ( left, right ) => {
	if ( left === right ) {
		return 0;
	}
	return left < right ? -1 : 1;
};

const exactEquals = ( left, right ) => {
	if (
		( left.type === 'number' || left.numericScalar ) &&
		( right.type === 'number' || right.numericScalar )
	) {
		return compareCanonicalDecimals( left, right ) === 0;
	}
	if ( left.type !== right.type ) {
		return false;
	}
	if ( left.type === 'list' ) {
		return (
			left.value.length === right.value.length &&
			left.value.every( ( item, index ) =>
				exactEquals( item, right.value[ index ] )
			)
		);
	}
	return left.value === right.value;
};

const checkedString = ( value ) => {
	if ( lengthOf( value ) > LIMITS.outputLength ) {
		throw new FormulaError( 'formula_output_too_long' );
	}
	return value;
};

const encodeRfc3986 = ( value ) => {
	try {
		return encodeURIComponent( value ).replace(
			/[!'()*]/gu,
			( character ) =>
				`%${ character.charCodeAt( 0 ).toString( 16 ).toUpperCase() }`
		);
	} catch {
		throw new FormulaError( 'formula_invalid_source' );
	}
};

const truthy = ( item ) => {
	rejectList( item );
	if ( item.type === 'boolean' ) {
		return item.value;
	}
	if ( item.type === 'number' ) {
		return normalizeNumber( item.value ) !== 0;
	}
	if ( item.value === '' ) {
		return false;
	}
	return numericString( item.value )
		? Number( item.value.trim() ) !== 0
		: true;
};

const objectResolver = ( variables ) => {
	let entries = [];
	if ( variables instanceof Map ) {
		entries = Array.from( variables.entries() );
	} else if (
		variables &&
		typeof variables === 'object' &&
		! Array.isArray( variables )
	) {
		entries = Object.entries( variables );
	}
	const normalized = new Map();
	entries.forEach( ( [ key, value ] ) => {
		const folded = foldFormulaIdentifier( key );
		if ( ! normalized.has( folded ) ) {
			normalized.set( folded, { key, value } );
		}
	} );
	return {
		resolve: ( identifier ) => {
			const match = normalized.get( foldFormulaIdentifier( identifier ) );
			return match
				? {
						found: true,
						key: match.key,
						value: match.value,
						error: null,
					}
				: {
						found: false,
						key: null,
						value: null,
						error: 'formula_unknown_variable',
					};
		},
	};
};

const asResolver = ( variables ) =>
	variables && typeof variables.resolve === 'function'
		? variables
		: objectResolver( variables );

const compare = ( operator, left, right ) => {
	rejectList( left );
	rejectList( right );
	let leftValue;
	let rightValue;
	if ( canBeNumeric( left ) && canBeNumeric( right ) ) {
		const order = compareCanonicalDecimals( left, right );
		if ( operator === '==' ) {
			return order === 0;
		}
		if ( operator === '!=' ) {
			return order !== 0;
		}
		if ( operator === '<' ) {
			return order < 0;
		}
		if ( operator === '<=' ) {
			return order <= 0;
		}
		if ( operator === '>' ) {
			return order > 0;
		}
		return order >= 0;
	} else if ( left.type === 'boolean' && right.type === 'boolean' ) {
		leftValue = left.value;
		rightValue = right.value;
	} else {
		leftValue = canonical( left );
		rightValue = canonical( right );
	}
	if ( operator === '==' ) {
		return leftValue === rightValue;
	}
	if ( operator === '!=' ) {
		return leftValue !== rightValue;
	}
	if ( operator === '<' ) {
		return leftValue < rightValue;
	}
	if ( operator === '<=' ) {
		return leftValue <= rightValue;
	}
	if ( operator === '>' ) {
		return leftValue > rightValue;
	}
	return leftValue >= rightValue;
};

const foldWithoutTrimming = ( value ) => {
	let folded = value;
	for ( let pass = 0; pass < 3; pass += 1 ) {
		const next = Array.from( folded )
			.map( ( codePoint ) =>
				codePoint === '\u0131'
					? codePoint
					: codePoint.toUpperCase().toLowerCase()
			)
			.join( '' );
		if ( next === folded ) {
			return next;
		}
		folded = next;
	}
	return folded;
};

const isCanonicalInteger = ( value ) =>
	typeof value === 'string' &&
	/^(?:0|-[1-9]\d*|[1-9]\d*)$/u.test( value ) &&
	value.replace( /^-/u, '' ).length <= 15;

const isCanonicalDecimal = ( value ) => {
	if (
		typeof value !== 'string' ||
		! /^(?:0|-[1-9]\d*(?:\.\d*[1-9])?|[1-9]\d*(?:\.\d*[1-9])?|0\.\d*[1-9])$/u.test(
			value
		)
	) {
		return false;
	}
	const unsigned = value.replace( /^-/u, '' );
	const [ integer, fraction = '' ] = unsigned.split( '.' );
	const significant = `${ integer }${ fraction }`.replace( /^0+/u, '' );
	return significant.length <= 15 && fraction.length <= 15;
};

const dateParts = ( value ) => {
	if ( typeof value !== 'string' ) {
		return null;
	}
	const match = value.match( /^(\d{4})-(\d{2})-(\d{2})$/u );
	if ( ! match ) {
		return null;
	}
	const year = Number( match[ 1 ] );
	const month = Number( match[ 2 ] );
	if ( year < 1 || month < 1 || month > 12 ) {
		return null;
	}
	const day = Number( match[ 3 ] );
	const leap = year % 4 === 0 && ( year % 100 !== 0 || year % 400 === 0 );
	const monthDays = [
		31,
		leap ? 29 : 28,
		31,
		30,
		31,
		30,
		31,
		31,
		30,
		31,
		30,
		31,
	];
	return day >= 1 && day <= monthDays[ month - 1 ]
		? { year, month, day }
		: null;
};

const timeMinutes = ( value ) => {
	if ( typeof value !== 'string' || ! /^\d{2}:\d{2}$/u.test( value ) ) {
		return null;
	}
	const [ hour, minute ] = value.split( ':' ).map( Number );
	return hour < 24 && minute < 60 ? hour * 60 + minute : null;
};

const daysFromCivil = ( year, month, day ) => {
	const adjustedYear = year - ( month <= 2 ? 1 : 0 );
	const era = Math.floor( adjustedYear / 400 );
	const yearOfEra = adjustedYear - era * 400;
	const adjustedMonth = month + ( month > 2 ? -3 : 9 );
	const dayOfYear = Math.floor( ( 153 * adjustedMonth + 2 ) / 5 ) + day - 1;
	return (
		era * 146097 +
		yearOfEra * 365 +
		Math.floor( yearOfEra / 4 ) -
		Math.floor( yearOfEra / 100 ) +
		dayOfYear
	);
};

const civilFromDays = ( serial ) => {
	const era = Math.floor( serial / 146097 );
	const dayOfEra = serial - era * 146097;
	const yearOfEra = Math.floor(
		( dayOfEra -
			Math.floor( dayOfEra / 1460 ) +
			Math.floor( dayOfEra / 36524 ) -
			Math.floor( dayOfEra / 146096 ) ) /
			365
	);
	let year = yearOfEra + era * 400;
	const dayOfYear =
		dayOfEra -
		( 365 * yearOfEra +
			Math.floor( yearOfEra / 4 ) -
			Math.floor( yearOfEra / 100 ) );
	const monthPrime = Math.floor( ( 5 * dayOfYear + 2 ) / 153 );
	const day = dayOfYear - Math.floor( ( 153 * monthPrime + 2 ) / 5 ) + 1;
	const month = monthPrime + ( monthPrime < 10 ? 3 : -9 );
	year += month <= 2 ? 1 : 0;
	return { year, month, day };
};

const formatDate = ( { year, month, day } ) =>
	`${ String( year ).padStart( 4, '0' ) }-${ String( month ).padStart(
		2,
		'0'
	) }-${ String( day ).padStart( 2, '0' ) }`;

const formatTime = ( minutes ) => {
	const wrapped = ( ( minutes % 1440 ) + 1440 ) % 1440;
	return `${ String( Math.floor( wrapped / 60 ) ).padStart(
		2,
		'0'
	) }:${ String( wrapped % 60 ).padStart( 2, '0' ) }`;
};

const integralDelta = ( item ) => {
	const value = numeric( item );
	if ( ! Number.isSafeInteger( value ) ) {
		throw new FormulaError( 'formula_invalid_type' );
	}
	return value;
};

const looksLikeEmail = ( value ) =>
	/^[^\s@]+@[^\s@.]+(?:\.[^\s@.]+)+$/u.test( value );

const looksLikeUrl = ( value ) => {
	if ( /\s/u.test( value ) ) {
		return false;
	}
	let candidate = value;
	if ( ! /^https?:\/\//iu.test( candidate ) ) {
		if ( candidate.includes( '://' ) ) {
			return false;
		}
		const scheme = candidate.match( /^([a-z][a-z0-9+.-]*):/iu );
		if ( scheme && ! scheme[ 1 ].includes( '.' ) ) {
			return false;
		}
		candidate = `https://${ candidate }`;
	}
	const authorityMatch = candidate.match( /^https?:\/\/([^/?#]*)/iu );
	if ( ! authorityMatch ) {
		return false;
	}
	let hostPort = authorityMatch[ 1 ];
	hostPort = hostPort.slice( hostPort.lastIndexOf( '@' ) + 1 );
	if ( hostPort === '' || hostPort.startsWith( '[' ) ) {
		return false;
	}
	let host = hostPort;
	let port = null;
	const colon = hostPort.lastIndexOf( ':' );
	if ( colon >= 0 ) {
		host = hostPort.slice( 0, colon );
		port = hostPort.slice( colon + 1 );
	}
	if ( host === '' || /[^\x00-\x7f]/u.test( host ) ) {
		return false;
	}
	if (
		port !== null &&
		( ! /^\d+$/u.test( port ) ||
			Number( port ) < 1 ||
			Number( port ) > 65535 )
	) {
		return false;
	}
	if ( /^[0-9.]+$/u.test( host ) ) {
		const octets = host.split( '.' );
		if (
			octets.length !== 4 ||
			! octets.every(
				( octet ) =>
					/^\d+$/u.test( octet ) &&
					Number( octet ) <= 255 &&
					String( Number( octet ) ) === octet
			)
		) {
			return false;
		}
	} else if (
		! /^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/iu.test(
			host
		)
	) {
		return false;
	}
	try {
		const parsed = new URL( candidate );
		return parsed.protocol === 'http:' || parsed.protocol === 'https:';
	} catch {
		return false;
	}
};

const fixedOffsetMinutes = ( timezone ) => {
	const match = /^([+-])((?:[01]\d|2[0-3])):([0-5]\d)$/u.exec( timezone );
	if ( ! match ) {
		return null;
	}
	const minutes = Number( match[ 2 ] ) * 60 + Number( match[ 3 ] );
	return match[ 1 ] === '-' ? -minutes : minutes;
};

const validatedContext = ( context ) => {
	if ( ! context || typeof context.timezone !== 'string' ) {
		throw new FormulaError( 'formula_invalid_type' );
	}
	const timestamp =
		typeof context.serverTimestamp === 'string'
			? context.serverTimestamp
			: '';
	const match =
		/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(Z|[+-](\d{2}):(\d{2}))$/u.exec(
			timestamp
		);
	if (
		! match ||
		dateParts( `${ match[ 1 ] }-${ match[ 2 ] }-${ match[ 3 ] }` ) ===
			null ||
		Number( match[ 4 ] ) > 23 ||
		Number( match[ 5 ] ) > 59 ||
		Number( match[ 6 ] ) > 59 ||
		( match[ 7 ] !== 'Z' &&
			( Number( match[ 8 ] ) > 23 || Number( match[ 9 ] ) > 59 ) )
	) {
		throw new FormulaError( 'formula_invalid_type' );
	}
	const instant = new Date( timestamp );
	if ( Number.isNaN( instant.getTime() ) ) {
		throw new FormulaError( 'formula_invalid_type' );
	}
	const offsetMinutes = fixedOffsetMinutes( context.timezone );
	if ( offsetMinutes !== null ) {
		return { instant, offsetMinutes };
	}
	try {
		new Intl.DateTimeFormat( 'en-GB', { timeZone: context.timezone } );
	} catch {
		throw new FormulaError( 'formula_invalid_type' );
	}
	return { instant, offsetMinutes: null };
};

const contextParts = ( context ) => {
	const validated = validatedContext( context );
	if ( validated.offsetMinutes !== null ) {
		const local = new Date(
			validated.instant.getTime() + validated.offsetMinutes * 60000
		);
		const year = local.getUTCFullYear();
		if ( year < 1 || year > 9999 ) {
			throw new FormulaError( 'formula_invalid_type' );
		}
		return {
			year: String( year ).padStart( 4, '0' ),
			month: String( local.getUTCMonth() + 1 ).padStart( 2, '0' ),
			day: String( local.getUTCDate() ).padStart( 2, '0' ),
			hour: String( local.getUTCHours() ).padStart( 2, '0' ),
			minute: String( local.getUTCMinutes() ).padStart( 2, '0' ),
		};
	}
	try {
		const parts = new Intl.DateTimeFormat( 'en-GB', {
			timeZone: context.timezone,
			year: 'numeric',
			month: '2-digit',
			day: '2-digit',
			hour: '2-digit',
			minute: '2-digit',
			hourCycle: 'h23',
			era: 'short',
		} ).formatToParts( validated.instant );
		const local = Object.fromEntries(
			parts
				.filter( ( part ) => part.type !== 'literal' )
				.map( ( part ) => [ part.type, part.value ] )
		);
		const year = Number( local.year );
		if (
			local.era !== 'AD' ||
			! Number.isInteger( year ) ||
			year < 1 ||
			year > 9999
		) {
			throw new FormulaError( 'formula_invalid_type' );
		}
		return local;
	} catch {
		throw new FormulaError( 'formula_invalid_type' );
	}
};

/**
 * Derive validation instants from a rendered server baseline and monotonic time.
 *
 * @param {Object}                          context      Rendered formula context.
 * @param {(...args: unknown[]) => unknown} monotonicNow Monotonic elapsed-time reader in milliseconds.
 * @return {{current: ((...args: unknown[]) => unknown)}} Context clock.
 */
export const createFormulaContextClock = ( context, monotonicNow ) => {
	const validated = validatedContext( context );
	if ( typeof monotonicNow !== 'function' ) {
		throw new FormulaError( 'formula_invalid_type' );
	}
	const origin = monotonicNow();
	if ( ! Number.isFinite( origin ) ) {
		throw new FormulaError( 'formula_invalid_type' );
	}
	let elapsed = 0;

	return {
		current: () => {
			const reading = monotonicNow();
			if ( ! Number.isFinite( reading ) ) {
				throw new FormulaError( 'formula_invalid_type' );
			}
			elapsed = Math.max( elapsed, reading - origin );
			const instant = new Date(
				validated.instant.getTime() +
					Math.floor( elapsed / 1000 ) * 1000
			);
			return {
				timezone: context.timezone,
				serverTimestamp: instant.toISOString().replace( '.000Z', 'Z' ),
			};
		},
	};
};

const roundHalfAway = ( value, precision ) => {
	const [ coefficient, sourceExponent = '0' ] = String( Math.abs( value ) )
		.toLowerCase()
		.split( 'e' );
	const [ whole, fraction = '' ] = coefficient.split( '.' );
	const digitText = `${ whole }${ fraction }`;
	const digits = BigInt( digitText );
	const decimalIndex = whole.length + Number( sourceExponent );
	const scaledExponent = decimalIndex - digitText.length + precision;
	let rounded;

	if ( scaledExponent >= 0 ) {
		rounded = digits * 10n ** BigInt( scaledExponent );
	} else {
		const divisor = 10n ** BigInt( -scaledExponent );
		rounded = digits / divisor;
		if ( ( digits % divisor ) * 2n >= divisor ) {
			rounded += 1n;
		}
	}

	const result = Number( `${ rounded }e${ -precision }` );
	return checkedNumber( value < 0 ? -result : result );
};

const evaluateAst = ( node, resolver, canonicalDependencies, context ) => {
	if ( node.type === 'literal' ) {
		return scalar( node.value, node.literalType === 'string' );
	}
	if ( node.type === 'variable' ) {
		const resolved = resolver.resolve( node.identifier );
		if ( ! resolved.found ) {
			throw new FormulaError(
				resolved.error || 'formula_unknown_variable'
			);
		}
		if ( ! canonicalDependencies.includes( resolved.key ) ) {
			canonicalDependencies.push( resolved.key );
		}
		return scalar( resolved.value );
	}
	if ( node.type === 'unary' ) {
		const argument = evaluateAst(
			node.argument,
			resolver,
			canonicalDependencies,
			context
		);
		if ( node.operator === '!' ) {
			return scalar( ! truthy( argument ) );
		}
		const value = numeric( argument );
		return scalar(
			checkedNumber( node.operator === '-' ? -value : value )
		);
	}
	if ( node.type === 'comparison' ) {
		return scalar(
			compare(
				node.operator,
				evaluateAst(
					node.left,
					resolver,
					canonicalDependencies,
					context
				),
				evaluateAst(
					node.right,
					resolver,
					canonicalDependencies,
					context
				)
			)
		);
	}
	if ( node.type === 'logical' ) {
		const left = evaluateAst(
			node.left,
			resolver,
			canonicalDependencies,
			context
		);
		const leftTruthy = truthy( left );
		if ( node.operator === '&&' && ! leftTruthy ) {
			return scalar( false );
		}
		if ( node.operator === '||' && leftTruthy ) {
			return scalar( true );
		}
		return scalar(
			truthy(
				evaluateAst(
					node.right,
					resolver,
					canonicalDependencies,
					context
				)
			)
		);
	}
	if ( node.type === 'binary' ) {
		const left = evaluateAst(
			node.left,
			resolver,
			canonicalDependencies,
			context
		);
		const right = evaluateAst(
			node.right,
			resolver,
			canonicalDependencies,
			context
		);
		if ( node.operator === '+' ) {
			if (
				! left.stringIntent &&
				! right.stringIntent &&
				canBeNumeric( left ) &&
				canBeNumeric( right )
			) {
				return scalar(
					checkedNumber( numeric( left ) + numeric( right ) )
				);
			}
			return scalar(
				checkedString(
					`${ canonical( left ) }${ canonical( right ) }`
				),
				true
			);
		}
		const leftNumber = numeric( left );
		const rightNumber = numeric( right );
		if ( node.operator === '/' && rightNumber === 0 ) {
			throw new FormulaError( 'formula_division_by_zero' );
		}
		let result = leftNumber / rightNumber;
		if ( node.operator === '-' ) {
			result = leftNumber - rightNumber;
		} else if ( node.operator === '*' ) {
			result = leftNumber * rightNumber;
		}
		return scalar( checkedNumber( result ) );
	}

	if ( node.name === 'if' ) {
		const condition = evaluateAst(
			node.arguments[ 0 ],
			resolver,
			canonicalDependencies,
			context
		);
		return evaluateAst(
			node.arguments[ truthy( condition ) ? 1 : 2 ],
			resolver,
			canonicalDependencies,
			context
		);
	}

	const args = node.arguments.map( ( argument ) =>
		evaluateAst( argument, resolver, canonicalDependencies, context )
	);
	if ( node.name === 'length' ) {
		if ( args[ 0 ].type === 'string' && ! args[ 0 ].numericScalar ) {
			return scalar( lengthOf( args[ 0 ].value ) );
		}
		if ( args[ 0 ].type === 'list' ) {
			return scalar( args[ 0 ].value.length );
		}
		throw new FormulaError( 'formula_invalid_type' );
	}
	if ( node.name === 'equals' ) {
		const [ left, right, insensitive ] = args;
		if ( insensitive.type !== 'boolean' ) {
			throw new FormulaError( 'formula_invalid_type' );
		}
		if ( insensitive.value ) {
			if (
				left.type !== 'string' ||
				left.numericScalar ||
				right.type !== 'string' ||
				right.numericScalar
			) {
				throw new FormulaError( 'formula_invalid_type' );
			}
			return scalar(
				foldWithoutTrimming( left.value ) ===
					foldWithoutTrimming( right.value )
			);
		}
		return scalar( exactEquals( left, right ) );
	}
	if (
		[
			'isemail',
			'isphone',
			'isurl',
			'isinteger',
			'isdate',
			'istime',
			'isdecimal',
		].includes( node.name )
	) {
		const candidate = args[ 0 ];
		if ( candidate.type !== 'string' || candidate.numericScalar ) {
			return scalar( false );
		}
		if ( node.name === 'isemail' ) {
			return scalar( looksLikeEmail( candidate.value ) );
		}
		if ( node.name === 'isphone' ) {
			return scalar( candidate.value.replace( /\D+/gu, '' ).length >= 5 );
		}
		if ( node.name === 'isurl' ) {
			return scalar( looksLikeUrl( candidate.value ) );
		}
		if ( node.name === 'isinteger' ) {
			return scalar( isCanonicalInteger( candidate.value ) );
		}
		if ( node.name === 'isdate' ) {
			return scalar( dateParts( candidate.value ) !== null );
		}
		if ( node.name === 'istime' ) {
			return scalar( timeMinutes( candidate.value ) !== null );
		}
		return scalar( isCanonicalDecimal( candidate.value ) );
	}
	if ( node.name === 'iswordpressusername' ) {
		const candidate = args[ 0 ];
		return scalar(
			candidate.type === 'string' &&
				! candidate.numericScalar &&
				candidate.value.length > 0 &&
				candidate.value.length <= 60 &&
				! /[\r\n\u2028\u2029]/u.test( candidate.value ) &&
				/^[A-Za-z0-9_.@-]+(?: [A-Za-z0-9_.@-]+)*$/u.test(
					candidate.value
				)
		);
	}
	if ( node.name === 'comparedates' || node.name === 'comparetimes' ) {
		const [ left, right ] = args;
		if ( left.type !== 'string' || right.type !== 'string' ) {
			throw new FormulaError( 'formula_invalid_type' );
		}
		let leftValue = timeMinutes( left.value );
		let rightValue = timeMinutes( right.value );
		if ( node.name === 'comparedates' ) {
			leftValue = dateParts( left.value ) ? left.value : null;
			rightValue = dateParts( right.value ) ? right.value : null;
		}
		if ( leftValue === null || rightValue === null ) {
			throw new FormulaError( 'formula_invalid_type' );
		}
		return scalar( compareDigitStrings( leftValue, rightValue ) );
	}
	if ( node.name === 'today' || node.name === 'now' ) {
		const parts = contextParts( context );
		return scalar(
			node.name === 'today'
				? `${ parts.year.padStart( 4, '0' ) }-${ parts.month }-${
						parts.day
					}`
				: `${ parts.hour }:${ parts.minute }`,
			true
		);
	}
	if (
		[ 'adddays', 'addweeks', 'addmonths', 'addyears' ].includes( node.name )
	) {
		const date =
			args[ 0 ].type === 'string' ? dateParts( args[ 0 ].value ) : null;
		if ( ! date ) {
			throw new FormulaError( 'formula_invalid_type' );
		}
		const delta = integralDelta( args[ 1 ] );
		let result;
		if ( node.name === 'adddays' || node.name === 'addweeks' ) {
			const days = node.name === 'addweeks' ? delta * 7 : delta;
			if ( ! Number.isSafeInteger( days ) ) {
				throw new FormulaError( 'formula_invalid_type' );
			}
			const serial =
				daysFromCivil( date.year, date.month, date.day ) + days;
			if ( ! Number.isSafeInteger( serial ) ) {
				throw new FormulaError( 'formula_invalid_type' );
			}
			result = civilFromDays( serial );
		} else {
			const monthDelta = node.name === 'addyears' ? delta * 12 : delta;
			if ( ! Number.isSafeInteger( monthDelta ) ) {
				throw new FormulaError( 'formula_invalid_type' );
			}
			const monthIndex = date.year * 12 + date.month - 1 + monthDelta;
			if ( ! Number.isSafeInteger( monthIndex ) ) {
				throw new FormulaError( 'formula_invalid_type' );
			}
			const year = Math.floor( monthIndex / 12 );
			const month = ( ( ( monthIndex % 12 ) + 12 ) % 12 ) + 1;
			const lastDay = civilFromDays(
				daysFromCivil( year, month + 1, 1 ) - 1
			).day;
			result = { year, month, day: Math.min( date.day, lastDay ) };
		}
		if ( result.year < 1 || result.year > 9999 ) {
			throw new FormulaError( 'formula_invalid_type' );
		}
		return scalar( formatDate( result ), true );
	}
	if ( node.name === 'addminutes' || node.name === 'addhours' ) {
		const minutes =
			args[ 0 ].type === 'string' ? timeMinutes( args[ 0 ].value ) : null;
		if ( minutes === null ) {
			throw new FormulaError( 'formula_invalid_type' );
		}
		const delta = integralDelta( args[ 1 ] );
		const minuteDelta = node.name === 'addhours' ? delta * 60 : delta;
		if ( ! Number.isSafeInteger( minuteDelta ) ) {
			throw new FormulaError( 'formula_invalid_type' );
		}
		const result = minutes + minuteDelta;
		if ( ! Number.isSafeInteger( result ) ) {
			throw new FormulaError( 'formula_invalid_type' );
		}
		return scalar( formatTime( result ), true );
	}
	if ( [ 'isempty', 'isnotempty' ].includes( node.name ) ) {
		if ( args[ 0 ].type === 'invalid' ) {
			throw new FormulaError( 'formula_invalid_type' );
		}
		const empty =
			args[ 0 ].type === 'list'
				? args[ 0 ].value.length === 0
				: args[ 0 ].type === 'string' && args[ 0 ].value === '';
		return scalar( node.name === 'isempty' ? empty : ! empty );
	}
	if ( [ 'contains', 'notcontains' ].includes( node.name ) ) {
		const [ haystack, needle ] = args;
		let contains;
		if ( haystack.type === 'list' ) {
			rejectList( needle );
			contains = haystack.value.some( ( item ) =>
				compare( '==', item, needle )
			);
		} else if ( haystack.type === 'string' && needle.type === 'string' ) {
			contains = haystack.value.includes( needle.value );
		} else {
			throw new FormulaError( 'formula_invalid_type' );
		}
		return scalar( node.name === 'contains' ? contains : ! contains );
	}
	if ( [ 'startswith', 'endswith' ].includes( node.name ) ) {
		if ( args[ 0 ].type !== 'string' || args[ 1 ].type !== 'string' ) {
			throw new FormulaError( 'formula_invalid_type' );
		}
		return scalar(
			node.name === 'startswith'
				? args[ 0 ].value.startsWith( args[ 1 ].value )
				: args[ 0 ].value.endsWith( args[ 1 ].value )
		);
	}
	if ( [ 'tolower', 'toupper' ].includes( node.name ) ) {
		const value = checkedString(
			node.name === 'tolower'
				? canonical( args[ 0 ] ).toLowerCase()
				: canonical( args[ 0 ] ).toUpperCase()
		);
		return scalar( value, true );
	}
	const numbers = args.map( numeric );
	if ( node.name === 'round' ) {
		const precision = numbers.length === 2 ? numbers[ 1 ] : 0;
		if (
			! Number.isInteger( precision ) ||
			precision < LIMITS.roundPrecisionMin ||
			precision > LIMITS.roundPrecisionMax
		) {
			throw new FormulaError( 'formula_invalid_round_precision' );
		}
		return scalar( roundHalfAway( numbers[ 0 ], precision ) );
	}
	if ( node.name === 'floor' ) {
		return scalar( checkedNumber( Math.floor( numbers[ 0 ] ) ) );
	}
	if ( node.name === 'ceil' ) {
		return scalar( checkedNumber( Math.ceil( numbers[ 0 ] ) ) );
	}
	if ( node.name === 'abs' ) {
		return scalar( checkedNumber( Math.abs( numbers[ 0 ] ) ) );
	}
	if ( node.name === 'max' ) {
		return scalar( checkedNumber( Math.max( ...numbers ) ) );
	}
	if ( node.name === 'min' ) {
		return scalar( checkedNumber( Math.min( ...numbers ) ) );
	}
	let total = 0;
	numbers.forEach( ( number ) => {
		total = checkedNumber( total + number );
	} );
	return scalar(
		node.name === 'avg' ? checkedNumber( total / numbers.length ) : total
	);
};

/**
 * Evaluate formula source against inert scalar variables.
 *
 * @param {unknown}    source       Formula source.
 * @param {Object|Map} variables    Scalar values or a prepared resolver.
 * @param {Object}     context      Injected timezone and server timestamp.
 * @param {Object}     capabilities Explicit formula capabilities.
 * @param {Map|null}   cache        Controller-owned parse cache.
 * @return {{success: boolean, value: unknown, type: string|null, error: string|null, dependencies: string[]}} Result.
 */
const evaluateFormulaWithCache = (
	source,
	variables = {},
	context = {},
	capabilities = {},
	cache = null
) => {
	const parsed = parseResult( source, capabilities, cache );
	if ( ! parsed.success ) {
		return failure( parsed.error, parsed.dependencies );
	}
	const resolver = asResolver( variables );
	const dependencies = unique(
		parsed.dependencies.map( ( identifier ) => {
			const resolved = resolver.resolve( identifier );
			return resolved.found ? resolved.key : identifier;
		} )
	);
	try {
		const value = evaluateAst(
			parsed.ast,
			resolver,
			dependencies,
			context
		);
		if ( value.type === 'list' ) {
			throw new FormulaError( 'formula_invalid_result_type' );
		}
		if ( value.type === 'invalid' ) {
			throw new FormulaError( 'formula_non_numeric' );
		}
		const output =
			value.type === 'string'
				? checkedString( value.value )
				: value.value;
		return success( output, dependencies, value.type );
	} catch ( error ) {
		return failure(
			error instanceof FormulaError ? error.code : 'formula_syntax_error',
			dependencies.length ? dependencies : parsed.dependencies
		);
	}
};

export const evaluateFormula = (
	source,
	variables = {},
	context = {},
	capabilities = {}
) => evaluateFormulaWithCache( source, variables, context, capabilities );

/**
 * Evaluate an authored, equals-prefixed boolean condition.
 *
 * @param {unknown}    source       Authored condition source.
 * @param {Object|Map} variables    Scalar values or a prepared resolver.
 * @param {Object}     context      Injected timezone and server timestamp.
 * @param {Object}     capabilities Explicit formula capabilities.
 * @param {Map|null}   cache        Controller-owned parse cache.
 * @return {{success: boolean, value: unknown, type: string|null, error: string|null, dependencies: string[]}} Result.
 */
const evaluateConditionWithCache = (
	source,
	variables = {},
	context = {},
	capabilities = {},
	cache = null
) => {
	try {
		validSource( source, LIMITS.expressionLength );
	} catch ( error ) {
		return failure(
			error instanceof FormulaError
				? error.code
				: 'formula_invalid_source'
		);
	}
	if ( ! source.startsWith( '=' ) ) {
		return failure( 'formula_syntax_error' );
	}

	const result = evaluateFormulaWithCache(
		source.slice( 1 ),
		variables,
		context,
		capabilities,
		cache
	);
	if ( result.success && result.type !== 'boolean' ) {
		return failure( 'formula_invalid_result_type', result.dependencies );
	}
	return result;
};

export const evaluateCondition = (
	source,
	variables = {},
	context = {},
	capabilities = {}
) => evaluateConditionWithCache( source, variables, context, capabilities );

const findFormulaEnd = ( source, start ) => {
	let depth = 1;
	let quote = null;
	let escaped = false;
	for ( let position = start; position < source.length; position += 1 ) {
		const character = source[ position ];
		if ( quote ) {
			if ( escaped ) {
				escaped = false;
			} else if ( character === '\\' ) {
				escaped = true;
			} else if ( character === quote ) {
				quote = null;
			}
			continue;
		}
		if ( character === "'" || character === '"' ) {
			quote = character;
			continue;
		}
		if ( character === '(' ) {
			depth += 1;
		} else if ( character === ')' ) {
			depth -= 1;
			if ( depth === 0 ) {
				return position;
			}
		}
	}
	return -1;
};

const templateSegments = ( source ) => {
	const segments = [];
	let literal = '';
	let position = 0;
	const pushLiteral = () => {
		if ( literal ) {
			segments.push( { type: 'literal', value: literal } );
			literal = '';
		}
	};
	const push = ( segment ) => {
		pushLiteral();
		segments.push( segment );
		if ( segments.length > LIMITS.templateSegments ) {
			throw new FormulaError( 'formula_too_many_segments' );
		}
	};

	while ( position < source.length ) {
		if ( source.startsWith( '(=', position ) ) {
			const end = findFormulaEnd( source, position + 2 );
			if ( end === -1 ) {
				throw new FormulaError( 'formula_syntax_error' );
			}
			push( {
				type: 'formula',
				value: source.slice( position + 2, end ),
			} );
			position = end + 1;
			continue;
		}
		if ( source[ position ] === '%' ) {
			const octet = source.slice( position + 1, position + 3 );
			if ( /^[0-9a-f]{2}$/iu.test( octet ) ) {
				literal += source.slice( position, position + 3 );
				position += 3;
				continue;
			}
			const end = source.indexOf( '%', position + 1 );
			if ( end !== -1 ) {
				const identifier = source.slice( position + 1, end ).trim();
				if ( identifier ) {
					push( { type: 'placeholder', value: identifier } );
					position = end + 1;
					continue;
				}
			}
		}
		literal += source[ position ];
		position += 1;
	}
	pushLiteral();
	if ( segments.length > LIMITS.templateSegments ) {
		throw new FormulaError( 'formula_too_many_segments' );
	}
	return segments;
};

/**
 * Resolve a formula-capable authored template once.
 *
 * @param {unknown}    source    Authored template.
 * @param {Object|Map} variables Scalar values or a prepared resolver.
 * @param {Object}     options   Set `encode` to encode dynamic segments.
 * @param {Map|null}   cache     Controller-owned parse cache.
 * @return {{success: boolean, value: string|null, type: string|null, error: string|null, dependencies: string[]}} Result.
 */
const resolveTemplateWithCache = (
	source,
	variables = {},
	options = {},
	cache = null
) => {
	try {
		validSource( source, LIMITS.templateLength );
	} catch ( error ) {
		return failure(
			error instanceof FormulaError
				? error.code
				: 'formula_invalid_source'
		);
	}
	const resolver = asResolver( variables );
	const inspectReferences = ( expression ) => {
		if ( ! options.strictReferences ) {
			return { success: true, error: null, dependencies: [] };
		}
		const inspection = inspectFormulaWithCache( expression, {}, cache );
		if ( inspection.error ) {
			return failure( inspection.error, inspection.dependencies );
		}
		const dependencies = [];
		for ( const identifier of inspection.dependencies ) {
			const resolved = resolver.resolve( identifier );
			const dependency = resolved.found ? resolved.key : identifier;
			if ( ! dependencies.includes( dependency ) ) {
				dependencies.push( dependency );
			}
			if ( ! resolved.found ) {
				return failure(
					resolved.error || 'formula_unknown_variable',
					dependencies
				);
			}
		}
		return { success: true, error: null, dependencies };
	};
	if ( source.startsWith( '=' ) ) {
		const inspected = inspectReferences( source.slice( 1 ) );
		if ( ! inspected.success ) {
			return inspected;
		}
		const evaluated = evaluateFormulaWithCache(
			source.slice( 1 ),
			resolver,
			{},
			{},
			cache
		);
		if ( ! evaluated.success ) {
			return evaluated;
		}
		const value = canonical( scalar( evaluated.value ) );
		try {
			const resolvedDependencies = [
				...new Set( [
					...inspected.dependencies,
					...evaluated.dependencies,
				] ),
			];
			return success(
				checkedString(
					options.encode ? encodeRfc3986( value ) : value
				),
				resolvedDependencies,
				'string'
			);
		} catch ( error ) {
			return failure( error.code, [
				...new Set( [
					...inspected.dependencies,
					...evaluated.dependencies,
				] ),
			] );
		}
	}

	let segments;
	try {
		segments = templateSegments( source );
	} catch ( error ) {
		return failure(
			error instanceof FormulaError ? error.code : 'formula_syntax_error'
		);
	}

	let output = '';
	const dependencies = [];
	const append = ( value, dynamic = false ) => {
		const next = dynamic && options.encode ? encodeRfc3986( value ) : value;
		output = checkedString( output + next );
	};
	try {
		for ( const segment of segments ) {
			if ( segment.type === 'literal' ) {
				append( segment.value );
				continue;
			}
			if ( segment.type === 'placeholder' ) {
				const resolved = resolver.resolve( segment.value );
				const key = resolved.found ? resolved.key : segment.value;
				if ( ! dependencies.includes( key ) ) {
					dependencies.push( key );
				}
				append(
					resolved.found ? canonical( scalar( resolved.value ) ) : '',
					true
				);
				continue;
			}
			const inspected = inspectReferences( segment.value );
			inspected.dependencies.forEach( ( dependency ) => {
				if ( ! dependencies.includes( dependency ) ) {
					dependencies.push( dependency );
				}
			} );
			if ( ! inspected.success ) {
				return failure( inspected.error, dependencies );
			}
			const evaluated = evaluateFormulaWithCache(
				segment.value,
				resolver,
				{},
				{},
				cache
			);
			evaluated.dependencies.forEach( ( dependency ) => {
				if ( ! dependencies.includes( dependency ) ) {
					dependencies.push( dependency );
				}
			} );
			if ( ! evaluated.success ) {
				return failure( evaluated.error, dependencies );
			}
			append( canonical( scalar( evaluated.value ) ), true );
		}
		return success( output, dependencies, 'string' );
	} catch ( error ) {
		return failure(
			error instanceof FormulaError ? error.code : 'formula_syntax_error',
			dependencies
		);
	}
};

export const resolveTemplate = ( source, variables = {}, options = {} ) =>
	resolveTemplateWithCache( source, variables, options );

/**
 * Create one bounded immutable parse cache owned by a form/editor controller.
 * Dropping the returned runtime drops its cache; values are never retained.
 *
 * @return {Object} Formula API bound to one controller lifetime.
 */
export const createFormulaRuntime = () => {
	const cache = new Map();

	return Object.freeze( {
		parseFormula: ( source, capabilities = {} ) =>
			parseResult( source, capabilities, cache ),
		inspectFormula: ( source, capabilities = {} ) =>
			inspectFormulaWithCache( source, capabilities, cache ),
		evaluateFormula: (
			source,
			variables = {},
			context = {},
			capabilities = {}
		) =>
			evaluateFormulaWithCache(
				source,
				variables,
				context,
				capabilities,
				cache
			),
		evaluateCondition: (
			source,
			variables = {},
			context = {},
			capabilities = {}
		) =>
			evaluateConditionWithCache(
				source,
				variables,
				context,
				capabilities,
				cache
			),
		resolveTemplate: ( source, variables = {}, options = {} ) =>
			resolveTemplateWithCache( source, variables, options, cache ),
	} );
};
