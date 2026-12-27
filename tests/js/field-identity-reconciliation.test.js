/**
 * Editor field and validation-rule identity reconciliation tests.
 *
 * @package
 */

const {
	reconcileFieldIdentities,
} = require( '../../src/js/editor/field-keys/field-identities' );

const uuid = ( suffix ) =>
	`00000000-0000-4000-8000-${ String( suffix ).padStart( 12, '0' ) }`;

const field = ( clientId, fieldKey, rules, attributes = {} ) => ( {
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

const rule = ( id, parameters = {} ) => ( {
	id,
	type: 'required',
	parameters,
	messageMode: 'default',
	message: '',
} );

const page = ( clientId, innerBlocks, attributes = {} ) => ( {
	name: 'pwforms/page',
	clientId,
	attributes,
	innerBlocks,
} );

const validationDefinitions = Object.freeze( {
	equals_field: Object.freeze( {
		editor: Object.freeze( {
			parameters: Object.freeze( [
				Object.freeze( { key: 'fieldKey', type: 'field' } ),
			] ),
		} ),
	} ),
	custom_formula: Object.freeze( {
		editor: Object.freeze( {
			parameters: Object.freeze( [
				Object.freeze( { key: 'formula', type: 'formula' } ),
			] ),
		} ),
	} ),
	extension_compare: Object.freeze( {
		editor: Object.freeze( {
			parameters: Object.freeze( [
				Object.freeze( { key: 'peer', type: 'field' } ),
				Object.freeze( { key: 'predicate', type: 'formula' } ),
			] ),
		} ),
	} ),
} );

describe( 'field identity reconciliation', () => {
	it( 'preserves first identities and repairs copied field keys and authored rule UUIDs', () => {
		const blocks = [
			field( 'first', 'name', [ rule( uuid( 1 ) ) ] ),
			field( 'copy', 'name', [ rule( uuid( 1 ) ) ] ),
			field( 'later', 'other', [ rule( uuid( 2 ) ) ] ),
		];

		expect( reconcileFieldIdentities( blocks, () => uuid( 3 ) ) ).toEqual( [
			{
				clientId: 'copy',
				attributes: {
					fieldKey: 'name-2',
					validationRules: [ rule( uuid( 3 ) ) ],
				},
			},
		] );
	} );

	it( 'repairs nested duplicates case-insensitively without healing malformed IDs', () => {
		const blocks = [
			field( 'first', 'name', [ rule( uuid( 1 ).toUpperCase() ) ] ),
			{
				name: 'pwforms/page',
				clientId: 'page-copy',
				attributes: {},
				innerBlocks: [
					field( 'copy', 'name', [
						rule( uuid( 1 ) ),
						rule( 'malformed' ),
					] ),
				],
			},
		];
		const ids = [ uuid( 1 ), 'also-malformed', uuid( 4 ) ];

		expect( reconcileFieldIdentities( blocks, () => ids.shift() ) ).toEqual(
			[
				{
					clientId: 'copy',
					attributes: {
						fieldKey: 'name-2',
						validationRules: [
							rule( uuid( 4 ) ),
							rule( 'malformed' ),
						],
					},
				},
			]
		);
	} );

	it( 'does not patch already independent identities or deterministic mandatory IDs', () => {
		expect(
			reconcileFieldIdentities( [
				field( 'first', 'name', [ rule( 'mandatory-email-format' ) ] ),
				field( 'second', 'other', [
					rule( 'mandatory-email-format' ),
					rule( uuid( 2 ) ),
				] ),
			] )
		).toEqual( [] );
	} );

	it( 'does not heal duplicate UUIDs inside one field', () => {
		const duplicate = rule( uuid( 1 ) );
		expect(
			reconcileFieldIdentities( [
				field( 'invalid', 'name', [ duplicate, duplicate ] ),
			] )
		).toEqual( [] );
	} );

	it( 'remaps copied validation dependencies to keys allocated inside the duplicated subtree', () => {
		const sourcePage = page( 'page-original', [
			field( 'source-original', 'source', [ rule( uuid( 1 ) ) ] ),
			field( 'confirm-original', 'confirm', [
				{
					...rule( uuid( 2 ), {
						fieldKey: 'source',
						caseInsensitive: false,
					} ),
					type: 'equals_field',
				},
			] ),
		] );
		const copiedPage = page( 'page-copy', [
			field( 'source-copy', 'source', [ rule( uuid( 1 ) ) ] ),
			field( 'confirm-copy', 'confirm', [
				{
					...rule( uuid( 2 ), {
						fieldKey: 'source',
						caseInsensitive: false,
					} ),
					type: 'equals_field',
				},
			] ),
		] );
		const ids = [ uuid( 3 ), uuid( 4 ) ];

		expect(
			reconcileFieldIdentities(
				[ sourcePage, copiedPage ],
				() => ids.shift(),
				[ sourcePage ],
				validationDefinitions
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
						{
							...rule( uuid( 4 ), {
								fieldKey: 'source-2',
								caseInsensitive: false,
							} ),
							type: 'equals_field',
						},
					],
				},
			},
		] );
	} );

	it( 'remaps formulas and visibility to copied fields while preserving external and reserved references', () => {
		const outside = field( 'outside', 'outside', [], { label: 'Outside' } );
		const sourcePage = page( 'page-original', [
			field( 'source-original', 'source', [], { label: 'Source label' } ),
			{
				name: 'core/group',
				clientId: 'group-original',
				attributes: {
					visibilityCondition:
						'=%Source label% == %outside% && %value% != ""',
					branchingRules: [ { fieldKey: 'source' } ],
				},
				innerBlocks: [
					field(
						'calculated-original',
						'calculated',
						[
							{
								...rule( uuid( 1 ), {
									formula: '=%Source label% == %outside%',
									nested: [
										{ fieldKey: 'source' },
										{ formula: '=%source% + %missing%' },
									],
								} ),
								type: 'custom_formula',
							},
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
		const copiedPage = JSON.parse( JSON.stringify( sourcePage ) );
		copiedPage.clientId = 'page-copy';
		copiedPage.innerBlocks[ 0 ].clientId = 'source-copy';
		copiedPage.innerBlocks[ 1 ].clientId = 'group-copy';
		copiedPage.innerBlocks[ 1 ].innerBlocks[ 0 ].clientId =
			'calculated-copy';

		const patches = reconcileFieldIdentities(
			[ outside, sourcePage, copiedPage ],
			() => uuid( 2 ),
			[ outside, sourcePage ],
			validationDefinitions
		);
		const byClientId = new Map(
			patches.map( ( patch ) => [ patch.clientId, patch.attributes ] )
		);

		expect( byClientId.get( 'group-copy' ) ).toEqual( {
			visibilityCondition: '=%source-2% == %outside% && %value% != ""',
		} );
		expect( byClientId.get( 'calculated-copy' ) ).toEqual( {
			fieldKey: 'calculated-2',
			defaultValue: 'Copy: (=%source-2%) / %outside% / %value%',
			visibilityCondition: '=%source-2% != %outside%',
			validationRules: [
				{
					...rule( uuid( 2 ), {
						formula: '=%source-2% == %outside%',
						nested: [
							{ fieldKey: 'source' },
							{ formula: '=%source-2% + %missing%' },
						],
					} ),
					type: 'custom_formula',
				},
			],
		} );
		expect( copiedPage.innerBlocks[ 1 ].attributes.branchingRules ).toEqual(
			[ { fieldKey: 'source' } ]
		);
	} );

	it( 'gives exact keys priority and preserves ambiguous or forward label tokens', () => {
		const externalKeyCollision = field( 'external', 'Source label', [], {
			label: 'External',
		} );
		const sourcePage = page( 'page-original', [
			field( 'first-original', 'first', [], { label: 'Source label' } ),
			field( 'second-original', 'second', [], { label: 'Repeated' } ),
			field( 'third-original', 'third', [], { label: 'Repeated' } ),
			field( 'result-original', 'result', [], {
				defaultValue:
					'=%Source label% + %Repeated% + %first% + %Future%',
			} ),
			field( 'future-original', 'future', [], { label: 'Future' } ),
		] );
		const copiedPage = JSON.parse( JSON.stringify( sourcePage ) );
		copiedPage.clientId = 'page-copy';
		copiedPage.innerBlocks.forEach( ( block ) => {
			block.clientId = `${ block.clientId }-copy`;
		} );

		const resultPatch = reconcileFieldIdentities(
			[ externalKeyCollision, sourcePage, copiedPage ],
			() => uuid( 9 ),
			[ externalKeyCollision, sourcePage ],
			validationDefinitions
		).find( ( patch ) => patch.clientId === 'result-original-copy' );

		expect( resultPatch.attributes.defaultValue ).toBe(
			'=%Source label% + %Repeated% + %first-2% + %Future%'
		);
	} );

	it( 'does not rewrite separately duplicated field references or action settings', () => {
		const previous = [
			field( 'source-original', 'source', [] ),
			field(
				'confirm-original',
				'confirm',
				[
					{
						...rule( uuid( 1 ), { fieldKey: 'source' } ),
						type: 'equals_field',
					},
				],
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
		const copy = JSON.parse( JSON.stringify( previous[ 1 ] ) );
		copy.clientId = 'confirm-copy';

		const patches = reconcileFieldIdentities(
			[ ...previous, copy ],
			() => uuid( 2 ),
			previous,
			validationDefinitions
		);
		const copyPatch = patches.find(
			( item ) => item.clientId === 'confirm-copy'
		);

		expect(
			copyPatch.attributes.validationRules[ 0 ].parameters.fieldKey
		).toBe( 'source' );
		expect( copyPatch.attributes ).not.toHaveProperty( 'defaultValue' );
		expect( patches ).not.toContainEqual(
			expect.objectContaining( { clientId: 'settings' } )
		);
	} );

	it( 'treats direct copied field roots as one forest and remaps cross-root extension references by metadata', () => {
		const source = field( 'source-original', 'source', [] );
		const dependent = field( 'dependent-original', 'dependent', [
			{
				...rule( uuid( 1 ), {
					peer: 'source',
					predicate: '=%source% != %value%',
					nested: {
						peer: 'source',
						predicate: '=%source% != %outside%',
						fieldKey: 'source',
					},
				} ),
				type: 'extension_compare',
			},
		] );
		const sourceCopy = JSON.parse( JSON.stringify( source ) );
		sourceCopy.clientId = 'source-copy';
		const dependentCopy = JSON.parse( JSON.stringify( dependent ) );
		dependentCopy.clientId = 'dependent-copy';

		const patches = reconcileFieldIdentities(
			[ source, dependent, sourceCopy, dependentCopy ],
			() => uuid( 2 ),
			[ source, dependent ],
			validationDefinitions
		);
		const dependentPatch = patches.find(
			( patch ) => patch.clientId === 'dependent-copy'
		);

		expect(
			dependentPatch.attributes.validationRules[ 0 ].parameters
		).toEqual( {
			peer: 'source-2',
			predicate: '=%source-2% != %value%',
			nested: {
				peer: 'source-2',
				predicate: '=%source-2% != %outside%',
				fieldKey: 'source',
			},
		} );
	} );

	it( 'maps references across every page root copied in the same document transaction', () => {
		const sourcePage = page( 'source-page', [
			field( 'source-field', 'source', [] ),
		] );
		const dependentPage = page( 'dependent-page', [
			field( 'dependent-field', 'dependent', [
				{
					...rule( uuid( 1 ), { fieldKey: 'source' } ),
					type: 'equals_field',
				},
			] ),
		] );
		const sourceCopy = JSON.parse( JSON.stringify( sourcePage ) );
		sourceCopy.clientId = 'source-page-copy';
		sourceCopy.innerBlocks[ 0 ].clientId = 'source-field-copy';
		const dependentCopy = JSON.parse( JSON.stringify( dependentPage ) );
		dependentCopy.clientId = 'dependent-page-copy';
		dependentCopy.innerBlocks[ 0 ].clientId = 'dependent-field-copy';

		const patches = reconcileFieldIdentities(
			[ sourcePage, dependentPage, sourceCopy, dependentCopy ],
			() => uuid( 2 ),
			[ sourcePage, dependentPage ],
			validationDefinitions
		);
		const dependentPatch = patches.find(
			( patch ) => patch.clientId === 'dependent-field-copy'
		);

		expect(
			dependentPatch.attributes.validationRules[ 0 ].parameters.fieldKey
		).toBe( 'source-2' );
	} );
} );
