import { completeSuccessTransition } from '../../src/js/frontend/success-transition';

describe( 'successful submission transition', () => {
	it( 'releases pending state after reset, announce, and focus complete', () => {
		const effects = [];
		const result = completeSuccessTransition( {
			reset: () => effects.push( 'reset' ),
			announce: () => effects.push( 'announce' ),
			focus: () => effects.push( 'focus' ),
			releasePending: () => effects.push( 'release' ),
		} );

		expect( effects ).toEqual( [ 'reset', 'announce', 'focus', 'release' ] );
		expect( result.errors ).toEqual( [] );
	} );

	it.each( [ 'reset', 'announce', 'focus' ] )(
		'continues remaining effects and releases pending when %s throws',
		( throwingEffect ) => {
			const effects = [];
			const step = ( name ) => () => {
				effects.push( name );
				if ( name === throwingEffect ) {
					throw new Error( `${ name } failed` );
				}
			};
			const result = completeSuccessTransition( {
				reset: step( 'reset' ),
				announce: step( 'announce' ),
				focus: step( 'focus' ),
				releasePending: step( 'release' ),
			} );

			expect( effects ).toEqual( [ 'reset', 'announce', 'focus', 'release' ] );
			expect( result.errors ).toHaveLength( 1 );
			expect( result.errors[ 0 ].message ).toBe( `${ throwingEffect } failed` );
		}
	);

	it( 'releases the outer transition when a success effect re-enters', () => {
		const effects = [];
		let nested = false;
		const releasePending = () => effects.push( 'release' );

		completeSuccessTransition( {
			reset: () => {
				effects.push( 'reset' );
				if ( ! nested ) {
					nested = true;
					completeSuccessTransition( {
						announce: () => effects.push( 'nested announce' ),
						releasePending,
					} );
				}
			},
			announce: () => effects.push( 'announce' ),
			releasePending,
		} );

		expect( effects ).toEqual( [ 'reset', 'nested announce', 'release', 'announce', 'release' ] );
	} );
} );
