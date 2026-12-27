/**
 * Definition-driven submission-action editor tests.
 *
 * @package
 */

const React = require( 'react' );
const { createRoot } = require( 'react-dom/client' );
const { act } = require( 'react' );

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const mockSpeak = jest.fn();
let latestDropdownControls = [];

jest.mock( '@wordpress/a11y', () => ( { speak: mockSpeak } ), {
	virtual: true,
} );

const mockControl = ( name, props ) => {
	const react = require( 'react' );
	return react.createElement(
		'div',
		{
			'data-marker': name,
			'data-label': props.label,
			'data-value': props.value,
			className: props.className,
			'data-next40': props.__next40pxDefaultSize ? '1' : '0',
			'data-nomargin': props.__nextHasNoMarginBottom ? '1' : '0',
			'data-options': Array.isArray( props.options )
				? JSON.stringify(
						props.options.map( ( option ) => option.value )
				  )
				: undefined,
			'data-disabled-options': Array.isArray( props.options )
				? JSON.stringify(
						props.options
							.filter( ( option ) => option.disabled )
							.map( ( option ) => option.value )
				  )
				: undefined,
		},
		props.label,
		[ 'TextControl', 'TextareaControl' ].includes( name )
			? react.createElement(
					name === 'TextareaControl' ? 'textarea' : 'input',
					{
						ref: props.ref,
						value: props.value ?? '',
						type: props.type,
						min: props.min,
						max: props.max,
						step: props.step,
						onChange: ( event ) =>
							props.onChange?.( event.target.value ),
						onSelect: props.onSelect,
						onFocus: props.onFocus,
						'aria-label': props.label,
					}
			  )
			: null,
		props.help ? react.createElement( 'p', null, props.help ) : null,
		name === 'SelectControl' && typeof props.onChange === 'function'
			? react.createElement(
					'button',
					{
						type: 'button',
						'data-select-change': props.label,
						onClick: () =>
							props.onChange( props.options?.[ 1 ]?.value ?? '' ),
					},
					'change'
			  )
			: null
	);
};

jest.mock(
	'@wordpress/components',
	() => {
		const react = require( 'react' );
		return {
			Button: react.forwardRef( ( props, ref ) =>
				react.createElement(
					'button',
					{
						ref,
						type: 'button',
						onClick: props.onClick,
						className: props.className,
						disabled: props.disabled,
						'aria-label': props.label,
					},
					props.children || props.label
				)
			),
			DropdownMenu: ( props ) => {
				latestDropdownControls = props.controls || [];
				if (
					!( props.controls || [] ).length &&
					typeof props.children !== 'function'
				) {
					return null;
				}
				return react.createElement(
						'div',
					{
						'data-marker': 'DropdownMenu',
						className: props.className,
					},
					react.createElement(
						'button',
						{
							ref: props.toggleProps?.ref,
							type: 'button',
							disabled: props.toggleProps?.disabled,
							'aria-label': props.label,
							'data-icon': props.icon,
							'data-show-tooltip': props.toggleProps?.showTooltip
								? '1'
								: '0',
						},
						props.label
					),
					...( props.controls || [] ).map( ( control ) =>
						react.createElement(
							'button',
							{
								key: control.title,
								type: 'button',
								'data-dropdown-action': control.title,
								onClick: control.onClick,
							},
							control.title
						)
					)
				);
			},
			Icon: ( props ) =>
				react.createElement(
					'span',
					{ 'data-marker': 'Icon' },
					props.icon
				),
			SelectControl: ( props ) => mockControl( 'SelectControl', props ),
			TextControl: react.forwardRef( ( props, ref ) =>
				mockControl( 'TextControl', { ...props, ref } )
			),
			TextareaControl: react.forwardRef( ( props, ref ) =>
				mockControl( 'TextareaControl', { ...props, ref } )
			),
			ToggleControl: ( props ) =>
				react.createElement(
					'button',
					{
						type: 'button',
						'data-marker': 'ToggleControl',
						'data-label': props.label,
						'data-checked': props.checked ? '1' : '0',
						onClick: () => props.onChange( ! props.checked ),
					},
					props.label
				),
			__experimentalVStack: ( props ) =>
				react.createElement(
					'div',
					{ 'data-marker': 'VStack', className: props.className },
					props.children
				),
			__experimentalHStack: ( props ) =>
				react.createElement(
					'div',
					{ 'data-marker': 'HStack', className: props.className },
					props.children
				),
		};
	},
	{ virtual: true }
);

jest.mock(
	'@wordpress/i18n',
	() => ( {
		__: ( text ) => text,
		sprintf: ( format, ...values ) =>
			format
				.replace( /%(\d+)\$[sd]/g, ( match, position ) =>
					String( values[ Number( position ) - 1 ] )
				)
				.replace( /%s/g, () => String( values.shift() ) ),
	} ),
	{ virtual: true }
);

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

const UUID_PATTERN =
	/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

