import apiFetch from '@wordpress/api-fetch';
import { init } from '../../src/js/frontend/index';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/i18n', () => ( { __: ( text ) => text } ) );

const flush = () => new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

describe( 'dynamically inserted forms', () => {
	beforeEach( () => {
		document.body.innerHTML = `
			<template id="popup">
				<div><form data-pwforms-form data-form-id="42"
					data-pwforms-source-id="123"
					data-pwforms-embed-id="60000000-0000-4000-8000-000000000001"
					data-pwforms-generation-token="signed-generation">
					<input name="name" value="Ada" />
					<button type="submit">Send</button>
					<p data-pwforms-message></p>
				</form></div>
			</template>`;
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( {
			success: true,
			confirmation: { redirect_url: '' },
		} );
		init();
	} );

	it( 'submits forms cloned from inert templates after initial startup', async () => {
		const template = document.querySelector( 'template' );
		expect(
			template.content.querySelector( 'form' ).dataset.pwformsBound
		).toBeUndefined();
		document.body.appendChild( template.content.cloneNode( true ) );
		await flush();

		const form = document.querySelector( 'form' );
		const submit = new Event( 'submit', {
			bubbles: true,
			cancelable: true,
		} );
		form.dispatchEvent( submit );
		await flush();

		expect( submit.defaultPrevented ).toBe( true );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: '/pwforms/v1/submissions',
				data: expect.objectContaining( {
					source_id: 123,
					embed_id: '60000000-0000-4000-8000-000000000001',
					generation_token: 'signed-generation',
					values: { name: 'Ada' },
				} ),
			} )
		);
	} );

	it( 'binds directly inserted forms once across repeated init and DOM moves', async () => {
		const form = document
			.querySelector( 'template' )
			.content.querySelector( 'form' )
			.cloneNode( true );
		document.body.appendChild( form );
		await flush();
		init();
		init();
		const container = document.createElement( 'div' );
		document.body.appendChild( container );
		container.appendChild( form );
		await flush();
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flush();
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	} );
} );
