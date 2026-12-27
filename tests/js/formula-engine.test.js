/**
 * Shared JavaScript formula semantics.
 *
 * @package
 */

import fixtures from '../fixtures/formulas.json';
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

const materializeSource = ( fixture ) => {
	if ( fixture.sourceRepeat ) {
		return `${
			fixture.sourcePrefix || ''
		}${ fixture.sourceRepeat.value.repeat( fixture.sourceRepeat.count ) }`;
	}
	if ( fixture.sourceWrap ) {
		return `${ fixture.sourceWrap.prefix.repeat(
			fixture.sourceWrap.count
		) }${ fixture.sourceWrap.value }${ fixture.sourceWrap.suffix.repeat(
			fixture.sourceWrap.count
		) }`;
	}
	if ( fixture.argumentCall ) {
		return `${ fixture.argumentCall.name }(${ Array(
			fixture.argumentCall.count
		)
			.fill( fixture.argumentCall.value )
			.join( ',' ) })`;
	}
	return fixture.source;
};

const materializeVariables = ( fixture ) => {
	if ( fixture.variablesRepeat ) {
		return {
			[ fixture.variablesRepeat.key ]:
				fixture.variablesRepeat.value.repeat(
					fixture.variablesRepeat.count
				),
		};
	}
	return fixture.variables || {};
};

describe.each( [ ...fixtures.expressions, ...fixtures.formatting ] )(
	'$name',
	( fixture ) => {
		test( 'matches the shared expression contract', () => {
			expect(
				evaluateFormula(
					materializeSource( fixture ),
					materializeVariables( fixture ),
					fixture.context || {}
				)
			).toEqual( fixture.expected );
		} );
	}
);

describe.each( fixtures.validationExpressions )( '$name', ( fixture ) => {
	test( 'matches the shared validation expression contract', () => {
		expect(
			evaluateFormula(
				materializeSource( fixture ),
				materializeVariables( fixture ),
				fixture.context || {},
				{ temporal: true }
			)
		).toEqual( fixture.expected );
	} );
} );

describe.each( fixtures.templates )( '$name', ( fixture ) => {
	test( 'matches the shared template contract', () => {
		expect(
			resolveTemplate(
				fixture.source,
				fixture.variables || {},
				fixture.options || {}
			)
		).toEqual( fixture.expected );
	} );
} );

describe.each( fixtures.limitCases )( '$name', ( fixture ) => {
	test( 'enforces the shared limit', () => {
		const source = materializeSource( fixture );
		const variables = materializeVariables( fixture );
		const result =
			fixture.kind === 'template'
				? resolveTemplate( source, variables )
				: evaluateFormula( source, variables );
		expect( result.error ).toBe( fixture.error );
	} );
} );

describe( 'shared contract metadata', () => {
	test( 'pins every cross-runtime limit', () => {
		expect( fixtures.limits ).toEqual( {
			expressionLength: 4096,
			templateLength: 20000,
			tokens: 512,
			nestingDepth: 32,
			argumentsPerCall: 50,
			templateSegments: 100,
			outputLength: 100000,
			roundPrecisionMin: -12,
			roundPrecisionMax: 12,
		} );
	} );

	test( 'pins stable errors in validation order', () => {
		expect( fixtures.errorCodes ).toEqual( [
			'formula_invalid_source',
			'formula_source_too_long',
			'formula_too_many_tokens',
			'formula_nesting_too_deep',
			'formula_too_many_arguments',
			'formula_too_many_segments',
			'formula_syntax_error',
			'formula_unknown_function',
			'formula_invalid_arity',
			'formula_invalid_type',
			'formula_invalid_result_type',
			'formula_unknown_variable',
			'formula_self_reference',
			'formula_forward_reference',
			'formula_non_numeric',
			'formula_division_by_zero',
			'formula_non_finite',
			'formula_unsafe_integer',
			'formula_invalid_round_precision',
			'formula_output_too_long',
		] );
	} );
} );

