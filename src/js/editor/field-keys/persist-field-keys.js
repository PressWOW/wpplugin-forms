import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useRef } from '@wordpress/element';
import { registerPlugin } from '@wordpress/plugins';
import { walkBlocks } from '../utils';
import { reconcileFormDocument } from './form-document-transaction';

const StableFieldIdentities = () => {
	const previousBlocks = useRef( [] );
	const knownClientIds = useRef( new Set() );
	const postType = useSelect(
		( select ) => select( 'core/editor' )?.getCurrentPostType?.(),
		[]
	);
	const hasEditorUndo = useSelect(
		( select ) => Boolean( select( 'core/editor' )?.hasEditorUndo?.() ),
		[]
	);
	const hasEditorRedo = useSelect(
		( select ) => Boolean( select( 'core/editor' )?.hasEditorRedo?.() ),
		[]
	);
	const blocks = useSelect(
		( select ) => select( 'core/block-editor' ).getBlocks(),
		[]
	);
	const { updateBlockAttributes, __unstableMarkNextChangeAsNotPersistent } =
		useDispatch( 'core/block-editor' );

	useEffect( () => {
		if ( postType !== 'pwforms_form' ) {
			return;
		}
		const transaction = reconcileFormDocument(
			blocks,
			previousBlocks.current,
			undefined,
			globalThis.pwformsEditorConfig?.validationRuleDefinitions || {},
			hasEditorUndo,
			knownClientIds.current
		);
		if ( transaction.clientIds.length ) {
			__unstableMarkNextChangeAsNotPersistent?.(
				! hasEditorUndo || hasEditorRedo
					? { history: 'ignore' }
					: undefined
			);
			updateBlockAttributes(
				transaction.clientIds,
				transaction.attributes,
				{ uniqueByBlock: true }
			);
		}
		walkBlocks( blocks, ( block ) => {
			if ( block.clientId ) {
				knownClientIds.current.add( block.clientId );
			}
		} );
		previousBlocks.current = blocks;
	}, [
		__unstableMarkNextChangeAsNotPersistent,
		blocks,
		hasEditorRedo,
		hasEditorUndo,
		postType,
		updateBlockAttributes,
	] );

	return null;
};

registerPlugin( 'pwforms-stable-field-keys', {
	render: StableFieldIdentities,
} );
