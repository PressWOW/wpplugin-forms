/**
 * Persist action-reference repairs and prevent invalid form saves.
 *
 * @package
 */

import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useMemo } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';

import { orderedFieldDescriptors } from '../formulas/field-formulas';
import { useBlockingErrorNotice, usePostSavingLock } from '../save-lock';
import { EMPTY_EDITOR_BLOCKS } from '../selector-stability';
import { reconcileActionFieldReferences } from './action-field-reference-integrity';
import { normalizeActions } from './actions-model';

const EMPTY_META = Object.freeze( {} );
const EMPTY_RESULT = Object.freeze( {
	actions: [],
	diagnostics: [],
	repairs: [],
} );

export const ACTION_REFERENCE_NOTICE = 'pwforms-action-field-references';
export const ACTION_REFERENCE_SAVE_LOCK = 'pwforms-action-field-references';

const config = globalThis.pwformsEditorConfig || {
	formPostType: 'pwforms_form',
	metaKeys: { actions: '_pwforms_actions' },
	actionTypes: {},
};

const openActionSettings = ( doc = document ) => {
	doc.querySelector( '.pwforms-settings-panel__toggle' )?.click();
	globalThis.setTimeout( () => {
		Array.from( doc.querySelectorAll( '[role="tab"]' ) )
			.find( ( item ) => item.textContent?.trim() === 'Actions' )
			?.click();
		globalThis.setTimeout(
			() => doc.querySelector( '.pwforms-actions__card' )?.focus(),
			0
		);
	}, 0 );
};

export const ActionReferencePersistence = () => {
	const { postType, meta, blocks } = useSelect( ( select ) => {
		const ed = select( 'core/editor' );
		return {
			postType: ed?.getCurrentPostType?.() || '',
			meta: ed?.getEditedPostAttribute?.( 'meta' ) || EMPTY_META,
			blocks:
				select( 'core/block-editor' )?.getBlocks?.() ||
				EMPTY_EDITOR_BLOCKS,
		};
	}, [] );
	const editor = useDispatch( 'core/editor' );
	const isFormPost = postType === config.formPostType;
	const actionKey = config.metaKeys?.actions || '_pwforms_actions';
	const storedActions = meta[ actionKey ];

	const result = useMemo( () => {
		if ( ! isFormPost ) {
			return EMPTY_RESULT;
		}
		return reconcileActionFieldReferences(
			normalizeActions(
				Array.isArray( storedActions ) ? storedActions : [],
				config.actionTypes
			),
			config.actionTypes,
			orderedFieldDescriptors( blocks )
		);
	}, [ blocks, isFormPost, storedActions ] );

	useEffect( () => {
		if ( isFormPost && result.repairs.length > 0 ) {
			editor.editPost?.(
				{ meta: { ...meta, [ actionKey ]: result.actions } },
				{ undoIgnore: true }
			);
		}
	}, [ actionKey, editor, isFormPost, meta, result ] );

	const first = result.diagnostics[ 0 ];
	const message = first
		? sprintf(
				/* translators: %s: field or output reference. */
				__(
					'This form has an invalid action reference: %s. Update the action settings before saving.',
					'presswow-forms'
				),
				first.reference || first.controlKey
			)
		: '';
	const action = useMemo(
		() => ( {
			label: __( 'Fix action settings', 'presswow-forms' ),
			onClick: () => openActionSettings(),
		} ),
		[]
	);

	usePostSavingLock( ACTION_REFERENCE_SAVE_LOCK, Boolean( first ), {
		enabled: isFormPost,
	} );
	useBlockingErrorNotice( ACTION_REFERENCE_NOTICE, message, action, {
		enabled: isFormPost,
	} );

	return null;
};

registerPlugin( 'pwforms-action-reference-persistence', {
	render: ActionReferencePersistence,
} );

export { openActionSettings };
