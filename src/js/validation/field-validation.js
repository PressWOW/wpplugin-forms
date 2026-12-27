/**
 * Evaluate server-compiled field validation records.
 *
 * @package
 */

import { evaluateCondition, inspectFormula } from '../formulas/formula-engine';
import {
	createFormulaVariables,
	foldFormulaIdentifier,
} from '../formulas/formula-variables';
import { __ } from '@wordpress/i18n';
import { sanitizeValidationPlainText } from './rule-schema';

const FORMAT_TYPES = new Set( [
	'email_format',
	'phone_format',
	'url_format',
	'integer_format',
	'date_format',
	'time_format',
	'decimal_format',
	'currency_format',
] );
const RESERVED = new Set( [ 'value', 'empty', 'parsevalid' ] );
const CAPABILITIES = Object.freeze( { temporal: true } );
const SERVER_ONLY_PREDICATES = Object.freeze( {
	wordpress_username_available: '=isWordPressUsernameAvailable(%value%)',
	wordpress_email_available: '=isWordPressEmailAvailable(%value%)',
} );
const MAX_COMPILED_RULES = 20;
const MAX_RULE_DEPENDENCIES = 512;
const MAX_COMPILED_FORMULA_LENGTH = 4096;
const DEPENDENCY_ALIAS_PREFIX = 'pwdep_';
const MAX_DEPENDENCY_CODE_UNITS = Math.floor(
	( MAX_COMPILED_FORMULA_LENGTH - DEPENDENCY_ALIAS_PREFIX.length ) / 2
);
const GENERIC_MESSAGE = __(
	'This validation rule is invalid.',
	'presswow-forms'
);

export const validationDependencyAlias = ( key ) => {
	const bytes = [];
	for ( const character of String( key ) ) {
		const point = character.codePointAt( 0 );
		if ( point <= 0x7f ) {
			bytes.push( point );
		} else if ( point <= 0x7ff ) {
			bytes.push(
				0xc0 + Math.floor( point / 0x40 ),
				0x80 + ( point % 0x40 )
			);
		} else if ( point <= 0xffff ) {
			bytes.push(
				0xe0 + Math.floor( point / 0x1000 ),
				0x80 + ( Math.floor( point / 0x40 ) % 0x40 ),
				0x80 + ( point % 0x40 )
			);
		} else {
			bytes.push(
				0xf0 + Math.floor( point / 0x40000 ),
				0x80 + ( Math.floor( point / 0x1000 ) % 0x40 ),
				0x80 + ( Math.floor( point / 0x40 ) % 0x40 ),
				0x80 + ( point % 0x40 )
			);
		}
	}
	return `${ DEPENDENCY_ALIAS_PREFIX }${ bytes
		.map( ( byte ) => byte.toString( 16 ).padStart( 2, '0' ) )
		.join( '' ) }`;
};

const sanitizeRaw = ( raw ) => {
	if ( Array.isArray( raw ) ) {
		return raw;
	}
	if (
		raw === null ||
		typeof raw === 'string' ||
		typeof raw === 'boolean' ||
		typeof raw === 'number'
	) {
		return raw;
	}
	return '';
};

const rawIsEmpty = ( raw, type ) => {
	if ( Array.isArray( raw ) ) {
		return raw.every( ( item ) => rawIsEmpty( item, type ) );
	}
	if ( raw === null || raw === false || raw === '' ) {
		return true;
	}
	return typeof raw === 'string' && type !== 'password'
		? raw.trim() === ''
		: false;
};

/**
 * Build the shared raw/normalized structural evidence record.
 *
 * @param {unknown} raw        Sanitized request evidence candidate.
 * @param {unknown} normalized Canonical typed value.
 * @param {boolean} parseValid Structural parse result.
 * @param {string}  type       Field input type.
 * @return {{raw: unknown, normalized: unknown, parseValid: boolean, empty: boolean, type: string}} Value record.
 */
export const validationValue = ( raw, normalized, parseValid, type ) => {
	let sanitizedRaw = sanitizeRaw( raw );
	const sanitizeItem = ( item ) =>
		type === 'password'
			? item
			: sanitizeValidationPlainText( item, type === 'textarea' );
	if ( Array.isArray( sanitizedRaw ) ) {
		sanitizedRaw = sanitizedRaw
			.filter(
				( item ) =>
					item === null ||
					typeof item === 'string' ||
					typeof item === 'boolean' ||
					typeof item === 'number'
			)
			.map( ( item ) =>
				typeof item === 'string' ? sanitizeItem( item ) : item
			);
	} else if ( typeof sanitizedRaw === 'string' ) {
		sanitizedRaw = sanitizeItem( sanitizedRaw );
	}
	return {
		raw: sanitizedRaw,
		normalized,
		parseValid: parseValid === true,
		empty: rawIsEmpty( sanitizedRaw, type ),
		type,
	};
};

