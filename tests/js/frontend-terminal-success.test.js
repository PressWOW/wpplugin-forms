import { bindForm, navigator } from '../../src/js/frontend/index';
import {
	buildForm,
	flushFrontend,
	installFetchMock,
	mockFetchResponse,
	parseFetchCall,
	submitForm,
} from './helpers/frontend-dom';

const FORM_HTML = `
	<form class="pwforms-form" data-pwforms-form data-form-id="7">
		<div class="pwforms-form__content"><input name="email" value="ada@example.org" /></div>
		<p data-pwforms-message></p>
		<button type="submit">Send</button>
	</form>`;

describe( 'PressWOW Forms terminal success & Script Module transport config', () => {
	let fetchMock;
	let go;

	beforeEach( () => {
		window.history.pushState( {}, '', '/contact/' );
		fetchMock = installFetchMock();
		go = jest.fn();
		navigator.go = go;
	} );

	it( 'sends X-WP-Nonce and resolved restUrl when configured via Script Module data, and omits nonce when absent', async () => {
		const withNonce = buildForm( FORM_HTML, {
			restUrl: 'https://example.test/wp-json/pwforms/v1/',
			nonce: 'abc123',
		} );
		bindForm( withNonce );
		await submitForm( withNonce );
		await flushFrontend();

		const firstCall = parseFetchCall( fetchMock, 0 );
		expect( firstCall.url ).toBe( 'https://example.test/wp-json/pwforms/v1/submissions' );
		expect( firstCall.credentials ).toBe( 'same-origin' );
		expect( firstCall.headers[ 'X-WP-Nonce' ] ).toBe( 'abc123' );

		fetchMock.mockClear();
		const withoutNonce = buildForm( FORM_HTML, {} );
		bindForm( withoutNonce );
		await submitForm( withoutNonce );
		await flushFrontend();

		const secondCall = parseFetchCall( fetchMock, 0 );
		expect( secondCall.url ).toBe( '/wp-json/pwforms/v1/submissions' );
		expect( secondCall.headers[ 'X-WP-Nonce' ] ).toBeUndefined();
	} );

	it( 'shows accessible inline confirmation when confirmation has no redirect', async () => {
		fetchMock.mockReturnValueOnce(
			mockFetchResponse( { success: true, confirmation: { redirect_url: '' } } )
		);
		const form = buildForm( FORM_HTML, { nonce: 'abc123' } );
		bindForm( form );
		await submitForm( form );
		await flushFrontend();

		const message = form.querySelector( '[data-pwforms-message]' );
		expect( message.classList.contains( 'is-success' ) ).toBe( true );
		expect( message.getAttribute( 'role' ) ).toBe( 'status' );
		expect( form.classList.contains( 'pwforms-form--submitted' ) ).toBe( false );
		expect( form.querySelector( '.pwforms-form__content' ).hasAttribute( 'hidden' ) ).toBe( false );
		expect( go ).not.toHaveBeenCalled();
	} );

	it( 'follows configured redirect confirmation', async () => {
		fetchMock.mockReturnValueOnce(
			mockFetchResponse( { success: true, confirmation: { redirect_url: 'https://example.org/thanks/' } } )
		);
		const form = buildForm( FORM_HTML, { nonce: 'abc123' } );
		bindForm( form );
		await submitForm( form );
		await flushFrontend();

		expect( go ).toHaveBeenCalledWith( 'https://example.org/thanks/' );
	} );
} );
