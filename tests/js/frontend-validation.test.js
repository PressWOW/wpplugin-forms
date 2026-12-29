import {
	applyFieldErrors,
	bindForm,
	bindValidationState,
	clearFieldErrors,
	collectClientErrors,
	focusErrorSummary,
	navigator,
} from '../../src/js/frontend/index';
import {
	buildForm,
	dispatchInput,
	flushFrontend,
	installFetchMock,
	mockFetchError,
	mockFetchResponse,
	parseFetchCall,
	submitForm,
} from './helpers/frontend-dom';

const record = ( type, predicate, message, dependencies = [], id = type ) => ( {
	id,
	type,
	predicate,
	message,
	dependencies,
} );

const descriptor = ( key, rules, extra = {} ) => ( {
	key,
	label: extra.label || key,
	type: 'textfield',
	inputType: 'text',
	position: 0,
	page: 0,
	defaultValue: '',
	authoredDefault: '',
	calculated: false,
	dependencies: [],
	compiledValidationRules: rules,
	...extra,
} );

const fieldMarkup = ( d, value = '' ) => {
	const structured = [ 'number', 'date', 'time', 'decimal', 'currency' ].includes( d.inputType )
		? ` data-pwforms-type="${ d.inputType }" data-pwforms-format-pattern="${ d.formatPattern || '' }" data-pwforms-decimal-places="${ d.decimalPlaces ?? 2 }" data-pwforms-decimal-separator="${ d.decimalSeparator || '.' }" data-pwforms-grouping-separator="${ d.groupingSeparator || '' }" data-pwforms-currency-symbol="${ d.currencySymbol || '' }"`
		: '';
	return `<label class="pwforms-field">
		<span class="pwforms-field__label">${ d.label }</span>
		<input class="pwforms-field__control" name="${ d.key }" value="${ value }"${ structured } aria-invalid="false" aria-describedby="authored-${ d.key } temporary-error-${ d.key }" />
		<span id="authored-${ d.key }">Authored description</span>
		<div class="pwforms-field__error" id="temporary-error-${ d.key }" data-pwforms-error-for="${ d.key }" hidden></div>
	</label>`;
};

const validationForm = ( descriptors, values = {}, pages = null ) => {
	const content = pages
		? pages
				.map(
					( keys, index ) => `<section class="pwforms-page" data-page-index="${ index }">
						<div class="pwforms-page__content">
							${ descriptors.filter( ( d ) => keys.includes( d.key ) ).map( ( d ) => fieldMarkup( d, values[ d.key ] || '' ) ).join( '' ) }
							<div class="pwforms-form__validation-message" data-pwforms-validation-message role="alert" aria-live="assertive"></div>
							<div class="wp-block-buttons">
								${ index > 0 ? '<button type="button" data-pwforms-action="previous">Back</button>' : '' }
								${ index < pages.length - 1 ? '<button type="button" data-pwforms-action="next">Next</button>' : '<button type="submit" data-pwforms-action="submit">Send</button>' }
							</div>
						</div>
					</section>`
				)
				.join( '' )
		: `${ descriptors.map( ( d ) => fieldMarkup( d, values[ d.key ] || '' ) ).join( '' ) }
			<div class="pwforms-form__validation-message" data-pwforms-validation-message role="alert" aria-live="assertive"></div>
			<div class="wp-block-buttons"><button type="submit">Send</button></div>`;
	return buildForm( `<form class="pwforms-form" data-pwforms-form data-form-id="7" data-pwforms-instance="pwforms-7-1" novalidate>
		<div data-pwforms-status-message></div>
		<div class="pwforms-form__content">${ content }</div>
		<script type="application/json" data-pwforms-schema>${ JSON.stringify( descriptors ) }</script>
		<script type="application/json" data-pwforms-formula-context>{"timezone":"Europe/Zurich","serverTimestamp":"2026-03-29T01:30:00Z"}</script>
	</form>` );
};

