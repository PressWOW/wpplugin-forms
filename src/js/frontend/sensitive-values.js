/**
 * Form-instance-scoped, memory-only Password values.
 *
 * This module deliberately has no storage, history, logging, markup, or formula
 * dependencies. Callers provide the authoritative route after each response.
 *
 * @package
 */

const normalizedName = ( control ) => {
	const name = control?.getAttribute?.( 'name' ) || '';
	return name.endsWith( '[]' ) ? name.slice( 0, -2 ) : name;
};

const pageIndexOf = ( control, fallback = 0 ) => {
	const page = control?.closest?.( '.pwforms-page' );
	const parsed = Number.parseInt( page?.dataset?.pageIndex || '', 10 );
	return Number.isInteger( parsed ) ? parsed : fallback;
};

const conditionVisible = ( control ) => {
	const field = control?.closest?.( '.pwforms-field' );
	const page = control?.closest?.( '.pwforms-page' );
	return (
		control?.disabled !== true &&
		control?.hidden !== true &&
		control?.getAttribute?.( 'aria-hidden' ) !== 'true' &&
		field?.dataset?.pwformsConditionVisible !== 'false' &&
		field?.getAttribute?.( 'aria-hidden' ) !== 'true' &&
		! field?.hidden &&
		page?.dataset?.pwformsConditionVisible !== 'false'
	);
};

const passwordControls = ( scope ) =>
	Array.from(
		scope?.querySelectorAll?.( 'input[type="password"][name]' ) || []
	);

const sensitiveControllers = new WeakMap();
const liveSensitiveControllers = new Set();
let sensitiveLifecycleBound = false;

const eachLiveSensitiveController = ( callback ) => {
	liveSensitiveControllers.forEach( ( reference ) => {
		const controller =
			typeof reference?.deref === 'function'
				? reference.deref()
				: reference;
		if ( ! controller ) {
			liveSensitiveControllers.delete( reference );
			return;
		}
		callback( controller );
	} );
};

const registerSensitiveLifecycle = ( controller ) => {
	eachLiveSensitiveController( () => {} );
	liveSensitiveControllers.add(
		typeof WeakRef === 'function' ? new WeakRef( controller ) : controller
	);
	if ( sensitiveLifecycleBound ) {
		return;
	}
	sensitiveLifecycleBound = true;
	window.addEventListener( 'pagehide', () => {
		eachLiveSensitiveController( ( liveController ) => {
			liveController.clear();
		} );
	} );
	if (
		typeof window.MutationObserver === 'function' &&
		document.documentElement
	) {
		const observer = new window.MutationObserver( () => {
			eachLiveSensitiveController( ( liveController ) => {
				liveController.syncConnection();
			} );
		} );
		observer.observe( document.documentElement, {
			childList: true,
			subtree: true,
		} );
	}
};

/**
 * Create the sensitive controller for one concrete form element.
 *
 * @param {HTMLFormElement} form        Rendered form instance.
 * @param {Array<Object>}   descriptors Authoritative rendered field schema.
 * @return {Object} Sensitive controller.
 */
