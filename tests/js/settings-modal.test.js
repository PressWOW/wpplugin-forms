/**
 * PressWOW Forms settings modal (UX-C) component tests.
 *
 * The @wordpress/* packages are webpack externals at build time, so they are
 * not installed for Jest. We mock them to render inspectable host elements and
 * capture editPost calls, then assert that public WordPress components produce
 * accessible automatic vertical tabs, narrow Navigator screens, and the
 * expected post-meta writes. The Reply-To select lists only email fields from
 * a mixed field set, and controls carry the `__next` flags.
 *
 * @package
 */

const React = require( 'react' );
const { createRoot } = require( 'react-dom/client' );
const { act } = require( 'react' );

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

// Captured by the @wordpress/data mock so tests can assert meta writes.
const mockEditPost = jest.fn();
const mockRegisteredPlugins = [];
const mockApiFetch = jest.fn();
let mockIsLargeViewport = true;

// Mixed field set used by the @wordpress/data mock: one email field + one text
// field. The modal sends these descriptors to the mocked server endpoint.
const mockBlocks = [
	{
		name: 'pwforms/textfield',
		attributes: { label: 'Email Address', inputType: 'email' },
		innerBlocks: [],
	},
	{
		name: 'pwforms/textfield',
		attributes: { label: 'Full Name', inputType: 'text' },
		innerBlocks: [],
	},
];

