const React = require( 'react' );
const data = require( '@wordpress/data' );
const { addFilter } = require( '@wordpress/hooks' );
const { click, mount } = require( './helpers/render-react' );

let mockFormulaProps = null;

jest.mock( '../../src/js/editor/formulas/FormulaTextControl', () => {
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
} );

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

const initialFilterCalls = addFilter.mock.calls.map( ( c ) => c.slice( 0, 2 ) );

const f = ( clientId, fieldKey, label = fieldKey ) => ( {
	clientId,
	name: 'pwforms/textfield',
	attributes: { fieldKey, label },
	innerBlocks: [],
} );

const b = ( clientId, name, innerBlocks = [], attributes = {} ) => ( {
	clientId,
	name,
	attributes,
	innerBlocks,
} );

const setEditor = ( blocks, postType = null ) =>
	data.__setStores( {
		'core/block-editor': { getBlocks: () => blocks },
		'core/editor': { getCurrentPostType: () => postType },
	} );

const Controls = withVisibilityControls( () => null );
let lastIndicatorProps = null;
const Indicator = withVisibilityIndicator( ( props ) => {
	lastIndicatorProps = props;
	return null;
} );

describe( 'conditional visibility editor extension', () => {
	beforeEach( () => {
		mockFormulaProps = null;
		lastIndicatorProps = null;
	} );

	it( 'registers its three Gutenberg filters only once', () => {
		expect( initialFilterCalls ).toEqual( [
			[
				'blocks.registerBlockType',
				'presswow-forms/visibility-attribute',
			],
			[ 'editor.BlockEdit', 'presswow-forms/visibility-controls' ],
			[ 'editor.BlockListBlock', 'presswow-forms/visibility-indicator' ],
		] );
		addFilter.mockClear();
		registerBlockVisibility();
		expect( addFilter ).not.toHaveBeenCalled();
	} );

	it( 'registers supported Core blocks, eligibility, and attribute injection', () => {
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
		for ( const [ name, expected ] of [
			[ 'pwforms/page', true ],
			[ 'pwforms/dropdown', true ],
			[ 'core/group', true ],
			[ 'core/table', false ],
			[ 'pwforms/button', false ],
			[ 'pwforms/buttons', false ],
		] ) {
			expect( isVisibilityEligibleBlock( name ) ).toBe( expected );
		}

		const original = { attributes: { anchor: { type: 'string' } } };
		expect(
			addVisibilityConditionAttribute( original, 'core/paragraph' )
				.attributes
		).toEqual( {
			anchor: { type: 'string' },
			visibilityCondition: { type: 'string', default: '' },
		} );
		expect(
			addVisibilityConditionAttribute( original, 'core/button' )
		).toBe( original );
	} );

	it( 'computes exclusive document-start boundaries for paged and legacy unpaged trees', () => {
		const tree = [
			b( 'page-empty', 'pwforms/page' ),
			b( 'page-main', 'pwforms/page', [
				f( 'first', 'first', 'First' ),
				b( 'group', 'core/group', [
					b( 'paragraph', 'core/paragraph' ),
					f( 'second', 'second', 'Second' ),
				] ),
				f( 'third', 'third', 'Third' ),
			] ),
			b( 'page-later', 'pwforms/page' ),
			b( 'outside', 'core/paragraph' ),
		];
		for ( const [ id, beforeIndex, withinPage ] of [
			[ 'page-empty', 0, true ],
			[ 'page-main', 0, true ],
			[ 'first', 0, true ],
			[ 'group', 1, true ],
			[ 'paragraph', 1, true ],
			[ 'second', 1, true ],
			[ 'page-later', 3, true ],
			[ 'outside', 3, false ],
		] ) {
			expect( getVisibilityBlockContext( tree, id ) ).toMatchObject( {
				beforeIndex,
				withinPage,
			} );
		}
		expect( isVisibilityAvailable( tree, 'paragraph' ) ).toBe( false );
		expect( isVisibilityAvailable( tree, 'paragraph', true ) ).toBe( true );
		expect( isVisibilityAvailable( tree, 'page-main' ) ).toBe( false );
		expect( isVisibilityAvailable( tree, 'page-main', true ) ).toBe( true );
		expect( isVisibilityAvailable( tree, 'outside' ) ).toBe( false );

		const legacy = [
			f( 'legacy-field', 'legacy', 'Legacy' ),
			b( 'legacy-group', 'core/group', [
				b( 'legacy-paragraph', 'core/paragraph' ),
			] ),
			b( 'legacy-root', 'core/paragraph' ),
		];
		expect(
			getVisibilityBlockContext( legacy, 'legacy-field' )
		).toMatchObject( {
			beforeIndex: 0,
			withinPage: false,
		} );
		expect(
			getVisibilityBlockContext( legacy, 'legacy-paragraph' )
		).toMatchObject( { beforeIndex: 1, withinPage: false } );
		for ( const id of [
			'legacy-field',
			'legacy-group',
			'legacy-paragraph',
			'legacy-root',
		] ) {
			expect( isVisibilityAvailable( legacy, id, true ) ).toBe( true );
			expect( isVisibilityAvailable( legacy, id, false ) ).toBe( false );
		}
	} );

	it( 'reuses one document index for stable immutable root snapshots', () => {
		const page = b( 'page-cache', 'pwforms/page', [
			f( 'first-cache', 'first' ),
		] );
		const firstSnapshot = [ page ];
		const firstIndex = getVisibilityDocumentIndex( firstSnapshot );
		expect( getVisibilityDocumentIndex( firstSnapshot ) ).toBe(
			firstIndex
		);
		expect( getVisibilityDocumentIndex( [ page ] ) ).toBe( firstIndex );

		const changed = getVisibilityDocumentIndex( [
			b( 'page-cache', 'pwforms/page', [
				f( 'first-cache', 'first' ),
				f( 'second-cache', 'second' ),
			] ),
		] );
		expect( changed ).not.toBe( firstIndex );
		expect( changed.descriptors ).toHaveLength( 2 );
	} );

	it( 'maps engine diagnostics to distinct localized messages and preserves metadata', () => {
		const fallback = visibilityDiagnosticMessage( {
			code: 'unexpected_error',
		} );
		expect( fallback.message ).toBeTruthy();

		for ( const diagnostic of [
			{ code: 'formula_syntax_error' },
			{ code: 'formula_forward_reference', identifier: 'Later' },
			{ code: 'formula_unknown_variable', identifier: 'Missing' },
			{ code: 'formula_invalid_result_type' },
		] ) {
			const mapped = visibilityDiagnosticMessage( diagnostic );
			expect( mapped ).toMatchObject( diagnostic );
			expect( mapped.message ).toBeTruthy();
			expect( mapped.message ).not.toBe( fallback.message );
			expect( mapped.message ).toContain( diagnostic.identifier || '' );
		}
	} );

	it( 'shares choice/diagnostic boundaries, writes attributes, and scopes empty pages to earlier fields', () => {
		const setAttributes = jest.fn();
		setEditor(
			[
				b( 'page', 'pwforms/page', [
					f( 'first', 'first', 'First' ),
					f( 'selected', 'second', 'Second' ),
					f( 'later', 'later', 'Later' ),
				] ),
				b( 'empty-page', 'pwforms/page' ),
				b( 'later-page', 'pwforms/page', [ f( 'end', 'end', 'End' ) ] ),
			],
			'pwforms_form'
		);

		const { container } = mount(
			React.createElement( Controls, {
				clientId: 'selected',
				name: 'pwforms/textfield',
				attributes: { visibilityCondition: '=%First% == "yes"' },
				setAttributes,
			} )
		);
		expect( mockFormulaProps ).toMatchObject( {
			mode: 'condition',
			value: '=%First% == "yes"',
			diagnostics: [],
		} );
		expect( mockFormulaProps.choices.map( ( c ) => c.key ) ).toEqual( [
			'first',
		] );
		click(
			container.querySelector( '[data-marker="FormulaTextControl"]' )
		);
		expect( setAttributes ).toHaveBeenCalledWith( {
			visibilityCondition: '=%first% == "yes"',
		} );

		mount(
			React.createElement( Controls, {
				clientId: 'empty-page',
				name: 'pwforms/page',
				attributes: {},
				setAttributes: () => {},
			} )
		);
		expect( mockFormulaProps.choices.map( ( c ) => c.key ) ).toEqual( [
			'first',
			'second',
			'later',
		] );
	} );

	it( 'fails closed in ordinary posts and when the core editor store is absent', () => {
		const tree = [
			b( 'ordinary-page', 'pwforms/page', [
				b( 'ordinary-core', 'core/paragraph' ),
			] ),
		];
		setEditor( tree, null );

		for ( const [ clientId, name ] of [
			[ 'ordinary-page', 'pwforms/page' ],
			[ 'ordinary-core', 'core/paragraph' ],
		] ) {
			const { container } = mount(
				React.createElement( Controls, {
					clientId,
					name,
					attributes: {},
				} )
			);
			expect(
				container.querySelector( '[data-marker="InspectorControls"]' )
			).toBeNull();
			expect( mockFormulaProps ).toBeNull();

			mount(
				React.createElement( Indicator, {
					clientId,
					name,
					attributes: { visibilityCondition: '=true' },
				} )
			);
			expect( lastIndicatorProps.className ).toBeUndefined();
			expect( lastIndicatorProps.wrapperProps ).toBeUndefined();
		}

		data.select.mockImplementation( ( storeName ) =>
			storeName === 'core/block-editor'
				? { getBlocks: () => tree }
				: undefined
		);
		const { container } = mount(
			React.createElement( Controls, {
				clientId: 'ordinary-core',
				name: 'core/paragraph',
				attributes: {},
			} )
		);
		expect(
			container.querySelector( '[data-marker="InspectorControls"]' )
		).toBeNull();
	} );

	it( 'applies indicator metadata only for non-empty conditions in form scope (including legacy unpaged)', () => {
		expect( visibilityIndicatorClassName( 'existing', '' ) ).toBe(
			'existing'
		);
		expect(
			visibilityIndicatorClassName( 'existing', '=%first% == "yes"' )
		).toBe( 'existing pwforms-has-visibility-condition' );

		setEditor(
			[
				f( 'legacy-first', 'first', 'First' ),
				b( 'legacy-layout', 'core/group', [
					b( 'inside', 'core/paragraph' ),
				] ),
			],
			'pwforms_form'
		);
		const { container } = mount(
			React.createElement( Controls, {
				clientId: 'inside',
				name: 'core/paragraph',
				attributes: {},
				setAttributes: () => {},
			} )
		);
		expect(
			container.querySelector( '[data-marker="InspectorControls"]' )
		).not.toBeNull();
		expect( mockFormulaProps.choices.map( ( c ) => c.key ) ).toEqual( [
			'first',
		] );

		const view = mount(
			React.createElement( Indicator, {
				clientId: 'inside',
				name: 'core/paragraph',
				attributes: { visibilityCondition: '' },
			} )
		);
		expect( lastIndicatorProps.className ).toBeUndefined();
		expect( lastIndicatorProps.wrapperProps ).toBeUndefined();

		view.rerender(
			React.createElement( Indicator, {
				clientId: 'inside',
				name: 'core/paragraph',
				className: 'existing',
				attributes: { visibilityCondition: '=%first% == "yes"' },
			} )
		);
		expect( lastIndicatorProps.className ).toBe(
			'existing pwforms-has-visibility-condition'
		);
		expect(
			lastIndicatorProps.wrapperProps[ 'data-pwforms-visibility-label' ]
		).toBeTruthy();
		expect( lastIndicatorProps.wrapperProps.title ).toBe(
			lastIndicatorProps.wrapperProps[ 'data-pwforms-visibility-label' ]
		);
	} );
} );
