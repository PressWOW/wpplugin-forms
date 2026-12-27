/**
 * Embed resource identity model regressions.
 *
 * @package
 */

import { attributesForSelectedForm } from '../../src/js/editor/blocks/embed-resource-state';

describe( 'embed resource state', () => {
	it( 'atomically clears every form-owned override when form identity changes', () => {
		expect( attributesForSelectedForm( '42' ) ).toEqual( {
			formId: 42,
			overrideLabelPosition: false,
			labelPosition: 'left',
			overrideRedirect: false,
			redirectUrl: '',
			overrideActions: false,
			actions: [],
		} );
	} );

	it( 'uses the same empty resource boundary when the form is cleared', () => {
		expect( attributesForSelectedForm( 'not-a-form' ) ).toEqual( {
			formId: 0,
			overrideLabelPosition: false,
			labelPosition: 'left',
			overrideRedirect: false,
			redirectUrl: '',
			overrideActions: false,
			actions: [],
		} );
	} );
} );
