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
		// Gutenberg can publish an empty selector result while it hydrates the
		// persisted document. Do not let that transient value become the baseline
		// or every loaded embed will be misclassified as a newly copied block.
		if ( previousBlocks.current === null && blocks.length === 0 ) {
			return;
		}

		// The first selector result is persisted editor state, not a copy event.
		// Use it as its own baseline so missing/malformed embed IDs can migrate,
		// while existing action identities remain untouched.
		const baseline = previousBlocks.current ?? blocks;
		const transaction = embedIdentityTransaction( blocks, baseline );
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
