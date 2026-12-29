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
		const firstKey = completionHistoryKey( form( 'instance-1', 'embed-1' ) );
		const secondKey = completionHistoryKey( form( 'instance-2', 'embed-2' ) );
		history.register( firstKey, first );
		history.register( secondKey, second );

		history.markCompleted( firstKey );
		window.dispatchEvent( new Event( 'pageshow' ) );

		expect( first ).toHaveBeenCalledTimes( 2 );
		expect( second ).not.toHaveBeenCalled();
		expect( history.isCompleted( firstKey ) ).toBe( true );
		expect( history.isCompleted( secondKey ) ).toBe( false );
	} );

	it( 'does not terminalize an unfinished draft and rolls back when navigation fails', () => {
		const history = createCompletionHistory( window );
		const active = jest.fn();
		const failed = jest.fn();
		const failedKey = completionHistoryKey( form( 'failed-navigation' ) );
		history.register( completionHistoryKey( form( 'active' ) ), active );
		history.register( failedKey, failed );

		const rollback = history.markCompleted( failedKey );
		rollback();
		window.dispatchEvent( new Event( 'pageshow' ) );

		expect( active ).not.toHaveBeenCalled();
		expect( failed ).toHaveBeenCalledTimes( 1 );
		expect( history.isCompleted( failedKey ) ).toBe( false );
	} );

	it( 'handles SecurityError during history write or rollback safely', () => {
		const history = createCompletionHistory( window );
		const blockedKey = completionHistoryKey( form( 'blocked-history' ) );
		const terminalize = jest.fn();
		history.register( blockedKey, terminalize );
		const spy = jest.spyOn( window.history, 'replaceState' ).mockImplementation( () => {
			throw new DOMException( 'Blocked', 'SecurityError' );
		} );

		const blockedRollback = history.markCompleted( blockedKey );
		expect( terminalize ).toHaveBeenCalledTimes( 1 );
		expect( history.isCompleted( blockedKey ) ).toBe( false );
		expect( blockedRollback ).not.toThrow();
		spy.mockRestore();

		const rollbackKey = completionHistoryKey( form( 'blocked-rollback' ) );
		history.register( rollbackKey, jest.fn() );
		const original = window.history.replaceState.bind( window.history );
		const spy2 = jest
			.spyOn( window.history, 'replaceState' )
			.mockImplementationOnce( original )
			.mockImplementationOnce( () => {
				throw new DOMException( 'Blocked', 'SecurityError' );
			} );

		const rollback = history.markCompleted( rollbackKey );
		expect( rollback() ).toBe( false );
		expect( history.isCompleted( rollbackKey ) ).toBe( true );
		spy2.mockRestore();
	} );

	it( 'removes its shared pageshow listener after the final cleanup', () => {
		const add = jest.spyOn( window, 'addEventListener' );
		const remove = jest.spyOn( window, 'removeEventListener' );
		const history = createCompletionHistory( window );
		const cleanupFirst = history.register( 'first', jest.fn() );
		const cleanupSecond = history.register( 'second', jest.fn() );

		cleanupFirst();
		expect( remove ).not.toHaveBeenCalledWith( 'pageshow', expect.any( Function ) );
		cleanupSecond();
		expect( add ).toHaveBeenCalledTimes( 1 );
		expect( remove ).toHaveBeenCalledWith( 'pageshow', expect.any( Function ) );
		add.mockRestore();
		remove.mockRestore();
	} );
} );
