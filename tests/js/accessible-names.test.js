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
	it.each( [
		[
			'<strong>Billing</strong>   email',
			'billing-email',
			undefined,
			'Billing email',
		],
		[ '', 'billing-email', undefined, 'billing email' ],
		[ ' <em> </em> ', 'support_notes', undefined, 'support notes' ],
		[ '', '', 'Message', 'Message' ],
	] )(
		'resolves field name for (%j, %j, %j) -> %j',
		( label, key, fallback, expected ) => {
			expect( getAccessibleFieldName( label, key, fallback ) ).toBe(
				expected
			);
		}
	);

	it( 'strips markup for labels and button previews', () => {
		expect( getAccessibleLabel( '<em>Option</em> one' ) ).toBe(
			'Option one'
		);
		expect( buttonTextForControl( '<em> Continue </em>' ) ).toBe(
			'Continue'
		);
		expect( buttonAccessibleName( '', 'next' ) ).toBe( 'Next' );
		expect(
			buttonAccessibleName( '<strong></strong>', 'unexpected' )
		).toBe( 'Submit' );
		expect( buttonAccessibleName( 'Continue', 'next' ) ).toBeUndefined();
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
