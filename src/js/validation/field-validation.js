/**
 * Evaluate server-compiled field validation records.
 *
 * @package
 */

import { createFormulaRuntime } from '../formulas/formula-engine';
import { foldFormulaIdentifier } from '../formulas/formula-variables';
import { sanitizeValidationPlainText } from './plain-text';

const FORMAT_TYPE_RE =
	/^(?:email|phone|url|integer|date|time|decimal|currency)_format$/;
const RESERVED_RE = /^(?:value|empty|parsevalid)$/;
const TYPE_RE = /^[a-z][a-z0-9_-]*$/u;
const ASCII_RE = /^[ -~]*$/;
const CAPABILITIES = { temporal: true };
const SERVER_ONLY = {
	wordpress_username_available: '=isWordPressUsernameAvailable(%value%)',
	wordpress_email_available: '=isWordPressEmailAvailable(%value%)',
};
const BASE_KEYS = 'id,type,predicate,message,dependencies';
const UNKNOWN_VAR = {
	found: false,
	key: null,
	value: null,
	error: 'formula_unknown_variable',
};
const runtime = createFormulaRuntime();
const aliasCache = new Map();
const predicateCache = new Map();
let utf8Encoder = null;

const isStr = ( v ) => typeof v === 'string';
const toHex = ( n ) => n.toString( 16 ).padStart( 2, '0' );
const cacheSet = ( map, key, val ) => {
	if ( map.size >= 512 ) {
		map.delete( map.keys().next().value );
	}
	map.set( key, val );
	return val;
};
const foldId = ( id ) =>
	isStr( id ) && ASCII_RE.test( id )
		? id.trim().toLowerCase()
		: foldFormulaIdentifier( id );

export const validationDependencyAlias = ( key ) => {
	const text = String( key );
	const cached = aliasCache.get( text );
	if ( cached ) {
		return cached;
	}
	let hex;
	if ( typeof globalThis.TextEncoder === 'function' ) {
		utf8Encoder ??= new globalThis.TextEncoder();
		hex = Array.from( utf8Encoder.encode( text ), toHex ).join( '' );
	} else {
		hex = encodeURIComponent( text ).replace(
			/%([0-9A-F]{2})|./gi,
			( m, h ) => ( h ? h.toLowerCase() : toHex( m.charCodeAt( 0 ) ) )
		);
	}
	const alias = `pwdep_${ hex }`;
	return text.length <= 2045 ? cacheSet( aliasCache, text, alias ) : alias;
};

const isScalar = ( v ) =>
	v === null || /^(?:string|boolean|number)$/.test( typeof v );

const rawIsEmpty = ( raw, type ) => {
	if ( Array.isArray( raw ) ) {
		return raw.every( ( item ) => rawIsEmpty( item, type ) );
	}
	return (
		raw === null ||
		raw === false ||
		raw === '' ||
		( isStr( raw ) && type !== 'password' && raw.trim() === '' )
	);
};

export const validationValue = ( raw, normalized, parseValid, type ) => {
	const clean = ( v ) =>
		! isStr( v ) || type === 'password'
			? v
			: sanitizeValidationPlainText( v, type === 'textarea' );
	let sanitized = '';
	if ( Array.isArray( raw ) ) {
		sanitized = raw.filter( isScalar ).map( clean );
	} else if ( isScalar( raw ) ) {
		sanitized = clean( raw );
	}
	return {
		raw: sanitized,
		normalized,
		parseValid: parseValid === true,
		empty: rawIsEmpty( sanitized, type ),
		type,
	};
};

