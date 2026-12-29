/**
 * Shared JS/PHP fixture parity runner.
 *
 * Covers the 4 cross-runtime fixtures under tests/fixtures/:
 * - formulas.json
 * - compiled-validation.json
 * - calculated-validation-dependencies.json
 * - structured-text.json
 *
 * @package
 */

import formulaFixtures from '../fixtures/formulas.json';
import validationFixture from '../fixtures/compiled-validation.json';
import dependencyFixture from '../fixtures/calculated-validation-dependencies.json';
import structuredTextFixture from '../fixtures/structured-text.json';
import {
	evaluateFormula,
	resolveTemplate,
} from '../../src/js/formulas/formula-engine';
import { createFormulaVariables } from '../../src/js/formulas/formula-variables';
import {
	evaluateFieldValidation,
	validationValue,
} from '../../src/js/validation/field-validation';
import {
	formatStructuredValue,
	normalizeStructuredValue,
	structuredValueEvidence,
} from '../../src/js/frontend/structured-text';
import { bindForm } from '../../src/js/frontend/index';
import { buildForm, dispatchInput } from './helpers/frontend-dom';

const materializeSource = ( fixture ) => {
	if ( fixture.sourceRepeat ) {
		return `${
			fixture.sourcePrefix || ''
		}${ fixture.sourceRepeat.value.repeat( fixture.sourceRepeat.count ) }`;
	}
	if ( fixture.sourceWrap ) {
		const { prefix, suffix, count, value } = fixture.sourceWrap;
		return `${ prefix.repeat( count ) }${ value }${ suffix.repeat(
			count
		) }`;
	}
	if ( fixture.argumentCall ) {
		const { name, count, value } = fixture.argumentCall;
		return `${ name }(${ Array( count ).fill( value ).join( ',' ) })`;
	}
	return fixture.source;
};

const materializeVariables = ( fixture ) =>
	fixture.variablesRepeat
		? {
				[ fixture.variablesRepeat.key ]:
					fixture.variablesRepeat.value.repeat(
						fixture.variablesRepeat.count
					),
		  }
		: fixture.variables || {};

const structuredControl = ( type, value = '', field = {} ) => {
	const input = document.createElement( 'input' );
	input.type = 'text';
	input.value = value;
	input.dataset.pwformsType = type;
	const map = {
		formatPattern: 'pwformsFormatPattern',
		decimalPlaces: 'pwformsDecimalPlaces',
		decimalSeparator: 'pwformsDecimalSeparator',
		groupingSeparator: 'pwformsGroupingSeparator',
		currencySymbol: 'pwformsCurrencySymbol',
	};
	for ( const [ prop, dataKey ] of Object.entries( map ) ) {
		if ( field[ prop ] !== undefined ) {
			input.dataset[ dataKey ] = String( field[ prop ] );
		}
	}
	return input;
};

describe( 'shared formulas.json parity', () => {
	test.each( [ ...formulaFixtures.expressions, ...formulaFixtures.formatting ] )(
		'expression: $name',
		( fixture ) => {
			expect(
				evaluateFormula(
					materializeSource( fixture ),
					materializeVariables( fixture ),
					fixture.context || {}
				)
			).toEqual( fixture.expected );
		}
	);

	test.each( formulaFixtures.validationExpressions )(
		'validation expression: $name',
		( fixture ) => {
			expect(
				evaluateFormula(
					materializeSource( fixture ),
					materializeVariables( fixture ),
					fixture.context || {},
					{ temporal: true }
				)
			).toEqual( fixture.expected );
		}
	);

	test.each( formulaFixtures.templates )( 'template: $name', ( fixture ) => {
		expect(
			resolveTemplate(
				fixture.source,
				fixture.variables || {},
				fixture.options || {}
			)
		).toEqual( fixture.expected );
	} );

	test.each( formulaFixtures.limitCases )( 'limit: $name', ( fixture ) => {
		const source = materializeSource( fixture );
		const variables = materializeVariables( fixture );
		const result =
			fixture.kind === 'template'
				? resolveTemplate( source, variables )
				: evaluateFormula( source, variables );
		expect( result.error ).toBe( fixture.error );
	} );

	test.each( formulaFixtures.dependencies.cases )(
		'dependency lookup: $name',
		( { identifier, beforeIndex, expected } ) => {
			const scoped = createFormulaVariables(
				formulaFixtures.dependencies.descriptors,
				formulaFixtures.dependencies.values,
				beforeIndex
			);
			expect( scoped.resolve( identifier ) ).toEqual( expected );
		}
	);

	test( 'canonicalizes dependency keys once in source order', () => {
		const { identifiers, beforeIndex, expected } =
			formulaFixtures.dependencies.canonical;
		const scoped = createFormulaVariables(
			formulaFixtures.dependencies.descriptors,
			formulaFixtures.dependencies.values,
			beforeIndex
		);
		expect( scoped.canonicalizeDependencies( identifiers ) ).toEqual(
			expected
		);
	} );

	test.each( formulaFixtures.dependencies.evaluationCases )(
		'dependency evaluation: $name',
		( { source, beforeIndex, expected } ) => {
			const scoped = createFormulaVariables(
				formulaFixtures.dependencies.descriptors,
				formulaFixtures.dependencies.values,
				beforeIndex
			);
			expect( evaluateFormula( source, scoped ) ).toEqual( expected );
		}
	);
} );

