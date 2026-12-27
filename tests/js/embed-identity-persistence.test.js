/**
 * Gutenberg persistence contract for immutable embed identities.
 *
 * @package
 */

const React = require( 'react' );
const { act } = require( 'react' );
const { createRoot } = require( 'react-dom/client' );

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const mockUpdateBlockAttributes = jest.fn();
const mockMarkNextChangeAsNotPersistent = jest.fn();
const mockRegisterPlugin = jest.fn();
let mockBlocks = [];

jest.mock(
	'@wordpress/data',
	() => ( {
		useDispatch: () => ( {
			updateBlockAttributes: mockUpdateBlockAttributes,
			__unstableMarkNextChangeAsNotPersistent:
				mockMarkNextChangeAsNotPersistent,
		} ),
		useSelect: ( selector ) =>
			selector( () => ( { getBlocks: () => mockBlocks } ) ),
	} ),
	{ virtual: true }
);
jest.mock(
	'@wordpress/plugins',
	() => ( { registerPlugin: mockRegisterPlugin } ),
	{ virtual: true }
);

const {
	StableEmbedIdentities,
} = require( '../../src/js/editor/blocks/persist-embed-identities' );

const EMBED_ID = '00000000-0000-4000-8000-000000000001';
const COPY_ID = '00000000-0000-4000-8000-000000000002';
const ACTION_ID = '00000000-0000-4000-8000-000000000010';
const ACTION_COPY_ID = '00000000-0000-4000-8000-000000000011';

const embed = ( clientId, embedId ) => ( {
	name: 'pwforms/form',
	clientId,
	attributes: { formId: 7, embedId },
	innerBlocks: [],
} );

const embedWithAction = ( clientId, embedId, actionId ) => ( {
	...embed( clientId, embedId ),
	attributes: {
		...embed( clientId, embedId ).attributes,
		overrideActions: true,
		actions: [ { id: actionId, type: 'fixture', settings: {} } ],
	},
} );

describe( 'embed identity persistence', () => {
	let container;
	let root;

	beforeEach( () => {
		mockBlocks = [];
		mockUpdateBlockAttributes.mockReset();
		mockMarkNextChangeAsNotPersistent.mockReset();
		jest.spyOn( globalThis.crypto, 'randomUUID' ).mockReturnValue(
			COPY_ID
		);
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
		jest.restoreAllMocks();
	} );

	it( 'registers one editor-wide identity owner', () => {
		expect( mockRegisterPlugin ).toHaveBeenCalledWith(
			'pwforms-stable-embed-identities',
			expect.objectContaining( { render: StableEmbedIdentities } )
		);
	} );

	it( 'repairs a copied embed with one unique-by-block update action', () => {
		mockBlocks = [ embedWithAction( 'source', EMBED_ID, ACTION_ID ) ];
		act( () => {
			root.render( React.createElement( StableEmbedIdentities ) );
		} );
		expect( mockUpdateBlockAttributes ).not.toHaveBeenCalled();

		globalThis.crypto.randomUUID
			.mockReturnValueOnce( COPY_ID )
			.mockReturnValueOnce( ACTION_COPY_ID );
		mockBlocks = [
			embedWithAction( 'source', EMBED_ID, ACTION_ID ),
			embedWithAction( 'copy', EMBED_ID, ACTION_ID ),
		];
		act( () => {
			root.render( React.createElement( StableEmbedIdentities ) );
		} );

		expect( mockUpdateBlockAttributes ).toHaveBeenCalledTimes( 1 );
		expect( mockMarkNextChangeAsNotPersistent ).toHaveBeenCalledTimes( 1 );
		expect( mockUpdateBlockAttributes ).toHaveBeenCalledWith(
			[ 'copy' ],
			{
				copy: {
					embedId: COPY_ID,
					actions: [
						{
							id: ACTION_COPY_ID,
							type: 'fixture',
							settings: {},
						},
					],
				},
			},
			{ uniqueByBlock: true }
		);
	} );

	it( 'ignores an empty hydration tick before baselining persisted actions', () => {
		act( () => {
			root.render( React.createElement( StableEmbedIdentities ) );
		} );
		expect( mockUpdateBlockAttributes ).not.toHaveBeenCalled();

		mockBlocks = [ embedWithAction( 'persisted', EMBED_ID, ACTION_ID ) ];
		act( () => {
			root.render( React.createElement( StableEmbedIdentities ) );
		} );

		expect( mockUpdateBlockAttributes ).not.toHaveBeenCalled();
		expect( mockMarkNextChangeAsNotPersistent ).not.toHaveBeenCalled();
	} );

	it( 'hydrates persisted action identities without rewriting them', () => {
		const actionId = '00000000-0000-4000-8000-000000000010';
		mockBlocks = [ embedWithAction( 'persisted', EMBED_ID, actionId ) ];

		act( () => {
			root.render( React.createElement( StableEmbedIdentities ) );
		} );

		expect( mockUpdateBlockAttributes ).not.toHaveBeenCalled();
	} );

	it( 'migrates a missing embed ID on hydration without changing action IDs', () => {
		const actionId = '00000000-0000-4000-8000-000000000010';
		mockBlocks = [ embedWithAction( 'legacy', '', actionId ) ];

		act( () => {
			root.render( React.createElement( StableEmbedIdentities ) );
		} );

		expect( mockUpdateBlockAttributes ).toHaveBeenCalledWith(
			[ 'legacy' ],
			{ legacy: { embedId: COPY_ID } },
			{ uniqueByBlock: true }
		);
	} );
} );
