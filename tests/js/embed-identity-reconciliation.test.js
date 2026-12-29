const {
	embedIdentityTransaction,
	flattenFormEmbeds,
	isEmbedId,
	reconcileEmbedIdentities,
} = require( '../../src/js/editor/blocks/embed-identities' );

const uuid = ( n ) =>
	`00000000-0000-4000-8000-${ String( n ).padStart( 12, '0' ) }`;

const embed = ( clientId, embedId, extra = {} ) => ( {
	name: 'pwforms/form',
	clientId,
	attributes: {
		formId: 7,
		...( embedId === undefined ? {} : { embedId } ),
		...extra,
	},
	innerBlocks: [],
} );

const withAction = ( clientId, embedId, actionId ) =>
	embed( clientId, embedId, {
		overrideActions: true,
		actions: [
			{
				id: actionId,
				type: 'fixture',
				settings: { dependency: { actionId } },
			},
		],
	} );

const group = ( clientId, innerBlocks ) => ( {
	name: 'core/group',
	clientId,
	attributes: {},
	innerBlocks,
} );

describe( 'form embed identity reconciliation', () => {
	it.each( [
		[ uuid( 1 ), true ],
		[ uuid( 1 ).toUpperCase(), true ],
		[ 'not-an-identity', false ],
		[ '00000000-0000-3000-8000-000000000001', false ],
	] )( 'validates canonical UUID v4 identity %s -> %s', ( value, valid ) => {
		expect( isEmbedId( value ) ).toBe( valid );
	} );

	it( 'flattens nested placements and migrates legacy/malformed IDs in document order', () => {
		const nested = [
			embed( 'a', uuid( 1 ) ),
			group( 'outer', [
				embed( 'b', uuid( 2 ) ),
				group( 'inner', [ embed( 'c', uuid( 3 ) ) ] ),
			] ),
		];
		expect(
			flattenFormEmbeds( nested ).map( ( b ) => b.clientId )
		).toEqual( [ 'a', 'b', 'c' ] );

		const ids = [ uuid( 10 ), uuid( 11 ) ];
		expect(
			reconcileEmbedIdentities(
				[
					embed( 'legacy' ),
					group( 'nested', [ embed( 'malformed', 'bad' ) ] ),
				],
				[],
				() => ids.shift()
			)
		).toEqual( [
			{ clientId: 'legacy', attributes: { embedId: uuid( 10 ) } },
			{ clientId: 'malformed', attributes: { embedId: uuid( 11 ) } },
		] );
	} );

	it( 'preserves identities across reorder/insert and preserves prior owners on duplicates', () => {
		const before = [ embed( 'a', uuid( 1 ) ), embed( 'b', uuid( 2 ) ) ];
		expect(
			reconcileEmbedIdentities(
				[ embed( 'ins', uuid( 3 ) ), before[ 1 ], before[ 0 ] ],
				before
			)
		).toEqual( [] );

		expect(
			reconcileEmbedIdentities(
				[ embed( 'copy', uuid( 1 ) ), embed( 'source', uuid( 1 ) ) ],
				[ embed( 'source', uuid( 1 ) ) ],
				() => uuid( 2 )
			)
		).toEqual( [
			{ clientId: 'copy', attributes: { embedId: uuid( 2 ) } },
		] );

		expect(
			reconcileEmbedIdentities(
				[
					embed( 'old-copy', uuid( 1 ) ),
					embed( 'source', uuid( 1 ) ),
				],
				[
					embed( 'source', uuid( 1 ) ),
					embed( 'old-copy', uuid( 1 ) ),
				],
				() => uuid( 2 )
			)
		).toEqual( [
			{ clientId: 'old-copy', attributes: { embedId: uuid( 2 ) } },
		] );
	} );

	it( 'regenerates copied action identities and typed references atomically', () => {
		const before = [ withAction( 'source', uuid( 1 ), uuid( 20 ) ) ];
		const ids = [ uuid( 2 ), uuid( 21 ) ];
		expect(
			reconcileEmbedIdentities(
				[ ...before, withAction( 'copy', uuid( 1 ), uuid( 20 ) ) ],
				before,
				() => ids.shift()
			)
		).toEqual( [
			{
				clientId: 'copy',
				attributes: {
					embedId: uuid( 2 ),
					actions: [
						{
							id: uuid( 21 ),
							type: 'fixture',
							settings: { dependency: { actionId: uuid( 21 ) } },
						},
					],
				},
			},
		] );
	} );

	it( 'regenerates forest-wide copies, retries colliding factories, and builds one transaction', () => {
		const before = [
			group( 'src', [
				embed( 'src-a', uuid( 1 ) ),
				embed( 'src-b', uuid( 2 ) ),
			] ),
		];
		const copyIds = [ uuid( 3 ), uuid( 4 ) ];
		expect(
			reconcileEmbedIdentities(
				[
					...before,
					group( 'copy', [
						embed( 'copy-a', uuid( 1 ) ),
						embed( 'copy-b', uuid( 2 ) ),
					] ),
				],
				before,
				() => copyIds.shift()
			)
		).toEqual( [
			{ clientId: 'copy-a', attributes: { embedId: uuid( 3 ) } },
			{ clientId: 'copy-b', attributes: { embedId: uuid( 4 ) } },
		] );

		const retryIds = [ uuid( 1 ), 'invalid', uuid( 2 ) ];
		expect(
			reconcileEmbedIdentities(
				[ embed( 'src', uuid( 1 ) ), embed( 'legacy' ) ],
				[],
				() => retryIds.shift()
			)
		).toEqual( [
			{ clientId: 'legacy', attributes: { embedId: uuid( 2 ) } },
		] );

		const txIds = [ uuid( 1 ), uuid( 2 ) ];
		expect(
			embedIdentityTransaction( [ embed( 'a' ), embed( 'b' ) ], [], () =>
				txIds.shift()
			)
		).toEqual( {
			clientIds: [ 'a', 'b' ],
			attributes: {
				a: { embedId: uuid( 1 ) },
				b: { embedId: uuid( 2 ) },
			},
		} );
	} );
} );
