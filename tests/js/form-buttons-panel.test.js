const React = require( 'react' );
const { act } = require( 'react' );
const { createRoot } = require( 'react-dom/client' );

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

let mockChildren = [];
let mockCanInsert = true;
let mockCanEdit = {};
let mockCanRemove = {};

const mockInsertBlock = jest.fn();
const mockReplaceInnerBlocks = jest.fn();
const mockUpdateBlockAttributes = jest.fn();
const mockSpeak = jest.fn();
let mockCreatedBlock = 0;

jest.mock( '@wordpress/a11y', () => ( { speak: mockSpeak } ), {
	virtual: true,
} );

jest.mock(
	'@wordpress/block-editor',
	() => {
		const react = require( 'react' );

		return {
			InspectorControls: ( props ) =>
				react.createElement( 'aside', {}, props.children ),
			store: 'core/block-editor',
		};
	},
	{ virtual: true }
);

jest.mock(
	'@wordpress/blocks',
	() => ( {
		createBlock: ( name, attributes ) => ( {
			name,
			attributes,
			clientId: `created-${ ++mockCreatedBlock }`,
		} ),
	} ),
	{ virtual: true }
);

jest.mock(
	'@wordpress/components',
	() => {
		const react = require( 'react' );

		return {
			CheckboxControl: ( props ) =>
				react.createElement(
					'label',
					{},
					props.label,
					react.createElement( 'input', {
						'aria-label': props.label,
						type: 'checkbox',
						checked: props.checked,
						disabled: props.disabled,
						onChange: ( event ) =>
							props.onChange( event.target.checked ),
					} )
				),
			PanelBody: ( props ) =>
				react.createElement(
					'section',
					{ 'aria-label': props.title },
					props.children
				),
			TextControl: ( props ) =>
				react.createElement(
					'label',
					{},
					props.label,
					react.createElement( 'input', {
						'aria-label': props.label,
						type: 'text',
						value: props.value,
						disabled: props.disabled,
						onChange: ( event ) =>
							props.onChange( event.target.value ),
					} )
				),
		};
	},
	{ virtual: true }
);

jest.mock(
	'@wordpress/data',
	() => {
		const store = {
			getBlocks: () => mockChildren,
			canInsertBlockType: () => mockCanInsert,
			canEditBlock: ( clientId ) => mockCanEdit[ clientId ] ?? true,
			canRemoveBlock: ( clientId ) => mockCanRemove[ clientId ] ?? true,
		};
		const select = () => store;

		return {
			useDispatch: () => ( {
				insertBlock: mockInsertBlock,
				replaceInnerBlocks: mockReplaceInnerBlocks,
				updateBlockAttributes: mockUpdateBlockAttributes,
			} ),
			useSelect: ( callback ) => callback( select ),
		};
	},
	{ virtual: true }
);

jest.mock(
	'@wordpress/element',
	() => {
		const react = require( 'react' );

		return {
			...react,
			useCallback: react.useCallback,
			useEffect: react.useEffect,
			useRef: react.useRef,
			useState: react.useState,
		};
	},
	{ virtual: true }
);

jest.mock(
	'@wordpress/i18n',
	() => ( {
		__: ( text ) => text,
		sprintf: ( format, ...values ) =>
			format.replace( /%(?:(\d+)\$)?[sd]/g, ( match, position ) => {
				const index = position ? Number( position ) - 1 : 0;
				const value = values[ index ];
				if ( ! position ) {
					values.shift();
				}
				return String( value );
			} ),
	} ),
	{ virtual: true }
);

jest.mock( '../../src/js/editor/icons.js', () => ( { actionIcons: {} } ) );

const { default: FormButtonsPanel, createButtonsPanelSelector } = require(
	'../../src/js/editor/blocks/FormButtonsPanel.js'
);
const {
	BUTTON_PANEL_ACTIONS,
	buttonTextForControl,
	normalizeButtonAction,
} = require( '../../src/js/editor/blocks/button-actions.js' );

const button = ( clientId, action, text ) => ( {
	clientId,
	name: 'pwforms/button',
	attributes: { action, text },
} );

