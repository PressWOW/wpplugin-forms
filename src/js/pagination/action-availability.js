/**
 * Pagination action availability.
 *
 * @package
 */

const paginationActions = new Set( [ 'next', 'previous' ] );
const authoredSubmitVisibility = new WeakMap();
const terminalSubmitProxySelector =
	'[data-pwforms-terminal-submit-proxy="true"]';
const idReferenceAttributes = [
	'aria-activedescendant',
	'aria-controls',
	'aria-describedby',
	'aria-details',
	'aria-errormessage',
	'aria-flowto',
	'aria-labelledby',
	'aria-owns',
	'for',
	'form',
	'headers',
	'list',
];

const routePosition = ( route, page ) =>
	route.findIndex( ( item ) => item === page );

/**
 * Resolve whether one authored action has a route destination.
 *
 * Page identifiers are intentionally opaque. Gutenberg supplies client IDs and
 * the frontend supplies numeric page indexes.
 *
 * @param {string} action Action name.
 * @param {Object} state  Route state.
 * @return {{available: boolean, target: unknown, reason: string}} Resolution.
 */
export const paginationActionAvailability = ( action, state = {} ) => {
	if ( ! paginationActions.has( action ) ) {
		return { available: true, target: null, reason: '' };
	}

	const route = Array.isArray( state.route ) ? state.route : [];
	const history = Array.isArray( state.history ) ? state.history : [];
	const current = state.currentPage;

	if ( action === 'next' ) {
		const position = routePosition( route, current );
		const target = position >= 0 ? route[ position + 1 ] : undefined;
		return target !== undefined
			? { available: true, target, reason: '' }
			: {
					available: false,
					target: null,
					reason: 'no-next-page',
				};
	}

	const currentPosition = routePosition( route, current );
	const target = [ ...history ].reverse().find( ( item ) => {
		const position = routePosition( route, item );
		return position >= 0 && position < currentPosition;
	} );
	return target !== undefined
		? { available: true, target, reason: '' }
		: {
				available: false,
				target: null,
				reason: 'no-previous-page',
			};
};

const pageIndex = ( page, fallback ) => {
	const parsed = Number.parseInt( page?.dataset?.pageIndex || '', 10 );
	return Number.isInteger( parsed ) ? parsed : fallback;
};

const applyAvailability = ( button, availability, pending = false ) => {
	button.disabled = pending || ! availability.available;
	if ( availability.available ) {
		button.removeAttribute( 'aria-disabled' );
		button.removeAttribute( 'data-pwforms-action-unavailable' );
		return;
	}

	button.setAttribute( 'aria-disabled', 'true' );
	button.setAttribute(
		'data-pwforms-action-unavailable',
		availability.reason
	);
};

const authoredSubmitAfterPage = ( pages, currentPage ) => {
	const currentPosition = pages.findIndex(
		( page, fallback ) => pageIndex( page, fallback ) === currentPage
	);
	if ( currentPosition < 0 ) {
		return null;
	}

	for ( const page of pages.slice( currentPosition + 1 ) ) {
		const submit = page.querySelector(
			`[data-pwforms-action="submit"]:not(${ terminalSubmitProxySelector })`
		);
		if ( submit ) {
			return submit;
		}
	}
	return null;
};

const removeTerminalSubmitProxy = ( page ) => {
	page.querySelectorAll( terminalSubmitProxySelector ).forEach( ( proxy ) =>
		proxy.remove()
	);
};

const referencedAccessibleName = ( button ) => {
	const direct = button.getAttribute( 'aria-label' )?.trim();
	if ( direct ) {
		return direct;
	}

	const labelledBy = button.getAttribute( 'aria-labelledby' )?.trim();
	if ( labelledBy ) {
		const scope = button.closest( 'form' );
		const scopedIds = new Map(
			Array.from( scope?.querySelectorAll?.( '[id]' ) || [] ).map(
				( element ) => [ element.id, element ]
			)
		);
		const resolved = labelledBy
			.split( /\s+/ )
			.map( ( id ) =>
				(
					scopedIds.get( id ) ||
					button.ownerDocument?.getElementById( id )
				)?.textContent?.trim()
			)
			.filter( Boolean )
			.join( ' ' )
			.trim();
		if ( resolved ) {
			return resolved;
		}
	}

	return button.textContent?.trim() || '';
};

const sanitizeProxyIdentity = ( root ) => {
	[ root, ...root.querySelectorAll( '*' ) ].forEach( ( element ) => {
		element.removeAttribute( 'id' );
		idReferenceAttributes.forEach( ( attribute ) =>
			element.removeAttribute( attribute )
		);
		for ( const attribute of [ 'href', 'xlink:href' ] ) {
			if ( element.getAttribute( attribute )?.startsWith( '#' ) ) {
				element.removeAttribute( attribute );
			}
		}
	} );
};

