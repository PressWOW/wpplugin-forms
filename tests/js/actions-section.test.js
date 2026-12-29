/**
 * Definition-driven submission-action editor tests.
 *
 * @package
 */

const React = require( 'react' );
const { speak } = require( '@wordpress/a11y' );
const wpComponents = require( '@wordpress/components' );

const { mount, click, changeValue, act } = require( './helpers/render-react' );
const {
	SUBMISSION_DETAIL_CHOICES,
	availableFieldsForAction,
	canAddAction,
	deepCopyActions,
	isSensitiveActionControl,
	moveAction,
	newAction,
	normalizeActions,
	patchRequirementAt,
	patchSettingsAt,
	removeAt,
	sensitiveFieldsForActionControl,
} = require( '../../src/js/editor/settings/actions-model' );
const {
	ActionsSection,
} = require( '../../src/js/editor/settings/ActionsSection' );

const UUID_RE =
	/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const ID = [
	'11111111-1111-4111-8111-111111111111',
	'22222222-2222-4222-8222-222222222222',
	'33333333-3333-4333-8333-333333333333',
	'44444444-4444-4444-8444-444444444444',
];
const ctrl = ( key, type, label, extra = {} ) => ( {
	key,
	type,
	label,
	...extra,
} );
const vis = ( key, value ) => ( { key, operator: '=', value } );

const defs = {
	email: {
		type: 'email',
		label: 'Email',
		description: 'Send an email.',
		icon: 'email-alt',
		defaults: { to: '', subject: '', fromName: '', replyToField: '' },
		controls: [
			ctrl( 'to', 'text', 'Recipient', {
				placeholders: true,
				formulas: true,
			} ),
			ctrl( 'subject', 'text', 'Subject', {
				placeholders: true,
				formulas: true,
			} ),
			ctrl( 'fromName', 'text', 'From name', { placeholders: true } ),
			ctrl( 'replyToField', 'field', 'Reply-to field', {
				inputTypes: [ 'email' ],
			} ),
		],
		outputs: {},
	},
	'fixture-ai': {
		type: 'fixture-ai',
		label: 'Fixture AI',
		defaults: {
			prompt: 'Classify %Message%',
			outputField: 'Sentiment',
			options: { mode: 'short' },
		},
		controls: [
			ctrl( 'prompt', 'textarea', 'Prompt', { placeholders: true } ),
			ctrl( 'outputField', 'output_name', 'Output field' ),
		],
		outputs: { result: { nameSetting: 'outputField', type: 'string' } },
	},
	fixture: {
		type: 'fixture',
		label: 'Fixture',
		icon: 'admin-generic',
		defaults: {
			count: 1,
			enabled: false,
			mode: 'basic',
			body: '',
			headers: [],
		},
		controls: [
			ctrl( 'count', 'number', 'Count', { min: 0, max: 10, step: 1 } ),
			ctrl( 'enabled', 'toggle', 'Enabled' ),
			ctrl( 'mode', 'select', 'Mode', {
				options: [
					{ value: 'basic', label: 'Basic' },
					{ value: 'raw', label: 'Raw' },
				],
			} ),
			ctrl( 'body', 'textarea', 'Body', {
				visibleWhen: vis( 'mode', 'raw' ),
			} ),
			ctrl( 'numericNote', 'text', 'Numeric note', {
				visibleWhen: vis( 'count', 2 ),
			} ),
			ctrl( 'headers', 'key_value', 'Headers', {
				valuePlaceholders: true,
				reorderable: true,
			} ),
		],
		outputs: {},
	},
	register_user: {
		type: 'register_user',
		label: 'Register User',
		singleton: true,
		blocking: true,
		defaults: {},
		controls: [],
		outputs: {},
	},
};

const env = ( i, type, settings = {}, requirement = '' ) => ( {
	id: typeof i === 'number' ? ID[ i ] : i,
	type,
	requirement,
	settings: { ...( defs[ type ]?.defaults || {} ), ...settings },
} );

const Stateful = ( { initial, onChange, ...props } ) => {
	const [ value, setValue ] = React.useState( initial );
	return React.createElement( ActionsSection, {
		...props,
		value,
		onChange: ( next ) => {
			onChange( next );
			setValue( next );
		},
	} );
};

const q = ( c, sel ) => c.querySelector( sel );
const qa = ( c, sel ) => Array.from( c.querySelectorAll( sel ) );
const byLabel = ( c, m, l ) =>
	qa( c, `[data-marker="${ m }"]` ).find( ( el ) => el.dataset.label === l );
const opts = ( c, l ) =>
	JSON.parse( byLabel( c, 'SelectControl', l ).dataset.options );
const btn = ( c, l ) => q( c, `button[aria-label="${ l }"]` );
const dd = ( c, t ) => q( c, `[data-dropdown-action="${ t }"]` );
const last = ( spy ) => spy.mock.calls.at( -1 )[ 0 ];
const focusedLabel = () => document.activeElement.getAttribute( 'aria-label' );
const tick = () =>
	act( () => new Promise( ( r ) => window.setTimeout( r, 0 ) ) );
