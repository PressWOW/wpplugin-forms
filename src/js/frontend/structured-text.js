const PARSED = new Set( [ 'number', 'date', 'time', 'decimal', 'currency' ] );
const DISPLAY = new Set( [ 'date', 'time', 'decimal', 'currency' ] );
const EDGE_WS =
	/^[\u0009-\u000d\u0020\u0085\u00a0\u1680\u2000-\u200a\u2028\u2029\u202f\u205f\u3000]+|[\u0009-\u000d\u0020\u0085\u00a0\u1680\u2000-\u200a\u2028\u2029\u202f\u205f\u3000]+$/gu;
const TAG_START = /^(?:<\/?[A-Za-z]|<![A-Za-z]|<\?)/u;
const TAG_NAME = /^<(script|style)\b/iu;
const OCTET_RE = /%[a-f0-9]{2}/giu;
const DATE_PATTERNS = {
	'DD.MM.YYYY': [ /^(\d{2})\.(\d{2})\.(\d{4})$/u, [ 3, 2, 1 ] ],
	'DD/MM/YYYY': [ /^(\d{2})\/(\d{2})\/(\d{4})$/u, [ 3, 2, 1 ] ],
	'MM/DD/YYYY': [ /^(\d{2})\/(\d{2})\/(\d{4})$/u, [ 3, 1, 2 ] ],
	'YYYY-MM-DD': [ /^(\d{4})-(\d{2})-(\d{2})$/u, [ 1, 2, 3 ] ],
};
const TIME_COLON = /^([01]\d|2[0-3]):([0-5]\d)$/u;
const TIME_DOT = /^([01]\d|2[0-3])\.([0-5]\d)$/u;
const TIME_AMPM = /^(0?[1-9]|1[0-2]):?([0-5]\d)[ \u00a0\u202f]*(AM|PM)$/iu;
const FLEX_RE = {
	' ': /^\d{1,3}(?: \d{3})+(?:[.,]\d+)?$/u,
	"'": /^\d{1,3}(?:'\d{3})+(?:[.,]\d+)?$/u,
};
const ONLY_GROUP_RE = {
	',': /^\d{1,3}(?:,\d{3})+$/u,
	'.': /^\d{1,3}(?:\.\d{3})+$/u,
};
const DAYS = [ 31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31 ];
const parseCache = new Map();
const currencyCache = new Map();

const trimEdge = ( v ) => String( v ).replace( EDGE_WS, '' );
const escRe = ( v ) => v.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );
const pad2 = ( n ) => String( n ).padStart( 2, '0' );

const findTagEnd = ( s, from ) => {
	let q = '';
	for ( let i = from + 1; i < s.length; i += 1 ) {
		const ch = s[ i ];
		if ( q ) {
			if ( ch === q ) {
				q = '';
			}
		} else if ( ch === '"' || ch === "'" ) {
			q = ch;
		} else if ( ch === '>' ) {
			return i;
		}
	}
	return -1;
};

const stripEvidenceMarkup = ( src ) => {
	if ( ! src.includes( '<' ) ) {
		return src;
	}
	let out = '';
	let pos = 0;
	let lower = null;
	while ( pos < src.length ) {
		const lt = src.indexOf( '<', pos );
		if ( lt < 0 ) {
			return out + src.slice( pos );
		}
		out += src.slice( pos, lt );
		if ( src.startsWith( '<!--', lt ) ) {
			const end = src.indexOf( '-->', lt + 4 );
			if ( end < 0 ) {
				return out + src.slice( lt ).replace( /</gu, '&lt;' );
			}
			pos = end + 3;
			continue;
		}
		const tail = src.slice( lt );
		if ( ! TAG_START.test( tail ) ) {
			out += '&lt;';
			pos = lt + 1;
			continue;
		}
		const end = findTagEnd( src, lt );
		if ( end < 0 ) {
			return out + tail.replace( /</gu, '&lt;' );
		}
		const block = src.slice( lt, end + 1 ).match( TAG_NAME )?.[ 1 ];
		if ( block ) {
			lower ??= src.toLowerCase();
			const close = `</${ block.toLowerCase() }>`;
			const at = lower.indexOf( close, end + 1 );
			if ( at >= 0 ) {
				pos = at + close.length;
				continue;
			}
		}
		pos = end + 1;
	}
	return out;
};

