/**
 * Canonical Form Page ordering regressions.
 *
 * @package
 */

const {
	canonicalPageIndexPatches,
} = require( '../../src/js/editor/page-order' );

const page = ( clientId, pageIndex ) => ( {
	clientId,
	name: 'pwforms/page',
	attributes: { pageIndex },
	innerBlocks: [],
} );

describe( 'canonical Form Page indexes', () => {
	it( 'closes deletion gaps in root document order', () => {
		expect(
			canonicalPageIndexPatches( [
				page( 'first', 0 ),
				page( 'last', 2 ),
			] )
		).toEqual( [ { clientId: 'last', attributes: { pageIndex: 1 } } ] );
	} );

	it( 'rewrites reordered pages to contiguous zero-based indexes', () => {
		expect(
			canonicalPageIndexPatches( [
				page( 'second', 1 ),
				page( 'first', 0 ),
			] )
		).toEqual( [
			{ clientId: 'second', attributes: { pageIndex: 0 } },
			{ clientId: 'first', attributes: { pageIndex: 1 } },
		] );
	} );

	it( 'counts only root Form Pages and leaves other blocks untouched', () => {
		expect(
			canonicalPageIndexPatches( [
				{ clientId: 'heading', name: 'core/heading', attributes: {} },
				page( 'only', 0 ),
			] )
		).toEqual( [] );
	} );
} );
