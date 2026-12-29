/**
 * Resolve persisted Form Page indexes from root document order.
 *
 * @package
 */

export const canonicalPageIndexPatches = ( blocks ) => {
	const patches = [];
	let pageIndex = 0;

	for ( const block of Array.isArray( blocks ) ? blocks : [] ) {
		if ( block?.name === 'pwforms/page' ) {
			if ( block.attributes?.pageIndex !== pageIndex ) {
				patches.push( {
					clientId: block.clientId,
					attributes: { pageIndex },
				} );
			}
			pageIndex += 1;
		}
	}

	return patches;
};
