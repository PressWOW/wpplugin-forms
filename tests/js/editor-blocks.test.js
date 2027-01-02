/**
 * PressWOW Forms editor block-registration, transform, and block-edit contract tests.
 *
 * Uses shared `@wordpress/*` mocks mapped via qa/jest.config.js and shared React helpers.
 *
 * @package
 */

const React = require( 'react' );
const apiFetch = require( '@wordpress/api-fetch' );
const blocksMock = require( '@wordpress/blocks' );
const blockEditorMock = require( '@wordpress/block-editor' );
const { Disabled } = require( '@wordpress/components' );
const dataMock = require( '@wordpress/data' );
const hooksMock = require( '@wordpress/hooks' );

const {
	act,
	mount,
	click,
	changeValue,
	flushMicrotasks,
} = require( './helpers/render-react' );

const pageMeta = require( '../../blocks/page/block.json' );
const buttonsMeta = require( '../../blocks/buttons/block.json' );

jest.mock( '../../src/js/editor/editor.css', () => ( {} ), { virtual: true } );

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

const registeredBlocks = Object.fromEntries(
	blocksMock.registerBlockType.mock.calls
);
const registeredFilters = hooksMock.addFilter.mock.calls.map(
	( [ hookName, namespace, callback ] ) => ( {
		hookName,
		namespace,
		callback,
	} )
);

const ALL_BLOCKS =
	'form page textfield textarea single-checkbox multiple-checkboxes radio-buttons dropdown buttons button'
		.split( ' ' )
		.map( ( s ) => `pwforms/${ s }` );
const FIELD_BLOCKS = ALL_BLOCKS.slice( 2, 8 );
const TEXTFIELD_TYPES =
	'text email tel url number password date time decimal currency'.split(
		' '
	);
const EMPTY_SCHEMA = {
	properties: [],
	required: [],
	additionalProperties: false,
};
const opt = ( value, label, extra = {} ) => ( { value, label, ...extra } );
const ruleDef = ( type, supportedFields, mandatoryFor = [], extra = {} ) => ( {
	type,
	compiler: type,
	supportedFields,
	mandatoryFor,
	singleton: true,
	parameterSchema: EMPTY_SCHEMA,
	...extra,
} );

let editorState;
let insertBlockSpy;

const configureEditorStores = ( overrides = {} ) => {
	editorState = {
		postType: 'pwforms_form',
		labelPosition: 'left',
		wasBlockJustInserted: false,
		onNavigateToEntityRecord: undefined,
		pagination: null,
		...overrides,
	};
	insertBlockSpy = jest.fn();

	dataMock.__setStores( {
		'core/block-editor': {
			getBlockParents: ( id ) =>
				editorState.pagination?.parents?.[ id ] || [],
			getBlock: ( id ) => editorState.pagination?.blocks?.[ id ] || null,
			getBlocks: () => editorState.pagination?.rootBlocks || [],
			getBlockRootClientId: () => '',
			getBlockCount: () => 0,
			canEditBlock: () => true,
			canInsertBlockType: () => true,
			canRemoveBlock: () => true,
			wasBlockJustInserted: () => editorState.wasBlockJustInserted,
			getSettings: () => ( {
				onNavigateToEntityRecord: editorState.onNavigateToEntityRecord,
			} ),
		},
		'core/editor': {
			getEditedPostAttribute: () => ( {
				_pwforms_label_position: editorState.labelPosition,
			} ),
			getCurrentPostType: () => editorState.postType,
			getCurrentPostId: () => 1,
		},
	} );
	dataMock.__setDispatchers( {
		'core/editor': { editPost: jest.fn() },
		'core/block-editor': {
			insertBlock: insertBlockSpy,
			removeBlock: jest.fn(),
			updateBlockAttributes: jest.fn(),
		},
	} );
};

const renderEdit = ( name, props = {} ) => {
	const Edit = registeredBlocks[ name ].edit;
	const defaults = {
		attributes: {},
		setAttributes: jest.fn(),
		clientId: 'client-1',
	};
	const view = mount(
		React.createElement( Edit, { ...defaults, ...props } )
	);
	return {
		...view,
		rerenderEdit: ( nextProps = {} ) =>
			view.rerender(
				React.createElement( Edit, {
					...defaults,
					...props,
					...nextProps,
				} )
			),
	};
};

const labelsOf = ( root ) =>
	Array.from( root.querySelectorAll( '[data-label]' ) ).map( ( n ) =>
		n.getAttribute( 'data-label' )
	);
const controlInput = ( root, marker, label ) =>
	root.querySelector(
		`[data-marker="${ marker }"][data-label="${ label }"] input, [data-marker="${ marker }"][data-label="${ label }"] select, [data-marker="${ marker }"][data-label="${ label }"] textarea`
	);
const buttonByText = ( root, text ) =>
	Array.from( root.querySelectorAll( 'button' ) ).find(
		( b ) => b.textContent === text
	);

beforeEach( () => {
	configureEditorStores();
	blockEditorMock.InnerBlocks.__lastProps = null;
	blockEditorMock.useInnerBlocksProps.__lastProps = null;
	blockEditorMock.useInnerBlocksProps.__lastOptions = null;
} );

describe( 'moveOption reorder helper', () => {
	it( 'reorders immutably and ignores out-of-bounds moves', () => {
		const base = [ { value: 'a' }, { value: 'b' }, { value: 'c' } ];
		expect( moveOption( base, 0, 1 ).map( ( o ) => o.value ) ).toEqual( [
			'b',
			'a',
			'c',
		] );
		expect( base.map( ( o ) => o.value ) ).toEqual( [ 'a', 'b', 'c' ] );
		expect( moveOption( base, 2, 1 ).map( ( o ) => o.value ) ).toEqual( [
			'a',
			'c',
			'b',
		] );
		expect( moveOption( base, 0, -1 ) ).toBe( base );
		expect( moveOption( base, 2, 3 ) ).toBe( base );
	} );
} );

