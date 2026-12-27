/**
 * Shared editor formula-control tests.
 *
 * @package
 */

const React = require( 'react' );
const { act } = require( 'react' );
const { createRoot } = require( 'react-dom/client' );

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

jest.mock(
	'@wordpress/components',
	() => {
		const react = require( 'react' );
		const TextControl = react.forwardRef( ( props, ref ) =>
			react.createElement(
				'div',
				{ className: props.className },
				react.createElement( 'input', {
					ref,
					'aria-label': props.label,
					value: props.value,
					onChange: ( event ) => props.onChange( event.target.value ),
					onSelect: props.onSelect,
					onFocus: props.onFocus,
				} ),
				props.help ? react.createElement( 'p', null, props.help ) : null
			)
		);
		return {
			TextControl,
			DropdownMenu: ( props ) =>
				react.createElement(
					'div',
					null,
					react.createElement(
						'button',
						{
							type: 'button',
							'aria-label': props.label,
							disabled: props.toggleProps?.disabled,
						},
						props.label
					),
					...( props.controls || [] ).map( ( control ) =>
						react.createElement(
							'button',
							{
								type: 'button',
								key: control.title,
								'data-choice': control.title,
								onClick: control.onClick,
							},
							control.title
						)
					)
				),
		};
	},
	{ virtual: true }
);

jest.mock(
	'@wordpress/i18n',
	() => ( {
		__: ( text ) => text,
		sprintf: ( format, ...values ) =>
			format
				.replace( /%(\d+)\$[sd]/g, ( match, position ) =>
					String( values[ Number( position ) - 1 ] )
				)
				.replace( /%s/g, () => String( values.shift() ) ),
	} ),
	{ virtual: true }
);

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

const render = ( element ) => {
	const container = document.createElement( 'div' );
	document.body.appendChild( container );
	const root = createRoot( container );
	act( () => root.render( element ) );
	return {
		container,
		unmount: () => {
			act( () => root.unmount() );
			container.remove();
		},
	};
};

const changeInput = ( input, value ) => {
	Object.getOwnPropertyDescriptor(
		window.HTMLInputElement.prototype,
		'value'
	).set.call( input, value );
	input.dispatchEvent( new window.Event( 'input', { bubbles: true } ) );
};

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

const block = ( name, clientId, attributes = {}, innerBlocks = [] ) => ( {
	name,
	clientId,
	attributes,
	innerBlocks,
} );

