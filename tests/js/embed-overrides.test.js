/**
 * Embed override modal (WX-3, refactor) — component tests.
 *
 * Proves the per-embed override EDITING UI after the modal refactor:
 *   - the inspector entry renders an "Override form settings" BUTTON (no inline
 *     panel), and clicking it OPENS the master-detail modal;
 *   - the modal has a per-setting "Override form default" toggle for label
 *     position, redirect URL, and actions;
 *   - turning a toggle ON SEEDS the matching block attribute from the FORM'S
 *     CURRENT value (mocked GET /forms/{id} → labelPosition/redirectUrl/actions),
 *     NOT an empty default, and writes the expected block attributes;
 *   - turning a toggle OFF reverts to inheriting (sets the override flag false).
 *
 * The form-settings fetch is mocked to return labelPosition/redirectUrl/actions
 * so the seed-from-current-value behaviour is asserted directly.
 *
 * @package
 */

const React = require( 'react' );
const { createRoot } = require( 'react-dom/client' );
const { flushSync } = require( 'react-dom' );
const { act } = require( 'react' );

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const ACTION_TYPES = {
	email: {
		type: 'email',
		label: 'Email',
		icon: 'email-alt',
		defaults: { to: '', subject: '', fromName: '', replyToField: '' },
		controls: [
			{ key: 'to', type: 'text', label: 'To', placeholders: true },
			{ key: 'subject', type: 'text', label: 'Subject' },
			{ key: 'fromName', type: 'text', label: 'From name' },
			{
				key: 'replyToField',
				type: 'field',
				label: 'Reply-To field',
				inputTypes: [ 'email' ],
			},
		],
		outputs: {},
	},
};

const FORM_ACTIONS = [
	{
		id: '11111111-1111-4111-8111-111111111111',
		type: 'email',
		requirement: '',
		settings: {
			to: 'admin@site',
			subject: 'Hi',
			fromName: '',
			replyToField: '',
		},
	},
	{
		id: '22222222-2222-4222-8222-222222222222',
		type: 'missing-provider',
		requirement: '',
		settings: {
			headers: [ { key: 'X-Source', value: '%Message%' } ],
			nested: { keep: true },
		},
	},
];

const FORM_FIELDS = [
	{
		key: 'legacy-email',
		name: 'pwforms/textfield',
		label: 'Renamed email',
		inputType: 'email',
	},
	{
		key: 'message',
		name: 'pwforms/textarea',
		label: 'Message',
		inputType: '',
	},
];

window.pwformsEditorConfig = {
	restNamespace: '/pwforms/v1',
	actionTypes: ACTION_TYPES,
};

/* ------------------------------------------------------------------ */
/* @wordpress/* mocks.                                                  */
/* ------------------------------------------------------------------ */

