/**
 * Restricted formula parser, evaluator, inspector, and template resolver.
 *
 * Formula values are inert scalar data; never evaluates source as JS.
 *
 * @package
 */

import { foldFormulaIdentifier, foldFormulaText } from './formula-variables';
import {
	createTemplateResolver,
	TEMPLATE_LIMITS,
	templateSegments,
} from './template-resolver';

export { templateSegments };

const EXPR_MAX = 4096;
const TOKENS_MAX = 512;
const DEPTH_MAX = 32;
const ARGS_MAX = 50;
const OUTPUT_MAX = TEMPLATE_LIMITS.outputLength;
const CACHE_MAX = 512;
const EMPTY_OBJ = Object.freeze( {} );
const END_TOK = Object.freeze( { t: 'end', v: null } );
const S_TRUE = Object.freeze( { t: 'boolean', v: true } );
const S_FALSE = Object.freeze( { t: 'boolean', v: false } );
const S_EMPTY = Object.freeze( { t: 'string', v: '' } );
const S_INVALID = Object.freeze( { t: 'invalid', v: null } );
const varRes = ( found, key = null, value = null, error = null ) => ( {
	found,
	key,
	value,
	error,
} );
const UNKNOWN_VAR = Object.freeze(
	varRes( false, null, null, 'formula_unknown_variable' )
);
const EMPTY_RESOLVER = Object.freeze( { resolve: () => UNKNOWN_VAR } );

const INFIX = Object.create( null );
for ( const [ p, kind, ops ] of [
	[ 1, 'logical', '||' ],
	[ 5, 'logical', '&&' ],
	[ 10, 'comparison', '== != < <= > >=' ],
	[ 20, 'binary', '+ -' ],
	[ 30, 'binary', '* /' ],
] ) {
	for ( const op of ops.split( ' ' ) ) {
		INFIX[ op ] = [ p, kind ];
	}
}
const MONTH_DAYS = [ 0, 31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31 ];
const TOK_TAG = [ '', '', '', '', 'num', 'id', 'op' ];

const INVALID_CHAR_RE =
	/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f-\x9f]|[\ud800-\udbff](?![\udc00-\udfff])|(?<![\ud800-\udbff])[\udc00-\udfff]/;
