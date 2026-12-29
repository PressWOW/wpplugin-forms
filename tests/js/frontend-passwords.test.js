import {
	bindForm,
	bindFormulaState,
	navigator,
	serializeForm,
} from '../../src/js/frontend/index';
import {
	buildForm,
	dispatchInput,
	flushFrontend,
	installFetchMock,
	mockFetchError,
	mockFetchResponse,
	parseFetchCall,
	submitForm,
} from './helpers/frontend-dom';

const fieldDesc = ( key, inputType, page, extra = {} ) => ( {
	key,
	label: key,
	type: 'textfield',
	inputType,
	position: page,
	page,
	defaultValue: '',
	authoredDefault: '',
	calculated: false,
	dependencies: [],
	compiledValidationRules: [],
	...extra,
} );

const pageHtml = ( index, fields, last = false ) => `
	<div class="pwforms-page" data-page-index="${ index }">
		<div class="pwforms-page__content">
			${ fields
				.map(
					( f ) => `<label class="pwforms-field">
						<input type="${ f.type }" name="${ f.key }" value="" autocomplete="off" />
						<span data-pwforms-error-for="${ f.key }" class="pwforms-field__error" hidden></span>
					</label>`
				)
				.join( '' ) }
			<div data-pwforms-validation-message></div>
			<button type="button" data-pwforms-action="previous">Back</button>
			${
				last
					? '<button type="submit" data-pwforms-action="submit">Send</button>'
					: '<button type="button" data-pwforms-action="next">Next</button>'
			}
		</div>
	</div>`;

const pwForm = ( descriptors, pages ) =>
	buildForm( `
		<form class="pwforms-form" data-pwforms-form data-form-id="42" data-pwforms-instance="instance-1">
			<div class="pwforms-form__content">${ pages.join( '' ) }</div>
			<p data-pwforms-message></p>
			<script type="application/json" data-pwforms-schema>${ JSON.stringify( descriptors ) }</script>
		</form>` );

