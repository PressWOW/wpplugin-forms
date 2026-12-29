/**
 * Pure submission-actions model helpers.
 *
 * @package
 */

import { createUuid, UUID_PATTERN } from '../../shared/uuid';
import { formulaChoices } from '../formulas/field-formulas';
import { deepCopy, hasInvalidControlChars, isObject, moveItem } from '../utils';
import { isActionControlVisible } from './action-control-visibility';
import { baseFromLabel } from './field-key';

const MAX_ACTIONS = 20;
const MAX_REQUIREMENT_LEN = 4096;
const TYPE_PATTERN = /^[a-z0-9][a-z0-9_-]*$/;

export const SUBMISSION_DETAIL_CHOICES = Object.freeze(
	[
		'Page Title',
		'Page URL',
		'Source URL',
		'Submission Date',
		'Submission Time',
	].map( ( label ) =>
		Object.freeze( {
			key: label,
			value: label,
			label,
			source: 'details',
			placeholder: `%${ label }%`,
		} )
	)
);

const DETAIL_KEYS = SUBMISSION_DETAIL_CHOICES.map( ( c ) => c.key );

const isValidIndex = ( list, index ) =>
	Array.isArray( list ) && index >= 0 && index < list.length;

const validKeyedFields = ( fields, predicate ) =>
	( Array.isArray( fields ) ? fields : [] ).filter(
		( f ) =>
			isObject( f ) &&
			typeof f.key === 'string' &&
			f.key.trim() !== '' &&
			( ! predicate || predicate( f ) )
	);

const definitionDefaults = ( def ) =>
	isObject( def?.defaults ) ? deepCopy( def.defaults ) : {};

const createUniqueUuid = ( used ) => {
	const generated = createUuid();
	if (
		typeof generated === 'string' &&
		UUID_PATTERN.test( generated ) &&
		! used.has( generated.toLowerCase() )
	) {
		return generated;
	}
	for ( let n = used.size + 1; ; n += 1 ) {
		const id = `00000000-0000-4000-8000-${ n
			.toString( 16 )
			.padStart( 12, '0' ) }`;
		if ( ! used.has( id ) ) {
			return id;
		}
	}
};

const normalizedRequirement = ( action ) => {
	if ( ! Object.hasOwn( action, 'requirement' ) ) {
		return '';
	}
	const src = action.requirement;
	return hasInvalidControlChars( src ) ||
		( src.length > MAX_REQUIREMENT_LEN &&
			Array.from( src ).length > MAX_REQUIREMENT_LEN )
		? '='
		: src;
};

export const newAction = ( type, definition, existingActions = [] ) => {
	const used = new Set();
	for ( const a of Array.isArray( existingActions ) ? existingActions : [] ) {
		const id = typeof a?.id === 'string' ? a.id.trim().toLowerCase() : '';
		if ( UUID_PATTERN.test( id ) ) {
			used.add( id );
		}
	}
	return {
		id: createUniqueUuid( used ),
		type,
		requirement: '',
		settings: definitionDefaults( definition ),
	};
};

export const canAddAction = ( type, definition, actions ) =>
	! (
		definition?.singleton === true &&
		Array.isArray( actions ) &&
		actions.some( ( a ) => a?.type === type )
	);

export const normalizeActions = ( value, definitions = {} ) => {
	if ( ! Array.isArray( value ) ) {
		return [];
	}
	const result = [];
	const usedIds = new Set();
	const singletons = new Set();

	for ( const raw of value ) {
		if ( result.length >= MAX_ACTIONS ) {
			break;
		}
		if ( ! isObject( raw ) ) {
			continue;
		}
		const type = typeof raw.type === 'string' ? raw.type.trim() : '';
		if ( ! TYPE_PATTERN.test( type ) ) {
			continue;
		}
		const def = isObject( definitions?.[ type ] )
			? definitions[ type ]
			: null;
		if ( def?.singleton === true ) {
			if ( singletons.has( type ) ) {
				continue;
			}
			singletons.add( type );
		}
		const stored = isObject( raw.settings ) ? deepCopy( raw.settings ) : {};
		const rawId = typeof raw.id === 'string' ? raw.id.trim() : '';
		const id =
			UUID_PATTERN.test( rawId ) && ! usedIds.has( rawId.toLowerCase() )
				? rawId
				: createUniqueUuid( usedIds );
		usedIds.add( id.toLowerCase() );

		result.push( {
			id,
			type,
			requirement: normalizedRequirement( raw ),
			settings: def
				? { ...definitionDefaults( def ), ...stored }
				: stored,
		} );
	}
	return result;
};

