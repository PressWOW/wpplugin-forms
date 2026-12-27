jest.mock(
	'@wordpress/components',
	() => ( {
		__experimentalGrid: 'grid',
		__experimentalHStack: 'h-stack',
		__experimentalToggleGroupControl: 'toggle-group-control',
		__experimentalToggleGroupControlOption: 'toggle-group-option',
		__experimentalVStack: 'v-stack',
	} ),
	{ virtual: true }
);

import {
	Grid,
	HStack,
	ToggleGroupControl,
	ToggleGroupControlOption,
	VStack,
} from '../../src/js/editor/compat/experimental-components';

describe( 'editor experimental component compatibility seam', () => {
	it( 'exports the WordPress 7.0.1 aliases under stable local names', () => {
		expect( {
			Grid,
			HStack,
			ToggleGroupControl,
			ToggleGroupControlOption,
			VStack,
		} ).toEqual( {
			Grid: 'grid',
			HStack: 'h-stack',
			ToggleGroupControl: 'toggle-group-control',
			ToggleGroupControlOption: 'toggle-group-option',
			VStack: 'v-stack',
		} );
	} );
} );
