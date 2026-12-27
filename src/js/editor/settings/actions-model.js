/**
 * Submission-actions model (pure, framework-free helpers).
 *
 * The canonical editor shape is the Forms-owned action envelope:
 * `{ id, type, requirement, settings }`. Definitions supply defaults and output metadata;
 * action types remain immutable after creation.
 *
 * @package
 */

import { formulaChoices } from '../formulas/field-formulas';
import { createUuid } from '../../shared/uuid';
import { isActionControlVisible } from './action-control-visibility';

const MAX_ACTIONS = 20;
const UUID_PATTERN =
	/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const TYPE_PATTERN = /^[a-z0-9][a-z0-9_-]*$/;
const CONTROL_CHARACTER_PATTERN =
	/[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f-\u009f]/u;
const UNPAIRED_SURROGATE_PATTERN =
	/[\ud800-\udbff](?![\udc00-\udfff])|(^|[^\ud800-\udbff])[\udc00-\udfff]/u;

/**
 * Server-owned values available to every action template.
 *
 * Keys and values match the runtime identifiers exposed by
 * Submission_Details::variables().
 */
export const SUBMISSION_DETAIL_CHOICES = Object.freeze( [
	Object.freeze( {
		key: 'Page Title',
		value: 'Page Title',
		label: 'Page Title',
		source: 'details',
		placeholder: '%Page Title%',
	} ),
	Object.freeze( {
		key: 'Page URL',
		value: 'Page URL',
		label: 'Page URL',
		source: 'details',
		placeholder: '%Page URL%',
	} ),
	Object.freeze( {
		key: 'Source URL',
		value: 'Source URL',
		label: 'Source URL',
		source: 'details',
		placeholder: '%Source URL%',
	} ),
	Object.freeze( {
		key: 'Submission Date',
		value: 'Submission Date',
		label: 'Submission Date',
		source: 'details',
		placeholder: '%Submission Date%',
	} ),
	Object.freeze( {
		key: 'Submission Time',
		value: 'Submission Time',
		label: 'Submission Time',
		source: 'details',
		placeholder: '%Submission Time%',
	} ),
] );

const isObject = ( value ) =>
	value !== null && typeof value === 'object' && ! Array.isArray( value );

/**
 * Deep-copy JSON-compatible action data without depending on structuredClone.
 *
 * @param {unknown} value JSON-compatible value.
 * @return {unknown} Independent copy.
 */
const deepCopy = ( value ) => {
	if ( Array.isArray( value ) ) {
		return value.map( deepCopy );
	}
	if ( isObject( value ) ) {
		return Object.fromEntries(
			Object.entries( value ).map( ( [ key, item ] ) => [
				key,
				deepCopy( item ),
			] )
		);
	}

	return value;
};

/**
 * Allocate a UUID that is unique within the action list being normalized.
 *
 * The deterministic fallback also prevents an infinite retry when a mocked or
 * broken randomUUID implementation returns the same identifier repeatedly.
 *
 * @param {Set<string>} usedIds Lowercase identifiers already allocated.
 * @return {string} Unique UUID.
 */
const createUniqueUuid = ( usedIds ) => {
	const generated = createUuid();
	if (
		typeof generated === 'string' &&
		UUID_PATTERN.test( generated ) &&
		! usedIds.has( generated.toLowerCase() )
	) {
		return generated;
	}

	let suffix = usedIds.size + 1;
	let fallback;
	do {
		fallback = `00000000-0000-4000-8000-${ suffix
			.toString( 16 )
			.padStart( 12, '0' ) }`;
		suffix += 1;
	} while ( usedIds.has( fallback.toLowerCase() ) );

	return fallback;
};

const definitionDefaults = ( definition ) =>
	isObject( definition?.defaults ) ? deepCopy( definition.defaults ) : {};

/**
 * Create a new fixed-type envelope from a registry definition.
 *
 * @param {string}        type            Registered action type.
 * @param {Object}        definition      Valid registry definition.
 * @param {Array<Object>} existingActions Actions whose IDs must not collide.
 * @return {Object} New action.
 */
export const newAction = ( type, definition, existingActions = [] ) => {
	const usedIds = new Set(
		( Array.isArray( existingActions ) ? existingActions : [] )
			.map( ( action ) =>
				typeof action?.id === 'string'
					? action.id.trim().toLowerCase()
					: ''
			)
			.filter( ( id ) => UUID_PATTERN.test( id ) )
	);

	return {
		id: createUniqueUuid( usedIds ),
		type,
		requirement: '',
		settings: definitionDefaults( definition ),
	};
};

/**
 * Return whether a definition may be appended to the latest action list.
 *
 * This is intentionally pure so both menu projection and the click callback
 * enforce singleton cardinality against their own current list snapshot.
 *
 * @param {string}        type       Registered action type.
 * @param {Object}        definition Registry definition.
 * @param {Array<Object>} actions    Latest action envelopes.
 * @return {boolean} Whether the type can be added.
 */
