/**
 * Pure authoring helpers for the transactional validation editor.
 *
 * @package
 */

import { __, sprintf } from '@wordpress/i18n';
import { assignFieldKeys, isFieldBlock } from '../settings/field-key';
import { deepCopy, isObject, moveItem, walkBlocks } from '../utils';
import { createUuid } from '../../shared/uuid';
import { limitValidationPlainText } from '../../validation/plain-text';
import {
	normalizeValidationRules,
	synchronizeRequiredRule,
} from '../../validation/rule-schema';

export const MAX_VALIDATION_RULES = 20;

const asList = ( value ) => ( Array.isArray( value ) ? value : [] );

export const ruleDefs = () =>
	globalThis.pwformsEditorConfig?.validationRuleDefinitions || {};

export const draftRule = ( rule ) =>
	rule?.draftParameters
		? { ...rule, parameters: rule.draftParameters }
		: rule;

export const hasRuleError = ( err ) =>
	Boolean(
		err?.general ||
		err?.message ||
		Object.keys( err?.parameters || {} ).length
	);

export const activeParam = ( param, params, def ) => {
	const d = def?.parameterSchema?.discriminator;
	return (
		! d ||
		param.key === d.property ||
		Boolean(
			d.mapping?.[ params?.[ d.property ] ]?.properties?.[ param.key ]
		)
	);
};

const persistedRule = ( rule ) => {
	const message =
		rule?.messageMode === 'custom'
			? limitValidationPlainText( String( rule?.message || '' ) )
			: '';
	return {
		id: String( rule?.id || '' ),
		type: String( rule?.type || '' ),
		parameters: isObject( rule?.parameters )
			? deepCopy( rule.parameters )
			: {},
		messageMode: message ? 'custom' : 'default',
		message,
		...( rule?.managedBy === 'register_user'
			? { managedBy: 'register_user' }
			: {} ),
	};
};

export const isMandatoryValidationRule = (
	rule,
	fieldType,
	defs = ruleDefs()
) => Boolean( defs?.[ rule?.type ]?.mandatoryFor?.includes( fieldType ) );

export const cloneValidationDraft = ( field = {}, defs = ruleDefs() ) => {
	const src = Array.isArray( field.validationRules )
		? deepCopy( field.validationRules )
		: [];
	let byKey;
	return normalizeValidationRules(
		{ ...field, validationRules: src },
		defs
	).map( ( rule ) => {
		if ( ! rule.invalid ) {
			return rule;
		}
		byKey ||= new Map(
			[ ...src ]
				.reverse()
				.map( ( c ) => [ `${ c?.id }:${ c?.type }`, c ] )
		);
		const hit = byKey.get( `${ rule.id }:${ rule.type }` );
		const rec = hit?.draftParameters || hit?.parameters;
		return isObject( rec )
			? { ...rule, draftParameters: deepCopy( rec ) }
			: rule;
	} );
};

const defaultParams = ( def ) => {
	const schema = isObject( def?.parameterSchema ) ? def.parameterSchema : {};
	const props = isObject( schema.properties ) ? schema.properties : {};
	const out = {};
	for ( const { key } of def?.editor?.parameters || [] ) {
		const p = props[ key ];
		if ( ! key || ! isObject( p ) ) {
			continue;
		}
		if ( Object.hasOwn( p, 'default' ) ) {
			out[ key ] = deepCopy( p.default );
		} else if ( p.type === 'boolean' ) {
			out[ key ] = false;
		} else if ( p.type === 'integer' ) {
			out[ key ] = String(
				Number.isInteger( p.minimum ) ? p.minimum : 0
			);
		} else if ( p.type === 'string' && ! schema.discriminator ) {
			out[ key ] = '';
		}
	}
	return out;
};

export const addValidationRule = (
	rules,
	type,
	defs = ruleDefs(),
	idFactory = createUuid
) => {
	const src = asList( rules );
	const def = defs?.[ type ];
	if (
		! def ||
		src.length >= MAX_VALIDATION_RULES ||
		( def.singleton === true && src.some( ( r ) => r?.type === type ) )
	) {
		return src;
	}
	return [
		...src,
		{
			id: idFactory(),
			type,
			parameters: defaultParams( def ),
			messageMode: 'default',
			message: '',
		},
	];
};

export const updateValidationRule = ( rules, id, patch ) =>
	asList( rules ).map( ( r ) => {
		if ( r?.id !== id ) {
			return r;
		}
		const { draftParameters, ...rest } = r;
		const next = { ...rest, ...deepCopy( patch ) };
		if ( patch?.parameters ) {
			next.parameters = {
				...( draftParameters || r.parameters ),
				...patch.parameters,
			};
		}
		return next;
	} );

