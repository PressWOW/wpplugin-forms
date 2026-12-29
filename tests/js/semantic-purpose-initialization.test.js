import { newFieldSemanticPurposePatches } from '../../src/js/editor/fields/semantic-purpose-initialization';

const f = ( clientId, name = 'pwforms/textfield', purpose ) => ( {
	clientId,
	name,
	attributes: purpose === undefined ? {} : { semanticPurpose: purpose },
	innerBlocks: [],
} );

describe( 'semantic purpose authoring boundary', () => {
	it( 'never rewrites missing purpose during persisted document hydration', () => {
		const legacy = [ f( 'legacy' ) ];
		expect( newFieldSemanticPurposePatches( legacy, [], false ) ).toEqual(
			[]
		);
		expect(
			newFieldSemanticPurposePatches( legacy, legacy, true )
		).toEqual( [] );
	} );

	it( 'persists inheritance on new text fields and textareas in editor history', () => {
		expect(
			newFieldSemanticPurposePatches(
				[
					f( 'old' ),
					f( 'email' ),
					f( 'textarea', 'pwforms/textarea' ),
				],
				[ f( 'old' ) ],
				true
			)
		).toEqual( [
			{ clientId: 'email', attributes: { semanticPurpose: 'inherit' } },
			{
				clientId: 'textarea',
				attributes: { semanticPurpose: 'inherit' },
			},
		] );
	} );

	it( 'preserves explicit purpose on newly inserted fields', () => {
		expect(
			newFieldSemanticPurposePatches(
				[ f( 'authored', 'pwforms/textfield', 'name' ) ],
				[],
				true
			)
		).toEqual( [] );
	} );

	it( 'never re-patches a previously seen legacy field restored via Undo', () => {
		expect(
			newFieldSemanticPurposePatches(
				[ f( 'legacy-email' ), f( 'fresh-field' ) ],
				[ f( 'transformed-textarea', 'pwforms/textarea' ) ],
				true,
				new Set( [ 'legacy-email' ] )
			)
		).toEqual( [
			{
				clientId: 'fresh-field',
				attributes: { semanticPurpose: 'inherit' },
			},
		] );
	} );
} );
