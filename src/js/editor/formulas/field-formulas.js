/**
 * Pure editor helpers for formula-capable field settings.
 *
 * @package
 */

import { inspectFormula } from '../../formulas/formula-engine';
import { createFormulaVariables } from '../../formulas/formula-variables';
import { assignFieldKeys, isFieldBlock } from '../settings/field-key';

const TEMPLATE_LENGTH = 20000;
const TEMPLATE_SEGMENTS = 100;
const CONTROL_CHARACTER_PATTERN =
	/[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f-\u009f]/u;
const UNPAIRED_SURROGATE_PATTERN =
	/[\ud800-\udbff](?![\udc00-\udfff])|(^|[^\ud800-\udbff])[\udc00-\udfff]/u;

const displayLabel = ( descriptor ) => {
	const label =
		typeof descriptor?.label === 'string' ? descriptor.label.trim() : '';
	return label || descriptor.key;
};

/**
 * Build stable-key insertion choices from ordered descriptors.
 *
 * @param {Array<Object>} descriptors         Ordered field descriptors.
 * @param {Array<string>} reservedIdentifiers Labels owned by another source.
 * @param {Object}        options             Choice-scope options.
 * @return {Array<Object>} Formula picker choices.
 */
export const formulaChoices = (
	descriptors,
	reservedIdentifiers = [],
	options = {}
) => {
	const fields = ( Array.isArray( descriptors ) ? descriptors : [] ).filter(
		( descriptor ) =>
			( options.includePasswords === true ||
				descriptor?.inputType !== 'password' ) &&
			typeof descriptor?.key === 'string' &&
			descriptor.key.trim()
	);
	void reservedIdentifiers;

	return fields.map( ( field ) => {
		const key = field.key.trim();
		const label = displayLabel( field );

		return {
			...field,
			key,
			value: key,
			label,
			source: field.source || 'field',
			placeholder: `%${ key }%`,
		};
	} );
};

/**
 * Flatten the complete editor tree into formula field descriptors.
 *
 * @param {Array<Object>} blocks Top-level editor blocks.
 * @return {Array<Object>} Fields in full form document order.
 */
export const orderedFieldDescriptors = ( blocks ) => {
	const fields = [];
	const walk = ( list ) =>
		( Array.isArray( list ) ? list : [] ).forEach( ( block ) => {
			if ( isFieldBlock( block?.name ) ) {
				fields.push( {
					clientId: block.clientId || '',
					name: block.name,
					label: block.attributes?.label || '',
					inputType: block.attributes?.inputType || '',
					fieldKey: block.attributes?.fieldKey || '',
				} );
			}
			if ( block?.innerBlocks?.length ) {
				walk( block.innerBlocks );
			}
		} );
	walk( blocks );

	const keys = assignFieldKeys( fields );
	return fields.map( ( field, index ) => ( {
		...field,
		key: keys[ index ],
		index,
	} ) );
};

/**
 * Return insertion choices for fields before the selected field.
 *
 * @param {Array<Object>} blocks          Complete editor block tree.
 * @param {string}        currentClientId Selected field client ID.
 * @return {Array<Object>} Preceding field choices.
 */
export const precedingFieldChoices = ( blocks, currentClientId ) => {
	const descriptors = orderedFieldDescriptors( blocks );
	const currentIndex = descriptors.findIndex(
		( field ) => field.clientId === currentClientId
	);
	return currentIndex < 0
		? []
		: fieldChoicesBeforeIndex( descriptors, currentIndex );
};

/**
 * Return insertion choices before an explicit exclusive boundary.
 *
 * @param {Array<Object>} descriptors         Ordered field descriptors.
 * @param {number}        beforeIndex         Exclusive document-order boundary.
 * @param {Array<string>} reservedIdentifiers Labels owned by another source.
 * @param {Object}        options             Choice-scope options.
 * @return {Array<Object>} Formula picker choices.
 */
