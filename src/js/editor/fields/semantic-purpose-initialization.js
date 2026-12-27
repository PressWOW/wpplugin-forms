/**
 * Persist explicit semantic inheritance only for newly authored field blocks.
 *
 * @package
 */

const fieldBlockNames = new Set( [ 'pwforms/textfield', 'pwforms/textarea' ] );

const flattenBlocks = ( blocks, result = [] ) => {
	( Array.isArray( blocks ) ? blocks : [] ).forEach( ( block ) => {
		result.push( block );
		flattenBlocks( block.innerBlocks, result );
	} );
	return result;
};

/**
 * Return inheritance patches for fields added by the current editor history.
 * The persisted document passed as its own baseline produces no migrations.
 *
 * @param {Array<Object>}    blocks           Current complete block tree.
 * @param {Array<Object>}    previousBlocks   Previous complete block tree.
 * @param {boolean}          hasEditorUndo    Whether Gutenberg has authored history.
 * @param {Set<string>|null} [knownClientIds] Client IDs previously observed in this session.
 * @return {Array<{clientId: string, attributes: Object}>} Patches.
 */
export const newFieldSemanticPurposePatches = (
	blocks,
	previousBlocks,
	hasEditorUndo,
	knownClientIds
) => {
	if ( ! hasEditorUndo ) {
		return [];
	}
	const excludedIds = new Set(
		flattenBlocks( previousBlocks ).map( ( block ) => block.clientId )
	);
	if ( knownClientIds ) {
		for ( const id of knownClientIds ) {
			excludedIds.add( id );
		}
	}
	return flattenBlocks( blocks )
		.filter(
			( block ) =>
				fieldBlockNames.has( block.name ) &&
				! excludedIds.has( block.clientId ) &&
				! block.attributes?.semanticPurpose
		)
		.map( ( block ) => ( {
			clientId: block.clientId,
			attributes: { semanticPurpose: 'inherit' },
		} ) );
};
