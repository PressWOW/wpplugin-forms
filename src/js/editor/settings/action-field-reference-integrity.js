/**
 * Definition-driven action field-reference integrity.
 *
 * @package
 */

import {
	conditionFormulaDiagnostics,
	fieldFormulaDiagnostics,
} from '../formulas/field-formulas';
import { foldFormulaIdentifier } from '../../formulas/formula-variables';
import { baseFromLabel } from './field-key';
import { SUBMISSION_DETAIL_CHOICES } from './actions-model';
import { isActionControlVisible } from './action-control-visibility';

const isObject = ( value ) =>
	value !== null && typeof value === 'object' && ! Array.isArray( value );

const directIndex = ( fields ) => {
	const available = new Map();
	const ambiguous = new Set();
	( Array.isArray( fields ) ? fields : [] ).forEach( ( field ) => {
		const key = typeof field?.key === 'string' ? field.key.trim() : '';
		if ( ! key ) {
			return;
		}
		if ( available.has( key ) || ambiguous.has( key ) ) {
			available.delete( key );
			ambiguous.add( key );
			return;
		}
		available.set( key, {
			key,
			label:
				typeof field?.label === 'string' && field.label.trim()
					? field.label.trim()
					: key,
			inputType:
				typeof field?.inputType === 'string' ? field.inputType : '',
			source: 'form',
		} );
	} );
	return { available, ambiguous };
};

const outputDescriptors = ( actions, definitions ) =>
	( Array.isArray( actions ) ? actions : [] ).flatMap( ( action, index ) => {
		const definition = isObject( definitions?.[ action?.type ] )
			? definitions[ action.type ]
			: null;
		if ( ! definition || ! isObject( definition.outputs ) ) {
			return [];
		}
		const settings = {
			...( isObject( definition.defaults ) ? definition.defaults : {} ),
			...( isObject( action?.settings ) ? action.settings : {} ),
		};
		return Object.values( definition.outputs ).flatMap( ( output ) => {
			const name =
				typeof output?.nameSetting === 'string' &&
				typeof settings[ output.nameSetting ] === 'string'
					? settings[ output.nameSetting ].trim()
					: '';
			return name
				? [
						{
							key: baseFromLabel( name ),
							label: name,
							inputType: output.type || 'string',
							source: 'action',
							owner:
								typeof action?.id === 'string' && action.id
									? action.id
									: `__position_${ index }`,
						},
					]
				: [];
		} );
	} );

const dynamicNamespace = ( fields, outputs ) => {
	const fieldKeys = new Set();
	const formulaFieldKeys = new Set();
	const reservedKeys = new Set();
	const fieldLabelCounts = new Map();
	const formulaFieldLabelCounts = new Map();
	const outputOwners = new Map();
	( Array.isArray( fields ) ? fields : [] ).forEach( ( field ) => {
		const key = foldFormulaIdentifier( field?.key );
		const label = foldFormulaIdentifier( field?.label );
		if ( key ) {
			fieldKeys.add( key );
		}
		if ( label ) {
			fieldLabelCounts.set(
				label,
				( fieldLabelCounts.get( label ) || 0 ) + 1
			);
		}
		if ( field?.inputType !== 'password' ) {
			if ( key ) {
				formulaFieldKeys.add( key );
			}
			if ( label ) {
				formulaFieldLabelCounts.set(
					label,
					( formulaFieldLabelCounts.get( label ) || 0 ) + 1
				);
			}
		}
	} );
	SUBMISSION_DETAIL_CHOICES.forEach( ( detail ) => {
		const key = foldFormulaIdentifier( detail?.key );
		if ( key ) {
			reservedKeys.add( key );
		}
	} );
	( Array.isArray( outputs ) ? outputs : [] ).forEach( ( output ) => {
		[ output?.key, output?.label ].forEach( ( alias ) => {
			const folded = foldFormulaIdentifier( alias );
			if ( ! folded ) {
				return;
			}
			const owners = outputOwners.get( folded ) || new Set();
			owners.add( output.owner );
			outputOwners.set( folded, owners );
		} );
	} );
	return {
		fieldKeys,
		formulaFieldKeys,
		reservedKeys,
		fieldLabelCounts,
		formulaFieldLabelCounts,
		outputOwners,
	};
};

