const HISTORY_KEY = 'pwformsCompletedInstances';

const completedKeys = ( state ) =>
	Array.isArray( state?.[ HISTORY_KEY ] ) ? state[ HISTORY_KEY ] : [];

export const completionHistoryKey = ( form ) =>
	[
		form?.dataset?.pwformsInstance || '',
		form?.dataset?.formId || '',
		form?.dataset?.pwformsSourceId || '',
		form?.dataset?.pwformsEmbedId || '',
	].join( '|' );

export const createCompletionHistory = ( browserWindow = window ) => {
	const restorers = new Map();
	let listening = false;

	const isCompleted = ( key ) =>
		completedKeys( browserWindow.history.state ).includes( key );
	const restore = () => {
		for ( const [ key, terminalize ] of restorers ) {
			if ( isCompleted( key ) ) {
				terminalize();
			}
		}
	};

	return {
		register( key, terminalize ) {
			restorers.set( key, terminalize );
			if ( ! listening ) {
				browserWindow.addEventListener( 'pageshow', restore );
				listening = true;
			}
			if ( isCompleted( key ) ) {
				terminalize();
			}
			return () => {
				if ( restorers.get( key ) === terminalize ) {
					restorers.delete( key );
				}
				if ( listening && restorers.size === 0 ) {
					browserWindow.removeEventListener( 'pageshow', restore );
					listening = false;
				}
			};
		},
		markCompleted( key ) {
			const previous = browserWindow.history.state;
			const keys = new Set( completedKeys( previous ) );
			keys.add( key );
			restorers.get( key )?.();
			let marked = false;
			try {
				browserWindow.history.replaceState(
					{ ...( previous || {} ), [ HISTORY_KEY ]: [ ...keys ] },
					''
				);
				marked = true;
			} catch {
				// Terminalized bfcache document remains safe; reload starts fresh.
			}
			return () => {
				if ( ! marked ) {
					return true;
				}
				try {
					browserWindow.history.replaceState( previous, '' );
					return true;
				} catch {
					return false;
				}
			};
		},
		isCompleted,
	};
};
