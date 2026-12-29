const React = require( 'react' );
const { speak: mockSpeak } = require( '@wordpress/a11y' );
const { act, changeValue, click, mount } = require( './helpers/render-react' );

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

const opt = ( _editorKey, label, value, extra = {} ) => ( {
	_editorKey,
	label,
	value,
	...extra,
} );

describe( 'Dropdown option draft helpers', () => {
	test( 'clones with editor keys, preserves extra properties, and pads to two options', () => {
		const keys = [ 'draft-1', 'draft-2' ];
		const source = [
			{ label: 'One', value: 'one', custom: true, _editorKey: 'stale' },
			{ label: 'Two', value: 'two', metadata: { source: 'legacy' } },
		];

		expect( cloneDropdownOptions( source, () => keys.shift() ) ).toEqual( [
			opt( 'draft-1', 'One', 'one', { custom: true } ),
			opt( 'draft-2', 'Two', 'two', { metadata: { source: 'legacy' } } ),
		] );
		expect( source[ 0 ]._editorKey ).toBe( 'stale' );

		const padKeys = [ 'pad-1', 'pad-2' ];
		const padded = cloneDropdownOptions(
			[ { label: 'Only', value: 'only', custom: true } ],
			() => padKeys.shift()
		);
		expect( padded ).toHaveLength( 2 );
		expect( padded[ 0 ] ).toEqual(
			opt( 'pad-1', 'Only', 'only', { custom: true } )
		);
		expect( padded[ 1 ] ).toMatchObject( {
			label: 'Option 2',
			value: 'option-2',
			_editorKey: 'pad-2',
		} );

		const colKeys = [ 'col-1', 'col-2' ];
		const safe = cloneDropdownOptions(
			[ { label: 'Saved', value: 'option-2' } ],
			() => colKeys.shift()
		);
		expect( safe[ 1 ] ).toMatchObject( {
			label: 'Option 3',
			value: 'option-3',
		} );
		expect( new Set( safe.map( ( o ) => o.value ) ).size ).toBe( 2 );
	} );

	test( 'adds an option without colliding with existing values or editor keys', () => {
		const keys = [ 'row-2', 'row-3' ];
		const options = [
			opt( 'row-1', 'One', 'option-1' ),
			opt( 'row-2', 'Three', 'option-3' ),
		];
		const next = addDropdownOption( options, () => keys.shift() );

		expect( next ).toEqual( [
			...options,
			opt( 'row-3', 'Option 2', 'option-2', { defaultChecked: false } ),
		] );
		expect( options ).toHaveLength( 2 );
	} );

	test( 'reorders rows immutably and ignores out-of-range moves', () => {
		const options = [
			opt( 'a', 'One', 'one', { custom: true } ),
			opt( 'b', 'Two', 'two' ),
			opt( 'c', 'Three', 'three' ),
		];
		const moved = moveDropdownOption( options, 0, 1 );
		expect( moved.map( ( o ) => o._editorKey ) ).toEqual( [
			'b',
			'a',
			'c',
		] );

		const outOfRange = [
			[ -1, 0 ],
			[ 0, -1 ],
			[ 3, 0 ],
			[ 0, 3 ],
		];
		outOfRange.forEach( ( [ from, to ] ) => {
			expect( moveDropdownOption( options, from, to ) ).toBe( options );
		} );
		expect( options[ 0 ].custom ).toBe( true );
	} );

	test( 'removes rows by editor key while keeping at least two options', () => {
		const options = [
			opt( 'a', 'One', 'one' ),
			opt( 'b', 'Two', 'two' ),
			opt( 'c', 'Three', 'three', { custom: true } ),
		];
		const min = options.slice( 0, 2 );

		expect( removeDropdownOption( options, 'b' ) ).toEqual( [
			options[ 0 ],
			options[ 2 ],
		] );
		expect( removeDropdownOption( min, 'a' ) ).toBe( min );
		expect( removeDropdownOption( options, 'missing' ) ).toBe( options );
	} );

	test( 'reports too few options, empty fields, duplicate values, and first invalid control', () => {
		const short = validateDropdownOptions( [
			opt( 'only', 'Only', 'only' ),
		] );
		expect( short.isValid ).toBe( false );
		expect( short.optionCountError ).toBeTruthy();
		expect( short.firstInvalidControlId ).toBe(
			'pwforms-dropdown-options-add'
		);

		const invalid = validateDropdownOptions( [
			opt( 'a', '  ', '' ),
			opt( 'b', 'Two', 'same' ),
			opt( 'c', 'Three', ' same ' ),
		] );
		expect( invalid.isValid ).toBe( false );
		expect( invalid.errors.a.label ).toBeTruthy();
		expect( invalid.errors.a.value ).toBeTruthy();
		expect( invalid.errors.b.value ).toBeTruthy();
		expect( invalid.errors.c.value ).toBeTruthy();
		expect( invalid.firstInvalidControlId ).toBe(
			getDropdownOptionControlId( 'a', 'label' )
		);

		const ok = validateDropdownOptions( [
			opt( 'a', 'One', 'one' ),
			opt( 'b', 'Two', 'two' ),
		] );
		expect( ok ).toEqual( {
			errors: {},
			firstInvalidControlId: '',
			isValid: true,
			optionCountError: '',
		} );
	} );

	test( 'normalizes whitespace before comparing and committing option values', () => {
		expect( normalizeDropdownOptionValue( '  a   b  ' ) ).toBe( 'a b' );

		const dup = validateDropdownOptions( [
			opt( 'a', 'One', 'a  b' ),
			opt( 'b', 'Two', 'a b' ),
		] );
		expect( dup.isValid ).toBe( false );
		expect( dup.errors.a.value ).toBeTruthy();
		expect( dup.errors.b.value ).toBeTruthy();

		const valid = [
			opt( 'a', '  First   option  ', '  a   b  ', { custom: true } ),
			opt( 'b', 'Second', 'second' ),
		];
		expect( validateDropdownOptions( valid ).isValid ).toBe( true );
		expect( commitDropdownDraft( valid, 'a' ) ).toEqual( {
			options: [
				{ label: 'First option', value: 'a b', custom: true },
				{ label: 'Second', value: 'second' },
			],
			defaultValue: 'a b',
		} );
	} );

	test.each( [
		[ 'value', 'markup', '<b>x</b>' ],
		[ 'value', 'encoded characters', 'foo%20bar' ],
		[ 'value', 'control whitespace', 'foo\tbar' ],
		[ 'label', 'empty markup', '<b></b>' ],
		[ 'label', 'encoded characters', 'Choice%20one' ],
		[ 'label', 'control whitespace', 'Choice\tone' ],
	] )( 'rejects %s containing %s', ( field, _kind, bad ) => {
		const res = validateDropdownOptions( [
			{ ...opt( 'a', 'One', 'one' ), [ field ]: bad },
			opt( 'b', 'Two', 'two' ),
		] );
		expect( res.isValid ).toBe( false );
		expect( res.errors.a[ field ] ).toBeTruthy();
	} );

	test( 'allows literal percent signs in safe labels and values', () => {
		const draft = [
			opt( 'a', 'Save 50%', '50%' ),
			opt( 'b', 'Full price', '100%' ),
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

	test( 'tracks default by key across normalization, rename, reorder, and removal', () => {
		const draft = [
			opt( 'sel', 'One', 'renamed', { custom: true, _compat: true } ),
			opt( 'other', 'Two', ' two ' ),
		];

		expect( getDropdownDefaultKey( draft, 'two' ) ).toBe( 'other' );
		expect( getDropdownDefaultKey( draft, 'missing' ) ).toBe( '' );
		expect(
			getDropdownDefaultKey( [ { _editorKey: 'x', value: '' } ], '' )
		).toBe( '' );

		expect( commitDropdownDraft( draft, 'sel' ) ).toEqual( {
			options: [
				{ label: 'One', value: 'renamed', custom: true, _compat: true },
				{ label: 'Two', value: 'two' },
			],
			defaultValue: 'renamed',
		} );
		const moved = moveDropdownOption( draft, 0, 1 );
		expect( commitDropdownDraft( moved, 'sel' ).defaultValue ).toBe(
			'renamed'
		);
		expect( commitDropdownDraft( draft, 'removed' ).defaultValue ).toBe(
			''
		);
	} );
} );

describe( 'DropdownOptionsModal', () => {
	const saved = [
		{ label: 'One', value: 'one', custom: true },
		{ label: 'Two', value: 'two' },
	];
	const btn = ( c, text ) =>
		Array.from( c.querySelectorAll( 'button' ) ).find(
			( b ) => b.textContent.trim() === text
		);
	const rowInputs = ( c, cls ) =>
		c.querySelectorAll( `.pwforms-dropdown-options-modal__${ cls } input` );
	const mountModal = ( overrides = {} ) => {
		const props = {
			options: saved,
			defaultValue: 'one',
			onApply: jest.fn(),
			onCancel: jest.fn(),
			...overrides,
		};
		return {
			...mount( React.createElement( DropdownOptionsModal, props ) ),
			props,
		};
	};

	test( 'renders semantic accessible option rows without default authoring controls', () => {
		const { container } = mountModal();
		const scroll = container.querySelector(
			'.pwforms-dropdown-options-modal__table-scroll'
		);
		const legend = container.querySelector( 'fieldset > legend' );
		const rows = container.querySelectorAll(
			'.pwforms-dropdown-options-modal__row'
		);

		expect( container.querySelector( '[role="dialog"]' ) ).not.toBeNull();
		expect( scroll.getAttribute( 'role' ) ).toBe( 'region' );
		expect( scroll.tabIndex ).toBe( 0 );
		expect( legend.id ).toBeTruthy();
		expect( scroll.getAttribute( 'aria-labelledby' ) ).toBe( legend.id );
		expect( rows ).toHaveLength( 2 );

		rows.forEach( ( row, i ) => {
			const controls = Array.from(
				row.querySelectorAll( 'input, button' )
			);
			expect( controls ).toHaveLength( 5 );
			expect( controls[ 0 ].type ).toBe( 'text' );
			expect( controls[ 1 ].type ).toBe( 'text' );
			expect( controls[ 2 ].getAttribute( 'aria-label' ) ).toBe(
				`Move option ${ i + 1 } up`
			);
			expect( controls[ 3 ].getAttribute( 'aria-label' ) ).toBe(
				`Move option ${ i + 1 } down`
			);
			expect( controls[ 4 ].getAttribute( 'aria-label' ) ).toBe(
				`Remove option ${ i + 1 }`
			);
		} );

		const forbidden = 'input[type="radio"], select, [role="combobox"]';
		expect( container.querySelector( forbidden ) ).toBeNull();
	} );

	test( 'reveals a focused row control within the local scroll region', () => {
		const scrollIntoView = jest.fn();
		Object.defineProperty( window.HTMLElement.prototype, 'scrollIntoView', {
			configurable: true,
			value: scrollIntoView,
		} );
		const { container } = mountModal();
		const target = container.querySelector(
			'button[aria-label="Move option 2 up"]'
		);
		act( () => target.focus() );
		delete window.HTMLElement.prototype.scrollIntoView;
		expect( scrollIntoView ).toHaveBeenCalledWith( {
			block: 'nearest',
			inline: 'nearest',
		} );
	} );

	test( 'preserves supplied default on Apply and clears it when default row is removed', () => {
		const first = mountModal();
		expect( first.props.onApply ).not.toHaveBeenCalled();
		click( btn( first.container, 'Apply' ) );
		expect( first.props.onApply ).toHaveBeenCalledWith( {
			options: saved,
			defaultValue: 'one',
		} );
		first.unmount();

		const three = [ ...saved, { label: 'Three', value: 'three' } ];
		const second = mountModal( { options: three, defaultValue: 'two' } );
		click(
			second.container.querySelector(
				'button[aria-label="Remove option 2"]'
			)
		);
		expect( second.props.onApply ).not.toHaveBeenCalled();
		click( btn( second.container, 'Apply' ) );
		expect( second.props.onApply ).toHaveBeenCalledWith( {
			options: [ three[ 0 ], three[ 2 ] ],
			defaultValue: '',
		} );
	} );

	test.each( [
		[ 'Cancel button', ( c ) => btn( c, 'Cancel' ) ],
		[
			'modal close button',
			( c ) => c.querySelector( '[data-modal-close="true"]' ),
		],
	] )( 'discards local edits on %s', ( _label, getTrigger ) => {
		const { container, props } = mountModal();
		changeValue( rowInputs( container, 'label' )[ 0 ], 'Changed' );
		click( getTrigger( container ) );

		expect( props.onApply ).not.toHaveBeenCalled();
		expect( props.onCancel ).toHaveBeenCalledTimes( 1 );
		expect( saved[ 0 ].label ).toBe( 'One' );
	} );

	test( 'Apply commits one normalized patch and preserves unknown properties', () => {
		const { container, props } = mountModal();
		changeValue(
			rowInputs( container, 'label' )[ 0 ],
			'  First   choice  '
		);
		changeValue(
			rowInputs( container, 'value' )[ 0 ],
			'  first   value  '
		);
		click( btn( container, 'Apply' ) );

		expect( props.onApply ).toHaveBeenCalledTimes( 1 );
		expect( props.onApply ).toHaveBeenCalledWith( {
			options: [
				{ label: 'First choice', value: 'first value', custom: true },
				{ label: 'Two', value: 'two' },
			],
			defaultValue: 'first value',
		} );
	} );

	test( 'invalid Apply blocks commit, shows error alert, and focuses first invalid control', () => {
		const { container, props } = mountModal( {
			options: [
				{ label: '', value: 'one' },
				{ label: 'Two', value: 'two' },
			],
		} );
		const firstLabel = rowInputs( container, 'label' )[ 0 ];
		click( btn( container, 'Apply' ) );

		expect( props.onApply ).not.toHaveBeenCalled();
		expect( container.querySelector( '[role="alert"]' ) ).not.toBeNull();
		expect( document.activeElement ).toBe( firstLabel );
		expect( firstLabel.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
	} );

	test( 'surfaces persisted duplicate values on open and clears errors on recovery', () => {
		const { container } = mountModal( {
			options: [
				{ label: 'Basic', value: 'same' },
				{ label: 'Pro', value: 'same' },
			],
		} );
		const values = rowInputs( container, 'value' );

		expect( container.querySelector( '[role="alert"]' ) ).not.toBeNull();
		expect( values[ 0 ].getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( values[ 1 ].getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( values[ 0 ].getAttribute( 'aria-describedby' ) ).toMatch(
			/-help$/
		);

		changeValue( values[ 1 ], 'pro' );
		expect( container.querySelector( '[role="alert"]' ) ).toBeNull();
		expect( values[ 0 ].getAttribute( 'aria-invalid' ) ).toBe( 'false' );
		expect( values[ 1 ].getAttribute( 'aria-invalid' ) ).toBe( 'false' );
	} );

	test( 'reorders and removes rows with spoken confirmation and focuses remaining row', () => {
		const { container } = mountModal( {
			options: [
				{ label: 'One', value: 'one' },
				{ label: 'Two', value: 'two' },
				{ label: 'Three', value: 'three' },
			],
		} );
		const thirdLabel = rowInputs( container, 'label' )[ 2 ];

		click(
			container.querySelector( 'button[aria-label="Move option 1 down"]' )
		);
		click(
			container.querySelector( 'button[aria-label="Remove option 2"]' )
		);

		expect( mockSpeak ).toHaveBeenCalledTimes( 2 );
		expect( document.activeElement ).toBe( thirdLabel );
	} );
} );