const validRecord = ( r ) => {
	if ( ! r || typeof r !== 'object' || Array.isArray( r ) ) {
		return false;
	}
	const serverOnly = r.serverOnly === true;
	const deps = r.dependencies;
	return (
		Object.keys( r ).join( ',' ) ===
			( serverOnly ? `${ BASE_KEYS },serverOnly` : BASE_KEYS ) &&
		[ r.id, r.type, r.predicate, r.message ].every( isStr ) &&
		TYPE_RE.test( r.type ) &&
		r.predicate.startsWith( '=' ) &&
		Array.isArray( deps ) &&
		deps.length <= 512 &&
		serverOnly === Object.hasOwn( SERVER_ONLY, r.type ) &&
		( ! serverOnly ||
			( SERVER_ONLY[ r.type ] === r.predicate && ! deps.length ) ) &&
		deps.every(
			( d ) =>
				isStr( d ) &&
				d.length > 0 &&
				d.length <= 2045 &&
				validationDependencyAlias( d ).length <= 4096
		) &&
		( deps.length <= 1 || new Set( deps ).size === deps.length )
	);
};

export const normalizeCompiledValidationRules = ( records ) => {
	if ( typeof records === 'undefined' ) {
		return [];
	}
	return Array.isArray( records ) &&
		records.length <= 20 &&
		records.every( validRecord )
		? records
		: null;
};

const inspectPredicate = ( predicate ) => {
	const cached = predicateCache.get( predicate );
	if ( cached ) {
		return cached;
	}
	const { error, dependencies } = runtime.inspectFormula(
		predicate.slice( 1 ),
		CAPABILITIES
	);
	return cacheSet( predicateCache, predicate, {
		error,
		deps: error
			? null
			: dependencies.filter( ( d ) => ! RESERVED_RE.test( foldId( d ) ) ),
	} );
};

const foundVar = ( key, value ) => ( { found: true, key, value, error: null } );

export const evaluateFieldValidation = (
	records,
	value,
	contextValues = {},
	formulaContext = {},
	genericMessage = ''
) => {
	const fallback =
		( isStr( genericMessage ) && genericMessage ) ||
		( isStr( formulaContext?.genericMessage ) &&
			formulaContext.genericMessage ) ||
		'This validation rule is invalid.';
	const compiled = normalizeCompiledValidationRules( records );
	if ( compiled === null ) {
		return { valid: false, messages: [ fallback ] };
	}
	const evalRule = ( rec ) => {
		if ( rec.serverOnly === true ) {
			return null;
		}
		const { error, deps } = inspectPredicate( rec.predicate );
		const declared = rec.dependencies;
		if ( error || deps.length !== declared.length ) {
			return fallback;
		}
		let depValues = null;
		if ( declared.length ) {
			depValues = new Map();
			for ( let i = 0; i < declared.length; i += 1 ) {
				const key = declared[ i ];
				const alias = validationDependencyAlias( key );
				if (
					deps[ i ] !== alias ||
					! contextValues ||
					! Object.hasOwn( contextValues, key )
				) {
					return fallback;
				}
				depValues.set( alias, contextValues[ key ] );
			}
		}
		const resolver = {
			resolve( id ) {
				const k = foldId( id );
				if ( k === 'value' || k === 'empty' || k === 'parsevalid' ) {
					const key = k === 'parsevalid' ? 'parseValid' : k;
					return foundVar(
						key,
						k === 'value' ? value.normalized : value[ key ]
					);
				}
				return depValues?.has( k )
					? foundVar( k, depValues.get( k ) )
					: UNKNOWN_VAR;
			},
		};
		const res = runtime.evaluateCondition(
			rec.predicate,
			resolver,
			formulaContext,
			CAPABILITIES
		);
		return res.success && res.value === true ? null : rec.message;
	};
	const run = ( list ) => list.map( evalRule ).filter( ( m ) => m !== null );
	const finish = ( messages ) => ( { valid: ! messages.length, messages } );
	if ( value?.empty === true ) {
		return finish(
			run( compiled.filter( ( r ) => r.type === 'required' ) )
		);
	}
	const formats = compiled.filter( ( r ) => FORMAT_TYPE_RE.test( r.type ) );
	if ( value?.parseValid !== true ) {
		return finish( formats.length ? run( formats ) : [ fallback ] );
	}
	const bad = formats.length ? run( formats ) : [];
	if ( bad.length ) {
		return finish( bad );
	}
	return finish(
		run(
			formats.length
				? compiled.filter( ( r ) => ! FORMAT_TYPE_RE.test( r.type ) )
				: compiled
		)
	);
};