export const canAddAction = ( type, definition, actions ) =>
	! (
		definition?.singleton === true &&
		( Array.isArray( actions ) ? actions : [] ).some(
			( action ) => action?.type === type
		)
	);

const isEnvelope = ( action ) => {
	if ( ! isObject( action?.settings ) ) {
		return false;
	}

	return Object.keys( action ).every( ( key ) =>
		[ 'id', 'type', 'requirement', 'settings' ].includes( key )
	);
};

const actionSettings = ( action ) => {
	if ( isEnvelope( action ) ) {
		return deepCopy( action.settings );
	}

	return Object.fromEntries(
		Object.entries( action )
			.filter( ( [ key ] ) => ! [ 'id', 'type' ].includes( key ) )
			.map( ( [ key, value ] ) => [ key, deepCopy( value ) ] )
	);
};

const normalizedRequirement = ( action, envelope ) => {
	if ( ! envelope || ! Object.hasOwn( action, 'requirement' ) ) {
		return '';
	}
	const source = action.requirement;
	if (
		typeof source !== 'string' ||
		Array.from( source ).length > 4096 ||
		CONTROL_CHARACTER_PATTERN.test( source ) ||
		UNPAIRED_SURROGATE_PATTERN.test( source )
	) {
		return '=';
	}
	return source;
};

const seedEmail = ( definitions, config ) => {
	const definition = isObject( definitions?.email )
		? definitions.email
		: {
				defaults: {
					to: '',
					subject: '',
					fromName: '',
					replyToField: '',
				},
			};
	const action = newAction( 'email', definition );
	action.settings.to = config?.siteAdminEmail || action.settings.to || '';

	return action;
};

/**
 * Normalize stored or legacy actions to stable editor envelopes.
 *
 * Available types receive current defaults without losing stored settings.
 * Unavailable types retain their settings untouched. Empty/invalid lists expose
 * the same one-Email default as the server and the list is capped at 20.
 *
 * @param {unknown} value       Raw actions meta.
 * @param {Object}  definitions Frozen registry definitions keyed by type.
 * @param {Object}  config      Editor seed values.
 * @return {Array<Object>} Normalized action envelopes.
 */
export const normalizeActions = ( value, definitions = {}, config = {} ) => {
	const source = Array.isArray( value ) ? value : [];
	const normalized = [];
	const usedIds = new Set();
	const usedSingletonTypes = new Set();

	for ( const rawAction of source ) {
		if ( normalized.length >= MAX_ACTIONS ) {
			break;
		}
		if ( ! isObject( rawAction ) ) {
			continue;
		}

		const type =
			typeof rawAction.type === 'string' ? rawAction.type.trim() : '';
		if ( ! TYPE_PATTERN.test( type ) ) {
			continue;
		}

		const envelope = isEnvelope( rawAction );
		const storedSettings = actionSettings( rawAction );
		const definition = isObject( definitions?.[ type ] )
			? definitions[ type ]
			: null;
		if ( definition?.singleton === true ) {
			if ( usedSingletonTypes.has( type ) ) {
				continue;
			}
			usedSingletonTypes.add( type );
		}
		const settings = definition
			? { ...definitionDefaults( definition ), ...storedSettings }
			: storedSettings;
		const storedId =
			typeof rawAction.id === 'string' &&
			UUID_PATTERN.test( rawAction.id.trim() )
				? rawAction.id.trim()
				: '';
		const id =
			storedId && ! usedIds.has( storedId.toLowerCase() )
				? storedId
				: createUniqueUuid( usedIds );
		usedIds.add( id.toLowerCase() );

		const requirement = normalizedRequirement( rawAction, envelope );

		normalized.push( { id, type, requirement, settings } );
	}

	return normalized.length > 0
		? normalized
		: [ seedEmail( definitions, config ) ];
};

/**
 * Deep-copy an action list for an independent embed override.
 *
 * @param {unknown} actions Action list.
 * @return {Array<Object>} Independent copy.
 */
export const deepCopyActions = ( actions ) =>
	Array.isArray( actions ) ? deepCopy( actions ) : [];

/**
 * Patch only one action's settings, retaining its stable ID and immutable type.
 *
 * @param {Array<Object>} list  Action list.
 * @param {number}        index Target index.
 * @param {Object}        patch Settings patch.
 * @return {Array<Object>} Updated list, or the original for invalid input.
 */
export const patchSettingsAt = ( list, index, patch ) => {
	if (
		! Array.isArray( list ) ||
		index < 0 ||
		index >= list.length ||
		! isObject( patch )
	) {
		return list;
	}

	const cleanPatch = Object.fromEntries(
		Object.entries( patch )
			.filter( ( [ key ] ) => ! [ 'id', 'type' ].includes( key ) )
			.map( ( [ key, value ] ) => [ key, deepCopy( value ) ] )
	);

	return list.map( ( action, itemIndex ) =>
		itemIndex === index
			? {
					...action,
					settings: {
						...( isObject( action.settings )
							? action.settings
							: {} ),
						...cleanPatch,
					},
				}
			: action
	);
};

