import { bindForm } from '../../src/js/frontend/index';
import {
	attemptIdFor,
	rotateAttemptId,
} from '../../src/js/frontend/submission-attempt';
import {
	buildForm,
	flushFrontend,
	installFetchMock,
	mockFetchResponse,
	parseFetchCall,
	submitForm,
} from './helpers/frontend-dom';

describe( 'submission attempt identity', () => {
	let fetchMock;

	beforeEach( () => {
		fetchMock = installFetchMock();
		window.history.pushState( {}, '', '/attempts/' );
	} );

	it( 'is stable per form instance, isolated across embeds, and rotates explicitly', () => {
		const first = document.createElement( 'form' );
		const second = document.createElement( 'form' );
		const firstId = attemptIdFor( first );

		expect( attemptIdFor( first ) ).toBe( firstId );
		expect( attemptIdFor( second ) ).not.toBe( firstId );

		const rotated = rotateAttemptId( first );
		expect( rotated ).not.toBe( firstId );
		expect( attemptIdFor( first ) ).toBe( rotated );
	} );

	it( 'reuses one UUID after a network failure and rotates after success', async () => {
		fetchMock
			.mockRejectedValueOnce( new Error( 'network lost' ) )
			.mockReturnValueOnce( mockFetchResponse( { success: true, confirmation: { redirect_url: '' } } ) )
			.mockRejectedValueOnce( new Error( 'stop' ) );
		const form = buildForm(
			'<form data-pwforms-form data-form-id="42"><input name="name" value="Ada" /><button type="submit">Send</button><p data-pwforms-message></p></form>'
		);
		bindForm( form );

		for ( let i = 0; i < 3; i += 1 ) {
			await submitForm( form );
			await flushFrontend();
		}

		const ids = [ 0, 1, 2 ].map( ( i ) => parseFetchCall( fetchMock, i ).data.attempt_id );
		expect( ids[ 1 ] ).toBe( ids[ 0 ] );
		expect( ids[ 2 ] ).not.toBe( ids[ 1 ] );
	} );

	it( 'rotates after a confirmed local reset', () => {
		const form = buildForm(
			'<form data-pwforms-form data-form-id="42"><input name="name" value="Ada" /><button type="reset" data-pwforms-action="reset">Reset</button></form>'
		);
		const first = attemptIdFor( form );
		window.confirm = jest.fn( () => true );
		bindForm( form );
		form.querySelector( '[data-pwforms-action="reset"]' ).click();

		expect( attemptIdFor( form ) ).not.toBe( first );
	} );
} );
