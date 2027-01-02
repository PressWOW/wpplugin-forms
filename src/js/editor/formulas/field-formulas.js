/**
 * Pure editor helpers for formula-capable field settings.
 *
 * @package
 */

import { inspectFormula } from '../../formulas/formula-engine';
import { createFormulaVariables } from '../../formulas/formula-variables';
import {
	TEMPLATE_LIMITS,
	templateSegments,
} from '../../formulas/template-resolver';
import { assignFieldKeys, isFieldBlock } from '../settings/field-key';
import { hasInvalidControlChars, walkBlocks } from '../utils';

const CONDITION_MAX_LENGTH = 4096;

const clampBoundary = ( fields, beforeIndex ) =>
	Number.isFinite( beforeIndex )
		? Math.max( 0, Math.trunc( beforeIndex ) )
		: fields.length;

const validateSource = ( source, maxLength ) => {
	if ( hasInvalidControlChars( source ) ) {
		return 'formula_invalid_source';
	}
	if ( Array.from( source ).length > maxLength ) {
		return 'formula_source_too_long';
	}
	return null;
};

export const formulaChoices = (
	descriptors,
	reservedIdentifiers = [],
	options = {}
) => {
	void reservedIdentifiers;
	return ( Array.isArray( descriptors ) ? descriptors : [] )
		.filter(
			( field ) =>
				( options.includePasswords === true ||
					field?.inputType !== 'password' ) &&
				typeof field?.key === 'string' &&
				field.key.trim()
		)
		.map( ( field ) => {
			const key = field.key.trim();
			return {
				...field,
				key,
				value: key,
				label:
					( typeof field.label === 'string'
						? field.label.trim()
						: '' ) || key,
				source: field.source || 'field',
				placeholder: `%${ key }%`,
			};
		} );
};

export const orderedFieldDescriptors = ( blocks ) => {
	const fields = [];
	walkBlocks( blocks, ( block ) => {
		if ( isFieldBlock( block.name ) ) {
			fields.push( {
				clientId: block.clientId || '',
				name: block.name,
				label: block.attributes?.label || '',
				inputType: block.attributes?.inputType || '',
				fieldKey: block.attributes?.fieldKey || '',
			} );
		}
	} );
	const keys = assignFieldKeys( fields );
	return fields.map( ( field, index ) => ( {
		...field,
		key: keys[ index ],
		index,
	} ) );
};

export const fieldChoicesBeforeIndex = (
	descriptors,
	beforeIndex,
	reservedIdentifiers = [],
	options = {}
) => {
	const fields = Array.isArray( descriptors ) ? descriptors : [];
	return formulaChoices(
		fields.slice( 0, clampBoundary( fields, beforeIndex ) ),
		reservedIdentifiers,
		options
	);
};

export const precedingFieldChoices = ( blocks, currentClientId ) => {
	const descriptors = orderedFieldDescriptors( blocks );
	const index = descriptors.findIndex(
		( field ) => field.clientId === currentClientId
	);
	return index < 0 ? [] : fieldChoicesBeforeIndex( descriptors, index );
};

const createNonPasswordResolver = ( descriptors, beforeIndex = Infinity ) => {
	const fields = Array.isArray( descriptors ) ? descriptors : [];
	const boundary = clampBoundary( fields, beforeIndex );
	const nonPassword = [];
	let scopedBoundary = 0;
	fields.forEach( ( field, index ) => {
		if ( field?.inputType !== 'password' ) {
			nonPassword.push( field );
			if ( index < boundary ) {
				scopedBoundary += 1;
			}
		}
	} );
	return createFormulaVariables( nonPassword, new Map(), scopedBoundary );
};

export const conditionFormulaDiagnostics = (
	source,
	descriptors,
	beforeIndex
) => {
	const sourceError = validateSource( source, CONDITION_MAX_LENGTH );
	if ( sourceError ) {
		return [ { code: sourceError } ];
	}
	if ( ! source.startsWith( '=' ) ) {
		return [ { code: 'formula_syntax_error' } ];
	}
	const inspection = inspectFormula( source.slice( 1 ) );
	if ( inspection.error ) {
		return [ { code: inspection.error } ];
	}
	return createNonPasswordResolver( descriptors, beforeIndex )
		.canonicalizeDependencies( inspection.dependencies )
		.errors.map( ( { error, identifier } ) => ( {
			code: error,
			identifier,
		} ) );
};

export const fieldFormulaDiagnostics = (
	source,
	descriptors,
	currentClientId,
	options = {}
) => {
	const sourceError = validateSource(
		source,
		TEMPLATE_LIMITS.templateLength
	);
	if ( sourceError ) {
		return [ { code: sourceError } ];
	}

	const fields = Array.isArray( descriptors ) ? descriptors : [];
	const beforeIndex = fields.findIndex(
		( field ) => field.clientId === currentClientId
	);
	const boundary = beforeIndex < 0 ? Infinity : beforeIndex;
	const resolver = createNonPasswordResolver( fields, boundary );
	const plainResolver =
		options.allowSensitivePlaceholders === true
			? createFormulaVariables( fields, new Map(), boundary )
			: resolver;

	let inspections = [];
	const placeholders = [];
	if ( options.allowWholeFormula !== false && source.startsWith( '=' ) ) {
		inspections = [ inspectFormula( source.slice( 1 ) ) ];
	} else {
		let segments;
		try {
			segments = templateSegments( source, plainResolver );
		} catch ( error ) {
			return [ { code: error.code || 'formula_syntax_error' } ];
		}
		for ( const segment of segments ) {
			if ( segment.type === 'formula' ) {
				inspections.push( inspectFormula( segment.value ) );
			} else if ( segment.type === 'placeholder' ) {
				placeholders.push( segment.value );
			}
		}
	}

	const seen = new Set();
	const diagnostics = [];
	const add = ( code, identifier ) => {
		const key = `${ code }:${ identifier || '' }`;
		if ( ! seen.has( key ) ) {
			seen.add( key );
			diagnostics.push(
				identifier === undefined ? { code } : { code, identifier }
			);
		}
	};

	for ( const inspection of inspections ) {
		if ( inspection.error ) {
			add( inspection.error );
		} else {
			resolver
				.canonicalizeDependencies( inspection.dependencies )
				.errors.forEach( ( item ) =>
					add( item.error, item.identifier )
				);
		}
	}
	plainResolver
		.canonicalizeDependencies( placeholders )
		.errors.forEach( ( item ) => add( item.error, item.identifier ) );

	return diagnostics;
};
