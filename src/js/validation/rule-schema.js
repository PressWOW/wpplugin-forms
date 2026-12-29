/**
 * Editor-side semantic validation rule normalization.
 *
 * @package
 */

import { __ } from '@wordpress/i18n';
import { createUuid, UUID_PATTERN } from '../shared/uuid';
import {
	limitValidationPlainText,
	phpTrim,
	sanitizeValidationPlainText,
	scrubInvalidUnicode,
} from './plain-text';

export { sanitizeValidationPlainText };

const MAX_RULES = 20;
const INVALID = Symbol();
const INVALID_MSG = __( 'This validation rule is invalid.', 'presswow-forms' );
const isInt = Number.isInteger;
const isObj = ( v ) =>
	v !== null && typeof v === 'object' && ! Array.isArray( v );
const hasItem = ( list, item ) =>
	Array.isArray( list ) && list.includes( item );
const bounded = ( list ) =>
	Array.isArray( list ) ? list.slice( 0, 1000 ) : [];
const editorDefs = () =>
	globalThis.pwformsEditorConfig?.validationRuleDefinitions || {};
const sanitizeKey = ( v ) =>
	typeof v === 'string' ? v.toLowerCase().replace( /[^a-z0-9_-]/g, '' ) : '';

const sanitizeKeyRef = ( v ) => {
	if ( typeof v !== 'string' ) {
		return '';
	}
	const lo = v.toLowerCase();
	return lo.includes( '%' ) && /^(?:[a-z0-9_-]|%[a-f0-9]{2})+$/u.test( lo )
		? lo
		: sanitizeKey( v );
};

export const mandatoryId = ( type, def = editorDefs()[ type ] ) =>
	typeof def?.mandatoryId === 'string' && def.mandatoryId.trim()
		? def.mandatoryId.trim()
		: `mandatory-${ String( type ).replace( /_/g, '-' ) }`;

const fieldType = ( f ) => {
	const t = sanitizeKey( f?.inputType ) || sanitizeKey( f?.type );
	return t === 'textfield' ? 'text' : t;
};

const phpBoolean = ( v ) => {
	if ( Array.isArray( v ) ) {
		return v.length > 0;
	}
	if ( isObj( v ) ) {
		return Object.keys( v ).length > 0;
	}
	return typeof v === 'number' ? v !== 0 : Boolean( v ) && v !== '0';
};

const FORMAT_CHECKS = {
	canonical_decimal: ( v ) => {
		if ( ! /^-?(?:0|[1-9]\d*)(?:\.\d+)?$/u.test( v ) ) {
			return false;
		}
		const [ i, f = '' ] = v.replace( '-', '' ).split( '.', 2 );
		return (
			`${ i }${ f }`.replace( /^0+/u, '' ).length <= 15 && f.length <= 15
		);
	},
	date: ( v ) => {
		const [ , y, mo, d ] =
			/^(\d{4})-(\d{2})-(\d{2})$/u.exec( v )?.map( Number ) || [];
		if ( ! y ) {
			return false;
		}
		const dt = new Date( 0 );
		dt.setUTCFullYear( y, mo - 1, d );
		return (
			dt.getUTCFullYear() === y &&
			dt.getUTCMonth() === mo - 1 &&
			dt.getUTCDate() === d
		);
	},
	key: ( v ) => sanitizeKeyRef( v ) !== '',
	time: ( v ) => /^(?:[01]\d|2[0-3]):[0-5]\d$/u.test( v ),
};

