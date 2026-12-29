import { abandonResponseDraft } from '../../src/js/frontend/response-abandonment';
import {
	installFetchMock,
	mockFetchError,
	mockFetchNoContent,
	parseFetchCall,
} from './helpers/frontend-dom';

describe( 'response draft abandonment', () => {
	let fetchMock;

	beforeEach( () => {
		fetchMock = installFetchMock();
	} );

	it( 'does not contact the server before a draft exists', async () => {
		await expect( abandonResponseDraft( { responseId: null, token: null } ) ).resolves.toBe( false );
		expect( fetchMock ).not.toHaveBeenCalled();
	} );

	it( 'uses a token-bound DELETE and propagates server failures', async () => {
		fetchMock.mockReturnValueOnce( mockFetchNoContent() );
		await expect( abandonResponseDraft( { responseId: 145, token: 'private-token' } ) ).resolves.toBe( true );
		expect( parseFetchCall( fetchMock, 0 ) ).toMatchObject( {
			path: '/pwforms/v1/responses/145',
			method: 'DELETE',
			credentials: 'same-origin',
			headers: expect.objectContaining( { 'X-PWForms-Token': 'private-token' } ),
		} );

		fetchMock.mockReturnValueOnce(
			mockFetchError( { code: 'pwforms_abandonment_failed', message: 'Not erased.' }, 500 )
		);
		await expect( abandonResponseDraft( { responseId: 149, token: 'token' } ) ).rejects.toMatchObject( {
			code: 'pwforms_abandonment_failed',
			message: 'Not erased.',
			status: 500,
		} );
	} );

	it.each( [
		{ responseId: 145, token: null },
		{ responseId: null, token: 'orphaned-token' },
	] )( 'refuses an incomplete draft identity: %j', async ( identity ) => {
		await expect( abandonResponseDraft( identity ) ).rejects.toThrow();
		expect( fetchMock ).not.toHaveBeenCalled();
	} );
} );
