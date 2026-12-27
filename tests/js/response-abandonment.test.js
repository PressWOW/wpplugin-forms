import apiFetch from '@wordpress/api-fetch';
import { abandonResponseDraft } from '../../src/js/frontend/response-abandonment';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

describe( 'response draft abandonment', () => {
	beforeEach( () => {
		apiFetch.mockReset();
	} );

	it( 'does not contact the server before a draft exists', async () => {
		await expect(
			abandonResponseDraft( { responseId: null, token: null } )
		).resolves.toBe( false );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'uses a token-bound DELETE and resolves only after success', async () => {
		apiFetch.mockResolvedValueOnce( undefined );

		await expect(
			abandonResponseDraft( {
				responseId: 145,
				token: 'private-bearer-token',
			} )
		).resolves.toBe( true );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/pwforms/v1/responses/145',
			method: 'DELETE',
			headers: { 'X-PWForms-Token': 'private-bearer-token' },
		} );
	} );

	it( 'propagates server failure so the caller preserves the form', async () => {
		const failure = {
			code: 'pwforms_abandonment_failed',
			message: 'Not erased.',
		};
		apiFetch.mockRejectedValueOnce( failure );

		await expect(
			abandonResponseDraft( { responseId: 149, token: 'token' } )
		).rejects.toBe( failure );
	} );

	it.each( [
		{ responseId: 145, token: null },
		{ responseId: null, token: 'orphaned-token' },
	] )( 'refuses an incomplete draft identity: %j', async ( identity ) => {
		await expect( abandonResponseDraft( identity ) ).rejects.toThrow(
			'has not been reset'
		);
		expect( apiFetch ).not.toHaveBeenCalled();
	} );
} );
