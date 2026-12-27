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
import { EMPTY_EDITOR_BLOCKS } from '../selector-stability';
import { reconcileActionFieldReferences } from './action-field-reference-integrity';
import { normalizeActions } from './actions-model';

const EMPTY_META = Object.freeze( {} );

export const ACTION_REFERENCE_NOTICE = 'pwforms-action-field-references';
export const ACTION_REFERENCE_SAVE_LOCK = 'pwforms-action-field-references';

const config = globalThis.pwformsEditorConfig || {
	formPostType: 'pwforms_form',
	metaKeys: { actions: '_pwforms_actions' },
	actionTypes: {},
};

const openActionSettings = ( documentReference = document ) => {
	documentReference
		.querySelector( '.pwforms-settings-panel__toggle' )
		?.click();
	globalThis.setTimeout( () => {
		const actionsTab = Array.from(
			documentReference.querySelectorAll( '[role="tab"]' )
		).find( ( item ) => item.textContent?.trim() === 'Actions' );
		actionsTab?.click();
		globalThis.setTimeout(
			() =>
				documentReference
					.querySelector( '.pwforms-actions__card' )
					?.focus(),
			0
		);
	}, 0 );
};

export const ActionReferencePersistence = () => {
	const { postType, meta, blocks } = useSelect(
		( select ) => ( {
			postType: select( 'core/editor' )?.getCurrentPostType?.() || '',
			meta:
				select( 'core/editor' )?.getEditedPostAttribute?.( 'meta' ) ||
				EMPTY_META,
			blocks:
				select( 'core/block-editor' )?.getBlocks?.() ||
				EMPTY_EDITOR_BLOCKS,
		} ),
		[]
	);
	const editor = useDispatch( 'core/editor' );
	const notices = useDispatch( 'core/notices' );
	const actionKey = config.metaKeys?.actions || '_pwforms_actions';
	const storedActions = meta[ actionKey ];
	const result = useMemo( () => {
		if ( postType !== config.formPostType ) {
			return { actions: [], diagnostics: [], repairs: [] };
		}
		const actions = normalizeActions(
			Array.isArray( storedActions ) ? storedActions : [],
			config.actionTypes,
			config
		);
		return reconcileActionFieldReferences(
			actions,
			config.actionTypes,
			orderedFieldDescriptors( blocks )
		);
	}, [ blocks, postType, storedActions ] );

	useEffect( () => {
		if ( postType !== config.formPostType ) {
			return undefined;
		}
		if ( result.repairs.length > 0 ) {
			editor.editPost?.(
				{ meta: { ...meta, [ actionKey ]: result.actions } },
				{ undoIgnore: true }
			);
		}
		if ( result.diagnostics.length === 0 ) {
			editor.unlockPostSaving?.( ACTION_REFERENCE_SAVE_LOCK );
			editor.unlockPostAutosaving?.( ACTION_REFERENCE_SAVE_LOCK );
			notices.removeNotice?.( ACTION_REFERENCE_NOTICE );
			return undefined;
		}

		editor.lockPostSaving?.( ACTION_REFERENCE_SAVE_LOCK );
		editor.lockPostAutosaving?.( ACTION_REFERENCE_SAVE_LOCK );
		notices.createErrorNotice?.(
			sprintf(
				/* translators: %s: field or output reference. */
				__(
					'This form has an invalid action reference: %s. Update the action settings before saving.',
					'presswow-forms'
				),
				result.diagnostics[ 0 ].reference ||
					result.diagnostics[ 0 ].controlKey
			),
			{
				id: ACTION_REFERENCE_NOTICE,
				isDismissible: false,
				actions: [
					{
						label: __( 'Fix action settings', 'presswow-forms' ),
						onClick: () => openActionSettings(),
					},
				],
			}
		);

		return () => {
			editor.unlockPostSaving?.( ACTION_REFERENCE_SAVE_LOCK );
			editor.unlockPostAutosaving?.( ACTION_REFERENCE_SAVE_LOCK );
			notices.removeNotice?.( ACTION_REFERENCE_NOTICE );
		};
	}, [ actionKey, editor, meta, notices, postType, result ] );

	return null;
};

registerPlugin( 'pwforms-action-reference-persistence', {
	render: ActionReferencePersistence,
} );

export { openActionSettings };
