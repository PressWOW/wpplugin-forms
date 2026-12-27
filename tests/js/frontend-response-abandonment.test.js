import apiFetch from '@wordpress/api-fetch';
import { bindForm } from '../../src/js/frontend/index';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/i18n', () => ( {
	__: ( text ) => text,
} ) );

if ( typeof globalThis.CSS === 'undefined' ) {
	globalThis.CSS = {};
}
if ( typeof globalThis.CSS.escape !== 'function' ) {
	globalThis.CSS.escape = ( value ) => String( value );
}

const flush = () => new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

const buildForm = () => {
	document.body.innerHTML = `
		<form data-pwforms-form data-form-id="42" class="pwforms-form">
			<div class="pwforms-form__content">
				<div class="pwforms-page" data-page-index="0">
					<input name="private_name" value="Authored default" />
					<button type="button" data-pwforms-action="next">Next</button>
				</div>
				<div class="pwforms-page" data-page-index="1">
					<textarea name="notes"></textarea>
					<button type="button" data-pwforms-action="previous">Back</button>
					<button type="reset" data-pwforms-action="reset">Reset</button>
				</div>
			</div>
			<p data-pwforms-message aria-live="polite"></p>
		</form>`;
	return document.querySelector( 'form' );
};

const pageTwoHtml = `
	<div class="pwforms-page" data-page-index="1">
		<textarea name="notes"></textarea>
		<button type="button" data-pwforms-action="previous">Back</button>
		<button type="reset" data-pwforms-action="reset">Reset</button>
	</div>`;

const navigateToPageTwo = async ( form, id = 145, token = 'draft-token' ) => {
	apiFetch
		.mockResolvedValueOnce( {
			response_id: id,
			token,
			page_count: 2,
			visible_page_indexes: [ 0, 1 ],
		} )
		.mockResolvedValueOnce( {
			success: true,
			next_page_index: 1,
			next_page_html: pageTwoHtml,
			is_last_page: false,
			visible_page_indexes: [ 0, 1 ],
			page_history: [ 0 ],
		} );
	bindForm( form );
	form.querySelector( '[data-pwforms-action="next"]' ).click();
	await flush();
	await flush();
};

describe( 'multi-page Reset draft abandonment', () => {
	beforeEach( () => {
		document.body.innerHTML = '';
		apiFetch.mockReset();
		window.confirm = jest.fn( () => true );
		window.history.pushState( {}, '', '/privacy-form/' );
	} );

	it( 'resets locally without a request before any draft exists', async () => {
		const form = buildForm();
		const firstPage = form.querySelector( '[data-page-index="0"]' );
		firstPage.insertAdjacentHTML(
			'beforeend',
			'<button type="reset" data-pwforms-action="reset">Reset now</button>'
		);
		const privateInput = form.querySelector( '[name="private_name"]' );
		privateInput.value = 'Never persisted';
		bindForm( form );

		firstPage.querySelector( '[data-pwforms-action="reset"]' ).click();
		await flush();

		expect( privateInput.value ).toBe( 'Authored default' );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'waits for erasure, clears local state, and creates a new draft next time', async () => {
		const form = buildForm();
		const privateInput = form.querySelector( '[name="private_name"]' );
		privateInput.value = 'PII MUST BE ERASED';
		await navigateToPageTwo( form );
		form.querySelector( '[name="notes"]' ).value = 'Keep until erased';

		let resolveAbandonment;
		apiFetch.mockImplementationOnce(
			() =>
				new Promise( ( resolve ) => {
					resolveAbandonment = resolve;
				} )
		);
		form.querySelector( '[data-pwforms-action="reset"]' ).click();
		await flush();

		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/pwforms/v1/responses/145',
			method: 'DELETE',
			headers: { 'X-PWForms-Token': 'draft-token' },
		} );
		expect( form.dataset.pwformsPending ).toBe( 'true' );
		expect( privateInput.value ).toBe( 'PII MUST BE ERASED' );
		expect( form.querySelector( '[name="notes"]' ).value ).toBe(
			'Keep until erased'
		);

		resolveAbandonment();
		await flush();
		await flush();
		expect( form.dataset.pwformsPending ).toBe( 'false' );
		expect( privateInput.value ).toBe( 'Authored default' );
		expect( form.querySelector( '[data-page-index="0"]' ).hidden ).toBe(
			false
		);
		expect( form.querySelector( '[data-page-index="1"]' ).hidden ).toBe(
			true
		);

		apiFetch
			.mockResolvedValueOnce( {
				response_id: 151,
				token: 'new-token',
				page_count: 2,
			} )
			.mockResolvedValueOnce( {
				next_page_index: 1,
				next_page_html: pageTwoHtml,
				is_last_page: false,
				page_history: [ 0 ],
			} );
		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flush();
		await flush();

		expect( apiFetch.mock.calls[ 3 ][ 0 ] ).toEqual(
			expect.objectContaining( {
				path: '/pwforms/v1/responses',
				method: 'POST',
			} )
		);
		expect( apiFetch.mock.calls[ 4 ][ 0 ] ).toEqual(
			expect.objectContaining( {
				path: '/pwforms/v1/responses/151',
				headers: { 'X-PWForms-Token': 'new-token' },
			} )
		);
	} );

	it( 'preserves values and the current page when server erasure fails', async () => {
		const form = buildForm();
		const privateInput = form.querySelector( '[name="private_name"]' );
		privateInput.value = 'PII remains because deletion failed';
		await navigateToPageTwo( form, 149, 'failure-token' );
		const notes = form.querySelector( '[name="notes"]' );
		notes.value = 'Do not clear this';
		apiFetch.mockRejectedValueOnce( {
			code: 'pwforms_abandonment_failed',
			message:
				'The saved draft could not be erased. Your form has not been reset.',
		} );

		form.querySelector( '[data-pwforms-action="reset"]' ).click();
		await flush();
		await flush();

		expect( privateInput.value ).toBe(
			'PII remains because deletion failed'
		);
		expect( notes.value ).toBe( 'Do not clear this' );
		expect( form.querySelector( '[data-page-index="0"]' ).hidden ).toBe(
			true
		);
		expect( form.querySelector( '[data-page-index="1"]' ).hidden ).toBe(
			false
		);
		expect(
			form.querySelector( '[data-pwforms-message]' ).textContent
		).toBe(
			'The saved draft could not be erased. Your form has not been reset.'
		);
		expect( form.dataset.pwformsPending ).toBe( 'false' );
	} );
} );
