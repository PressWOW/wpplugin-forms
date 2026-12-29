/**
 * JavaScript-specific formula engine runtime, caching, condition, clock, and security tests.
 * Shared JS/PHP expression, template, dependency, and limit cases live in fixtures-parity.test.js.
 *
 * @package
 */

import {
	createFormulaRuntime,
	createFormulaContextClock,
	evaluateCondition,
	evaluateFormula,
	inspectFormula,
	parseFormula,
	resolveTemplate,
} from '../../src/js/formulas/formula-engine';
import { createFormulaVariables } from '../../src/js/formulas/formula-variables';

describe( 'formula variable resolver boundaries', () => {
	test( 'resolves special keys as data without exposing object properties', () => {
		const variables = createFormulaVariables(
			[ { key: '__proto__', label: 'Special' } ],
			{ [ '__proto__' ]: 'safe' }
		);
		expect( evaluateFormula( 'toUpper(%__proto__%)', variables ) ).toEqual(
			{
				success: true,
				value: 'SAFE',
				type: 'string',
				error: null,
				dependencies: [ '__proto__' ],
			}
		);
	} );

	test( 'reuses descriptor indexes without retaining prior values or boundaries', () => {
		const descriptors = [
			{ key: 'source', label: 'Source value' },
			{ key: 'result', label: 'Result value' },
		];
		const first = createFormulaVariables(
			descriptors,
			{ source: 'first' },
			1
		);
		const second = createFormulaVariables(
			descriptors,
			{ source: 'second' },
			2
		);

		expect( first.resolve( 'Source value' ).value ).toBe( 'first' );
		expect( first.resolve( 'Result value' ).error ).toBe(
			'formula_self_reference'
		);
		expect( second.resolve( 'Source value' ).value ).toBe( 'second' );
		expect( second.resolve( 'Result value' ).value ).toBe( '' );
	} );
} );

describe( 'parse, inspection, and runtime cache isolation', () => {
	test( 'returns a closed AST and inspects dependencies without evaluating', () => {
		const parsed = parseFormula( '1 + %quantity%' );
		expect( parsed ).toMatchObject( {
			success: true,
			error: null,
			dependencies: [ 'quantity' ],
			ast: {
				type: 'binary',
				operator: '+',
				left: { type: 'literal', value: 1 },
				right: { type: 'variable', identifier: 'quantity' },
			},
		} );
		expect( inspectFormula( '%a% + if(false, %b%, %a%)' ) ).toEqual( {
			dependencies: [ 'a', 'b' ],
			error: null,
		} );
	} );

	test( 'caches immutable parses per runtime by exact source and normalized capabilities', () => {
		const runtime = createFormulaRuntime();
		const otherRuntime = createFormulaRuntime();
		const plain = runtime.parseFormula( 'today()' );
		const temporal = runtime.parseFormula( 'today()', {
			server_validation: false,
			temporal: true,
		} );

		expect( runtime.parseFormula( 'today()' ) ).toBe( plain );
		expect(
			runtime.parseFormula( 'today()', {
				temporal: true,
				server_validation: false,
			} )
		).toBe( temporal );
		expect( plain ).not.toBe( temporal );
		expect( plain.error ).toBe( 'formula_unknown_function' );
		expect( temporal.error ).toBeNull();
		expect( Object.isFrozen( temporal ) ).toBe( true );
		expect( Object.isFrozen( temporal.ast ) ).toBe( true );
		expect( Object.isFrozen( temporal.dependencies ) ).toBe( true );
		expect( otherRuntime.parseFormula( 'today()' ) ).not.toBe( plain );
	} );

	test( 'never caches evaluated values and evicts old parses past capacity', () => {
		expect( evaluateFormula( '%value% + 1', { value: 1 } ).value ).toBe(
			2
		);
		expect( evaluateFormula( '%value% + 1', { value: 5 } ).value ).toBe(
			6
		);

		const runtime = createFormulaRuntime();
		const oldest = runtime.parseFormula( '1000000 + 1' );
		for ( let i = 0; i < 512; i += 1 ) {
			runtime.parseFormula( `2000000 + ${ i }` );
		}
		expect( runtime.parseFormula( '1000000 + 1' ) ).not.toBe( oldest );
	} );
} );

