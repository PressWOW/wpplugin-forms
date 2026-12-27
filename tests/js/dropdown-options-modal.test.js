import { speak as mockSpeak } from '@wordpress/a11y';

const React = require( 'react' );

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ), {
	virtual: true,
} );

jest.mock(
	'@wordpress/icons',
	() => ( {
		chevronDown: 'chevron-down',
		chevronUp: 'chevron-up',
		trash: 'trash',
	} ),
	{ virtual: true }
);

jest.mock(
	'@wordpress/compose',
	() => ( {
		useInstanceId: () => 'pwforms-dropdown-default-0',
	} ),
	{ virtual: true }
);

jest.mock(
	'@wordpress/components',
	() => {
		const react = require( 'react' );
		const Container = ( marker ) => ( props ) =>
			react.createElement(
				'div',
				{
					className: props.className,
					'data-marker': marker,
				},
				props.children
			);
		const Button = react.forwardRef( ( props, ref ) =>
			react.createElement(
				'button',
				{
					ref,
					type: 'button',
					className: props.className,
					disabled: props.disabled,
					onClick: props.onClick,
					'aria-label': props.label,
					'aria-haspopup': props[ 'aria-haspopup' ],
					'data-next40': props.__next40pxDefaultSize
						? 'true'
						: undefined,
					'data-variant': props.variant,
				},
				props.children || props.label
			)
		);
		const TextControl = ( props ) =>
			react.createElement(
				'label',
				{
					className: props.className,
					'data-hide-label': props.hideLabelFromVision
						? 'true'
						: undefined,
					'data-marker': 'TextControl',
				},
				props.label,
				react.createElement( 'input', {
					id: props.id,
					value: props.value,
					onChange: ( event ) => props.onChange( event.target.value ),
					'aria-invalid': props[ 'aria-invalid' ],
					'aria-describedby': props.help
						? `${ props.id }-help`
						: undefined,
				} ),
				props.help &&
					react.createElement(
						'span',
						{ id: `${ props.id }-help` },
						props.help
					)
			);
		return {
			Button,
			Card: Container( 'Card' ),
			CardBody: Container( 'CardBody' ),
			CardFooter: Container( 'CardFooter' ),
			Modal: ( props ) =>
				react.createElement(
					'div',
					{
						role: 'dialog',
						className: props.className,
						'aria-label': props.title,
					},
					react.createElement(
						'button',
						{
							type: 'button',
							'data-modal-close': 'true',
							onClick: props.onRequestClose,
						},
						'Close'
					),
					props.children
				),
			Notice: ( props ) =>
				react.createElement(
					'div',
					{ role: 'alert', 'data-status': props.status },
					props.children
				),
			TextControl,
		};
	},
	{ virtual: true }
);

import {
	addDropdownOption,
	cloneDropdownOptions,
	commitDropdownDraft,
	getDropdownDefaultKey,
	getDropdownOptionControlId,
	moveDropdownOption,
	normalizeDropdownOptionValue,
	removeDropdownOption,
	validateDropdownOptions,
	DropdownOptionsModal,
} from '../../src/js/editor/fields/DropdownOptionsModal';

