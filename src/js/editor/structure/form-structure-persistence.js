import { useDispatch, useSelect } from '@wordpress/data';
import { useMemo } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';
import { useBlockingErrorNotice, usePostSavingLock } from '../save-lock';
import { EMPTY_EDITOR_BLOCKS } from '../selector-stability';
import { nextAnimationFrame } from '../utils';
import { collectFormStructureDiagnostics } from './form-structure-diagnostics';

export const FORM_STRUCTURE_NOTICE = 'pwforms-form-structure';
export const FORM_STRUCTURE_SAVE_LOCK = 'pwforms-form-structure';
export const FORM_POST_TYPE =
	globalThis.pwformsEditorConfig?.formPostType || 'pwforms_form';

const nextFrame = ( callback ) =>
	nextAnimationFrame( () =>
		setTimeout( () => nextAnimationFrame( callback ), 0 )
	);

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
	const first = useMemo(
		() =>
			FORM_POST_TYPE === postType
				? collectFormStructureDiagnostics( blocks )[ 0 ]
				: null,
		[ blocks, postType ]
	);
	const editor = useDispatch( 'core/editor' );
	const blockEditor = useDispatch( 'core/block-editor' );
	const action = useMemo(
		() =>
			first
				? {
						label: __( 'Fix form structure', 'presswow-forms' ),
						onClick: () =>
							focusFormStructureDiagnostic( first, {
								selectBlock: blockEditor.selectBlock,
								openListView: () =>
									editor.setIsListViewOpened?.( true ),
							} ),
					}
				: null,
		[ blockEditor, editor, first ]
	);

	usePostSavingLock( FORM_STRUCTURE_SAVE_LOCK, Boolean( first ) );
	useBlockingErrorNotice(
		FORM_STRUCTURE_NOTICE,
		first?.message || '',
		action
	);

	return null;
};

registerPlugin( 'pwforms-form-structure-saving-lock', {
	render: FormStructureSavingLock,
} );
