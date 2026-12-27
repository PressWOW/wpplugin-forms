/**
 * Async multi-page transition focus contracts.
 *
 * @package
 */

import apiFetch from '@wordpress/api-fetch';
import {
	bindForm,
	navigator,
	replacePageContent,
} from '../../src/js/frontend/index';
import { focusNavigationDestination } from '../../src/js/frontend/navigation-focus';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/i18n', () => ( {
	__: ( text ) => text,
} ) );

if ( typeof globalThis.CSS === 'undefined' ) {
	globalThis.CSS = {};
}
if ( typeof globalThis.CSS.escape !== 'function' ) {
	globalThis.CSS.escape = ( value ) =>
		String( value ).replace( /[^a-zA-Z0-9_-]/g, '\\$&' );
}

const deferred = () => {
	let resolve;
	let reject;
	const promise = new Promise( ( onResolve, onReject ) => {
		resolve = onResolve;
		reject = onReject;
	} );

	return { promise, resolve, reject };
};

const flushPromises = () =>
	new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

const emptyDestinationHtml = () => `
	<div class="pwforms-page" data-page-index="1" data-page-key="finish" role="group" tabindex="-1" aria-label="Step 2 of 2" data-pwforms-page-label-source="step">
		<div class="pwforms-page__content">
			<div class="wp-block-buttons">
				<button type="button" data-pwforms-action="previous">Back</button>
				<button type="submit" data-pwforms-action="submit">Send</button>
			</div>
		</div>
	</div>
`;

const buildForm = () => {
	document.body.innerHTML = `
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
				<div class="pwforms-page" data-page-index="1" data-page-key="finish" role="group" tabindex="-1" aria-label="Step 2 of 2" data-pwforms-page-label-source="step">
					<div class="pwforms-page__content">
						<button type="button" data-pwforms-action="previous">Back</button>
						<button type="submit" data-pwforms-action="submit">Send</button>
					</div>
				</div>
			</div>
		</form>
	`;

	return document.querySelector( 'form' );
};

describe( 'async multi-page transition focus', () => {
	beforeEach( () => {
		apiFetch.mockReset();
		navigator.go = jest.fn();
		window.confirm = jest.fn( () => true );
	} );

	it( 'keeps focus inside the form while navigation is pending', async () => {
		const create = deferred();
		apiFetch.mockReturnValueOnce( create.promise );
		const form = buildForm();
		bindForm( form );
		const next = form.querySelector( '[data-pwforms-action="next"]' );
		const reset = form.querySelector( '[data-pwforms-action="reset"]' );
		next.focus();
		next.click();
		await Promise.resolve();

		expect( form.getAttribute( 'aria-busy' ) ).toBe( 'true' );
		expect( next.disabled ).toBe( true );
		expect( reset.disabled ).toBe( true );
		expect( form.contains( document.activeElement ) ).toBe( true );
		expect( document.activeElement ).not.toBe( document.body );

		create.reject( new Error( 'stop pending test' ) );
		await create.promise.catch( () => {} );
		await flushPromises();
	} );

	it( 'focuses the labelled visible page fallback after successful navigation', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				response_id: 99,
				token: 'token',
				page_count: 2,
				visible_page_indexes: [ 0, 1 ],
			} )
			.mockResolvedValueOnce( {
				success: true,
				next_page_index: 1,
				next_page_html: emptyDestinationHtml(),
				is_last_page: false,
				page_count: 2,
				visible_page_indexes: [ 0, 1 ],
				page_history: [ 0 ],
			} );
		const form = buildForm();
		bindForm( form );
		const next = form.querySelector( '[data-pwforms-action="next"]' );
		next.focus();
		next.click();
		await flushPromises();
		await flushPromises();

		const destination = form.querySelector(
			'.pwforms-page[data-page-index="1"]'
		);
		expect( destination.hidden ).toBe( false );
		expect( destination.getAttribute( 'tabindex' ) ).toBe( '-1' );
		expect(
			destination.getAttribute( 'aria-label' ) ||
				destination.getAttribute( 'aria-labelledby' )
		).toBeTruthy();
		expect( document.activeElement ).toBe( destination );
		expect(
			form.querySelector( '[data-pwforms-progress]' ).textContent
		).toBe( 'Step 2 of 2' );
	} );

	it( 'restores the activating intent after a failed transition', async () => {
		apiFetch.mockRejectedValueOnce( new Error( 'Network unavailable' ) );
		const form = buildForm();
		bindForm( form );
		const next = form.querySelector( '[data-pwforms-action="next"]' );
		next.focus();
		next.click();
		await flushPromises();
		await flushPromises();

		const status = form.querySelector( '[data-pwforms-status-message]' );
		expect( status.textContent ).toBe( 'Network unavailable' );
		expect( status.getAttribute( 'role' ) ).toBe( 'alert' );
		expect( status.getAttribute( 'aria-live' ) ).toBe( 'assertive' );
		expect( next.disabled ).toBe( false );
		expect( document.activeElement ).toBe( next );
	} );
} );

