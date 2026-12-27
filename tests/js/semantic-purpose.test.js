import {
	SEMANTIC_PURPOSE_OPTIONS,
	effectiveSemanticPurpose,
	reconcileSemanticPurpose,
	semanticPurposeControlProps,
	semanticPurposeOptionsForField,
} from '../../src/js/editor/fields/semantic-purpose';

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
		'normalizes %s/%s purpose %s to %s',
		( blockType, inputType, purpose, expected ) => {
			expect(
				effectiveSemanticPurpose( { blockType, inputType, purpose } )
			).toBe( expected );
		}
	);

	it( 'publishes one explicit neutral purpose and recognized contact purposes', () => {
		expect(
			SEMANTIC_PURPOSE_OPTIONS.map( ( option ) => option.value )
		).toEqual( [
			'inherit',
			'none',
			'name',
			'email',
			'organization',
			'tel',
			'url',
			'message',
		] );
	} );

	it( 'preserves compatible authored purpose across type changes only', () => {
		expect(
			reconcileSemanticPurpose( 'organization', 'textfield', 'tel' )
		).toBe( 'organization' );
		expect(
			reconcileSemanticPurpose( 'message', 'textarea', 'textarea' )
		).toBe( 'message' );
		expect(
			reconcileSemanticPurpose( 'organization', 'textfield', 'password' )
		).toBe( 'inherit' );
		expect( reconcileSemanticPurpose( '', 'textfield', 'email' ) ).toBe(
			'inherit'
		);
	} );

	it( 'offers only compatible overrides and always permits inheritance and neutral', () => {
		expect(
			semanticPurposeOptionsForField( 'textfield', 'text' ).map(
				( option ) => option.value
			)
		).toEqual( [
			'inherit',
			'none',
			'name',
			'email',
			'organization',
			'tel',
			'url',
			'message',
		] );
		expect(
			semanticPurposeOptionsForField( 'textfield', 'password' ).map(
				( option ) => option.value
			)
		).toEqual( [ 'inherit', 'none' ] );
		expect(
			semanticPurposeOptionsForField( 'textarea', 'textarea' ).map(
				( option ) => option.value
			)
		).toEqual( [ 'inherit', 'none', 'message' ] );
	} );

	it( 'builds a controlled editor input that persists the selected token', () => {
		const onChange = jest.fn();
		const control = semanticPurposeControlProps( {
			blockType: 'textfield',
			inputType: 'text',
			purpose: 'organization',
			onChange,
		} );

		expect( control.label ).toBe( 'Input purpose' );
		expect( control.value ).toBe( 'organization' );
		expect( control.help ).toContain( 'Effective purpose: organization' );
		control.onChange( 'name' );
		expect( onChange ).toHaveBeenCalledWith( 'name' );
	} );

	it( 'diagnoses inherited legacy semantics without guessing from labels', () => {
		const control = semanticPurposeControlProps( {
			blockType: 'textfield',
			inputType: 'text',
			purpose: '',
			onChange: jest.fn(),
		} );

		expect( control.value ).toBe( 'inherit' );
		expect( control.help ).toContain( 'Inherited purpose: none' );
		expect( control.help ).toContain( 'labels are never guessed' );
	} );
} );
