import {
	bindStructuredTextFields,
	formatStructuredValue,
	normalizeStructuredValue,
	structuredValueEvidence,
} from '../../src/js/frontend/structured-text';

jest.mock( '@wordpress/i18n', () => ( {
	__: ( text ) => text,
} ) );

const control = ( type, value = '', data = {} ) => {
	const input = document.createElement( 'input' );
	input.type = 'text';
	input.value = value;
	input.dataset.pwformsType = type;
	Object.entries( data ).forEach( ( [ key, item ] ) => {
		input.dataset[ key ] = String( item );
	} );
	return input;
};

describe( 'structured text values', () => {
	it( 'canonicalizes real Date and Time values and rejects semantic invalidity', () => {
		const date = control( 'date', '29.02.2024', {
			pwformsFormatPattern: 'DD.MM.YYYY',
		} );
		const time = control( 'time', '9:30 pm', {
			pwformsFormatPattern: 'HH:MM AM/PM',
		} );

		expect( normalizeStructuredValue( date ) ).toBe( '2024-02-29' );
		expect( formatStructuredValue( date, '2024-02-29' ) ).toBe(
			'29.02.2024'
		);
		expect( structuredValueEvidence( date ).parseValid ).toBe( true );
		expect( normalizeStructuredValue( time ) ).toBe( '21:30' );
		expect( formatStructuredValue( time, '00:00' ) ).toBe( '12:00 AM' );
		date.value = '29.02.1900';
		expect( structuredValueEvidence( date ).parseValid ).toBe( false );
		time.value = '13:00 PM';
		expect( structuredValueEvidence( time ).parseValid ).toBe( false );
	} );

	it.each( [
		[ 'number', '-00042', {}, '-42' ],
		[ 'number', '-0', {}, '0' ],
		[
			'date',
			'12/31/2026',
			{ pwformsFormatPattern: 'MM/DD/YYYY' },
			'2026-12-31',
		],
		[ 'time', '23.59', { pwformsFormatPattern: 'HH.MM' }, '23:59' ],
	] )( 'canonicalizes %s value %s', ( type, value, data, expected ) => {
		expect( normalizeStructuredValue( control( type, value, data ) ) ).toBe(
			expected
		);
	} );

	it.each( [
		[ '0930PM', '21:30' ],
		[ '9:30pm', '21:30' ],
		[ '09:30 PM', '21:30' ],
		[ '0930 PM', '21:30' ],
		[ '09:30\u00a0PM', '21:30' ],
		[ '0930\u00a0PM', '21:30' ],
		[ '09:30\u202fPM', '21:30' ],
		[ '0930\u202fPM', '21:30' ],
	] )( 'accepts compact 12-hour time %s', ( value, expected ) => {
		expect(
			normalizeStructuredValue(
				control( 'time', value, {
					pwformsFormatPattern: 'HH:MM AM/PM',
				} )
			)
		).toBe( expected );
	} );

	it.each( [
		[ 'number', '\u00a0-0007\u00a0', {}, '-7' ],
		[ 'date', '\u202f29.02.2024\u202f', { pwformsFormatPattern: 'DD.MM.YYYY' }, '2024-02-29' ],
		[ 'time', '\u30000930PM\u3000', { pwformsFormatPattern: 'HH:MM AM/PM' }, '21:30' ],
		[ 'decimal', '\u20031,5\u2003', { pwformsDecimalSeparator: ',', pwformsDecimalPlaces: 2 }, '1.5' ],
		[ 'currency', '\u00a0CHF 1\u202f234,50\u00a0', { pwformsDecimalSeparator: ',', pwformsGroupingSeparator: ' ', pwformsDecimalPlaces: 2, pwformsCurrencySymbol: 'CHF' }, '1234.5' ],
	] )( 'uses shared Unicode edge whitespace policy for %s', ( type, value, data, expected ) => {
		expect( normalizeStructuredValue( control( type, value, data ) ) ).toBe( expected );
	} );

	it.each( [ '+1', '1.0', '1e3', '1 000', '1\u00a0000', '１２', '1000000000000000' ] )(
		'rejects hostile Integer input %s',
		( value ) =>
				expect(
					structuredValueEvidence( control( 'number', value ) )
						.parseValid
				).toBe( false )
	);

	it( 'parses the exact sanitized tagged scalar evidence', () => {
		expect( normalizeStructuredValue( control( 'number', '<b>00042</b>' ) ) ).toBe( '42' );
	} );

	it.each( [
		[ 'named', '&nbsp;42', '&nbsp;42' ],
		[ 'decimal', '&#52;2', '&#52;2' ],
		[ 'hexadecimal', '&#x34;2', '&#x34;2' ],
		[ 'tagged named', '<b>&nbsp;42</b>', '&nbsp;42' ],
		[ 'tagged decimal', '<b>&#52;2</b>', '&#52;2' ],
		[ 'tagged hexadecimal', '<b>&#x34;2</b>', '&#x34;2' ],
	] )( 'preserves %s HTML entities as invalid evidence', ( label, value, expected ) => {
		const integer = control( 'number', value );
		expect( normalizeStructuredValue( integer ) ).toBe( expected );
		expect( structuredValueEvidence( integer ).parseValid ).toBe( false );
	} );

	it.each( [ '0930\u2003PM' ] )(
		'rejects unsupported internal 12-hour whitespace %s',
		( value ) =>
				expect(
					structuredValueEvidence(
						control( 'time', value, {
							pwformsFormatPattern: 'HH:MM AM/PM',
						} )
					).parseValid
				).toBe( false )
	);

	it.each( [ '1,000.01', '1 000,01', "1'000.01", '1’000.01' ] )(
		'normalizes common decimal input %s',
		( value ) => {
			const decimal = control( 'decimal', value, {
				pwformsDecimalPlaces: 2,
				pwformsDecimalSeparator: ',',
				pwformsGroupingSeparator: ' ',
			} );
			expect( normalizeStructuredValue( decimal ) ).toBe( '1000.01' );
			expect( formatStructuredValue( decimal ) ).toBe( '1 000,01' );
		}
	);

	it( 'pads Currency Amount display and strips only its configured symbol', () => {
		const currency = control( 'currency', 'CHF 1,000.50', {
			pwformsDecimalPlaces: 2,
			pwformsDecimalSeparator: '.',
			pwformsGroupingSeparator: "'",
			pwformsCurrencySymbol: 'CHF',
		} );
		expect( normalizeStructuredValue( currency ) ).toBe( '1000.5' );
		expect( formatStructuredValue( currency ) ).toBe( "1'000.50" );
		currency.value = 'EUR 10.00';
		expect( structuredValueEvidence( currency ).parseValid ).toBe( false );
		currency.value = 'CHF 10.00 CHF';
		expect( structuredValueEvidence( currency ).parseValid ).toBe( false );
	} );

	it.each( [
		[ '9999999999999999', 15 ],
		[ '1.230', 2 ],
		[ '0.0000000000000001', 15 ],
	] )( 'rejects precision overflow %s', ( value, places ) => {
		const decimal = control( 'decimal', value, {
			pwformsDecimalPlaces: places,
		} );
		expect( structuredValueEvidence( decimal ).parseValid ).toBe( false );
	} );

	it( 'shows the mask on focus, formats Date immediately, and restores the idle placeholder', () => {
		document.body.innerHTML =
			'<form><input type="text" name="date" placeholder="Date"></form>';
		const form = document.querySelector( 'form' );
		const date = form.querySelector( 'input' );
		date.dataset.pwformsType = 'date';
		date.dataset.pwformsFormatPattern = 'YYYY-MM-DD';
		date.dataset.pwformsMask = '____-__-__';

		bindStructuredTextFields( form );
		date.dispatchEvent( new Event( 'focus' ) );
		expect( date.placeholder ).toBe( '____-__-__' );
		date.value = '20260801';
		date.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect( date.value ).toBe( '2026-08-01' );
		date.value = '';
		date.dispatchEvent( new Event( 'blur' ) );
		expect( date.placeholder ).toBe( 'Date' );
	} );
} );