jest.mock(
	'@wordpress/components',
	() => {
		const react = require( 'react' );
		// A minimal vertical TabPanel stand-in (mirrors the real one): renders a
		// tab per section and the active section's content via the render-prop.
		const TabPanel = ( p ) => {
			const [ active, setActive ] = react.useState( p.tabs[ 0 ].name );
			const current =
				p.tabs.find( ( t ) => t.name === active ) || p.tabs[ 0 ];
			return react.createElement(
				'div',
				{ 'data-marker': 'TabPanel', className: p.className },
				react.createElement(
					'div',
					{ role: 'tablist' },
					p.tabs.map( ( tab ) =>
						react.createElement(
							'button',
							{
								key: tab.name,
								type: 'button',
								role: 'tab',
								'data-tab': tab.name,
								onClick: () => setActive( tab.name ),
							},
							tab.title
						)
					)
				),
				p.children( current )
			);
		};
		return {
			Modal: ( p ) =>
				react.createElement(
					'div',
					{
						'data-marker': 'Modal',
						'data-title': p.title,
						className: p.className,
					},
					p.children,
					react.createElement(
						'button',
						{ type: 'button', onClick: p.onRequestClose },
						'Close'
					)
				),
			Notice: ( p ) =>
				react.createElement(
					'div',
					{ 'data-marker': 'Notice', 'data-status': p.status },
					p.children
				),
			Spinner: () =>
				react.createElement( 'div', { 'data-marker': 'Spinner' } ),
			TabPanel,
			PanelBody: ( p ) =>
				react.createElement(
					'div',
					{
						'data-marker': 'PanelBody',
						'data-title': p.title,
						className: p.className,
					},
					p.children
				),
			ToggleControl: ( p ) =>
				react.createElement(
					'button',
					{
						type: 'button',
						'data-marker': 'ToggleControl',
						'data-label': p.label,
						'data-checked': p.checked ? '1' : '0',
						disabled: p.disabled,
						onClick: () => p.onChange( ! p.checked ),
					},
					p.label
				),
			BaseControl: ( p ) =>
				react.createElement(
					'div',
					{ 'data-marker': 'BaseControl' },
					p.children
				),
			useBaseControlProps: () => ( {
				baseControlProps: {},
				controlProps: {},
			} ),
			SelectControl: ( p ) =>
				react.createElement( 'div', {
					'data-marker': 'SelectControl',
					'data-label': p.label,
					'data-options': JSON.stringify(
						( p.options || [] ).map( ( option ) => option.value )
					),
				} ),
			TextControl: react.forwardRef( ( p, ref ) =>
				react.createElement( 'div', {
					ref,
					'data-marker': 'TextControl',
					'data-label': p.label,
					'data-value': p.value,
				} )
			),
			TextareaControl: react.forwardRef( ( p, ref ) =>
				react.createElement( 'div', {
					ref,
					'data-marker': 'TextareaControl',
					'data-label': p.label,
				} )
			),
			DropdownMenu: ( p ) =>
				react.createElement(
					'div',
					{ 'data-marker': 'DropdownMenu' },
					...( p.controls || [] ).map( ( control ) =>
						react.createElement(
							'button',
							{
								key: control.title,
								type: 'button',
								onClick: control.onClick,
							},
							control.title
						)
					)
				),
			Icon: ( p ) =>
				react.createElement(
					'span',
					{ 'data-marker': 'Icon' },
					p.icon
				),
			Button: react.forwardRef( ( p, ref ) =>
				react.createElement(
					'button',
					{
						ref,
						type: 'button',
						onClick: p.onClick,
						disabled: p.disabled,
						onKeyDown: p.onKeyDown,
						className: p.className,
						'data-icon': p.icon || '',
						'data-variant': p.variant || '',
						'aria-haspopup': p[ 'aria-haspopup' ],
						id: p.id,
						role: p.role,
						'aria-controls': p[ 'aria-controls' ],
						'aria-selected': p[ 'aria-selected' ],
						tabIndex: p.tabIndex,
					},
					p.children
				)
			),
			__experimentalVStack: ( p ) =>
				react.createElement(
					'div',
					{ 'data-marker': 'VStack', className: p.className },
					p.children
				),
			__experimentalHStack: ( p ) =>
				react.createElement(
					'div',
					{ 'data-marker': 'HStack', className: p.className },
					p.children
				),
			__experimentalToggleGroupControl: ( p ) =>
				react.createElement(
					'div',
					{
						'data-marker': 'ToggleGroupControl',
						'data-label': p.label,
						'data-value': p.value,
					},
					p.label
				),
			__experimentalToggleGroupControlOption: ( p ) =>
				react.createElement(
					'span',
					{ 'data-tgc-option': p.value },
					p.label
				),
		};
	},
	{ virtual: true }
);

jest.mock(
	'@wordpress/block-editor',
	() => {
		const react = require( 'react' );
		return {
			URLInput: ( p ) =>
				react.createElement( 'input', {
					'data-marker': 'URLInput',
					value: p.value || '',
					readOnly: true,
				} ),
		};
	},
	{ virtual: true }
);

jest.mock(
	'@wordpress/editor',
	() => ( { PluginDocumentSettingPanel: ( p ) => p.children || null } ),
	{ virtual: true }
);

jest.mock( '@wordpress/compose', () => ( { useViewportMatch: () => true } ), {
	virtual: true,
} );

jest.mock( '@wordpress/plugins', () => ( { registerPlugin: () => {} } ), {
	virtual: true,
} );

const mockApiFetch = jest.fn();
const mockLockPostSaving = jest.fn();
const mockLockPostAutosaving = jest.fn();
const mockUnlockPostSaving = jest.fn();
const mockUnlockPostAutosaving = jest.fn();
jest.mock( '@wordpress/api-fetch', () => mockApiFetch, { virtual: true } );

