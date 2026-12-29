/**
 * Pagination action availability.
 *
 * @package
 */

const authoredSubmitVisibility = new WeakMap();
const PROXY_SEL = '[data-pwforms-terminal-submit-proxy="true"]';
const SUBMIT_SEL = `[data-pwforms-action="submit"]:not(${ PROXY_SEL })`;
const NAV_SEL =
	'[data-pwforms-action="next"], [data-pwforms-action="previous"]';
const UNAVAIL_ATTRS = [ 'aria-disabled', 'data-pwforms-action-unavailable' ];
const ID_REF_ATTRS =
	'id aria-activedescendant aria-controls aria-describedby aria-details aria-errormessage aria-flowto aria-labelledby aria-owns for form headers list'.split(
		' '
	);

const unavailable = ( reason ) => ( {
	available: false,
	target: null,
	reason,
} );
const strip = ( el, attrs ) =>
	attrs.forEach( ( a ) => el.removeAttribute( a ) );

export const paginationActionAvailability = ( action, state = {} ) => {
	if ( action !== 'next' && action !== 'previous' ) {
		return { available: true, target: null, reason: '' };
	}
	const route = Array.isArray( state.route ) ? state.route : [];
	const pos = route.indexOf( state.currentPage );
	let target;
	if ( action === 'next' ) {
		target = pos >= 0 ? route[ pos + 1 ] : undefined;
	} else if ( pos > 0 && Array.isArray( state.history ) ) {
		for ( let i = state.history.length - 1; i >= 0; i -= 1 ) {
			const prev = route.indexOf( state.history[ i ] );
			if ( prev >= 0 && prev < pos ) {
				target = state.history[ i ];
				break;
			}
		}
	}
	return target !== undefined
		? { available: true, target, reason: '' }
		: unavailable(
				action === 'next' ? 'no-next-page' : 'no-previous-page'
			);
};

const applyAvailability = ( btn, avail, pending ) => {
	btn.disabled = pending || ! avail.available;
	if ( avail.available ) {
		strip( btn, UNAVAIL_ATTRS );
	} else {
		btn.setAttribute( 'aria-disabled', 'true' );
		btn.setAttribute( 'data-pwforms-action-unavailable', avail.reason );
	}
};

const accessibleName = ( btn ) => {
	const direct = btn.getAttribute( 'aria-label' )?.trim();
	if ( direct ) {
		return direct;
	}
	const ids = btn.getAttribute( 'aria-labelledby' )?.trim();
	if ( ids ) {
		const scoped = [
			...( btn.closest( 'form' )?.querySelectorAll?.( '[id]' ) || [] ),
		];
		const text = ids
			.split( /\s+/ )
			.map( ( id ) =>
				(
					scoped.find( ( el ) => el.id === id ) ||
					btn.ownerDocument?.getElementById( id )
				)?.textContent?.trim()
			)
			.filter( Boolean )
			.join( ' ' );
		if ( text ) {
			return text;
		}
	}
	return btn.textContent?.trim() || '';
};

const ensureTerminalSubmitProxy = ( page, pages, pos, pending ) => {
	const next =
		! page.querySelector( SUBMIT_SEL ) &&
		page.querySelector( '[data-pwforms-action="next"]' );
	let authored = null;
	for ( let i = pos + 1; next && i < pages.length && ! authored; i += 1 ) {
		authored = pages[ i ].querySelector( SUBMIT_SEL );
	}
	if ( ! authored ) {
		return;
	}
	const wrap = authored.closest( '.wp-block-button' );
	const wrapper = wrap
		? wrap.cloneNode( true )
		: authored.ownerDocument.createElement( 'div' );
	if ( ! wrap ) {
		wrapper.className = 'wp-block-button';
		wrapper.append( authored.cloneNode( true ) );
	}
	const submit = wrapper.querySelector( '[data-pwforms-action="submit"]' );
	if ( ! submit ) {
		return;
	}
	const name = accessibleName( authored );
	for ( const el of [ wrapper, ...wrapper.querySelectorAll( '*' ) ] ) {
		strip( el, ID_REF_ATTRS );
		for ( const a of [ 'href', 'xlink:href' ] ) {
			if ( el.getAttribute( a )?.startsWith( '#' ) ) {
				el.removeAttribute( a );
			}
		}
	}
	if ( name ) {
		submit.setAttribute( 'aria-label', name );
	}
	wrapper.dataset.pwformsTerminalSubmitProxy = 'true';
	for ( const el of [ wrapper, submit ] ) {
		el.hidden = false;
		strip( el, [ 'hidden', 'aria-hidden' ] );
	}
	strip( submit, UNAVAIL_ATTRS );
	submit.disabled = pending;
	const nextWrap = next.closest( '.wp-block-button' );
	( nextWrap && page.contains( nextWrap ) ? nextWrap : next ).after(
		wrapper
	);
};

export const syncPaginationActionButtons = ( form, state = {} ) => {
	const pages = [ ...( form?.querySelectorAll?.( '.pwforms-page' ) || [] ) ];
	const pending = state.pending === true;
	const hasTerminal = typeof state.terminal === 'boolean';
	const lastPage = state.route?.[ state.route.length - 1 ];

	pages.forEach( ( page, pos ) => {
		const parsed = Number.parseInt( page?.dataset?.pageIndex || '', 10 );
		const idx = Number.isInteger( parsed ) ? parsed : pos;
		const isCurrent = idx === state.currentPage;
		const terminal = hasTerminal ? state.terminal : lastPage === idx;

		if ( isCurrent ) {
			page.querySelectorAll( PROXY_SEL ).forEach( ( el ) => el.remove() );
		}
		if ( hasTerminal ) {
			for ( const btn of page.querySelectorAll( SUBMIT_SEL ) ) {
				if ( ! authoredSubmitVisibility.has( btn ) ) {
					authoredSubmitVisibility.set( btn, btn.hidden );
				}
				if ( isCurrent ) {
					const ok =
						terminal && ! authoredSubmitVisibility.get( btn );
					btn.hidden = ! ok;
					btn.disabled = pending || ! ok;
				}
			}
		}
		if ( isCurrent && terminal ) {
			ensureTerminalSubmitProxy( page, pages, pos, pending );
		}
		for ( const btn of page.querySelectorAll( NAV_SEL ) ) {
			const action = btn.getAttribute( 'data-pwforms-action' );
			let avail = unavailable( 'inactive-page' );
			if ( isCurrent ) {
				avail =
					action === 'next' && terminal
						? unavailable( 'no-next-page' )
						: paginationActionAvailability( action, state );
			}
			applyAvailability( btn, avail, pending );
		}
	} );
};
