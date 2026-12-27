/**
 * Reusable-form embed identity transaction tests.
 *
 * @package
 */

const {
	embedIdentityTransaction,
	flattenFormEmbeds,
	isEmbedId,
	reconcileEmbedIdentities,
} = require( '../../src/js/editor/blocks/embed-identities' );

const uuid = ( suffix ) =>
	`00000000-0000-4000-8000-${ String( suffix ).padStart( 12, '0' ) }`;

const embed = ( clientId, embedId, formId = 7 ) => ( {
	name: 'pwforms/form',
	clientId,
	attributes: {
		formId,
		...( embedId === undefined ? {} : { embedId } ),
	},
	innerBlocks: [],
} );

const embedWithActions = ( clientId, embedId, actionId ) => ( {
	...embed( clientId, embedId ),
	attributes: {
		...embed( clientId, embedId ).attributes,
		overrideActions: true,
		actions: [
			{
				id: actionId,
				type: 'fixture',
				settings: { dependency: { actionId } },
			},
		],
	},
} );

const group = ( clientId, innerBlocks ) => ( {
	name: 'core/group',
	clientId,
	attributes: {},
	innerBlocks,
} );

describe( 'form embed identity reconciliation', () => {
	it( 'recognizes canonical UUID v4 identities only', () => {
		expect( isEmbedId( uuid( 1 ) ) ).toBe( true );
		expect( isEmbedId( uuid( 1 ).toUpperCase() ) ).toBe( true );
		expect( isEmbedId( 'not-an-identity' ) ).toBe( false );
		expect( isEmbedId( '00000000-0000-3000-8000-000000000001' ) ).toBe(
			false
		);
	} );

	it( 'flattens nested and reusable-container placements in document order', () => {
		const blocks = [
			embed( 'a', uuid( 1 ) ),
			group( 'outer', [
				embed( 'b', uuid( 2 ) ),
				group( 'inner', [ embed( 'c', uuid( 3 ) ) ] ),
			] ),
		];

		expect(
			flattenFormEmbeds( blocks ).map( ( block ) => block.clientId )
		).toEqual( [ 'a', 'b', 'c' ] );
	} );

	it( 'migrates legacy and malformed identities in deterministic document order', () => {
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

	it( 'preserves immutable identities across reorder and insertion', () => {
		const before = [ embed( 'a', uuid( 1 ) ), embed( 'b', uuid( 2 ) ) ];
		const after = [
			embed( 'inserted', uuid( 3 ) ),
			embed( 'b', uuid( 2 ) ),
			embed( 'a', uuid( 1 ) ),
		];

		expect( reconcileEmbedIdentities( after, before ) ).toEqual( [] );
	} );

	it( 'regenerates a duplicate while preserving the prior owner', () => {
		const before = [ embed( 'source', uuid( 1 ) ) ];
		const after = [
			embed( 'copy', uuid( 1 ) ),
			embed( 'source', uuid( 1 ) ),
		];

		expect(
			reconcileEmbedIdentities( after, before, () => uuid( 2 ) )
		).toEqual( [
			{ clientId: 'copy', attributes: { embedId: uuid( 2 ) } },
		] );
	} );

	it( 'regenerates copied action identities and typed references atomically', () => {
		const actionId = uuid( 20 );
		const before = [ embedWithActions( 'source', uuid( 1 ), actionId ) ];
		const after = [
			...before,
			embedWithActions( 'copy', uuid( 1 ), actionId ),
		];
		const generated = [ uuid( 2 ), uuid( 21 ) ];

		expect(
			reconcileEmbedIdentities( after, before, () => generated.shift() )
		).toEqual( [
			{
				clientId: 'copy',
				attributes: {
					embedId: uuid( 2 ),
					actions: [
						{
							id: uuid( 21 ),
							type: 'fixture',
							settings: {
								dependency: { actionId: uuid( 21 ) },
							},
						},
					],
				},
			},
		] );
	} );

	it( 'keeps the original prior owner when corrupt duplicates are reordered', () => {
		const before = [
			embed( 'source', uuid( 1 ) ),
			embed( 'old-copy', uuid( 1 ) ),
		];
		const after = [
			embed( 'old-copy', uuid( 1 ) ),
			embed( 'source', uuid( 1 ) ),
		];

		expect(
			reconcileEmbedIdentities( after, before, () => uuid( 2 ) )
		).toEqual( [
			{ clientId: 'old-copy', attributes: { embedId: uuid( 2 ) } },
		] );
	} );

	it( 'regenerates every copied placement in one forest-wide ordered patch set', () => {
		const before = [
			group( 'source-group', [
				embed( 'source-a', uuid( 1 ) ),
				embed( 'source-b', uuid( 2 ) ),
			] ),
		];
		const after = [
			...before,
			group( 'copy-group', [
				embed( 'copy-a', uuid( 1 ) ),
				embed( 'copy-b', uuid( 2 ) ),
			] ),
		];
		const ids = [ uuid( 3 ), uuid( 4 ) ];

		expect(
			reconcileEmbedIdentities( after, before, () => ids.shift() )
		).toEqual( [
			{ clientId: 'copy-a', attributes: { embedId: uuid( 3 ) } },
			{ clientId: 'copy-b', attributes: { embedId: uuid( 4 ) } },
		] );
	} );

	it( 'retries colliding factories without disturbing existing identities', () => {
		const ids = [ uuid( 1 ), 'invalid', uuid( 2 ) ];
		expect(
			reconcileEmbedIdentities(
				[ embed( 'source', uuid( 1 ) ), embed( 'legacy' ) ],
				[],
				() => ids.shift()
			)
		).toEqual( [
			{ clientId: 'legacy', attributes: { embedId: uuid( 2 ) } },
		] );
	} );

	it( 'produces one unique-by-block Gutenberg transaction', () => {
		const ids = [ uuid( 1 ), uuid( 2 ) ];
		const transaction = embedIdentityTransaction(
			[ embed( 'legacy-a' ), embed( 'legacy-b' ) ],
			[],
			() => ids.shift()
		);

		expect( transaction.clientIds ).toEqual( [ 'legacy-a', 'legacy-b' ] );
		expect( transaction.attributes ).toEqual( {
			'legacy-a': { embedId: uuid( 1 ) },
			'legacy-b': { embedId: uuid( 2 ) },
		} );
	} );
} );
