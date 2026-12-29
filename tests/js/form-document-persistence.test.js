const React = require( 'react' );
const data = require( '@wordpress/data' );
const { registerPlugin } = require( '@wordpress/plugins' );
const { mount } = require( './helpers/render-react' );

require( '../../src/js/editor/field-keys/persist-field-keys' );
const StableFieldIdentities = registerPlugin.mock.calls[ 0 ][ 1 ].render;

const pageBlock = ( clientId ) => ( {
	clientId,
	name: 'pwforms/page',
	attributes: {},
	innerBlocks: [],
} );

describe( 'form document persistence history', () => {
	let mockBlocks;
	let hasEditorUndo;
	let hasEditorRedo;
	let updateBlockAttributes;
	let markNotPersistent;

	beforeEach( () => {
		mockBlocks = [];
		hasEditorUndo = false;
		hasEditorRedo = false;
		updateBlockAttributes = jest.fn();
		markNotPersistent = jest.fn();
		data.__setStores( {
			'core/block-editor': { getBlocks: () => mockBlocks },
			'core/editor': {
				getCurrentPostType: () => 'pwforms_form',
				hasEditorUndo: () => hasEditorUndo,
				hasEditorRedo: () => hasEditorRedo,
			},
		} );
		data.__setDispatchers( {
			'core/block-editor': {
				updateBlockAttributes,
				__unstableMarkNextChangeAsNotPersistent: markNotPersistent,
			},
		} );
	} );

	it( 'uses history ignore during initial hydration without undo history', () => {
		mockBlocks = [ pageBlock( 'page' ) ];
		mount( React.createElement( StableFieldIdentities ) );

		expect( markNotPersistent ).toHaveBeenCalledTimes( 1 );
		expect( markNotPersistent ).toHaveBeenCalledWith( {
			history: 'ignore',
		} );
		expect( updateBlockAttributes ).toHaveBeenCalledWith(
			[ 'page' ],
			{ page: { pageIndex: 0 } },
			{ uniqueByBlock: true }
		);
	} );

	it( 'uses history ignore when redo history exists and merges during authored edits', () => {
		hasEditorUndo = true;
		mockBlocks = [ pageBlock( 'page-merge' ) ];
		const view = mount( React.createElement( StableFieldIdentities ) );
		expect( markNotPersistent ).toHaveBeenLastCalledWith( undefined );

		hasEditorRedo = true;
		mockBlocks = [ pageBlock( 'page-redo' ) ];
		view.rerender( React.createElement( StableFieldIdentities ) );
		expect( markNotPersistent ).toHaveBeenLastCalledWith( {
			history: 'ignore',
		} );
	} );
} );
