/**
 * PressWOW Forms frontend controller tests.
 *
 * @package
 */

import apiFetch from '@wordpress/api-fetch';
import {
	applyFieldErrors,
	bindForm,
	clearFieldErrors,
	collectClientErrors,
	embedIdentifiers,
	focusFirstControl,
	focusRevealedPage,
	navigator,
	reportFormErrors,
	serializeForm,
	setMessage,
	setPending,
	showConfirmation,
	scopeFieldErrorIds,
} from '../../src/js/frontend/index';

if ( typeof CSS === 'undefined' ) {
	global.CSS = {};
}
if ( typeof CSS.escape !== 'function' ) {
	CSS.escape = ( value ) =>
		String( value ).replace( /[^a-zA-Z0-9_-]/g, '\\$&' );
}

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/i18n', () => ( {
	__: ( text ) => text,
} ) );

const flushPromises = () =>
	new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

describe( 'PressWOW Forms frontend controller', () => {
	let assignMock;

	beforeEach( () => {
		document.body.innerHTML = '';
		apiFetch.mockReset();
		window.confirm = jest.fn( () => true );
		window.history.pushState( {}, '', '/contact/' );

		assignMock = jest.fn();
		navigator.go = assignMock;
	} );

	it( 'serializes scalar fields and checkbox groups from a DOM form', () => {
		document.body.innerHTML = `
			<form>
				<input name="name" value="Ada Lovelace" />
				<textarea name="message">Hello</textarea>
				<input type="checkbox" name="consent" value="yes" checked />
				<input type="checkbox" name="topics[]" value="alpha" checked />
				<input type="checkbox" name="topics[]" value="beta" checked />
				<input type="checkbox" name="topics[]" value="ignored" />
				<input type="radio" name="plan" value="basic" />
				<input type="radio" name="plan" value="pro" checked />
				<select name="country">
					<option value="">Choose</option>
					<option value="ch" selected>Switzerland</option>
				</select>
			</form>
		`;

		expect( serializeForm( document.querySelector( 'form' ) ) ).toEqual( {
			name: 'Ada Lovelace',
			message: 'Hello',
			consent: 'yes',
			topics: [ 'alpha', 'beta' ],
			plan: 'pro',
			country: 'ch',
		} );
	} );

	it( 'serializes a legacy __proto__ field as an own JSON property', () => {
		document.body.innerHTML = `
			<form>
				<input name="__proto__" value="legacy" />
				<input name="name" value="Ada" />
			</form>
		`;

		const values = serializeForm( document.querySelector( 'form' ) );

		expect( Object.getPrototypeOf( values ) ).toBeNull();
		expect(
			Object.prototype.hasOwnProperty.call( values, '__proto__' )
		).toBe( true );
		expect( values.__proto__ ).toBe( 'legacy' );
		expect( JSON.parse( JSON.stringify( values ) ) ).toEqual(
			JSON.parse( '{"__proto__":"legacy","name":"Ada"}' )
		);
	} );

	it( 'completes inline when no redirect URL is set', async () => {
		window.history.pushState( {}, '', '/contact/#required-name' );
		apiFetch.mockResolvedValueOnce( {
			success: true,
			confirmation: { redirect_url: '' },
		} );
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="42">
				<input id="required-name" name="name" required value="" />
				<button type="submit">Send</button>
				<p data-pwforms-message></p>
			</form>
		`;

		const form = document.querySelector( 'form' );
		const input = form.querySelector( 'input' );
		const button = form.querySelector( 'button' );
		input.value = 'Grace Hopper';

		bindForm( form );
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);

		expect( button.disabled ).toBe( true );
		expect( button.classList.contains( 'is-busy' ) ).toBe( true );

		await flushPromises();

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/pwforms/v1/submissions',
			method: 'POST',
			data: {
				form_id: 42,
				attempt_id: expect.stringMatching(
					/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/
				),
				values: {
					name: 'Grace Hopper',
				},
				sensitive_values: {},
				source_url: 'http://localhost/contact/#required-name',
			},
		} );

		expect( assignMock ).not.toHaveBeenCalled();
		expect( form.getAttribute( 'aria-busy' ) ).toBe( 'false' );
		expect( button.disabled ).toBe( false );
		expect( button.classList.contains( 'is-busy' ) ).toBe( false );
		expect( input.value ).toBe( '' );
		expect( form.querySelector( '[data-pwforms-message]' ) ).toBe(
			document.activeElement
		);
	} );

	// --- WX-3 embed identifiers ----------------------------------------

	it( 'embedIdentifiers reads the non-secret data-* and omits absent keys', () => {
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="42"
			      data-pwforms-source-id="1337" data-pwforms-embed-id="60000000-0000-4000-8000-000000000001"></form>
		`;
		expect( embedIdentifiers( document.querySelector( 'form' ) ) ).toEqual(
			{
				source_id: 1337,
				embed_id: '60000000-0000-4000-8000-000000000001',
			}
		);

		// A direct form view (no data-*) sends neither key.
		document.body.innerHTML = `<form data-pwforms-form data-form-id="42"></form>`;
		expect( embedIdentifiers( document.querySelector( 'form' ) ) ).toEqual(
			{}
		);
	} );

	it( 'single-page submit includes source_id + embed_id from the dataset', async () => {
		apiFetch.mockResolvedValueOnce( {
			success: true,
			confirmation: { redirect_url: '/thanks/' },
		} );
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="42"
			      data-pwforms-source-id="1337" data-pwforms-embed-id="60000000-0000-4000-8000-000000000001">
				<input name="name" value="Ada" />
				<button type="submit">Send</button>
				<p data-pwforms-message></p>
			</form>
		`;

		const form = document.querySelector( 'form' );
		bindForm( form );
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flushPromises();

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/pwforms/v1/submissions',
			method: 'POST',
			data: {
				form_id: 42,
				attempt_id: expect.stringMatching(
					/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/
				),
				values: { name: 'Ada' },
				sensitive_values: {},
				source_url: 'http://localhost/contact/',
				source_id: 1337,
				embed_id: '60000000-0000-4000-8000-000000000001',
			},
		} );
	} );

	it( 'always redirects to the configured redirect URL on success', async () => {
		apiFetch.mockResolvedValueOnce( {
			success: true,
			confirmation: { redirect_url: '/thanks/' },
		} );
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="42">
				<input name="name" value="Ada" />
				<button type="submit">Send</button>
				<p data-pwforms-message></p>
			</form>
		`;

		const form = document.querySelector( 'form' );
		bindForm( form );
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flushPromises();

		expect( assignMock ).toHaveBeenCalledWith( '/thanks/' );
		expect( form.hasAttribute( 'hidden' ) ).toBe( false );
	} );

	it( 'keeps an inline accessible status when confirmation has no redirect', async () => {
		apiFetch.mockResolvedValueOnce( {
			success: true,
			redirect_url: '',
			confirmation: { redirect_url: '' },
		} );
		document.body.innerHTML = `
			<form class="pwforms-form" data-pwforms-form data-form-id="42">
				<div class="pwforms-form__content">
					<input name="name" value="Ada" />
					<button type="submit">Send</button>
				</div>
				<p class="pwforms-form__message" data-pwforms-message></p>
			</form>
		`;

		const form = document.querySelector( 'form' );
		const content = form.querySelector( '.pwforms-form__content' );
		const messageNode = form.querySelector( '[data-pwforms-message]' );
		bindForm( form );
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flushPromises();

		expect( messageNode.textContent ).toBe(
			'Thanks. Your submission was sent.'
		);
		expect( messageNode.getAttribute( 'role' ) ).toBe( 'status' );
		expect( messageNode.getAttribute( 'aria-live' ) ).toBe( 'polite' );
		expect( messageNode.getAttribute( 'tabindex' ) ).toBe( '-1' );
		expect( document.activeElement ).toBe( messageNode );
		expect( content.hasAttribute( 'hidden' ) ).toBe( false );
		expect( form.querySelector( 'input' ).disabled ).toBe( false );
		expect( form.getAttribute( 'aria-busy' ) ).toBe( 'false' );
		expect( form.querySelector( 'button' ).disabled ).toBe( false );
		expect(
			form.querySelector( 'button' ).classList.contains( 'is-busy' )
		).toBe( false );
		expect( assignMock ).not.toHaveBeenCalled();
	} );

	it( 'falls back inline when redirect navigation throws', () => {
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="42">
				<div class="pwforms-form__content">
					<input name="name" value="" />
					<button type="submit">Send</button>
				</div>
				<p data-pwforms-message></p>
			</form>
		`;
		const form = document.querySelector( 'form' );
		form.querySelector( 'input' ).value = 'Ada';
		setPending( form, true );
		navigator.go = jest.fn( () => {
			throw new Error( 'Navigation failed' );
		} );

		showConfirmation( form, { redirect_url: '/thanks/' } );

		expect( navigator.go ).toHaveBeenCalledWith( '/thanks/' );
		expect( form.getAttribute( 'aria-busy' ) ).toBe( 'false' );
		expect( form.querySelector( 'button' ).disabled ).toBe( false );
		expect( form.querySelector( 'input' ).value ).toBe( '' );
		const status = form.querySelector( '[data-pwforms-message]' );
		expect( status.textContent ).toBe(
			'Thanks. Your submission was sent.'
		);
		expect( document.activeElement ).toBe( status );
	} );

	it( 'redirects using a back-compat top-level redirect_url', async () => {
		apiFetch.mockResolvedValueOnce( {
			success: true,
			redirect_url: '/legacy/',
		} );
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="42">
				<input name="name" value="Ada" />
				<button type="submit">Send</button>
				<p data-pwforms-message></p>
			</form>
		`;

		const form = document.querySelector( 'form' );
		bindForm( form );
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flushPromises();

		expect( assignMock ).toHaveBeenCalledWith( '/legacy/' );
	} );

	it( 'shows the inline "sent" status when inlineStatus is set', () => {
		document.body.innerHTML = `
			<form>
				<input name="name" value="Ada" />
				<p data-pwforms-message></p>
			</form>
		`;

		const form = document.querySelector( 'form' );
		showConfirmation( form, { inlineStatus: true } );

		expect(
			form.querySelector( '[data-pwforms-message]' ).textContent
		).toBe( 'Thanks. Your submission was sent.' );
		expect( assignMock ).not.toHaveBeenCalled();
	} );

	it( 'shows API errors without resetting field values', async () => {
		apiFetch.mockRejectedValueOnce(
			new Error( 'Please enter an email address.' )
		);
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="7">
				<input name="email" value="" />
				<button type="submit">Send</button>
				<p data-pwforms-message></p>
			</form>
		`;

		const form = document.querySelector( 'form' );
		const input = form.querySelector( 'input' );
		input.value = 'not-an-email';

		bindForm( form );
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flushPromises();

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( input.value ).toBe( 'not-an-email' );
		expect(
			form.querySelector( '[data-pwforms-message]' ).textContent
		).toBe( 'Please enter an email address.' );
		expect(
			form
				.querySelector( '[data-pwforms-message]' )
				.classList.contains( 'is-error' )
		).toBe( true );
		expect( document.activeElement ).toBe(
			form.querySelector( '[data-pwforms-message]' )
		);
	} );

	it( 'scopes duplicate field error ids to each rendered form instance', () => {
		document.body.innerHTML = `
			<form data-pwforms-instance="pwforms-7-1">
				<input name="email" aria-describedby="temporary-a" aria-invalid="false" />
				<span id="temporary-a" class="pwforms-field__error" data-pwforms-error-for="email" hidden></span>
			</form>
			<form data-pwforms-instance="pwforms-7-2">
				<input name="email" aria-describedby="temporary-b" aria-invalid="false" />
				<span id="temporary-b" class="pwforms-field__error" data-pwforms-error-for="email" hidden></span>
			</form>
		`;
		const [ first, second ] = document.querySelectorAll( 'form' );

		scopeFieldErrorIds( first );
		scopeFieldErrorIds( second );
		applyFieldErrors( second, { email: 'Second form only' } );

		expect(
			first.querySelector( 'input' ).getAttribute( 'aria-describedby' )
		).toBe( 'pwforms-7-1-error-email' );
		expect(
			second.querySelector( 'input' ).getAttribute( 'aria-describedby' )
		).toBe( 'pwforms-7-2-error-email' );
		expect( first.querySelector( '.pwforms-field__error' ).hidden ).toBe(
			true
		);
		expect(
			second.querySelector( '.pwforms-field__error' ).textContent
		).toBe( 'Second form only' );
	} );

	it( 'rescopes replacement help ids and all references across form instances', () => {
		document.body.innerHTML = `
			<form data-pwforms-instance="pwforms-7-1">
				<input name="date" data-pwforms-type="date" aria-describedby="pwforms-help-date pwforms-error-date" />
				<span id="pwforms-help-date" class="screen-reader-text">Date format</span>
				<span id="pwforms-error-date" class="pwforms-field__error" data-pwforms-error-for="date" hidden></span>
				<span aria-describedby="pwforms-help-date"></span>
			</form>
			<form data-pwforms-instance="pwforms-7-2">
				<input name="date" data-pwforms-type="date" aria-describedby="pwforms-help-date pwforms-error-date" />
				<span id="pwforms-help-date" class="screen-reader-text">Date format</span>
				<span id="pwforms-error-date" class="pwforms-field__error" data-pwforms-error-for="date" hidden></span>
				<span aria-describedby="pwforms-help-date"></span>
			</form>
		`;
		const [ first, second ] = document.querySelectorAll( 'form' );

		scopeFieldErrorIds( first );
		scopeFieldErrorIds( second );

		expect( first.querySelector( '.screen-reader-text' ).id ).toBe(
			'pwforms-7-1-help-date'
		);
		expect( second.querySelector( '.screen-reader-text' ).id ).toBe(
			'pwforms-7-2-help-date'
		);
		expect(
			Array.from( first.querySelectorAll( '[aria-describedby]' ) ).map(
				( node ) => node.getAttribute( 'aria-describedby' )
			)
		).toEqual( [
			'pwforms-7-1-help-date pwforms-7-1-error-date',
			'pwforms-7-1-help-date',
		] );
		expect(
			Array.from( second.querySelectorAll( '[aria-describedby]' ) ).map(
				( node ) => node.getAttribute( 'aria-describedby' )
			)
		).toEqual( [
			'pwforms-7-2-help-date pwforms-7-2-error-date',
			'pwforms-7-2-help-date',
		] );
	} );

	it( 'keeps each repeated embed linked only to its own error node after refresh', async () => {
		const schema = JSON.stringify( [
			{
				key: 'name',
				label: 'Name',
				type: 'textfield',
				inputType: 'text',
				position: 0,
				page: 0,
				defaultValue: '',
				authoredDefault: '',
				calculated: false,
				dependencies: [],
				compiledValidationRules: [],
			},
		] );
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="626" data-pwforms-instance="pwforms-626-1">
				<input name="name" aria-describedby="authored-first pwforms-626-2-error-name pwforms-626-1-error-name" />
				<span id="authored-first">First authored description</span>
				<span id="pwforms-626-1-error-name" class="pwforms-field__error" data-pwforms-error-for="name" hidden></span>
				<script type="application/json" data-pwforms-schema>${ schema }</script>
			</form>
			<form data-pwforms-form data-form-id="626" data-pwforms-instance="pwforms-626-2">
				<input name="name" aria-describedby="authored-second pwforms-626-2-error-name" />
				<span id="authored-second">Second authored description</span>
				<span id="pwforms-626-2-error-name" class="pwforms-field__error" data-pwforms-error-for="name" hidden></span>
				<script type="application/json" data-pwforms-schema>${ schema }</script>
			</form>
		`;
		const [ first, second ] = document.querySelectorAll( 'form' );

		scopeFieldErrorIds( first );
		scopeFieldErrorIds( first );
		scopeFieldErrorIds( second );
		bindForm( first );
		bindForm( first );
		bindForm( second );
		bindForm( second );
		await flushPromises();
		await flushPromises();

		expect( first.querySelector( '[data-pwforms-error-for]' ).id ).toBe(
			'pwforms-626-1-error-name'
		);
		expect( second.querySelector( '[data-pwforms-error-for]' ).id ).toBe(
			'pwforms-626-2-error-name'
		);
		expect(
			first.querySelector( 'input' ).getAttribute( 'aria-describedby' )
		).toBe( 'authored-first pwforms-626-1-error-name' );
		expect(
			second.querySelector( 'input' ).getAttribute( 'aria-describedby' )
		).toBe( 'authored-second pwforms-626-2-error-name' );
	} );

	it( 'preserves authored descriptions whose ids end like field errors', () => {
		document.body.innerHTML = `
			<form data-pwforms-instance="pwforms-626-1">
				<input name="email" aria-describedby="checkout-error-email pwforms-checkout-error-email pwforms-626-2-error-email pwforms-error-email" />
				<span id="checkout-error-email">Checkout email guidance</span>
				<span id="pwforms-checkout-error-email">Namespaced checkout email guidance</span>
				<span id="pwforms-626-1-error-email" class="pwforms-field__error" data-pwforms-error-for="email" hidden></span>
			</form>
		`;
		const form = document.querySelector( 'form' );

		scopeFieldErrorIds( form );

		expect(
			form.querySelector( 'input' ).getAttribute( 'aria-describedby' )
		).toBe(
			'checkout-error-email pwforms-checkout-error-email pwforms-626-1-error-email'
		);
	} );

	it( 'renders JSON-derived __proto__ field errors', () => {
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="7" data-pwforms-instance="pwforms-7-1">
				<input name="__proto__" aria-describedby="pwforms-error-__proto__" />
				<div id="pwforms-error-__proto__" class="pwforms-field__error" data-pwforms-error-for="__proto__" hidden></div>
				<div data-pwforms-validation-message></div>
			</form>
		`;
		const form = document.querySelector( 'form' );
		bindForm( form );

		reportFormErrors(
			form,
			JSON.parse( '{"__proto__":["Legacy field error"]}' ),
			'Please correct this field.'
		);

		expect(
			form.querySelector( '[data-pwforms-error-for]' ).textContent
		).toBe( 'Legacy field error' );
		expect(
			form.querySelector( '[data-pwforms-validation-message]' ).textContent
		).toContain( 'Legacy field error' );
	} );

	it( 'resets an unpaged form to authored defaults without a request', () => {
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="7">
				<p class="is-error" data-pwforms-message>Wrong</p>
				<input name="name" value="Authored name" aria-invalid="true" />
				<textarea name="message">Authored message</textarea>
				<input type="checkbox" name="topics[]" value="alpha" checked />
				<input type="checkbox" name="topics[]" value="beta" />
				<input type="radio" name="plan" value="basic" checked />
				<input type="radio" name="plan" value="pro" />
				<select name="country"><option value="ch" selected>CH</option><option value="de">DE</option></select>
				<span class="pwforms-field__error">Wrong</span>
				<button type="submit" class="is-busy">Send</button>
				<button type="reset" data-pwforms-action="reset">Reset</button>
			</form>
		`;
		const form = document.querySelector( 'form' );
		form.querySelector( '[name="name"]' ).value = 'Changed';
		form.querySelector( '[name="message"]' ).value = 'Changed';
		form.querySelector( '[value="alpha"]' ).checked = false;
		form.querySelector( '[value="beta"]' ).checked = true;
		form.querySelector( '[value="basic"]' ).checked = false;
		form.querySelector( '[value="pro"]' ).checked = true;
		form.querySelector( 'select' ).value = 'de';
		form.querySelector( '.pwforms-field__error' ).hidden = false;

		bindForm( form );
		form.querySelector( '[data-pwforms-action="reset"]' ).click();

		expect( form.querySelector( '[name="name"]' ).value ).toBe(
			'Authored name'
		);
		expect( form.querySelector( '[name="message"]' ).value ).toBe(
			'Authored message'
		);
		expect( form.querySelector( '[value="alpha"]' ).checked ).toBe( true );
		expect( form.querySelector( '[value="beta"]' ).checked ).toBe( false );
		expect( form.querySelector( '[value="basic"]' ).checked ).toBe( true );
		expect( form.querySelector( '[value="pro"]' ).checked ).toBe( false );
		expect( form.querySelector( 'select' ).value ).toBe( 'ch' );
		expect( form.querySelector( '.pwforms-field__error' ).hidden ).toBe(
			true
		);
		expect(
			form.querySelector( '[name="name"]' ).getAttribute( 'aria-invalid' )
		).toBe( 'false' );
		expect(
			form.querySelector( '[data-pwforms-message]' ).textContent
		).toBe( '' );
		expect(
			form
				.querySelector( 'button[type="submit"]' )
				.classList.contains( 'is-busy' )
		).toBe( false );
		expect( apiFetch ).not.toHaveBeenCalled();
		expect( window.confirm ).toHaveBeenCalledWith(
			'Are you sure you want to empty all fields?'
		);
	} );

	it( 'preserves an unpaged form exactly when Reset is cancelled', () => {
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="7">
				<p class="is-error" data-pwforms-message>Keep this message</p>
				<input name="name" value="Authored" aria-invalid="true" />
				<span class="pwforms-field__error">Keep this error</span>
				<button type="reset" data-pwforms-action="reset">Reset</button>
			</form>
		`;
		const form = document.querySelector( 'form' );
		const input = form.querySelector( 'input' );
		input.value = 'Visitor value';
		input.focus();
		window.confirm.mockReturnValueOnce( false );

		bindForm( form );
		const reset = form.querySelector( '[data-pwforms-action="reset"]' );
		reset.dispatchEvent(
			new window.MouseEvent( 'pointerdown', { bubbles: true } )
		);
		reset.focus();
		reset.dispatchEvent(
			new window.MouseEvent( 'click', {
				bubbles: true,
				cancelable: true,
				detail: 1,
			} )
		);

		expect( input.value ).toBe( 'Visitor value' );
		expect( input.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect(
			form.querySelector( '.pwforms-field__error' ).textContent
		).toBe( 'Keep this error' );
		expect(
			form.querySelector( '[data-pwforms-message]' ).textContent
		).toBe( 'Keep this message' );
		expect( document.activeElement ).toBe( input );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'keeps Reset focused when a keyboard-triggered reset is cancelled', () => {
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="7">
				<input name="name" value="Authored" />
				<button type="reset" data-pwforms-action="reset">Reset</button>
			</form>
		`;
		const form = document.querySelector( 'form' );
		const reset = form.querySelector( '[data-pwforms-action="reset"]' );
		window.confirm.mockReturnValueOnce( false );

		bindForm( form );
		reset.focus();
		reset.dispatchEvent(
			new window.MouseEvent( 'click', {
				bubbles: true,
				cancelable: true,
				detail: 0,
			} )
		);

		expect( document.activeElement ).toBe( reset );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'resets a form with one page', () => {
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="7">
				<div class="pwforms-page"><input name="name" value="Authored" /><button type="reset" data-pwforms-action="reset">Reset</button></div>
			</form>
		`;
		const form = document.querySelector( 'form' );
		form.querySelector( 'input' ).value = 'Changed';

		bindForm( form );
		form.querySelector( '[data-pwforms-action="reset"]' ).click();

		expect( form.querySelector( 'input' ).value ).toBe( 'Authored' );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'preserves a one-page form when Reset is cancelled', () => {
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="7">
				<div class="pwforms-page"><input name="name" value="Authored" /><button type="reset" data-pwforms-action="reset">Reset</button></div>
			</form>
		`;
		const form = document.querySelector( 'form' );
		const input = form.querySelector( 'input' );
		input.value = 'Changed';
		input.focus();
		window.confirm.mockReturnValueOnce( false );

		bindForm( form );
		form.querySelector( '[data-pwforms-action="reset"]' ).click();

		expect( input.value ).toBe( 'Changed' );
		expect( document.activeElement ).toBe( input );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'ignores Reset while a single-page request is pending', () => {
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="7"><input name="name" value="Authored" /><button type="submit">Send</button><button type="reset" data-pwforms-action="reset">Reset</button><p data-pwforms-message></p></form>
		`;
		const form = document.querySelector( 'form' );
		const input = form.querySelector( 'input' );
		input.value = 'In flight';
		apiFetch.mockReturnValueOnce( new Promise( () => {} ) );

		bindForm( form );
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		form.querySelector( '[data-pwforms-action="reset"]' ).dispatchEvent(
			new MouseEvent( 'click', { bubbles: true, cancelable: true } )
		);

		expect( input.value ).toBe( 'In flight' );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( window.confirm ).not.toHaveBeenCalled();
	} );

	const buildValidatedForm = () => {
		// Status stays at the top. Field validation belongs above Form Buttons.
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="7" class="pwforms-form">
				<p class="pwforms-form__message" data-pwforms-message data-pwforms-status-message aria-live="polite"></p>
				<div class="pwforms-form__content">
					<label class="pwforms-field pwforms-field--textfield">
						<span class="pwforms-field__label">Email</span>
						<input name="email" type="email" value="" aria-invalid="false" aria-describedby="pwforms-error-email" />
						<span class="pwforms-field__error" id="pwforms-error-email" role="alert" hidden></span>
					</label>
					<label class="pwforms-field pwforms-field--textfield">
						<span class="pwforms-field__label">Name</span>
						<input name="name" type="text" value="" aria-invalid="false" aria-describedby="pwforms-error-name" />
						<span class="pwforms-field__error" id="pwforms-error-name" role="alert" hidden></span>
					</label>
					<p class="pwforms-form__validation-message" data-pwforms-validation-message role="alert" aria-live="assertive"></p>
					<div class="wp-block-buttons"><button type="submit">Send</button></div>
				</div>
			</form>
		`;
		return document.querySelector( 'form' );
	};

	it( 'maps server field errors back to per-field accessible nodes', async () => {
		apiFetch.mockRejectedValueOnce( {
			message: 'Please correct the highlighted fields.',
			data: {
				field_errors: {
					email: [ 'Bad email' ],
					name: [ 'Required' ],
				},
			},
		} );

		const form = buildValidatedForm();
		// Values that PASS the client mirror so the request fires and we exercise
		// the server-error (field_errors) mapping path. The server stays
		// authoritative even when the client allows the value through.
		form.querySelector( '[name="email"]' ).value = 'ada@example.org';
		form.querySelector( '[name="name"]' ).value = 'Ada';
		form.checkValidity = jest.fn( () => true );

		bindForm( form );
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flushPromises();

		const emailError = form.querySelector( '#pwforms-error-email' );
		const nameError = form.querySelector( '#pwforms-error-name' );
		expect( emailError.textContent ).toBe( 'Bad email' );
		expect( emailError.hidden ).toBe( false );
		expect( nameError.textContent ).toBe( 'Required' );
		expect( nameError.hidden ).toBe( false );
		expect(
			form
				.querySelector( '[name="email"]' )
				.getAttribute( 'aria-invalid' )
		).toBe( 'true' );
		expect(
			form.querySelector( '[name="name"]' ).getAttribute( 'aria-invalid' )
		).toBe( 'true' );
	} );

	it( 'moves focus to the validation summary above buttons and marks the invalid field', async () => {
		apiFetch.mockRejectedValueOnce( {
			message: 'Please correct the highlighted fields.',
			data: {
				field_errors: {
					email: [ 'Bad email' ],
				},
			},
		} );

		const form = buildValidatedForm();
		form.checkValidity = jest.fn( () => true );
		const emailInput = form.querySelector( '[name="email"]' );
		const summary = form.querySelector(
			'[data-pwforms-validation-message]'
		);
		const scrollSpy = jest.fn();
		summary.scrollIntoView = scrollSpy;

		bindForm( form );
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flushPromises();

		// Focus lands on the buttons-adjacent summary (announced first), the summary is
		// scrolled into view, and the invalid field is still flagged.
		expect( document.activeElement ).toBe( summary );
		expect( scrollSpy ).toHaveBeenCalledWith( {
			behavior: 'smooth',
			block: 'start',
		} );
		expect( emailInput.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( summary.textContent ).toContain(
			'Please correct the highlighted fields.'
		);
		expect( summary.classList.contains( 'is-error' ) ).toBe( true );
	} );

	it( 'clears prior field errors before a successful resubmit', async () => {
		apiFetch
			.mockRejectedValueOnce( {
				message: 'Please correct the highlighted fields.',
				data: { field_errors: { email: [ 'Bad email' ] } },
			} )
			.mockResolvedValueOnce( {
				success: true,
				confirmation: { mode: 'message', message: 'Thanks' },
			} );

		const form = buildValidatedForm();
		form.checkValidity = jest.fn( () => true );

		bindForm( form );
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flushPromises();

		const emailError = form.querySelector( '#pwforms-error-email' );
		expect( emailError.hidden ).toBe( false );

		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flushPromises();

		expect( emailError.hidden ).toBe( true );
		expect( emailError.textContent ).toBe( '' );
		expect(
			form
				.querySelector( '[name="email"]' )
				.getAttribute( 'aria-invalid' )
		).toBe( 'false' );
	} );

	it( 'does not treat native invalidity as authoritative', () => {
		const form = buildValidatedForm();
		const emailInput = form.querySelector( '[name="email"]' );
		const nameInput = form.querySelector( '[name="name"]' );

		// Force the native constraint engine to report the form (and the email
		// control) invalid without showing a browser bubble (form is `novalidate`).
		form.checkValidity = jest.fn( () => false );
		emailInput.checkValidity = jest.fn( () => false );
		Object.defineProperty( emailInput, 'validity', {
			configurable: true,
			value: { valid: false, valueMissing: true },
		} );
		nameInput.checkValidity = jest.fn( () => true );
		form.reportValidity = jest.fn();

		bindForm( form );
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);

		// No native bubble. The compiled schema is empty, so the request proceeds.
		expect( form.reportValidity ).not.toHaveBeenCalled();
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( emailInput.getAttribute( 'aria-invalid' ) ).toBe( 'false' );
	} );

	it( 'collectClientErrors ignores legacy native constraints without compiled rules', () => {
		document.body.innerHTML = `
			<form>
				<input name="email" type="email" value="bad" />
				<input name="name" type="text" required value="" />
				<input name="ok" type="text" value="fine" />
				<button type="submit">Send</button>
			</form>
		`;
		const form = document.querySelector( 'form' );
		const errors = collectClientErrors( form );
		expect( errors ).toEqual( {} );

		// A fully valid form returns an empty map (so submission proceeds).
		document.body.innerHTML = `
			<form>
				<input name="email" type="email" value="a@b.com" />
				<input name="name" type="text" required value="Ada" />
			</form>
		`;
		expect(
			collectClientErrors( document.querySelector( 'form' ) )
		).toEqual( {} );
	} );

	it( 'applyFieldErrors targets a fieldset for grouped controls', () => {
		document.body.innerHTML = `
			<form>
				<fieldset class="pwforms-field pwforms-field--radio-buttons" aria-invalid="false" aria-describedby="pwforms-error-plan">
					<label class="pwforms-field__choice"><input type="radio" name="plan" value="pro" /></label>
					<span class="pwforms-field__error" id="pwforms-error-plan" role="alert" hidden></span>
				</fieldset>
			</form>
		`;
		const form = document.querySelector( 'form' );

		const firstInvalid = applyFieldErrors( form, { plan: 'Pick one' } );

		const fieldset = form.querySelector( 'fieldset' );
		expect( fieldset.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( form.querySelector( '#pwforms-error-plan' ).hidden ).toBe(
			false
		);
		expect( firstInvalid ).toBe( form.querySelector( '[name="plan"]' ) );
	} );

	it( 'clearFieldErrors resets nodes and aria-invalid state', () => {
		document.body.innerHTML = `
			<form>
				<input name="email" aria-invalid="true" />
				<span class="pwforms-field__error" id="pwforms-error-email">Bad</span>
			</form>
		`;
		const form = document.querySelector( 'form' );
		form.querySelector( '.pwforms-field__error' ).hidden = false;

		clearFieldErrors( form );

		expect( form.querySelector( '.pwforms-field__error' ).hidden ).toBe(
			true
		);
		expect(
			form.querySelector( '.pwforms-field__error' ).textContent
		).toBe( '' );
		expect(
			form
				.querySelector( '[name="email"]' )
				.getAttribute( 'aria-invalid' )
		).toBe( 'false' );
	} );

	it( 'does not attach duplicate submit listeners to the same form', async () => {
		apiFetch.mockResolvedValueOnce( {} );
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="11">
				<input name="name" value="One listener" />
				<button type="submit">Send</button>
			</form>
		`;

		const form = document.querySelector( 'form' );

		bindForm( form );
		bindForm( form );
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flushPromises();

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( form.dataset.pwformsBound ).toBe( 'true' );
	} );

	it( 'keeps pending and message state scoped to the provided form', () => {
		document.body.innerHTML = `
			<form>
				<button type="submit">Send</button>
				<p data-pwforms-message></p>
			</form>
			<form>
				<button type="submit">Other</button>
				<p data-pwforms-message></p>
			</form>
		`;

		const [ first, second ] = document.querySelectorAll( 'form' );

		setPending( first, true );
		setMessage( first, 'Sent' );

		expect( first.querySelector( 'button' ).disabled ).toBe( true );
		expect(
			first.querySelector( '[data-pwforms-message]' ).textContent
		).toBe( 'Sent' );
		expect( second.querySelector( 'button' ).disabled ).toBe( false );
		expect(
			second.querySelector( '[data-pwforms-message]' ).textContent
		).toBe( '' );
	} );

	it( 'marks the form busy and restores every action previous disabled state', () => {
		document.body.innerHTML = `
			<form>
				<button type="submit">Submit</button>
				<button type="button" data-pwforms-action="next">Next</button>
				<button type="button" data-pwforms-action="previous" disabled>Back</button>
				<button type="reset" data-pwforms-action="reset">Reset</button>
			</form>
		`;
		const form = document.querySelector( 'form' );
		const buttons = Array.from( form.querySelectorAll( 'button' ) );

		setPending( form, true );
		expect( form.getAttribute( 'aria-busy' ) ).toBe( 'true' );
		expect( buttons.every( ( button ) => button.disabled ) ).toBe( true );
		expect(
			buttons.every( ( button ) =>
				button.classList.contains( 'is-busy' )
			)
		).toBe( true );

		setPending( form, false );
		expect( form.getAttribute( 'aria-busy' ) ).toBe( 'false' );
		expect( buttons[ 0 ].disabled ).toBe( false );
		expect( buttons[ 1 ].disabled ).toBe( false );
		expect( buttons[ 2 ].disabled ).toBe( true );
		expect( buttons[ 3 ].disabled ).toBe( false );
	} );

	it( 'captures and restores actions inserted while the form is already pending', () => {
		document.body.innerHTML = `
			<form><button type="button" data-pwforms-action="next">Next</button></form>
		`;
		const form = document.querySelector( 'form' );
		setPending( form, true );
		form.insertAdjacentHTML(
			'beforeend',
			'<button type="button" data-pwforms-action="previous">Back</button>'
		);
		const back = form.querySelector( '[data-pwforms-action="previous"]' );

		setPending( form, true );
		expect( back.disabled ).toBe( true );
		expect( back.classList.contains( 'is-busy' ) ).toBe( true );

		setPending( form, false );
		expect( back.disabled ).toBe( false );
		expect( back.classList.contains( 'is-busy' ) ).toBe( false );
	} );

	it( 'focuses a revealed heading with a programmatic-focus fallback', () => {
		document.body.innerHTML = `
			<section><h2>Second step</h2><input name="email" /></section>
		`;
		const page = document.querySelector( 'section' );
		const heading = page.querySelector( 'h2' );

		expect( focusRevealedPage( page ) ).toBe( heading );
		expect( heading.getAttribute( 'tabindex' ) ).toBe( '-1' );
		expect( document.activeElement ).toBe( heading );
	} );

	it( 'skips a blank heading when focusing a revealed page', () => {
		document.body.innerHTML = `
			<section><h2></h2><input name="email" /></section>
		`;
		const page = document.querySelector( 'section' );
		const heading = page.querySelector( 'h2' );
		const input = page.querySelector( 'input' );

		expect( focusRevealedPage( page ) ).toBe( input );
		expect( heading.hasAttribute( 'tabindex' ) ).toBe( false );
		expect( document.activeElement ).toBe( input );
	} );

	it( 'focuses the first meaningful control after Reset even when the page has a heading', () => {
		document.body.innerHTML = `
			<section><h2>First step</h2><input name="email" /><button>Continue</button></section>
		`;
		const page = document.querySelector( 'section' );
		const input = page.querySelector( 'input' );

		expect( focusFirstControl( page ) ).toBe( input );
		expect( document.activeElement ).toBe( input );
	} );
} );