const HIGH_SURR_RE = /[\ud800-\udbff]/;
const SURR_PAIR_RE = /[\ud800-\udbff][\udc00-\udfff]/g;
const TOKEN_RE =
	/\s+|%([^%]+)%|'((?:[^'\\]+|\\['\\])*)'|"((?:[^"\\]+|\\["\\])*)"|(\d+(?:\.\d*)?|\.\d+)|([\p{L}_][\p{L}\p{N}_]*)|(==|!=|<=|>=|&&|\|\||[+\-*/<>!])|([(),])/uy;
const ESC_RE = /\\(['"\\])/g;
const NUMERIC_RE = /^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/u;
const SCI_RE = /^(\d+)(?:\.(\d*))?e([+-]?\d+)$/;
const CANON_INT_RE = /^(?:0|-?[1-9]\d{0,14})$/u;
const CANON_DEC_RE = /^(?:0|-?[1-9]\d*(?:\.\d*[1-9])?|0\.\d*[1-9])$/u;
const DATE_RE = /^(\d{4})-(\d{2})-(\d{2})$/;
const TIME_RE = /^([01]\d|2[0-3]):([0-5]\d)$/;
const EMAIL_RE = /^[^\s@]+@[^\s@.]+(?:\.[^\s@.]+)+$/u;
const WP_USER_RE = /^[A-Za-z0-9_.@-]+(?: [A-Za-z0-9_.@-]+)*$/;
const SCHEME_RE = /^([a-z][a-z0-9+.-]*):/iu;
const HTTP_RE = /^https?:\/\//iu;
const AUTH_RE = /^https?:\/\/([^/?#]*)/iu;
const NON_ASCII_RE = /[^\x00-\x7f]/;
const DIGITS_RE = /^\d+$/;
const IPV4_CHARS_RE = /^[0-9.]+$/;
const IPV4_RE =
	/^(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)(?:\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)){3}$/;
const HOSTNAME_RE =
	/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i;
const OFFSET_RE = /^([+-])((?:[01]\d|2[0-3])):([0-5]\d)$/;
const ISO_TS_RE =
	/^(\d{4}-\d{2}-\d{2})T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/;

const ferr = ( code, dependencies ) =>
	Object.assign( new Error( code ), { formula: true, code, dependencies } );
const need = ( ok, code = 'formula_invalid_type', deps ) => {
	if ( ! ok ) {
		throw ferr( code, deps );
	}
};
const outcome = ( ok, value, type, error, dependencies = [] ) => ( {
	success: ok,
	value,
	type,
	error,
	dependencies,
} );
const failure = ( error, deps ) => outcome( false, null, null, error, deps );
const success = ( value, deps, type = typeof value ) =>
	outcome( true, value, type, null, deps );
const lengthOf = ( s ) =>
	HIGH_SURR_RE.test( s )
		? s.length - ( s.match( SURR_PAIR_RE )?.length || 0 )
		: s.length;
const validSource = ( src, limit ) => {
	need(
		typeof src === 'string' && ! INVALID_CHAR_RE.test( src ),
		'formula_invalid_source'
	);
	need(
		src.length <= limit || lengthOf( src ) <= limit,
		'formula_source_too_long'
	);
	return src;
};

const tokenize = ( src ) => {
	const tokens = [];
	const deps = [];
	const add = ( t, v = null ) => {
		tokens.push( { t, v } );
		need( tokens.length <= TOKENS_MAX, 'formula_too_many_tokens', deps );
	};
	TOKEN_RE.lastIndex = 0;
	while ( TOKEN_RE.lastIndex < src.length ) {
		const m = TOKEN_RE.exec( src );
		need( m, 'formula_syntax_error', deps );
		if ( m[ 1 ] !== undefined ) {
			const id = m[ 1 ].trim();
			need( id, 'formula_syntax_error', deps );
			if ( ! deps.includes( id ) ) {
				deps.push( id );
			}
			add( 'var', id );
		} else if ( m[ 2 ] !== undefined || m[ 3 ] !== undefined ) {
			const raw = m[ 2 ] ?? m[ 3 ];
			add(
				'str',
				raw.includes( '\\' ) ? raw.replace( ESC_RE, '$1' ) : raw
			);
		} else if ( m[ 7 ] !== undefined ) {
			add( m[ 7 ] );
		} else {
			for ( let i = 4; i <= 6; i += 1 ) {
				if ( m[ i ] !== undefined ) {
					add( TOK_TAG[ i ], m[ i ] );
					break;
				}
			}
		}
	}
	return { tokens, deps };
};

const lit = ( v, lt ) => ( { type: 'literal', value: v, literalType: lt } );

const parseTokens = ( tokens ) => {
	need( tokens.length, 'formula_syntax_error' );
	let pos = 0;
	const calls = [];
	const cur = () => tokens[ pos ] || END_TOK;
	const expect = ( t ) => {
		need( cur().t === t, 'formula_syntax_error' );
		pos += 1;
	};
	const expr = ( minPrec, d ) => {
		need( d <= DEPTH_MAX, 'formula_nesting_too_deep' );
		let left = prefix( d );
		while ( cur().t === 'op' ) {
			const op = cur().v;
			const def = INFIX[ op ];
			if ( ! def || def[ 0 ] < minPrec ) {
				break;
			}
			pos += 1;
			left = {
				type: def[ 1 ],
				operator: op,
				left,
				right: expr( def[ 0 ] + 1, d ),
			};
		}
		return left;
	};
	const prefix = ( d ) => {
		const { t, v } = cur();
		pos += 1;
		if ( t === 'num' ) {
			return lit( Number( v ), 'number' );
		}
		if ( t === 'str' ) {
			return lit( v, 'string' );
		}
		if ( t === 'var' ) {
			return { type: 'variable', identifier: v };
		}
		if ( t === 'op' && '+-!'.includes( v ) ) {
			return { type: 'unary', operator: v, argument: expr( 40, d + 1 ) };
		}
		if ( t === '(' ) {
			const inner = expr( 0, d + 1 );
			expect( ')' );
			return inner;
		}
		need( t === 'id', 'formula_syntax_error' );
		const name = v.toLowerCase();
		if ( name === 'true' || name === 'false' ) {
			return lit( name === 'true', 'boolean' );
		}
		expect( '(' );
		const args = [];
		while ( cur().t !== ')' ) {
			if ( args.length ) {
				expect( ',' );
			}
			args.push( expr( 0, d + 1 ) );
			need( args.length <= ARGS_MAX, 'formula_too_many_arguments' );
		}
		expect( ')' );
		const node = { type: 'call', name, arguments: args };
		calls.push( node );
		return node;
	};
	const ast = expr( 0, 0 );
	need( cur().t === 'end', 'formula_syntax_error' );
	return { ast, calls };
};

const deepFreeze = ( v ) => {
	if ( ! v || typeof v !== 'object' || Object.isFrozen( v ) ) {
		return v;
	}
	Object.values( v ).forEach( deepFreeze );
	return Object.freeze( v );
};

const capKey = ( caps ) => {
	if ( ! caps || caps === EMPTY_OBJ || typeof caps !== 'object' ) {
		return '';
	}
	const active = [];
	for ( const k in caps ) {
		if ( Object.hasOwn( caps, k ) && caps[ k ] === true ) {
			active.push( k );
		}
	}
	return active.length <= 1
		? active[ 0 ] || ''
		: active.sort().join( '\u0001' );
};

const checkedNum = ( v ) => {
	need( Number.isFinite( v ), 'formula_non_finite' );
	const n = v === 0 ? 0 : v;
	need(
		! Number.isInteger( n ) || Number.isSafeInteger( n ),
		'formula_unsafe_integer'
	);
	return n;
};
const safeInt = ( v ) => {
	need( Number.isSafeInteger( v ) );
	return v;
};
const trimNum = ( s ) => {
	const t = s.trim();
	return NUMERIC_RE.test( t ) ? t : null;
};
const boolScalar = ( v ) => ( v ? S_TRUE : S_FALSE );

const scalar = ( v, s = false ) => {
	if ( v === null || v === undefined ) {
		return S_EMPTY;
	}
	const k = typeof v;
	if ( k === 'number' ) {
		return { t: 'number', v: checkedNum( v ) };
	}
	if ( k === 'boolean' ) {
		return boolScalar( v );
	}
	if ( k === 'string' ) {
		return v === '' && ! s ? S_EMPTY : { t: 'string', v, s };
	}
	if ( Array.isArray( v ) ) {
		const ks = Object.keys( v );
		if (
			ks.length !== v.length ||
			ks.some( ( x, i ) => x !== String( i ) )
		) {
			return S_INVALID;
		}
		return {
			t: 'list',
			v: v.map( ( x ) => {
				const tx = typeof x;
				need(
					tx === 'string' ||
						tx === 'boolean' ||
						( tx === 'number' && Number.isFinite( x ) )
				);
				return scalar( x );
			} ),
		};
	}
	if ( k === 'object' ) {
		const ok =
			Object.keys( v ).length === 2 &&
			v.type === 'numeric' &&
			typeof v.value === 'string' &&
			trimNum( v.value ) !== null;
		return ok ? { t: 'string', v: v.value, n: true } : S_INVALID;
	}
	throw ferr( 'formula_non_numeric' );
};

const rejectList = ( x ) => {
	need( x.t !== 'list' && x.t !== 'invalid' );
	return x;
};
const numeric = ( x ) => {
	rejectList( x );
	if ( x.t === 'number' ) {
		return checkedNum( x.v );
	}
	if ( x.t === 'string' ) {
		if ( x.v === '' ) {
			return 0;
		}
		const t = trimNum( x.v );
		if ( t !== null ) {
			return checkedNum( Number( t ) );
		}
	}
	throw ferr( 'formula_non_numeric' );
};
const canBeNumeric = ( x ) =>
	Boolean(
		rejectList( x ) &&
		( x.t === 'number' ||
			( x.t === 'string' && ( x.v === '' || trimNum( x.v ) !== null ) ) )
	);
const canonical = ( x ) => {
	rejectList( x );
	if ( x.t === 'boolean' ) {
		return x.v ? 'true' : 'false';
	}
	return x.t === 'number' ? String( x.v === 0 ? 0 : x.v ) : x.v;
};
const checkedString = ( s ) => {
	need(
		s.length <= OUTPUT_MAX || lengthOf( s ) <= OUTPUT_MAX,
		'formula_output_too_long'
	);
	return s;
};
const truthy = ( x ) => {
	rejectList( x );
	if ( x.t === 'boolean' ) {
		return x.v;
	}
	if ( x.t === 'number' ) {
		return x.v !== 0;
	}
	if ( x.v === '' ) {
		return false;
	}
	const t = trimNum( x.v );
	return t === null || Number( t ) !== 0;
};
const cmpVal = ( a, b ) => {
	if ( a === b ) {
		return 0;
	}
	return a < b ? -1 : 1;
};

const canonicalDecimal = ( x ) => {
	let src = null;
	if ( x.t === 'number' ) {
		src = String( x.v === 0 ? 0 : x.v );
	} else if ( x.t === 'string' ) {
		src = x.v === '' ? '0' : trimNum( x.v );
	}
	need( src !== null, 'formula_non_numeric' );
	const neg = src[ 0 ] === '-';
	src = src.replace( /^[+-]/, '' ).toLowerCase();
	const sci = SCI_RE.exec( src );
	if ( sci ) {
		const d = sci[ 1 ] + ( sci[ 2 ] || '' );
		const i = sci[ 1 ].length + Number( sci[ 3 ] );
		if ( i <= 0 ) {
			src = `0.${ '0'.repeat( -i ) }${ d }`;
		} else {
			src =
				i >= d.length
					? d + '0'.repeat( i - d.length )
					: `${ d.slice( 0, i ) }.${ d.slice( i ) }`;
		}
	}
	const [ iPart = '0', fPart = '' ] = src.split( '.' );
	const intPart = iPart.replace( /^0+(?=\d)/, '' ) || '0';
	const frac = fPart.replace( /0+$/, '' );
	return { neg: neg && ( intPart !== '0' || frac !== '' ), intPart, frac };
};

const compareDecimals = ( l, r ) => {
	if ( l.t === 'number' && r.t === 'number' ) {
		return cmpVal( l.v === 0 ? 0 : l.v, r.v === 0 ? 0 : r.v );
	}
	const a = canonicalDecimal( l );
	const b = canonicalDecimal( r );
	if ( a.neg !== b.neg ) {
		return a.neg ? -1 : 1;
	}
	let o =
		Math.sign( a.intPart.length - b.intPart.length ) ||
		cmpVal( a.intPart, b.intPart );
	if ( o === 0 ) {
		const w = Math.max( a.frac.length, b.frac.length );
		o = cmpVal( a.frac.padEnd( w, '0' ), b.frac.padEnd( w, '0' ) );
	}
	return a.neg ? -o : o;
};

const exactEquals = ( l, r ) => {
	if ( ( l.t === 'number' || l.n ) && ( r.t === 'number' || r.n ) ) {
		return compareDecimals( l, r ) === 0;
	}
	if ( l.t !== r.t ) {
		return false;
	}
	return l.t === 'list'
		? l.v.length === r.v.length &&
				l.v.every( ( x, i ) => exactEquals( x, r.v[ i ] ) )
		: l.v === r.v;
};

const compare = ( op, l, r ) => {
	rejectList( l );
	rejectList( r );
	let o;
	if ( canBeNumeric( l ) && canBeNumeric( r ) ) {
		o = compareDecimals( l, r );
	} else if ( l.t === 'boolean' && r.t === 'boolean' ) {
		o = cmpVal( l.v, r.v );
	} else {
		o = cmpVal( canonical( l ), canonical( r ) );
	}
	if ( o === 0 ) {
		return op[ 1 ] === '=' && op[ 0 ] !== '!';
	}
	return op === '!=' || op[ 0 ] === ( o < 0 ? '<' : '>' );
};

const objectResolver = ( vars ) => {
	if ( ! vars || typeof vars !== 'object' || Array.isArray( vars ) ) {
		return EMPTY_RESOLVER;
	}
	const norm = new Map();
	for ( const [ key, val ] of vars instanceof Map
		? vars
		: Object.entries( vars ) ) {
		const k = foldFormulaIdentifier( key );
		if ( ! norm.has( k ) ) {
			norm.set( k, varRes( true, key, val ) );
		}
	}
	return norm.size
		? {
				resolve: ( id ) =>
					norm.get( foldFormulaIdentifier( id ) ) || UNKNOWN_VAR,
			}
		: EMPTY_RESOLVER;
};
const asResolver = ( v ) =>
	v && typeof v.resolve === 'function' ? v : objectResolver( v );

const isLeap = ( y ) => y % 4 === 0 && ( y % 100 !== 0 || y % 400 === 0 );
const daysInMonth = ( y, m ) =>
	m === 2 && isLeap( y ) ? 29 : MONTH_DAYS[ m ];
const pad = ( n, w = 2 ) => String( n ).padStart( w, '0' );

const dateParts = ( v ) => {
	const m = typeof v === 'string' ? DATE_RE.exec( v ) : null;
	if ( ! m ) {
		return null;
	}
	const [ y, mo, d ] = m.slice( 1 ).map( Number );
	return y >= 1 && mo >= 1 && mo <= 12 && d >= 1 && d <= daysInMonth( y, mo )
		? { y, m: mo, d }
		: null;
};
const timeMinutes = ( v ) => {
	const m = typeof v === 'string' ? TIME_RE.exec( v ) : null;
	return m ? Number( m[ 1 ] ) * 60 + Number( m[ 2 ] ) : null;
};
const isCanonicalDec = ( v ) => {
	if ( ! CANON_DEC_RE.test( v ) ) {
		return false;
	}
	const dot = v.indexOf( '.' );
	return (
		( dot < 0 || v.length - dot - 1 <= 15 ) &&
		v.replace( /^[-0.]+|\./g, '' ).length <= 15
	);
};

const looksLikeUrl = ( value ) => {
	if ( /\s/u.test( value ) ) {
		return false;
	}
	let url = value;
	if ( ! HTTP_RE.test( url ) ) {
		const s = SCHEME_RE.exec( url );
		if ( url.includes( '://' ) || ( s && ! s[ 1 ].includes( '.' ) ) ) {
			return false;
		}
		url = `https://${ url }`;
	}
	const auth = AUTH_RE.exec( url );
	const hp = auth ? auth[ 1 ].slice( auth[ 1 ].lastIndexOf( '@' ) + 1 ) : '';
	const colon = hp.lastIndexOf( ':' );
	const host = colon < 0 ? hp : hp.slice( 0, colon );
	const port = colon < 0 ? null : hp.slice( colon + 1 );
	const badPort =
		port !== null &&
		( ! DIGITS_RE.test( port ) ||
			Number( port ) < 1 ||
			Number( port ) > 65535 );
	const okHost = IPV4_CHARS_RE.test( host )
		? IPV4_RE.test( host )
		: HOSTNAME_RE.test( host );
	if (
		! host ||
		hp[ 0 ] === '[' ||
		NON_ASCII_RE.test( host ) ||
		badPort ||
		! okHost
	) {
		return false;
	}
	try {
		return HTTP_RE.test( new URL( url ).href );
	} catch {
		return false;
	}
};

const TZ_FORMATTERS = new Map();
const TZ_OPTS = {
	year: 'numeric',
	month: '2-digit',
	day: '2-digit',
	hour: '2-digit',
	minute: '2-digit',
	hourCycle: 'h23',
	era: 'short',
};

const validatedContext = ( ctx ) => {
	const ts = ctx?.serverTimestamp;
	const tz = ctx?.timezone;
	const m =
		typeof tz === 'string' && typeof ts === 'string'
			? ISO_TS_RE.exec( ts )
			: null;
	const instant = m && dateParts( m[ 1 ] ) ? new Date( ts ) : null;
	need( instant && ! Number.isNaN( instant.getTime() ) );
	const off = OFFSET_RE.exec( tz );
	if ( off ) {
		const mins = Number( off[ 2 ] ) * 60 + Number( off[ 3 ] );
		return { instant, offset: off[ 1 ] === '-' ? -mins : mins };
	}
	let fmt = TZ_FORMATTERS.get( tz );
	if ( ! fmt ) {
		try {
			fmt = new Intl.DateTimeFormat( 'en-GB', {
				...TZ_OPTS,
				timeZone: tz,
			} );
		} catch {
			throw ferr( 'formula_invalid_type' );
		}
		if ( TZ_FORMATTERS.size >= 64 ) {
			TZ_FORMATTERS.delete( TZ_FORMATTERS.keys().next().value );
		}
		TZ_FORMATTERS.set( tz, fmt );
	}
	return { instant, offset: null, fmt };
};

const clockStr = ( ctx, isDate ) => {
	const v = validatedContext( ctx );
	if ( v.offset !== null ) {
		const dt = new Date( v.instant.getTime() + v.offset * 60000 );
		const y = dt.getUTCFullYear();
		need( y >= 1 && y <= 9999 );
		const iso = dt.toISOString();
		return scalar(
			isDate ? iso.slice( 0, 10 ) : iso.slice( 11, 16 ),
			true
		);
	}
	const p = {};
	try {
		v.fmt.formatToParts( v.instant ).forEach( ( x ) => {
			p[ x.type ] = x.value;
		} );
	} catch {
		throw ferr( 'formula_invalid_type' );
	}
	const y = Number( p.year );
	need( p.era === 'AD' && Number.isInteger( y ) && y >= 1 && y <= 9999 );
	return scalar(
		isDate
			? `${ pad( y, 4 ) }-${ p.month }-${ p.day }`
			: `${ p.hour }:${ p.minute }`,
		true
	);
};

export const createFormulaContextClock = ( context, monotonicNow ) => {
	const base = validatedContext( context ).instant.getTime();
	const origin = typeof monotonicNow === 'function' ? monotonicNow() : NaN;
	need( Number.isFinite( origin ) );
	let elapsed = 0;
	return {
		current: () => {
			const reading = monotonicNow();
			need( Number.isFinite( reading ) );
			elapsed = Math.max( elapsed, reading - origin );
			const ms = base + Math.floor( elapsed / 1000 ) * 1000;
			return {
				timezone: context.timezone,
				serverTimestamp: new Date( ms )
					.toISOString()
					.replace( '.000Z', 'Z' ),
			};
		},
	};
};

const roundFn = ( args ) => {
	const val = numeric( args[ 0 ] );
	const p = args.length === 2 ? numeric( args[ 1 ] ) : 0;
	need(
		Number.isInteger( p ) && p >= -12 && p <= 12,
		'formula_invalid_round_precision'
	);
	const [ coeff, exp = '0' ] = String( Math.abs( val ) )
		.toLowerCase()
		.split( 'e' );
	const [ whole, frac = '' ] = coeff.split( '.' );
	const text = whole + frac;
	const digits = BigInt( text );
	const scaledExp = whole.length + Number( exp ) - text.length + p;
	let rounded;
	if ( scaledExp >= 0 ) {
		rounded = digits * 10n ** BigInt( scaledExp );
	} else {
		const div = 10n ** BigInt( -scaledExp );
		rounded = digits / div;
		if ( ( digits % div ) * 2n >= div ) {
			rounded += 1n;
		}
	}
	const res = Number( `${ rounded }e${ -p }` );
	return scalar( checkedNum( val < 0 ? -res : res ) );
};

const sumNums = ( nums ) => nums.reduce( ( t, n ) => checkedNum( t + n ), 0 );
const numFn = ( fn ) => ( args ) =>
	scalar( checkedNum( fn( args.map( numeric ) ) ) );
const caseFn =
	( m ) =>
	( [ a ] ) =>
		scalar( checkedString( canonical( a )[ m ]() ), true );
const strPred =
	( fn ) =>
	( [ c ] ) =>
		boolScalar( c.t === 'string' && ! c.n && fn( c.v ) );
const strAffix =
	( m ) =>
	( [ h, n ] ) => {
		need( h.t === 'string' && n.t === 'string' );
		return boolScalar( h.v[ m ]( n.v ) );
	};
const temporalCmp =
	( parse ) =>
	( [ l, r ] ) => {
		const a = l.t === 'string' ? parse( l.v ) : null;
		const b = r.t === 'string' ? parse( r.v ) : null;
		need( a !== null && b !== null );
		return scalar( cmpVal( a, b ) );
	};
const addDate =
	( mult, byMonth ) =>
	( [ dateArg, deltaArg ] ) => {
		const d = dateArg.t === 'string' ? dateParts( dateArg.v ) : null;
		need( d );
		const step = safeInt( safeInt( numeric( deltaArg ) ) * mult );
		if ( byMonth ) {
			const idx = safeInt( d.y * 12 + d.m - 1 + step );
			const y = Math.floor( idx / 12 );
			const mo = ( ( ( idx % 12 ) + 12 ) % 12 ) + 1;
			need( y >= 1 && y <= 9999 );
			const day = Math.min( d.d, daysInMonth( y, mo ) );
			return scalar(
				`${ pad( y, 4 ) }-${ pad( mo ) }-${ pad( day ) }`,
				true
			);
		}
		need( Math.abs( step ) <= 3652425 );
		const dt = new Date( 0 );
		dt.setUTCFullYear( d.y, d.m - 1, d.d + step );
		const y = dt.getUTCFullYear();
		need( y >= 1 && y <= 9999 );
		return scalar( dt.toISOString().slice( 0, 10 ), true );
	};
const addTime =
	( mult ) =>
	( [ timeArg, deltaArg ] ) => {
		const mins = timeArg.t === 'string' ? timeMinutes( timeArg.v ) : null;
		need( mins !== null );
		const delta = safeInt( safeInt( numeric( deltaArg ) ) * mult );
		const w = ( ( safeInt( mins + delta ) % 1440 ) + 1440 ) % 1440;
		return scalar(
			`${ pad( Math.floor( w / 60 ) ) }:${ pad( w % 60 ) }`,
			true
		);
	};
const isEmptyArg = ( a ) => {
	need( a.t !== 'invalid' );
	return a.t === 'list' ? a.v.length === 0 : a.t === 'string' && a.v === '';
};
const containsArg = ( [ h, n ] ) => {
	if ( h.t === 'list' ) {
		rejectList( n );
		return h.v.some( ( x ) => compare( '==', x, n ) );
	}
	need( h.t === 'string' && n.t === 'string' );
	return h.v.includes( n.v );
};
const lengthFn = ( [ a ] ) => {
	if ( a.t === 'string' && ! a.n ) {
		return scalar( lengthOf( a.v ) );
	}
	need( a.t === 'list' );
	return scalar( a.v.length );
};
const equalsFn = ( [ l, r, ci ] ) => {
	need( ci.t === 'boolean' );
	if ( ! ci.v ) {
		return boolScalar( exactEquals( l, r ) );
	}
	need( l.t === 'string' && ! l.n && r.t === 'string' && ! r.n );
	return boolScalar( foldFormulaText( l.v ) === foldFormulaText( r.v ) );
};

const FUNCTIONS = Object.assign( Object.create( null ), {
	max: [ 1, ARGS_MAX, numFn( ( n ) => Math.max( ...n ) ) ],
	min: [ 1, ARGS_MAX, numFn( ( n ) => Math.min( ...n ) ) ],
	sum: [ 1, ARGS_MAX, numFn( sumNums ) ],
	avg: [ 1, ARGS_MAX, numFn( ( n ) => sumNums( n ) / n.length ) ],
	floor: [ 1, 1, numFn( ( [ n ] ) => Math.floor( n ) ) ],
	ceil: [ 1, 1, numFn( ( [ n ] ) => Math.ceil( n ) ) ],
	abs: [ 1, 1, numFn( ( [ n ] ) => Math.abs( n ) ) ],
	round: [ 1, 2, roundFn ],
	tolower: [ 1, 1, caseFn( 'toLowerCase' ) ],
	toupper: [ 1, 1, caseFn( 'toUpperCase' ) ],
	if: [ 3, 3, null ],
	contains: [ 2, 2, ( a ) => boolScalar( containsArg( a ) ) ],
	notcontains: [ 2, 2, ( a ) => boolScalar( ! containsArg( a ) ) ],
	isempty: [ 1, 1, ( [ a ] ) => boolScalar( isEmptyArg( a ) ) ],
	isnotempty: [ 1, 1, ( [ a ] ) => boolScalar( ! isEmptyArg( a ) ) ],
	startswith: [ 2, 2, strAffix( 'startsWith' ) ],
	endswith: [ 2, 2, strAffix( 'endsWith' ) ],
	length: [ 1, 1, lengthFn ],
	equals: [ 3, 3, equalsFn ],
	isemail: [ 1, 1, strPred( ( v ) => EMAIL_RE.test( v ) ) ],
	isphone: [ 1, 1, strPred( ( v ) => v.replace( /\D+/gu, '' ).length >= 5 ) ],
	isurl: [ 1, 1, strPred( looksLikeUrl ) ],
	isinteger: [ 1, 1, strPred( ( v ) => CANON_INT_RE.test( v ) ) ],
	isdecimal: [ 1, 1, strPred( isCanonicalDec ) ],
	isdate: [ 1, 1, strPred( ( v ) => dateParts( v ) !== null ) ],
	istime: [ 1, 1, strPred( ( v ) => timeMinutes( v ) !== null ) ],
	iswordpressusername: [
		1,
		1,
		strPred(
			( v ) => v.length > 0 && v.length <= 60 && WP_USER_RE.test( v )
		),
	],
	comparedates: [
		2,
		2,
		temporalCmp( ( v ) => ( dateParts( v ) ? v : null ) ),
	],
	comparetimes: [ 2, 2, temporalCmp( timeMinutes ) ],
	today: [ 0, 0, ( _, ctx ) => clockStr( ctx, true ), true ],
	now: [ 0, 0, ( _, ctx ) => clockStr( ctx, false ), true ],
	adddays: [ 2, 2, addDate( 1, false ) ],
	addweeks: [ 2, 2, addDate( 7, false ) ],
	addmonths: [ 2, 2, addDate( 1, true ) ],
	addyears: [ 2, 2, addDate( 12, true ) ],
	addminutes: [ 2, 2, addTime( 1 ) ],
	addhours: [ 2, 2, addTime( 60 ) ],
} );

const evalAst = ( root, vars, ctx ) => {
	const ev = ( node ) => {
		switch ( node.type ) {
			case 'literal':
				return scalar( node.value, node.literalType === 'string' );
			case 'variable': {
				const r = vars.get( node.identifier );
				need( r.found, r.error || 'formula_unknown_variable' );
				return scalar( r.value );
			}
			case 'unary': {
				const a = ev( node.argument );
				if ( node.operator === '!' ) {
					return boolScalar( ! truthy( a ) );
				}
				const n = numeric( a );
				return scalar( checkedNum( node.operator === '-' ? -n : n ) );
			}
			case 'comparison':
				return boolScalar(
					compare( node.operator, ev( node.left ), ev( node.right ) )
				);
			case 'logical': {
				const lt = truthy( ev( node.left ) );
				return lt === ( node.operator === '||' )
					? boolScalar( lt )
					: boolScalar( truthy( ev( node.right ) ) );
			}
			case 'binary': {
				const l = ev( node.left );
				const r = ev( node.right );
				if ( node.operator === '+' ) {
					if (
						! l.s &&
						! r.s &&
						canBeNumeric( l ) &&
						canBeNumeric( r )
					) {
						return scalar(
							checkedNum( numeric( l ) + numeric( r ) )
						);
					}
					return scalar(
						checkedString( canonical( l ) + canonical( r ) ),
						true
					);
				}
				const a = numeric( l );
				const b = numeric( r );
				if ( node.operator === '/' ) {
					need( b !== 0, 'formula_division_by_zero' );
					return scalar( checkedNum( a / b ) );
				}
				return scalar(
					checkedNum( node.operator === '-' ? a - b : a * b )
				);
			}
			default: {
				const a = node.arguments;
				if ( node.name === 'if' ) {
					return ev( a[ truthy( ev( a[ 0 ] ) ) ? 1 : 2 ] );
				}
				return FUNCTIONS[ node.name ][ 2 ]( a.map( ev ), ctx );
			}
		}
	};
	return ev( root );
};

const parseResult = ( src, caps = EMPTY_OBJ, cache = null, freeze = false ) => {
	const key =
		cache && typeof src === 'string'
			? `${ capKey( caps ) }\u0000${ src }`
			: null;
	if ( key !== null && cache.has( key ) ) {
		return cache.get( key );
	}
	let deps = [];
	let res;
	try {
		validSource( src, EXPR_MAX );
		const tok = tokenize( src );
		deps = tok.deps;
		const { ast, calls } = parseTokens( tok.tokens );
		let badArity = false;
		for ( const c of calls ) {
			const def = FUNCTIONS[ c.name ];
			need(
				def && ( ! def[ 3 ] || caps?.temporal === true ),
				'formula_unknown_function'
			);
			if (
				c.arguments.length < def[ 0 ] ||
				c.arguments.length > def[ 1 ]
			) {
				badArity = true;
			}
		}
		need( ! badArity, 'formula_invalid_arity' );
		res = { success: true, ast, error: null, dependencies: deps };
	} catch ( e ) {
		res = {
			success: false,
			ast: null,
			error: e?.formula ? e.code : 'formula_syntax_error',
			dependencies: e?.formula && e.dependencies ? e.dependencies : deps,
		};
	}
	if ( freeze || cache ) {
		deepFreeze( res );
	}
	if ( key !== null ) {
		if ( cache.size >= CACHE_MAX ) {
			cache.delete( cache.keys().next().value );
		}
		cache.set( key, res );
	}
	return res;
};

const inspect = ( src, caps, cache = null ) => {
	const p = parseResult( src, caps, cache );
	return { dependencies: p.dependencies, error: p.error };
};

const evalFormula = ( src, env, ctx, caps, cache = null ) => {
	const parsed = parseResult( src, caps, cache );
	if ( ! parsed.success ) {
		return failure( parsed.error, parsed.dependencies );
	}
	const deps = [];
	let vars = null;
	if ( parsed.dependencies.length ) {
		const resolver = asResolver( env );
		vars = new Map();
		for ( const id of parsed.dependencies ) {
			const r = resolver.resolve( id );
			vars.set( id, r );
			const k = r.found ? r.key : id;
			if ( ! deps.includes( k ) ) {
				deps.push( k );
			}
		}
	}
	try {
		const val = evalAst( parsed.ast, vars, ctx );
		need( val.t !== 'list', 'formula_invalid_result_type' );
		need( val.t !== 'invalid', 'formula_non_numeric' );
		return success(
			val.t === 'string' ? checkedString( val.v ) : val.v,
			deps,
			val.t
		);
	} catch ( e ) {
		return failure( e?.formula ? e.code : 'formula_syntax_error', deps );
	}
};

const evalCond = ( src, env, ctx, caps, cache = null ) => {
	const isEq = typeof src === 'string' && src.charCodeAt( 0 ) === 61;
	const expr = isEq ? src.slice( 1 ) : '';
	const ok =
		isEq &&
		cache &&
		src.length <= EXPR_MAX &&
		cache.get( `${ capKey( caps ) }\u0000${ expr }` )?.success;
	if ( ! ok ) {
		try {
			validSource( src, EXPR_MAX );
			need( isEq, 'formula_syntax_error' );
		} catch ( e ) {
			return failure( e?.formula ? e.code : 'formula_invalid_source' );
		}
	}
	const res = evalFormula( expr, env, ctx, caps, cache );
	return res.success && res.type !== 'boolean'
		? failure( 'formula_invalid_result_type', res.dependencies )
		: res;
};

const resolveTpl = createTemplateResolver( {
	validSource,
	asResolver,
	inspectFormulaWithCache: inspect,
	evaluateFormulaWithCache: evalFormula,
	canonicalScalar: ( v ) => canonical( scalar( v ) ),
	checkedString,
	failure,
	success,
} );

const bindRuntime = ( cache ) =>
	Object.freeze( {
		parseFormula: ( s, c ) => parseResult( s, c, cache, true ),
		inspectFormula: ( s, c ) => inspect( s, c, cache ),
		evaluateFormula: ( s, v, ctx, c ) => evalFormula( s, v, ctx, c, cache ),
		evaluateCondition: ( s, v, ctx, c ) => evalCond( s, v, ctx, c, cache ),
		resolveTemplate: ( s, v, o ) => resolveTpl( s, v, o, cache ),
	} );

export const createFormulaRuntime = () => bindRuntime( new Map() );

export const {
	parseFormula,
	inspectFormula,
	evaluateFormula,
	evaluateCondition,
	resolveTemplate,
} = bindRuntime( null );