export const moveValidationRule = moveItem;

export const removeValidationRule = ( rules, id ) => {
	const src = asList( rules );
	const target = src.find( ( r ) => r?.id === id );
	return ! target || target.mandatory
		? src
		: src.filter( ( r ) => r?.id !== id );
};

export const commitValidationDraft = (
	rules,
	fieldType = '',
	defs = ruleDefs()
) => {
	const list = asList( rules );
	const src = fieldType
		? normalizeValidationRules(
				{ inputType: fieldType, validationRules: list },
				defs
			)
		: list;
	return src.map( persistedRule );
};

export const synchronizeRequiredWithinLimit = ( rules, enabled, options ) => {
	const src = asList( rules );
	if (
		enabled &&
		src.length >= MAX_VALIDATION_RULES &&
		! src.some( ( r ) => r?.type === 'required' )
	) {
		return src;
	}
	return synchronizeRequiredRule( src, enabled, options );
};

export const getValidationSummary = ( rules ) => {
	const src = asList( rules );
	let mandatory = 0;
	let customizedMessages = 0;
	let required = false;
	for ( const r of src ) {
		mandatory += Number( Boolean( r?.mandatory ) );
		customizedMessages += Number(
			Boolean( r?.messageMode === 'custom' && r?.message )
		);
		required ||= r?.type === 'required';
	}
	return {
		additional: src.length - mandatory,
		customizedMessages,
		mandatory,
		required,
		total: src.length,
	};
};

export const getAddableValidationDefinitions = (
	fieldType,
	rules,
	defs = ruleDefs()
) => {
	const src = asList( rules );
	const groups = { standard: [], fieldSpecific: [], custom: [] };
	if ( src.length >= MAX_VALIDATION_RULES ) {
		return groups;
	}
	const used = new Set( src.map( ( r ) => r?.type ) );
	const byGroup = {
		custom: groups.custom,
		'field-specific': groups.fieldSpecific,
	};
	for ( const def of Object.values( defs ) ) {
		if (
			! def?.supportedFields?.includes( fieldType ) ||
			( def.singleton === true && used.has( def.type ) ) ||
			def.mandatoryFor?.includes( fieldType )
		) {
			continue;
		}
		( byGroup[ def.editor?.group ] || groups.standard ).push( def );
	}
	return groups;
};

const plainLabel = ( value ) =>
	String( value || '' )
		.replace( /<[^>]*>/gu, ' ' )
		.replace( /\s+/gu, ' ' )
		.trim();

export const collectValidationFields = ( blocks ) => {
	const fields = [];
	const fieldBlocks = [];
	let explicitPages = 0;
	const walk = ( list, page = 0 ) =>
		walkBlocks( list, ( b ) => {
			if ( b.name === 'pwforms/page' ) {
				walk( b.innerBlocks, explicitPages++ );
				return false;
			}
			if ( isFieldBlock( b.name ) ) {
				fieldBlocks.push( b );
				fields.push( {
					clientId: b.clientId || '',
					name: b.name,
					label: b.attributes?.label || '',
					inputType: b.attributes?.inputType || '',
					fieldKey: b.attributes?.fieldKey || '',
					pageIndex: page,
				} );
			}
		} );
	walk( blocks );
	const keys = assignFieldKeys( fields );
	return {
		fieldBlocks,
		descriptors: fields.map( ( f, index ) => ( {
			...f,
			key: keys[ index ],
			index,
		} ) ),
	};
};

export const validationFieldIndex = ( blocks ) =>
	collectValidationFields( blocks ).descriptors;

export const getEqualsChoicesFromIndex = ( fields, currentClientId ) => {
	const current = fields.find( ( f ) => f.clientId === currentClientId );
	if ( ! current ) {
		return [];
	}
	return fields.reduce( ( out, f ) => {
		if (
			f.clientId !== currentClientId &&
			f.pageIndex <= current.pageIndex
		) {
			out.push( {
				...f,
				label: plainLabel( f.label ) || f.key,
				pageLabel: sprintf(
					/* translators: %d: Form page number. */
					__( 'Page %d', 'presswow-forms' ),
					f.pageIndex + 1
				),
			} );
		}
		return out;
	}, [] );
};

export const getEqualsFieldChoices = ( blocks, currentClientId ) =>
	getEqualsChoicesFromIndex(
		validationFieldIndex( blocks ),
		currentClientId
	);
