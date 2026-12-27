/**
 * Resolve persisted Form Page indexes from root document order.
 *
 * pageIndex is a serialized compatibility cache. Root block order is the
 * authoring source of truth, so non-page root blocks never consume an index.
 *
 * @package
 */

export const canonicalPageIndexPatches = ( blocks ) => {
	const patches = [];
	let pageIndex = 0;

	for ( const block of Array.isArray( blocks ) ? blocks : [] ) {
		if ( block?.name !== 'pwforms/page' ) {
			continue;
		}
		if ( block.attributes?.pageIndex !== pageIndex ) {
			patches.push( {
				clientId: block.clientId,
				attributes: { pageIndex },
			} );
		}
		pageIndex += 1;
	}

	return patches;
};
