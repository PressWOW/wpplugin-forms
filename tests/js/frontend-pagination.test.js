import {
	bindForm,
	isSameDocumentUrl,
	navigator,
	serializeForm,
	showPage,
} from '../../src/js/frontend/index';
import {
	buildForm,
	dispatchInput,
	flushFrontend,
	installFetchMock,
	mockFetchError,
	mockFetchNoContent,
	mockFetchResponse,
	parseFetchCall,
	setFrontendConfig,
	submitForm,
} from './helpers/frontend-dom';

const dispatchSubmit = ( form, submitter = null ) => {
	const event = new Event( 'submit', { bubbles: true, cancelable: true } );
	Object.defineProperty( event, 'submitter', { value: submitter } );
	form.dispatchEvent( event );
	return event;
};

const nextPageHtml = ( index, extra = '' ) =>
	`<div class="pwforms-page" data-page-index="${ index }"><div class="pwforms-page__content"><label class="pwforms-field"><input name="message" /></label>${ extra }<div class="wp-block-buttons"><button type="button" data-pwforms-action="previous">Back</button><button type="submit" data-pwforms-action="submit">Send</button></div></div></div>`;

const twoPageForm = ( instance = '' ) =>
	buildForm( `<form data-pwforms-form data-form-id="42" ${ instance ? `data-pwforms-instance="${ instance }"` : '' } class="pwforms-form">
		<div class="pwforms-form__content">
			<div class="pwforms-page" data-page-index="0"><div class="pwforms-page__content">
				<label class="pwforms-field"><input name="name" value="" /></label>
				<div class="wp-block-buttons"><button type="button" data-pwforms-action="next">Next</button></div>
			</div></div>
			<div class="pwforms-page" data-page-index="1"><div class="pwforms-page__content">
				<label class="pwforms-field"><input name="message" value="" /></label>
				<div class="wp-block-buttons"><button type="button" data-pwforms-action="previous">Back</button><button type="submit" data-pwforms-action="submit">Send</button></div>
			</div></div>
		</div>
		<p class="pwforms-form__message" data-pwforms-message aria-live="polite"></p>
	</form>` );

const singlePageForm = () =>
	buildForm( `<form data-pwforms-form data-form-id="7" class="pwforms-form">
		<div class="pwforms-form__content">
			<div class="pwforms-page" data-page-index="0"><div class="pwforms-page__content">
				<label class="pwforms-field"><input name="name" value="Ada" /></label>
				<button type="submit" data-pwforms-action="submit">Send</button>
			</div></div>
		</div>
		<p class="pwforms-form__message" data-pwforms-message></p>
	</form>` );

const conditionalPagesForm = ( conditions, { staleProgress = false, semanticLabels = false } = {} ) => {
	const descriptors = [];
	const pages = conditions
		.map( ( source, index ) => {
			const cid = source ? `condition-${ index }` : '';
			if ( cid ) {
				descriptors.push( { id: cid, source, fieldBoundary: 0, pageIndex: index } );
			}
			const sem = semanticLabels
				? ` role="group" tabindex="-1" aria-label="Step ${ index + 1 } of ${ conditions.length }" data-pwforms-page-label-source="step"`
				: '';
			return `<div class="pwforms-page" data-page-index="${ index }"${ cid ? ` data-pwforms-condition-id="${ cid }"` : '' }${ sem }>
				<div class="pwforms-page__content">
					<input name="field_${ index }" required />
					<button type="button" data-pwforms-action="previous">Back</button>
					<button type="button" data-pwforms-action="next">Next</button>
					<button type="reset" data-pwforms-action="reset">Reset</button>
				</div>
			</div>`;
		} )
		.join( '' );
	return buildForm( `<form data-pwforms-form data-form-id="77" class="pwforms-form">
		${ staleProgress ? '<p data-pwforms-progress>Stale</p>' : '' }
		<div class="pwforms-form__content">${ pages }</div>
		<p data-pwforms-message></p>
		<script type="application/json" data-pwforms-schema>${ JSON.stringify(
			conditions.map( ( _s, i ) => ( { key: `field_${ i }`, label: `Field ${ i }`, position: i, page: i, type: 'textfield', defaultValue: '', authoredDefault: '', calculated: false } ) )
		) }</script>
		<script type="application/json" data-pwforms-visibility-schema>${ JSON.stringify( descriptors ) }</script>
	</form>` );
};

