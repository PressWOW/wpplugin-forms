const parsedTypes = new Set( [
	'number',
	'date',
	'time',
	'decimal',
	'currency',
] );
const displayTypes = new Set( [ 'date', 'time', 'decimal', 'currency' ] );

const unicodeEdgeTrim = ( value ) =>
	String( value ).replace(
		/^[\u0009-\u000d\u0020\u0085\u00a0\u1680\u2000-\u200a\u2028\u2029\u202f\u205f\u3000]+|[\u0009-\u000d\u0020\u0085\u00a0\u1680\u2000-\u200a\u2028\u2029\u202f\u205f\u3000]+$/gu,
		''
	);

const markupTagEnd = ( source, start ) => {
	let quote = '';
	for ( let index = start + 1; index < source.length; index++ ) {
		const character = source[ index ];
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
	return null;
};

const stripEvidenceMarkup = ( source ) => {
	let output = '';
	let cursor = 0;
	while ( cursor < source.length ) {
		const lessThan = source.indexOf( '<', cursor );
		if ( lessThan < 0 ) {
			return output + source.slice( cursor );
		}
		output += source.slice( cursor, lessThan );
		if ( source.slice( lessThan, lessThan + 4 ) === '<!--' ) {
			const commentEnd = source.indexOf( '-->', lessThan + 4 );
			if ( commentEnd < 0 ) {
				return (
					output + source.slice( lessThan ).replace( /</gu, '&lt;' )
				);
			}
			cursor = commentEnd + 3;
			continue;
		}
		const candidate = source.slice( lessThan );
		if ( ! /^(?:<\/?[A-Za-z]|<![A-Za-z]|<\?)/u.test( candidate ) ) {
			output += '&lt;';
			cursor = lessThan + 1;
			continue;
		}
		const tagEnd = markupTagEnd( source, lessThan );
		if ( tagEnd === null ) {
			return output + candidate.replace( /</gu, '&lt;' );
		}
		const tag = source.slice( lessThan, tagEnd + 1 );
		const name = tag.match( /^<([A-Za-z][A-Za-z0-9:-]*)\b/u )?.[ 1 ];
		if ( name && [ 'script', 'style' ].includes( name.toLowerCase() ) ) {
			const closingTag = `</${ name.toLowerCase() }>`;
			const closingStart = source
				.toLowerCase()
				.indexOf( closingTag, tagEnd + 1 );
			if ( closingStart >= 0 ) {
				cursor = closingStart + closingTag.length;
				continue;
			}
		}
		cursor = tagEnd + 1;
	}
	return output;
};

const sanitizeStructuredEvidence = ( source ) => {
	let value = stripEvidenceMarkup( String( source ) );
	value = value.replace( /[\r\n\t ]+/gu, ' ' );
	let removedOctet = false;
	while ( /%[a-f0-9]{2}/iu.test( value ) ) {
		value = value.replace( /%[a-f0-9]{2}/giu, '' );
		removedOctet = true;
	}
	if ( removedOctet ) {
		value = value.replace( / +/gu, ' ' );
	}
	return unicodeEdgeTrim( value );
};

const settings = ( control ) => ( {
	type: control?.dataset?.pwformsType || '',
	pattern: control?.dataset?.pwformsFormatPattern || '',
	places: Math.min(
		15,
		Math.max(
			0,
			Number.parseInt(
				control?.dataset?.pwformsDecimalPlaces || '2',
				10
			) || 0
		)
	),
	decimal: control?.dataset?.pwformsDecimalSeparator === ',' ? ',' : '.',
	grouping: control?.dataset?.pwformsGroupingSeparator || '',
	symbol: control?.dataset?.pwformsCurrencySymbol || '',
} );

export const isStructuredControl = ( control ) =>
	parsedTypes.has( control?.dataset?.pwformsType || '' );

const parseInteger = ( source ) => {
	const value = unicodeEdgeTrim( source );
	if ( ! /^-?[0-9]+$/u.test( value ) ) {
		return null;
	}
	const digits = value.replace( /^-/, '' ).replace( /^0+/, '' ) || '0';
	if ( digits.length > 15 ) {
		return null;
	}
	return value.startsWith( '-' ) && digits !== '0' ? `-${ digits }` : digits;
};

const validDate = ( year, month, day ) => {
	if ( year < 1 || year > 9999 || month < 1 || month > 12 || day < 1 ) {
		return false;
	}
	const leap = year % 4 === 0 && ( year % 100 !== 0 || year % 400 === 0 );
	const days = [ 31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31 ];
	return day <= days[ month - 1 ];
};

const parseDate = ( source, pattern ) => {
	const value = unicodeEdgeTrim( source );
	const definitions = {
		'DD.MM.YYYY': [ /^(\d{2})\.(\d{2})\.(\d{4})$/u, [ 3, 2, 1 ] ],
		'DD/MM/YYYY': [ /^(\d{2})\/(\d{2})\/(\d{4})$/u, [ 3, 2, 1 ] ],
		'MM/DD/YYYY': [ /^(\d{2})\/(\d{2})\/(\d{4})$/u, [ 3, 1, 2 ] ],
		'YYYY-MM-DD': [ /^(\d{4})-(\d{2})-(\d{2})$/u, [ 1, 2, 3 ] ],
	};
	let definition = definitions[ pattern ] || definitions[ 'DD.MM.YYYY' ];
	let match = value.match( definition[ 0 ] );
	if ( ! match && pattern !== 'YYYY-MM-DD' ) {
		definition = definitions[ 'YYYY-MM-DD' ];
		match = value.match( definition[ 0 ] );
	}
	if ( ! match ) {
		return null;
	}
	const [ year, month, day ] = definition[ 1 ].map( ( index ) =>
		Number.parseInt( match[ index ], 10 )
	);
	return validDate( year, month, day )
		? `${ String( year ).padStart( 4, '0' ) }-${ String( month ).padStart(
				2,
				'0'
			) }-${ String( day ).padStart( 2, '0' ) }`
		: null;
};

const parseTime = ( source, pattern ) => {
	const value = unicodeEdgeTrim( source );
	const canonical = value.match( /^([01]\d|2[0-3]):([0-5]\d)$/u );
	if ( canonical ) {
		return `${ canonical[ 1 ] }:${ canonical[ 2 ] }`;
	}
	if ( pattern === 'HH:MM AM/PM' ) {
		const match = value.match(
			/^(0?[1-9]|1[0-2]):?([0-5]\d)[ \u00a0\u202f]*(AM|PM)$/iu
		);
		if ( ! match ) {
			return null;
		}
		const hour =
			( Number.parseInt( match[ 1 ], 10 ) % 12 ) +
			( match[ 3 ].toUpperCase() === 'PM' ? 12 : 0 );
		return `${ String( hour ).padStart( 2, '0' ) }:${ match[ 2 ] }`;
	}
	const regex =
		pattern === 'HH.MM'
			? /^([01]\d|2[0-3])\.([0-5]\d)$/u
			: /^([01]\d|2[0-3]):([0-5]\d)$/u;
	const match = value.match( regex );
	return match ? `${ match[ 1 ] }:${ match[ 2 ] }` : null;
};

const escapeRegex = ( value ) => value.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );

const stripCurrency = ( source, symbol ) => {
	const value = unicodeEdgeTrim( source );
	if ( ! symbol ) {
		return value;
	}
	if ( value.split( symbol ).length - 1 > 1 ) {
		return null;
	}
	if ( ! value.includes( symbol ) ) {
		return value;
	}
	const escaped = escapeRegex( symbol );
	const left = value.match( new RegExp( `^\\s*${ escaped }\\s*(.+)$`, 'u' ) );
	const right = value.match(
		new RegExp( `^(.+?)\\s*${ escaped }\\s*$`, 'u' )
	);
	return ( left?.[ 1 ] || right?.[ 1 ] || '' ).trim() || null;
};

const parseWith = ( value, decimal, grouping, places ) => {
	const integer = grouping
		? `(?:\\d+|\\d{1,3}(?:${ escapeRegex( grouping ) }\\d{3})+)`
		: '\\d+';
	const fraction =
		places > 0
			? `(?:${ escapeRegex( decimal ) }(\\d{1,${ places }}))?`
			: '';
	const match = value.match(
		new RegExp( `^(${ integer })${ fraction }$`, 'u' )
	);
	return match
		? [
				grouping ? match[ 1 ].split( grouping ).join( '' ) : match[ 1 ],
				match[ 2 ] || '',
			]
		: null;
};