const normalizeSchemaValue = ( v, s ) => {
	if ( ! isObj( s ) ) {
		return INVALID;
	}
	const { type, coerce, minimum: lo, maximum: hi, format } = s;
	if ( type === 'boolean' ) {
		if ( coerce === 'php_boolean' ) {
			return phpBoolean( v );
		}
		return typeof v === 'boolean' ? v : INVALID;
	}
	if ( type === 'integer' ) {
		const digits =
			coerce === 'digit_string' &&
			typeof v === 'string' &&
			/^\d+$/u.test( v );
		const n = isInt( v ) || digits ? Number( v ) : NaN;
		return Number.isSafeInteger( n ) &&
			isInt( lo ) &&
			isInt( hi ) &&
			n >= lo &&
			n <= hi
			? n
			: INVALID;
	}
	if ( type !== 'string' || typeof v !== 'string' ) {
		return INVALID;
	}
	let str = s.scrubInvalidUtf8 ? scrubInvalidUnicode( v ) : v;
	str = s.trim ? phpTrim( str ) : str;
	const { minCodePoints: min, maxCodePoints: max } = s;
	if (
		( Array.isArray( s.enum ) && ! s.enum.includes( str ) ) ||
		( format && ! FORMAT_CHECKS[ format ]?.( str ) )
	) {
		return INVALID;
	}
	const len = isInt( min ) || isInt( max ) ? Array.from( str ).length : -1;
	if ( ( isInt( min ) && len < min ) || ( isInt( max ) && len > max ) ) {
		return INVALID;
	}
	return format === 'key' ? sanitizeKeyRef( str ) : str;
};

const normalizeProps = ( params, props, required ) => {
	const map = Array.isArray( props ) && ! props.length ? {} : props;
	if ( ! isObj( map ) || ! Array.isArray( required ) ) {
		return null;
	}
	const out = {};
	for ( const [ k, prop ] of Object.entries( map ) ) {
		const hasVal = Object.hasOwn( params, k );
		if ( ! hasVal && ! Object.hasOwn( prop, 'default' ) ) {
			if ( required.includes( k ) ) {
				return null;
			}
			continue;
		}
		const clean = normalizeSchemaValue(
			hasVal ? params[ k ] : prop.default,
			prop
		);
		if ( clean === INVALID ) {
			return null;
		}
		out[ k ] = clean;
	}
	return out;
};

const normalizeParameters = ( params, { parameterSchema: s } ) => {
	if ( ! isObj( s ) || s.additionalProperties !== false ) {
		return null;
	}
	const base = normalizeProps( params, s.properties, s.required );
	if ( ! base || ! s.discriminator ) {
		return base;
	}
	const { property, mapping } = s.discriminator;
	const branch = isObj( mapping ) ? mapping[ base[ property ] ] : null;
	const extra = isObj( branch )
		? normalizeProps( params, branch.properties, branch.required )
		: null;
	return extra ? { ...base, ...extra } : null;
};

const plainParams = ( v ) => {
	if ( Array.isArray( v ) && ! v.length ) {
		return {};
	}
	const proto = isObj( v ) ? Object.getPrototypeOf( v ) : -1;
	return proto === Object.prototype || proto === null ? v : null;
};

const entryType = ( e ) =>
	isObj( e ) ? limitValidationPlainText( e.type, 100 ) : '';
const authoredRule = ( id, type ) => ( {
	id,
	type,
	parameters: {},
	messageMode: 'default',
	message: '',
} );
const mandatoryTypesFor = ( defs, target ) =>
	Object.entries( defs )
		.filter(
			( [ , d ] ) =>
				isObj( d ) &&
				hasItem( d.supportedFields, target ) &&
				hasItem( d.mandatoryFor, target )
		)
		.map( ( [ t ] ) => t )
		.slice( 0, MAX_RULES );

const buildRule = ( id, type, entry, mandatory, parameters, def ) => {
	const valid = parameters !== null;
	const obj = isObj( entry );
	return {
		id,
		type,
		parameters: valid ? parameters : {},
		messageMode:
			obj && entry.messageMode === 'custom' ? 'custom' : 'default',
		message: obj ? limitValidationPlainText( entry.message, 500 ) : '',
		compiler: valid ? def.compiler : 'invalid',
		mandatory,
		...( valid ? {} : { invalid: true, error: INVALID_MSG } ),
		...( obj && entry.managedBy === 'register_user'
			? { managedBy: 'register_user' }
			: {} ),
	};
};

const normalizeEntry = ( entry, type, def, target, mandatory, seen ) => {
	const obj = isObj( entry );
	const id = mandatory
		? mandatoryId( type, def )
		: ( obj && limitValidationPlainText( entry.id, 100 ) ) || '';
	const idKey = id.toLowerCase();
	let params = null;
	if ( ( mandatory || UUID_PATTERN.test( id ) ) && ! seen.has( idKey ) ) {
		seen.add( idKey );
		if ( obj && hasItem( def?.supportedFields, target ) ) {
			const plain = plainParams( entry.parameters ?? {} );
			const norm = plain ? normalizeParameters( plain, def ) : null;
			params = isObj( norm ) ? norm : null;
		}
	}
	return buildRule( id, type, entry, mandatory, params, def );
};

