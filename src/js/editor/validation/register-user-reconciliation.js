/**
 * Register User action-driven validation rule reconciliation.
 *
 * @package
 */

import { speak } from '@wordpress/a11y';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useMemo } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';

import { createUuid } from '../../shared/uuid';
import { mandatoryId } from '../../validation/rule-schema';
import { assignFieldKeys, isFieldBlock } from '../settings/field-key';
import { createEditorBlocksSelector } from '../selector-stability';
import { areValuesEqual, walkBlocks } from '../utils';

const REGISTER_USER = 'register_user';
const EMPTY_ACTIONS = Object.freeze( [] );
const USER_RULES = [
	'wordpress_username_format',
	'wordpress_username_available',
];
const EMAIL_RULES = [ 'required', 'email_format', 'wordpress_email_available' ];

const settingKey = ( action, key ) =>
	typeof action?.settings?.[ key ] === 'string'
		? action.settings[ key ].trim()
		: '';

export const registerUserRuleRequirements = ( actions ) => {
	const reqs = new Map();
	const add = ( key, types ) => {
		if ( ! key ) {
			return;
		}
		const set = reqs.get( key ) || new Set();
		types.forEach( ( t ) => set.add( t ) );
		reqs.set( key, set );
	};

	for ( const action of Array.isArray( actions ) ? actions : [] ) {
		if (
			action?.type !== REGISTER_USER ||
			String( action?.requirement || '' ).trim()
		) {
			continue;
		}
		const email = settingKey( action, 'emailField' );
		const user = settingKey( action, 'usernameField' );
		add( email, user ? EMAIL_RULES : [ ...EMAIL_RULES, ...USER_RULES ] );
		add( user, [ 'required', ...USER_RULES ] );
		add( settingKey( action, 'passwordField' ), [ 'required' ] );
	}
	return reqs;
};

export const reconcileRegisterUserFieldRules = (
	actions,
	fields,
	idFactory = createUuid
) => {
	const reqs = registerUserRuleRequirements( actions );
	const patches = [];

	for ( const field of Array.isArray( fields ) ? fields : [] ) {
		if ( ! field?.clientId ) {
			continue;
		}
		const req = reqs.get( field.key );
		const src = Array.isArray( field.validationRules )
			? field.validationRules
			: [];
		if (
			! req?.size &&
			! src.some( ( r ) => r?.managedBy === REGISTER_USER )
		) {
			continue;
		}
		const seen = new Set();
		const next = src.filter( ( r ) => {
			if ( ! req?.has( r?.type ) ) {
				return r?.managedBy !== REGISTER_USER;
			}
			if ( seen.has( r.type ) ) {
				return false;
			}
			seen.add( r.type );
			return true;
		} );
		for ( const type of req || [] ) {
			if ( ! seen.has( type ) ) {
				next.push( {
					id:
						type === 'email_format' && field.inputType === 'email'
							? mandatoryId( type )
							: idFactory(),
					type,
					parameters: {},
					messageMode: 'default',
					message: '',
					managedBy: REGISTER_USER,
				} );
			}
		}
		if ( ! areValuesEqual( next, src ) ) {
			patches.push( { clientId: field.clientId, validationRules: next } );
		}
	}

	return patches;
};

const collectBlockData = ( blocks ) => {
	const fields = [];
	const overrideActions = [];
	walkBlocks( blocks, ( b ) => {
		if ( isFieldBlock( b.name ) ) {
			fields.push( {
				clientId: b.clientId || '',
				label: b.attributes?.label || '',
				fieldKey: b.attributes?.fieldKey || '',
				inputType: b.attributes?.inputType || '',
				validationRules: b.attributes?.validationRules || [],
			} );
		} else if (
			b.name === 'pwforms/form' &&
			b.attributes?.overrideActions &&
			Array.isArray( b.attributes?.actions )
		) {
			overrideActions.push( ...b.attributes.actions );
		}
	} );
	const keys = fields.length ? assignFieldKeys( fields ) : [];
	return {
		fields: fields.map( ( f, i ) => ( { ...f, key: keys[ i ] } ) ),
		overrideActions,
	};
};

export const reconciliationFields = ( blocks ) =>
	collectBlockData( blocks ).fields;

export const embedOverrideActions = ( blocks ) =>
	collectBlockData( blocks ).overrideActions;

export const RegisterUserRuleReconciliation = () => {
	const blockSelector = useMemo( createEditorBlocksSelector, [] );
	const { postType, actions, blocks } = useSelect(
		( select ) => ( {
			postType: select( 'core/editor' )?.getCurrentPostType?.() || '',
			actions:
				select( 'core/editor' )?.getEditedPostAttribute?.( 'meta' )
					?._pwforms_actions || EMPTY_ACTIONS,
			blocks: blockSelector( select ),
		} ),
		[ blockSelector ]
	);
	const { updateBlockAttributes } = useDispatch( 'core/block-editor' );

	useEffect( () => {
		if ( postType !== 'pwforms_form' ) {
			return;
		}
		const { fields, overrideActions } = collectBlockData( blocks );
		const patches = reconcileRegisterUserFieldRules(
			[
				...( Array.isArray( actions ) ? actions : [] ),
				...overrideActions,
			],
			fields
		);
		for ( const { clientId, validationRules } of patches ) {
			updateBlockAttributes( clientId, { validationRules } );
		}
		if ( patches.length ) {
			speak(
				sprintf(
					/* translators: %d: number of mapped fields updated. */
					__(
						'Registration validation restored on %d mapped field(s).',
						'presswow-forms'
					),
					patches.length
				),
				'polite'
			);
		}
	}, [ actions, blocks, postType, updateBlockAttributes ] );

	return null;
};

registerPlugin( 'pwforms-register-user-rule-reconciliation', {
	render: RegisterUserRuleReconciliation,
} );