describe( 'navigation destination focus order', () => {
	const pageWith = ( content ) => {
		document.body.innerHTML = `<div class="pwforms-page" role="group" tabindex="-1" aria-label="Step 2 of 2">${ content }</div>`;
		return document.querySelector( '.pwforms-page' );
	};

	it( 'prefers an eligible invalid field over every later target', () => {
		const page = pageWith( `
			<input aria-invalid="true" name="invalid" />
			<input name="ordinary" />
			<h2>Authored heading</h2>
		` );

		expect( focusNavigationDestination( page ) ).toBe(
			page.querySelector( '[name="invalid"]' )
		);
		expect( document.activeElement ).toBe(
			page.querySelector( '[name="invalid"]' )
		);
	} );

	it( 'skips disabled and hidden fields before choosing an ordinary field', () => {
		const page = pageWith( `
			<input aria-invalid="true" name="disabled-invalid" disabled />
			<div hidden><input aria-invalid="true" name="hidden-invalid" /></div>
			<input type="hidden" aria-invalid="true" name="typed-hidden" />
			<input name="ordinary" />
			<h2>Authored heading</h2>
		` );

		expect( focusNavigationDestination( page ) ).toBe(
			page.querySelector( '[name="ordinary"]' )
		);
	} );

	it( 'uses a meaningful authored heading when no eligible field exists', () => {
		const page = pageWith( `
			<div hidden><input name="hidden" /></div>
			<h2>Authored heading</h2>
		` );
		const heading = page.querySelector( 'h2' );

		expect( focusNavigationDestination( page ) ).toBe( heading );
		expect( heading.getAttribute( 'tabindex' ) ).toBe( '-1' );
	} );

	it( 'skips hidden headings and falls back to the labelled page group', () => {
		const page = pageWith( `
			<input name="disabled" disabled />
			<h2 hidden>Hidden heading</h2>
		` );

		expect( focusNavigationDestination( page ) ).toBe( page );
		expect( document.activeElement ).toBe( page );
		expect( page.getAttribute( 'role' ) ).toBe( 'group' );
		expect( page.getAttribute( 'aria-label' ) ).toBe( 'Step 2 of 2' );
	} );
} );

