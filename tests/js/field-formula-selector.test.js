/**
 * Field formula selector projection tests.
 *
 * @package
 */

const {
	createFieldFormulaContextSelector,
} = require( '../../src/js/editor/formulas/field-formula-selector' );

const selectBlocks = ( blocks ) => ( store ) => {
	if ( store === 'core/block-editor' ) {
		return { getBlocks: () => blocks };
	}
	return {};
};

const field = ( clientId, label ) => ( {
	clientId,
	name: 'pwforms/textfield',
	attributes: { label },
	innerBlocks: [],
} );

describe( 'field formula context selector', () => {
	test( 'reuses choices and diagnostics for an unchanged editor state', () => {
		const source = field( 'source', 'Source' );
		const current = field( 'current', 'Current' );
		const selector = createFieldFormulaContextSelector(
			'current',
			'=%Source%'
		);

		const first = selector( selectBlocks( [ source, current ] ) );
		const repeated = selector( selectBlocks( [ source, current ] ) );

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
		expect( edited.choices.map( ( choice ) => choice.label ) ).toEqual( [
			'Renamed',
		] );
		expect( edited.diagnostics ).toEqual( [
			{ code: 'formula_unknown_variable', identifier: 'Source' },
		] );
	} );
} );