const validRecord = ( record ) => {
	if ( ! record || typeof record !== 'object' || Array.isArray( record ) ) {
		return false;
	}
	const serverOnly = record.serverOnly === true;
	const expectedKeys = serverOnly
		? 'id,type,predicate,message,dependencies,serverOnly'
		: 'id,type,predicate,message,dependencies';
	if ( Object.keys( record ).join( ',' ) !== expectedKeys ) {
		return false;
	}
	const expectedServerOnly = Object.prototype.hasOwnProperty.call(
		SERVER_ONLY_PREDICATES,
		record.type
	);
	return (
		typeof record.id === 'string' &&
		typeof record.type === 'string' &&
		/^[a-z][a-z0-9_-]*$/u.test( record.type ) &&
		typeof record.predicate === 'string' &&
		record.predicate.startsWith( '=' ) &&
		typeof record.message === 'string' &&
		Array.isArray( record.dependencies ) &&
		record.dependencies.length <= MAX_RULE_DEPENDENCIES &&
		record.dependencies.every(
			( dependency ) =>
				typeof dependency === 'string' &&
				dependency.length > 0 &&
				dependency.length <= MAX_DEPENDENCY_CODE_UNITS &&
				validationDependencyAlias( dependency ).length <=
					MAX_COMPILED_FORMULA_LENGTH
		) &&
		new Set( record.dependencies ).size === record.dependencies.length &&
		serverOnly === expectedServerOnly &&
		( ! serverOnly ||
			( SERVER_ONLY_PREDICATES[ record.type ] === record.predicate &&
				record.dependencies.length === 0 ) )
	);
};

/**
 * Accept only complete, bounded server-compiled rule containers.
 *
 * An absent container preserves compatibility with schemas rendered before
 * compiled validation existed. A present malformed container fails closed.
 *
 * @param {unknown} records Compiled rule container.
 * @return {Array|null} Valid records, or null when malformed.
 */
export const normalizeCompiledValidationRules = ( records ) => {
	if ( typeof records === 'undefined' ) {
		return [];
	}
	if (
		! Array.isArray( records ) ||
		records.length > MAX_COMPILED_RULES ||
		records.some( ( record ) => ! validRecord( record ) )
	) {
		return null;
	}
	return records;
};

const evaluateRecord = ( record, value, contextValues, formulaContext ) => {
	if ( ! validRecord( record ) ) {
		return GENERIC_MESSAGE;
	}
	if ( record.serverOnly === true ) {
		return null;
	}
	const inspection = inspectFormula(
		record.predicate.slice( 1 ),
		CAPABILITIES
	);
	if ( inspection.error ) {
		return GENERIC_MESSAGE;
	}
	const dependencies = inspection.dependencies.filter(
		( dependency ) => ! RESERVED.has( foldFormulaIdentifier( dependency ) )
	);
	const expectedDependencies = record.dependencies.map(
		validationDependencyAlias
	);
	if (
		dependencies.length !== expectedDependencies.length ||
		dependencies.some(
			( dependency, index ) =>
				dependency !== expectedDependencies[ index ]
		)
	) {
		return GENERIC_MESSAGE;
	}

	const values = {
		value: value.normalized,
		empty: value.empty,
		parseValid: value.parseValid,
	};
	for ( const dependency of record.dependencies ) {
		if (
			! contextValues ||
			! Object.prototype.hasOwnProperty.call( contextValues, dependency )
		) {
			return GENERIC_MESSAGE;
		}
		values[ validationDependencyAlias( dependency ) ] =
			contextValues[ dependency ];
	}
	const descriptors = Object.keys( values ).map( ( key ) => ( { key } ) );
	const result = evaluateCondition(
		record.predicate,
		createFormulaVariables( descriptors, values ),
		formulaContext,
		CAPABILITIES
	);
	return result.success && result.value === true ? null : record.message;
};

/**
 * Evaluate exact compiled predicates and collect ordered failures.
 *
 * @param {Array}  records        Server-compiled records.
 * @param {Object} value          Structural validation value.
 * @param {Object} contextValues  Normalized dependency values.
 * @param {Object} formulaContext Timezone and server timestamp.
 * @return {{valid: boolean, messages: string[]}} Result.
 */
export const evaluateFieldValidation = (
	records,
	value,
	contextValues = {},
	formulaContext = {}
) => {
	const compiled = normalizeCompiledValidationRules( records );
	if ( compiled === null ) {
		return { valid: false, messages: [ GENERIC_MESSAGE ] };
	}
	if ( value?.empty !== true && value?.parseValid === true ) {
		const formatMessages = compiled
			.filter( ( record ) => FORMAT_TYPES.has( record.type ) )
			.map( ( record ) =>
				evaluateRecord( record, value, contextValues, formulaContext )
			)
			.filter( ( message ) => message !== null );
		if ( formatMessages.length > 0 ) {
			return { valid: false, messages: formatMessages };
		}
	}
	let selected = compiled;
	if ( value?.empty === true ) {
		selected = compiled.filter(
			( item ) => ! validRecord( item ) || item.type === 'required'
		);
	} else if ( value?.parseValid !== true ) {
		selected = compiled.filter(
			( item ) => ! validRecord( item ) || FORMAT_TYPES.has( item.type )
		);
		if ( selected.length === 0 ) {
			return { valid: false, messages: [ GENERIC_MESSAGE ] };
		}
	}
	const messages = selected
		.map( ( item ) =>
			evaluateRecord( item, value, contextValues, formulaContext )
		)
		.filter( ( message ) => message !== null );
	return { valid: messages.length === 0, messages };
};