const resolveDynamic = ( reference, namespace, allowSensitive = false ) => {
	const folded = foldFormulaIdentifier( reference );
	const fieldKeys = allowSensitive
		? namespace.fieldKeys
		: namespace.formulaFieldKeys;
	if ( fieldKeys.has( folded ) || namespace.reservedKeys.has( folded ) ) {
		return 'valid';
	}
	const labelCounts = allowSensitive
		? namespace.fieldLabelCounts
		: namespace.formulaFieldLabelCounts;
	const fieldLabels = labelCounts.get( folded ) || 0;
	if ( fieldLabels === 1 ) {
		return 'valid';
	}
	if ( fieldLabels > 1 ) {
		return 'ambiguous';
	}
	const owners = namespace.outputOwners.get( folded );
	if ( owners?.size === 1 ) {
		return 'valid';
	}
	return owners?.size > 1 ? 'ambiguous' : 'missing';
};

const diagnostic = (
	code,
	action,
	controlKey,
	reference = '',
	critical = false
) => ( {
	actionId: typeof action?.id === 'string' ? action.id : '',
	actionType: typeof action?.type === 'string' ? action.type : '',
	controlKey,
	reference,
	code,
	critical,
} );

const dynamicCode = ( code ) => {
	if ( code === 'formula_ambiguous_variable' ) {
		return 'action_field_reference_ambiguous';
	}
	if (
		[
			'formula_unknown_variable',
			'formula_forward_reference',
			'formula_self_reference',
		].includes( code )
	) {
		return 'action_field_reference_missing';
	}
	return 'action_field_reference_invalid';
};

const formulaEnd = ( source, start ) => {
	let depth = 1;
	let quote = '';
	let escaped = false;
	for ( let position = start; position < source.length; position += 1 ) {
		const character = source[ position ];
		if ( quote ) {
			if ( escaped ) {
				escaped = false;
			} else if ( character === '\\' ) {
				escaped = true;
			} else if ( character === quote ) {
				quote = '';
			}
			continue;
		}
		if ( character === "'" || character === '"' ) {
			quote = character;
		} else if ( character === '(' ) {
			depth += 1;
		} else if ( character === ')' && --depth === 0 ) {
			return position;
		}
	}
	return -1;
};

const referencesIn = ( source ) =>
	Array.from( source.matchAll( /%([^%]+)%/gu ), ( match ) =>
		match[ 1 ].trim()
	).filter(
		( reference ) =>
			Boolean( reference ) && ! /^[0-9a-f]{2}$/iu.test( reference )
	);

const templateReferences = ( source ) => {
	if ( source.startsWith( '=' ) ) {
		return { plain: [], formula: [ ...new Set( referencesIn( source ) ) ] };
	}
	const plain = [];
	const formula = [];
	for ( let position = 0; position < source.length; position += 1 ) {
		if ( source.startsWith( '(=', position ) ) {
			const end = formulaEnd( source, position + 2 );
			if ( end === -1 ) {
				break;
			}
			formula.push(
				...referencesIn( source.slice( position + 2, end ) )
			);
			position = end;
			continue;
		}
		if ( source[ position ] !== '%' ) {
			continue;
		}
		const end = source.indexOf( '%', position + 1 );
		if ( end === -1 ) {
			continue;
		}
		const reference = source.slice( position + 1, end ).trim();
		if ( reference && ! /^[0-9a-f]{2}$/iu.test( reference ) ) {
			plain.push( reference );
		}
		position = end;
	}
	return {
		plain: [ ...new Set( plain ) ],
		formula: [ ...new Set( formula ) ],
	};
};

