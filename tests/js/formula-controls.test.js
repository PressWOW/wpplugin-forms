const React = require( 'react' );
const { act, changeValue, click, mount } = require( './helpers/render-react' );
const {
	FormulaTextControl,
} = require( '../../src/js/editor/formulas/FormulaTextControl' );
const {
	conditionFormulaDiagnostics,
	fieldChoicesBeforeIndex,
	fieldFormulaDiagnostics,
	formulaChoices,
	orderedFieldDescriptors,
	precedingFieldChoices,
} = require( '../../src/js/editor/formulas/field-formulas' );

const StatefulFormulaControl = ( { initial, onChange, ...props } ) => {
	const [ value, setValue ] = React.useState( initial );
	return React.createElement( FormulaTextControl, {
		...props,
		value,
		onChange: ( next ) => {
			onChange( next );
			setValue( next );
		},
	} );
};

const b = ( name, clientId, attributes = {}, innerBlocks = [] ) => ( {
	name,
	clientId,
	attributes,
	innerBlocks,
} );

describe( 'field formula helpers', () => {
	const blocks = [
		b( 'pwforms/page', 'page-1', {}, [
			b( 'pwforms/textfield', 'source', { label: 'Name' } ),
			b( 'pwforms/group', 'group', {}, [
				b( 'pwforms/textarea', 'current', { label: 'Total' } ),
			] ),
		] ),
		b( 'pwforms/page', 'page-2', {}, [
			b( 'pwforms/radio-buttons', 'later', { label: 'Choice' } ),
		] ),
	];
	const descriptors = orderedFieldDescriptors( blocks );

	it( 'uses nested document order and filters choices before the field', () => {
		expect( descriptors.map( ( f ) => f.clientId ) ).toEqual( [
			'source',
			'current',
			'later',
		] );
		expect( precedingFieldChoices( blocks, 'current' ) ).toEqual( [
			expect.objectContaining( {
				key: 'name',
				label: 'Name',
				placeholder: '%name%',
			} ),
		] );
		expect( precedingFieldChoices( blocks, 'missing' ) ).toEqual( [] );
		expect(
			fieldChoicesBeforeIndex( descriptors, 2 ).map( ( c ) => c.key )
		).toEqual( [ 'name', 'total' ] );
	} );

	it( 'displays labels while always inserting stable keys', () => {
		const choices = formulaChoices( [
			{ key: 'billing-email', label: 'Email' },
			{ key: 'contact-email', label: 'email' },
			{ key: 'email', label: 'Primary' },
			{ key: 'street', label: 'Straße' },
		] );
		expect( choices.map( ( c ) => [ c.label, c.placeholder ] ) ).toEqual( [
			[ 'Email', '%billing-email%' ],
			[ 'email', '%contact-email%' ],
			[ 'Primary', '%email%' ],
			[ 'Straße', '%street%' ],
		] );
	} );

	it( 'keeps Password out of ordinary formula choices unless explicitly scoped in', () => {
		const fields = [
			{ clientId: 'name', key: 'name', label: 'Name', inputType: 'text' },
			{
				clientId: 'password',
				key: 'password',
				label: 'Password',
				inputType: 'password',
			},
			{
				clientId: 'current',
				key: 'current',
				label: 'Current',
				inputType: 'text',
			},
		];
		expect( formulaChoices( fields ).map( ( c ) => c.key ) ).toEqual( [
			'name',
			'current',
		] );
		expect(
			formulaChoices( fields, [], { includePasswords: true } ).map(
				( c ) => c.key
			)
		).toEqual( [ 'name', 'password', 'current' ] );
		const unknownPassword = [
			{ code: 'formula_unknown_variable', identifier: 'Password' },
		];
		expect(
			conditionFormulaDiagnostics( '=isNotEmpty(%Password%)', fields, 2 )
		).toEqual( unknownPassword );
		expect(
			fieldFormulaDiagnostics( '=%Password%', fields, 'current' )
		).toEqual( unknownPassword );
	} );

	it.each( [
		[
			'=%Choice% + %Total% + %Missing%',
			[
				{ code: 'formula_forward_reference', identifier: 'Choice' },
				{ code: 'formula_self_reference', identifier: 'Total' },
				{ code: 'formula_unknown_variable', identifier: 'Missing' },
			],
		],
		[
			'Total: (=max(%Name%, %Choice%)) / %Unknown%',
			[
				{ code: 'formula_forward_reference', identifier: 'Choice' },
				{ code: 'formula_unknown_variable', identifier: 'Unknown' },
			],
		],
		[ '=(%Name%', [ { code: 'formula_syntax_error' } ] ],
		[ '%Name%'.repeat( 101 ), [ { code: 'formula_too_many_segments' } ] ],
		[ '=today()', [ { code: 'formula_unknown_function' } ] ],
	] )( 'reports field formula diagnostics for %s', ( source, expected ) => {
		expect(
			fieldFormulaDiagnostics( source, descriptors, 'current' )
		).toEqual( expected );
	} );

	it.each( [
		[
			'=%Choice% == "yes" || %Total% == "x" || %Missing% == "x"',
			[
				{ code: 'formula_forward_reference', identifier: 'Choice' },
				{ code: 'formula_self_reference', identifier: 'Total' },
				{ code: 'formula_unknown_variable', identifier: 'Missing' },
			],
		],
		[ '%Name% == "yes"', [ { code: 'formula_syntax_error' } ] ],
		[ '=1 + 2', [] ],
		[ `=${ '1'.repeat( 4096 ) }`, [ { code: 'formula_source_too_long' } ] ],
		[ '=true\u0000', [ { code: 'formula_invalid_source' } ] ],
		[ '=now() == "12:00"', [ { code: 'formula_unknown_function' } ] ],
	] )( 'reports condition diagnostics for %s', ( source, expected ) => {
		expect( conditionFormulaDiagnostics( source, descriptors, 1 ) ).toEqual(
			expected
		);
	} );
} );

