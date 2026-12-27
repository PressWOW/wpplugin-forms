const React = require( 'react' );
const { act } = require( 'react' );
const { createRoot } = require( 'react-dom/client' );

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

let mockBlocks = [];
let mockFormulaProps = null;
let mockPostType = null;
let mockHasEditorStore = true;
const mockAddFilter = jest.fn();

jest.mock(
	'@wordpress/block-editor',
	() => {
		const react = require( 'react' );
		return {
			InspectorControls: ( props ) =>
				react.createElement(
				'aside',
				{ 'data-marker': 'InspectorControls' },
				props.children
			),
		};
	},
	{ virtual: true }
);

jest.mock(
	'@wordpress/components',
	() => {
		const react = require( 'react' );
		return {
			PanelBody: ( props ) =>
				react.createElement(
				'section',
				{ 'data-title': props.title },
				props.children
			),
		};
	},
	{ virtual: true }
);

jest.mock(
	'@wordpress/compose',
	() => ( {
		createHigherOrderComponent: ( factory ) => factory,
	} ),
	{ virtual: true }
);

jest.mock(
	'@wordpress/data',
	() => ( {
		useSelect: ( callback ) =>
			callback( ( storeName ) => {
				if ( storeName === 'core/block-editor' ) {
					return { getBlocks: () => mockBlocks };
				}
				if ( storeName === 'core/editor' && mockHasEditorStore ) {
					return { getCurrentPostType: () => mockPostType };
				}
				return undefined;
			} ),
	} ),
	{ virtual: true }
);

jest.mock(
	'@wordpress/hooks',
	() => ( { addFilter: mockAddFilter } ),
	{ virtual: true }
);

jest.mock(
	'@wordpress/i18n',
	() => ( {
		__: ( text ) => text,
		sprintf: ( text, ...values ) =>
			text.replace( /%s/g, () => String( values.shift() ) ),
	} ),
	{ virtual: true }
);

jest.mock(
	'../../src/js/editor/formulas/FormulaTextControl',
	() => {
		const react = require( 'react' );
		return {
			FormulaTextControl: ( props ) => {
			mockFormulaProps = props;
			return react.createElement( 'button', {
				'data-marker': 'FormulaTextControl',
				onClick: () => props.onChange( '=%first% == "yes"' ),
			} );
		},
		};
	}
);

const {
	CORE_VISIBILITY_BLOCKS,
	addVisibilityConditionAttribute,
	getVisibilityBlockContext,
	getVisibilityDocumentIndex,
	isVisibilityAvailable,
	isVisibilityEligibleBlock,
	registerBlockVisibility,
	visibilityDiagnosticMessage,
	visibilityIndicatorClassName,
	withVisibilityControls,
	withVisibilityIndicator,
} = require( '../../src/js/editor/conditions/block-visibility' );

const field = ( clientId, fieldKey, label = fieldKey ) => ( {
	clientId,
	name: 'pwforms/textfield',
	attributes: { fieldKey, label },
	innerBlocks: [],
} );

const block = ( clientId, name, innerBlocks = [], attributes = {} ) => ( {
	clientId,
	name,
	attributes,
	innerBlocks,
} );

