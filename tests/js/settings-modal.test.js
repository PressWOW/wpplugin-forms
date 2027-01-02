/**
 * PressWOW Forms settings modal component tests.
 *
 * @package
 */

const React = require( 'react' );
const apiFetch = require( '@wordpress/api-fetch' );
const { useViewportMatch } = require( '@wordpress/compose' );
const dataMock = require( '@wordpress/data' );
const { registerPlugin } = require( '@wordpress/plugins' );

const {
	mount,
	click,
	changeValue,
	fireEvent,
	flushMicrotasks,
	act,
} = require( './helpers/render-react' );
const {
	makeFieldBlock,
	resetBlockCounter,
} = require( './helpers/editor-fixtures' );

const EMAIL_ID = '11111111-1111-4111-8111-111111111111';
const WEBHOOK_ID = '22222222-2222-4222-8222-222222222222';
const AI_ID = '33333333-3333-4333-8333-333333333333';
const ctrl = ( key, type, label, extra = {} ) => ( {
	key,
	type,
	label,
	...extra,
} );

window.pwformsEditorConfig = {
	restNamespace: '/pwforms/v1',
	formPostType: 'pwforms_form',
	metaKeys: {
		redirectUrl: '_pwforms_redirect_url',
		labelPosition: '_pwforms_label_position',
		actions: '_pwforms_actions',
	},
	actionTypes: {
		email: {
			type: 'email',
			label: 'Email',
			defaults: { to: '', subject: '', fromName: '', replyToField: '' },
			controls: [
				ctrl( 'to', 'text', 'To', { placeholders: true } ),
				ctrl( 'replyToField', 'field', 'Reply-To field', {
					inputTypes: [ 'email' ],
				} ),
			],
			outputs: {},
		},
		webhook: {
			type: 'webhook',
			label: 'Webhook',
			defaults: { url: '' },
			controls: [
				ctrl( 'url', 'textarea', 'URL', { placeholders: true } ),
			],
			outputs: {},
		},
		'fixture-ai': {
			type: 'fixture-ai',
			label: 'Fixture AI',
			defaults: { prompt: '', outputField: 'Sentiment' },
			controls: [
				ctrl( 'prompt', 'textarea', 'Prompt', { placeholders: true } ),
				ctrl( 'outputField', 'output_name', 'Output field' ),
			],
			outputs: { result: { nameSetting: 'outputField', type: 'string' } },
		},
	},
};

const {
	SettingsModalBody,
	FormSettings,
} = require( '../../src/js/editor/settings/FormSettingsModal' );
const {
	createFormSettingsSections,
} = require( '../../src/js/editor/settings/SettingsModal' );
const {
	normalizeActions,
} = require( '../../src/js/editor/settings/actions-model' );

const registered = [ ...registerPlugin.mock.calls ];
const makeAction = ( id, type, settings = {} ) => ( {
	id,
	type,
	requirement: '',
	settings,
} );
const serverFields = (
	emailKey,
	label = 'Email Address',
	nameKey = 'srv-n'
) => ( {
	fields: [
		{ key: emailKey, name: 'pwforms/textfield', label, inputType: 'email' },
		{
			key: nameKey,
			name: 'pwforms/textfield',
			label: 'Full Name',
			inputType: 'text',
		},
	],
} );

const q = ( c, sel ) => c.querySelector( sel );
const qa = ( c, sel ) => Array.from( c.querySelectorAll( sel ) );
const findTab = ( c, label ) =>
	qa( c, '[role="tab"]' ).find( ( t ) => t.textContent === label );
const byLabel = ( c, marker, label ) =>
	qa( c, `[data-marker="${ marker }"]` ).find(
		( el ) => el.dataset.label === label
	);
const replyToOpts = ( c ) =>
	JSON.parse(
		byLabel( c, 'SelectControl', 'Reply-To field' ).dataset.options
	);