const mockTwoPageFlow = ( fetchMock, redirectUrl = '/thanks/', id = 99, token = 'tok-123' ) =>
	fetchMock
		.mockReturnValueOnce( mockFetchResponse( { response_id: id, token, page_count: 2 } ) )
		.mockReturnValueOnce( mockFetchResponse( { success: true, page_index: 0, next_page_index: 1, next_page_html: nextPageHtml( 1 ), is_last_page: false, page_count: 2 } ) )
		.mockReturnValueOnce( mockFetchResponse( { success: true, page_index: 1, next_page_index: null, next_page_html: '', is_last_page: true, page_count: 2 } ) )
		.mockReturnValueOnce( mockFetchResponse( { success: true, confirmation: { redirect_url: redirectUrl } } ) );

describe( 'PressWOW Forms multi-step controller', () => {
	let fetchMock;
	let assignMock;

	beforeEach( () => {
		fetchMock = installFetchMock();
		window.confirm = jest.fn( () => true );
		window.history.pushState( {}, '', '/contact/' );
		setFrontendConfig( { tokenHeader: 'X-PWForms-Token' } );
		assignMock = jest.fn();
		navigator.go = assignMock;
	} );

	it( 'routes single-page forms to /submissions, dedupes pending submits, and disables dead pagination buttons', async () => {
		let resolveReq;
		fetchMock.mockImplementationOnce(
			() =>
				new Promise( ( resolve ) => {
					resolveReq = resolve;
				} )
		);
		const form = singlePageForm();
		bindForm( form );

		form.dispatchEvent( new Event( 'submit', { bubbles: true, cancelable: true } ) );
		form.dispatchEvent( new Event( 'submit', { bubbles: true, cancelable: true } ) );
		expect( form.dataset.pwformsPending ).toBe( 'true' );
		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
		expect( parseFetchCall( fetchMock, 0 ) ).toMatchObject( { path: '/pwforms/v1/submissions', method: 'POST' } );
		resolveReq( await mockFetchResponse( { success: true, confirmation: { redirect_url: '/thanks/' } } ) );
		await flushFrontend();

		const deadButtonsForm = buildForm( `<form data-pwforms-form data-form-id="7" class="pwforms-form">
			<div class="pwforms-form__content"><div class="pwforms-page" data-page-index="0">
				<button type="button" data-pwforms-action="previous">Back</button>
				<button type="button" data-pwforms-action="next">Next</button>
				<button type="submit" data-pwforms-action="submit">Send</button>
				<button type="button" data-pwforms-action="reset">Clear</button>
			</div></div><p data-pwforms-message></p>
		</form>` );
		bindForm( deadButtonsForm );
		expect( deadButtonsForm.querySelector( '[data-pwforms-action="previous"]' ).disabled ).toBe( true );
		expect( deadButtonsForm.querySelector( '[data-pwforms-action="next"]' ).disabled ).toBe( true );
		expect( deadButtonsForm.querySelector( '[data-pwforms-action="submit"]' ).disabled ).toBe( false );
		expect( deadButtonsForm.querySelector( '[data-pwforms-action="reset"]' ).disabled ).toBe( false );
	} );

	it( 'hides inactive pages on init, scopes serializeForm to a page, and advances on Enter when hidden submit is disabled', async () => {
		const form = twoPageForm();
		form.querySelector( '[data-page-index="1"] [data-pwforms-action="submit"]' ).disabled = true;
		bindForm( form );
		const pages = form.querySelectorAll( '.pwforms-page' );
		expect( pages[ 0 ].style.display ).toBe( '' );
		expect( pages[ 1 ].style.display ).toBe( 'none' );

		const input = form.querySelector( '[name="name"]' );
		input.value = 'Scoped';
		expect( serializeForm( pages[ 0 ] ) ).toEqual( { name: 'Scoped' } );

		fetchMock
			.mockReturnValueOnce( mockFetchResponse( { response_id: 99, token: 'tok', page_count: 2 } ) )
			.mockReturnValueOnce( mockFetchResponse( { next_page_index: 1, next_page_html: nextPageHtml( 1 ), is_last_page: false, visible_page_indexes: [ 0, 1 ], page_history: [ 0 ] } ) );
		input.dispatchEvent( new window.KeyboardEvent( 'keydown', { key: 'Enter', bubbles: true, cancelable: true } ) );
		await flushFrontend();
		expect( fetchMock ).toHaveBeenCalledTimes( 2 );
		expect( pages[ 1 ].hidden ).toBe( false );
	} );

	it( 'routes implicit submit on nonterminal page through unique Next, leaves Enter in textarea alone, and blocks missing/ambiguous Next', async () => {
		fetchMock
			.mockReturnValueOnce( mockFetchResponse( { response_id: 81, token: 'k-tok', page_count: 2 } ) )
			.mockReturnValueOnce( mockFetchResponse( { success: true, page_index: 0, next_page_index: 1, next_page_html: nextPageHtml( 1 ), is_last_page: false, page_count: 2, visible_page_indexes: [ 0, 1 ], page_history: [ 0 ] } ) );
		const form = twoPageForm();
		const textarea = document.createElement( 'textarea' );
		form.querySelector( '[data-page-index="0"] .pwforms-page__content' ).prepend( textarea );
		bindForm( form );

		const enterEvt = new window.KeyboardEvent( 'keydown', { key: 'Enter', bubbles: true, cancelable: true } );
		textarea.dispatchEvent( enterEvt );
		expect( enterEvt.defaultPrevented ).toBe( false );

		dispatchSubmit( form, form.querySelector( '[data-page-index="1"] [data-pwforms-action="submit"]' ) );
		await flushFrontend();
		expect( fetchMock ).toHaveBeenCalledTimes( 2 );
		expect( parseFetchCall( fetchMock, 1 ) ).toMatchObject( {
			path: '/pwforms/v1/responses/81',
			method: 'PATCH',
			data: expect.objectContaining( { page_index: 0 } ),
		} );
		expect( fetchMock.mock.calls.some( ( [ url ] ) => String( url ).endsWith( '/complete' ) ) ).toBe( false );

		for ( const variant of [ 'missing', 'ambiguous' ] ) {
			fetchMock.mockReset();
			const f = twoPageForm();
			const next = f.querySelector( '[data-page-index="0"] [data-pwforms-action="next"]' );
			if ( variant === 'missing' ) {
				next.remove();
			} else {
				next.after( next.cloneNode( true ) );
			}
			bindForm( f );
			dispatchSubmit( f, f.querySelector( '[data-page-index="1"] [data-pwforms-action="submit"]' ) );
			await flushFrontend();
			expect( fetchMock ).not.toHaveBeenCalled();
		}
	} );

	it( 'prunes visited forward pages after earlier save and after visibility invalidation', async () => {
		const condHtml = ( value = '' ) =>
			nextPageHtml( 1 )
				.replace( 'data-page-index="1"', 'data-page-index="1" data-pwforms-condition-id="condition-1"' )
				.replace( 'name="message"', `name="field_1" value="${ value }"` );
		fetchMock
			.mockReturnValueOnce( mockFetchResponse( { response_id: 82, token: 'tok', visible_page_indexes: [ 0, 1 ] } ) )
			.mockReturnValueOnce( mockFetchResponse( { next_page_index: 1, next_page_html: condHtml(), is_last_page: false, visible_page_indexes: [ 0, 1 ], page_history: [ 0 ] } ) )
			.mockReturnValueOnce( mockFetchResponse( { next_page_index: 1, next_page_html: condHtml(), is_last_page: false, visible_page_indexes: [ 0, 1 ], page_history: [ 0 ] } ) )
			.mockReturnValueOnce( mockFetchResponse( { next_page_index: 1, next_page_html: condHtml( 'Server refreshed' ), is_last_page: false, visible_page_indexes: [ 0, 1 ], page_history: [ 0 ] } ) );
		const form = conditionalPagesForm( [ '', '=%field_0% == "show"' ] );
		const gate = form.querySelector( '[name="field_0"]' );
		gate.value = 'show';
		bindForm( form );

		form.querySelector( '[data-page-index="0"] [data-pwforms-action="next"]' ).click();
		await flushFrontend();
		const forward = form.querySelector( '[data-page-index="1"]' );
		forward.querySelector( '[name="field_1"]' ).value = 'Unsent edit';
		forward.querySelector( '[data-pwforms-action="previous"]' ).click();
		form.querySelector( '[data-page-index="0"] [data-pwforms-action="next"]' ).click();
		await flushFrontend();
		expect( form.querySelector( '[data-page-index="1"] [name="field_1"]' ).value ).toBe( '' );

		forward.querySelector( '[data-pwforms-action="previous"]' ).click();
		dispatchInput( gate, 'hide' );
		expect( forward.hidden ).toBe( true );
		dispatchInput( gate, 'show' );
		form.querySelector( '[data-page-index="0"] [data-pwforms-action="next"]' ).click();
		await flushFrontend();
		expect( form.querySelector( '[data-page-index="1"] [name="field_1"]' ).value ).toBe( 'Server refreshed' );
	} );

	it( 'requires distinct authored Submit proxy on conditional terminal route and isolates proxies per embed', async () => {
		fetchMock
			.mockReturnValueOnce( mockFetchResponse( { response_id: 83, token: 'tok', visible_page_indexes: [ 0, 1 ] } ) )
			.mockReturnValueOnce( mockFetchResponse( { is_last_page: true, visible_page_indexes: [ 0 ], page_history: [ 0 ] } ) )
			.mockReturnValueOnce( mockFetchResponse( { is_last_page: true, visible_page_indexes: [ 0 ], page_history: [ 0 ] } ) )
			.mockReturnValueOnce( mockFetchResponse( { success: true, confirmation: { redirect_url: '/thanks/' } } ) );
		const first = twoPageForm( 'first-instance' );
		const second = first.cloneNode( true );
		second.dataset.pwformsInstance = 'second-instance';
		document.body.append( second );
		first.querySelector( '[name="name"]' ).value = 'Current';
		bindForm( first );
		bindForm( second );

		const next = first.querySelector( '[data-page-index="0"] [data-pwforms-action="next"]' );
		next.click();
		await flushFrontend();

		expect( fetchMock ).toHaveBeenCalledTimes( 2 );
		expect( next.disabled ).toBe( true );
		const proxy = first.querySelector( '[data-pwforms-terminal-submit-proxy] [data-pwforms-action="submit"]' );
		expect( proxy ).not.toBeNull();
		expect( proxy.disabled ).toBe( false );
		expect( second.querySelector( '[data-pwforms-terminal-submit-proxy]' ) ).toBeNull();
		expect( second.querySelector( '[data-pwforms-action="next"]' ).disabled ).toBe( false );

		dispatchSubmit( first, proxy );
		await flushFrontend();
		expect( parseFetchCall( fetchMock, -1 ) ).toMatchObject( { path: '/pwforms/v1/responses/83/complete', method: 'POST' } );
		expect( assignMock ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'starts on first condition-visible page, keeps hidden successor available, clears stale single-page progress, and composes showPage', () => {
		const skippedFirst = conditionalPagesForm( [ '=false', '', '' ] );
		bindForm( skippedFirst );
		const p = skippedFirst.querySelectorAll( '.pwforms-page' );
		expect( [ p[ 0 ].hidden, p[ 1 ].hidden, p[ 2 ].hidden ] ).toEqual( [ true, false, true ] );
		expect( p[ 1 ].dataset.pwformsNavActive ).toBe( 'true' );

		const hiddenNext = conditionalPagesForm( [ '', '=isEmpty(%field_0%)' ] );
		bindForm( hiddenNext );
		const nextBtn = hiddenNext.querySelector( '[data-page-index="0"] [data-pwforms-action="next"]' );
		dispatchInput( hiddenNext.querySelector( '[name="field_0"]' ), 'hide successor' );
		expect( nextBtn.disabled ).toBe( false );
		expect( nextBtn.hasAttribute( 'data-pwforms-action-unavailable' ) ).toBe( false );

		const singleVis = conditionalPagesForm( [ '', '=false' ], { staleProgress: true, semanticLabels: true } );
		bindForm( singleVis );
		const progress = singleVis.querySelector( '[data-pwforms-progress]' );
		expect( progress.hidden ).toBe( true );
		expect( progress.textContent ).toBe( '' );

		const form = twoPageForm();
		const pages = Array.from( form.querySelectorAll( '.pwforms-page' ) );
		pages[ 1 ].dataset.pwformsConditionVisible = 'false';
		showPage( pages, 1 );
		expect( pages[ 0 ].hidden ).toBe( true );
		expect( pages[ 1 ].hidden ).toBe( true );
		expect( pages[ 1 ].dataset.pwformsNavActive ).toBe( 'true' );
	} );

	it.each( [
		[ 'empty redirect', '', false ],
		[ 'same-document hash redirect', '/contact/#complete', false ],
		[ 'different-document redirect', '/thanks/', true ],
	] )( 'auto-submits all-hidden pages once for %s', async ( _label, redirectUrl, shouldRedirect ) => {
		expect( isSameDocumentUrl( '' ) ).toBe( true );
		expect( isSameDocumentUrl( '/contact/#done' ) ).toBe( true );
		expect( isSameDocumentUrl( '/thanks/' ) ).toBe( false );

		const form = conditionalPagesForm( [ '=false', '=false' ] );
		fetchMock.mockReturnValueOnce( mockFetchResponse( { success: true, confirmation: { redirect_url: redirectUrl } } ) );
		bindForm( form );
		bindForm( form );
		await flushFrontend();

		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
		expect( parseFetchCall( fetchMock, 0 ) ).toMatchObject( {
			path: '/pwforms/v1/submissions',
			data: expect.objectContaining( { values: {} } ),
		} );
		expect( assignMock ).toHaveBeenCalledTimes( shouldRedirect ? 1 : 0 );
		expect( form.querySelector( '[data-pwforms-message]' ).classList.contains( 'is-success' ) ).toBe( ! shouldRedirect );
		expect( form.getAttribute( 'aria-busy' ) ).toBe( 'false' );
	} );

	it( 'reports all-hidden auto-submit failure without retrying on rebind', async () => {
		const form = conditionalPagesForm( [ '=false', '=false' ] );
		fetchMock.mockReturnValueOnce( mockFetchError( { message: 'Network unavailable.' }, 503 ) );
		bindForm( form );
		await flushFrontend();
		bindForm( form );
		await flushFrontend();

		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
		expect( form.querySelector( '[data-pwforms-message]' ).textContent ).toBe( 'Network unavailable.' );
		expect( assignMock ).not.toHaveBeenCalled();
	} );

	it( 'follows server visible routes, skips hidden pages, resets to first visible page, and handles server-authorized replacement', async () => {
		const form = conditionalPagesForm( [ '', '=false', '' ] );
		fetchMock
			.mockReturnValueOnce( mockFetchResponse( { response_id: 91, token: 'tok', visible_page_indexes: [ 0, 2 ] } ) )
			.mockReturnValueOnce(
				mockFetchResponse( {
					success: true,
					next_page_index: 2,
					next_page_html: nextPageHtml( 2, '<button type="reset" data-pwforms-action="reset">Reset</button>' ),
					is_last_page: false,
					visible_page_indexes: [ 0, 2 ],
					visible_page_count: 2,
					page_history: [ 0 ],
				} )
			)
			.mockReturnValueOnce( mockFetchNoContent() );
		bindForm( form );
		form.querySelector( '[name="field_0"]' ).value = 'Visible';
		form.querySelector( '[data-page-index="0"] [data-pwforms-action="next"]' ).click();
		await flushFrontend();

		const pages = form.querySelectorAll( '.pwforms-page' );
		expect( [ pages[ 0 ].hidden, pages[ 1 ].hidden, pages[ 2 ].hidden ] ).toEqual( [ true, true, false ] );
		pages[ 2 ].querySelector( '[data-pwforms-action="previous"]' ).click();
		expect( [ pages[ 0 ].hidden, pages[ 1 ].hidden ] ).toEqual( [ false, true ] );
		expect( fetchMock ).toHaveBeenCalledTimes( 2 );

		fetchMock.mockReset();
		const overrideForm = conditionalPagesForm( [ '', '=false' ] );
		fetchMock
			.mockReturnValueOnce( mockFetchResponse( { response_id: 94, token: 'tok' } ) )
			.mockReturnValueOnce(
				mockFetchResponse( {
					next_page_index: 1,
					next_page_html: nextPageHtml( 1 )
						.replace( 'data-page-index="1"', 'data-page-index="1" data-pwforms-condition-id="condition-1"' )
						.replace( 'name="message"', 'name="field_1"' ),
					is_last_page: false,
					visible_page_indexes: [ 0 ],
					page_history: [ 0 ],
				} )
			);
		bindForm( overrideForm );
		overrideForm.querySelector( '[name="field_0"]' ).value = 'Visible';
		overrideForm.querySelector( '[data-page-index="0"] [data-pwforms-action="next"]' ).click();
		await flushFrontend();

		const target = overrideForm.querySelector( '[data-page-index="1"]' );
		expect( target.dataset.pwformsServerVisible ).toBe( 'true' );
		expect( target.hidden ).toBe( false );
		dispatchInput( target.querySelector( '[name="field_1"]' ), 'Local edit' );
		expect( target.hidden ).toBe( false );
		dispatchInput( overrideForm.querySelector( '[name="field_0"]' ) );
		expect( target.hasAttribute( 'data-pwforms-server-visible' ) ).toBe( false );
		expect( target.hidden ).toBe( true );
	} );

	it( 'executes create -> PATCH -> complete -> redirect, locks bfcache pageshow, and handles inline completion', async () => {
		mockTwoPageFlow( fetchMock, '/thanks/' );
		const form = twoPageForm();
		form.querySelector( '[name="name"]' ).value = 'Ada';
		bindForm( form );

		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushFrontend();

		expect( parseFetchCall( fetchMock, 0 ) ).toMatchObject( { path: '/pwforms/v1/responses', method: 'POST' } );
		expect( parseFetchCall( fetchMock, 1 ) ).toMatchObject( {
			path: '/pwforms/v1/responses/99',
			method: 'PATCH',
			headers: expect.objectContaining( { 'X-PWForms-Token': 'tok-123' } ),
			data: { page_index: 0, values: { name: 'Ada' }, sensitive_values: {} },
		} );
		expect( document.activeElement ).toBe( form.querySelector( '[name="message"]' ) );

		const pages = form.querySelectorAll( '.pwforms-page' );
		pages[ 1 ].querySelector( '[data-pwforms-action="previous"]' ).click();
		expect( fetchMock ).toHaveBeenCalledTimes( 2 );
		expect( pages[ 0 ].style.display ).toBe( '' );
		expect( document.activeElement ).toBe( pages[ 0 ].querySelector( '[name="name"]' ) );

		fetchMock.mockReset();
		mockTwoPageFlow( fetchMock, '/thanks/' );
		const form2 = twoPageForm();
		form2.querySelector( '[name="name"]' ).value = 'Ada';
		bindForm( form2 );
		form2.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushFrontend();
		form2.querySelector( '[name="message"]' ).value = 'Hello';
		await submitForm( form2 );
		await flushFrontend();

		expect( parseFetchCall( fetchMock, 2 ) ).toMatchObject( {
			path: '/pwforms/v1/responses/99',
			method: 'PATCH',
			data: { page_index: 1, values: { message: 'Hello' }, sensitive_values: {} },
		} );
		expect( parseFetchCall( fetchMock, 3 ) ).toMatchObject( {
			path: '/pwforms/v1/responses/99/complete',
			method: 'POST',
			data: { sensitive_values: {} },
		} );
		expect( assignMock ).toHaveBeenCalledWith( '/thanks/' );
		expect( form2.dataset.pwformsRedirectCompleted ).toBe( 'true' );
		expect( form2.querySelector( '.pwforms-form__content' ).hidden ).toBe( true );

		window.dispatchEvent( new Event( 'pageshow' ) );
		await submitForm( form2 );
		await flushFrontend();
		expect( fetchMock ).toHaveBeenCalledTimes( 4 );

		fetchMock.mockReset();
		mockTwoPageFlow( fetchMock, '' );
		const inlineForm = twoPageForm( 'inline-complete' );
		bindForm( inlineForm );
		inlineForm.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushFrontend();
		inlineForm.querySelector( '[data-pwforms-action="submit"]' ).click();
		await flushFrontend();
		expect( inlineForm.getAttribute( 'aria-busy' ) ).toBe( 'false' );
		expect( inlineForm.classList.contains( 'pwforms-form--submitted' ) ).toBe( false );
		expect( inlineForm.querySelector( '.pwforms-form__content' ).hidden ).toBe( false );
		expect( inlineForm.querySelector( '[data-pwforms-message]' ).classList.contains( 'is-success' ) ).toBe( true );
	} );

	it( 'rolls back history on redirect throw so retry creates a new draft, and stays terminal if rollback also throws', async () => {
		mockTwoPageFlow( fetchMock, '/thanks/', 99, 'tok-99' )
			.mockReturnValueOnce( mockFetchResponse( { response_id: 100, token: 'tok-100', page_count: 2 } ) )
			.mockReturnValueOnce( mockFetchResponse( { success: true, is_last_page: true, page_count: 2 } ) )
			.mockReturnValueOnce( mockFetchResponse( { success: true, confirmation: { redirect_url: '' } } ) );
		navigator.go = jest.fn( () => {
			throw new Error( 'Navigation failed' );
		} );

		const form = twoPageForm();
		bindForm( form );
		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushFrontend();
		await submitForm( form );
		await flushFrontend();

		expect( window.history.state?.pwformsCompletedInstances ).toBeUndefined();
		expect( form.dataset.pwformsRedirectCompleted ).toBeUndefined();
		expect( form.querySelector( '.pwforms-form__content' ).hidden ).toBe( false );
		expect( form.querySelector( '[data-pwforms-message]' ).classList.contains( 'is-success' ) ).toBe( true );

		await submitForm( form );
		await flushFrontend();
		expect( parseFetchCall( fetchMock, 4 ) ).toMatchObject( { path: '/pwforms/v1/responses', method: 'POST' } );
		expect( parseFetchCall( fetchMock, 6 ) ).toMatchObject( { path: '/pwforms/v1/responses/100/complete', method: 'POST' } );

		fetchMock.mockReset();
		mockTwoPageFlow( fetchMock, '/thanks/' );
		const origReplace = window.history.replaceState.bind( window.history );
		const spy = jest
			.spyOn( window.history, 'replaceState' )
			.mockImplementationOnce( origReplace )
			.mockImplementationOnce( () => {
				throw new DOMException( 'Blocked', 'SecurityError' );
			} );
		const form2 = twoPageForm();
		bindForm( form2 );
		form2.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushFrontend();
		await submitForm( form2 );
		await flushFrontend();

		expect( form2.dataset.pwformsRedirectCompleted ).toBe( 'true' );
		expect( form2.classList.contains( 'pwforms-form--submitted' ) ).toBe( true );
		expect( form2.querySelector( '.pwforms-form__content' ).hidden ).toBe( true );
		await submitForm( form2 );
		expect( fetchMock ).toHaveBeenCalledTimes( 4 );
		spy.mockRestore();
	} );

	it( 'abandons draft on confirmed Reset, cancels cleanly, and ignores Reset while pending', async () => {
		const pageTwo = '<div class="pwforms-page" data-page-index="1"><div><textarea name="message">Authored</textarea><button type="button" data-pwforms-action="previous">Back</button><button type="reset" data-pwforms-action="reset">Reset</button></div></div>';
		fetchMock
			.mockReturnValueOnce( mockFetchResponse( { response_id: 99, token: 'tok', page_count: 2 } ) )
			.mockReturnValueOnce( mockFetchResponse( { success: true, next_page_index: 1, next_page_html: pageTwo, is_last_page: false, page_count: 2 } ) )
			.mockReturnValueOnce( mockFetchNoContent() )
			.mockReturnValueOnce( mockFetchResponse( { response_id: 100, token: 'new-tok', page_count: 2 } ) )
			.mockReturnValueOnce( mockFetchResponse( { success: true, next_page_index: 1, next_page_html: nextPageHtml( 1 ), is_last_page: false, page_count: 2 } ) );
		const form = twoPageForm();
		const first = form.querySelector( '[name="name"]' );
		first.defaultValue = 'Authored name';
		first.value = 'Draft value';
		bindForm( form );

		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushFrontend();
		const second = form.querySelector( '[name="message"]' );
		second.value = 'Changed';
		second.focus();
		window.confirm.mockReturnValueOnce( false );
		const reset = form.querySelector( '[data-pwforms-action="reset"]' );
		reset.dispatchEvent( new window.MouseEvent( 'pointerdown', { bubbles: true } ) );
		reset.focus();
		reset.dispatchEvent( new window.MouseEvent( 'click', { bubbles: true, cancelable: true, detail: 1 } ) );
		expect( second.value ).toBe( 'Changed' );
		expect( document.activeElement ).toBe( second );
		expect( fetchMock ).toHaveBeenCalledTimes( 2 );

		reset.click();
		await flushFrontend();
		expect( parseFetchCall( fetchMock, -1 ) ).toMatchObject( {
			path: '/pwforms/v1/responses/99',
			method: 'DELETE',
			headers: expect.objectContaining( { 'X-PWForms-Token': 'tok' } ),
		} );
		expect( first.value ).toBe( 'Authored name' );
		expect( document.activeElement ).toBe( first );

		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushFrontend();
		expect( parseFetchCall( fetchMock, 3 ) ).toMatchObject( { path: '/pwforms/v1/responses', method: 'POST' } );
		expect( parseFetchCall( fetchMock, 4 ) ).toMatchObject( {
			path: '/pwforms/v1/responses/100',
			headers: expect.objectContaining( { 'X-PWForms-Token': 'new-tok' } ),
		} );

		fetchMock.mockReset();
		fetchMock.mockReturnValueOnce( new Promise( () => {} ) );
		const pendingForm = twoPageForm();
		const resetBtn = document.createElement( 'button' );
		resetBtn.type = 'reset';
		resetBtn.dataset.pwformsAction = 'reset';
		pendingForm.querySelector( '.pwforms-page' ).append( resetBtn );
		bindForm( pendingForm );
		window.confirm.mockClear();
		pendingForm.querySelector( '[data-pwforms-action="next"]' ).click();
		resetBtn.click();
		expect( window.confirm ).not.toHaveBeenCalled();
	} );

	it( 'applies 400 field_errors from PATCH and returns to an errored earlier page on complete failure', async () => {
		fetchMock
			.mockReturnValueOnce( mockFetchResponse( { response_id: 99, token: 'tok', page_count: 2 } ) )
			.mockReturnValueOnce( mockFetchError( { message: 'Invalid', data: { field_errors: { name: [ 'Required' ] } } } ) );
		const form = twoPageForm();
		form.querySelector( '[data-page-index="0"] .pwforms-field' ).insertAdjacentHTML(
			'beforeend',
			'<span class="pwforms-field__error" id="pwforms-error-name" data-pwforms-error-for="name" hidden></span>'
		);
		form.querySelector( '[name="name"]' ).setAttribute( 'aria-describedby', 'pwforms-error-name' );
		bindForm( form );
		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushFrontend();
		expect( form.querySelector( '#pwforms-error-name' ).hidden ).toBe( false );
		expect( Array.from( form.querySelectorAll( '#pwforms-error-name li' ) ).map( ( li ) => li.textContent ) ).toEqual( [ 'Required' ] );

		fetchMock.mockReset();
		fetchMock
			.mockReturnValueOnce( mockFetchResponse( { response_id: 99, token: 'tok', page_count: 2 } ) )
			.mockReturnValueOnce(
				mockFetchResponse( {
					next_page_index: 1,
					next_page_html: nextPageHtml( 1, '<div data-pwforms-validation-message role="alert"></div>' ),
					is_last_page: false,
					visible_page_indexes: [ 0, 1 ],
					page_history: [ 0 ],
				} )
			)
			.mockReturnValueOnce( mockFetchResponse( { is_last_page: true, visible_page_indexes: [ 0, 1 ], page_history: [ 0, 1 ] } ) )
			.mockReturnValueOnce( mockFetchError( { message: 'Fix fields', data: { field_errors: { name: [ 'Already taken' ] } } } ) );
		const form2 = twoPageForm();
		const p0 = form2.querySelector( '[data-page-index="0"]' );
		const name = p0.querySelector( '[name="name"]' );
		name.closest( '.pwforms-field' ).insertAdjacentHTML( 'beforeend', '<div class="pwforms-field__error" id="pwforms-error-name" data-pwforms-error-for="name" hidden></div>' );
		p0.querySelector( '.wp-block-buttons' ).insertAdjacentHTML( 'beforebegin', '<div data-pwforms-validation-message role="alert"></div>' );
		bindForm( form2 );

		p0.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushFrontend();
		dispatchSubmit( form2, form2.querySelector( '[data-page-index="1"] [data-pwforms-action="submit"]' ) );
		await flushFrontend();

		expect( p0.hidden ).toBe( false );
		expect( form2.querySelector( '[data-page-index="1"]' ).hidden ).toBe( true );
		expect( name.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( p0.querySelector( '[data-pwforms-error-for="name"]' ).textContent ).toContain( 'Already taken' );
		expect( document.activeElement ).toBe( name );
	} );
} );