/**
 * Replace one generic requirement without leaking it into provider settings.
 *
 * @param {Array<Object>} list        Action list.
 * @param {number}        index       Target index.
 * @param {unknown}       requirement Authored condition source.
 * @return {Array<Object>} Updated list, or the original for invalid input.
 */
export const patchRequirementAt = ( list, index, requirement ) => {
	if (
		! Array.isArray( list ) ||
		index < 0 ||
		index >= list.length ||
		typeof requirement !== 'string'
	) {
		return list;
	}

	return list.map( ( action, itemIndex ) =>
		itemIndex === index ? { ...action, requirement } : action
	);
};

/**
 * Return form fields plus user-named outputs from actions before `actionIndex`.
 *
 * @param {Array<Object>} fields      Current form field descriptors.
 * @param {Array<Object>} actions     Normalized action envelopes.
 * @param {Object}        definitions Registry definitions keyed by type.
 * @param {number}        actionIndex Current action index.
 * @return {Array<Object>} Ordered picker choices.
 */
export const availableFieldsForAction = (
	fields,
	actions,
	definitions,
	actionIndex
) => {
	const descriptors = ( Array.isArray( fields ) ? fields : [] ).filter(
		( field ) =>
			isObject( field ) &&
			typeof field.key === 'string' &&
			field.key.trim() !== ''
	);
	const choices = [
		...SUBMISSION_DETAIL_CHOICES,
		...formulaChoices(
			descriptors,
			SUBMISSION_DETAIL_CHOICES.map( ( choice ) => choice.key )
		),
	];
	const preceding = Math.max(
		0,
		Math.min(
			Number.isInteger( actionIndex ) ? actionIndex : 0,
			Array.isArray( actions ) ? actions.length : 0
		)
	);

	for ( let index = 0; index < preceding; index += 1 ) {
		const action = actions[ index ];
		const definition = isObject( definitions?.[ action?.type ] )
			? definitions[ action.type ]
			: null;
		if ( ! definition || ! isObject( definition.outputs ) ) {
			continue;
		}

		for ( const [ slot, output ] of Object.entries( definition.outputs ) ) {
			if (
				! isObject( output ) ||
				typeof output.nameSetting !== 'string'
			) {
				continue;
			}
			const rawName = action?.settings?.[ output.nameSetting ];
			const name = typeof rawName === 'string' ? rawName.trim() : '';
			if ( ! name ) {
				continue;
			}

			choices.push( {
				key: name,
				value: name,
				label: name,
				source: 'action',
				actionId: action.id,
				actionType: action.type,
				actionLabel: definition.label || action.type,
				slot,
				outputType: output.type || 'string',
				placeholder: `%${ name }%`,
			} );
		}
	}

	return choices;
};

/**
 * Whether one action control is an approved destination for Password values.
 *
 * This allowlist is intentionally narrower than placeholder support. Password
 * values may enter only an Email's additional body content or an explicitly
 * selected raw Webhook body.
 *
 * @param {Object} action  Normalized action envelope.
 * @param {Object} control Localized control definition.
 * @return {boolean} True when the control may insert Password fields.
 */
export const isSensitiveActionControl = ( action, control ) =>
	control?.sensitivePlaceholders === true &&
	isActionControlVisible( control, action?.settings );

/**
 * Build the Password-only insertion choices for one approved action control.
 *
 * Human labels remain visible, but insertion always uses the stable field key
 * so duplicate or translated labels cannot select the wrong secret.
 *
 * @param {Array<Object>} fields  Current form field descriptors.
 * @param {Object}        action  Normalized action envelope.
 * @param {Object}        control Localized control definition.
 * @return {Array<Object>} Sensitive field insertion choices.
 */
export const sensitiveFieldsForActionControl = ( fields, action, control ) => {
	if ( ! isSensitiveActionControl( action, control ) ) {
		return [];
	}
	const passwords = ( Array.isArray( fields ) ? fields : [] ).filter(
		( field ) =>
			isObject( field ) &&
			field.inputType === 'password' &&
			typeof field.key === 'string' &&
			field.key.trim() !== ''
	);
	return formulaChoices( passwords, [], { includePasswords: true } ).map(
		( choice ) => ( {
			...choice,
			placeholder: `%${ choice.key }%`,
			sensitive: true,
		} )
	);
};

/**
 * Remove one action.
 *
 * @param {Array}  list  Action list.
 * @param {number} index Target index.
 * @return {Array} Updated list.
 */
export const removeAt = ( list, index ) =>
	list.filter( ( ignored, itemIndex ) => itemIndex !== index );

/**
 * Move an action within list bounds.
 *
 * @param {Array}  list Action list.
 * @param {number} from Source index.
 * @param {number} to   Destination index.
 * @return {Array} Updated list or original for an invalid move.
 */
export const moveAction = ( list, from, to ) => {
	if ( to < 0 || to >= list.length || from < 0 || from >= list.length ) {
		return list;
	}
	const next = [ ...list ];
	const [ moved ] = next.splice( from, 1 );
	next.splice( to, 0, moved );

	return next;
};
