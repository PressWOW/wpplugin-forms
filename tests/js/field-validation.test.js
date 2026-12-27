import {
	evaluateFieldValidation,
	normalizeCompiledValidationRules,
	validationDependencyAlias,
	validationValue,
} from '../../src/js/validation/field-validation';
import fixture from '../fixtures/compiled-validation.json';

const record = ( type, predicate, message, dependencies = [], id = type ) => ( {
	id,
	type,
	predicate,
	message,
	dependencies,
} );

const serverOnlyRecord = ( type, predicate, message ) => ( {
	...record( type, predicate, message ),
	serverOnly: true,
} );

describe( 'compiled field validation', () => {
	test.each( fixture.cases )( 'evaluates shared compiled snapshot: $name', ( testCase ) => {
		const value = testCase.value;
		expect( evaluateFieldValidation(
			testCase.records,
			validationValue( value.raw, value.normalized, value.parseValid, value.type ),
			testCase.context
		).messages ).toEqual( testCase.expected );
	} );
	test.each( [
		[ '', '', true, 'text', true ],
		[ '   ', '', true, 'text', true ],
		[ '   ', '   ', true, 'password', false ],
		[ 0, '0', true, 'number', false ],
		[ '0', '0', true, 'text', false ],
		[ [], [], true, 'multiple-checkboxes', true ],
		[ [ '', null, false ], [], true, 'multiple-checkboxes', true ],
		[ [ '0' ], [ '0' ], true, 'multiple-checkboxes', false ],
		[ '<b></b>', '', true, 'text', true ],
		[ '%41%42', '', true, 'text', true ],
		[ '\n', '', true, 'textarea', true ],
	] )( 'derives emptiness from sanitized raw evidence', ( raw, normalized, parseValid, type, empty ) => {
		expect( validationValue( raw, normalized, parseValid, type ).empty ).toBe( empty );
	} );

	test( 'uses WordPress-compatible uncapped plain-text raw evidence', () => {
		const long = 'a'.repeat( 600 );
		expect( validationValue( long, long, true, 'text' ).raw ).toBe( long );
		expect( validationValue( '<b>one</b>\ntwo%41', '', true, 'textarea' ).raw ).toBe( 'one\ntwo' );
		expect( validationValue( '<broken', '', true, 'text' ).raw ).toBe( '&lt;broken' );
		expect( validationValue( '   ', '   ', true, 'password' ).raw ).toBe( '   ' );
	} );

	test( 'collects ordered duplicate failures', () => {
		const records = [
			record( 'minimum_length', '=length(%value%) >= 5', 'Same' ),
			record( 'custom_formula', '=false', 'Same', [], 'custom' ),
		];
		expect( evaluateFieldValidation( records, validationValue( 'abc', 'abc', true, 'text' ) ).messages ).toEqual( [ 'Same', 'Same' ] );
	} );

	test.each( [
		[ 'ada', [] ],
		[ 'Ada.Lovelace', [] ],
		[ 'ada@example.com', [] ],
		[ 'ada-lovelace_2', [] ],
		[ 'space name', [] ],
		[ ' two words', [ 'Syntax' ] ],
		[ 'two  spaces', [ 'Syntax' ] ],
		[ 'colon:name', [ 'Syntax' ] ],
		[ 'éclair', [ 'Syntax' ] ],
		[ 'ada\n', [ 'Syntax' ] ],
		[ 'a'.repeat( 61 ), [ 'Syntax' ] ],
	] )( 'evaluates stable WordPress username syntax for %s', ( value, expected ) => {
		expect(
			evaluateFieldValidation(
				[
					record(
						'wordpress_username_format',
						'=isWordPressUsername(%value%)',
						'Syntax'
					),
				],
				validationValue( value, value, true, 'text' )
			).messages
		).toEqual( expected );
	} );

	test( 'defers only canonical server-only availability records', () => {
		const username = serverOnlyRecord(
			'wordpress_username_available',
			'=isWordPressUsernameAvailable(%value%)',
			'Username taken'
		);
		const email = serverOnlyRecord(
			'wordpress_email_available',
			'=isWordPressEmailAvailable(%value%)',
			'Email taken'
		);
		const value = validationValue( 'taken', 'taken', true, 'text' );

		expect( evaluateFieldValidation( [ username, email ], value ).messages ).toEqual( [] );
		expect( normalizeCompiledValidationRules( [ { ...username, predicate: '=true' } ] ) ).toBeNull();
		expect( normalizeCompiledValidationRules( [ { ...username, type: 'custom_formula' } ] ) ).toBeNull();
		expect( normalizeCompiledValidationRules( [ { ...username, dependencies: [ 'forged' ] } ] ) ).toBeNull();
		const markerless = { ...username, predicate: '=true' };
		delete markerless.serverOnly;
		expect( normalizeCompiledValidationRules( [ markerless ] ) ).toBeNull();
		expect(
			evaluateFieldValidation(
				[
					record(
						'wordpress_username_available',
						'=isWordPressUsernameAvailable(%value%)',
						'Forged'
					),
				],
				value
			).messages
		).toEqual( [ 'This validation rule is invalid.' ] );
	} );

	test( 'empty and parse-invalid values use the required and format owners', () => {
		const records = [
			record( 'minimum_length', '=false', 'Length' ),
			record( 'required', '=!%empty%', 'Required' ),
			record( 'email_format', '=%parseValid% && isEmail(%value%)', 'Format' ),
			record( 'custom_formula', '=("unterminated)', 'Broken' ),
		];
		expect( evaluateFieldValidation( records, validationValue( '', '', true, 'email' ) ).messages ).toEqual( [ 'Required' ] );
		expect( evaluateFieldValidation( records, validationValue( 'bad', '', false, 'email' ) ).messages ).toEqual( [ 'Format' ] );
		expect( evaluateFieldValidation( [ record( 'minimum_length', '=false', 'Length' ) ], validationValue( 'bad', '', false, 'email' ) ).messages ).toEqual( [ 'This validation rule is invalid.' ] );
	} );

	test.each( [
		[ 'email_format', 'not-an-email', 'text', 'Email' ],
		[ 'phone_format', 'letters only', 'text', 'Phone' ],
		[ 'url_format', 'not a URL', 'text', 'URL' ],
		[ 'integer_format', '12', 'number', 'Integer' ],
		[ 'date_format', '2026-08-02', 'date', 'Date' ],
		[ 'time_format', '12:30', 'time', 'Time' ],
		[ 'decimal_format', '12.3', 'decimal', 'Decimal' ],
		[ 'currency_format', '12.30', 'currency', 'Currency' ],
	] )(
		'stops after a failed parse-valid %s predicate',
		( formatType, value, inputType, message ) => {
			const records = [
				record( formatType, '=false', message ),
				record( 'minimum_length', '=false', 'Length' ),
				record(
					'custom_formula',
					'=false',
					'Custom',
					[],
					'custom'
				),
			];

			expect(
				evaluateFieldValidation(
					records,
					validationValue( value, value, true, inputType )
				).messages
			).toEqual( [ message ] );
		}
	);

	test( 'keeps ordered later failures when the format predicate passes', () => {
		const records = [
			record( 'email_format', '=true', 'Email' ),
			record( 'minimum_length', '=false', 'Later' ),
			record(
				'custom_formula',
				'=false',
				'Later',
				[],
				'custom'
			),
		];

		expect(
			evaluateFieldValidation(
				records,
				validationValue(
					'ada@example.com',
					'ada@example.com',
					true,
					'text'
				)
			).messages
		).toEqual( [ 'Later', 'Later' ] );
	} );

	test( 'checks declared dependencies before evaluating', () => {
		const mismatch = record( 'custom_formula', '=%other% == "secret"', 'Authored' );
		expect( evaluateFieldValidation( [ mismatch ], validationValue( 'secret', 'secret', true, 'text' ), { other: 'secret' } ).messages ).toEqual( [ 'This validation rule is invalid.' ] );
		expect( evaluateFieldValidation( [ record( 'custom_formula', '=%pwdep_6f74686572% == "yes"', 'Custom', [ 'other' ] ) ], validationValue( 'x', 'x', true, 'text' ), { other: 'yes' } ).messages ).toEqual( [] );
	} );

	test.each( [ 'value', 'empty', 'parseValid', 'été', '日本', '%c3%a9t%c3%a9', '%e6%97%a5%e6%9c%ac' ] )( 'aliases stable dependency key %s', ( key ) => {
		const aliased = record( 'equals_field', `=equals(%value%, %${ validationDependencyAlias( key ) }%, false)`, 'Mismatch', [ key ] );
		expect( evaluateFieldValidation( [ aliased ], validationValue( 'same', 'same', true, 'text' ), { [ key ]: 'same' } ).messages ).toEqual( [] );
	} );

	test( 'malformed missing or invalid types fail before empty gating', () => {
		const empty = validationValue( '', '', true, 'text' );
		expect( evaluateFieldValidation( [ { id: 'x' } ], empty ).messages ).toEqual( [ 'This validation rule is invalid.' ] );
		expect( evaluateFieldValidation( [ { id: 'x', type: [] } ], empty ).messages ).toEqual( [ 'This validation rule is invalid.' ] );
		expect( evaluateFieldValidation( [ { id: 'x', type: 'minimum_length' } ], empty ).messages ).toEqual( [ 'This validation rule is invalid.' ] );
	} );

	test.each( [ {}, 'invalid' ] )(
		'fails closed for a malformed compiled rule container',
		( records ) => {
			expect(
				evaluateFieldValidation(
					records,
					validationValue( 'value', 'value', true, 'text' )
				).messages
			).toEqual( [ 'This validation rule is invalid.' ] );
		}
	);

	test( 'fails closed when the compiled container exceeds 20 rules', () => {
		const records = Array.from( { length: 21 }, ( _value, index ) =>
			record(
				'minimum_length',
				'=false',
				`Failure ${ index + 1 }`,
				[],
				`rule-${ index + 1 }`
			)
		);

		expect(
			evaluateFieldValidation(
				records,
				validationValue( 'value', 'value', true, 'text' )
			).messages
		).toEqual( [ 'This validation rule is invalid.' ] );
	} );

	test.each( [
		[
			'missing field',
			{
				id: 'missing',
				type: 'custom_formula',
				message: 'Invalid',
				dependencies: [ 'hostile' ],
			},
		],
		[
			'extra field',
			{
				...record(
					'custom_formula',
					'=false',
					'Invalid',
					[ 'hostile' ]
				),
				extra: true,
			},
		],
		[
			'invalid type',
			{
				...record(
					'custom_formula',
					'=false',
					'Invalid',
					[ 'hostile' ]
				),
				type: [],
			},
		],
		[
			'oversized ASCII dependency',
			record(
				'custom_formula',
				'=false',
				'Invalid',
				[ 'x'.repeat( 2046 ) ]
			),
		],
		[
			'oversized encoded dependency',
			record(
				'custom_formula',
				'=false',
				'Invalid',
				[ '💣'.repeat( 600 ) ]
			),
		],
	] )( 'rejects a compiled record with %s before use', ( _name, invalid ) => {
		expect( normalizeCompiledValidationRules( [ invalid ] ) ).toBeNull();
	} );

	test.each( [
		[ 'minimum_length', '=length(%value%) >= 4', 'éx', 'éx' ],
		[ 'maximum_length', '=length(%value%) <= 1', 'éx', 'éx' ],
		[
			'minimum_value',
			'=%value% >= "999999999999999"',
			'999999999999998',
			{ type: 'numeric', value: '999999999999998' },
		],
	] )( 'evaluates compiled %s predicates', ( type, predicate, raw, normalized ) => {
		expect(
			evaluateFieldValidation(
				[ record( type, predicate, 'Failure' ) ],
				validationValue( raw, normalized, true, 'text' )
			).messages
		).toEqual( [ 'Failure' ] );
	} );

	test( 'compares canonical arrays and strict Boolean custom results', () => {
		const equals = record(
			'equals_field',
			'=equals(%value%, %pwdep_6f74686572%, false)',
			'Equals',
			[ 'other' ]
		);
		expect(
			evaluateFieldValidation(
				[ equals ],
				validationValue( [ 'a', '0' ], [ 'a', '0' ], true, 'multiple-checkboxes' ),
				{ other: [ 'a', '0' ] }
			).messages
		).toEqual( [] );
		expect(
			evaluateFieldValidation(
				[ record( 'custom_formula', '=%value%', 'Boolean only' ) ],
				validationValue( 'yes', 'yes', true, 'text' )
			).messages
		).toEqual( [ 'Boolean only' ] );
	} );

	test( 'evaluates inclusive dates and overnight times', () => {
		const date = record(
			'minimum_date',
			'=isDate("2024-02-29") && compareDates(%value%, "2024-02-29") >= 0',
			'Date'
		);
		const overnight = record(
			'minimum_time',
			'=isTime("22:00") && isTime("02:00") && ((compareTimes("22:00", "02:00") <= 0 && compareTimes(%value%, "22:00") >= 0 && compareTimes(%value%, "02:00") <= 0) || (compareTimes("22:00", "02:00") > 0 && (compareTimes(%value%, "22:00") >= 0 || compareTimes(%value%, "02:00") <= 0)))',
			'Time'
		);
		expect( evaluateFieldValidation( [ date ], validationValue( '2024-02-29', '2024-02-29', true, 'date' ) ).messages ).toEqual( [] );
		expect( evaluateFieldValidation( [ overnight ], validationValue( '23:30', '23:30', true, 'time' ) ).messages ).toEqual( [] );
		expect( evaluateFieldValidation( [ overnight ], validationValue( '12:00', '12:00', true, 'time' ) ).messages ).toEqual( [ 'Time' ] );
	} );

	test( 'normal time pairs assign below-minimum and above-maximum messages', () => {
		const records = [
			record( 'minimum_time', '=isTime("09:00") && isTime("17:00") && compareTimes("09:00", "17:00") <= 0 && compareTimes(%value%, "09:00") >= 0', 'Min' ),
			record( 'maximum_time', '=isTime("09:00") && isTime("17:00") && compareTimes("09:00", "17:00") <= 0 && compareTimes(%value%, "17:00") <= 0', 'Max' ),
		];
		expect( evaluateFieldValidation( records, validationValue( '08:59', '08:59', true, 'time' ) ).messages ).toEqual( [ 'Min' ] );
		expect( evaluateFieldValidation( records, validationValue( '17:01', '17:01', true, 'time' ) ).messages ).toEqual( [ 'Max' ] );
	} );

	test( 'uses the validation temporal profile and injected clock', () => {
		const records = [ record( 'custom_formula', '=today() == "2026-03-29" && now() == "03:30"', 'Clock' ) ];
		const context = { timezone: 'Europe/Zurich', serverTimestamp: '2026-03-29T01:30:00Z' };
		expect( evaluateFieldValidation( records, validationValue( 'x', 'x', true, 'text' ), {}, context ).messages ).toEqual( [] );
	} );
} );
