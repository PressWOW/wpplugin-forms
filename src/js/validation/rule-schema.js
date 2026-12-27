/**
 * Editor-side semantic validation rule normalization.
 *
 * PHP remains authoritative for persistence and runtime compilation. These
 * helpers keep authoring state deterministic and fail closed without copying
 * server-only callbacks into the editor.
 *
 * @package
 */

import { __ } from '@wordpress/i18n';
import { createUuid } from '../shared/uuid';

const MAX_RULES = 20;
const MAX_INPUT_RULES = 1000;
const UUID_PATTERN =
	/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const BUILTIN_MANDATORY_TYPES = new Set( [
	'email_format',
	'phone_format',
	'url_format',
	'integer_format',
	'date_format',
	'time_format',
	'decimal_format',
	'currency_format',
] );
const UNPAIRED_SURROGATE_PATTERN =
	/[\ud800-\udbff](?![\udc00-\udfff])|(^|[^\ud800-\udbff])[\udc00-\udfff]/gu;
const WORDPRESS_ENTITY_NAMES = new Set(
	'nbsp iexcl cent pound curren yen brvbar sect uml copy ordf laquo not shy reg macr deg plusmn acute micro para middot cedil ordm raquo iquest Agrave Aacute Acirc Atilde Auml Aring AElig Ccedil Egrave Eacute Ecirc Euml Igrave Iacute Icirc Iuml ETH Ntilde Ograve Oacute Ocirc Otilde Ouml times Oslash Ugrave Uacute Ucirc Uuml Yacute THORN szlig agrave aacute acirc atilde auml aring aelig ccedil egrave eacute ecirc euml igrave iacute icirc iuml eth ntilde ograve oacute ocirc otilde ouml divide oslash ugrave uacute ucirc uuml yacute thorn yuml quot amp lt gt apos OElig oelig Scaron scaron Yuml circ tilde ensp emsp thinsp zwnj zwj lrm rlm ndash mdash lsquo rsquo sbquo ldquo rdquo bdquo dagger Dagger permil lsaquo rsaquo euro fnof Alpha Beta Gamma Delta Epsilon Zeta Eta Theta Iota Kappa Lambda Mu Nu Xi Omicron Pi Rho Sigma Tau Upsilon Phi Chi Psi Omega alpha beta gamma delta epsilon zeta eta theta iota kappa lambda mu nu xi omicron pi rho sigmaf sigma tau upsilon phi chi psi omega thetasym upsih piv bull hellip prime Prime oline frasl weierp image real trade alefsym larr uarr rarr darr harr crarr lArr uArr rArr dArr hArr forall part exist empty nabla isin notin ni prod sum minus lowast radic prop infin ang and or cap cup int sim cong asymp ne equiv le ge sub sup nsub sube supe oplus otimes perp sdot lceil rceil lfloor rfloor lang rang loz spades clubs hearts diams sup1 sup2 sup3 frac14 frac12 frac34 there4'.split(
		' '
	)
);
const INVALID_RULE_MESSAGE = __(
	'This validation rule is invalid.',
	'presswow-forms'
);

const isObject = ( value ) =>
	value !== null && typeof value === 'object' && ! Array.isArray( value );

const editorDefinitions = () =>
	globalThis.pwformsEditorConfig?.validationRuleDefinitions || {};

const sanitizeKey = ( value ) =>
	typeof value === 'string'
		? value.toLowerCase().replace( /[^a-z0-9_-]/g, '' )
		: '';

const sanitizeKeyReference = ( value ) => {
	if ( typeof value !== 'string' ) {
		return '';
	}
	const normalized = value.toLowerCase();
	return normalized.includes( '%' ) &&
		/^(?:[a-z0-9_-]|%[a-f0-9]{2})+$/u.test( normalized )
		? normalized
		: sanitizeKey( value );
};

const scrubInvalidUnicode = ( value ) =>
	value.replace(
		UNPAIRED_SURROGATE_PATTERN,
		( ignored, prefix = '' ) => `${ prefix }\uFFFD`
	);