const sanitizeEvidence = ( src ) => {
	let v = stripEvidenceMarkup( String( src ) ).replace( /[\r\n\t ]+/gu, ' ' );
	if ( v.includes( '%' ) ) {
		let prev;
		do {
			prev = v;
			v = v.replace( OCTET_RE, '' );
		} while ( v !== prev );
		v = v.replace( / +/gu, ' ' );
	}
	return trimEdge( v );
};

const settings = ( el ) => {
	const d = el?.dataset;
	return {
		type: d?.pwformsType || '',
		pattern: d?.pwformsFormatPattern || '',
		places: Math.min(
			15,
			Math.max(
				0,
				Number.parseInt( d?.pwformsDecimalPlaces || '2', 10 ) || 0
			)
		),
		decimal: d?.pwformsDecimalSeparator === ',' ? ',' : '.',
		grouping: d?.pwformsGroupingSeparator || '',
		symbol: d?.pwformsCurrencySymbol || '',
	};
};

export const isStructuredControl = ( el ) =>
	PARSED.has( el?.dataset?.pwformsType || '' );

const parseInteger = ( src ) => {
	const v = trimEdge( src );
	if ( ! /^-?[0-9]+$/u.test( v ) ) {
		return null;
	}
	const digits = v.replace( /^-/, '' ).replace( /^0+/, '' ) || '0';
	if ( digits.length > 15 ) {
		return null;
	}
	return v.startsWith( '-' ) && digits !== '0' ? `-${ digits }` : digits;
};

const parseDate = ( src, pattern ) => {
	const v = trimEdge( src );
	let def = DATE_PATTERNS[ pattern ] || DATE_PATTERNS[ 'DD.MM.YYYY' ];
	let m = v.match( def[ 0 ] );
	if ( ! m && pattern !== 'YYYY-MM-DD' ) {
		def = DATE_PATTERNS[ 'YYYY-MM-DD' ];
		m = v.match( def[ 0 ] );
	}
	if ( ! m ) {
		return null;
	}
	const [ y, mo, d ] = def[ 1 ].map( ( i ) => Number.parseInt( m[ i ], 10 ) );
	const leap = y % 4 === 0 && ( y % 100 !== 0 || y % 400 === 0 );
	const maxD = mo === 2 && leap ? 29 : DAYS[ mo - 1 ];
	if ( y < 1 || y > 9999 || mo < 1 || mo > 12 || d < 1 || d > maxD ) {
		return null;
	}
	return `${ String( y ).padStart( 4, '0' ) }-${ pad2( mo ) }-${ pad2( d ) }`;
};

const parseTime = ( src, pattern ) => {
	const v = trimEdge( src );
	const c = v.match( TIME_COLON );
	if ( c ) {
		return `${ c[ 1 ] }:${ c[ 2 ] }`;
	}
	if ( pattern === 'HH:MM AM/PM' ) {
		const m = v.match( TIME_AMPM );
		if ( ! m ) {
			return null;
		}
		const h =
			( Number.parseInt( m[ 1 ], 10 ) % 12 ) +
			( m[ 3 ].toUpperCase() === 'PM' ? 12 : 0 );
		return `${ pad2( h ) }:${ m[ 2 ] }`;
	}
	const m = pattern === 'HH.MM' ? v.match( TIME_DOT ) : null;
	return m ? `${ m[ 1 ] }:${ m[ 2 ] }` : null;
};

const stripCurrency = ( src, symbol ) => {
	const v = trimEdge( src );
	if ( ! symbol || ! v.includes( symbol ) ) {
		return v;
	}
	if ( v.indexOf( symbol ) !== v.lastIndexOf( symbol ) ) {
		return null;
	}
	let pats = currencyCache.get( symbol );
	if ( ! pats ) {
		const esc = escRe( symbol );
		pats = [
			new RegExp( `^\\s*${ esc }\\s*(.+)$`, 'u' ),
			new RegExp( `^(.+?)\\s*${ esc }\\s*$`, 'u' ),
		];
		currencyCache.set( symbol, pats );
	}
	const m = v.match( pats[ 0 ] ) || v.match( pats[ 1 ] );
	return ( m?.[ 1 ] || '' ).trim() || null;
};

