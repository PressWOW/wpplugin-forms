/**
 * Password values remain transient in the frontend controller.
 *
 * @package
 */

import apiFetch from '@wordpress/api-fetch';
import {
	bindForm,
	bindFormulaState,
	navigator,
	serializeForm,
} from '../../src/js/frontend/index';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/i18n', () => ( {
	__: ( text ) => text,
} ) );

const flush = () => new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

const passwordDescriptor = ( key, page, extra = {} ) => ( {
	key,
	label: key,
	type: 'textfield',
	inputType: 'password',
	position: page,
	page,
	defaultValue: '',
	authoredDefault: '',
	calculated: false,
	dependencies: [],
	compiledValidationRules: [],
	...extra,
} );

const textDescriptor = ( key, page, extra = {} ) => ( {
	key,
	label: key,
	type: 'textfield',
	inputType: 'text',
	position: page,
	page,
	defaultValue: '',
	authoredDefault: '',
	calculated: false,
	dependencies: [],
	compiledValidationRules: [],
	...extra,
} );

const pageMarkup = ( index, fields, last = false ) => `
	<div class="pwforms-page" data-page-index="${ index }">
		<div class="pwforms-page__content">
			${ fields
				.map(
					( field ) => `<label class="pwforms-field">
						<input type="${ field.type }" name="${ field.key }" value="" autocomplete="off" />
						<span data-pwforms-error-for="${ field.key }" class="pwforms-field__error" hidden></span>
					</label>`
				)
				.join( '' ) }
			<div data-pwforms-validation-message></div>
			${
				last
					? '<button type="button" data-pwforms-action="previous">Back</button><button type="submit" data-pwforms-action="submit">Send</button>'
					: '<button type="button" data-pwforms-action="previous">Back</button><button type="button" data-pwforms-action="next">Next</button>'
			}
		</div>
	</div>`;

const buildForm = ( descriptors, pages ) => {
	document.body.innerHTML = `
		<form data-pwforms-form data-form-id="42" data-pwforms-instance="instance-1">
			<div class="pwforms-form__content">${ pages.join( '' ) }</div>
			<p data-pwforms-message></p>
			<script type="application/json" data-pwforms-schema>${ JSON.stringify(
				descriptors
			) }</script>
		</form>`;
	return document.querySelector( 'form' );
};

const replacementPage = ( index, fields, last = true ) =>
	pageMarkup( index, fields, last );

