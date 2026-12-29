const React = require( 'react' );
const data = require( '@wordpress/data' );
const { registerPlugin } = require( '@wordpress/plugins' );
const { mount } = require( './helpers/render-react' );

const {
	StableEmbedIdentities,
} = require( '../../src/js/editor/blocks/persist-embed-identities' );

const registrationCall = registerPlugin.mock.calls[ 0 ];
const EMBED = '00000000-0000-4000-8000-000000000001';
const COPY = '00000000-0000-4000-8000-000000000002';
const ACT = '00000000-0000-4000-8000-000000000010';
const ACT_COPY = '00000000-0000-4000-8000-000000000011';

const embed = ( clientId, embedId, actionId = ACT ) => ( {
	name: 'pwforms/form',
	clientId,
	attributes: {
		formId: 7,
		embedId,
		overrideActions: true,
		actions: [ { id: actionId, type: 'fixture', settings: {} } ],
	},
	innerBlocks: [],
} );

describe( 'embed identity persistence', () => {
	let mockBlocks;
	let updateBlockAttributes;
	let markNotPersistent;

	beforeEach( () => {
		mockBlocks = [];
		updateBlockAttributes = jest.fn();
		markNotPersistent = jest.fn();
		jest.spyOn( globalThis.crypto, 'randomUUID' ).mockReturnValue( COPY );
		data.__setStores( {
			'core/block-editor': { getBlocks: () => mockBlocks },
		} );
		data.__setDispatchers( {
			'core/block-editor': {
				updateBlockAttributes,
				__unstableMarkNextChangeAsNotPersistent: markNotPersistent,
			},
		} );
	} );

	afterEach( () => jest.restoreAllMocks() );

	it( 'registers one editor-wide identity owner', () => {
		expect( registrationCall ).toEqual( [
			'pwforms-stable-embed-identities',
			expect.objectContaining( { render: StableEmbedIdentities } ),
		] );
	} );

	it( 'repairs a copied embed with one unique-by-block update action', () => {
		mockBlocks = [ embed( 'source', EMBED ) ];
		const view = mount( React.createElement( StableEmbedIdentities ) );
		expect( updateBlockAttributes ).not.toHaveBeenCalled();

		globalThis.crypto.randomUUID
			.mockReturnValueOnce( COPY )
			.mockReturnValueOnce( ACT_COPY );
		mockBlocks = [ embed( 'source', EMBED ), embed( 'copy', EMBED ) ];
		view.rerender( React.createElement( StableEmbedIdentities ) );

		expect( updateBlockAttributes ).toHaveBeenCalledTimes( 1 );
		expect( markNotPersistent ).toHaveBeenCalledTimes( 1 );
		expect( updateBlockAttributes ).toHaveBeenCalledWith(
			[ 'copy' ],
			{
				copy: {
					embedId: COPY,
					actions: [
						{ id: ACT_COPY, type: 'fixture', settings: {} },
					],
				},
			},
			{ uniqueByBlock: true }
		);
	} );

	it( 'ignores an empty hydration tick and preserves persisted action identities', () => {
		const view = mount( React.createElement( StableEmbedIdentities ) );
		mockBlocks = [ embed( 'persisted', EMBED ) ];
		view.rerender( React.createElement( StableEmbedIdentities ) );
		expect( updateBlockAttributes ).not.toHaveBeenCalled();
		expect( markNotPersistent ).not.toHaveBeenCalled();
	} );

	it( 'migrates a missing embed ID on hydration without changing action IDs', () => {
		mockBlocks = [ embed( 'legacy', '' ) ];
		mount( React.createElement( StableEmbedIdentities ) );
		expect( updateBlockAttributes ).toHaveBeenCalledWith(
			[ 'legacy' ],
			{ legacy: { embedId: COPY } },
			{ uniqueByBlock: true }
		);
	} );
} );