describe( 'formula variable lookup', () => {
	const variables = createFormulaVariables(
		fixtures.dependencies.descriptors,
		fixtures.dependencies.values
	);

	test.each( fixtures.dependencies.cases )(
		'$name',
		( { identifier, beforeIndex, expected } ) => {
			const scoped = createFormulaVariables(
				fixtures.dependencies.descriptors,
				fixtures.dependencies.values,
				beforeIndex
			);
			expect( scoped.resolve( identifier ) ).toEqual( expected );
		}
	);

	test( 'returns canonical dependency keys once, in source order', () => {
		const canonical = fixtures.dependencies.canonical;
		const scoped = createFormulaVariables(
			fixtures.dependencies.descriptors,
			fixtures.dependencies.values,
			canonical.beforeIndex
		);
		expect(
			scoped.canonicalizeDependencies( canonical.identifiers )
		).toEqual( canonical.expected );
	} );

	test( 'evaluates through the resolver without exposing object properties', () => {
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

describe( 'parse and inspection APIs', () => {
	test( 'returns a closed abstract syntax tree', () => {
		const parsed = parseFormula( '1 + %quantity%' );
		expect( parsed.success ).toBe( true );
		expect( parsed.error ).toBeNull();
		expect( parsed.dependencies ).toEqual( [ 'quantity' ] );
		expect( parsed.ast ).toMatchObject( {
			type: 'binary',
			operator: '+',
			left: { type: 'literal', value: 1 },
			right: { type: 'variable', identifier: 'quantity' },
		} );
	} );

	test( 'inspects dependencies without evaluating values', () => {
		expect( inspectFormula( '%a% + if(false, %b%, %a%)' ) ).toEqual( {
			dependencies: [ 'a', 'b' ],
			error: null,
		} );
	} );

	test( 'reuses immutable parses by exact source and normalized capabilities', () => {
		const runtime = createFormulaRuntime();
		const source = 'today()';
		const plain = runtime.parseFormula( source );
		const temporal = runtime.parseFormula( source, {
			server_validation: false,
			temporal: true,
		} );

		expect( runtime.parseFormula( source ) ).toBe( plain );
		expect(
			runtime.parseFormula( source, {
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
	} );

	test( 'never caches evaluated values with a reused parse', () => {
		expect( evaluateFormula( '%value% + 1', { value: 1 } ).value ).toBe(
			2
		);
		expect( evaluateFormula( '%value% + 1', { value: 5 } ).value ).toBe(
			6
		);
	} );

	test( 'bounds the controller parse cache with deterministic eviction', () => {
		const runtime = createFormulaRuntime();
		const source = '1000000 + 1';
		const oldest = runtime.parseFormula( source );
		for ( let index = 0; index < 512; index += 1 ) {
			runtime.parseFormula( `2000000 + ${ index }` );
		}

		expect( runtime.parseFormula( source ) ).not.toBe( oldest );
	} );

	test( 'does not share parses across controller runtimes or replacements', () => {
		const firstController = createFormulaRuntime();
		const first = firstController.parseFormula( '1 + 2' );
		const siblingController = createFormulaRuntime();
		const sibling = siblingController.parseFormula( '1 + 2' );
		const replacementController = createFormulaRuntime();
		const replacement = replacementController.parseFormula( '1 + 2' );

		expect( firstController.parseFormula( '1 + 2' ) ).toBe( first );
		expect( sibling ).not.toBe( first );
		expect( replacement ).not.toBe( first );
	} );

	test.each( fixtures.dependencies.evaluationCases )(
		'$name',
		( { source, beforeIndex, expected } ) => {
			const scoped = createFormulaVariables(
				fixtures.dependencies.descriptors,
				fixtures.dependencies.values,
				beforeIndex
			);
			expect( evaluateFormula( source, scoped ) ).toEqual( expected );
		}
	);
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
	] )( '%s', ( name, source, variables, expected ) => {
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
		[
			'unknown dependency',
			'=%missing% == "yes"',
			'formula_unknown_variable',
		],
		[ 'control character', '=true\u0000', 'formula_invalid_source' ],
		[
			'full source over limit',
			`=${ '1'.repeat( 4096 ) }`,
			'formula_source_too_long',
		],
	] )( '%s', ( name, source, error ) => {
		expect(
			evaluateCondition( source, { choices: [ 'a' ] } )
		).toMatchObject( { success: false, error } );
	} );

	test( 'counts the leading marker inside the source limit', () => {
		const source = `=${ ' '.repeat( 4091 ) }1==1`;
		expect( Array.from( source ) ).toHaveLength( 4096 );
		expect( evaluateCondition( source ) ).toMatchObject( {
			success: true,
			value: true,
			type: 'boolean',
		} );
	} );

	test( 'preserves dependencies on evaluation errors', () => {
		expect( evaluateCondition( '=%missing% == "yes"' ) ).toMatchObject( {
			success: false,
			error: 'formula_unknown_variable',
			dependencies: [ 'missing' ],
		} );
	} );

	test( 'uses the same injected clock context', () => {
		expect(
			evaluateCondition(
				"=today() == '2026-01-16' && now() == '00:30'",
				{},
				{
					timezone: 'Europe/Zurich',
					serverTimestamp: '2026-01-15T23:30:00Z',
				},
				{ temporal: true }
			)
		).toMatchObject( { success: true, value: true, type: 'boolean' } );
	} );

	test( 'clock functions require the validation temporal capability', () => {
		const context = {
			timezone: 'UTC',
			serverTimestamp: '2026-01-15T23:30:00Z',
		};

		expect( inspectFormula( 'today()' ).error ).toBe(
			'formula_unknown_function'
		);
		expect( evaluateFormula( 'today()', {}, context ).error ).toBe(
			'formula_unknown_function'
		);
		expect(
			evaluateCondition( '=now() == "23:30"', {}, context ).error
		).toBe( 'formula_unknown_function' );
		expect(
			inspectFormula( 'today()', { temporal: true } ).error
		).toBeNull();
		expect(
			evaluateFormula( 'today()', {}, context, { temporal: true } )
		).toMatchObject( { success: true, value: '2026-01-15' } );
	} );
} );

describe( 'formula context clock', () => {
	const evaluateClock = ( clock, source = 'now()' ) =>
		evaluateFormula( source, {}, clock.current(), { temporal: true } );

	test( 'advances from the server baseline with a monotonic injected clock', () => {
		let elapsed = 1000;
		const clock = createFormulaContextClock(
			{ timezone: 'UTC', serverTimestamp: '2026-01-01T23:59:30Z' },
			() => elapsed
		);

		expect( evaluateClock( clock ).value ).toBe( '23:59' );
		elapsed = 31000;
		expect( evaluateClock( clock ).value ).toBe( '00:00' );
		expect( evaluateClock( clock, 'today()' ).value ).toBe( '2026-01-02' );
		elapsed = 20000;
		expect( evaluateClock( clock ).value ).toBe( '00:00' );
	} );

	test.each( [
		[ 'spring transition', '2026-03-29T00:59:30Z', '01:59', '03:00' ],
		[ 'fall transition', '2026-10-25T00:59:30Z', '02:59', '02:00' ],
	] )(
		'%s follows Europe/Zurich',
		( name, serverTimestamp, before, after ) => {
			let elapsed = 0;
			const clock = createFormulaContextClock(
				{ timezone: 'Europe/Zurich', serverTimestamp },
				() => elapsed
			);

			expect( evaluateClock( clock ).value ).toBe( before );
			elapsed = 30000;
			expect( evaluateClock( clock ).value ).toBe( after );
		}
	);
} );

describe( 'formula security boundaries', () => {
	test( 'rejects sparse arrays as invalid lists', () => {
		const choices = [];
		choices[ 1 ] = 'a';

		expect(
			evaluateFormula( "contains(%choices%, 'a')", { choices } )
		).toMatchObject( {
			success: false,
			error: 'formula_invalid_type',
		} );
	} );

	test( 'rejects arrays with named properties as invalid lists', () => {
		const choices = [ 'a' ];
		choices.named = 'b';

		expect(
			evaluateFormula( "contains(%choices%, 'a')", { choices } )
		).toMatchObject( {
			success: false,
			error: 'formula_invalid_type',
		} );
	} );

	test( 'rejects non-finite list members as an invalid list type', () => {
		expect(
			evaluateFormula( "contains(%choices%, 'a')", {
				choices: [ 'a', Infinity ],
			} )
		).toMatchObject( {
			success: false,
			error: 'formula_invalid_type',
		} );
	} );

	test.each( [
		'<script>alert(1)</script>',
		'</script><script>alert(1)</script>',
		'&lt;img src=x onerror=alert(1)&gt;',
		'" autofocus onfocus=alert(1) x="',
		"' onmouseover='alert(1)",
		'=HYPERLINK("https://attacker.invalid")',
		'+SUM(1,1)',
		'-2+3',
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
		for ( const identifier of [
			'__proto__',
			'prototype',
			'constructor',
			'window',
			'document',
			'globalThis',
		] ) {
			expect( evaluateFormula( `%${ identifier }%`, {} ).error ).toBe(
				'formula_unknown_variable'
			);
		}
	} );

	test.each( [
		[ 'NUL', "='safe\0unsafe'" ],
		[ 'C0 control', "='safe\u001funsafe'" ],
		[ 'C1 control', "='safe\u009funsafe'" ],
		[ 'unpaired high surrogate', "='safe\ud800unsafe'" ],
	] )(
		'rejects unsafe exact source without rewriting it: %s',
		( name, source ) => {
			expect( resolveTemplate( source ) ).toMatchObject( {
				success: false,
				error: 'formula_invalid_source',
			} );
		}
	);

	test( 'treats carriage returns and line feeds as whitespace, never code', () => {
		expect( evaluateFormula( '1\r\n+\r\n2' ) ).toMatchObject( {
			success: true,
			value: 3,
			type: 'number',
		} );
	} );

	test( 'enforces excessive source, nesting, arguments, and intermediate output', () => {
		expect( evaluateFormula( '1'.repeat( 4097 ) ).error ).toBe(
			'formula_source_too_long'
		);
		expect(
			evaluateFormula( `${ '('.repeat( 33 ) }1${ ')'.repeat( 33 ) }` )
				.error
		).toBe( 'formula_nesting_too_deep' );
		expect(
			evaluateFormula( `sum(${ Array( 51 ).fill( '1' ).join( ',' ) })` )
				.error
		).toBe( 'formula_too_many_arguments' );
		expect(
			evaluateFormula( '%large% + %large%', {
				large: 'x'.repeat( 60000 ),
			} ).error
		).toBe( 'formula_output_too_long' );
	} );
} );