// Editor config the modal reads at import time.
window.pwformsEditorConfig = {
	formPostType: 'pwforms_form',
	metaKeys: {
		redirectUrl: '_pwforms_redirect_url',
		recipientEmail: '_pwforms_recipient_email',
		emailSubject: '_pwforms_email_subject',
		labelPosition: '_pwforms_label_position',
		fromName: '_pwforms_from_name',
		replyToField: '_pwforms_reply_to_field',
		actions: '_pwforms_actions',
	},
	siteAdminEmail: 'admin@example.com',
	defaultSubject: 'New submission',
	actionTypes: {
		email: {
			type: 'email',
			label: 'Email',
			icon: 'email-alt',
			defaults: { to: '', subject: '', fromName: '', replyToField: '' },
			controls: [
				{ key: 'to', type: 'text', label: 'To', placeholders: true },
				{
					key: 'subject',
					type: 'text',
					label: 'Subject',
					placeholders: true,
				},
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
		webhook: {
			type: 'webhook',
			label: 'Webhook',
			icon: 'rest-api',
			defaults: { url: '' },
			controls: [
				{
					key: 'url',
					type: 'textarea',
					label: 'URL',
					placeholders: true,
				},
			],
			outputs: {},
		},
		'fixture-ai': {
			type: 'fixture-ai',
			label: 'Fixture AI',
			icon: 'superhero',
			defaults: { prompt: '', outputField: 'Sentiment' },
			controls: [
				{
					key: 'prompt',
					type: 'textarea',
					label: 'Prompt',
					placeholders: true,
				},
				{
					key: 'outputField',
					type: 'output_name',
					label: 'Output field',
				},
			],
			outputs: {
				result: { nameSetting: 'outputField', type: 'string' },
			},
		},
	},
};

// jest.mock factories may only reference mock-prefixed out-of-scope vars.
const mockControl = ( name, props ) => {
	const react = require( 'react' );
	return react.createElement(
		'div',
		{
			ref: props.ref,
			'data-marker': name,
			'data-label': props.label,
			'data-value':
				props.value !== undefined ? props.value : props.selected,
			// Flag smoke: surface the __next migration flags for assertions.
			'data-next40': props.__next40pxDefaultSize ? '1' : '0',
			'data-nomargin': props.__nextHasNoMarginBottom ? '1' : '0',
			// Surface SelectControl options so the Reply-To filter is testable.
			'data-options':
				name === 'SelectControl' && Array.isArray( props.options )
					? JSON.stringify( props.options.map( ( o ) => o.value ) )
					: undefined,
		},
		props.label,
		typeof props.onChange === 'function'
			? react.createElement(
					'button',
					{
						type: 'button',
						'data-change': props.label,
						onClick: () =>
							props.onChange(
								name === 'SelectControl' && props.options?.[ 1 ]
									? props.options[ 1 ].value
									: 'CHANGED'
							),
					},
					'change'
			  )
			: null
	);
};

const mockNavigatorContext = React.createContext( null );
const mockNavigator = ( props ) => {
	const react = require( 'react' );
	const [ path, setPath ] = react.useState( props.initialPath );
	return react.createElement(
		mockNavigatorContext.Provider,
		{ value: { path, setPath } },
		react.createElement(
			'div',
			{ 'data-marker': 'Navigator', className: props.className },
			props.children
		)
	);
};
mockNavigator.Screen = ( props ) => {
	const react = require( 'react' );
	const navigator = react.useContext( mockNavigatorContext );
	return navigator.path === props.path
		? react.createElement(
				'div',
				{ 'data-marker': 'NavigatorScreen', 'data-path': props.path },
				props.children
		  )
		: null;
};
mockNavigator.Button = ( props ) => {
	const react = require( 'react' );
	const navigator = react.useContext( mockNavigatorContext );
	return react.createElement(
		'button',
		{
			type: 'button',
			className: props.className,
			'data-path': props.path,
			onClick: ( event ) => {
				props.onClick?.( event );
				navigator.setPath( props.path );
			},
		},
		props.children
	);
};
mockNavigator.BackButton = React.forwardRef( ( props, ref ) => {
	const react = require( 'react' );
	const navigator = react.useContext( mockNavigatorContext );
	return react.createElement(
		'button',
		{
			ref,
			type: 'button',
			className: props.className,
			'aria-label': props.label,
			onClick: ( event ) => {
				props.onClick?.( event );
				navigator.setPath( '/' );
			},
		},
		props.children || props.label
	);
} );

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
						onKeyDown: props.onKeyDown,
						className: props.className,
						id: props.id,
						role: props.role,
						'aria-controls': props[ 'aria-controls' ],
						'aria-selected': props[ 'aria-selected' ],
						'aria-label': props.label,
						'aria-haspopup': props[ 'aria-haspopup' ],
						tabIndex: props.tabIndex,
						'data-variant': props.variant,
						'data-next40': props.__next40pxDefaultSize ? '1' : '0',
					},
					props.children || props.label
				)
			),
			Card: ( props ) =>
				react.createElement(
					'div',
					{ 'data-marker': 'Card', className: props.className },
					props.children
				),
			CardBody: ( props ) =>
				react.createElement(
					'div',
					{ 'data-marker': 'CardBody', className: props.className },
					props.children
				),
			CardHeader: ( props ) =>
				react.createElement(
					'div',
					{ 'data-marker': 'CardHeader', className: props.className },
					props.children
				),
			FlexItem: ( props ) =>
				react.createElement(
					'div',
					{ 'data-marker': 'FlexItem' },
					props.children
				),
			Icon: ( props ) =>
				react.createElement(
					'span',
					{ 'data-marker': 'Icon' },
					props.icon
				),
			DropdownMenu: ( props ) =>
				react.createElement(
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
				),
			Modal: ( props ) =>
				react.createElement(
					'div',
					{
						'data-marker': 'Modal',
						'data-size': props.size,
						'data-title': props.title,
					},
					props.children
				),
			Notice: ( props ) =>
				react.createElement(
					'div',
					{ 'data-marker': 'Notice', 'data-status': props.status },
					props.children
				),
			Spinner: () =>
				react.createElement( 'div', { 'data-marker': 'Spinner' } ),
			Navigator: mockNavigator,
			SelectControl: ( p ) => mockControl( 'SelectControl', p ),
			TextControl: react.forwardRef( ( p, ref ) =>
				mockControl( 'TextControl', { ...p, ref } )
			),
			TextareaControl: react.forwardRef( ( p, ref ) =>
				mockControl( 'TextareaControl', { ...p, ref } )
			),
			// BaseControl just renders its label + children; useBaseControlProps
			// returns a label-carrying props pair so the inner URLInput receives
			// a `data-label` we can assert on.
			BaseControl: ( p ) =>
				react.createElement(
					'div',
					{ 'data-marker': 'BaseControl', 'data-label': p.label },
					p.label,
					p.children
				),
			useBaseControlProps: ( p ) => ( {
				baseControlProps: { label: p.label, help: p.help },
				controlProps: { label: p.label },
			} ),
			__experimentalVStack: ( p ) =>
				react.createElement(
					'div',
					{
						'data-marker': 'VStack',
						'data-spacing': p.spacing,
						className: p.className,
					},
					p.children
				),
			__experimentalHStack: ( p ) =>
				react.createElement(
					'div',
					{ 'data-marker': 'HStack', className: p.className },
					p.children
				),
			__experimentalItem: ( p ) =>
				react.createElement( 'div', p, p.children ),
			__experimentalItemGroup: ( p ) =>
				react.createElement(
					'div',
					{ 'data-marker': 'ItemGroup', className: p.className },
					p.children
				),
			__experimentalText: ( p ) =>
				react.createElement(
					'span',
					{ 'data-size': p.size },
					p.children
				),
			__experimentalTruncate: ( p ) =>
				react.createElement(
					'span',
					{ 'data-marker': 'Truncate' },
					p.children
				),
			// Render each option as a button so the Actions type switcher can be
			// exercised (Email ↔ Webhook) AND expose data-label/value for the
			// GeneralSection assertions.
			__experimentalToggleGroupControl: ( p ) => {
				const options = react.Children.toArray( p.children );
				return react.createElement(
					'div',
					{
						'data-marker': 'ToggleGroupControl',
						'data-label': p.label,
						'data-value': p.value,
					},
					options.map( ( child ) =>
						react.createElement(
							'button',
							{
								key: child.props.value,
								type: 'button',
								'data-tgc-value': child.props.value,
								onClick: () => p.onChange( child.props.value ),
							},
							child.props.label
						)
					)
				);
			},
			__experimentalToggleGroupControlOption: ( p ) =>
				require( 'react' ).createElement(
					'span',
					{ 'data-tgc-option': p.value },
					p.label
				),
		};
	},
	{ virtual: true }
);
jest.mock( '@wordpress/api-fetch', () => mockApiFetch, { virtual: true } );
jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ), {
	virtual: true,
} );

