/**
 * Pure authoring helpers for the transactional validation editor.
 *
 * @package
 */

import { __, sprintf } from '@wordpress/i18n';
import { assignFieldKeys, isFieldBlock } from '../settings/field-key';
import { createUuid } from '../../shared/uuid';
import {
	normalizeValidationRules,
	sanitizeValidationPlainText,
	synchronizeRequiredRule,
} from '../../validation/rule-schema';

export const MAX_VALIDATION_RULES = 20;

const isObject = ( value ) =>
	value !== null && typeof value === 'object' && ! Array.isArray( value );

const definitionsFromConfig = () =>
	globalThis.pwformsEditorConfig?.validationRuleDefinitions || {};

const deepClone = ( value ) => {
	try {
		return JSON.parse( JSON.stringify( value ) );
	} catch {
		return [];
	}
};

const persistedRule = ( rule ) => ( {
	id: String( rule?.id || '' ),
	type: String( rule?.type || '' ),
	parameters: isObject( rule?.parameters )
		? deepClone( rule.parameters )
		: {},
	messageMode: rule?.messageMode === 'custom' ? 'custom' : 'default',
	message:
		rule?.messageMode === 'custom'
			? Array.from(
					sanitizeValidationPlainText( String( rule?.message || '' ) )
				)
					.slice( 0, 500 )
					.join( '' )
			: '',
	...( rule?.managedBy === 'register_user'
		? { managedBy: 'register_user' }
		: {} ),
} );

export const isMandatoryValidationRule = (
	rule,
	fieldType,
	definitions = definitionsFromConfig()
) =>
	Array.isArray( definitions?.[ rule?.type ]?.mandatoryFor ) &&
	definitions[ rule.type ].mandatoryFor.includes( fieldType );

export const cloneValidationDraft = (
	field = {},
	definitions = definitionsFromConfig()
) => {
	const source = Array.isArray( field.validationRules )
		? deepClone( field.validationRules )
		: [];
	return normalizeValidationRules(
		{
			...field,
			validationRules: source,
		},
		definitions
	).map( ( rule ) => {
		if ( ! rule.invalid ) {
			return rule;
		}
		const authored = source.find(
			( candidate ) =>
				candidate?.id === rule.id && candidate?.type === rule.type
		);
		const recoveryParameters =
			authored?.draftParameters || authored?.parameters;
		return isObject( recoveryParameters )
			? { ...rule, draftParameters: deepClone( recoveryParameters ) }
			: rule;
	} );
};

const defaultParameters = ( definition ) => {
	const schema = isObject( definition?.parameterSchema )
		? definition.parameterSchema
		: {};
	const properties = isObject( schema.properties ) ? schema.properties : {};
	const parameters = {};
	( definition?.editor?.parameters || [] ).forEach( ( editorParameter ) => {
		const key = editorParameter?.key;
		const property = properties[ key ];
		if ( ! key || ! isObject( property ) ) {
			return;
		}
		if ( Object.hasOwn( property, 'default' ) ) {
			parameters[ key ] = deepClone( property.default );
		} else if ( property.type === 'boolean' ) {
			parameters[ key ] = false;
		} else if ( property.type === 'integer' ) {
			parameters[ key ] = String(
				Number.isInteger( property.minimum ) ? property.minimum : 0
			);
		} else if ( property.type === 'string' && ! schema.discriminator ) {
			parameters[ key ] = '';
		}
	} );
	return parameters;
};

export const addValidationRule = (
	rules,
	type,
	definitions = definitionsFromConfig(),
	idFactory = createUuid
) => {
	const source = Array.isArray( rules ) ? rules : [];
	const definition = definitions?.[ type ];
	if ( ! definition || source.length >= MAX_VALIDATION_RULES ) {
		return source;
	}
	if (
		definition.singleton === true &&
		source.some( ( rule ) => rule?.type === type )
	) {
		return source;
	}
	return [
		...source,
		{
			id: idFactory(),
			type,
			parameters: defaultParameters( definition ),
			messageMode: 'default',
			message: '',
		},
	];
};

export const updateValidationRule = ( rules, id, patch ) =>
	( Array.isArray( rules ) ? rules : [] ).map( ( rule ) =>
		rule?.id === id
			? ( () => {
					const { draftParameters, ...persistable } = rule;
					return {
						...persistable,
						...deepClone( patch ),
						...( patch?.parameters
							? {
									parameters: {
										...( draftParameters ||
											rule.parameters ),
										...patch.parameters,
									},
								}
							: {} ),
					};
				} )()
			: rule
	);

export const moveValidationRule = ( rules, from, to ) => {
	if (
		! Array.isArray( rules ) ||
		! Number.isInteger( from ) ||
		! Number.isInteger( to ) ||
		from < 0 ||
		to < 0 ||
		from >= rules.length ||
		to >= rules.length ||
		from === to
	) {
		return rules;
	}
	const next = [ ...rules ];
	const [ moved ] = next.splice( from, 1 );
	next.splice( to, 0, moved );
	return next;
};

