const {
	reconcileFieldIdentities,
} = require( '../../src/js/editor/field-keys/field-identities' );

const uuid = ( n ) =>
	`00000000-0000-4000-8000-${ String( n ).padStart( 12, '0' ) }`;

const rule = ( id, parameters = {}, type = 'required' ) => ( {
	id,
	type,
	parameters,
	messageMode: 'default',
	message: '',
} );

const field = ( clientId, fieldKey, rules = [], attributes = {} ) => ( {
	name: 'pwforms/textfield',
	clientId,
	attributes: {
		fieldKey,
		label: fieldKey,
		inputType: 'text',
		validationRules: rules,
		...attributes,
	},
	innerBlocks: [],
} );

const page = ( clientId, innerBlocks, attributes = {} ) => ( {
	name: 'pwforms/page',
	clientId,
	attributes,
	innerBlocks,
} );

const cloneTree = ( block, suffix = '-copy' ) => ( {
	...block,
	clientId: `${ block.clientId }${ suffix }`,
	attributes: JSON.parse( JSON.stringify( block.attributes ) ),
	innerBlocks: ( block.innerBlocks || [] ).map( ( c ) =>
		cloneTree( c, suffix )
	),
} );

const defs = {
	equals_field: {
		editor: { parameters: [ { key: 'fieldKey', type: 'field' } ] },
	},
	custom_formula: {
		editor: { parameters: [ { key: 'formula', type: 'formula' } ] },
	},
	extension_compare: {
		editor: {
			parameters: [
				{ key: 'peer', type: 'field' },
				{ key: 'predicate', type: 'formula' },
			],
		},
	},
};

const byId = ( patches ) =>
	new Map( patches.map( ( p ) => [ p.clientId, p.attributes ] ) );

