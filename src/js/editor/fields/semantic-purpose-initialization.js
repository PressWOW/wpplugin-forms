/**
 * Persist explicit semantic inheritance only for newly authored field blocks.
 *
 * @package
 */

import { walkBlocks } from '../utils';

const FIELD_BLOCKS = new Set( [ 'pwforms/textfield', 'pwforms/textarea' ] );

export const newFieldSemanticPurposePatches = (
	blocks,
	previousBlocks,
	hasEditorUndo,
	knownClientIds
) => {
	if ( ! hasEditorUndo ) {
		return [];
	}

	const excludedIds = new Set( knownClientIds || [] );
	walkBlocks( previousBlocks, ( block ) => {
		excludedIds.add( block.clientId );
	} );

	const patches = [];
	walkBlocks( blocks, ( block ) => {
		if (
			FIELD_BLOCKS.has( block.name ) &&
			! excludedIds.has( block.clientId ) &&
			! block.attributes?.semanticPurpose
		) {
			patches.push( {
				clientId: block.clientId,
				attributes: { semanticPurpose: 'inherit' },
			} );
		}
	} );
	return patches;
};
