/**
 * Gutenberg history contract for automatic form-document reconciliation.
 *
 * @package
 */

const React = require( 'react' );
const { act } = React;
const { createRoot } = require( 'react-dom/client' );

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const mockUpdateBlockAttributes = jest.fn();
const mockMarkNextChangeAsNotPersistent = jest.fn();
const mockRegisterPlugin = jest.fn();
let mockBlocks = [];
let mockHasEditorUndo = false;
let mockHasEditorRedo = false;

jest.mock(
	'@wordpress/data',
	() => ( {
		useDispatch: () => ( {
			updateBlockAttributes: mockUpdateBlockAttributes,
			__unstableMarkNextChangeAsNotPersistent:
				mockMarkNextChangeAsNotPersistent,
		} ),
		useSelect: ( selector ) =>
			selector( ( store ) => {
				if ( store === 'core/editor' ) {
					return {
						getCurrentPostType: () => 'pwforms_form',
						hasEditorUndo: () => mockHasEditorUndo,
						hasEditorRedo: () => mockHasEditorRedo,
					};
				}
				return { getBlocks: () => mockBlocks };
			} ),
	} ),
	{ virtual: true }
);
jest.mock(
	'@wordpress/plugins',
	() => ( { registerPlugin: mockRegisterPlugin } ),
	{ virtual: true }
);

require( '../../src/js/editor/field-keys/persist-field-keys' );
const StableFieldIdentities = mockRegisterPlugin.mock.calls[ 0 ][ 1 ].render;

describe( 'form document persistence history', () => {
	let container;
	let root;

	beforeEach( () => {
		mockBlocks = [];
		mockHasEditorUndo = false;
		mockHasEditorRedo = false;
		mockUpdateBlockAttributes.mockReset();
		mockMarkNextChangeAsNotPersistent.mockReset();
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
	} );

	it( 'uses history ignore during initial hydration without undo history', () => {
		mockBlocks = [
			{
				clientId: 'page',
				name: 'pwforms/page',
				attributes: {},
				innerBlocks: [],
			},
		];

		act( () =>
			root.render( React.createElement( StableFieldIdentities ) )
		);

		expect( mockMarkNextChangeAsNotPersistent ).toHaveBeenCalledTimes( 1 );
		expect( mockMarkNextChangeAsNotPersistent ).toHaveBeenCalledWith( {
			history: 'ignore',
		} );
		expect( mockUpdateBlockAttributes ).toHaveBeenCalledWith(
			[ 'page' ],
			{ page: { pageIndex: 0 } },
			{ uniqueByBlock: true }
		);
	} );

	it( 'uses history ignore when redo history exists and merges during authored edits', () => {
		mockHasEditorUndo = true;
		mockHasEditorRedo = false;
		mockBlocks = [
			{
				clientId: 'page-merge',
				name: 'pwforms/page',
				attributes: {},
				innerBlocks: [],
			},
		];

		act( () =>
			root.render( React.createElement( StableFieldIdentities ) )
		);

		expect( mockMarkNextChangeAsNotPersistent ).toHaveBeenLastCalledWith(
			undefined
		);

		mockHasEditorRedo = true;
		mockBlocks = [
			{
				clientId: 'page-redo',
				name: 'pwforms/page',
				attributes: {},
				innerBlocks: [],
			},
		];

		act( () =>
			root.render( React.createElement( StableFieldIdentities ) )
		);

		expect( mockMarkNextChangeAsNotPersistent ).toHaveBeenLastCalledWith( {
			history: 'ignore',
		} );
	} );
} );
