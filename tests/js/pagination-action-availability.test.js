import {
	paginationActionAvailability,
	syncPaginationActionButtons,
} from '../../src/js/pagination/action-availability';

describe( 'pagination action availability', () => {
	test.each( [
		[ 'submit always available', 'submit', { currentPage: 0, route: [ 0 ], history: [] }, { available: true, target: null, reason: '' } ],
		[ 'reset always available', 'reset', { currentPage: 0, route: [ 0 ], history: [] }, { available: true, target: null, reason: '' } ],
		[ 'next skips hidden pages', 'next', { currentPage: 0, route: [ 0, 2 ], history: [] }, { available: true, target: 2, reason: '' } ],
		[ 'next unavailable on last page', 'next', { currentPage: 2, route: [ 0, 2 ], history: [ 0 ] }, { available: false, target: null, reason: 'no-next-page' } ],
		[ 'previous resolves valid history', 'previous', { currentPage: 'finish', route: [ 'start', 'finish' ], history: [ 'start' ] }, { available: true, target: 'start', reason: '' } ],
		[ 'previous skips removed/future history', 'previous', { currentPage: 'middle', route: [ 'start', 'middle', 'finish' ], history: [ 'start', 'removed', 'finish' ] }, { available: true, target: 'start', reason: '' } ],
		[ 'previous unavailable without valid history', 'previous', { currentPage: 'start', route: [ 'start', 'finish' ], history: [ 'removed', 'finish' ] }, { available: false, target: null, reason: 'no-previous-page' } ],
	] )( '%s', ( _label, action, state, expected ) => {
		expect( paginationActionAvailability( action, state ) ).toEqual( expected );
	} );

	it( 'disables unavailable and inactive-page pagination actions, restores them on route gain, and respects pending', () => {
		document.body.innerHTML = `<form>
			<div class="pwforms-page" data-page-index="0">
				<button data-pwforms-action="previous">Back</button>
				<button data-pwforms-action="next" disabled aria-disabled="true" data-pwforms-action-unavailable="no-next-page">Next</button>
				<button data-pwforms-action="submit">Send</button>
				<button data-pwforms-action="reset">Clear</button>
			</div>
			<div class="pwforms-page" data-page-index="2">
				<button data-pwforms-action="previous">Back</button>
			</div>
		</form>`;
		const form = document.querySelector( 'form' );
		const p0 = form.querySelector( '[data-page-index="0"]' );
		const prev = p0.querySelector( '[data-pwforms-action="previous"]' );
		const next = p0.querySelector( '[data-pwforms-action="next"]' );

		syncPaginationActionButtons( form, { currentPage: 0, route: [ 0, 2 ], history: [] } );
		expect( prev.disabled ).toBe( true );
		expect( prev.getAttribute( 'data-pwforms-action-unavailable' ) ).toBe( 'no-previous-page' );
		expect( next.disabled ).toBe( false );
		expect( next.hasAttribute( 'aria-disabled' ) ).toBe( false );
		expect( next.hasAttribute( 'data-pwforms-action-unavailable' ) ).toBe( false );
		expect( p0.querySelector( '[data-pwforms-action="submit"]' ).disabled ).toBe( false );
		expect( p0.querySelector( '[data-pwforms-action="reset"]' ).disabled ).toBe( false );
		expect( form.querySelector( '[data-page-index="2"] [data-pwforms-action="previous"]' ).disabled ).toBe( true );

		syncPaginationActionButtons( form, { currentPage: 0, route: [ 0, 2 ], history: [], pending: true } );
		expect( next.disabled ).toBe( true );
		expect( next.hasAttribute( 'aria-disabled' ) ).toBe( false );
		expect( next.hasAttribute( 'data-pwforms-action-unavailable' ) ).toBe( false );
	} );

	it( 'clones authored Submit as a distinct terminal proxy without duplicating IDs, and removes it when no longer terminal', () => {
		document.body.innerHTML = `<form>
			<div class="pwforms-page" data-page-index="0">
				<div class="wp-block-buttons">
					<div class="wp-block-button next-wrapper"><button class="wp-element-button" data-pwforms-action="next">Continue</button></div>
				</div>
			</div>
			<div class="pwforms-page" data-page-index="1">
				<span id="authored-submit-label">Send application securely</span>
				<span id="authored-submit-help">Final confirmation</span>
				<div id="authored-submit-wrapper" class="wp-block-button is-style-outline authored-wrapper" style="margin-top: 2rem">
					<button id="authored-submit" type="submit" class="wp-element-button authored-send" style="letter-spacing: 0.1em" data-pwforms-action="submit" aria-labelledby="authored-submit-label" aria-describedby="authored-submit-help">Send application</button>
				</div>
			</div>
		</form>`;
		const form = document.querySelector( 'form' );
		const next = form.querySelector( '[data-pwforms-action="next"]' );

		syncPaginationActionButtons( form, { currentPage: 0, route: [ 0, 1 ], visibleRoute: [ 0, 1 ], history: [], terminal: false } );
		expect( next.disabled ).toBe( false );
		expect( form.querySelector( '[data-pwforms-terminal-submit-proxy]' ) ).toBeNull();

		syncPaginationActionButtons( form, { currentPage: 0, route: [ 0, 1 ], visibleRoute: [ 0 ], history: [], terminal: true } );
		expect( next.disabled ).toBe( true );
		expect( next.hasAttribute( 'data-pwforms-effective-action' ) ).toBe( false );

		const wrapper = form.querySelector( '[data-page-index="0"] [data-pwforms-terminal-submit-proxy]' );
		const proxy = wrapper.querySelector( '[data-pwforms-action="submit"]' );
		expect( wrapper.parentElement.classList ).toContain( 'wp-block-buttons' );
		expect( wrapper.previousElementSibling.classList ).toContain( 'next-wrapper' );
		expect( wrapper.classList ).toContain( 'is-style-outline' );
		expect( wrapper.classList ).toContain( 'authored-wrapper' );
		expect( wrapper.style.marginTop ).toBe( '2rem' );
		expect( proxy.getAttribute( 'aria-label' ) ).toBe( 'Send application securely' );
		expect( proxy.classList ).toContain( 'authored-send' );
		expect( proxy.style.letterSpacing ).toBe( '0.1em' );
		expect( proxy.disabled ).toBe( false );
		expect( wrapper.querySelector( '[id]' ) ).toBeNull();
		expect( proxy.hasAttribute( 'aria-labelledby' ) ).toBe( false );
		expect( proxy.hasAttribute( 'aria-describedby' ) ).toBe( false );
		expect( document.querySelectorAll( '#authored-submit' ) ).toHaveLength( 1 );

		syncPaginationActionButtons( form, { currentPage: 0, route: [ 0, 1 ], visibleRoute: [ 0, 1 ], history: [], terminal: false } );
		expect( form.querySelector( '[data-pwforms-terminal-submit-proxy]' ) ).toBeNull();
		expect( next.disabled ).toBe( false );
	} );

	it( 'does not invent a terminal Submit proxy when no authored Submit exists', () => {
		document.body.innerHTML = `<form>
			<div class="pwforms-page" data-page-index="0"><button data-pwforms-action="next">Continue</button></div>
			<div class="pwforms-page" data-page-index="1"></div>
		</form>`;
		const form = document.querySelector( 'form' );

		syncPaginationActionButtons( form, { currentPage: 0, route: [ 0, 1 ], history: [], terminal: true } );
		expect( form.querySelector( '[data-pwforms-action="next"]' ).disabled ).toBe( true );
		expect( form.querySelector( '[data-pwforms-terminal-submit-proxy]' ) ).toBeNull();
	} );
} );