describe( 'FormulaTextControl', () => {
	it( 'distinguishes choice sources, inserts at selection, and restores focus and caret', async () => {
		const onChange = jest.fn();
		const { container } = mount(
			React.createElement( StatefulFormulaControl, {
				label: 'From name',
				initial: 'Sent today',
				onChange,
				choices: [
					{
						key: 'Submission Date',
						label: 'Submission Date',
						source: 'details',
						placeholder: '%Submission Date%',
					},
					{
						key: 'name',
						label: 'Name',
						source: 'field',
						placeholder: '%Name%',
					},
					{
						key: 'Sentiment',
						label: 'Sentiment',
						source: 'action',
						actionLabel: 'Fixture AI',
						placeholder: '%Sentiment%',
					},
				],
			} )
		);

		const [ detailAction, fieldAction, outputAction ] = Array.from(
			container.querySelectorAll( '[data-dropdown-action]' )
		);
		expect( detailAction.textContent ).toContain( 'Submission Date' );
		expect( detailAction.textContent ).not.toBe( 'Submission Date' );
		expect( fieldAction.textContent ).toBe( 'Name' );
		expect( outputAction.textContent ).toContain( 'Sentiment' );
		expect( outputAction.textContent ).toContain( 'Fixture AI' );

		const input = container.querySelector( 'input' );
		act( () => {
			input.focus();
			input.setSelectionRange( 5, 10 );
		} );
		click( detailAction );
		expect( onChange ).toHaveBeenCalledWith( 'Sent %Submission Date%' );
		await act(
			() => new Promise( ( resolve ) => window.setTimeout( resolve, 0 ) )
		);
		expect( document.activeElement ).toBe( input );
		expect( input.selectionStart ).toBe( 22 );
	} );

	it( 'renders inert diagnostics and keeps syntax errors non-blocking', () => {
		const onChange = jest.fn();
		const { container } = mount(
			React.createElement( FormulaTextControl, {
				label: 'Default value',
				value: '=(%Missing%',
				onChange,
				allowFormulas: true,
				diagnostics: [ '<img src=x onerror=alert(1)>' ],
			} )
		);
		expect( container.querySelector( 'img' ) ).toBeNull();
		expect( container.querySelector( '[role="status"]' ).textContent ).toBe(
			'<img src=x onerror=alert(1)>'
		);
		changeValue( container.querySelector( 'input' ), '=(broken' );
		expect( onChange ).toHaveBeenCalledWith( '=(broken' );
	} );

	it( 'applies source safety and length limits by mode', () => {
		const [ formulaChange, plainChange, conditionChange ] = [
			jest.fn(),
			jest.fn(),
			jest.fn(),
		];
		const { container } = mount(
			React.createElement(
				React.Fragment,
				null,
				React.createElement( FormulaTextControl, {
					label: 'Formula',
					value: '',
					onChange: formulaChange,
					allowFormulas: true,
				} ),
				React.createElement( FormulaTextControl, {
					label: 'Plain',
					value: '',
					onChange: plainChange,
					allowFormulas: false,
				} ),
				React.createElement( FormulaTextControl, {
					label: 'Condition',
					value: '',
					onChange: conditionChange,
					mode: 'condition',
				} )
			)
		);

		const [ formulaInput, plainInput, conditionInput ] =
			container.querySelectorAll( 'input' );
		changeValue( formulaInput, 'bad\u0000source' );
		changeValue( plainInput, 'bad\u0000source' );
		expect( formulaChange ).not.toHaveBeenCalled();
		expect( plainChange ).toHaveBeenCalledWith( 'bad\u0000source' );

		changeValue( formulaInput, 'x'.repeat( 4097 ) );
		changeValue( conditionInput, `=${ '1'.repeat( 4096 ) }` );
		expect( formulaChange ).toHaveBeenCalledWith( 'x'.repeat( 4097 ) );
		expect( conditionChange ).not.toHaveBeenCalled();

		const helpTexts = Array.from( container.querySelectorAll( 'p' ) ).map(
			( p ) => p.textContent
		);
		expect( helpTexts ).toHaveLength( 2 );
		expect( helpTexts[ 0 ] ).not.toBe( helpTexts[ 1 ] );
	} );
} );