const appendDynamicDiagnostics = (
	target,
	source,
	controlKey,
	action,
	critical,
	descriptors,
	namespace,
	condition = false,
	allowSensitivePlain = false
) => {
	if ( typeof source !== 'string' || ! source.trim() ) {
		return;
	}
	const found = condition
		? conditionFormulaDiagnostics( source, descriptors, descriptors.length )
		: fieldFormulaDiagnostics( source, descriptors, '' );
	const references = templateReferences( source );
	const plainIdentifiers = new Set(
		references.plain.map( ( reference ) =>
			foldFormulaIdentifier( reference )
		)
	);
	const formulaIdentifiers = new Set(
		references.formula.map( ( reference ) =>
			foldFormulaIdentifier( reference )
		)
	);
	found
		.filter( ( item ) => {
			if (
				! [
					'formula_unknown_variable',
					'formula_ambiguous_variable',
					'formula_forward_reference',
					'formula_self_reference',
				].includes( item.code )
			) {
				return true;
			}
			const identifier = foldFormulaIdentifier( item.identifier || '' );
			return (
				formulaIdentifiers.has( identifier ) ||
				! plainIdentifiers.has( identifier )
			);
		} )
		.forEach( ( item ) =>
			target.push(
				diagnostic(
					dynamicCode( item.code ),
					action,
					controlKey,
					item.identifier || '',
					critical
				)
			)
		);
	references.plain.forEach( ( reference ) => {
		const resolution = resolveDynamic(
			reference,
			namespace,
			allowSensitivePlain
		);
		if ( resolution !== 'valid' ) {
			target.push(
				diagnostic(
					resolution === 'ambiguous'
						? 'action_field_reference_ambiguous'
						: 'action_field_reference_missing',
					action,
					controlKey,
					reference,
					critical
				)
			);
		}
	} );
	const seen = new Set();
	for ( let index = target.length - 1; index >= 0; index -= 1 ) {
		const item = target[ index ];
		const signature = `${ item.actionId }:${ item.controlKey }:${ item.reference }:${ item.code }`;
		if ( seen.has( signature ) ) {
			target.splice( index, 1 );
		} else {
			seen.add( signature );
		}
	}
};

const inspectControl = (
	diagnostics,
	control,
	value,
	action,
	critical,
	descriptors,
	namespace
) => {
	if (
		[ 'text', 'textarea' ].includes( control?.type ) &&
		typeof value === 'string' &&
		( control.placeholders === true || control.formulas === true )
	) {
		appendDynamicDiagnostics(
			diagnostics,
			value,
			control.key,
			action,
			critical,
			descriptors,
			namespace,
			false,
			control.sensitivePlaceholders === true
		);
		return;
	}
	if ( control?.type !== 'key_value' || ! Array.isArray( value ) ) {
		return;
	}
	value.forEach( ( row ) => {
		if ( ! isObject( row ) ) {
			return;
		}
		if ( control.keyPlaceholders === true ) {
			appendDynamicDiagnostics(
				diagnostics,
				row.key,
				control.key,
				action,
				critical,
				descriptors,
				namespace,
				false,
				false
			);
		}
		if ( control.valuePlaceholders === true || control.formulas === true ) {
			appendDynamicDiagnostics(
				diagnostics,
				row.value,
				control.key,
				action,
				critical,
				descriptors,
				namespace,
				false,
				false
			);
		}
	} );
};

const addDirectOutputs = ( direct, action, definition ) => {
	if ( ! isObject( definition?.outputs ) ) {
		return;
	}
	const settings = {
		...( isObject( definition.defaults ) ? definition.defaults : {} ),
		...( isObject( action?.settings ) ? action.settings : {} ),
	};
	Object.values( definition.outputs ).forEach( ( output ) => {
		const name =
			typeof output?.nameSetting === 'string' &&
			typeof settings[ output.nameSetting ] === 'string'
				? settings[ output.nameSetting ].trim()
				: '';
		if ( ! name ) {
			return;
		}
		const key = baseFromLabel( name );
		if ( direct.available.get( key )?.source === 'form' ) {
			return;
		}
		if ( direct.available.has( key ) || direct.ambiguous.has( key ) ) {
			direct.available.delete( key );
			direct.ambiguous.add( key );
			return;
		}
		direct.available.set( key, {
			key,
			label: name,
			inputType: output.type || 'string',
			source: 'output',
		} );
	} );
};

