import {
	bindForm,
	bindFormulaState,
	navigator,
	serializeForm,
} from '../../src/js/frontend/index';
import {
	buildForm,
	dispatchInput,
	flushFrontend,
	installFetchMock,
	mockFetchResponse,
	parseFetchCall,
	submitForm,
} from './helpers/frontend-dom';

const flushTimers = () => new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

const jsonScript = ( attr, data ) =>
	`<script type="application/json" ${ attr }>${ JSON.stringify( data ) }</script>`;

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
	textField( 'double', 1, { defaultValue: '4', authoredDefault: '=%source% * 2', calculated: true, dependencies: [ 'source' ] } ),
	textField( 'total', 2, { defaultValue: '5', authoredDefault: '=%double% + 1', calculated: true, dependencies: [ 'double' ] } ),
];

const chainForm = () =>
	buildForm( `
		<form class="pwforms-form" data-pwforms-form data-form-id="42">
			<input name="source" value="2" />
			<input name="double" value="4" />
			<input name="total" value="5" />
			<button type="reset" data-pwforms-action="reset">Reset</button>
			<p data-pwforms-message></p>
			${ jsonScript( 'data-pwforms-schema', chainSchema() ) }
		</form>` );

describe( 'PressWOW Forms browser formulas', () => {
	let fetchMock;

	beforeEach( () => {
		fetchMock = installFetchMock();
		window.confirm = jest.fn( () => true );
		navigator.go = jest.fn();
	} );

	it( 'recalculates direct and chained descendants in document order without touching unrelated fields', () => {
		const schema = [
			...chainSchema(),
			textField( 'unrelated', 3, { defaultValue: 'kept', authoredDefault: '=upper("kept")', calculated: true, dependencies: [] } ),
		];
		const form = buildForm( `<form>
			<input name="source" value="2" /><input name="double" value="4" />
			<input name="total" value="5" /><input name="unrelated" value="kept" />
			${ jsonScript( 'data-pwforms-schema', schema ) }
		</form>` );
		const state = bindFormulaState( form );
		const unrelated = form.querySelector( '[name="unrelated"]' );
		const write = jest.spyOn( unrelated, 'value', 'set' );

		expect( state.controlsByKey.get( 'source' ) ).toEqual( [ form.querySelector( '[name="source"]' ) ] );
		expect( Array.from( state.formulaDependents.get( 'source' ) ) ).toEqual( [ 'double' ] );

		dispatchInput( form.querySelector( '[name="source"]' ), '3' );
		expect( form.querySelector( '[name="double"]' ).value ).toBe( '6' );
		expect( form.querySelector( '[name="total"]' ).value ).toBe( '7' );
		expect( write ).not.toHaveBeenCalled();
	} );

	it.each( [ 'Backspace', 'Delete' ] )(
		'freezes touched calculated fields, keeps them as sources, and restores empty field on %s',
		( key ) => {
			const form = chainForm();
			const state = bindFormulaState( form );
			const source = form.querySelector( '[name="source"]' );
			const double = form.querySelector( '[name="double"]' );

			dispatchInput( double, '20' );
			expect( form.querySelector( '[name="total"]' ).value ).toBe( '21' );

			dispatchInput( source, '4' );
			expect( double.value ).toBe( '20' );
			expect( form.querySelector( '[name="total"]' ).value ).toBe( '21' );

			dispatchInput( double, '' );
			expect( state.touchedFields() ).toEqual( [ 'double' ] );
			expect( form.querySelector( '[name="total"]' ).value ).toBe( '1' );

			const event = new window.KeyboardEvent( 'keydown', { bubbles: true, cancelable: true, key } );
			double.dispatchEvent( event );
			expect( event.defaultPrevented ).toBe( true );
			expect( state.touchedFields() ).toEqual( [] );
			expect( double.value ).toBe( '8' );
			expect( form.querySelector( '[name="total"]' ).value ).toBe( '9' );
		}
	);

	it( 'handles autofill on pageshow for calculated, literal-source, simultaneous, and disconnected forms', async () => {
		let form = chainForm();
		let state = bindFormulaState( form );
		const double = form.querySelector( '[name="double"]' );
		double.value = 'autofilled';
		window.dispatchEvent( new Event( 'pageshow' ) );
		await flushTimers();
		expect( state.touchedFields() ).toEqual( [ 'double' ] );
		dispatchInput( form.querySelector( '[name="source"]' ), '7' );
		expect( double.value ).toBe( 'autofilled' );

		form = chainForm();
		state = bindFormulaState( form );
		form.querySelector( '[name="source"]' ).value = '6';
		window.dispatchEvent( new Event( 'pageshow' ) );
		await flushTimers();
		expect( state.touchedFields() ).toEqual( [] );
		expect( form.querySelector( '[name="double"]' ).value ).toBe( '12' );
		expect( form.querySelector( '[name="total"]' ).value ).toBe( '13' );

		form = chainForm();
		state = bindFormulaState( form );
		form.querySelector( '[name="double"]' ).value = '20';
		form.querySelector( '[name="total"]' ).value = '99';
		window.dispatchEvent( new Event( 'pageshow' ) );
		await flushTimers();
		expect( state.touchedFields() ).toEqual( [ 'double', 'total' ] );

		const compare = jest.spyOn( state, 'compareAutofill' );
		form.remove();
		window.dispatchEvent( new Event( 'pageshow' ) );
		await flushTimers();
		expect( compare ).not.toHaveBeenCalled();
	} );

	it( 'adopts server markup on first mount via rebind', async () => {
		const form = buildForm( `<form>${ jsonScript( 'data-pwforms-schema', [ textField( 'later', 0, { defaultValue: 'Authored' } ) ] ) }</form>` );
		const state = bindFormulaState( form );
		const page = document.createElement( 'div' );
		page.innerHTML = '<input name="later" value="Server value" />';
		form.append( page );

		state.rebind( page );
		await flushTimers();
		expect( state.values.get( 'later' ) ).toBe( 'Server value' );
		expect( page.querySelector( '[name="later"]' ).value ).toBe( 'Server value' );
	} );

	it( 'resets touched state and regenerates chain on confirmed reset, and sends touched_fields on submit', async () => {
		const form = chainForm();
		form.insertAdjacentHTML( 'beforeend', '<button type="submit">Send</button>' );
		bindForm( form );
		const source = form.querySelector( '[name="source"]' );
		const double = form.querySelector( '[name="double"]' );
		const total = form.querySelector( '[name="total"]' );
		source.defaultValue = 'server replacement';
		source.value = 'changed';
		dispatchInput( double, 'visitor' );

		window.confirm.mockReturnValueOnce( false );
		form.querySelector( '[data-pwforms-action="reset"]' ).click();
		expect( double.value ).toBe( 'visitor' );

		form.querySelector( '[data-pwforms-action="reset"]' ).click();
		expect( source.value ).toBe( '2' );
		expect( double.value ).toBe( '4' );
		expect( total.value ).toBe( '5' );

		dispatchInput( double, 'visitor' );
		fetchMock.mockReturnValueOnce( mockFetchResponse( { success: true, confirmation: { redirect_url: '/thanks/' } } ) );
		await submitForm( form );
		await flushFrontend();

		expect( parseFetchCall( fetchMock, 0 ).data ).toEqual(
			expect.objectContaining( {
				touched_fields: [ 'double' ],
				values: { source: '2', double: 'visitor', total: 'visitor1' },
			} )
		);
	} );

	it( 'matches choices by value-before-label, picks first duplicate, and handles unmatched fallbacks', () => {
		const choice = ( key, position, type, source, options, extra = {} ) => ( {
			type,
			key,
			label: key,
			position,
			page: 0,
			defaultValue: '',
			authoredDefault: source,
			calculated: true,
			dependencies: [],
			options,
			...extra,
		} );
		const schema = [
			textField( 'source', 0, { defaultValue: 'Same' } ),
			choice( 'radio-label', 1, 'radio-buttons', '=%source%', [ { value: 'first', label: 'Same' }, { value: 'second', label: 'Same' } ], { dependencies: [ 'source' ] } ),
			choice( 'sentinel-drop', 2, 'dropdown', '=%source%', [ { value: 'known', label: 'Known' } ], { dependencies: [ 'source' ] } ),
			choice( 'precedence', 3, 'radio-buttons', "='winner'", [ { value: 'label-match', label: 'winner' }, { value: 'winner', label: 'Value' } ] ),
			choice( 'dup-drop', 4, 'dropdown', "='dup'", [ { value: 'dup', label: 'First' }, { value: 'dup', label: 'Second' } ] ),
			choice( 'placeholder', 5, 'dropdown', "='missing'", [ { value: 'known', label: 'Known' } ], { showPlaceholder: true } ),
			choice( 'unmatched-radio', 6, 'radio-buttons', "='missing'", [ { value: 'known', label: 'Known' } ] ),
		];
		const form = buildForm( `<form>
			<input name="source" value="Same" />
			<input type="radio" name="radio-label" value="first" checked /><input type="radio" name="radio-label" value="second" />
			<select name="sentinel-drop"><option value="" hidden disabled selected data-pwforms-empty-selection></option><option value="known">Known</option></select>
			<input type="radio" name="precedence" value="label-match" /><input type="radio" name="precedence" value="winner" checked />
			<select name="dup-drop"><option value="dup" selected>First</option><option value="dup">Second</option></select>
			<select name="placeholder"><option value="" selected>Choose</option><option value="known">Known</option></select>
			<input type="radio" name="unmatched-radio" value="known" />
			${ jsonScript( 'data-pwforms-schema', schema ) }
		</form>` );
		bindFormulaState( form );

		expect( form.querySelectorAll( '[name="radio-label"]' )[ 0 ].checked ).toBe( true );
		expect( form.querySelector( '[name="sentinel-drop"]' ).selectedIndex ).toBe( -1 );
		expect( form.querySelector( '[data-pwforms-empty-selection]' ) ).toBeNull();
		expect( form.querySelectorAll( '[name="precedence"]' )[ 1 ].checked ).toBe( true );
		expect( form.querySelector( '[name="dup-drop"]' ).selectedIndex ).toBe( 0 );
		expect( form.querySelector( '[name="placeholder"]' ).selectedIndex ).toBe( 0 );
		expect( form.querySelector( '[name="unmatched-radio"]' ).checked ).toBe( false );
	} );

	it.each( [
		'<script data-formula-injection>alert(1)</script>',
		'</script><script data-formula-injection>alert(1)</script>',
		'<img data-formula-injection src=x onerror=alert(1)>',
		'" onmouseover=alert(1) x="',
	] )( 'keeps repeated embeds isolated and writes injection payloads via value properties only: %s', ( injection ) => {
		const schema = [
			textField( 'source', 0 ),
			textField( 'result', 1, { authoredDefault: '=%source%', calculated: true, dependencies: [ 'source' ] } ),
			{ type: 'dropdown', key: 'choice', label: 'Choice', position: 2, page: 0, defaultValue: '', authoredDefault: '=%source%', calculated: true, dependencies: [ 'source' ], options: [ { value: 'safe', label: 'Safe' } ] },
		];
		document.body.innerHTML = [ 1, 2 ]
			.map( ( id ) => `<form id="form-${ id }"><input name="source" value="" /><textarea name="result"></textarea><select name="choice"><option value="safe">Safe</option></select></form>` )
			.join( '' );
		const forms = Array.from( document.querySelectorAll( 'form' ) );
		forms.forEach( ( f ) => {
			const s = document.createElement( 'script' );
			s.type = 'application/json';
			s.dataset.pwformsSchema = '';
			s.textContent = JSON.stringify( schema );
			f.appendChild( s );
			f.querySelector( '[name="choice"]' ).selectedIndex = -1;
			bindFormulaState( f );
		} );

		dispatchInput( forms[ 0 ].querySelector( '[name="source"]' ), injection );
		expect( forms[ 0 ].querySelector( '[name="result"]' ).value ).toBe( injection );
		expect( forms[ 1 ].querySelector( '[name="result"]' ).value ).toBe( '' );
		expect( forms[ 0 ].querySelector( '[name="choice"]' ).selectedIndex ).toBe( -1 );
		expect( document.querySelector( '[data-formula-injection]' ) ).toBeNull();
	} );

	it( 'preserves page-scoped touched values and empty dropdown baseline across server page replacement', async () => {
		fetchMock
			.mockReturnValueOnce( mockFetchResponse( { response_id: 99, token: 'tok', page_count: 2 } ) )
			.mockReturnValueOnce(
				mockFetchResponse( {
					success: true,
					next_page_index: 1,
					next_page_html:
						'<div class="pwforms-page" data-page-index="1"><input name="calculated" value="server" /><input name="page-source" value="Server" /><input name="page-dependent" value="Server" /><select name="select-source"><option value="first">First</option><option value="second">Second</option></select><input name="select-dependent" value="Server" /><select name="unmatched"><option value="" hidden disabled selected data-pwforms-empty-selection></option><option value="known">Known</option></select><button type="submit">Send</button></div>',
					is_last_page: false,
				} )
			);
		const schema = [
			textField( 'source', 0, { defaultValue: 'Ada', page: 0 } ),
			textField( 'calculated', 1, { defaultValue: 'Hello Ada', authoredDefault: 'Hello %source%', calculated: true, dependencies: [ 'source' ], page: 1 } ),
			textField( 'page-source', 2, { defaultValue: 'Original', page: 1 } ),
			textField( 'page-dependent', 3, { defaultValue: 'Echo Original', authoredDefault: 'Echo %page-source%', calculated: true, dependencies: [ 'page-source' ], page: 1 } ),
			{ type: 'dropdown', key: 'select-source', label: 'Select', position: 4, page: 1, defaultValue: 'first', authoredDefault: 'first', calculated: false, dependencies: [], options: [ { value: 'first', label: 'First' }, { value: 'second', label: 'Second' } ] },
			textField( 'select-dependent', 5, { defaultValue: 'Selected first', authoredDefault: 'Selected %select-source%', calculated: true, dependencies: [ 'select-source' ], page: 1 } ),
			{ type: 'dropdown', key: 'unmatched', label: 'Unmatched', position: 6, page: 1, defaultValue: '', authoredDefault: '=%source%', calculated: true, dependencies: [ 'source' ], options: [ { value: 'known', label: 'Known' } ] },
		];
		const form = buildForm( `<form class="pwforms-form" data-pwforms-form data-form-id="42">
			<div class="pwforms-page" data-page-index="0"><input name="source" value="Ada" /><button type="button" data-pwforms-action="next">Next</button></div>
			<div class="pwforms-page" data-page-index="1">
				<input name="calculated" value="Hello Ada" /><input name="page-source" value="Original" /><input name="page-dependent" value="Echo Original" />
				<select name="select-source"><option value="first">First</option><option value="second">Second</option></select>
				<input name="select-dependent" value="Selected first" />
				<select name="unmatched"><option value="" hidden disabled selected data-pwforms-empty-selection></option><option value="known">Known</option></select>
			</div>
			<p data-pwforms-message></p>
			${ jsonScript( 'data-pwforms-schema', schema ) }
		</form>` );
		bindForm( form );
		const state = bindFormulaState( form );

		dispatchInput( form.querySelector( '[name="calculated"]' ), 'Visitor' );
		dispatchInput( form.querySelector( '[name="page-source"]' ), 'Changed' );
		const selectSource = form.querySelector( '[name="select-source"]' );
		selectSource.selectedIndex = 1;
		selectSource.dispatchEvent( new Event( 'change', { bubbles: true } ) );

		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushTimers();
		await flushTimers();

		expect( parseFetchCall( fetchMock, 1 ).data ).toEqual( {
			page_index: 0,
			values: { source: 'Ada' },
			sensitive_values: {},
			touched_fields: [],
		} );
		expect( form.querySelector( '[name="calculated"]' ).value ).toBe( 'Visitor' );
		expect( form.querySelector( '[name="page-dependent"]' ).value ).toBe( 'Echo Changed' );
		expect( form.querySelector( '[name="select-dependent"]' ).value ).toBe( 'Selected second' );
		expect( form.querySelector( '[name="unmatched"]' ).selectedIndex ).toBe( -1 );
		expect( form.querySelector( '[name="unmatched"]' ).dataset.pwformsEmptyBaseline ).toBe( 'true' );
		expect( state.touchedFields() ).not.toContain( 'unmatched' );

		dispatchInput( form.querySelector( '[name="source"]' ), 'known' );
		expect( form.querySelector( '[name="unmatched"]' ).value ).toBe( 'known' );
		expect( form.querySelector( '[name="unmatched"]' ).dataset.pwformsEmptyBaseline ).toBeUndefined();
	} );

	it( 'prunes touched forward formulas after backtracking and after visibility removal without clearing retained pages', async () => {
		fetchMock
			.mockReturnValueOnce( mockFetchResponse( { response_id: 99, token: 'tok', page_count: 2 } ) )
			.mockReturnValueOnce(
				mockFetchResponse( {
					success: true,
					next_page_index: 1,
					page_history: [ 0 ],
					next_page_html: '<div class="pwforms-page" data-page-index="1"><input name="result" value="Hello Ada" /><button type="button" data-pwforms-action="previous">Back</button></div>',
					is_last_page: false,
				} )
			)
			.mockReturnValueOnce(
				mockFetchResponse( {
					success: true,
					next_page_index: 1,
					page_history: [ 0 ],
					next_page_html: '<div class="pwforms-page" data-page-index="1"><input name="result" value="Hello Grace" /><button type="button" data-pwforms-action="previous">Back</button></div>',
					is_last_page: false,
				} )
			);
		const schema = [
			textField( 'source', 0, { defaultValue: 'Ada', page: 0 } ),
			textField( 'result', 1, { defaultValue: 'Hello Ada', authoredDefault: 'Hello %source%', calculated: true, dependencies: [ 'source' ], page: 1 } ),
		];
		const form = buildForm( `<form class="pwforms-form" data-pwforms-form data-form-id="42">
			<div class="pwforms-page" data-page-index="0"><input name="source" value="Ada" /><button type="button" data-pwforms-action="next">Next</button></div>
			<div class="pwforms-page" data-page-index="1"><input name="result" value="Hello Ada" /><button type="button" data-pwforms-action="previous">Back</button></div>
			<p data-pwforms-message></p>${ jsonScript( 'data-pwforms-schema', schema ) }
		</form>` );
		bindForm( form );
		const state = bindFormulaState( form );

		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushTimers();
		await flushTimers();
		dispatchInput( form.querySelector( '[name="result"]' ), 'Visitor override' );
		expect( state.touchedFields() ).toEqual( [ 'result' ] );

		form.querySelector( '[data-pwforms-action="previous"]' ).click();
		dispatchInput( form.querySelector( '[name="source"]' ), 'Grace' );
		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushTimers();
		await flushTimers();
		expect( form.querySelector( '[name="result"]' ).value ).toBe( 'Hello Grace' );
		expect( state.touchedFields() ).toEqual( [] );

		const visSchema = [
			textField( 'gate', 0, { defaultValue: 'show', page: 0 } ),
			textField( 'retained', 1, { defaultValue: 'show retained', authoredDefault: '=%gate% + " retained"', calculated: true, dependencies: [ 'gate' ], page: 0 } ),
			textField( 'forward', 2, { defaultValue: 'show forward', authoredDefault: '=%gate% + " forward"', calculated: true, dependencies: [ 'gate' ], page: 1 } ),
		];
		const visForm = buildForm( `<form class="pwforms-form" data-pwforms-form data-form-id="42">
			<div class="pwforms-page" data-page-index="0"><input name="gate" value="show" /><input name="retained" value="show retained" /><button type="button" data-pwforms-action="next">Next</button></div>
			<div class="pwforms-page" data-page-index="1" data-pwforms-condition-id="page-one"><input name="forward" value="show forward" /></div>
			<p data-pwforms-message></p>${ jsonScript( 'data-pwforms-schema', visSchema ) }
			${ jsonScript( 'data-pwforms-visibility-schema', [ { id: 'page-one', source: '=%gate% == "show"', blockName: 'pwforms/page', path: '1', fieldBoundary: 2, ancestorIds: [], pageIndex: 1 } ] ) }
		</form>` );
		bindForm( visForm );
		const visState = bindFormulaState( visForm );
		dispatchInput( visForm.querySelector( '[name="retained"]' ), 'Visitor retained' );
		dispatchInput( visForm.querySelector( '[name="forward"]' ), 'Visitor forward' );
		dispatchInput( visForm.querySelector( '[name="gate"]' ), 'hide' );

		expect( visState.touchedFields() ).toEqual( [ 'retained' ] );
		expect( visState.values.has( 'forward' ) ).toBe( false );
		expect( visForm.querySelector( '[name="retained"]' ).value ).toBe( 'Visitor retained' );
	} );

	it( 'keeps statically invalid references empty in lazy branches and keeps rounded currency canonical', () => {
		const staticSchema = [
			textField( 'unknown-sel', 0, { authoredDefault: '=if(true, %missing%, 7)', calculated: true, referenceError: 'formula_unknown_variable' } ),
			textField( 'unknown-unsel', 1, { authoredDefault: '=if(true, 7, %missing%)', calculated: true, referenceError: 'formula_unknown_variable' } ),
			textField( 'self-unsel', 2, { authoredDefault: '=if(true, 8, %self-unsel%)', calculated: true, referenceError: 'formula_self_reference' } ),
			textField( 'fwd-unsel', 3, { authoredDefault: '=if(true, 9, %later%)', calculated: true, referenceError: 'formula_forward_reference' } ),
			textField( 'lazy-runtime', 4, { defaultValue: '7', authoredDefault: '=if(true, 7, 1 / 0)', calculated: true, formulaError: 'formula_division_by_zero' } ),
			textField( 'later', 5, { defaultValue: '10' } ),
		];
		const staticForm = buildForm( `<form>
			${ staticSchema.map( ( f ) => `<input name="${ f.key }" value="${ f.defaultValue || 'tampered' }" />` ).join( '' ) }
			${ jsonScript( 'data-pwforms-schema', staticSchema ) }
		</form>` );
		bindFormulaState( staticForm );
		for ( const key of [ 'unknown-sel', 'unknown-unsel', 'self-unsel', 'fwd-unsel' ] ) {
			expect( staticForm.querySelector( `[name="${ key }"]` ).value ).toBe( '' );
		}
		expect( staticForm.querySelector( '[name="lazy-runtime"]' ).value ).toBe( '7' );

		const currency = ( key, pos, extra = {} ) =>
			textField( key, pos, { inputType: 'currency', decimalPlaces: 2, decimalSeparator: '.', groupingSeparator: "'", currencySymbol: 'CHF', ...extra } );
		const currSchema = [
			currency( 'subtotal', 0, { defaultValue: '2900', authoredDefault: '=round(1450 * 2, 2)', calculated: true } ),
			currency( 'discount', 1, { defaultValue: '290', authoredDefault: '=round(%subtotal% * 0.1, 2)', calculated: true, dependencies: [ 'subtotal' ] } ),
			currency( 'tax', 2, { defaultValue: '211.41', authoredDefault: '=round((%subtotal% - %discount%) * 0.081, 2)', calculated: true, dependencies: [ 'subtotal', 'discount' ] } ),
			currency( 'final-total', 3, { defaultValue: '2821.41', authoredDefault: '=round(%subtotal% - %discount% + %tax%, 2)', calculated: true, dependencies: [ 'subtotal', 'discount', 'tax' ] } ),
			currency( 'dependent', 4, { defaultValue: '2821.41', authoredDefault: '=%final-total%', calculated: true, dependencies: [ 'final-total' ] } ),
		];
		const currForm = buildForm( `<form>
			${ currSchema.map( ( f ) => `<input name="${ f.key }" value="${ f.defaultValue }" data-pwforms-type="currency" data-pwforms-decimal-places="2" data-pwforms-decimal-separator="." data-pwforms-grouping-separator="'" data-pwforms-currency-symbol="CHF" />` ).join( '' ) }
			${ jsonScript( 'data-pwforms-schema', currSchema ) }
		</form>` );
		const currState = bindFormulaState( currForm );
		const total = currForm.querySelector( '[name="final-total"]' );

		expect( total.value ).toBe( "2'821.41" );
		expect( currState.values.get( 'final-total' ) ).toBe( '2821.41' );
		expect( serializeForm( currForm ) ).toMatchObject( { 'final-total': '2821.41', dependent: '2821.41' } );

		dispatchInput( total, '2821.41' );
		expect( currState.touchedFields() ).toEqual( [ 'final-total' ] );
		expect( currState.expressionValues.get( 'final-total' ) ).toBe( '2821.41' );
		expect( serializeForm( currForm ) ).toMatchObject( { 'final-total': '2821.41', dependent: '2821.41' } );
	} );
} );