jest.mock(
	'@wordpress/data',
	() => ( {
		useSelect: () => [],
		useDispatch: () => ( {
			editPost: () => {},
			lockPostSaving: mockLockPostSaving,
			lockPostAutosaving: mockLockPostAutosaving,
			unlockPostSaving: mockUnlockPostSaving,
			unlockPostAutosaving: mockUnlockPostAutosaving,
		} ),
	} ),
	{ virtual: true }
);

jest.mock( '@wordpress/element', () => require( 'react' ), { virtual: true } );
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
		isRTL: () => false,
	} ),
	{ virtual: true }
);

const {
	EmbedOverrides,
} = require( '../../src/js/editor/settings/EmbedOverrides' );

const render = ( element ) => {
	const container = document.createElement( 'div' );
	document.body.appendChild( container );
	const root = createRoot( container );
	act( () => root.render( element ) );
	return {
		container,
		rerender: ( next ) => act( () => root.render( next ) ),
		rerenderImmediately: ( next, inspect ) =>
			act( () => {
				flushSync( () => root.render( next ) );
				inspect();
			} ),
		unmount: () =>
			act( () => {
				root.unmount();
				container.remove();
			} ),
	};
};

const buttonByText = ( container, text ) =>
	Array.from( container.querySelectorAll( 'button' ) ).find(
		( node ) => node.textContent === text
	);

const toggleByLabel = ( container, label ) =>
	Array.from(
		container.querySelectorAll( '[data-marker="ToggleControl"]' )
	).find( ( node ) => node.getAttribute( 'data-label' ) === label );

const markers = ( container, marker ) =>
	container.querySelectorAll( `[data-marker="${ marker }"]` );

const click = ( node ) =>
	act( () =>
		node.dispatchEvent(
			new window.MouseEvent( 'click', { bubbles: true } )
		)
	);

const deferred = () => {
	let resolve;
	let reject;
	const promise = new Promise( ( onResolve, onReject ) => {
		resolve = onResolve;
		reject = onReject;
	} );

	return { promise, resolve, reject };
};

// Form's CURRENT settings the seed is read from (the override basis).
const formPayload = ( id ) => ( {
	id,
	title: 'Contact',
	labelPosition: 'inside',
	redirectUrl: 'https://thanks.example/',
	actions: FORM_ACTIONS,
	fields: FORM_FIELDS,
} );

let mockNextFormId = 100;
const nextFormId = () => ++mockNextFormId;

// Open the modal by clicking the inspector entry button, flushing the seed fetch.
const openModal = async ( container ) => {
	const open = buttonByText( container, 'Override form settings' );
	await act( async () => {
		open.dispatchEvent(
			new window.MouseEvent( 'click', { bubbles: true } )
		);
		await Promise.resolve();
		await Promise.resolve();
	} );
};