export const deepCopyActions = ( actions ) =>
	Array.isArray( actions ) ? deepCopy( actions ) : [];

export const patchSettingsAt = ( list, index, patch ) => {
	if ( ! isValidIndex( list, index ) || ! isObject( patch ) ) {
		return list;
	}
	const clean = {};
	for ( const [ key, val ] of Object.entries( patch ) ) {
		if ( key !== 'id' && key !== 'type' ) {
			clean[ key ] = deepCopy( val );
		}
	}
	return list.map( ( action, i ) =>
		i === index
			? {
					...action,
					settings: {
						...( isObject( action.settings )
							? action.settings
							: {} ),
						...clean,
					},
				}
			: action
	);
};

export const patchRequirementAt = ( list, index, requirement ) =>
	isValidIndex( list, index ) && typeof requirement === 'string'
		? list.map( ( a, i ) => ( i === index ? { ...a, requirement } : a ) )
		: list;

export const actionOutputDescriptors = ( action, definition, index = 0 ) => {
	if ( ! isObject( definition?.outputs ) ) {
		return [];
	}
	const settings = {
		...( isObject( definition.defaults ) ? definition.defaults : {} ),
		...( isObject( action?.settings ) ? action.settings : {} ),
	};
	const owner =
		typeof action?.id === 'string' && action.id
			? action.id
			: `__position_${ index }`;
	const outputs = [];

	for ( const [ slot, out ] of Object.entries( definition.outputs ) ) {
		if ( ! isObject( out ) || typeof out.nameSetting !== 'string' ) {
			continue;
		}
		const rawName = settings[ out.nameSetting ];
		const name = typeof rawName === 'string' ? rawName.trim() : '';
		if ( ! name ) {
			continue;
		}
		const outputType = out.type || 'string';
		outputs.push( {
			key: baseFromLabel( name ),
			name,
			label: name,
			inputType: outputType,
			outputType,
			source: 'action',
			owner,
			actionId: action.id,
			actionType: action.type,
			actionLabel: definition.label || action.type,
			slot,
		} );
	}
	return outputs;
};

export const actionOutputChoices = ( action, definition, index = 0 ) =>
	actionOutputDescriptors( action, definition, index ).map( ( o ) => ( {
		key: o.name,
		value: o.name,
		label: o.name,
		source: 'action',
		actionId: o.actionId,
		actionType: o.actionType,
		actionLabel: o.actionLabel,
		slot: o.slot,
		outputType: o.outputType,
		placeholder: `%${ o.name }%`,
	} ) );

export const availableFieldsForAction = (
	fields,
	actions,
	definitions,
	actionIndex
) => {
	const choices = [
		...SUBMISSION_DETAIL_CHOICES,
		...formulaChoices( validKeyedFields( fields ), DETAIL_KEYS ),
	];
	const preceding = Math.max(
		0,
		Math.min(
			Number.isInteger( actionIndex ) ? actionIndex : 0,
			Array.isArray( actions ) ? actions.length : 0
		)
	);
	for ( let i = 0; i < preceding; i += 1 ) {
		const action = actions[ i ];
		const def = isObject( definitions?.[ action?.type ] )
			? definitions[ action.type ]
			: null;
		choices.push( ...actionOutputChoices( action, def, i ) );
	}
	return choices;
};

export const isSensitiveActionControl = ( action, control ) =>
	control?.sensitivePlaceholders === true &&
	isActionControlVisible( control, action?.settings );

export const sensitiveFieldsForActionControl = ( fields, action, control ) =>
	isSensitiveActionControl( action, control )
		? formulaChoices(
				validKeyedFields( fields, ( f ) => f.inputType === 'password' ),
				[],
				{ includePasswords: true }
			).map( ( c ) => ( {
				...c,
				placeholder: `%${ c.key }%`,
				sensitive: true,
			} ) )
		: [];

export const removeAt = ( list, index ) =>
	list.filter( ( _item, i ) => i !== index );

export const moveAction = moveItem;
