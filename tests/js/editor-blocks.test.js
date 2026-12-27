/**
 * PressWOW Forms editor block-registration contract tests (W6).
 *
 * Imports the real editor entry with the @wordpress/* packages mocked (they are
 * webpack externals at build time, so they are not installed for Jest). The
 * mocks capture every registerBlockType call so we can assert the transforms
 * the UX-parity work adds, and let us execute the pwforms/form `edit` to prove
 * it renders the core Placeholder picker and guards apiFetch in preview mode.
 *
 * @package
 */

const React = require( 'react' );
const pageBlockMetadata = require( '../../blocks/page/block.json' );
const buttonsBlockMetadata = require( '../../blocks/buttons/block.json' );

// React 18 requires this flag for act() in a non-RTL environment.
globalThis.IS_REACT_ACT_ENVIRONMENT = true;

// jest.mock factories may only reference `mock`-prefixed out-of-scope vars.
const mockRegisteredBlocks = {};
const mockRegisteredVariations = [];
const mockRegisteredPlugins = [];
const mockRegisteredFilters = [];
const mockCreateBlock = jest.fn(
	( name, attributes = {}, innerBlocks = [] ) => ( {
		name,
		attributes,
		innerBlocks,
	} )
);
const mockInsertBlockDispatcher = jest.fn();
let mockWasBlockJustInserted = false;
let mockInnerBlocksProps = null;
let mockPaginationContext = null;
const mockApiFetch = jest.fn( () => Promise.resolve( [] ) );

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ), {
	virtual: true,
} );
jest.mock(
	'@wordpress/icons',
	() => ( {
		chevronDown: 'chevron-down',
		chevronUp: 'chevron-up',
		trash: 'trash',
	} ),
	{ virtual: true }
);

const mockMarker = ( name ) => {
	const component = ( props ) =>
		React.createElement( name, props, props.children );
	component.displayName = name;
	return component;
};

const mockDisabledContext = React.createContext( false );
const mockDisabled = mockMarker( 'Disabled' );
mockDisabled.Context = mockDisabledContext;

jest.mock(
	'@wordpress/blocks',
	() => ( {
		registerBlockType: ( name, settings ) => {
			mockRegisteredBlocks[ name ] = settings;
		},
		registerBlockVariation: ( blockName, variation ) => {
			mockRegisteredVariations.push( { blockName, variation } );
		},
		createBlock: ( ...args ) => mockCreateBlock( ...args ),
	} ),
	{ virtual: true }
);

// Toggled per-test to simulate the Site Editor (function present) vs the post
// editor (undefined). Read by the @wordpress/block-editor getSettings mock.
let mockOnNavigateToEntityRecord;
// Drives the `core/editor` getCurrentPostType() the group->page transform's
// isMatch reads. Flipped per-test to assert the form-CPT scoping gate.
let mockCurrentPostType = 'pwforms_form';
let mockFormLabelPosition = 'left';

jest.mock(
	'@wordpress/block-editor',
	() => {
		const react = require( 'react' );
		const marker = ( name ) => {
			const component = ( props ) =>
				react.createElement(
					'div',
					{
						'data-marker': name,
						className: props && props.className,
						'data-value': props && props.value,
						id: props && props.id,
						'aria-describedby': props && props[ 'aria-describedby' ],
						'aria-invalid': props && props[ 'aria-invalid' ],
					},
					props && props.children
				);
			component.displayName = name;
			return component;
		};
		return {
			BlockControls: marker( 'BlockControls' ),
			InnerBlocks: Object.assign(
				( props ) => {
					mockInnerBlocksProps = props;
					return react.createElement( 'div', {
						'data-marker': 'InnerBlocks',
					} );
				},
				{
					Content: () => null,
					ButtonBlockAppender: () => null,
				}
			),
			InspectorControls: ( props ) =>
				react.createElement(
					'div',
					{
						'data-marker': 'InspectorControls',
						'data-group': props && props.group,
					},
					props.children
				),
			RichText: marker( 'RichText' ),
			store: 'core/block-editor',
			useBlockProps: ( props = {} ) => props,
		};
	},
	{ virtual: true }
);

jest.mock(
	'@wordpress/components',
	() => {
		const react = require( 'react' );
		// Render a lowercase host element tagged with the component name so the
		// rendered DOM is inspectable without triggering React casing / unknown
		// prop warnings (which @wordpress/jest-console treats as failures).
		const marker = ( name ) => {
			const component = ( props ) =>
				react.createElement(
					'div',
					{
						'data-marker': name,
						// Forward className so tests can scope to a specific
						// component instance (e.g. the option-editor Card).
						className:
							props && props.className
								? props.className
								: undefined,
						// Surface the control label so tests can assert which
						// controls are (not) rendered in an Inspector.
						'data-label':
							props && props.label
								? String( props.label )
								: undefined,
						'data-title':
							props && props.title
								? String( props.title )
								: undefined,
						'data-initial-open':
							props && props.initialOpen === true
								? 'true'
								: props && props.initialOpen === false
								? 'false'
								: undefined,
						'data-value':
							props && props.value !== undefined
								? String( props.value )
								: undefined,
						'data-options':
							props && Array.isArray( props.options )
								? JSON.stringify( props.options )
								: undefined,
						onChange: props && props.onChange,
						// Surface the `__next*` migration flags so tests can
						// assert every control opted in to the 40px size + the
						// no-margin-bottom migration.
						'data-next40':
							props && props.__next40pxDefaultSize
								? 'true'
								: undefined,
						'data-next-no-margin':
							props && props.__nextHasNoMarginBottom
								? 'true'
								: undefined,
					},
					props && props.children
				);
			component.displayName = name;
			return component;
		};
		// Clickable variants render real interactive elements so onClick fires
		// and href is a valid DOM attribute (no jest-console warnings).
		const clickable = ( name, tag ) => {
			const component = react.forwardRef( ( props, ref ) =>
				react.createElement(
					tag,
					{
						ref,
						'data-marker': name,
						// Forward className so tests can scope to a specific button
						// (e.g. the options-table Add button).
						className:
							props && props.className
								? props.className
								: undefined,
						'data-label':
							props && props.label
								? String( props.label )
								: undefined,
						disabled: props && props.disabled ? true : undefined,
						href: tag === 'a' ? props && props.href : undefined,
						onClick: props && props.onClick,
						'aria-haspopup': props && props[ 'aria-haspopup' ],
						'aria-label': props && props.label,
						'data-next40':
							props && props.__next40pxDefaultSize
								? 'true'
								: undefined,
						'data-variant': props && props.variant,
					},
					props && props.children
				)
			);
			component.displayName = name;
			return component;
		};
		const refControl = ( name ) => {
			const component = react.forwardRef( ( props, ref ) =>
				react.createElement(
					'div',
					{
						ref,
						id: props?.id,
						'aria-describedby': props?.[ 'aria-describedby' ],
						'aria-invalid': props?.[ 'aria-invalid' ],
						'data-marker': name,
						'data-label': props && props.label,
						'data-value':
							props && props.value !== undefined
								? String( props.value )
								: undefined,
						'data-next40': props?.__next40pxDefaultSize
							? 'true'
							: undefined,
						'data-next-no-margin': props?.__nextHasNoMarginBottom
							? 'true'
							: undefined,
						onChange: props && props.onChange,
					},
					props?.help
				)
			);
			component.displayName = name;
			return component;
		};
		const disabled = marker( 'Disabled' );
		disabled.Context = mockDisabledContext;
		return {
			BaseControl: marker( 'BaseControl' ),
			Button: clickable( 'Button', 'button' ),
			Card: marker( 'Card' ),
			CardBody: marker( 'CardBody' ),
			CardDivider: marker( 'CardDivider' ),
			CardFooter: marker( 'CardFooter' ),
			CheckboxControl: marker( 'CheckboxControl' ),
			Disabled: disabled,
			Dropdown: ( props ) =>
				react.createElement(
					'div',
					{ 'data-marker': 'Dropdown' },
					props.renderToggle( {
						isOpen: true,
						onToggle: () => {},
					} ),
					props.renderContent( { onClose: () => {} } )
				),
			DropdownMenu: ( props ) =>
				react.createElement( 'div', {
					'data-marker': 'DropdownMenu',
					'data-label': props && props.label,
				} ),
			ExternalLink: clickable( 'ExternalLink', 'a' ),
			// Renders the passed `icon` React element so the button action
			// preview glyph is inspectable and no unknown-prop warning fires.
			Icon: ( props ) =>
				react.createElement(
					'div',
					{
						'data-marker': 'Icon',
						className: props && props.className,
					},
					props && props.icon
				),
			Modal: ( props ) =>
				react.createElement(
					'div',
					{
						role: 'dialog',
						className: props.className,
						'aria-label': props.title,
					},
					props.children
				),
			MenuGroup: marker( 'MenuGroup' ),
			MenuItem: clickable( 'MenuItem', 'button' ),
			Notice: marker( 'Notice' ),
			PanelBody: marker( 'PanelBody' ),
			Placeholder: marker( 'Placeholder' ),
			RadioControl: marker( 'RadioControl' ),
			SelectControl: marker( 'SelectControl' ),
			Spinner: marker( 'Spinner' ),
			ToolbarButton: clickable( 'ToolbarButton', 'button' ),
			ToolbarDropdownMenu: marker( 'ToolbarDropdownMenu' ),
			ToolbarGroup: marker( 'ToolbarGroup' ),
			TextControl: refControl( 'TextControl' ),
			TextareaControl: marker( 'TextareaControl' ),
			ToggleControl: marker( 'ToggleControl' ),
			// useBaseControlProps returns the prop bags BaseControl/URLInput
			// spread; the options table only reads baseControlProps, so a passthrough
			// of the label/help is enough to render and assert.
			useBaseControlProps: ( props ) => ( {
				baseControlProps: {
					label: props && props.label,
					help: props && props.help,
				},
				controlProps: {},
			} ),
			// `__experimental*` aliases consumed by index.js (VStack/HStack
			// control-stack primitives + the options-table Grid, aliased in one
			// place there).
			__experimentalGrid: marker( 'Grid' ),
			__experimentalVStack: marker( 'VStack' ),
			__experimentalHStack: marker( 'HStack' ),
			// The button action picker (point 15) is a ToggleGroupControl. The mock
			// renders the label + the option children so tests can assert the
			// Submit/Reset/Next/Previous set, and forwards onChange so an option
			// click writes the action attribute. The option children read the
			// onChange off React context-free: we pass it down via cloneElement.
			__experimentalToggleGroupControl: ( props ) =>
				react.createElement(
					'div',
					{
						'data-marker': 'ToggleGroupControl',
						'data-label': props && props.label,
						'data-value': props && props.value,
						'data-next40':
							props && props.__next40pxDefaultSize
								? 'true'
								: undefined,
						'data-next-no-margin':
							props && props.__nextHasNoMarginBottom
								? 'true'
								: undefined,
					},
					react.Children.map( props && props.children, ( child ) =>
						child
							? react.cloneElement( child, {
									onSelect: props.onChange,
							  } )
							: child
					)
				),
			__experimentalToggleGroupControlOption: ( props ) =>
				react.createElement(
					'button',
					{
						type: 'button',
						'data-marker': 'ToggleGroupControlOption',
						'data-value': props && props.value,
						onClick: () =>
							props &&
							props.onSelect &&
							props.onSelect( props.value ),
					},
					props && props.label
				),
		};
	},
	{ virtual: true }
);

jest.mock(
	'@wordpress/compose',
	() => ( {
		createHigherOrderComponent: ( fn ) => fn,
		// Stable id for the options-table single-select radio group name.
		useInstanceId: ( component, prefix ) => `${ prefix || 'instance' }-0`,
	} ),
	{ virtual: true }
);

jest.mock(
	'@wordpress/data',
	() => {
		// Minimal store stub so field-block edits that read the block-editor /
		// editor stores (e.g. useInheritedLabelPosition) render without crashing.
		const stores = {
			'core/block-editor': {
				getBlockParents: ( clientId ) =>
					mockPaginationContext?.parents?.[ clientId ] || [],
				getBlock: ( clientId ) =>
					mockPaginationContext?.blocks?.[ clientId ] || null,
				getBlocks: () => mockPaginationContext?.rootBlocks || [],
				getBlockRootClientId: () => '',
				getBlockCount: () => 0,
				canEditBlock: () => true,
				canInsertBlockType: () => true,
				canRemoveBlock: () => true,
				wasBlockJustInserted: () => mockWasBlockJustInserted,
				getSettings: () => ( {
					onNavigateToEntityRecord: mockOnNavigateToEntityRecord,
				} ),
			},
			'core/editor': {
				getEditedPostAttribute: () => ( {
					_pwforms_label_position: mockFormLabelPosition,
				} ),
				getCurrentPostType: () => mockCurrentPostType,
			},
		};
		const select = ( store ) => stores[ store ] || {};
		return {
			select,
			useDispatch: () => ( {
				editPost: () => {},
				insertBlock: mockInsertBlockDispatcher,
				removeBlock: jest.fn(),
				updateBlockAttributes: jest.fn(),
			} ),
			useSelect: ( fn ) =>
				typeof fn === 'function' ? fn( select ) : undefined,
		};
	},
	{ virtual: true }
);