export const normalizeValidationRules = (
	field = {},
	definitions = editorDefs()
) => {
	const defs = isObj( definitions ) ? definitions : {};
	const target = fieldType( field );
	const mandatoryTypes = mandatoryTypesFor( defs, target );
	const mandatorySet = new Set( mandatoryTypes );
	const singletons = new Set();
	const seenIds = new Set();
	const found = new Set();
	const normalized = [];

	for ( const entry of bounded( field?.validationRules ) ) {
		const type = entryType( entry );
		const def = defs[ type ];
		if ( def?.singleton === true && singletons.has( type ) ) {
			continue;
		}
		singletons.add( type );
		const mandatory = mandatorySet.has( type );
		if ( mandatory ) {
			found.add( type );
		}
		normalized.push(
			normalizeEntry( entry, type, def, target, mandatory, seenIds )
		);
	}
	const restored = mandatoryTypes
		.filter( ( t ) => ! found.has( t ) )
		.map( ( t ) =>
			buildRule( mandatoryId( t, defs[ t ] ), t, {}, true, {}, defs[ t ] )
		);
	let opt = MAX_RULES - mandatoryTypes.length;
	return [ ...restored, ...normalized ]
		.filter( ( r ) => r.mandatory || ( opt -= 1 ) >= 0 )
		.slice( 0, MAX_RULES );
};

export const reconcileValidationRulesForFieldChange = (
	rules,
	sourceType,
	targetType,
	definitions = editorDefs()
) => {
	const from = sanitizeKey( sourceType );
	const to = sanitizeKey( targetType );
	if ( ! from || ! to || from === to ) {
		return Array.isArray( rules ) ? rules : [];
	}
	const source = bounded( rules );
	const defs = isObj( definitions ) ? definitions : {};
	const existing = new Set( source.map( entryType ) );
	const missing = mandatoryTypesFor( defs, to )
		.filter( ( t ) => ! existing.has( t ) )
		.map( ( t ) => authoredRule( mandatoryId( t, defs[ t ] ), t ) );
	const seenIds = new Set();
	const out = [];
	let insertAt = -1;

	for ( const entry of source ) {
		const type = entryType( entry );
		const def = defs[ type ];
		const mandFrom = hasItem( def?.mandatoryFor, from );
		if (
			! isObj( def ) ||
			normalizeEntry( entry, type, def, from, mandFrom, seenIds )
				.invalid ||
			hasItem( def.supportedFields, to )
		) {
			out.push( entry );
		} else if ( mandFrom && insertAt < 0 ) {
			insertAt = out.length;
		}
	}
	if ( missing.length ) {
		out.splice( insertAt < 0 ? out.length : insertAt, 0, ...missing );
	}
	const limited = out.slice( 0, MAX_RULES );
	return limited.length === source.length &&
		limited.every( ( e, i ) => e === source[ i ] )
		? rules
		: limited;
};

export const synchronizeRequiredRule = ( rules, enabled, options = {} ) => {
	const source = Array.isArray( rules ) ? rules : [];
	if ( enabled === source.some( ( r ) => r?.type === 'required' ) ) {
		return source;
	}
	if ( ! enabled ) {
		return source.filter( ( r ) => r?.type !== 'required' );
	}
	const used = new Set(
		source.flatMap( ( r ) =>
			typeof r?.id === 'string' && UUID_PATTERN.test( r.id )
				? [ r.id.toLowerCase() ]
				: []
		)
	);
	const raw = (
		typeof options.idFactory === 'function' ? options.idFactory : createUuid
	)();
	let id =
		typeof raw === 'string' &&
		UUID_PATTERN.test( raw ) &&
		! used.has( raw.toLowerCase() )
			? raw
			: '';
	for ( let n = used.size + 1; ! id; n += 1 ) {
		const candidate = `00000000-0000-4000-8000-${ n
			.toString( 16 )
			.padStart( 12, '0' ) }`;
		if ( ! used.has( candidate ) ) {
			id = candidate;
		}
	}
	return [ authoredRule( id, 'required' ), ...source ];
};
