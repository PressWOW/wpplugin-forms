import {
	completionHistoryKey,
	createCompletionHistory,
} from '../../src/js/frontend/completion-history';

const form = ( instance, embed = '' ) => ( {
	dataset: {
		pwformsInstance: instance,
		formId: '42',
		pwformsSourceId: '91',
		pwformsEmbedId: embed,
	},
} );

describe( 'redirect completion history', () => {
	beforeEach( () => window.history.replaceState( null, '' ) );

	it( 'marks and restores only the completed repeated embed', () => {
		const history = createCompletionHistory( window );
		const first = jest.fn();
		const second = jest.fn();
		const firstKey = completionHistoryKey(
			form( 'instance-1', 'embed-1' )
		);
		const secondKey = completionHistoryKey(
			form( 'instance-2', 'embed-2' )
		);
		history.register( firstKey, first );
		history.register( secondKey, second );

		history.markCompleted( firstKey );
		window.dispatchEvent( new Event( 'pageshow' ) );

		expect( first ).toHaveBeenCalledTimes( 2 );
		expect( second ).not.toHaveBeenCalled();
		expect( history.isCompleted( firstKey ) ).toBe( true );
		expect( history.isCompleted( secondKey ) ).toBe( false );
	} );

	it( 'does not terminalize an unfinished active draft', () => {
		const history = createCompletionHistory( window );
		const restore = jest.fn();
		history.register( completionHistoryKey( form( 'active' ) ), restore );

		window.dispatchEvent( new Event( 'pageshow' ) );

		expect( restore ).not.toHaveBeenCalled();
	} );

	it( 'rolls back the source-entry mark when navigation fails', () => {
		const history = createCompletionHistory( window );
		const key = completionHistoryKey( form( 'failed-navigation' ) );
		const restore = jest.fn();
		history.register( key, restore );

		const rollback = history.markCompleted( key );
		rollback();
		window.dispatchEvent( new Event( 'pageshow' ) );

		expect( restore ).toHaveBeenCalledTimes( 1 );
		expect( history.isCompleted( key ) ).toBe( false );
	} );

	it( 'terminalizes without throwing when history state cannot be written', () => {
		const history = createCompletionHistory( window );
		const key = completionHistoryKey( form( 'blocked-history' ) );
		const terminalize = jest.fn();
		history.register( key, terminalize );
		const replaceState = jest
			.spyOn( window.history, 'replaceState' )
			.mockImplementation( () => {
				throw new DOMException( 'Blocked', 'SecurityError' );
			} );

		const rollback = history.markCompleted( key );
		expect( terminalize ).toHaveBeenCalledTimes( 1 );
		expect( history.isCompleted( key ) ).toBe( false );
		expect( rollback ).not.toThrow();

		replaceState.mockRestore();
	} );

	it( 'reports a history rollback that cannot remove its completion mark', () => {
		const history = createCompletionHistory( window );
		const key = completionHistoryKey( form( 'blocked-rollback' ) );
		history.register( key, jest.fn() );
		const originalReplaceState = window.history.replaceState.bind(
			window.history
		);
		const replaceState = jest
			.spyOn( window.history, 'replaceState' )
			.mockImplementationOnce( originalReplaceState )
			.mockImplementationOnce( () => {
				throw new DOMException( 'Blocked', 'SecurityError' );
			} );

		const rollback = history.markCompleted( key );

		expect( rollback() ).toBe( false );
		expect( history.isCompleted( key ) ).toBe( true );
		replaceState.mockRestore();
	} );

	it( 'removes its shared pageshow listener after the final cleanup', () => {
		const add = jest.spyOn( window, 'addEventListener' );
		const remove = jest.spyOn( window, 'removeEventListener' );
		const history = createCompletionHistory( window );
		const cleanupFirst = history.register( 'first', jest.fn() );
		const cleanupSecond = history.register( 'second', jest.fn() );

		cleanupFirst();
		expect( remove ).not.toHaveBeenCalledWith(
			'pageshow',
			expect.any( Function )
		);
		cleanupSecond();
		expect( add ).toHaveBeenCalledTimes( 1 );
		expect( remove ).toHaveBeenCalledWith(
			'pageshow',
			expect.any( Function )
		);
		add.mockRestore();
		remove.mockRestore();
	} );
} );