describe( 'conditional visibility editor extension', () => {
	beforeEach( () => {
		mockBlocks = [];
		mockFormulaProps = null;
		mockPostType = null;
		mockHasEditorStore = true;
	} );

	it( 'registers its three Gutenberg filters only once', () => {
		expect( mockAddFilter.mock.calls.map( ( call ) => call.slice( 0, 2 ) ) )
			.toEqual( [
				[
					'blocks.registerBlockType',
					'presswow-forms/visibility-attribute',
				],
				[ 'editor.BlockEdit', 'presswow-forms/visibility-controls' ],
				[
					'editor.BlockListBlock',
					'presswow-forms/visibility-indicator',
				],
			] );
		registerBlockVisibility();
		expect( mockAddFilter ).toHaveBeenCalledTimes( 3 );
	} );

	it( 'registers the exact supported Core block set and excludes buttons', () => {
		expect( CORE_VISIBILITY_BLOCKS ).toEqual( [
			'core/paragraph',
			'core/heading',
			'core/image',
			'core/list',
			'core/list-item',
			'core/quote',
			'core/separator',
			'core/spacer',
			'core/columns',
			'core/column',
			'core/group',
		] );
		expect( isVisibilityEligibleBlock( 'pwforms/page' ) ).toBe( true );
		expect( isVisibilityEligibleBlock( 'pwforms/dropdown' ) ).toBe( true );
		expect( isVisibilityEligibleBlock( 'core/group' ) ).toBe( true );
		expect( isVisibilityEligibleBlock( 'core/table' ) ).toBe( false );
		expect( isVisibilityEligibleBlock( 'pwforms/button' ) ).toBe( false );
		expect( isVisibilityEligibleBlock( 'pwforms/buttons' ) ).toBe( false );
		expect( isVisibilityEligibleBlock( 'pwforms/submit-button' ) ).toBe(
			false
		);
	} );

	it( 'adds the persisted attribute only to supported Core blocks', () => {
		const original = { attributes: { anchor: { type: 'string' } } };
		const filtered = addVisibilityConditionAttribute(
			original,
			'core/paragraph'
		);
		expect( filtered.attributes ).toEqual( {
			anchor: { type: 'string' },
			visibilityCondition: { type: 'string', default: '' },
		} );
		expect(
			addVisibilityConditionAttribute( original, 'core/button' )
		).toBe( original );
	} );

	it( 'computes exclusive document-start boundaries through nested blocks', () => {
		const emptyPage = block( 'page-empty', 'pwforms/page' );
		const first = field( 'first', 'first', 'First' );
		const second = field( 'second', 'second', 'Second' );
		const group = block( 'group', 'core/group', [
			block( 'paragraph', 'core/paragraph' ),
			second,
		] );
		const third = field( 'third', 'third', 'Third' );
		const populatedPage = block( 'page-main', 'pwforms/page', [
			first,
			group,
			third,
		] );
		const laterEmptyPage = block( 'page-later', 'pwforms/page' );
		const outside = block( 'outside', 'core/paragraph' );
		const tree = [ emptyPage, populatedPage, laterEmptyPage, outside ];

		expect( getVisibilityBlockContext( tree, 'page-empty' ) ).toMatchObject(
			{ beforeIndex: 0, withinPage: true }
		);
		expect( getVisibilityBlockContext( tree, 'page-main' ) ).toMatchObject( {
			beforeIndex: 0,
			withinPage: true,
		} );
		expect( getVisibilityBlockContext( tree, 'first' ) ).toMatchObject( {
			beforeIndex: 0,
			withinPage: true,
		} );
		expect( getVisibilityBlockContext( tree, 'group' ) ).toMatchObject( {
			beforeIndex: 1,
			withinPage: true,
		} );
		expect( getVisibilityBlockContext( tree, 'paragraph' ) ).toMatchObject( {
			beforeIndex: 1,
			withinPage: true,
		} );
		expect( getVisibilityBlockContext( tree, 'second' ) ).toMatchObject( {
			beforeIndex: 1,
			withinPage: true,
		} );
		expect( getVisibilityBlockContext( tree, 'page-later' ) ).toMatchObject(
			{ beforeIndex: 3, withinPage: true }
		);
		expect( getVisibilityBlockContext( tree, 'outside' ) ).toMatchObject( {
			beforeIndex: 3,
			withinPage: false,
		} );
		expect( isVisibilityAvailable( tree, 'paragraph' ) ).toBe( false );
		expect( isVisibilityAvailable( tree, 'paragraph', true ) ).toBe( true );
		expect( isVisibilityAvailable( tree, 'page-main' ) ).toBe( false );
		expect( isVisibilityAvailable( tree, 'page-main', true ) ).toBe( true );
		expect( isVisibilityAvailable( tree, 'outside' ) ).toBe( false );
	} );

	it( 'supports legacy unpaged form documents without widening ordinary posts', () => {
		const legacyField = field( 'legacy-field', 'legacy', 'Legacy' );
		const nestedParagraph = block( 'legacy-paragraph', 'core/paragraph' );
		const rootGroup = block( 'legacy-group', 'core/group', [
			nestedParagraph,
		] );
		const rootParagraph = block( 'legacy-root', 'core/paragraph' );
		const tree = [ legacyField, rootGroup, rootParagraph ];

		expect( getVisibilityBlockContext( tree, 'legacy-field' ) ).toMatchObject(
			{ beforeIndex: 0, withinPage: false }
		);
		expect(
			getVisibilityBlockContext( tree, 'legacy-paragraph' )
		).toMatchObject( { beforeIndex: 1, withinPage: false } );
		expect( isVisibilityAvailable( tree, 'legacy-field', true ) ).toBe( true );
		expect( isVisibilityAvailable( tree, 'legacy-group', true ) ).toBe( true );
		expect( isVisibilityAvailable( tree, 'legacy-paragraph', true ) ).toBe(
			true
		);
		expect( isVisibilityAvailable( tree, 'legacy-root', true ) ).toBe( true );
		expect( isVisibilityAvailable( tree, 'legacy-field', false ) ).toBe(
			false
		);
		expect( isVisibilityAvailable( tree, 'legacy-paragraph', false ) ).toBe(
			false
		);
	} );

	it( 'reuses one document index for stable immutable root snapshots', () => {
		const page = block( 'page-cache', 'pwforms/page', [
			field( 'first-cache', 'first' ),
		] );
		const firstSnapshot = [ page ];
		const firstIndex = getVisibilityDocumentIndex( firstSnapshot );

		expect( getVisibilityDocumentIndex( firstSnapshot ) ).toBe( firstIndex );
		expect( getVisibilityDocumentIndex( [ page ] ) ).toBe( firstIndex );

		const changedPage = block( 'page-cache', 'pwforms/page', [
			field( 'first-cache', 'first' ),
			field( 'second-cache', 'second' ),
		] );
		const changedIndex = getVisibilityDocumentIndex( [ changedPage ] );
		expect( changedIndex ).not.toBe( firstIndex );
		expect( changedIndex.descriptors ).toHaveLength( 2 );
	} );

	it( 'maps engine diagnostics to localized actionable messages', () => {
		expect(
			visibilityDiagnosticMessage( { code: 'formula_syntax_error' } )
				.message
		).toBe( 'Enter a valid condition that begins with =.' );
		expect(
			visibilityDiagnosticMessage( {
				code: 'formula_forward_reference',
				identifier: 'Later',
			} ).message
		).toContain( '“Later”' );
		expect(
			visibilityDiagnosticMessage( {
				code: 'formula_unknown_variable',
				identifier: 'Missing',
			} ).message
		).toBe( 'No form field matches “Missing”.' );
		expect(
			visibilityDiagnosticMessage( {
				code: 'formula_invalid_result_type',
			} ).message
		).toBe( 'The condition must return true or false.' );
		expect(
			visibilityDiagnosticMessage( { code: 'unexpected_error' } ).message
		).toBe( 'Check this condition for errors.' );
	} );

	it( 'shares the exact boundary between choices and diagnostics', () => {
		const setAttributes = jest.fn();
		mockPostType = 'pwforms_form';
		mockBlocks = [
			block( 'page', 'pwforms/page', [
				field( 'first', 'first', 'First' ),
				field( 'selected', 'second', 'Second' ),
				field( 'later', 'later', 'Later' ),
			] ),
		];
		const BlockEdit = () => React.createElement( 'div' );
		const Filtered = withVisibilityControls( BlockEdit );
		const container = document.createElement( 'div' );
		const root = createRoot( container );

		act( () => {
			root.render(
				React.createElement( Filtered, {
					clientId: 'selected',
					name: 'pwforms/textfield',
					attributes: {
						visibilityCondition: '=%First% == "yes"',
					},
					setAttributes,
				} )
			);
		} );

		expect( mockFormulaProps.mode ).toBe( 'condition' );
		expect( mockFormulaProps.value ).toBe( '=%First% == "yes"' );
		expect( mockFormulaProps.choices.map( ( choice ) => choice.key ) ).toEqual(
			[ 'first' ]
		);
		expect( mockFormulaProps.diagnostics ).toEqual( [] );
		act( () => {
			container
				.querySelector( '[data-marker="FormulaTextControl"]' )
				.click();
		} );
		expect( setAttributes ).toHaveBeenCalledWith( {
			visibilityCondition: '=%first% == "yes"',
		} );

		act( () => root.unmount() );
	} );

	it( 'offers an empty page only fields from earlier pages', () => {
		mockPostType = 'pwforms_form';
		mockBlocks = [
			block( 'first-page', 'pwforms/page', [
				field( 'first', 'first', 'First' ),
			] ),
			block( 'empty-page', 'pwforms/page' ),
			block( 'later-page', 'pwforms/page', [
				field( 'later', 'later', 'Later' ),
			] ),
		];
		const Filtered = withVisibilityControls( () => null );
		const container = document.createElement( 'div' );
		const root = createRoot( container );

		act( () => {
			root.render(
				React.createElement( Filtered, {
					clientId: 'empty-page',
					name: 'pwforms/page',
					attributes: {},
					setAttributes: () => {},
				} )
			);
		} );
		expect( mockFormulaProps.choices.map( ( choice ) => choice.key ) ).toEqual(
			[ 'first' ]
		);

		act( () => root.unmount() );
	} );

	it( 'does not leak page or nested Core controls into ordinary posts', () => {
		mockBlocks = [
			block( 'ordinary-page', 'pwforms/page', [
				block( 'ordinary-core', 'core/paragraph' ),
			] ),
		];
		const Filtered = withVisibilityControls( () =>
			React.createElement( 'div', { 'data-marker': 'BlockEdit' } )
		);
		const container = document.createElement( 'div' );
		const root = createRoot( container );

		act( () => {
			root.render(
				React.createElement( Filtered, {
					clientId: 'ordinary-page',
					name: 'pwforms/page',
					attributes: {},
				} )
			);
		} );
		expect( container.querySelector( 'aside' ) ).toBeNull();
		expect( mockFormulaProps ).toBeNull();
		act( () => {
			root.render(
				React.createElement( Filtered, {
					clientId: 'ordinary-core',
					name: 'core/paragraph',
					attributes: {},
				} )
			);
		} );
		expect( container.querySelector( 'aside' ) ).toBeNull();
		act( () => root.unmount() );
	} );

	it( 'does not leak page or nested Core indicators into ordinary posts', () => {
		mockBlocks = [
			block( 'ordinary-indicator-page', 'pwforms/page', [
				block( 'ordinary-indicator-core', 'core/paragraph' ),
			] ),
		];
		let received = null;
		const Filtered = withVisibilityIndicator( ( props ) => {
			received = props;
			return null;
		} );
		const container = document.createElement( 'div' );
		const root = createRoot( container );
		const render = ( clientId, name ) =>
			React.createElement( Filtered, {
				clientId,
				name,
				attributes: { visibilityCondition: '=true' },
			} );

		act( () => {
			root.render( render( 'ordinary-indicator-page', 'pwforms/page' ) );
		} );
		expect( received.className ).toBeUndefined();
		expect( received.wrapperProps ).toBeUndefined();
		act( () => {
			root.render(
				render( 'ordinary-indicator-core', 'core/paragraph' )
			);
		} );
		expect( received.className ).toBeUndefined();
		expect( received.wrapperProps ).toBeUndefined();
		act( () => root.unmount() );
	} );

	it( 'uses the same legacy form scope for controls and indicators', () => {
		mockPostType = 'pwforms_form';
		mockBlocks = [
			field( 'legacy-first', 'first', 'First' ),
			block( 'legacy-layout', 'core/group', [
				block( 'legacy-content', 'core/paragraph' ),
			] ),
		];
		const Controls = withVisibilityControls( () => null );
		let indicatorProps = null;
		const Indicator = withVisibilityIndicator( ( props ) => {
			indicatorProps = props;
			return null;
		} );
		const controlsContainer = document.createElement( 'div' );
		const indicatorContainer = document.createElement( 'div' );
		const controlsRoot = createRoot( controlsContainer );
		const indicatorRoot = createRoot( indicatorContainer );

		act( () => {
			controlsRoot.render(
				React.createElement( Controls, {
					clientId: 'legacy-content',
					name: 'core/paragraph',
					attributes: {},
					setAttributes: () => {},
				} )
			);
			indicatorRoot.render(
				React.createElement( Indicator, {
					clientId: 'legacy-content',
					name: 'core/paragraph',
					attributes: { visibilityCondition: '=true' },
				} )
			);
		} );

		expect( controlsContainer.querySelector( 'aside' ) ).not.toBeNull();
		expect( mockFormulaProps.choices.map( ( choice ) => choice.key ) ).toEqual(
			[ 'first' ]
		);
		expect( indicatorProps.className ).toBe(
			'pwforms-has-visibility-condition'
		);
		expect( indicatorProps.wrapperProps.title ).toBe(
			'Conditional visibility'
		);

		act( () => {
			controlsRoot.unmount();
			indicatorRoot.unmount();
		} );
	} );

	it( 'fails closed when the core editor store is absent', () => {
		mockHasEditorStore = false;
		mockBlocks = [ block( 'storeless-core', 'core/paragraph' ) ];
		const Controls = withVisibilityControls( () => null );
		const container = document.createElement( 'div' );
		const root = createRoot( container );

		act( () => {
			root.render(
				React.createElement( Controls, {
					clientId: 'storeless-core',
					name: 'core/paragraph',
					attributes: {},
				} )
			);
		} );
		expect( container.querySelector( 'aside' ) ).toBeNull();
		act( () => root.unmount() );
	} );

	it( 'does not add indicator metadata for an empty condition', () => {
		mockPostType = 'pwforms_form';
		mockBlocks = [
			block( 'empty-page-indicator', 'pwforms/page', [
				block( 'empty-indicator', 'core/paragraph' ),
			] ),
		];
		let received = null;
		const Filtered = withVisibilityIndicator( ( props ) => {
			received = props;
			return null;
		} );
		const container = document.createElement( 'div' );
		const root = createRoot( container );

		act( () => {
			root.render(
				React.createElement( Filtered, {
					clientId: 'empty-indicator',
					name: 'core/paragraph',
					attributes: { visibilityCondition: '' },
				} )
			);
		} );
		expect( received.className ).toBeUndefined();
		expect( received.wrapperProps ).toBeUndefined();
		act( () => root.unmount() );
	} );

	it( 'adds an indicator only for a non-empty authored condition in scope', () => {
		mockPostType = 'pwforms_form';
		expect( visibilityIndicatorClassName( 'existing', '' ) ).toBe(
			'existing'
		);
		expect(
			visibilityIndicatorClassName( 'existing', '=%first% == "yes"' )
		).toBe( 'existing pwforms-has-visibility-condition' );

		mockBlocks = [
			block( 'page', 'pwforms/page', [
				block( 'inside', 'core/paragraph' ),
			] ),
		];
		let received = null;
		const Filtered = withVisibilityIndicator( ( props ) => {
			received = props;
			return null;
		} );
		const container = document.createElement( 'div' );
		const root = createRoot( container );

		act( () => {
			root.render(
				React.createElement( Filtered, {
					clientId: 'inside',
					name: 'core/paragraph',
					className: 'existing',
					attributes: {
						visibilityCondition: '=%first% == "yes"',
					},
				} )
			);
		} );
		expect( received.className ).toBe(
			'existing pwforms-has-visibility-condition'
		);
		expect( received.wrapperProps ).toMatchObject( {
			'data-pwforms-visibility-label': 'Conditional visibility',
			title: 'Conditional visibility',
		} );
		act( () => root.unmount() );
	} );
} );