export const fieldChoicesBeforeIndex = (
	descriptors,
	beforeIndex,
	reservedIdentifiers = [],
	options = {}
) => {
	const fields = Array.isArray( descriptors ) ? descriptors : [];
	const boundary = Number.isFinite( beforeIndex )
		? Math.max( 0, Math.trunc( beforeIndex ) )
		: fields.length;
	return formulaChoices(
		fields.slice( 0, boundary ),
		reservedIdentifiers,
		options
	);
};

const nonPasswordFormulaScope = ( descriptors, beforeIndex = Infinity ) => {
	const fields = Array.isArray( descriptors ) ? descriptors : [];
	const boundary = Number.isFinite( beforeIndex )
		? Math.max( 0, Math.trunc( beforeIndex ) )
		: fields.length;
	return {
		descriptors: fields.filter(
			( descriptor ) => descriptor?.inputType !== 'password'
		),
		beforeIndex: fields
			.slice( 0, boundary )
			.filter( ( descriptor ) => descriptor?.inputType !== 'password' )
			.length,
	};
};

/**
 * Return static diagnostics for an equals-prefixed boolean condition.
 *
 * Runtime evaluation remains authoritative for the final result type. This
 * helper intentionally reports only exact-source, syntax, and reference errors.
 *
 * @param {unknown}       source      Authored condition source.
 * @param {Array<Object>} descriptors Ordered field descriptors.
 * @param {number}        beforeIndex Exclusive document-order boundary.
 * @return {Array<{code: string, identifier?: string}>} Diagnostics.
 */
export const conditionFormulaDiagnostics = (
	source,
	descriptors,
	beforeIndex
) => {
	if (
		typeof source !== 'string' ||
		CONTROL_CHARACTER_PATTERN.test( source ) ||
		UNPAIRED_SURROGATE_PATTERN.test( source )
	) {
		return [ { code: 'formula_invalid_source' } ];
	}
	if ( Array.from( source ).length > 4096 ) {
		return [ { code: 'formula_source_too_long' } ];
	}
	if ( ! source.startsWith( '=' ) ) {
		return [ { code: 'formula_syntax_error' } ];
	}

	const inspection = inspectFormula( source.slice( 1 ) );
	if ( inspection.error ) {
		return [ { code: inspection.error } ];
	}
	const scope = nonPasswordFormulaScope( descriptors, beforeIndex );
	const resolver = createFormulaVariables(
		scope.descriptors,
		new Map(),
		scope.beforeIndex
	);
	return resolver
		.canonicalizeDependencies( inspection.dependencies )
		.errors.map( ( item ) => ( {
			code: item.error,
			identifier: item.identifier,
		} ) );
};

const findFormulaEnd = ( source, start ) => {
	let depth = 1;
	let quote = null;
	let escaped = false;
	for ( let position = start; position < source.length; position += 1 ) {
		const character = source[ position ];
		if ( quote ) {
			if ( escaped ) {
				escaped = false;
			} else if ( character === '\\' ) {
				escaped = true;
			} else if ( character === quote ) {
				quote = null;
			}
			continue;
		}
		if ( character === "'" || character === '"' ) {
			quote = character;
		} else if ( character === '(' ) {
			depth += 1;
		} else if ( character === ')' ) {
			depth -= 1;
			if ( depth === 0 ) {
				return position;
			}
		}
	}
	return -1;
};

