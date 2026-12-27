/**
 * PressWOW Forms terminal-success frontend tests.
 *
 * @package PressWOW\Forms\Tests
 */

const buildApiFetchMock = () => {
	const fn = jest.fn();
	fn.use = jest.fn();
	fn.createNonceMiddleware = jest.fn( ( nonce ) => ( {
		__nonceMiddleware: nonce,
	} ) );
	return fn;
};

jest.mock( '@wordpress/i18n', () => ( {
	__: ( text ) => text,
} ) );

if ( typeof CSS === 'undefined' ) {
	global.CSS = {};
}
if ( typeof CSS.escape !== 'function' ) {
	CSS.escape = ( value ) => String( value ).replace( /[^a-zA-Z0-9_-]/g, '\\$&' );
}

const flushPromises = () => new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

const loadModule = ( settings ) => {
	let mod;
	let apiFetch;
	jest.isolateModules( () => {
		apiFetch = buildApiFetchMock();
		jest.doMock( '@wordpress/api-fetch', () => apiFetch );
		window.pwformsSettings = settings;
		// eslint-disable-next-line global-require
		mod = require( '../../src/js/frontend/index' );
	} );
	return { mod, apiFetch };
};

const formMarkup = () => `
	<form data-pwforms-form data-form-id="7">
		<div class="pwforms-form__content">
			<input name="email" value="ada@example.org" />
		</div>
		<p data-pwforms-message></p>
		<button type="submit">Send</button>
	</form>
`;

describe( 'PressWOW Forms terminal success', () => {
	let assignMock;

	beforeEach( () => {
		document.body.innerHTML = '';
		window.history.pushState( {}, '', '/contact/' );
		assignMock = jest.fn();
	} );

	afterEach( () => {
		delete window.pwformsSettings;
		jest.resetModules();
	} );

	it( 'installs the localized nonce middleware', () => {
		const { apiFetch } = loadModule( { nonce: 'abc123' } );

		expect( apiFetch.createNonceMiddleware ).toHaveBeenCalledWith( 'abc123' );
		expect( apiFetch.use ).toHaveBeenCalledWith( { __nonceMiddleware: 'abc123' } );
	} );

	it( 'does not install nonce middleware without a localized nonce', () => {
		const { apiFetch } = loadModule( {} );
		expect( apiFetch.use ).not.toHaveBeenCalled();
	} );

	it( 'shows the ordinary accessible confirmation for an inline success', async () => {
		const { mod, apiFetch } = loadModule( { nonce: 'abc123' } );
		mod.navigator.go = assignMock;
		apiFetch.mockResolvedValueOnce( {
			success: true,
			redirect_url: '',
			confirmation: { redirect_url: '' },
		} );
		document.body.innerHTML = formMarkup();

		const form = document.querySelector( 'form' );
		mod.bindForm( form );
		form.dispatchEvent( new Event( 'submit', { bubbles: true, cancelable: true } ) );
		await flushPromises();

		const message = form.querySelector( '[data-pwforms-message]' );
		expect( message.classList.contains( 'is-success' ) ).toBe( true );
		expect( message.getAttribute( 'role' ) ).toBe( 'status' );
		expect( form.classList.contains( 'pwforms-form--submitted' ) ).toBe( false );
		expect( form.querySelector( '.pwforms-form__content' ).hasAttribute( 'hidden' ) ).toBe( false );
		expect( assignMock ).not.toHaveBeenCalled();
	} );

	it( 'follows the ordinary redirect confirmation', async () => {
		const { mod, apiFetch } = loadModule( { nonce: 'abc123' } );
		mod.navigator.go = assignMock;
		apiFetch.mockResolvedValueOnce( {
			success: true,
			redirect_url: 'https://example.org/thanks/',
			confirmation: { redirect_url: 'https://example.org/thanks/' },
		} );
		document.body.innerHTML = formMarkup();

		const form = document.querySelector( 'form' );
		mod.bindForm( form );
		form.dispatchEvent( new Event( 'submit', { bubbles: true, cancelable: true } ) );
		await flushPromises();

		expect( assignMock ).toHaveBeenCalledWith( 'https://example.org/thanks/' );
	} );
} );