const cloneSubmitWrapper = ( authoredSubmit ) => {
	const authoredWrapper = authoredSubmit.closest( '.wp-block-button' );
	const wrapper = authoredWrapper
		? authoredWrapper.cloneNode( true )
		: authoredSubmit.ownerDocument.createElement( 'div' );
	if ( ! authoredWrapper ) {
		wrapper.className = 'wp-block-button';
		wrapper.append( authoredSubmit.cloneNode( true ) );
	}

	const submit = wrapper.querySelector( '[data-pwforms-action="submit"]' );
	if ( ! submit ) {
		return null;
	}
	const accessibleName = referencedAccessibleName( authoredSubmit );
	sanitizeProxyIdentity( wrapper );
	if ( accessibleName ) {
		submit.setAttribute( 'aria-label', accessibleName );
	}

	wrapper.dataset.pwformsTerminalSubmitProxy = 'true';
	wrapper.hidden = false;
	wrapper.removeAttribute( 'hidden' );
	wrapper.removeAttribute( 'aria-hidden' );
	submit.hidden = false;
	submit.removeAttribute( 'hidden' );
	submit.removeAttribute( 'aria-hidden' );
	submit.removeAttribute( 'aria-disabled' );
	submit.removeAttribute( 'data-pwforms-action-unavailable' );

	return { wrapper, submit };
};

const ensureTerminalSubmitProxy = ( page, pages, currentPage, pending ) => {
	if (
		page.querySelector(
			`[data-pwforms-action="submit"]:not(${ terminalSubmitProxySelector })`
		)
	) {
		return;
	}
	const next = page.querySelector( '[data-pwforms-action="next"]' );
	const authoredSubmit = authoredSubmitAfterPage( pages, currentPage );
	if ( ! next || ! authoredSubmit ) {
		return;
	}

	const proxy = cloneSubmitWrapper( authoredSubmit );
	if ( ! proxy ) {
		return;
	}
	proxy.submit.disabled = pending;
	const nextWrapper = next.closest( '.wp-block-button' );
	const insertionPoint =
		nextWrapper && page.contains( nextWrapper ) ? nextWrapper : next;
	insertionPoint.after( proxy.wrapper );
};

/**
 * Synchronize rendered pagination buttons with one form route.
 *
 * @param {HTMLFormElement} form  Rendered form.
 * @param {Object}          state Route state.
 * @return {void}
 */
export const syncPaginationActionButtons = ( form, state = {} ) => {
	const pages = Array.from(
		form?.querySelectorAll?.( '.pwforms-page' ) || []
	);
	pages.forEach( ( page, fallback ) => {
		const currentPage = pageIndex( page, fallback );
		const terminal =
			typeof state.terminal === 'boolean'
				? state.terminal
				: state.route?.[ state.route.length - 1 ] === currentPage;
		if ( currentPage === state.currentPage ) {
			removeTerminalSubmitProxy( page );
		}
		page.querySelectorAll(
			`[data-pwforms-action="submit"]:not(${ terminalSubmitProxySelector })`
		).forEach( ( button ) => {
			if ( typeof state.terminal !== 'boolean' ) {
				return;
			}
			if ( ! authoredSubmitVisibility.has( button ) ) {
				authoredSubmitVisibility.set( button, button.hidden );
			}
			if ( currentPage !== state.currentPage ) {
				return;
			}

			const authoredHidden = authoredSubmitVisibility.get( button );
			const available = terminal && ! authoredHidden;
			button.hidden = ! available;
			button.disabled = state.pending === true || ! available;
		} );
		if ( currentPage === state.currentPage && terminal ) {
			ensureTerminalSubmitProxy(
				page,
				pages,
				currentPage,
				state.pending === true
			);
		}
		page.querySelectorAll(
			'[data-pwforms-action="next"], [data-pwforms-action="previous"]'
		).forEach( ( button ) => {
			if ( currentPage !== state.currentPage ) {
				applyAvailability(
					button,
					{
						available: false,
						reason: 'inactive-page',
					},
					state.pending === true
				);
				return;
			}
			const action = button.getAttribute( 'data-pwforms-action' );
			const availability =
				action === 'next' && terminal
					? {
							available: false,
							target: null,
							reason: 'no-next-page',
						}
					: paginationActionAvailability( action, state );
			applyAvailability( button, availability, state.pending === true );
		} );
	} );
};
