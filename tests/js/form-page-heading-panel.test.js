const React = require( 'react' );
const { act } = require( 'react' );
const { createRoot } = require( 'react-dom/client' );

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

let mockChildren = [];
let mockCanInsert = true;
let mockCanEdit = {};
let mockCanRemove = {};
let mockUseSelectSnapshots = [];

const mockInsertBlock = jest.fn();
const mockRemoveBlock = jest.fn();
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
				removeBlock: mockRemoveBlock,
				updateBlockAttributes: mockUpdateBlockAttributes,
			} ),
			useSelect: ( callback ) => {
				mockUseSelectSnapshots = [ callback( select ), callback( select ) ];
				return mockUseSelectSnapshots[ 0 ];
			},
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
	} ),
	{ virtual: true }
);

const FormPageHeadingPanel =
	require( '../../src/js/editor/blocks/FormPageHeadingPanel.js' ).default;
const {
	getManagedPageHeading,
	headingTextForControl,
	selectPageHeadingPanelState,
} = require( '../../src/js/editor/blocks/FormPageHeadingPanel.js' );

const heading = ( clientId, level = 2, content = '' ) => ( {
	clientId,
	name: 'core/heading',
	attributes: { level, content },
	innerBlocks: [],
} );

const paragraph = ( clientId = 'paragraph' ) => ( {
	clientId,
	name: 'core/paragraph',
	attributes: { content: '' },
	innerBlocks: [],
} );

