import { speak } from '@wordpress/a11y';
import {
	InspectorControls,
	store as blockEditorStore,
} from '@wordpress/block-editor';
import { createBlock } from '@wordpress/blocks';
import { CheckboxControl, PanelBody, TextControl } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	BUTTON_PANEL_ACTIONS,
	buttonTextForControl,
	normalizeButtonAction,
} from './button-actions';

const haveSameBlockRefs = ( first, second ) =>
	first === second ||
	( first.length === second.length &&
		first.every( ( block, index ) => block === second[ index ] ) );

/**
 * Memoize button panel store state per parent container to satisfy WP 7.2's `useSelect` equality check.
 *
 * @param {string} clientId Parent `pwforms/buttons` client ID.
 * @return {(...args: unknown[]) => unknown} Stable selector function.
 */
export const createButtonsPanelSelector = ( clientId ) => {
	let cachedRawChildren = [];
	let cachedCanInsert;
	let cachedResult;

	return ( select ) => {
		const store = select( blockEditorStore );
		const rawChildren = store.getBlocks( clientId );
		const directChildren = rawChildren.filter(
			( block ) => 'pwforms/button' === block.name
		);
		const canInsert = store.canInsertBlockType(
			'pwforms/button',
			clientId
		);
		const nextChildren = directChildren.map( ( block ) => ( {
			...block,
			canEdit: store.canEditBlock( block.clientId ),
			canRemove: store.canRemoveBlock( block.clientId ),
		} ) );

		if (
			cachedResult &&
			haveSameBlockRefs( cachedRawChildren, rawChildren ) &&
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

	const matchingChildren = useCallback(
		( actionValue ) =>
			children.filter(
				( block ) =>
					normalizeButtonAction( block.attributes.action ) ===
					actionValue
			),
		[ children ]
	);

	useEffect( () => {
		if ( ! focusRequest ) {
			return;
		}

		const matching = matchingChildren( focusRequest.action );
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
	}, [ focusRequest, matchingChildren ] );

	const addButton = ( action ) => {
		setFocusRequest( {
			action: action.value,
			index: matchingChildren( action.value ).length,
		} );
		insertBlock(
			createBlock( 'pwforms/button', {
				action: action.value,
				text: action.label,
			} ),
			children.length,
			clientId,
			false
		);
		speak(
			sprintf(
				/* translators: %s: button action. */
				__( '%s button added.', 'presswow-forms' ),
				action.label
			),
			'polite'
		);
	};

	return (
		<InspectorControls>
			<PanelBody title={ __( 'Buttons', 'presswow-forms' ) }>
				{ BUTTON_PANEL_ACTIONS.map( ( action ) => {
					const matching = matchingChildren( action.value );
					const rows = matching.length ? matching : [ null ];

					return (
						<fieldset
							className="pwforms-buttons-panel__group"
							key={ action.value }
						>
							<legend className="pwforms-buttons-panel__legend">
								{ action.label }
							</legend>
							{ rows.map( ( block, index ) => {
								const duplicate = 1 < matching.length;
								const checkboxLabel = duplicate
									? sprintf(
											/* translators: 1: button action, 2: button number. */
											__(
												'%1$s button %2$d',
												'presswow-forms'
											),
											action.label,
											index + 1
										)
									: sprintf(
											/* translators: %s: button action. */
											__( '%s button', 'presswow-forms' ),
											action.label
										);
								const textLabel = duplicate
									? sprintf(
											/* translators: %d: button number. */
											__( 'Label %d', 'presswow-forms' ),
											index + 1
										)
									: __( 'Label', 'presswow-forms' );
								const rowKey =
									block?.clientId ||
									`starter-${ action.value }`;

								return (
									<div
										className="pwforms-buttons-panel__row"
										key={ rowKey }
										ref={ ( node ) => {
											if ( node ) {
												rowRefs.current.set(
													rowKey,
													node
												);
											} else {
												rowRefs.current.delete(
													rowKey
												);
											}
										} }
									>
										<CheckboxControl
											label={ checkboxLabel }
											checked={ Boolean( block ) }
											disabled={
												block
													? ! block.canRemove
													: ! canInsert
											}
											onChange={ () => {
												if ( ! block ) {
													addButton( action );
													return;
												}

												setFocusRequest( {
													action: action.value,
													index,
												} );
												replaceInnerBlocks(
													clientId,
													allChildren.filter(
														( candidate ) =>
															candidate.clientId !==
															block.clientId
													),
													false
												);
												speak(
													sprintf(
														/* translators: %s: button action. */
														__(
															'%s button removed.',
															'presswow-forms'
														),
														action.label
													),
													'polite'
												);
											} }
										/>
										<TextControl
											label={ textLabel }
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
											onChange={ ( text ) => {
												if ( block ) {
													updateBlockAttributes(
														block.clientId,
														{ text }
													);
												}
											} }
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
