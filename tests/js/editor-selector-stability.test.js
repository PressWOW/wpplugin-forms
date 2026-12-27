/**
 * Stable Gutenberg selector projection tests.
 *
 * @package
 */

const {
	EMPTY_EDITOR_BLOCKS,
	createEditorBlocksSelector,
	createFormMetaSelector,
	createProjectedEditorBlocksSelector,
} = require( '../../src/js/editor/selector-stability' );

const stores = ( { blocks, meta, postType = 'pwforms_form' } ) => ( store ) => {
	if ( store === 'core/block-editor' ) {
		return { getBlocks: () => blocks };
	}
	if ( store === 'core/editor' ) {
		return {
			getCurrentPostType: () => postType,
			getEditedPostAttribute: () => meta,
		};
	}
	return {};
};

describe( 'editor selector stability', () => {
	test( 'returns one frozen fallback and reuses shallow-equal block snapshots', () => {
		const selector = createEditorBlocksSelector();
		const firstBlock = { clientId: 'one' };
		const firstSelect = stores( {
			blocks: [ firstBlock ],
			meta: {},
		} );
		const first = selector( firstSelect );
		const repeated = selector(
			stores( { blocks: [ firstBlock ], meta: {} } )
		);
		expect( repeated ).toBe( first );

		const changed = selector(
			stores( { blocks: [ { clientId: 'two' } ], meta: {} } )
		);
		expect( changed ).not.toBe( first );
		expect( changed[ 0 ].clientId ).toBe( 'two' );

		const empty = createEditorBlocksSelector();
		expect( empty( stores( { blocks: undefined, meta: {} } ) ) ).toBe(
			EMPTY_EDITOR_BLOCKS
		);
		expect( Object.isFrozen( EMPTY_EDITOR_BLOCKS ) ).toBe( true );
	} );

	test( 'retains structurally equal projections and detects nested block edits', () => {
		const project = jest.fn( ( blocks ) =>
			blocks.map( ( block ) => ( {
				clientId: block.clientId,
				label: block.attributes?.label || '',
			} ) )
		);
		const selector = createProjectedEditorBlocksSelector( project );
		const block = { clientId: 'one', attributes: { label: 'Original' } };
		const first = selector( stores( { blocks: [ block ], meta: {} } ) );
		const repeated = selector(
			stores( { blocks: [ block ], meta: {} } )
		);
		expect( repeated ).toBe( first );

		block.attributes.label = 'Renamed';
		const renamed = selector( stores( { blocks: [ block ], meta: {} } ) );
		expect( renamed ).not.toBe( first );
		expect( renamed[ 0 ].label ).toBe( 'Renamed' );

		const changed = selector(
			stores( { blocks: [ { clientId: 'two' } ], meta: {} } )
		);
		expect( changed ).toEqual( [ { clientId: 'two', label: '' } ] );
		expect( project ).toHaveBeenCalledTimes( 4 );
	} );

	test( 'reuses shallow-equal meta projections and refreshes changed values', () => {
		const selector = createFormMetaSelector();
		const first = selector(
			stores( { blocks: [], meta: { actions: [ 'one' ] } } )
		);
		const repeated = selector(
			stores( { blocks: [], meta: { actions: first.meta.actions } } )
		);
		expect( repeated ).toBe( first );

		const changed = selector(
			stores( { blocks: [], meta: { actions: [ 'two' ] } } )
		);
		expect( changed ).not.toBe( first );
		expect( changed.meta.actions ).toEqual( [ 'two' ] );
	} );
} );