const parseFlexible = ( source, configuredDecimal, places ) => {
	let value = source;
	for ( const separator of [ ' ', "'" ] ) {
		if ( value.includes( separator ) ) {
			if (
				! new RegExp(
					`^\\d{1,3}(?:${ escapeRegex(
						separator
					) }\\d{3})+(?:[.,]\\d+)?$`,
					'u'
				).test( value )
			) {
				return null;
			}
			value = value.split( separator ).join( '' );
		}
	}
	const comma = value.lastIndexOf( ',' );
	const dot = value.lastIndexOf( '.' );
	if ( comma >= 0 && dot >= 0 ) {
		const decimal = comma > dot ? ',' : '.';
		return parseWith( value, decimal, decimal === ',' ? '.' : ',', places );
	}
	let separator = '';
	if ( comma >= 0 ) {
		separator = ',';
	} else if ( dot >= 0 ) {
		separator = '.';
	}
	if ( ! separator ) {
		return /^\d+$/u.test( value ) ? [ value, '' ] : null;
	}
	if (
		separator !== configuredDecimal &&
		new RegExp(
			`^\\d{1,3}(?:${ escapeRegex( separator ) }\\d{3})+$`,
			'u'
		).test( value )
	) {
		return [ value.split( separator ).join( '' ), '' ];
	}
	return parseWith( value, separator, '', places );
};