const renderBody = ( {
	meta = {},
	setMeta = jest.fn(),
	fields = [],
	loading = false,
	error = false,
} = {} ) =>
	mount(
		React.createElement( SettingsModalBody, {
			sections: createFormSettingsSections( {
				settings: {
					labelPosition: {
						value: meta._pwforms_label_position,
						onChange: ( v ) =>
							setMeta( '_pwforms_label_position', v ),
					},
					actions: {
						value: normalizeActions(
							meta._pwforms_actions,
							window.pwformsEditorConfig.actionTypes
						),
						onChange: ( v ) => setMeta( '_pwforms_actions', v ),
						actionTypes: window.pwformsEditorConfig.actionTypes,
						fields,
						loading,
						error,
					},
					redirectUrl: {
						value: meta._pwforms_redirect_url,
						onChange: ( v ) =>
							setMeta( '_pwforms_redirect_url', v ),
					},
				},
			} ),
		} )
	);

describe( 'FormSettingsModal', () => {
	let editPost;
	let blocks;
	let meta;

	const wireEditor = ( postType = 'pwforms_form' ) => {
		dataMock.__setStores( {
			'core/editor': {
				getCurrentPostType: () => postType,
				getEditedPostAttribute: () => meta,
			},
			'core/block-editor': { getBlocks: () => blocks },
		} );
		dataMock.__setDispatchers( { 'core/editor': { editPost } } );
	};

	const openModal = async () => {
		const view = mount( React.createElement( FormSettings ) );
		click( q( view.container, '.pwforms-settings-panel__toggle' ) );
		await flushMicrotasks();
		return view;
	};

	beforeEach( () => {
		resetBlockCounter();
		useViewportMatch.mockReturnValue( true );
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( { fields: [] } );
		editPost = jest.fn();
		blocks = [
			makeFieldBlock( 'pwforms/textfield', {
				label: 'Email Address',
				inputType: 'email',
				fieldKey: '',
			} ),
			makeFieldBlock( 'pwforms/textfield', {
				label: 'Full Name',
				inputType: 'text',
				fieldKey: '',
			} ),
		];
		meta = {
			_pwforms_actions: [
				makeAction( EMAIL_ID, 'email', { to: 'seed@example.com' } ),
			],
		};
		wireEditor();
	} );

	it( 'registers the pwforms-settings plugin and gates trigger rendering to form posts', async () => {
		expect( registered ).toContainEqual( [
			'pwforms-settings',
			expect.objectContaining( { render: FormSettings } ),
		] );

		wireEditor( 'post' );
		const nonForm = mount( React.createElement( FormSettings ) );
		expect(
			q( nonForm.container, '[data-marker="PluginPostStatusInfo"]' )
		).toBeNull();
		nonForm.unmount();

		wireEditor( 'pwforms_form' );
		const { container } = mount( React.createElement( FormSettings ) );
		const btn = q(
			container,
			'[data-marker="PluginPostStatusInfo"] .pwforms-settings-panel__toggle'
		);
		expect( btn.getAttribute( 'aria-haspopup' ) ).toBe( 'dialog' );
		expect( btn.getAttribute( 'data-variant' ) ).toBeNull();
		expect( btn.dataset.next40 ).toBe( '1' );

		click( btn );
		await flushMicrotasks();
		expect(
			q( container, '[data-marker="Modal"]' ).getAttribute( 'role' )
		).toBe( 'dialog' );
	} );

	it( 'renders accessible vertical tabs with keyboard navigation and defaults to General', () => {
		const { container } = renderBody();
		expect(
			q( container, '[role="tablist"]' ).getAttribute(
				'aria-orientation'
			)
		).toBe( 'vertical' );

		const tabs = qa( container, '[role="tab"]' );
		expect( tabs.map( ( t ) => t.textContent ) ).toEqual( [
			'General',
			'Actions',
			'Confirmation',
		] );
		expect( tabs[ 0 ].getAttribute( 'aria-selected' ) ).toBe( 'true' );
		expect( [ tabs[ 0 ].tabIndex, tabs[ 1 ].tabIndex ] ).toEqual( [
			0, -1,
		] );

		const panel = q( container, '[role="tabpanel"]' );
		expect( panel.hasAttribute( 'tabindex' ) ).toBe( false );
		expect( tabs[ 0 ].getAttribute( 'aria-controls' ) ).toBe( panel.id );
		expect( panel.getAttribute( 'aria-labelledby' ) ).toBe( tabs[ 0 ].id );
		expect(
			q( panel, 'fieldset.preferences-modal__section' )
		).not.toBeNull();
		expect(
			q( container, '.preferences-modal__section-title' ).textContent
		).toBe( 'General' );

		const key = ( el, k ) =>
			fireEvent(
				el,
				new window.KeyboardEvent( 'keydown', { key: k, bubbles: true } )
			);
		key( tabs[ 0 ], 'ArrowDown' );
		expect( tabs[ 1 ].getAttribute( 'aria-selected' ) ).toBe( 'true' );
		expect( document.activeElement ).toBe( tabs[ 1 ] );
		key( tabs[ 1 ], 'End' );
		expect( tabs[ 2 ].getAttribute( 'aria-selected' ) ).toBe( 'true' );
		key( tabs[ 2 ], 'Home' );
		expect( tabs[ 0 ].getAttribute( 'aria-selected' ) ).toBe( 'true' );
	} );

	it( 'uses Navigator category and detail screens below the medium breakpoint', () => {
		useViewportMatch.mockReturnValue( false );
		const { container } = renderBody();

		expect( q( container, '[data-marker="Navigator"]' ) ).not.toBeNull();
		expect( q( container, '[role="tablist"]' ) ).toBeNull();
		expect( q( container, '[data-path="/"]' ) ).not.toBeNull();

		click( q( container, 'button[data-path="/actions"]' ) );
		expect(
			q( container, '.preferences-modal__section-title' ).textContent
		).toBe( 'Actions' );

		const back = q( container, '.pwforms-settings-modal__back' );
		expect( document.activeElement ).toBe( back );
		click( back );
		expect(
			q( container, 'button[data-path="/confirmation"]' )
		).not.toBeNull();
	} );

	it( 'keeps empty actions empty, reads stored envelopes, omits __next flags, and appends new actions', () => {
		const empty = renderBody();
		click( findTab( empty.container, 'Actions' ) );
		expect( qa( empty.container, '.pwforms-actions__card' ) ).toHaveLength(
			0
		);
		empty.unmount();

		const setMeta = jest.fn();
		const { container } = renderBody( {
			meta: {
				_pwforms_actions: [
					makeAction( EMAIL_ID, 'email', {
						to: 'stored@example.com',
					} ),
					makeAction( WEBHOOK_ID, 'webhook', {
						url: 'https://hook/',
					} ),
				],
			},
			setMeta,
		} );
		click( findTab( container, 'Actions' ) );

		expect( qa( container, '.pwforms-actions__card' ) ).toHaveLength( 2 );
		expect( byLabel( container, 'TextControl', 'To' ).dataset.value ).toBe(
			'stored@example.com'
		);
		expect(
			byLabel( container, 'TextareaControl', 'URL' ).dataset.value
		).toBe( 'https://hook/' );

		const controls = qa(
			container,
			'[data-marker="TextControl"], [data-marker="SelectControl"]'
		);
		expect( controls.length ).toBeGreaterThan( 0 );
		controls.forEach( ( el ) => {
			expect( [ el.dataset.next40, el.dataset.nomargin ] ).toEqual( [
				'0',
				'0',
			] );
		} );

		click( q( container, 'button[data-dropdown-action="Email"]' ) );
		const [ key, nextActions ] = setMeta.mock.calls[ 0 ];
		expect( key ).toBe( '_pwforms_actions' );
		expect( nextActions ).toHaveLength( 3 );
		expect( nextActions[ 2 ] ).toEqual(
			expect.objectContaining( {
				type: 'email',
				settings: {
					to: '',
					subject: '',
					fromName: '',
					replyToField: '',
				},
			} )
		);
	} );

	it( 'Reply-To uses exact server-returned email keys and writes the selection to post meta', async () => {
		apiFetch.mockResolvedValueOnce( serverFields( 'server-email-key' ) );
		const { container } = await openModal();
		click( findTab( container, 'Actions' ) );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/pwforms/v1/forms/field-descriptors',
			method: 'POST',
			data: {
				fields: [
					{
						name: 'pwforms/textfield',
						label: 'Email Address',
						inputType: 'email',
						fieldKey: '',
					},
					{
						name: 'pwforms/textfield',
						label: 'Full Name',
						inputType: 'text',
						fieldKey: '',
					},
				],
			},
		} );
		expect( replyToOpts( container ) ).toEqual( [
			'',
			'server-email-key',
		] );

		const select = q(
			byLabel( container, 'SelectControl', 'Reply-To field' ),
			'select'
		);
		changeValue( select, 'server-email-key' );
		expect(
			editPost.mock.calls[ 0 ][ 0 ].meta._pwforms_actions[ 0 ].settings
				.replyToField
		).toBe( 'server-email-key' );
	} );

	it( 'shows loading and error states without exposing fallback keys, while keeping earlier outputs', async () => {
		let rejectReq;
		apiFetch.mockReturnValueOnce(
			new Promise( ( _r, rej ) => {
				rejectReq = rej;
			} )
		);

		const { container } = mount( React.createElement( FormSettings ) );
		click( q( container, '.pwforms-settings-panel__toggle' ) );
		click( findTab( container, 'Actions' ) );
		expect( q( container, '[data-marker="Spinner"]' ) ).not.toBeNull();

		await act( async () => {
			rejectReq( new Error( 'offline' ) );
			await Promise.resolve();
		} );
		expect( q( container, '[data-marker="Notice"]' ) ).not.toBeNull();
		expect( replyToOpts( container ) ).toEqual( [ '' ] );

		const warnView = renderBody( {
			meta: {
				_pwforms_actions: [
					makeAction( AI_ID, 'fixture-ai', {
						outputField: 'Sentiment',
					} ),
					makeAction( EMAIL_ID, 'email' ),
				],
			},
			error: true,
		} );
		click( findTab( warnView.container, 'Actions' ) );
		expect(
			q( warnView.container, '[data-marker="Notice"]' )
		).not.toBeNull();
		const second = qa( warnView.container, '.pwforms-actions__card' )[ 1 ];
		expect(
			q( second, '[data-dropdown-action="Sentiment — from Fixture AI"]' )
		).not.toBeNull();
	} );

	it( 'requests fresh server keys after an unsaved field rename', async () => {
		let resolveRenamed;
		apiFetch
			.mockResolvedValueOnce( serverFields( 'server-old-email' ) )
			.mockReturnValueOnce(
				new Promise( ( res ) => {
					resolveRenamed = res;
				} )
			);

		const view = await openModal();
		click( findTab( view.container, 'Actions' ) );

		blocks = [
			{
				...blocks[ 0 ],
				attributes: {
					...blocks[ 0 ].attributes,
					label: 'Renamed email',
				},
			},
			blocks[ 1 ],
		];
		view.rerender( React.createElement( FormSettings ) );

		expect( q( view.container, '[data-marker="Spinner"]' ) ).not.toBeNull();
		expect( replyToOpts( view.container ) ).toEqual( [ '' ] );

		await act( async () => {
			resolveRenamed(
				serverFields( 'server-renamed-email', 'Renamed email' )
			);
			await Promise.resolve();
			await Promise.resolve();
		} );

		expect( apiFetch.mock.calls.at( -1 )[ 0 ].data.fields[ 0 ].label ).toBe(
			'Renamed email'
		);
		expect( replyToOpts( view.container ) ).toEqual( [
			'',
			'server-renamed-email',
		] );
	} );

	it( 'Confirmation tab renders only the redirect URL via URLInput and writes _pwforms_redirect_url', () => {
		const setMeta = jest.fn();
		const { container } = renderBody( {
			meta: { _pwforms_redirect_url: '/thanks/' },
			setMeta,
		} );

		click( findTab( container, 'Confirmation' ) );
		const baseControl = q( container, '[data-marker="BaseControl"]' );
		expect( baseControl.dataset.label ).toBe( 'Redirect URL' );
		expect( baseControl.textContent ).toContain(
			'stay on the current page and show an inline confirmation message'
		);
		expect( baseControl.textContent ).not.toContain(
			'reload the current page'
		);
		const urlInput = q( container, '[data-marker="URLInput"]' );
		expect( urlInput.value ).toBe( '/thanks/' );
		expect(
			q( container, '[data-marker="ToggleGroupControl"]' )
		).toBeNull();
		expect( q( container, '[data-marker="TextareaControl"]' ) ).toBeNull();

		changeValue( urlInput, 'https://example.org/done/' );
		expect( setMeta ).toHaveBeenCalledWith(
			'_pwforms_redirect_url',
			'https://example.org/done/'
		);
	} );
} );