describe( 'shared compiled-validation.json parity', () => {
	test.each( validationFixture.cases )( '$name', ( testCase ) => {
		const { raw, normalized, parseValid, type } = testCase.value;
		expect(
			evaluateFieldValidation(
				testCase.records,
				validationValue( raw, normalized, parseValid, type ),
				testCase.context
			).messages
		).toEqual( testCase.expected );
	} );
} );

describe( 'shared calculated-validation-dependencies.json parity', () => {
	test( 'revalidates activated rules through calculated descendants while dormant rules stay quiet', () => {
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
		const descriptors = dependencyFixture.fields.map( ( field, position ) => ( {
			type: 'textfield',
			inputType: 'text',
			page: 0,
			...field,
			position,
			compiledValidationRules: field.validation
				? [
						{
							id: `equals-${ field.key }`,
							type: 'equals_field',
							predicate: field.validation.predicate,
							message: field.validation.message,
							dependencies: [ field.validation.fieldKey ],
						},
				  ]
				: [],
		} ) );
		const inputs = descriptors
			.map(
				( f ) =>
					`<label class="pwforms-field">
						<input name="${ f.key }" value="${
						dependencyFixture.initialValues[ f.key ] || ''
					}" aria-invalid="false" />
						<div class="pwforms-field__error" data-pwforms-error-for="${ f.key }" hidden></div>
					</label>`
			)
			.join( '' );
		const form = buildForm(
			`<form class="pwforms-form" data-pwforms-form data-form-id="7" data-pwforms-instance="pwforms-7-1" novalidate>
				<div data-pwforms-status-message></div>
				<div class="pwforms-form__content">
					${ inputs }
					<div data-pwforms-validation-message role="alert"></div>
					<button type="submit">Send</button>
				</div>
				<script type="application/json" data-pwforms-schema>${ JSON.stringify(
					descriptors
				) }</script>
			</form>`
		);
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

		dispatchInput(
			form.querySelector( '[name="source"]' ),
			dependencyFixture.changedSource
		);

		expect( form.querySelector( '[name="derived"]' ).value ).toBe(
			dependencyFixture.changedSource
		);
		expect( form.querySelector( '[name="transitive"]' ).value ).toBe(
			dependencyFixture.changedSource
		);
		expect( form.querySelectorAll( '[aria-invalid="true"]' ) ).toHaveLength(
			0
		);
	} );
} );

describe( 'shared structured-text.json parity', () => {
	test.each( structuredTextFixture.canonical )(
		'canonical: $name',
		( { type, raw, field, expected } ) => {
			const input = structuredControl( type, raw, field );
			expect( normalizeStructuredValue( input ) ).toBe( expected );
			expect( structuredValueEvidence( input ).parseValid ).toBe( true );
		}
	);

	test.each( structuredTextFixture.invalid )(
		'invalid: $name',
		( { type, raw, field, sanitizedRaw } ) => {
			const input = structuredControl( type, raw, field );
			expect( structuredValueEvidence( input ).parseValid ).toBe( false );
			expect(
				sanitizedRaw === undefined ||
					normalizeStructuredValue( input ) === sanitizedRaw
			).toBe( true );
		}
	);

	test.each( structuredTextFixture.display )(
		'display: $name',
		( { type, canonical, field, expected } ) => {
			const input = structuredControl( type, '', field );
			expect( formatStructuredValue( input, canonical ) ).toBe(
				expected
			);
		}
	);
} );