const phpTrim = ( value ) =>
	value.replace( /^[ \t\n\r\0\v]+|[ \t\n\r\0\v]+$/gu, '' );

const validUnicodeCodePoint = ( value ) =>
	value === 0x9 ||
	value === 0xa ||
	value === 0xd ||
	( value >= 0x20 && value <= 0xd7ff ) ||
	( value >= 0xe000 && value <= 0xfffd ) ||
	( value >= 0x10000 && value <= 0x10ffff );

const normalizeHtmlEntities = ( value ) =>
	value
		.replace( /&/gu, '&amp;' )
		.replace( /&amp;#(0*[1-9][0-9]{0,6});/gu, ( match, digits ) => {
			const codePoint = Number( digits );
			return validUnicodeCodePoint( codePoint )
				? `&#${ String( codePoint ).padStart( 3, '0' ) };`
				: `&amp;#${ digits };`;
		} )
		.replace(
			/&amp;#[xX](0*[1-9A-Fa-f][0-9A-Fa-f]{0,5});/gu,
			( match, digits ) => {
				const codePoint = Number.parseInt( digits, 16 );
				return validUnicodeCodePoint( codePoint )
					? `&#x${ digits.replace( /^0+/u, '' ) };`
					: `&amp;#x${ digits };`;
			}
		)
		.replace( /&amp;([A-Za-z]{2,8}[0-9]{0,2});/gu, ( match, name ) =>
			WORDPRESS_ENTITY_NAMES.has( name )
				? `&${ name };`
				: `&amp;${ name };`
		);

