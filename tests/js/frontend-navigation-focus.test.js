import {
	bindForm,
	navigator,
	replacePageContent,
} from '../../src/js/frontend/index';
import { focusNavigationDestination } from '../../src/js/frontend/navigation-focus';
import {
	buildForm,
	flushFrontend,
	installFetchMock,
	mockFetchResponse,
} from './helpers/frontend-dom';

const emptyDestinationHtml = () => `
	<div class="pwforms-page" data-page-index="1" data-page-key="finish" role="group" tabindex="-1" aria-label="Step 2 of 2" data-pwforms-page-label-source="step">
		<div class="pwforms-page__content">
			<div class="wp-block-buttons">
				<button type="button" data-pwforms-action="previous">Back</button>
				<button type="submit" data-pwforms-action="submit">Send</button>
			</div>
		</div>
	</div>`;

const navForm = () =>
	buildForm( `
		<form data-pwforms-form data-form-id="42" class="pwforms-form">
			<p data-pwforms-message data-pwforms-status-message></p>
			<div class="pwforms-form__content">
				<div class="pwforms-page" data-page-index="0" data-page-key="start" role="group" tabindex="-1" aria-label="Step 1 of 2" data-pwforms-page-label-source="step">
					<div class="pwforms-page__content">
						<label>Name <input name="name" value="Ada" /></label>
						<button type="button" data-pwforms-action="next">Next</button>
						<button type="reset" data-pwforms-action="reset">Reset</button>
					</div>
				</div>
				${ emptyDestinationHtml() }
			</div>
		</form>` );

describe( 'async multi-page transition focus', () => {
	let fetchMock;

	beforeEach( () => {
		fetchMock = installFetchMock();
		navigator.go = jest.fn();
		window.confirm = jest.fn( () => true );
	} );

	it( 'keeps focus inside the form while navigation is pending', async () => {
		let rejectReq;
		fetchMock.mockReturnValueOnce(
			new Promise( ( _resolve, reject ) => {
				rejectReq = reject;
			} )
		);
		const form = navForm();
		bindForm( form );
		const next = form.querySelector( '[data-pwforms-action="next"]' );
		next.focus();
		next.click();
		await flushFrontend( 2 );

		expect( form.getAttribute( 'aria-busy' ) ).toBe( 'true' );
		expect( next.disabled ).toBe( true );
		expect( form.querySelector( '[data-pwforms-action="reset"]' ).disabled ).toBe( true );
		expect( form.contains( document.activeElement ) ).toBe( true );
		expect( document.activeElement ).not.toBe( document.body );

		rejectReq( new Error( 'stop' ) );
		await flushFrontend();
	} );

	it( 'focuses the labelled visible page fallback after successful navigation', async () => {
		fetchMock
			.mockReturnValueOnce(
				mockFetchResponse( { response_id: 99, token: 'tok', page_count: 2, visible_page_indexes: [ 0, 1 ] } )
			)
			.mockReturnValueOnce(
				mockFetchResponse( {
					success: true,
					next_page_index: 1,
					next_page_html: emptyDestinationHtml(),
					is_last_page: false,
					page_count: 2,
					visible_page_indexes: [ 0, 1 ],
					page_history: [ 0 ],
				} )
			);
		const form = navForm();
		bindForm( form );
		const next = form.querySelector( '[data-pwforms-action="next"]' );
		next.focus();
		next.click();
		await flushFrontend();

		const destination = form.querySelector( '.pwforms-page[data-page-index="1"]' );
		expect( destination.hidden ).toBe( false );
		expect( destination.getAttribute( 'tabindex' ) ).toBe( '-1' );
		expect( destination.getAttribute( 'aria-label' ) || destination.getAttribute( 'aria-labelledby' ) ).toBeTruthy();
		expect( document.activeElement ).toBe( destination );
		expect( form.querySelector( '[data-pwforms-progress]' ).hidden ).toBe( false );
	} );

	it( 'restores focus to the activating button with alert status on failure', async () => {
		fetchMock.mockRejectedValueOnce( new Error( 'Network unavailable' ) );
		const form = navForm();
		bindForm( form );
		const next = form.querySelector( '[data-pwforms-action="next"]' );
		next.focus();
		next.click();
		await flushFrontend();

		const status = form.querySelector( '[data-pwforms-status-message]' );
		expect( status.textContent ).toBe( 'Network unavailable' );
		expect( status.getAttribute( 'role' ) ).toBe( 'alert' );
		expect( status.getAttribute( 'aria-live' ) ).toBe( 'assertive' );
		expect( next.disabled ).toBe( false );
		expect( document.activeElement ).toBe( next );
	} );
} );

