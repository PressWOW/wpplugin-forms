import {
	getAccessibleFieldName,
	getAccessibleLabel,
} from '../../src/js/editor/fields/accessible-name';
import {
	buttonAccessibleName,
	buttonAccessibleNames,
	buttonTextForControl,
} from '../../src/js/editor/blocks/button-actions';

describe( 'editor accessible names', () => {
	it( 'uses normalized authored field text before the stable key', () => {
		expect(
			getAccessibleFieldName(
				'<strong>Billing</strong>   email',
				'billing-email'
			)
		).toBe( 'Billing email' );
	} );

	it( 'humanizes the stable field key when the visible label is empty', () => {
		expect( getAccessibleFieldName( '', 'billing-email' ) ).toBe(
			'billing email'
		);
		expect(
			getAccessibleFieldName( ' <em> </em> ', 'support_notes' )
		).toBe( 'support notes' );
	} );

	it( 'uses the visible default only before a new field has a key', () => {
		expect( getAccessibleFieldName( '', '', 'Message' ) ).toBe( 'Message' );
		expect( getAccessibleLabel( '<em>Option</em> one' ) ).toBe(
			'Option one'
		);
	} );

	it( 'names empty button previews from the normalized action', () => {
		expect( buttonAccessibleName( '', 'next' ) ).toBe( 'Next' );
		expect(
			buttonAccessibleName( '<strong></strong>', 'unexpected' )
		).toBe( 'Submit' );
		expect( buttonAccessibleName( 'Continue', 'next' ) ).toBeUndefined();
		expect( buttonTextForControl( '<em> Continue </em>' ) ).toBe(
			'Continue'
		);
	} );

	it( 'numbers only repeated blank actions or actual name collisions', () => {
		expect(
			buttonAccessibleNames( [
				{ text: '', action: 'next' },
				{ text: 'Continue', action: 'next' },
			] )
		).toEqual( [ 'Next', undefined ] );
		expect(
			buttonAccessibleNames( [
				{ text: '', action: 'next' },
				{ text: 'Next 1', action: 'reset' },
				{ text: '', action: 'next' },
			] )
		).toEqual( [ 'Next 2', undefined, 'Next 3' ] );
	} );
} );
