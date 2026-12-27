import { newFieldSemanticPurposePatches } from '../../src/js/editor/fields/semantic-purpose-initialization';

const field = ( clientId, name = 'pwforms/textfield', purpose ) => ( {
	clientId,
	name,
	attributes: purpose === undefined ? {} : { semanticPurpose: purpose },
	innerBlocks: [],
} );

describe( 'semantic purpose authoring boundary', () => {
	it( 'never rewrites missing purpose during persisted document hydration', () => {
		const legacy = [ field( 'legacy' ) ];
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
					field( 'old' ),
					field( 'email' ),
					field( 'textarea', 'pwforms/textarea' ),
				],
				[ field( 'old' ) ],
				true
			)
		).toEqual( [
			{
				clientId: 'email',
				attributes: { semanticPurpose: 'inherit' },
			},
			{
				clientId: 'textarea',
				attributes: { semanticPurpose: 'inherit' },
			},
		] );
	} );

	it( 'preserves explicit purpose on newly inserted fields', () => {
		expect(
			newFieldSemanticPurposePatches(
				[ field( 'authored', 'pwforms/textfield', 'name' ) ],
				[],
				true
			)
		).toEqual( [] );
	} );

	it( 'never re-patches a previously seen legacy field restored via Undo', () => {
		const knownClientIds = new Set( [ 'legacy-email' ] );
		expect(
			newFieldSemanticPurposePatches(
				[
					field( 'legacy-email', 'pwforms/textfield' ),
					field( 'fresh-field', 'pwforms/textfield' ),
				],
				[ field( 'transformed-textarea', 'pwforms/textarea' ) ],
				true,
				knownClientIds
			)
		).toEqual( [
			{
				clientId: 'fresh-field',
				attributes: { semanticPurpose: 'inherit' },
			},
		] );
	} );
} );
