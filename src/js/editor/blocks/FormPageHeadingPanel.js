import { speak } from '@wordpress/a11y';
import {
	InspectorControls,
	store as blockEditorStore,
} from '@wordpress/block-editor';
import { createBlock } from '@wordpress/blocks';
import { CheckboxControl, PanelBody, TextControl } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export const getManagedPageHeading = ( children ) => {
	const first = children[ 0 ];

	return first?.name === 'core/heading' && first.attributes.level === 2
		? first
		: null;
};

export const headingTextForControl = ( value ) =>
	String( value ?? '' )
		.replace( /<[^>]*>/g, ' ' )
		.replace( /\s+/g, ' ' )
		.trim();

export const selectPageHeadingPanelState = ( select, clientId ) => {
	const store = select( blockEditorStore );
	const heading = getManagedPageHeading( store.getBlocks( clientId ) );

	return {
		heading,
		canEdit: heading ? store.canEditBlock( heading.clientId ) : false,
		canRemove: heading ? store.canRemoveBlock( heading.clientId ) : false,
		canInsert: store.canInsertBlockType( 'core/heading', clientId ),
	};
};

export default function FormPageHeadingPanel( { clientId } ) {
	const { heading, canEdit, canRemove, canInsert } = useSelect(
		( select ) => selectPageHeadingPanelState( select, clientId ),
		[ clientId ]
	);
	const { insertBlock, removeBlock, updateBlockAttributes } =
		useDispatch( blockEditorStore );
	const [ restoreFocus, setRestoreFocus ] = useState( false );
	const controlsRef = useRef( null );

	useEffect( () => {
		if ( ! restoreFocus ) {
			return;
		}

		const checkbox = controlsRef.current?.querySelector(
			'input[type="checkbox"]'
		);
		if ( checkbox ) {
			checkbox.focus();
			setRestoreFocus( false );
		}
	}, [ heading, restoreFocus ] );

	const addHeading = () => {
		setRestoreFocus( true );
		insertBlock(
			createBlock( 'core/heading', {
				level: 2,
				placeholder: __( 'Form Page Title', 'presswow-forms' ),
			} ),
			0,
			clientId,
			false
		);
		speak( __( 'Heading added.', 'presswow-forms' ), 'polite' );
	};

	const removeHeading = () => {
		setRestoreFocus( true );
		removeBlock( heading.clientId, false );
		speak( __( 'Heading removed.', 'presswow-forms' ), 'polite' );
	};

	return (
		<InspectorControls>
			<PanelBody title={ __( 'Heading', 'presswow-forms' ) }>
				<div
					className="pwforms-page-heading-panel__controls"
					ref={ controlsRef }
				>
					<CheckboxControl
						label={ __( 'Heading', 'presswow-forms' ) }
						checked={ Boolean( heading ) }
						disabled={ heading ? ! canRemove : ! canInsert }
						onChange={ () => {
							if ( heading ) {
								removeHeading();
								return;
							}

							addHeading();
						} }
					/>
					<TextControl
						label={ __( 'Text', 'presswow-forms' ) }
						value={
							heading
								? headingTextForControl(
										heading.attributes.content
									)
								: ''
						}
						disabled={ ! heading || ! canEdit }
						onChange={ ( content ) => {
							if ( heading ) {
								updateBlockAttributes( heading.clientId, {
									content,
								} );
							}
						} }
					/>
				</div>
			</PanelBody>
		</InspectorControls>
	);
}
