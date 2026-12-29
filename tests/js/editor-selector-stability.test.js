const {
	EMPTY_EDITOR_BLOCKS,
	createEditorBlocksSelector,
	createFormMetaSelector,
	createProjectedEditorBlocksSelector,
} = require( '../../src/js/editor/selector-stability' );

const stores =
	( { blocks, meta = {}, postType = 'pwforms_form' } ) =>
	( store ) => {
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
		const one = { clientId: 'one' };
		const first = selector( stores( { blocks: [ one ] } ) );

		expect( selector( stores( { blocks: [ one ] } ) ) ).toBe( first );
		const changed = selector(
			stores( { blocks: [ { clientId: 'two' } ] } )
		);
		expect( changed ).not.toBe( first );
		expect( changed[ 0 ].clientId ).toBe( 'two' );

		expect(
			createEditorBlocksSelector()( stores( { blocks: undefined } ) )
		).toBe( EMPTY_EDITOR_BLOCKS );
		expect( Object.isFrozen( EMPTY_EDITOR_BLOCKS ) ).toBe( true );
	} );

	test( 'retains structurally equal projections and detects nested block edits', () => {
		const project = jest.fn( ( blocks ) =>
			blocks.map( ( b ) => ( {
				clientId: b.clientId,
				label: b.attributes?.label || '',
			} ) )
		);
		const selector = createProjectedEditorBlocksSelector( project );
		const block = { clientId: 'one', attributes: { label: 'Original' } };
		const first = selector( stores( { blocks: [ block ] } ) );
		expect( selector( stores( { blocks: [ block ] } ) ) ).toBe( first );

		block.attributes.label = 'Renamed';
		const renamed = selector( stores( { blocks: [ block ] } ) );
		expect( renamed ).not.toBe( first );
		expect( renamed[ 0 ].label ).toBe( 'Renamed' );

		expect(
			selector( stores( { blocks: [ { clientId: 'two' } ] } ) )
		).toEqual( [ { clientId: 'two', label: '' } ] );
		expect( project ).toHaveBeenCalledTimes( 4 );
	} );

	test( 'reuses shallow-equal meta projections and refreshes changed values', () => {
		const selector = createFormMetaSelector();
		const first = selector(
			stores( { blocks: [], meta: { actions: [ 'one' ] } } )
		);
		expect(
			selector(
				stores( { blocks: [], meta: { actions: first.meta.actions } } )
			)
		).toBe( first );

		const changed = selector(
			stores( { blocks: [], meta: { actions: [ 'two' ] } } )
		);
		expect( changed ).not.toBe( first );
		expect( changed.meta.actions ).toEqual( [ 'two' ] );
	} );
} );
