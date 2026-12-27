/**
 * PressWOW Forms browser conditional-visibility tests.
 *
 * @package
 */

import {
	bindFormulaState,
	serializeForm,
	setPending,
	showConfirmation,
} from '../../src/js/frontend/index';
import { safeVisibilitySchema } from '../../src/js/frontend/visibility';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/i18n', () => ( {
	__: ( text ) => text,
} ) );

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

const schemaNode = ( attribute, schema ) =>
	`<script type="application/json" ${ attribute }>${ JSON.stringify(
		schema
	) }</script>`;

const visibility = ( id, source, fieldBoundary, overrides = {} ) => ( {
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
		${ schemaNode( 'data-pwforms-schema', fields ) }
		${ schemaNode( 'data-pwforms-visibility-schema', conditions ) }
	</form>`;
	return document.querySelector( 'form' );
};

describe( 'PressWOW Forms browser visibility', () => {
	beforeEach( () => {
		document.body.innerHTML = '';
	} );

	it( 'parses only defensive renderer descriptor fields', () => {
		document.body.innerHTML = `<form>${ schemaNode(
			'data-pwforms-visibility-schema',
			[
				{
					...visibility( 'safe', '=true', 0 ),
					fieldKey: 'name',
					pageIndex: 2,
					pageKey: 'details',
					ignored: { executable: true },
				},
				{ id: 'bad', source: '=true', fieldBoundary: -1 },
			]
		) }</form>`;
		expect(
			safeVisibilitySchema( document.querySelector( 'form' ) )
		).toEqual( [
			{
				...visibility( 'safe', '=true', 0 ),
				fieldKey: 'name',
				pageIndex: 2,
				pageKey: 'details',
			},
		] );

		document.querySelector( 'script' ).textContent = '{broken';
		expect(
			safeVisibilitySchema( document.querySelector( 'form' ) )
		).toEqual( [] );
	} );

	it.each( [
		[ '=false', true ],
		[ '=true', false ],
		[ '=1', true ],
		[ 'true', true ],
		[ '=%missing% == "yes"', true ],
		[ '=today() == "2026-01-01"', true ],
	] )( 'evaluates %s safely and fails closed', ( source, hidden ) => {
		const form = render(
			[],
			[ visibility( 'literal', source, 0 ) ],
			'<div data-pwforms-condition-id="literal">Copy</div>'
		);
		const state = bindFormulaState( form );
		expect(
			form.querySelector( '[data-pwforms-condition-id]' ).hidden
		).toBe( hidden );
		expect( state.visibility.results.get( 'literal' ) ).toBe( ! hidden );
	} );

	it( 'updates from stored choice values and restores retained controls', () => {
		const fields = [
			{
				...field( 'choice', 0 ),
				type: 'radio-buttons',
				options: [
					{ value: 'yes', label: 'Absolutely' },
					{ value: 'no', label: 'Never' },
				],
			},
			field( 'secret', 1, { defaultValue: 'retained' } ),
		];
		const form = render(
			fields,
			[ visibility( 'secret-root', '=%choice% == "yes"', 1 ) ],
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
		expect( secret.value ).toBe( 'retained' );
		expect( form.checkValidity() ).toBe( true );
		expect( serializeForm( form ) ).toEqual( { choice: 'no' } );

		const yes = form.querySelector( '[value="yes"]' );
		yes.checked = true;
		yes.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		expect( root.hidden ).toBe( false );
		expect( secret.disabled ).toBe( false );
		expect( secret.value ).toBe( 'retained' );
	} );

	it( 'keeps a field root out of layout when its condition is false', () => {
		const style = document.createElement( 'style' );
		style.textContent = require( 'fs' ).readFileSync(
			`${ process.cwd() }/src/js/frontend/style.css`,
			'utf8'
		);
		document.head.append( style );
		const form = render(
			[],
			[ visibility( 'field-root', '=false', 0 ) ],
			'<label class="pwforms-field" data-pwforms-condition-id="field-root">Hidden field</label>'
		);

		bindFormulaState( form );
		expect(
			getComputedStyle(
				form.querySelector( '[data-pwforms-condition-id]' )
			).display
		).toBe( 'none' );
		style.remove();
	} );

	it( 'evaluates calculated defaults before conditions at the next boundary', () => {
		const fields = [
			field( 'source', 0, { defaultValue: 'YES' } ),
			field( 'normalized', 1, {
				defaultValue: 'yes',
				authoredDefault: '=toLower(%source%)',
				calculated: true,
				dependencies: [ 'source' ],
			} ),
		];
		const form = render(
			fields,
			[ visibility( 'after-calculation', '=%normalized% == "yes"', 2 ) ],
			`<input name="source" value="YES" />
			<input name="normalized" value="yes" />
			<p data-pwforms-condition-id="after-calculation">Ready</p>`
		);
		const state = bindFormulaState( form );
		const root = form.querySelector( '[data-pwforms-condition-id]' );
		expect( root.hidden ).toBe( false );

		const source = form.querySelector( '[name="source"]' );
		source.value = 'NO';
		state.compareAutofill();
		expect( form.querySelector( '[name="normalized"]' ).value ).toBe(
			'no'
		);
		expect( root.hidden ).toBe( true );

		state.reset();
		expect( source.value ).toBe( 'YES' );
		expect( root.hidden ).toBe( false );
	} );

	it( 'combines own and ancestor conditions and disables nested controls once', () => {
		const fields = [ field( 'gate', 0 ), field( 'nested', 1 ) ];
		const form = render(
			fields,
			[
				visibility( 'parent', '=%gate% == "open"', 1 ),
				visibility( 'child', '=true', 1, {
					ancestorIds: [ 'parent' ],
				} ),
			],
			`<input name="gate" value="closed" />
			<div data-pwforms-condition-id="parent">
				<div data-pwforms-condition-id="child">
					<input name="nested" value="kept" />
					<button type="submit">Send</button>
				</div>
			</div>`
		);
		bindFormulaState( form );
		const child = form.querySelector(
			'[data-pwforms-condition-id="child"]'
		);
		const input = form.querySelector( '[name="nested"]' );
		expect( child.hidden ).toBe( true );
		expect( input.disabled ).toBe( true );

		form.querySelector( '[name="gate"]' ).value = 'open';
		form.querySelector( '[name="gate"]' ).dispatchEvent(
			new Event( 'input', { bubbles: true } )
		);
		expect( child.hidden ).toBe( false );
		expect( input.disabled ).toBe( false );
	} );

	it( 'treats a field without its own descriptor as hidden by containment', () => {
		const form = render(
			[ field( 'gate', 0 ), field( 'inside', 1 ) ],
			[ visibility( 'container', '=false', 1 ) ],
			`<input name="gate" value="x" />
			<div data-pwforms-condition-id="container">
				<input name="inside" value="raw" />
			</div>`
		);
		const state = bindFormulaState( form );
		expect( state.values.get( 'inside' ) ).toBe( 'raw' );
		expect( state.expressionValues.get( 'inside' ) ).toBe( '' );
		expect( state.fieldVisibility.get( 'inside' ) ).toBe( false );
	} );

	it( 'feeds hidden empties to later defaults and restores the raw source', () => {
		const fields = [
			field( 'gate', 0, { defaultValue: 'hide' } ),
			field( 'source', 1, { defaultValue: 'secret' } ),
			field( 'result', 2, {
				defaultValue: '[]',
				authoredDefault: '[%source%]',
				calculated: true,
				dependencies: [ 'source' ],
			} ),
		];
		const form = render(
			fields,
			[ visibility( 'source-root', '=%gate% == "show"', 1 ) ],
			`<input name="gate" value="hide" />
			<label data-pwforms-condition-id="source-root"><input name="source" value="secret" /></label>
			<input name="result" value="[]" />`
		);
		const state = bindFormulaState( form );
		expect( form.querySelector( '[name="result"]' ).value ).toBe( '[]' );
		expect( state.values.get( 'source' ) ).toBe( 'secret' );

		const gate = form.querySelector( '[name="gate"]' );
		gate.value = 'show';
		gate.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect( form.querySelector( '[name="result"]' ).value ).toBe(
			'[secret]'
		);
	} );

	it( 'exposes multiple checkbox values as a flat list', () => {
		const fields = [
			field( 'interests', 0, {
				type: 'multiple-checkboxes',
				options: [ { value: 'events' }, { value: 'news' } ],
			} ),
		];
		const form = render(
			fields,
			[ visibility( 'copy', '=contains(%interests%, "events")', 1 ) ],
			`<input type="checkbox" name="interests[]" value="events" />
			<input type="checkbox" name="interests[]" value="news" />
			<p data-pwforms-condition-id="copy">Events copy</p>`
		);
		const state = bindFormulaState( form );
		expect( state.values.get( 'interests' ) ).toEqual( [] );
		expect(
			form.querySelector( '[data-pwforms-condition-id]' ).hidden
		).toBe( true );
		const event = form.querySelector( '[value="events"]' );
		event.checked = true;
		event.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		expect( state.values.get( 'interests' ) ).toEqual( [ 'events' ] );
		expect(
			form.querySelector( '[data-pwforms-condition-id]' ).hidden
		).toBe( false );
	} );

	it( 'restores only controls it disabled and omits disabled scoped values', () => {
		const form = render(
			[],
			[ visibility( 'root', '=false', 0 ) ],
			`<div data-pwforms-condition-id="root">
				<input name="normal" value="one" />
				<input name="authored" value="two" disabled />
			</div>`
		);
		const state = bindFormulaState( form );
		const root = form.querySelector( '[data-pwforms-condition-id]' );
		expect( serializeForm( root ) ).toEqual( {} );

		state.visibility.descriptors[ 0 ].source = '=true';
		state.recalculate();
		expect( form.querySelector( '[name="normal"]' ).disabled ).toBe(
			false
		);
		expect( form.querySelector( '[name="authored"]' ).disabled ).toBe(
			true
		);
		expect( serializeForm( root ) ).toEqual( { normal: 'one' } );
	} );

	it( 'notifies visibility consumers only when a visibility result changes', () => {
		const form = render(
			[ field( 'gate', 0 ) ],
			[ visibility( 'root', '=%gate% == "show"', 1 ) ],
			'<input name="gate" value="hide" /><div data-pwforms-condition-id="root">Copy</div>'
		);
		const state = bindFormulaState( form );
		const listener = jest.fn();
		state.onVisibilityChange( listener );

		state.recalculate();
		expect( listener ).not.toHaveBeenCalled();

		form.querySelector( '[name="gate"]' ).value = 'show';
		form.querySelector( '[name="gate"]' ).dispatchEvent(
			new Event( 'input', { bubbles: true } )
		);
		expect( listener ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'composes visibility ownership with pending buttons', () => {
		const form = render(
			[],
			[ visibility( 'buttons', '=false', 0 ) ],
			`<div data-pwforms-condition-id="buttons">
				<button type="submit">Send</button>
			</div>`
		);
		const state = bindFormulaState( form );
		const button = form.querySelector( 'button' );
		expect( button.disabled ).toBe( true );

		setPending( form, true );
		state.visibility.descriptors[ 0 ].source = '=true';
		state.recalculate();
		expect( button.disabled ).toBe( true );
		setPending( form, false );
		expect( button.disabled ).toBe( false );

		state.visibility.descriptors[ 0 ].source = '=false';
		state.recalculate();
		setPending( form, true );
		setPending( form, false );
		expect( button.disabled ).toBe( true );
	} );

	it.each( [ false, true ] )(
		'snapshots the pre-pending disabled state when visibility acquires ownership (originally disabled: %s)',
		( originallyDisabled ) => {
			const form = render(
				[],
				[ visibility( 'late-hidden', '=true', 0 ) ],
				`<div data-pwforms-condition-id="late-hidden">
					<button type="submit" ${ originallyDisabled ? 'disabled' : '' }>Send</button>
				</div>`
			);
			const state = bindFormulaState( form );
			const button = form.querySelector( 'button' );
			expect( button.disabled ).toBe( originallyDisabled );

			setPending( form, true );
			state.visibility.descriptors[ 0 ].source = '=false';
			state.recalculate();
			expect( button.disabled ).toBe( true );
			setPending( form, false );
			expect( button.disabled ).toBe( true );

			state.visibility.descriptors[ 0 ].source = '=true';
			state.recalculate();
			expect( button.disabled ).toBe( originallyDisabled );
		}
	);

	it( 'never re-enables submitted controls during later recalculation', () => {
		const form = render(
			[],
			[ visibility( 'conditional', '=false', 0 ) ],
			`<div class="pwforms-form__content">
				<div data-pwforms-condition-id="conditional">
					<input name="managed" value="one" />
				</div>
				<input name="unmanaged" value="two" />
				<button type="submit">Send</button>
			</div>
			<p data-pwforms-message></p>`
		);
		const state = bindFormulaState( form );
		showConfirmation( form, { inlineStatus: true } );
		state.visibility.descriptors[ 0 ].source = '=true';
		state.recalculate();

		expect( form.classList.contains( 'pwforms-form--submitted' ) ).toBe(
			true
		);
		expect(
			Array.from( form.querySelectorAll( 'input, button' ) ).every(
				( control ) => control.disabled
			)
		).toBe( true );
	} );

	it( 'restores detached controls before releasing visibility ownership', () => {
		const form = render(
			[],
			[ visibility( 'detached', '=false', 0 ) ],
			`<div data-pwforms-condition-id="detached">
				<input name="normal" value="one" />
				<input name="authored" value="two" disabled />
			</div>`
		);
		const state = bindFormulaState( form );
		const root = form.querySelector( '[data-pwforms-condition-id]' );
		const normal = root.querySelector( '[name="normal"]' );
		const authored = root.querySelector( '[name="authored"]' );
		expect( normal.disabled ).toBe( true );

		root.remove();
		state.visibility.descriptors[ 0 ].source = '=true';
		state.recalculate();
		expect( normal.disabled ).toBe( false );
		expect( authored.disabled ).toBe( true );

		form.prepend( root );
		state.recalculate();
		expect( normal.disabled ).toBe( false );
		state.visibility.descriptors[ 0 ].source = '=false';
		state.recalculate();
		expect( normal.disabled ).toBe( true );
		expect( authored.disabled ).toBe( true );
	} );

	it( 'rebinds replaced roots without adding a second listener set', async () => {
		jest.useFakeTimers();
		const form = render(
			[ field( 'gate', 0 ), field( 'later', 1 ) ],
			[ visibility( 'page-condition', '=%gate% == "yes"', 1 ) ],
			`<input name="gate" value="no" />
			<div data-pwforms-condition-id="page-condition"><input name="later" value="old" /></div>`
		);
		const state = bindFormulaState( form );
		const replacement = document.createElement( 'div' );
		replacement.dataset.pwformsConditionId = 'page-condition';
		replacement.innerHTML = '<input name="later" value="server" />';
		form.querySelector( '[data-pwforms-condition-id]' ).replaceWith(
			replacement
		);
		state.rebind( replacement );
		jest.runAllTimers();
		expect( replacement.hidden ).toBe( true );
		expect( replacement.querySelector( 'input' ).disabled ).toBe( true );
		expect( bindFormulaState( form ) ).toBe( state );
		jest.useRealTimers();
	} );

	it( 'enables only the server-authorized hidden page and keeps hidden dependants inert', () => {
		const form = render(
			[ field( 'page_field', 0 ), field( 'dependent', 1 ) ],
			[
				visibility( 'hidden-page', '=false', 0, { pageIndex: 0 } ),
				visibility( 'hidden-dependent', '=false', 1, {
					ancestorIds: [ 'hidden-page' ],
				} ),
			],
			`<div class="pwforms-page" data-page-index="0" data-pwforms-condition-id="hidden-page" data-pwforms-nav-active="true" data-pwforms-server-visible="true">
				<input name="page_field" />
				<div data-pwforms-condition-id="hidden-dependent">
					<input name="dependent" />
				</div>
			</div>`
		);
		const state = bindFormulaState( form );
		const page = form.querySelector( '.pwforms-page' );
		const pageField = form.querySelector( '[name="page_field"]' );
		const dependent = form.querySelector( '[name="dependent"]' );

		expect( page.hidden ).toBe( false );
		expect( pageField.disabled ).toBe( false );
		expect( dependent.disabled ).toBe( true );

		delete page.dataset.pwformsServerVisible;
		state.recalculate();
		expect( page.hidden ).toBe( true );
		expect( pageField.disabled ).toBe( true );
		expect( dependent.disabled ).toBe( true );
	} );
} );
