/**
 * Pagination action availability contract tests.
 *
 * @package
 */

import {
	paginationActionAvailability,
	syncPaginationActionButtons,
} from '../../src/js/pagination/action-availability';

describe( 'pagination action availability', () => {
	it( 'keeps non-pagination actions available', () => {
		const state = {
			currentPage: 0,
			route: [ 0 ],
			history: [],
		};

		expect( paginationActionAvailability( 'submit', state ) ).toEqual( {
			available: true,
			target: null,
			reason: '',
		} );
		expect( paginationActionAvailability( 'reset', state ) ).toEqual( {
			available: true,
			target: null,
			reason: '',
		} );
	} );

	it( 'resolves Next from the ordered route and ignores skipped pages', () => {
		expect(
			paginationActionAvailability( 'next', {
				currentPage: 0,
				route: [ 0, 2 ],
				history: [],
			} )
		).toEqual( { available: true, target: 2, reason: '' } );
		expect(
			paginationActionAvailability( 'next', {
				currentPage: 2,
				route: [ 0, 2 ],
				history: [ 0 ],
			} )
		).toEqual( {
			available: false,
			target: null,
			reason: 'no-next-page',
		} );
	} );

	it( 'resolves Previous from valid visited history', () => {
		expect(
			paginationActionAvailability( 'previous', {
				currentPage: 'finish',
				route: [ 'start', 'finish' ],
				history: [ 'start' ],
			} )
		).toEqual( { available: true, target: 'start', reason: '' } );
		expect(
			paginationActionAvailability( 'previous', {
				currentPage: 'middle',
				route: [ 'start', 'middle', 'finish' ],
				history: [ 'start', 'removed', 'finish' ],
			} )
		).toEqual( { available: true, target: 'start', reason: '' } );
		expect(
			paginationActionAvailability( 'previous', {
				currentPage: 'start',
				route: [ 'start', 'finish' ],
				history: [ 'removed', 'finish' ],
			} )
		).toEqual( {
			available: false,
			target: null,
			reason: 'no-previous-page',
		} );
	} );

	it( 'disables only pagination actions on inactive pages and unavailable current routes', () => {
		document.body.innerHTML = `
			<form>
				<div class="pwforms-page" data-page-index="0">
					<button data-pwforms-action="previous">Keep Back Label</button>
					<button data-pwforms-action="next">Keep Next Label</button>
					<button data-pwforms-action="submit">Send</button>
					<button data-pwforms-action="reset">Clear</button>
				</div>
				<div class="pwforms-page" data-page-index="2">
					<button data-pwforms-action="previous">Back</button>
					<button data-pwforms-action="next">Continue</button>
				</div>
			</form>`;
		const form = document.querySelector( 'form' );

		syncPaginationActionButtons( form, {
			currentPage: 0,
			route: [ 0, 2 ],
			history: [],
		} );

		const current = form.querySelector( '[data-page-index="0"]' );
		expect(
			current.querySelector( '[data-pwforms-action="previous"]' )
		).toHaveProperty( 'disabled', true );
		expect(
			current
				.querySelector( '[data-pwforms-action="previous"]' )
				.getAttribute( 'data-pwforms-action-unavailable' )
		).toBe( 'no-previous-page' );
		expect(
			current.querySelector( '[data-pwforms-action="next"]' )
		).toHaveProperty( 'disabled', false );
		expect(
			current.querySelector( '[data-pwforms-action="next"]' ).textContent
		).toBe( 'Keep Next Label' );
		expect(
			current.querySelector( '[data-pwforms-action="submit"]' )
		).toHaveProperty( 'disabled', false );
		expect(
			current.querySelector( '[data-pwforms-action="reset"]' )
		).toHaveProperty( 'disabled', false );
		expect(
			form.querySelector(
				'[data-page-index="2"] [data-pwforms-action="previous"]'
			)
		).toHaveProperty( 'disabled', true );
	} );

	it( 'removes renderer-owned disabled state when a changed route gains a destination', () => {
		document.body.innerHTML = `
			<form>
				<div class="pwforms-page" data-page-index="0">
					<button disabled aria-disabled="true" data-pwforms-action="next" data-pwforms-action-unavailable="no-next-page">Continue</button>
				</div>
				<div class="pwforms-page" data-page-index="1"></div>
			</form>`;
		const form = document.querySelector( 'form' );
		const next = form.querySelector( 'button' );

		syncPaginationActionButtons( form, {
			currentPage: 0,
			route: [ 0, 1 ],
			history: [],
		} );

		expect( next.disabled ).toBe( false );
		expect( next.hasAttribute( 'aria-disabled' ) ).toBe( false );
		expect( next.hasAttribute( 'data-pwforms-action-unavailable' ) ).toBe(
			false
		);
	} );

	it( 'keeps available actions disabled while route work is pending', () => {
		document.body.innerHTML = `
			<form>
				<div class="pwforms-page" data-page-index="0">
					<button data-pwforms-action="next">Continue</button>
				</div>
				<div class="pwforms-page" data-page-index="1"></div>
			</form>`;
		const form = document.querySelector( 'form' );
		const next = form.querySelector( 'button' );

		syncPaginationActionButtons( form, {
			currentPage: 0,
			route: [ 0, 1 ],
			history: [],
			pending: true,
		} );

		expect( next.disabled ).toBe( true );
		expect( next.hasAttribute( 'aria-disabled' ) ).toBe( false );
		expect( next.hasAttribute( 'data-pwforms-action-unavailable' ) ).toBe(
			false
		);
	} );

	it( 'keeps authored Next and Submit as distinct controls across conditional terminal discovery', () => {
		document.body.innerHTML = `
			<form>
				<div class="pwforms-page" data-page-index="0">
					<div class="wp-block-buttons">
						<div class="wp-block-button next-wrapper">
							<button class="wp-element-button" data-pwforms-action="next">Continue</button>
						</div>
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

		syncPaginationActionButtons( form, {
			currentPage: 0,
			route: [ 0, 1 ],
			visibleRoute: [ 0, 1 ],
			history: [],
			terminal: false,
		} );

		expect( next.disabled ).toBe( false );
		expect( next.textContent ).toBe( 'Continue' );
		expect(
			form.querySelector( '[data-pwforms-terminal-submit-proxy]' )
		).toBeNull();

		syncPaginationActionButtons( form, {
			currentPage: 0,
			route: [ 0, 1 ],
			visibleRoute: [ 0 ],
			history: [],
			terminal: true,
		} );

		expect( next.disabled ).toBe( true );
		expect( next.textContent ).toBe( 'Continue' );
		expect( next.hasAttribute( 'data-pwforms-effective-action' ) ).toBe(
			false
		);
		const proxyWrapper = form.querySelector(
			'[data-page-index="0"] [data-pwforms-terminal-submit-proxy]'
		);
		const proxy = proxyWrapper.querySelector(
			'[data-pwforms-action="submit"]'
		);
		expect( proxyWrapper.parentElement.classList ).toContain(
			'wp-block-buttons'
		);
		expect( proxyWrapper.previousElementSibling.classList ).toContain(
			'next-wrapper'
		);
		expect( proxyWrapper.classList ).toContain( 'wp-block-button' );
		expect( proxyWrapper.classList ).toContain( 'is-style-outline' );
		expect( proxyWrapper.classList ).toContain( 'authored-wrapper' );
		expect( proxyWrapper.style.marginTop ).toBe( '2rem' );
		expect( proxy.textContent ).toBe( 'Send application' );
		expect( proxy.getAttribute( 'aria-label' ) ).toBe(
			'Send application securely'
		);
		expect( proxy.classList ).toContain( 'authored-send' );
		expect( proxy.style.letterSpacing ).toBe( '0.1em' );
		expect( proxy.dataset.pwformsAction ).toBe( 'submit' );
		expect( proxy.disabled ).toBe( false );
		expect( proxyWrapper.querySelector( '[id]' ) ).toBeNull();
		expect( proxy.hasAttribute( 'aria-labelledby' ) ).toBe( false );
		expect( proxy.hasAttribute( 'aria-describedby' ) ).toBe( false );
		expect( document.querySelectorAll( '#authored-submit' ) ).toHaveLength(
			1
		);
		expect(
			document.querySelectorAll( '#authored-submit-wrapper' )
		).toHaveLength( 1 );

		syncPaginationActionButtons( form, {
			currentPage: 0,
			route: [ 0, 1 ],
			visibleRoute: [ 0, 1 ],
			history: [],
			terminal: false,
		} );
		expect(
			form.querySelector( '[data-pwforms-terminal-submit-proxy]' )
		).toBeNull();
		expect( next.disabled ).toBe( false );
	} );

	it( 'does not invent a terminal Submit when the form has no authored Submit intent', () => {
		document.body.innerHTML = `
			<form>
				<div class="pwforms-page" data-page-index="0">
					<button data-pwforms-action="next">Continue</button>
				</div>
				<div class="pwforms-page" data-page-index="1"></div>
			</form>`;
		const form = document.querySelector( 'form' );

		syncPaginationActionButtons( form, {
			currentPage: 0,
			route: [ 0, 1 ],
			history: [],
			terminal: true,
		} );

		expect(
			form.querySelector( '[data-pwforms-action="next"]' ).disabled
		).toBe( true );
		expect(
			form.querySelector( '[data-pwforms-terminal-submit-proxy]' )
		).toBeNull();
	} );
} );
