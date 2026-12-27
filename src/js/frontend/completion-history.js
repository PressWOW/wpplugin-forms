const HISTORY_KEY = 'pwformsCompletedInstances';

const completedKeys = ( state ) =>
	Array.isArray( state?.[ HISTORY_KEY ] ) ? state[ HISTORY_KEY ] : [];

/**
 * Stable identity for one rendered form instance within one history entry.
 *
 * @param {HTMLFormElement} form Form instance.
 */
export const completionHistoryKey = ( form ) =>
	[
		form?.dataset?.pwformsInstance || '',
		form?.dataset?.formId || '',
		form?.dataset?.pwformsSourceId || '',
		form?.dataset?.pwformsEmbedId || '',
	].join( '|' );

/**
 * Coordinate completed form instances with the browser history entry.
 *
 * One pageshow listener serves all registered instances and is removed after
 * the final registration is released. The history mark belongs to the source
 * entry because it is written synchronously before redirect navigation.
 *
 * @param {Window} browserWindow Owning browser window.
 */
export const createCompletionHistory = ( browserWindow = window ) => {
	const restorers = new Map();
	let listening = false;

	const isCompleted = ( key ) =>
		completedKeys( browserWindow.history.state ).includes( key );
	const restore = () => {
		restorers.forEach( ( terminalize, key ) => {
			if ( isCompleted( key ) ) {
				terminalize();
			}
		} );
	};
	const listen = () => {
		if ( listening ) {
			return;
		}
		browserWindow.addEventListener( 'pageshow', restore );
		listening = true;
	};
	const unlisten = () => {
		if ( listening && restorers.size === 0 ) {
			browserWindow.removeEventListener( 'pageshow', restore );
			listening = false;
		}
	};

	return {
		register( key, terminalize ) {
			restorers.set( key, terminalize );
			listen();
			if ( isCompleted( key ) ) {
				terminalize();
			}
			return () => {
				if ( restorers.get( key ) === terminalize ) {
					restorers.delete( key );
				}
				unlisten();
			};
		},
		markCompleted( key ) {
			const previous = browserWindow.history.state;
			const keys = new Set( completedKeys( previous ) );
			keys.add( key );
			// The response is already complete on the server. Terminalize and
			// discard its credentials even when history state is unavailable.
			restorers.get( key )?.();
			let marked = false;
			try {
				browserWindow.history.replaceState(
					{ ...( previous || {} ), [ HISTORY_KEY ]: [ ...keys ] },
					''
				);
				marked = true;
			} catch {
				// A terminalized bfcache document remains safe. A full reload
				// naturally renders a fresh form without the completed token.
			}
			return () => {
				if ( ! marked ) {
					return true;
				}
				try {
					browserWindow.history.replaceState( previous, '' );
					return true;
				} catch {
					// The caller must keep this instance terminal while its
					// completed marker remains authoritative for this entry.
					return false;
				}
			};
		},
		isCompleted,
	};
};
