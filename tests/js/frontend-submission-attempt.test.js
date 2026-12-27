/**
 * Per-form submission attempt lifecycle.
 */

import apiFetch from '@wordpress/api-fetch';
import { bindForm } from '../../src/js/frontend/index';
import {
	attemptIdFor,
	rotateAttemptId,
} from '../../src/js/frontend/submission-attempt';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/i18n', () => ( {
	__: ( text ) => text,
} ) );

const flushPromises = () =>
	new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

describe( 'submission attempt identity', () => {
	beforeEach( () => {
		document.body.innerHTML = '';
		apiFetch.mockReset();
		window.history.pushState( {}, '', '/attempts/' );
	} );

	it( 'is stable per form instance and isolated across repeated embeds', () => {
		const first = document.createElement( 'form' );
		const second = document.createElement( 'form' );
		const firstId = attemptIdFor( first );

		expect( attemptIdFor( first ) ).toBe( firstId );
		expect( attemptIdFor( second ) ).not.toBe( firstId );
	} );

	it( 'rotates only when explicitly terminalized or reset', () => {
		const form = document.createElement( 'form' );
		const first = attemptIdFor( form );
		const second = rotateAttemptId( form );

		expect( second ).not.toBe( first );
		expect( attemptIdFor( form ) ).toBe( second );
	} );

	it( 'reuses one UUID after a network failure and rotates after success', async () => {
		apiFetch
			.mockRejectedValueOnce( new Error( 'network lost' ) )
			.mockResolvedValueOnce( {
				success: true,
				confirmation: { redirect_url: '' },
			} )
			.mockRejectedValueOnce( new Error( 'stop' ) );
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="42">
				<input name="name" value="Ada" />
				<button type="submit">Send</button>
				<p data-pwforms-message></p>
			</form>
		`;
		const form = document.querySelector( 'form' );
		bindForm( form );

		form.dispatchEvent( new Event( 'submit', { bubbles: true, cancelable: true } ) );
		await flushPromises();
		form.dispatchEvent( new Event( 'submit', { bubbles: true, cancelable: true } ) );
		await flushPromises();
		form.dispatchEvent( new Event( 'submit', { bubbles: true, cancelable: true } ) );
		await flushPromises();

		const ids = apiFetch.mock.calls.map( ( [ request ] ) => request.data.attempt_id );
		expect( ids[ 1 ] ).toBe( ids[ 0 ] );
		expect( ids[ 2 ] ).not.toBe( ids[ 1 ] );
	} );

	it( 'rotates after a confirmed local reset', () => {
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="42">
				<input name="name" value="Ada" />
				<button type="reset" data-pwforms-action="reset">Reset</button>
			</form>
		`;
		const form = document.querySelector( 'form' );
		const first = attemptIdFor( form );
		window.confirm = jest.fn( () => true );
		bindForm( form );
		form.querySelector( '[data-pwforms-action="reset"]' ).click();

		expect( attemptIdFor( form ) ).not.toBe( first );
	} );
} );
