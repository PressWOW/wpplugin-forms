import { speak } from '@wordpress/a11y';
import {
	InspectorControls,
	store as blockEditorStore,
} from '@wordpress/block-editor';
import { createBlock } from '@wordpress/blocks';
import { CheckboxControl, PanelBody, TextControl } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	BUTTON_PANEL_ACTIONS,
	buttonTextForControl,
	normalizeButtonAction,
} from './button-actions';

const sameRefs = ( first, second ) =>
	first === second ||
	( first.length === second.length &&
		first.every( ( block, index ) => block === second[ index ] ) );

const checkboxLabel = ( label, index, duplicate ) =>
	duplicate
		? sprintf(
				/* translators: 1: button action, 2: button number. */
				__( '%1$s button %2$d', 'presswow-forms' ),
				label,
				index + 1
			)
		: sprintf(
				/* translators: %s: button action. */
				__( '%s button', 'presswow-forms' ),
				label
			);

const textLabel = ( index, duplicate ) =>
	duplicate
		? sprintf(
				/* translators: %d: button number. */
				__( 'Label %d', 'presswow-forms' ),
				index + 1
			)
		: __( 'Label', 'presswow-forms' );

export const createButtonsPanelSelector = ( clientId ) => {
	let cachedRawChildren = [];
	let cachedCanInsert;
	let cachedResult;

	return ( select ) => {
		const store = select( blockEditorStore );
		const rawChildren = store.getBlocks( clientId );
		const canInsert = store.canInsertBlockType(
			'pwforms/button',
			clientId
		);
		const nextChildren = rawChildren
			.filter( ( block ) => block.name === 'pwforms/button' )
			.map( ( block ) => ( {
				...block,
				canEdit: store.canEditBlock( block.clientId ),
				canRemove: store.canRemoveBlock( block.clientId ),
			} ) );

		if (
			cachedResult &&
			sameRefs( cachedRawChildren, rawChildren ) &&
			cachedCanInsert === canInsert &&
			nextChildren.length === cachedResult.children.length &&
			nextChildren.every( ( item, index ) => {
				const prev = cachedResult.children[ index ];
				return (
					prev.clientId === item.clientId &&
					prev.attributes === item.attributes &&
					prev.canEdit === item.canEdit &&
					prev.canRemove === item.canRemove
				);
			} )
		) {
			return cachedResult;
		}

		cachedRawChildren = rawChildren;
		cachedCanInsert = canInsert;
		cachedResult = {
			allChildren: rawChildren,
			children: nextChildren,
			canInsert,
		};
		return cachedResult;
	};
};

export default function FormButtonsPanel( { clientId } ) {
	const panelSelector = useMemo(
		() => createButtonsPanelSelector( clientId ),
		[ clientId ]
	);
	const { allChildren, children, canInsert } = useSelect( panelSelector, [
		panelSelector,
	] );
	const { insertBlock, replaceInnerBlocks, updateBlockAttributes } =
		useDispatch( blockEditorStore );
	const [ focusRequest, setFocusRequest ] = useState( null );
	const rowRefs = useRef( new Map() );

	const childrenByAction = useMemo( () => {
		const grouped = new Map();
		for ( const block of children ) {
			const key = normalizeButtonAction( block.attributes.action );
			if ( ! grouped.has( key ) ) {
				grouped.set( key, [] );
			}
			grouped.get( key ).push( block );
		}
		return grouped;
	}, [ children ] );

	useEffect( () => {
		if ( ! focusRequest ) {
			return;
		}
		const matching = childrenByAction.get( focusRequest.action ) || [];
		const target = matching.length
			? matching[ Math.min( focusRequest.index, matching.length - 1 ) ]
			: null;
		const rowKey = target?.clientId || `starter-${ focusRequest.action }`;
		const checkbox = rowRefs.current
			.get( rowKey )
			?.querySelector( 'input[type="checkbox"]' );
		if ( checkbox ) {
			checkbox.focus();
			setFocusRequest( null );
		}
	}, [ childrenByAction, focusRequest ] );

	const toggleButton = ( action, block, index, count ) => {
		setFocusRequest( {
			action: action.value,
			index: block ? index : count,
		} );
		if ( block ) {
			replaceInnerBlocks(
				clientId,
				allChildren.filter(
					( item ) => item.clientId !== block.clientId
				),
				false
			);
		} else {
			insertBlock(
				createBlock( 'pwforms/button', {
					action: action.value,
					text: action.label,
				} ),
				children.length,
				clientId,
				false
			);
		}
		speak(
			block
				? sprintf(
						/* translators: %s: button action. */
						__( '%s button removed.', 'presswow-forms' ),
						action.label
					)
				: sprintf(
						/* translators: %s: button action. */
						__( '%s button added.', 'presswow-forms' ),
						action.label
					),
			'polite'
		);
	};

	const bindRowRef = ( rowKey ) => ( node ) =>
		node
			? rowRefs.current.set( rowKey, node )
			: rowRefs.current.delete( rowKey );

	return (
		<InspectorControls>
			<PanelBody title={ __( 'Buttons', 'presswow-forms' ) }>
				{ BUTTON_PANEL_ACTIONS.map( ( action ) => {
					const matching = childrenByAction.get( action.value ) || [];
					const rows = matching.length ? matching : [ null ];
					const duplicate = matching.length > 1;
					return (
						<fieldset
							className="pwforms-buttons-panel__group"
							key={ action.value }
						>
							<legend className="pwforms-buttons-panel__legend">
								{ action.label }
							</legend>
							{ rows.map( ( block, index ) => {
								const rowKey =
									block?.clientId ||
									`starter-${ action.value }`;
								return (
									<div
										className="pwforms-buttons-panel__row"
										key={ rowKey }
										ref={ bindRowRef( rowKey ) }
									>
										<CheckboxControl
											label={ checkboxLabel(
												action.label,
												index,
												duplicate
											) }
											checked={ Boolean( block ) }
											disabled={
												block
													? ! block.canRemove
													: ! canInsert
											}
											onChange={ () =>
												toggleButton(
													action,
													block,
													index,
													matching.length
												)
											}
										/>
										<TextControl
											label={ textLabel(
												index,
												duplicate
											) }
											value={
												block
													? buttonTextForControl(
															block.attributes
																.text
														)
													: action.label
											}
											disabled={
												! block || ! block.canEdit
											}
											onChange={ ( text ) =>
												block &&
												updateBlockAttributes(
													block.clientId,
													{ text }
												)
											}
										/>
									</div>
								);
							} ) }
						</fieldset>
					);
				} ) }
			</PanelBody>
		</InspectorControls>
	);
}