describe( 'EmbedOverrides (modal refactor)', () => {
	beforeEach( () => {
		mockApiFetch.mockReset();
		mockLockPostSaving.mockReset();
		mockLockPostAutosaving.mockReset();
		mockUnlockPostSaving.mockReset();
		mockUnlockPostAutosaving.mockReset();
		// Answer each /forms/{id} read with that id's current settings.
		mockApiFetch.mockImplementation( ( { path } ) => {
			const id = parseInt( path.split( '/' ).pop(), 10 );
			return Promise.resolve( formPayload( id ) );
		} );
	} );
	afterEach( () => {
		jest.restoreAllMocks();
	} );

	it( 'renders an "Override form settings" button and no inline panel', () => {
		const { container, unmount } = render(
			React.createElement( EmbedOverrides, {
				formId: nextFormId(),
				attributes: {},
				setAttributes: jest.fn(),
			} )
		);

		const trigger = buttonByText( container, 'Override form settings' );
		expect( trigger ).toBeTruthy();
		expect(
			trigger.classList.contains( 'pwforms-embed-overrides__open' )
		).toBe( true );
		expect(
			trigger.classList.contains( 'pwforms-settings-panel__toggle' )
		).toBe( true );
		expect( trigger.getAttribute( 'data-icon' ) ).toBe( '' );
		expect( trigger.getAttribute( 'data-variant' ) ).toBe( '' );
		expect( trigger.getAttribute( 'aria-haspopup' ) ).toBe( 'dialog' );
		// The modal is not open yet.
		expect( markers( container, 'Modal' ).length ).toBe( 0 );
		unmount();
	} );

	it( 'guards a stale enabled action override even while the modal is closed', async () => {
		const { container, unmount } = render(
			React.createElement( EmbedOverrides, {
				formId: nextFormId(),
				attributes: {
					overrideActions: true,
					actions: [
						{
							...FORM_ACTIONS[ 0 ],
							settings: {
								...FORM_ACTIONS[ 0 ].settings,
								replyToField: 'deleted',
							},
						},
					],
				},
				setAttributes: jest.fn(),
			} )
		);

		await act( async () => {
			await Promise.resolve();
			await Promise.resolve();
		} );

		expect( markers( container, 'Modal' ) ).toHaveLength( 0 );
		expect( mockLockPostSaving ).toHaveBeenCalled();
		expect( mockLockPostAutosaving ).toHaveBeenCalled();
		unmount();
	} );

	it( 'opens a master-detail modal with the three per-setting override toggles', async () => {
		const consoleError = jest
			.spyOn( console, 'error' )
			.mockImplementation( () => {} );
		const { container, unmount } = render(
			React.createElement( EmbedOverrides, {
				formId: nextFormId(),
				attributes: {},
				setAttributes: jest.fn(),
			} )
		);

		await openModal( container );

		expect( markers( container, 'Modal' ).length ).toBe( 1 );
		expect( container.querySelector( '[role="tablist"]' ) ).not.toBeNull();
		expect( container.querySelectorAll( '[role="tab"]' ) ).toHaveLength(
			3
		);
		expect(
			toggleByLabel( container, 'Override form default' )
		).toBeTruthy();
		// The redirect + actions toggles live on their own tabs; switch to them.
		act( () => buttonByText( container, 'Confirmation' ).click() );
		expect(
			toggleByLabel( container, 'Override form default' )
		).toBeTruthy();
		act( () => buttonByText( container, 'Actions' ).click() );
		expect(
			toggleByLabel( container, 'Override form default' )
		).toBeTruthy();
		const insertionLabels = Array.from(
			container.querySelectorAll( '[data-marker="DropdownMenu"] button' )
		).map( ( button ) => button.textContent );
		expect( insertionLabels ).toEqual(
			expect.arrayContaining( [
				'Renamed email — legacy-email',
				'Message — message',
			] )
		);
		expect(
			consoleError.mock.calls.filter( ( [ message ] ) =>
				String( message ).includes(
					'Encountered two children with the same key'
				)
			)
		).toHaveLength( 0 );
		unmount();
	} );

	it( 'fetches the current form settings when the modal opens', async () => {
		const formId = nextFormId();
		const { container, unmount } = render(
			React.createElement( EmbedOverrides, {
				formId,
				attributes: {},
				setAttributes: jest.fn(),
			} )
		);

		await openModal( container );

		expect( mockApiFetch ).toHaveBeenCalledWith( {
			path: `/pwforms/v1/forms/${ formId }`,
		} );
		expect( mockApiFetch ).toHaveBeenCalledTimes( 1 );
		unmount();
	} );

	it( 'revalidates a settled form response when the modal is reopened', async () => {
		const formId = nextFormId();
		mockApiFetch
			.mockResolvedValueOnce( {
				...formPayload( formId ),
				redirectUrl: 'https://first.example/',
			} )
			.mockResolvedValueOnce( {
				...formPayload( formId ),
				redirectUrl: 'https://current.example/',
			} );

		const first = render(
			React.createElement( EmbedOverrides, {
				formId,
				attributes: {},
				setAttributes: jest.fn(),
			} )
		);
		await openModal( first.container );
		act( () => buttonByText( first.container, 'Confirmation' ).click() );
		expect( markers( first.container, 'URLInput' )[ 0 ].value ).toBe(
			'https://first.example/'
		);
		first.unmount();

		const setAttributes = jest.fn();
		const second = render(
			React.createElement( EmbedOverrides, {
				formId,
				attributes: {},
				setAttributes,
			} )
		);
		await openModal( second.container );
		act( () => buttonByText( second.container, 'Confirmation' ).click() );
		expect( markers( second.container, 'URLInput' )[ 0 ].value ).toBe(
			'https://current.example/'
		);
		await click(
			toggleByLabel( second.container, 'Override form default' )
		);
		expect( setAttributes ).toHaveBeenCalledWith( {
			overrideRedirect: true,
			redirectUrl: 'https://current.example/',
		} );
		expect( mockApiFetch ).toHaveBeenCalledTimes( 2 );
		second.unmount();
	} );

	it( 'coalesces simultaneous reads but fetches again after both consumers close', async () => {
		const formId = nextFormId();
		const sharedRead = deferred();
		const reopenedRead = deferred();
		mockApiFetch
			.mockReturnValueOnce( sharedRead.promise )
			.mockReturnValueOnce( reopenedRead.promise );
		const first = render(
			React.createElement( EmbedOverrides, {
				formId,
				attributes: {},
				setAttributes: jest.fn(),
			} )
		);
		const second = render(
			React.createElement( EmbedOverrides, {
				formId,
				attributes: {},
				setAttributes: jest.fn(),
			} )
		);

		act( () => {
			buttonByText( first.container, 'Override form settings' ).click();
			buttonByText( second.container, 'Override form settings' ).click();
		} );
		expect( mockApiFetch ).toHaveBeenCalledTimes( 1 );
		expect( markers( first.container, 'Spinner' ) ).toHaveLength( 1 );
		expect( markers( second.container, 'Spinner' ) ).toHaveLength( 1 );

		await act( async () => {
			sharedRead.resolve( formPayload( formId ) );
			await sharedRead.promise;
			await Promise.resolve();
		} );
		expect(
			first.container.querySelector( '[role="tablist"]' )
		).not.toBeNull();
		expect(
			second.container.querySelector( '[role="tablist"]' )
		).not.toBeNull();

		act( () => {
			buttonByText( first.container, 'Close' ).click();
			buttonByText( second.container, 'Close' ).click();
		} );
		expect( markers( first.container, 'Modal' ) ).toHaveLength( 0 );
		expect( markers( second.container, 'Modal' ) ).toHaveLength( 0 );
		act( () =>
			buttonByText( first.container, 'Override form settings' ).click()
		);
		expect( mockApiFetch ).toHaveBeenCalledTimes( 2 );

		await act( async () => {
			reopenedRead.resolve( formPayload( formId ) );
			await reopenedRead.promise;
			await Promise.resolve();
		} );
		expect(
			first.container.querySelector( '[role="tablist"]' )
		).not.toBeNull();
		first.unmount();
		second.unmount();
	} );

	it( 'evicts a shared rejection and coalesces simultaneous retries', async () => {
		const formId = nextFormId();
		const sharedFailure = deferred();
		const sharedRetry = deferred();
		mockApiFetch
			.mockReturnValueOnce( sharedFailure.promise )
			.mockReturnValueOnce( sharedRetry.promise );
		const first = render(
			React.createElement( EmbedOverrides, {
				formId,
				attributes: {},
				setAttributes: jest.fn(),
			} )
		);
		const second = render(
			React.createElement( EmbedOverrides, {
				formId,
				attributes: {},
				setAttributes: jest.fn(),
			} )
		);

		act( () => {
			buttonByText( first.container, 'Override form settings' ).click();
			buttonByText( second.container, 'Override form settings' ).click();
		} );
		expect( mockApiFetch ).toHaveBeenCalledTimes( 1 );

		await act( async () => {
			sharedFailure.reject( new Error( 'Shared failure' ) );
			await sharedFailure.promise.catch( () => {} );
			await Promise.resolve();
		} );
		expect( buttonByText( first.container, 'Retry' ) ).toBeTruthy();
		expect( buttonByText( second.container, 'Retry' ) ).toBeTruthy();

		act( () => {
			buttonByText( first.container, 'Retry' ).click();
			buttonByText( second.container, 'Retry' ).click();
		} );
		expect( mockApiFetch ).toHaveBeenCalledTimes( 2 );

		await act( async () => {
			sharedRetry.resolve( formPayload( formId ) );
			await sharedRetry.promise;
			await Promise.resolve();
		} );
		expect(
			first.container.querySelector( '[role="tablist"]' )
		).not.toBeNull();
		expect(
			second.container.querySelector( '[role="tablist"]' )
		).not.toBeNull();
		first.unmount();
		second.unmount();
	} );

	it( 'turning ON label position SEEDS the block attribute from the form value', async () => {
		const setAttributes = jest.fn();
		const { container, unmount } = render(
			React.createElement( EmbedOverrides, {
				formId: nextFormId(),
				attributes: {},
				setAttributes,
			} )
		);

		await openModal( container );
		await click( toggleByLabel( container, 'Override form default' ) );

		// Seeds from the FORM'S current value ('inside'), not the 'left' default.
		expect( setAttributes ).toHaveBeenCalledWith( {
			overrideLabelPosition: true,
			labelPosition: 'inside',
		} );
		unmount();
	} );

	it( 'turning ON redirect SEEDS the block attribute from the form value', async () => {
		const setAttributes = jest.fn();
		const { container, unmount } = render(
			React.createElement( EmbedOverrides, {
				formId: nextFormId(),
				attributes: {},
				setAttributes,
			} )
		);

		await openModal( container );
		act( () => buttonByText( container, 'Confirmation' ).click() );
		await click( toggleByLabel( container, 'Override form default' ) );

		expect( setAttributes ).toHaveBeenCalledWith( {
			overrideRedirect: true,
			redirectUrl: 'https://thanks.example/',
		} );
		unmount();
	} );

	it( 'turning ON actions deep-copies envelopes, nested settings, and unavailable actions', async () => {
		const setAttributes = jest.fn();
		const { container, unmount } = render(
			React.createElement( EmbedOverrides, {
				formId: nextFormId(),
				attributes: {},
				setAttributes,
			} )
		);

		await openModal( container );
		act( () => buttonByText( container, 'Actions' ).click() );
		await click( toggleByLabel( container, 'Override form default' ) );

		const call = setAttributes.mock.calls.find(
			( [ patch ] ) => patch.overrideActions === true
		);
		expect( call ).toBeTruthy();
		expect( call[ 0 ].actions ).toEqual( FORM_ACTIONS );
		// Seeded as a COPY: not the same array reference as the form's.
		expect( call[ 0 ].actions ).not.toBe( FORM_ACTIONS );
		expect( call[ 0 ].actions[ 0 ] ).not.toBe( FORM_ACTIONS[ 0 ] );
		expect( call[ 0 ].actions[ 0 ].settings ).not.toBe(
			FORM_ACTIONS[ 0 ].settings
		);
		expect( call[ 0 ].actions[ 1 ].settings.headers ).not.toBe(
			FORM_ACTIONS[ 1 ].settings.headers
		);
		expect( call[ 0 ].actions[ 1 ].settings.headers[ 0 ] ).not.toBe(
			FORM_ACTIONS[ 1 ].settings.headers[ 0 ]
		);

		call[ 0 ].actions[ 1 ].settings.headers[ 0 ].value = 'changed';
		expect( FORM_ACTIONS[ 1 ].settings.headers[ 0 ].value ).toBe(
			'%Message%'
		);
		unmount();
	} );

	it( 'uses shared action definitions and referenced-form descriptors', async () => {
		const { container, unmount } = render(
			React.createElement( EmbedOverrides, {
				formId: nextFormId(),
				attributes: {},
				setAttributes: jest.fn(),
			} )
		);

		await openModal( container );
		act( () => buttonByText( container, 'Actions' ).click() );
		const replyTo = Array.from(
			container.querySelectorAll( '[data-marker="SelectControl"]' )
		).find(
			( element ) =>
				element.getAttribute( 'data-label' ) === 'Reply-To field'
		);

		expect( JSON.parse( replyTo.getAttribute( 'data-options' ) ) ).toEqual(
			[ '', 'legacy-email' ]
		);
		expect( container.textContent ).toContain( 'missing-provider' );
		expect( container.textContent ).toContain( 'Action type unavailable' );
		unmount();
	} );

	it( 'blocks fallback writes after a fetch failure and retries explicitly', async () => {
		const formA = nextFormId();
		const formB = nextFormId();
		const setAttributes = jest.fn();
		let formBAttempts = 0;
		mockApiFetch.mockImplementation( ( { path } ) => {
			const id = parseInt( path.split( '/' ).pop(), 10 );
			if ( id === formB && formBAttempts++ === 0 ) {
				return Promise.reject( new Error( 'Form B unavailable' ) );
			}
			return Promise.resolve( formPayload( id ) );
		} );
		const view = render(
			React.createElement( EmbedOverrides, {
				formId: formA,
				attributes: {},
				setAttributes,
			} )
		);

		await openModal( view.container );
		act( () => buttonByText( view.container, 'Actions' ).click() );
		view.rerenderImmediately(
			React.createElement( EmbedOverrides, {
				formId: formB,
				attributes: {},
				setAttributes,
			} ),
			() => {
				expect(
					view.container.querySelectorAll( '.pwforms-actions__card' )
				).toHaveLength( 0 );
			}
		);
		await act( async () => {
			await Promise.resolve();
			await Promise.resolve();
			await Promise.resolve();
			await Promise.resolve();
		} );
		expect( view.container.textContent ).toContain(
			'Existing inherited settings and overrides have not been changed.'
		);
		expect( toggleByLabel( view.container, 'Override form default' ) ).toBe(
			undefined
		);
		expect( setAttributes ).not.toHaveBeenCalled();

		await click( buttonByText( view.container, 'Retry' ) );
		await act( async () => {
			await Promise.resolve();
			await Promise.resolve();
		} );
		act( () => buttonByText( view.container, 'Actions' ).click() );
		await click( toggleByLabel( view.container, 'Override form default' ) );
		const call = setAttributes.mock.calls.find(
			( [ patch ] ) => patch.overrideActions === true
		);
		expect( call[ 0 ].actions ).toEqual( FORM_ACTIONS );
		expect( formBAttempts ).toBe( 2 );
		view.unmount();
	} );

	it( 'keeps normalized legacy action identity across unrelated rerenders', async () => {
		const formId = nextFormId();
		const randomUuid = jest
			.spyOn( globalThis.crypto, 'randomUUID' )
			.mockReturnValueOnce( 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa' )
			.mockReturnValue( 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb' );
		const legacyActions = [
			{
				type: 'email',
				to: 'legacy@example.org',
				subject: 'Legacy',
				fromName: '',
				replyToField: '',
			},
		];
		const view = render(
			React.createElement( EmbedOverrides, {
				formId,
				attributes: { overrideActions: true, actions: legacyActions },
				setAttributes: jest.fn(),
			} )
		);

		await openModal( view.container );
		act( () => buttonByText( view.container, 'Actions' ).click() );
		const firstCard = view.container.querySelector(
			'.pwforms-actions__card'
		);

		view.rerender(
			React.createElement( EmbedOverrides, {
				formId,
				attributes: {
					overrideActions: true,
					actions: legacyActions.map( ( action ) => ( {
						...action,
					} ) ),
					redirectUrl: '/unrelated-change/',
				},
				setAttributes: jest.fn(),
			} )
		);

		expect( view.container.querySelector( '.pwforms-actions__card' ) ).toBe(
			firstCard
		);
		expect( randomUuid ).toHaveBeenCalledTimes( 1 );

		view.rerender(
			React.createElement( EmbedOverrides, {
				formId: nextFormId(),
				attributes: {
					overrideActions: true,
					actions: legacyActions.map( ( action ) => ( {
						...action,
					} ) ),
				},
				setAttributes: jest.fn(),
			} )
		);
		await act( async () => {
			await Promise.resolve();
			await Promise.resolve();
		} );
		expect( randomUuid ).toHaveBeenCalledTimes( 1 );
		randomUuid.mockRestore();
		view.unmount();
	} );

	it( 'keeps an explicitly empty action override empty', async () => {
		const { container, unmount } = render(
			React.createElement( EmbedOverrides, {
				formId: nextFormId(),
				attributes: { overrideActions: true, actions: [] },
				setAttributes: jest.fn(),
			} )
		);

		await openModal( container );
		act( () => buttonByText( container, 'Actions' ).click() );

		expect(
			container.querySelectorAll( '.pwforms-actions__card' )
		).toHaveLength( 0 );
		expect( container.textContent ).not.toContain( 'Email action 1 of 1' );
		unmount();
	} );

	it( 'with an override ON the bound control shows the BLOCK value (not the seed)', async () => {
		const { container, unmount } = render(
			React.createElement( EmbedOverrides, {
				formId: nextFormId(),
				attributes: {
					overrideLabelPosition: true,
					labelPosition: 'top',
				},
				setAttributes: jest.fn(),
			} )
		);

		await openModal( container );

		const control = markers( container, 'ToggleGroupControl' )[ 0 ];
		expect( control.getAttribute( 'data-value' ) ).toBe( 'top' );
		unmount();
	} );

	it( 'turning OFF an override reverts to inheriting (flag false, no value write)', async () => {
		const setAttributes = jest.fn();
		const { container, unmount } = render(
			React.createElement( EmbedOverrides, {
				formId: nextFormId(),
				attributes: {
					overrideLabelPosition: true,
					labelPosition: 'top',
				},
				setAttributes,
			} )
		);

		await openModal( container );
		await click( toggleByLabel( container, 'Override form default' ) );

		expect( setAttributes ).toHaveBeenCalledWith( {
			overrideLabelPosition: false,
		} );
		unmount();
	} );
} );