export const createSensitiveValuesController = ( form, descriptors = [] ) => {
	const values = new Map();
	const descriptorPages = new Map();
	let currentPage = 0;
	let routePages = new Set( [ 0 ] );
	let visiblePages = null;
	let wasConnected = form.isConnected;

	( Array.isArray( descriptors ) ? descriptors : [] ).forEach(
		( descriptor ) => {
			if (
				descriptor?.inputType !== 'password' ||
				typeof descriptor.key !== 'string'
			) {
				return;
			}
			descriptorPages.set(
				descriptor.key,
				Number.isInteger( descriptor.page ) ? descriptor.page : 0
			);
		}
	);
	passwordControls( form ).forEach( ( control ) => {
		const key = normalizedName( control );
		if ( key && ! descriptorPages.has( key ) ) {
			descriptorPages.set( key, pageIndexOf( control ) );
		}
	} );

	const controlsForKey = ( key, scope = form ) =>
		passwordControls( scope ).filter(
			( control ) => normalizedName( control ) === key
		);

	const pageForKey = ( key, control = null ) =>
		descriptorPages.has( key )
			? descriptorPages.get( key )
			: pageIndexOf( control );

	const blankKey = ( key ) => {
		values.delete( key );
		controlsForKey( key ).forEach( ( control ) => {
			control.value = '';
		} );
	};

	const keyIsVisible = ( key ) => {
		const controls = controlsForKey( key );
		const page = pageForKey( key, controls[ 0 ] );
		if ( visiblePages && ! visiblePages.has( page ) ) {
			return false;
		}
		return controls.length === 0 || controls.some( conditionVisible );
	};

	const captureControl = ( control ) => {
		if (
			! control?.matches?.( 'input[type="password"][name]' ) ||
			pageIndexOf( control ) !== currentPage ||
			! routePages.has( currentPage )
		) {
			return;
		}
		const key = normalizedName( control );
		if ( ! key ) {
			return;
		}
		descriptorPages.set( key, pageIndexOf( control ) );
		if ( ! conditionVisible( control ) || control.value === '' ) {
			blankKey( key );
			return;
		}
		values.set( key, control.value );
	};

	const capturePage = ( page = currentPage ) => {
		if ( page !== currentPage || ! routePages.has( page ) ) {
			return;
		}
		passwordControls( form ).forEach( ( control ) => {
			if ( pageIndexOf( control ) === page ) {
				captureControl( control );
			}
		} );
	};

	const setNavigation = ( history = [], activePage = currentPage ) => {
		currentPage = activePage;
		routePages = new Set( [ ...history, activePage ] );
	};

	const applyAuthoritativeRoute = ( history, visibleIndexes ) => {
		if ( Array.isArray( visibleIndexes ) ) {
			visiblePages = new Set( visibleIndexes );
		}
		const authoritative = new Set(
			Array.isArray( history ) ? history : [ currentPage ]
		);
		Array.from( values.keys() ).forEach( ( key ) => {
			const page = pageForKey( key );
			if (
				! authoritative.has( page ) ||
				( visiblePages && ! visiblePages.has( page ) ) ||
				! keyIsVisible( key )
			) {
				blankKey( key );
			}
		} );
		routePages = new Set( authoritative );
	};

	const pruneVisibility = () => {
		Array.from( values.keys() ).forEach( ( key ) => {
			if ( ! keyIsVisible( key ) ) {
				blankKey( key );
			}
		} );
	};

	const sensitiveValuesForRoute = ( pages = routePages ) => {
		pruneVisibility();
		const allowed = pages instanceof Set ? pages : new Set( pages );
		const result = Object.create( null );
		values.forEach( ( value, key ) => {
			const page = pageForKey( key );
			if (
				value !== '' &&
				allowed.has( page ) &&
				( ! visiblePages || visiblePages.has( page ) ) &&
				keyIsVisible( key )
			) {
				result[ key ] = value;
			}
		} );
		return result;
	};

	const valueForValidation = ( key ) => {
		const page = pageForKey( key );
		if ( ! routePages.has( page ) || ! keyIsVisible( key ) ) {
			blankKey( key );
			return '';
		}
		return values.get( key ) || '';
	};

	const rebind = ( scope ) => {
		pruneVisibility();
		passwordControls( scope ).forEach( ( control ) => {
			const key = normalizedName( control );
			descriptorPages.set( key, pageIndexOf( control ) );
			control.value =
				routePages.has( pageForKey( key, control ) ) &&
				keyIsVisible( key )
					? values.get( key ) || ''
					: '';
		} );
	};

	const clear = () => {
		values.clear();
		passwordControls( form ).forEach( ( control ) => {
			control.value = '';
		} );
	};
	const syncConnection = () => {
		if ( form.isConnected ) {
			wasConnected = true;
			return;
		}
		if ( wasConnected ) {
			clear();
			wasConnected = false;
		}
	};

	const controller = {
		captureControl,
		capturePage,
		setNavigation,
		applyAuthoritativeRoute,
		pruneVisibility,
		sensitiveValuesForRoute,
		valueForValidation,
		rebind,
		clear,
		syncConnection,
	};
	registerSensitiveLifecycle( controller );
	return controller;
};

/**
 * Bind at most one controller to a concrete form instance.
 *
 * @param {HTMLFormElement} form        Rendered form instance.
 * @param {Array<Object>}   descriptors Authoritative rendered field schema.
 * @return {Object} Sensitive controller.
 */
export const bindSensitiveValuesController = ( form, descriptors = [] ) => {
	if ( sensitiveControllers.has( form ) ) {
		return sensitiveControllers.get( form );
	}
	const controller = createSensitiveValuesController( form, descriptors );
	sensitiveControllers.set( form, controller );
	return controller;
};

/**
 * Read the controller without creating one.
 *
 * @param {HTMLFormElement} form Rendered form instance.
 * @return {Object|null} Sensitive controller.
 */
export const sensitiveValuesControllerFor = ( form ) =>
	sensitiveControllers.get( form ) || null;
