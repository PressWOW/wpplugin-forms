/**
 * Persist immutable reusable-form embed identities as one editor transaction.
 *
 * @package
 */

import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useRef } from '@wordpress/element';
import { registerPlugin } from '@wordpress/plugins';
import { embedIdentityTransaction } from './embed-identities';

export const StableEmbedIdentities = () => {
	const previousBlocks = useRef( null );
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
		if ( previousBlocks.current === null && blocks.length === 0 ) {
			return;
		}
		const transaction = embedIdentityTransaction(
			blocks,
			previousBlocks.current ?? blocks
		);
		previousBlocks.current = blocks;
		if ( ! transaction.clientIds.length ) {
			return;
		}
		__unstableMarkNextChangeAsNotPersistent?.(
			! hasEditorUndo || hasEditorRedo ? { history: 'ignore' } : undefined
		);
		updateBlockAttributes( transaction.clientIds, transaction.attributes, {
			uniqueByBlock: true,
		} );
	}, [
		__unstableMarkNextChangeAsNotPersistent,
		blocks,
		hasEditorRedo,
		hasEditorUndo,
		updateBlockAttributes,
	] );

	return null;
};

registerPlugin( 'pwforms-stable-embed-identities', {
	render: StableEmbedIdentities,
} );
