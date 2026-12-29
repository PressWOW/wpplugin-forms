import { bindForm } from '../../src/js/frontend/index';
import {
	buildForm,
	flushFrontend,
	installFetchMock,
	mockFetchError,
	mockFetchNoContent,
	mockFetchResponse,
	parseFetchCall,
} from './helpers/frontend-dom';

const pageTwoHtml = `
	<div class="pwforms-page" data-page-index="1">
		<textarea name="notes"></textarea>
		<button type="button" data-pwforms-action="previous">Back</button>
		<button type="reset" data-pwforms-action="reset">Reset</button>
	</div>`;

const draftForm = () =>
	buildForm( `
		<form data-pwforms-form data-form-id="42" class="pwforms-form">
			<div class="pwforms-form__content">
				<div class="pwforms-page" data-page-index="0">
					<input name="private_name" value="Authored default" />
					<button type="button" data-pwforms-action="next">Next</button>
				</div>
				${ pageTwoHtml }
			</div>
			<p data-pwforms-message aria-live="polite"></p>
		</form>` );

const goToPageTwo = async ( fetchMock, form, id = 145, token = 'draft-token' ) => {
	fetchMock
		.mockReturnValueOnce( mockFetchResponse( { response_id: id, token, page_count: 2, visible_page_indexes: [ 0, 1 ] } ) )
		.mockReturnValueOnce(
			mockFetchResponse( {
				success: true,
				next_page_index: 1,
				next_page_html: pageTwoHtml,
				is_last_page: false,
				visible_page_indexes: [ 0, 1 ],
				page_history: [ 0 ],
			} )
		);
	bindForm( form );
	form.querySelector( '[data-pwforms-action="next"]' ).click();
	await flushFrontend();
};

describe( 'multi-page Reset draft abandonment', () => {
	let fetchMock;

	beforeEach( () => {
		fetchMock = installFetchMock();
		window.confirm = jest.fn( () => true );
		window.history.pushState( {}, '', '/privacy-form/' );
	} );

	it( 'resets locally without a request before any draft exists', async () => {
		const form = draftForm();
		const firstPage = form.querySelector( '[data-page-index="0"]' );
		firstPage.insertAdjacentHTML( 'beforeend', '<button type="reset" data-pwforms-action="reset">Reset</button>' );
		const input = form.querySelector( '[name="private_name"]' );
		input.value = 'Never persisted';
		bindForm( form );

		firstPage.querySelector( '[data-pwforms-action="reset"]' ).click();
		await flushFrontend();

		expect( input.value ).toBe( 'Authored default' );
		expect( fetchMock ).not.toHaveBeenCalled();
	} );

	it( 'waits for server erasure before clearing local state and creates a new draft next time', async () => {
		const form = draftForm();
		const input = form.querySelector( '[name="private_name"]' );
		input.value = 'PII MUST BE ERASED';
		await goToPageTwo( fetchMock, form );
		form.querySelector( '[name="notes"]' ).value = 'Keep until erased';

		let resolveDelete;
		fetchMock.mockImplementationOnce(
			() =>
				new Promise( ( resolve ) => {
					resolveDelete = resolve;
				} )
		);
		form.querySelector( '[data-pwforms-action="reset"]' ).click();
		await flushFrontend();

		expect( parseFetchCall( fetchMock, -1 ) ).toMatchObject( {
			path: '/pwforms/v1/responses/145',
			method: 'DELETE',
			headers: expect.objectContaining( { 'X-PWForms-Token': 'draft-token' } ),
		} );
		expect( form.dataset.pwformsPending ).toBe( 'true' );
		expect( input.value ).toBe( 'PII MUST BE ERASED' );
		expect( form.querySelector( '[name="notes"]' ).value ).toBe( 'Keep until erased' );

		resolveDelete( await mockFetchNoContent() );
		await flushFrontend();
		expect( form.dataset.pwformsPending ).toBe( 'false' );
		expect( input.value ).toBe( 'Authored default' );
		expect( form.querySelector( '[data-page-index="0"]' ).hidden ).toBe( false );
		expect( form.querySelector( '[data-page-index="1"]' ).hidden ).toBe( true );

		fetchMock
			.mockReturnValueOnce( mockFetchResponse( { response_id: 151, token: 'new-token', page_count: 2 } ) )
			.mockReturnValueOnce(
				mockFetchResponse( { next_page_index: 1, next_page_html: pageTwoHtml, is_last_page: false, page_history: [ 0 ] } )
			);
		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushFrontend();

		expect( parseFetchCall( fetchMock, 3 ) ).toMatchObject( { path: '/pwforms/v1/responses', method: 'POST' } );
		expect( parseFetchCall( fetchMock, 4 ) ).toMatchObject( {
			path: '/pwforms/v1/responses/151',
			headers: expect.objectContaining( { 'X-PWForms-Token': 'new-token' } ),
		} );
	} );

	it( 'preserves values and current page when server erasure fails', async () => {
		const form = draftForm();
		const input = form.querySelector( '[name="private_name"]' );
		input.value = 'PII remains';
		await goToPageTwo( fetchMock, form, 149, 'failure-token' );
		const notes = form.querySelector( '[name="notes"]' );
		notes.value = 'Keep this';
		fetchMock.mockReturnValueOnce(
			mockFetchError( { code: 'pwforms_abandonment_failed', message: 'Erasure failed' }, 500 )
		);

		form.querySelector( '[data-pwforms-action="reset"]' ).click();
		await flushFrontend();

		expect( input.value ).toBe( 'PII remains' );
		expect( notes.value ).toBe( 'Keep this' );
		expect( form.querySelector( '[data-page-index="0"]' ).hidden ).toBe( true );
		expect( form.querySelector( '[data-page-index="1"]' ).hidden ).toBe( false );
		expect( form.querySelector( '[data-pwforms-message]' ).textContent ).toBe( 'Erasure failed' );
		expect( form.dataset.pwformsPending ).toBe( 'false' );
	} );
} );
