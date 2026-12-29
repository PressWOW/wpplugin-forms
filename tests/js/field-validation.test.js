/**
 * JavaScript-specific compiled field validation tests.
 * Shared JS/PHP compiled snapshot cases live in fixtures-parity.test.js.
 *
 * @package
 */

import {
	evaluateFieldValidation,
	normalizeCompiledValidationRules,
	validationDependencyAlias,
	validationValue,
} from '../../src/js/validation/field-validation';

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
	] )( 'evaluates WordPress username syntax for %s', ( value, expected ) => {
		expect(
			evaluateFieldValidation(
				[ record( 'wordpress_username_format', '=isWordPressUsername(%value%)', 'Syntax' ) ],
				validationValue( value, value, true, 'text' )
			).messages
		).toEqual( expected );
	} );

	test( 'defers only canonical server-only availability records and fails closed on forged ones', () => {
		const username = serverOnlyRecord( 'wordpress_username_available', '=isWordPressUsernameAvailable(%value%)', 'Username taken' );
		const email = serverOnlyRecord( 'wordpress_email_available', '=isWordPressEmailAvailable(%value%)', 'Email taken' );
		const value = validationValue( 'taken', 'taken', true, 'text' );

		expect( evaluateFieldValidation( [ username, email ], value ) ).toEqual( { valid: true, messages: [] } );
		expect( normalizeCompiledValidationRules( [ { ...username, predicate: '=true' } ] ) ).toBeNull();
		expect( normalizeCompiledValidationRules( [ { ...username, type: 'custom_formula' } ] ) ).toBeNull();
		expect( normalizeCompiledValidationRules( [ { ...username, dependencies: [ 'forged' ] } ] ) ).toBeNull();

		const { serverOnly: _omitted, ...markerless } = username;
		expect( normalizeCompiledValidationRules( [ { ...markerless, predicate: '=true' } ] ) ).toBeNull();

		const forged = evaluateFieldValidation( [ markerless ], value );
		expect( forged.valid ).toBe( false );
		expect( forged.messages ).not.toContain( 'Username taken' );
	} );

	test( 'empty and parse-invalid values route to required/format owners and fail closed without format owner', () => {
		const records = [
			record( 'minimum_length', '=false', 'Length' ),
			record( 'required', '=!%empty%', 'Required' ),
			record( 'email_format', '=%parseValid% && isEmail(%value%)', 'Format' ),
			record( 'custom_formula', '=("unterminated)', 'Broken' ),
		];
		expect( evaluateFieldValidation( records, validationValue( '', '', true, 'email' ) ).messages ).toEqual( [ 'Required' ] );
		expect( evaluateFieldValidation( records, validationValue( 'bad', '', false, 'email' ) ).messages ).toEqual( [ 'Format' ] );
		const missingOwner = evaluateFieldValidation(
			[ record( 'minimum_length', '=false', 'Length' ) ],
			validationValue( 'bad', '', false, 'email' )
		);
		expect( missingOwner.valid ).toBe( false );
		expect( missingOwner.messages ).not.toContain( 'Length' );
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
	] )( 'stops after a failed parse-valid %s predicate', ( formatType, val, inputType, message ) => {
		const records = [
			record( formatType, '=false', message ),
			record( 'minimum_length', '=false', 'Length' ),
			record( 'custom_formula', '=false', 'Custom', [], 'custom' ),
		];
		expect(
			evaluateFieldValidation( records, validationValue( val, val, true, inputType ) ).messages
		).toEqual( [ message ] );
	} );

	test( 'keeps ordered duplicate later failures when format passes', () => {
		const records = [
			record( 'email_format', '=true', 'Email' ),
			record( 'minimum_length', '=false', 'Later' ),
			record( 'custom_formula', '=false', 'Later', [], 'custom' ),
		];
		expect(
			evaluateFieldValidation( records, validationValue( 'ada@example.com', 'ada@example.com', true, 'text' ) ).messages
		).toEqual( [ 'Later', 'Later' ] );
	} );

	test.each( [ 'value', 'empty', 'parseValid', 'été', '日本', '%c3%a9t%c3%a9', '%e6%97%a5%e6%9c%ac' ] )(
		'aliases stable dependency key %s',
		( key ) => {
			const aliased = record(
				'equals_field',
				`=equals(%value%, %${ validationDependencyAlias( key ) }%, false)`,
				'Mismatch',
				[ key ]
			);
			expect(
				evaluateFieldValidation( [ aliased ], validationValue( 'same', 'same', true, 'text' ), { [ key ]: 'same' } ).messages
			).toEqual( [] );
		}
	);

	test( 'checks declared dependencies and enforces strict Boolean custom results', () => {
		const undeclared = evaluateFieldValidation(
			[ record( 'custom_formula', '=%other% == "secret"', 'Authored' ) ],
			validationValue( 'secret', 'secret', true, 'text' ),
			{ other: 'secret' }
		);
		expect( undeclared.valid ).toBe( false );
		expect( undeclared.messages ).not.toContain( 'Authored' );

		expect(
			evaluateFieldValidation(
				[ record( 'custom_formula', '=%pwdep_6f74686572% == "yes"', 'Custom', [ 'other' ] ) ],
				validationValue( 'x', 'x', true, 'text' ),
				{ other: 'yes' }
			).valid
		).toBe( true );

		expect(
			evaluateFieldValidation(
				[ record( 'custom_formula', '=%value%', 'Boolean only' ) ],
				validationValue( 'yes', 'yes', true, 'text' )
			).messages
		).toEqual( [ 'Boolean only' ] );
	} );

	test.each( [
		[ 'object container', {} ],
		[ 'string container', 'invalid' ],
		[ 'over 20 rules', Array.from( { length: 21 }, ( _v, i ) => record( 'minimum_length', '=false', `F${ i }`, [], `r-${ i }` ) ) ],
		[ 'missing type', [ { id: 'x' } ] ],
		[ 'non-string type', [ { ...record( 'custom_formula', '=false', 'Invalid', [ 'h' ] ), type: [] } ] ],
		[ 'missing predicate', [ { id: 'x', type: 'minimum_length', message: 'Invalid', dependencies: [] } ] ],
		[ 'extra field', [ { ...record( 'custom_formula', '=false', 'Invalid', [ 'h' ] ), extra: true } ] ],
		[ 'oversized ASCII dependency', [ record( 'custom_formula', '=false', 'Invalid', [ 'x'.repeat( 2046 ) ] ) ] ],
		[ 'oversized encoded dependency', [ record( 'custom_formula', '=false', 'Invalid', [ '💣'.repeat( 600 ) ] ) ] ],
	] )( 'fails closed on malformed compiled rules: %s', ( _name, invalid ) => {
		expect( normalizeCompiledValidationRules( invalid ) ).toBeNull();
		expect( evaluateFieldValidation( invalid, validationValue( '', '', true, 'text' ) ).valid ).toBe( false );
	} );

	test( 'uses the validation temporal profile and injected clock', () => {
		const records = [ record( 'custom_formula', '=today() == "2026-03-29" && now() == "03:30"', 'Clock' ) ];
		const context = { timezone: 'Europe/Zurich', serverTimestamp: '2026-03-29T01:30:00Z' };
		expect( evaluateFieldValidation( records, validationValue( 'x', 'x', true, 'text' ), {}, context ).valid ).toBe( true );
	} );
} );
