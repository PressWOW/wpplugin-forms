const React = require( 'react' );
const { speak } = require( '@wordpress/a11y' );
const data = require( '@wordpress/data' );
const { changeValue, click, mount } = require( './helpers/render-react' );

const {
	default: FormPageHeadingPanel,
	getManagedPageHeading,
	headingTextForControl,
	selectPageHeadingPanelState,
} = require( '../../src/js/editor/blocks/FormPageHeadingPanel.js' );

const h = ( clientId, level = 2, content = '' ) => ( {
	clientId,
	name: 'core/heading',
	attributes: { level, content },
	innerBlocks: [],
} );

const p = ( clientId = 'paragraph' ) => ( {
	clientId,
	name: 'core/paragraph',
	attributes: { content: '' },
	innerBlocks: [],
} );

const inputByLabel = ( container, label ) =>
	container.querySelector( `input[aria-label="${ label }"]` );

let mockChildren;
let mockCanInsert;
let mockCanEdit;
let mockCanRemove;
let insertBlock;
let removeBlock;
let updateBlockAttributes;

const renderPanel = () => {
	const el = () =>
		React.createElement( FormPageHeadingPanel, { clientId: 'page-root' } );
	const view = mount( el() );
	return { ...view, rerender: () => view.rerender( el() ) };
};

beforeEach( () => {
	mockChildren = [ h( 'heading-1', 2, 'Page title' ) ];
	mockCanInsert = true;
	mockCanEdit = {};
	mockCanRemove = {};
	insertBlock = jest.fn();
	removeBlock = jest.fn();
	updateBlockAttributes = jest.fn();
	data.__setStores( {
		'core/block-editor': {
			getBlocks: () => mockChildren,
			canInsertBlockType: () => mockCanInsert,
			canEditBlock: ( id ) => mockCanEdit[ id ] ?? true,
			canRemoveBlock: ( id ) => mockCanRemove[ id ] ?? true,
		},
	} );
	data.__setDispatchers( {
		'core/block-editor': {
			insertBlock,
			removeBlock,
			updateBlockAttributes,
		},
	} );
} );

describe( 'Form Page managed heading model', () => {
	it( 'recognizes only an H2 at child index zero and strips RichText markup', () => {
		expect( getManagedPageHeading( mockChildren )?.clientId ).toBe(
			'heading-1'
		);
		expect(
			getManagedPageHeading( [ p(), h( 'later', 2, 'Later' ) ] )
		).toBeNull();
		expect( getManagedPageHeading( [ h( 'h3', 3, 'Title' ) ] ) ).toBeNull();
		expect( getManagedPageHeading( [] ) ).toBeNull();

		expect(
			headingTextForControl(
				'<strong>Page</strong> <a href="#">title</a>'
			)
		).toBe( 'Page title' );
		expect( headingTextForControl( '' ) ).toBe( '' );
	} );

	it( 'keeps the heading reference stable until the first child changes', () => {
		const first = selectPageHeadingPanelState( data.select, 'page-root' );
		const unchanged = selectPageHeadingPanelState(
			data.select,
			'page-root'
		);
		expect( unchanged.heading ).toBe( first.heading );
		expect( unchanged ).toEqual( first );

		mockChildren = [ h( 'heading-1', 2, 'Changed title' ) ];
		const changed = selectPageHeadingPanelState( data.select, 'page-root' );
		expect( changed.heading ).not.toBe( first.heading );
		expect( changed.heading.attributes.content ).toBe( 'Changed title' );
	} );
} );

describe( 'FormPageHeadingPanel', () => {
	it( 'keeps selected heading stable across reads and syncs store updates', () => {
		const snapshots = [];
		data.useSelect.mockImplementation( ( cb ) => {
			snapshots.push( cb( data.select ), cb( data.select ) );
			return snapshots[ snapshots.length - 2 ];
		} );
		const view = renderPanel();
		expect( snapshots[ 1 ].heading ).toBe( snapshots[ 0 ].heading );

		const textInput = inputByLabel( view.container, 'Text' );
		expect( textInput.value ).toBe( 'Page title' );
		mockChildren = [ h( 'heading-1', 2, 'Changed title' ) ];
		view.rerender();
		expect( textInput.value ).toBe( 'Changed title' );
	} );

	it( 'shows the managed heading and updates its content', () => {
		mockChildren = [ h( 'heading-1', 2, '<strong>Page</strong> title' ) ];
		const { container } = renderPanel();
		const textInput = inputByLabel( container, 'Text' );

		expect( inputByLabel( container, 'Heading' ).checked ).toBe( true );
		expect( textInput.value ).toBe( 'Page title' );
		expect( updateBlockAttributes ).not.toHaveBeenCalled();

		changeValue( textInput, 'Updated title' );
		expect( updateBlockAttributes ).toHaveBeenCalledWith( 'heading-1', {
			content: 'Updated title',
		} );
		changeValue( textInput, '' );
		expect( updateBlockAttributes ).toHaveBeenCalledWith( 'heading-1', {
			content: '',
		} );
	} );

	it( 'inserts an empty H2 at index zero and ignores later or nested headings', () => {
		mockChildren = [
			p(),
			{
				clientId: 'group',
				name: 'core/group',
				attributes: {},
				innerBlocks: [ h( 'nested', 2, 'Nested' ) ],
			},
			h( 'later', 2, 'Later' ),
		];
		const { container } = renderPanel();
		const checkbox = inputByLabel( container, 'Heading' );
		const textInput = inputByLabel( container, 'Text' );

		expect( checkbox.checked ).toBe( false );
		expect( textInput.value ).toBe( '' );
		expect( textInput.disabled ).toBe( true );

		click( checkbox );
		expect( insertBlock ).toHaveBeenCalledWith(
			expect.objectContaining( {
				name: 'core/heading',
				attributes: expect.objectContaining( { level: 2 } ),
			} ),
			0,
			'page-root',
			false
		);
		expect( speak ).toHaveBeenCalledWith( expect.any( String ), 'polite' );
	} );

	it( 'removes only the managed first-child H2 and returns focus to the checkbox', () => {
		mockChildren = [
			h( 'managed', 2, 'Managed' ),
			h( 'ordinary', 2, 'Ordinary' ),
		];
		const view = renderPanel();

		click( inputByLabel( view.container, 'Heading' ) );
		expect( removeBlock ).toHaveBeenCalledWith( 'managed', false );
		expect( removeBlock ).not.toHaveBeenCalledWith( 'ordinary', false );
		expect( speak ).toHaveBeenCalledWith( expect.any( String ), 'polite' );

		mockChildren = [ p() ];
		view.rerender();
		expect( document.activeElement ).toBe(
			inputByLabel( view.container, 'Heading' )
		);
	} );

	it( 'respects insert, remove, and edit permissions', () => {
		mockChildren = [ p() ];
		mockCanInsert = false;
		const view = renderPanel();
		expect( inputByLabel( view.container, 'Heading' ).disabled ).toBe(
			true
		);

		mockChildren = [ h( 'locked', 2, 'Locked' ) ];
		mockCanRemove = { locked: false };
		mockCanEdit = { locked: false };
		view.rerender();
		expect( inputByLabel( view.container, 'Heading' ).disabled ).toBe(
			true
		);
		expect( inputByLabel( view.container, 'Text' ).disabled ).toBe( true );
	} );
} );
