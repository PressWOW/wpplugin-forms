/**
 * PressWOW Forms multi-step (multi-page) controller tests.
 *
 * @package
 */

import apiFetch from '@wordpress/api-fetch';
import {
	bindForm,
	isSameDocumentUrl,
	navigator,
	serializeForm,
	showPage,
} from '../../src/js/frontend/index';

if ( typeof globalThis.CSS === 'undefined' ) {
	globalThis.CSS = {};
}
if ( typeof globalThis.CSS.escape !== 'function' ) {
	globalThis.CSS.escape = ( value ) =>
		String( value ).replace( /[^a-zA-Z0-9_-]/g, '\\$&' );
}

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/i18n', () => ( {
	__: ( text ) => text,
} ) );

const flushPromises = () =>
	new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

const dispatchSubmit = ( form, submitter = null ) => {
	const event = new Event( 'submit', { bubbles: true, cancelable: true } );
	Object.defineProperty( event, 'submitter', { value: submitter } );
	form.dispatchEvent( event );
	return event;
};

const fieldErrorMarkup = ( key ) =>
	`<div class="pwforms-field__error" id="pwforms-error-${ key }" data-pwforms-error-for="${ key }" hidden></div>`;

const validationSummaryMarkup = () =>
	'<div data-pwforms-validation-message role="alert" aria-live="assertive"></div>';

const expectTerminalConfirmation = ( form ) => {
	expect( form.getAttribute( 'aria-busy' ) ).toBe( 'false' );
	expect( form.classList.contains( 'pwforms-form--submitted' ) ).toBe( false );
	expect( form.querySelector( '.pwforms-form__content' ).hidden ).toBe( false );
	expect( form.querySelector( '[data-pwforms-message]' ).classList.contains( 'is-success' ) ).toBe( true );
};

const nextPageHtml = ( index ) =>
	`<div class="pwforms-page" data-page-index="${ index }"><div class="pwforms-page__content"><label class="pwforms-field"><input name="message" /></label><div class="wp-block-buttons"><button type="button" data-pwforms-action="previous">Back</button><button type="submit" data-pwforms-action="submit">Send</button></div></div></div>`;

const conditionalNextPageHtml = ( value = '' ) =>
	nextPageHtml( 1 )
		.replace(
			'data-page-index="1"',
			'data-page-index="1" data-pwforms-condition-id="condition-1"'
		)
		.replace( 'name="message"', `name="field_1" value="${ value }"` );

const buildTwoPageForm = () => {
	document.body.innerHTML = `
		<form data-pwforms-form data-form-id="42" class="pwforms-form">
			<div class="pwforms-form__content">
				<div class="pwforms-page" data-page-index="0">
					<div class="pwforms-page__content">
						<label class="pwforms-field"><input name="name" value="" /></label>
						<div class="wp-block-buttons">
							<button type="button" data-pwforms-action="next">Next</button>
						</div>
					</div>
				</div>
				<div class="pwforms-page" data-page-index="1">
					<div class="pwforms-page__content">
						<label class="pwforms-field"><input name="message" value="" /></label>
						<div class="wp-block-buttons">
							<button type="button" data-pwforms-action="previous">Back</button>
							<button type="submit" data-pwforms-action="submit">Send</button>
						</div>
					</div>
				</div>
			</div>
			<p class="pwforms-form__message" data-pwforms-message aria-live="polite"></p>
		</form>
	`;
	return document.querySelector( 'form' );
};

const buildSinglePageForm = () => {
	document.body.innerHTML = `
		<form data-pwforms-form data-form-id="7" class="pwforms-form">
			<div class="pwforms-form__content">
				<div class="pwforms-page" data-page-index="0">
					<div class="pwforms-page__content">
						<label class="pwforms-field"><input name="name" value="Ada" /></label>
						<button type="submit" data-pwforms-action="submit">Send</button>
					</div>
				</div>
			</div>
			<p class="pwforms-form__message" data-pwforms-message></p>
		</form>
	`;
	return document.querySelector( 'form' );
};