const parseWith = ( v, dec, grp, places ) => {
	const key = `${ dec }|${ grp }|${ places }`;
	let re = parseCache.get( key );
	if ( ! re ) {
		const intP = grp
			? `(?:\\d+|\\d{1,3}(?:${ escRe( grp ) }\\d{3})+)`
			: '\\d+';
		const fracP =
			places > 0 ? `(?:${ escRe( dec ) }(\\d{1,${ places }}))?` : '';
		re = new RegExp( `^(${ intP })${ fracP }$`, 'u' );
		parseCache.set( key, re );
	}
	const m = v.match( re );
	return m
		? [ grp ? m[ 1 ].replaceAll( grp, '' ) : m[ 1 ], m[ 2 ] || '' ]
		: null;
};

const parseFlexible = ( src, cfgDec, places ) => {
	let v = src;
	for ( const sep of [ ' ', "'" ] ) {
		if ( v.includes( sep ) ) {
			if ( ! FLEX_RE[ sep ].test( v ) ) {
				return null;
			}
			v = v.replaceAll( sep, '' );
		}
	}
	const comma = v.lastIndexOf( ',' );
	const dot = v.lastIndexOf( '.' );
	if ( comma >= 0 && dot >= 0 ) {
		const dec = comma > dot ? ',' : '.';
		return parseWith( v, dec, dec === ',' ? '.' : ',', places );
	}
	let sep = '';
	if ( comma >= 0 ) {
		sep = ',';
	} else if ( dot >= 0 ) {
		sep = '.';
	}
	if ( ! sep ) {
		return /^\d+$/u.test( v ) ? [ v, '' ] : null;
	}
	if ( sep !== cfgDec && ONLY_GROUP_RE[ sep ].test( v ) ) {
		return [ v.replaceAll( sep, '' ), '' ];
	}
	return parseWith( v, sep, '', places );
};

