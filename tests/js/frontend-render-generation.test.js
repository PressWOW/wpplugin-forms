import { bindForm } from '../../src/js/frontend/index';
import { renderGeneration } from '../../src/js/frontend/render-generation';
import {
	buildForm,
	flushFrontend,
	installFetchMock,
	mockFetchError,
	parseFetchCall,
	submitForm,
} from './helpers/frontend-dom';

describe( 'render generation transport', () => {
	let fetchMock;

	beforeEach( () => {
		fetchMock = installFetchMock();
		window.history.pushState( {}, '', '/stale-form/' );
	} );

	it( 'reads signed token without inventing authority for legacy markup', () => {
		expect(
			renderGeneration( buildForm( '<form data-pwforms-generation-token="signed.current.token"></form>' ) )
		).toEqual( { generation_token: 'signed.current.token' } );
		expect( renderGeneration( buildForm( '<form></form>' ) ) ).toEqual( {} );
	} );

	it.each( [
		[
			'single-page submit',
			'/pwforms/v1/submissions',
			'signed.old.token',
			'<form data-pwforms-form data-form-id="42" data-pwforms-generation-token="signed.old.token"><div data-pwforms-message role="status"></div><div class="pwforms-page" data-page-index="0"><input name="contact" value="visitor draft" /><button type="submit">Send</button></div></form>',
			( form ) => submitForm( form ),
		],
		[
			'multi-page draft create',
			'/pwforms/v1/responses',
			'signed.page-one.token',
			'<form data-pwforms-form data-form-id="42" data-pwforms-generation-token="signed.page-one.token"><div data-pwforms-message></div><div class="pwforms-page" data-page-index="0"><input name="contact" value="visitor draft" /><button type="button" data-pwforms-action="next">Next</button></div><div class="pwforms-page" data-page-index="1"><button type="submit">Send</button></div></form>',
			( form ) => form.querySelector( '[data-pwforms-action="next"]' ).click(),
		],
	] )( 'sends generation_token on %s and preserves answers on 409 conflict', async ( _label, path, token, html, trigger ) => {
		fetchMock.mockReturnValueOnce(
			mockFetchError(
				{
					code: 'pwforms_render_generation_conflict',
					message: 'Conflict message',
					data: { status: 409, restart_required: true },
				},
				409
			)
		);
		const form = buildForm( html );
		bindForm( form );
		await trigger( form );
		await flushFrontend();

		expect( parseFetchCall( fetchMock, 0 ) ).toMatchObject( {
			path,
			data: expect.objectContaining( { generation_token: token } ),
		} );
		expect( form.querySelector( '[name="contact"]' ).value ).toBe( 'visitor draft' );
		const message = form.querySelector( '[data-pwforms-message]' );
		expect( message.getAttribute( 'role' ) ).toBe( 'alert' );
		expect( message.textContent ).toBe( 'Conflict message' );
		expect( form.getAttribute( 'aria-busy' ) ).toBe( 'false' );
	} );
} );