describe( 'transient Password controller', () => {
	beforeEach( () => {
		document.body.innerHTML = '';
		apiFetch.mockReset();
		window.confirm = jest.fn( () => true );
		window.history.replaceState( {}, '', '/password-test/' );
		window.localStorage.clear();
		window.sessionStorage.clear();
		navigator.go = jest.fn();
	} );

	it( 'excludes Password from ordinary serialization and formula values while sending the exact direct value separately', async () => {
		const secret = '  pa\u0308ss  ';
		const descriptors = [
			textDescriptor( 'name', 0, { position: 0 } ),
			passwordDescriptor( 'password', 0, { position: 1 } ),
		];
		const form = buildForm( descriptors, [
			pageMarkup(
				0,
				[
					{ key: 'name', type: 'text' },
					{ key: 'password', type: 'password' },
				],
				true
			),
		] );
		form.querySelector( '[name="name"]' ).value = 'Ada';
		form.querySelector( '[name="password"]' ).value = secret;
		apiFetch.mockResolvedValueOnce( {
			success: true,
			confirmation: { redirect_url: '/thanks/' },
		} );

		const formulaState = bindFormulaState( form );
		bindForm( form );
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flush();

		expect( serializeForm( form ) ).toEqual( { name: 'Ada' } );
		expect( formulaState.values.get( 'password' ) ).toBe( '' );
		expect( formulaState.expressionValues.get( 'password' ) ).toBe( '' );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual(
			expect.objectContaining( {
				values: { name: 'Ada' },
				sensitive_values: { password: secret },
			} )
		);
		expect( form.querySelector( '[name="password"]' ).value ).toBe( '' );
	} );

	it.each( [
		[ 'disabled', ( control ) => ( control.disabled = true ) ],
		[ 'directly hidden', ( control ) => ( control.hidden = true ) ],
		[
			'control aria-hidden',
			( control ) => control.setAttribute( 'aria-hidden', 'true' ),
		],
	] )(
		'deletes a captured Password before direct transmission when its control becomes %s',
		async ( _label, makeIneligible ) => {
			const descriptors = [ passwordDescriptor( 'password', 0 ) ];
			const form = buildForm( descriptors, [
				pageMarkup(
					0,
					[ { key: 'password', type: 'password' } ],
					true
				),
			] );
			apiFetch.mockRejectedValueOnce( { message: 'Retain the form.' } );
			bindForm( form );
			const password = form.querySelector( '[name="password"]' );
			password.value = 'captured-then-hidden';
			password.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			makeIneligible( password );

			form.dispatchEvent(
				new Event( 'submit', { bubbles: true, cancelable: true } )
			);
			await flush();

			expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual(
				expect.objectContaining( {
					values: {},
					sensitive_values: {},
				} )
			);
			expect( password.value ).toBe( '' );
		}
	);

	it( 'validates an Equals rule against a later same-page Password and revalidates the dependency', async () => {
		const equalsPassword = {
			id: 'equals-password',
			type: 'equals_field',
			predicate: '=equals(%value%, %pwdep_70617373776f7264%, false)',
			message: 'Must match.',
			dependencies: [ 'password' ],
		};
		const descriptors = [
			textDescriptor( 'confirmation', 0, {
				position: 0,
				compiledValidationRules: [ equalsPassword ],
			} ),
			passwordDescriptor( 'password', 0, { position: 1 } ),
		];
		const form = buildForm( descriptors, [
			pageMarkup(
				0,
				[
					{ key: 'confirmation', type: 'text' },
					{ key: 'password', type: 'password' },
				],
				true
			),
		] );
		bindForm( form );
		form.querySelector( '[name="confirmation"]' ).value = 'exact';
		form.querySelector( '[name="password"]' ).value = 'wrong';
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		expect( apiFetch ).not.toHaveBeenCalled();

		const password = form.querySelector( '[name="password"]' );
		password.value = 'exact';
		password.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect(
			form.querySelector( '[data-pwforms-error-for="confirmation"]' )
				.hidden
		).toBe( true );
	} );

	it( 'sends current and authoritative prior-route Passwords, restores through back/replacement, and applies final PATCH state before completion', async () => {
		const descriptors = [
			passwordDescriptor( 'first_password', 0, { position: 0 } ),
			passwordDescriptor( 'final_password', 1, { position: 1 } ),
		];
		const form = buildForm( descriptors, [
			pageMarkup( 0, [ { key: 'first_password', type: 'password' } ] ),
			pageMarkup(
				1,
				[ { key: 'final_password', type: 'password' } ],
				true
			),
		] );
		apiFetch
			.mockResolvedValueOnce( {
				response_id: 9,
				token: 'token',
				visible_page_indexes: [ 0, 1 ],
			} )
			.mockResolvedValueOnce( {
				next_page_index: 1,
				next_page_html: replacementPage(
					1,
					[ { key: 'final_password', type: 'password' } ],
					true
				),
				is_last_page: false,
				visible_page_indexes: [ 0, 1 ],
				page_history: [ 0 ],
			} )
			.mockResolvedValueOnce( {
				is_last_page: true,
				visible_page_indexes: [ 0, 1 ],
				page_history: [ 0, 1 ],
			} )
			.mockResolvedValueOnce( {
				success: true,
				confirmation: { redirect_url: '/thanks/' },
			} );
		bindForm( form );
		const first = form.querySelector( '[name="first_password"]' );
		first.value = ' first ';
		form.querySelector(
			'[data-page-index="0"] [data-pwforms-action="next"]'
		).click();
		await flush();

		expect( apiFetch.mock.calls[ 1 ][ 0 ].data ).toEqual( {
			page_index: 0,
			values: {},
			sensitive_values: { first_password: ' first ' },
			touched_fields: [],
		} );
		expect( first.value ).toBe( ' first ' );
		expect( first.getAttribute( 'value' ) ).toBe( '' );
		const final = form.querySelector( '[name="final_password"]' );
		final.value = 'final';
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flush();

		expect( apiFetch.mock.calls[ 2 ][ 0 ].data.sensitive_values ).toEqual( {
			first_password: ' first ',
			final_password: 'final',
		} );
		expect( apiFetch.mock.calls[ 3 ][ 0 ].data ).toEqual( {
			sensitive_values: {
				first_password: ' first ',
				final_password: 'final',
			},
		} );
	} );

	it( 'validates a later page against an exact previous-route Password', async () => {
		const descriptors = [
			passwordDescriptor( 'password', 0, { position: 0 } ),
			textDescriptor( 'confirmation', 1, {
				position: 1,
				compiledValidationRules: [
					{
						id: 'previous-password',
						type: 'equals_field',
						predicate:
							'=equals(%value%, %pwdep_70617373776f7264%, false)',
						message: 'Must match.',
						dependencies: [ 'password' ],
					},
				],
			} ),
		];
		const form = buildForm( descriptors, [
			pageMarkup( 0, [ { key: 'password', type: 'password' } ] ),
			pageMarkup( 1, [ { key: 'confirmation', type: 'text' } ], true ),
		] );
		apiFetch
			.mockResolvedValueOnce( { response_id: 10, token: 'token' } )
			.mockResolvedValueOnce( {
				next_page_index: 1,
				next_page_html: replacementPage(
					1,
					[ { key: 'confirmation', type: 'text' } ],
					true
				),
				is_last_page: false,
				visible_page_indexes: [ 0, 1 ],
				page_history: [ 0 ],
			} )
			.mockResolvedValueOnce( {
				is_last_page: true,
				visible_page_indexes: [ 0, 1 ],
				page_history: [ 0, 1 ],
			} )
			.mockResolvedValueOnce( {
				success: true,
				confirmation: { redirect_url: '/thanks/' },
			} );
		bindForm( form );
		form.querySelector( '[name="password"]' ).value = 'pa\u0308ss';
		form.querySelector(
			'[data-page-index="0"] [data-pwforms-action="next"]'
		).click();
		await flush();
		form.querySelector( '[name="confirmation"]' ).value = 'pa\u0308ss';
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flush();

		expect( apiFetch ).toHaveBeenCalledTimes( 4 );
		expect( apiFetch.mock.calls[ 2 ][ 0 ].data.sensitive_values ).toEqual( {
			password: 'pa\u0308ss',
		} );
	} );

	it( 'does not capture a future-page autofill and prunes/blank forward Passwords after an authoritative truncated route', async () => {
		const descriptors = [
			textDescriptor( 'choice', 0, { position: 0 } ),
			passwordDescriptor( 'future_password', 1, { position: 1 } ),
		];
		const form = buildForm( descriptors, [
			pageMarkup( 0, [ { key: 'choice', type: 'text' } ] ),
			pageMarkup(
				1,
				[ { key: 'future_password', type: 'password' } ],
				true
			),
		] );
		form.querySelector( '[name="future_password"]' ).value = 'autofilled';
		apiFetch
			.mockResolvedValueOnce( { response_id: 11, token: 'token' } )
			.mockResolvedValueOnce( {
				next_page_index: 1,
				next_page_html: replacementPage(
					1,
					[ { key: 'future_password', type: 'password' } ],
					true
				),
				is_last_page: false,
				visible_page_indexes: [ 0, 1 ],
				page_history: [ 0 ],
			} )
			.mockResolvedValueOnce( {
				next_page_index: 1,
				next_page_html: replacementPage(
					1,
					[ { key: 'future_password', type: 'password' } ],
					true
				),
				is_last_page: false,
				visible_page_indexes: [ 0, 1 ],
				page_history: [ 0 ],
			} );
		bindForm( form );
		form.querySelector(
			'[data-page-index="0"] [data-pwforms-action="next"]'
		).click();
		await flush();
		expect( apiFetch.mock.calls[ 1 ][ 0 ].data.sensitive_values ).toEqual(
			{}
		);
		const future = form.querySelector( '[name="future_password"]' );
		future.value = 'visited';
		future.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		form.querySelector(
			'[data-page-index="1"] [data-pwforms-action="previous"]'
		).click();
		expect( future.value ).toBe( 'visited' );
		form.querySelector(
			'[data-page-index="0"] [data-pwforms-action="next"]'
		).click();
		await flush();
		expect( form.querySelector( '[name="future_password"]' ).value ).toBe(
			''
		);
		expect(
			form.querySelector( '[name="future_password"]' ).defaultValue
		).toBe( '' );
	} );

	it( 'retains a Password after failure and clears it on reset, terminal success, pagehide, and form teardown', async () => {
		const descriptors = [ passwordDescriptor( 'password', 0 ) ];
		const make = () =>
			buildForm( descriptors, [
				pageMarkup(
					0,
					[ { key: 'password', type: 'password' } ],
					true
				),
			] );
		let form = make();
		apiFetch.mockRejectedValueOnce( { message: 'Failed.' } );
		bindForm( form );
		form.querySelector( '[name="password"]' ).value = 'keep';
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flush();
		expect( form.querySelector( '[name="password"]' ).value ).toBe(
			'keep'
		);

		const reset = document.createElement( 'button' );
		reset.type = 'reset';
		reset.dataset.pwformsAction = 'reset';
		form.append( reset );
		reset.click();
		expect( form.querySelector( '[name="password"]' ).value ).toBe( '' );

		form = make();
		apiFetch.mockResolvedValueOnce( {
			success: true,
			redirect_url: '',
			confirmation: { redirect_url: '' },
		} );
		bindForm( form );
		form.querySelector( '[name="password"]' ).value = 'terminal';
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flush();
		expect( form.querySelector( '[name="password"]' ).value ).toBe( '' );

		form = make();
		bindForm( form );
		form.querySelector( '[name="password"]' ).value = 'pagehide';
		window.dispatchEvent( new Event( 'pagehide' ) );
		expect( form.querySelector( '[name="password"]' ).value ).toBe( '' );

		form = make();
		bindForm( form );
		const detachedPassword = form.querySelector( '[name="password"]' );
		detachedPassword.value = 'detached';
		form.remove();
		await flush();
		expect( detachedPassword.value ).toBe( '' );
	} );

	it( 'isolates identical form IDs, leaves no secret in attributes/storage/history, and suppresses duplicate request sequences', async () => {
		const descriptors = [ passwordDescriptor( 'password', 0 ) ];
		document.body.innerHTML = [ 'one', 'two' ]
			.map(
				(
					instance
				) => `<form data-pwforms-form data-form-id="42" data-pwforms-instance="${ instance }">
					<div class="pwforms-form__content"><input type="password" name="password" value="" /><button type="submit">Send</button></div>
					<p data-pwforms-message></p>
					<script type="application/json" data-pwforms-schema>${ JSON.stringify(
						descriptors
					) }</script>
				</form>`
			)
			.join( '' );
		const forms = Array.from( document.querySelectorAll( 'form' ) );
		forms.forEach( bindForm );
		forms[ 0 ].querySelector( 'input' ).value = 'alpha-secret';
		forms[ 1 ].querySelector( 'input' ).value = 'beta-secret';
		apiFetch.mockReturnValue( new Promise( () => {} ) );
		forms[ 0 ].dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		forms[ 0 ].dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data.sensitive_values ).toEqual( {
			password: 'alpha-secret',
		} );
		expect( document.documentElement.outerHTML ).not.toContain(
			'alpha-secret'
		);
		expect( JSON.stringify( window.history.state ) ).not.toContain(
			'alpha-secret'
		);
		expect( JSON.stringify( window.localStorage ) ).not.toContain(
			'alpha-secret'
		);
		expect( JSON.stringify( window.sessionStorage ) ).not.toContain(
			'alpha-secret'
		);
	} );
} );
