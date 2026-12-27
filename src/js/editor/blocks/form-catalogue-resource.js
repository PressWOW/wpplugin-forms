/**
 * Versioned resource state for the reusable-form catalogue.
 *
 * Catalogue responses are editor resources, never authoritative block state.
 * A settled response is deliberately not cached. Only simultaneous reads for
 * the same request identity share work, and response generations prevent an
 * older request from replacing a newer catalogue.
 *
 * @package
 */

/**
 * Begin a catalogue load without discarding the last good records.
 *
 * @param {Object} state      Current resource state.
 * @param {number} generation New request generation.
 * @return {Object} Loading resource state.
 */
export const beginCatalogueLoad = ( state, generation ) => ( {
	status: 'loading',
	generation,
	records: Array.isArray( state?.records ) ? state.records : [],
	error: null,
} );

/**
 * Commit a catalogue response only when it still owns the active generation.
 *
 * @param {Object} state      Current resource state.
 * @param {number} generation Settled request generation.
 * @param {Array}  records    Returned catalogue records.
 * @return {Object} Updated or unchanged resource state.
 */
export const completeCatalogueLoad = ( state, generation, records ) => {
	if ( state.generation !== generation ) {
		return state;
	}

	return {
		status: 'ready',
		generation,
		records: Array.isArray( records ) ? records : [],
		error: null,
	};
};

/**
 * Record a load failure without replacing the last good catalogue.
 *
 * @param {Object} state      Current resource state.
 * @param {number} generation Failed request generation.
 * @param {Error}  error      Resource failure.
 * @return {Object} Updated or unchanged resource state.
 */
export const failCatalogueLoad = ( state, generation, error ) => {
	if ( state.generation !== generation ) {
		return state;
	}

	return {
		status: 'error',
		generation,
		records: state.records,
		error,
	};
};

/**
 * Create an in-flight-only request coordinator.
 *
 * @param {(...args: unknown[]) => unknown} fetcher Resource fetch function.
 * @return {(...args: unknown[]) => unknown} Request function keyed by the complete resource identity.
 */
export const createFormCatalogueRequester = ( fetcher ) => {
	const inFlight = new Map();

	return ( resourceKey, options ) => {
		const current = inFlight.get( resourceKey );
		if ( current ) {
			return current;
		}

		let request;
		try {
			request = Promise.resolve( fetcher( options ) );
		} catch ( error ) {
			request = Promise.reject( error );
		}

		inFlight.set( resourceKey, request );
		const remove = () => {
			if ( inFlight.get( resourceKey ) === request ) {
				inFlight.delete( resourceKey );
			}
		};
		request.then( remove, remove );

		return request;
	};
};
