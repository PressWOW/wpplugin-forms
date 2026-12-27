/**
 * Browser validation runtime coverage.
 *
 * @package
 */

import apiFetch from '@wordpress/api-fetch';
import {
	applyFieldErrors,
	bindForm,
	bindValidationState,
	clearFieldErrors,
	collectClientErrors,
	focusErrorSummary,
	navigator,
} from '../../src/js/frontend/index';
import fixture from '../fixtures/compiled-validation.json';
import dependencyFixture from '../fixtures/calculated-validation-dependencies.json';

if ( typeof CSS === 'undefined' ) {
	global.CSS = {};
}
if ( typeof CSS.escape !== 'function' ) {
	CSS.escape = ( value ) =>
		String( value ).replace( /[^a-zA-Z0-9_-]/g, '\\$&' );
}

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/i18n', () => ( {
	__: ( text ) => text,
} ) );

const flushPromises = () =>
	new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

const record = ( type, predicate, message, dependencies = [], id = type ) => ( {
	id,
	type,
	predicate,
	message,
	dependencies,
} );

const fieldMarkup = ( descriptor, value = '' ) => {
	const key = descriptor.key;
	const errorId = `temporary-error-${ key }`;
	const structured = [
		'number',
		'date',
		'time',
		'decimal',
		'currency',
	].includes( descriptor.inputType )
		? ` data-pwforms-type="${
				descriptor.inputType
		  }" data-pwforms-format-pattern="${
				descriptor.formatPattern || ''
		  }" data-pwforms-decimal-places="${
				descriptor.decimalPlaces ?? 2
		  }" data-pwforms-decimal-separator="${
				descriptor.decimalSeparator || '.'
		  }" data-pwforms-grouping-separator="${
				descriptor.groupingSeparator || ''
		  }" data-pwforms-currency-symbol="${
				descriptor.currencySymbol || ''
		  }"`
		: '';
	return `<label class="pwforms-field">
		<span class="pwforms-field__label">${ descriptor.label }</span>
		<input class="pwforms-field__control" name="${ key }" value="${ value }"${ structured } aria-invalid="false" aria-describedby="authored-${ key } ${ errorId }" />
		<span id="authored-${ key }">Authored description</span>
		<div class="pwforms-field__error" id="${ errorId }" data-pwforms-error-for="${ key }" hidden></div>
	</label>`;
};

const buildForm = ( descriptors, values = {}, pages = null ) => {
	const fields = descriptors
		.map( ( descriptor ) =>
			fieldMarkup( descriptor, values[ descriptor.key ] || '' )
		)
		.join( '' );
	const content = pages
		? pages
				.map(
					(
						keys,
						index
					) => `<section class="pwforms-page" data-page-index="${ index }">
						<div class="pwforms-page__content">
							${ descriptors
								.filter( ( descriptor ) =>
									keys.includes( descriptor.key )
								)
								.map( ( descriptor ) =>
									fieldMarkup(
										descriptor,
										values[ descriptor.key ] || ''
									)
								)
								.join( '' ) }
							<div class="pwforms-form__validation-message" data-pwforms-validation-message role="alert" aria-live="assertive"></div>
							<div class="wp-block-buttons">
								${
									index > 0
										? '<button type="button" data-pwforms-action="previous">Back</button>'
										: ''
								}
								${
									index < pages.length - 1
										? '<button type="button" data-pwforms-action="next">Next</button>'
										: '<button type="submit" data-pwforms-action="submit">Send</button>'
								}
							</div>
						</div>
					</section>`
				)
				.join( '' )
		: `${ fields }
			<div class="pwforms-form__validation-message" data-pwforms-validation-message role="alert" aria-live="assertive"></div>
			<div class="wp-block-buttons"><button type="submit">Send</button></div>`;
	document.body.innerHTML = `<form data-pwforms-form data-form-id="7" data-pwforms-instance="pwforms-7-1" novalidate>
		<div data-pwforms-status-message></div>
		<div class="pwforms-form__content">${ content }</div>
		<script type="application/json" data-pwforms-schema>${ JSON.stringify(
			descriptors
		) }</script>
		<script type="application/json" data-pwforms-formula-context>{"timezone":"Europe/Zurich","serverTimestamp":"2026-03-29T01:30:00Z"}</script>
	</form>`;
	return document.querySelector( 'form' );
};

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