/**
 * Clear safe optional mappings and report every unresolved authored reference.
 *
 * @param {Array<Object>} actions     Canonical action envelopes.
 * @param {Object}        definitions Frozen extension definitions.
 * @param {Array<Object>} fields      Current authoritative descriptors.
 * @return {{actions: Array<Object>, diagnostics: Array<Object>, repairs: Array<Object>}} Result.
 */
export const reconcileActionFieldReferences = (
	actions,
	definitions,
	fields
) => {
	const source = Array.isArray( actions ) ? actions : [];
	const direct = directIndex( fields );
	const formFields = Array.isArray( fields ) ? fields : [];
	const outputs = outputDescriptors( source, definitions );
	const baseDescriptors = [ ...formFields, ...outputs ];
	const templateDescriptors = [
		...baseDescriptors,
		...SUBMISSION_DETAIL_CHOICES.map( ( item ) => ( {
			key: item.key,
			label: item.label,
			inputType: 'detail',
		} ) ),
	];
	const namespace = dynamicNamespace( formFields, outputs );
	const diagnostics = [];
	const repairs = [];
	let changed = false;
	const next = source.map( ( action ) => {
		const definition = isObject( definitions?.[ action?.type ] )
			? definitions[ action.type ]
			: null;
		if ( ! definition || ! Array.isArray( definition.controls ) ) {
			return action;
		}
		const critical =
			definition.blocking === true || definition.sensitive === true;
		appendDynamicDiagnostics(
			diagnostics,
			action?.requirement,
			'requirement',
			action,
			critical,
			templateDescriptors,
			namespace,
			true
		);

		let settings = isObject( action?.settings ) ? action.settings : {};
		const effectiveSettings = {
			...( isObject( definition.defaults ) ? definition.defaults : {} ),
			...settings,
		};
		let actionChanged = false;
		definition.controls.forEach( ( control ) => {
			if ( ! isObject( control ) || typeof control.key !== 'string' ) {
				return;
			}
			if ( ! isActionControlVisible( control, effectiveSettings ) ) {
				return;
			}
			if ( control.type !== 'field' ) {
				inspectControl(
					diagnostics,
					control,
					settings[ control.key ],
					action,
					critical,
					templateDescriptors,
					namespace
				);
				return;
			}
			const reference =
				typeof settings[ control.key ] === 'string'
					? settings[ control.key ].trim()
					: '';
			const target = direct.available.get( reference );
			const allowed = Array.isArray( control.inputTypes )
				? control.inputTypes
				: [];
			let code = '';
			if (
				! reference ||
				( ! target && ! direct.ambiguous.has( reference ) )
			) {
				code = 'action_field_reference_missing';
			} else if ( direct.ambiguous.has( reference ) ) {
				code = 'action_field_reference_ambiguous';
			} else if (
				allowed.length > 0 &&
				! allowed.includes( target.inputType )
			) {
				code = 'action_field_reference_incompatible';
			}
			if ( ! code ) {
				return;
			}
			if ( control.required === false ) {
				if ( Object.hasOwn( settings, control.key ) && reference ) {
					settings = { ...settings, [ control.key ]: '' };
					actionChanged = true;
					repairs.push(
						diagnostic(
							'action_field_reference_cleared',
							action,
							control.key,
							reference
						)
					);
				}
				return;
			}
			diagnostics.push(
				diagnostic( code, action, control.key, reference, critical )
			);
		} );

		const current = actionChanged ? { ...action, settings } : action;
		addDirectOutputs( direct, current, definition );
		if ( actionChanged ) {
			changed = true;
		}
		return current;
	} );

	return {
		actions: changed ? next : source,
		diagnostics,
		repairs,
	};
};