const buildConditionalPagesForm = (
	conditions,
	{ staleProgress = false, semanticLabels = false } = {}
) => {
	const descriptors = [];
	const pages = conditions
		.map( ( source, index ) => {
			const conditionId = source ? `condition-${ index }` : '';
			if ( conditionId ) {
				descriptors.push( {
					id: conditionId,
					source,
					fieldBoundary: 0,
					pageIndex: index,
				} );
			}
			return `<div class="pwforms-page" data-page-index="${ index }"${
				conditionId
					? ` data-pwforms-condition-id="${ conditionId }"`
					: ''
			}${
				semanticLabels
					? ` role="group" tabindex="-1" aria-label="Step ${
							index + 1
					  } of ${
							conditions.length
					  }" data-pwforms-page-label-source="step"`
					: ''
			}>
				<div class="pwforms-page__content">
					<input name="field_${ index }" required />
					<button type="button" data-pwforms-action="previous">Back</button>
					<button type="button" data-pwforms-action="next">Next</button>
					<button type="reset" data-pwforms-action="reset">Reset</button>
				</div>
			</div>`;
		} )
		.join( '' );
	document.body.innerHTML = `<form data-pwforms-form data-form-id="77" class="pwforms-form">
		${ staleProgress ? '<p data-pwforms-progress>Stale progress</p>' : '' }
		<div class="pwforms-form__content">${ pages }</div>
		<p data-pwforms-message></p>
		<script type="application/json" data-pwforms-schema>${ JSON.stringify(
			conditions.map( ( _source, index ) => ( {
				key: `field_${ index }`,
				label: `Field ${ index }`,
				position: index,
				page: index,
				type: 'textfield',
				defaultValue: '',
				authoredDefault: '',
				calculated: false,
			} ) )
		) }</script>
		<script type="application/json" data-pwforms-visibility-schema>${ JSON.stringify(
			descriptors
		) }</script>
	</form>`;
	return document.querySelector( 'form' );
};

describe( 'PressWOW Forms multi-step controller', () => {
	let assignMock;

	beforeEach( () => {
		document.body.innerHTML = '';
		apiFetch.mockReset();
		window.confirm = jest.fn( () => true );
		window.history.pushState( {}, '', '/contact/' );
		window.pwformsSettings = { tokenHeader: 'X-PWForms-Token' };
		// Completion always redirects (decision #3); stub the navigation seam.
		assignMock = jest.fn();
		navigator.go = assignMock;
	} );

	it( 'routes a single-page form to the combined /submissions endpoint', async () => {
		apiFetch.mockResolvedValueOnce( {
			success: true,
			confirmation: { redirect_url: '/thanks/' },
		} );

		const form = buildSinglePageForm();
		bindForm( form );
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flushPromises();

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: '/pwforms/v1/submissions',
				method: 'POST',
			} )
		);
	} );

	it( 'ignores a repeated single-page submit while the request is pending', async () => {
		let resolveRequest;
		apiFetch.mockImplementationOnce(
			() =>
				new Promise( ( resolve ) => {
					resolveRequest = resolve;
				} )
		);
		const form = buildSinglePageForm();
		bindForm( form );
		const submit = () =>
			form.dispatchEvent(
				new Event( 'submit', { bubbles: true, cancelable: true } )
			);

		submit();
		submit();

		expect( form.dataset.pwformsPending ).toBe( 'true' );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );

		resolveRequest( {
			success: true,
			confirmation: { redirect_url: '/thanks/' },
		} );
		await flushPromises();
	} );

	it( 'hides all but the active page on init', () => {
		const form = buildTwoPageForm();
		bindForm( form );

		const pages = form.querySelectorAll( '.pwforms-page' );
		expect( pages[ 0 ].style.display ).toBe( '' );
		expect( pages[ 1 ].style.display ).toBe( 'none' );
	} );

	it( 'routes implicit submission on a nonterminal page through its only enabled Next intent', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				response_id: 81,
				token: 'keyboard-token',
				page_count: 2,
			} )
			.mockResolvedValueOnce( {
				success: true,
				page_index: 0,
				next_page_index: 1,
				next_page_html: nextPageHtml( 1 ),
				is_last_page: false,
				page_count: 2,
				visible_page_indexes: [ 0, 1 ],
				page_history: [ 0 ],
			} );
		const form = buildTwoPageForm();
		const futureSubmit = form.querySelector(
			'[data-page-index="1"] [data-pwforms-action="submit"]'
		);
		form.querySelector( '[name="name"]' ).value = 'Ada';
		bindForm( form );

		dispatchSubmit( form, futureSubmit );
		await flushPromises();

		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( apiFetch.mock.calls[ 1 ][ 0 ] ).toEqual(
			expect.objectContaining( {
				path: '/pwforms/v1/responses/81',
				method: 'PATCH',
				data: expect.objectContaining( { page_index: 0 } ),
			} )
		);
		expect( form.querySelector( '[data-page-index="1"]' ).hidden ).toBe(
			false
		);
		expect(
			apiFetch.mock.calls.some( ( [ request ] ) =>
				request.path.endsWith( '/complete' )
			)
		).toBe( false );
	} );

	it.each( [ 'missing', 'ambiguous' ] )(
		'suppresses implicit completion when the active page has %s Next intents',
		async ( variant ) => {
			const form = buildTwoPageForm();
			const next = form.querySelector(
				'[data-page-index="0"] [data-pwforms-action="next"]'
			);
			if ( variant === 'missing' ) {
				next.remove();
			} else {
				next.after( next.cloneNode( true ) );
			}
			const futureSubmit = form.querySelector(
				'[data-page-index="1"] [data-pwforms-action="submit"]'
			);
			bindForm( form );

			dispatchSubmit( form, futureSubmit );
			await flushPromises();

			expect( apiFetch ).not.toHaveBeenCalled();
		}
	);

	it( 'leaves Enter in a textarea as an unhandled newline key', () => {
		const form = buildTwoPageForm();
		const textarea = document.createElement( 'textarea' );
		form.querySelector(
			'[data-page-index="0"] .pwforms-page__content'
		).prepend( textarea );
		bindForm( form );
		const event = new window.KeyboardEvent( 'keydown', {
			key: 'Enter',
			bubbles: true,
			cancelable: true,
		} );

		textarea.dispatchEvent( event );

		expect( event.defaultPrevented ).toBe( false );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'prunes an already-visited forward page after an earlier save and after visibility invalidation', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				response_id: 82,
				token: 'forward-token',
				visible_page_indexes: [ 0, 1 ],
			} )
			.mockResolvedValueOnce( {
				next_page_index: 1,
				next_page_html: conditionalNextPageHtml(),
				is_last_page: false,
				visible_page_indexes: [ 0, 1 ],
				page_history: [ 0 ],
			} )
			.mockResolvedValueOnce( {
				next_page_index: 1,
				next_page_html: conditionalNextPageHtml(),
				is_last_page: false,
				visible_page_indexes: [ 0, 1 ],
				page_history: [ 0 ],
			} )
			.mockResolvedValueOnce( {
				next_page_index: 1,
				next_page_html: conditionalNextPageHtml( 'Server refreshed' ),
				is_last_page: false,
				visible_page_indexes: [ 0, 1 ],
				page_history: [ 0 ],
			} );
		const form = buildConditionalPagesForm( [
			'',
			'=%field_0% == "show"',
		] );
		const gate = form.querySelector( '[name="field_0"]' );
		gate.value = 'show';
		bindForm( form );

		form.querySelector(
			'[data-page-index="0"] [data-pwforms-action="next"]'
		).click();
		await flushPromises();
		const forward = form.querySelector( '[data-page-index="1"]' );
		forward.querySelector( '[name="field_1"]' ).value =
			'Unsent forward edit';
		forward.querySelector( '[data-pwforms-action="previous"]' ).click();
		form.querySelector(
			'[data-page-index="0"] [data-pwforms-action="next"]'
		).click();
		await flushPromises();

		expect(
			form.querySelector( '[data-page-index="1"] [name="field_1"]' ).value
		).toBe( '' );

		forward.querySelector( '[data-pwforms-action="previous"]' ).click();
		gate.value = 'hide';
		gate.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		await flushPromises();
		expect( forward.hidden ).toBe( true );
		gate.value = 'show';
		gate.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		await flushPromises();
		form.querySelector(
			'[data-page-index="0"] [data-pwforms-action="next"]'
		).click();
		await flushPromises();

		expect(
			form.querySelector( '[data-page-index="1"] [name="field_1"]' ).value
		).toBe( 'Server refreshed' );
	} );

	it( 'requires a distinct authored Submit activation after the server discovers a conditional terminal route', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				response_id: 83,
				token: 'consent-token',
				visible_page_indexes: [ 0, 1 ],
			} )
			.mockResolvedValueOnce( {
				is_last_page: true,
				visible_page_indexes: [ 0 ],
				page_history: [ 0 ],
			} )
			.mockResolvedValueOnce( {
				is_last_page: true,
				visible_page_indexes: [ 0 ],
				page_history: [ 0 ],
			} )
			.mockResolvedValueOnce( {
				success: true,
				confirmation: { redirect_url: '/thanks/' },
			} );
		const form = buildTwoPageForm();
		const firstPage = form.querySelector( '[data-page-index="0"]' );
		const next = firstPage.querySelector( '[data-pwforms-action="next"]' );
		form.querySelector( '[name="name"]' ).value = 'Current answer';
		bindForm( form );

		expect( next.textContent ).toBe( 'Next' );
		expect(
			firstPage.querySelector( '[data-pwforms-terminal-submit-proxy]' )
		).toBeNull();
		next.click();
		await flushPromises();

		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( next.textContent ).toBe( 'Next' );
		expect( next.disabled ).toBe( true );
		const submitWrapper = firstPage.querySelector(
			'[data-pwforms-terminal-submit-proxy]'
		);
		const submit = submitWrapper.querySelector(
			'[data-pwforms-action="submit"]'
		);
		expect( submitWrapper.classList ).toContain( 'wp-block-button' );
		expect( submit.textContent ).toBe( 'Send' );
		expect( submit.dataset.pwformsAction ).toBe( 'submit' );
		expect( submit.disabled ).toBe( false );
		expect( form.classList ).not.toContain( 'pwforms-form--submitted' );

		dispatchSubmit( form, submit );
		await flushPromises();

		expect( apiFetch ).toHaveBeenCalledTimes( 4 );
		expect( apiFetch ).toHaveBeenLastCalledWith(
			expect.objectContaining( {
				path: '/pwforms/v1/responses/83/complete',
				method: 'POST',
			} )
		);
		expect( assignMock ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'isolates terminal Submit proxies across repeated embeds of the same form', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				response_id: 84,
				token: 'first-token',
				visible_page_indexes: [ 0, 1 ],
			} )
			.mockResolvedValueOnce( {
				is_last_page: true,
				visible_page_indexes: [ 0 ],
				page_history: [ 0 ],
			} );
		const first = buildTwoPageForm();
		first.dataset.pwformsInstance = 'first-instance';
		const second = buildTwoPageForm();
		second.dataset.pwformsInstance = 'second-instance';
		document.body.append( first, second );
		first.querySelector( '[name="name"]' ).value = 'First';
		bindForm( first );
		bindForm( second );

		first.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushPromises();

		expect(
			first.querySelector( '[data-pwforms-terminal-submit-proxy]' )
		).not.toBeNull();
		expect(
			second.querySelector( '[data-pwforms-terminal-submit-proxy]' )
		).toBeNull();
		expect(
			second.querySelector( '[data-pwforms-action="next"]' ).disabled
		).toBe( false );
	} );

	it( 'disables dead pagination actions on a single-page form without changing valid controls', () => {
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="7" class="pwforms-form">
				<div class="pwforms-form__content">
					<div class="pwforms-page" data-page-index="0">
						<button type="button" data-pwforms-action="previous">Authored Back</button>
						<button type="button" data-pwforms-action="next">Authored Continue</button>
						<button type="submit" data-pwforms-action="submit">Send</button>
						<button type="button" data-pwforms-action="reset">Clear</button>
					</div>
				</div>
				<p data-pwforms-message></p>
			</form>`;
		const form = document.querySelector( 'form' );

		bindForm( form );

		const action = ( name ) =>
			form.querySelector( `[data-pwforms-action="${ name }"]` );
		expect( action( 'previous' ).disabled ).toBe( true );
		expect( action( 'previous' ).textContent ).toBe( 'Authored Back' );
		expect( action( 'next' ).disabled ).toBe( true );
		expect( action( 'next' ).textContent ).toBe( 'Authored Continue' );
		expect( action( 'submit' ).disabled ).toBe( false );
		expect( action( 'reset' ).disabled ).toBe( false );
	} );

	it( 'starts on the first condition-visible authored page', () => {
		const form = buildConditionalPagesForm( [ '=false', '', '' ] );
		bindForm( form );

		const pages = form.querySelectorAll( '.pwforms-page' );
		expect( pages[ 0 ].hidden ).toBe( true );
		expect( pages[ 0 ].dataset.pwformsNavActive ).toBe( 'false' );
		expect( pages[ 1 ].hidden ).toBe( false );
		expect( pages[ 1 ].dataset.pwformsNavActive ).toBe( 'true' );
		expect( pages[ 2 ].hidden ).toBe( true );
	} );

	it( 'keeps a condition-hidden authored successor available for the authoritative server route', () => {
		const form = buildConditionalPagesForm( [ '', '=isEmpty(%field_0%)' ] );
		bindForm( form );
		const firstPage = form.querySelector( '[data-page-index="0"]' );
		const next = firstPage.querySelector( '[data-pwforms-action="next"]' );
		const gate = firstPage.querySelector( 'input[name="field_0"]' );

		expect( next.disabled ).toBe( false );

		gate.value = 'hide successor';
		gate.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect( next.disabled ).toBe( false );
		expect( next.hasAttribute( 'data-pwforms-action-unavailable' ) ).toBe(
			false
		);

		gate.value = '';
		gate.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect( next.disabled ).toBe( false );
		expect( next.hasAttribute( 'aria-disabled' ) ).toBe( false );
	} );

	it( 'clears stale progress when only one page is condition-visible', () => {
		const form = buildConditionalPagesForm( [ '', '=false' ], {
			staleProgress: true,
			semanticLabels: true,
		} );
		bindForm( form );

		const progress = form.querySelector( '[data-pwforms-progress]' );
		expect( progress.textContent ).toBe( '' );
		expect( progress.hidden ).toBe( true );
		expect(
			form
				.querySelector( '[data-pwforms-nav-active="true"]' )
				.getAttribute( 'aria-label' )
		).toBe( 'Step 1 of 1' );
	} );

	it( 'composes navigation state with conditional page visibility', () => {
		const form = buildTwoPageForm();
		const pages = Array.from( form.querySelectorAll( '.pwforms-page' ) );
		pages[ 1 ].dataset.pwformsConditionVisible = 'false';

		showPage( pages, 1 );

		expect( pages[ 0 ].hidden ).toBe( true );
		expect( pages[ 1 ].hidden ).toBe( true );
		expect( pages[ 1 ].dataset.pwformsNavActive ).toBe( 'true' );
	} );

	it( 'recognizes empty, relative, and hash-only same-document targets', () => {
		expect( isSameDocumentUrl( '' ) ).toBe( true );
		expect( isSameDocumentUrl( '/contact/#done' ) ).toBe( true );
		expect( isSameDocumentUrl( '/thanks/' ) ).toBe( false );
	} );

	it( 'auto-submits an all-hidden page once and completes inline for a same-document target', async () => {
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="7" class="pwforms-form">
				<div class="pwforms-form__content">
					<div class="pwforms-page" data-page-index="0" data-pwforms-condition-id="condition-0">
						<input name="required" required />
					</div>
				</div>
				<p data-pwforms-message></p>
				<script type="application/json" data-pwforms-visibility-schema>[{"id":"condition-0","source":"=false","fieldBoundary":0,"pageIndex":0}]</script>
			</form>`;
		apiFetch.mockResolvedValueOnce( {
			success: true,
			confirmation: { redirect_url: '/contact/#complete' },
		} );
		const form = document.querySelector( 'form' );

		bindForm( form );
		bindForm( form );
		await flushPromises();

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: '/pwforms/v1/submissions',
				data: expect.objectContaining( { values: {} } ),
			} )
		);
		expect( assignMock ).not.toHaveBeenCalled();
		expect( form.classList.contains( 'pwforms-form--submitted' ) ).toBe(
			false
		);
		expect( form.getAttribute( 'aria-busy' ) ).toBe( 'false' );
		expect(
			form.querySelector( '[data-pwforms-message]' ).textContent
		).toBe( 'Thanks. Your submission was sent.' );
	} );

	it.each( [
		[ 'empty', '' ],
		[ 'same document', '/contact/#complete' ],
	] )(
		'auto-submits multiple hidden pages once and completes inline for an %s destination',
		async ( _label, redirectUrl ) => {
			const form = buildConditionalPagesForm( [ '=false', '=false' ] );
			apiFetch.mockResolvedValueOnce( {
				success: true,
				confirmation: { redirect_url: redirectUrl },
			} );

			bindForm( form );
			bindForm( form );
			await flushPromises();

			expect( apiFetch ).toHaveBeenCalledTimes( 1 );
			expect( apiFetch.mock.calls[ 0 ][ 0 ].path ).toBe(
				'/pwforms/v1/submissions'
			);
			expect( apiFetch.mock.calls[ 0 ][ 0 ].data.values ).toEqual( {} );
			expect(
				apiFetch.mock.calls.some( ( [ request ] ) =>
					request.path.startsWith( '/pwforms/v1/responses' )
				)
			).toBe( false );
			expect( assignMock ).not.toHaveBeenCalled();
			expect( form.classList ).not.toContain( 'pwforms-form--submitted' );
			expect( form.getAttribute( 'aria-busy' ) ).toBe( 'false' );
			expect(
				form.querySelector( '[data-pwforms-message]' ).textContent
			).toBe( 'Thanks. Your submission was sent.' );
		}
	);

	it( 'redirects an automatic all-hidden completion to a different document', async () => {
		const form = buildConditionalPagesForm( [ '=false', '=false' ] );
		apiFetch.mockResolvedValueOnce( {
			success: true,
			confirmation: { redirect_url: '/thanks/' },
		} );

		bindForm( form );
		await flushPromises();

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( assignMock ).toHaveBeenCalledWith( '/thanks/' );
	} );

	it( 'reports an automatic all-hidden failure and never retries on rebind', async () => {
		const form = buildConditionalPagesForm( [ '=false', '=false' ] );
		apiFetch.mockRejectedValueOnce( { message: 'Network unavailable.' } );

		bindForm( form );
		await flushPromises();
		bindForm( form );
		await flushPromises();

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect(
			form.querySelector( '[data-pwforms-message]' ).textContent
		).toBe( 'Network unavailable.' );
		expect( assignMock ).not.toHaveBeenCalled();
	} );

	it( 'uses the server visible route to skip hidden pages, report visible progress, and go back only to visited pages', async () => {
		const form = buildConditionalPagesForm( [ '', '=false', '' ] );
		apiFetch
			.mockResolvedValueOnce( {
				response_id: 91,
				token: 'route-token',
				visible_page_indexes: [ 0, 2 ],
			} )
			.mockResolvedValueOnce( {
				success: true,
				next_page_index: 2,
				next_page_html: nextPageHtml( 2 ),
				is_last_page: false,
				visible_page_indexes: [ 0, 2 ],
				visible_page_count: 2,
				page_history: [ 0 ],
			} );
		bindForm( form );
		form.querySelector( '[name="field_0"]' ).value = 'Visible';

		form.querySelector(
			'[data-page-index="0"] [data-pwforms-action="next"]'
		).click();
		await flushPromises();

		const pages = form.querySelectorAll( '.pwforms-page' );
		expect( pages[ 1 ].hidden ).toBe( true );
		expect( pages[ 2 ].hidden ).toBe( false );
		expect(
			form.querySelector( '[data-pwforms-progress]' ).textContent
		).toBe( 'Step 2 of 2' );
		pages[ 2 ].querySelector( '[data-pwforms-action="previous"]' ).click();
		expect( pages[ 0 ].hidden ).toBe( false );
		expect( pages[ 1 ].hidden ).toBe( true );
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'reset returns to the first currently visible authored page', async () => {
		const form = buildConditionalPagesForm( [ '=false', '', '' ] );
		apiFetch
			.mockResolvedValueOnce( {
				response_id: 92,
				token: 'reset-token',
				visible_page_indexes: [ 1, 2 ],
			} )
			.mockResolvedValueOnce( {
				next_page_index: 2,
				next_page_html: nextPageHtml( 2 ).replace(
					'</div></div>',
					'<button type="reset" data-pwforms-action="reset">Reset</button></div></div>'
				),
				is_last_page: false,
				visible_page_indexes: [ 1, 2 ],
				page_history: [ 1 ],
			} )
			.mockResolvedValueOnce( undefined );
		bindForm( form );
		form.querySelector( '[name="field_1"]' ).value = 'Visible';

		form.querySelector(
			'[data-page-index="1"] [data-pwforms-action="next"]'
		).click();
		await flushPromises();
		form.querySelector(
			'[data-page-index="2"] [data-pwforms-action="reset"]'
		).click();
		await flushPromises();

		const pages = form.querySelectorAll( '.pwforms-page' );
		expect( pages[ 0 ].hidden ).toBe( true );
		expect( pages[ 1 ].hidden ).toBe( false );
		expect( pages[ 2 ].hidden ).toBe( true );
		expect(
			form.querySelector( '[data-pwforms-progress]' ).textContent
		).toBe( 'Step 1 of 2' );
	} );

	it( 'server replacement removes stale condition data while preserving active navigation', async () => {
		const form = buildConditionalPagesForm( [ '', '=false' ] );
		apiFetch
			.mockResolvedValueOnce( {
				response_id: 93,
				token: 'replace-token',
			} )
			.mockResolvedValueOnce( {
				next_page_index: 1,
				next_page_html: nextPageHtml( 1 ),
				is_last_page: false,
				visible_page_indexes: [ 0, 1 ],
				page_history: [ 0 ],
			} );
		bindForm( form );
		form.querySelector( '[name="field_0"]' ).value = 'Visible';

		form.querySelector(
			'[data-page-index="0"] [data-pwforms-action="next"]'
		).click();
		await flushPromises();

		const target = form.querySelector( '[data-page-index="1"]' );
		expect( target.hasAttribute( 'data-pwforms-condition-id' ) ).toBe(
			false
		);
		expect( target.hasAttribute( 'data-pwforms-condition-visible' ) ).toBe(
			false
		);
		expect( target.dataset.pwformsNavActive ).toBe( 'true' );
		expect( target.hidden ).toBe( false );
	} );

	it( 'server-authorized replacement recovers from stale local false state until the next local change', async () => {
		const form = buildConditionalPagesForm( [ '', '=false' ] );
		apiFetch
			.mockResolvedValueOnce( {
				response_id: 94,
				token: 'false-token',
			} )
			.mockResolvedValueOnce( {
				next_page_index: 1,
				next_page_html: nextPageHtml( 1 )
					.replace(
						'data-page-index="1"',
						'data-page-index="1" data-pwforms-condition-id="condition-1"'
					)
					.replace( 'name="message"', 'name="field_1"' ),
				is_last_page: false,
				visible_page_indexes: [ 0 ],
				page_history: [ 0 ],
			} );
		bindForm( form );
		form.querySelector( '[name="field_0"]' ).value = 'Visible';

		form.querySelector(
			'[data-page-index="0"] [data-pwforms-action="next"]'
		).click();
		await flushPromises();

		const target = form.querySelector( '[data-page-index="1"]' );
		expect( target.dataset.pwformsNavActive ).toBe( 'true' );
		expect( target.dataset.pwformsConditionVisible ).toBe( 'false' );
		expect( target.dataset.pwformsServerVisible ).toBe( 'true' );
		expect( target.hidden ).toBe( false );

		target.querySelector( '[name="field_1"]' ).value = 'Local edit';
		target
			.querySelector( '[name="field_1"]' )
			.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect( target.dataset.pwformsServerVisible ).toBe( 'true' );
		expect( target.hidden ).toBe( false );

		form.querySelector( '[name="field_0"]' ).dispatchEvent(
			new Event( 'input', { bubbles: true } )
		);

		expect( target.hasAttribute( 'data-pwforms-server-visible' ) ).toBe(
			false
		);
		expect( target.dataset.pwformsConditionVisible ).toBe( 'false' );
		expect( target.hidden ).toBe( true );
	} );

	it( 'creates a draft on the first Next, PATCHes with the token, then completes on the last page', async () => {
		apiFetch
			// POST /responses (create)
			.mockResolvedValueOnce( {
				response_id: 99,
				token: 'tok-123',
				page_count: 2,
			} )
			// PATCH page 0
			.mockResolvedValueOnce( {
				success: true,
				page_index: 0,
				next_page_index: 1,
				next_page_html: nextPageHtml( 1 ),
				is_last_page: false,
				page_count: 2,
			} )
			// PATCH page 1 (last)
			.mockResolvedValueOnce( {
				success: true,
				page_index: 1,
				next_page_index: null,
				next_page_html: '',
				is_last_page: true,
				page_count: 2,
			} )
			// POST complete
			.mockResolvedValueOnce( {
				success: true,
				confirmation: { redirect_url: '/thanks/' },
			} );

		const form = buildTwoPageForm();
		form.querySelector( '[name="name"]' ).value = 'Ada';
		bindForm( form );

		// Click Next on page 0.
		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushPromises();

		// Create then PATCH page 0.
		expect( apiFetch ).toHaveBeenNthCalledWith(
			1,
			expect.objectContaining( {
				path: '/pwforms/v1/responses',
				method: 'POST',
			} )
		);
		expect( apiFetch ).toHaveBeenNthCalledWith(
			2,
			expect.objectContaining( {
				path: '/pwforms/v1/responses/99',
				method: 'PATCH',
				headers: { 'X-PWForms-Token': 'tok-123' },
				data: {
					page_index: 0,
					values: { name: 'Ada' },
					sensitive_values: {},
				},
			} )
		);

		// Page 2 is shown, page 1 hidden, injected content present.
		const pages = form.querySelectorAll( '.pwforms-page' );
		expect( pages[ 0 ].style.display ).toBe( 'none' );
		expect( pages[ 1 ].style.display ).toBe( '' );
		expect( form.querySelector( '[name="message"]' ) ).not.toBeNull();
		expect( document.activeElement ).toBe(
			form.querySelector( '[name="message"]' )
		);

		// Submit on last page → PATCH page 1 then complete.
		form.querySelector( '[name="message"]' ).value = 'Hello';
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flushPromises();

		expect( apiFetch ).toHaveBeenNthCalledWith(
			3,
			expect.objectContaining( {
				path: '/pwforms/v1/responses/99',
				method: 'PATCH',
				data: {
					page_index: 1,
					values: { message: 'Hello' },
					sensitive_values: {},
				},
			} )
		);
		expect( apiFetch ).toHaveBeenNthCalledWith(
			4,
			expect.objectContaining( {
				path: '/pwforms/v1/responses/99/complete',
				method: 'POST',
				data: { sensitive_values: {} },
			} )
		);

		// Completion always redirects to the configured redirect URL.
		expect( assignMock ).toHaveBeenCalledWith( '/thanks/' );
		expect( form.dataset.pwformsRedirectCompleted ).toBe( 'true' );
		expect( form.querySelector( '.pwforms-form__content' ).hidden ).toBe(
			true
		);
		expect(
			form.querySelector( '[data-pwforms-action="submit"]' ).disabled
		).toBe( true );

		// A bfcache restoration reapplies the terminal state, and even a
		// synthetic submit cannot reuse the completed response ID.
		window.dispatchEvent( new Event( 'pageshow' ) );
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flushPromises();
		expect( apiFetch ).toHaveBeenCalledTimes( 4 );
	} );

	it( 'rolls back redirect history state before inline fallback when navigation throws', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				response_id: 99,
				token: 'tok-123',
				page_count: 2,
			} )
			.mockResolvedValueOnce( {
				success: true,
				next_page_index: 1,
				next_page_html: nextPageHtml( 1 ),
				is_last_page: false,
				page_count: 2,
			} )
			.mockResolvedValueOnce( {
				success: true,
				is_last_page: true,
				page_count: 2,
			} )
			.mockResolvedValueOnce( {
				success: true,
				confirmation: { redirect_url: '/thanks/' },
			} )
			.mockResolvedValueOnce( {
				response_id: 100,
				token: 'tok-100',
				page_count: 2,
			} )
			.mockResolvedValueOnce( {
				success: true,
				is_last_page: true,
				page_count: 2,
			} )
			.mockResolvedValueOnce( {
				success: true,
				confirmation: { redirect_url: '' },
			} );
		navigator.go = jest.fn( () => {
			throw new Error( 'Navigation failed' );
		} );

		const form = buildTwoPageForm();
		bindForm( form );
		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushPromises();
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flushPromises();

		expect(
			window.history.state.pwformsCompletedInstances
		).toBeUndefined();
		expect( form.dataset.pwformsRedirectCompleted ).toBeUndefined();
		expect( form.querySelector( '.pwforms-form__content' ).hidden ).toBe(
			false
		);
		expect(
			form.querySelector( '[data-pwforms-message]' ).textContent
		).toBe( 'Thanks. Your submission was sent.' );
		expect( form.getAttribute( 'aria-busy' ) ).toBe( 'false' );

		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flushPromises();

		expect( apiFetch ).toHaveBeenNthCalledWith(
			5,
			expect.objectContaining( {
				path: '/pwforms/v1/responses',
				method: 'POST',
			} )
		);
		expect( apiFetch ).toHaveBeenNthCalledWith(
			6,
			expect.objectContaining( {
				path: '/pwforms/v1/responses/100',
				method: 'PATCH',
			} )
		);
		expect( apiFetch ).toHaveBeenNthCalledWith(
			7,
			expect.objectContaining( {
				path: '/pwforms/v1/responses/100/complete',
				method: 'POST',
			} )
		);
		expect(
			apiFetch.mock.calls
				.slice( 4 )
				.some( ( [ request ] ) =>
					request.path.includes( '/responses/99' )
				)
		).toBe( false );
	} );

	it( 'stays terminal when navigation and history rollback both fail', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				response_id: 99,
				token: 'tok-123',
				page_count: 2,
			} )
			.mockResolvedValueOnce( {
				success: true,
				next_page_index: 1,
				next_page_html: nextPageHtml( 1 ),
				is_last_page: false,
				page_count: 2,
			} )
			.mockResolvedValueOnce( {
				success: true,
				is_last_page: true,
				page_count: 2,
			} )
			.mockResolvedValueOnce( {
				success: true,
				confirmation: { redirect_url: '/thanks/' },
			} );
		navigator.go = jest.fn( () => {
			throw new Error( 'Navigation failed' );
		} );
		const originalReplaceState = window.history.replaceState.bind(
			window.history
		);
		const replaceState = jest
			.spyOn( window.history, 'replaceState' )
			.mockImplementationOnce( originalReplaceState )
			.mockImplementationOnce( () => {
				throw new DOMException( 'Blocked', 'SecurityError' );
			} );

		const form = buildTwoPageForm();
		bindForm( form );
		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushPromises();
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flushPromises();

		expect( form.dataset.pwformsRedirectCompleted ).toBe( 'true' );
		expect( form.classList ).toContain( 'pwforms-form--submitted' );
		expect( form.querySelector( '.pwforms-form__content' ).hidden ).toBe(
			true
		);
		expect(
			form.querySelector( '[data-pwforms-action="submit"]' ).disabled
		).toBe( true );
		expect(
			form.querySelector( '[data-pwforms-message]' ).textContent
		).toBe( 'Thanks. Your submission was sent.' );

		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flushPromises();
		expect( apiFetch ).toHaveBeenCalledTimes( 4 );
		replaceState.mockRestore();
	} );

	it( 'previous is DOM-only — no server call', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				response_id: 99,
				token: 'tok',
				page_count: 2,
			} )
			.mockResolvedValueOnce( {
				success: true,
				next_page_index: 1,
				next_page_html: nextPageHtml( 1 ),
				is_last_page: false,
				page_count: 2,
			} );

		const form = buildTwoPageForm();
		form.querySelector( '[name="name"]' ).value = 'Ada';
		bindForm( form );

		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushPromises();
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );

		// Click Back (injected previous button on page 2).
		const pages = form.querySelectorAll( '.pwforms-page' );
		pages[ 1 ].querySelector( '[data-pwforms-action="previous"]' ).click();
		await flushPromises();

		// No additional fetch for back navigation.
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( pages[ 0 ].style.display ).toBe( '' );
		expect( pages[ 1 ].style.display ).toBe( 'none' );
		expect( document.activeElement ).toBe(
			pages[ 0 ].querySelector( '[name="name"]' )
		);
	} );

	it( 'Reset abandons the existing draft before starting a new attempt', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				response_id: 99,
				token: 'tok',
				page_count: 2,
			} )
			.mockResolvedValueOnce( {
				success: true,
				next_page_index: 1,
				next_page_html:
					'<div class="pwforms-page" data-page-index="1"><div><textarea name="message">Authored message</textarea><button type="button" data-pwforms-action="previous">Back</button><button type="reset" data-pwforms-action="reset">Reset</button></div></div>',
				is_last_page: false,
				page_count: 2,
			} )
			.mockResolvedValueOnce( {
				success: true,
				next_page_index: 1,
				next_page_html:
					'<div class="pwforms-page" data-page-index="1"><div><textarea name="message">Authored message</textarea><button type="button" data-pwforms-action="previous">Back</button><button type="reset" data-pwforms-action="reset">Reset</button></div></div>',
				is_last_page: false,
				page_count: 2,
			} )
			.mockResolvedValueOnce( undefined )
			.mockResolvedValueOnce( {
				response_id: 100,
				token: 'new-token',
				page_count: 2,
			} )
			.mockResolvedValueOnce( {
				success: true,
				next_page_index: 1,
				next_page_html: nextPageHtml( 1 ),
				is_last_page: false,
				page_count: 2,
			} );

		const form = buildTwoPageForm();
		const first = form.querySelector( '[name="name"]' );
		first.defaultValue = 'Authored name';
		first.value = 'Saved draft value';
		bindForm( form );
		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushPromises();

		const second = form.querySelector( '[name="message"]' );
		second.value = 'Changed';
		form.querySelector( '[data-pwforms-message]' ).textContent =
			'Old message';
		second.setAttribute( 'aria-invalid', 'true' );
		second.focus();
		window.confirm.mockReturnValueOnce( false );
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

		const pages = form.querySelectorAll( '.pwforms-page' );
		expect( pages[ 0 ].style.display ).toBe( 'none' );
		expect( pages[ 1 ].style.display ).toBe( '' );
		expect( first.value ).toBe( 'Saved draft value' );
		expect( second.value ).toBe( 'Changed' );
		expect( second.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect(
			form.querySelector( '[data-pwforms-message]' ).textContent
		).toBe( 'Old message' );
		expect(
			form.querySelector( '[data-pwforms-progress]' ).textContent
		).toBe( 'Step 2 of 2' );
		expect( document.activeElement ).toBe( second );
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );

		pages[ 1 ].querySelector( '[data-pwforms-action="previous"]' ).click();
		expect( pages[ 0 ].style.display ).toBe( '' );
		expect( pages[ 1 ].style.display ).toBe( 'none' );
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );

		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushPromises();
		expect( apiFetch ).toHaveBeenCalledTimes( 3 );
		expect( apiFetch ).toHaveBeenLastCalledWith(
			expect.objectContaining( {
				path: '/pwforms/v1/responses/99',
				headers: { 'X-PWForms-Token': 'tok' },
				data: {
					page_index: 0,
					values: { name: 'Saved draft value' },
					sensitive_values: {},
				},
			} )
		);

		form.querySelector( '[data-pwforms-action="reset"]' ).click();
		await flushPromises();

		expect( pages[ 0 ].style.display ).toBe( '' );
		expect( pages[ 1 ].style.display ).toBe( 'none' );
		expect( first.value ).toBe( 'Authored name' );
		expect( form.querySelector( '[name="message"]' ).value ).toBe(
			'Authored message'
		);
		expect(
			form.querySelector( '[data-pwforms-message]' ).textContent
		).toBe( '' );
		expect(
			form.querySelector( '[data-pwforms-progress]' ).textContent
		).toBe( 'Step 1 of 2' );
		expect( document.activeElement ).toBe( first );
		expect( apiFetch ).toHaveBeenCalledTimes( 4 );
		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/pwforms/v1/responses/99',
			method: 'DELETE',
			headers: { 'X-PWForms-Token': 'tok' },
		} );
		expect( window.confirm ).toHaveBeenCalledTimes( 2 );

		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushPromises();
		expect( apiFetch ).toHaveBeenCalledTimes( 6 );
		expect( apiFetch ).toHaveBeenNthCalledWith(
			5,
			expect.objectContaining( {
				path: '/pwforms/v1/responses',
				method: 'POST',
			} )
		);
		expect( apiFetch ).toHaveBeenNthCalledWith(
			6,
			expect.objectContaining( {
				path: '/pwforms/v1/responses/100',
				method: 'PATCH',
				headers: { 'X-PWForms-Token': 'new-token' },
				data: {
					page_index: 0,
					values: { name: 'Authored name' },
					sensitive_values: {},
				},
			} )
		);
	} );

	it( 'opens no Reset dialog while multi-page navigation is pending', () => {
		apiFetch.mockReturnValueOnce( new Promise( () => {} ) );
		const form = buildTwoPageForm();
		const reset = document.createElement( 'button' );
		reset.type = 'reset';
		reset.dataset.pwformsAction = 'reset';
		form.querySelector( '.pwforms-page' ).append( reset );
		form.querySelector( '[name="name"]' ).value = 'In flight';
		bindForm( form );

		form.querySelector( '[data-pwforms-action="next"]' ).click();
		reset.dispatchEvent(
			new window.MouseEvent( 'click', {
				bubbles: true,
				cancelable: true,
			} )
		);

		expect( window.confirm ).not.toHaveBeenCalled();
		expect( form.querySelector( '[name="name"]' ).value ).toBe(
			'In flight'
		);
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'uses the ordinary terminal confirmation returned by completion', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				response_id: 99,
				token: 'tok',
				page_count: 2,
			} )
			.mockResolvedValueOnce( {
				success: true,
				page_index: 0,
				next_page_index: 1,
				next_page_html: nextPageHtml( 1 ),
				is_last_page: false,
				page_count: 2,
			} )
			.mockResolvedValueOnce( {
				success: true,
				page_index: 1,
				is_last_page: true,
				page_count: 2,
			} )
			.mockResolvedValueOnce( {
				success: true,
				redirect_url: '',
				confirmation: { redirect_url: '' },
			} );

		const form = buildTwoPageForm();
		form.querySelector( '[name="name"]' ).value = 'Ada';
		bindForm( form );
		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushPromises();
		form.querySelector( '[data-pwforms-action="submit"]' ).click();
		await flushPromises();

		expect( apiFetch ).toHaveBeenCalledTimes( 4 );
		expectTerminalConfirmation( form );
	} );

	it( 'applies a 400 field_errors map from PATCH', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				response_id: 99,
				token: 'tok',
				page_count: 2,
			} )
			.mockRejectedValueOnce( {
				message: 'Please correct the highlighted fields.',
				data: { field_errors: { name: [ 'This field is required.' ] } },
			} );

		const form = buildTwoPageForm();
		// Add the per-field error node the renderer would emit.
		const label = form.querySelector(
			'.pwforms-page[data-page-index="0"] .pwforms-field'
		);
		label.insertAdjacentHTML(
			'beforeend',
			'<span class="pwforms-field__error" id="pwforms-error-name" hidden></span>'
		);
		form.querySelector( '[name="name"]' ).setAttribute(
			'aria-describedby',
			'pwforms-error-name'
		);
		form.querySelector( '[name="name"]' ).value = 'x';
		bindForm( form );

		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushPromises();

		const errorNode = form.querySelector( '#pwforms-error-name' );
		expect( errorNode.hidden ).toBe( false );
		expect(
			Array.from( errorNode.querySelectorAll( 'li' ) ).map(
				( item ) => item.textContent
			)
		).toEqual( [ 'This field is required.' ] );
	} );

	it( 'returns to and focuses an errored field on an earlier hidden page after completion', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				response_id: 99,
				token: 'tok',
				page_count: 2,
			} )
			.mockResolvedValueOnce( {
				next_page_index: 1,
				next_page_html: nextPageHtml( 1 ).replace(
					'<div class="wp-block-buttons">',
					`${ validationSummaryMarkup() }<div class="wp-block-buttons">`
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
			.mockRejectedValueOnce( {
				message: 'Please correct the highlighted fields.',
				data: {
					field_errors: {
						name: [ 'This username is already in use.' ],
					},
				},
			} );

		const form = buildTwoPageForm();
		const firstPage = form.querySelector( '[data-page-index="0"]' );
		const name = firstPage.querySelector( '[name="name"]' );
		name.closest( '.pwforms-field' ).insertAdjacentHTML(
			'beforeend',
			fieldErrorMarkup( 'name' )
		);
		firstPage
			.querySelector( '.wp-block-buttons' )
			.insertAdjacentHTML( 'beforebegin', validationSummaryMarkup() );
		name.value = 'existing-user';
		bindForm( form );

		firstPage.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushPromises();
		form.querySelector( '[name="message"]' ).value = 'Password';
		dispatchSubmit(
			form,
			form.querySelector(
				'[data-page-index="1"] [data-pwforms-action="submit"]'
			)
		);
		await flushPromises();

		const pages = form.querySelectorAll( '.pwforms-page' );
		expect( pages[ 0 ].hidden ).toBe( false );
		expect( pages[ 1 ].hidden ).toBe( true );
		expect(
			form.querySelector( '[data-pwforms-progress]' ).textContent
		).toBe( 'Step 1 of 2' );
		expect( name.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect(
			firstPage.querySelector( '[data-pwforms-error-for="name"]' )
				.textContent
		).toContain( 'This username is already in use.' );
		expect( document.activeElement ).toBe( name );
	} );

	it( 'serializeForm reads values from a non-form page scope', () => {
		const form = buildTwoPageForm();
		form.querySelector( '[name="name"]' ).value = 'Scoped';
		const page = form.querySelector( '.pwforms-page[data-page-index="0"]' );
		expect( serializeForm( page ) ).toEqual( { name: 'Scoped' } );
	} );

	it( 'advances on Enter when hidden-page submit buttons are disabled', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				response_id: 99,
				token: 'tok',
				page_count: 2,
			} )
			.mockResolvedValueOnce( {
				next_page_index: 1,
				next_page_html: nextPageHtml( 1 ),
				is_last_page: false,
				visible_page_indexes: [ 0, 1 ],
				page_history: [ 0 ],
			} );

		const form = buildTwoPageForm();
		const submitButton = form.querySelector(
			'[data-page-index="1"] [data-pwforms-action="submit"]'
		);
		submitButton.disabled = true;
		bindForm( form );

		const input = form.querySelector( '[name="name"]' );
		input.value = 'Ada';
		input.dispatchEvent(
			new KeyboardEvent( 'keydown', {
				key: 'Enter',
				bubbles: true,
				cancelable: true,
			} )
		);
		await flushPromises();

		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect(
			form.querySelector( '[data-page-index="1"]' ).hidden
		).toBe( false );
	} );
} );