jest.mock(
	'@wordpress/data',
	() => ( {
		useDispatch: () => ( { editPost: mockEditPost } ),
		useSelect: ( fn ) =>
			fn( ( store ) => {
				if ( store === 'core/editor' ) {
					return {
						getCurrentPostType: () => 'pwforms_form',
						getEditedPostAttribute: () => ( {
							_pwforms_recipient_email: 'seed@example.com',
						} ),
					};
				}
				if ( store === 'core/block-editor' ) {
					return { getBlocks: () => mockBlocks };
				}
				return {};
			} ),
	} ),
	{ virtual: true }
);

jest.mock(
	'@wordpress/editor',
	() => ( {
		PluginPostStatusInfo: ( props ) =>
			require( 'react' ).createElement(
				'div',
				{
					'data-marker': 'PluginPostStatusInfo',
					className: props.className,
				},
				props.children
			),
	} ),
	{ virtual: true }
);
jest.mock(
	'@wordpress/compose',
	() => ( { useViewportMatch: () => mockIsLargeViewport } ),
	{ virtual: true }
);
// URLInput (point 4) renders just the input; mock it as an inspectable control so
// the Confirmation tab can be asserted to use it for the Redirect URL.
jest.mock(
	'@wordpress/block-editor',
	() => {
		const react = require( 'react' );
		return {
			URLInput: ( p ) =>
				react.createElement(
					'span',
					{ 'data-marker': 'URLInput-wrap' },
					react.createElement( 'input', {
						'data-marker': 'URLInput',
						'data-label': p.label,
						type: 'text',
						value: p.value || '',
						readOnly: true,
					} ),
					react.createElement(
						'button',
						{
							type: 'button',
							'data-change': 'URLInput',
							onClick: () => p.onChange( 'CHANGED' ),
						},
						'change'
					)
				),
		};
	},
	{ virtual: true }
);
jest.mock(
	'@wordpress/element',
	() => {
		const react = require( 'react' );
		return {
			...react,
			useCallback: react.useCallback,
			useMemo: react.useMemo,
			useState: react.useState,
		};
	},
	{ virtual: true }
);
jest.mock(
	'@wordpress/i18n',
	() => ( {
		__: ( text ) => text,
		sprintf: ( format, ...values ) =>
			values.reduce(
				( output, value, index ) =>
					output
						.replace( `%${ index + 1 }$s`, value )
						.replace( `%${ index + 1 }$d`, value )
						.replace( '%s', value ),
				format
			),
		isRTL: () => false,
	} ),
	{ virtual: true }
);
jest.mock(
	'@wordpress/plugins',
	() => ( {
		registerPlugin: ( name, settings ) => {
			mockRegisteredPlugins.push( { name, settings } );
		},
	} ),
	{ virtual: true }
);