describe( 'navigation destination focus order', () => {
	test.each( [
		[
			'invalid field first',
			'<input aria-invalid="true" name="invalid" /><input name="ordinary" /><h2>Heading</h2>',
			'[name="invalid"]',
		],
		[
			'ordinary field when invalid fields are ineligible',
			'<input aria-invalid="true" disabled /><div hidden><input aria-invalid="true" /></div><input type="hidden" aria-invalid="true" /><input name="ordinary" /><h2>Heading</h2>',
			'[name="ordinary"]',
		],
		[
			'heading when no eligible field exists',
			'<div hidden><input name="hidden" /></div><h2>Heading</h2>',
			'h2',
		],
		[
			'labelled page fallback when heading is hidden',
			'<input name="disabled" disabled /><h2 hidden>Hidden</h2>',
			null,
		],
	] )( 'focuses %s', ( _label, content, selector ) => {
		document.body.innerHTML = `<div class="pwforms-page" role="group" tabindex="-1" aria-label="Step 2 of 2">${ content }</div>`;
		const page = document.querySelector( '.pwforms-page' );
		const expected = selector ? page.querySelector( selector ) : page;

		expect( focusNavigationDestination( page ) ).toBe( expected );
		expect( document.activeElement ).toBe( expected );
		expect( selector !== 'h2' || expected.getAttribute( 'tabindex' ) === '-1' ).toBe( true );
	} );
} );

describe( 'page semantic identity', () => {
	it( 'isolates managed headings across repeated embeds and preserves authored anchors', () => {
		document.body.innerHTML = [ 1, 2 ]
			.map(
				() => `<form data-pwforms-form data-form-id="42">
					<div class="pwforms-page" data-page-index="0" role="group" tabindex="-1" aria-labelledby="server-heading" data-pwforms-page-label-source="heading">
						<div class="pwforms-page__content"><h2 id="server-heading" data-pwforms-generated-heading-id>Review details</h2></div>
					</div>
				</form>`
			)
			.join( '' );
		const forms = Array.from( document.querySelectorAll( '[data-pwforms-form]' ) );
		forms.forEach( bindForm );
		const refs = forms.map( ( f ) => f.querySelector( '.pwforms-page' ).getAttribute( 'aria-labelledby' ) );

		expect( refs[ 0 ] ).not.toBe( refs[ 1 ] );
		forms.forEach( ( f, i ) => {
			expect( f.querySelector( `#${ refs[ i ] }` ) ).not.toBeNull();
			expect( f.querySelector( 'h2' ).hasAttribute( 'id' ) ).toBe( false );
		} );

		const anchored = buildForm(
			`<form data-pwforms-form data-form-id="42">
				<div class="pwforms-page" data-page-index="0" role="group" tabindex="-1" aria-labelledby="details-anchor" data-pwforms-page-label-source="heading">
					<div class="pwforms-page__content"><h2 id="details-anchor">Review <em>details</em></h2></div>
				</div>
			</form>`
		);
		bindForm( anchored );
		const ref = anchored.querySelector( '.pwforms-page' ).getAttribute( 'aria-labelledby' );
		expect( anchored.querySelector( 'h2' ).id ).toBe( 'details-anchor' );
		expect( ref ).not.toBe( 'details-anchor' );
		expect( anchored.querySelector( `#${ ref }` ).textContent ).toBe( 'Review details' );
	} );

	it( 'remaps managed headings and wrapper semantics on REST replacement, even while hidden', () => {
		const form = buildForm(
			`<form data-pwforms-form data-form-id="42">
				<div class="pwforms-page" data-page-index="0" aria-label="Step 1" data-pwforms-page-label-source="step"><div class="pwforms-page__content">Start</div></div>
				<div class="pwforms-page" data-page-index="1" hidden aria-label="Old" data-pwforms-page-label-source="step"><div class="pwforms-page__content">Old</div></div>
			</form>`
		);
		const page = form.querySelector( '.pwforms-page[data-page-index="1"]' );
		bindForm( form );

		replacePageContent(
			form,
			page,
			'<div class="pwforms-page" data-page-index="1" role="group" tabindex="-1" aria-labelledby="server-heading" data-pwforms-page-label-source="heading"><div class="pwforms-page__content"><h2 id="server-heading" data-pwforms-generated-heading-id>Review details</h2></div></div>'
		);
		const ref = page.getAttribute( 'aria-labelledby' );
		expect( page.hidden ).toBe( true );
		expect( page.getAttribute( 'role' ) ).toBe( 'group' );
		expect( page.hasAttribute( 'aria-label' ) ).toBe( false );
		expect( ref ).toBeTruthy();
		expect( ref ).not.toBe( 'server-heading' );
		expect( form.querySelector( `#${ ref }` )?.textContent ).toBe( 'Review details' );

		replacePageContent(
			form,
			page,
			'<div class="pwforms-page" data-page-index="1" role="group" tabindex="-1" aria-labelledby="details-anchor" data-pwforms-page-label-source="heading"><div class="pwforms-page__content"><h2 id="details-anchor">Authored</h2></div></div>'
		);
		expect( page.querySelector( 'h2' ).id ).toBe( 'details-anchor' );
		expect( page.getAttribute( 'aria-labelledby' ) ).not.toBe( 'details-anchor' );

		replacePageContent( form, page, emptyDestinationHtml() );
		expect( page.getAttribute( 'aria-label' ) ).toBe( 'Step 2 of 2' );
		expect( page.hasAttribute( 'aria-labelledby' ) ).toBe( false );
	} );
} );