describe( 'field identity reconciliation', () => {
	it( 'preserves first identities and repairs duplicate keys and rule UUIDs case-insensitively', () => {
		expect(
			reconcileFieldIdentities(
				[
					field( 'first', 'name', [ rule( uuid( 1 ) ) ] ),
					field( 'copy', 'name', [ rule( uuid( 1 ) ) ] ),
					field( 'later', 'other', [ rule( uuid( 2 ) ) ] ),
				],
				() => uuid( 3 )
			)
		).toEqual( [
			{
				clientId: 'copy',
				attributes: {
					fieldKey: 'name-2',
					validationRules: [ rule( uuid( 3 ) ) ],
				},
			},
		] );

		const ids = [ uuid( 1 ), 'also-malformed', uuid( 4 ) ];
		expect(
			reconcileFieldIdentities(
				[
					field( 'first', 'name', [
						rule( uuid( 1 ).toUpperCase() ),
					] ),
					page( 'page-copy', [
						field( 'copy', 'name', [
							rule( uuid( 1 ) ),
							rule( 'malformed' ),
						] ),
					] ),
				],
				() => ids.shift()
			)
		).toEqual( [
			{
				clientId: 'copy',
				attributes: {
					fieldKey: 'name-2',
					validationRules: [ rule( uuid( 4 ) ), rule( 'malformed' ) ],
				},
			},
		] );
	} );

	it( 'leaves independent identities, mandatory IDs, and intra-field duplicate UUIDs untouched', () => {
		const dup = rule( uuid( 1 ) );
		expect(
			reconcileFieldIdentities( [
				field( 'first', 'name', [ rule( 'mandatory-email-format' ) ] ),
				field( 'second', 'other', [
					rule( 'mandatory-email-format' ),
					rule( uuid( 2 ) ),
				] ),
				field( 'invalid', 'third', [ dup, dup ] ),
			] )
		).toEqual( [] );
	} );

	it( 'remaps copied validation dependencies to keys allocated inside the duplicated subtree', () => {
		const sourcePage = page( 'page', [
			field( 'source', 'source', [ rule( uuid( 1 ) ) ] ),
			field( 'confirm', 'confirm', [
				rule(
					uuid( 2 ),
					{ fieldKey: 'source', caseInsensitive: false },
					'equals_field'
				),
			] ),
		] );
		const ids = [ uuid( 3 ), uuid( 4 ) ];
		expect(
			reconcileFieldIdentities(
				[ sourcePage, cloneTree( sourcePage ) ],
				() => ids.shift(),
				[ sourcePage ],
				defs
			)
		).toEqual( [
			{
				clientId: 'source-copy',
				attributes: {
					fieldKey: 'source-2',
					validationRules: [ rule( uuid( 3 ) ) ],
				},
			},
			{
				clientId: 'confirm-copy',
				attributes: {
					fieldKey: 'confirm-2',
					validationRules: [
						rule(
							uuid( 4 ),
							{ fieldKey: 'source-2', caseInsensitive: false },
							'equals_field'
						),
					],
				},
			},
		] );
	} );

	it( 'remaps formulas and visibility while preserving external, reserved, and unknown attributes', () => {
		const outside = field( 'outside', 'outside', [], { label: 'Outside' } );
		const sourcePage = page( 'page', [
			field( 'source', 'source', [], { label: 'Source label' } ),
			{
				name: 'core/group',
				clientId: 'group',
				attributes: {
					visibilityCondition:
						'=%Source label% == %outside% && %value% != ""',
					customMeta: [ { fieldKey: 'source' } ],
				},
				innerBlocks: [
					field(
						'calculated',
						'calculated',
						[
							rule(
								uuid( 1 ),
								{
									formula: '=%Source label% == %outside%',
									nested: [
										{ fieldKey: 'source' },
										{ formula: '=%source% + %missing%' },
									],
								},
								'custom_formula'
							),
						],
						{
							defaultValue:
								'Copy: (=%Source label%) / %outside% / %value%',
							visibilityCondition: '=%source% != %outside%',
						}
					),
				],
			},
		] );
		const copiedPage = cloneTree( sourcePage );
		const patches = byId(
			reconcileFieldIdentities(
				[ outside, sourcePage, copiedPage ],
				() => uuid( 2 ),
				[ outside, sourcePage ],
				defs
			)
		);

		expect( patches.get( 'group-copy' ) ).toEqual( {
			visibilityCondition: '=%source-2% == %outside% && %value% != ""',
		} );
		expect( patches.get( 'calculated-copy' ) ).toEqual( {
			fieldKey: 'calculated-2',
			defaultValue: 'Copy: (=%source-2%) / %outside% / %value%',
			visibilityCondition: '=%source-2% != %outside%',
			validationRules: [
				rule(
					uuid( 2 ),
					{
						formula: '=%source-2% == %outside%',
						nested: [
							{ fieldKey: 'source' },
							{ formula: '=%source-2% + %missing%' },
						],
					},
					'custom_formula'
				),
			],
		} );
		expect( copiedPage.innerBlocks[ 1 ].attributes.customMeta ).toEqual(
			[ { fieldKey: 'source' } ]
		);
	} );

	it( 'gives exact keys priority and preserves ambiguous or forward label tokens', () => {
		const external = field( 'external', 'Source label', [], {
			label: 'External',
		} );
		const sourcePage = page( 'page', [
			field( 'first', 'first', [], { label: 'Source label' } ),
			field( 'second', 'second', [], { label: 'Repeated' } ),
			field( 'third', 'third', [], { label: 'Repeated' } ),
			field( 'result', 'result', [], {
				defaultValue:
					'=%Source label% + %Repeated% + %first% + %Future%',
			} ),
			field( 'future', 'future', [], { label: 'Future' } ),
		] );
		const patches = byId(
			reconcileFieldIdentities(
				[ external, sourcePage, cloneTree( sourcePage ) ],
				() => uuid( 9 ),
				[ external, sourcePage ],
				defs
			)
		);
		expect( patches.get( 'result-copy' ).defaultValue ).toBe(
			'=%Source label% + %Repeated% + %first-2% + %Future%'
		);
	} );

	it( 'does not rewrite separately duplicated field references or action settings', () => {
		const previous = [
			field( 'source', 'source' ),
			field(
				'confirm',
				'confirm',
				[ rule( uuid( 1 ), { fieldKey: 'source' }, 'equals_field' ) ],
				{
					defaultValue: '=%confirm%',
				}
			),
			{
				name: 'pwforms/form',
				clientId: 'settings',
				attributes: { actions: [ { fieldKey: 'confirm' } ] },
				innerBlocks: [],
			},
		];
		const patches = byId(
			reconcileFieldIdentities(
				[ ...previous, cloneTree( previous[ 1 ] ) ],
				() => uuid( 2 ),
				previous,
				defs
			)
		);
		expect(
			patches.get( 'confirm-copy' ).validationRules[ 0 ].parameters
				.fieldKey
		).toBe( 'source' );
		expect( patches.get( 'confirm-copy' ) ).not.toHaveProperty(
			'defaultValue'
		);
		expect( patches.has( 'settings' ) ).toBe( false );
	} );

	it( 'remaps cross-root extension references and multi-page copies in one transaction', () => {
		const source = field( 'source', 'source' );
		const dependent = field( 'dependent', 'dependent', [
			rule(
				uuid( 1 ),
				{
					peer: 'source',
					predicate: '=%source% != %value%',
					nested: {
						peer: 'source',
						predicate: '=%source% != %outside%',
						fieldKey: 'source',
					},
				},
				'extension_compare'
			),
		] );
		const direct = byId(
			reconcileFieldIdentities(
				[
					source,
					dependent,
					cloneTree( source ),
					cloneTree( dependent ),
				],
				() => uuid( 2 ),
				[ source, dependent ],
				defs
			)
		);
		expect(
			direct.get( 'dependent-copy' ).validationRules[ 0 ].parameters
		).toEqual( {
			peer: 'source-2',
			predicate: '=%source-2% != %value%',
			nested: {
				peer: 'source-2',
				predicate: '=%source-2% != %outside%',
				fieldKey: 'source',
			},
		} );

		const srcPage = page( 'src-page', [ field( 'src', 'source' ) ] );
		const depPage = page( 'dep-page', [
			field( 'dep', 'dependent', [
				rule( uuid( 1 ), { fieldKey: 'source' }, 'equals_field' ),
			] ),
		] );
		const multiPage = byId(
			reconcileFieldIdentities(
				[
					srcPage,
					depPage,
					cloneTree( srcPage ),
					cloneTree( depPage ),
				],
				() => uuid( 2 ),
				[ srcPage, depPage ],
				defs
			)
		);
		expect(
			multiPage.get( 'dep-copy' ).validationRules[ 0 ].parameters.fieldKey
		).toBe( 'source-2' );
	} );
} );
