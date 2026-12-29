import {
	SEMANTIC_PURPOSE_OPTIONS,
	effectiveSemanticPurpose,
	reconcileSemanticPurpose,
	semanticPurposeControlProps,
	semanticPurposeOptionsForField,
} from '../../src/js/editor/fields/semantic-purpose';

const ALL = [
	'inherit',
	'none',
	'name',
	'email',
	'organization',
	'tel',
	'url',
	'message',
];

describe( 'field semantic purposes', () => {
	it.each( [
		[ 'textfield', 'text', '', 'none' ],
		[ 'textfield', 'email', '', 'email' ],
		[ 'textfield', 'tel', '', 'tel' ],
		[ 'textfield', 'url', '', 'url' ],
		[ 'textfield', 'email', 'inherit', 'email' ],
		[ 'textarea', 'textarea', '', 'message' ],
		[ 'textfield', 'text', 'name', 'name' ],
		[ 'textfield', 'text', 'organization', 'organization' ],
		[ 'textfield', 'text', 'hostile-token', 'none' ],
		[ 'textfield', 'password', 'name', 'none' ],
	] )(
		'normalizes %s/%s purpose %s -> %s',
		( blockType, inputType, purpose, expected ) => {
			expect(
				effectiveSemanticPurpose( { blockType, inputType, purpose } )
			).toBe( expected );
		}
	);

	it.each( [
		[ 'organization', 'textfield', 'tel', 'organization' ],
		[ 'message', 'textarea', 'textarea', 'message' ],
		[ 'organization', 'textfield', 'password', 'inherit' ],
		[ '', 'textfield', 'email', 'inherit' ],
	] )(
		'reconciles purpose %s for %s/%s -> %s',
		( purpose, blockType, inputType, expected ) => {
			expect(
				reconcileSemanticPurpose( purpose, blockType, inputType )
			).toBe( expected );
		}
	);

	it.each( [
		[ 'textfield', 'text', ALL ],
		[ 'textfield', 'password', [ 'inherit', 'none' ] ],
		[ 'textarea', 'textarea', [ 'inherit', 'none', 'message' ] ],
	] )(
		'offers only compatible overrides for %s/%s',
		( blockType, inputType, expected ) => {
			expect( SEMANTIC_PURPOSE_OPTIONS.map( ( o ) => o.value ) ).toEqual(
				ALL
			);
			expect(
				semanticPurposeOptionsForField( blockType, inputType ).map(
					( o ) => o.value
				)
			).toEqual( expected );
		}
	);

	it( 'builds controlled editor props for explicit and inherited purposes', () => {
		const onChange = jest.fn();
		const explicit = semanticPurposeControlProps( {
			blockType: 'textfield',
			inputType: 'text',
			purpose: 'organization',
			onChange,
		} );
		expect( explicit.value ).toBe( 'organization' );
		expect( explicit.help ).toContain( 'organization' );
		explicit.onChange( 'name' );
		expect( onChange ).toHaveBeenCalledWith( 'name' );

		const inherited = semanticPurposeControlProps( {
			blockType: 'textfield',
			inputType: 'text',
			purpose: '',
			onChange: jest.fn(),
		} );
		expect( inherited.value ).toBe( 'inherit' );
		expect( inherited.help ).toContain( 'none' );
		expect( inherited.help ).not.toBe( explicit.help );
	} );
} );