describe( 'Dropdown option draft helpers', () => {
	test( 'clones options with injected editor keys and preserves extra properties', () => {
		const keys = [ 'draft-1', 'draft-2' ];
		const options = [
			{
				label: 'One',
				value: 'one',
				custom: true,
				_editorKey: 'saved-by-mistake',
			},
			{ label: 'Two', value: 'two', metadata: { source: 'legacy' } },
		];

		expect( cloneDropdownOptions( options, () => keys.shift() ) ).toEqual( [
			{ label: 'One', value: 'one', custom: true, _editorKey: 'draft-1' },
			{
				label: 'Two',
				value: 'two',
				metadata: { source: 'legacy' },
				_editorKey: 'draft-2',
			},
		] );
		expect( options[ 0 ]._editorKey ).toBe( 'saved-by-mistake' );
	} );

	test( 'pads a legacy draft to the two-option minimum', () => {
		const keys = [ 'draft-1', 'draft-2' ];
		const draft = cloneDropdownOptions(
			[ { label: 'Only', value: 'only', custom: true } ],
			() => keys.shift()
		);

		expect( draft ).toHaveLength( 2 );
		expect( draft[ 0 ] ).toEqual( {
			label: 'Only',
			value: 'only',
			custom: true,
			_editorKey: 'draft-1',
		} );
		expect( draft[ 1 ] ).toMatchObject( {
			label: 'Option 2',
			value: 'option-2',
			_editorKey: 'draft-2',
		} );

		const collisionKeys = [ 'collision-1', 'collision-2' ];
		const collisionSafeDraft = cloneDropdownOptions(
			[ { label: 'Saved', value: 'option-2' } ],
			() => collisionKeys.shift()
		);
		expect( collisionSafeDraft[ 1 ] ).toMatchObject( {
			label: 'Option 3',
			value: 'option-3',
		} );
		expect(
			new Set( collisionSafeDraft.map( ( option ) => option.value ) ).size
		).toBe( 2 );
	} );

	test( 'adds an option without colliding with existing values or editor keys', () => {
		const generatedKeys = [ 'row-2', 'row-3' ];
		const options = [
			{ _editorKey: 'row-1', label: 'One', value: 'option-1' },
			{ _editorKey: 'row-2', label: 'Three', value: 'option-3' },
		];

		const next = addDropdownOption( options, () => generatedKeys.shift() );

		expect( next ).toEqual( [
			...options,
			{
				_editorKey: 'row-3',
				label: 'Option 2',
				value: 'option-2',
				defaultChecked: false,
			},
		] );
		expect( options ).toHaveLength( 2 );
	} );

	test( 'formats a new label from the numbered translation string', () => {
		const options = [
			{ _editorKey: 'row-1', label: 'One', value: 'option-1' },
		];

		expect( addDropdownOption( options, () => 'row-2' )[ 1 ].label ).toBe(
			'Option 2'
		);
	} );

	test( 'reorders rows immutably and ignores out-of-range moves', () => {
		const options = [
			{ _editorKey: 'a', value: 'one', custom: true },
			{ _editorKey: 'b', value: 'two' },
			{ _editorKey: 'c', value: 'three' },
		];

		expect(
			moveDropdownOption( options, 0, 1 ).map(
				( option ) => option._editorKey
			)
		).toEqual( [ 'b', 'a', 'c' ] );
		expect( moveDropdownOption( options, -1, 0 ) ).toBe( options );
		expect( moveDropdownOption( options, 0, -1 ) ).toBe( options );
		expect( moveDropdownOption( options, 3, 0 ) ).toBe( options );
		expect( moveDropdownOption( options, 0, 3 ) ).toBe( options );
		expect( options[ 0 ].custom ).toBe( true );
	} );

	test( 'removes rows by editor key while keeping at least two options', () => {
		const options = [
			{ _editorKey: 'a', value: 'one' },
			{ _editorKey: 'b', value: 'two' },
			{ _editorKey: 'c', value: 'three', custom: true },
		];
		const minimumOptions = options.slice( 0, 2 );

		expect( removeDropdownOption( options, 'b' ) ).toEqual( [
			options[ 0 ],
			options[ 2 ],
		] );
		expect( removeDropdownOption( minimumOptions, 'a' ) ).toBe(
			minimumOptions
		);
		expect( removeDropdownOption( options, 'missing' ) ).toBe( options );
	} );

	test( 'reports too few options, empty fields, duplicate values, and the first invalid control', () => {
		const tooShort = validateDropdownOptions( [
			{ _editorKey: 'only', label: 'Only', value: 'only' },
		] );
		expect( tooShort.optionCountError ).toBe( 'Add at least two options.' );
		expect( tooShort.firstInvalidControlId ).toBe(
			'pwforms-dropdown-options-add'
		);
		expect( tooShort.isValid ).toBe( false );

		const invalid = validateDropdownOptions( [
			{ _editorKey: 'a', label: '  ', value: '' },
			{ _editorKey: 'b', label: 'Two', value: 'same' },
			{ _editorKey: 'c', label: 'Three', value: ' same ' },
		] );

		expect( invalid.errors.a ).toEqual( {
			label: 'Enter an option label.',
			value: 'Enter an option value.',
		} );
		expect( invalid.errors.b.value ).toBe(
			'Value “same” is also used by option 3. Enter a unique value.'
		);
		expect( invalid.errors.c.value ).toBe(
			'Value “same” is also used by option 2. Enter a unique value.'
		);
		expect( invalid.firstInvalidControlId ).toBe(
			getDropdownOptionControlId( 'a', 'label' )
		);
		expect( invalid.isValid ).toBe( false );
	} );

	test( 'accepts two complete options with distinct submitted values', () => {
		expect(
			validateDropdownOptions( [
				{ _editorKey: 'a', label: 'One', value: 'one' },
				{ _editorKey: 'b', label: 'Two', value: 'two' },
			] )
		).toEqual( {
			errors: {},
			firstInvalidControlId: '',
			isValid: true,
			optionCountError: '',
		} );
	} );

	test( 'normalizes whitespace before comparing and committing option values', () => {
		expect( normalizeDropdownOptionValue( '  a   b  ' ) ).toBe( 'a b' );

		const duplicate = validateDropdownOptions( [
			{ _editorKey: 'a', label: 'One', value: 'a  b' },
			{ _editorKey: 'b', label: 'Two', value: 'a b' },
		] );

		expect( duplicate.isValid ).toBe( false );
		expect( duplicate.errors.a.value ).toBe(
			'Value “a b” is also used by option 2. Enter a unique value.'
		);
		expect( duplicate.errors.b.value ).toBe(
			'Value “a b” is also used by option 1. Enter a unique value.'
		);

		const valid = [
			{
				_editorKey: 'a',
				label: '  First   option  ',
				value: '  a   b  ',
				custom: true,
			},
			{ _editorKey: 'b', label: 'Second', value: 'second' },
		];
		expect( validateDropdownOptions( valid ).isValid ).toBe( true );
		expect( commitDropdownDraft( valid, 'a' ) ).toEqual( {
			options: [
				{
					label: 'First option',
					value: 'a b',
					custom: true,
				},
				{ label: 'Second', value: 'second' },
			],
			defaultValue: 'a b',
		} );
	} );

	test.each( [
		{ caseName: 'markup', value: '<b>x</b>' },
		{ caseName: 'encoded characters', value: 'foo%20bar' },
		{ caseName: 'control whitespace', value: 'foo\tbar' },
	] )( 'rejects values containing $caseName', ( { value } ) => {
		const validation = validateDropdownOptions( [
			{ _editorKey: 'a', label: 'One', value },
			{ _editorKey: 'b', label: 'Two', value: 'two' },
		] );

		expect( validation.isValid ).toBe( false );
		expect( validation.errors.a.value ).toBe(
			'Remove angle brackets, control characters, and codes like %20.'
		);
	} );

	test.each( [
		{ caseName: 'empty markup', label: '<b></b>' },
		{ caseName: 'encoded characters', label: 'Choice%20one' },
		{ caseName: 'control whitespace', label: 'Choice\tone' },
	] )( 'rejects labels containing $caseName', ( { label } ) => {
		const validation = validateDropdownOptions( [
			{ _editorKey: 'a', label, value: 'one' },
			{ _editorKey: 'b', label: 'Two', value: 'two' },
		] );

		expect( validation.isValid ).toBe( false );
		expect( validation.errors.a.label ).toBe(
			'Remove angle brackets, control characters, and codes like %20.'
		);
	} );

	test( 'allows literal percent signs in safe labels and values', () => {
		const draft = [
			{ _editorKey: 'a', label: 'Save 50%', value: '50%' },
			{ _editorKey: 'b', label: 'Full price', value: '100%' },
		];

		expect( validateDropdownOptions( draft ).isValid ).toBe( true );
		expect( commitDropdownDraft( draft, 'a' ) ).toEqual( {
			options: [
				{ label: 'Save 50%', value: '50%' },
				{ label: 'Full price', value: '100%' },
			],
			defaultValue: '50%',
		} );
	} );

	test( 'tracks the default by editor key and commits its updated value', () => {
		const draft = [
			{
				_editorKey: 'selected-row',
				label: 'One',
				value: 'renamed',
				custom: true,
			},
			{ _editorKey: 'other-row', label: 'Two', value: 'two' },
		];

		expect( getDropdownDefaultKey( draft, 'two' ) ).toBe( 'other-row' );
		expect( getDropdownDefaultKey( draft, 'missing' ) ).toBe( '' );
		expect(
			getDropdownDefaultKey(
				[ { _editorKey: 'invalid-row', value: '' } ],
				''
			)
		).toBe( '' );
		expect( commitDropdownDraft( draft, 'selected-row' ) ).toEqual( {
			options: [
				{ label: 'One', value: 'renamed', custom: true },
				{ label: 'Two', value: 'two' },
			],
			defaultValue: 'renamed',
		} );
		expect(
			commitDropdownDraft(
				moveDropdownOption( draft, 0, 1 ),
				'selected-row'
			).defaultValue
		).toBe( 'renamed' );
	} );

	test( 'matches a normalized legacy default value to its draft row', () => {
		expect(
			getDropdownDefaultKey(
				[
					{ _editorKey: 'legacy-row', value: ' a ' },
					{ _editorKey: 'other-row', value: 'b' },
				],
				'a'
			)
		).toBe( 'legacy-row' );
	} );

	test( 'clears a removed default and strips only the editor key on commit', () => {
		const draft = [
			{
				_editorKey: 'remaining',
				label: 'One',
				value: 'one',
				_internalCompatibilityFlag: true,
			},
			{ _editorKey: 'other', label: 'Two', value: 'two' },
		];

		expect( commitDropdownDraft( draft, 'removed' ) ).toEqual( {
			options: [
				{
					label: 'One',
					value: 'one',
					_internalCompatibilityFlag: true,
				},
				{ label: 'Two', value: 'two' },
			],
			defaultValue: '',
		} );
	} );
} );