const parseDecimal = ( src, cfg ) => {
	let v = trimEdge(
		String( src )
			.replace( /[\u00a0\u202f]/gu, ' ' )
			.replace( /[’‘]/gu, "'" )
	);
	if ( cfg.type === 'currency' ) {
		v = stripCurrency( v, cfg.symbol );
		if ( v === null ) {
			return null;
		}
	}
	if ( ! /^-?[0-9.,' ]+$/u.test( v ) ) {
		return null;
	}
	const neg = v.startsWith( '-' );
	v = neg ? v.slice( 1 ) : v;
	const parts =
		parseWith( v, cfg.decimal, cfg.grouping, cfg.places ) ||
		parseFlexible( v, cfg.decimal, cfg.places );
	if ( ! parts ) {
		return null;
	}
	let [ integer, frac ] = parts;
	if ( frac.length > cfg.places || frac.length > 15 ) {
		return null;
	}
	integer = integer.replace( /^0+/, '' ) || '0';
	frac = frac.replace( /0+$/, '' );
	if ( `${ integer }${ frac }`.replace( /^0+/, '' ).length > 15 ) {
		return null;
	}
	const canon = integer + ( frac ? `.${ frac }` : '' );
	return neg && canon !== '0' ? `-${ canon }` : canon;
};

const parseEvidence = ( cfg, raw ) => {
	if ( raw === '' ) {
		return '';
	}
	if ( cfg.type === 'number' ) {
		return parseInteger( raw );
	}
	if ( cfg.type === 'date' ) {
		return parseDate( raw, cfg.pattern );
	}
	if ( cfg.type === 'time' ) {
		return parseTime( raw, cfg.pattern );
	}
	return parseDecimal( raw, cfg );
};

const inspect = ( el, value ) => {
	const cfg = settings( el );
	const raw = sanitizeEvidence( value );
	return { cfg, raw, parsed: parseEvidence( cfg, raw ) };
};

export const parseStructuredValue = ( el, value = el?.value || '' ) => {
	const { cfg, parsed } = inspect( el, value );
	return PARSED.has( cfg.type ) ? parsed : null;
};

export const normalizeStructuredValue = ( el, value = el?.value || '' ) => {
	const { raw, parsed } = inspect( el, value );
	return parsed === null ? raw : parsed;
};

export const structuredValueEvidence = ( el, value = el?.value || '' ) => {
	const { raw, parsed } = inspect( el, value );
	return { raw, normalized: parsed ?? '', parseValid: parsed !== null };
};

const formatCanonical = ( cfg, canon ) => {
	if ( cfg.type === 'date' ) {
		const [ y, m, d ] = canon.split( '-' );
		const map = {
			'DD/MM/YYYY': `${ d }/${ m }/${ y }`,
			'MM/DD/YYYY': `${ m }/${ d }/${ y }`,
			'YYYY-MM-DD': canon,
		};
		return map[ cfg.pattern ] || `${ d }.${ m }.${ y }`;
	}
	if ( cfg.type === 'time' ) {
		const [ rh, m ] = canon.split( ':' );
		if ( cfg.pattern === 'HH:MM AM/PM' ) {
			const h = Number.parseInt( rh, 10 );
			return `${ pad2( h % 12 || 12 ) }:${ m } ${ h < 12 ? 'AM' : 'PM' }`;
		}
		return cfg.pattern === 'HH.MM' ? `${ rh }.${ m }` : canon;
	}
	const neg = canon.startsWith( '-' );
	const [ rInt, rFrac = '' ] = canon.replace( /^-/, '' ).split( '.' );
	const intPart = cfg.grouping
		? rInt.replace( /\B(?=(\d{3})+(?!\d))/gu, cfg.grouping )
		: rInt;
	const frac =
		cfg.type === 'currency' ? rFrac.padEnd( cfg.places, '0' ) : rFrac;
	return `${ neg ? '-' : '' }${ intPart }${ frac ? cfg.decimal + frac : '' }`;
};

export const formatStructuredValue = ( el, value = el?.value || '' ) => {
	const { cfg, parsed } = inspect( el, value );
	return ! PARSED.has( cfg.type ) || ! parsed
		? String( value )
		: formatCanonical( cfg, parsed );
};

const partialPattern = ( cfg, raw ) => {
	if ( cfg.type === 'time' && cfg.pattern === 'HH:MM AM/PM' ) {
		return raw.toUpperCase();
	}
	const digits = raw.replace( /\D+/gu, '' );
	let i = 0;
	let out = '';
	for ( const ch of cfg.pattern ) {
		if ( 'DMYH'.includes( ch ) ) {
			if ( i >= digits.length ) {
				break;
			}
			out += digits[ i++ ];
		} else if ( i > 0 && i < digits.length ) {
			out += ch;
		}
	}
	return out;
};

export const bindStructuredTextFields = ( form ) => {
	for ( const el of form.querySelectorAll( 'input[data-pwforms-type]' ) ) {
		if (
			! DISPLAY.has( el?.dataset?.pwformsType || '' ) ||
			el.dataset.pwformsStructuredBound === 'true'
		) {
			continue;
		}
		el.dataset.pwformsStructuredBound = 'true';
		el.dataset.pwformsIdlePlaceholder = el.placeholder || '';
		const cfg = settings( el );
		const formatNow = () => {
			if ( el.value ) {
				const parsed = parseEvidence(
					cfg,
					sanitizeEvidence( el.value )
				);
				if ( parsed ) {
					el.value = formatCanonical( cfg, parsed );
				}
			}
		};
		formatNow();
		el.addEventListener( 'focus', () => {
			if ( ! el.value ) {
				el.placeholder = el.dataset.pwformsMask || '';
			}
		} );
		if ( cfg.type === 'date' || cfg.type === 'time' ) {
			el.addEventListener( 'input', () => {
				el.value = partialPattern( cfg, el.value );
			} );
		}
		el.addEventListener( 'blur', () => {
			el.placeholder = el.dataset.pwformsIdlePlaceholder || '';
			formatNow();
		} );
	}
};
