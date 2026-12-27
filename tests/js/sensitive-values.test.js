/**
 * Memory-only Password state tests.
 *
 * @package
 */

import {
	bindSensitiveValuesController,
	createSensitiveValuesController,
} from '../../src/js/frontend/sensitive-values';

const descriptor = ( key, page ) => ( {
	key,
	inputType: 'password',
	page,
} );

const build = () => {
	document.body.innerHTML = `<form>
		<div class="pwforms-page" data-page-index="0"><label class="pwforms-field"><input type="password" name="first" value="" /></label></div>
		<div class="pwforms-page" data-page-index="1"><label class="pwforms-field"><input type="password" name="second" value="" /></label></div>
	</form>`;
	return document.querySelector( 'form' );
};

describe( 'sensitive Password values', () => {
	it( 'binds one isolated controller per concrete form instance', () => {
		const firstForm = build();
		const first = bindSensitiveValuesController( firstForm, [
			descriptor( 'first', 0 ),
		] );
		const rebound = bindSensitiveValuesController( firstForm, [] );
		const secondForm = firstForm.cloneNode( true );
		document.body.append( secondForm );
		const second = bindSensitiveValuesController( secondForm, [
			descriptor( 'first', 0 ),
		] );

		expect( rebound ).toBe( first );
		expect( second ).not.toBe( first );
	} );

	it( 'captures only the active route, preserves exact values, and excludes future autofill', () => {
		const form = build();
		const controller = createSensitiveValuesController( form, [
			descriptor( 'first', 0 ),
			descriptor( 'second', 1 ),
		] );
		form.querySelector( '[name="first"]' ).value = '  pa\u0308ss  ';
		form.querySelector( '[name="second"]' ).value = 'future';

		controller.setNavigation( [], 0 );
		controller.capturePage();

		expect( controller.sensitiveValuesForRoute() ).toEqual( {
			first: '  pa\u0308ss  ',
		} );
		expect( controller.valueForValidation( 'second' ) ).toBe( '' );
	} );

	it( 'keeps prior-route values available when navigation hides their page', () => {
		const form = build();
		const controller = createSensitiveValuesController( form, [
			descriptor( 'first', 0 ),
		] );
		form.querySelector( '[name="first"]' ).value = 'prior';
		controller.capturePage();
		form.querySelector( '[data-page-index="0"]' ).hidden = true;
		controller.setNavigation( [ 0 ], 1 );

		expect( controller.valueForValidation( 'first' ) ).toBe( 'prior' );
		expect( controller.sensitiveValuesForRoute() ).toEqual( {
			first: 'prior',
		} );
	} );

	it( 'retains values on Previous but prunes and blanks a truncated forward route', () => {
		const form = build();
		const controller = createSensitiveValuesController( form, [
			descriptor( 'first', 0 ),
			descriptor( 'second', 1 ),
		] );
		controller.setNavigation( [ 0 ], 1 );
		form.querySelector( '[name="second"]' ).value = 'forward';
		controller.capturePage();
		controller.setNavigation( [], 0 );

		expect( form.querySelector( '[name="second"]' ).value ).toBe(
			'forward'
		);
		controller.applyAuthoritativeRoute( [ 0 ], [ 0, 1 ] );
		expect( form.querySelector( '[name="second"]' ).value ).toBe( '' );
		expect( controller.valueForValidation( 'second' ) ).toBe( '' );
	} );

	it( 'restores only the live value property after replacement', () => {
		const form = build();
		const controller = createSensitiveValuesController( form, [
			descriptor( 'first', 0 ),
		] );
		const original = form.querySelector( '[name="first"]' );
		original.value = 'memory';
		controller.capturePage();
		original.outerHTML = '<input type="password" name="first" value="" />';
		const replacement = form.querySelector( '[name="first"]' );

		controller.rebind( replacement.closest( '.pwforms-page' ) );

		expect( replacement.value ).toBe( 'memory' );
		expect( replacement.defaultValue ).toBe( '' );
		expect( replacement.getAttribute( 'value' ) ).toBe( '' );
	} );

	it( 'prunes hidden fields immediately and clear blanks every live control', () => {
		const form = build();
		const controller = createSensitiveValuesController( form, [
			descriptor( 'first', 0 ),
		] );
		const first = form.querySelector( '[name="first"]' );
		first.value = 'secret';
		controller.capturePage();
		first.closest( '.pwforms-field' ).dataset.pwformsConditionVisible =
			'false';

		controller.pruneVisibility();

		expect( first.value ).toBe( '' );
		expect( controller.sensitiveValuesForRoute() ).toEqual( {} );
		first.value = 'uncaptured';
		controller.clear();
		expect( first.value ).toBe( '' );
	} );

	it.each( [
		[ 'disabled', ( control ) => ( control.disabled = true ) ],
		[ 'directly hidden', ( control ) => ( control.hidden = true ) ],
		[
			'control aria-hidden',
			( control ) => control.setAttribute( 'aria-hidden', 'true' ),
		],
	] )(
		'excludes and blanks a %s Password both before capture and after a visibility transition',
		( _label, makeIneligible ) => {
			const form = build();
			const controller = createSensitiveValuesController( form, [
				descriptor( 'first', 0 ),
			] );
			const first = form.querySelector( '[name="first"]' );
			first.value = 'initial-hostile';
			makeIneligible( first );

			controller.capturePage();

			expect( controller.sensitiveValuesForRoute() ).toEqual( {} );
			expect( controller.valueForValidation( 'first' ) ).toBe( '' );
			expect( first.value ).toBe( '' );

			first.disabled = false;
			first.hidden = false;
			first.removeAttribute( 'aria-hidden' );
			first.value = 'captured-before-transition';
			controller.capturePage();
			makeIneligible( first );

			expect( controller.sensitiveValuesForRoute() ).toEqual( {} );
			expect( controller.valueForValidation( 'first' ) ).toBe( '' );
			expect( first.value ).toBe( '' );
		}
	);

	it( 'clears a reinserted form on pagehide after detached teardown', async () => {
		const form = build();
		const controller = bindSensitiveValuesController( form, [
			descriptor( 'first', 0 ),
		] );
		const first = form.querySelector( '[name="first"]' );
		first.value = 'before-detach';
		controller.capturePage();

		form.remove();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		document.body.append( form );
		first.value = 'after-reinsert';
		controller.captureControl( first );
		window.dispatchEvent( new Event( 'pagehide' ) );

		expect( first.value ).toBe( '' );
		expect( controller.sensitiveValuesForRoute() ).toEqual( {} );
	} );
} );
