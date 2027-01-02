import { reconcileActionFieldReferences } from '../../src/js/editor/settings/action-field-reference-integrity';

const ID = [
	'11111111-1111-4111-8111-111111111111',
	'22222222-2222-4222-8222-222222222222',
	'33333333-3333-4333-8333-333333333333',
	'44444444-4444-4444-8444-444444444444',
];
const fCtrl = ( key, required ) => ( {
	key,
	type: 'field',
	inputTypes: [ 'email' ],
	required,
} );
const defs = {
	producer: {
		controls: [ { key: 'outputName', type: 'output_name', label: 'Out' } ],
		outputs: { value: { nameSetting: 'outputName', type: 'email' } },
	},
	consumer: {
		blocking: true,
		controls: [
			fCtrl( 'optionalField', false ),
			fCtrl( 'requiredField', true ),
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
const hookDefs = {
	webhook: {
		sensitive: true,
		defaults: { bodyMode: 'none', url: '', headers: [], body: '' },
		controls: [
			{ key: 'url', type: 'text', placeholders: true },
			{ key: 'headers', type: 'key_value', valuePlaceholders: true },
			{
				key: 'body',
				type: 'textarea',
				placeholders: true,
				sensitivePlaceholders: true,
				visibleWhen: { key: 'bodyMode', operator: '=', value: 'raw' },
			},
		],
	},
};
const sensDefs = ( extra = {} ) => ( {
	consumer: {
		...defs.consumer,
		controls: [
			...defs.consumer.controls,
			{
				key: 'sensitiveTemplate',
				type: 'textarea',
				placeholders: true,
				sensitivePlaceholders: true,
				...extra,
			},
		],
	},
} );

const act = ( type, settings, i = 0, requirement = '' ) => ( {
	id: ID[ i ],
	type,
	requirement,
	settings,
} );
const prod = ( outputName, i = 0 ) => act( 'producer', { outputName }, i );
const cons = ( settings, i = 0, req = '' ) =>
	act(
		'consumer',
		{ optionalField: '', requiredField: 'email', ...settings },
		i,
		req
	);

const fields = [
	{ key: 'email', label: 'Email', inputType: 'email' },
	{ key: 'name', label: 'Name', inputType: 'text' },
];
const pw = { key: 'password', label: 'Password', inputType: 'password' };
const run = ( actions, d = defs, f = fields ) =>
	reconcileActionFieldReferences( actions, d, f );
const keys = ( res ) => res.diagnostics.map( ( d ) => d.controlKey );

describe( 'action field-reference integrity', () => {
	it( 'clears only explicitly optional direct mappings', () => {
		const res = run( [
			cons( { optionalField: 'deleted', requiredField: 'deleted' } ),
		] );
		expect( res.actions[ 0 ].settings.optionalField ).toBe( '' );
		expect( res.actions[ 0 ].settings.requiredField ).toBe( 'deleted' );
		expect( res.repairs ).toHaveLength( 1 );
		expect( res.diagnostics ).toEqual( [
			expect.objectContaining( {
				controlKey: 'requiredField',
				code: 'action_field_reference_missing',
			} ),
		] );
	} );

	it( 'diagnoses stale requirement, template, nested row, and incompatible mapping without rewriting authored text', () => {
		const src = cons(
			{
				requiredField: 'name',
				template: 'Hello %Deleted field%',
				rows: [ { key: 'X-Test', value: '(=%Gone%)' } ],
			},
			0,
			'=%Missing% == "yes"'
		);
		const res = run( [ src ] );
		expect( res.actions[ 0 ] ).toEqual( src );
		expect( keys( res ) ).toEqual( [
			'requirement',
			'requiredField',
			'template',
			'rows',
		] );
	} );

	it( 'keeps first-valid mapping and updates diagnostics after reorder or copy', () => {
		const p = prod( 'Generated email', 0 );
		const c = cons( { requiredField: 'generated-email' }, 1 );
		const dup = [
			...fields,
			{ key: 'email-2', label: 'Email', inputType: 'email' },
		];
		expect( run( [ p, c ], defs, dup ).diagnostics ).toEqual( [] );
		expect( run( [ c, p ] ).diagnostics[ 0 ] ).toEqual(
			expect.objectContaining( {
				controlKey: 'requiredField',
				reference: 'generated-email',
			} )
		);
	} );

	it( 'preserves unavailable extension settings and does not infer optional when required is omitted', () => {
		const missing = [ act( 'extension-unavailable', { mapped: 'gone' } ) ];
		const unavail = run( missing, defs, [] );
		expect( unavail.actions ).toBe( missing );
		expect( unavail.diagnostics ).toEqual( [] );
		expect( unavail.repairs ).toEqual( [] );

		const implicit = {
			consumer: {
				...defs.consumer,
				controls: defs.consumer.controls.map( ( c ) =>
					c.key === 'optionalField'
						? { ...c, required: undefined }
						: c
				),
			},
		};
		const res = run( [ cons( { optionalField: 'deleted' } ) ], implicit );
		expect( res.actions[ 0 ].settings.optionalField ).toBe( 'deleted' );
		expect( res.repairs ).toEqual( [] );
		expect( keys( res ) ).toEqual( [ 'optionalField' ] );
	} );

	it( 'applies runtime namespace precedence for exact keys, details, duplicate outputs, and field-over-output collisions', () => {
		const dup = [
			...fields,
			{ key: 'email-2', label: 'Email', inputType: 'email' },
		];
		const c = cons(
			{ template: '%Email% %Page Title% %Shared result%', rows: [] },
			3,
			'=%Page URL% != ""'
		);
		const res = run(
			[ prod( 'Shared result', 0 ), prod( 'Shared result', 2 ), c ],
			defs,
			dup
		);
		expect( res.diagnostics ).toEqual( [
			expect.objectContaining( {
				controlKey: 'requirement',
				reference: 'Page URL',
				code: 'action_field_reference_missing',
			} ),
			expect.objectContaining( {
				controlKey: 'template',
				reference: 'Shared result',
				code: 'action_field_reference_ambiguous',
			} ),
		] );

		const leadingEq = run( [
			cons( {
				template: '=Summary for %Name% (=(1 + 2))',
				rows: [ { key: 'X-Note', value: '== Literal ==' } ],
			} ),
		] );
		expect( leadingEq.diagnostics ).toEqual( [] );

		const leadingEqMissing = run( [
			cons( {
				template: '=Summary for %Missing%',
			} ),
		] );
		expect( leadingEqMissing.diagnostics ).toEqual( [
			expect.objectContaining( {
				controlKey: 'template',
				reference: 'Missing',
				code: 'action_field_reference_missing',
			} ),
		] );

		const list = [ prod( 'Email', 0 ), cons( { template: '' }, 1 ) ];
		const won = run( list );
		expect( won.diagnostics ).toEqual( [] );
		expect( won.actions ).toEqual( list );
	} );

	it( 'allows Password placeholders only on definition-declared visible sensitive controls', () => {
		const descs = [ ...fields, pw ];
		const res = run(
			[
				cons( {
					template: '%Password%',
					sensitiveTemplate: '%Password%',
				} ),
			],
			sensDefs(),
			descs
		);
		expect( res.diagnostics ).toEqual( [
			expect.objectContaining( {
				controlKey: 'template',
				reference: 'Password',
			} ),
		] );

		const cond = sensDefs( {
			visibleWhen: { key: 'mode', operator: '=', value: 'raw' },
		} );
		const base = { sensitiveTemplate: '%Missing Password%' };
		expect(
			run( [ cons( { ...base, mode: 'json' } ) ], cond, descs )
				.diagnostics
		).toEqual( [] );
		expect(
			run( [ cons( { ...base, mode: 'raw' } ) ], cond, descs ).diagnostics
		).toEqual( [
			expect.objectContaining( {
				controlKey: 'sensitiveTemplate',
				code: 'action_field_reference_missing',
			} ),
		] );
	} );

	const baseHook = {
		bodyMode: 'raw',
		url: 'https://example.org/',
		headers: [],
		body: '',
	};
	const twoPws = [
		{ key: 'first', label: 'Password', inputType: 'password' },
		{ key: 'second', label: 'Password', inputType: 'password' },
	];

	it.each( [
		[
			'rejects Password in URL and headers',
			{
				url: 'https://example.org/%Password%',
				headers: [ { key: 'X-Secret', value: '%Password%' } ],
				body: '%password%',
			},
			[ pw ],
			[ 'url', 'headers' ],
			undefined,
		],
		[
			'ignores stale body when bodyMode is json',
			{ bodyMode: 'json', body: '%Missing Password%' },
			[ pw ],
			[],
			undefined,
		],
		[
			'flags ambiguous Password labels in raw body',
			{ body: '%Password%' },
			twoPws,
			[ 'body' ],
			'action_field_reference_ambiguous',
		],
		[
			'blocks Password inside inline formula segments',
			{ body: '(=%Password%)' },
			[ pw ],
			[ 'body' ],
			'action_field_reference_missing',
		],
		[
			'blocks Password in mixed plain-and-formula body',
			{ body: '%Password%:(=%Password%)' },
			[ pw ],
			[ 'body' ],
			'action_field_reference_missing',
		],
	] )(
		'Webhook Password authority: %s',
		( _label, patch, descs, expKeys, expCode ) => {
			const res = run(
				[ act( 'webhook', { ...baseHook, ...patch } ) ],
				hookDefs,
				descs
			);
			expect( keys( res ) ).toEqual( expKeys );
			expect( expCode ? res.diagnostics[ 0 ]?.code : undefined ).toBe(
				expCode
			);
		}
	);
} );
