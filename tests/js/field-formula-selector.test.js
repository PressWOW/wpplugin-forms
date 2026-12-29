const {
	createFieldFormulaContextSelector,
} = require( '../../src/js/editor/formulas/field-formula-selector' );

const selectBlocks = ( blocks ) => ( store ) =>
	store === 'core/block-editor' ? { getBlocks: () => blocks } : {};

const field = ( clientId, label ) => ( {
	clientId,
	name: 'pwforms/textfield',
	attributes: { label },
	innerBlocks: [],
} );

describe( 'field formula context selector', () => {
	test( 'reuses choices and diagnostics for an unchanged editor state', () => {
		const blocks = [
			field( 'source', 'Source' ),
			field( 'current', 'Current' ),
		];
		const selector = createFieldFormulaContextSelector(
			'current',
			'=%Source%'
		);

		const first = selector( selectBlocks( blocks ) );
		const repeated = selector( selectBlocks( blocks ) );

		expect( repeated ).toBe( first );
		expect( repeated.choices ).toBe( first.choices );
		expect( repeated.diagnostics ).toBe( first.diagnostics );
	} );

	test( 'refreshes diagnostics and choices after a real block edit', () => {
		const source = field( 'source', 'Source' );
		const current = field( 'current', 'Current' );
		const selector = createFieldFormulaContextSelector(
			'current',
			'=%Source%'
		);
		const first = selector( selectBlocks( [ source, current ] ) );

		source.attributes.label = 'Renamed';
		const edited = selector( selectBlocks( [ source, current ] ) );

		expect( edited ).not.toBe( first );
		expect( edited.choices.map( ( c ) => c.label ) ).toEqual( [
			'Renamed',
		] );
		expect( edited.diagnostics ).toEqual( [
			{ code: 'formula_unknown_variable', identifier: 'Source' },
		] );
	} );
} );
