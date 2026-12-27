/**
 * PressWOW Forms browser formula-state tests.
 *
 * @package
 */

import apiFetch from '@wordpress/api-fetch';
import {
	bindForm,
	bindFormulaState,
	navigator,
	serializeForm,
} from '../../src/js/frontend/index';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/i18n', () => ( {
	__: ( text ) => text,
} ) );

const flushTimers = () =>
	new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

const schemaNode = ( schema ) =>
	`<script type="application/json" data-pwforms-schema>${ JSON.stringify(
		schema
	) }</script>`;

const visibilityNode = ( schema ) =>
	`<script type="application/json" data-pwforms-visibility-schema>${ JSON.stringify(
		schema
	) }</script>`;

const textField = ( key, position, overrides = {} ) => ( {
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

const chainSchema = () => [
	textField( 'source', 0, { defaultValue: '2' } ),
	textField( 'double', 1, {
		defaultValue: '4',
		authoredDefault: '=%source% * 2',
		calculated: true,
		dependencies: [ 'source' ],
	} ),
	textField( 'total', 2, {
		defaultValue: '5',
		authoredDefault: '=%double% + 1',
		calculated: true,
		dependencies: [ 'double' ],
	} ),
];

const chainForm = () => {
	document.body.innerHTML = `
		<form data-pwforms-form data-form-id="42">
			<input name="source" value="2" />
			<input name="double" value="4" />
			<input name="total" value="5" />
			<button type="reset" data-pwforms-action="reset">Reset</button>
			<p data-pwforms-message></p>
			${ schemaNode( chainSchema() ) }
		</form>
	`;
	return document.querySelector( 'form' );
};

describe( 'PressWOW Forms browser formulas', () => {
	beforeEach( () => {
		document.body.innerHTML = '';
		apiFetch.mockReset();
		window.confirm = jest.fn( () => true );
		navigator.go = jest.fn();
	} );

	it( 'recalculates direct and chained descendants once in document order', () => {
		const form = chainForm();
		const state = bindFormulaState( form );
		const source = form.querySelector( '[name="source"]' );

		source.value = '3';
		source.dispatchEvent( new Event( 'input', { bubbles: true } ) );

		expect( form.querySelector( '[name="double"]' ).value ).toBe( '6' );
		expect( form.querySelector( '[name="total"]' ).value ).toBe( '7' );
		expect( Array.from( state.values.entries() ) ).toEqual( [
			[ 'source', '3' ],
			[ 'double', '6' ],
			[ 'total', '7' ],
		] );
	} );

	it( 'freezes touched calculated fields, keeps them as sources, and restores an empty field with Backspace', () => {
		const form = chainForm();
		const state = bindFormulaState( form );
		const source = form.querySelector( '[name="source"]' );
		const double = form.querySelector( '[name="double"]' );

		double.value = '20';
		double.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		expect( form.querySelector( '[name="total"]' ).value ).toBe( '21' );

		source.value = '4';
		source.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect( double.value ).toBe( '20' );
		expect( form.querySelector( '[name="total"]' ).value ).toBe( '21' );

		double.value = '';
		double.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect( state.touchedFields() ).toEqual( [ 'double' ] );
		expect( form.querySelector( '[name="total"]' ).value ).toBe( '1' );

		double.dispatchEvent(
			new window.KeyboardEvent( 'keydown', {
				bubbles: true,
				cancelable: true,
				key: 'Backspace',
			} )
		);
		expect( state.touchedFields() ).toEqual( [] );
		expect( double.value ).toBe( '8' );
		expect( form.querySelector( '[name="total"]' ).value ).toBe( '9' );
	} );

	it( 'restores an already-empty touched calculated field with Delete', () => {
		const form = chainForm();
		const state = bindFormulaState( form );
		const source = form.querySelector( '[name="source"]' );
		const double = form.querySelector( '[name="double"]' );

		double.value = 'visitor';
		double.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		source.value = '4';
		source.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		double.value = '';
		const event = new window.KeyboardEvent( 'keydown', {
			bubbles: true,
			cancelable: true,
			key: 'Delete',
		} );
		double.dispatchEvent( event );

		expect( event.defaultPrevented ).toBe( true );
		expect( state.touchedFields() ).toEqual( [] );
		expect( double.value ).toBe( '8' );
		expect( form.querySelector( '[name="total"]' ).value ).toBe( '9' );
	} );

	it( 'indexes mounted controls and recalculates only formula descendants', () => {
		const schema = [
			textField( 'source', 0, { defaultValue: '2' } ),
			textField( 'double', 1, {
				defaultValue: '4',
				authoredDefault: '=%source% * 2',
				calculated: true,
				dependencies: [ 'source' ],
			} ),
			textField( 'total', 2, {
				defaultValue: '5',
				authoredDefault: '=%double% + 1',
				calculated: true,
				dependencies: [ 'double' ],
			} ),
			textField( 'unrelated', 3, {
				defaultValue: 'kept',
				authoredDefault: '=upper("kept")',
				calculated: true,
				dependencies: [],
			} ),
		];
		document.body.innerHTML = `<form>
			<input name="source" value="2" />
			<input name="double" value="4" />
			<input name="total" value="5" />
			<input name="unrelated" value="kept" />
			${ schemaNode( schema ) }
		</form>`;
		const form = document.querySelector( 'form' );
		const state = bindFormulaState( form );
		const unrelated = form.querySelector( '[name="unrelated"]' );
		const write = jest.spyOn( unrelated, 'value', 'set' );

		expect( state.controlsByKey.get( 'source' ) ).toEqual( [
			form.querySelector( '[name="source"]' ),
		] );
		expect( Array.from( state.formulaDependents.get( 'source' ) ) ).toEqual(
			[ 'double' ]
		);

		form.querySelector( '[name="source"]' ).value = '3';
		form.querySelector( '[name="source"]' ).dispatchEvent(
			new Event( 'input', { bubbles: true } )
		);

		expect( form.querySelector( '[name="double"]' ).value ).toBe( '6' );
		expect( form.querySelector( '[name="total"]' ).value ).toBe( '7' );
		expect( write ).not.toHaveBeenCalled();
	} );

	it( 'detects autofill after binding and pageshow before overwriting it', async () => {
		const form = chainForm();
		const state = bindFormulaState( form );
		const double = form.querySelector( '[name="double"]' );

		double.value = 'autofilled';
		window.dispatchEvent( new Event( 'pageshow' ) );
		await flushTimers();

		expect( state.touchedFields() ).toEqual( [ 'double' ] );
		form.querySelector( '[name="source"]' ).value = '7';
		form.querySelector( '[name="source"]' ).dispatchEvent(
			new Event( 'change', { bubbles: true } )
		);
		expect( double.value ).toBe( 'autofilled' );
	} );

	it( 'snapshots literal-source autofill before recalculating descendants', async () => {
		const form = chainForm();
		const state = bindFormulaState( form );
		form.querySelector( '[name="source"]' ).value = '6';

		window.dispatchEvent( new Event( 'pageshow' ) );
		await flushTimers();

		expect( state.touchedFields() ).toEqual( [] );
		expect( form.querySelector( '[name="double"]' ).value ).toBe( '12' );
		expect( form.querySelector( '[name="total"]' ).value ).toBe( '13' );
	} );

	it( 'preserves multiple simultaneous autofilled calculated fields from one snapshot', async () => {
		const form = chainForm();
		const state = bindFormulaState( form );
		form.querySelector( '[name="double"]' ).value = '20';
		form.querySelector( '[name="total"]' ).value = '99';

		window.dispatchEvent( new Event( 'pageshow' ) );
		await flushTimers();

		expect( state.touchedFields() ).toEqual( [ 'double', 'total' ] );
		expect( form.querySelector( '[name="double"]' ).value ).toBe( '20' );
		expect( form.querySelector( '[name="total"]' ).value ).toBe( '99' );
	} );

	it( 'adopts server markup when a field is mounted for the first time', async () => {
		const schema = [
			textField( 'later', 0, { defaultValue: 'Authored' } ),
		];
		document.body.innerHTML = `<form>${ schemaNode( schema ) }</form>`;
		const form = document.querySelector( 'form' );
		const state = bindFormulaState( form );
		const page = document.createElement( 'div' );
		page.innerHTML = '<input name="later" value="Server value" />';
		form.append( page );

		state.rebind( page );
		await flushTimers();

		expect( state.values.get( 'later' ) ).toBe( 'Server value' );
		expect( page.querySelector( '[name="later"]' ).value ).toBe(
			'Server value'
		);
	} );

	it( 'does not scan disconnected forms from the module pageshow listener', async () => {
		const form = chainForm();
		const state = bindFormulaState( form );
		await flushTimers();
		const compare = jest.spyOn( state, 'compareAutofill' );
		form.remove();

		window.dispatchEvent( new Event( 'pageshow' ) );
		await flushTimers();

		expect( compare ).not.toHaveBeenCalled();
	} );

	it( 'reset clears touched state and regenerates the complete chain', () => {
		const form = chainForm();
		bindForm( form );
		const source = form.querySelector( '[name="source"]' );
		const double = form.querySelector( '[name="double"]' );
		const total = form.querySelector( '[name="total"]' );
		source.defaultValue = 'server replacement';
		source.value = 'changed';
		double.value = 'visitor';
		double.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		const generatedBeforeCancel = total.value;
		window.confirm.mockReturnValueOnce( false );

		form.querySelector( '[data-pwforms-action="reset"]' ).click();

		expect( source.value ).toBe( 'changed' );
		expect( double.value ).toBe( 'visitor' );
		expect( total.value ).toBe( generatedBeforeCancel );

		form.querySelector( '[data-pwforms-action="reset"]' ).click();

		expect( source.value ).toBe( '2' );
		expect( double.value ).toBe( '4' );
		expect( form.querySelector( '[name="total"]' ).value ).toBe( '5' );
	} );

	it( 'includes touched calculated keys in a single-page submission', async () => {
		apiFetch.mockResolvedValueOnce( {
			success: true,
			confirmation: { redirect_url: '/thanks/' },
		} );
		const form = chainForm();
		form.insertAdjacentHTML(
			'beforeend',
			'<button type="submit">Send</button>'
		);
		bindForm( form );
		const double = form.querySelector( '[name="double"]' );
		double.value = 'visitor';
		double.dispatchEvent( new Event( 'input', { bubbles: true } ) );

		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flushTimers();

		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				data: expect.objectContaining( {
					touched_fields: [ 'double' ],
					values: {
						source: '2',
						double: 'visitor',
						total: 'visitor1',
					},
				} ),
			} )
		);
	} );

	it( 'matches choices by value then label, selects the first duplicate, and removes unmatched sentinels', () => {
		const schema = [
			textField( 'source', 0, { defaultValue: 'Same' } ),
			{
				type: 'radio-buttons',
				key: 'radio',
				label: 'Radio',
				position: 1,
				page: 0,
				defaultValue: 'first',
				authoredDefault: '=%source%',
				calculated: true,
				dependencies: [ 'source' ],
				options: [
					{ value: 'first', label: 'Same' },
					{ value: 'second', label: 'Same' },
				],
			},
			{
				type: 'dropdown',
				key: 'dropdown',
				label: 'Dropdown',
				position: 2,
				page: 0,
				defaultValue: '',
				authoredDefault: '=%source%',
				calculated: true,
				dependencies: [ 'source' ],
				options: [ { value: 'known', label: 'Known' } ],
			},
		];
		document.body.innerHTML = `
			<form>
				<input name="source" value="Same" />
				<input type="radio" name="radio" value="first" checked />
				<input type="radio" name="radio" value="second" />
				<select name="dropdown">
					<option value="" hidden disabled selected data-pwforms-empty-selection></option>
					<option value="known">Known</option>
				</select>
				${ schemaNode( schema ) }
			</form>
		`;
		const form = document.querySelector( 'form' );
		bindFormulaState( form );

		expect( form.querySelectorAll( '[name="radio"]' )[ 0 ].checked ).toBe(
			true
		);
		expect( form.querySelector( 'select' ).selectedIndex ).toBe( -1 );
		expect(
			form.querySelector( '[data-pwforms-empty-selection]' )
		).toBeNull();
	} );

	it( 'uses value-before-label precedence and deterministic choice fallbacks', () => {
		const choice = ( key, position, type, source, options, value ) => ( {
			type,
			key,
			label: key,
			position,
			page: 0,
			defaultValue: value,
			authoredDefault: source,
			calculated: true,
			dependencies: [],
			options,
		} );
		const schema = [
			choice(
				'precedence',
				0,
				'radio-buttons',
				"='winner'",
				[
					{ value: 'label-match', label: 'winner' },
					{ value: 'winner', label: 'Value match' },
				],
				'winner'
			),
			choice(
				'duplicate',
				1,
				'dropdown',
				"='dup'",
				[
					{ value: 'dup', label: 'First' },
					{ value: 'dup', label: 'Second' },
				],
				'dup'
			),
			{
				...choice(
					'placeholder',
					2,
					'dropdown',
					"='missing'",
					[ { value: 'known', label: 'Known' } ],
					''
				),
				showPlaceholder: true,
			},
			choice(
				'unmatched-radio',
				3,
				'radio-buttons',
				"='missing'",
				[ { value: 'known', label: 'Known' } ],
				''
			),
		];
		document.body.innerHTML = `
			<form>
				<input type="radio" name="precedence" value="label-match" />
				<input type="radio" name="precedence" value="winner" checked />
				<select name="duplicate">
					<option value="dup" selected>First</option>
					<option value="dup">Second</option>
				</select>
				<select name="placeholder">
					<option value="" selected>Choose</option>
					<option value="known">Known</option>
				</select>
				<input type="radio" name="unmatched-radio" value="known" />
				${ schemaNode( schema ) }
			</form>
		`;
		const form = document.querySelector( 'form' );
		bindFormulaState( form );

		expect(
			form.querySelectorAll( '[name="precedence"]' )[ 0 ].checked
		).toBe( false );
		expect(
			form.querySelectorAll( '[name="precedence"]' )[ 1 ].checked
		).toBe( true );
		expect( form.querySelector( '[name="duplicate"]' ).selectedIndex ).toBe(
			0
		);
		expect(
			form.querySelector( '[name="placeholder"]' ).selectedIndex
		).toBe( 0 );
		expect(
			Array.from(
				form.querySelectorAll( '[name="unmatched-radio"]' )
			).some( ( control ) => control.checked )
		).toBe( false );
	} );

	it( 'keeps repeated embeds isolated and formula output inert', () => {
		const injection = '<img src=x onerror=alert(1)>';
		const schema = [
			textField( 'source', 0 ),
			textField( 'result', 1, {
				defaultValue: '',
				authoredDefault: '=%source%',
				calculated: true,
				dependencies: [ 'source' ],
			} ),
		];
		document.body.innerHTML = [ 1, 2 ]
			.map(
				( id ) => `<form id="form-${ id }">
					<input name="source" value="" />
					<input name="result" value="" />
					${ schemaNode( schema ) }
				</form>`
			)
			.join( '' );
		const forms = document.querySelectorAll( 'form' );
		forms.forEach( bindFormulaState );
		forms[ 0 ].querySelector( '[name="source"]' ).value = injection;
		forms[ 0 ]
			.querySelector( '[name="source"]' )
			.dispatchEvent( new Event( 'input', { bubbles: true } ) );

		expect( forms[ 0 ].querySelector( '[name="result"]' ).value ).toBe(
			injection
		);
		expect( forms[ 1 ].querySelector( '[name="result"]' ).value ).toBe(
			''
		);
		expect( document.querySelector( 'img' ) ).toBeNull();
	} );

	it.each( [
		'<script data-formula-injection>alert(1)</script>',
		'</script><script data-formula-injection>alert(1)</script>',
		'<img data-formula-injection src=x onerror=alert(1)>',
		'&quot; autofocus onfocus=alert(1)',
		'" onmouseover=alert(1) x="',
	] )(
		'writes formula output through value properties only: %s',
		( injection ) => {
			const schema = [
				textField( 'source', 0 ),
				textField( 'text-result', 1, {
					authoredDefault: '=%source%',
					calculated: true,
					dependencies: [ 'source' ],
				} ),
				{
					type: 'dropdown',
					key: 'choice-result',
					label: 'Choice result',
					position: 2,
					page: 0,
					defaultValue: '',
					authoredDefault: '=%source%',
					calculated: true,
					dependencies: [ 'source' ],
					options: [ { value: 'safe', label: 'Safe' } ],
				},
			];
			document.body.innerHTML = `
			<form>
				<input name="source" value="" />
				<textarea name="text-result"></textarea>
				<select name="choice-result"><option value="safe">Safe</option></select>
			</form>
		`;
			const form = document.querySelector( 'form' );
			const schemaElement = document.createElement( 'script' );
			schemaElement.type = 'application/json';
			schemaElement.dataset.pwformsSchema = '';
			schemaElement.textContent = JSON.stringify( schema );
			form.appendChild( schemaElement );
			form.querySelector( '[name="choice-result"]' ).selectedIndex = -1;
			bindFormulaState( form );

			const source = form.querySelector( '[name="source"]' );
			source.value = injection;
			source.dispatchEvent( new Event( 'input', { bubbles: true } ) );

			expect( form.querySelector( '[name="text-result"]' ).value ).toBe(
				injection
			);
			expect(
				form.querySelector( '[name="choice-result"]' ).selectedIndex
			).toBe( -1 );
			expect(
				document.querySelector( '[data-formula-injection]' )
			).toBeNull();
		}
	);

	it( 'submits the page-scoped touched calculated keys after server page replacement', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				response_id: 99,
				token: 'token',
				page_count: 2,
			} )
			.mockResolvedValueOnce( {
				success: true,
				next_page_index: 1,
				next_page_html:
					'<div class="pwforms-page" data-page-index="1"><input name="calculated" value="server" /><input name="page-source" value="Server source" /><input name="page-dependent" value="Server dependent" /><select name="select-source"><option value="first">First</option><option value="second">Second</option></select><input name="select-dependent" value="Server select dependent" /><select name="unmatched"><option value="" hidden disabled selected data-pwforms-empty-selection></option><option value="known">Known</option></select><button type="submit">Send</button></div>',
				is_last_page: false,
			} );
		const schema = [
			textField( 'source', 0, { defaultValue: 'Ada', page: 0 } ),
			textField( 'calculated', 1, {
				defaultValue: 'Hello Ada',
				authoredDefault: 'Hello %source%',
				calculated: true,
				dependencies: [ 'source' ],
				page: 1,
			} ),
			textField( 'page-source', 2, {
				defaultValue: 'Original',
				page: 1,
			} ),
			textField( 'page-dependent', 3, {
				defaultValue: 'Echo Original',
				authoredDefault: 'Echo %page-source%',
				calculated: true,
				dependencies: [ 'page-source' ],
				page: 1,
			} ),
			{
				type: 'dropdown',
				key: 'select-source',
				label: 'Select source',
				position: 4,
				page: 1,
				defaultValue: 'first',
				authoredDefault: 'first',
				calculated: false,
				dependencies: [],
				options: [
					{ value: 'first', label: 'First' },
					{ value: 'second', label: 'Second' },
				],
			},
			textField( 'select-dependent', 5, {
				defaultValue: 'Selected first',
				authoredDefault: 'Selected %select-source%',
				calculated: true,
				dependencies: [ 'select-source' ],
				page: 1,
			} ),
			{
				type: 'dropdown',
				key: 'unmatched',
				label: 'Unmatched',
				position: 6,
				page: 1,
				defaultValue: '',
				authoredDefault: '=%source%',
				calculated: true,
				dependencies: [ 'source' ],
				options: [ { value: 'known', label: 'Known' } ],
			},
		];
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="42">
				<div class="pwforms-page" data-page-index="0">
					<input name="source" value="Ada" />
					<button type="button" data-pwforms-action="next">Next</button>
				</div>
				<div class="pwforms-page" data-page-index="1">
					<input name="calculated" value="Hello Ada" />
					<input name="page-source" value="Original" />
					<input name="page-dependent" value="Echo Original" />
					<select name="select-source">
						<option value="first">First</option>
						<option value="second">Second</option>
					</select>
					<input name="select-dependent" value="Selected first" />
					<select name="unmatched">
						<option value="" hidden disabled selected data-pwforms-empty-selection></option>
						<option value="known">Known</option>
					</select>
				</div>
				<p data-pwforms-message></p>
				${ schemaNode( schema ) }
			</form>
		`;
		const form = document.querySelector( 'form' );
		bindForm( form );
		const formulaState = bindFormulaState( form );
		const calculated = form.querySelector( '[name="calculated"]' );
		calculated.value = 'Visitor';
		calculated.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		const pageSource = form.querySelector( '[name="page-source"]' );
		pageSource.value = 'Changed';
		pageSource.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect( form.querySelector( '[name="page-dependent"]' ).value ).toBe(
			'Echo Changed'
		);
		const selectSource = form.querySelector( '[name="select-source"]' );
		selectSource.selectedIndex = 1;
		selectSource.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		expect( form.querySelector( '[name="select-dependent"]' ).value ).toBe(
			'Selected second'
		);

		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushTimers();
		await flushTimers();

		expect( apiFetch ).toHaveBeenNthCalledWith(
			2,
			expect.objectContaining( {
				data: {
					page_index: 0,
					values: { source: 'Ada' },
					sensitive_values: {},
					touched_fields: [],
				},
			} )
		);
		expect( form.querySelector( '[name="calculated"]' ).value ).toBe(
			'Visitor'
		);
		expect( form.querySelector( '[name="page-source"]' ).value ).toBe(
			'Changed'
		);
		expect( form.querySelector( '[name="page-dependent"]' ).value ).toBe(
			'Echo Changed'
		);
		expect( form.querySelector( '[name="select-source"]' ).value ).toBe(
			'second'
		);
		expect( form.querySelector( '[name="select-dependent"]' ).value ).toBe(
			'Selected second'
		);
		expect(
			form.querySelector( '[data-pwforms-empty-selection]' )
		).toBeNull();
		expect( form.querySelector( '[name="unmatched"]' ).selectedIndex ).toBe(
			-1
		);
		expect(
			form.querySelector( '[name="unmatched"]' ).dataset
				.pwformsEmptyBaseline
		).toBe( 'true' );
		expect( formulaState.touchedFields() ).not.toContain( 'unmatched' );
		const source = form.querySelector( '[name="source"]' );
		source.value = 'known';
		source.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect( form.querySelector( '[name="unmatched"]' ).value ).toBe(
			'known'
		);
		expect( form.querySelector( '[name="unmatched"]' ).selectedIndex ).toBe(
			0
		);
		expect(
			form.querySelector( '[name="unmatched"]' ).dataset
				.pwformsEmptyBaseline
		).toBeUndefined();
	} );

	it( 'prunes a touched forward formula after backtracking and recalculates it on revisit', async () => {
		apiFetch
			.mockResolvedValueOnce( {
				response_id: 99,
				token: 'token',
				page_count: 2,
			} )
			.mockResolvedValueOnce( {
				success: true,
				next_page_index: 1,
				page_history: [ 0 ],
				next_page_html:
					'<div class="pwforms-page" data-page-index="1"><input name="result" value="Hello Ada" /><button type="button" data-pwforms-action="previous">Back</button></div>',
				is_last_page: false,
			} )
			.mockResolvedValueOnce( {
				success: true,
				next_page_index: 1,
				page_history: [ 0 ],
				next_page_html:
					'<div class="pwforms-page" data-page-index="1"><input name="result" value="Hello Grace" /><button type="button" data-pwforms-action="previous">Back</button></div>',
				is_last_page: false,
			} );
		const schema = [
			textField( 'source', 0, { defaultValue: 'Ada', page: 0 } ),
			textField( 'result', 1, {
				defaultValue: 'Hello Ada',
				authoredDefault: 'Hello %source%',
				calculated: true,
				dependencies: [ 'source' ],
				page: 1,
			} ),
		];
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="42">
				<div class="pwforms-page" data-page-index="0">
					<input name="source" value="Ada" />
					<button type="button" data-pwforms-action="next">Next</button>
				</div>
				<div class="pwforms-page" data-page-index="1">
					<input name="result" value="Hello Ada" />
					<button type="button" data-pwforms-action="previous">Back</button>
				</div>
				<p data-pwforms-message></p>
				${ schemaNode( schema ) }
			</form>
		`;
		const form = document.querySelector( 'form' );
		bindForm( form );
		const formulaState = bindFormulaState( form );

		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushTimers();
		await flushTimers();
		const result = form.querySelector( '[name="result"]' );
		result.value = 'Visitor override';
		result.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect( formulaState.touchedFields() ).toEqual( [ 'result' ] );

		form.querySelector( '[data-pwforms-action="previous"]' ).click();
		const source = form.querySelector( '[name="source"]' );
		source.value = 'Grace';
		source.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushTimers();
		await flushTimers();

		expect( form.querySelector( '[name="result"]' ).value ).toBe(
			'Hello Grace'
		);
		expect( formulaState.values.get( 'result' ) ).toBe( 'Hello Grace' );
		expect( formulaState.generated.get( 'result' ) ).toBe( 'Hello Grace' );
		expect( formulaState.touchedFields() ).toEqual( [] );
	} );

	it( 'prunes a visibility-removed page without clearing touched state on the retained page', () => {
		const schema = [
			textField( 'gate', 0, { defaultValue: 'show', page: 0 } ),
			textField( 'retained', 1, {
				defaultValue: 'show retained',
				authoredDefault: '=%gate% + " retained"',
				calculated: true,
				dependencies: [ 'gate' ],
				page: 0,
			} ),
			textField( 'forward', 2, {
				defaultValue: 'show forward',
				authoredDefault: '=%gate% + " forward"',
				calculated: true,
				dependencies: [ 'gate' ],
				page: 1,
			} ),
		];
		document.body.innerHTML = `
			<form data-pwforms-form data-form-id="42">
				<div class="pwforms-page" data-page-index="0">
					<input name="gate" value="show" />
					<input name="retained" value="show retained" />
					<button type="button" data-pwforms-action="next">Next</button>
				</div>
				<div class="pwforms-page" data-page-index="1" data-pwforms-condition-id="page-one">
					<input name="forward" value="show forward" />
					<button type="button" data-pwforms-action="previous">Back</button>
				</div>
				<p data-pwforms-message></p>
				${ schemaNode( schema ) }
				${ visibilityNode( [
					{
						id: 'page-one',
						source: '=%gate% == "show"',
						blockName: 'pwforms/page',
						path: '1',
						fieldBoundary: 2,
						ancestorIds: [],
						pageIndex: 1,
					},
				] ) }
			</form>
		`;
		const form = document.querySelector( 'form' );
		bindForm( form );
		const formulaState = bindFormulaState( form );
		const retained = form.querySelector( '[name="retained"]' );
		const forward = form.querySelector( '[name="forward"]' );
		retained.value = 'Visitor retained';
		retained.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		forward.value = 'Visitor forward';
		forward.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect( formulaState.touchedFields() ).toEqual( [
			'retained',
			'forward',
		] );

		const gate = form.querySelector( '[name="gate"]' );
		gate.value = 'hide';
		gate.dispatchEvent( new Event( 'input', { bubbles: true } ) );

		expect( formulaState.touchedFields() ).toEqual( [ 'retained' ] );
		expect( formulaState.values.has( 'forward' ) ).toBe( false );
		expect( formulaState.generated.has( 'forward' ) ).toBe( false );
		expect( retained.value ).toBe( 'Visitor retained' );
	} );

	it( 'keeps statically invalid references empty even in unselected lazy branches', () => {
		const schema = [
			textField( 'unknown-selected', 0, {
				defaultValue: '',
				authoredDefault: '=if(true, %missing%, 7)',
				calculated: true,
				referenceError: 'formula_unknown_variable',
			} ),
			textField( 'unknown-unselected', 1, {
				defaultValue: '',
				authoredDefault: '=if(true, 7, %missing%)',
				calculated: true,
				referenceError: 'formula_unknown_variable',
			} ),
			textField( 'self-unselected', 2, {
				defaultValue: '',
				authoredDefault: '=if(true, 8, %self-unselected%)',
				calculated: true,
				referenceError: 'formula_self_reference',
			} ),
			textField( 'forward-unselected', 3, {
				defaultValue: '',
				authoredDefault: '=if(true, 9, %later%)',
				calculated: true,
				referenceError: 'formula_forward_reference',
			} ),
			textField( 'lazy-runtime', 4, {
				defaultValue: '7',
				authoredDefault: '=if(true, 7, 1 / 0)',
				calculated: true,
				formulaError: 'formula_division_by_zero',
			} ),
			textField( 'later', 5, { defaultValue: '10' } ),
		];
		const initialValues = {
			'lazy-runtime': '7',
			later: '10',
		};
		document.body.innerHTML = `
			<form>
				${ schema
					.map(
						( field ) =>
							`<input name="${ field.key }" value="${
								initialValues[ field.key ] ?? 'tampered'
							}" />`
					)
					.join( '' ) }
				${ schemaNode( schema ) }
			</form>
		`;
		const form = document.querySelector( 'form' );
		bindFormulaState( form );

		expect( form.querySelector( '[name="unknown-selected"]' ).value ).toBe(
			''
		);
		expect(
			form.querySelector( '[name="unknown-unselected"]' ).value
		).toBe( '' );
		expect( form.querySelector( '[name="self-unselected"]' ).value ).toBe(
			''
		);
		expect(
			form.querySelector( '[name="forward-unselected"]' ).value
		).toBe( '' );
		expect( form.querySelector( '[name="lazy-runtime"]' ).value ).toBe(
			'7'
		);
	} );

	it( 'keeps rounded currency canonical across display, state, descendants, and visitor edits', () => {
		const currency = ( key, position, overrides = {} ) =>
			textField( key, position, {
				inputType: 'currency',
				decimalPlaces: 2,
				decimalSeparator: '.',
				groupingSeparator: "'",
				currencySymbol: 'CHF',
				...overrides,
			} );
		const schema = [
			currency( 'subtotal', 0, {
				defaultValue: '2900',
				authoredDefault: '=round(1450 * 2, 2)',
				calculated: true,
			} ),
			currency( 'discount', 1, {
				defaultValue: '290',
				authoredDefault: '=round(%subtotal% * 0.1, 2)',
				calculated: true,
				dependencies: [ 'subtotal' ],
			} ),
			currency( 'tax', 2, {
				defaultValue: '211.41',
				authoredDefault: '=round((%subtotal% - %discount%) * 0.081, 2)',
				calculated: true,
				dependencies: [ 'subtotal', 'discount' ],
			} ),
			currency( 'final-total', 3, {
				defaultValue: '2821.41',
				authoredDefault: '=round(%subtotal% - %discount% + %tax%, 2)',
				calculated: true,
				dependencies: [ 'subtotal', 'discount', 'tax' ],
			} ),
			currency( 'dependent', 4, {
				defaultValue: '2821.41',
				authoredDefault: '=%final-total%',
				calculated: true,
				dependencies: [ 'final-total' ],
			} ),
		];
		document.body.innerHTML = `<form>
			${ schema
				.map(
					( field ) =>
						`<input name="${ field.key }" value="${ field.defaultValue }" data-pwforms-type="currency" data-pwforms-decimal-places="2" data-pwforms-decimal-separator="." data-pwforms-grouping-separator="'" data-pwforms-currency-symbol="CHF" />`
				)
				.join( '' ) }
			${ schemaNode( schema ) }
		</form>`;
		const form = document.querySelector( 'form' );
		const state = bindFormulaState( form );
		const total = form.querySelector( '[name="final-total"]' );

		expect( total.value ).toBe( "2'821.41" );
		expect( state.values.get( 'final-total' ) ).toBe( '2821.41' );
		expect( state.expressionValues.get( 'final-total' ) ).toBe( '2821.41' );
		expect( state.values.get( 'dependent' ) ).toBe( '2821.41' );
		expect( serializeForm( form ) ).toMatchObject( {
			'final-total': '2821.41',
			dependent: '2821.41',
		} );

		total.value = '2821.41';
		total.dispatchEvent( new Event( 'input', { bubbles: true } ) );

		expect( state.touchedFields() ).toEqual( [ 'final-total' ] );
		expect( state.values.get( 'final-total' ) ).toBe( '2821.41' );
		expect( state.expressionValues.get( 'final-total' ) ).toBe( '2821.41' );
		expect( state.values.get( 'dependent' ) ).toBe( '2821.41' );
		expect( serializeForm( form ) ).toMatchObject( {
			'final-total': '2821.41',
			dependent: '2821.41',
		} );
	} );
} );