const escapeHtml = ( value ) =>
	normalizeHtmlEntities( value )
		.replace( /</gu, '&lt;' )
		.replace( />/gu, '&gt;' )
		.replace( /"/gu, '&quot;' )
		.replace( /'/gu, '&#039;' );

const tagEnd = ( value, start ) => {
	let quote = '';
	for ( let index = start + 1; index < value.length; index += 1 ) {
		const character = value[ index ];
		if ( quote ) {
			if ( character === quote ) {
				quote = '';
			}
			continue;
		}
		if ( character === '"' || character === "'" ) {
			quote = character;
		} else if ( character === '>' ) {
			return index;
		}
	}

	return -1;
};

const stripPlainTextMarkup = ( value ) => {
	let output = '';
	let cursor = 0;
	while ( cursor < value.length ) {
		const lessThan = value.indexOf( '<', cursor );
		if ( lessThan === -1 ) {
			return output + value.slice( cursor );
		}
		output += value.slice( cursor, lessThan );

		if ( value.startsWith( '<!--', lessThan ) ) {
			const commentEnd = value.indexOf( '-->', lessThan + 4 );
			if ( commentEnd === -1 ) {
				return output + escapeHtml( value.slice( lessThan ) );
			}
			cursor = commentEnd + 3;
			continue;
		}

		const candidate = value.slice( lessThan );
		if ( ! /^(?:<\/?[A-Za-z]|<![A-Za-z]|<\?)/u.test( candidate ) ) {
			output += '&lt;';
			cursor = lessThan + 1;
			continue;
		}

		const end = tagEnd( value, lessThan );
		if ( end === -1 ) {
			return output + escapeHtml( candidate );
		}

		const tag = value.slice( lessThan, end + 1 );
		const opening = /^<([A-Za-z][A-Za-z0-9:-]*)\b/u.exec( tag );
		const name = opening?.[ 1 ].toLowerCase();
		if ( name === 'script' || name === 'style' ) {
			const closingTag = `</${ name }>`;
			const remainder = value.slice( end + 1 );
			const closingMatch =
				name === 'script'
					? /<\/script>/i.exec( remainder )
					: /<\/style>/i.exec( remainder );
			const closingStart = closingMatch
				? end + 1 + closingMatch.index
				: -1;
			if ( closingStart !== -1 ) {
				cursor = closingStart + closingTag.length;
				continue;
			}
		}

		cursor = end + 1;
	}

	return output;
};

export const sanitizeValidationPlainText = ( value, keepNewlines = false ) => {
	if ( typeof value !== 'string' ) {
		return '';
	}

	let sanitized = stripPlainTextMarkup( scrubInvalidUnicode( value ) );
	if ( ! keepNewlines ) {
		sanitized = sanitized.replace( /[\r\n\t ]+/gu, ' ' );
	}
	sanitized = phpTrim( sanitized );

	let removedPercentOctet = false;
	let previous;
	do {
		previous = sanitized;
		sanitized = sanitized.replace( /%[a-f0-9]{2}/giu, '' );
		removedPercentOctet = removedPercentOctet || previous !== sanitized;
	} while ( previous !== sanitized );
	if ( removedPercentOctet ) {
		sanitized = phpTrim( sanitized.replace( / +/gu, ' ' ) );
	}

	return sanitized;
};

const plainText = ( value, maximum ) => {
	const sanitized = sanitizeValidationPlainText( value );

	return Array.from( sanitized ).slice( 0, maximum ).join( '' );
};

export const cloneValidationJsonSafe = (
	value,
	seen = new Set(),
	depth = 0
) => {
	if (
		value === null ||
		typeof value === 'string' ||
		typeof value === 'boolean'
	) {
		return { valid: true, value };
	}
	if ( typeof value === 'number' ) {
		return { valid: Number.isFinite( value ), value };
	}
	if ( depth > 20 || typeof value !== 'object' || seen.has( value ) ) {
		return { valid: false, value: null };
	}

	seen.add( value );
	if ( Array.isArray( value ) ) {
		const result = new Array( value.length );
		for ( let index = 0; index < value.length; index += 1 ) {
			const cloned = cloneValidationJsonSafe(
				value[ index ],
				seen,
				depth + 1
			);
			if ( ! cloned.valid ) {
				seen.delete( value );
				return { valid: false, value: null };
			}
			result[ index ] = cloned.value;
		}
		seen.delete( value );
		return { valid: true, value: result };
	}

	const prototype = Object.getPrototypeOf( value );
	if ( prototype !== Object.prototype && prototype !== null ) {
		seen.delete( value );
		return { valid: false, value: null };
	}

	const result = {};
	for ( const key of Object.keys( value ).sort() ) {
		const cloned = cloneValidationJsonSafe( value[ key ], seen, depth + 1 );
		if ( ! cloned.valid ) {
			seen.delete( value );
			return { valid: false, value: null };
		}
		result[ key ] = cloned.value;
	}
	seen.delete( value );

	return { valid: true, value: result };
};

/* eslint-disable no-bitwise */
const sha256Ascii = ( value ) => {
	const constants = [
		0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1,
		0x923f82a4, 0xab1c5ed5, 0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3,
		0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174, 0xe49b69c1, 0xefbe4786,
		0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
		0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147,
		0x06ca6351, 0x14292967, 0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13,
		0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85, 0xa2bfe8a1, 0xa81a664b,
		0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
		0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a,
		0x5b9cca4f, 0x682e6ff3, 0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208,
		0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2,
	];
	const hash = [
		0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c,
		0x1f83d9ab, 0x5be0cd19,
	];
	const bytes = Array.from( value, ( character ) =>
		character.charCodeAt( 0 )
	);
	const bitLength = bytes.length * 8;
	bytes.push( 0x80 );
	while ( bytes.length % 64 !== 56 ) {
		bytes.push( 0 );
	}
	for ( let shift = 56; shift >= 0; shift -= 8 ) {
		bytes.push( shift >= 32 ? 0 : ( bitLength >>> shift ) & 0xff );
	}

	const rotate = ( number, distance ) =>
		( number >>> distance ) | ( number << ( 32 - distance ) );
	for ( let offset = 0; offset < bytes.length; offset += 64 ) {
		const words = new Array( 64 );
		for ( let index = 0; index < 16; index += 1 ) {
			const start = offset + index * 4;
			words[ index ] =
				( bytes[ start ] << 24 ) |
				( bytes[ start + 1 ] << 16 ) |
				( bytes[ start + 2 ] << 8 ) |
				bytes[ start + 3 ];
		}
		for ( let index = 16; index < 64; index += 1 ) {
			const first = words[ index - 15 ];
			const second = words[ index - 2 ];
			const sigmaZero =
				rotate( first, 7 ) ^ rotate( first, 18 ) ^ ( first >>> 3 );
			const sigmaOne =
				rotate( second, 17 ) ^ rotate( second, 19 ) ^ ( second >>> 10 );
			words[ index ] =
				( words[ index - 16 ] +
					sigmaZero +
					words[ index - 7 ] +
					sigmaOne ) |
				0;
		}

		let [ a, b, c, d, e, f, g, h ] = hash;
		for ( let index = 0; index < 64; index += 1 ) {
			const sigmaOne = rotate( e, 6 ) ^ rotate( e, 11 ) ^ rotate( e, 25 );
			const choice = ( e & f ) ^ ( ~e & g );
			const temporaryOne =
				( h +
					sigmaOne +
					choice +
					constants[ index ] +
					words[ index ] ) |
				0;
			const sigmaZero =
				rotate( a, 2 ) ^ rotate( a, 13 ) ^ rotate( a, 22 );
			const majority = ( a & b ) ^ ( a & c ) ^ ( b & c );
			const temporaryTwo = ( sigmaZero + majority ) | 0;
			[ a, b, c, d, e, f, g, h ] = [
				( temporaryOne + temporaryTwo ) | 0,
				a,
				b,
				c,
				( d + temporaryOne ) | 0,
				e,
				f,
				g,
			];
		}
		hash[ 0 ] = ( hash[ 0 ] + a ) | 0;
		hash[ 1 ] = ( hash[ 1 ] + b ) | 0;
		hash[ 2 ] = ( hash[ 2 ] + c ) | 0;
		hash[ 3 ] = ( hash[ 3 ] + d ) | 0;
		hash[ 4 ] = ( hash[ 4 ] + e ) | 0;
		hash[ 5 ] = ( hash[ 5 ] + f ) | 0;
		hash[ 6 ] = ( hash[ 6 ] + g ) | 0;
		hash[ 7 ] = ( hash[ 7 ] + h ) | 0;
	}

	return hash
		.map( ( word ) => ( word >>> 0 ).toString( 16 ).padStart( 8, '0' ) )
		.join( '' );
};
/* eslint-enable no-bitwise */

export const mandatoryId = ( type ) => {
	const readable = `mandatory-${ type.replace( /_/g, '-' ) }`;
	return BUILTIN_MANDATORY_TYPES.has( type )
		? readable
		: `${ readable }-${ sha256Ascii( type ) }`;
};

const fieldType = ( field ) => {
	const inputType = sanitizeKey( field?.inputType );
	if ( inputType ) {
		return inputType;
	}

	const type = sanitizeKey( field?.type );
	return type === 'textfield' ? 'text' : type;
};

const phpBoolean = ( value ) => {
	if ( value === null || value === false ) {
		return false;
	}
	if ( typeof value === 'number' ) {
		return value !== 0;
	}
	if ( typeof value === 'string' ) {
		return value !== '' && value !== '0';
	}
	if ( Array.isArray( value ) ) {
		return value.length > 0;
	}
	if ( isObject( value ) ) {
		return Object.keys( value ).length > 0;
	}

	return Boolean( value );
};

const validDate = ( value ) => {
	const match = /^(\d{4})-(\d{2})-(\d{2})$/u.exec( value );
	if ( ! match ) {
		return false;
	}
	const year = Number( match[ 1 ] );
	const month = Number( match[ 2 ] );
	const day = Number( match[ 3 ] );
	const leap = year % 4 === 0 && ( year % 100 !== 0 || year % 400 === 0 );
	const monthLengths = [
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
	return (
		year >= 1 &&
		month >= 1 &&
		month <= 12 &&
		day >= 1 &&
		day <= monthLengths[ month - 1 ]
	);
};

const validStringFormat = ( value, format ) => {
	switch ( format ) {
		case 'canonical_decimal': {
			if ( ! /^-?(?:0|[1-9]\d*)(?:\.\d+)?$/u.test( value ) ) {
				return false;
			}
			const unsigned = value.replace( /^-/u, '' );
			const [ integer, fraction = '' ] = unsigned.split( '.', 2 );
			const significant = `${ integer }${ fraction }`.replace(
				/^0+/u,
				''
			).length;
			return significant <= 15 && fraction.length <= 15;
		}
		case 'date':
			return validDate( value );
		case 'key':
			return sanitizeKeyReference( value ) !== '';
		case 'time':
			return /^(?:[01]\d|2[0-3]):[0-5]\d$/u.test( value );
		default:
			return false;
	}
};

const normalizeSchemaValue = ( value, schema ) => {
	if ( ! isObject( schema ) ) {
		return { valid: false };
	}
	if ( schema.type === 'boolean' ) {
		if ( schema.coerce === 'php_boolean' ) {
			return { valid: true, value: phpBoolean( value ) };
		}
		return typeof value === 'boolean'
			? { valid: true, value }
			: { valid: false };
	}
	if ( schema.type === 'integer' ) {
		const integer =
			Number.isInteger( value ) ||
			( schema.coerce === 'digit_string' &&
				typeof value === 'string' &&
				/^\d+$/u.test( value ) )
				? Number( value )
				: null;
		return integer !== null &&
			Number.isSafeInteger( integer ) &&
			Number.isInteger( schema.minimum ) &&
			Number.isInteger( schema.maximum ) &&
			integer >= schema.minimum &&
			integer <= schema.maximum
			? { valid: true, value: integer }
			: { valid: false };
	}
	if ( schema.type !== 'string' || typeof value !== 'string' ) {
		return { valid: false };
	}

	let string = schema.scrubInvalidUtf8 ? scrubInvalidUnicode( value ) : value;
	string = schema.trim ? phpTrim( string ) : string;
	if ( Array.isArray( schema.enum ) && ! schema.enum.includes( string ) ) {
		return { valid: false };
	}
	const length = Array.from( string ).length;
	if (
		( Number.isInteger( schema.minCodePoints ) &&
			length < schema.minCodePoints ) ||
		( Number.isInteger( schema.maxCodePoints ) &&
			length > schema.maxCodePoints ) ||
		( schema.format && ! validStringFormat( string, schema.format ) )
	) {
		return { valid: false };
	}
	if ( schema.format === 'key' ) {
		string = sanitizeKeyReference( string );
	}

	return { valid: true, value: string };
};

const normalizeSchemaProperties = ( parameters, properties, required ) => {
	let propertyMap = null;
	if ( isObject( properties ) ) {
		propertyMap = properties;
	} else if ( Array.isArray( properties ) && properties.length === 0 ) {
		propertyMap = {};
	}
	if ( propertyMap === null || ! Array.isArray( required ) ) {
		return null;
	}

	const normalized = {};
	for ( const [ key, propertySchema ] of Object.entries( propertyMap ) ) {
		const hasValue = Object.hasOwn( parameters, key );
		let value;
		if ( hasValue ) {
			value = parameters[ key ];
		} else if ( Object.hasOwn( propertySchema, 'default' ) ) {
			value = propertySchema.default;
		} else if ( required.includes( key ) ) {
			return null;
		} else {
			continue;
		}

		const clean = normalizeSchemaValue( value, propertySchema );
		if ( ! clean.valid ) {
			return null;
		}
		normalized[ key ] = clean.value;
	}

	return normalized;
};

const normalizeParameters = ( parameters, definition ) => {
	const schema = definition.parameterSchema;
	if (
		! isObject( schema ) ||
		schema.additionalProperties !== false ||
		! Array.isArray( schema.required )
	) {
		return null;
	}

	const normalized = normalizeSchemaProperties(
		parameters,
		schema.properties,
		schema.required
	);
	if ( normalized === null || ! schema.discriminator ) {
		return normalized;
	}

	const { property, mapping } = schema.discriminator;
	const branch = isObject( mapping )
		? mapping[ normalized[ property ] ]
		: null;
	if ( ! isObject( branch ) ) {
		return null;
	}
	const branchValues = normalizeSchemaProperties(
		parameters,
		branch.properties,
		branch.required
	);

	return branchValues === null ? null : { ...normalized, ...branchValues };
};

const entryType = ( entry ) =>
	isObject( entry ) ? plainText( entry.type, 100 ) : '';

const managedOwner = ( entry ) =>
	isObject( entry ) && entry.managedBy === 'register_user'
		? { managedBy: 'register_user' }
		: {};

const invalidRule = ( id, type, entry, mandatory ) => ( {
	id,
	type,
	parameters: {},
	messageMode:
		isObject( entry ) && entry.messageMode === 'custom'
			? 'custom'
			: 'default',
	message: isObject( entry ) ? plainText( entry.message, 500 ) : '',
	compiler: 'invalid',
	mandatory,
	invalid: true,
	error: INVALID_RULE_MESSAGE,
	...managedOwner( entry ),
} );

const validRule = ( id, type, parameters, entry, definition, mandatory ) => ( {
	id,
	type,
	parameters,
	messageMode: entry.messageMode === 'custom' ? 'custom' : 'default',
	message: plainText( entry.message, 500 ),
	compiler: definition.compiler,
	mandatory,
	...managedOwner( entry ),
} );

const normalizeEntry = (
	entry,
	type,
	definition,
	currentFieldType,
	mandatory,
	seenIds
) => {
	let id = isObject( entry ) ? plainText( entry.id, 100 ) : '';
	if ( mandatory ) {
		id = mandatoryId( type );
	} else if ( ! UUID_PATTERN.test( id ) ) {
		return invalidRule( id, type, entry, mandatory );
	}

	const idKey = id.toLowerCase();
	if ( seenIds.has( idKey ) ) {
		return invalidRule( id, type, entry, mandatory );
	}
	seenIds.add( idKey );

	if (
		! isObject( entry ) ||
		! isObject( definition ) ||
		! Array.isArray( definition.supportedFields ) ||
		! definition.supportedFields.includes( currentFieldType )
	) {
		return invalidRule( id, type, entry, mandatory );
	}

	// PHP cannot preserve the distinction between an empty JSON object and an
	// empty associative array. WordPress therefore round-trips `{}` block
	// attributes as `[]`. Accept only that empty-array alias; non-empty arrays
	// remain malformed and fail closed below.
	const authoredParameters = entry.parameters ?? {};
	const parameters =
		Array.isArray( authoredParameters ) && authoredParameters.length === 0
			? { valid: true, value: {} }
			: cloneValidationJsonSafe( authoredParameters );
	if ( ! parameters.valid || ! isObject( parameters.value ) ) {
		return invalidRule( id, type, entry, mandatory );
	}
	const normalizedParameters = normalizeParameters(
		parameters.value,
		definition
	);
	if ( ! isObject( normalizedParameters ) ) {
		return invalidRule( id, type, entry, mandatory );
	}

	return validRule(
		id,
		type,
		normalizedParameters,
		entry,
		definition,
		mandatory
	);
};

/**
 * Normalize one field's semantic validation rules for editor authoring.
 *
 * @param {Object} field       Field attributes plus inputType or type.
 * @param {Object} definitions Frozen editor definitions keyed by rule type.
 * @return {Array<Object>} Normalized editor rule records.
 */
export const normalizeValidationRules = (
	field = {},
	definitions = editorDefinitions()
) => {
	const safeDefinitions = isObject( definitions ) ? definitions : {};
	const currentFieldType = fieldType( field );
	const mandatoryTypes = Object.entries( safeDefinitions )
		.filter(
			( [ , definition ] ) =>
				isObject( definition ) &&
				Array.isArray( definition.supportedFields ) &&
				definition.supportedFields.includes( currentFieldType ) &&
				Array.isArray( definition.mandatoryFor ) &&
				definition.mandatoryFor.includes( currentFieldType )
		)
		.map( ( [ type ] ) => type )
		.slice( 0, MAX_RULES );
	const mandatorySet = new Set( mandatoryTypes );
	const optionalLimit = Math.max( 0, MAX_RULES - mandatoryTypes.length );
	const source = Array.isArray( field?.validationRules )
		? field.validationRules.slice( 0, MAX_INPUT_RULES )
		: [];
	const seenSingletons = new Set();
	const seenIds = new Set();
	const foundMandatory = new Set();
	const normalized = [];

	for ( const entry of source ) {
		const type = entryType( entry );
		const definition = safeDefinitions[ type ];
		if ( isObject( definition ) && definition.singleton === true ) {
			if ( seenSingletons.has( type ) ) {
				continue;
			}
			seenSingletons.add( type );
		}

		const mandatory = mandatorySet.has( type );
		if ( mandatory ) {
			foundMandatory.add( type );
		}
		normalized.push( {
			mandatory,
			rule: normalizeEntry(
				entry,
				type,
				definition,
				currentFieldType,
				mandatory,
				seenIds
			),
		} );
	}

	const restored = mandatoryTypes
		.filter( ( type ) => ! foundMandatory.has( type ) )
		.map( ( type ) => ( {
			mandatory: true,
			rule: validRule(
				mandatoryId( type ),
				type,
				{},
				{ messageMode: 'default', message: '' },
				safeDefinitions[ type ],
				true
			),
		} ) );

	const result = [];
	let optionalCount = 0;
	for ( const item of [ ...restored, ...normalized ] ) {
		if ( ! item.mandatory ) {
			if ( optionalCount >= optionalLimit ) {
				continue;
			}
			optionalCount += 1;
		}
		result.push( item.rule );
	}

	return result.slice( 0, MAX_RULES );
};

const mandatoryAuthoredRule = ( type ) => ( {
	id: mandatoryId( type ),
	type,
	parameters: {},
	messageMode: 'default',
	message: '',
} );

/**
 * Reconcile authored rules at an explicit field-type mutation boundary.
 *
 * Normalization intentionally retains unsupported or malformed saved rules as
 * invalid records so corrupted data remains fail-closed. An explicit editor
 * transform is different: rules that were valid for the source but unsupported
 * by the target are obsolete and target-mandatory rules must be restored.
 * Unknown and malformed records stay untouched for diagnostics and save locks.
 *
 * @param {Array<Object>} rules       Current authored rules.
 * @param {string}        sourceType  Field type before the mutation.
 * @param {string}        targetType  Field type after the mutation.
 * @param {Object}        definitions Frozen editor definitions keyed by type.
 * @return {Array<Object>} Reconciled authored rules.
 */
export const reconcileValidationRulesForFieldChange = (
	rules,
	sourceType,
	targetType,
	definitions = editorDefinitions()
) => {
	const source = Array.isArray( rules )
		? rules.slice( 0, MAX_INPUT_RULES )
		: [];
	const from = sanitizeKey( sourceType );
	const to = sanitizeKey( targetType );
	const safeDefinitions = isObject( definitions ) ? definitions : {};
	if ( ! from || ! to || from === to ) {
		return Array.isArray( rules ) ? rules : [];
	}

	const targetMandatoryTypes = Object.entries( safeDefinitions )
		.filter(
			( [ , definition ] ) =>
				isObject( definition ) &&
				Array.isArray( definition.supportedFields ) &&
				definition.supportedFields.includes( to ) &&
				Array.isArray( definition.mandatoryFor ) &&
				definition.mandatoryFor.includes( to )
		)
		.map( ( [ type ] ) => type )
		.slice( 0, MAX_RULES );
	const existingTypes = new Set(
		source.map( ( entry ) => entryType( entry ) )
	);
	const missingMandatory = targetMandatoryTypes.filter(
		( type ) => ! existingTypes.has( type )
	);
	const seenIds = new Set();
	const reconciled = [];
	let replacementIndex = null;

	for ( const entry of source ) {
		const type = entryType( entry );
		const definition = safeDefinitions[ type ];
		if ( ! isObject( definition ) ) {
			reconciled.push( entry );
			continue;
		}

		const mandatoryForSource =
			Array.isArray( definition.mandatoryFor ) &&
			definition.mandatoryFor.includes( from );
		const normalizedSource = normalizeEntry(
			entry,
			type,
			definition,
			from,
			mandatoryForSource,
			seenIds
		);
		if ( normalizedSource.invalid === true ) {
			reconciled.push( entry );
			continue;
		}
		const supportedByTarget =
			Array.isArray( definition.supportedFields ) &&
			definition.supportedFields.includes( to );
		if ( supportedByTarget ) {
			reconciled.push( entry );
			continue;
		}

		if ( mandatoryForSource && replacementIndex === null ) {
			replacementIndex = reconciled.length;
		}
	}

	if ( missingMandatory.length > 0 ) {
		const additions = missingMandatory.map( mandatoryAuthoredRule );
		reconciled.splice(
			replacementIndex === null ? reconciled.length : replacementIndex,
			0,
			...additions
		);
	}

	const limited = reconciled.slice( 0, MAX_RULES );
	return limited.length === source.length &&
		limited.every( ( entry, index ) => entry === source[ index ] )
		? rules
		: limited;
};

/**
 * Add or remove the Required semantic rule while retaining every other rule's
 * relative order.
 *
 * @param {Array<Object>} rules   Current authored rules.
 * @param {boolean}       enabled Required toggle state.
 * @param {Object}        options Optional UUID factory seam.
 * @return {Array<Object>} Synchronized authored rules.
 */
export const synchronizeRequiredRule = ( rules, enabled, options = {} ) => {
	const source = Array.isArray( rules ) ? rules : [];
	const hasRequired = source.some( ( item ) => item?.type === 'required' );
	if ( enabled && hasRequired ) {
		return source;
	}
	if ( ! enabled && ! hasRequired ) {
		return source;
	}
	if ( ! enabled ) {
		return source.filter( ( item ) => item?.type !== 'required' );
	}

	const idFactory =
		typeof options.idFactory === 'function'
			? options.idFactory
			: createUuid;
	const usedIds = new Set(
		source
			.map( ( item ) =>
				typeof item?.id === 'string' ? item.id.toLowerCase() : ''
			)
			.filter( ( id ) => UUID_PATTERN.test( id ) )
	);
	const generated = idFactory();
	let id =
		typeof generated === 'string' &&
		UUID_PATTERN.test( generated ) &&
		! usedIds.has( generated.toLowerCase() )
			? generated
			: '';
	let suffix = usedIds.size + 1;
	while ( ! id ) {
		const fallback = `00000000-0000-4000-8000-${ suffix
			.toString( 16 )
			.padStart( 12, '0' ) }`;
		if ( ! usedIds.has( fallback ) ) {
			id = fallback;
		}
		suffix += 1;
	}
	return [
		{
			id,
			type: 'required',
			parameters: {},
			messageMode: 'default',
			message: '',
		},
		...source,
	];
};

/**
 * Restore one rule to its translated default message.
 *
 * @param {Object} rule Authored or normalized rule.
 * @return {Object} Rule with default message state.
 */
export const resetRuleMessage = ( rule ) => ( {
	...( isObject( rule ) ? rule : {} ),
	messageMode: 'default',
	message: '',
} );
