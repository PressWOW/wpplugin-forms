import { attributesForSelectedForm } from '../../src/js/editor/blocks/embed-resource-state';

describe( 'embed resource state', () => {
	it.each( [
		[ '42', 42 ],
		[ 'not-a-form', 0 ],
	] )(
		'resets form-owned overrides when selecting %s -> formId %d',
		( input, formId ) => {
			expect( attributesForSelectedForm( input ) ).toEqual( {
				formId,
				overrideLabelPosition: false,
				labelPosition: 'left',
				overrideRedirect: false,
				redirectUrl: '',
				overrideActions: false,
				actions: [],
			} );
		}
	);
} );
