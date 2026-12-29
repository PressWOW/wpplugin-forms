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

const setupRequester = () => {
	const first = deferred();
	const second = deferred();
	const fetcher = jest
		.fn()
		.mockReturnValueOnce( first.promise )
		.mockReturnValueOnce( second.promise );
	return {
		first,
		second,
		fetcher,
		request: createFormCatalogueRequester( fetcher ),
	};
};

describe( 'form catalogue resource state', () => {
	it( 'preserves last good records across loading/error and ignores stale generations', () => {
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

		const newest = completeCatalogueLoad( loading, 2, [
			{ id: 2, title: 'Newest' },
		] );
		expect(
			completeCatalogueLoad( newest, 1, [ { id: 3, title: 'Stale' } ] )
		).toBe( newest );
		expect( failCatalogueLoad( newest, 1, new Error( 'late' ) ) ).toBe(
			newest
		);
	} );

	it( 'coalesces only in-flight reads and refetches after settlement', async () => {
		const { first, second, fetcher, request } = setupRequester();
		const one = request( 'host:7:selected:11', { path: '/forms?a=1' } );
		expect( request( 'host:7:selected:11', { path: '/forms?a=1' } ) ).toBe(
			one
		);
		expect( fetcher ).toHaveBeenCalledTimes( 1 );

		first.resolve( [ { id: 1 } ] );
		await one;
		const next = request( 'host:7:selected:11', { path: '/forms?a=1' } );
		expect( fetcher ).toHaveBeenCalledTimes( 2 );
		expect( next ).not.toBe( one );
		second.resolve( [ { id: 1 }, { id: 2 } ] );
		await next;
	} );

	it( 'evicts rejected reads so Retry performs a new request', async () => {
		const { first, second, fetcher, request } = setupRequester();
		const failed = request( 'host:8:selected:0', { path: '/forms' } );
		first.reject( new Error( 'offline' ) );
		await expect( failed ).rejects.toThrow( 'offline' );

		const retried = request( 'host:8:selected:0', { path: '/forms' } );
		expect( fetcher ).toHaveBeenCalledTimes( 2 );
		second.resolve( [ { id: 4 } ] );
		await expect( retried ).resolves.toEqual( [ { id: 4 } ] );
	} );
} );