describe( 'PressWOW Forms editor block registration', () => {
	it( 'registers all expected blocks (no legacy submit-button) with React SVG icons', () => {
		for ( const name of ALL_BLOCKS ) {
			const def = registeredBlocks[ name ];
			expect( def ).toBeDefined();
			expect( React.isValidElement( def.icon ) ).toBe( true );
			expect( def.icon.type ).toBe( 'svg' );
		}
		expect( registeredBlocks[ 'pwforms/submit-button' ] ).toBeUndefined();

		for ( const v of registeredBlocks[ 'pwforms/textfield' ].variations ) {
			expect( v.title.length ).toBeGreaterThan( 0 );
			expect( React.isValidElement( v.icon ) ).toBe( true );
			expect( v.icon.type ).toBe( 'svg' );
		}
	} );

	it( 'resolves Form Columns label position and renders controls in the styles inspector group', () => {
		expect(
			getFormColumnsLabelPosition( { className: 'plain' } )
		).toBeNull();
		expect(
			getFormColumnsLabelPosition( {
				pwformsRole: 'form-columns',
				pwformsLabelPosition: 'inside',
			} )
		).toBe( 'inside' );
		expect(
			getFormColumnsLabelPosition( { className: 'pwforms-form-columns' } )
		).toBe( 'inherit' );

		const filter = registeredFilters.find(
			( f ) =>
				f.hookName === 'editor.BlockEdit' &&
				f.namespace === 'presswow-forms/form-columns-controls'
		);
		const Filtered = filter.callback( () =>
			React.createElement( 'div', null, 'Columns' )
		);
		const { container } = mount(
			React.createElement( Filtered, {
				name: 'core/columns',
				attributes: {
					pwformsRole: 'form-columns',
					pwformsLabelPosition: 'inherit',
				},
				setAttributes: jest.fn(),
			} )
		);
		expect(
			container.querySelector(
				'[data-marker="InspectorControls"][data-group="styles"]'
			)
		).not.toBeNull();
	} );

	describe( 'pwforms/page & pwforms/buttons containers', () => {
		it( 'registers page templates, selection-gated inspector, and form-CPT-scoped group transform', () => {
			const page = registeredBlocks[ 'pwforms/page' ];
			expect( typeof page.edit ).toBe( 'function' );
			expect( typeof page.save ).toBe( 'function' );
			expect( page.template ).toEqual( PAGE_DEFAULT_TEMPLATE );
			expect( PAGE_DEFAULT_TEMPLATE[ 0 ][ 0 ] ).toBe( 'core/heading' );
			expect( PAGE_DEFAULT_TEMPLATE[ 0 ][ 1 ].level ).toBe( 2 );
			expect( PAGE_DEFAULT_TEMPLATE[ 1 ][ 0 ] ).toBe( 'core/paragraph' );
			expect( PAGE_DEFAULT_TEMPLATE[ 1 ][ 1 ].content ).toBeUndefined();
			const last =
				PAGE_DEFAULT_TEMPLATE[ PAGE_DEFAULT_TEMPLATE.length - 1 ];
			expect( last[ 0 ] ).toBe( 'pwforms/buttons' );
			expect( last[ 2 ].map( ( [ , a ] ) => a.action ) ).toEqual( [
				'previous',
				'next',
			] );
			expect(
				FORM_BUTTONS_DEFAULT_TEMPLATE.map( ( [ n, a ] ) => [
					n,
					a.action,
				] )
			).toEqual( [ [ 'pwforms/button', 'submit' ] ] );

			const { container, rerenderEdit } = renderEdit( 'pwforms/page', {
				clientId: 'page-root',
				isSelected: true,
			} );
			expect(
				container.querySelector( '[data-marker="InspectorControls"]' )
			).not.toBeNull();
			expect(
				blockEditorMock.InnerBlocks.__lastProps.template
			).toBeUndefined();
			expect(
				blockEditorMock.InnerBlocks.__lastProps.allowedBlocks
			).toEqual( pageMeta.allowedBlocks );
			rerenderEdit( { isSelected: false } );
			expect(
				container.querySelector( '[data-marker="InspectorControls"]' )
			).toBeNull();

			const fromGroup = page.transforms.from.find( ( t ) =>
				t.blocks.includes( 'core/group' )
			);
			const inner = [ { name: 'pwforms/textfield' } ];
			expect( fromGroup.transform( {}, inner ).innerBlocks ).toBe(
				inner
			);
			expect( blocksMock.createBlock ).toHaveBeenCalledWith(
				'pwforms/page',
				{ pageIndex: 0, pageKey: '' },
				inner
			);

			configureEditorStores( { postType: 'pwforms_form' } );
			expect( fromGroup.isMatch() ).toBe( true );
			for ( const postType of [ 'post', 'page' ] ) {
				configureEditorStores( { postType } );
				expect( fromGroup.isMatch() ).toBe( false );
			}
		} );

		it( 'gates buttons inspector on selection, forwards flex orientation via useInnerBlocksProps, and seeds Submit only on newly inserted empty parent', () => {
			const { container, rerenderEdit } = renderEdit( 'pwforms/buttons', {
				clientId: 'btns',
				isSelected: true,
			} );
			expect(
				container.querySelector( '[data-marker="InspectorControls"]' )
			).not.toBeNull();
			expect(
				blockEditorMock.useInnerBlocksProps.__lastProps
			).toMatchObject( {
				className: 'wp-block-buttons pwforms-buttons-editor',
			} );
			expect(
				container.querySelectorAll(
					'[data-inner-blocks="true"].wp-block-buttons.pwforms-buttons-editor'
				)
			).toHaveLength( 1 );
			expect(
				container.querySelector( '[data-marker="InnerBlocks"]' )
			).toBeNull();
			expect(
				blockEditorMock.useInnerBlocksProps.__lastOptions.allowedBlocks
			).toEqual( buttonsMeta.allowedBlocks );
			expect(
				blockEditorMock.useInnerBlocksProps.__lastOptions.orientation
			).toBe( 'horizontal' );
			rerenderEdit( {
				isSelected: false,
				attributes: { layout: { type: 'flex', orientation: 'vertical' } },
			} );
			expect(
				container.querySelector( '[data-marker="InspectorControls"]' )
			).toBeNull();
			expect(
				blockEditorMock.useInnerBlocksProps.__lastOptions.orientation
			).toBe( 'vertical' );

			configureEditorStores( { wasBlockJustInserted: true } );
			renderEdit( 'pwforms/buttons', {
				clientId: 'btns-new',
				isSelected: false,
			} );
			expect( insertBlockSpy ).toHaveBeenCalledTimes( 1 );
			expect( insertBlockSpy ).toHaveBeenCalledWith(
				expect.objectContaining( {
					name: 'pwforms/button',
					attributes: expect.objectContaining( { action: 'submit' } ),
				} ),
				0,
				'btns-new',
				false
			);

			configureEditorStores( { wasBlockJustInserted: false } );
			renderEdit( 'pwforms/buttons', {
				clientId: 'btns-saved',
				isSelected: false,
			} );
			expect( insertBlockSpy ).not.toHaveBeenCalled();
		} );
	} );

	describe( 'pwforms/button action enum', () => {
		const setPages = ( ids, current ) =>
			configureEditorStores( {
				pagination: {
					parents: { 'btn-1': [ current ] },
					blocks: Object.fromEntries(
						ids.map( ( id ) => [
							id,
							{ clientId: id, name: 'pwforms/page' },
						] )
					),
					rootBlocks: ids.map( ( id ) => ( {
						clientId: id,
						name: 'pwforms/page',
					} ) ),
				},
			} );

		it.each( [
			[ 'previous', [ 'only' ], 'only', true ],
			[ 'next', [ 'only' ], 'only', true ],
			[ 'previous', [ 'first', 'last' ], 'first', true ],
			[ 'next', [ 'first', 'last' ], 'last', true ],
			[ 'previous', [ 'first', 'mid', 'last' ], 'mid', false ],
			[ 'next', [ 'first', 'mid', 'last' ], 'mid', false ],
			[ 'submit', [ 'only' ], 'only', false ],
			[ 'reset', [ 'only' ], 'only', false ],
		] )(
			'pagination warning for %s at %s -> %s',
			( action, pages, cur, warn ) => {
				setPages( pages, cur );
				const { container } = renderEdit( 'pwforms/button', {
					clientId: 'btn-1',
					attributes: { action },
				} );
				expect(
					Boolean(
						container.querySelector( '[data-marker="Notice"]' )
					)
				).toBe( warn );
			}
		);

		it( 'renders segmented ToggleGroupControl with 4 actions and updates action on click', () => {
			const setAttributes = jest.fn();
			const { container } = renderEdit( 'pwforms/button', {
				clientId: 'btn-1',
				attributes: { action: 'submit' },
				setAttributes,
			} );
			expect(
				container.querySelector( '[data-marker="ToggleGroupControl"]' )
			).not.toBeNull();
			expect(
				container.querySelector( '[data-marker="SelectControl"]' )
			).toBeNull();

			const radios = Array.from(
				container.querySelectorAll( '[role="radio"]' )
			);
			expect(
				radios.map( ( r ) => r.getAttribute( 'data-value' ) )
			).toEqual( [ 'submit', 'reset', 'next', 'previous' ] );
			click(
				radios.find(
					( r ) => r.getAttribute( 'data-value' ) === 'previous'
				)
			);
			expect( setAttributes ).toHaveBeenCalledWith( {
				action: 'previous',
			} );
		} );

		it.each( [
			[ 'submit', 'submit', 'submit' ],
			[ 'reset', 'reset', 'button' ],
			[ 'next', 'next', 'button' ],
			[ 'previous', 'previous', 'button' ],
			[ 'bogus', 'submit', 'submit' ],
		] )(
			'renders action=%s as %s with type=%s',
			( action, expAct, expType ) => {
				const { container } = renderEdit( 'pwforms/button', {
					attributes: { action },
				} );
				const btn = container.querySelector(
					'.pwforms-button-editor__control'
				);
				expect( btn.getAttribute( 'data-pwforms-action' ) ).toBe(
					expAct
				);
				expect( btn.getAttribute( 'type' ) ).toBe( expType );
			}
		);

		it( 'applies color, padding, and border block supports directly to the button element in the editor', () => {
			const { container } = renderEdit( 'pwforms/button', {
				attributes: {
					action: 'submit',
					text: 'Styled',
					textColor: 'base',
					backgroundColor: 'contrast',
					borderColor: 'primary',
					style: {
						spacing: {
							padding: {
								top: '10px',
								right: '24px',
								bottom: '10px',
								left: '24px',
							},
						},
						border: {
							width: '2px',
							radius: '0px',
						},
					},
				},
			} );
			const btn = container.querySelector(
				'.pwforms-button-editor__control'
			);
			expect( btn.className ).toContain( 'has-base-color' );
			expect( btn.className ).toContain( 'has-contrast-background-color' );
			expect( btn.className ).toContain( 'has-primary-border-color' );
			expect( btn.className ).toContain( 'no-border-radius' );
			expect( btn.style.paddingTop ).toBe( '10px' );
			expect( btn.style.paddingRight ).toBe( '24px' );
			expect( btn.style.borderWidth ).toBe( '2px' );
			expect( btn.style.borderRadius ).toBe( '0px' );
		} );
	} );

	describe( 'pwforms/textfield variations & type transitions', () => {
		const variations = () =>
			registeredBlocks[ 'pwforms/textfield' ].variations;

		it( 'registers all 10 variations with inputType-only isActive, non-transform scope, and Password defaults', () => {
			expect( variations().map( ( v ) => v.name ) ).toEqual(
				TEXTFIELD_TYPES
			);
			expect(
				variations()
					.filter( ( v ) => v.isDefault )
					.map( ( v ) => v.name )
			).toEqual( [ 'text' ] );
			for ( const v of variations() ) {
				expect( v.attributes.inputType ).toBe( v.name );
				expect( v.scope ).toEqual( [ 'inserter', 'block' ] );
				expect( v.isActive ).toEqual( [ 'inputType' ] );
			}
			expect(
				variations().find( ( v ) => v.name === 'password' ).attributes
			).toMatchObject( { defaultValue: '', autocomplete: 'off' } );
			expect( registeredBlocks[ 'pwforms/textfield' ].save() ).toBeNull();
		} );

		it.each( TEXTFIELD_TYPES )(
			'resolves active variation solely from inputType=%s',
			( inputType ) => {
				const resolved = variations().find( ( v ) =>
					v.isActive.every(
						( a ) =>
							( { inputType, label: 'Custom' } )[ a ] ===
							v.attributes[ a ]
					)
				);
				expect( resolved?.name ).toBe( inputType );
			}
		);

		it( 'builds atomic Email -> Phone patch and clears source-only structured attrs', () => {
			const required = {
				id: '00000000-0000-4000-8000-000000000001',
				type: 'required',
				parameters: {},
				messageMode: 'custom',
				message: 'Keep.',
			};
			const defs = {
				required: ruleDef( 'required', [ 'email', 'tel' ] ),
				email_format: ruleDef(
					'email_format',
					[ 'email' ],
					[ 'email' ]
				),
				phone_format: ruleDef( 'phone_format', [ 'tel' ], [ 'tel' ] ),
			};
			const telPatch = textFieldVariationPatch(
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
				variations().find( ( v ) => v.name === 'tel' ),
				defs
			);
			expect( telPatch.inputType ).toBe( 'tel' );
			expect( telPatch.validationRules ).toEqual( [
				required,
				expect.objectContaining( {
					id: 'mandatory-phone-format',
					type: 'phone_format',
				} ),
			] );

			const emailPatch = textFieldVariationPatch(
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
				variations().find( ( v ) => v.name === 'email' ),
				{}
			);
			expect( emailPatch ).toMatchObject( {
				inputType: 'email',
				decimalPlaces: undefined,
				decimalSeparator: undefined,
				groupingSeparator: undefined,
				currencySymbol: undefined,
				currencyPosition: undefined,
				formatPattern: undefined,
				autocomplete: undefined,
			} );
		} );
	} );

	describe( 'block transforms', () => {
		const findTransform = ( from, to ) =>
			registeredBlocks[ from ].transforms.to.find(
				( t ) => t.blocks[ 0 ] === to
			);

		it( 'transforms textfield <-> textarea preserving purpose, visibilityCondition, and reconciled rules', () => {
			const toArea = findTransform(
				'pwforms/textfield',
				'pwforms/textarea'
			);
			const toText = findTransform(
				'pwforms/textarea',
				'pwforms/textfield'
			);
			expect(
				toArea.transform( { semanticPurpose: '' } ).attributes
					.semanticPurpose
			).toBe( 'inherit' );
			expect(
				toArea.transform( { semanticPurpose: 'message' } ).attributes
					.semanticPurpose
			).toBe( 'message' );
			expect(
				toText.transform( { semanticPurpose: 'message' } ).attributes
					.semanticPurpose
			).toBe( 'message' );

			window.pwformsEditorConfig = {
				validationRuleDefinitions: {
					required: ruleDef( 'required', [ 'email', 'textarea' ] ),
					email_format: ruleDef(
						'email_format',
						[ 'email' ],
						[ 'email' ]
					),
				},
			};
			const required = {
				id: '00000000-0000-4000-8000-000000000001',
				type: 'required',
				parameters: {},
				messageMode: 'custom',
				message: 'Req.',
			};
			const converted = toArea.transform( {
				inputType: 'email',
				visibilityCondition: '=%plan% == "pro"',
				validationRules: [
					required,
					{
						id: 'mandatory-email-format',
						type: 'email_format',
						parameters: {},
						messageMode: 'custom',
						message: 'Email.',
					},
				],
			} );
			expect( converted.attributes.validationRules ).toEqual( [
				required,
			] );
			expect( converted.attributes.visibilityCondition ).toBe(
				'=%plan% == "pro"'
			);
		} );

		it.each( [ 'pwforms/radio-buttons', 'pwforms/dropdown' ] )(
			'transforms multiple-checkboxes <-> %s preserving defaults and shared attributes',
			( single ) => {
				const toSingle = findTransform(
					'pwforms/multiple-checkboxes',
					single
				).transform( {
					fieldKey: 'plan',
					label: 'Plan',
					validationRules: [ { type: 'required' } ],
					options: [
						opt( 'basic', 'Basic', { defaultChecked: false } ),
						opt( 'pro', 'Pro', { defaultChecked: true } ),
						opt( 'team', 'Team', { defaultChecked: true } ),
					],
				} ).attributes;
				expect( toSingle ).toMatchObject( {
					fieldKey: 'plan',
					label: 'Plan',
					defaultMode: 'option',
					defaultValue: 'pro',
					validationRules: [ { type: 'required' } ],
				} );
				expect( toSingle.options.map( ( o ) => o.value ) ).toEqual( [
					'basic',
					'pro',
					'team',
				] );

				const toMulti = findTransform(
					single,
					'pwforms/multiple-checkboxes'
				);
				expect(
					toMulti
						.transform( {
							defaultMode: 'option',
							defaultValue: 'pro',
							options: [
								opt( 'basic', 'Basic', {
									defaultChecked: true,
								} ),
								opt( 'pro', 'Pro' ),
								opt( 'pro', 'Dup Pro' ),
							],
						} )
						.attributes.options.map( ( o ) => o.defaultChecked )
				).toEqual( [ false, true, false ] );
				expect(
					toMulti
						.transform( {
							defaultMode: 'option',
							defaultValue: '',
							options: [
								opt( '', 'Empty', { defaultChecked: true } ),
								opt( 'pro', 'Pro', { defaultChecked: true } ),
							],
						} )
						.attributes.options.map( ( o ) => o.defaultChecked )
				).toEqual( [ false, false ] );
			}
		);

		it.each( [
			[ 'pwforms/radio-buttons', 'pwforms/dropdown' ],
			[ 'pwforms/dropdown', 'pwforms/radio-buttons' ],
		] )(
			'transforms %s -> %s preserving defaults, custom formulas, and target-owned placeholder',
			( source, target ) => {
				const tr = findTransform( source, target );
				const literal = tr.transform( {
					fieldKey: 'plan',
					placeholder: 'Choose',
					showPlaceholder: false,
					defaultMode: 'option',
					defaultValue: 'pro',
					options: [ opt( 'basic', 'Basic' ), opt( 'pro', 'Pro' ) ],
				} ).attributes;
				expect( literal ).toMatchObject( {
					fieldKey: 'plan',
					defaultMode: 'option',
					defaultValue: 'pro',
				} );
				expect( 'placeholder' in literal ).toBe(
					target === 'pwforms/dropdown'
				);
				expect( 'showPlaceholder' in literal ).toBe(
					target === 'pwforms/dropdown'
				);

				expect(
					tr.transform( {
						defaultMode: 'custom',
						defaultValue: '=(toUpper(%plan%))',
						options: [ opt( 'pro', 'Pro' ) ],
					} ).attributes
				).toMatchObject( {
					defaultMode: 'custom',
					defaultValue: '=(toUpper(%plan%))',
				} );
			}
		);
	} );

	describe( 'field block inspector & canvas contracts', () => {
		it.each( FIELD_BLOCKS )(
			'%s exposes open Settings first, Validation after, Label without Field key, and no deprecated __next flags',
			( name ) => {
				const { container } = renderEdit( name );
				const labels = labelsOf( container );
				expect( labels ).toContain( 'Label' );
				expect( labels ).not.toContain( 'Field key' );

				const panels = Array.from(
					container.querySelectorAll( '[data-marker="PanelBody"]' )
				);
				expect( panels[ 0 ].getAttribute( 'data-initial-open' ) ).toBe(
					'true'
				);
				expect(
					panels.findIndex(
						( p ) => p.getAttribute( 'data-title' ) === 'Validation'
					)
				).toBeGreaterThan( 0 );

				const controls = Array.from(
					container.querySelectorAll(
						'[data-marker="TextControl"], [data-marker="SelectControl"], [data-marker="TextareaControl"]'
					)
				);
				expect( controls.length ).toBeGreaterThan( 0 );
				expect(
					controls.every(
						( n ) =>
							n.getAttribute( 'data-next40' ) === '0' &&
							n.getAttribute( 'data-nomargin' ) === '0'
					)
				).toBe( true );
			}
		);

		it( 'synchronizes textfield Label setting and keeps inside-label mode canvas-editable', () => {
			const setAttributes = jest.fn();
			const { container } = renderEdit( 'pwforms/textfield', {
				attributes: { label: 'Before' },
				setAttributes,
			} );
			changeValue(
				controlInput( container, 'TextControl', 'Label' ),
				'After'
			);
			expect( setAttributes ).toHaveBeenCalledWith( { label: 'After' } );

			configureEditorStores( { labelPosition: 'inside' } );
			const inside = renderEdit( 'pwforms/textfield', {
				attributes: { label: 'Inside' },
			} );
			expect(
				inside.container
					.querySelector(
						'.pwforms-field__control [data-marker="RichText"]'
					)
					?.getAttribute( 'data-value' )
			).toBe( 'Inside' );
		} );

		it.each( [
			[ 'missing', {} ],
			[ 'blank', { value: '' } ],
			[ 'whitespace-only', { value: ' \t ' } ],
		] )( 'repairs %s single-checkbox value once on mount', ( _, attrs ) => {
			const setAttributes = jest.fn();
			const { rerenderEdit } = renderEdit( 'pwforms/single-checkbox', {
				attributes: attrs,
				setAttributes,
			} );
			expect( setAttributes ).toHaveBeenCalledTimes( 1 );
			expect( setAttributes ).toHaveBeenCalledWith( { value: 'yes' } );
			const second = jest.fn();
			rerenderEdit( { attributes: attrs, setAttributes: second } );
			expect( second ).not.toHaveBeenCalled();
		} );

		it( 'preserves nonblank single-checkbox value on mount and repairs clearing it', () => {
			const setAttributes = jest.fn();
			const { container } = renderEdit( 'pwforms/single-checkbox', {
				attributes: { value: 'accepted' },
				setAttributes,
			} );
			expect( setAttributes ).not.toHaveBeenCalled();
			changeValue(
				controlInput( container, 'TextControl', 'Value' ),
				''
			);
			expect( setAttributes ).toHaveBeenCalledWith( { value: 'yes' } );
		} );

		it.each( [
			...FIELD_BLOCKS.map( ( name ) => [
				name,
				{ label: '' },
				'[data-marker="RichText"].pwforms-field__label, .pwforms-field__label [data-marker="RichText"], .pwforms-field__control [data-marker="RichText"]',
			] ),
			[
				'pwforms/button',
				{ text: '' },
				'.pwforms-button-editor__control [data-marker="RichText"]',
			],
		] )(
			'%s keeps intentionally empty canvas text empty',
			( name, attributes, selector ) => {
				const { container } = renderEdit( name, { attributes } );
				const editor = container.querySelector( selector );
				expect( editor ).not.toBeNull();
				expect( editor.getAttribute( 'data-value' ) ).toBe( '' );
				expect( labelsOf( container ).includes( 'Text' ) ).toBe(
					false
				);
			}
		);
	} );

	describe( 'choice options table & defaults', () => {
		const twoOpts = [ opt( 'a', 'A' ), opt( 'b', 'B' ) ];
		const dupOpts = [
			opt( 'same', 'First' ),
			opt( 'same', 'Second' ),
			opt( 'other', 'Other' ),
		];

		it.each( [ 'pwforms/multiple-checkboxes', 'pwforms/radio-buttons' ] )(
			'%s renders options table with read-only labels and accessible duplicate/blank errors',
			( name ) => {
				const setAttributes = jest.fn();
				const options = [ opt( 'same', '' ), opt( 'same', 'Second' ) ];
				const { container } = renderEdit( name, {
					attributes: { options },
					setAttributes,
				} );

				expect(
					container.querySelectorAll( '.pwforms-options-table__row' )
				).toHaveLength( 2 );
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

				const valueInputs = container.querySelectorAll(
					'[data-marker="TextControl"][data-label="Option value"] input'
				);
				expect( valueInputs[ 0 ].getAttribute( 'aria-invalid' ) ).toBe(
					'true'
				);
				expect(
					container.querySelector(
						`#${ valueInputs[ 0 ].getAttribute(
							'aria-describedby'
						) }`
					)
				).not.toBeNull();
				expect(
					container.querySelector( '[data-marker="Notice"]' )
				).not.toBeNull();

				const canvasLabel = container.querySelector(
					'#pwforms-choice-client-1-option-1-label'
				);
				expect( canvasLabel.getAttribute( 'aria-invalid' ) ).toBe(
					'true'
				);
				expect(
					container.querySelector(
						`#${ canvasLabel.getAttribute(
							'aria-describedby'
						) }[role="alert"]`
					)
				).not.toBeNull();

				changeValue( valueInputs[ 1 ], 'different' );
				expect( setAttributes ).toHaveBeenCalledWith( {
					options: [
						options[ 0 ],
						{ ...options[ 1 ], value: 'different' },
					],
				} );
				expect( options.map( ( o ) => o.value ) ).toEqual( [
					'same',
					'same',
				] );
			}
		);

		it( 'distinguishes none vs empty option and hides custom formulas from radio canvas', () => {
			const setNone = jest.fn();
			const emptyView = renderEdit( 'pwforms/radio-buttons', {
				attributes: {
					defaultMode: 'option',
					defaultValue: '',
					options: [ opt( '', '' ), opt( 'v', 'V' ) ],
				},
				setAttributes: setNone,
			} );
			const selectEl = controlInput(
				emptyView.container,
				'SelectControl',
				'Default value'
			);
			expect( selectEl.value ).toBe( 'none' );
			expect(
				Array.from(
					emptyView.container.querySelectorAll(
						'.pwforms-field__choices input[type="radio"]'
					)
				).some( ( r ) => r.checked )
			).toBe( false );
			changeValue( selectEl, 'none' );
			expect( setNone ).toHaveBeenCalledWith( {
				defaultMode: 'option',
				defaultValue: '',
			} );

			const customView = renderEdit( 'pwforms/radio-buttons', {
				attributes: {
					options: twoOpts,
					defaultMode: 'custom',
					defaultValue: '=(%price% > 10)',
				},
			} );
			expect(
				controlInput(
					customView.container,
					'SelectControl',
					'Default value'
				).value
			).toBe( 'custom' );
			expect(
				customView.container.querySelector(
					'[data-marker="TextControl"][data-label="Custom default value"]'
				)
			).not.toBeNull();
		} );

		it.each( [
			[
				'renames selected literal default',
				{ options: twoOpts, defaultMode: 'option', defaultValue: 'a' },
				0,
				'starter',
				{
					options: [ opt( 'starter', 'A' ), opt( 'b', 'B' ) ],
					defaultValue: 'starter',
				},
			],
			[
				'leaves custom formula untouched on rename',
				{
					options: twoOpts,
					defaultMode: 'custom',
					defaultValue: '=(%plan%)',
				},
				0,
				'starter',
				{ options: [ opt( 'starter', 'A' ), opt( 'b', 'B' ) ] },
			],
			[
				'leaves default untouched when editing later duplicate',
				{
					options: dupOpts,
					defaultMode: 'option',
					defaultValue: 'same',
				},
				1,
				'second',
				{
					options: [
						dupOpts[ 0 ],
						opt( 'second', 'Second' ),
						dupOpts[ 2 ],
					],
				},
			],
			[
				'leaves default untouched on colliding rename',
				{
					options: [
						opt( 'option-1', 'Basic' ),
						opt( 'pro', 'Pro' ),
					],
					defaultMode: 'option',
					defaultValue: 'pro',
				},
				1,
				'option-1',
				{
					options: [
						opt( 'option-1', 'Basic' ),
						opt( 'option-1', 'Pro' ),
					],
				},
			],
		] )(
			'radio option edit: %s',
			( _, attributes, idx, next, expected ) => {
				const setAttributes = jest.fn();
				const { container } = renderEdit( 'pwforms/radio-buttons', {
					attributes,
					setAttributes,
				} );
				changeValue(
					container.querySelectorAll(
						'[data-marker="TextControl"][data-label="Option value"] input'
					)[ idx ],
					next
				);
				expect( setAttributes ).toHaveBeenCalledWith( expected );
			}
		);

		it.each( [
			[
				'later duplicate preserves default',
				'option',
				'same',
				1,
				{ options: [ dupOpts[ 0 ], dupOpts[ 2 ] ] },
			],
			[
				'first duplicate clears default',
				'option',
				'same',
				0,
				{ options: [ dupOpts[ 1 ], dupOpts[ 2 ] ], defaultValue: '' },
			],
			[
				'custom formula preserved',
				'custom',
				'=(%plan%)',
				0,
				{ options: [ dupOpts[ 1 ], dupOpts[ 2 ] ] },
			],
		] )(
			'radio option removal: %s',
			( _, defaultMode, defaultValue, idx, expected ) => {
				const setAttributes = jest.fn();
				const { container } = renderEdit( 'pwforms/radio-buttons', {
					attributes: { options: dupOpts, defaultMode, defaultValue },
					setAttributes,
				} );
				click(
					container
						.querySelectorAll( '.pwforms-options-table__row' )
						[ idx ].querySelector( '[aria-label="Remove option"]' )
				);
				expect( setAttributes ).toHaveBeenCalledWith( expected );
			}
		);

		it( 'allows multiple checkbox defaults, keeps canvas previews inert, and appends unique rows', () => {
			const setMulti = jest.fn();
			const multi = renderEdit( 'pwforms/multiple-checkboxes', {
				attributes: {
					options: [
						opt( 'a', 'A', { defaultChecked: true } ),
						opt( 'b', 'B', { defaultChecked: true } ),
					],
				},
				setAttributes: setMulti,
			} );
			expect(
				multi.container.querySelectorAll(
					'[data-marker="CheckboxControl"][data-label^="Default:"]'
				)
			).toHaveLength( 2 );

			const single = renderEdit( 'pwforms/single-checkbox', {
				attributes: { label: 'Terms', defaultChecked: true },
			} );
			const radio = renderEdit( 'pwforms/radio-buttons', {
				attributes: { options: twoOpts, defaultValue: 'a' },
			} );

			for ( const preview of [
				multi.container.querySelector(
					'.pwforms-field__choices input'
				),
				single.container.querySelector(
					'input[aria-hidden="true"][type="checkbox"]'
				),
				radio.container.querySelector(
					'.pwforms-field__choices input'
				),
			] ) {
				expect( preview ).not.toBeNull();
				expect( [
					preview.disabled,
					preview.checked,
					preview.readOnly,
					preview.tabIndex,
					preview.getAttribute( 'aria-hidden' ),
				] ).toEqual( [ false, true, true, -1, 'true' ] );
			}
			click(
				multi.container.querySelector( '.pwforms-field__choices input' )
			);
			expect( setMulti ).not.toHaveBeenCalled();

			const addSpy = jest.fn();
			const addView = renderEdit( 'pwforms/radio-buttons', {
				attributes: { options: twoOpts },
				setAttributes: addSpy,
			} );
			click(
				addView.container.querySelector( '.pwforms-options-table__add' )
			);
			const added = addSpy.mock.calls[ 0 ][ 0 ].options;
			expect( added ).toHaveLength( 3 );
			expect( added[ 2 ].value ).toBeTruthy();
			expect( new Set( added.map( ( o ) => o.value ) ).size ).toBe( 3 );
		} );
	} );

	describe( 'dropdown options modal & placeholder toggle', () => {
		it( 'toggles canvas placeholder visibility and keeps custom formulas off the canvas', () => {
			const opts = [ opt( 'a', 'A' ), opt( 'b', 'B' ) ];
			const shown = renderEdit( 'pwforms/dropdown', {
				attributes: { options: opts },
			} );
			expect(
				shown.container.querySelector(
					'[data-marker="ToggleControl"][data-label="Show placeholder option"]'
				)
			).not.toBeNull();
			expect(
				shown.container.querySelector(
					'.pwforms-dropdown-editor__option.is-placeholder'
				)
			).not.toBeNull();

			const hidden = renderEdit( 'pwforms/dropdown', {
				attributes: {
					showPlaceholder: false,
					defaultValue: 'b',
					options: opts,
				},
			} );
			expect(
				hidden.container.querySelector(
					'.pwforms-dropdown-editor__option.is-placeholder'
				)
			).toBeNull();
			expect(
				hidden.container.querySelector(
					'.pwforms-dropdown-editor__value'
				).textContent
			).toBe( 'B' );

			const formula = '=(toUpper(%country%))';
			const custom = renderEdit( 'pwforms/dropdown', {
				attributes: {
					defaultMode: 'custom',
					defaultValue: formula,
					options: [ opt( 'ch', 'Switzerland' ) ],
				},
			} );
			expect(
				controlInput(
					custom.container,
					'SelectControl',
					'Default value'
				).value
			).toBe( 'custom' );
			expect(
				custom.container.querySelector(
					'.pwforms-dropdown-editor__control'
				).textContent
			).not.toContain( formula );
		} );

		it( 'commits on Apply with focus return, preserves custom formula, and discards on Cancel', () => {
			const setAttributes = jest.fn();
			const options = [
				opt( 'a', 'A', { custom: true } ),
				opt( 'b', 'B' ),
			];
			const { container } = renderEdit( 'pwforms/dropdown', {
				attributes: { options, defaultValue: 'a' },
				setAttributes,
			} );

			expect(
				container.querySelector( '.pwforms-options-table' )
			).toBeNull();
			const trigger = container.querySelector(
				'button[aria-haspopup="dialog"]'
			);
			expect( trigger.getAttribute( 'data-variant' ) ).toBe(
				'secondary'
			);

			act( () => trigger.focus() );
			click( trigger );
			expect( setAttributes ).not.toHaveBeenCalled();
			const dialog = container.querySelector( '[role="dialog"]' );
			expect( dialog ).not.toBeNull();

			click( buttonByText( dialog, 'Apply' ) );
			expect( setAttributes ).toHaveBeenCalledWith( {
				options,
				defaultValue: 'a',
			} );
			expect( document.activeElement ).toBe( trigger );

			setAttributes.mockClear();
			click( trigger );
			click( buttonByText( container, 'Cancel' ) );
			expect( setAttributes ).not.toHaveBeenCalled();
			expect( container.querySelector( '[role="dialog"]' ) ).toBeNull();

			const customSpy = jest.fn();
			const source = '=(toUpper(%country%))';
			const customView = renderEdit( 'pwforms/dropdown', {
				attributes: {
					defaultMode: 'custom',
					defaultValue: source,
					options,
				},
				setAttributes: customSpy,
			} );
			click(
				customView.container.querySelector(
					'button[aria-haspopup="dialog"]'
				)
			);
			const customDialog =
				customView.container.querySelector( '[role="dialog"]' );
			expect(
				customDialog.querySelector( 'input[type="radio"]' )
			).toBeNull();
			click( buttonByText( customDialog, 'Apply' ) );
			expect( customSpy ).toHaveBeenCalledWith( {
				options,
				defaultValue: source,
			} );
		} );
	} );

	describe( 'text/textarea validation & structural controls', () => {
		it.each( [ 'pwforms/textfield', 'pwforms/textarea' ] )(
			'%s uses semantic Validation controls and routes canvas edits to placeholder or raw formula',
			( name ) => {
				const setPlaceholder = jest.fn();
				const normal = renderEdit( name, {
					attributes: { label: 'Field' },
					setAttributes: setPlaceholder,
				} );
				const labels = labelsOf( normal.container );
				expect( labels ).toEqual(
					expect.arrayContaining( [
						'Label',
						'Placeholder',
						'Default value',
						'Required',
					] )
				);
				expect( labels ).not.toContain( 'Minimum length' );
				expect( labels ).not.toContain( 'Maximum length' );
				expect( labels ).not.toContain(
					'Pattern (regular expression)'
				);

				changeValue(
					normal.container.querySelector( '.pwforms-field__control' ),
					'Type here'
				);
				expect( setPlaceholder ).toHaveBeenCalledWith( {
					placeholder: 'Type here',
				} );
				for ( const [ patch ] of setPlaceholder.mock.calls ) {
					expect( patch ).not.toHaveProperty( 'defaultValue' );
				}

				const setFormula = jest.fn();
				const formulaView = renderEdit( name, {
					attributes: {
						label: 'Total',
						placeholder: 'Hint',
						defaultValue: '=(%price% * 2)',
					},
					setAttributes: setFormula,
				} );
				const canvas = formulaView.container.querySelector(
					'.pwforms-field__control'
				);
				expect( canvas.value ).toBe( '=(%price% * 2)' );
				changeValue( canvas, '=(%price% * 3)' );
				expect( setFormula ).toHaveBeenCalledWith( {
					defaultValue: '=(%price% * 3)',
				} );
			}
		);

		it( 'passes textarea field type to the validation rules modal', () => {
			window.pwformsEditorConfig = {
				validationRuleDefinitions: Object.fromEntries(
					[
						[ 'required', 'Required', 'standard', true ],
						[
							'minimum_length',
							'Minimum length',
							'standard',
							true,
						],
						[ 'custom_formula', 'Custom Formula', 'custom', false ],
					].map( ( [ type, label, group, singleton ] ) => [
						type,
						ruleDef( type, [ 'textarea' ], [], {
							label,
							description: `${ label } desc`,
							singleton,
							defaultMessage: 'Invalid.',
							editor: { group, parameters: [] },
						} ),
					] )
				),
			};
			const { container } = renderEdit( 'pwforms/textarea', {
				attributes: { validationRules: [] },
			} );
			click( buttonByText( container, 'Manage validation rules' ) );
			click(
				container.querySelector( '[data-marker="Dropdown"] button' )
			);
			expect(
				Array.from(
					container.querySelectorAll( '[data-marker="MenuItem"]' )
				).map( ( el ) => el.firstChild.textContent )
			).toEqual( [ 'Required', 'Minimum length', 'Custom Formula' ] );
		} );

		it.each( [
			[ 'number', {}, [ 'Label' ], [ 'Pattern', 'Minimum length' ] ],
			[
				'date',
				{ formatPattern: 'DD.MM.YYYY' },
				[ 'Pattern' ],
				[ 'Minimum length' ],
			],
			[
				'time',
				{ formatPattern: 'HH:MM' },
				[ 'Pattern' ],
				[ 'Minimum length' ],
			],
			[
				'currency',
				{
					decimalPlaces: 2,
					decimalSeparator: '.',
					groupingSeparator: '',
					currencySymbol: 'CHF',
					currencyPosition: 'left',
				},
				[
					'Fractional digits',
					'Decimal separator',
					'Thousands separator',
					'Currency symbol',
					'Currency position',
				],
				[ 'Minimum length', 'Minimum', 'Maximum' ],
			],
		] )(
			'exposes only applicable structural controls for %s',
			( inputType, extra, present, absent ) => {
				const { container } = renderEdit( 'pwforms/textfield', {
					attributes: { inputType, ...extra },
				} );
				const labels = labelsOf( container );
				for ( const l of present ) {
					expect( labels ).toContain( l );
				}
				for ( const l of absent ) {
					expect( labels ).not.toContain( l );
				}
			}
		);

		it( 'strips unsafe password defaultValue and limits autocomplete options', () => {
			const setAttributes = jest.fn();
			const { container } = renderEdit( 'pwforms/textfield', {
				attributes: {
					inputType: 'password',
					defaultValue: '=unsafe()',
					autocomplete: 'new-password',
				},
				setAttributes,
			} );
			const autocomplete = container.querySelector(
				'[data-marker="SelectControl"][data-label="Autocomplete"]'
			);
			expect( labelsOf( container ) ).not.toContain( 'Default value' );
			expect( autocomplete.getAttribute( 'data-value' ) ).toBe(
				'new-password'
			);
			expect(
				JSON.parse( autocomplete.getAttribute( 'data-options' ) )
			).toEqual( [ 'off', 'current-password', 'new-password' ] );
			expect( setAttributes ).toHaveBeenCalledWith( {
				defaultValue: '',
			} );
		} );
	} );

	describe( 'pwforms/form embed edit', () => {
		const renderEmbed = async ( {
			isPreview = false,
			attributes = { formId: 0 },
			forms = [],
			setAttributes = jest.fn(),
		} = {} ) => {
			apiFetch.mockReset();
			apiFetch.mockResolvedValue( forms );
			const Edit = registeredBlocks[ 'pwforms/form' ].edit;
			const view = mount(
				React.createElement(
					Disabled.Context.Provider,
					{ value: isPreview },
					React.createElement( Edit, { attributes, setAttributes } )
				)
			);
			await flushMicrotasks();
			return view;
		};

		it( 'renders SelectControl placeholder when unselected, empty state with no forms, and skips apiFetch in preview', async () => {
			const populated = await renderEmbed( {
				forms: [ { id: 7, title: 'Contact' } ],
			} );
			expect(
				populated.container.firstElementChild.classList.contains(
					'pwforms-editor-placeholder'
				)
			).toBe( true );
			expect(
				populated.container.querySelector(
					'[data-marker="Placeholder"] [data-marker="SelectControl"]'
				)
			).not.toBeNull();
			expect(
				populated.container.querySelector(
					'[data-marker="ComboboxControl"]'
				)
			).toBeNull();

			const empty = await renderEmbed( { forms: [] } );
			expect(
				empty.container.querySelector(
					'[data-marker="Placeholder"] [data-marker="SelectControl"]'
				)
			).toBeNull();
			expect(
				empty.container.querySelector(
					'.pwforms-embed-placeholder__empty'
				)
			).not.toBeNull();

			await renderEmbed( { isPreview: true } );
			expect( apiFetch ).not.toHaveBeenCalled();
			await renderEmbed( { isPreview: false } );
			expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'renders Disabled ServerSideRender first-page preview and resets overrides on form switch', async () => {
			const setAttributes = jest.fn();
			const { container } = await renderEmbed( {
				attributes: {
					formId: 42,
					overrideLabelPosition: true,
					labelPosition: 'inside',
					overrideRedirect: true,
					redirectUrl: 'https://old.example/',
					overrideActions: true,
					actions: [ { type: 'email', settings: { to: '%old%' } } ],
				},
				forms: [
					{ id: 42, title: 'Old' },
					{ id: 99, title: 'New' },
				],
				setAttributes,
			} );

			expect(
				container.firstElementChild.classList.contains(
					'pwforms-embed-selected'
				)
			).toBe( true );
			expect(
				container.querySelector( '[data-marker="Placeholder"]' )
			).toBeNull();
			expect(
				container.querySelector( 'a[target="_blank"]' )
			).toBeNull();

			const ssr = container.querySelector(
				'[data-marker="Disabled"] [data-marker="ServerSideRender"]'
			);
			expect( ssr.getAttribute( 'data-pwforms-ssr' ) ).toBe(
				'pwforms/form'
			);
			expect(
				JSON.parse( ssr.getAttribute( 'data-attributes' ) )
			).toMatchObject( { formId: 42, previewFirstPageOnly: true } );
			expect(
				container.querySelector(
					'[data-marker="BlockControls"] button[aria-label="Edit form"]'
				)
			).not.toBeNull();
			expect(
				buttonByText( container, 'Override form settings' )
			).toBeDefined();

			changeValue(
				controlInput( container, 'SelectControl', 'Selected form' ),
				'99'
			);
			expect( setAttributes ).toHaveBeenCalledWith( {
				formId: 99,
				overrideLabelPosition: false,
				labelPosition: 'left',
				overrideRedirect: false,
				redirectUrl: '',
				overrideActions: false,
				actions: [],
			} );
		} );

		it( 'always full-page navigates to post.php (never in-place entity switch) and supports openNewTab', async () => {
			const navigateSpy = jest
				.spyOn( pwformsNavigation, 'navigate' )
				.mockImplementation( () => {} );
			const openSpy = jest
				.spyOn( window, 'open' )
				.mockImplementation( () => {} );
			try {
				const entityNav = jest.fn();
				for ( const handler of [ undefined, entityNav ] ) {
					configureEditorStores( {
						onNavigateToEntityRecord: handler,
					} );
					navigateSpy.mockClear();
					const { container } = await renderEmbed( {
						attributes: { formId: 42 },
						forms: [ { id: 42, title: 'Contact' } ],
					} );
					click(
						container.querySelector(
							'[data-marker="BlockControls"] button[aria-label="Edit form"]'
						)
					);
					expect( navigateSpy ).toHaveBeenCalledWith(
						'post.php?post=42&action=edit'
					);
				}
				expect( entityNav ).not.toHaveBeenCalled();
				pwformsNavigation.openNewTab( 'post.php?post=42&action=edit' );
				expect( openSpy ).toHaveBeenCalledWith(
					'post.php?post=42&action=edit',
					'_blank',
					'noopener'
				);
			} finally {
				navigateSpy.mockRestore();
				openSpy.mockRestore();
			}
		} );
	} );
} );