const inspectAuthoredValue = ( source ) => {
	if (
		typeof source !== 'string' ||
		CONTROL_CHARACTER_PATTERN.test( source ) ||
		UNPAIRED_SURROGATE_PATTERN.test( source )
	) {
		return {
			inspections: [],
			placeholders: [],
			error: 'formula_invalid_source',
		};
	}
	if ( Array.from( source ).length > TEMPLATE_LENGTH ) {
		return {
			inspections: [],
			placeholders: [],
			error: 'formula_source_too_long',
		};
	}
	if ( source.startsWith( '=' ) ) {
		return {
			inspections: [ inspectFormula( source.slice( 1 ) ) ],
			placeholders: [],
			error: null,
		};
	}

	const inspections = [];
	const placeholders = [];
	let position = 0;
	let segmentCount = 0;
	let literalPending = false;
	const pushDynamicSegment = () => {
		if ( literalPending ) {
			segmentCount += 1;
			literalPending = false;
		}
		segmentCount += 1;
		return segmentCount <= TEMPLATE_SEGMENTS;
	};
	while ( position < source.length ) {
		if ( source.startsWith( '(=', position ) ) {
			const end = findFormulaEnd( source, position + 2 );
			if ( end === -1 ) {
				return {
					inspections,
					placeholders,
					error: 'formula_syntax_error',
				};
			}
			if ( ! pushDynamicSegment() ) {
				return {
					inspections,
					placeholders,
					error: 'formula_too_many_segments',
				};
			}
			inspections.push(
				inspectFormula( source.slice( position + 2, end ) )
			);
			position = end + 1;
			continue;
		}
		if ( source[ position ] === '%' ) {
			const octet = source.slice( position + 1, position + 3 );
			if ( /^[0-9a-f]{2}$/iu.test( octet ) ) {
				literalPending = true;
				position += 3;
				continue;
			}
			const end = source.indexOf( '%', position + 1 );
			if ( end !== -1 ) {
				const identifier = source.slice( position + 1, end ).trim();
				if ( identifier ) {
					if ( ! pushDynamicSegment() ) {
						return {
							inspections,
							placeholders,
							error: 'formula_too_many_segments',
						};
					}
					placeholders.push( identifier );
					position = end + 1;
					continue;
				}
			}
		}
		literalPending = true;
		position += 1;
	}
	if ( literalPending ) {
		segmentCount += 1;
	}
	if ( segmentCount > TEMPLATE_SEGMENTS ) {
		return {
			inspections,
			placeholders,
			error: 'formula_too_many_segments',
		};
	}

	return { inspections, placeholders, error: null };
};

/**
 * Return non-blocking static diagnostics for an authored field default.
 *
 * @param {unknown}       source          Authored default value.
 * @param {Array<Object>} descriptors     Ordered field descriptors.
 * @param {string}        currentClientId Selected field client ID.
 * @return {Array<{code: string, identifier?: string}>} Diagnostics.
 */
export const fieldFormulaDiagnostics = (
	source,
	descriptors,
	currentClientId
) => {
	const inspected = inspectAuthoredValue( source );
	if ( inspected.error ) {
		return [ { code: inspected.error } ];
	}

	const fields = Array.isArray( descriptors ) ? descriptors : [];
	const beforeIndex = fields.findIndex(
		( field ) => field.clientId === currentClientId
	);
	const diagnostics = [];
	const add = ( code, identifier ) => {
		const signature = `${ code }:${ identifier || '' }`;
		if ( ! diagnostics.some( ( item ) => item.signature === signature ) ) {
			diagnostics.push( { code, identifier, signature } );
		}
	};
	const scope = nonPasswordFormulaScope(
		fields,
		beforeIndex < 0 ? Infinity : beforeIndex
	);
	const resolver = createFormulaVariables(
		scope.descriptors,
		new Map(),
		scope.beforeIndex
	);
	inspected.inspections.forEach( ( inspection ) => {
		if ( inspection.error ) {
			add( inspection.error );
			return;
		}
		const canonical = resolver.canonicalizeDependencies(
			inspection.dependencies
		);
		canonical.errors.forEach( ( item ) =>
			add( item.error, item.identifier )
		);
	} );
	const plain = resolver.canonicalizeDependencies( inspected.placeholders );
	plain.errors.forEach( ( item ) => add( item.error, item.identifier ) );

	return diagnostics.map( ( { signature, ...diagnostic } ) => diagnostic );
};