const actionDefinitions = {
	email: {
		type: 'email',
		label: 'Email',
		description: 'Send an email.',
		icon: 'email-alt',
		defaults: { to: '', subject: '', fromName: '', replyToField: '' },
		controls: [
			{ key: 'to', type: 'text', label: 'Recipient', placeholders: true, formulas: true },
			{
				key: 'subject',
				type: 'text',
				label: 'Subject',
				placeholders: true,
				formulas: true,
			},
			{
				key: 'fromName',
				type: 'text',
				label: 'From name',
				placeholders: true,
			},
			{
				key: 'replyToField',
				type: 'field',
				label: 'Reply-to field',
				inputTypes: [ 'email' ],
			},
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
			{
				key: 'prompt',
				type: 'textarea',
				label: 'Prompt',
				placeholders: true,
			},
			{ key: 'outputField', type: 'output_name', label: 'Output field' },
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
			{
				key: 'count',
				type: 'number',
				label: 'Count',
				min: 0,
				max: 10,
				step: 1,
			},
			{ key: 'enabled', type: 'toggle', label: 'Enabled' },
			{
				key: 'mode',
				type: 'select',
				label: 'Mode',
				options: [
					{ value: 'basic', label: 'Basic' },
					{ value: 'raw', label: 'Raw' },
				],
			},
			{
				key: 'body',
				type: 'textarea',
				label: 'Body',
				visibleWhen: { key: 'mode', operator: '=', value: 'raw' },
			},
			{
				key: 'numericNote',
				type: 'text',
				label: 'Numeric note',
				visibleWhen: { key: 'count', operator: '=', value: 2 },
			},
			{
				key: 'headers',
				type: 'key_value',
				label: 'Headers',
				valuePlaceholders: true,
				reorderable: true,
			},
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

const envelope = ( id, type, settings = {} ) => ( {
	id,
	type,
	settings: { ...( actionDefinitions[ type ]?.defaults || {} ), ...settings },
} );

const render = ( element ) => {
	const container = document.createElement( 'div' );
	document.body.appendChild( container );
	const root = createRoot( container );
	act( () => root.render( element ) );
	return {
		container,
		rerender: ( next ) => act( () => root.render( next ) ),
		unmount: () =>
			act( () => {
				root.unmount();
				container.remove();
			} ),
	};
};

const StatefulActions = ( { initial, onChange, ...props } ) => {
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

const changeInput = ( input, value ) => {
	const prototype =
		input.tagName === 'TEXTAREA'
			? window.HTMLTextAreaElement.prototype
			: window.HTMLInputElement.prototype;
	Object.getOwnPropertyDescriptor( prototype, 'value' ).set.call(
		input,
		value
	);
	input.dispatchEvent( new window.Event( 'input', { bubbles: true } ) );
};

const findByLabel = ( container, marker, label ) =>
	Array.from(
		container.querySelectorAll( `[data-marker="${ marker }"]` )
	).find( ( element ) => element.getAttribute( 'data-label' ) === label );

describe( 'actions-model', () => {
	it( 'creates UUID envelopes with independent nested definition defaults', () => {
		const first = newAction(
			'fixture-ai',
			actionDefinitions[ 'fixture-ai' ]
		);
		const second = newAction(
			'fixture-ai',
			actionDefinitions[ 'fixture-ai' ]
		);
		expect( first ).toEqual( {
			id: expect.stringMatching( UUID_PATTERN ),
			type: 'fixture-ai',
			requirement: '',
			settings: actionDefinitions[ 'fixture-ai' ].defaults,
		} );
		expect( first.id ).not.toBe( second.id );
		expect( first.settings.options ).not.toBe(
			actionDefinitions[ 'fixture-ai' ].defaults.options
		);
	} );

	it( 'allocates a collision-free UUID for newly added actions', () => {
		const stableId = '11111111-1111-4111-8111-111111111111';
		const randomUuid = jest
			.spyOn( globalThis.crypto, 'randomUUID' )
			.mockReturnValue( stableId );
		try {
			expect(
				newAction( 'email', actionDefinitions.email, [
					{ id: stableId },
				] ).id
			).toBe( '00000000-0000-4000-8000-000000000002' );
		} finally {
			randomUuid.mockRestore();
		}
	} );

	it( 'normalizes legacy/envelope actions and preserves unavailable settings', () => {
		const stableId = '11111111-1111-4111-8111-111111111111';
		const normalized = normalizeActions(
			[
				{ type: 'email', to: 'legacy@example.org' },
				{
					id: stableId,
					type: 'fixture-ai',
					settings: { outputField: 'Mood' },
				},
				{
					id: 'bad',
					type: 'missing-provider',
					settings: { keep: true },
				},
			],
			actionDefinitions
		);
		expect( normalized[ 0 ].settings.to ).toBe( 'legacy@example.org' );
		expect( normalized[ 1 ] ).toEqual( {
			id: stableId,
			type: 'fixture-ai',
			requirement: '',
			settings: {
				...actionDefinitions[ 'fixture-ai' ].defaults,
				outputField: 'Mood',
			},
		} );
		expect( normalized[ 2 ].settings ).toEqual( { keep: true } );
	} );

	it( 'keeps generic requirements outside provider settings through model operations', () => {
		const stableId = '11111111-1111-4111-8111-111111111111';
		const normalized = normalizeActions(
			[
				{
					id: stableId,
					type: 'email',
					requirement: '=%Consent% == "yes"',
					settings: { to: 'team@example.org' },
				},
				{
					type: 'missing-provider',
					requirement: '=true',
					settings: { keep: true },
				},
			],
			actionDefinitions
		);

		expect( normalized[ 0 ].requirement ).toBe(
			'=%Consent% == "yes"'
		);
		expect( normalized[ 0 ].settings ).not.toHaveProperty( 'requirement' );
		expect( normalized[ 1 ].requirement ).toBe( '=true' );

		const patched = patchRequirementAt( normalized, 0, '=false' );
		expect( patched[ 0 ].requirement ).toBe( '=false' );
		expect( patched[ 0 ].settings ).toBe( normalized[ 0 ].settings );
		const copy = deepCopyActions( patched );
		expect( copy ).toEqual( patched );
		expect(
			moveAction( copy, 0, 1 ).map( ( action ) => action.requirement )
		).toEqual( [ '=true', '=false' ] );
	} );

	it( 'distinguishes legacy provider requirement settings and fails unsafe canonical requirements closed', () => {
		const normalized = normalizeActions(
			[
				{
					type: 'missing-provider',
					requirement: 'provider-value',
					other: true,
				},
				{
					type: 'missing-provider',
					requirement: '=true',
					settings: {
						requirement: 'nested-provider-value',
						other: true,
					},
				},
				{
					type: 'missing-provider',
					requirement: `=${ 'x'.repeat( 4096 ) }`,
					settings: {},
				},
				{
					type: 'missing-provider',
					requirement: '=1 +',
					settings: {},
				},
			],
			actionDefinitions
		);

		expect( normalized[ 0 ].requirement ).toBe( '' );
		expect( normalized[ 0 ].settings.requirement ).toBe( 'provider-value' );
		expect( normalized[ 1 ].requirement ).toBe( '=true' );
		expect( normalized[ 1 ].settings.requirement ).toBe(
			'nested-provider-value'
		);
		expect( normalized[ 2 ].requirement ).toBe( '=' );
		expect( normalized[ 3 ].requirement ).toBe( '=1 +' );

		const patched = patchSettingsAt( normalized, 1, {
			requirement: 'must-not-leak',
			other: false,
		} );
		expect( patched[ 1 ].settings.requirement ).toBe( 'must-not-leak' );
		expect( patched[ 1 ].settings.other ).toBe( false );
	} );

	it( 'preserves the first UUID and regenerates duplicate or colliding IDs', () => {
		const stableId = '11111111-1111-4111-8111-111111111111';
		const randomUuid = jest
			.spyOn( globalThis.crypto, 'randomUUID' )
			.mockReturnValue( stableId );

		try {
			const normalized = normalizeActions(
				[
					{ id: stableId, type: 'email', settings: {} },
					{ id: stableId.toUpperCase(), type: 'email', settings: {} },
					{ id: 'malformed', type: 'email', settings: {} },
				],
				actionDefinitions
			);

			expect( normalized.map( ( action ) => action.id ) ).toEqual( [
				stableId,
				'00000000-0000-4000-8000-000000000002',
				'00000000-0000-4000-8000-000000000003',
			] );
		} finally {
			randomUuid.mockRestore();
		}
	} );

	it( 'seeds Email, caps at twenty, and patches settings immutably', () => {
		const seeded = normalizeActions( [], actionDefinitions, {
			siteAdminEmail: 'admin@example.org',
		} );
		expect( seeded[ 0 ].settings.to ).toBe( 'admin@example.org' );
		expect(
			normalizeActions(
				Array.from( { length: 25 }, () => ( { type: 'email' } ) ),
				actionDefinitions
			)
		).toHaveLength( 20 );
		const headers = [ { key: 'X-Test', value: 'yes' } ];
		const next = patchSettingsAt( seeded, 0, { type: 'webhook', headers } );
		expect( next[ 0 ].type ).toBe( 'email' );
		expect( next[ 0 ].settings.headers ).toEqual( headers );
		expect( next[ 0 ].settings.headers ).not.toBe( headers );
	} );

	it( 'retains the first singleton while ordinary actions remain repeatable', () => {
		const normalized = normalizeActions(
			[
				envelope( '11111111-1111-4111-8111-111111111111', 'register_user' ),
				envelope( '22222222-2222-4222-8222-222222222222', 'email' ),
				envelope( '33333333-3333-4333-8333-333333333333', 'register_user' ),
				envelope( '44444444-4444-4444-8444-444444444444', 'email' ),
			],
			actionDefinitions
		);

		expect( normalized.map( ( action ) => action.type ) ).toEqual( [
			'register_user',
			'email',
			'email',
		] );
	} );

	it( 'rechecks singleton cardinality against a stale menu callback snapshot', () => {
		const definition = actionDefinitions.register_user;
		expect( canAddAction( 'register_user', definition, [] ) ).toBe( true );
		expect(
			canAddAction( 'register_user', definition, [
				envelope(
					'11111111-1111-4111-8111-111111111111',
					'register_user'
				),
			] )
		).toBe( false );
	} );

	it( 'deep-copies, moves, removes, and exposes only earlier outputs', () => {
		const first = newAction(
			'fixture-ai',
			actionDefinitions[ 'fixture-ai' ]
		);
		const second = newAction(
			'fixture-ai',
			actionDefinitions[ 'fixture-ai' ]
		);
		second.settings.outputField = 'Future';
		const list = [ first, second ];
		const copy = deepCopyActions( list );
		expect( copy[ 0 ].settings.options ).not.toBe( first.settings.options );
		expect( moveAction( list, 0, 1 ) ).toEqual( [ second, first ] );
		expect( removeAt( list, 0 ) ).toEqual( [ second ] );
		expect(
			availableFieldsForAction(
				[ { key: 'message', label: 'Message' } ],
				list,
				actionDefinitions,
				1
			).map( ( choice ) => choice.placeholder )
		).toEqual( [
			'%Page Title%',
			'%Page URL%',
			'%Source URL%',
			'%Submission Date%',
			'%Submission Time%',
			'%message%',
			'%Sentiment%',
		] );
	} );

	it( 'exports immutable submission details in runtime order and prepends them to action choices', () => {
		expect( Object.isFrozen( SUBMISSION_DETAIL_CHOICES ) ).toBe( true );
		expect(
			SUBMISSION_DETAIL_CHOICES.every( ( choice ) =>
				Object.isFrozen( choice )
			)
		).toBe( true );
		expect( SUBMISSION_DETAIL_CHOICES ).toEqual( [
			{
				key: 'Page Title',
				value: 'Page Title',
				label: 'Page Title',
				source: 'details',
				placeholder: '%Page Title%',
			},
			{
				key: 'Page URL',
				value: 'Page URL',
				label: 'Page URL',
				source: 'details',
				placeholder: '%Page URL%',
			},
			{
				key: 'Source URL',
				value: 'Source URL',
				label: 'Source URL',
				source: 'details',
				placeholder: '%Source URL%',
			},
			{
				key: 'Submission Date',
				value: 'Submission Date',
				label: 'Submission Date',
				source: 'details',
				placeholder: '%Submission Date%',
			},
			{
				key: 'Submission Time',
				value: 'Submission Time',
				label: 'Submission Time',
				source: 'details',
				placeholder: '%Submission Time%',
			},
		] );

		const choices = availableFieldsForAction(
			[ { key: 'message', label: 'Message', inputType: 'text' } ],
			[ newAction( 'fixture-ai', actionDefinitions[ 'fixture-ai' ] ) ],
			actionDefinitions,
			1
		);
		expect( choices.slice( 0, 5 ) ).toEqual( SUBMISSION_DETAIL_CHOICES );
		expect( choices.slice( 5 ) ).toEqual( [
			expect.objectContaining( {
				key: 'message',
				value: 'message',
				label: 'Message',
				source: 'field',
				placeholder: '%message%',
			} ),
			expect.objectContaining( {
				key: 'Sentiment',
				value: 'Sentiment',
				label: 'Sentiment',
				source: 'action',
				placeholder: '%Sentiment%',
			} ),
		] );
	} );

	it( 'uses stable key placeholders for every field label', () => {
		const choices = availableFieldsForAction(
			[
				{ key: 'first-email', label: 'Email' },
				{ key: 'second-email', label: 'email' },
				{ key: 'email', label: 'Primary' },
				{ key: 'message', label: 'Message' },
			],
			[],
			actionDefinitions,
			0
		);
		expect( choices.map( ( choice ) => choice.placeholder ) ).toEqual( [
			'%Page Title%',
			'%Page URL%',
			'%Source URL%',
			'%Submission Date%',
			'%Submission Time%',
			'%first-email%',
			'%second-email%',
			'%email%',
			'%message%',
		] );
	} );

	it( 'reserves submission detail tokens and exposes colliding fields by stable key', () => {
		const choices = availableFieldsForAction(
			[
				{ key: 'source-url', label: 'Source URL' },
				{ key: 'submission-date', label: 'Submission Date' },
				{ key: 'submission-time', label: 'Submission Time' },
				{ key: 'message', label: 'Message' },
			],
			[],
			actionDefinitions,
			0
		);
		expect( choices.map( ( choice ) => choice.placeholder ) ).toEqual( [
			'%Page Title%',
			'%Page URL%',
			'%Source URL%',
			'%Submission Date%',
			'%Submission Time%',
			'%source-url%',
			'%submission-date%',
			'%submission-time%',
			'%message%',
		] );
		expect( choices.slice( 5, 8 ).map( ( choice ) => choice.source ) ).toEqual(
			[ 'field', 'field', 'field' ]
		);
	} );

	it( 'scopes Password choices to approved action body controls with stable key tokens', () => {
		const fields = [
			{ key: 'message', label: 'Secret', inputType: 'text' },
			{
				key: 'primary-password',
				label: 'Secret',
				inputType: 'password',
			},
			{
				key: 'confirm-password',
				label: 'Secret',
				inputType: 'password',
			},
		];
		const safeChoices = availableFieldsForAction(
			fields,
			[],
			actionDefinitions,
			0
		);
		expect( safeChoices.map( ( choice ) => choice.key ) ).not.toContain(
			'primary-password'
		);

		const email = { type: 'email', settings: {} };
		const additionalContent = {
			key: 'additionalContent',
			sensitivePlaceholders: true,
		};
		expect( isSensitiveActionControl( email, additionalContent ) ).toBe(
			true
		);
		expect(
			sensitiveFieldsForActionControl( fields, email, additionalContent )
		).toEqual( [
			expect.objectContaining( {
				key: 'primary-password',
				label: 'Secret',
				placeholder: '%primary-password%',
				sensitive: true,
			} ),
			expect.objectContaining( {
				key: 'confirm-password',
				label: 'Secret',
				placeholder: '%confirm-password%',
				sensitive: true,
			} ),
		] );

		const webhook = { type: 'webhook', settings: { bodyMode: 'raw' } };
		const webhookBody = {
			key: 'body',
			sensitivePlaceholders: true,
			visibleWhen: { key: 'bodyMode', operator: '=', value: 'raw' },
		};
		expect( isSensitiveActionControl( webhook, webhookBody ) ).toBe( true );
		expect(
			sensitiveFieldsForActionControl( fields, webhook, webhookBody )
		).toHaveLength( 2 );
		expect(
			isSensitiveActionControl(
				{ type: 'webhook', settings: { bodyMode: 'json' } },
				webhookBody
			)
		).toBe( false );
		expect( isSensitiveActionControl( webhook, { key: 'body' } ) ).toBe(
			false
		);
		const nullCondition = {
			key: 'body',
			sensitivePlaceholders: true,
			visibleWhen: { key: 'mode', operator: '=', value: null },
		};
		expect(
			isSensitiveActionControl( { settings: {} }, nullCondition )
		).toBe( false );
		expect(
			isSensitiveActionControl(
				{ settings: { mode: null } },
				nullCondition
			)
		).toBe( true );
	} );

	it.each( [
		[ 'requirement', { type: 'email', settings: {} }, { key: 'requirement' } ],
		[ 'email recipient', { type: 'email', settings: {} }, { key: 'to' } ],
		[ 'email subject', { type: 'email', settings: {} }, { key: 'subject' } ],
		[ 'email sender', { type: 'email', settings: {} }, { key: 'fromName' } ],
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
			'automatic webhook JSON',
			{ type: 'webhook', settings: { bodyMode: 'json' } },
			{ key: 'body' },
		],
		[
			'unrelated raw body',
			{ type: 'fixture', settings: { mode: 'raw' } },
			{ key: 'body' },
		],
	] )( 'keeps Password unavailable for %s', ( label, action, control ) => {
		const fields = [
			{ key: 'password', label: 'Password', inputType: 'password' },
		];
		expect( isSensitiveActionControl( action, control ) ).toBe( false );
		expect(
			sensitiveFieldsForActionControl( fields, action, control )
		).toEqual( [] );
	} );
} );

describe( 'ActionsSection', () => {
	beforeEach( () => mockSpeak.mockClear() );

	it( 'renders and edits a requirement before provider controls for available and unavailable actions', () => {
		const onChange = jest.fn();
		const available = {
			...envelope(
				'11111111-1111-4111-8111-111111111111',
				'email'
			),
			requirement: '=true',
		};
		const unavailable = {
			id: '22222222-2222-4222-8222-222222222222',
			type: 'provider-gone',
			requirement: '=false',
			settings: { keep: true },
		};
		const { container, unmount } = render(
			React.createElement( StatefulActions, {
				initial: [ available, unavailable ],
				onChange,
				actionTypes: actionDefinitions,
				fields: [ { key: 'consent', label: 'Consent' } ],
			} )
		);
		const cards = container.querySelectorAll( '.pwforms-actions__card' );
		expect( cards[ 0 ].querySelector( 'input[aria-label="Requirement"]' ).value )
			.toBe( '=true' );
		expect( cards[ 1 ].querySelector( 'input[aria-label="Requirement"]' ).value )
			.toBe( '=false' );
		expect(
			cards[ 0 ]
				.querySelector( '.pwforms-actions__requirement' )
				.compareDocumentPosition(
					cards[ 0 ].querySelector( '.pwforms-actions__body' )
				)
		).toBe( Node.DOCUMENT_POSITION_FOLLOWING );
		expect(
			cards[ 1 ]
				.querySelector( '.pwforms-actions__requirement' )
				.compareDocumentPosition(
					cards[ 1 ].querySelector( '.pwforms-actions__unavailable' )
				)
		).toBe( Node.DOCUMENT_POSITION_FOLLOWING );

		act( () =>
			changeInput(
				cards[ 0 ].querySelector( 'input[aria-label="Requirement"]' ),
				'=%Consent% == "yes"'
			)
		);
		expect( onChange.mock.calls.at( -1 )[ 0 ][ 0 ] ).toEqual(
			expect.objectContaining( {
				requirement: '=%Consent% == "yes"',
				settings: expect.not.objectContaining( {
					requirement: expect.anything(),
				} ),
			} )
		);
		unmount();
	} );

	it( 'omits used singleton types and rechecks a stale add-menu callback', () => {
		const onChange = jest.fn();
		const existing = envelope(
			'11111111-1111-4111-8111-111111111111',
			'register_user'
		);
		const { container, unmount } = render(
			React.createElement( ActionsSection, {
				value: [ existing ],
				onChange,
				actionTypes: actionDefinitions,
			} )
		);
		expect(
			container.querySelector( '[data-dropdown-action="Register User"]' )
		).toBeNull();
		unmount();
	} );

	it( 'rejects an old add callback after a singleton arrives in a concurrent rerender', () => {
		const onChange = jest.fn();
		const props = { onChange, actionTypes: actionDefinitions };
		const view = render(
			React.createElement( ActionsSection, { ...props, value: [] } )
		);
		const staleAdd = latestDropdownControls.find(
			( control ) => control.title === 'Register User'
		).onClick;
		const existing = envelope(
			'11111111-1111-4111-8111-111111111111',
			'register_user'
		);
		view.rerender(
			React.createElement( ActionsSection, {
				...props,
				value: [ existing ],
			} )
		);

		act( () => staleAdd() );
		expect( onChange ).not.toHaveBeenCalled();
		view.unmount();
	} );

	it( 'offers submitted fields and earlier outputs but no submission details in requirement pickers', () => {
		const first = envelope(
			'11111111-1111-4111-8111-111111111111',
			'fixture-ai',
			{ outputField: 'Sentiment' }
		);
		const second = envelope(
			'22222222-2222-4222-8222-222222222222',
			'email'
		);
		const { container, unmount } = render(
			React.createElement( ActionsSection, {
				value: [ first, second ],
				onChange: jest.fn(),
				actionTypes: actionDefinitions,
				fields: [ { key: 'message', label: 'Message' } ],
			} )
		);
		const secondCard = container.querySelectorAll(
			'.pwforms-actions__card'
		)[ 1 ];
		const requirement = secondCard.querySelector(
			'.pwforms-actions__requirement'
		);
		expect(
			requirement.querySelector(
				'[data-dropdown-action="Message — message"]'
			)
		).not.toBeNull();
		expect(
			requirement.querySelector(
				'[data-dropdown-action="Sentiment — from Fixture AI"]'
			)
		).not.toBeNull();
		expect(
			requirement.querySelector(
				'[data-dropdown-action="Source URL (submission detail)"]'
			)
		).toBeNull();
		const recipientControl = secondCard
			.querySelector( 'input[aria-label="Recipient"]' )
			.closest( '.pwforms-actions__placeholder-control' );
		expect(
			recipientControl.querySelector(
				'[data-dropdown-action="Source URL (submission detail)"]'
			)
		).not.toBeNull();
		unmount();
	} );

	it( 'marks approved sensitive bodies, inserts stable Password keys, and keeps other controls clean', () => {
		const sensitiveDefinitions = {
			...actionDefinitions,
			email: {
				...actionDefinitions.email,
				defaults: {
					...actionDefinitions.email.defaults,
					additionalContent: '',
				},
				controls: [
					...actionDefinitions.email.controls,
					{
						key: 'additionalContent',
						type: 'textarea',
						label: 'Additional content',
						placeholders: true,
						sensitivePlaceholders: true,
					},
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
					{
						key: 'url',
						type: 'text',
						label: 'URL',
						placeholders: true,
					},
					{
						key: 'headers',
						type: 'key_value',
						label: 'Headers',
						valuePlaceholders: true,
					},
					{
						key: 'body',
						type: 'textarea',
						label: 'Raw body',
						placeholders: true,
						sensitivePlaceholders: true,
						visibleWhen: {
							key: 'bodyMode',
							operator: '=',
							value: 'raw',
						},
					},
				],
				outputs: {},
			},
		};
		const email = envelope(
			'11111111-1111-4111-8111-111111111111',
			'email',
			{ additionalContent: '' }
		);
		const webhook = {
			id: '22222222-2222-4222-8222-222222222222',
			type: 'webhook',
			requirement: '',
			settings: { ...sensitiveDefinitions.webhook.defaults },
		};
		const onChange = jest.fn();
		const { container, unmount } = render(
			React.createElement( StatefulActions, {
				initial: [ email, webhook ],
				onChange,
				actionTypes: sensitiveDefinitions,
				fields: [
					{
						key: 'primary-password',
						label: 'Secret',
						inputType: 'password',
					},
					{
						key: 'confirm-password',
						label: 'Secret',
						inputType: 'password',
					},
				],
			} )
		);
		const cards = container.querySelectorAll( '.pwforms-actions__card' );
		const emailBody = cards[ 0 ]
			.querySelector( 'textarea[aria-label="Additional content"]' )
			.closest( '.pwforms-actions__sensitive-control' );
		const webhookBody = cards[ 1 ]
			.querySelector( 'textarea[aria-label="Raw body"]' )
			.closest( '.pwforms-actions__sensitive-control' );
		[ emailBody, webhookBody ].forEach( ( control ) => {
			expect( control ).not.toBeNull();
			expect(
				control.querySelector( '.pwforms-actions__sensitive-badge' )
					.textContent
			).toBe( 'Sensitive' );
			expect( control.textContent ).toContain(
				'Inserted Password values are sent to this action. Use only a destination you trust.'
			);
			expect(
				control.querySelector(
					'[data-dropdown-action="Secret — confirm-password"]'
				)
			).not.toBeNull();
		} );

		const forbidden = [
			cards[ 0 ].querySelector( '.pwforms-actions__requirement' ),
			cards[ 0 ]
				.querySelector( 'input[aria-label="Recipient"]' )
				.closest( '.pwforms-actions__placeholder-control' ),
			cards[ 0 ]
				.querySelector( 'input[aria-label="Subject"]' )
				.closest( '.pwforms-actions__placeholder-control' ),
			cards[ 0 ]
				.querySelector( 'input[aria-label="From name"]' )
				.closest( '.pwforms-actions__placeholder-control' ),
			cards[ 1 ]
				.querySelector( 'input[aria-label="URL"]' )
				.closest( '.pwforms-actions__placeholder-control' ),
			cards[ 1 ].querySelector( '.pwforms-actions__key-value' ),
		];
		forbidden.forEach( ( control ) => {
			expect(
				control.querySelector(
					'[data-dropdown-action="Secret — confirm-password"]'
				)
			).toBeNull();
		} );

		act( () =>
			emailBody
				.querySelector(
					'[data-dropdown-action="Secret — confirm-password"]'
				)
				.click()
		);
		expect(
			onChange.mock.calls.at( -1 )[ 0 ][ 0 ].settings.additionalContent
		).toBe( '%confirm-password%' );
		act( () =>
			webhookBody
				.querySelector(
					'[data-dropdown-action="Secret — primary-password"]'
				)
				.click()
		);
		expect( onChange.mock.calls.at( -1 )[ 0 ][ 1 ].settings.body ).toBe(
			'%primary-password%'
		);
		unmount();
	} );

	it( 'contextually names every native in-field insertion button for its target', () => {
		const { container, unmount } = render(
			React.createElement( ActionsSection, {
				value: [
					envelope( '11111111-1111-4111-8111-111111111111', 'email' ),
					envelope(
						'22222222-2222-4222-8222-222222222222',
						'fixture-ai'
					),
					envelope(
						'33333333-3333-4333-8333-333333333333',
						'fixture',
						{ headers: [ { key: 'X-Test', value: '' } ] }
					),
				],
				onChange: jest.fn(),
				actionTypes: actionDefinitions,
				fields: [ { key: 'message', label: 'Message' } ],
			} )
		);
		const controls = container.querySelectorAll(
			'.pwforms-actions__placeholder-control'
		);
		expect( controls ).toHaveLength( 8 );
		controls.forEach( ( control ) => {
			const editable = control.querySelector( 'input, textarea' );
			const targetLabel = editable?.getAttribute( 'aria-label' );
			const button = control.querySelector( 'button' );
			expect( editable ).not.toBeNull();
			expect(
				editable.closest( '.pwforms-actions__placeholder-input' )
			).not.toBeNull();
			expect( button ).not.toBeNull();
			expect( button.getAttribute( 'aria-label' ) ).toBe(
				`Insert field into ${ targetLabel }`
			);
			expect( button.getAttribute( 'data-icon' ) ).toBe( 'shortcode' );
			expect( button.getAttribute( 'data-show-tooltip' ) ).toBe( '1' );
		} );
		unmount();
	} );

	it( 'keeps details in provider pickers but disables an empty requirement picker', () => {
		const { container, unmount } = render(
			React.createElement( ActionsSection, {
				value: [
					envelope( '11111111-1111-4111-8111-111111111111', 'email' ),
				],
				onChange: jest.fn(),
				actionTypes: actionDefinitions,
				fields: [],
			} )
		);
		const requirementButton = container.querySelector(
			'.pwforms-actions__requirement button[aria-label="Insert field into Requirement"]'
		);
		const providerButtons = Array.from(
			container.querySelectorAll(
				'.pwforms-actions__body button[aria-label^="Insert field into "]'
			)
		);
		expect( requirementButton.disabled ).toBe( true );
		expect( providerButtons.every( ( button ) => ! button.disabled ) ).toBe(
			true
		);
		unmount();
	} );

	it( 'enables the From name picker without enabling formula source rules', () => {
		const onChange = jest.fn();
		const { container, unmount } = render(
			React.createElement( ActionsSection, {
				value: [
					envelope( '11111111-1111-4111-8111-111111111111', 'email' ),
				],
				onChange,
				actionTypes: actionDefinitions,
				fields: [],
			} )
		);
		const fromName = container.querySelector(
			'input[aria-label="From name"]'
		);
		const wrapper = fromName.closest(
			'.pwforms-actions__placeholder-control'
		);
		expect(
			wrapper.querySelector(
				'button[aria-label="Insert field into From name"]'
			)
				.disabled
		).toBe( false );
		expect( wrapper.textContent ).not.toContain( 'formula segments' );
		act( () => changeInput( fromName, 'Name\u0000' ) );
		expect( onChange.mock.calls.at( -1 )[ 0 ][ 0 ].settings.fromName ).toBe(
			'Name\u0000'
		);
		unmount();
	} );

	it( 'shows formula help and refuses unsafe formula source before writing settings', () => {
		const onChange = jest.fn();
		const { container, unmount } = render(
			React.createElement( ActionsSection, {
				value: [ envelope( '11111111-1111-4111-8111-111111111111', 'email' ) ],
				onChange,
				actionTypes: actionDefinitions,
				fields: [ { key: 'message', label: 'Message' } ],
			} )
		);
		const recipient = container.querySelector( 'input[aria-label="Recipient"]' );
		expect( recipient.closest( '[data-marker="TextControl"]' ).textContent ).toContain(
			'formula segments'
		);
		act( () => changeInput( recipient, '(=%Message%)\u0000' ) );
		expect( onChange ).not.toHaveBeenCalled();
		unmount();
	} );

	it( 'measures formula source limits in Unicode code points', () => {
		const onChange = jest.fn();
		const { container, unmount } = render(
			React.createElement( ActionsSection, {
				value: [ envelope( '11111111-1111-4111-8111-111111111111', 'email' ) ],
				onChange,
				actionTypes: actionDefinitions,
				fields: [],
			} )
		);
		const recipient = container.querySelector( 'input[aria-label="Recipient"]' );
		act( () => changeInput( recipient, '😀'.repeat( 20000 ) ) );
		expect( onChange ).toHaveBeenCalledTimes( 1 );
		act( () => changeInput( recipient, '😀'.repeat( 20001 ) ) );
		expect( onChange ).toHaveBeenCalledTimes( 1 );
		unmount();
	} );

	const operationButton = ( container, label ) =>
		container.querySelector( `button[aria-label="${ label }"]` );
	const expectOperationState = ( container, labels, expected ) => {
		Object.entries( labels ).forEach( ( [ operation, label ] ) => {
			const button = operationButton( container, label );
			expect( button ).not.toBeNull();
			expect( button.disabled ).toBe( expected[ operation ] );
		} );
	};

	it.each( [
		[ 'available', 'email', 'Email' ],
		[ 'unavailable', 'provider-gone', 'provider-gone' ],
	] )(
		'disables every invalid operation for a singleton %s card without side effects',
		( ignored, type, label ) => {
			const onChange = jest.fn();
			const { container, unmount } = render(
				React.createElement( ActionsSection, {
					value: [
						envelope(
							'11111111-1111-4111-8111-111111111111',
							type
						),
					],
					onChange,
					actionTypes: actionDefinitions,
				} )
			);
			const labels = {
				up: `Move ${ label } action 1 of 1 up`,
				down: `Move ${ label } action 1 of 1 down`,
				remove: `Remove ${ label } action 1 of 1`,
			};

			expectOperationState( container, labels, {
				up: true,
				down: true,
				remove: true,
			} );
			act( () => {
				Object.values( labels ).forEach( ( operationLabel ) =>
					operationButton( container, operationLabel ).click()
				);
			} );
			expect( onChange ).not.toHaveBeenCalled();
			expect( mockSpeak ).not.toHaveBeenCalled();
			unmount();
		}
	);

	it( 'enforces first, middle unavailable, and last operation boundaries', () => {
		const { container, unmount } = render(
			React.createElement( ActionsSection, {
				value: [
					envelope(
						'11111111-1111-4111-8111-111111111111',
						'email'
					),
					envelope(
						'22222222-2222-4222-8222-222222222222',
						'provider-gone'
					),
					envelope(
						'33333333-3333-4333-8333-333333333333',
						'fixture-ai'
					),
				],
				onChange: jest.fn(),
				actionTypes: actionDefinitions,
			} )
		);

		expectOperationState(
			container,
			{
				up: 'Move Email action 1 of 3 up',
				down: 'Move Email action 1 of 3 down',
				remove: 'Remove Email action 1 of 3',
			},
			{ up: true, down: false, remove: false }
		);
		expectOperationState(
			container,
			{
				up: 'Move provider-gone action 2 of 3 up',
				down: 'Move provider-gone action 2 of 3 down',
				remove: 'Remove provider-gone action 2 of 3',
			},
			{ up: false, down: false, remove: false }
		);
		expectOperationState(
			container,
			{
				up: 'Move Fixture AI action 3 of 3 up',
				down: 'Move Fixture AI action 3 of 3 down',
				remove: 'Remove Fixture AI action 3 of 3',
			},
			{ up: false, down: true, remove: false }
		);
		unmount();
	} );

	it( 'renders fixed-type cards and every generic control kind', () => {
		const { container, unmount } = render(
			React.createElement( ActionsSection, {
				value: [
					envelope(
						'11111111-1111-4111-8111-111111111111',
						'fixture',
						{ mode: 'raw' }
					),
				],
				onChange: jest.fn(),
				actionTypes: actionDefinitions,
			} )
		);
		expect( container.textContent ).toContain( 'Fixture' );
		const number = findByLabel( container, 'TextControl', 'Count' );
		expect( number.querySelector( 'input' ).type ).toBe( 'number' );
		expect(
			findByLabel( container, 'ToggleControl', 'Enabled' )
		).toBeTruthy();
		expect(
			findByLabel( container, 'SelectControl', 'Mode' )
		).toBeTruthy();
		expect(
			findByLabel( container, 'TextareaControl', 'Body' )
		).toBeTruthy();
		expect(
			container.querySelector( '.pwforms-actions__key-value' )
		).toBeTruthy();
		expect( container.querySelector( '[data-tgc-value]' ) ).toBeNull();
		unmount();
	} );

	it( 'honours visibleWhen and field input-type filters', () => {
		const { container, unmount } = render(
			React.createElement( ActionsSection, {
				value: [
					envelope(
						'11111111-1111-4111-8111-111111111111',
						'fixture'
					),
					envelope( '22222222-2222-4222-8222-222222222222', 'email' ),
				],
				onChange: jest.fn(),
				actionTypes: actionDefinitions,
				fields: [
					{ key: 'email', label: 'Email', inputType: 'email' },
					{ key: 'name', label: 'Name', inputType: 'text' },
				],
			} )
		);
		expect(
			findByLabel( container, 'TextareaControl', 'Body' )
		).toBeFalsy();
		expect(
			JSON.parse(
				findByLabel(
					container,
					'SelectControl',
					'Reply-to field'
				).getAttribute( 'data-options' )
			)
		).toEqual( [ '', 'email' ] );
		unmount();
	} );

	it( 'stores finite numbers and immediately satisfies numeric visibleWhen', () => {
		const onChange = jest.fn();
		const { container, unmount } = render(
			React.createElement( StatefulActions, {
				initial: [
					envelope(
						'11111111-1111-4111-8111-111111111111',
						'fixture'
					),
				],
				onChange,
				actionTypes: actionDefinitions,
			} )
		);
		expect(
			findByLabel( container, 'TextControl', 'Numeric note' )
		).toBeFalsy();
		act( () =>
			changeInput(
				findByLabel( container, 'TextControl', 'Count' ).querySelector(
					'input'
				),
				'2'
			)
		);
		expect( onChange.mock.calls.at( -1 )[ 0 ][ 0 ].settings.count ).toBe(
			2
		);
		expect(
			findByLabel( container, 'TextControl', 'Numeric note' )
		).toBeTruthy();
		unmount();
	} );

	it( 'each generic control writes only its own setting', () => {
		const onChange = jest.fn();
		const initial = envelope(
			'11111111-1111-4111-8111-111111111111',
			'fixture',
			{ mode: 'basic' }
		);
		const { container, unmount } = render(
			React.createElement( StatefulActions, {
				initial: [ initial ],
				onChange,
				actionTypes: actionDefinitions,
			} )
		);

		act( () =>
			container
				.querySelector( 'button[data-marker="ToggleControl"]' )
				.click()
		);
		expect( onChange.mock.calls.at( -1 )[ 0 ][ 0 ].settings ).toEqual( {
			...initial.settings,
			enabled: true,
		} );

		act( () =>
			container
				.querySelector( 'button[data-select-change="Mode"]' )
				.click()
		);
		expect( onChange.mock.calls.at( -1 )[ 0 ][ 0 ].settings ).toEqual( {
			...initial.settings,
			enabled: true,
			mode: 'raw',
		} );
		expect(
			findByLabel( container, 'TextareaControl', 'Body' )
		).toBeTruthy();

		act( () =>
			changeInput(
				findByLabel(
					container,
					'TextareaControl',
					'Body'
				).querySelector( 'textarea' ),
				'raw body'
			)
		);
		expect( onChange.mock.calls.at( -1 )[ 0 ][ 0 ].settings ).toEqual( {
			...initial.settings,
			enabled: true,
			mode: 'raw',
			body: 'raw body',
		} );
		unmount();
	} );

	it( 'text, textarea, field, and output-name controls patch only their setting', () => {
		const onChange = jest.fn();
		const email = envelope(
			'11111111-1111-4111-8111-111111111111',
			'email'
		);
		const ai = envelope(
			'22222222-2222-4222-8222-222222222222',
			'fixture-ai'
		);
		const { container, unmount } = render(
			React.createElement( StatefulActions, {
				initial: [ email, ai ],
				onChange,
				actionTypes: actionDefinitions,
				fields: [
					{ key: 'email', label: 'Email', inputType: 'email' },
				],
			} )
		);

		act( () =>
			changeInput(
				container.querySelector( 'input[aria-label="Recipient"]' ),
				'owner@example.org'
			)
		);
		expect( onChange.mock.calls.at( -1 )[ 0 ][ 0 ].settings ).toEqual( {
			...email.settings,
			to: 'owner@example.org',
		} );

		act( () =>
			container
				.querySelector( 'button[data-select-change="Reply-to field"]' )
				.click()
		);
		expect( onChange.mock.calls.at( -1 )[ 0 ][ 0 ].settings ).toEqual( {
			...email.settings,
			to: 'owner@example.org',
			replyToField: 'email',
		} );

		act( () =>
			changeInput(
				container.querySelector( 'textarea[aria-label="Prompt"]' ),
				'Classify %Email%'
			)
		);
		expect( onChange.mock.calls.at( -1 )[ 0 ][ 1 ].settings ).toEqual( {
			...ai.settings,
			prompt: 'Classify %Email%',
		} );

		act( () =>
			changeInput(
				container.querySelector( 'input[aria-label="Output field"]' ),
				'Mood'
			)
		);
		expect( onChange.mock.calls.at( -1 )[ 0 ][ 1 ].settings ).toEqual( {
			...ai.settings,
			prompt: 'Classify %Email%',
			outputField: 'Mood',
		} );
		unmount();
	} );

	it( 'adds selected registry types, announces, and disables add at twenty', () => {
		const onChange = jest.fn();
		const first = envelope(
			'11111111-1111-4111-8111-111111111111',
			'email'
		);
		const view = render(
			React.createElement( ActionsSection, {
				value: [ first ],
				onChange,
				actionTypes: actionDefinitions,
			} )
		);
		const toolbar = view.container.querySelector(
			'.pwforms-actions__toolbar'
		);
		const actionList = view.container.querySelector(
			'.pwforms-actions__list'
		);
		expect( toolbar ).not.toBeNull();
		expect( actionList ).not.toBeNull();
		expect(
			view.container.querySelectorAll(
				'button[aria-label="Add action"]'
			)
		).toHaveLength( 1 );
		expect( toolbar.nextElementSibling ).toBe( actionList );
		expect(
			actionList.firstElementChild.classList.contains(
				'pwforms-actions__card'
			)
		).toBe( true );
		act( () =>
			view.container
				.querySelector( '[data-dropdown-action="Fixture AI"]' )
				.click()
		);
		expect( onChange ).toHaveBeenCalledWith( [
			first,
			expect.objectContaining( {
				type: 'fixture-ai',
				id: expect.stringMatching( UUID_PATTERN ),
			} ),
		] );
		expect( mockSpeak ).toHaveBeenCalledWith(
			'Fixture AI action added.',
			'assertive'
		);
		view.unmount();

		const full = Array.from( { length: 20 }, ( ignored, index ) =>
			envelope(
				`${ String( index ).padStart(
					8,
					'0'
				) }-1111-4111-8111-111111111111`,
				'email'
			)
		);
		const capped = render(
			React.createElement( ActionsSection, {
				value: full,
				onChange: jest.fn(),
				actionTypes: actionDefinitions,
			} )
		);
		expect(
			capped.container.querySelector( 'button[aria-label="Add action"]' )
				.disabled
		).toBe( true );
		capped.unmount();
	} );

	it( 'updates key/value rows without mutating source settings', () => {
		const action = envelope(
			'11111111-1111-4111-8111-111111111111',
			'fixture',
			{
				headers: [ { key: 'X-One', value: '1' } ],
			}
		);
		const onChange = jest.fn();
		const { container, unmount } = render(
			React.createElement( ActionsSection, {
				value: [ action ],
				onChange,
				actionTypes: actionDefinitions,
			} )
		);
		act( () =>
			container
				.querySelector( 'button[aria-label="Add Headers row"]' )
				.click()
		);
		expect( onChange ).toHaveBeenCalledWith( [
			expect.objectContaining( {
				settings: expect.objectContaining( {
					headers: [
						{ key: 'X-One', value: '1' },
						{ key: '', value: '' },
					],
				} ),
			} ),
		] );
		expect( action.settings.headers ).toEqual( [
			{ key: 'X-One', value: '1' },
		] );
		unmount();
	} );

	it( 'edits key/value rows and restores logical focus after move and removal', async () => {
		const onChange = jest.fn();
		const { container, unmount } = render(
			React.createElement( StatefulActions, {
				initial: [
					envelope(
						'11111111-1111-4111-8111-111111111111',
						'fixture',
						{
							headers: [
								{ key: 'First', value: 'one' },
								{ key: 'Second', value: 'two' },
							],
						}
					),
				],
				onChange,
				actionTypes: actionDefinitions,
			} )
		);
		act( () =>
			changeInput(
				container.querySelector( 'input[aria-label="Headers key 1"]' ),
				'Edited'
			)
		);
		expect(
			onChange.mock.calls.at( -1 )[ 0 ][ 0 ].settings.headers[ 0 ].key
		).toBe( 'Edited' );
		act( () =>
			changeInput(
				container.querySelector(
					'input[aria-label="Headers value 1"]'
				),
				'changed'
			)
		);
		expect(
			onChange.mock.calls.at( -1 )[ 0 ][ 0 ].settings.headers[ 0 ].value
		).toBe( 'changed' );

		act( () =>
			container
				.querySelector( 'button[aria-label="Move Headers row 2 up"]' )
				.click()
		);
		await act(
			() => new Promise( ( resolve ) => window.setTimeout( resolve, 0 ) )
		);
		expect( document.activeElement.getAttribute( 'aria-label' ) ).toBe(
			'Headers key 1'
		);

		act( () =>
			container
				.querySelector( 'button[aria-label="Remove Headers row 1"]' )
				.click()
		);
		await act(
			() => new Promise( ( resolve ) => window.setTimeout( resolve, 0 ) )
		);
		expect( document.activeElement.getAttribute( 'aria-label' ) ).toBe(
			'Headers key 1'
		);

		act( () =>
			container
				.querySelector( 'button[aria-label="Remove Headers row 1"]' )
				.click()
		);
		await act(
			() => new Promise( ( resolve ) => window.setTimeout( resolve, 0 ) )
		);
		expect( document.activeElement.getAttribute( 'aria-label' ) ).toBe(
			'Add Headers row'
		);
		unmount();
	} );

	it( 'inserts an earlier output at the focused text selection and restores focus', async () => {
		const first = envelope(
			'11111111-1111-4111-8111-111111111111',
			'fixture-ai',
			{ outputField: 'Sentiment' }
		);
		const second = envelope(
			'22222222-2222-4222-8222-222222222222',
			'fixture-ai',
			{ prompt: 'Hello world' }
		);
		const onChange = jest.fn();
		const { container, unmount } = render(
			React.createElement( ActionsSection, {
				value: [ first, second ],
				onChange,
				actionTypes: actionDefinitions,
				fields: [ { key: 'message', label: 'Message' } ],
			} )
		);
		const target = container.querySelectorAll(
			'textarea[aria-label="Prompt"]'
		)[ 1 ];
		act( () => {
			target.focus();
			target.setSelectionRange( 6, 11 );
		} );
		act( () =>
			target
				.closest( '.pwforms-actions__placeholder-control' )
				.querySelector(
					'[data-dropdown-action="Sentiment — from Fixture AI"]'
				)
				.click()
		);
		expect( onChange ).toHaveBeenCalledWith( [
			first,
			expect.objectContaining( {
				settings: expect.objectContaining( {
					prompt: 'Hello %Sentiment%',
				} ),
			} ),
		] );
		await act(
			() => new Promise( ( resolve ) => window.setTimeout( resolve, 0 ) )
		);
		expect( document.activeElement ).toBe( target );
		unmount();
	} );

	it( 'disambiguates duplicate field labels and inserts the selected key token', () => {
		const action = envelope(
			'11111111-1111-4111-8111-111111111111',
			'fixture-ai',
			{ prompt: '' }
		);
		const onChange = jest.fn();
		const { container, unmount } = render(
			React.createElement( ActionsSection, {
				value: [ action ],
				onChange,
				actionTypes: actionDefinitions,
				fields: [
					{ key: 'billing-email', label: 'Email' },
					{ key: 'contact-email', label: 'Email' },
				],
			} )
		);
		expect(
			container.querySelector(
				'[data-dropdown-action="Email — billing-email"]'
			)
		).not.toBeNull();
		act( () =>
			container
				.querySelector( 'textarea[aria-label="Prompt"]' )
				.closest( '.pwforms-actions__placeholder-control' )
				.querySelector(
					'[data-dropdown-action="Email — contact-email"]'
				)
				.click()
		);
		expect( onChange.mock.calls.at( -1 )[ 0 ][ 0 ].settings.prompt ).toBe(
			'%contact-email%'
		);
		unmount();
	} );

	it( 'preserves unavailable settings in read-only cards that can move and remove', () => {
		const missing = {
			id: '11111111-1111-4111-8111-111111111111',
			type: 'provider-gone',
			settings: { secret: 'preserved' },
		};
		const email = envelope(
			'22222222-2222-4222-8222-222222222222',
			'email'
		);
		const onChange = jest.fn();
		const { container, unmount } = render(
			React.createElement( ActionsSection, {
				value: [ missing, email ],
				onChange,
				actionTypes: actionDefinitions,
			} )
		);
		expect( container.textContent ).toContain( 'Action type unavailable' );
		expect( container.textContent ).toContain( '"secret": "preserved"' );
		act( () =>
			container
				.querySelector(
					'button[aria-label="Move provider-gone action 1 of 2 down"]'
				)
				.click()
		);
		expect( onChange ).toHaveBeenCalledWith( [ email, missing ] );
		expect( mockSpeak ).toHaveBeenCalledWith(
			'provider-gone action moved to position 2 of 2.',
			'assertive'
		);
		unmount();
	} );

	it( 'removes unavailable cards and restores focus to the remaining action', async () => {
		const onChange = jest.fn();
		const email = envelope(
			'22222222-2222-4222-8222-222222222222',
			'email'
		);
		const { container, unmount } = render(
			React.createElement( StatefulActions, {
				initial: [
					{
						id: '11111111-1111-4111-8111-111111111111',
						type: 'provider-gone',
						settings: { keep: true },
					},
					email,
				],
				onChange,
				actionTypes: actionDefinitions,
			} )
		);
		act( () =>
			container
				.querySelector(
					'button[aria-label="Remove provider-gone action 1 of 2"]'
				)
				.click()
		);
		await act(
			() => new Promise( ( resolve ) => window.setTimeout( resolve, 0 ) )
		);
		expect( onChange ).toHaveBeenLastCalledWith( [ email ] );
		expect( document.activeElement.getAttribute( 'aria-label' ) ).toBe(
			'Email action 1 of 1'
		);
		unmount();
	} );

	it( 'reordering recalculates earlier-output helpers without rewriting templates', () => {
		const onChange = jest.fn();
		const first = envelope(
			'11111111-1111-4111-8111-111111111111',
			'fixture-ai',
			{ outputField: 'Sentiment' }
		);
		const second = envelope(
			'22222222-2222-4222-8222-222222222222',
			'fixture-ai',
			{ prompt: 'Keep %Sentiment%', outputField: 'Future' }
		);
		const { container, unmount } = render(
			React.createElement( StatefulActions, {
				initial: [ first, second ],
				onChange,
				actionTypes: actionDefinitions,
			} )
		);
		expect(
			container.querySelector(
				'[data-dropdown-action="Sentiment — from Fixture AI"]'
			)
		).not.toBeNull();
		act( () =>
			container
				.querySelector(
					'button[aria-label="Move Fixture AI action 2 of 2 up"]'
				)
				.click()
		);
		expect(
			container.querySelector(
				'[data-dropdown-action="Sentiment — from Fixture AI"]'
			)
		).toBeNull();
		expect(
			container.querySelector(
				'[data-dropdown-action="Future — from Fixture AI"]'
			)
		).not.toBeNull();
		expect( onChange.mock.calls.at( -1 )[ 0 ][ 0 ].settings.prompt ).toBe(
			'Keep %Sentiment%'
		);
		unmount();
	} );

	it( 'adds with a unique ID and restores card focus through add, move, and remove', async () => {
		const stableId = '11111111-1111-4111-8111-111111111111';
		const randomUuid = jest
			.spyOn( globalThis.crypto, 'randomUUID' )
			.mockReturnValue( stableId );
		const onChange = jest.fn();
		const { container, unmount } = render(
			React.createElement( StatefulActions, {
				initial: [ envelope( stableId, 'email' ) ],
				onChange,
				actionTypes: actionDefinitions,
			} )
		);
		try {
			act( () =>
				container
					.querySelector( '[data-dropdown-action="Fixture AI"]' )
					.click()
			);
			await act(
				() =>
					new Promise( ( resolve ) =>
						window.setTimeout( resolve, 0 )
					)
			);
			expect( onChange.mock.calls.at( -1 )[ 0 ][ 1 ].id ).toBe(
				'00000000-0000-4000-8000-000000000002'
			);
			expect( document.activeElement.getAttribute( 'aria-label' ) ).toBe(
				'Fixture AI action 2 of 2'
			);

			act( () =>
				container
					.querySelector(
						'button[aria-label="Move Fixture AI action 2 of 2 up"]'
					)
					.click()
			);
			await act(
				() =>
					new Promise( ( resolve ) =>
						window.setTimeout( resolve, 0 )
					)
			);
			expect( document.activeElement.getAttribute( 'aria-label' ) ).toBe(
				'Fixture AI action 1 of 2'
			);

			act( () =>
				container
					.querySelector(
						'button[aria-label="Remove Fixture AI action 1 of 2"]'
					)
					.click()
			);
			await act(
				() =>
					new Promise( ( resolve ) =>
						window.setTimeout( resolve, 0 )
					)
			);
			expect( document.activeElement.getAttribute( 'aria-label' ) ).toBe(
				'Email action 1 of 1'
			);
		} finally {
			randomUuid.mockRestore();
			unmount();
		}
	} );

	it( 'keeps an unconfigured settings-aware action editable and links its settings', () => {
		const mailerlite = {
			type: 'mailerlite',
			label: 'MailerLite Subscribe',
			description: 'Adds a subscriber.',
			defaults: {
				emailField: '',
				groupId: '',
				fieldMappings: [ { key: 'name', value: '' } ],
			},
			controls: [
				{
					key: 'emailField',
					type: 'field',
					label: 'Email field',
					inputTypes: [ 'email' ],
				},
				{
					key: 'groupId',
					type: 'select',
					label: 'Group',
					options: [
						{ value: '', label: 'No group' },
						{ value: 'group-1', label: 'Readers' },
					],
				},
				{
					key: 'fieldMappings',
					type: 'key_value',
					label: 'Subscriber fields',
					keyOptions: [ { value: 'name', label: 'First name' } ],
					valuePlaceholders: true,
					formulas: true,
				},
			],
			outputs: {},
			globalSettings: {
				configured: false,
				url: '/wp-admin/edit.php?page=pwforms-settings#pwforms-action-settings-mailerlite',
			},
		};
		const { container, unmount } = render(
			React.createElement( ActionsSection, {
				value: [
					envelope( 'mailer-id', 'mailerlite', {
						fieldMappings: [ { key: 'name', value: '' } ],
					} ),
				],
				onChange: jest.fn(),
				actionTypes: { mailerlite },
				fields: [
					{ value: 'email', label: 'Email', inputType: 'email' },
				],
			} )
		);

		expect( container.textContent ).toContain(
			'This action needs additional plugin settings before it can run.'
		);
		expect(
			container.querySelector( '.pwforms-actions__settings-warning a' )
				.getAttribute( 'href' )
		).toContain( '#pwforms-action-settings-mailerlite' );
		expect(
			container.querySelector( '[data-label="Email field"]' )
		).not.toBeNull();
		expect(
			container.querySelector(
				'button[aria-label="Insert field into Subscriber fields value 1"]'
			)
		).not.toBeNull();
		unmount();
	} );

	it( 'renders disabled select choices and rejects a forged disabled selection while preserving it when already saved', () => {
		const definition = {
			type: 'register_user',
			label: 'Register User',
			defaults: { role: 'subscriber' },
			controls: [
				{
					key: 'role',
					type: 'select',
					label: 'Role',
					options: [
						{ value: 'subscriber', label: 'Subscriber' },
						{
							value: 'administrator',
							label: 'Administrator',
							disabled: true,
						},
					],
				},
			],
			outputs: {},
		};
		const onChange = jest.fn();
		const { container, unmount } = render(
			React.createElement( ActionsSection, {
				value: [
					envelope( 'role-id', 'register_user', {
						role: 'subscriber',
					} ),
				],
				onChange,
				actionTypes: { register_user: definition },
			} )
		);
		const role = container.querySelector( '[data-label="Role"]' );
		expect( JSON.parse( role.dataset.disabledOptions ) ).toEqual( [
			'administrator',
		] );
		act( () =>
			container.querySelector( '[data-select-change="Role"]' ).click()
		);
		expect( onChange ).not.toHaveBeenCalled();
		unmount();

		const selected = render(
			React.createElement( ActionsSection, {
				value: [
					envelope( 'role-id', 'register_user', {
						role: 'administrator',
					} ),
				],
				onChange: jest.fn(),
				actionTypes: { register_user: definition },
			} )
		);
		expect(
			selected.container.querySelector( '[data-label="Role"]' ).dataset
				.value
		).toBe( 'administrator' );
		selected.unmount();
	} );

	it( 'offers Password fields only to an explicitly Password-typed field mapping', () => {
		const definition = {
			type: 'register_user',
			label: 'Register User',
			defaults: { emailField: '', passwordField: '' },
			controls: [
				{
					key: 'emailField',
					type: 'field',
					label: 'Email field',
					inputTypes: [ 'email' ],
				},
				{
					key: 'passwordField',
					type: 'field',
					label: 'Password field',
					inputTypes: [ 'password' ],
				},
			],
			outputs: {},
		};
		const { container, unmount } = render(
			React.createElement( ActionsSection, {
				value: [ envelope( 'register-id', 'register_user' ) ],
				onChange: jest.fn(),
				actionTypes: { register_user: definition },
				fields: [
					{
						key: 'email',
						label: 'Email',
						inputType: 'email',
					},
					{
						key: 'password',
						label: 'Password',
						inputType: 'password',
					},
				],
			} )
		);

		expect(
			JSON.parse(
				container.querySelector( '[data-label="Email field"]' ).dataset
					.options
			)
		).toEqual( [ '', 'email' ] );
		expect(
			JSON.parse(
				container.querySelector( '[data-label="Password field"]' )
					.dataset.options
			)
		).toEqual( [ '', 'password' ] );
		unmount();

		const unrelated = {
			...definition,
			type: 'unrelated_provider',
			label: 'Unrelated Provider',
			defaults: { passwordField: '' },
			controls: [ definition.controls[ 1 ] ],
		};
		const unrelatedRender = render(
			React.createElement( ActionsSection, {
				value: [ envelope( 'unrelated-id', 'unrelated_provider' ) ],
				onChange: jest.fn(),
				actionTypes: { unrelated_provider: unrelated },
				fields: [
					{
						key: 'password',
						label: 'Password',
						inputType: 'password',
					},
				],
			} )
		);
		expect(
			JSON.parse(
				unrelatedRender.container.querySelector(
					'[data-label="Password field"]'
				).dataset.options
			)
		).toEqual( [ '' ] );
		unrelatedRender.unmount();
	} );
} );

describe( 'action editor styles', () => {
	it( 'wraps and stacks action headers with logical RTL-safe properties', () => {
		const fs = require( 'fs' );
		const path = require( 'path' );
		const css = fs.readFileSync(
			path.resolve( __dirname, '../../src/js/editor/editor.css' ),
			'utf8'
		);
		const actionsCss = css.slice(
			css.indexOf( '.pwforms-actions {' ),
			css.indexOf( '/* In-canvas Buttons block' )
		);
		expect( actionsCss ).toContain( 'flex-wrap: wrap;' );
		expect( actionsCss ).toContain( '@media (max-width: 480px)' );
		expect( actionsCss ).toContain( 'inline-size: 100%;' );
		expect( actionsCss ).toContain( 'align-self: flex-end;' );
		expect( actionsCss ).toContain(
			'.pwforms-actions__controls button:disabled'
		);
		expect( actionsCss ).toContain( 'opacity: 0.45;' );
		expect( actionsCss ).toContain( 'grid-area: 1 / 1;' );
		expect( actionsCss ).toContain( 'grid-area: 2 / 1;' );
		expect( actionsCss ).toContain( 'padding-inline-end: 44px;' );
		expect( actionsCss ).toContain( 'justify-self: end;' );
		expect( actionsCss ).toContain(
			'.pwforms-actions__sensitive-control'
		);
		expect( actionsCss ).toContain( 'padding-inline-start: 12px;' );
		expect( actionsCss ).toContain( 'border-inline-start: 3px solid' );
		expect( actionsCss ).toContain(
			'.pwforms-actions__sensitive-badge'
		);
		expect( actionsCss ).not.toMatch( /(?:margin|padding)-(?:left|right)/ );
	} );
} );