const renderPanel = () => {
	const container = document.createElement( 'div' );
	document.body.appendChild( container );
	const root = createRoot( container );
	const rerender = () =>
		act( () => {
			root.render(
				React.createElement( FormButtonsPanel, {
					clientId: 'buttons-root',
				} )
			);
		} );

	rerender();

	return {
		container,
		rerender,
		unmount: () =>
			act( () => {
				root.unmount();
				container.remove();
			} ),
	};
};

beforeEach( () => {
	mockChildren = [
		button( 'submit-1', 'submit', 'Send' ),
		button( 'next-1', 'next', 'Continue' ),
		button( 'next-2', 'next', 'Skip' ),
	];
	mockCanInsert = true;
	mockCanEdit = {};
	mockCanRemove = {};
	mockCreatedBlock = 0;
	mockInsertBlock.mockReset();
	mockReplaceInnerBlocks.mockReset();
	mockUpdateBlockAttributes.mockReset();
	mockSpeak.mockReset();
} );

describe( 'button action model', () => {
	it( 'uses the parent-panel order and normalizes unknown actions to Submit', () => {
		expect(
			BUTTON_PANEL_ACTIONS.map( ( action ) => action.value )
		).toEqual( [ 'previous', 'next', 'submit', 'reset' ] );
		expect( normalizeButtonAction( 'next' ) ).toBe( 'next' );
		expect( normalizeButtonAction( 'unknown' ) ).toBe( 'submit' );
	} );

	it( 'presents RichText markup as plain text and preserves empty text', () => {
		expect( buttonTextForControl( '<strong>Send</strong> now' ) ).toBe(
			'Send now'
		);
		expect( buttonTextForControl( '' ) ).toBe( '' );
	} );
} );