describe( 'transient Password controller', () => {
	let fetchMock;

	beforeEach( () => {
		fetchMock = installFetchMock();
		window.confirm = jest.fn( () => true );
		window.history.replaceState( {}, '', '/password-test/' );
		window.localStorage.clear();
		window.sessionStorage.clear();
		navigator.go = jest.fn();
	} );

	it( 'excludes Password from ordinary serialization/formulas and transmits verbatim in sensitive_values', async () => {
		const secret = '  pa\u0308ss  ';
		const form = pwForm(
			[
				fieldDesc( 'name', 'text', 0, { position: 0 } ),
				fieldDesc( 'password', 'password', 0, { position: 1 } ),
			],
			[ pageHtml( 0, [ { key: 'name', type: 'text' }, { key: 'password', type: 'password' } ], true ) ]
		);
		form.querySelector( '[name="name"]' ).value = 'Ada';
		form.querySelector( '[name="password"]' ).value = secret;
		fetchMock.mockReturnValueOnce( mockFetchResponse( { success: true, confirmation: { redirect_url: '/thanks/' } } ) );

		const formulaState = bindFormulaState( form );
		bindForm( form );
		await submitForm( form );
		await flushFrontend();

		expect( serializeForm( form ) ).toEqual( { name: 'Ada' } );
		expect( formulaState.values.get( 'password' ) ).toBe( '' );
		expect( formulaState.expressionValues.get( 'password' ) ).toBe( '' );
		expect( parseFetchCall( fetchMock, 0 ).data ).toEqual(
			expect.objectContaining( { values: { name: 'Ada' }, sensitive_values: { password: secret } } )
		);
		expect( form.querySelector( '[name="password"]' ).value ).toBe( '' );
	} );

	it.each( [
		[ 'disabled', ( el ) => ( el.disabled = true ) ],
		[ 'directly hidden', ( el ) => ( el.hidden = true ) ],
		[ 'aria-hidden', ( el ) => el.setAttribute( 'aria-hidden', 'true' ) ],
	] )( 'deletes a captured Password before submit when control becomes %s', async ( _label, makeIneligible ) => {
		const form = pwForm( [ fieldDesc( 'password', 'password', 0 ) ], [ pageHtml( 0, [ { key: 'password', type: 'password' } ], true ) ] );
		fetchMock.mockReturnValueOnce( mockFetchError( { message: 'Retain' } ) );
		bindForm( form );
		const password = form.querySelector( '[name="password"]' );
		dispatchInput( password, 'captured-then-hidden' );
		makeIneligible( password );

		await submitForm( form );
		await flushFrontend();

		expect( parseFetchCall( fetchMock, 0 ).data ).toEqual(
			expect.objectContaining( { values: {}, sensitive_values: {} } )
		);
		expect( password.value ).toBe( '' );
	} );

	it( 'validates Equals against a later same-page Password and revalidates on input', () => {
		const equalsPassword = {
			id: 'equals-password',
			type: 'equals_field',
			predicate: '=equals(%value%, %pwdep_70617373776f7264%, false)',
			message: 'Must match.',
			dependencies: [ 'password' ],
		};
		const form = pwForm(
			[
				fieldDesc( 'confirmation', 'text', 0, { position: 0, compiledValidationRules: [ equalsPassword ] } ),
				fieldDesc( 'password', 'password', 0, { position: 1 } ),
			],
			[ pageHtml( 0, [ { key: 'confirmation', type: 'text' }, { key: 'password', type: 'password' } ], true ) ]
		);
		bindForm( form );
		form.querySelector( '[name="confirmation"]' ).value = 'exact';
		form.querySelector( '[name="password"]' ).value = 'wrong';
		form.dispatchEvent( new Event( 'submit', { bubbles: true, cancelable: true } ) );
		expect( fetchMock ).not.toHaveBeenCalled();

		dispatchInput( form.querySelector( '[name="password"]' ), 'exact' );
		expect( form.querySelector( '[data-pwforms-error-for="confirmation"]' ).hidden ).toBe( true );
	} );

	it( 'transmits current & prior-route Passwords across multi-page PATCH/complete and validates later pages against them', async () => {
		const equalsRule = {
			id: 'prev-pw',
			type: 'equals_field',
			predicate: '=equals(%value%, %pwdep_66697273745f70617373776f7264%, false)',
			message: 'Must match.',
			dependencies: [ 'first_password' ],
		};
		const page1Fields = [
			{ key: 'confirm_first', type: 'text' },
			{ key: 'final_password', type: 'password' },
		];
		const form = pwForm(
			[
				fieldDesc( 'first_password', 'password', 0, { position: 0 } ),
				fieldDesc( 'confirm_first', 'text', 1, { position: 1, compiledValidationRules: [ equalsRule ] } ),
				fieldDesc( 'final_password', 'password', 1, { position: 2 } ),
			],
			[ pageHtml( 0, [ { key: 'first_password', type: 'password' } ] ), pageHtml( 1, page1Fields, true ) ]
		);
		fetchMock
			.mockReturnValueOnce( mockFetchResponse( { response_id: 9, token: 'tok', visible_page_indexes: [ 0, 1 ] } ) )
			.mockReturnValueOnce(
				mockFetchResponse( {
					next_page_index: 1,
					next_page_html: pageHtml( 1, page1Fields, true ),
					is_last_page: false,
					visible_page_indexes: [ 0, 1 ],
					page_history: [ 0 ],
				} )
			)
			.mockReturnValueOnce( mockFetchResponse( { is_last_page: true, visible_page_indexes: [ 0, 1 ], page_history: [ 0, 1 ] } ) )
			.mockReturnValueOnce( mockFetchResponse( { success: true, confirmation: { redirect_url: '/thanks/' } } ) );

		bindForm( form );
		const first = form.querySelector( '[name="first_password"]' );
		first.value = ' pa\u0308ss ';
		form.querySelector( '[data-page-index="0"] [data-pwforms-action="next"]' ).click();
		await flushFrontend();

		expect( parseFetchCall( fetchMock, 1 ).data ).toEqual( {
			page_index: 0,
			values: {},
			sensitive_values: { first_password: ' pa\u0308ss ' },
			touched_fields: [],
		} );
		expect( first.value ).toBe( ' pa\u0308ss ' );
		expect( first.getAttribute( 'value' ) ).toBe( '' );

		form.querySelector( '[name="confirm_first"]' ).value = ' pa\u0308ss ';
		form.querySelector( '[name="final_password"]' ).value = 'final';
		await submitForm( form );
		await flushFrontend();

		expect( parseFetchCall( fetchMock, 2 ).data.sensitive_values ).toEqual( {
			first_password: ' pa\u0308ss ',
			final_password: 'final',
		} );
		expect( parseFetchCall( fetchMock, 3 ).data ).toEqual( {
			sensitive_values: { first_password: ' pa\u0308ss ', final_password: 'final' },
		} );
	} );

	it( 'ignores future-page autofill and prunes forward Passwords on authoritative route revisit', async () => {
		const nextResp = {
			next_page_index: 1,
			next_page_html: pageHtml( 1, [ { key: 'future_password', type: 'password' } ], true ),
			is_last_page: false,
			visible_page_indexes: [ 0, 1 ],
			page_history: [ 0 ],
		};
		const form = pwForm(
			[
				fieldDesc( 'choice', 'text', 0, { position: 0 } ),
				fieldDesc( 'future_password', 'password', 1, { position: 1 } ),
			],
			[
				pageHtml( 0, [ { key: 'choice', type: 'text' } ] ),
				pageHtml( 1, [ { key: 'future_password', type: 'password' } ], true ),
			]
		);
		form.querySelector( '[name="future_password"]' ).value = 'autofilled';
		fetchMock
			.mockReturnValueOnce( mockFetchResponse( { response_id: 11, token: 'tok' } ) )
			.mockReturnValueOnce( mockFetchResponse( nextResp ) )
			.mockReturnValueOnce( mockFetchResponse( nextResp ) );

		bindForm( form );
		form.querySelector( '[data-page-index="0"] [data-pwforms-action="next"]' ).click();
		await flushFrontend();
		expect( parseFetchCall( fetchMock, 1 ).data.sensitive_values ).toEqual( {} );

		const future = form.querySelector( '[name="future_password"]' );
		dispatchInput( future, 'visited' );
		form.querySelector( '[data-page-index="1"] [data-pwforms-action="previous"]' ).click();
		expect( future.value ).toBe( 'visited' );

		form.querySelector( '[data-page-index="0"] [data-pwforms-action="next"]' ).click();
		await flushFrontend();
		expect( form.querySelector( '[name="future_password"]' ).value ).toBe( '' );
		expect( form.querySelector( '[name="future_password"]' ).defaultValue ).toBe( '' );
	} );

	it( 'retains Password on failure and clears it on reset, success, pagehide, and detach', async () => {
		const make = () =>
			pwForm( [ fieldDesc( 'password', 'password', 0 ) ], [ pageHtml( 0, [ { key: 'password', type: 'password' } ], true ) ] );

		let form = make();
		fetchMock.mockReturnValueOnce( mockFetchError( { message: 'Failed' } ) );
		bindForm( form );
		form.querySelector( '[name="password"]' ).value = 'keep';
		await submitForm( form );
		await flushFrontend();
		expect( form.querySelector( '[name="password"]' ).value ).toBe( 'keep' );

		const reset = document.createElement( 'button' );
		reset.type = 'reset';
		reset.dataset.pwformsAction = 'reset';
		form.append( reset );
		reset.click();
		expect( form.querySelector( '[name="password"]' ).value ).toBe( '' );

		form = make();
		fetchMock.mockReturnValueOnce( mockFetchResponse( { success: true, confirmation: { redirect_url: '' } } ) );
		bindForm( form );
		form.querySelector( '[name="password"]' ).value = 'terminal';
		await submitForm( form );
		await flushFrontend();
		expect( form.querySelector( '[name="password"]' ).value ).toBe( '' );

		form = make();
		bindForm( form );
		form.querySelector( '[name="password"]' ).value = 'pagehide';
		window.dispatchEvent( new Event( 'pagehide' ) );
		expect( form.querySelector( '[name="password"]' ).value ).toBe( '' );

		form = make();
		bindForm( form );
		const detached = form.querySelector( '[name="password"]' );
		detached.value = 'detached';
		form.remove();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		expect( detached.value ).toBe( '' );
	} );

	it( 'isolates identical form IDs, keeps secrets out of DOM/storage/history, and dedupes pending submits', () => {
		const descriptors = [ fieldDesc( 'password', 'password', 0 ) ];
		document.body.innerHTML = [ 'one', 'two' ]
			.map(
				( inst ) => `<form data-pwforms-form data-form-id="42" data-pwforms-instance="${ inst }">
					<div class="pwforms-form__content"><input type="password" name="password" value="" /><button type="submit">Send</button></div>
					<p data-pwforms-message></p>
					<script type="application/json" data-pwforms-schema>${ JSON.stringify( descriptors ) }</script>
				</form>`
			)
			.join( '' );
		const forms = Array.from( document.querySelectorAll( 'form' ) );
		forms.forEach( bindForm );
		forms[ 0 ].querySelector( 'input' ).value = 'alpha-secret';
		forms[ 1 ].querySelector( 'input' ).value = 'beta-secret';
		fetchMock.mockReturnValue( new Promise( () => {} ) );

		forms[ 0 ].dispatchEvent( new Event( 'submit', { bubbles: true, cancelable: true } ) );
		forms[ 0 ].dispatchEvent( new Event( 'submit', { bubbles: true, cancelable: true } ) );

		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
		expect( parseFetchCall( fetchMock, 0 ).data.sensitive_values ).toEqual( { password: 'alpha-secret' } );
		expect( document.documentElement.outerHTML ).not.toContain( 'alpha-secret' );
		expect( JSON.stringify( window.history.state ) ).not.toContain( 'alpha-secret' );
		expect( JSON.stringify( window.localStorage ) ).not.toContain( 'alpha-secret' );
		expect( JSON.stringify( window.sessionStorage ) ).not.toContain( 'alpha-secret' );
	} );
} );
