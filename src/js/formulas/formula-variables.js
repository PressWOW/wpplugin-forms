/**
 * Safe formula-variable lookup and dependency canonicalization.
 *
 * @package
 */

const NON_ASCII_RE = /[^\x00-\x7f]/;

export const foldFormulaText = ( value ) => {
	if ( ! NON_ASCII_RE.test( value ) ) {
		return value.toLowerCase();
	}
	let folded = value;
	for ( let pass = 0; pass < 3; pass += 1 ) {
		let next = '';
		for ( const cp of folded ) {
			next += cp === '\u0131' ? cp : cp.toUpperCase().toLowerCase();
		}
		if ( next === folded ) {
			return next;
		}
		folded = next;
	}
	return folded;
};

export const foldFormulaIdentifier = ( value ) =>
	typeof value === 'string' ? foldFormulaText( value.trim() ) : '';

const miss = ( error = 'formula_unknown_variable', key = null ) => ( {
	found: false,
	key,
	value: null,
	error,
} );
const UNKNOWN = Object.freeze( miss() );
const descriptorIndexes = new WeakMap();

const descriptorIndex = ( descriptors ) => {
	const src = Array.isArray( descriptors ) ? descriptors : [];
	let idx = descriptorIndexes.get( src );
	if ( idx ) {
		return idx;
	}
	const keys = new Map();
	const labels = new Map();
	src.forEach( ( d, index ) => {
		const key = typeof d?.key === 'string' ? d.key.trim() : '';
		if ( ! key ) {
			return;
		}
		const entry = { key, index };
		const nk = foldFormulaIdentifier( key );
		if ( nk && ! keys.has( nk ) ) {
			keys.set( nk, entry );
		}
		const nl = foldFormulaIdentifier( d?.label );
		if ( nl ) {
			labels.set( nl, [ ...( labels.get( nl ) || [] ), entry ] );
		}
	} );
	idx = { keys, labels };
	descriptorIndexes.set( src, idx );
	return idx;
};

export const createFormulaVariables = (
	descriptors,
	values,
	beforeIndex = Infinity
) => {
	let stored;
	if ( values instanceof Map ) {
		stored = new Map( values );
	} else {
		const ok =
			values && typeof values === 'object' && ! Array.isArray( values );
		stored = new Map( ok ? Object.entries( values ) : [] );
	}
	const { keys, labels } = descriptorIndex( descriptors );
	const entry = ( d ) => {
		if ( d.index < beforeIndex ) {
			return {
				found: true,
				key: d.key,
				value: stored.has( d.key ) ? stored.get( d.key ) : '',
				error: null,
			};
		}
		return miss(
			d.index === beforeIndex
				? 'formula_self_reference'
				: 'formula_forward_reference',
			d.key
		);
	};
	const resolve = ( identifier ) => {
		const norm = foldFormulaIdentifier( identifier );
		if ( ! norm ) {
			return UNKNOWN;
		}
		const km = keys.get( norm );
		if ( km ) {
			return entry( km );
		}
		const all = labels.get( norm );
		if ( ! all ) {
			return UNKNOWN;
		}
		const scoped = all.filter( ( d ) => d.index < beforeIndex );
		if ( scoped.length === 1 ) {
			return entry( scoped[ 0 ] );
		}
		return scoped.length === 0 && all.length === 1
			? entry( all[ 0 ] )
			: UNKNOWN;
	};
	const canonicalizeDependencies = ( ids ) => {
		const out = [];
		const errors = [];
		for ( const id of Array.isArray( ids ) ? ids : [] ) {
			const r = resolve( id );
			if ( ! r.found ) {
				errors.push( { identifier: id, error: r.error } );
			} else if ( ! out.includes( r.key ) ) {
				out.push( r.key );
			}
		}
		return { keys: out, errors };
	};
	return { resolve, canonicalizeDependencies };
};