describe( 'FormButtonsPanel', () => {
	it( 'represents duplicates independently and updates their labels', () => {
		const view = renderPanel();

		expect(
			view.container.querySelectorAll( 'input[type="checkbox"]' )
		).toHaveLength( 5 );
		expect(
			view.container.querySelector( '[aria-label="Next button 1"]' )
		).not.toBeNull();
		expect(
			view.container.querySelector( '[aria-label="Next button 2"]' )
		).not.toBeNull();

		const labelInput = view.container.querySelector(
			'input[aria-label="Label 1"]'
		);
		act( () => {
			Object.getOwnPropertyDescriptor(
				window.HTMLInputElement.prototype,
				'value'
			).set.call( labelInput, 'Continue later' );
			labelInput.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		expect( mockUpdateBlockAttributes ).toHaveBeenCalledWith( 'next-1', {
			text: 'Continue later',
		} );
		act( () => {
			Object.getOwnPropertyDescriptor(
				window.HTMLInputElement.prototype,
				'value'
			).set.call( labelInput, '' );
			labelInput.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		expect( mockUpdateBlockAttributes ).toHaveBeenCalledWith( 'next-1', {
			text: '',
		} );

		view.unmount();
	} );

	it( 'appends a fresh button without changing the parent selection', () => {
		const view = renderPanel();

		act( () => {
			view.container
				.querySelector( '[aria-label="Reset button"]' )
				.click();
		} );

		expect( mockInsertBlock ).toHaveBeenCalledWith(
			expect.objectContaining( {
				name: 'pwforms/button',
				attributes: { action: 'reset', text: 'Reset' },
			} ),
			3,
			'buttons-root',
			false
		);
		expect( mockSpeak ).toHaveBeenCalledWith(
			'Reset button added.',
			'polite'
		);

		view.unmount();
	} );

	it( 'removes only the selected duplicate and announces the change', () => {
		const view = renderPanel();

		act( () => {
			view.container
				.querySelector( '[aria-label="Next button 2"]' )
				.click();
		} );

		expect( mockReplaceInnerBlocks ).toHaveBeenCalledWith(
			'buttons-root',
			[
				button( 'submit-1', 'submit', 'Send' ),
				button( 'next-1', 'next', 'Continue' ),
			],
			false
		);
		expect( mockSpeak ).toHaveBeenCalledWith(
			'Next button removed.',
			'polite'
		);

		view.unmount();
	} );

	it( 'follows external child text and action data without rewriting it', () => {
		mockChildren = [
			button( 'unknown-1', 'unexpected', '<em>Send later</em>' ),
			button( 'empty-1', 'previous', '' ),
		];
		const view = renderPanel();

		expect(
			view.container.querySelector( '[aria-label="Submit button"]' )
				.checked
		).toBe( true );
		const values = Array.from(
			view.container.querySelectorAll( 'input[aria-label="Label"]' )
		).map( ( input ) => input.value );
		expect( values ).toContain( '' );
		expect( values ).toContain( 'Send later' );
		expect( mockChildren[ 0 ].attributes.action ).toBe( 'unexpected' );
		expect( mockUpdateBlockAttributes ).not.toHaveBeenCalled();

		view.unmount();
	} );

	it( 'regroups a child after its action changes outside the panel', () => {
		mockChildren = [ button( 'next-1', 'next', 'Continue' ) ];
		const view = renderPanel();

		expect(
			view.container.querySelector( '[aria-label="Next button"]' ).checked
		).toBe( true );
		mockChildren = [ button( 'next-1', 'previous', 'Continue' ) ];
		view.rerender();

		expect(
			view.container.querySelector( '[aria-label="Next button"]' ).checked
		).toBe( false );
		expect(
			view.container.querySelector( '[aria-label="Previous button"]' )
				.checked
		).toBe( true );
		expect( mockUpdateBlockAttributes ).not.toHaveBeenCalled();

		view.unmount();
	} );

	it( 'disables controls when block-editor permissions deny the operation', () => {
		mockCanInsert = false;
		mockCanRemove = { 'next-2': false };
		mockCanEdit = { 'next-1': false };
		const view = renderPanel();

		expect(
			view.container.querySelector( '[aria-label="Previous button"]' )
				.disabled
		).toBe( true );
		expect(
			view.container.querySelector( '[aria-label="Next button 2"]' )
				.disabled
		).toBe( true );
		expect(
			view.container.querySelector( '[aria-label="Label 1"]' ).disabled
		).toBe( true );
		expect(
			view.container.querySelector( '[aria-label="Label"]' ).disabled
		).toBe( true );

		view.unmount();
	} );

	it( 'moves focus to the surviving row after a removal', () => {
		mockReplaceInnerBlocks.mockImplementation( ( _rootId, remaining ) => {
			mockChildren = remaining;
		} );
		const view = renderPanel();

		act( () => {
			view.container
				.querySelector( '[aria-label="Next button 2"]' )
				.click();
		} );
		view.rerender();

		expect( document.activeElement.getAttribute( 'aria-label' ) ).toBe(
			'Next button'
		);

		view.unmount();
	} );

	it( 'preserves container replacement when removing the last remaining button', () => {
		mockChildren = [ button( 'submit-1', 'submit', 'Send' ) ];
		const view = renderPanel();

		act( () => {
			view.container
				.querySelector( '[aria-label="Submit button"]' )
				.click();
		} );

		expect( mockReplaceInnerBlocks ).toHaveBeenCalledWith(
			'buttons-root',
			[],
			false
		);

		view.unmount();
	} );

	it( 'moves focus to a newly added row', () => {
		mockInsertBlock.mockImplementation( ( created ) => {
			mockChildren = [ ...mockChildren, created ];
		} );
		const view = renderPanel();

		act( () => {
			view.container
				.querySelector( '[aria-label="Reset button"]' )
				.click();
		} );
		view.rerender();

		expect( document.activeElement.getAttribute( 'aria-label' ) ).toBe(
			'Reset button'
		);

		view.unmount();
	} );

	it( 'memoizes button panel snapshots until children or permissions change', () => {
		const btn = button( 'next-1', 'next', 'Next' );
		mockChildren = [ btn ];
		mockCanInsert = true;
		mockCanEdit = { 'next-1': true };
		mockCanRemove = { 'next-1': true };

		const store = {
			getBlocks: () => mockChildren,
			canInsertBlockType: () => mockCanInsert,
			canEditBlock: ( clientId ) => mockCanEdit[ clientId ] ?? true,
			canRemoveBlock: ( clientId ) => mockCanRemove[ clientId ] ?? true,
		};
		const selector = createButtonsPanelSelector( 'buttons-root' );
		const first = selector( () => store );
		const second = selector( () => store );

		expect( second ).toBe( first );
		expect( second.children ).toBe( first.children );

		mockCanRemove = { 'next-1': false };
		const afterPermissionChange = selector( () => store );
		expect( afterPermissionChange ).not.toBe( first );
		expect( afterPermissionChange.children[ 0 ].canRemove ).toBe( false );
	} );
} );