const {
	SettingsModalBody,
	FormSettings,
	useSections,
} = require( '../../src/js/editor/settings/FormSettingsModal' );

// A tiny harness that builds sections from a meta object + spy and renders the
// modal body, mirroring how FormSettings wires them.
const Harness = ( {
	meta,
	setMeta,
	fieldOptions = [],
	fieldsLoading = false,
	fieldsError = false,
} ) => {
	const sections = useSections(
		meta,
		setMeta,
		fieldOptions,
		fieldsLoading,
		fieldsError
	);
	return React.createElement( SettingsModalBody, { sections } );
};

const renderComponent = ( element ) => {
	const container = document.createElement( 'div' );
	document.body.appendChild( container );
	const root = createRoot( container );
	act( () => {
		root.render( element );
	} );
	return {
		container,
		rerender: ( next ) =>
			act( () => {
				root.render( next );
			} ),
		unmount: () =>
			act( () => {
				root.unmount();
				container.remove();
			} ),
	};
};

const renderBody = (
	meta,
	setMeta,
	fieldOptions,
	fieldsLoading,
	fieldsError
) =>
	renderComponent(
		React.createElement( Harness, {
			meta,
			setMeta,
			fieldOptions,
			fieldsLoading,
			fieldsError,
		} )
	);

const findTab = ( container, label ) =>
	Array.from( container.querySelectorAll( '[role="tab"]' ) ).find(
		( t ) => t.textContent === label
	);