const parseDecimal = ( source, config ) => {
	let value = String( source )
		.replace( /[\u00a0\u202f]/gu, ' ' )
		.replace( /[’‘]/gu, "'" )
		.replace(
			/^[\u0009-\u000d\u0020\u0085\u00a0\u1680\u2000-\u200a\u2028\u2029\u202f\u205f\u3000]+|[\u0009-\u000d\u0020\u0085\u00a0\u1680\u2000-\u200a\u2028\u2029\u202f\u205f\u3000]+$/gu,
			''
		);
	if ( config.type === 'currency' ) {
		value = stripCurrency( value, config.symbol );
		if ( value === null ) {
			return null;
		}
	}
	if ( ! /^-?[0-9.,' ]+$/u.test( value ) ) {
		return null;
	}
	const negative = value.startsWith( '-' );
	value = negative ? value.slice( 1 ) : value;
	let parts = parseWith(
		value,
		config.decimal,
		config.grouping,
		config.places
	);
	parts ||= parseFlexible( value, config.decimal, config.places );
	if ( ! parts ) {
		return null;
	}
	let [ integer, fraction ] = parts;
	if ( fraction.length > config.places || fraction.length > 15 ) {
		return null;
	}
	integer = integer.replace( /^0+/, '' ) || '0';
	fraction = fraction.replace( /0+$/, '' );
	if ( `${ integer }${ fraction }`.replace( /^0+/, '' ).length > 15 ) {
		return null;
	}
	const canonical = integer + ( fraction ? `.${ fraction }` : '' );
	return negative && canonical !== '0' ? `-${ canonical }` : canonical;
};

const parseEvidence = ( config, evidence ) => {
	if ( evidence === '' ) {
		return '';
	}
	if ( config.type === 'number' ) {
		return parseInteger( evidence );
	}
	if ( config.type === 'date' ) {
		return parseDate( evidence, config.pattern );
	}
	if ( config.type === 'time' ) {
		return parseTime( evidence, config.pattern );
	}
	return parseDecimal( evidence, config );
};

export const parseStructuredValue = (
	control,
	value = control?.value || ''
) => {
	const config = settings( control );
	if ( ! parsedTypes.has( config.type ) ) {
		return null;
	}
	return parseEvidence( config, sanitizeStructuredEvidence( value ) );
};

export const normalizeStructuredValue = (
	control,
	value = control?.value || ''
) => {
	const raw = sanitizeStructuredEvidence( value );
	const parsed = parseEvidence( settings( control ), raw );
	return parsed === null ? raw : parsed;
};

/**
 * Return raw and canonical evidence for the compiled validation runtime.
 *
 * @param {HTMLInputElement} control Structured text control.
 * @param {string}           value   Optional display value override.
 * @return {{raw: string, normalized: string, parseValid: boolean}} Evidence.
 */
export const structuredValueEvidence = (
	control,
	value = control?.value || ''
) => {
	const raw = sanitizeStructuredEvidence( value );
	const parsed = parseEvidence( settings( control ), raw );
	return {
		raw,
		normalized: parsed === null ? '' : parsed,
		parseValid: parsed !== null,
	};
};

export const formatStructuredValue = (
	control,
	value = control?.value || ''
) => {
	const canonical = parseStructuredValue( control, value );
	if ( canonical === null || canonical === '' ) {
		return String( value );
	}
	const config = settings( control );
	if ( config.type === 'date' ) {
		const [ year, month, day ] = canonical.split( '-' );
		switch ( config.pattern ) {
			case 'DD/MM/YYYY':
				return `${ day }/${ month }/${ year }`;
			case 'MM/DD/YYYY':
				return `${ month }/${ day }/${ year }`;
			case 'YYYY-MM-DD':
				return canonical;
			default:
				return `${ day }.${ month }.${ year }`;
		}
	}
	if ( config.type === 'time' ) {
		const [ rawHour, minute ] = canonical.split( ':' );
		const hour = Number.parseInt( rawHour, 10 );
		if ( config.pattern === 'HH:MM AM/PM' ) {
			return `${ String( hour % 12 || 12 ).padStart(
				2,
				'0'
			) }:${ minute } ${ hour < 12 ? 'AM' : 'PM' }`;
		}
		return config.pattern === 'HH.MM'
			? `${ rawHour }.${ minute }`
			: canonical;
	}
	const negative = canonical.startsWith( '-' );
	const [ rawInteger, rawFraction = '' ] = canonical
		.replace( /^-/, '' )
		.split( '.' );
	const integer = config.grouping
		? rawInteger.replace( /\B(?=(\d{3})+(?!\d))/gu, config.grouping )
		: rawInteger;
	const fraction =
		config.type === 'currency'
			? rawFraction.padEnd( config.places, '0' )
			: rawFraction;
	return `${ negative ? '-' : '' }${ integer }${
		fraction ? config.decimal + fraction : ''
	}`;
};

const partialPattern = ( control ) => {
	const config = settings( control );
	if ( config.type === 'time' && config.pattern === 'HH:MM AM/PM' ) {
		return control.value.toUpperCase();
	}
	const digits = control.value.replace( /\D+/gu, '' );
	let offset = 0;
	let result = '';
	for ( const character of config.pattern ) {
		if ( /[DMYH]/u.test( character ) ) {
			if ( offset >= digits.length ) {
				break;
			}
			result += digits[ offset++ ];
		} else if ( offset > 0 && offset < digits.length ) {
			result += character;
		}
	}
	return result;
};

export const bindStructuredTextFields = ( form ) => {
	form.querySelectorAll( 'input[data-pwforms-type]' ).forEach(
		( control ) => {
			if (
				! displayTypes.has( control?.dataset?.pwformsType || '' ) ||
				control.dataset.pwformsStructuredBound === 'true'
			) {
				return;
			}
			control.dataset.pwformsStructuredBound = 'true';
			control.dataset.pwformsIdlePlaceholder = control.placeholder || '';
			const config = settings( control );
			if ( control.value ) {
				control.value = formatStructuredValue( control );
			}
			control.addEventListener( 'focus', () => {
				if ( ! control.value ) {
					control.placeholder = control.dataset.pwformsMask || '';
				}
			} );
			control.addEventListener( 'input', () => {
				if ( config.type === 'date' || config.type === 'time' ) {
					control.value = partialPattern( control );
				}
			} );
			control.addEventListener( 'blur', () => {
				control.placeholder =
					control.dataset.pwformsIdlePlaceholder || '';
				if ( control.value ) {
					control.value = formatStructuredValue( control );
				}
			} );
		}
	);
};
