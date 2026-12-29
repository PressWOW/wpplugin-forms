import { init } from '../../src/js/frontend/index';
import {
	flushFrontend,
	installFetchMock,
	parseFetchCall,
	submitForm,
} from './helpers/frontend-dom';

describe( 'dynamically inserted forms', () => {
	let fetchMock;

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
		fetchMock = installFetchMock();
		init();
	} );

	it( 'submits forms cloned from inert templates after initial startup', async () => {
		const template = document.querySelector( 'template' );
		expect( template.content.querySelector( 'form' ).dataset.pwformsBound ).toBeUndefined();

		document.body.appendChild( template.content.cloneNode( true ) );
		await flushFrontend();

		const form = document.querySelector( 'form' );
		const event = await submitForm( form );
		await flushFrontend();

		expect( event.defaultPrevented ).toBe( true );
		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
		expect( parseFetchCall( fetchMock, 0 ) ).toMatchObject( {
			path: '/pwforms/v1/submissions',
			data: expect.objectContaining( {
				source_id: 123,
				embed_id: '60000000-0000-4000-8000-000000000001',
				generation_token: 'signed-generation',
				values: { name: 'Ada' },
			} ),
		} );
	} );

	it( 'binds directly inserted forms once across repeated init and DOM moves', async () => {
		const form = document
			.querySelector( 'template' )
			.content.querySelector( 'form' )
			.cloneNode( true );
		document.body.appendChild( form );
		await flushFrontend();
		init();
		init();
		const container = document.createElement( 'div' );
		document.body.appendChild( container );
		container.appendChild( form );
		await flushFrontend();

		await submitForm( form );
		await flushFrontend();
		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
	} );
} );
