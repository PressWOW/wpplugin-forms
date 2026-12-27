/**
 * Public render-generation transport and conflict UX regressions.
 */

import apiFetch from '@wordpress/api-fetch';
import { bindForm } from '../../src/js/frontend/index';
import { renderGeneration } from '../../src/js/frontend/render-generation';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/i18n', () => ( {
	__: ( text ) => text,
} ) );

const flushPromises = () =>
	new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

describe( 'render generation transport', () => {
	beforeEach( () => {
		document.body.innerHTML = '';
		apiFetch.mockReset();
		window.history.pushState( {}, '', '/stale-form/' );
	} );

	it( 'reads the signed token without inventing authority for legacy markup', () => {
		document.body.innerHTML = `
			<form data-pwforms-generation-token="signed.current.token"></form>
		`;
		expect( renderGeneration( document.querySelector( 'form' ) ) ).toEqual(
			{
				generation_token: 'signed.current.token',
			}
		);

		document.body.innerHTML = '<form></form>';
		expect( renderGeneration( document.querySelector( 'form' ) ) ).toEqual(
			{}
		);
	} );

	it( 'sends the token and preserves entered values on a recoverable 409', async () => {
		apiFetch.mockRejectedValueOnce( {
			code: 'pwforms_render_generation_conflict',
			message:
				'This form changed since this page loaded. Your answers are still here; reload the page and try again.',
			data: { status: 409, restart_required: true },
		} );
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="42" data-pwforms-generation-token="signed.old.token">
				<div data-pwforms-message role="status"></div>
				<div class="pwforms-page" data-page-index="0">
					<input name="contact" value="visitor draft" />
					<button type="submit">Send</button>
				</div>
			</form>
		`;
		const form = document.querySelector( 'form' );
		bindForm( form );
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flushPromises();

		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: '/pwforms/v1/submissions',
				data: expect.objectContaining( {
					generation_token: 'signed.old.token',
				} ),
			} )
		);
		expect( form.querySelector( '[name="contact"]' ).value ).toBe(
			'visitor draft'
		);
		expect(
			form.querySelector( '[data-pwforms-message]' ).textContent
		).toContain( 'This form changed' );
		expect(
			form
				.querySelector( '[data-pwforms-message]' )
				.getAttribute( 'role' )
		).toBe( 'alert' );
		expect( form.getAttribute( 'aria-busy' ) ).toBe( 'false' );
	} );

	it( 'sends the same token when the first Next creates a response draft', async () => {
		apiFetch.mockRejectedValueOnce( {
			code: 'pwforms_render_generation_conflict',
			message: 'This form changed. Reload the page.',
			data: { status: 409, restart_required: true },
		} );
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="42" data-pwforms-generation-token="signed.page-one.token">
				<div data-pwforms-message></div>
				<div class="pwforms-page" data-page-index="0">
					<input name="contact" value="not an email" />
					<button type="button" data-pwforms-action="next">Next</button>
				</div>
				<div class="pwforms-page" data-page-index="1"><button type="submit">Send</button></div>
			</form>
		`;
		const form = document.querySelector( 'form' );
		bindForm( form );
		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushPromises();

		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: '/pwforms/v1/responses',
				data: expect.objectContaining( {
					generation_token: 'signed.page-one.token',
				} ),
			} )
		);
		expect( form.querySelector( '[name="contact"]' ).value ).toBe(
			'not an email'
		);
		expect(
			form.querySelector( '[data-pwforms-message]' ).textContent
		).toContain( 'This form changed' );
	} );
} );
