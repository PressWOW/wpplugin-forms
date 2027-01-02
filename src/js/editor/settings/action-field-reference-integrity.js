/**
 * Definition-driven action field-reference integrity.
 *
 * @package
 */

import { foldFormulaIdentifier } from '../../formulas/formula-variables';
import {
	conditionFormulaDiagnostics,
	fieldFormulaDiagnostics,
} from '../formulas/field-formulas';
import { isObject } from '../utils';
import { isActionControlVisible } from './action-control-visibility';
import {
	actionOutputDescriptors,
	SUBMISSION_DETAIL_CHOICES,
} from './actions-model';

const MISSING_CODES = new Set( [
	'formula_unknown_variable',
	'formula_forward_reference',
	'formula_self_reference',
] );

const DETAIL_DESCRIPTORS = SUBMISSION_DETAIL_CHOICES.map( ( item ) => ( {
	key: item.key,
	label: item.label,
	inputType: 'detail',
} ) );
const DETAIL_KEY_SET = new Set(
	DETAIL_DESCRIPTORS.map( ( item ) =>
		foldFormulaIdentifier( item.key )
	).filter( Boolean )
);

const diag = (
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

const registerDirect = ( direct, key, entry ) => {
	if (
		! key ||
		( entry.source === 'output' &&
			direct.available.get( key )?.source === 'form' )
	) {
		return;
	}
	if ( direct.available.has( key ) || direct.ambiguous.has( key ) ) {
		direct.available.delete( key );
		direct.ambiguous.add( key );
		return;
	}
	direct.available.set( key, entry );
};

const indexFields = ( fields ) => {
	const exact = new Set();
	const seen = new Set();
	const ambig = new Set();
	for ( const f of fields ) {
		const key = foldFormulaIdentifier( f?.key );
		const label = foldFormulaIdentifier( f?.label );
		if ( key ) {
			exact.add( key );
		}
		if ( label ) {
			( seen.has( label ) ? ambig : seen ).add( label );
		}
	}
	return { exact, ambig };
};

const buildTemplateScope = ( fields, allOutputs ) => {
	const ownerByAlias = new Map();
	const ambigOutputs = new Set();
	const folded = allOutputs.map( ( output ) => {
		const fk = foldFormulaIdentifier( output.key );
		const fl = foldFormulaIdentifier( output.label );
		for ( const alias of [ fk, fl ] ) {
			if ( ! alias ) {
				continue;
			}
			const prev = ownerByAlias.get( alias );
			if ( prev && prev !== output.owner ) {
				ambigOutputs.add( alias );
			} else {
				ownerByAlias.set( alias, output.owner );
			}
		}
		return { output, fk, fl };
	} );
	const requirementDescriptors = [
		...fields,
		...folded
			.filter(
				( o ) =>
					! ambigOutputs.has( o.fk ) && ! ambigOutputs.has( o.fl )
			)
			.map( ( o ) => o.output ),
	];
	const nonPasswordFields = fields.filter(
		( f ) => f?.inputType !== 'password'
	);
	const nonPw = indexFields( nonPasswordFields );

	return {
		descriptors: [ ...requirementDescriptors, ...DETAIL_DESCRIPTORS ],
		requirementDescriptors,
		all:
			nonPasswordFields.length === fields.length
				? nonPw
				: indexFields( fields ),
		nonPw,
		ambigOutputs,
	};
};

const mapDynamicCode = (
	item,
	scope,
	allowSensitive,
	allowReserved = true
) => {
	if ( item.code === 'formula_ambiguous_variable' ) {
		return 'action_field_reference_ambiguous';
	}
	if ( item.code === 'formula_unknown_variable' ) {
		const folded = foldFormulaIdentifier( item.identifier || '' );
		const { exact, ambig } = allowSensitive ? scope.all : scope.nonPw;
		if (
			folded &&
			! exact.has( folded ) &&
			! ( allowReserved && DETAIL_KEY_SET.has( folded ) ) &&
			( ambig.has( folded ) || scope.ambigOutputs.has( folded ) )
		) {
			return 'action_field_reference_ambiguous';
		}
	}
	return MISSING_CODES.has( item.code )
		? 'action_field_reference_missing'
		: 'action_field_reference_invalid';
};

const fieldControlIssue = ( control, reference, direct ) => {
	const target = direct.available.get( reference );
	if ( ! reference || ( ! target && ! direct.ambiguous.has( reference ) ) ) {
		return 'action_field_reference_missing';
	}
	if ( direct.ambiguous.has( reference ) ) {
		return 'action_field_reference_ambiguous';
	}
	return Array.isArray( control.inputTypes ) &&
		control.inputTypes.length > 0 &&
		! control.inputTypes.includes( target.inputType )
		? 'action_field_reference_incompatible'
		: '';
};

const inspectDynamic = ( control, value, record ) => {
	if (
		( control.type === 'text' || control.type === 'textarea' ) &&
		typeof value === 'string' &&
		( control.placeholders === true || control.formulas === true )
	) {
		record( value, control.key, {
			sens: control.sensitivePlaceholders === true,
		} );
		return;
	}
	if ( control.type !== 'key_value' || ! Array.isArray( value ) ) {
		return;
	}
	for ( const row of value ) {
		if ( ! isObject( row ) ) {
			continue;
		}
		if ( control.keyPlaceholders === true ) {
			record( row.key, control.key );
		}
		if ( control.valuePlaceholders === true || control.formulas === true ) {
			record( row.value, control.key );
		}
	}
};

export const reconcileActionFieldReferences = (
	actions,
	definitions,
	fields
) => {
	const source = Array.isArray( actions ) ? actions : [];
	const formFields = Array.isArray( fields ) ? fields : [];
	const direct = { available: new Map(), ambiguous: new Set() };
	for ( const f of formFields ) {
		const key = typeof f?.key === 'string' ? f.key.trim() : '';
		registerDirect( direct, key, {
			key,
			label:
				typeof f?.label === 'string' && f.label.trim()
					? f.label.trim()
					: key,
			inputType: typeof f?.inputType === 'string' ? f.inputType : '',
			source: 'form',
		} );
	}

	const outputsByAction = source.map( ( a, i ) =>
		actionOutputDescriptors(
			a,
			isObject( definitions?.[ a?.type ] ) ? definitions[ a.type ] : null,
			i
		)
	);
	const scope = buildTemplateScope( formFields, outputsByAction.flat() );
	const diagnostics = [];
	const seen = new Set();
	const repairs = [];
	let changed = false;

	const next = source.map( ( action, index ) => {
		const def = isObject( definitions?.[ action?.type ] )
			? definitions[ action.type ]
			: null;
		if ( ! def || ! Array.isArray( def.controls ) ) {
			return action;
		}
		const critical = def.blocking === true || def.sensitive === true;
		const record = ( expr, key, { cond = false, sens = false } = {} ) => {
			if ( typeof expr !== 'string' || ! expr.trim() ) {
				return;
			}
			const found = cond
				? conditionFormulaDiagnostics(
						expr,
						scope.requirementDescriptors,
						scope.requirementDescriptors.length
					)
				: fieldFormulaDiagnostics( expr, scope.descriptors, '', {
						allowSensitivePlaceholders: sens,
						allowWholeFormula: false,
					} );
			for ( const item of found ) {
				const entry = diag(
					mapDynamicCode( item, scope, sens, ! cond ),
					action,
					key,
					item.identifier || '',
					critical
				);
				const sig = `${ entry.actionId }\0${ entry.controlKey }\0${ entry.reference }\0${ entry.code }`;
				if ( ! seen.has( sig ) ) {
					seen.add( sig );
					diagnostics.push( entry );
				}
			}
		};

		record( action?.requirement, 'requirement', { cond: true } );
		let settings = isObject( action?.settings ) ? action.settings : {};
		const effective = {
			...( isObject( def.defaults ) ? def.defaults : {} ),
			...settings,
		};
		let actionChanged = false;

		for ( const control of def.controls ) {
			if (
				! isObject( control ) ||
				typeof control.key !== 'string' ||
				! isActionControlVisible( control, effective )
			) {
				continue;
			}
			const val = settings[ control.key ];
			if ( control.type !== 'field' ) {
				inspectDynamic( control, val, record );
				continue;
			}
			const ref = typeof val === 'string' ? val.trim() : '';
			const code = fieldControlIssue( control, ref, direct );
			if ( ! code ) {
				continue;
			}
			if ( control.required === false ) {
				if ( Object.hasOwn( settings, control.key ) && ref ) {
					settings = { ...settings, [ control.key ]: '' };
					actionChanged = true;
					repairs.push(
						diag(
							'action_field_reference_cleared',
							action,
							control.key,
							ref
						)
					);
				}
				continue;
			}
			diagnostics.push(
				diag( code, action, control.key, ref, critical )
			);
		}

		for ( const o of outputsByAction[ index ] ) {
			registerDirect( direct, o.key, {
				key: o.key,
				label: o.label,
				inputType: o.inputType,
				source: 'output',
			} );
		}
		if ( actionChanged ) {
			changed = true;
			return { ...action, settings };
		}
		return action;
	} );

	return { actions: changed ? next : source, diagnostics, repairs };
};