const renderSec = ( props, stateful = false ) =>
	mount(
		React.createElement( stateful ? Stateful : ActionsSection, {
			actionTypes: defs,
			onChange: jest.fn(),
			...props,
		} )
	);
const withFixedUuid = ( fn ) => {
	const spy = jest
		.spyOn( globalThis.crypto, 'randomUUID' )
		.mockReturnValue( ID[ 0 ] );
	try {
		fn();
	} finally {
		spy.mockRestore();
	}
};

describe( 'actions-model', () => {
	it( 'creates collision-free UUID envelopes with cloned nested defaults', () => {
		const a = newAction( 'fixture-ai', defs[ 'fixture-ai' ] );
		const b = newAction( 'fixture-ai', defs[ 'fixture-ai' ] );
		expect( a ).toEqual( {
			id: expect.stringMatching( UUID_RE ),
			type: 'fixture-ai',
			requirement: '',
			settings: defs[ 'fixture-ai' ].defaults,
		} );
		expect( a.id ).not.toBe( b.id );
		expect( a.settings.options ).not.toBe(
			defs[ 'fixture-ai' ].defaults.options
		);
		withFixedUuid( () => {
			expect(
				newAction( 'email', defs.email, [ { id: ID[ 0 ] } ] ).id
			).toBe( '00000000-0000-4000-8000-000000000002' );
		} );
	} );

	it( 'normalizes envelopes, merges defaults, preserves unavailable settings, and deduplicates UUIDs', () => {
		withFixedUuid( () => {
			const res = normalizeActions(
				[
					{
						id: ID[ 0 ],
						type: 'fixture-ai',
						settings: { outputField: 'Mood' },
					},
					{
						id: ID[ 0 ].toUpperCase(),
						type: 'email',
						settings: { to: 'a@example.org' },
					},
					{
						id: 'bad',
						type: 'missing-provider',
						settings: { keep: true },
					},
					{ type: 'INVALID TYPE!', settings: {} },
					null,
				],
				defs
			);
			expect( res.map( ( a ) => a.id ) ).toEqual( [
				ID[ 0 ],
				'00000000-0000-4000-8000-000000000002',
				'00000000-0000-4000-8000-000000000003',
			] );
			expect( res[ 0 ].settings ).toEqual( {
				...defs[ 'fixture-ai' ].defaults,
				outputField: 'Mood',
			} );
			expect( res[ 1 ].settings.to ).toBe( 'a@example.org' );
			expect( res[ 2 ].settings ).toEqual( { keep: true } );
		} );
	} );

	it( 'isolates generic requirements from provider settings and fails unsafe values closed', () => {
		const res = normalizeActions(
			[
				{
					id: ID[ 0 ],
					type: 'email',
					requirement: '=%Consent% == "yes"',
					settings: { to: 't@e.org' },
				},
				{
					id: ID[ 1 ],
					type: 'missing-provider',
					requirement: '=true',
					settings: { requirement: 'nested', keep: true },
				},
				{
					type: 'missing-provider',
					requirement: `=${ 'x'.repeat( 4096 ) }`,
					settings: {},
				},
				{ type: 'missing-provider', requirement: '=1 +', settings: {} },
			],
			defs
		);
		expect( res.map( ( a ) => a.requirement ) ).toEqual( [
			'=%Consent% == "yes"',
			'=true',
			'=',
			'=1 +',
		] );
		expect( res[ 0 ].settings ).not.toHaveProperty( 'requirement' );
		expect( res[ 1 ].settings.requirement ).toBe( 'nested' );

		const pReq = patchRequirementAt( res, 0, '=false' );
		expect( pReq[ 0 ].requirement ).toBe( '=false' );
		expect( pReq[ 0 ].settings ).toBe( res[ 0 ].settings );
		expect(
			moveAction( deepCopyActions( pReq.slice( 0, 2 ) ), 0, 1 ).map(
				( a ) => a.requirement
			)
		).toEqual( [ '=true', '=false' ] );

		const pSet = patchSettingsAt( res, 1, {
			requirement: 'no-leak',
			keep: false,
		} );
		expect( pSet[ 1 ].requirement ).toBe( '=true' );
		expect( pSet[ 1 ].settings ).toEqual( {
			requirement: 'no-leak',
			keep: false,
		} );
	} );

	it( 'keeps empty lists empty, caps at twenty, retains one singleton, and patches immutably', () => {
		expect( normalizeActions( [], defs ) ).toEqual( [] );
		expect(
			normalizeActions(
				Array.from( { length: 25 }, () => ( {
					type: 'email',
					settings: {},
				} ) ),
				defs
			)
		).toHaveLength( 20 );

		const list = normalizeActions(
			[
				env( 0, 'register_user' ),
				env( 1, 'email' ),
				env( 2, 'register_user' ),
				env( 3, 'email' ),
			],
			defs
		);
		expect( list.map( ( a ) => a.type ) ).toEqual( [
			'register_user',
			'email',
			'email',
		] );
		expect( canAddAction( 'register_user', defs.register_user, [] ) ).toBe(
			true
		);
		expect(
			canAddAction( 'register_user', defs.register_user, [
				env( 0, 'register_user' ),
			] )
		).toBe( false );

		const headers = [ { key: 'X-Test', value: 'yes' } ];
		const next = patchSettingsAt( [ env( 0, 'email' ) ], 0, {
			id: 'forged',
			type: 'webhook',
			headers,
		} );
		expect( [ next[ 0 ].id, next[ 0 ].type ] ).toEqual( [
			ID[ 0 ],
			'email',
		] );
		expect( next[ 0 ].settings.headers ).toEqual( headers );
		expect( next[ 0 ].settings.headers ).not.toBe( headers );
	} );

	it( 'exports frozen submission details, exposes only earlier outputs, and uses stable field keys', () => {
		expect( Object.isFrozen( SUBMISSION_DETAIL_CHOICES ) ).toBe( true );
		expect(
			SUBMISSION_DETAIL_CHOICES.every( ( c ) => Object.isFrozen( c ) )
		).toBe( true );
		expect(
			SUBMISSION_DETAIL_CHOICES.map( ( c ) => c.placeholder )
		).toEqual( [
			'%Page Title%',
			'%Page URL%',
			'%Source URL%',
			'%Submission Date%',
			'%Submission Time%',
		] );

		const a = newAction( 'fixture-ai', defs[ 'fixture-ai' ] );
		const b = newAction( 'fixture-ai', defs[ 'fixture-ai' ] );
		b.settings.outputField = 'Future';
		expect( deepCopyActions( [ a, b ] )[ 0 ].settings.options ).not.toBe(
			a.settings.options
		);
		expect( moveAction( [ a, b ], 0, 1 ) ).toEqual( [ b, a ] );
		expect( removeAt( [ a, b ], 0 ) ).toEqual( [ b ] );

		const choices = availableFieldsForAction(
			[
				{ key: 'source-url', label: 'Source URL' },
				{ key: 'first-email', label: 'Email' },
				{ key: 'second-email', label: 'email' },
				{ key: 'message', label: 'Message', inputType: 'text' },
			],
			[ a, b ],
			defs,
			1
		);
		expect( choices.slice( 0, 5 ) ).toEqual( SUBMISSION_DETAIL_CHOICES );
		expect(
			choices.slice( 5 ).map( ( c ) => [ c.source, c.placeholder ] )
		).toEqual( [
			[ 'field', '%source-url%' ],
			[ 'field', '%first-email%' ],
			[ 'field', '%second-email%' ],
			[ 'field', '%message%' ],
			[ 'action', '%Sentiment%' ],
		] );
	} );

	it( 'scopes Password choices to approved visible sensitive controls with stable keys', () => {
		const fields = [
			{ key: 'msg', label: 'Secret', inputType: 'text' },
			{ key: 'pw-1', label: 'Secret', inputType: 'password' },
			{ key: 'pw-2', label: 'Secret', inputType: 'password' },
		];
		expect(
			availableFieldsForAction( fields, [], defs, 0 ).map(
				( c ) => c.key
			)
		).not.toContain( 'pw-1' );

		const emailBody = {
			key: 'additionalContent',
			sensitivePlaceholders: true,
		};
		expect(
			sensitiveFieldsForActionControl(
				fields,
				{ type: 'email', settings: {} },
				emailBody
			).map( ( c ) => [ c.placeholder, c.sensitive ] )
		).toEqual( [
			[ '%pw-1%', true ],
			[ '%pw-2%', true ],
		] );

		const hookBody = {
			key: 'body',
			sensitivePlaceholders: true,
			visibleWhen: vis( 'bodyMode', 'raw' ),
		};
		expect(
			sensitiveFieldsForActionControl(
				fields,
				{ type: 'webhook', settings: { bodyMode: 'raw' } },
				hookBody
			)
		).toHaveLength( 2 );
		expect(
			isSensitiveActionControl(
				{ type: 'webhook', settings: { bodyMode: 'json' } },
				hookBody
			)
		).toBe( false );

		const nullCond = {
			key: 'body',
			sensitivePlaceholders: true,
			visibleWhen: vis( 'mode', null ),
		};
		expect( isSensitiveActionControl( { settings: {} }, nullCond ) ).toBe(
			false
		);
		expect(
			isSensitiveActionControl( { settings: { mode: null } }, nullCond )
		).toBe( true );
	} );

	it.each( [
		[
			'requirement',
			{ type: 'email', settings: {} },
			{ key: 'requirement' },
		],
		[ 'email recipient', { type: 'email', settings: {} }, { key: 'to' } ],
		[
			'email subject',
			{ type: 'email', settings: {} },
			{ key: 'subject' },
		],
		[
			'email sender',
			{ type: 'email', settings: {} },
			{ key: 'fromName' },
		],
		[
			'webhook URL',
			{ type: 'webhook', settings: { bodyMode: 'raw' } },
			{ key: 'url' },
		],
		[
			'webhook headers',
			{ type: 'webhook', settings: { bodyMode: 'raw' } },
			{ key: 'headers' },
		],
		[
			'webhook JSON',
			{ type: 'webhook', settings: { bodyMode: 'json' } },
			{ key: 'body' },
		],
		[
			'unrelated raw body',
			{ type: 'fixture', settings: { mode: 'raw' } },
			{ key: 'body' },
		],
	] )( 'keeps Password unavailable for %s', ( _label, action, control ) => {
		const pw = [
			{ key: 'password', label: 'Password', inputType: 'password' },
		];
		expect( isSensitiveActionControl( action, control ) ).toBe( false );
		expect(
			sensitiveFieldsForActionControl( pw, action, control )
		).toEqual( [] );
	} );
} );

