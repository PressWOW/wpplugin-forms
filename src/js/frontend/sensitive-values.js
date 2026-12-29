/**
 * Form-instance-scoped, memory-only Password values.
 *
 * Deliberately has no storage, history, logging, markup, or formula deps.
 *
 * @package
 */

const PASSWORD_SELECTOR = 'input[type="password"][name]';
const controllers = new WeakMap();
const live = new Set();
let lifecycleBound = false;

const nameOf = ( el ) => {
	const name = el?.getAttribute?.( 'name' ) || '';
	return name.endsWith( '[]' ) ? name.slice( 0, -2 ) : name;
};

const pageOf = ( el, fallback = 0 ) => {
	const n = Number.parseInt(
		el?.closest?.( '.pwforms-page' )?.dataset?.pageIndex || '',
		10
	);
	return Number.isInteger( n ) ? n : fallback;
};

const isVisible = ( el ) => {
	const field = el?.closest?.( '.pwforms-field' );
	const page = el?.closest?.( '.pwforms-page' );
	return (
		el?.disabled !== true &&
		el?.hidden !== true &&
		el?.getAttribute?.( 'aria-hidden' ) !== 'true' &&
		field?.dataset?.pwformsConditionVisible !== 'false' &&
		field?.getAttribute?.( 'aria-hidden' ) !== 'true' &&
		! field?.hidden &&
		page?.dataset?.pwformsConditionVisible !== 'false'
	);
};

const passwordInputs = ( scope ) =>
	Array.from( scope?.querySelectorAll?.( PASSWORD_SELECTOR ) || [] );

const eachLive = ( fn ) => {
	for ( const ref of live ) {
		const ctrl = typeof ref?.deref === 'function' ? ref.deref() : ref;
		if ( ! ctrl ) {
			live.delete( ref );
		} else {
			fn( ctrl );
		}
	}
};

const registerLifecycle = ( ctrl ) => {
	eachLive( () => {} );
	live.add( typeof WeakRef === 'function' ? new WeakRef( ctrl ) : ctrl );
	if ( lifecycleBound ) {
		return;
	}
	lifecycleBound = true;
	window.addEventListener( 'pagehide', () => eachLive( ( c ) => c.clear() ) );
	if (
		typeof window.MutationObserver === 'function' &&
		document.documentElement
	) {
		new window.MutationObserver( ( list ) => {
			if (
				live.size > 0 &&
				list.some(
					( m ) =>
						m.removedNodes.length > 0 || m.addedNodes.length > 0
				)
			) {
				eachLive( ( c ) => c.syncConnection() );
			}
		} ).observe( document.documentElement, {
			childList: true,
			subtree: true,
		} );
	}
};

export const createSensitiveValuesController = ( form, descriptors = [] ) => {
	const values = new Map();
	const pages = new Map();
	let currentPage = 0;
	let routePages = new Set( [ 0 ] );
	let visiblePages = null;
	let wasConnected = form.isConnected;

	for ( const d of Array.isArray( descriptors ) ? descriptors : [] ) {
		if ( d?.inputType === 'password' && typeof d.key === 'string' ) {
			pages.set( d.key, Number.isInteger( d.page ) ? d.page : 0 );
		}
	}
	for ( const el of passwordInputs( form ) ) {
		const key = nameOf( el );
		if ( key && ! pages.has( key ) ) {
			pages.set( key, pageOf( el ) );
		}
	}

	const controlsFor = ( key ) =>
		passwordInputs( form ).filter( ( el ) => nameOf( el ) === key );
	const pageFor = ( key, el = null ) =>
		pages.has( key ) ? pages.get( key ) : pageOf( el );
	const blank = ( key ) => {
		values.delete( key );
		controlsFor( key ).forEach( ( el ) => {
			el.value = '';
		} );
	};
	const keyVisible = ( key ) => {
		const list = controlsFor( key );
		const page = pageFor( key, list[ 0 ] );
		return (
			( ! visiblePages || visiblePages.has( page ) ) &&
			( list.length === 0 || list.some( isVisible ) )
		);
	};

	const captureControl = ( el ) => {
		if (
			! el?.matches?.( PASSWORD_SELECTOR ) ||
			pageOf( el ) !== currentPage ||
			! routePages.has( currentPage )
		) {
			return;
		}
		const key = nameOf( el );
		if ( ! key ) {
			return;
		}
		pages.set( key, pageOf( el ) );
		if ( ! isVisible( el ) || el.value === '' ) {
			blank( key );
		} else {
			values.set( key, el.value );
		}
	};

	const capturePage = ( page = currentPage ) => {
		if ( page !== currentPage || ! routePages.has( page ) ) {
			return;
		}
		passwordInputs( form ).forEach( ( el ) => {
			if ( pageOf( el ) === page ) {
				captureControl( el );
			}
		} );
	};

	const pruneKeys = ( allowed = null ) => {
		for ( const key of Array.from( values.keys() ) ) {
			if (
				( allowed && ! allowed.has( pageFor( key ) ) ) ||
				! keyVisible( key )
			) {
				blank( key );
			}
		}
	};

	const clear = () => {
		values.clear();
		passwordInputs( form ).forEach( ( el ) => {
			el.value = '';
		} );
	};

	const controller = {
		captureControl,
		capturePage,
		setNavigation: ( history = [], activePage = currentPage ) => {
			currentPage = activePage;
			routePages = new Set( [ ...history, activePage ] );
		},
		applyAuthoritativeRoute: ( history, visibleIndexes ) => {
			if ( Array.isArray( visibleIndexes ) ) {
				visiblePages = new Set( visibleIndexes );
			}
			const auth = new Set(
				Array.isArray( history ) ? history : [ currentPage ]
			);
			pruneKeys( auth );
			routePages = auth;
		},
		pruneVisibility: () => pruneKeys(),
		sensitiveValuesForRoute: ( route = routePages ) => {
			pruneKeys();
			const allowed = route instanceof Set ? route : new Set( route );
			const out = Object.create( null );
			for ( const [ key, value ] of values ) {
				if (
					value !== '' &&
					allowed.has( pageFor( key ) ) &&
					keyVisible( key )
				) {
					out[ key ] = value;
				}
			}
			return out;
		},
		valueForValidation: ( key ) => {
			if ( ! routePages.has( pageFor( key ) ) || ! keyVisible( key ) ) {
				blank( key );
				return '';
			}
			return values.get( key ) || '';
		},
		rebind: ( scope ) => {
			pruneKeys();
			for ( const el of passwordInputs( scope ) ) {
				const key = nameOf( el );
				pages.set( key, pageOf( el ) );
				el.value =
					routePages.has( pageFor( key, el ) ) && keyVisible( key )
						? values.get( key ) || ''
						: '';
			}
		},
		clear,
		syncConnection: () => {
			if ( form.isConnected ) {
				wasConnected = true;
			} else if ( wasConnected ) {
				clear();
				wasConnected = false;
			}
		},
	};
	registerLifecycle( controller );
	return controller;
};

export const bindSensitiveValuesController = ( form, descriptors = [] ) => {
	if ( ! controllers.has( form ) ) {
		controllers.set(
			form,
			createSensitiveValuesController( form, descriptors )
		);
	}
	return controllers.get( form );
};

export const sensitiveValuesControllerFor = ( form ) =>
	controllers.get( form ) || null;
