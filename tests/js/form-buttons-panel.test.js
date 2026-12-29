const React = require( 'react' );
const { speak } = require( '@wordpress/a11y' );
const data = require( '@wordpress/data' );
const { changeValue, click, mount } = require( './helpers/render-react' );

const {
	default: FormButtonsPanel,
	createButtonsPanelSelector,
} = require( '../../src/js/editor/blocks/FormButtonsPanel.js' );
const {
	BUTTON_PANEL_ACTIONS,
	buttonTextForControl,
	normalizeButtonAction,
} = require( '../../src/js/editor/blocks/button-actions.js' );

const btn = ( clientId, action, text ) => ( {
	clientId,
	name: 'pwforms/button',
	attributes: { action, text },
} );

const byLabel = ( container, label ) =>
	container.querySelector( `[aria-label="${ label }"]` );

let mockChildren;
let mockCanInsert;
let mockCanEdit;
let mockCanRemove;
let insertBlock;
let replaceInnerBlocks;
let updateBlockAttributes;

const renderPanel = () => {
	const el = () =>
		React.createElement( FormButtonsPanel, { clientId: 'buttons-root' } );
	const view = mount( el() );
	return { ...view, rerender: () => view.rerender( el() ) };
};

beforeEach( () => {
	mockChildren = [
		btn( 'submit-1', 'submit', 'Send' ),
		btn( 'next-1', 'next', 'Continue' ),
		btn( 'next-2', 'next', 'Skip' ),
	];
	mockCanInsert = true;
	mockCanEdit = {};
	mockCanRemove = {};
	insertBlock = jest.fn();
	replaceInnerBlocks = jest.fn();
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
			replaceInnerBlocks,
			updateBlockAttributes,
		},
	} );
} );

describe( 'button action model', () => {
	it( 'uses parent-panel order, normalizes unknown actions, and strips RichText markup', () => {
		expect( BUTTON_PANEL_ACTIONS.map( ( a ) => a.value ) ).toEqual( [
			'previous',
			'next',
			'submit',
			'reset',
		] );
		expect( normalizeButtonAction( 'next' ) ).toBe( 'next' );
		expect( normalizeButtonAction( 'unknown' ) ).toBe( 'submit' );
		expect( buttonTextForControl( '<strong>Send</strong> now' ) ).toBe(
			'Send now'
		);
		expect( buttonTextForControl( '' ) ).toBe( '' );
	} );
} );

describe( 'FormButtonsPanel', () => {
	it( 'represents duplicates independently and updates their labels', () => {
		const { container } = renderPanel();

		expect(
			container.querySelectorAll( 'input[type="checkbox"]' )
		).toHaveLength( 5 );
		expect( byLabel( container, 'Next button 1' ) ).not.toBeNull();
		expect( byLabel( container, 'Next button 2' ) ).not.toBeNull();

		const labelInput = byLabel( container, 'Label 1' );
		changeValue( labelInput, 'Continue later' );
		expect( updateBlockAttributes ).toHaveBeenCalledWith( 'next-1', {
			text: 'Continue later',
		} );
		changeValue( labelInput, '' );
		expect( updateBlockAttributes ).toHaveBeenCalledWith( 'next-1', {
			text: '',
		} );
	} );

	it( 'appends a fresh button without changing parent selection and focuses it', () => {
		insertBlock.mockImplementation( ( created ) => {
			mockChildren = [
				...mockChildren,
				{ ...created, clientId: 'created-1' },
			];
		} );
		const view = renderPanel();

		click( byLabel( view.container, 'Reset button' ) );
		expect( insertBlock ).toHaveBeenCalledWith(
			expect.objectContaining( {
				name: 'pwforms/button',
				attributes: { action: 'reset', text: 'Reset' },
			} ),
			3,
			'buttons-root',
			false
		);
		expect( speak ).toHaveBeenCalledWith(
			expect.stringContaining( 'Reset' ),
			'polite'
		);

		view.rerender();
		expect( document.activeElement.getAttribute( 'aria-label' ) ).toBe(
			'Reset button'
		);
	} );

	it( 'removes only the selected duplicate, focuses the survivor, and handles removing the last button', () => {
		replaceInnerBlocks.mockImplementation( ( _rootId, remaining ) => {
			mockChildren = remaining;
		} );
		const view = renderPanel();

		click( byLabel( view.container, 'Next button 2' ) );
		expect( replaceInnerBlocks ).toHaveBeenCalledWith(
			'buttons-root',
			[
				btn( 'submit-1', 'submit', 'Send' ),
				btn( 'next-1', 'next', 'Continue' ),
			],
			false
		);
		expect( speak ).toHaveBeenCalledWith(
			expect.stringContaining( 'Next' ),
			'polite'
		);
		view.rerender();
		expect( document.activeElement.getAttribute( 'aria-label' ) ).toBe(
			'Next button'
		);

		mockChildren = [ btn( 'submit-1', 'submit', 'Send' ) ];
		view.rerender();
		click( byLabel( view.container, 'Submit button' ) );
		expect( replaceInnerBlocks ).toHaveBeenLastCalledWith(
			'buttons-root',
			[],
			false
		);
	} );

	it( 'follows external child text/action changes and regroups without rewriting attributes', () => {
		mockChildren = [
			btn( 'unknown-1', 'unexpected', '<em>Send later</em>' ),
			btn( 'empty-1', 'previous', '' ),
		];
		const view = renderPanel();
		expect( byLabel( view.container, 'Submit button' ).checked ).toBe(
			true
		);
		const values = Array.from(
			view.container.querySelectorAll( 'input[aria-label="Label"]' )
		).map( ( input ) => input.value );
		expect( values ).toEqual(
			expect.arrayContaining( [ '', 'Send later' ] )
		);
		expect( mockChildren[ 0 ].attributes.action ).toBe( 'unexpected' );

		mockChildren = [ btn( 'next-1', 'next', 'Continue' ) ];
		view.rerender();
		expect( byLabel( view.container, 'Next button' ).checked ).toBe( true );
		mockChildren = [ btn( 'next-1', 'previous', 'Continue' ) ];
		view.rerender();
		expect( byLabel( view.container, 'Next button' ).checked ).toBe(
			false
		);
		expect( byLabel( view.container, 'Previous button' ).checked ).toBe(
			true
		);
		expect( updateBlockAttributes ).not.toHaveBeenCalled();
	} );

	it( 'disables controls when block-editor permissions deny the operation', () => {
		mockCanInsert = false;
		mockCanRemove = { 'next-2': false };
		mockCanEdit = { 'next-1': false };
		const { container } = renderPanel();

		for ( const label of [
			'Previous button',
			'Next button 2',
			'Label 1',
			'Label',
		] ) {
			expect( byLabel( container, label ).disabled ).toBe( true );
		}
	} );

	it( 'memoizes button panel snapshots until children or permissions change', () => {
		mockChildren = [ btn( 'next-1', 'next', 'Next' ) ];
		mockCanEdit = { 'next-1': true };
		mockCanRemove = { 'next-1': true };
		const selector = createButtonsPanelSelector( 'buttons-root' );
		const first = selector( data.select );
		const second = selector( data.select );

		expect( second ).toBe( first );
		expect( second.children ).toBe( first.children );

		mockCanRemove = { 'next-1': false };
		const changed = selector( data.select );
		expect( changed ).not.toBe( first );
		expect( changed.children[ 0 ].canRemove ).toBe( false );
	} );
} );