const renderPanel = () => {
	const container = document.createElement( 'div' );
	document.body.appendChild( container );
	const root = createRoot( container );
	const rerender = () =>
		act( () => {
			root.render(
				React.createElement( FormPageHeadingPanel, {
					clientId: 'page-root',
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

const changeInput = ( input, value ) => {
	Object.getOwnPropertyDescriptor(
		window.HTMLInputElement.prototype,
		'value'
	).set.call( input, value );
	input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
};

beforeEach( () => {
	mockChildren = [ heading( 'heading-1', 2, 'Page title' ) ];
	mockCanInsert = true;
	mockCanEdit = {};
	mockCanRemove = {};
	mockUseSelectSnapshots = [];
	mockCreatedBlock = 0;
	mockInsertBlock.mockReset();
	mockRemoveBlock.mockReset();
	mockUpdateBlockAttributes.mockReset();
	mockSpeak.mockReset();
} );

describe( 'Form Page managed heading model', () => {
	it( 'recognizes only an H2 at direct child index zero', () => {
		expect( getManagedPageHeading( mockChildren )?.clientId ).toBe(
			'heading-1'
		);
		expect(
			getManagedPageHeading( [
				paragraph(),
				heading( 'later-heading', 2, 'Later' ),
			] )
		).toBeNull();
		expect(
			getManagedPageHeading( [ heading( 'heading-3', 3, 'Title' ) ] )
		).toBeNull();
		expect( getManagedPageHeading( [] ) ).toBeNull();
	} );

	it( 'presents RichText markup as plain text and preserves empty text', () => {
		expect(
			headingTextForControl(
				'<strong>Page</strong> <a href="#">title</a>'
			)
		).toBe( 'Page title' );
		expect( headingTextForControl( '' ) ).toBe( '' );
	} );

	it( 'keeps the heading reference stable until the first child changes', () => {
		const store = {
			getBlocks: () => mockChildren,
			canInsertBlockType: () => true,
			canEditBlock: () => true,
			canRemoveBlock: () => true,
		};
		const select = () => store;
		const first = selectPageHeadingPanelState( select, 'page-root' );
		const unchanged = selectPageHeadingPanelState( select, 'page-root' );

		expect( unchanged.heading ).toBe( first.heading );
		expect( unchanged ).toEqual( first );

		mockChildren = [ heading( 'heading-1', 2, 'Changed title' ) ];
		const changed = selectPageHeadingPanelState( select, 'page-root' );

		expect( changed.heading ).not.toBe( first.heading );
		expect( changed.heading.attributes.content ).toBe( 'Changed title' );
	} );
} );

describe( 'FormPageHeadingPanel', () => {
	it( 'keeps the selected heading stable across identical store reads', () => {
		const view = renderPanel();

		expect( mockUseSelectSnapshots ).toHaveLength( 2 );
		expect( mockUseSelectSnapshots[ 1 ].heading ).toBe(
			mockUseSelectSnapshots[ 0 ].heading
		);
		view.unmount();
	} );

	it( 'shows a changed first-child heading on the next store update', () => {
		const view = renderPanel();
		const textInput = view.container.querySelector(
			'input[aria-label="Text"]'
		);

		expect( textInput.value ).toBe( 'Page title' );

		mockChildren = [ heading( 'heading-1', 2, 'Changed title' ) ];
		view.rerender();

		expect( textInput.value ).toBe( 'Changed title' );
		view.unmount();
	} );

	it( 'shows the managed heading and updates its content', () => {
		mockChildren = [
			heading( 'heading-1', 2, '<strong>Page</strong> title' ),
		];
		const view = renderPanel();
		const checkbox = view.container.querySelector(
			'input[aria-label="Heading"]'
		);
		const textInput = view.container.querySelector(
			'input[aria-label="Text"]'
		);

		expect( checkbox.checked ).toBe( true );
		expect( textInput.value ).toBe( 'Page title' );
		expect( mockUpdateBlockAttributes ).not.toHaveBeenCalled();

		act( () => changeInput( textInput, 'Updated title' ) );
		expect( mockUpdateBlockAttributes ).toHaveBeenCalledWith( 'heading-1', {
			content: 'Updated title',
		} );

		act( () => changeInput( textInput, '' ) );
		expect( mockUpdateBlockAttributes ).toHaveBeenCalledWith( 'heading-1', {
			content: '',
		} );

		view.unmount();
	} );

	it( 'inserts an empty H2 at child index zero', () => {
		mockChildren = [ paragraph() ];
		const view = renderPanel();
		const checkbox = view.container.querySelector(
			'input[aria-label="Heading"]'
		);
		const textInput = view.container.querySelector(
			'input[aria-label="Text"]'
		);

		expect( checkbox.checked ).toBe( false );
		expect( textInput.value ).toBe( '' );
		expect( textInput.disabled ).toBe( true );

		act( () => checkbox.click() );
		expect( mockInsertBlock ).toHaveBeenCalledWith(
			expect.objectContaining( {
				name: 'core/heading',
				attributes: {
					level: 2,
					placeholder: 'Form Page Title',
				},
			} ),
			0,
			'page-root',
			false
		);
		expect( mockSpeak ).toHaveBeenCalledWith( 'Heading added.', 'polite' );

		view.unmount();
	} );

	it( 'removes only the managed first-child H2', () => {
		mockChildren = [
			heading( 'managed', 2, 'Managed' ),
			heading( 'ordinary', 2, 'Ordinary' ),
		];
		const view = renderPanel();

		act( () =>
			view.container
				.querySelector( 'input[aria-label="Heading"]' )
				.click()
		);
		expect( mockRemoveBlock ).toHaveBeenCalledWith( 'managed', false );
		expect( mockRemoveBlock ).not.toHaveBeenCalledWith( 'ordinary', false );
		expect( mockSpeak ).toHaveBeenCalledWith(
			'Heading removed.',
			'polite'
		);

		view.unmount();
	} );

	it( 'does not adopt later or nested headings', () => {
		mockChildren = [
			paragraph(),
			{
				clientId: 'group',
				name: 'core/group',
				attributes: {},
				innerBlocks: [ heading( 'nested', 2, 'Nested' ) ],
			},
			heading( 'later', 2, 'Later' ),
		];
		const view = renderPanel();

		expect(
			view.container.querySelector( 'input[aria-label="Heading"]' )
				.checked
		).toBe( false );
		expect(
			view.container.querySelector( 'input[aria-label="Text"]' ).disabled
		).toBe( true );

		view.unmount();
	} );

	it( 'respects insert, remove, and edit permissions', () => {
		mockChildren = [ paragraph() ];
		mockCanInsert = false;
		let view = renderPanel();
		expect(
			view.container.querySelector( 'input[aria-label="Heading"]' )
				.disabled
		).toBe( true );
		view.unmount();

		mockChildren = [ heading( 'locked-heading', 2, 'Locked' ) ];
		mockCanRemove = { 'locked-heading': false };
		mockCanEdit = { 'locked-heading': false };
		view = renderPanel();
		expect(
			view.container.querySelector( 'input[aria-label="Heading"]' )
				.disabled
		).toBe( true );
		expect(
			view.container.querySelector( 'input[aria-label="Text"]' ).disabled
		).toBe( true );
		view.unmount();
	} );

	it( 'returns focus to the checkbox after a child mutation', () => {
		const view = renderPanel();
		const checkbox = view.container.querySelector(
			'input[aria-label="Heading"]'
		);

		act( () => checkbox.click() );
		mockChildren = [ paragraph() ];
		view.rerender();

		expect( document.activeElement ).toBe(
			view.container.querySelector( 'input[aria-label="Heading"]' )
		);
		view.unmount();
	} );
} );
