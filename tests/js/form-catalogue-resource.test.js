/**
 * Form catalogue resource-state contract.
 *
 * @package
 */

import {
	beginCatalogueLoad,
	completeCatalogueLoad,
	createFormCatalogueRequester,
	failCatalogueLoad,
} from '../../src/js/editor/blocks/form-catalogue-resource';

const deferred = () => {
	let resolve;
	let reject;
	const promise = new Promise( ( onResolve, onReject ) => {
		resolve = onResolve;
		reject = onReject;
	} );

	return { promise, resolve, reject };
};

describe( 'form catalogue resource state', () => {
	it( 'preserves the last good records while revalidating and after failure', () => {
		const ready = {
			status: 'ready',
			generation: 1,
			records: [ { id: 1, title: 'Existing' } ],
			error: null,
		};
		const loading = beginCatalogueLoad( ready, 2 );

		expect( loading ).toEqual( {
			status: 'loading',
			generation: 2,
			records: ready.records,
			error: null,
		} );
		expect(
			failCatalogueLoad( loading, 2, new Error( 'offline' ) )
		).toEqual( {
			status: 'error',
			generation: 2,
			records: ready.records,
			error: expect.any( Error ),
		} );
	} );

	it( 'ignores an older response after a newer generation commits', () => {
		const initial = {
			status: 'loading',
			generation: 2,
			records: [ { id: 1, title: 'Existing' } ],
			error: null,
		};
		const newest = completeCatalogueLoad( initial, 2, [
			{ id: 2, title: 'Newest' },
		] );

		expect(
			completeCatalogueLoad( newest, 1, [ { id: 3, title: 'Stale' } ] )
		).toBe( newest );
		expect(
			failCatalogueLoad( newest, 1, new Error( 'late error' ) )
		).toBe( newest );
	} );

	it( 'coalesces only in-flight reads and refetches after settlement', async () => {
		const first = deferred();
		const second = deferred();
		const fetcher = jest
			.fn()
			.mockReturnValueOnce( first.promise )
			.mockReturnValueOnce( second.promise );
		const request = createFormCatalogueRequester( fetcher );

		const one = request( 'host:7:selected:11', { path: '/forms?a=1' } );
		const concurrent = request( 'host:7:selected:11', {
			path: '/forms?a=1',
		} );
		expect( fetcher ).toHaveBeenCalledTimes( 1 );
		expect( concurrent ).toBe( one );

		first.resolve( [ { id: 1 } ] );
		await one;
		const afterSettlement = request( 'host:7:selected:11', {
			path: '/forms?a=1',
		} );
		expect( fetcher ).toHaveBeenCalledTimes( 2 );
		expect( afterSettlement ).not.toBe( one );

		second.resolve( [ { id: 1 }, { id: 2 } ] );
		await afterSettlement;
	} );

	it( 'evicts rejected reads so Retry performs a new request', async () => {
		const first = deferred();
		const retry = deferred();
		const fetcher = jest
			.fn()
			.mockReturnValueOnce( first.promise )
			.mockReturnValueOnce( retry.promise );
		const request = createFormCatalogueRequester( fetcher );

		const failed = request( 'host:8:selected:0', { path: '/forms' } );
		first.reject( new Error( 'offline' ) );
		await expect( failed ).rejects.toThrow( 'offline' );

		const retried = request( 'host:8:selected:0', { path: '/forms' } );
		expect( fetcher ).toHaveBeenCalledTimes( 2 );
		retry.resolve( [ { id: 4 } ] );
		await expect( retried ).resolves.toEqual( [ { id: 4 } ] );
	} );
} );
