import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useMemo } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';

import { EMPTY_EDITOR_BLOCKS } from '../selector-stability';
import { collectFormStructureDiagnostics } from './form-structure-diagnostics';

export const FORM_STRUCTURE_NOTICE = 'pwforms-form-structure';
export const FORM_STRUCTURE_SAVE_LOCK = 'pwforms-form-structure';
export const FORM_POST_TYPE =
	globalThis.pwformsEditorConfig?.formPostType || 'pwforms_form';

const nextFrame = ( callback ) => {
	if ( 'function' === typeof globalThis.requestAnimationFrame ) {
		globalThis.requestAnimationFrame( () => {
			setTimeout( () => {
				globalThis.requestAnimationFrame( callback );
			}, 0 );
		} );
		return;
	}
	setTimeout( callback, 0 );
};

export const focusFormStructureDiagnostic = (
	diagnostic,
	actions,
	documentReference = document,
	schedule = nextFrame
) => {
	actions.selectBlock?.( diagnostic.clientId );
	actions.openListView?.();
	schedule( () => {
		const canvasDocument =
			documentReference?.querySelector?.( 'iframe[name="editor-canvas"]' )
				?.contentDocument || documentReference;
		const target = canvasDocument?.querySelector(
			`[data-block="${ diagnostic.clientId }"]`
		);
		if ( ! target ) {
			return;
		}
		if ( ! target.hasAttribute?.( 'tabindex' ) ) {
			target.setAttribute?.( 'tabindex', '-1' );
		}
		if ( canvasDocument !== documentReference ) {
			canvasDocument?.defaultView?.focus?.();
		}
		target.focus();
	} );
};

export const FormStructureSavingLock = () => {
	const postType = useSelect(
		( select ) => select( 'core/editor' ).getCurrentPostType?.(),
		[]
	);
	const blocks = useSelect(
		( select ) =>
			select( 'core/block-editor' ).getBlocks() || EMPTY_EDITOR_BLOCKS,
		[]
	);
	const diagnostics = useMemo(
		() =>
			FORM_POST_TYPE === postType
				? collectFormStructureDiagnostics( blocks )
				: [],
		[ blocks, postType ]
	);
	const editor = useDispatch( 'core/editor' );
	const notices = useDispatch( 'core/notices' );
	const blockEditor = useDispatch( 'core/block-editor' );

	useEffect( () => {
		const first = diagnostics[ 0 ];
		if ( ! first ) {
			editor.unlockPostSaving?.( FORM_STRUCTURE_SAVE_LOCK );
			editor.unlockPostAutosaving?.( FORM_STRUCTURE_SAVE_LOCK );
			notices.removeNotice?.( FORM_STRUCTURE_NOTICE );
			return undefined;
		}

		editor.lockPostSaving?.( FORM_STRUCTURE_SAVE_LOCK );
		editor.lockPostAutosaving?.( FORM_STRUCTURE_SAVE_LOCK );
		notices.createErrorNotice?.( first.message, {
			id: FORM_STRUCTURE_NOTICE,
			isDismissible: false,
			actions: [
				{
					label: __( 'Fix form structure', 'presswow-forms' ),
					onClick: () =>
						focusFormStructureDiagnostic( first, {
							selectBlock: blockEditor.selectBlock,
							openListView: () =>
								editor.setIsListViewOpened?.( true ),
						} ),
				},
			],
		} );

		return () => {
			editor.unlockPostSaving?.( FORM_STRUCTURE_SAVE_LOCK );
			editor.unlockPostAutosaving?.( FORM_STRUCTURE_SAVE_LOCK );
			notices.removeNotice?.( FORM_STRUCTURE_NOTICE );
		};
	}, [ blockEditor, diagnostics, editor, notices ] );

	return null;
};

registerPlugin( 'pwforms-form-structure-saving-lock', {
	render: FormStructureSavingLock,
} );