describe( 'field formula helpers', () => {
	const blocks = [
		block( 'pwforms/page', 'page-1', {}, [
			block( 'pwforms/textfield', 'source', { label: 'Name' } ),
			block( 'pwforms/group', 'group', {}, [
				block( 'pwforms/textarea', 'current', { label: 'Total' } ),
			] ),
		] ),
		block( 'pwforms/page', 'page-2', {}, [
			block( 'pwforms/radio-buttons', 'later', { label: 'Choice' } ),
		] ),
	];

	it( 'uses full nested document order and filters choices before the field', () => {
		const descriptors = orderedFieldDescriptors( blocks );
		expect( descriptors.map( ( field ) => field.clientId ) ).toEqual( [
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
			fieldChoicesBeforeIndex( descriptors, 2 ).map(
				( choice ) => choice.key
			)
		).toEqual( [ 'name', 'total' ] );
	} );

	it( 'displays labels while always inserting stable keys', () => {
		const choices = formulaChoices( [
			{ key: 'billing-email', label: 'Email' },
			{ key: 'contact-email', label: 'email' },
			{ key: 'email', label: 'Primary' },
			{ key: 'street', label: 'Straße' },
		] );
		expect( choices.map( ( choice ) => choice.label ) ).toEqual( [
			'Email',
			'email',
			'Primary',
			'Straße',
		] );
		expect( choices.map( ( choice ) => choice.placeholder ) ).toEqual( [
			'%billing-email%',
			'%contact-email%',
			'%email%',
			'%street%',
		] );
	} );

	it( 'keeps Password out of ordinary formula choices unless explicitly scoped in', () => {
		const descriptors = [
			{
				clientId: 'name',
				key: 'name',
				label: 'Name',
				inputType: 'text',
			},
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

		expect(
			formulaChoices( descriptors ).map( ( choice ) => choice.key )
		).toEqual( [ 'name', 'current' ] );
		expect(
			formulaChoices( descriptors, [], { includePasswords: true } ).map(
				( choice ) => choice.key
			)
		).toEqual( [ 'name', 'password', 'current' ] );
		expect(
			conditionFormulaDiagnostics(
				'=isNotEmpty(%Password%)',
				descriptors,
				2
			)
		).toEqual( [
			{ code: 'formula_unknown_variable', identifier: 'Password' },
		] );
		expect(
			fieldFormulaDiagnostics( '=%Password%', descriptors, 'current' )
		).toEqual( [
			{ code: 'formula_unknown_variable', identifier: 'Password' },
		] );
	} );

	it( 'reports syntax and reference diagnostics without changing source', () => {
		const descriptors = orderedFieldDescriptors( blocks );
		expect(
			fieldFormulaDiagnostics(
				'=%Choice% + %Total% + %Missing%',
				descriptors,
				'current'
			)
		).toEqual( [
			{ code: 'formula_forward_reference', identifier: 'Choice' },
			{ code: 'formula_self_reference', identifier: 'Total' },
			{ code: 'formula_unknown_variable', identifier: 'Missing' },
		] );
		expect(
			fieldFormulaDiagnostics(
				'Total: (=max(%Name%, %Choice%)) / %Unknown%',
				descriptors,
				'current'
			)
		).toEqual( [
			{ code: 'formula_forward_reference', identifier: 'Choice' },
			{ code: 'formula_unknown_variable', identifier: 'Unknown' },
		] );
		expect(
			fieldFormulaDiagnostics( '=(%Name%', descriptors, 'current' )
		).toEqual( [ { code: 'formula_syntax_error' } ] );
		expect(
			fieldFormulaDiagnostics(
				Array.from( { length: 101 }, () => '%Name%' ).join( '' ),
				descriptors,
				'current'
			)
		).toEqual( [ { code: 'formula_too_many_segments' } ] );
	} );

	it( 'reports scoped condition syntax and reference diagnostics', () => {
		const descriptors = orderedFieldDescriptors( blocks );
		expect(
			conditionFormulaDiagnostics(
				'=%Choice% == "yes" || %Total% == "x" || %Missing% == "x"',
				descriptors,
				1
			)
		).toEqual( [
			{ code: 'formula_forward_reference', identifier: 'Choice' },
			{ code: 'formula_self_reference', identifier: 'Total' },
			{ code: 'formula_unknown_variable', identifier: 'Missing' },
		] );
		expect(
			conditionFormulaDiagnostics( '%Name% == "yes"', descriptors, 1 )
		).toEqual( [ { code: 'formula_syntax_error' } ] );
		expect(
			conditionFormulaDiagnostics( '=1 + 2', descriptors, 1 )
		).toEqual( [] );
		expect(
			conditionFormulaDiagnostics(
				`=${ '1'.repeat( 4096 ) }`,
				descriptors,
				1
			)
		).toEqual( [ { code: 'formula_source_too_long' } ] );
		expect(
			conditionFormulaDiagnostics( '=true\u0000', descriptors, 1 )
		).toEqual( [ { code: 'formula_invalid_source' } ] );
	} );

	it( 'rejects validation clock functions in legacy default and condition consumers', () => {
		const descriptors = orderedFieldDescriptors( blocks );

		expect(
			fieldFormulaDiagnostics( '=today()', descriptors, 'current' )
		).toEqual( [ { code: 'formula_unknown_function' } ] );
		expect(
			conditionFormulaDiagnostics( '=now() == "12:00"', descriptors, 1 )
		).toEqual( [ { code: 'formula_unknown_function' } ] );
	} );
} );

describe( 'FormulaTextControl', () => {
	it( 'labels submission details distinctly and inserts one at the current selection', async () => {
		const onChange = jest.fn();
		const { container, unmount } = render(
			React.createElement( StatefulFormulaControl, {
				label: 'From name',
				initial: 'Sent today',
				onChange,
				choices: [
					{
						key: 'Submission Date',
						value: 'Submission Date',
						label: 'Submission Date',
						source: 'details',
						placeholder: '%Submission Date%',
					},
					{
						key: 'name',
						value: 'name',
						label: 'Name',
						source: 'field',
						placeholder: '%Name%',
					},
					{
						key: 'Sentiment',
						value: 'Sentiment',
						label: 'Sentiment',
						source: 'action',
						actionLabel: 'Fixture AI',
						placeholder: '%Sentiment%',
					},
				],
			} )
		);
		expect(
			container.querySelector(
				'[data-choice="Submission Date (submission detail)"]'
			)
		).not.toBeNull();
		expect(
			container.querySelector( '[data-choice="Name"]' )
		).not.toBeNull();
		expect(
			container.querySelector(
				'[data-choice="Sentiment — from Fixture AI"]'
			)
		).not.toBeNull();

		const input = container.querySelector( 'input' );
		act( () => {
			input.focus();
			input.setSelectionRange( 5, 10 );
			container
				.querySelector(
					'[data-choice="Submission Date (submission detail)"]'
				)
				.click();
		} );
		expect( onChange ).toHaveBeenCalledWith( 'Sent %Submission Date%' );
		await act(
			() => new Promise( ( resolve ) => window.setTimeout( resolve, 0 ) )
		);
		expect( document.activeElement ).toBe( input );
		unmount();
	} );

	it( 'inserts at the current selection and restores focus', async () => {
		const onChange = jest.fn();
		const { container, unmount } = render(
			React.createElement( StatefulFormulaControl, {
				label: 'Default value',
				initial: 'Hello world',
				onChange,
				choices: [
					{
						key: 'name',
						label: 'Name',
						placeholder: '%Name%',
					},
				],
			} )
		);
		const input = container.querySelector( 'input' );
		act( () => {
			input.focus();
			input.setSelectionRange( 6, 11 );
			container.querySelector( '[data-choice="Name"]' ).click();
		} );
		expect( onChange ).toHaveBeenCalledWith( 'Hello %Name%' );
		await act(
			() => new Promise( ( resolve ) => window.setTimeout( resolve, 0 ) )
		);
		expect( document.activeElement ).toBe( input );
		expect( input.selectionStart ).toBe( 12 );
		unmount();
	} );

	it( 'renders inert diagnostics and keeps syntax errors non-blocking', () => {
		const onChange = jest.fn();
		const { container, unmount } = render(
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
		act( () => {
			changeInput( container.querySelector( 'input' ), '=(broken' );
		} );
		expect( onChange ).toHaveBeenCalledWith( '=(broken' );
		unmount();
	} );

	it( 'applies source safety only when formulas are explicitly enabled', () => {
		const formulaChange = jest.fn();
		const plainChange = jest.fn();
		const { container, unmount } = render(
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
					label: 'Placeholder only',
					value: '',
					onChange: plainChange,
					allowFormulas: false,
				} )
			)
		);
		const [ formulaInput, plainInput ] =
			container.querySelectorAll( 'input' );
		act( () => {
			changeInput( formulaInput, 'bad\u0000source' );
			changeInput( plainInput, 'bad\u0000source' );
		} );
		expect( formulaChange ).not.toHaveBeenCalled();
		expect( plainChange ).toHaveBeenCalledWith( 'bad\u0000source' );
		expect( container.textContent ).toContain( 'formula segments' );
		unmount();
	} );

	it( 'keeps template mode unchanged and gives condition mode its own limit and help', () => {
		const templateChange = jest.fn();
		const conditionChange = jest.fn();
		const { container, unmount } = render(
			React.createElement(
				React.Fragment,
				null,
				React.createElement( FormulaTextControl, {
					label: 'Template',
					value: '',
					onChange: templateChange,
					allowFormulas: true,
				} ),
				React.createElement( FormulaTextControl, {
					label: 'Condition',
					value: '',
					onChange: conditionChange,
					mode: 'condition',
				} )
			)
		);
		const [ templateInput, conditionInput ] =
			container.querySelectorAll( 'input' );
		act( () => {
			changeInput( templateInput, 'x'.repeat( 4097 ) );
			changeInput( conditionInput, `=${ '1'.repeat( 4096 ) }` );
		} );
		expect( templateChange ).toHaveBeenCalledWith( 'x'.repeat( 4097 ) );
		expect( conditionChange ).not.toHaveBeenCalled();
		expect( container.textContent ).toContain( '=%Field% == "yes"' );
		expect( container.textContent ).toContain( '&&' );
		expect( container.textContent ).toContain( '||' );
		expect( container.textContent ).toContain( '!' );
		expect( container.textContent ).toContain( 'parentheses' );
		unmount();
	} );
} );
