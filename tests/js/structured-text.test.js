/**
 * Browser focus/blur mask and live input formatting for structured text fields.
 * Shared JS/PHP parsing, invalid, and display cases live in fixtures-parity.test.js.
 *
 * @package
 */

import { bindStructuredTextFields } from '../../src/js/frontend/structured-text';

describe( 'structured text DOM mask binding', () => {
	it( 'shows mask on focus, formats Date digits during input, and restores idle placeholder on blur', () => {
		document.body.innerHTML =
			'<form><input type="text" name="date" placeholder="Date" data-pwforms-type="date" data-pwforms-format-pattern="YYYY-MM-DD" data-pwforms-mask="____-__-__"></form>';
		const form = document.querySelector( 'form' );
		const date = form.querySelector( 'input' );

		bindStructuredTextFields( form );
		date.dispatchEvent( new Event( 'focus' ) );
		expect( date.placeholder ).toBe( '____-__-__' );

		date.value = '20260801';
		date.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect( date.value ).toBe( '2026-08-01' );

		date.value = '';
		date.dispatchEvent( new Event( 'blur' ) );
		expect( date.placeholder ).toBe( 'Date' );
	} );

	it( 'formats valid currency values on blur and binds idempotently', () => {
		document.body.innerHTML =
			'<form><input type="text" name="price" data-pwforms-type="currency" data-pwforms-decimal-places="2" data-pwforms-decimal-separator="." data-pwforms-grouping-separator="\'" data-pwforms-currency-symbol="CHF"></form>';
		const form = document.querySelector( 'form' );
		const price = form.querySelector( 'input' );

		bindStructuredTextFields( form );
		bindStructuredTextFields( form );
		expect( price.dataset.pwformsStructuredBound ).toBe( 'true' );

		price.value = 'CHF 1000.5';
		price.dispatchEvent( new Event( 'blur' ) );
		expect( price.value ).toBe( "1'000.50" );
	} );
} );