describe( 'compiled browser validation', () => {
	beforeEach( () => {
		installFetchMock();
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
		navigator.go = jest.fn();
	} );

	it.each( [
		[ 'number', 'integer_format', 'Bad integer', '1.5', '' ],
		[ 'date', 'date_format', 'Bad date', '31.02.2026', 'DD.MM.YYYY' ],
		[ 'time', 'time_format', 'Bad time', '25:00', 'HH:MM' ],
		[ 'decimal', 'decimal_format', 'Bad decimal', 'one', '' ],
		[ 'currency', 'currency_format', 'Bad currency', 'EUR 1', '' ],
	] )( 'routes %s parse failures through its compiled mandatory format rule', ( inputType, type, message, value, formatPattern ) => {
		const form = validationForm(
			[
				descriptor( 'subject', [ record( type, '=%parseValid%', message ) ], {
					inputType,
					formatPattern,
					currencySymbol: 'CHF',
				} ),
			],
			{ subject: value }
		);
		expect( bindValidationState( form ).validateScope( form ) ).toEqual( { subject: [ message ] } );
	} );

	it( 'applies required and parse-invalid gates without later-rule noise and snapshots one clock per pass', () => {
		const dateRules = [
			record( 'required', '=!%empty%', 'Required' ),
			record( 'date_format', '=%parseValid%', 'Date format' ),
			record( 'minimum_date', '=compareDates(%value%, "2026-01-01") >= 0', 'Too early' ),
			record( 'custom_formula', '=false', 'Custom' ),
		];
		const form = validationForm( [ descriptor( 'date', dateRules, { inputType: 'date', formatPattern: 'DD.MM.YYYY' } ) ], { date: '' } );
		const state = bindValidationState( form );
		expect( state.validateScope( form ) ).toEqual( { date: [ 'Required' ] } );
		form.querySelector( '[name="date"]' ).value = '31.02.2026';
		expect( state.validateScope( form ) ).toEqual( { date: [ 'Date format' ] } );

		const reads = [ 0, 1000, 2000, 3000 ];
		const now = jest.fn( () => reads.shift() );
		const clockForm = validationForm(
			[
				descriptor( 'clock', [
					record( 'custom_formula', '=now() == "03:30"', 'First' ),
					record( 'custom_formula', '=now() == "03:30"', 'Second', [], 'clock-2' ),
				] ),
			],
			{ clock: 'x' }
		);
		expect( bindValidationState( clockForm, null, now ).validateScope( clockForm ) ).toEqual( {} );
		expect( now ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'ignores native browser validity attributes without compiled rules', () => {
		const form = validationForm( [ descriptor( 'email', [] ) ], { email: 'bad' } );
		const control = form.querySelector( '[name="email"]' );
		control.setAttribute( 'required', '' );
		control.setAttribute( 'pattern', '[0-9]+' );
		control.checkValidity = jest.fn( () => false );
		Object.defineProperty( control, 'validity', { configurable: true, value: { valid: false, typeMismatch: true } } );

		expect( collectClientErrors( form ) ).toEqual( {} );
		expect( control.checkValidity ).not.toHaveBeenCalled();
	} );

	it( 'validates rounded Currency Amount against canonical dependencies and rejects invalid calculated currency', () => {
		const currency = ( key, position, extra = {} ) =>
			descriptor( key, [], {
				position,
				inputType: 'currency',
				decimalPlaces: 2,
				decimalSeparator: '.',
				groupingSeparator: "'",
				currencySymbol: 'CHF',
				...extra,
			} );
		const fields = [
			currency( 'subtotal', 0, { defaultValue: '2900', authoredDefault: '=round(1450 * 2, 2)', calculated: true } ),
			currency( 'discount', 1, { defaultValue: '290', authoredDefault: '=round(%subtotal% * 0.1, 2)', calculated: true, dependencies: [ 'subtotal' ] } ),
			currency( 'tax', 2, { defaultValue: '211.41', authoredDefault: '=round((%subtotal% - %discount%) * 0.081, 2)', calculated: true, dependencies: [ 'subtotal', 'discount' ] } ),
			currency( 'final-total', 3, {
				defaultValue: '2821.41',
				authoredDefault: '=round(%subtotal% - %discount% + %tax%, 2)',
				calculated: true,
				dependencies: [ 'subtotal', 'discount', 'tax' ],
				compiledValidationRules: [
					record( 'currency_format', '=%parseValid%', 'Bad currency' ),
					record(
						'custom_formula',
						'=%value% == round(%pwdep_737562746f74616c% - %pwdep_646973636f756e74% + %pwdep_746178%, 2)',
						'Total mismatch',
						[ 'subtotal', 'discount', 'tax' ],
						'currency-equality'
					),
				],
			} ),
			currency( 'dependent', 4, { defaultValue: '2821.41', authoredDefault: '=%final-total%', calculated: true, dependencies: [ 'final-total' ] } ),
		];
		const form = validationForm( fields, { subtotal: '2900', discount: '290', tax: '211.41', 'final-total': '2821.41', dependent: '2821.41' } );
		const state = bindValidationState( form );

		expect( state.validateScope( form ) ).toEqual( {} );
		expect( form.querySelector( '[name="final-total"]' ).value ).toBe( "2'821.41" );
		expect( form.querySelector( '[name="dependent"]' ).value ).toBe( "2'821.41" );
		dispatchInput( form.querySelector( '[name="final-total"]' ), '2821.41' );
		expect( state.validateScope( form ) ).toEqual( {} );

		for ( const [ authoredDefault, visible ] of [ [ '="not a currency"', 'not a currency' ], [ '=1.234', '1.234' ] ] ) {
			const badForm = validationForm(
				[
					currency( 'total', 0, {
						groupingSeparator: '',
						defaultValue: visible,
						authoredDefault,
						calculated: true,
						compiledValidationRules: [ record( 'currency_format', '=%parseValid%', 'Bad currency' ) ],
					} ),
				],
				{ total: visible }
			);
			expect( bindValidationState( badForm ).validateScope( badForm ) ).toEqual( { total: [ 'Bad currency' ] } );
			expect( badForm.querySelector( '[name="total"]' ).value ).toBe( visible );
		}
	} );
} );

describe( 'ordered accessible feedback', () => {
	beforeEach( () => {
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
	} );

	it( 'renders duplicate messages safely as inert list items, links the summary, preserves authored descriptions, and honors reduced motion', () => {
		window.matchMedia = jest.fn( () => ( { matches: true } ) );
		const form = validationForm( [
			descriptor( 'first', [], { label: 'First field', position: 0 } ),
			descriptor( 'second', [], { label: 'Second field', position: 1 } ),
		] );
		const payload = '<img src=x onerror=alert(1)>';
		const state = bindValidationState( form );
		const errors = { second: [ 'Second error' ], first: [ payload, 'Same', 'Same' ] };
		applyFieldErrors( form, errors );
		state.replaceErrors( errors );
		state.renderSummary( 'Summary' );

		const firstError = form.querySelector( '[data-pwforms-error-for="first"]' );
		expect( Array.from( firstError.querySelectorAll( 'li' ) ).map( ( li ) => li.textContent ) ).toEqual( [ payload, 'Same', 'Same' ] );
		expect( firstError.querySelector( 'img' ) ).toBeNull();

		const links = Array.from( form.querySelectorAll( '[data-pwforms-validation-message] a' ) );
		expect( links.map( ( a ) => a.textContent ) ).toEqual( [
			`First field: ${ payload }`,
			'First field: Same',
			'First field: Same',
			'Second field: Second error',
		] );
		expect( links[ 0 ].getAttribute( 'href' ) ).toBe( '#pwforms-7-1-field-first' );
		expect( form.querySelector( '#pwforms-7-1-field-first' ) ).toBe( form.querySelector( '[name="first"]' ) );

		const input = form.querySelector( '[name="first"]' );
		expect( input.getAttribute( 'aria-describedby' ).split( /\s+/ ) ).toEqual( [ 'authored-first', 'pwforms-7-1-error-first' ] );
		clearFieldErrors( form );
		expect( input.getAttribute( 'aria-describedby' ) ).toBe( 'authored-first pwforms-7-1-error-first' );
		expect( input.getAttribute( 'aria-invalid' ) ).toBe( 'false' );

		const summary = form.querySelector( '[data-pwforms-validation-message]' );
		focusErrorSummary( form );
		expect( document.activeElement ).toBe( summary );
		expect( summary.scrollIntoView ).toHaveBeenCalledWith( { behavior: 'auto', block: 'start' } );
	} );
} );

describe( 'failure-activated dependent revalidation & fail-closed indexing', () => {
	beforeEach( () => {
		installFetchMock();
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
		navigator.go = jest.fn();
	} );

	it( 'stays quiet until failed submit, then revalidates Equals/custom dependents and terminates cycles', () => {
		const form = validationForm(
			[
				descriptor( 'source', [], { position: 0 } ),
				descriptor( 'equals', [ record( 'equals_field', '=equals(%value%, %pwdep_736f75726365%, false)', 'Must match', [ 'source' ] ) ], { position: 1 } ),
				descriptor( 'custom', [ record( 'custom_formula', '=%pwdep_736f75726365% == "ready"', 'Not ready', [ 'source' ] ) ], { position: 2 } ),
			],
			{ source: 'no', equals: 'yes', custom: 'x' }
		);
		const source = form.querySelector( '[name="source"]' );
		bindForm( form );

		dispatchInput( source, 'changed' );
		expect( form.querySelectorAll( '[aria-invalid="true"]' ) ).toHaveLength( 0 );

		form.dispatchEvent( new Event( 'submit', { bubbles: true, cancelable: true } ) );
		expect( form.querySelector( '[name="equals"]' ).getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( form.querySelector( '[name="custom"]' ).getAttribute( 'aria-invalid' ) ).toBe( 'true' );

		dispatchInput( source, 'yes' );
		expect( form.querySelector( '[name="equals"]' ).getAttribute( 'aria-invalid' ) ).toBe( 'false' );
		expect( form.querySelector( '[name="custom"]' ).getAttribute( 'aria-invalid' ) ).toBe( 'true' );

		form.querySelector( '[name="equals"]' ).value = 'ready';
		dispatchInput( source, 'ready' );
		expect( form.querySelectorAll( '[aria-invalid="true"]' ) ).toHaveLength( 0 );

		const cyclicFields = [
			descriptor( 'source', [], { calculated: true, dependencies: [ 'derived' ] } ),
			descriptor( 'derived', [], { position: 1, calculated: true, dependencies: [ 'source' ] } ),
			descriptor( 'confirm', [ record( 'equals_field', '=equals(%value%, %pwdep_64657269766564%, false)', 'Must match', [ 'derived' ] ) ], { position: 2 } ),
		];
		const cyclicForm = validationForm( cyclicFields, { source: 'no', derived: 'no', confirm: 'yes' } );
		const cyclicState = bindValidationState( cyclicForm, {
			descriptors: cyclicFields,
			fieldVisibility: new Map(),
			recalculate: jest.fn(),
			onVisibilityChange: jest.fn(),
		} );
		cyclicState.replaceErrors( { confirm: [ 'Must match' ] } );
		cyclicState.activated.add( 'confirm' );
		dispatchInput( cyclicForm.querySelector( '[name="source"]' ) );
		expect( cyclicState.errors.get( 'confirm' ) ).toEqual( [ 'Must match' ] );
	} );

	it( 'skips hidden rules and reads previous-page dependencies without exposing future pages', () => {
		const fields = [
			descriptor( 'previous', [], { position: 0, page: 0 } ),
			descriptor( 'current', [ record( 'equals_field', '=equals(%value%, %pwdep_70726576696f7573%, false)', 'Mismatch', [ 'previous' ] ) ], { position: 1, page: 1 } ),
			descriptor( 'future', [], { position: 2, page: 2 } ),
			descriptor( 'hidden', [ record( 'custom_formula', '=false', 'Hidden failure' ) ], { position: 3, page: 1 } ),
			descriptor( 'bad-future', [ record( 'custom_formula', '=false', 'Invalid' ) ], { position: 4, page: 1 } ),
		];
		const form = validationForm(
			fields,
			{ previous: 'same', current: 'same', future: 'secret', hidden: 'x', 'bad-future': 'x' },
			[ [ 'previous' ], [ 'current', 'hidden', 'bad-future' ], [ 'future' ] ]
		);
		bindForm( form );
		const hiddenInput = form.querySelector( '[name="hidden"]' );
		hiddenInput.closest( '.pwforms-field' ).hidden = true;
		hiddenInput.disabled = true;
		form.querySelector( '[data-page-index="0"]' ).dataset.pwformsNavActive = 'false';
		form.querySelector( '[data-page-index="0"]' ).hidden = true;
		form.querySelector( '[data-page-index="1"]' ).dataset.pwformsNavActive = 'true';
		form.querySelector( '[data-page-index="1"]' ).hidden = false;

		const errors = collectClientErrors( form.querySelector( '[data-page-index="1"]' ) );
		expect( errors.current ).toBeUndefined();
		expect( errors.hidden ).toBeUndefined();
		expect( errors[ 'bad-future' ] ).toEqual( [ 'Invalid' ] );
	} );

	it.each( [
		[ 'oversized dependency list', record( 'custom_formula', '=true', 'Bad', Array.from( { length: 513 }, ( _v, i ) => `f-${ i }` ) ) ],
		[ 'invalid type', { ...record( 'custom_formula', '=false', 'Bad', [ 'h' ] ), type: [] } ],
		[ 'missing field', { id: 'missing', type: 'custom_formula', message: 'Bad', dependencies: [ 'h' ] } ],
		[ 'extra field', { ...record( 'custom_formula', '=false', 'Bad', [ 'h' ] ), extra: true } ],
		[ 'oversized dependency string', record( 'custom_formula', '=false', 'Bad', [ 'x'.repeat( 2046 ) ] ) ],
	] )( 'fails closed without indexing a record with %s', ( _name, invalid ) => {
		const form = validationForm( [ descriptor( 'target', [ invalid ] ) ] );
		const state = bindValidationState( form );

		expect( state.reverseDependencies.size ).toBe( 0 );
		expect( collectClientErrors( form ).target ).toHaveLength( 1 );
	} );
} );

describe( 'submission gates and server reconciliation', () => {
	let fetchMock;

	beforeEach( () => {
		fetchMock = installFetchMock();
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
		navigator.go = jest.fn();
	} );

	it( 'blocks direct submit on compiled errors, then sends canonical values and reconciles server arrays', async () => {
		const form = validationForm(
			[ descriptor( 'date', [ record( 'date_format', '=%parseValid%', 'Bad date' ) ], { inputType: 'date', formatPattern: 'DD.MM.YYYY' } ) ],
			{ date: '31.02.2026' }
		);
		bindForm( form );
		await submitForm( form );
		expect( fetchMock ).not.toHaveBeenCalled();

		form.querySelector( '[name="date"]' ).value = '29.02.2024';
		fetchMock
			.mockReturnValueOnce(
				mockFetchError( { message: 'Server failed.', data: { field_errors: { date: [ 'Server one', 'Server two' ] } } } )
			)
			.mockReturnValueOnce( mockFetchResponse( { success: true, confirmation: { redirect_url: '/thanks/' } } ) );
		await submitForm( form );
		await flushFrontend();

		expect( Array.from( form.querySelectorAll( '[data-pwforms-error-for="date"] li' ) ).map( ( li ) => li.textContent ) ).toEqual( [
			'Server one',
			'Server two',
		] );
		expect( form.querySelector( '[data-pwforms-validation-message]' ).textContent ).toContain( 'Server failed.' );

		await submitForm( form );
		await flushFrontend();
		expect( parseFetchCall( fetchMock, -1 ).data ).toEqual(
			expect.objectContaining( { values: { date: '2024-02-29' } } )
		);
	} );

	it( 'enforces the compiled gate on Next and on the final multi-page submit after replacement', async () => {
		const fields = [
			descriptor( 'first', [ record( 'required', '=!%empty%', 'Required' ) ], { position: 0, page: 0 } ),
			descriptor( 'final-date', [ record( 'date_format', '=%parseValid%', 'Bad date' ) ], {
				position: 1,
				page: 1,
				inputType: 'date',
				formatPattern: 'DD.MM.YYYY',
			} ),
		];
		const form = validationForm( fields, { 'final-date': '31.02.2026' }, [ [ 'first' ], [ 'final-date' ] ] );
		bindForm( form );
		bindForm( form );

		form.querySelector( '[data-pwforms-action="next"]' ).click();
		expect( fetchMock ).not.toHaveBeenCalled();
		expect( form.querySelector( '[name="first"]' ).getAttribute( 'aria-invalid' ) ).toBe( 'true' );

		fetchMock
			.mockReturnValueOnce( mockFetchResponse( { response_id: 9, token: 'tok', page_count: 2 } ) )
			.mockReturnValueOnce(
				mockFetchResponse( {
					success: true,
					next_page_index: 1,
					is_last_page: false,
					page_count: 2,
					page_history: [ 0 ],
					next_page_html: `<section class="pwforms-page" data-page-index="1"><div class="pwforms-page__content">
						${ fieldMarkup( fields[ 1 ], '31.02.2026' ) }
						<div class="pwforms-form__validation-message" data-pwforms-validation-message role="alert" aria-live="assertive"></div>
						<button type="submit" data-pwforms-action="submit">Send</button>
					</div></section>`,
				} )
			);
		dispatchInput( form.querySelector( '[name="first"]' ), 'Ready' );
		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushFrontend();

		expect( fetchMock ).toHaveBeenCalledTimes( 2 );
		const date = form.querySelector( '[name="final-date"]' );
		expect( date.dataset.pwformsStructuredBound ).toBe( 'true' );
		await submitForm( form );
		expect( fetchMock ).toHaveBeenCalledTimes( 2 );
		expect( date.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( Array.from( form.querySelectorAll( '[data-pwforms-error-for="final-date"] li' ) ).map( ( li ) => li.textContent ) ).toEqual( [ 'Bad date' ] );
	} );
} );
