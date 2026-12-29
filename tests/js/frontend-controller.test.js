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
import {
	buildForm,
	flushFrontend,
	installFetchMock,
	mockFetchError,
	mockFetchResponse,
	parseFetchCall,
	submitForm,
} from './helpers/frontend-dom';

const UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;

const validatedForm = () =>
	buildForm( `
		<form data-pwforms-form data-form-id="7" class="pwforms-form">
			<p class="pwforms-form__message" data-pwforms-message data-pwforms-status-message aria-live="polite"></p>
			<div class="pwforms-form__content">
				<label class="pwforms-field">
					<input name="email" type="email" value="" aria-invalid="false" aria-describedby="pwforms-error-email" />
					<span class="pwforms-field__error" id="pwforms-error-email" role="alert" hidden></span>
				</label>
				<label class="pwforms-field">
					<input name="name" type="text" value="" aria-invalid="false" aria-describedby="pwforms-error-name" />
					<span class="pwforms-field__error" id="pwforms-error-name" role="alert" hidden></span>
				</label>
				<p class="pwforms-form__validation-message" data-pwforms-validation-message role="alert" aria-live="assertive"></p>
				<div class="wp-block-buttons"><button type="submit">Send</button></div>
			</div>
		</form>` );

describe( 'PressWOW Forms frontend controller', () => {
	let fetchMock;
	let assignMock;

	beforeEach( () => {
		fetchMock = installFetchMock();
		window.confirm = jest.fn( () => true );
		window.history.pushState( {}, '', '/contact/' );
		assignMock = jest.fn();
		navigator.go = assignMock;
	} );

	it( 'serializes scalar fields, checkbox groups, and legacy __proto__ as null-prototype own properties', () => {
		const form = buildForm( `<form>
			<input name="name" value="Ada Lovelace" />
			<textarea name="message">Hello</textarea>
			<input type="checkbox" name="consent" value="yes" checked />
			<input type="checkbox" name="topics[]" value="alpha" checked />
			<input type="checkbox" name="topics[]" value="beta" checked />
			<input type="checkbox" name="topics[]" value="ignored" />
			<input type="radio" name="plan" value="basic" />
			<input type="radio" name="plan" value="pro" checked />
			<select name="country"><option value="">Choose</option><option value="ch" selected>Switzerland</option></select>
		</form>` );
		expect( serializeForm( form ) ).toEqual( {
			name: 'Ada Lovelace',
			message: 'Hello',
			consent: 'yes',
			topics: [ 'alpha', 'beta' ],
			plan: 'pro',
			country: 'ch',
		} );

		const protoValues = serializeForm(
			buildForm( '<form><input name="__proto__" value="legacy" /><input name="name" value="Ada" /></form>' )
		);
		expect( Object.getPrototypeOf( protoValues ) ).toBeNull();
		expect( Object.prototype.hasOwnProperty.call( protoValues, '__proto__' ) ).toBe( true );
		expect( protoValues.__proto__ ).toBe( 'legacy' );
		expect( JSON.parse( JSON.stringify( protoValues ) ) ).toEqual( JSON.parse( '{"__proto__":"legacy","name":"Ada"}' ) );
	} );

	it( 'submits inline with attempt_id, resets on success, and focuses accessible status', async () => {
		window.history.pushState( {}, '', '/contact/#required-name' );
		fetchMock.mockReturnValueOnce( mockFetchResponse( { success: true, confirmation: { redirect_url: '' } } ) );
		const form = buildForm( `<form class="pwforms-form" data-pwforms-form data-form-id="42">
			<div class="pwforms-form__content">
				<input id="required-name" name="name" required value="" />
				<button type="submit">Send</button>
			</div>
			<p class="pwforms-form__message" data-pwforms-message></p>
		</form>` );
		const input = form.querySelector( 'input' );
		const button = form.querySelector( 'button' );
		input.value = 'Grace Hopper';

		bindForm( form );
		const pendingSubmit = submitForm( form );
		expect( button.disabled ).toBe( true );
		expect( button.classList.contains( 'is-busy' ) ).toBe( true );
		await pendingSubmit;
		await flushFrontend();

		expect( parseFetchCall( fetchMock, 0 ) ).toMatchObject( {
			path: '/pwforms/v1/submissions',
			method: 'POST',
			credentials: 'same-origin',
			data: {
				form_id: 42,
				attempt_id: expect.stringMatching( UUID_RE ),
				values: { name: 'Grace Hopper' },
				sensitive_values: {},
				source_url: 'http://localhost/contact/#required-name',
			},
		} );
		const status = form.querySelector( '[data-pwforms-message]' );
		expect( assignMock ).not.toHaveBeenCalled();
		expect( form.getAttribute( 'aria-busy' ) ).toBe( 'false' );
		expect( button.disabled ).toBe( false );
		expect( button.classList.contains( 'is-busy' ) ).toBe( false );
		expect( input.value ).toBe( '' );
		expect( status.classList.contains( 'is-success' ) ).toBe( true );
		expect( status.getAttribute( 'role' ) ).toBe( 'status' );
		expect( status.getAttribute( 'aria-live' ) ).toBe( 'polite' );
		expect( status.getAttribute( 'tabindex' ) ).toBe( '-1' );
		expect( status.textContent.trim().length ).toBeGreaterThan( 0 );
		expect( document.activeElement ).toBe( status );
		expect( form.querySelector( '.pwforms-form__content' ).hasAttribute( 'hidden' ) ).toBe( false );
	} );

	it( 'reads embedIdentifiers and sends source_id + embed_id on single-page submit', async () => {
		const embedded = buildForm(
			`<form data-pwforms-form data-form-id="42" data-pwforms-source-id="1337" data-pwforms-embed-id="60000000-0000-4000-8000-000000000001">
				<input name="name" value="Ada" /><button type="submit">Send</button><p data-pwforms-message></p>
			</form>`
		);
		expect( embedIdentifiers( embedded ) ).toEqual( {
			source_id: 1337,
			embed_id: '60000000-0000-4000-8000-000000000001',
		} );
		expect( embedIdentifiers( document.createElement( 'form' ) ) ).toEqual( {} );

		fetchMock.mockReturnValueOnce( mockFetchResponse( { success: true, confirmation: { redirect_url: '/thanks/' } } ) );
		bindForm( embedded );
		await submitForm( embedded );
		await flushFrontend();

		expect( parseFetchCall( fetchMock, 0 ) ).toMatchObject( {
			path: '/pwforms/v1/submissions',
			data: expect.objectContaining( {
				form_id: 42,
				attempt_id: expect.stringMatching( UUID_RE ),
				source_id: 1337,
				embed_id: '60000000-0000-4000-8000-000000000001',
			} ),
		} );
	} );

	it( 'redirects via confirmation.redirect_url on success and completes inline when confirmation is absent', async () => {
		fetchMock.mockReturnValueOnce(
			mockFetchResponse( { success: true, confirmation: { redirect_url: '/thanks/' } } )
		);
		const form = buildForm( '<form data-pwforms-form data-form-id="42"><input name="name" value="Ada" /><button type="submit">Send</button><p data-pwforms-message></p></form>' );
		bindForm( form );
		await submitForm( form );
		await flushFrontend();

		expect( assignMock ).toHaveBeenCalledWith( '/thanks/' );
		expect( form.hasAttribute( 'hidden' ) ).toBe( false );

		assignMock.mockClear();
		fetchMock.mockReturnValueOnce( mockFetchResponse( { success: true } ) );
		await submitForm( form );
		await flushFrontend();

		expect( assignMock ).not.toHaveBeenCalled();
		expect( form.querySelector( '[data-pwforms-message]' ).classList.contains( 'is-success' ) ).toBe( true );
	} );

	it( 'falls back inline when redirect navigation throws or when inlineStatus is requested', () => {
		const form = buildForm( `<form data-pwforms-form data-form-id="42">
			<div class="pwforms-form__content"><input name="name" value="" /><button type="submit">Send</button></div>
			<p data-pwforms-message></p>
		</form>` );
		form.querySelector( 'input' ).value = 'Ada';
		setPending( form, true );
		navigator.go = jest.fn( () => {
			throw new Error( 'Navigation failed' );
		} );

		showConfirmation( form, { redirect_url: '/thanks/' } );
		const status = form.querySelector( '[data-pwforms-message]' );
		expect( navigator.go ).toHaveBeenCalledWith( '/thanks/' );
		expect( form.getAttribute( 'aria-busy' ) ).toBe( 'false' );
		expect( form.querySelector( 'button' ).disabled ).toBe( false );
		expect( form.querySelector( 'input' ).value ).toBe( '' );
		expect( status.classList.contains( 'is-success' ) ).toBe( true );
		expect( document.activeElement ).toBe( status );

		const inlineForm = buildForm( '<form><input name="name" value="Ada" /><p data-pwforms-message></p></form>' );
		navigator.go = assignMock;
		showConfirmation( inlineForm, { inlineStatus: true } );
		expect( inlineForm.querySelector( '[data-pwforms-message]' ).classList.contains( 'is-success' ) ).toBe( true );
		expect( assignMock ).not.toHaveBeenCalled();
	} );

	it( 'shows API errors without resetting values and attaches submit listeners idempotently', async () => {
		fetchMock.mockReturnValueOnce( mockFetchError( { message: 'Submission rejected.' }, 400 ) );
		const form = buildForm( '<form data-pwforms-form data-form-id="7"><input name="email" value="" /><button type="submit">Send</button><p data-pwforms-message></p></form>' );
		const input = form.querySelector( 'input' );
		input.value = 'not-an-email';

		bindForm( form );
		bindForm( form );
		await submitForm( form );
		await flushFrontend();

		const message = form.querySelector( '[data-pwforms-message]' );
		expect( form.dataset.pwformsBound ).toBe( 'true' );
		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
		expect( input.value ).toBe( 'not-an-email' );
		expect( message.textContent ).toBe( 'Submission rejected.' );
		expect( message.classList.contains( 'is-error' ) ).toBe( true );
		expect( document.activeElement ).toBe( message );
	} );

	it( 'scopes duplicate error/help IDs per instance, preserves authored error-like IDs, and renders __proto__ errors', () => {
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="7" data-pwforms-instance="pwforms-7-1">
				<input name="email" data-pwforms-type="date" aria-describedby="checkout-error-email pwforms-checkout-error-email pwforms-7-2-error-email pwforms-help-email pwforms-error-email" aria-invalid="false" />
				<span id="checkout-error-email">Authored</span>
				<span id="pwforms-checkout-error-email">Namespaced</span>
				<span id="pwforms-help-email" class="screen-reader-text">Format</span>
				<span id="pwforms-error-email" class="pwforms-field__error" data-pwforms-error-for="email" hidden></span>
				<span aria-describedby="pwforms-help-email"></span>
			</form>
			<form data-pwforms-form data-form-id="7" data-pwforms-instance="pwforms-7-2">
				<input name="email" data-pwforms-type="date" aria-describedby="pwforms-help-email pwforms-error-email" aria-invalid="false" />
				<span id="pwforms-help-email" class="screen-reader-text">Format</span>
				<span id="pwforms-error-email" class="pwforms-field__error" data-pwforms-error-for="email" hidden></span>
			</form>`;
		const [ first, second ] = document.querySelectorAll( 'form' );

		scopeFieldErrorIds( first );
		scopeFieldErrorIds( first );
		scopeFieldErrorIds( second );
		applyFieldErrors( second, { email: 'Second form only' } );

		expect( first.querySelector( '.screen-reader-text' ).id ).toBe( 'pwforms-7-1-help-email' );
		expect( second.querySelector( '.screen-reader-text' ).id ).toBe( 'pwforms-7-2-help-email' );
		expect( first.querySelector( 'input' ).getAttribute( 'aria-describedby' ) ).toBe(
			'checkout-error-email pwforms-checkout-error-email pwforms-7-1-help-email pwforms-7-1-error-email'
		);
		expect( first.querySelector( 'span[aria-describedby]' ).getAttribute( 'aria-describedby' ) ).toBe( 'pwforms-7-1-help-email' );
		expect( first.querySelector( '.pwforms-field__error' ).hidden ).toBe( true );
		expect( second.querySelector( '.pwforms-field__error' ).textContent ).toBe( 'Second form only' );

		const protoForm = buildForm( `<form data-pwforms-form data-form-id="7" data-pwforms-instance="pwforms-7-1">
			<input name="__proto__" aria-describedby="pwforms-error-__proto__" />
			<div id="pwforms-error-__proto__" class="pwforms-field__error" data-pwforms-error-for="__proto__" hidden></div>
			<div data-pwforms-validation-message></div>
		</form>` );
		bindForm( protoForm );
		reportFormErrors( protoForm, JSON.parse( '{"__proto__":["Legacy error"]}' ), 'Fix field' );
		expect( protoForm.querySelector( '[data-pwforms-error-for]' ).textContent ).toBe( 'Legacy error' );
		expect( protoForm.querySelector( '[data-pwforms-validation-message]' ).textContent ).toContain( 'Legacy error' );
	} );

	it( 'resets unpaged and one-page forms to authored defaults, preserves on cancel, and ignores reset while pending', () => {
		const form = buildForm( `<form data-pwforms-form data-form-id="7">
			<p class="is-error" data-pwforms-message>Wrong</p>
			<input name="name" value="Authored name" aria-invalid="true" />
			<textarea name="message">Authored message</textarea>
			<input type="checkbox" name="topics[]" value="alpha" checked /><input type="checkbox" name="topics[]" value="beta" />
			<input type="radio" name="plan" value="basic" checked /><input type="radio" name="plan" value="pro" />
			<select name="country"><option value="ch" selected>CH</option><option value="de">DE</option></select>
			<span class="pwforms-field__error">Wrong</span>
			<button type="submit" class="is-busy">Send</button>
			<button type="reset" data-pwforms-action="reset">Reset</button>
		</form>` );
		const nameInput = form.querySelector( '[name="name"]' );
		const resetBtn = form.querySelector( '[data-pwforms-action="reset"]' );
		nameInput.value = 'Changed';
		form.querySelector( '[name="message"]' ).value = 'Changed';
		form.querySelector( '[value="alpha"]' ).checked = false;
		form.querySelector( '[value="beta"]' ).checked = true;
		form.querySelector( '[value="basic"]' ).checked = false;
		form.querySelector( '[value="pro"]' ).checked = true;
		form.querySelector( 'select' ).value = 'de';
		form.querySelector( '.pwforms-field__error' ).hidden = false;
		bindForm( form );

		nameInput.focus();
		window.confirm.mockReturnValueOnce( false );
		resetBtn.dispatchEvent( new window.MouseEvent( 'pointerdown', { bubbles: true } ) );
		resetBtn.focus();
		resetBtn.dispatchEvent( new window.MouseEvent( 'click', { bubbles: true, cancelable: true, detail: 1 } ) );
		expect( nameInput.value ).toBe( 'Changed' );
		expect( document.activeElement ).toBe( nameInput );

		window.confirm.mockReturnValueOnce( false );
		resetBtn.focus();
		resetBtn.dispatchEvent( new window.MouseEvent( 'click', { bubbles: true, cancelable: true, detail: 0 } ) );
		expect( document.activeElement ).toBe( resetBtn );

		resetBtn.click();
		expect( nameInput.value ).toBe( 'Authored name' );
		expect( form.querySelector( '[name="message"]' ).value ).toBe( 'Authored message' );
		expect( form.querySelector( '[value="alpha"]' ).checked ).toBe( true );
		expect( form.querySelector( '[value="beta"]' ).checked ).toBe( false );
		expect( form.querySelector( '[value="basic"]' ).checked ).toBe( true );
		expect( form.querySelector( 'select' ).value ).toBe( 'ch' );
		expect( form.querySelector( '.pwforms-field__error' ).hidden ).toBe( true );
		expect( nameInput.getAttribute( 'aria-invalid' ) ).toBe( 'false' );
		expect( form.querySelector( '[data-pwforms-message]' ).textContent ).toBe( '' );
		expect( form.querySelector( 'button[type="submit"]' ).classList.contains( 'is-busy' ) ).toBe( false );
		expect( window.confirm ).toHaveBeenCalledTimes( 3 );
		expect( fetchMock ).not.toHaveBeenCalled();

		fetchMock.mockReturnValueOnce( new Promise( () => {} ) );
		nameInput.value = 'In flight';
		form.dispatchEvent( new Event( 'submit', { bubbles: true, cancelable: true } ) );
		resetBtn.dispatchEvent( new window.MouseEvent( 'click', { bubbles: true, cancelable: true } ) );
		expect( nameInput.value ).toBe( 'In flight' );
		expect( window.confirm ).toHaveBeenCalledTimes( 3 );
	} );

	it( 'maps server field_errors, focuses summary, and clears errors before successful resubmit', async () => {
		fetchMock
			.mockReturnValueOnce(
				mockFetchError( {
					message: 'Validation failed.',
					data: { field_errors: { email: [ 'Bad email' ], name: [ 'Required' ] } },
				} )
			)
			.mockReturnValueOnce( mockFetchResponse( { success: true, confirmation: { redirect_url: '' } } ) );
		const form = validatedForm();
		const summary = form.querySelector( '[data-pwforms-validation-message]' );
		const scrollSpy = jest.fn();
		summary.scrollIntoView = scrollSpy;
		bindForm( form );

		await submitForm( form );
		await flushFrontend();

		const emailError = form.querySelector( '#pwforms-error-email' );
		expect( emailError.textContent ).toBe( 'Bad email' );
		expect( emailError.hidden ).toBe( false );
		expect( form.querySelector( '#pwforms-error-name' ).textContent ).toBe( 'Required' );
		expect( form.querySelector( '[name="email"]' ).getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( document.activeElement ).toBe( summary );
		expect( scrollSpy ).toHaveBeenCalledWith( { behavior: 'smooth', block: 'start' } );
		expect( summary.classList.contains( 'is-error' ) ).toBe( true );

		await submitForm( form );
		await flushFrontend();
		expect( emailError.hidden ).toBe( true );
		expect( emailError.textContent ).toBe( '' );
		expect( form.querySelector( '[name="email"]' ).getAttribute( 'aria-invalid' ) ).toBe( 'false' );
	} );

	it( 'ignores native constraint validity, applies fieldset errors, and clears field errors', () => {
		const form = validatedForm();
		const email = form.querySelector( '[name="email"]' );
		form.checkValidity = jest.fn( () => false );
		email.checkValidity = jest.fn( () => false );
		Object.defineProperty( email, 'validity', { configurable: true, value: { valid: false, valueMissing: true } } );
		form.reportValidity = jest.fn();
		fetchMock.mockReturnValueOnce( mockFetchResponse( { success: true, confirmation: { redirect_url: '' } } ) );

		bindForm( form );
		form.dispatchEvent( new Event( 'submit', { bubbles: true, cancelable: true } ) );
		expect( form.reportValidity ).not.toHaveBeenCalled();
		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
		expect( collectClientErrors( form ) ).toEqual( {} );

		const fieldsetForm = buildForm( `<form>
			<fieldset class="pwforms-field" aria-invalid="false" aria-describedby="pwforms-error-plan">
				<input type="radio" name="plan" value="pro" />
				<span class="pwforms-field__error" id="pwforms-error-plan" role="alert" hidden></span>
			</fieldset>
		</form>` );
		const firstInvalid = applyFieldErrors( fieldsetForm, { plan: 'Pick one' } );
		expect( fieldsetForm.querySelector( 'fieldset' ).getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( fieldsetForm.querySelector( '#pwforms-error-plan' ).hidden ).toBe( false );
		expect( firstInvalid ).toBe( fieldsetForm.querySelector( '[name="plan"]' ) );

		clearFieldErrors( fieldsetForm );
		expect( fieldsetForm.querySelector( '#pwforms-error-plan' ).hidden ).toBe( true );
		expect( fieldsetForm.querySelector( 'fieldset' ).getAttribute( 'aria-invalid' ) ).toBe( 'false' );
	} );

	it( 'scopes pending/message state per form, preserves pre-pending disabled buttons, and captures late actions', () => {
		document.body.innerHTML = `
			<form>
				<button type="submit">Submit</button>
				<button type="button" data-pwforms-action="previous" disabled>Back</button>
				<p data-pwforms-message></p>
			</form>
			<form><button type="submit">Other</button><p data-pwforms-message></p></form>`;
		const [ first, second ] = document.querySelectorAll( 'form' );

		setPending( first, true );
		setMessage( first, 'Sent' );
		expect( first.getAttribute( 'aria-busy' ) ).toBe( 'true' );
		expect( first.querySelector( 'button[type="submit"]' ).disabled ).toBe( true );
		expect( second.querySelector( 'button' ).disabled ).toBe( false );
		expect( second.querySelector( '[data-pwforms-message]' ).textContent ).toBe( '' );

		first.insertAdjacentHTML( 'beforeend', '<button type="button" data-pwforms-action="next">Next</button>' );
		const lateNext = first.querySelector( '[data-pwforms-action="next"]' );
		setPending( first, true );
		expect( lateNext.disabled ).toBe( true );

		setPending( first, false );
		expect( first.getAttribute( 'aria-busy' ) ).toBe( 'false' );
		expect( first.querySelector( 'button[type="submit"]' ).disabled ).toBe( false );
		expect( first.querySelector( '[data-pwforms-action="previous"]' ).disabled ).toBe( true );
		expect( lateNext.disabled ).toBe( false );
	} );

	it( 'focuses revealed headings, skips blank headings, and focuses first control on Reset', () => {
		document.body.innerHTML = '<section><h2>Second step</h2><input name="email" /></section>';
		let section = document.querySelector( 'section' );
		expect( focusRevealedPage( section ) ).toBe( section.querySelector( 'h2' ) );
		expect( section.querySelector( 'h2' ).getAttribute( 'tabindex' ) ).toBe( '-1' );

		document.body.innerHTML = '<section><h2></h2><input name="email" /></section>';
		section = document.querySelector( 'section' );
		expect( focusRevealedPage( section ) ).toBe( section.querySelector( 'input' ) );
		expect( section.querySelector( 'h2' ).hasAttribute( 'tabindex' ) ).toBe( false );

		document.body.innerHTML = '<section><h2>First</h2><input name="email" /><button>Go</button></section>';
		section = document.querySelector( 'section' );
		expect( focusFirstControl( section ) ).toBe( section.querySelector( 'input' ) );
	} );
} );
