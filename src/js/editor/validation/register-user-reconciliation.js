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

const REGISTER_USER_TYPE = 'register_user';
const EMPTY_ACTIONS = Object.freeze( [] );
const RULES = Object.freeze( {
	email: Object.freeze( [
		'required',
		'email_format',
		'wordpress_email_available',
	] ),
	username: Object.freeze( [
		'required',
		'wordpress_username_format',
		'wordpress_username_available',
	] ),
	derivedUsername: Object.freeze( [
		'wordpress_username_format',
		'wordpress_username_available',
	] ),
	password: Object.freeze( [ 'required' ] ),
} );

const settingKey = ( action, key ) => {
	const value = action?.settings?.[ key ];
	return typeof value === 'string' ? value.trim() : '';
};

/**
 * Map all Register User mappings to the singleton rule types they require.
 *
 * @param {unknown} actions Action envelopes from form meta or an embed override.
 * @return {Map<string, Set<string>>} Required rule types by field key.
 */
export const registerUserRuleRequirements = ( actions ) => {
	const requirements = new Map();
	const requireRules = ( fieldKey, ruleTypes ) => {
		if ( ! fieldKey ) {
			return;
		}
		const required = requirements.get( fieldKey ) || new Set();
		ruleTypes.forEach( ( type ) => required.add( type ) );
		requirements.set( fieldKey, required );
	};

	( Array.isArray( actions ) ? actions : [] ).forEach( ( action ) => {
		if (
			action?.type !== REGISTER_USER_TYPE ||
			String( action?.requirement || '' ).trim()
		) {
			return;
		}

		const email = settingKey( action, 'emailField' );
		const username = settingKey( action, 'usernameField' );
		requireRules( email, RULES.email );
		requireRules( email, username ? [] : RULES.derivedUsername );
		requireRules( username, RULES.username );
		requireRules( settingKey( action, 'passwordField' ), RULES.password );
	} );

	return requirements;
};

const newRule = ( type, idFactory, field ) => ( {
	id:
		type === 'email_format' && field?.inputType === 'email'
			? mandatoryId( type )
			: idFactory(),
	type,
	parameters: {},
	messageMode: 'default',
	message: '',
	managedBy: REGISTER_USER_TYPE,
} );

/**
 * Ensure mapped fields contain each required singleton rule exactly once.
 *
 * Existing rules win, so their stable IDs, parameters, ordering, and custom
 * messages survive. Unrelated fields and rules are returned by reference.
 *
 * @param {unknown}                         actions   Action envelopes.
 * @param {unknown}                         fields    Fields with key, clientId, and validationRules.
 * @param {(...args: unknown[]) => unknown} idFactory UUID factory for missing rules.
 * @return {Array<{clientId: string, validationRules: Array<Object>}>} Patches.
 */
export const reconcileRegisterUserFieldRules = (
	actions,
	fields,
	idFactory = createUuid
) => {
	const requirements = registerUserRuleRequirements( actions );
	const patches = [];

	( Array.isArray( fields ) ? fields : [] ).forEach( ( field ) => {
		const required = requirements.get( field?.key ) || new Set();
		if ( ! field?.clientId ) {
			return;
		}

		const source = Array.isArray( field.validationRules )
			? field.validationRules
			: [];
		if (
			! required.size &&
			! source.some( ( rule ) => rule?.managedBy === REGISTER_USER_TYPE )
		) {
			return;
		}
		const seenRequired = new Set();
		const next = source.filter( ( rule ) => {
			if (
				rule?.managedBy === REGISTER_USER_TYPE &&
				! required.has( rule?.type )
			) {
				return false;
			}
			if ( ! required.has( rule?.type ) ) {
				return true;
			}
			if ( seenRequired.has( rule.type ) ) {
				return false;
			}
			seenRequired.add( rule.type );
			return true;
		} );
		required.forEach( ( type ) => {
			if ( ! seenRequired.has( type ) ) {
				next.push( newRule( type, idFactory, field ) );
			}
		} );

		if ( JSON.stringify( next ) !== JSON.stringify( source ) ) {
			patches.push( { clientId: field.clientId, validationRules: next } );
		}
	} );

	return patches;
};

/**
 * Flatten blocks into reconciliation descriptors with collision-safe keys.
 *
 * @param {Array<Object>} blocks Editor block tree.
 * @return {Array<Object>} Ordered field descriptors.
 */
export const reconciliationFields = ( blocks ) => {
	const fields = [];
	const walk = ( list ) =>
		( Array.isArray( list ) ? list : [] ).forEach( ( block ) => {
			if ( isFieldBlock( block?.name ) ) {
				fields.push( {
					clientId: block.clientId || '',
					label: block.attributes?.label || '',
					fieldKey: block.attributes?.fieldKey || '',
					inputType: block.attributes?.inputType || '',
					validationRules: block.attributes?.validationRules || [],
				} );
			}
			walk( block?.innerBlocks );
		} );
	walk( blocks );
	const keys = assignFieldKeys( fields );
	return fields.map( ( field, index ) => ( {
		...field,
		key: keys[ index ],
	} ) );
};

/**
 * Return enabled embed override actions anywhere in a block tree.
 *
 * @param {Array<Object>} blocks Editor block tree.
 * @return {Array<Object>} Enabled override action envelopes.
 */
export const embedOverrideActions = ( blocks ) => {
	const actions = [];
	const walk = ( list ) =>
		( Array.isArray( list ) ? list : [] ).forEach( ( block ) => {
			if (
				block?.name === 'pwforms/form' &&
				block.attributes?.overrideActions &&
				Array.isArray( block.attributes?.actions )
			) {
				actions.push( ...block.attributes.actions );
			}
			walk( block?.innerBlocks );
		} );
	walk( blocks );
	return actions;
};

/** Keep mapped rules restored without depending on the settings modal being open. */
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
		const activeActions = [
			...( Array.isArray( actions ) ? actions : [] ),
			...embedOverrideActions( blocks ),
		];
		const patches = reconcileRegisterUserFieldRules(
			activeActions,
			reconciliationFields( blocks )
		);
		patches.forEach( ( patch ) =>
			updateBlockAttributes( patch.clientId, {
				validationRules: patch.validationRules,
			} )
		);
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