const currencyValidationFields = () => {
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
	return [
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
			authoredDefault:
				'=round((%subtotal% - %discount%) * 0.081, 2)',
			calculated: true,
			dependencies: [ 'subtotal', 'discount' ],
		} ),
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
		currency( 'dependent', 4, {
			defaultValue: '2821.41',
			authoredDefault: '=%final-total%',
			calculated: true,
			dependencies: [ 'final-total' ],
		} ),
	];
};

describe( 'compiled browser validation', () => {
	beforeEach( () => {
		document.body.innerHTML = '';
		apiFetch.mockReset();
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
	} );

	it.each(
		fixture.cases.filter( ( testCase ) =>
			[
				'required empty',
				'length bounds ordered duplicates',
				'date pair below minimum owns message',
				'normal time above maximum owns message',
				'overnight time rejects midday with both messages',
				'prohibited dependency mismatch',
			].includes( testCase.name )
		)
	)( 'consumes the compiled $name record family', ( testCase ) => {
		const type = testCase.value.type;
		const inputType =
			type === 'text' || type === 'multiple-checkboxes' ? 'text' : type;
		const field = descriptor( 'subject', testCase.records, {
			inputType,
			formatPattern:
				inputType === 'date'
					? 'YYYY-MM-DD'
					: inputType === 'time'
					? 'HH:MM'
					: '',
		} );
		const form = buildForm( [ field ], {
			subject: Array.isArray( testCase.value.raw )
				? ''
				: testCase.value.raw,
		} );
		const state = bindValidationState( form );
		const errors = state.validateScope( form );

		expect( errors.subject || [] ).toEqual( testCase.expected );
	} );

	it.each( [
		[ 'number', 'integer_format', 'Bad integer', '1.5' ],
		[ 'date', 'date_format', 'Bad date', '31.02.2026' ],
		[ 'time', 'time_format', 'Bad time', '25:00' ],
		[ 'decimal', 'decimal_format', 'Bad decimal', 'one' ],
		[ 'currency', 'currency_format', 'Bad currency', 'EUR 1' ],
	] )(
		'routes %s parse failures through its compiled mandatory format rule',
		( inputType, type, message, value ) => {
			const form = buildForm(
				[
					descriptor(
						'subject',
						[ record( type, '=%parseValid%', message ) ],
						{
							inputType,
							formatPattern:
								inputType === 'date'
									? 'DD.MM.YYYY'
									: inputType === 'time'
									? 'HH:MM'
									: '',
							currencySymbol: 'CHF',
						}
					),
				],
				{ subject: value }
			);
			expect( bindValidationState( form ).validateScope( form ) ).toEqual(
				{
					subject: [ message ],
				}
			);
		}
	);

	it( 'uses optional-empty and parse-invalid gates without later-rule noise', () => {
		const rules = [
			record( 'required', '=!%empty%', 'Required' ),
			record( 'date_format', '=%parseValid%', 'Date format' ),
			record(
				'minimum_date',
				'=compareDates(%value%, "2026-01-01") >= 0',
				'Too early'
			),
			record( 'custom_formula', '=false', 'Custom' ),
		];
		const form = buildForm(
			[
				descriptor( 'date', rules, {
					inputType: 'date',
					formatPattern: 'DD.MM.YYYY',
				} ),
			],
			{ date: '' }
		);
		const state = bindValidationState( form );

		expect( state.validateScope( form ) ).toEqual( {
			date: [ 'Required' ],
		} );
		form.querySelector( '[name="date"]' ).value = '31.02.2026';
		expect( state.validateScope( form ) ).toEqual( {
			date: [ 'Date format' ],
		} );
	} );

	it( 'uses one clock snapshot for every relative rule in an operation', () => {
		const reads = [ 0, 1000, 2000, 3000 ];
		const now = jest.fn( () => reads.shift() );
		const rules = [
			record( 'custom_formula', '=now() == "03:30"', 'First clock' ),
			record(
				'custom_formula',
				'=now() == "03:30"',
				'Second clock',
				[],
				'clock-2'
			),
		];
		const form = buildForm( [ descriptor( 'clock', rules ) ], {
			clock: 'x',
		} );
		const state = bindValidationState( form, null, now );

		expect( state.validateScope( form ) ).toEqual( {} );
		expect( now ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'ignores native invalidity and legacy min, max, pattern, and type mismatch semantics', () => {
		const form = buildForm( [ descriptor( 'email', [] ) ], {
			email: 'bad',
		} );
		const control = form.querySelector( '[name="email"]' );
		control.setAttribute( 'required', '' );
		control.setAttribute( 'minlength', '20' );
		control.setAttribute( 'maxlength', '1' );
		control.setAttribute( 'pattern', '[0-9]+' );
		control.checkValidity = jest.fn( () => false );
		Object.defineProperty( control, 'validity', {
			configurable: true,
			value: { valid: false, typeMismatch: true, patternMismatch: true },
		} );

		expect( collectClientErrors( form ) ).toEqual( {} );
		expect( control.checkValidity ).not.toHaveBeenCalled();
	} );

	it( 'validates the exact rounded Currency Amount against the same canonical dependency values', () => {
		const fields = currencyValidationFields();
		const form = buildForm( fields, {
			subtotal: '2900',
			discount: '290',
			tax: '211.41',
			'final-total': '2821.41',
			dependent: '2821.41',
		} );
		const state = bindValidationState( form );

		expect( state.validateScope( form ) ).toEqual( {} );
		expect( form.querySelector( '[name="final-total"]' ).value ).toBe(
			"2'821.41"
		);
		expect( form.querySelector( '[name="dependent"]' ).value ).toBe(
			"2'821.41"
		);

		const total = form.querySelector( '[name="final-total"]' );
		total.value = '2821.41';
		total.dispatchEvent( new Event( 'input', { bubbles: true } ) );

		expect( state.validateScope( form ) ).toEqual( {} );
	} );

	it.each( [
		[ 'malformed', '="not a currency"', 'not a currency' ],
		[ 'excess precision', '=1.234', '1.234' ],
	] )(
		'keeps %s calculated currency visible and fails mandatory format validation',
		( _case, authoredDefault, visible ) => {
			const field = descriptor(
				'total',
				[
					record(
						'currency_format',
						'=%parseValid%',
						'Bad currency'
					),
				],
				{
					inputType: 'currency',
					decimalPlaces: 2,
					decimalSeparator: '.',
					currencySymbol: 'CHF',
					defaultValue: visible,
					authoredDefault,
					calculated: true,
				}
			);
			const form = buildForm( [ field ], { total: visible } );
			const state = bindValidationState( form );

			expect( form.querySelector( '[name="total"]' ).value ).toBe(
				visible
			);
			expect( state.validateScope( form ) ).toEqual( {
				total: [ 'Bad currency' ],
			} );
		}
	);
} );

describe( 'ordered accessible feedback', () => {
	beforeEach( () => {
		document.body.innerHTML = '';
		apiFetch.mockReset();
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
	} );

	it( 'renders duplicate messages as safe list items and links the ordered summary', () => {
		const form = buildForm( [
			descriptor( 'first', [], { label: 'First field', position: 0 } ),
			descriptor( 'second', [], { label: 'Second field', position: 1 } ),
		] );
		const payload = '<img src=x onerror=alert(1)>';

		applyFieldErrors( form, {
			second: [ 'Second error' ],
			first: [ payload, 'Same', 'Same' ],
		} );
		const state = bindValidationState( form );
		state.replaceErrors( {
			second: [ 'Second error' ],
			first: [ payload, 'Same', 'Same' ],
		} );
		state.renderSummary( 'Please correct the highlighted fields.' );

		const firstError = form.querySelector(
			'[data-pwforms-error-for="first"]'
		);
		expect(
			Array.from( firstError.querySelectorAll( 'li' ) ).map(
				( item ) => item.textContent
			)
		).toEqual( [ payload, 'Same', 'Same' ] );
		expect( firstError.querySelector( 'img' ) ).toBeNull();
		const links = Array.from(
			form.querySelectorAll( '[data-pwforms-validation-message] a' )
		);
		expect( links.map( ( link ) => link.textContent ) ).toEqual( [
			`First field: ${ payload }`,
			'First field: Same',
			'First field: Same',
			'Second field: Second error',
		] );
		expect( links[ 0 ].getAttribute( 'href' ) ).toBe(
			'#pwforms-7-1-field-first'
		);
		expect( form.querySelector( '#pwforms-7-1-field-first' ) ).toBe(
			form.querySelector( '[name="first"]' )
		);
	} );

	it( 'preserves authored descriptions while adding and clearing error ownership', () => {
		const form = buildForm( [ descriptor( 'email', [] ) ] );
		const input = form.querySelector( '[name="email"]' );
		bindValidationState( form );

		applyFieldErrors( form, { email: [ 'Bad email' ] } );
		expect(
			input.getAttribute( 'aria-describedby' ).split( /\s+/ )
		).toEqual( [ 'authored-email', 'pwforms-7-1-error-email' ] );
		clearFieldErrors( form );
		expect( input.getAttribute( 'aria-describedby' ) ).toBe(
			'authored-email pwforms-7-1-error-email'
		);
		expect( input.getAttribute( 'aria-invalid' ) ).toBe( 'false' );
	} );

	it( 'focuses the linked error summary and honors reduced motion', () => {
		window.matchMedia = jest.fn( () => ( { matches: true } ) );
		const form = buildForm( [ descriptor( 'name', [] ) ] );
		const summary = form.querySelector(
			'[data-pwforms-validation-message]'
		);

		focusErrorSummary( form );

		expect( document.activeElement ).toBe( summary );
		expect( summary.scrollIntoView ).toHaveBeenCalledWith( {
			behavior: 'auto',
			block: 'start',
		} );
	} );
} );

describe( 'failure-activated dependent revalidation', () => {
	beforeEach( () => {
		document.body.innerHTML = '';
		apiFetch.mockReset();
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
		navigator.go = jest.fn();
	} );

	it( 'stays quiet before a failed attempt, then revalidates the source and Equals/custom dependents', () => {
		const equalsRule = record(
			'equals_field',
			'=equals(%value%, %pwdep_736f75726365%, false)',
			'Must match',
			[ 'source' ]
		);
		const customRule = record(
			'custom_formula',
			'=%pwdep_736f75726365% == "ready"',
			'Source must be ready',
			[ 'source' ]
		);
		const fields = [
			descriptor( 'source', [], { position: 0 } ),
			descriptor( 'equals', [ equalsRule ], { position: 1 } ),
			descriptor( 'custom', [ customRule ], { position: 2 } ),
		];
		const form = buildForm( fields, {
			source: 'no',
			equals: 'yes',
			custom: 'x',
		} );
		const source = form.querySelector( '[name="source"]' );
		bindForm( form );

		source.value = 'changed';
		source.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect( form.querySelectorAll( '[aria-invalid="true"]' ) ).toHaveLength(
			0
		);

		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		expect(
			form
				.querySelector( '[name="equals"]' )
				.getAttribute( 'aria-invalid' )
		).toBe( 'true' );
		expect(
			form
				.querySelector( '[name="custom"]' )
				.getAttribute( 'aria-invalid' )
		).toBe( 'true' );

		source.value = 'yes';
		source.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect(
			form
				.querySelector( '[name="equals"]' )
				.getAttribute( 'aria-invalid' )
		).toBe( 'false' );
		expect(
			form
				.querySelector( '[name="custom"]' )
				.getAttribute( 'aria-invalid' )
		).toBe( 'true' );
		source.value = 'ready';
		form.querySelector( '[name="equals"]' ).value = 'ready';
		source.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect( form.querySelectorAll( '[aria-invalid="true"]' ) ).toHaveLength(
			0
		);
	} );

	it( 'revalidates activated rules through every calculated descendant while leaving dormant rules quiet', () => {
		const fields = dependencyFixture.fields.map( ( field, position ) => {
			const rules = field.validation
				? [
						record(
							'equals_field',
							field.validation.predicate,
							field.validation.message,
							[ field.validation.fieldKey ],
							`equals-${ field.key }`
						),
				  ]
				: [];
			return descriptor( field.key, rules, { ...field, position } );
		} );
		const form = buildForm( fields, dependencyFixture.initialValues );
		const source = form.querySelector( '[name="source"]' );
		bindForm( form );

		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		expect(
			form
				.querySelector( '[name="confirm-derived"]' )
				.getAttribute( 'aria-invalid' )
		).toBe( 'true' );
		expect(
			form
				.querySelector( '[name="confirm-transitive"]' )
				.getAttribute( 'aria-invalid' )
		).toBe( 'true' );
		expect(
			form
				.querySelector( '[name="dormant"]' )
				.getAttribute( 'aria-invalid' )
		).toBe( 'false' );

		source.value = dependencyFixture.changedSource;
		source.dispatchEvent( new Event( 'input', { bubbles: true } ) );

		expect( form.querySelector( '[name="derived"]' ).value ).toBe( 'yes' );
		expect( form.querySelector( '[name="transitive"]' ).value ).toBe(
			'yes'
		);
		expect( form.querySelectorAll( '[aria-invalid="true"]' ) ).toHaveLength(
			0
		);
	} );

	it( 'terminates calculated dependency cycles while revalidating activated errors', () => {
		const fields = [
			descriptor( 'source', [], {
				calculated: true,
				dependencies: [ 'derived' ],
			} ),
			descriptor( 'derived', [], {
				position: 1,
				calculated: true,
				dependencies: [ 'source' ],
			} ),
			descriptor(
				'confirm',
				[
					record(
						'equals_field',
						'=equals(%value%, %pwdep_64657269766564%, false)',
						'Must match',
						[ 'derived' ]
					),
				],
				{ position: 2 }
			),
		];
		const form = buildForm( fields, {
			source: 'no',
			derived: 'no',
			confirm: 'yes',
		} );
		const state = bindValidationState( form, {
			descriptors: fields,
			fieldVisibility: new Map(),
			recalculate: jest.fn(),
			onVisibilityChange: jest.fn(),
		} );
		state.replaceErrors( { confirm: [ 'Must match' ] } );
		state.activated.add( 'confirm' );

		form.querySelector( '[name="source"]' ).dispatchEvent(
			new Event( 'input', { bubbles: true } )
		);

		expect( state.errors.get( 'confirm' ) ).toEqual( [ 'Must match' ] );
	} );

	it( 'skips hidden rules and uses compiled previous-page dependencies without reading future semantics', () => {
		const previous = descriptor( 'previous', [], { position: 0, page: 0 } );
		const current = descriptor(
			'current',
			[
				record(
					'equals_field',
					'=equals(%value%, %pwdep_70726576696f7573%, false)',
					'Previous mismatch',
					[ 'previous' ]
				),
			],
			{ position: 1, page: 1 }
		);
		const future = descriptor( 'future', [], { position: 2, page: 2 } );
		const hidden = descriptor(
			'hidden',
			[ record( 'custom_formula', '=false', 'Hidden failure' ) ],
			{ position: 3, page: 1 }
		);
		const malformedFuture = descriptor(
			'bad-future',
			[
				record(
					'custom_formula',
					'=false',
					'This validation rule is invalid.'
				),
			],
			{ position: 4, page: 1 }
		);
		const form = buildForm(
			[ previous, current, future, hidden, malformedFuture ],
			{
				previous: 'same',
				current: 'same',
				future: 'secret',
				hidden: 'x',
				'bad-future': 'x',
			},
			[
				[ 'previous' ],
				[ 'current', 'hidden', 'bad-future' ],
				[ 'future' ],
			]
		);
		bindForm( form );
		const hiddenInput = form.querySelector( '[name="hidden"]' );
		hiddenInput.closest( '.pwforms-field' ).hidden = true;
		hiddenInput.disabled = true;
		form.querySelector( '[data-page-index="0"]' ).dataset.pwformsNavActive =
			'false';
		form.querySelector( '[data-page-index="0"]' ).hidden = true;
		form.querySelector( '[data-page-index="1"]' ).dataset.pwformsNavActive =
			'true';
		form.querySelector( '[data-page-index="1"]' ).hidden = false;

		const errors = collectClientErrors(
			form.querySelector( '[data-page-index="1"]' )
		);
		expect( errors.current ).toBeUndefined();
		expect( errors.hidden ).toBeUndefined();
		expect( errors[ 'bad-future' ] ).toEqual( [
			'This validation rule is invalid.',
		] );
	} );

	it( 'fails closed without indexing an oversized dependency list', () => {
		const dependencies = Array.from(
			{ length: 513 },
			( _value, index ) => `field-${ index }`
		);
		const form = buildForm( [
			descriptor( 'target', [
				record(
					'custom_formula',
					'=true',
					'Invalid compiled rule',
					dependencies
				),
			] ),
		] );

		const state = bindValidationState( form );

		expect( state.reverseDependencies ).toHaveProperty( 'size', 0 );
		expect( collectClientErrors( form ) ).toEqual( {
			target: [ 'This validation rule is invalid.' ],
		} );
	} );

	it.each( [
		[
			'invalid type',
			{
				...record(
					'custom_formula',
					'=false',
					'Invalid compiled rule',
					[ 'hostile' ]
				),
				type: [],
			},
		],
		[
			'missing field',
			{
				id: 'missing',
				type: 'custom_formula',
				message: 'Invalid compiled rule',
				dependencies: [ 'hostile' ],
			},
		],
		[
			'extra field',
			{
				...record(
					'custom_formula',
					'=false',
					'Invalid compiled rule',
					[ 'hostile' ]
				),
				extra: true,
			},
		],
		[
			'oversized dependency string',
			record(
				'custom_formula',
				'=false',
				'Invalid compiled rule',
				[ 'x'.repeat( 2046 ) ]
			),
		],
	] )(
		'fails closed without indexing a record with %s',
		( _name, invalid ) => {
			const form = buildForm( [ descriptor( 'target', [ invalid ] ) ] );

			const state = bindValidationState( form );

			expect( state.reverseDependencies ).toHaveProperty( 'size', 0 );
			expect( collectClientErrors( form ) ).toEqual( {
				target: [ 'This validation rule is invalid.' ],
			} );
		}
	);
} );

describe( 'submission gates and server reconciliation', () => {
	beforeEach( () => {
		document.body.innerHTML = '';
		apiFetch.mockReset();
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
		navigator.go = jest.fn();
	} );

	it( 'blocks direct submission with compiled errors, then sends canonical values', async () => {
		const form = buildForm(
			[
				descriptor(
					'date',
					[ record( 'date_format', '=%parseValid%', 'Bad date' ) ],
					{ inputType: 'date', formatPattern: 'DD.MM.YYYY' }
				),
			],
			{ date: '31.02.2026' }
		);
		bindForm( form );
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		expect( apiFetch ).not.toHaveBeenCalled();

		form.querySelector( '[name="date"]' ).value = '29.02.2024';
		apiFetch.mockResolvedValueOnce( {
			confirmation: { redirect_url: '/thanks/' },
		} );
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flushPromises();
		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				data: expect.objectContaining( {
					values: { date: '2024-02-29' },
				} ),
			} )
		);
	} );

	it( 'replaces client errors with ordered server arrays', async () => {
		const form = buildForm( [ descriptor( 'name', [] ) ], { name: 'Ada' } );
		apiFetch.mockRejectedValueOnce( {
			message: 'Server validation failed.',
			data: { field_errors: { name: [ 'Server one', 'Server two' ] } },
		} );
		bindForm( form );
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await flushPromises();

		expect(
			Array.from(
				form.querySelectorAll( '[data-pwforms-error-for="name"] li' )
			).map( ( item ) => item.textContent )
		).toEqual( [ 'Server one', 'Server two' ] );
		expect(
			form.querySelector( '[data-pwforms-validation-message]' )
				.textContent
		).toContain( 'Server validation failed.' );
	} );

	it( 'uses the same compiled gate for Next and the final multi-page submit after replacement', async () => {
		const required = [ record( 'required', '=!%empty%', 'Required' ) ];
		const fields = [
			descriptor( 'first', required, { position: 0, page: 0 } ),
			descriptor(
				'final-date',
				[ record( 'date_format', '=%parseValid%', 'Bad date' ) ],
				{
					position: 1,
					page: 1,
					inputType: 'date',
					formatPattern: 'DD.MM.YYYY',
				}
			),
		];
		const form = buildForm( fields, { 'final-date': '31.02.2026' }, [
			[ 'first' ],
			[ 'final-date' ],
		] );
		bindForm( form );
		bindForm( form );

		form.querySelector( '[data-pwforms-action="next"]' ).click();
		expect( apiFetch ).not.toHaveBeenCalled();
		expect(
			form
				.querySelector( '[name="first"]' )
				.getAttribute( 'aria-invalid' )
		).toBe( 'true' );

		apiFetch
			.mockResolvedValueOnce( {
				response_id: 9,
				token: 'token',
				page_count: 2,
			} )
			.mockResolvedValueOnce( {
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
			} );
		const first = form.querySelector( '[name="first"]' );
		first.value = 'Ready';
		first.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		form.querySelector( '[data-pwforms-action="next"]' ).click();
		await flushPromises();
		await flushPromises();

		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		const date = form.querySelector( '[name="final-date"]' );
		expect( date.dataset.pwformsStructuredBound ).toBe( 'true' );
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( date.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect(
			Array.from(
				form.querySelectorAll(
					'[data-pwforms-error-for="final-date"] li'
				)
			).map( ( item ) => item.textContent )
		).toEqual( [ 'Bad date' ] );
	} );
} );
