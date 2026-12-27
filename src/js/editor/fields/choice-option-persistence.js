import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useMemo } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';

import { EMPTY_EDITOR_BLOCKS } from '../selector-stability';
import { collectChoiceOptionDiagnostics } from './choice-option-diagnostics';

export const CHOICE_OPTION_NOTICE = 'pwforms-choice-option-values';
export const CHOICE_OPTION_SAVE_LOCK = 'pwforms-choice-option-values';
export const DROPDOWN_OPTIONS_PANEL = '.pwforms-dropdown-options-panel';
export const DROPDOWN_OPTIONS_PANEL_TOGGLE = '.components-panel__body-toggle';
export const DROPDOWN_OPTIONS_TRIGGER = '.pwforms-dropdown-options__open';

export const dropdownOptionControlSelector = ( index, field = 'value' ) =>
	`.pwforms-dropdown-options-modal__row[data-pwforms-option-index="${ index }"] .pwforms-dropdown-options-modal__${
		'label' === field ? 'label' : 'value'
	} input`;

export const dropdownOptionValueSelector = ( index ) =>
	dropdownOptionControlSelector( index );

const focusDropdownOptionDiagnostic = (
	diagnostic,
	documentReference,
	schedule
) => {
	const focusValue = () =>
		schedule( () =>
			schedule( () =>
				documentReference
					.querySelector(
						dropdownOptionControlSelector(
							diagnostic.firstInvalidIndex,
							diagnostic.controlField
						)
					)
					?.focus()
			)
		);
	const openModal = () => {
		const panel = documentReference.querySelector( DROPDOWN_OPTIONS_PANEL );
		const trigger = panel?.querySelector( DROPDOWN_OPTIONS_TRIGGER );
		if ( ! trigger ) {
			return false;
		}
		trigger.click();
		focusValue();
		return true;
	};

	if ( openModal() ) {
		return;
	}

	const panel = documentReference.querySelector( DROPDOWN_OPTIONS_PANEL );
	panel?.querySelector( DROPDOWN_OPTIONS_PANEL_TOGGLE )?.click();
	schedule( () => schedule( openModal ) );
};

const nextFrame = ( callback ) => {
	if ( 'function' === typeof globalThis.requestAnimationFrame ) {
		globalThis.requestAnimationFrame( callback );
		return;
	}
	setTimeout( callback, 0 );
};

export const focusChoiceOptionDiagnostic = (
	diagnostic,
	actions,
	documentReference = document,
	schedule = nextFrame
) => {
	actions.selectBlock?.( diagnostic.clientId );
	actions.openGeneralSidebar?.( 'edit-post/block' );
	schedule( () => {
		schedule( () => {
			if ( 'pwforms/dropdown' !== diagnostic.blockName ) {
				const canvasDocument =
					documentReference?.querySelector?.(
						'iframe[name="editor-canvas"]'
					)?.contentDocument || documentReference;
				(
					canvasDocument?.getElementById?.( diagnostic.controlId ) ||
					documentReference?.getElementById?.( diagnostic.controlId )
				)?.focus();
				return;
			}

			focusDropdownOptionDiagnostic(
				diagnostic,
				documentReference,
				schedule
			);
		} );
	} );
};

export const ChoiceOptionSavingLock = () => {
	const { blocks, postType } = useSelect(
		( select ) => ( {
			blocks:
				select( 'core/block-editor' ).getBlocks() ||
				EMPTY_EDITOR_BLOCKS,
			postType: select( 'core/editor' ).getCurrentPostType?.(),
		} ),
		[]
	);
	const diagnostics = useMemo(
		() =>
			postType === 'pwforms_form'
				? collectChoiceOptionDiagnostics( blocks )
				: [],
		[ blocks, postType ]
	);
	const editor = useDispatch( 'core/editor' );
	const notices = useDispatch( 'core/notices' );
	const blockEditor = useDispatch( 'core/block-editor' );
	const editPost = useDispatch( 'core/edit-post' );

	const invalid = diagnostics.length > 0;

	// Keep one stable lock for the complete invalid interval. Diagnostic objects
	// change while an author edits a row; coupling the lock cleanup to those
	// objects creates a transient unlock between renders that Gutenberg can
	// observe as a publishable document.
	useEffect( () => {
		if ( ! invalid ) {
			editor.unlockPostSaving?.( CHOICE_OPTION_SAVE_LOCK );
			editor.unlockPostAutosaving?.( CHOICE_OPTION_SAVE_LOCK );
			return undefined;
		}

		editor.lockPostSaving?.( CHOICE_OPTION_SAVE_LOCK );
		editor.lockPostAutosaving?.( CHOICE_OPTION_SAVE_LOCK );

		return () => {
			editor.unlockPostSaving?.( CHOICE_OPTION_SAVE_LOCK );
			editor.unlockPostAutosaving?.( CHOICE_OPTION_SAVE_LOCK );
		};
	}, [ editor, invalid ] );

	useEffect( () => {
		const first = diagnostics[ 0 ];
		if ( ! first ) {
			notices.removeNotice?.( CHOICE_OPTION_NOTICE );
			return undefined;
		}

		notices.createErrorNotice?.(
			sprintf(
				/* translators: 1: field label, 2: option-value error. */
				__( '%1$s: %2$s', 'presswow-forms' ),
				first.fieldLabel,
				first.message
			),
			{
				id: CHOICE_OPTION_NOTICE,
				isDismissible: false,
				actions: [
					{
						label: __( 'Fix option values', 'presswow-forms' ),
						onClick: () =>
							focusChoiceOptionDiagnostic( first, {
								selectBlock: blockEditor.selectBlock,
								openGeneralSidebar: editPost.openGeneralSidebar,
							} ),
					},
				],
			}
		);

		return () => {
			notices.removeNotice?.( CHOICE_OPTION_NOTICE );
		};
	}, [ blockEditor, diagnostics, editPost, notices ] );

	return null;
};

registerPlugin( 'pwforms-choice-option-saving-lock', {
	render: ChoiceOptionSavingLock,
} );