describe( 'FormSettingsModal', () => {
	beforeEach( () => {
		mockApiFetch.mockReset();
		mockApiFetch.mockResolvedValue( { fields: [] } );
		mockEditPost.mockClear();
	} );

	afterEach( () => {
		mockIsLargeViewport = true;
	} );

	it( 'registers the pwforms-settings plugin', () => {
		expect(
			mockRegisteredPlugins.some( ( p ) => p.name === 'pwforms-settings' )
		).toBe( true );
	} );

	it( 'renders public-component automatic vertical tabs with complete relationships', () => {
		const { container, unmount } = renderBody( {}, jest.fn() );

		const tablist = container.querySelector( '[role="tablist"]' );
		expect( tablist.getAttribute( 'aria-orientation' ) ).toBe( 'vertical' );

		const tabs = container.querySelectorAll( '[role="tab"]' );
		expect( Array.from( tabs ).map( ( t ) => t.textContent ) ).toEqual( [
			'General',
			'Actions',
			'Confirmation',
		] );
		expect( tabs[ 0 ].getAttribute( 'aria-selected' ) ).toBe( 'true' );
		expect( tabs[ 0 ].tabIndex ).toBe( 0 );
		expect( tabs[ 1 ].tabIndex ).toBe( -1 );
		const panel = container.querySelector( '[role="tabpanel"]' );
		expect( panel.hasAttribute( 'tabindex' ) ).toBe( false );
		expect( tabs[ 0 ].getAttribute( 'aria-controls' ) ).toBe( panel.id );
		expect( panel.getAttribute( 'aria-labelledby' ) ).toBe( tabs[ 0 ].id );
		expect(
			panel.querySelector( 'fieldset.preferences-modal__section' )
		).not.toBeNull();

		unmount();
	} );

	it( 'opens on General and shows its detail panel', () => {
		const { container, unmount } = renderBody( {}, jest.fn() );

		expect(
			container.querySelector( '.preferences-modal__section-title' )
				.textContent
		).toBe( 'General' );

		unmount();
	} );

	it( 'uses Navigator category and detail screens below the medium breakpoint', () => {
		mockIsLargeViewport = false;
		const { container, unmount } = renderBody( {}, jest.fn() );

		expect(
			container.querySelector( '[data-marker="Navigator"]' )
		).not.toBeNull();
		expect( container.querySelector( '[role="tablist"]' ) ).toBeNull();
		expect( container.querySelector( '[data-path="/"]' ) ).not.toBeNull();

		const actions = container.querySelector(
			'button[data-path="/actions"]'
		);
		act( () => {
			actions.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
		} );

		expect(
			container.querySelector( '.preferences-modal__section-title' )
				.textContent
		).toBe( 'Actions' );
		const back = Array.from( container.querySelectorAll( 'button' ) ).find(
			( button ) => button.textContent === 'Back'
		);
		expect( back ).toBeDefined();

		act( () => {
			back.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
		} );
		expect(
			container.querySelector( 'button[data-path="/confirmation"]' )
		).not.toBeNull();

		unmount();
	} );

	it( 'renders the supported post-status fill and its Core-style dialog button', () => {
		const { container, unmount } = renderComponent(
			React.createElement( FormSettings )
		);
		const panel = container.querySelector(
			'[data-marker="PluginPostStatusInfo"]'
		);

		const openButton = Array.from(
			panel.querySelectorAll( 'button' )
		).find( ( button ) => button.textContent === 'Form settings' );
		expect( openButton.getAttribute( 'aria-haspopup' ) ).toBe( 'dialog' );
		expect( openButton.getAttribute( 'data-variant' ) ).toBeNull();
		expect( openButton.getAttribute( 'data-next40' ) ).toBe( '1' );

		act( () => {
			openButton.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
		} );
		expect(
			container
				.querySelector( '[data-marker="Modal"]' )
				.getAttribute( 'data-title' )
		).toBe( 'Form settings' );

		unmount();
	} );

	it( 'swaps the detail pane to the Actions section when its tab is selected', () => {
		const { container, unmount } = renderBody( {}, jest.fn() );

		const tab = findTab( container, 'Actions' );
		act( () => {
			tab.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
		} );

		expect(
			container.querySelector( '.preferences-modal__section-title' )
				.textContent
		).toBe( 'Actions' );
		expect( tab.getAttribute( 'aria-selected' ) ).toBe( 'true' );
		// The Actions list is rendered.
		expect( container.querySelector( '.pwforms-actions' ) ).not.toBeNull();

		unmount();
	} );

	it( 'shows the seeded admin-email action when the actions meta is empty', () => {
		// Empty meta → the section seeds ONE email action to the site admin
		// (config.siteAdminEmail), mirroring Action_Resolver's server default.
		const { container, unmount } = renderBody( {}, jest.fn() );

		act( () => {
			findTab( container, 'Actions' ).dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
		} );

		// Exactly one card, and its To field carries the admin email default.
		expect(
			container.querySelectorAll( '.pwforms-actions__card' ).length
		).toBe( 1 );
		const to = Array.from(
			container.querySelectorAll( '[data-marker="TextControl"]' )
		).find( ( el ) => el.getAttribute( 'data-label' ) === 'To' );
		expect( to.getAttribute( 'data-value' ) ).toBe( 'admin@example.com' );

		unmount();
	} );

	it( 'reads a stored actions array into the cards', () => {
		const { container, unmount } = renderBody(
			{
				_pwforms_actions: [
					{ type: 'email', to: 'stored@example.com' },
					{ type: 'webhook', url: 'https://hook/' },
				],
			},
			jest.fn()
		);

		act( () => {
			findTab( container, 'Actions' ).dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
		} );

		expect(
			container.querySelectorAll( '.pwforms-actions__card' ).length
		).toBe( 2 );
		// First card (email) reads its stored To value; second is a webhook URL.
		const to = Array.from(
			container.querySelectorAll( '[data-marker="TextControl"]' )
		).find( ( el ) => el.getAttribute( 'data-label' ) === 'To' );
		expect( to.getAttribute( 'data-value' ) ).toBe( 'stored@example.com' );
		const url = Array.from(
			container.querySelectorAll( '[data-marker="TextareaControl"]' )
		).find( ( el ) => el.getAttribute( 'data-label' ) === 'URL' );
		expect( url.getAttribute( 'data-value' ) ).toBe( 'https://hook/' );

		unmount();
	} );

	it( 'Add action writes a new email action to the _pwforms_actions meta', () => {
		const setMeta = jest.fn();
		// Start with one stored webhook so the appended array is deterministic.
		const { container, unmount } = renderBody(
			{ _pwforms_actions: [ { type: 'webhook', url: '' } ] },
			setMeta
		);

		act( () => {
			findTab( container, 'Actions' ).dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
		} );

		const addBtn = container.querySelector(
			'button[data-dropdown-action="Email"]'
		);
		act( () => {
			addBtn.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
		} );

		expect( setMeta ).toHaveBeenCalledWith( '_pwforms_actions', [
			expect.objectContaining( {
				type: 'webhook',
				settings: { url: '' },
			} ),
			expect.objectContaining( {
				type: 'email',
				settings: {
					to: '',
					subject: '',
					fromName: '',
					replyToField: '',
				},
			} ),
		] );

		unmount();
	} );

	it( 'Actions input controls omit deprecated __next migration flags', () => {
		const { container, unmount } = renderBody( {}, jest.fn() );

		act( () => {
			findTab( container, 'Actions' ).dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
		} );

		const controls = container.querySelectorAll(
			'[data-marker="TextControl"], [data-marker="SelectControl"]'
		);
		expect( controls.length ).toBeGreaterThan( 0 );
		controls.forEach( ( el ) => {
			expect( el.getAttribute( 'data-next40' ) ).toBe( '0' );
			expect( el.getAttribute( 'data-nomargin' ) ).toBe( '0' );
		} );

		unmount();
	} );

	it( 'Reply-To uses only exact server-returned email keys', async () => {
		mockApiFetch.mockResolvedValueOnce( {
			fields: [
				{
					key: 'server-email-key',
					name: 'pwforms/textfield',
					label: 'Email Address',
					inputType: 'email',
				},
				{
					key: 'server-name-key',
					name: 'pwforms/textfield',
					label: 'Full Name',
					inputType: 'text',
				},
			],
		} );
		// Render the full FormSettings so it sends the mixed editor fields to the
		// authoritative endpoint.
		const { container, unmount } = renderComponent(
			React.createElement( FormSettings )
		);
		const openBtn = Array.from(
			container.querySelectorAll( 'button' )
		).find( ( button ) => button.textContent === 'Form settings' );
		act( () => openBtn.click() );
		await act( async () => {
			await Promise.resolve();
			await Promise.resolve();
		} );

		// Go to Actions, where the per-email Reply-To select lives.
		act( () => {
			findTab( container, 'Actions' ).dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
		} );

		const replyTo = Array.from(
			container.querySelectorAll( '[data-marker="SelectControl"]' )
		).find(
			( el ) => el.getAttribute( 'data-label' ) === 'Reply-To field'
		);
		const optionValues = JSON.parse(
			replyTo.getAttribute( 'data-options' )
		);

		expect( mockApiFetch ).toHaveBeenCalledWith( {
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
		expect( optionValues ).toEqual( [ '', 'server-email-key' ] );

		act( () => {
			container
				.querySelector( 'button[data-change="Reply-To field"]' )
				.dispatchEvent(
					new window.MouseEvent( 'click', { bubbles: true } )
				);
		} );
		expect( mockEditPost ).toHaveBeenCalledWith( {
			meta: expect.objectContaining( {
				_pwforms_actions: expect.arrayContaining( [
					expect.objectContaining( {
						settings: expect.objectContaining( {
							replyToField: 'server-email-key',
						} ),
					} ),
				] ),
			} ),
		} );

		unmount();
	} );

	it( 'shows loading and error states without exposing fallback Reply-To keys', async () => {
		let rejectRequest;
		mockApiFetch.mockReturnValueOnce(
			new Promise( ( resolve, reject ) => {
				rejectRequest = reject;
			} )
		);
		const { container, unmount } = renderComponent(
			React.createElement( FormSettings )
		);

		const openBtn = Array.from(
			container.querySelectorAll( 'button' )
		).find( ( button ) => button.textContent === 'Form settings' );
		act( () => openBtn.click() );
		act( () => findTab( container, 'Actions' ).click() );
		expect(
			container.querySelector( '[data-marker="Spinner"]' )
		).not.toBeNull();

		await act( async () => {
			rejectRequest( new Error( 'offline' ) );
			await Promise.resolve();
		} );
		expect(
			container.querySelector( '[data-marker="Notice"]' )
		).not.toBeNull();
		const replyTo = Array.from(
			container.querySelectorAll( '[data-marker="SelectControl"]' )
		).find(
			( element ) =>
				element.getAttribute( 'data-label' ) === 'Reply-To field'
		);
		expect( JSON.parse( replyTo.getAttribute( 'data-options' ) ) ).toEqual(
			[ '' ]
		);
		unmount();
	} );

	it( 'keeps earlier provider outputs available beside a descriptor warning', () => {
		const { container, unmount } = renderBody(
			{
				_pwforms_actions: [
					{
						id: '11111111-1111-4111-8111-111111111111',
						type: 'fixture-ai',
						settings: {
							prompt: '',
							outputField: 'Sentiment',
						},
					},
					{
						id: '22222222-2222-4222-8222-222222222222',
						type: 'email',
						settings: {
							to: '',
							subject: '',
							fromName: '',
							replyToField: '',
						},
					},
				],
			},
			jest.fn(),
			[],
			false,
			true
		);
		act( () => findTab( container, 'Actions' ).click() );
		expect(
			container.querySelector( '[data-marker="Notice"]' )
		).not.toBeNull();
		const secondCard = container.querySelectorAll(
			'.pwforms-actions__card'
		)[ 1 ];
		expect(
			secondCard.querySelector(
				'[data-dropdown-action="Sentiment — from Fixture AI"]'
			)
		).not.toBeNull();
		unmount();
	} );

	it( 'requests fresh server keys after an unsaved field rename', async () => {
		let resolveRenamed;
		mockApiFetch
			.mockResolvedValueOnce( {
				fields: [
					{
						key: 'server-old-email',
						name: 'pwforms/textfield',
						label: 'Email Address',
						inputType: 'email',
					},
					{
						key: 'server-name',
						name: 'pwforms/textfield',
						label: 'Full Name',
						inputType: 'text',
					},
				],
			} )
			.mockReturnValueOnce(
				new Promise( ( resolve ) => {
					resolveRenamed = resolve;
				} )
			);
		const view = renderComponent( React.createElement( FormSettings ) );
		const openBtn = Array.from(
			view.container.querySelectorAll( 'button' )
		).find( ( button ) => button.textContent === 'Form settings' );
		act( () => openBtn.click() );
		await act( async () => {
			await Promise.resolve();
			await Promise.resolve();
		} );
		act( () => findTab( view.container, 'Actions' ).click() );

		mockBlocks[ 0 ].attributes.label = 'Renamed email';
		view.rerender( React.createElement( FormSettings ) );
		expect(
			view.container.querySelector( '[data-marker="Spinner"]' )
		).not.toBeNull();
		const loadingReplyTo = Array.from(
			view.container.querySelectorAll( '[data-marker="SelectControl"]' )
		).find(
			( element ) =>
				element.getAttribute( 'data-label' ) === 'Reply-To field'
		);
		expect(
			JSON.parse( loadingReplyTo.getAttribute( 'data-options' ) )
		).toEqual( [ '' ] );
		await act( async () => {
			resolveRenamed( {
				fields: [
					{
						key: 'server-renamed-email',
						name: 'pwforms/textfield',
						label: 'Renamed email',
						inputType: 'email',
					},
					{
						key: 'server-name',
						name: 'pwforms/textfield',
						label: 'Full Name',
						inputType: 'text',
					},
				],
			} );
			await Promise.resolve();
			await Promise.resolve();
		} );

		expect( mockApiFetch ).toHaveBeenLastCalledWith(
			expect.objectContaining( {
				data: expect.objectContaining( {
					fields: expect.arrayContaining( [
						expect.objectContaining( { label: 'Renamed email' } ),
					] ),
				} ),
			} )
		);
		const replyTo = Array.from(
			view.container.querySelectorAll( '[data-marker="SelectControl"]' )
		).find(
			( element ) =>
				element.getAttribute( 'data-label' ) === 'Reply-To field'
		);
		expect( JSON.parse( replyTo.getAttribute( 'data-options' ) ) ).toEqual(
			[ '', 'server-renamed-email' ]
		);

		mockBlocks[ 0 ].attributes.label = 'Email Address';
		view.unmount();
	} );

	it( 'Confirmation tab shows ONLY the redirect URL via URLInput (points 3 + 4)', () => {
		const setMeta = jest.fn();
		const { container, unmount } = renderBody(
			{ _pwforms_redirect_url: '/thanks/' },
			setMeta
		);

		act( () => {
			findTab( container, 'Confirmation' ).dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
		} );

		// The redirect URL uses URLInput (suggestions + free text), wrapped in a
		// BaseControl labelled "Redirect URL", and reads its meta value.
		const urlInput = container.querySelector( '[data-marker="URLInput"]' );
		expect( urlInput ).not.toBeNull();
		expect( urlInput.getAttribute( 'data-label' ) ).toBe( 'Redirect URL' );
		expect( urlInput.value ).toBe( '/thanks/' );

		// No confirmation-MODE toggle and no success-MESSAGE textarea remain.
		const toggles = Array.from(
			container.querySelectorAll( '[data-marker="ToggleGroupControl"]' )
		);
		expect(
			toggles.some(
				( t ) => t.getAttribute( 'data-label' ) === 'After submit'
			)
		).toBe( false );
		expect(
			container.querySelector( '[data-marker="TextareaControl"]' )
		).toBeNull();

		// Editing the URL writes the redirect-URL meta key.
		const urlChange = container.querySelector(
			'button[data-change="URLInput"]'
		);
		act( () => {
			urlChange.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
		} );
		expect( setMeta ).toHaveBeenCalledWith(
			'_pwforms_redirect_url',
			'CHANGED'
		);

		unmount();
	} );
} );
