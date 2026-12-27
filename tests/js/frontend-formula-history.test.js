/**
 * PressWOW Forms forward formula-history tests.
 *
 * @package
 */

import { createFormulaHistoryPruner } from '../../src/js/frontend/formula-history';

describe( 'frontend formula history pruning', () => {
	it( 'commits every abandoned forward page once after an earlier save', () => {
		const history = createFormulaHistoryPruner();
		history.abandon( 2 );
		history.abandon( 1 );
		history.abandon( 2 );

		expect( Array.from( history.pending() ) ).toEqual( [ 2, 1 ] );
		expect( Array.from( history.commit() ) ).toEqual( [ 2, 1 ] );
		expect( Array.from( history.commit() ) ).toEqual( [] );
	} );

	it( 'ignores invalid pages and isolates repeated form instances', () => {
		const first = createFormulaHistoryPruner();
		const second = createFormulaHistoryPruner();
		first.abandon( 1 );
		first.abandon( '2' );
		second.abandon( 3 );

		expect( Array.from( first.commit() ) ).toEqual( [ 1 ] );
		expect( Array.from( second.pending() ) ).toEqual( [ 3 ] );
	} );
} );