export const removeValidationRule = ( rules, id ) => {
	const source = Array.isArray( rules ) ? rules : [];
	const target = source.find( ( rule ) => rule?.id === id );
	return ! target || target.mandatory
		? source
		: source.filter( ( rule ) => rule?.id !== id );
};

export const commitValidationDraft = (
	rules,
	fieldType = '',
	definitions = definitionsFromConfig()
) => {
	let source = Array.isArray( rules ) ? rules : [];
	if ( fieldType ) {
		source = normalizeValidationRules(
			{ inputType: fieldType, validationRules: rules },
			definitions
		);
	}
	return source.map( ( rule ) => {
		const committed = persistedRule( rule );
		if ( ! committed.message ) {
			committed.messageMode = 'default';
		}
		return committed;
	} );
};

export const synchronizeRequiredWithinLimit = ( rules, enabled, options ) => {
	const source = Array.isArray( rules ) ? rules : [];
	if (
		enabled &&
		! source.some( ( rule ) => rule?.type === 'required' ) &&
		source.length >= MAX_VALIDATION_RULES
	) {
		return source;
	}
	return synchronizeRequiredRule( source, enabled, options );
};

export const getValidationSummary = ( rules ) => {
	const source = Array.isArray( rules ) ? rules : [];
	const mandatory = source.filter( ( rule ) => rule?.mandatory ).length;
	return {
		additional: source.length - mandatory,
		customizedMessages: source.filter(
			( rule ) => rule?.messageMode === 'custom' && rule?.message
		).length,
		mandatory,
		required: source.some( ( rule ) => rule?.type === 'required' ),
		total: source.length,
	};
};

export const getAddableValidationDefinitions = (
	fieldType,
	rules,
	definitions = definitionsFromConfig()
) => {
	const source = Array.isArray( rules ) ? rules : [];
	const groups = { standard: [], fieldSpecific: [], custom: [] };
	if ( source.length >= MAX_VALIDATION_RULES ) {
		return groups;
	}
	Object.values( definitions ).forEach( ( definition ) => {
		if (
			! Array.isArray( definition?.supportedFields ) ||
			! definition.supportedFields.includes( fieldType ) ||
			( definition.singleton === true &&
				source.some( ( rule ) => rule?.type === definition.type ) ) ||
			definition.mandatoryFor?.includes( fieldType )
		) {
			return;
		}
		const group = definition.editor?.group;
		if ( group === 'custom' ) {
			groups.custom.push( definition );
		} else if ( group === 'field-specific' ) {
			groups.fieldSpecific.push( definition );
		} else {
			groups.standard.push( definition );
		}
	} );
	return groups;
};

const plainLabel = ( value ) =>
	String( value || '' )
		.replace( /<[^>]*>/gu, ' ' )
		.replace( /\s+/gu, ' ' )
		.trim();

export const validationFieldIndex = ( blocks ) => {
	const fields = [];
	let pageIndex = 0;
	let explicitPages = 0;
	const walk = ( list, inheritedPage = null ) => {
		( Array.isArray( list ) ? list : [] ).forEach( ( block ) => {
			let activePage = inheritedPage;
			if ( block?.name === 'pwforms/page' ) {
				activePage = explicitPages++;
				pageIndex = activePage;
			}
			if ( isFieldBlock( block?.name ) ) {
				fields.push( {
					clientId: block.clientId || '',
					name: block.name,
					label: block.attributes?.label || '',
					inputType: block.attributes?.inputType || '',
					fieldKey: block.attributes?.fieldKey || '',
					pageIndex: activePage === null ? 0 : activePage,
				} );
			}
			walk( block?.innerBlocks, activePage );
		} );
	};
	walk( blocks );
	const keys = assignFieldKeys( fields );
	return fields.map( ( field, index ) => ( {
		...field,
		key: keys[ index ],
		index,
		pageIndex: explicitPages ? field.pageIndex : pageIndex,
	} ) );
};

export const getEqualsFieldChoices = ( blocks, currentClientId ) => {
	const fields = validationFieldIndex( blocks );
	return getEqualsChoicesFromIndex( fields, currentClientId );
};

export const getEqualsChoicesFromIndex = ( fields, currentClientId ) => {
	const current = fields.find(
		( field ) => field.clientId === currentClientId
	);
	if ( ! current ) {
		return [];
	}
	return fields
		.filter(
			( field ) =>
				field.clientId !== currentClientId &&
				field.pageIndex <= current.pageIndex
		)
		.map( ( field ) => ( {
			...field,
			label: plainLabel( field.label ) || field.key,
			pageLabel: sprintf(
				/* translators: %d: Form page number. */
				__( 'Page %d', 'presswow-forms' ),
				field.pageIndex + 1
			),
		} ) );
};
