/**
 * Versioned resource state for the reusable-form catalogue.
 *
 * @package
 */

import { createInFlightRequester } from '../utils';

export const beginCatalogueLoad = ( state, generation ) => ( {
	status: 'loading',
	generation,
	records: Array.isArray( state?.records ) ? state.records : [],
	error: null,
} );

export const completeCatalogueLoad = ( state, generation, records ) =>
	state.generation === generation
		? {
				status: 'ready',
				generation,
				records: Array.isArray( records ) ? records : [],
				error: null,
			}
		: state;

export const failCatalogueLoad = ( state, generation, error ) =>
	state.generation === generation
		? { status: 'error', generation, records: state.records, error }
		: state;

export const createFormCatalogueRequester = createInFlightRequester;
