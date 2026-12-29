/**
 * Formula-capable authored template segment scanner and resolver.
 *
 * @package
 */

export const TEMPLATE_LIMITS = Object.freeze( {
	templateLength: 20000,
	templateSegments: 100,
	outputLength: 100000,
} );

const HEX_PAIR_RE = /^[0-9a-f]{2}$/iu;
const OCTET_CTX_RE = /[/?&=#\r\n]/u;
const RFC3986_RE = /[!'()*]/gu;
const err = ( code ) => Object.assign( new Error( code ), { code } );

export const findFormulaEnd = ( src, start ) => {
	let depth = 1;
	let quote = 0;
	for ( let i = start; i < src.length; i += 1 ) {
		const c = src.charCodeAt( i );
		if ( quote ) {
			if ( c === 92 ) {
				i += 1;
			} else if ( c === quote ) {
				quote = 0;
			}
		} else if ( c === 39 || c === 34 ) {
			quote = c;
		} else if ( c === 40 ) {
			depth += 1;
		} else if ( c === 41 ) {
			depth -= 1;
			if ( depth === 0 ) {
				return i;
			}
		}
	}
	return -1;
};

const isOctet = ( s, i ) =>
	i + 2 < s.length &&
	s.charCodeAt( i ) === 37 &&
	HEX_PAIR_RE.test( s.slice( i + 1, i + 3 ) );

const isOctetCtx = ( s, start, end, raw, resolver ) => {
	if ( ! isOctet( s, start ) ) {
		return false;
	}
	if ( OCTET_CTX_RE.test( raw ) ) {
		return true;
	}
	const nextEnd = s.indexOf( '%', end + 1 );
	if ( nextEnd === -1 ) {
		return isOctet( s, end );
	}
	if ( resolver ) {
		const nextId = s.slice( end + 1, nextEnd ).trim();
		return nextId !== '' && resolver.resolve( nextId ).found === true;
	}
	return end === start + 3 || ( isOctet( s, end ) && isOctet( s, nextEnd ) );
};

export const templateSegments = ( src, resolver = null ) => {
	if ( ! src.includes( '%' ) && ! src.includes( '(=' ) ) {
		return src ? [ { type: 'literal', value: src } ] : [];
	}
	const segs = [];
	let lit = '';
	let pos = 0;
	const push = ( seg ) => {
		if ( lit ) {
			segs.push( { type: 'literal', value: lit } );
			lit = '';
		}
		if ( seg ) {
			segs.push( seg );
		}
		if ( segs.length > TEMPLATE_LIMITS.templateSegments ) {
			throw err( 'formula_too_many_segments' );
		}
	};
	while ( pos < src.length ) {
		const pct = src.indexOf( '%', pos );
		const frm = src.indexOf( '(=', pos );
		const hasPct = pct !== -1 && ( frm === -1 || pct < frm );
		const next = hasPct ? pct : frm;
		if ( next === -1 ) {
			lit += src.slice( pos );
			break;
		}
		lit += src.slice( pos, next );
		pos = next;
		if ( ! hasPct ) {
			const end = findFormulaEnd( src, pos + 2 );
			if ( end === -1 ) {
				throw err( 'formula_syntax_error' );
			}
			push( { type: 'formula', value: src.slice( pos + 2, end ) } );
			pos = end + 1;
			continue;
		}
		const end = src.indexOf( '%', pos + 1 );
		if ( end !== -1 ) {
			const raw = src.slice( pos + 1, end );
			const id = raw.trim();
			const known = id !== '' && resolver?.resolve( id ).found === true;
			if ( known || ! isOctetCtx( src, pos, end, raw, resolver ) ) {
				if ( id ) {
					push( { type: 'placeholder', value: id } );
				}
				pos = end + 1;
				continue;
			}
		}
		const step = isOctet( src, pos ) ? 3 : 1;
		lit += src.slice( pos, pos + step );
		pos += step;
	}
	push( null );
	return segs;
};

const encodeRfc3986 = ( v ) => {
	try {
		return encodeURIComponent( v ).replace(
			RFC3986_RE,
			( c ) => `%${ c.charCodeAt( 0 ).toString( 16 ).toUpperCase() }`
		);
	} catch {
		throw err( 'formula_invalid_source' );
	}
};

const resolveWith = ( eng, src, vars = {}, opts = {}, cache = null ) => {
	try {
		eng.validSource( src, TEMPLATE_LIMITS.templateLength );
	} catch ( e ) {
		return eng.failure( e.code || 'formula_invalid_source' );
	}
	const whole = src.charCodeAt( 0 ) === 61;
	if ( ! whole && ! src.includes( '%' ) && ! src.includes( '(=' ) ) {
		return eng.success( src, [], 'string' );
	}
	const resolver = eng.asResolver( vars );
	const deps = [];
	const addDep = ( k ) => {
		if ( ! deps.includes( k ) ) {
			deps.push( k );
		}
	};
	const fmt = ( v ) => {
		const s = eng.canonicalScalar( v );
		return opts.encode ? encodeRfc3986( s ) : s;
	};
	const evalExpr = ( expr ) => {
		if ( opts.strictReferences ) {
			const insp = eng.inspectFormulaWithCache( expr, {}, cache );
			if ( insp.error ) {
				insp.dependencies.forEach( addDep );
				return eng.failure( insp.error, deps );
			}
			for ( const id of insp.dependencies ) {
				const r = resolver.resolve( id );
				addDep( r.found ? r.key : id );
				if ( ! r.found ) {
					return eng.failure(
						r.error || 'formula_unknown_variable',
						deps
					);
				}
			}
		}
		const ev = eng.evaluateFormulaWithCache(
			expr,
			resolver,
			{},
			{},
			cache
		);
		ev.dependencies.forEach( addDep );
		return ev.success ? ev : eng.failure( ev.error, deps );
	};
	try {
		const segs = whole
			? [ { type: 'formula', value: src.slice( 1 ) } ]
			: templateSegments( src, resolver );
		let out = '';
		for ( const seg of segs ) {
			if ( seg.type === 'literal' ) {
				out = eng.checkedString( out + seg.value );
			} else if ( seg.type === 'placeholder' ) {
				const r = resolver.resolve( seg.value );
				addDep( r.found ? r.key : seg.value );
				out = eng.checkedString( out + fmt( r.found ? r.value : '' ) );
			} else {
				const ev = evalExpr( seg.value );
				if ( ! ev.success ) {
					return ev;
				}
				out = eng.checkedString( out + fmt( ev.value ) );
			}
		}
		return eng.success( out, deps, 'string' );
	} catch ( e ) {
		return eng.failure( e.code || 'formula_syntax_error', deps );
	}
};

export const createTemplateResolver = ( eng ) => ( src, vars, opts, cache ) =>
	resolveWith( eng, src, vars, opts, cache );
