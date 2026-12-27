import { reconcileActionFieldReferences } from '../../src/js/editor/settings/action-field-reference-integrity';

const definitions = {
	producer: {
		controls: [
			{ key: 'outputName', type: 'output_name', label: 'Output' },
		],
		outputs: {
			value: { nameSetting: 'outputName', type: 'email' },
		},
	},
	consumer: {
		blocking: true,
		controls: [
			{
				key: 'optionalField',
				type: 'field',
				inputTypes: [ 'email' ],
				required: false,
			},
			{
				key: 'requiredField',
				type: 'field',
				inputTypes: [ 'email' ],
				required: true,
			},
			{
				key: 'template',
				type: 'text',
				placeholders: true,
				formulas: true,
			},
			{
				key: 'rows',
				type: 'key_value',
				valuePlaceholders: true,
				formulas: true,
			},
		],
		outputs: {},
	},
};

const action = (
	type,
	settings,
	id = '11111111-1111-4111-8111-111111111111'
) => ( {
	id,
	type,
	requirement: '',
	settings,
} );

const fields = [
	{ key: 'email', label: 'Email', inputType: 'email' },
	{ key: 'name', label: 'Name', inputType: 'text' },
];

describe( 'action field-reference integrity', () => {
	it( 'clears only explicitly optional direct mappings', () => {
		const result = reconcileActionFieldReferences(
			[
				action( 'consumer', {
					optionalField: 'deleted',
					requiredField: 'deleted',
				} ),
			],
			definitions,
			fields
		);

		expect( result.actions[ 0 ].settings.optionalField ).toBe( '' );
		expect( result.actions[ 0 ].settings.requiredField ).toBe( 'deleted' );
		expect( result.repairs ).toHaveLength( 1 );
		expect( result.diagnostics ).toEqual( [
			expect.objectContaining( {
				controlKey: 'requiredField',
				code: 'action_field_reference_missing',
			} ),
		] );
	} );

	it( 'diagnoses stale requirement, template, nested row, and incompatible mapping without rewriting authored text', () => {
		const source = action( 'consumer', {
			optionalField: '',
			requiredField: 'name',
			template: 'Hello %Deleted field%',
			rows: [ { key: 'X-Test', value: '(=%Gone%)' } ],
		} );
		source.requirement = '=%Missing% == "yes"';

		const result = reconcileActionFieldReferences(
			[ source ],
			definitions,
			fields
		);

		expect( result.actions[ 0 ] ).toEqual( source );
		expect( result.diagnostics.map( ( item ) => item.controlKey ) ).toEqual(
			[ 'requirement', 'requiredField', 'template', 'rows' ]
		);
	} );

	it( 'keeps first-valid mapping and updates diagnostics after reorder or copy', () => {
		const producer = action( 'producer', {
			outputName: 'Generated email',
		} );
		const consumer = action(
			'consumer',
			{ optionalField: '', requiredField: 'generated-email' },
			'22222222-2222-4222-8222-222222222222'
		);

		expect(
			reconcileActionFieldReferences(
				[ producer, consumer ],
				definitions,
				[
					...fields,
					{ key: 'email-2', label: 'Email', inputType: 'email' },
				]
			).diagnostics
		).toEqual( [] );
		expect(
			reconcileActionFieldReferences(
				[ consumer, producer ],
				definitions,
				fields
			).diagnostics[ 0 ]
		).toEqual(
			expect.objectContaining( {
				controlKey: 'requiredField',
				reference: 'generated-email',
			} )
		);
	} );

	it( 'preserves unavailable extension settings', () => {
		const actions = [
			action( 'extension-unavailable', { mappedField: 'deleted' } ),
		];
		const result = reconcileActionFieldReferences(
			actions,
			definitions,
			[]
		);

		expect( result.actions ).toBe( actions );
		expect( result.diagnostics ).toEqual( [] );
		expect( result.repairs ).toEqual( [] );
	} );

	it( 'does not infer optional semantics when an extension omits required', () => {
		const implicit = {
			consumer: {
				...definitions.consumer,
				controls: definitions.consumer.controls.map( ( control ) =>
					control.key === 'optionalField'
						? { ...control, required: undefined }
						: control
				),
			},
		};
		const result = reconcileActionFieldReferences(
			[
				action( 'consumer', {
					optionalField: 'deleted',
					requiredField: 'email',
				} ),
			],
			implicit,
			fields
		);

		expect( result.actions[ 0 ].settings.optionalField ).toBe( 'deleted' );
		expect( result.repairs ).toEqual( [] );
		expect( result.diagnostics[ 0 ] ).toEqual(
			expect.objectContaining( { controlKey: 'optionalField' } )
		);
	} );

	it( 'uses runtime namespace precedence for exact keys, details, and duplicate outputs', () => {
		const first = action( 'producer', { outputName: 'Shared result' } );
		const second = action(
			'producer',
			{ outputName: 'Shared result' },
			'33333333-3333-4333-8333-333333333333'
		);
		const consumer = action(
			'consumer',
			{
				optionalField: '',
				requiredField: 'email',
				template: '%Email% %Page Title% %Shared result%',
				rows: [],
			},
			'44444444-4444-4444-8444-444444444444'
		);
		consumer.requirement = '=%Page URL% != ""';

		const result = reconcileActionFieldReferences(
			[ first, second, consumer ],
			definitions,
			[
				...fields,
				{ key: 'email-2', label: 'Email', inputType: 'email' },
			]
		);

		expect( result.diagnostics ).toEqual( [
			expect.objectContaining( {
				controlKey: 'template',
				reference: 'Shared result',
				code: 'action_field_reference_ambiguous',
			} ),
		] );
	} );

	it( 'preserves a submitted field over a colliding prior action output', () => {
		const producer = action( 'producer', { outputName: 'Email' } );
		const consumer = action(
			'consumer',
			{ optionalField: '', requiredField: 'email', template: '' },
			'55555555-5555-4555-8555-555555555555'
		);

		const result = reconcileActionFieldReferences(
			[ producer, consumer ],
			definitions,
			fields
		);

		expect( result.diagnostics ).toEqual( [] );
		expect( result.actions ).toEqual( [ producer, consumer ] );
	} );

	it( 'allows Password placeholders only for definition-declared sensitive controls', () => {
		const sensitiveDefinitions = {
			consumer: {
				...definitions.consumer,
				controls: [
					...definitions.consumer.controls,
					{
						key: 'sensitiveTemplate',
						type: 'textarea',
						placeholders: true,
						sensitivePlaceholders: true,
					},
				],
			},
		};
		const result = reconcileActionFieldReferences(
			[
				action( 'consumer', {
					optionalField: '',
					requiredField: 'email',
					template: '%Password%',
					sensitiveTemplate: '%Password%',
				} ),
			],
			sensitiveDefinitions,
			[
				...fields,
				{ key: 'password', label: 'Password', inputType: 'password' },
			]
		);

		expect( result.diagnostics ).toEqual( [
			expect.objectContaining( {
				controlKey: 'template',
				reference: 'Password',
			} ),
		] );
	} );

	it( 'ignores stale sensitive placeholders while their control is hidden', () => {
		const sensitiveDefinitions = {
			consumer: {
				...definitions.consumer,
				controls: [
					...definitions.consumer.controls,
					{
						key: 'sensitiveTemplate',
						type: 'textarea',
						placeholders: true,
						sensitivePlaceholders: true,
						visibleWhen: {
							key: 'mode',
							operator: '=',
							value: 'raw',
						},
					},
				],
			},
		};
		const descriptors = [
			...fields,
			{ key: 'password', label: 'Password', inputType: 'password' },
		];
		const settings = {
			optionalField: '',
			requiredField: 'email',
			mode: 'json',
			sensitiveTemplate: '%Missing Password%',
		};

		expect(
			reconcileActionFieldReferences(
				[ action( 'consumer', settings ) ],
				sensitiveDefinitions,
				descriptors
			).diagnostics
		).toEqual( [] );
		expect(
			reconcileActionFieldReferences(
				[ action( 'consumer', { ...settings, mode: 'raw' } ) ],
				sensitiveDefinitions,
				descriptors
			).diagnostics
		).toEqual( [
			expect.objectContaining( {
				controlKey: 'sensitiveTemplate',
				code: 'action_field_reference_missing',
			} ),
		] );
	} );

	it( 'keeps Webhook Password authority confined to an active raw body', () => {
		const webhookDefinitions = {
			webhook: {
				sensitive: true,
				defaults: { bodyMode: 'none', url: '', headers: [], body: '' },
				controls: [
					{ key: 'url', type: 'text', placeholders: true },
					{
						key: 'headers',
						type: 'key_value',
						valuePlaceholders: true,
					},
					{
						key: 'body',
						type: 'textarea',
						placeholders: true,
						sensitivePlaceholders: true,
						visibleWhen: {
							key: 'bodyMode',
							operator: '=',
							value: 'raw',
						},
					},
				],
			},
		};
		const password = [
			{ key: 'password', label: 'Password', inputType: 'password' },
		];
		const settings = {
			bodyMode: 'raw',
			url: 'https://example.org/%Password%',
			headers: [ { key: 'X-Secret', value: '%Password%' } ],
			body: '%password%',
		};

		const forged = reconcileActionFieldReferences(
			[ action( 'webhook', settings ) ],
			webhookDefinitions,
			password
		);
		const inactive = reconcileActionFieldReferences(
			[
				action( 'webhook', {
					bodyMode: 'json',
					url: 'https://example.org/',
					headers: [],
					body: '%Missing Password%',
				} ),
			],
			webhookDefinitions,
			password
		);
		const ambiguous = reconcileActionFieldReferences(
			[
				action( 'webhook', {
					...settings,
					url: 'https://example.org/',
					headers: [],
					body: '%Password%',
				} ),
			],
			webhookDefinitions,
			[
				{ key: 'first', label: 'Password', inputType: 'password' },
				{ key: 'second', label: 'Password', inputType: 'password' },
			]
		);
		const formula = reconcileActionFieldReferences(
			[
				action( 'webhook', {
					...settings,
					url: 'https://example.org/',
					headers: [],
					body: '(=%Password%)',
				} ),
			],
			webhookDefinitions,
			password
		);
		const mixed = reconcileActionFieldReferences(
			[
				action( 'webhook', {
					...settings,
					url: 'https://example.org/',
					headers: [],
					body: '%Password%:(=%Password%)',
				} ),
			],
			webhookDefinitions,
			password
		);

		expect( forged.diagnostics.map( ( item ) => item.controlKey ) ).toEqual(
			[ 'url', 'headers' ]
		);
		expect( inactive.diagnostics ).toEqual( [] );
		expect( ambiguous.diagnostics ).toEqual( [
			expect.objectContaining( {
				controlKey: 'body',
				code: 'action_field_reference_ambiguous',
			} ),
		] );
		expect( formula.diagnostics ).toEqual( [
			expect.objectContaining( { controlKey: 'body' } ),
		] );
		expect( mixed.diagnostics ).toEqual( [
			expect.objectContaining( {
				controlKey: 'body',
				reference: 'Password',
			} ),
		] );
	} );
} );
