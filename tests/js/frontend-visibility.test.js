import fs from 'fs';
import {
	bindFormulaState,
	serializeForm,
	setPending,
	showConfirmation,
} from '../../src/js/frontend/index';
import { safeVisibilitySchema } from '../../src/js/frontend/visibility';
import { dispatchInput } from './helpers/frontend-dom';

const field = ( key, position, overrides = {} ) => ( {
	type: 'textfield',
	key,
	label: key,
	position,
	page: 0,
	defaultValue: '',
	authoredDefault: '',
	calculated: false,
	dependencies: [],
	...overrides,
} );

const scriptJson = ( attr, data ) =>
	`<script type="application/json" ${ attr }>${ JSON.stringify( data ) }</script>`;

const cond = ( id, source, fieldBoundary, overrides = {} ) => ( {
	id,
	source,
	blockName: 'core/group',
	path: String( fieldBoundary ),
	fieldBoundary,
	ancestorIds: [],
	...overrides,
} );

const render = ( fields, conditions, content ) => {
	document.body.innerHTML = `<form>
		${ content }
		${ scriptJson( 'data-pwforms-schema', fields ) }
		${ scriptJson( 'data-pwforms-visibility-schema', conditions ) }
	</form>`;
	return document.querySelector( 'form' );
};

describe( 'PressWOW Forms browser visibility', () => {
	it( 'parses only defensive visibility schema fields and falls back on broken JSON', () => {
		document.body.innerHTML = `<form>${ scriptJson( 'data-pwforms-visibility-schema', [
			{ ...cond( 'safe', '=true', 0 ), fieldKey: 'name', pageIndex: 2, pageKey: 'details', ignored: { executable: true } },
			{ id: 'bad', source: '=true', fieldBoundary: -1 },
		] ) }</form>`;
		expect( safeVisibilitySchema( document.querySelector( 'form' ) ) ).toEqual( [
			{ ...cond( 'safe', '=true', 0 ), fieldKey: 'name', pageIndex: 2, pageKey: 'details' },
		] );

		document.querySelector( 'script' ).textContent = '{broken';
		expect( safeVisibilitySchema( document.querySelector( 'form' ) ) ).toEqual( [] );
	} );

	it.each( [
		[ '=false', true ],
		[ '=true', false ],
		[ '=1', true ],
		[ 'true', true ],
		[ '=%missing% == "yes"', true ],
		[ '=today() == "2026-01-01"', true ],
	] )( 'evaluates %s safely and fails closed', ( source, hidden ) => {
		const form = render( [], [ cond( 'literal', source, 0 ) ], '<div data-pwforms-condition-id="literal">Copy</div>' );
		const state = bindFormulaState( form );
		expect( form.querySelector( '[data-pwforms-condition-id]' ).hidden ).toBe( hidden );
		expect( state.visibility.results.get( 'literal' ) ).toBe( ! hidden );
	} );

	it( 'updates from radio values, disables/omits hidden controls, and restores retained values', () => {
		const fields = [
			field( 'choice', 0, { type: 'radio-buttons', options: [ { value: 'yes', label: 'Yes' }, { value: 'no', label: 'No' } ] } ),
			field( 'secret', 1, { defaultValue: 'retained' } ),
		];
		const form = render(
			fields,
			[ cond( 'secret-root', '=%choice% == "yes"', 1 ) ],
			`<label><input type="radio" name="choice" value="yes" />Yes</label>
			<label><input type="radio" name="choice" value="no" checked />No</label>
			<label data-pwforms-condition-id="secret-root">
				<input name="secret" value="retained" required />
				<input name="hidden-required" value="" required />
			</label>`
		);
		bindFormulaState( form );
		const root = form.querySelector( '[data-pwforms-condition-id]' );
		const secret = form.querySelector( '[name="secret"]' );

		expect( root.hidden ).toBe( true );
		expect( secret.disabled ).toBe( true );
		expect( form.checkValidity() ).toBe( true );
		expect( serializeForm( form ) ).toEqual( { choice: 'no' } );

		const yes = form.querySelector( '[value="yes"]' );
		yes.checked = true;
		yes.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		expect( root.hidden ).toBe( false );
		expect( secret.disabled ).toBe( false );
		expect( secret.value ).toBe( 'retained' );
	} );

	it( 'keeps a hidden field root out of layout via frontend CSS', () => {
		const style = document.createElement( 'style' );
		style.textContent = fs.readFileSync( `${ process.cwd() }/src/js/frontend/style.css`, 'utf8' );
		document.head.append( style );
		const form = render( [], [ cond( 'field-root', '=false', 0 ) ], '<label class="pwforms-field" data-pwforms-condition-id="field-root">Hidden</label>' );

		bindFormulaState( form );
		expect( window.getComputedStyle( form.querySelector( '[data-pwforms-condition-id]' ) ).display ).toBe( 'none' );
		style.remove();
	} );

	it( 'evaluates calculated defaults before next-boundary conditions across autofill and reset', () => {
		const fields = [
			field( 'source', 0, { defaultValue: 'YES' } ),
			field( 'normalized', 1, { defaultValue: 'yes', authoredDefault: '=toLower(%source%)', calculated: true, dependencies: [ 'source' ] } ),
		];
		const form = render(
			fields,
			[ cond( 'after-calc', '=%normalized% == "yes"', 2 ) ],
			'<input name="source" value="YES" /><input name="normalized" value="yes" /><p data-pwforms-condition-id="after-calc">Ready</p>'
		);
		const state = bindFormulaState( form );
		const root = form.querySelector( '[data-pwforms-condition-id]' );
		expect( root.hidden ).toBe( false );

		form.querySelector( '[name="source"]' ).value = 'NO';
		state.compareAutofill();
		expect( form.querySelector( '[name="normalized"]' ).value ).toBe( 'no' );
		expect( root.hidden ).toBe( true );

		state.reset();
		expect( form.querySelector( '[name="source"]' ).value ).toBe( 'YES' );
		expect( root.hidden ).toBe( false );
	} );

	it( 'combines own/ancestor conditions, hides contained fields, and feeds hidden empties to later formulas', () => {
		const fields = [
			field( 'gate', 0, { defaultValue: 'closed' } ),
			field( 'nested', 1, { defaultValue: 'kept' } ),
			field( 'result', 2, { defaultValue: '[]', authoredDefault: '[%nested%]', calculated: true, dependencies: [ 'nested' ] } ),
		];
		const form = render(
			fields,
			[
				cond( 'parent', '=%gate% == "open"', 1 ),
				cond( 'child', '=true', 1, { ancestorIds: [ 'parent' ] } ),
			],
			`<input name="gate" value="closed" />
			<div data-pwforms-condition-id="parent"><div data-pwforms-condition-id="child"><input name="nested" value="kept" /></div></div>
			<input name="result" value="[]" />`
		);
		const state = bindFormulaState( form );
		const child = form.querySelector( '[data-pwforms-condition-id="child"]' );
		const nested = form.querySelector( '[name="nested"]' );

		expect( child.hidden ).toBe( true );
		expect( nested.disabled ).toBe( true );
		expect( state.values.get( 'nested' ) ).toBe( 'kept' );
		expect( state.expressionValues.get( 'nested' ) ).toBe( '' );
		expect( state.fieldVisibility.get( 'nested' ) ).toBe( false );
		expect( form.querySelector( '[name="result"]' ).value ).toBe( '[]' );

		dispatchInput( form.querySelector( '[name="gate"]' ), 'open' );
		expect( child.hidden ).toBe( false );
		expect( nested.disabled ).toBe( false );
		expect( form.querySelector( '[name="result"]' ).value ).toBe( '[kept]' );
	} );

	it( 'exposes multiple checkboxes as a flat list and notifies listeners only on visibility change', () => {
		const fields = [
			field( 'interests', 0, { type: 'multiple-checkboxes', options: [ { value: 'events' }, { value: 'news' } ] } ),
		];
		const form = render(
			fields,
			[ cond( 'copy', '=contains(%interests%, "events")', 1 ) ],
			'<input type="checkbox" name="interests[]" value="events" /><input type="checkbox" name="interests[]" value="news" /><p data-pwforms-condition-id="copy">Events</p>'
		);
		const state = bindFormulaState( form );
		const listener = jest.fn();
		state.onVisibilityChange( listener );

		state.recalculate();
		expect( listener ).not.toHaveBeenCalled();
		expect( state.values.get( 'interests' ) ).toEqual( [] );
		expect( form.querySelector( '[data-pwforms-condition-id]' ).hidden ).toBe( true );

		const events = form.querySelector( '[value="events"]' );
		events.checked = true;
		events.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		expect( state.values.get( 'interests' ) ).toEqual( [ 'events' ] );
		expect( form.querySelector( '[data-pwforms-condition-id]' ).hidden ).toBe( false );
		expect( listener ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'restores only controls it disabled, including across detach/reattach, and never re-enables submitted forms', () => {
		const form = render(
			[],
			[ cond( 'root', '=false', 0 ) ],
			`<div class="pwforms-form__content">
				<div data-pwforms-condition-id="root"><input name="normal" value="one" /><input name="authored" value="two" disabled /></div>
				<button type="submit">Send</button>
			</div><p data-pwforms-message></p>`
		);
		const state = bindFormulaState( form );
		const root = form.querySelector( '[data-pwforms-condition-id]' );
		const normal = root.querySelector( '[name="normal"]' );
		const authored = root.querySelector( '[name="authored"]' );

		expect( serializeForm( root ) ).toEqual( {} );
		root.remove();
		state.visibility.descriptors[ 0 ].source = '=true';
		state.recalculate();
		expect( normal.disabled ).toBe( false );
		expect( authored.disabled ).toBe( true );

		form.querySelector( '.pwforms-form__content' ).prepend( root );
		expect( serializeForm( root ) ).toEqual( { normal: 'one' } );

		state.visibility.descriptors[ 0 ].source = '=false';
		state.recalculate();
		showConfirmation( form, { inlineStatus: true } );
		state.visibility.descriptors[ 0 ].source = '=true';
		state.recalculate();
		expect( form.classList.contains( 'pwforms-form--submitted' ) ).toBe( true );
		expect( Array.from( form.querySelectorAll( 'input, button' ) ).every( ( el ) => el.disabled ) ).toBe( true );
	} );

	it.each( [ false, true ] )(
		'composes visibility ownership with pending buttons (originally disabled: %s)',
		( originallyDisabled ) => {
			const form = render(
				[],
				[ cond( 'buttons', '=true', 0 ) ],
				`<div data-pwforms-condition-id="buttons"><button type="submit" ${ originallyDisabled ? 'disabled' : '' }>Send</button></div>`
			);
			const state = bindFormulaState( form );
			const button = form.querySelector( 'button' );

			setPending( form, true );
			state.visibility.descriptors[ 0 ].source = '=false';
			state.recalculate();
			expect( button.disabled ).toBe( true );
			setPending( form, false );
			expect( button.disabled ).toBe( true );

			state.visibility.descriptors[ 0 ].source = '=true';
			state.recalculate();
			expect( button.disabled ).toBe( originallyDisabled );

			state.visibility.descriptors[ 0 ].source = '=false';
			state.recalculate();
			setPending( form, true );
			state.visibility.descriptors[ 0 ].source = '=true';
			state.recalculate();
			expect( button.disabled ).toBe( true );
			setPending( form, false );
			expect( button.disabled ).toBe( originallyDisabled );
		}
	);

	it( 'rebinds replaced roots idempotently and honors server-authorized hidden pages', () => {
		jest.useFakeTimers();
		const form = render(
			[ field( 'gate', 0 ), field( 'later', 1 ) ],
			[
				cond( 'hidden-page', '=false', 0, { pageIndex: 0 } ),
				cond( 'hidden-dep', '=false', 1, { ancestorIds: [ 'hidden-page' ] } ),
			],
			`<div class="pwforms-page" data-page-index="0" data-pwforms-condition-id="hidden-page" data-pwforms-nav-active="true" data-pwforms-server-visible="true">
				<input name="gate" value="no" />
				<div data-pwforms-condition-id="hidden-dep"><input name="later" value="old" /></div>
			</div>`
		);
		const state = bindFormulaState( form );
		const page = form.querySelector( '.pwforms-page' );
		expect( page.hidden ).toBe( false );
		expect( form.querySelector( '[name="gate"]' ).disabled ).toBe( false );
		expect( form.querySelector( '[name="later"]' ).disabled ).toBe( true );

		const replacement = document.createElement( 'div' );
		replacement.dataset.pwformsConditionId = 'hidden-dep';
		replacement.innerHTML = '<input name="later" value="server" />';
		form.querySelector( '[data-pwforms-condition-id="hidden-dep"]' ).replaceWith( replacement );
		state.rebind( replacement );
		jest.runAllTimers();
		expect( replacement.hidden ).toBe( true );
		expect( replacement.querySelector( 'input' ).disabled ).toBe( true );
		expect( bindFormulaState( form ) ).toBe( state );

		delete page.dataset.pwformsServerVisible;
		state.recalculate();
		expect( page.hidden ).toBe( true );
		expect( form.querySelector( '[name="gate"]' ).disabled ).toBe( true );
		jest.useRealTimers();
	} );
} );
