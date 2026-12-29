import { useDispatch, useSelect } from '@wordpress/data';
import { useMemo } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';

import { useBlockingErrorNotice, usePostSavingLock } from '../save-lock';
import { EMPTY_EDITOR_BLOCKS } from '../selector-stability';
import { nextAnimationFrame } from '../utils';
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

const afterTwoFrames = ( schedule, fn ) => schedule( () => schedule( fn ) );

export const focusChoiceOptionDiagnostic = (
	diagnostic,
	actions,
	doc = document,
	schedule = nextAnimationFrame
) => {
	actions.selectBlock?.( diagnostic.clientId );
	actions.openGeneralSidebar?.( 'edit-post/block' );
	afterTwoFrames( schedule, () => {
		if ( 'pwforms/dropdown' !== diagnostic.blockName ) {
			const canvas =
				doc?.querySelector?.( 'iframe[name="editor-canvas"]' )
					?.contentDocument || doc;
			(
				canvas?.getElementById?.( diagnostic.controlId ) ||
				doc?.getElementById?.( diagnostic.controlId )
			)?.focus();
			return;
		}
		const openModal = () => {
			const trigger = doc
				.querySelector( DROPDOWN_OPTIONS_PANEL )
				?.querySelector( DROPDOWN_OPTIONS_TRIGGER );
			if ( ! trigger ) {
				return false;
			}
			trigger.click();
			const selector = dropdownOptionControlSelector(
				diagnostic.firstInvalidIndex,
				diagnostic.controlField
			);
			afterTwoFrames( schedule, () =>
				doc.querySelector( selector )?.focus()
			);
			return true;
		};
		if ( ! openModal() ) {
			doc.querySelector( DROPDOWN_OPTIONS_PANEL )
				?.querySelector( DROPDOWN_OPTIONS_PANEL_TOGGLE )
				?.click();
			afterTwoFrames( schedule, openModal );
		}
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
	const blockEditor = useDispatch( 'core/block-editor' );
	const first = diagnostics[ 0 ];
	const message = first
		? sprintf(
				/* translators: 1: field label, 2: option-value error. */
				__( '%1$s: %2$s', 'presswow-forms' ),
				first.fieldLabel,
				first.message
			)
		: '';
	const action = useMemo(
		() =>
			first
				? {
						label: __( 'Fix option values', 'presswow-forms' ),
						onClick: () =>
							focusChoiceOptionDiagnostic( first, {
								selectBlock: blockEditor.selectBlock,
								openGeneralSidebar: editor.openGeneralSidebar,
							} ),
					}
				: null,
		[ blockEditor, editor, first ]
	);

	// Boolean lock stays stable across invalid edits so Gutenberg never sees a transient unlock.
	usePostSavingLock( CHOICE_OPTION_SAVE_LOCK, diagnostics.length > 0 );
	useBlockingErrorNotice( CHOICE_OPTION_NOTICE, message, action );

	return null;
};

registerPlugin( 'pwforms-choice-option-saving-lock', {
	render: ChoiceOptionSavingLock,
} );