jest.mock(
	'@wordpress/edit-post',
	() => ( {
		PluginDocumentSettingPanel: ( props ) => props.children || null,
	} ),
	{ virtual: true }
);

jest.mock(
	'@wordpress/editor',
	() => ( { PluginMoreMenuItem: ( props ) => props.children || null } ),
	{ virtual: true }
);

jest.mock(
	'@wordpress/element',
	() => {
		const react = require( 'react' );
		return {
			...react,
			useContext: react.useContext,
			useEffect: react.useEffect,
			useMemo: react.useMemo,
			useRef: react.useRef,
			useState: react.useState,
		};
	},
	{ virtual: true }
);

jest.mock(
	'@wordpress/hooks',
	() => ( {
		addFilter: ( hookName, namespace, callback ) => {
			mockRegisteredFilters.push( { hookName, namespace, callback } );
		},
	} ),
	{ virtual: true }
);
jest.mock(
	'@wordpress/i18n',
	() => ( {
		__: ( text ) => text,
		sprintf: ( format, ...values ) =>
			format.replace( /%(?:(\d+)\$)?[sd]/g, ( match, position ) => {
				if ( position ) {
					return String( values[ Number( position ) - 1 ] );
				}
				return String( values.shift() );
			} ),
		_n: ( single, plural, count ) => ( 1 === count ? single : plural ),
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
jest.mock( '@wordpress/api-fetch', () => mockApiFetch, { virtual: true } );
// Mirror @wordpress/url's addQueryArgs closely enough to assert the edit URL.
jest.mock(
	'@wordpress/url',
	() => ( {
		addQueryArgs: ( url, args ) => {
			const query = Object.entries( args )
				.map(
					( [ key, value ] ) =>
						`${ key }=${ encodeURIComponent( value ) }`
				)
				.join( '&' );
			return `${ url }?${ query }`;
		},
	} ),
	{ virtual: true }
);
// Stand-in for @wordpress/server-side-render: a marker that surfaces the block
// + attributes it was asked to render so the preview path is assertable.
jest.mock(
	'@wordpress/server-side-render',
	() => {
		const react = require( 'react' );
		const ServerSideRender = ( props ) =>
			react.createElement( 'div', {
				'data-marker': 'ServerSideRender',
				'data-block': props.block,
				'data-form-id':
					props.attributes && props.attributes.formId
						? String( props.attributes.formId )
						: undefined,
				// Point 5: surface the editor-only first-page-preview flag so the
				// embed edit() contract (always requests the first-page preview)
				// stays assertable.
				'data-preview-first-page-only':
					props.attributes && props.attributes.previewFirstPageOnly
						? 'true'
						: undefined,
			} );
		ServerSideRender.displayName = 'ServerSideRender';
		return { __esModule: true, default: ServerSideRender };
	},
	{ virtual: true }
);
jest.mock( '../../src/js/editor/editor.css', () => ( {} ), { virtual: true } );

// Import once after the mocks are in place. The module exports a navigation
// seam so the post-editor navigation + new-tab behaviour can be spied on
// without fighting jsdom's read-only window.location.
const {
	pwformsNavigation,
	FORM_BUTTONS_DEFAULT_TEMPLATE,
	PAGE_DEFAULT_TEMPLATE,
	moveOption,
} = require( '../../src/js/editor/index.js' );
const {
	getFormColumnsLabelPosition,
} = require( '../../src/js/editor/extensions/form-columns.js' );
const {
	textFieldVariationPatch,
} = require( '../../src/js/editor/fields/text-fields.js' );

describe( 'moveOption reorder helper (W-C 12a)', () => {
	const base = [ { value: 'a' }, { value: 'b' }, { value: 'c' } ];

	it( 'moves a row down (immutably)', () => {
		const next = moveOption( base, 0, 1 );
		expect( next.map( ( o ) => o.value ) ).toEqual( [ 'b', 'a', 'c' ] );
		// Original is untouched.
		expect( base.map( ( o ) => o.value ) ).toEqual( [ 'a', 'b', 'c' ] );
	} );

	it( 'moves a row up', () => {
		expect( moveOption( base, 2, 1 ).map( ( o ) => o.value ) ).toEqual( [
			'a',
			'c',
			'b',
		] );
	} );

	it( 'is a no-op past either end', () => {
		expect( moveOption( base, 0, -1 ) ).toBe( base );
		expect( moveOption( base, 2, 3 ) ).toBe( base );
	} );
} );

describe( 'PressWOW Forms editor block registration', () => {
	it( 'registers every expected block', () => {
		[
			'pwforms/form',
			'pwforms/page',
			'pwforms/textfield',
			'pwforms/textarea',
			'pwforms/single-checkbox',
			'pwforms/multiple-checkboxes',
			'pwforms/radio-buttons',
			'pwforms/dropdown',
			'pwforms/buttons',
			'pwforms/button',
			'pwforms/submit-button',
		].forEach( ( name ) => {
			expect( mockRegisteredBlocks[ name ] ).toBeDefined();
		} );
	} );

	describe( 'Form Columns extension', () => {
		const { createRoot } = require( 'react-dom/client' );
		const { act } = require( 'react' );

		it( 'lets a legacy class override the registered inherit default', () => {
			expect(
				getFormColumnsLabelPosition( {
					className:
						'pwforms-form-columns pwforms-label-position-top',
					pwformsLabelPosition: 'inherit',
				} )
			).toBe( 'top' );
			expect(
				getFormColumnsLabelPosition( {
					className:
						'pwforms-form-columns pwforms-label-position-top',
					pwformsLabelPosition: 'inside',
				} )
			).toBe( 'inside' );
		} );

		it( 'places presentation controls in the styles inspector group', () => {
			const filter = mockRegisteredFilters.find(
				( registered ) =>
					registered.hookName === 'editor.BlockEdit' &&
					registered.namespace ===
						'presswow-forms/form-columns-controls'
			);
			const BlockEdit = () =>
				React.createElement( 'div', null, 'Columns' );
			const FilteredBlockEdit = filter.callback( BlockEdit );
			const container = document.createElement( 'div' );
			document.body.appendChild( container );
			const root = createRoot( container );

			act( () => {
				root.render(
					React.createElement( FilteredBlockEdit, {
						name: 'core/columns',
						attributes: {
							pwformsRole: 'form-columns',
							pwformsLabelPosition: 'inherit',
						},
						setAttributes: () => {},
					} )
				);
			} );

			expect(
				container.querySelector(
					'[data-marker="InspectorControls"][data-group="styles"]'
				)
			).not.toBeNull();

			act( () => {
				root.unmount();
				container.remove();
			} );
		} );
	} );

	// Icon pass: every block carries an inline Lucide SVG React element as its
	// `icon` (set on the JS settings object so it overrides block.json, which
	// no longer declares a dashicon string). Asserting the element shape proves
	// no block silently fell back to a missing or dashicon-string icon —
	// including the previously icon-less pwforms/buttons and the new
	// pwforms/page block.
	describe( 'block icons are Lucide React elements', () => {
		it.each( [
			'pwforms/form',
			'pwforms/page',
			'pwforms/textfield',
			'pwforms/textarea',
			'pwforms/single-checkbox',
			'pwforms/multiple-checkboxes',
			'pwforms/radio-buttons',
			'pwforms/dropdown',
			'pwforms/buttons',
			'pwforms/button',
			'pwforms/submit-button',
		] )( '%s has an svg React-element icon', ( name ) => {
			const { icon } = mockRegisteredBlocks[ name ];
			expect( typeof icon ).toBe( 'object' );
			expect( icon ).not.toBeNull();
			expect( typeof icon ).not.toBe( 'string' );
			expect( React.isValidElement( icon ) ).toBe( true );
			expect( icon.type ).toBe( 'svg' );
		} );

		it( 'gives the previously icon-less pwforms/buttons a real icon', () => {
			expect( mockRegisteredBlocks[ 'pwforms/buttons' ].icon.type ).toBe(
				'svg'
			);
		} );

		it( 'gives the new pwforms/page block a real icon', () => {
			expect( mockRegisteredBlocks[ 'pwforms/page' ].icon.type ).toBe(
				'svg'
			);
		} );
	} );

	describe( 'pwforms/page container block', () => {
		const { createRoot } = require( 'react-dom/client' );
		const { act } = require( 'react' );

		it( 'registers an edit + InnerBlocks.Content save', () => {
			const page = mockRegisteredBlocks[ 'pwforms/page' ];
			expect( typeof page.edit ).toBe( 'function' );
			expect( typeof page.save ).toBe( 'function' );
		} );

		it( 'seeds a template with an H2 heading first and an empty paragraph', () => {
			// A fresh page starts with a level-2 heading (the visible title), then
			// an empty paragraph (an obvious insertion point), then the buttons.
			expect( PAGE_DEFAULT_TEMPLATE[ 0 ][ 0 ] ).toBe( 'core/heading' );
			expect( PAGE_DEFAULT_TEMPLATE[ 0 ][ 1 ].level ).toBe( 2 );
			expect( PAGE_DEFAULT_TEMPLATE[ 0 ][ 1 ].placeholder ).toBe(
				'Form Page Title'
			);
			expect( PAGE_DEFAULT_TEMPLATE[ 1 ][ 0 ] ).toBe( 'core/paragraph' );
			// The empty paragraph carries no content, only a placeholder hint.
			expect( PAGE_DEFAULT_TEMPLATE[ 1 ][ 1 ].content ).toBeUndefined();
			expect(
				PAGE_DEFAULT_TEMPLATE[ PAGE_DEFAULT_TEMPLATE.length - 1 ][ 0 ]
			).toBe( 'pwforms/buttons' );
			expect(
				PAGE_DEFAULT_TEMPLATE[ PAGE_DEFAULT_TEMPLATE.length - 1 ][ 2 ]
			).toEqual( [
				[ 'pwforms/button', { text: 'Previous', action: 'previous' } ],
				[ 'pwforms/button', { text: 'Next', action: 'next' } ],
			] );
			expect( FORM_BUTTONS_DEFAULT_TEMPLATE ).toEqual( [
				[ 'pwforms/button', { text: 'Submit', action: 'submit' } ],
			] );
		} );

		it( 'shows the Heading inspector only while the page is selected', () => {
			const edit = mockRegisteredBlocks[ 'pwforms/page' ].edit;
			const container = document.createElement( 'div' );
			document.body.appendChild( container );
			const root = createRoot( container );

			act( () => {
				root.render(
					React.createElement( edit, {
						clientId: 'page-root',
						isSelected: true,
					} )
				);
			} );

			expect(
				container.querySelector( '[data-marker="InspectorControls"]' )
			).not.toBeNull();
			expect(
				container.querySelector(
					'[data-marker="PanelBody"][data-title="Heading"]'
				)
			).not.toBeNull();
			expect(
				container.querySelector( '[data-marker="InnerBlocks"]' )
			).not.toBeNull();
			expect( mockRegisteredBlocks[ 'pwforms/page' ].template ).toEqual(
				PAGE_DEFAULT_TEMPLATE
			);
			expect( mockInnerBlocksProps.template ).toBeUndefined();
			expect( mockInnerBlocksProps.allowedBlocks ).toEqual(
				pageBlockMetadata.allowedBlocks
			);

			act( () => {
				root.render(
					React.createElement( edit, {
						clientId: 'page-root',
						isSelected: false,
					} )
				);
			} );
			expect(
				container.querySelector( '[data-marker="InspectorControls"]' )
			).toBeNull();
			expect(
				container.querySelector( '[data-marker="InnerBlocks"]' )
			).not.toBeNull();

			act( () => {
				root.unmount();
				container.remove();
			} );
		} );
	} );

	describe( 'pwforms/buttons parent controls', () => {
		const { createRoot } = require( 'react-dom/client' );
		const { act } = require( 'react' );

		const renderButtonsEdit = ( isSelected ) => {
			const edit = mockRegisteredBlocks[ 'pwforms/buttons' ].edit;
			const container = document.createElement( 'div' );
			document.body.appendChild( container );
			const root = createRoot( container );

			act( () => {
				root.render(
					React.createElement( edit, {
						clientId: 'buttons-root',
						isSelected,
					} )
				);
			} );

			return {
				container,
				unmount: () =>
					act( () => {
						root.unmount();
						container.remove();
					} ),
			};
		};

		beforeEach( () => {
			mockWasBlockJustInserted = false;
			mockInsertBlockDispatcher.mockReset();
			mockInnerBlocksProps = null;
		} );

		it( 'shows the Buttons inspector only while the parent is selected', () => {
			const selected = renderButtonsEdit( true );
			expect(
				selected.container.querySelector(
					'[data-marker="InspectorControls"]'
				)
			).not.toBeNull();
			expect(
				selected.container.querySelector(
					'[data-marker="InnerBlocks"]'
				)
			).not.toBeNull();
			expect( mockInnerBlocksProps.allowedBlocks ).toEqual(
				buttonsBlockMetadata.allowedBlocks
			);
			selected.unmount();

			const childSelected = renderButtonsEdit( false );
			expect(
				childSelected.container.querySelector(
					'[data-marker="InspectorControls"]'
				)
			).toBeNull();
			expect(
				childSelected.container.querySelector(
					'[data-marker="InnerBlocks"]'
				)
			).not.toBeNull();
			childSelected.unmount();
		} );

		it( 'seeds Submit once for a newly inserted empty parent', () => {
			mockWasBlockJustInserted = true;
			const view = renderButtonsEdit( false );

			expect( mockInsertBlockDispatcher ).toHaveBeenCalledTimes( 1 );
			expect( mockInsertBlockDispatcher ).toHaveBeenCalledWith(
				expect.objectContaining( {
					name: 'pwforms/button',
					attributes: { text: 'Submit', action: 'submit' },
				} ),
				0,
				'buttons-root',
				false
			);
			expect( mockInnerBlocksProps.template ).toBeUndefined();

			view.unmount();
		} );

		it( 'does not seed a saved empty parent', () => {
			const view = renderButtonsEdit( false );

			expect( mockInsertBlockDispatcher ).not.toHaveBeenCalled();
			expect( mockInnerBlocksProps.template ).toBeUndefined();

			view.unmount();
		} );
	} );

	describe( 'pwforms/button action enum', () => {
		const { createRoot } = require( 'react-dom/client' );
		const { act } = require( 'react' );

		const renderButtonEdit = ( attributes = {} ) => {
			const edit = mockRegisteredBlocks[ 'pwforms/button' ].edit;
			const container = document.createElement( 'div' );
			document.body.appendChild( container );
			const root = createRoot( container );

			act( () => {
				root.render(
					React.createElement( edit, {
						attributes,
						clientId: 'button-under-test',
						setAttributes: () => {},
					} )
				);
			} );

			return {
				container,
				unmount: () =>
					act( () => {
						root.unmount();
						container.remove();
					} ),
			};
		};

		const setPaginationContext = ( pageIds, currentPage ) => {
			mockPaginationContext = {
				parents: { 'button-under-test': [ currentPage ] },
				blocks: Object.fromEntries(
					pageIds.map( ( clientId ) => [
						clientId,
						{ clientId, name: 'pwforms/page' },
					] )
				),
				rootBlocks: pageIds.map( ( clientId ) => ( {
					clientId,
					name: 'pwforms/page',
				} ) ),
			};
		};

		beforeEach( () => {
			mockPaginationContext = null;
		} );

		it.each( [
			[ 'previous', [ 'only' ], 'only', 'Previous has no earlier Form Page.' ],
			[ 'next', [ 'only' ], 'only', 'Next has no later Form Page.' ],
			[ 'previous', [ 'first', 'last' ], 'first', 'Previous has no earlier Form Page.' ],
			[ 'next', [ 'first', 'last' ], 'last', 'Next has no later Form Page.' ],
		] )(
			'diagnoses an impossible %s action from authored page order',
			( action, pages, current, message ) => {
				setPaginationContext( pages, current );
				const { container, unmount } = renderButtonEdit( { action } );
				const notice = container.querySelector( '[data-marker="Notice"]' );

				expect( notice ).not.toBeNull();
				expect( notice.textContent ).toContain( message );
				expect(
					container.querySelector( '[data-marker="ToggleGroupControl"]' )
				).not.toBeNull();

				unmount();
			}
		);

		it.each( [
			[ 'previous', [ 'first', 'middle', 'last' ], 'middle' ],
			[ 'next', [ 'first', 'middle', 'last' ], 'middle' ],
			[ 'submit', [ 'only' ], 'only' ],
			[ 'reset', [ 'only' ], 'only' ],
		] )( 'does not warn for a valid %s action', ( action, pages, current ) => {
			setPaginationContext( pages, current );
			const { container, unmount } = renderButtonEdit( { action } );

			expect(
				container.querySelector( '[data-marker="Notice"]' )
			).toBeNull();

			unmount();
		} );

		it( 'renders the action as a segmented ToggleGroupControl (point 15)', () => {
			const { container, unmount } = renderButtonEdit( {
				action: 'next',
			} );

			// Segmented toggle, labelled "Action" — NOT a SelectControl and NOT
			// the old standalone action Icon.
			const toggle = container.querySelector(
				'[data-marker="ToggleGroupControl"]'
			);
			expect( toggle ).not.toBeNull();
			expect( toggle.getAttribute( 'data-label' ) ).toBe( 'Action' );
			expect(
				container.querySelector( '[data-marker="SelectControl"]' )
			).toBeNull();
			expect(
				container.querySelector( '.pwforms-button-editor__action-icon' )
			).toBeNull();

			// All four actions are offered as segmented options.
			const options = Array.from(
				container.querySelectorAll(
					'[data-marker="ToggleGroupControlOption"]'
				)
			).map( ( node ) => node.getAttribute( 'data-value' ) );
			expect( options ).toEqual( [
				'submit',
				'reset',
				'next',
				'previous',
			] );

			unmount();
		} );

		it( 'writes the action attribute when an option is chosen', () => {
			const setAttributes = jest.fn();
			const edit = mockRegisteredBlocks[ 'pwforms/button' ].edit;
			const container = document.createElement( 'div' );
			document.body.appendChild( container );
			const root = createRoot( container );

			act( () => {
				root.render(
					React.createElement( edit, {
						attributes: { action: 'submit' },
						clientId: 'button-under-test',
						setAttributes,
					} )
				);
			} );

			const previous = Array.from(
				container.querySelectorAll(
					'[data-marker="ToggleGroupControlOption"]'
				)
			).find(
				( node ) => node.getAttribute( 'data-value' ) === 'previous'
			);
			act( () => {
				previous.dispatchEvent(
					new window.MouseEvent( 'click', { bubbles: true } )
				);
			} );

			expect( setAttributes ).toHaveBeenCalledWith( {
				action: 'previous',
			} );

			act( () => {
				root.unmount();
				container.remove();
			} );
		} );

		it.each( [
			[ 'submit', 'submit' ],
			[ 'reset', 'button' ],
			[ 'next', 'button' ],
			[ 'previous', 'button' ],
		] )(
			'renders data-pwforms-action=%s with the correct native type',
			( action, expectedType ) => {
				const { container, unmount } = renderButtonEdit( { action } );
				const button = container.querySelector(
					'.pwforms-button-editor__control'
				);

				expect( button.getAttribute( 'data-pwforms-action' ) ).toBe(
					action
				);
				expect( button.getAttribute( 'type' ) ).toBe( expectedType );

				unmount();
			}
		);

		it( 'falls back to submit for an unknown action', () => {
			const { container, unmount } = renderButtonEdit( {
				action: 'bogus',
			} );
			const button = container.querySelector(
				'.pwforms-button-editor__control'
			);

			expect( button.getAttribute( 'data-pwforms-action' ) ).toBe(
				'submit'
			);
			expect( button.getAttribute( 'type' ) ).toBe( 'submit' );

			unmount();
		} );
	} );

	describe( 'pwforms/textfield input-type variations', () => {
		const variations = () =>
			mockRegisteredBlocks[ 'pwforms/textfield' ].variations;

		it( 'registers the ten input-type variations on the textfield block', () => {
			expect( variations() ).toHaveLength( 10 );
			expect( variations().map( ( v ) => v.name ) ).toEqual( [
				'text',
				'email',
				'tel',
				'url',
				'number',
				'password',
				'date',
				'time',
				'decimal',
				'currency',
			] );
		} );

		it( 'sets inputType on each variation and matches the renderer allow-list', () => {
			const allowed = [
				'text',
				'email',
				'tel',
				'url',
				'number',
				'password',
				'date',
				'time',
				'decimal',
				'currency',
			];
			variations().forEach( ( variation ) => {
				expect( variation.attributes.inputType ).toBe( variation.name );
				expect( allowed ).toContain( variation.attributes.inputType );
			} );
		} );

		it( 'Password variation clears serialized defaults when selected', () => {
			const password = variations().find(
				( variation ) => variation.name === 'password'
			);
			expect( password.attributes.defaultValue ).toBe( '' );
			expect( password.attributes.autocomplete ).toBe( 'off' );
			expect( mockRegisteredBlocks[ 'pwforms/textfield' ].save() ).toBeNull();
		} );

		it( 'marks only Text as the default variation', () => {
			const defaults = variations().filter( ( v ) => v.isDefault );
			expect( defaults ).toHaveLength( 1 );
			expect( defaults[ 0 ].name ).toBe( 'text' );
		} );

		it( 'keeps generic transform scope disabled for atomic type changes', () => {
			variations().forEach( ( variation ) => {
				expect( variation.scope ).toEqual( [ 'inserter', 'block' ] );
				expect( variation.scope ).not.toContain( 'transform' );
			} );
		} );

		it( 'builds one atomic type-and-validation patch for Email to Phone', () => {
			const required = {
				id: '00000000-0000-4000-8000-000000000001',
				type: 'required',
				parameters: {},
				messageMode: 'custom',
				message: 'Keep me.',
			};
			const definitions = {
				required: {
					type: 'required',
					compiler: 'required',
					supportedFields: [ 'email', 'tel' ],
					mandatoryFor: [],
					parameterSchema: {
						properties: [],
						required: [],
						additionalProperties: false,
					},
				},
				email_format: {
					type: 'email_format',
					compiler: 'email_format',
					supportedFields: [ 'email' ],
					mandatoryFor: [ 'email' ],
					parameterSchema: {
						properties: [],
						required: [],
						additionalProperties: false,
					},
				},
				phone_format: {
					type: 'phone_format',
					compiler: 'phone_format',
					supportedFields: [ 'tel' ],
					mandatoryFor: [ 'tel' ],
					parameterSchema: {
						properties: [],
						required: [],
						additionalProperties: false,
					},
				},
			};
			const target = variations().find(
				( variation ) => variation.name === 'tel'
			);
			const patch = textFieldVariationPatch(
				{
					inputType: 'email',
					validationRules: [
						required,
						{
							id: 'mandatory-email-format',
							type: 'email_format',
							parameters: {},
							messageMode: 'default',
							message: '',
						},
					],
				},
				target,
				definitions
			);

			expect( patch.inputType ).toBe( 'tel' );
			expect( patch.validationRules ).toEqual( [
				required,
				expect.objectContaining( {
					id: 'mandatory-phone-format',
					type: 'phone_format',
				} ),
			] );
		} );

		it( 'clears source-only structured attributes in the same type transaction', () => {
			const email = variations().find(
				( variation ) => variation.name === 'email'
			);
			const patch = textFieldVariationPatch(
				{
					inputType: 'currency',
					validationRules: [],
					decimalPlaces: 4,
					decimalSeparator: ',',
					groupingSeparator: "'",
					currencySymbol: 'CHF',
					currencyPosition: 'right',
					formatPattern: 'DD.MM.YYYY',
					autocomplete: 'current-password',
				},
				email,
				{}
			);

			expect( patch ).toEqual(
				expect.objectContaining( {
					inputType: 'email',
					decimalPlaces: undefined,
					decimalSeparator: undefined,
					groupingSeparator: undefined,
					currencySymbol: undefined,
					currencyPosition: undefined,
					formatPattern: undefined,
					autocomplete: undefined,
				} )
			);
		} );

		it( 'uses ONLY inputType as the isActive discriminator (never label)', () => {
			variations().forEach( ( variation ) => {
				expect( variation.isActive ).toEqual( [ 'inputType' ] );
				expect( variation.isActive ).not.toContain( 'label' );
			} );
		} );

		it( 'gives each variation a title, description and a Lucide React-element icon', () => {
			variations().forEach( ( variation ) => {
				expect( typeof variation.title ).toBe( 'string' );
				expect( variation.title.length ).toBeGreaterThan( 0 );
				expect( typeof variation.description ).toBe( 'string' );
				// The icon pass replaced dashicon strings with inline Lucide
				// SVG React elements: an object (React element), never a
				// missing or dashicon string value.
				expect( typeof variation.icon ).toBe( 'object' );
				expect( variation.icon ).not.toBeNull();
				expect( React.isValidElement( variation.icon ) ).toBe( true );
				expect( variation.icon.type ).toBe( 'svg' );
			} );
		} );

		// Mirrors core's getActiveBlockVariation resolution for the
		// array-of-paths isActive form: a variation matches when every listed
		// attribute path on the block equals that variation's attribute. This
		// proves old saved blocks (which already carry `inputType`) resolve to
		// the right variation with no data migration.
		const resolveActiveVariation = ( blockAttributes ) =>
			variations().find( ( variation ) =>
				variation.isActive.every(
					( attribute ) =>
						blockAttributes[ attribute ] ===
						variation.attributes[ attribute ]
				)
			);

		it.each( [
			[ 'text', 'text' ],
			[ 'email', 'email' ],
			[ 'tel', 'tel' ],
			[ 'url', 'url' ],
			[ 'number', 'number' ],
			[ 'password', 'password' ],
			[ 'date', 'date' ],
			[ 'time', 'time' ],
			[ 'decimal', 'decimal' ],
			[ 'currency', 'currency' ],
		] )(
			'resolves a block with inputType=%s to the %s variation',
			( inputType, expectedName ) => {
				const resolved = resolveActiveVariation( {
					inputType,
					label: 'Ignored Label',
				} );
				expect( resolved ).toBeDefined();
				expect( resolved.name ).toBe( expectedName );
			}
		);

		it( 'ignores the label attribute when resolving the active variation', () => {
			const resolved = resolveActiveVariation( {
				inputType: 'email',
				label: 'Totally Custom Label',
			} );
			expect( resolved.name ).toBe( 'email' );
		} );
	} );

	it( 'exposes textfield <-> textarea transforms', () => {
		const textfield =
			mockRegisteredBlocks[ 'pwforms/textfield' ].transforms.to;
		const textarea =
			mockRegisteredBlocks[ 'pwforms/textarea' ].transforms.to;

		expect( textfield.map( ( t ) => t.blocks[ 0 ] ) ).toContain(
			'pwforms/textarea'
		);
		expect( textarea.map( ( t ) => t.blocks[ 0 ] ) ).toContain(
			'pwforms/textfield'
		);
	} );

	it( 'normalizes legacy inheritance and preserves compatible purpose through registered transforms', () => {
		const toTextarea = mockRegisteredBlocks[
			'pwforms/textfield'
		].transforms.to.find(
			( candidate ) => candidate.blocks[ 0 ] === 'pwforms/textarea'
		);
		const toTextfield = mockRegisteredBlocks[
			'pwforms/textarea'
		].transforms.to.find(
			( candidate ) => candidate.blocks[ 0 ] === 'pwforms/textfield'
		);

		expect(
			toTextarea.transform( { semanticPurpose: '' } ).attributes
				.semanticPurpose
		).toBe( 'inherit' );
		expect(
			toTextarea.transform( { semanticPurpose: 'message' } ).attributes
				.semanticPurpose
		).toBe( 'message' );
		expect(
			toTextfield.transform( { semanticPurpose: 'message' } ).attributes
				.semanticPurpose
		).toBe( 'message' );
	} );

	it( 'reconciles validation rules when transforming Email to Textarea', () => {
		globalThis.pwformsEditorConfig = {
			validationRuleDefinitions: {
				required: {
					type: 'required',
					compiler: 'required',
					supportedFields: [ 'email', 'textarea' ],
					mandatoryFor: [],
					singleton: true,
					parameterSchema: {
						properties: [],
						required: [],
						additionalProperties: false,
					},
				},
				email_format: {
					type: 'email_format',
					compiler: 'email_format',
					supportedFields: [ 'email' ],
					mandatoryFor: [ 'email' ],
					singleton: true,
					parameterSchema: {
						properties: [],
						required: [],
						additionalProperties: false,
					},
				},
			},
		};
		const transform = mockRegisteredBlocks[
			'pwforms/textfield'
		].transforms.to.find(
			( candidate ) => candidate.blocks[ 0 ] === 'pwforms/textarea'
		);
		const required = {
			id: '00000000-0000-4000-8000-000000000001',
			type: 'required',
			parameters: {},
			messageMode: 'custom',
			message: 'Please tell us.',
		};

		const result = transform.transform( {
			inputType: 'email',
			visibilityCondition: '=%plan% == "pro"',
			validationRules: [
				required,
				{
					id: 'mandatory-email-format',
					type: 'email_format',
					parameters: {},
					messageMode: 'custom',
					message: 'Use a work address.',
				},
			],
		} );

		expect( result.attributes.validationRules ).toEqual( [ required ] );
		expect( result.attributes.visibilityCondition ).toBe(
			'=%plan% == "pro"'
		);
		delete globalThis.pwformsEditorConfig;
	} );

	it( 'exposes choice-block transforms between radio, dropdown and checkboxes', () => {
		const targetsFor = ( name ) =>
			mockRegisteredBlocks[ name ].transforms.to.map(
				( t ) => t.blocks[ 0 ]
			);

		expect( targetsFor( 'pwforms/radio-buttons' ) ).toEqual(
			expect.arrayContaining( [
				'pwforms/dropdown',
				'pwforms/multiple-checkboxes',
			] )
		);
		expect( targetsFor( 'pwforms/dropdown' ) ).toEqual(
			expect.arrayContaining( [
				'pwforms/radio-buttons',
				'pwforms/multiple-checkboxes',
			] )
		);
		expect( targetsFor( 'pwforms/multiple-checkboxes' ) ).toEqual(
			expect.arrayContaining( [
				'pwforms/radio-buttons',
				'pwforms/dropdown',
			] )
		);
	} );

	it( 'uses the first checked option when multiple checkboxes become a single-choice field', () => {
		const attributes = {
			fieldKey: 'plan',
			label: 'Plan',
			validationRules: [ { type: 'required' } ],
			options: [
				{ value: 'basic', label: 'Basic', defaultChecked: false },
				{ value: 'pro', label: 'Pro', defaultChecked: true },
				{ value: 'team', label: 'Team', defaultChecked: true },
			],
		};

		for ( const target of [
			'pwforms/radio-buttons',
			'pwforms/dropdown',
		] ) {
			const transform = mockRegisteredBlocks[
				'pwforms/multiple-checkboxes'
			].transforms.to.find(
				( candidate ) => candidate.blocks[ 0 ] === target
			);
			const result = transform.transform( attributes ).attributes;

			expect( result.defaultMode ).toBe( 'option' );
			expect( result.defaultValue ).toBe( 'pro' );
			expect( result.fieldKey ).toBe( 'plan' );
			expect( result.label ).toBe( 'Plan' );
			expect( result.validationRules ).toEqual( [
				{ type: 'required' },
			] );
			expect( result.options.map( ( option ) => option.value ) ).toEqual(
				[ 'basic', 'pro', 'team' ]
			);
		}
	} );

	it.each( [ 'pwforms/radio-buttons', 'pwforms/dropdown' ] )(
		'marks only the first non-empty matching option when %s becomes multiple checkboxes',
		( source ) => {
			const transform = mockRegisteredBlocks[ source ].transforms.to.find(
				( candidate ) =>
					candidate.blocks[ 0 ] === 'pwforms/multiple-checkboxes'
			);
			const result = transform.transform( {
				defaultMode: 'option',
				defaultValue: 'pro',
				options: [
					{
						value: 'basic',
						label: 'Basic',
						defaultChecked: true,
					},
					{ value: 'pro', label: 'Pro' },
					{ value: 'pro', label: 'Duplicate Pro' },
				],
			} ).attributes;

			expect(
				result.options.map( ( option ) => option.defaultChecked )
			).toEqual( [ false, true, false ] );
		}
	);

	it.each( [ 'pwforms/radio-buttons', 'pwforms/dropdown' ] )(
		'does not select an empty-valued option when %s has no default',
		( source ) => {
			const transform = mockRegisteredBlocks[ source ].transforms.to.find(
				( candidate ) =>
					candidate.blocks[ 0 ] === 'pwforms/multiple-checkboxes'
			);
			const result = transform.transform( {
				defaultMode: 'option',
				defaultValue: '',
				options: [
					{ value: '', label: 'Empty', defaultChecked: true },
					{ value: 'pro', label: 'Pro', defaultChecked: true },
				],
			} ).attributes;

			expect(
				result.options.map( ( option ) => option.defaultChecked )
			).toEqual( [ false, false ] );
		}
	);

	it.each( [
		[ 'pwforms/radio-buttons', 'pwforms/dropdown' ],
		[ 'pwforms/dropdown', 'pwforms/radio-buttons' ],
	] )(
		'preserves a single option default when transforming %s to %s',
		( source, target ) => {
			const transform = mockRegisteredBlocks[ source ].transforms.to.find(
				( candidate ) => candidate.blocks[ 0 ] === target
			);
			const result = transform.transform( {
				defaultMode: 'option',
				defaultValue: 'pro',
				options: [
					{ value: 'basic', label: 'Basic' },
					{ value: 'pro', label: 'Pro' },
				],
			} ).attributes;

			expect( result.defaultMode ).toBe( 'option' );
			expect( result.defaultValue ).toBe( 'pro' );
		}
	);

	it( 'keeps Dropdown placeholder settings target-owned', () => {
		const transform = mockRegisteredBlocks[
			'pwforms/dropdown'
		].transforms.to.find(
			( candidate ) => candidate.blocks[ 0 ] === 'pwforms/radio-buttons'
		);
		const result = transform.transform( {
			placeholder: 'Choose a plan',
			showPlaceholder: false,
			defaultMode: 'option',
			defaultValue: 'pro',
			options: [ { value: 'pro', label: 'Pro' } ],
		} ).attributes;

		expect( result ).not.toHaveProperty( 'placeholder' );
		expect( result ).not.toHaveProperty( 'showPlaceholder' );
	} );

	it.each( [
		[ 'pwforms/radio-buttons', 'pwforms/dropdown' ],
		[ 'pwforms/dropdown', 'pwforms/radio-buttons' ],
	] )(
		'preserves a custom formula when transforming %s to %s',
		( source, target ) => {
			const transform = mockRegisteredBlocks[ source ].transforms.to.find(
				( candidate ) => candidate.blocks[ 0 ] === target
			);
			const result = transform.transform( {
				label: 'Calculated choice',
				defaultMode: 'custom',
				defaultValue: '=(toUpper(%plan%))',
				options: [ { value: 'pro', label: 'Pro' } ],
			} );

			expect( result.name ).toBe( target );
			expect( result.attributes.defaultMode ).toBe( 'custom' );
			expect( result.attributes.defaultValue ).toBe(
				'=(toUpper(%plan%))'
			);
		}
	);

	it( 'carries shared option attributes through a choice transform', () => {
		mockCreateBlock.mockClear();
		const transform = mockRegisteredBlocks[
			'pwforms/radio-buttons'
		].transforms.to.find( ( t ) => t.blocks[ 0 ] === 'pwforms/dropdown' );

		transform.transform( {
			fieldKey: 'plan',
			label: 'Plan',
			validationRules: [
				{
					id: '00000000-0000-4000-8000-000000000001',
					type: 'required',
					parameters: {},
					messageMode: 'default',
					message: '',
				},
			],
			options: [ { value: 'pro', label: 'Pro', defaultChecked: false } ],
		} );

		expect( mockCreateBlock ).toHaveBeenCalledWith(
			'pwforms/dropdown',
			expect.objectContaining( {
				fieldKey: 'plan',
				label: 'Plan',
				validationRules: [
					expect.objectContaining( { type: 'required' } ),
				],
			} )
		);
	} );

	it( 'transforms the legacy submit-button into a buttons block with a submit button', () => {
		mockCreateBlock.mockClear();

		const transform =
			mockRegisteredBlocks[ 'pwforms/submit-button' ].transforms.to[ 0 ];
		transform.transform( { label: 'Send' } );

		expect( mockCreateBlock ).toHaveBeenCalledWith( 'pwforms/button', {
			text: 'Send',
			action: 'submit',
		} );
		expect( mockCreateBlock ).toHaveBeenCalledWith(
			'pwforms/buttons',
			{},
			expect.any( Array )
		);

		mockCreateBlock.mockClear();
		transform.transform( { label: '' } );
		expect( mockCreateBlock ).toHaveBeenCalledWith( 'pwforms/button', {
			text: '',
			action: 'submit',
		} );
	} );

	describe( 'group -> Form Page transform (form-CPT scoped)', () => {
		const fromTransform = () => {
			const from = mockRegisteredBlocks[ 'pwforms/page' ].transforms.from;
			return from.find( ( t ) => t.blocks.includes( 'core/group' ) );
		};

		afterEach( () => {
			mockCurrentPostType = 'pwforms_form';
		} );

		it( 'exposes a `from` transform on pwforms/page accepting core/group', () => {
			const transform = fromTransform();
			expect( transform ).toBeDefined();
			expect( transform.type ).toBe( 'block' );
			expect( transform.blocks ).toEqual( [ 'core/group' ] );
		} );

		it( 'carries the group inner blocks into a pwforms/page createBlock', () => {
			mockCreateBlock.mockClear();
			const innerBlocks = [
				{ name: 'pwforms/textfield' },
				{ name: 'core/paragraph' },
			];

			const result = fromTransform().transform(
				{ layout: {} },
				innerBlocks
			);

			expect( mockCreateBlock ).toHaveBeenCalledWith(
				'pwforms/page',
				{ pageIndex: 0, pageKey: '', branchingRules: [] },
				innerBlocks
			);
			expect( result.name ).toBe( 'pwforms/page' );
			expect( result.innerBlocks ).toBe( innerBlocks );
		} );

		it( 'isMatch is true in the form CPT editor and false elsewhere', () => {
			const { isMatch } = fromTransform();

			mockCurrentPostType = 'pwforms_form';
			expect( isMatch() ).toBe( true );

			mockCurrentPostType = 'post';
			expect( isMatch() ).toBe( false );

			mockCurrentPostType = 'page';
			expect( isMatch() ).toBe( false );
		} );
	} );

	it( 'declares a submit-button deprecation that migrates away the align attribute', () => {
		const deprecated =
			mockRegisteredBlocks[ 'pwforms/submit-button' ].deprecated[ 0 ];

		expect(
			deprecated.isEligible( { label: 'Submit', align: 'left' } )
		).toBe( true );
		expect( deprecated.isEligible( { label: 'Submit' } ) ).toBe( false );
		expect(
			deprecated.migrate( { label: 'Submit', align: 'left' } )
		).toEqual( {
			label: 'Submit',
		} );
	} );

	describe( 'field blocks no longer expose a field-key control', () => {
		const { createRoot } = require( 'react-dom/client' );
		const { act } = require( 'react' );

		const renderFieldEdit = (
			name,
			attributes = {},
			setAttributes = () => {}
		) => {
			const edit = mockRegisteredBlocks[ name ].edit;
			const container = document.createElement( 'div' );
			document.body.appendChild( container );
			const root = createRoot( container );
			const render = ( nextAttributes, nextSetAttributes ) =>
				act( () => {
					root.render(
						React.createElement( edit, {
							attributes: nextAttributes,
							setAttributes: nextSetAttributes,
							clientId: 'client-1',
						} )
					);
				} );

			render( attributes, setAttributes );

			return {
				container,
				rerender: render,
				unmount: () =>
					act( () => {
						root.unmount();
						container.remove();
					} ),
			};
		};

		const labelsOf = ( container ) =>
			Array.from( container.querySelectorAll( '[data-label]' ) ).map(
				( node ) => node.getAttribute( 'data-label' )
			);

		it.each( [
			'pwforms/textfield',
			'pwforms/textarea',
			'pwforms/single-checkbox',
			'pwforms/multiple-checkboxes',
			'pwforms/radio-buttons',
			'pwforms/dropdown',
		] )( 'adds a synchronized Label setting for %s', ( name ) => {
			const { container, unmount } = renderFieldEdit( name );
			const labels = labelsOf( container );

			expect( labels ).toContain( 'Label' );
			expect( labels ).not.toContain( 'Field key' );
			unmount();
		} );

		it.each( [
			'pwforms/textfield',
			'pwforms/textarea',
			'pwforms/single-checkbox',
			'pwforms/multiple-checkboxes',
			'pwforms/radio-buttons',
			'pwforms/dropdown',
		] )( 'puts an open Settings panel first for %s', ( name ) => {
			const { container, unmount } = renderFieldEdit( name );
			const panels = Array.from(
				container.querySelectorAll( '[data-marker="PanelBody"]' )
			);

			expect( panels[ 0 ].getAttribute( 'data-title' ) ).toBe(
				'Settings'
			);
			expect( panels[ 0 ].getAttribute( 'data-initial-open' ) ).toBe(
				'true'
			);
			const validation = panels.find(
				( panel ) => panel.getAttribute( 'data-title' ) === 'Validation'
			);
			expect( validation ).toBeDefined();
			expect( panels.indexOf( validation ) ).toBeGreaterThan( 0 );
			unmount();
		} );

		it( 'synchronizes the text field Label setting', () => {
			const setAttributes = jest.fn();
			const { container, unmount } = renderFieldEdit(
				'pwforms/textfield',
				{ label: 'Before' },
				setAttributes
			);
			const control = container.querySelector(
				'[data-marker="TextControl"][data-label="Label"]'
			);
			const reactProps = Object.keys( control ).find( ( key ) =>
				key.startsWith( '__reactProps' )
			);

			control[ reactProps ].onChange( 'After' );
			expect( setAttributes ).toHaveBeenCalledWith( { label: 'After' } );
			unmount();
		} );

		it( 'repairs a blank single-checkbox submitted value', () => {
			const setAttributes = jest.fn();
			const { container, unmount } = renderFieldEdit(
				'pwforms/single-checkbox',
				{ value: 'accepted' },
				setAttributes
			);
			const control = container.querySelector(
				'[data-marker="TextControl"][data-label="Value"]'
			);
			const reactProps = Object.keys( control ).find( ( key ) =>
				key.startsWith( '__reactProps' )
			);

			control[ reactProps ].onChange( '' );
			expect( setAttributes ).toHaveBeenCalledWith( { value: 'yes' } );
			unmount();
		} );

		it.each( [
			[ 'missing', {} ],
			[ 'blank', { value: '' } ],
			[ 'whitespace-only', { value: ' \t ' } ],
		] )(
			'repairs a %s single-checkbox value once on mount',
			( description, attributes ) => {
				const setAttributes = jest.fn();
				const { rerender, unmount } = renderFieldEdit(
					'pwforms/single-checkbox',
					attributes,
					setAttributes
				);

				expect( setAttributes ).toHaveBeenCalledTimes( 1 );
				expect( setAttributes ).toHaveBeenCalledWith( {
					value: 'yes',
				} );
				const repeatedSetAttributes = jest.fn();
				rerender( attributes, repeatedSetAttributes );
				expect( repeatedSetAttributes ).not.toHaveBeenCalled();
				unmount();
			}
		);

		it( 'does not rewrite a nonblank single-checkbox value on mount', () => {
			const setAttributes = jest.fn();
			const { container, unmount } = renderFieldEdit(
				'pwforms/single-checkbox',
				{ value: 'accepted' },
				setAttributes
			);

			expect( setAttributes ).not.toHaveBeenCalled();
			expect(
				container
					.querySelector(
						'[data-marker="TextControl"][data-label="Value"]'
					)
					.getAttribute( 'data-value' )
			).toBe( 'accepted' );
			unmount();
		} );

		it( 'keeps visible button text out of the Inspector', () => {
			const { container, unmount } = renderFieldEdit( 'pwforms/button' );
			const labels = labelsOf( container );

			expect( labels ).not.toContain( 'Text' );
			unmount();
		} );

		it( 'keeps legacy submit text out of the Inspector', () => {
			const { container, unmount } = renderFieldEdit(
				'pwforms/submit-button'
			);

			expect( labelsOf( container ) ).not.toContain( 'Text' );
			unmount();
		} );

		it( 'keeps the legacy submit label canvas-editable', () => {
			const { container, unmount } = renderFieldEdit(
				'pwforms/submit-button',
				{
					label: 'Legacy send',
				}
			);
			const labelEditor = container.querySelector(
				'.pwforms-submit-editor [data-marker="RichText"]'
			);

			expect( labelEditor ).not.toBeNull();
			expect( labelEditor.getAttribute( 'data-value' ) ).toBe(
				'Legacy send'
			);
			expect(
				container.querySelector( '[data-marker="InspectorControls"]' )
			).toBeNull();
			unmount();
		} );

		it( 'keeps a text field label canvas-editable in inside-label mode', () => {
			mockFormLabelPosition = 'inside';
			const { container, unmount } = renderFieldEdit(
				'pwforms/textfield',
				{
					label: 'Text',
				}
			);
			const labelEditor = container.querySelector(
				'.pwforms-field__control [data-marker="RichText"]'
			);

			expect( labelEditor ).not.toBeNull();
			expect( labelEditor.getAttribute( 'data-value' ) ).toBe( 'Text' );
			unmount();
			mockFormLabelPosition = 'left';
		} );

		it.each( [
			'pwforms/textfield',
			'pwforms/textarea',
			'pwforms/single-checkbox',
			'pwforms/multiple-checkboxes',
			'pwforms/radio-buttons',
			'pwforms/dropdown',
			'pwforms/submit-button',
		] )(
			'%s keeps an intentionally empty label empty in the canvas',
			( name ) => {
				const { container, unmount } = renderFieldEdit( name, {
					label: '',
				} );
				const labelEditor = container.querySelector(
					'[data-marker="RichText"].pwforms-field__label, .pwforms-field__label [data-marker="RichText"], .pwforms-field__control [data-marker="RichText"], .pwforms-submit-editor [data-marker="RichText"]'
				);

				expect( labelEditor ).not.toBeNull();
				expect( labelEditor.getAttribute( 'data-value' ) ).toBe( '' );
				unmount();
			}
		);

		it( 'keeps intentionally empty button text empty in the canvas', () => {
			const { container, unmount } = renderFieldEdit( 'pwforms/button', {
				text: '',
			} );
			const textEditor = container.querySelector(
				'.pwforms-button-editor__control [data-marker="RichText"]'
			);

			expect( textEditor ).not.toBeNull();
			expect( textEditor.getAttribute( 'data-value' ) ).toBe( '' );
			unmount();
		} );
	} );

	// UX-D polish: the Inspector controls must opt into the `__next*` migration
	// flags, and the choice-block option editor must be the core Card-based
	// layout (no hand-drawn option divs).
	describe( 'field-block Inspector polish (UX-D)', () => {
		const { createRoot } = require( 'react-dom/client' );
		const { act } = require( 'react' );

		const renderFieldEdit = ( name, attributes = {} ) => {
			const edit = mockRegisteredBlocks[ name ].edit;
			const container = document.createElement( 'div' );
			document.body.appendChild( container );
			const root = createRoot( container );

			act( () => {
				root.render(
					React.createElement( edit, {
						attributes,
						setAttributes: () => {},
						clientId: 'client-1',
					} )
				);
			} );

			return {
				container,
				unmount: () =>
					act( () => {
						root.unmount();
						container.remove();
					} ),
			};
		};

		it.each( [
			'pwforms/textfield',
			'pwforms/textarea',
			'pwforms/single-checkbox',
			'pwforms/multiple-checkboxes',
			'pwforms/radio-buttons',
		] )(
			'omits deprecated __next flags on inspector input controls for %s',
			( name ) => {
				const { container, unmount } = renderFieldEdit( name );

				const sized = container.querySelectorAll(
					'[data-marker="TextControl"], [data-marker="SelectControl"], [data-marker="TextareaControl"]'
				);
				// There is at least the Label control.
				expect( sized.length ).toBeGreaterThan( 0 );
				sized.forEach( ( node ) => {
					expect( node.getAttribute( 'data-next40' ) ).toBeNull();
					expect(
						node.getAttribute( 'data-next-no-margin' )
					).toBeNull();
				} );

				container
					.querySelectorAll( '[data-marker="CheckboxControl"]' )
					.forEach( ( node ) => {
						expect(
							node.getAttribute( 'data-next-no-margin' )
						).toBeNull();
					} );

				unmount();
			}
		);
	} );

	// W-C (point 12a): option definitions stay separate from defaults.
	describe( 'options table editor (W-C 12a)', () => {
		const { createRoot } = require( 'react-dom/client' );
		const { act } = require( 'react' );

		const renderFieldEdit = (
			name,
			attributes = {},
			setAttributes = () => {}
		) => {
			const edit = mockRegisteredBlocks[ name ].edit;
			const container = document.createElement( 'div' );
			document.body.appendChild( container );
			const root = createRoot( container );

			act( () => {
				root.render(
					React.createElement( edit, {
						attributes,
						setAttributes,
						clientId: 'client-1',
					} )
				);
			} );

			return {
				container,
				unmount: () =>
					act( () => {
						root.unmount();
						container.remove();
					} ),
			};
		};

		const twoOptions = {
			options: [
				{ value: 'a', label: 'A' },
				{ value: 'b', label: 'B' },
			],
		};

		it.each( [ 'pwforms/multiple-checkboxes', 'pwforms/radio-buttons' ] )(
			'renders a Label/Value options table head for %s',
			( name ) => {
				const { container, unmount } = renderFieldEdit(
					name,
					twoOptions
				);

				const table = container.querySelector(
					'.pwforms-options-table'
				);
				expect( table ).not.toBeNull();

				const head = table.querySelector(
					'.pwforms-options-table__head'
				);
				expect( head ).not.toBeNull();
				const captions = Array.from(
					head.querySelectorAll( '.pwforms-options-table__col' )
				).map( ( node ) => node.textContent.trim() );
				// Defaults now live in the first-open Settings panel.
				expect( captions ).toContain( 'Label' );
				expect( captions ).toContain( 'Value' );
				expect( captions ).not.toContain( 'Default' );

				// One data row per option (the head is not a row).
				const rows = table.querySelectorAll(
					'.pwforms-options-table__row'
				);
				expect( rows ).toHaveLength( 2 );

				// The legacy stacked Card option editor is gone.
				expect(
					container.querySelector(
						'[data-marker="Card"].pwforms-field-editor__options'
					)
				).toBeNull();

				unmount();
			}
		);

		it.each( [ 'pwforms/multiple-checkboxes', 'pwforms/radio-buttons' ] )(
			'surfaces accessible duplicate-value errors for %s without rewriting values',
			( name ) => {
				const options = [
					{ value: 'same', label: 'First' },
					{ value: 'same', label: 'Second' },
				];
				const setAttributes = jest.fn();
				const { container, unmount } = renderFieldEdit(
					name,
					{ options },
					setAttributes
				);

				const controls = container.querySelectorAll(
					'[data-marker="TextControl"][data-label="Option value"]'
				);
				expect( controls ).toHaveLength( 2 );
				expect( controls[ 0 ].getAttribute( 'aria-invalid' ) ).toBe(
					'true'
				);
				expect( controls[ 0 ].getAttribute( 'aria-describedby' ) ).toBe(
					'pwforms-choice-client-1-option-1-value-error'
				);
				expect(
					container.querySelector(
						'#pwforms-choice-client-1-option-1-value-error'
					).textContent
				).toContain( 'also used by option 2' );
				expect(
					container.querySelector( '[data-marker="Notice"]' )
				).not.toBeNull();

				const reactProps = Object.keys( controls[ 1 ] ).find( ( key ) =>
					key.startsWith( '__reactProps' )
				);
				controls[ 1 ][ reactProps ].onChange( 'different' );
				expect( setAttributes ).toHaveBeenCalledWith( {
					options: [
						options[ 0 ],
						{ ...options[ 1 ], value: 'different' },
					],
				} );
				expect( options.map( ( option ) => option.value ) ).toEqual( [
					'same',
					'same',
				] );

				unmount();
			}
		);

		it( 'uses a single Default value selector for radio buttons', () => {
			const { container, unmount } = renderFieldEdit(
				'pwforms/radio-buttons',
				{
					...twoOptions,
					defaultValue: 'b',
				}
			);

			expect(
				container.querySelectorAll(
					'[data-marker="SelectControl"][data-label="Default value"]'
				)
			).toHaveLength( 1 );
			expect(
				container.querySelectorAll( '.pwforms-options-table__radio' )
			).toHaveLength( 0 );

			unmount();
		} );

		it( 'keeps No default distinct from an incomplete empty-valued Radio option', () => {
			const setAttributes = jest.fn();
			const { container, unmount } = renderFieldEdit(
				'pwforms/radio-buttons',
				{
					defaultMode: 'option',
					defaultValue: '',
					options: [
						{ value: '', label: '' },
						{ value: 'visible', label: 'Visible' },
					],
				},
				setAttributes
			);
			const selector = container.querySelector(
				'[data-marker="SelectControl"][data-label="Default value"]'
			);

			expect( selector.getAttribute( 'data-value' ) ).toBe( 'none' );
			expect(
				Array.from(
					container.querySelectorAll(
						'.pwforms-field__choices input[type="radio"]'
					)
				).some( ( radio ) => radio.checked )
			).toBe( false );
			const selectorProps = Object.keys( selector ).find( ( key ) =>
				key.startsWith( '__reactProps' )
			);
			selector[ selectorProps ].onChange( 'none' );
			expect( setAttributes ).toHaveBeenCalledWith( {
				defaultMode: 'option',
				defaultValue: '',
			} );
			unmount();
		} );

		it.each( [ 'pwforms/radio-buttons', 'pwforms/multiple-checkboxes' ] )(
			'associates canvas blank-label errors for %s',
			( blockName ) => {
				const { container, unmount } = renderFieldEdit( blockName, {
					options: [
						{ value: 'stable', label: '' },
						{ value: 'other', label: 'Other' },
					],
				} );
				const label = container.querySelector(
					'#pwforms-choice-client-1-option-1-label'
				);

				expect( label.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
				expect( label.getAttribute( 'aria-describedby' ) ).toBe(
					'pwforms-choice-client-1-option-1-label-error'
				);
				expect(
					container.querySelector(
						'#pwforms-choice-client-1-option-1-label-error[role="alert"]'
					).textContent
				).toBe( 'Enter an option label.' );
				unmount();
			}
		);

		it( 'keeps Radio Custom selected and hides its raw formula from the canvas', () => {
			const { container, unmount } = renderFieldEdit(
				'pwforms/radio-buttons',
				{
					...twoOptions,
					defaultMode: 'custom',
					defaultValue: '=(%price% > 10)',
				}
			);
			const selector = container.querySelector(
				'[data-marker="SelectControl"][data-label="Default value"]'
			);

			expect( selector.getAttribute( 'data-value' ) ).toBe( 'custom' );
			expect(
				container.querySelector(
					'[data-marker="TextControl"][data-label="Custom default value"]'
				)
			).not.toBeNull();
			expect(
				Array.from(
					container.querySelectorAll(
						'.pwforms-field__choices input[type="radio"]'
					)
				).some( ( radio ) => radio.checked )
			).toBe( false );
			unmount();
		} );

		it( 'updates a selected Radio literal when its option value changes', () => {
			const setAttributes = jest.fn();
			const { container, unmount } = renderFieldEdit(
				'pwforms/radio-buttons',
				{
					...twoOptions,
					defaultMode: 'option',
					defaultValue: 'a',
				},
				setAttributes
			);
			const valueControl = container.querySelector(
				'[data-marker="TextControl"][data-label="Option value"]'
			);
			const reactProps = Object.keys( valueControl ).find( ( key ) =>
				key.startsWith( '__reactProps' )
			);

			valueControl[ reactProps ].onChange( 'starter' );
			expect( setAttributes ).toHaveBeenCalledWith( {
				options: [
					{ value: 'starter', label: 'A' },
					{ value: 'b', label: 'B' },
				],
				defaultValue: 'starter',
			} );
			unmount();
		} );

		it( 'does not rewrite a Radio custom formula when option values change', () => {
			const setAttributes = jest.fn();
			const { container, unmount } = renderFieldEdit(
				'pwforms/radio-buttons',
				{
					...twoOptions,
					defaultMode: 'custom',
					defaultValue: '=(%plan%)',
				},
				setAttributes
			);
			const valueControl = container.querySelector(
				'[data-marker="TextControl"][data-label="Option value"]'
			);
			const reactProps = Object.keys( valueControl ).find( ( key ) =>
				key.startsWith( '__reactProps' )
			);

			valueControl[ reactProps ].onChange( 'starter' );
			expect( setAttributes ).toHaveBeenCalledWith( {
				options: [
					{ value: 'starter', label: 'A' },
					{ value: 'b', label: 'B' },
				],
			} );
			unmount();
		} );

		it( 'does not rewrite a Radio default when editing a later duplicate value', () => {
			const setAttributes = jest.fn();
			const options = [
				{ value: 'same', label: 'First' },
				{ value: 'same', label: 'Second' },
				{ value: 'other', label: 'Other' },
			];
			const { container, unmount } = renderFieldEdit(
				'pwforms/radio-buttons',
				{
					defaultMode: 'option',
					defaultValue: 'same',
					options,
				},
				setAttributes
			);
			const valueControl = container.querySelectorAll(
				'[data-marker="TextControl"][data-label="Option value"]'
			)[ 1 ];
			const reactProps = Object.keys( valueControl ).find( ( key ) =>
				key.startsWith( '__reactProps' )
			);

			valueControl[ reactProps ].onChange( 'second' );
			expect( setAttributes ).toHaveBeenCalledWith( {
				options: [
					options[ 0 ],
					{ value: 'second', label: 'Second' },
					options[ 2 ],
				],
			} );
			unmount();
		} );

		it( 'does not overwrite a Radio default when an edit temporarily collides with another option', () => {
			const setAttributes = jest.fn();
			const options = [
				{ value: 'option-1', label: 'Basic' },
				{ value: 'professional', label: 'Professional' },
			];
			const { container, unmount } = renderFieldEdit(
				'pwforms/radio-buttons',
				{
					defaultMode: 'option',
					defaultValue: 'professional',
					options,
				},
				setAttributes
			);
			const valueControl = container.querySelectorAll(
				'[data-marker="TextControl"][data-label="Option value"]'
			)[ 1 ];
			const reactProps = Object.keys( valueControl ).find( ( key ) =>
				key.startsWith( '__reactProps' )
			);

			valueControl[ reactProps ].onChange( 'option-1' );
			expect( setAttributes ).toHaveBeenCalledWith( {
				options: [
					options[ 0 ],
					{ value: 'option-1', label: 'Professional' },
				],
			} );
			unmount();
		} );

		it( 'does not clear a Radio default when removing a later duplicate', () => {
			const setAttributes = jest.fn();
			const options = [
				{ value: 'same', label: 'First' },
				{ value: 'same', label: 'Second' },
				{ value: 'other', label: 'Other' },
			];
			const { container, unmount } = renderFieldEdit(
				'pwforms/radio-buttons',
				{
					defaultMode: 'option',
					defaultValue: 'same',
					options,
				},
				setAttributes
			);
			const secondRemove = container
				.querySelectorAll( '.pwforms-options-table__row' )[ 1 ]
				.querySelector( '[data-label="Remove option"]' );

			act( () => secondRemove.click() );
			expect( setAttributes ).toHaveBeenCalledWith( {
				options: [ options[ 0 ], options[ 2 ] ],
			} );
			unmount();
		} );

		it( 'clears a removed first duplicate instead of selecting the next duplicate', () => {
			const setAttributes = jest.fn();
			const options = [
				{ value: 'same', label: 'First' },
				{ value: 'same', label: 'Second' },
				{ value: 'other', label: 'Other' },
			];
			const { container, unmount } = renderFieldEdit(
				'pwforms/radio-buttons',
				{
					defaultMode: 'option',
					defaultValue: 'same',
					options,
				},
				setAttributes
			);
			const firstRemove = container
				.querySelector( '.pwforms-options-table__row' )
				.querySelector( '[data-label="Remove option"]' );

			act( () => firstRemove.click() );
			expect( setAttributes ).toHaveBeenCalledWith( {
				options: [ options[ 1 ], options[ 2 ] ],
				defaultValue: '',
			} );
			unmount();
		} );

		it( 'does not clear a Radio custom formula when removing a matching option', () => {
			const setAttributes = jest.fn();
			const options = [
				{ value: 'same', label: 'First' },
				{ value: 'other', label: 'Other' },
				{ value: 'third', label: 'Third' },
			];
			const { container, unmount } = renderFieldEdit(
				'pwforms/radio-buttons',
				{
					defaultMode: 'custom',
					defaultValue: '=(%plan%)',
					options,
				},
				setAttributes
			);
			const firstRemove = container
				.querySelector( '.pwforms-options-table__row' )
				.querySelector( '[data-label="Remove option"]' );

			act( () => firstRemove.click() );
			expect( setAttributes ).toHaveBeenCalledWith( {
				options: [ options[ 1 ], options[ 2 ] ],
			} );
			unmount();
		} );

		it.each( [ 'pwforms/multiple-checkboxes', 'pwforms/radio-buttons' ] )(
			'shows %s option labels as read-only row identifiers',
			( name ) => {
				const { container, unmount } = renderFieldEdit(
					name,
					twoOptions
				);

				expect(
					container.querySelectorAll(
						'.pwforms-options-table__label'
					)
				).toHaveLength( 2 );
				expect(
					container.querySelector(
						'[data-marker="TextControl"][data-label="Option label"]'
					)
				).toBeNull();

				unmount();
			}
		);

		it( 'uses a checkbox Default per row for multiple checkboxes (multiple defaults allowed)', () => {
			const { container, unmount } = renderFieldEdit(
				'pwforms/multiple-checkboxes',
				{
					options: [
						{ value: 'a', label: 'A', defaultChecked: true },
						{ value: 'b', label: 'B', defaultChecked: true },
					],
				}
			);

			// A CheckboxControl per option in Settings — both can be checked.
			const checks = container.querySelectorAll(
				'[data-marker="CheckboxControl"][data-label^="Default:"]'
			);
			expect( checks ).toHaveLength( 2 );
			// No single-select radios in checkbox mode.
			expect(
				container.querySelectorAll( '.pwforms-options-table__radio' )
			).toHaveLength( 0 );

			unmount();
		} );

		it( 'shows inert canvas defaults and keeps default editing in the Inspector', () => {
			const setMultipleAttributes = jest.fn();
			const multiple = renderFieldEdit(
				'pwforms/multiple-checkboxes',
				{
					options: [
						{ value: 'a', label: 'A', defaultChecked: true },
						{ value: 'b', label: 'B', defaultChecked: false },
					],
				},
				setMultipleAttributes
			);
			const multiplePreview = multiple.container.querySelector(
				'input[aria-label="Checked by default: A"]'
			);
			expect( multiplePreview ).not.toBeNull();
			expect( multiplePreview.disabled ).toBe( false );
			expect( multiplePreview.checked ).toBe( true );
			expect( multiplePreview.readOnly ).toBe( true );
			expect( multiplePreview.tabIndex ).toBe( -1 );
			expect( multiplePreview.getAttribute( 'aria-hidden' ) ).toBe(
				'true'
			);
			act( () => multiplePreview.click() );
			expect( setMultipleAttributes ).not.toHaveBeenCalled();
			expect(
				multiple.container.querySelector(
					'[data-marker="CheckboxControl"][data-label="Default: A"]'
				)
			).not.toBeNull();
			multiple.unmount();

			const single = renderFieldEdit( 'pwforms/single-checkbox', {
				label: 'Terms',
				defaultChecked: true,
			} );
			const singlePreview = single.container.querySelector(
				'input[aria-label="Checked by default: Terms"]'
			);
			expect( singlePreview ).not.toBeNull();
			expect( singlePreview.disabled ).toBe( false );
			expect( singlePreview.checked ).toBe( true );
			expect( singlePreview.readOnly ).toBe( true );
			expect( singlePreview.tabIndex ).toBe( -1 );
			expect( singlePreview.getAttribute( 'aria-hidden' ) ).toBe(
				'true'
			);
			single.unmount();

			const radio = renderFieldEdit( 'pwforms/radio-buttons', {
				...twoOptions,
				defaultValue: 'a',
			} );
			const radioPreview = radio.container.querySelector(
				'input[aria-label="Default option: A"]'
			);
			expect( radioPreview ).not.toBeNull();
			expect( radioPreview.disabled ).toBe( false );
			expect( radioPreview.checked ).toBe( true );
			expect( radioPreview.readOnly ).toBe( true );
			expect( radioPreview.tabIndex ).toBe( -1 );
			expect( radioPreview.getAttribute( 'aria-hidden' ) ).toBe( 'true' );
			radio.unmount();
		} );

		it( 'adds a row via the Add option button', () => {
			const setAttributes = jest.fn();
			const { container, unmount } = renderFieldEdit(
				'pwforms/radio-buttons',
				twoOptions,
				setAttributes
			);

			const addButton = container.querySelector(
				'.pwforms-options-table__add'
			);
			expect( addButton ).not.toBeNull();
			act( () => {
				addButton.dispatchEvent(
					new Event( 'click', { bubbles: true } )
				);
			} );
			const patch = setAttributes.mock.calls[ 0 ][ 0 ];
			expect( patch.options ).toHaveLength( 3 );
			expect( patch.options[ 2 ].value ).toBe( 'option-3' );

			unmount();
		} );
	} );

	// W-C (point 13): the dropdown placeholder toggle, independent of default.
	describe( 'dropdown placeholder toggle (W-C 13)', () => {
		const { createRoot } = require( 'react-dom/client' );
		const { act } = require( 'react' );

		const renderDropdownEdit = (
			attributes = {},
			setAttributes = () => {}
		) => {
			const edit = mockRegisteredBlocks[ 'pwforms/dropdown' ].edit;
			const container = document.createElement( 'div' );
			document.body.appendChild( container );
			const root = createRoot( container );

			act( () => {
				root.render(
					React.createElement( edit, {
						attributes,
						setAttributes,
						clientId: 'client-1',
					} )
				);
			} );

			return {
				container,
				unmount: () =>
					act( () => {
						root.unmount();
						container.remove();
					} ),
			};
		};

		it( 'keeps placeholder visibility in the Inspector and its text in the canvas', () => {
			const { container, unmount } = renderDropdownEdit( {
				options: [
					{ value: 'a', label: 'A' },
					{ value: 'b', label: 'B' },
				],
			} );

			const toggle = container.querySelector(
				'[data-marker="ToggleControl"][data-label="Show placeholder option"]'
			);
			expect( toggle ).not.toBeNull();
			// The prompt remains synchronized between Settings and the canvas.
			expect(
				container.querySelector(
					'[data-marker="TextControl"][data-label="Placeholder"]'
				)
			).not.toBeNull();
			expect(
				container.querySelector(
					'.pwforms-dropdown-editor__option.is-placeholder'
				)
			).not.toBeNull();
			expect(
				container.querySelectorAll(
					'.pwforms-dropdown-editor__option[data-marker="RichText"]'
				)
			).toHaveLength( 1 );
			expect( container.textContent ).not.toContain( 'A' );
			expect( container.textContent ).not.toContain( 'B' );

			unmount();
		} );

		it( 'orders Dropdown Settings as Label, Placeholder, toggle, Default value', () => {
			const { container, unmount } = renderDropdownEdit();
			const settings = container.querySelector(
				'[data-marker="PanelBody"][data-title="Settings"]'
			);
			const labels = Array.from(
				settings.querySelectorAll( '[data-label]' )
			).map( ( control ) => control.getAttribute( 'data-label' ) );

			expect( labels.slice( 0, 4 ) ).toEqual( [
				'Label',
				'Placeholder',
				'Show placeholder option',
				'Default value',
			] );
			unmount();
		} );

		it( 'keeps Dropdown Custom selected and does not show raw formula in its canvas', () => {
			const source = '=(toUpper(%country%))';
			const { container, unmount } = renderDropdownEdit( {
				defaultMode: 'custom',
				defaultValue: source,
				options: [
					{ value: 'ch', label: 'Switzerland' },
					{ value: 'de', label: 'Germany' },
				],
			} );
			const selector = container.querySelector(
				'[data-marker="SelectControl"][data-label="Default value"]'
			);

			expect( selector.getAttribute( 'data-value' ) ).toBe( 'custom' );
			expect(
				container
					.querySelector(
						'[data-marker="TextControl"][data-label="Custom default value"]'
					)
					.getAttribute( 'data-value' )
			).toBe( source );
			expect(
				container.querySelector( '.pwforms-dropdown-editor__control' )
					.textContent
			).not.toContain( source );
			unmount();
		} );

		it( 'allocates option management to one Core modal trigger', () => {
			const setAttributes = jest.fn();
			const { container, unmount } = renderDropdownEdit(
				{
					options: [
						{ value: 'a', label: 'A', custom: true },
						{ value: 'b', label: 'B' },
					],
					defaultValue: 'a',
				},
				setAttributes
			);
			const manageButton = Array.from(
				container.querySelectorAll( 'button' )
			).find( ( button ) => 'Manage options' === button.textContent );

			expect(
				container.querySelector( '.pwforms-options-table' )
			).toBeNull();
			expect( manageButton.getAttribute( 'aria-haspopup' ) ).toBe(
				'dialog'
			);
			expect( manageButton.getAttribute( 'data-next40' ) ).toBe( 'true' );
			expect( manageButton.getAttribute( 'data-variant' ) ).toBe(
				'secondary'
			);
			expect(
				container.querySelector( '.pwforms-dropdown-options__count' )
					.textContent
			).toBe( '2 options' );

			act( () => {
				manageButton.focus();
				manageButton.click();
			} );
			expect( setAttributes ).not.toHaveBeenCalled();
			expect(
				container
					.querySelector( '[role="dialog"]' )
					.getAttribute( 'aria-label' )
			).toBe( 'Dropdown options' );

			act( () => {
				Array.from( container.querySelectorAll( 'button' ) )
					.find( ( button ) => 'Apply' === button.textContent )
					.click();
			} );
			expect( setAttributes ).toHaveBeenCalledTimes( 1 );
			expect( setAttributes ).toHaveBeenCalledWith( {
				options: [
					{ value: 'a', label: 'A', custom: true },
					{ value: 'b', label: 'B' },
				],
				defaultValue: 'a',
			} );
			expect( document.activeElement ).toBe( manageButton );
			unmount();
		} );

		it( 'keeps custom formulas through option edits without modal default authoring', () => {
			const setAttributes = jest.fn();
			const source = '=(toUpper(%country%))';
			const options = [
				{ value: 'ch', label: 'Switzerland' },
				{ value: 'de', label: 'Germany' },
			];
			const { container, unmount } = renderDropdownEdit(
				{
					defaultMode: 'custom',
					defaultValue: source,
					options,
				},
				setAttributes
			);
			const manageButton = Array.from(
				container.querySelectorAll( 'button' )
			).find( ( button ) => 'Manage options' === button.textContent );

			act( () => manageButton.click() );
			const dialog = container.querySelector( '[role="dialog"]' );
			expect( dialog.querySelector( 'input[type="radio"]' ) ).toBeNull();
			expect(
				dialog.querySelector(
					'.pwforms-dropdown-options-modal__default'
				)
			).toBeNull();

			act( () => {
				Array.from( dialog.querySelectorAll( 'button' ) )
					.find( ( button ) => 'Apply' === button.textContent )
					.click();
			} );
			expect( setAttributes ).toHaveBeenCalledWith( {
				options,
				defaultValue: source,
			} );
			unmount();
		} );

		it( 'Cancel closes the modal without writing attributes', () => {
			const setAttributes = jest.fn();
			const { container, unmount } = renderDropdownEdit(
				{
					options: [
						{ value: 'a', label: 'A' },
						{ value: 'b', label: 'B' },
					],
				},
				setAttributes
			);
			const manageButton = Array.from(
				container.querySelectorAll( 'button' )
			).find( ( button ) => 'Manage options' === button.textContent );

			act( () => manageButton.click() );
			act( () => {
				Array.from( container.querySelectorAll( 'button' ) )
					.find( ( button ) => 'Cancel' === button.textContent )
					.click();
			} );

			expect( setAttributes ).not.toHaveBeenCalled();
			expect( container.querySelector( '[role="dialog"]' ) ).toBeNull();
			unmount();
		} );

		it( 'hides the canvas placeholder editor when showPlaceholder is false', () => {
			const { container, unmount } = renderDropdownEdit( {
				showPlaceholder: false,
				defaultValue: 'b',
				options: [
					{ value: 'a', label: 'A' },
					{ value: 'b', label: 'B' },
				],
			} );

			expect(
				container.querySelector(
					'[data-marker="TextControl"][data-label="Placeholder text"]'
				)
			).toBeNull();
			const promptOption = container.querySelector(
				'.pwforms-dropdown-editor__option.is-placeholder'
			);
			expect( promptOption ).toBeNull();
			expect(
				container.querySelector( '.pwforms-dropdown-editor__value' )
					.textContent
			).toBe( 'B' );
			expect(
				container.querySelectorAll(
					'.pwforms-dropdown-editor__option[data-marker="RichText"]'
				)
			).toHaveLength( 0 );

			unmount();
		} );
	} );

	// W-B (points 10, 11): the validation overhaul on text/textarea blocks.
	describe( 'text-field validation overhaul (W-B)', () => {
		const { createRoot } = require( 'react-dom/client' );
		const { act } = require( 'react' );

		const renderFieldEdit = (
			name,
			attributes = {},
			setAttributes = () => {}
		) => {
			const edit = mockRegisteredBlocks[ name ].edit;
			const container = document.createElement( 'div' );
			document.body.appendChild( container );
			const root = createRoot( container );

			act( () => {
				root.render(
					React.createElement( edit, {
						attributes,
						setAttributes,
						clientId: 'client-1',
					} )
				);
			} );

			return {
				container,
				unmount: () =>
					act( () => {
						root.unmount();
						container.remove();
					} ),
			};
		};

		const labelsOf = ( container ) =>
			Array.from( container.querySelectorAll( '[data-label]' ) ).map(
				( node ) => node.getAttribute( 'data-label' )
			);

		it.each( [ 'pwforms/textfield', 'pwforms/textarea' ] )(
			'%s uses the semantic Validation panel without legacy controls',
			( name ) => {
				const { container, unmount } = renderFieldEdit( name );
				const labels = labelsOf( container );

				expect( labels ).toContain( 'Required' );
				expect( container.textContent ).toContain(
					'Manage validation rules'
				);
				expect( labels ).not.toContain( 'Minimum length' );
				expect( labels ).not.toContain( 'Maximum length' );
				expect( labels ).not.toContain(
					'Pattern (regular expression)'
				);
				unmount();
			}
		);

		it( 'supplies the Textarea field type and exposes its supported rules', () => {
			globalThis.pwformsEditorConfig = {
				validationRuleDefinitions: Object.fromEntries(
					[
						[ 'required', 'Required', 'standard', true ],
						[
							'minimum_length',
							'Minimum length',
							'standard',
							true,
						],
						[
							'custom_formula',
							'Custom Formula',
							'custom',
							false,
						],
					].map( ( [ type, label, group, singleton ] ) => [
						type,
						{
							type,
							label,
							description: `${ label } description`,
							supportedFields: [ 'textarea' ],
							singleton,
							mandatoryFor: [],
							parameterSchema: {
								properties: {},
								required: [],
								additionalProperties: false,
							},
							compiler: type,
							defaultMessage: `${ label } failed.`,
							editor: { group, parameters: [] },
						},
					] )
				),
			};
			const { container, unmount } = renderFieldEdit(
				'pwforms/textarea',
				{ validationRules: [] }
			);

			act( () => {
				Array.from( container.querySelectorAll( 'button' ) )
					.find(
						( button ) =>
							button.textContent === 'Manage validation rules'
					)
					.click();
			} );

			const addableLabels = Array.from(
				container.querySelectorAll( '[data-marker="MenuItem"]' )
			).map( ( item ) => item.textContent );
			expect( addableLabels ).toEqual( [
				'Required',
				'Minimum length',
				'Custom Formula',
			] );

			unmount();
			delete globalThis.pwformsEditorConfig;
		} );

		it.each( [
			[ 'number', '', false ],
			[ 'date', 'DD.MM.YYYY', true ],
			[ 'time', 'HH:MM', true ],
		] )(
			'%s exposes only applicable structural controls',
			( inputType, formatPattern, hasPattern ) => {
				const { container, unmount } = renderFieldEdit(
					'pwforms/textfield',
					{
						inputType,
						formatPattern,
					}
				);
				const labels = labelsOf( container );

				expect( labels.includes( 'Pattern' ) ).toBe( hasPattern );
				expect( labels ).not.toContain( 'Minimum length' );
				expect( labels ).not.toContain( 'Maximum length' );
				unmount();
			}
		);

		it( 'currency exposes structural format, symbol, and position controls', () => {
			const { container, unmount } = renderFieldEdit(
				'pwforms/textfield',
				{
					inputType: 'currency',
					decimalPlaces: 2,
					decimalSeparator: '.',
					groupingSeparator: '',
					currencySymbol: 'CHF',
					currencyPosition: 'left',
				}
			);
			const labels = labelsOf( container );

			expect( labels ).toEqual(
				expect.arrayContaining( [
					'Fractional digits',
					'Decimal separator',
					'Thousands separator',
					'Currency symbol',
					'Currency position',
				] )
			);
			expect( labels ).not.toContain( 'Minimum length' );
			expect( labels ).not.toContain( 'Minimum' );
			expect( labels ).not.toContain( 'Maximum' );
			unmount();
		} );

		it( 'Password removes defaults and exposes only approved autocomplete values', () => {
			const setAttributes = jest.fn();
			const { container, unmount } = renderFieldEdit(
				'pwforms/textfield',
				{
					inputType: 'password',
					defaultValue: '=unsafe()',
					autocomplete: 'new-password',
				},
				setAttributes
			);
			const labels = labelsOf( container );
			const autocomplete = container.querySelector(
				'[data-marker="SelectControl"][data-label="Autocomplete"]'
			);

			expect( labels ).toContain( 'Autocomplete' );
			expect( labels ).not.toContain( 'Default value' );
			expect( autocomplete.getAttribute( 'data-value' ) ).toBe(
				'new-password'
			);
			expect(
				JSON.parse( autocomplete.getAttribute( 'data-options' ) ).map(
					( option ) => option.value
				)
			).toEqual( [ 'off', 'current-password', 'new-password' ] );
			expect( setAttributes ).toHaveBeenCalledWith( { defaultValue: '' } );
			unmount();
		} );

		it.each( [ 'pwforms/textfield', 'pwforms/textarea' ] )(
			'%s exposes synchronized label, placeholder, and default settings',
			( name ) => {
				const { container, unmount } = renderFieldEdit( name );
				const labels = labelsOf( container );

				expect( labels ).toContain( 'Label' );
				expect( labels ).toContain( 'Placeholder' );
				expect( labels ).toContain( 'Default value' );
				unmount();
			}
		);

		it.each( [ 'pwforms/textfield', 'pwforms/textarea' ] )(
			'typing into the %s canvas preview sets placeholder, not defaultValue',
			( name ) => {
				const setAttributes = jest.fn();
				const { container, unmount } = renderFieldEdit(
					name,
					{ label: 'Field' },
					setAttributes
				);

				const control = container.querySelector(
					'.pwforms-field__control'
				);
				expect( control ).not.toBeNull();
				expect( control.getAttribute( 'aria-label' ) ).toBe(
					'Placeholder for Field'
				);

				act( () => {
					control.dispatchEvent(
						new window.Event( 'change', { bubbles: true } )
					);
					// React reads value off the target; set it then re-fire via the
					// React synthetic path by calling the prop directly is simpler:
				} );

				// Directly invoke the onChange React bound to the control through a
				// simulated event object (jsdom change events do not carry value).
				const reactProps = Object.keys( control ).find( ( k ) =>
					k.startsWith( '__reactProps' )
				);
				control[ reactProps ].onChange( {
					target: { value: 'Type here' },
				} );

				expect( setAttributes ).toHaveBeenCalledWith( {
					placeholder: 'Type here',
				} );
				// Never writes defaultValue from the canvas.
				setAttributes.mock.calls.forEach( ( [ patch ] ) => {
					expect( patch ).not.toHaveProperty( 'defaultValue' );
				} );

				unmount();
			}
		);

		it.each( [ 'pwforms/textfield', 'pwforms/textarea' ] )(
			'%s shows and edits an authored raw formula on the canvas',
			( name ) => {
				const setAttributes = jest.fn();
				const source = '=(%price% * 2)';
				const { container, unmount } = renderFieldEdit(
					name,
					{
						label: 'Total',
						placeholder: 'Hint',
						defaultValue: source,
					},
					setAttributes
				);
				const control = container.querySelector(
					'.pwforms-field__control'
				);

				expect( control.value ).toBe( source );
				const reactProps = Object.keys( control ).find( ( key ) =>
					key.startsWith( '__reactProps' )
				);
				control[ reactProps ].onChange( {
					target: { value: '=(%price% * 3)' },
				} );
				expect( setAttributes ).toHaveBeenCalledWith( {
					defaultValue: '=(%price% * 3)',
				} );
				unmount();
			}
		);
	} );

	describe( 'pwforms/form edit', () => {
		const { createRoot } = require( 'react-dom/client' );
		const { act } = require( 'react' );

		// Render the form edit() with a given preview context + attributes.
		// `forms` seeds the apiFetch response so the effect's setState resolves
		// before assertions (await flushes the microtask + a re-render).
		const renderEdit = async ( {
			isPreview = false,
			attributes = { formId: 0 },
			forms = [],
			setAttributes = () => {},
		} = {} ) => {
			mockApiFetch.mockReset();
			mockApiFetch.mockResolvedValue( forms );

			const edit = mockRegisteredBlocks[ 'pwforms/form' ].edit;
			const container = document.createElement( 'div' );
			document.body.appendChild( container );
			const root = createRoot( container );

			await act( async () => {
				root.render(
					React.createElement(
						mockDisabledContext.Provider,
						{ value: isPreview },
						React.createElement( edit, {
							attributes,
							setAttributes,
						} )
					)
				);
			} );
			// Flush the apiFetch promise chain + the subsequent state update.
			await act( async () => {
				await Promise.resolve();
			} );

			return {
				container,
				unmount: () =>
					act( () => {
						root.unmount();
						container.remove();
					} ),
			};
		};

		afterEach( () => {
			mockOnNavigateToEntityRecord = undefined;
		} );

		it( 'renders a SelectControl (never ComboboxControl) in the Placeholder when no form is selected', async () => {
			const { container, unmount } = await renderEdit( {
				forms: [ { id: 7, title: 'Contact' } ],
			} );
			const root = container.firstElementChild;

			const placeholder = container.querySelector(
				'[data-marker="Placeholder"]'
			);
			expect(
				root.classList.contains( 'pwforms-editor-placeholder' )
			).toBe( true );
			expect( root.classList.contains( 'pwforms-embed-selected' ) ).toBe(
				false
			);
			expect( placeholder ).not.toBeNull();
			expect(
				placeholder.querySelector( '[data-marker="SelectControl"]' )
			).not.toBeNull();
			expect(
				container.querySelector( '[data-marker="ComboboxControl"]' )
			).toBeNull();
			unmount();
		} );

		it( 'shows an empty-state message in the Placeholder when there are no published forms', async () => {
			const { container, unmount } = await renderEdit( { forms: [] } );

			const placeholder = container.querySelector(
				'[data-marker="Placeholder"]'
			);
			expect( placeholder ).not.toBeNull();
			// No picker, no crash — an explanatory paragraph instead.
			expect(
				placeholder.querySelector( '[data-marker="SelectControl"]' )
			).toBeNull();
			expect(
				placeholder.querySelector( '.pwforms-embed-placeholder__empty' )
			).not.toBeNull();
			unmount();
		} );

		it( 'guards apiFetch so it does not fetch in preview mode', async () => {
			const preview = await renderEdit( { isPreview: true } );
			expect( mockApiFetch ).not.toHaveBeenCalled();
			preview.unmount();

			const live = await renderEdit( { isPreview: false } );
			expect( mockApiFetch ).toHaveBeenCalledTimes( 1 );
			live.unmount();
		} );

		it( 'renders ServerSideRender wrapped in Disabled when a formId is set', async () => {
			const { container, unmount } = await renderEdit( {
				attributes: { formId: 42 },
				forms: [ { id: 42, title: 'Contact' } ],
			} );
			const root = container.firstElementChild;

			const disabled = container.querySelector(
				'[data-marker="Disabled"]'
			);
			expect( root.classList.contains( 'pwforms-embed-selected' ) ).toBe(
				true
			);
			expect(
				root.classList.contains( 'pwforms-editor-placeholder' )
			).toBe( false );
			expect( disabled ).not.toBeNull();
			const ssr = disabled.querySelector(
				'[data-marker="ServerSideRender"]'
			);
			expect( ssr ).not.toBeNull();
			expect( ssr.getAttribute( 'data-block' ) ).toBe( 'pwforms/form' );
			expect( ssr.getAttribute( 'data-form-id' ) ).toBe( '42' );
			// Point 5: the embed preview always requests the first-page-only
			// render so the canvas shows one compact page with its page-count badge.
			expect( ssr.getAttribute( 'data-preview-first-page-only' ) ).toBe(
				'true'
			);
			// The empty-state Placeholder must not render in the preview path.
			expect(
				container.querySelector( '[data-marker="Placeholder"]' )
			).toBeNull();
			unmount();
		} );

		it( 'shows the toolbar Edit form without a duplicate sidebar edit button', async () => {
			const { container, unmount } = await renderEdit( {
				attributes: { formId: 42 },
				forms: [ { id: 42, title: 'Contact' } ],
			} );

			const toolbarButton = container.querySelector(
				'[data-marker="ToolbarButton"]'
			);
			expect( toolbarButton ).not.toBeNull();
			expect( toolbarButton.getAttribute( 'data-label' ) ).toBe(
				'Edit form'
			);

			const sidebarButton = Array.from(
				container.querySelectorAll( '[data-marker="Button"]' )
			).find( ( node ) => node.textContent === 'Edit this form' );
			expect( sidebarButton ).toBeUndefined();

			// The Form panel has no secondary edit link; editing stays in the
			// selected block's toolbar.
			expect(
				container.querySelector( '[data-marker="ExternalLink"]' )
			).toBeNull();

			// Instead the panel offers an "Override form settings" button that
			// opens the override modal.
			const overrideButton = Array.from(
				container.querySelectorAll( '[data-marker="Button"]' )
			).find( ( node ) => node.textContent === 'Override form settings' );
			expect( overrideButton ).toBeDefined();
			unmount();
		} );

		it( 'resets all form-owned override state in one patch when the selected form changes', async () => {
			const setAttributes = jest.fn();
			const { container, unmount } = await renderEdit( {
				attributes: {
					formId: 42,
					overrideLabelPosition: true,
					labelPosition: 'inside',
					overrideRedirect: true,
					redirectUrl: 'https://old-form.example/',
					overrideActions: true,
					actions: [
						{
							type: 'email',
							settings: { to: '%old-form-field%' },
						},
					],
				},
				forms: [
					{ id: 42, title: 'Old form' },
					{ id: 99, title: 'New form' },
				],
				setAttributes,
			} );
			const picker = container.querySelector(
				'[data-marker="SelectControl"][data-label="Selected form"]'
			);
			const reactProps = Object.keys( picker ).find( ( key ) =>
				key.startsWith( '__reactProps' )
			);

			act( () => picker[ reactProps ].onChange( '99' ) );

			expect( setAttributes ).toHaveBeenCalledTimes( 1 );
			expect( setAttributes ).toHaveBeenCalledWith( {
				formId: 99,
				overrideLabelPosition: false,
				labelPosition: 'left',
				overrideRedirect: false,
				redirectUrl: '',
				overrideActions: false,
				actions: [],
			} );
			unmount();
		} );

		it( 'navigates to post.php in the post editor (no onNavigateToEntityRecord)', async () => {
			mockOnNavigateToEntityRecord = undefined;
			const navigateSpy = jest
				.spyOn( pwformsNavigation, 'navigate' )
				.mockImplementation( () => {} );

			const { container, unmount } = await renderEdit( {
				attributes: { formId: 42 },
				forms: [ { id: 42, title: 'Contact' } ],
			} );

			const toolbarButton = container.querySelector(
				'[data-marker="ToolbarButton"]'
			);
			act( () => {
				toolbarButton.click();
			} );

			expect( navigateSpy ).toHaveBeenCalledWith(
				'post.php?post=42&action=edit'
			);

			navigateSpy.mockRestore();
			unmount();
		} );

		// Regression guard: "Edit form" must ALWAYS full-page navigate to the
		// form CPT editor and NEVER call the in-place onNavigateToEntityRecord
		// entity switch — even when the runtime exposes it (the post editor
		// does). The in-place switch lands in an empty editor; the navigation
		// loads the populated form editor. This is the shipped-regression fix.
		it( 'navigates to post.php even when onNavigateToEntityRecord is present (never uses the in-place switch)', async () => {
			mockOnNavigateToEntityRecord = jest.fn();
			const navigateSpy = jest
				.spyOn( pwformsNavigation, 'navigate' )
				.mockImplementation( () => {} );

			const { container, unmount } = await renderEdit( {
				attributes: { formId: 42 },
				forms: [ { id: 42, title: 'Contact' } ],
			} );

			const toolbarButton = container.querySelector(
				'[data-marker="ToolbarButton"]'
			);
			act( () => {
				toolbarButton.click();
			} );

			expect( navigateSpy ).toHaveBeenCalledWith(
				'post.php?post=42&action=edit'
			);
			expect( mockOnNavigateToEntityRecord ).not.toHaveBeenCalled();

			navigateSpy.mockRestore();
			unmount();
		} );

		it( 'opens the new tab with window.open + noopener through the seam', () => {
			const openSpy = jest
				.spyOn( window, 'open' )
				.mockImplementation( () => {} );

			pwformsNavigation.openNewTab( 'post.php?post=42&action=edit' );

			expect( openSpy ).toHaveBeenCalledWith(
				'post.php?post=42&action=edit',
				'_blank',
				'noopener'
			);
			openSpy.mockRestore();
		} );
	} );
} );
