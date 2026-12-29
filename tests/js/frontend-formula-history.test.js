import { createFormulaHistoryPruner } from '../../src/js/frontend/formula-history';

describe( 'frontend formula history pruning', () => {
	it( 'commits abandoned forward pages once and ignores invalid entries per instance', () => {
		const first = createFormulaHistoryPruner();
		const second = createFormulaHistoryPruner();
		first.abandon( 2 );
		first.abandon( 1 );
		first.abandon( 2 );
		first.abandon( '2' );
		second.abandon( 3 );

		expect( Array.from( first.pending() ) ).toEqual( [ 2, 1 ] );
		expect( Array.from( first.commit() ) ).toEqual( [ 2, 1 ] );
		expect( Array.from( first.commit() ) ).toEqual( [] );
		expect( Array.from( second.pending() ) ).toEqual( [ 3 ] );
	} );
} );