describe( 'ActionsSection', () => {
	it( 'renders and edits requirements before provider controls for available and unavailable cards', () => {
		const onChange = jest.fn();
		const { container } = renderSec(
			{
				initial: [
					env( 0, 'email', {}, '=true' ),
					env( 1, 'provider-gone', { keep: true }, '=false' ),
				],
				onChange,
				fields: [ { key: 'consent', label: 'Consent' } ],
			},
			true
		);

		const cards = qa( container, '.pwforms-actions__card' );
		expect(
			cards.map(
				( c ) => q( c, 'input[aria-label="Requirement"]' ).value
			)
		).toEqual( [ '=true', '=false' ] );
		expect(
			q(
				cards[ 0 ],
				'.pwforms-actions__requirement'
			).compareDocumentPosition(
				q( cards[ 0 ], '.pwforms-actions__body' )
			)
		).toBe( window.Node.DOCUMENT_POSITION_FOLLOWING );
		expect(
			q(
				cards[ 1 ],
				'.pwforms-actions__requirement'
			).compareDocumentPosition(
				q( cards[ 1 ], '.pwforms-actions__unavailable' )
			)
		).toBe( window.Node.DOCUMENT_POSITION_FOLLOWING );

		changeValue(
			q( cards[ 0 ], 'input[aria-label="Requirement"]' ),
			'=%Consent% == "yes"'
		);
		expect( last( onChange )[ 0 ] ).toEqual(
			expect.objectContaining( {
				requirement: '=%Consent% == "yes"',
				settings: expect.not.objectContaining( {
					requirement: expect.anything(),
				} ),
			} )
		);
	} );

	it( 'omits used singletons and ignores a stale add-menu callback after concurrent rerender', () => {
		const onChange = jest.fn();
		let controls = [];
		const orig = wpComponents.DropdownMenu;
		const spy = jest
			.spyOn( wpComponents, 'DropdownMenu' )
			.mockImplementation( ( p ) => {
				if ( p.className === 'pwforms-actions__add' ) {
					controls = p.controls || [];
				}
				return orig( p );
			} );
		try {
			const view = renderSec( { value: [], onChange } );
			const stale = controls.find( ( c ) => c.title === 'Register User' );
			view.rerender(
				React.createElement( ActionsSection, {
					value: [ env( 0, 'register_user' ) ],
					onChange,
					actionTypes: defs,
				} )
			);
			expect( dd( view.container, 'Register User' ) ).toBeNull();
			act( () => stale.onClick() );
			expect( onChange ).not.toHaveBeenCalled();
		} finally {
			spy.mockRestore();
		}
	} );

	it( 'separates requirement and provider picker choices and disables empty requirement pickers', () => {
		const { container } = renderSec( {
			value: [
				env( 0, 'fixture-ai', { outputField: 'Sentiment' } ),
				env( 1, 'email' ),
			],
			fields: [ { key: 'message', label: 'Message' } ],
		} );
		const second = qa( container, '.pwforms-actions__card' )[ 1 ];
		const req = q( second, '.pwforms-actions__requirement' );
		expect( dd( req, 'Message — message' ) ).not.toBeNull();
		expect( dd( req, 'Sentiment — from Fixture AI' ) ).not.toBeNull();
		expect( dd( req, 'Source URL (submission detail)' ) ).toBeNull();
		const recWrap = q( second, 'input[aria-label="Recipient"]' ).closest(
			'.pwforms-actions__placeholder-control'
		);
		expect(
			dd( recWrap, 'Source URL (submission detail)' )
		).not.toBeNull();

		const empty = renderSec( { value: [ env( 0, 'email' ) ], fields: [] } );
		expect(
			btn( empty.container, 'Insert field into Requirement' ).disabled
		).toBe( true );
		const bodyBtns = qa(
			empty.container,
			'.pwforms-actions__body button[aria-label^="Insert field into "]'
		);
		expect( bodyBtns.every( ( b ) => ! b.disabled ) ).toBe( true );
	} );

	it( 'marks approved sensitive bodies, inserts stable Password keys, and excludes other controls', () => {
		const sensDefs = {
			...defs,
			email: {
				...defs.email,
				defaults: { ...defs.email.defaults, additionalContent: '' },
				controls: [
					...defs.email.controls,
					ctrl(
						'additionalContent',
						'textarea',
						'Additional content',
						{
							placeholders: true,
							sensitivePlaceholders: true,
						}
					),
				],
			},
			webhook: {
				type: 'webhook',
				label: 'Webhook',
				defaults: {
					url: '',
					headers: [ { key: 'X-Test', value: '' } ],
					bodyMode: 'raw',
					body: '',
				},
				controls: [
					ctrl( 'url', 'text', 'URL', { placeholders: true } ),
					ctrl( 'headers', 'key_value', 'Headers', {
						valuePlaceholders: true,
					} ),
					ctrl( 'body', 'textarea', 'Raw body', {
						placeholders: true,
						sensitivePlaceholders: true,
						visibleWhen: vis( 'bodyMode', 'raw' ),
					} ),
				],
				outputs: {},
			},
		};
		const onChange = jest.fn();
		const { container } = renderSec(
			{
				initial: [
					env( 0, 'email', { additionalContent: '' } ),
					{
						id: ID[ 1 ],
						type: 'webhook',
						requirement: '',
						settings: { ...sensDefs.webhook.defaults },
					},
				],
				onChange,
				actionTypes: sensDefs,
				fields: [
					{ key: 'pw-1', label: 'Secret', inputType: 'password' },
					{ key: 'pw-2', label: 'Secret', inputType: 'password' },
				],
			},
			true
		);

		const cards = qa( container, '.pwforms-actions__card' );
		const emailBody = q(
			cards[ 0 ],
			'textarea[aria-label="Additional content"]'
		).closest( '.pwforms-actions__sensitive-control' );
		const hookBody = q(
			cards[ 1 ],
			'textarea[aria-label="Raw body"]'
		).closest( '.pwforms-actions__sensitive-control' );
		[ emailBody, hookBody ].forEach( ( el ) => {
			expect(
				q( el, '.pwforms-actions__sensitive-badge' )
			).not.toBeNull();
			expect( dd( el, 'Secret — pw-2' ) ).not.toBeNull();
		} );

		const forbidden = [
			q( cards[ 0 ], '.pwforms-actions__requirement' ),
			...[ 'Recipient', 'Subject', 'From name' ].map( ( l ) =>
				q( cards[ 0 ], `input[aria-label="${ l }"]` ).closest(
					'.pwforms-actions__placeholder-control'
				)
			),
			q( cards[ 1 ], 'input[aria-label="URL"]' ).closest(
				'.pwforms-actions__placeholder-control'
			),
			q( cards[ 1 ], '.pwforms-actions__key-value' ),
		];
		forbidden.forEach( ( el ) =>
			expect( dd( el, 'Secret — pw-2' ) ).toBeNull()
		);

		click( dd( emailBody, 'Secret — pw-2' ) );
		expect( last( onChange )[ 0 ].settings.additionalContent ).toBe(
			'%pw-2%'
		);
		click( dd( hookBody, 'Secret — pw-1' ) );
		expect( last( onChange )[ 1 ].settings.body ).toBe( '%pw-1%' );
	} );

	it( 'names insertion buttons contextually and enforces formula source safety/limits only where enabled', () => {
		const onChange = jest.fn();
		const { container } = renderSec( {
			value: [
				env( 0, 'email' ),
				env( 1, 'fixture-ai' ),
				env( 2, 'fixture', {
					headers: [ { key: 'X-Test', value: '' } ],
				} ),
			],
			onChange,
			fields: [ { key: 'message', label: 'Message' } ],
		} );

		const controls = qa(
			container,
			'.pwforms-actions__placeholder-control'
		);
		expect( controls ).toHaveLength( 8 );
		controls.forEach( ( el ) => {
			const input = q( el, 'input, textarea' );
			const button = q( el, 'button' );
			expect(
				input.closest( '.pwforms-actions__placeholder-input' )
			).not.toBeNull();
			expect( button.getAttribute( 'aria-label' ) ).toBe(
				`Insert field into ${ input.getAttribute( 'aria-label' ) }`
			);
			expect( [
				button.dataset.icon,
				button.dataset.showTooltip,
			] ).toEqual( [ 'shortcode', '1' ] );
		} );

		const fromName = q( container, 'input[aria-label="From name"]' );
		const recipient = q( container, 'input[aria-label="Recipient"]' );
		expect(
			q( fromName.closest( '[data-marker="TextControl"]' ), 'p' )
		).toBeNull();
		expect(
			q( recipient.closest( '[data-marker="TextControl"]' ), 'p' )
		).not.toBeNull();

		changeValue( fromName, 'Name\u0000' );
		expect( last( onChange )[ 0 ].settings.fromName ).toBe( 'Name\u0000' );

		onChange.mockClear();
		changeValue( recipient, '(=%Message%)\u0000' );
		expect( onChange ).not.toHaveBeenCalled();

		changeValue( recipient, '😀'.repeat( 20000 ) );
		expect( onChange ).toHaveBeenCalledTimes( 1 );
		changeValue( recipient, '😀'.repeat( 20001 ) );
		expect( onChange ).toHaveBeenCalledTimes( 1 );
	} );

	it.each( [
		[ 'available', 'email', 'Email' ],
		[ 'unavailable', 'provider-gone', 'provider-gone' ],
	] )(
		'disables move controls on a singleton %s card while allowing removal and focusing Add action',
		async ( _kind, type, label ) => {
			const onChange = jest.fn();
			const { container } = renderSec(
				{ initial: [ env( 0, type ) ], onChange },
				true
			);
			const up = btn( container, `Move ${ label } action 1 of 1 up` );
			const down = btn( container, `Move ${ label } action 1 of 1 down` );
			const rem = btn( container, `Remove ${ label } action 1 of 1` );

			expect( [ up.disabled, down.disabled, rem.disabled ] ).toEqual( [
				true,
				true,
				false,
			] );
			click( up );
			click( down );
			expect( onChange ).not.toHaveBeenCalled();
			expect( speak ).not.toHaveBeenCalled();

			click( rem );
			await tick();
			expect( onChange ).toHaveBeenLastCalledWith( [] );
			expect( focusedLabel() ).toBe( 'Add action' );
		}
	);

	it( 'enforces multi-card operation boundaries and renders/patches all control kinds with visibleWhen', () => {
		const onChange = jest.fn();
		const { container } = renderSec(
			{
				initial: [
					env( 0, 'fixture', { mode: 'basic' } ),
					env( 1, 'provider-gone' ),
					env( 2, 'email' ),
					env( 3, 'fixture-ai' ),
				],
				onChange,
				fields: [
					{ key: 'email', label: 'Email', inputType: 'email' },
					{ key: 'name', label: 'Name', inputType: 'text' },
				],
			},
			true
		);

		[
			[ 'Fixture action 1 of 4', true, false, false ],
			[ 'provider-gone action 2 of 4', false, false, false ],
			[ 'Fixture AI action 4 of 4', false, true, false ],
		].forEach( ( [ name, up, down, rem ] ) => {
			expect( [
				btn( container, `Move ${ name } up` ).disabled,
				btn( container, `Move ${ name } down` ).disabled,
				btn( container, `Remove ${ name }` ).disabled,
			] ).toEqual( [ up, down, rem ] );
		} );

		expect(
			q( byLabel( container, 'TextControl', 'Count' ), 'input' ).type
		).toBe( 'number' );
		expect(
			byLabel( container, 'TextareaControl', 'Body' )
		).toBeUndefined();
		expect(
			byLabel( container, 'TextControl', 'Numeric note' )
		).toBeUndefined();
		expect( q( container, '.pwforms-actions__key-value' ) ).not.toBeNull();
		expect( opts( container, 'Reply-to field' ) ).toEqual( [
			'',
			'email',
		] );

		changeValue(
			q( byLabel( container, 'TextControl', 'Count' ), 'input' ),
			'2'
		);
		expect(
			byLabel( container, 'TextControl', 'Numeric note' )
		).toBeTruthy();
		click( q( byLabel( container, 'ToggleControl', 'Enabled' ), 'input' ) );
		changeValue(
			q( byLabel( container, 'SelectControl', 'Mode' ), 'select' ),
			'raw'
		);
		changeValue(
			q( byLabel( container, 'TextareaControl', 'Body' ), 'textarea' ),
			'raw body'
		);
		expect( last( onChange )[ 0 ].settings ).toMatchObject( {
			count: 2,
			enabled: true,
			mode: 'raw',
			body: 'raw body',
		} );

		changeValue(
			q( container, 'input[aria-label="Recipient"]' ),
			'owner@example.org'
		);
		changeValue(
			q(
				byLabel( container, 'SelectControl', 'Reply-to field' ),
				'select'
			),
			'email'
		);
		expect( last( onChange )[ 2 ].settings ).toMatchObject( {
			to: 'owner@example.org',
			replyToField: 'email',
		} );

		changeValue(
			q( container, 'textarea[aria-label="Prompt"]' ),
			'Classify %Email%'
		);
		changeValue(
			q( container, 'input[aria-label="Output field"]' ),
			'Mood'
		);
		expect( last( onChange )[ 3 ].settings ).toMatchObject( {
			prompt: 'Classify %Email%',
			outputField: 'Mood',
		} );
	} );

	it( 'adds with unique IDs, announces assertively, restores focus across add/move/remove, and caps at twenty', async () => {
		const onChange = jest.fn();
		const spy = jest
			.spyOn( globalThis.crypto, 'randomUUID' )
			.mockReturnValue( ID[ 0 ] );
		try {
			const { container } = renderSec(
				{ initial: [ env( 0, 'email' ) ], onChange },
				true
			);
			expect(
				q( container, '.pwforms-actions__toolbar' ).nextElementSibling
			).toBe( q( container, '.pwforms-actions__list' ) );
			expect(
				qa( container, 'button[aria-label="Add action"]' )
			).toHaveLength( 1 );

			click( dd( container, 'Fixture AI' ) );
			await tick();
			expect( last( onChange )[ 1 ] ).toEqual(
				expect.objectContaining( {
					type: 'fixture-ai',
					id: '00000000-0000-4000-8000-000000000002',
				} )
			);
			expect( speak ).toHaveBeenCalledWith(
				expect.any( String ),
				'assertive'
			);
			expect( focusedLabel() ).toBe( 'Fixture AI action 2 of 2' );

			click( btn( container, 'Move Fixture AI action 2 of 2 up' ) );
			await tick();
			expect( focusedLabel() ).toBe( 'Fixture AI action 1 of 2' );

			click( btn( container, 'Remove Fixture AI action 1 of 2' ) );
			await tick();
			expect( focusedLabel() ).toBe( 'Email action 1 of 1' );
		} finally {
			spy.mockRestore();
		}

		const full = Array.from( { length: 20 }, ( _v, i ) =>
			env(
				`${ String( i ).padStart( 8, '0' ) }-1111-4111-8111-111111111111`,
				'email'
			)
		);
		expect(
			btn( renderSec( { value: full } ).container, 'Add action' ).disabled
		).toBe( true );
	} );

	it( 'manages key/value rows immutably with logical focus restoration across move and removal', async () => {
		const orig = env( 0, 'fixture', {
			headers: [
				{ key: 'First', value: 'one' },
				{ key: 'Second', value: 'two' },
			],
		} );
		const onChange = jest.fn();
		const { container } = renderSec(
			{ initial: [ orig ], onChange },
			true
		);

		click( btn( container, 'Add Headers row' ) );
		expect( last( onChange )[ 0 ].settings.headers ).toHaveLength( 3 );
		expect( orig.settings.headers ).toHaveLength( 2 );

		changeValue(
			q( container, 'input[aria-label="Headers key 1"]' ),
			'Ed'
		);
		changeValue(
			q( container, 'input[aria-label="Headers value 1"]' ),
			'ch'
		);
		expect( last( onChange )[ 0 ].settings.headers[ 0 ] ).toEqual( {
			key: 'Ed',
			value: 'ch',
		} );

		click( btn( container, 'Move Headers row 2 up' ) );
		await tick();
		expect( focusedLabel() ).toBe( 'Headers key 1' );

		for ( const expected of [
			'Headers key 1',
			'Headers key 1',
			'Add Headers row',
		] ) {
			click( btn( container, 'Remove Headers row 1' ) );
			await tick();
			expect( focusedLabel() ).toBe( expected );
		}
	} );

	it( 'inserts earlier outputs at focused selection, disambiguates labels, and recalculates on reorder', async () => {
		const onChange = jest.fn();
		const { container } = renderSec(
			{
				initial: [
					env( 0, 'fixture-ai', { outputField: 'Sentiment' } ),
					env( 1, 'fixture-ai', {
						prompt: 'Hello world',
						outputField: 'Future',
					} ),
				],
				onChange,
				fields: [
					{ key: 'billing-email', label: 'Email' },
					{ key: 'contact-email', label: 'Email' },
				],
			},
			true
		);

		const target = qa( container, 'textarea[aria-label="Prompt"]' )[ 1 ];
		act( () => {
			target.focus();
			target.setSelectionRange( 6, 11 );
		} );
		const wrap = target.closest( '.pwforms-actions__placeholder-control' );
		expect( dd( wrap, 'Email — billing-email' ) ).not.toBeNull();

		click( dd( wrap, 'Sentiment — from Fixture AI' ) );
		expect( last( onChange )[ 1 ].settings.prompt ).toBe(
			'Hello %Sentiment%'
		);
		await tick();
		expect( document.activeElement ).toBe( target );

		click( dd( wrap, 'Email — contact-email' ) );
		expect( last( onChange )[ 1 ].settings.prompt ).toContain(
			'%contact-email%'
		);

		click( btn( container, 'Move Fixture AI action 2 of 2 up' ) );
		expect( dd( container, 'Sentiment — from Fixture AI' ) ).toBeNull();
		expect( dd( container, 'Future — from Fixture AI' ) ).not.toBeNull();
		expect( last( onChange )[ 0 ].settings.prompt ).toContain(
			'%Sentiment%'
		);
	} );

	it( 'preserves unavailable settings across move and remove with focus restoration', async () => {
		const missing = env( 0, 'provider-gone', { secret: 'preserved' } );
		const email = env( 1, 'email' );
		const onChange = jest.fn();
		const { container } = renderSec(
			{ initial: [ missing, email ], onChange },
			true
		);

		expect(
			q( container, '.pwforms-actions__unavailable' )
		).not.toBeNull();
		expect( container.textContent ).toContain( '"secret": "preserved"' );

		click( btn( container, 'Move provider-gone action 1 of 2 down' ) );
		expect( onChange ).toHaveBeenLastCalledWith( [ email, missing ] );
		expect( speak ).toHaveBeenCalledWith(
			expect.any( String ),
			'assertive'
		);

		click( btn( container, 'Remove provider-gone action 2 of 2' ) );
		await tick();
		expect( onChange ).toHaveBeenLastCalledWith( [ email ] );
		expect( focusedLabel() ).toBe( 'Email action 1 of 1' );
	} );

	it( 'keeps unconfigured actions editable, guards disabled select options, and scopes password mappings', () => {
		const mailer = {
			type: 'mailerlite',
			label: 'MailerLite',
			defaults: {
				emailField: '',
				fieldMappings: [ { key: 'name', value: '' } ],
			},
			controls: [
				ctrl( 'emailField', 'field', 'Email field', {
					inputTypes: [ 'email' ],
				} ),
				ctrl( 'fieldMappings', 'key_value', 'Subscriber fields', {
					keyOptions: [ { value: 'name', label: 'First name' } ],
					valuePlaceholders: true,
					formulas: true,
				} ),
			],
			outputs: {},
			globalSettings: {
				configured: false,
				url: '/wp-admin/edit.php?page=pwforms-settings#mailerlite',
			},
		};
		const mView = renderSec( {
			value: [
				env( 'm-id', 'mailerlite', {
					fieldMappings: [ { key: 'name', value: '' } ],
				} ),
			],
			actionTypes: { mailerlite: mailer },
			fields: [ { key: 'email', label: 'Email', inputType: 'email' } ],
		} );
		const warn = q( mView.container, '.pwforms-actions__settings-warning' );
		expect( warn.getAttribute( 'role' ) ).toBe( 'status' );
		expect( q( warn, 'a' ).getAttribute( 'href' ) ).toContain(
			'#mailerlite'
		);
		expect(
			btn(
				mView.container,
				'Insert field into Subscriber fields value 1'
			)
		).not.toBeNull();

		const pwCtrl = ctrl( 'passwordField', 'field', 'Password field', {
			inputTypes: [ 'password' ],
		} );
		const regDef = {
			type: 'register_user',
			label: 'Register User',
			defaults: { role: 'subscriber', emailField: '', passwordField: '' },
			controls: [
				ctrl( 'role', 'select', 'Role', {
					options: [
						{ value: 'subscriber', label: 'Subscriber' },
						{
							value: 'administrator',
							label: 'Admin',
							disabled: true,
						},
					],
				} ),
				ctrl( 'emailField', 'field', 'Email field', {
					inputTypes: [ 'email' ],
				} ),
				pwCtrl,
			],
			outputs: {},
		};
		const fields = [
			{ key: 'email', label: 'Email', inputType: 'email' },
			{ key: 'password', label: 'Password', inputType: 'password' },
		];
		const onChange = jest.fn();
		const reg = renderSec( {
			value: [ env( 'r-id', 'register_user', { role: 'subscriber' } ) ],
			onChange,
			actionTypes: { register_user: regDef },
			fields,
		} );
		const role = byLabel( reg.container, 'SelectControl', 'Role' );
		expect( JSON.parse( role.dataset.disabledOptions ) ).toEqual( [
			'administrator',
		] );
		changeValue( q( role, 'select' ), 'administrator' );
		expect( onChange ).not.toHaveBeenCalled();
		expect( opts( reg.container, 'Email field' ) ).toEqual( [
			'',
			'email',
		] );
		expect( opts( reg.container, 'Password field' ) ).toEqual( [
			'',
			'password',
		] );

		reg.rerender(
			React.createElement( ActionsSection, {
				value: [
					env( 'r-id', 'register_user', { role: 'administrator' } ),
				],
				onChange,
				actionTypes: { register_user: regDef },
				fields,
			} )
		);
		expect(
			byLabel( reg.container, 'SelectControl', 'Role' ).dataset.value
		).toBe( 'administrator' );

		const otherDef = {
			...regDef,
			type: 'other',
			label: 'Other',
			defaults: { passwordField: '' },
			controls: [ pwCtrl ],
		};
		const other = renderSec( {
			value: [ env( 'o-id', 'other' ) ],
			actionTypes: { other: otherDef },
			fields,
		} );
		expect( opts( other.container, 'Password field' ) ).toEqual( [ '' ] );
	} );
} );