describe( 'boolean condition contract', () => {
	test.each( [
		[ 'valid comparison', '=%status% == "yes"', { status: 'yes' }, true ],
		[
			'parentheses and logical operators',
			'=(%status% == "yes" || %count% > 2) && !(%blocked% == "yes")',
			{ status: 'no', count: 3, blocked: 'no' },
			true,
		],
	] )( '%s', ( _name, source, variables, expected ) => {
		expect( evaluateCondition( source, variables ) ).toEqual( {
			success: true,
			value: expected,
			type: 'boolean',
			error: null,
			dependencies: Object.keys( variables ),
		} );
	} );

	test.each( [
		[ 'missing marker', '%status% == "yes"', 'formula_syntax_error' ],
		[ 'empty source', '', 'formula_syntax_error' ],
		[ 'non-string source', null, 'formula_invalid_source' ],
		[ 'non-boolean scalar', '=1 + 2', 'formula_invalid_result_type' ],
		[ 'non-boolean list', '=%choices%', 'formula_invalid_result_type' ],
		[ 'unknown dependency', '=%missing% == "yes"', 'formula_unknown_variable' ],
		[ 'control character', '=true\u0000', 'formula_invalid_source' ],
		[ 'over 4096 with marker', `=${ '1'.repeat( 4096 ) }`, 'formula_source_too_long' ],
	] )( 'rejects %s', ( _name, source, error ) => {
		expect(
			evaluateCondition( source, { choices: [ 'a' ] } )
		).toMatchObject( { success: false, error } );
	} );

	test( 'counts leading marker in limit and preserves dependencies on error', () => {
		const source = `=${ ' '.repeat( 4091 ) }1==1`;
		expect( Array.from( source ) ).toHaveLength( 4096 );
		expect( evaluateCondition( source ) ).toMatchObject( {
			success: true,
			value: true,
			type: 'boolean',
		} );
		expect( evaluateCondition( '=%missing% == "yes"' ) ).toMatchObject( {
			success: false,
			error: 'formula_unknown_variable',
			dependencies: [ 'missing' ],
		} );
	} );

	test( 'gates clock functions behind the temporal capability', () => {
		const context = {
			timezone: 'Europe/Zurich',
			serverTimestamp: '2026-01-15T23:30:00Z',
		};
		expect( inspectFormula( 'today()' ).error ).toBe(
			'formula_unknown_function'
		);
		expect( evaluateFormula( 'today()', {}, context ).error ).toBe(
			'formula_unknown_function'
		);
		expect(
			evaluateCondition( '=now() == "00:30"', {}, context ).error
		).toBe( 'formula_unknown_function' );
		expect(
			inspectFormula( 'today()', { temporal: true } ).error
		).toBeNull();
		expect(
			evaluateCondition(
				"=today() == '2026-01-16' && now() == '00:30'",
				{},
				context,
				{ temporal: true }
			)
		).toMatchObject( { success: true, value: true, type: 'boolean' } );
	} );
} );

describe( 'formula context clock', () => {
	const evalClock = ( clock, source = 'now()' ) =>
		evaluateFormula( source, {}, clock.current(), { temporal: true } );

	test( 'advances monotonically from server baseline', () => {
		let elapsed = 1000;
		const clock = createFormulaContextClock(
			{ timezone: 'UTC', serverTimestamp: '2026-01-01T23:59:30Z' },
			() => elapsed
		);
		expect( evalClock( clock ).value ).toBe( '23:59' );
		elapsed = 31000;
		expect( evalClock( clock ).value ).toBe( '00:00' );
		expect( evalClock( clock, 'today()' ).value ).toBe( '2026-01-02' );
		elapsed = 20000;
		expect( evalClock( clock ).value ).toBe( '00:00' );
	} );

	test.each( [
		[ 'spring DST', '2026-03-29T00:59:30Z', '01:59', '03:00' ],
		[ 'fall DST', '2026-10-25T00:59:30Z', '02:59', '02:00' ],
	] )( '%s follows Europe/Zurich', ( _name, serverTimestamp, before, after ) => {
		let elapsed = 0;
		const clock = createFormulaContextClock(
			{ timezone: 'Europe/Zurich', serverTimestamp },
			() => elapsed
		);
		expect( evalClock( clock ).value ).toBe( before );
		elapsed = 30000;
		expect( evalClock( clock ).value ).toBe( after );
	} );
} );

describe( 'JavaScript-specific formula security boundaries', () => {
	test( 'rejects sparse, named-property, and non-finite arrays as invalid lists', () => {
		const sparse = [];
		sparse[ 1 ] = 'a';
		const named = [ 'a' ];
		named.extra = 'b';

		for ( const choices of [ sparse, named, [ 'a', Infinity ] ] ) {
			expect(
				evaluateFormula( "contains(%choices%, 'a')", { choices } )
			).toMatchObject( { success: false, error: 'formula_invalid_type' } );
		}
	} );

	test.each( [
		'<script>alert(1)</script>',
		'" autofocus onfocus=alert(1) x="',
		'=HYPERLINK("https://attacker.invalid")',
		'+SUM(1,1)',
		'@SUM(1,1)',
	] )( 'returns attacker-controlled text as inert data: %s', ( payload ) => {
		expect( evaluateFormula( '%payload%', { payload } ) ).toEqual( {
			success: true,
			value: payload,
			type: 'string',
			error: null,
			dependencies: [ 'payload' ],
		} );
	} );

	test( 'does not expose JavaScript prototype or global names', () => {
		for ( const id of [
			'__proto__',
			'prototype',
			'constructor',
			'window',
			'document',
			'globalThis',
		] ) {
			expect( evaluateFormula( `%${ id }%`, {} ).error ).toBe(
				'formula_unknown_variable'
			);
		}
	} );

	test.each( [
		[ 'NUL', "='safe\0unsafe'" ],
		[ 'C0 control', "='safe\u001funsafe'" ],
		[ 'C1 control', "='safe\u009funsafe'" ],
		[ 'unpaired surrogate', "='safe\ud800unsafe'" ],
	] )( 'rejects unsafe template source (%s)', ( _name, source ) => {
		expect( resolveTemplate( source ) ).toMatchObject( {
			success: false,
			error: 'formula_invalid_source',
		} );
	} );

	test( 'treats CRLF as whitespace', () => {
		expect( evaluateFormula( '1\r\n+\r\n2' ) ).toMatchObject( {
			success: true,
			value: 3,
			type: 'number',
		} );
	} );
} );