describe( 'page semantic identity', () => {
	it( 'isolates initially repeated managed headings within their form instance', () => {
		document.body.innerHTML = [ 1, 2 ]
			.map(
				() => `
				<form data-pwforms-form data-form-id="42">
					<div class="pwforms-page" data-page-index="0" role="group" tabindex="-1" aria-labelledby="server-heading" data-pwforms-page-label-source="heading">
						<div class="pwforms-page__content">
							<h2 id="server-heading" data-pwforms-generated-heading-id>Review details</h2>
						</div>
					</div>
				</form>`
			)
			.join( '' );
		const forms = Array.from(
			document.querySelectorAll( '[data-pwforms-form]' )
		);

		forms.forEach( bindForm );
		const references = forms.map( ( form ) => {
			const page = form.querySelector( '.pwforms-page' );
			const reference = page.getAttribute( 'aria-labelledby' );
			return {
				reference,
				target: form.querySelector( `#${ reference }` ),
				heading: form.querySelector( 'h2' ),
			};
		} );

		expect( references[ 0 ].reference ).not.toBe(
			references[ 1 ].reference
		);
		references.forEach( ( relationship ) => {
			expect( relationship.target ).not.toBeNull();
			expect( relationship.target.closest( 'form' ) ).toBe(
				relationship.heading.closest( 'form' )
			);
			expect( relationship.heading.hasAttribute( 'id' ) ).toBe( false );
		} );
	} );

	it( 'preserves an authored heading anchor while assigning a separate label identity', () => {
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="42">
				<div class="pwforms-page" data-page-index="0" role="group" tabindex="-1" aria-labelledby="details-anchor" data-pwforms-page-label-source="heading">
					<div class="pwforms-page__content">
						<h2 id="details-anchor">Review <em>details</em></h2>
					</div>
				</div>
			</form>`;
		const form = document.querySelector( 'form' );

		bindForm( form );
		const page = form.querySelector( '.pwforms-page' );
		const heading = form.querySelector( 'h2' );
		const reference = page.getAttribute( 'aria-labelledby' );

		expect( heading.id ).toBe( 'details-anchor' );
		expect( reference ).not.toBe( 'details-anchor' );
		expect( form.querySelector( `#${ reference }` ).textContent ).toBe(
			'Review details'
		);
	} );

	it( 'synchronizes wrapper semantics and remaps managed headings after REST replacement', () => {
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="42">
				<div class="pwforms-page" data-page-index="1" aria-label="Old step" data-pwforms-page-label-source="step">
					<div class="pwforms-page__content">Old</div>
				</div>
			</form>`;
		const form = document.querySelector( 'form' );
		const page = form.querySelector( '.pwforms-page' );
		bindForm( form );

		replacePageContent(
			form,
			page,
			`<div class="pwforms-page" data-page-index="1" role="group" tabindex="-1" aria-labelledby="server-heading" data-pwforms-page-label-source="heading">
				<div class="pwforms-page__content"><h2 id="server-heading" data-pwforms-generated-heading-id>Review details</h2></div>
			</div>`
		);

		const reference = page.getAttribute( 'aria-labelledby' );
		expect( page.getAttribute( 'role' ) ).toBe( 'group' );
		expect( page.getAttribute( 'tabindex' ) ).toBe( '-1' );
		expect( page.hasAttribute( 'aria-label' ) ).toBe( false );
		expect( reference ).not.toBe( 'server-heading' );
		expect( form.querySelector( `#${ reference }` ).textContent ).toBe(
			'Review details'
		);

		replacePageContent(
			form,
			page,
			`<div class="pwforms-page" data-page-index="1" role="group" tabindex="-1" aria-labelledby="details-anchor" data-pwforms-page-label-source="heading">
				<div class="pwforms-page__content"><h2 id="details-anchor">Authored anchor</h2></div>
			</div>`
		);
		expect( page.querySelector( 'h2' ).id ).toBe( 'details-anchor' );
		expect( page.getAttribute( 'aria-labelledby' ) ).not.toBe(
			'details-anchor'
		);

		replacePageContent( form, page, emptyDestinationHtml() );
		expect( page.getAttribute( 'aria-label' ) ).toBe( 'Step 2 of 2' );
		expect( page.hasAttribute( 'aria-labelledby' ) ).toBe( false );
	} );

	it( 'remaps managed headings even while the destination page still has hidden set', () => {
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="42">
				<div class="pwforms-page" data-page-index="0" aria-label="Step 1" data-pwforms-page-label-source="step">
					<div class="pwforms-page__content">Start</div>
				</div>
				<div class="pwforms-page" data-page-index="1" hidden aria-label="Old step" data-pwforms-page-label-source="step">
					<div class="pwforms-page__content">Old</div>
				</div>
			</form>`;
		const form = document.querySelector( 'form' );
		const page = form.querySelector( '.pwforms-page[data-page-index="1"]' );
		bindForm( form );
		expect( page.hidden ).toBe( true );

		replacePageContent(
			form,
			page,
			`<div class="pwforms-page" data-page-index="1" role="group" tabindex="-1" aria-labelledby="pwforms-42-page-1-heading-label" data-pwforms-page-label-source="heading">
				<div class="pwforms-page__content"><h2 id="pwforms-42-page-1-heading-label" data-pwforms-generated-heading-id>Review details</h2></div>
			</div>`
		);

		const reference = page.getAttribute( 'aria-labelledby' );
		expect( page.hidden ).toBe( true );
		expect( reference ).toBeTruthy();
		expect( reference ).not.toBe( 'pwforms-42-page-1-heading-label' );
		expect( form.querySelector( `#${ reference }` )?.textContent ).toBe(
			'Review details'
		);
	} );
} );