describe( 'DropdownOptionsModal', () => {
	const { act } = require( 'react' );
	const { createRoot } = require( 'react-dom/client' );
	const savedOptions = [
		{ label: 'One', value: 'one', custom: true },
		{ label: 'Two', value: 'two' },
	];
	const changeInput = ( input, value ) => {
		Object.getOwnPropertyDescriptor(
			window.HTMLInputElement.prototype,
			'value'
		).set.call( input, value );
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	};

	const renderModal = ( overrides = {} ) => {
		const container = document.createElement( 'div' );
		document.body.appendChild( container );
		const root = createRoot( container );
		const props = {
			options: savedOptions,
			defaultValue: 'one',
			onApply: jest.fn(),
			onCancel: jest.fn(),
			...overrides,
		};

		act( () => {
			root.render( React.createElement( DropdownOptionsModal, props ) );
		} );

		return {
			container,
			props,
			unmount: () =>
				act( () => {
					root.unmount();
					container.remove();
				} ),
		};
	};

	beforeEach( () => {
		mockSpeak.mockClear();
	} );

	test( 'renders one semantic row per option in the required control order', () => {
		const { container, unmount } = renderModal();
		const scrollRegion = container.querySelector(
			'.pwforms-dropdown-options-modal__table-scroll'
		);
		const rows = container.querySelectorAll(
			'.pwforms-dropdown-options-modal__row'
		);

		expect( scrollRegion ).not.toBeNull();
		expect( scrollRegion.getAttribute( 'role' ) ).toBe( 'region' );
		expect( scrollRegion.tabIndex ).toBe( 0 );
		const fieldset = container.querySelector(
			'.pwforms-dropdown-options-modal__fieldset'
		);
		const legend = container.querySelector(
			'.pwforms-dropdown-options-modal__legend'
		);
		expect( fieldset ).not.toBeNull();
		expect( legend ).not.toBeNull();
		expect( legend.tagName ).toBe( 'LEGEND' );
		expect( legend.id ).toBeTruthy();
		expect( scrollRegion.getAttribute( 'aria-labelledby' ) ).toBe(
			legend.id
		);
		expect( fieldset.contains( scrollRegion ) ).toBe( true );
		expect(
			container.querySelector(
				'.pwforms-dropdown-options-modal__table table'
			)
		).not.toBeNull();
		const header = container.querySelector(
			'.pwforms-dropdown-options-modal__header'
		);
		expect( header ).not.toBeNull();
		expect( header.tagName ).toBe( 'TR' );
		expect(
			Array.from( header.children, ( cell ) => cell.tagName )
		).toEqual( [ 'TH', 'TH', 'TH', 'TH' ] );
		expect( rows ).toHaveLength( 2 );

		rows.forEach( ( row, index ) => {
			expect( row.tagName ).toBe( 'TR' );
			expect(
				Array.from( row.children, ( cell ) => cell.className )
			).toEqual( [
				'pwforms-dropdown-options-modal__label',
				'pwforms-dropdown-options-modal__value',
				'pwforms-dropdown-options-modal__order',
				'pwforms-dropdown-options-modal__remove',
			] );
			const controls = Array.from(
				row.querySelectorAll( 'input, button' )
			);
			expect( controls ).toHaveLength( 5 );
			expect( controls[ 0 ].type ).toBe( 'text' );
			expect( controls[ 1 ].type ).toBe( 'text' );
			expect( controls[ 2 ].getAttribute( 'aria-label' ) ).toBe(
				`Move option ${ index + 1 } up`
			);
			expect( controls[ 3 ].getAttribute( 'aria-label' ) ).toBe(
				`Move option ${ index + 1 } down`
			);
			expect( controls[ 4 ].getAttribute( 'aria-label' ) ).toBe(
				`Remove option ${ index + 1 }`
			);
			expect(
				row.querySelector(
					'.pwforms-dropdown-options-modal__label[data-marker="TextControl"], .pwforms-dropdown-options-modal__label [data-marker="TextControl"]'
				)
			).not.toBeNull();
			expect(
				row.querySelector(
					'.pwforms-dropdown-options-modal__value[data-marker="TextControl"], .pwforms-dropdown-options-modal__value [data-marker="TextControl"]'
				)
			).not.toBeNull();
			expect(
				row.querySelector( '.pwforms-dropdown-options-modal__order' )
			).not.toBeNull();
			expect(
				row.querySelector( '.pwforms-dropdown-options-modal__remove' )
			).not.toBeNull();
		} );

		expect(
			container.querySelectorAll( '[data-hide-label="true"]' )
		).toHaveLength( 4 );
		expect( container.querySelector( 'select' ) ).toBeNull();
		expect( container.querySelector( '[role="combobox"]' ) ).toBeNull();
		expect(
			container.querySelector(
				'.pwforms-dropdown-options-modal__default'
			)
		).toBeNull();
		unmount();
	} );

	test( 'reveals a focused row control within the local scroll region', () => {
		const scrollIntoView = jest.fn();
		Object.defineProperty( window.HTMLElement.prototype, 'scrollIntoView', {
			configurable: true,
			value: scrollIntoView,
		} );
		const { container, unmount } = renderModal();
		const moveUp = container.querySelector(
			'button[aria-label="Move option 2 up"]'
		);

		act( () => moveUp.focus() );

		const calls = scrollIntoView.mock.calls;
		unmount();
		delete window.HTMLElement.prototype.scrollIntoView;
		expect( calls ).toContainEqual( [
			{ block: 'nearest', inline: 'nearest' },
		] );
	} );

	test( 'does not expose default authoring and preserves the supplied default on Apply', () => {
		const { container, props, unmount } = renderModal();
		expect( container.querySelector( 'input[type="radio"]' ) ).toBeNull();
		expect( container.textContent ).not.toContain( 'Default' );
		expect( container.textContent ).not.toContain( 'Clear' );
		expect( props.onApply ).not.toHaveBeenCalled();

		act( () => {
			Array.from( container.querySelectorAll( 'button' ) )
				.find( ( button ) => 'Apply' === button.textContent )
				.click();
		} );

		expect( props.onApply ).toHaveBeenCalledWith( {
			options: savedOptions,
			defaultValue: 'one',
		} );
		unmount();
	} );

	test( 'removing the selected row clears the draft default', () => {
		const options = [ ...savedOptions, { label: 'Three', value: 'three' } ];
		const { container, props, unmount } = renderModal( {
			options,
			defaultValue: 'two',
		} );

		act( () => {
			container
				.querySelector( 'button[aria-label="Remove option 2"]' )
				.click();
		} );

		expect( props.onApply ).not.toHaveBeenCalled();

		act( () => {
			Array.from( container.querySelectorAll( 'button' ) )
				.find( ( button ) => 'Apply' === button.textContent )
				.click();
		} );
		expect( props.onApply ).toHaveBeenCalledWith( {
			options: [ options[ 0 ], options[ 2 ] ],
			defaultValue: '',
		} );
		unmount();
	} );

	test( 'keeps edits local until Apply and Cancel discards them', () => {
		const { container, props, unmount } = renderModal();
		const labelInput = container.querySelector(
			'.pwforms-dropdown-options-modal__label input'
		);

		expect( props.onApply ).not.toHaveBeenCalled();
		act( () => {
			changeInput( labelInput, 'Changed' );
		} );
		act( () => {
			Array.from( container.querySelectorAll( 'button' ) )
				.find( ( button ) => 'Cancel' === button.textContent )
				.click();
		} );

		expect( props.onApply ).not.toHaveBeenCalled();
		expect( props.onCancel ).toHaveBeenCalledTimes( 1 );
		expect( savedOptions[ 0 ].label ).toBe( 'One' );
		unmount();
	} );

	test( 'the modal close request discards the draft', () => {
		const { container, props, unmount } = renderModal();

		act( () => {
			container.querySelector( '[data-modal-close="true"]' ).click();
		} );

		expect( props.onApply ).not.toHaveBeenCalled();
		expect( props.onCancel ).toHaveBeenCalledTimes( 1 );
		unmount();
	} );

	test( 'Apply commits one normalized patch and preserves unknown properties', () => {
		const { container, props, unmount } = renderModal();
		const labelInput = container.querySelector(
			'.pwforms-dropdown-options-modal__label input'
		);
		const valueInput = container.querySelector(
			'.pwforms-dropdown-options-modal__value input'
		);

		act( () => {
			changeInput( labelInput, '  First   choice  ' );
			changeInput( valueInput, '  first   value  ' );
		} );
		act( () => {
			Array.from( container.querySelectorAll( 'button' ) )
				.find( ( button ) => 'Apply' === button.textContent )
				.click();
		} );

		expect( props.onApply ).toHaveBeenCalledTimes( 1 );
		expect( props.onApply ).toHaveBeenCalledWith( {
			options: [
				{
					label: 'First choice',
					value: 'first value',
					custom: true,
				},
				{ label: 'Two', value: 'two' },
			],
			defaultValue: 'first value',
		} );
		unmount();
	} );

	test( 'invalid Apply shows an error and focuses the first invalid control', () => {
		const { container, props, unmount } = renderModal( {
			options: [
				{ label: '', value: 'one' },
				{ label: 'Two', value: 'two' },
			],
		} );

		const firstLabel = container.querySelector(
			'.pwforms-dropdown-options-modal__label input'
		);
		act( () => {
			Array.from( container.querySelectorAll( 'button' ) )
				.find( ( button ) => 'Apply' === button.textContent )
				.click();
		} );

		expect( props.onApply ).not.toHaveBeenCalled();
		expect( container.querySelector( '[role="alert"]' ) ).not.toBeNull();
		expect( document.activeElement ).toBe( firstLabel );
		expect( firstLabel.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		unmount();
	} );

	test( 'surfaces persisted duplicate values on open and clears both errors as the draft recovers', () => {
		const { container, unmount } = renderModal( {
			options: [
				{ label: 'Basic', value: 'same' },
				{ label: 'Professional', value: 'same' },
			],
		} );
		const values = container.querySelectorAll(
			'.pwforms-dropdown-options-modal__value input'
		);

		expect( container.querySelector( '[role="alert"]' ) ).not.toBeNull();
		expect( values[ 0 ].getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( values[ 1 ].getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( values[ 0 ].getAttribute( 'aria-describedby' ) ).toMatch(
			/-help$/
		);
		expect( container.textContent ).toContain(
			'Value “same” is also used by option 2.'
		);

		act( () => changeInput( values[ 1 ], 'professional' ) );

		expect( container.querySelector( '[role="alert"]' ) ).toBeNull();
		expect( values[ 0 ].getAttribute( 'aria-invalid' ) ).toBe( 'false' );
		expect( values[ 1 ].getAttribute( 'aria-invalid' ) ).toBe( 'false' );
		unmount();
	} );

	test( 'reorders and removes rows with spoken confirmation', () => {
		const { container, unmount } = renderModal( {
			options: [ ...savedOptions, { label: 'Three', value: 'three' } ],
		} );

		act( () => {
			container
				.querySelector( 'button[aria-label="Move option 1 down"]' )
				.click();
			container
				.querySelector( 'button[aria-label="Remove option 1"]' )
				.click();
		} );

		expect( mockSpeak ).toHaveBeenCalledTimes( 2 );
		unmount();
	} );

	test( 'focuses the remaining row at the removed position', () => {
		const { container, unmount } = renderModal( {
			options: [
				{ label: 'One', value: 'one' },
				{ label: 'Two', value: 'two' },
				{ label: 'Three', value: 'three' },
			],
		} );
		const rows = container.querySelectorAll(
			'.pwforms-dropdown-options-modal__row'
		);
		const nextRowLabel = rows[ 2 ].querySelector(
			'.pwforms-dropdown-options-modal__label input'
		);

		act( () => {
			container
				.querySelector( 'button[aria-label="Remove option 2"]' )
				.click();
		} );

		expect( document.activeElement ).toBe( nextRowLabel );
		unmount();
	} );
} );
