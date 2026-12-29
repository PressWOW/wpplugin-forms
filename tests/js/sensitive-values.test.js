import {
	bindSensitiveValuesController,
	createSensitiveValuesController,
} from '../../src/js/frontend/sensitive-values';

const desc = ( key, page ) => ( { key, inputType: 'password', page } );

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
		const first = bindSensitiveValuesController( firstForm, [ desc( 'first', 0 ) ] );
		const secondForm = firstForm.cloneNode( true );
		document.body.append( secondForm );

		expect( bindSensitiveValuesController( firstForm, [] ) ).toBe( first );
		expect( bindSensitiveValuesController( secondForm, [ desc( 'first', 0 ) ] ) ).not.toBe( first );
	} );

	it( 'captures active and prior-route values verbatim while excluding future autofill', () => {
		const form = build();
		const ctrl = createSensitiveValuesController( form, [ desc( 'first', 0 ), desc( 'second', 1 ) ] );
		form.querySelector( '[name="first"]' ).value = '  pa\u0308ss  ';
		form.querySelector( '[name="second"]' ).value = 'future';

		ctrl.setNavigation( [], 0 );
		ctrl.capturePage();
		expect( ctrl.sensitiveValuesForRoute() ).toEqual( { first: '  pa\u0308ss  ' } );
		expect( ctrl.valueForValidation( 'second' ) ).toBe( '' );

		form.querySelector( '[data-page-index="0"]' ).hidden = true;
		ctrl.setNavigation( [ 0 ], 1 );
		expect( ctrl.valueForValidation( 'first' ) ).toBe( '  pa\u0308ss  ' );
		expect( ctrl.sensitiveValuesForRoute() ).toEqual( { first: '  pa\u0308ss  ' } );
	} );

	it( 'retains values on Previous, prunes truncated forward routes, and restores live values on rebind', () => {
		const form = build();
		const ctrl = createSensitiveValuesController( form, [ desc( 'first', 0 ), desc( 'second', 1 ) ] );
		const first = form.querySelector( '[name="first"]' );
		first.value = 'memory';
		ctrl.capturePage();
		first.outerHTML = '<input type="password" name="first" value="" />';
		const replacement = form.querySelector( '[name="first"]' );
		ctrl.rebind( replacement.closest( '.pwforms-page' ) );

		expect( replacement.value ).toBe( 'memory' );
		expect( replacement.defaultValue ).toBe( '' );
		expect( replacement.getAttribute( 'value' ) ).toBe( '' );

		ctrl.setNavigation( [ 0 ], 1 );
		form.querySelector( '[name="second"]' ).value = 'forward';
		ctrl.capturePage();
		ctrl.setNavigation( [], 0 );
		expect( form.querySelector( '[name="second"]' ).value ).toBe( 'forward' );

		ctrl.applyAuthoritativeRoute( [ 0 ], [ 0, 1 ] );
		expect( form.querySelector( '[name="second"]' ).value ).toBe( '' );
		expect( ctrl.valueForValidation( 'second' ) ).toBe( '' );
	} );

	it( 'prunes conditionally hidden fields immediately and clear blanks all live controls', () => {
		const form = build();
		const ctrl = createSensitiveValuesController( form, [ desc( 'first', 0 ) ] );
		const first = form.querySelector( '[name="first"]' );
		first.value = 'secret';
		ctrl.capturePage();
		first.closest( '.pwforms-field' ).dataset.pwformsConditionVisible = 'false';

		ctrl.pruneVisibility();
		expect( first.value ).toBe( '' );
		expect( ctrl.sensitiveValuesForRoute() ).toEqual( {} );

		first.value = 'uncaptured';
		ctrl.clear();
		expect( first.value ).toBe( '' );
	} );

	it.each( [
		[ 'disabled', ( el ) => ( el.disabled = true ) ],
		[ 'directly hidden', ( el ) => ( el.hidden = true ) ],
		[ 'aria-hidden', ( el ) => el.setAttribute( 'aria-hidden', 'true' ) ],
	] )( 'excludes and blanks %s Password before capture and after transition', ( _label, makeIneligible ) => {
		const form = build();
		const ctrl = createSensitiveValuesController( form, [ desc( 'first', 0 ) ] );
		const first = form.querySelector( '[name="first"]' );

		first.value = 'initial-hostile';
		makeIneligible( first );
		ctrl.capturePage();
		expect( ctrl.sensitiveValuesForRoute() ).toEqual( {} );
		expect( first.value ).toBe( '' );

		first.disabled = false;
		first.hidden = false;
		first.removeAttribute( 'aria-hidden' );
		first.value = 'captured';
		ctrl.capturePage();
		makeIneligible( first );
		expect( ctrl.sensitiveValuesForRoute() ).toEqual( {} );
		expect( ctrl.valueForValidation( 'first' ) ).toBe( '' );
		expect( first.value ).toBe( '' );
	} );

	it( 'clears a reinserted form on pagehide after detached teardown', async () => {
		const form = build();
		const ctrl = bindSensitiveValuesController( form, [ desc( 'first', 0 ) ] );
		const first = form.querySelector( '[name="first"]' );
		first.value = 'before-detach';
		ctrl.capturePage();

		form.remove();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		document.body.append( form );
		first.value = 'after-reinsert';
		ctrl.captureControl( first );
		window.dispatchEvent( new Event( 'pagehide' ) );

		expect( first.value ).toBe( '' );
		expect( ctrl.sensitiveValuesForRoute() ).toEqual( {} );
	} );
} );
