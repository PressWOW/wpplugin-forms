/**
 * Native fetch() REST transport for the frontend Script Module.
 *
 * @package
 */

import { getFrontendConfig, getMessageText } from './config';

const NAMESPACE_PREFIX = '/pwforms/v1/';

const resolveEndpointUrl = ( path ) => {
	const { restUrl } = getFrontendConfig();
	const normalized = String( path || '' );
	if ( ! restUrl ) {
		return `/wp-json${
			normalized.startsWith( '/' ) ? normalized : `/${ normalized }`
		}`;
	}
	const base = restUrl.endsWith( '/' ) ? restUrl : `${ restUrl }/`;
	if (
		normalized.startsWith( NAMESPACE_PREFIX ) &&
		base.endsWith( 'pwforms/v1/' )
	) {
		return `${ base }${ normalized.slice( NAMESPACE_PREFIX.length ) }`;
	}
	return `${ base }${ normalized.replace( /^\/+/, '' ) }`;
};

export const request = async ( {
	path,
	method = 'GET',
	data,
	headers = {},
} ) => {
	const { nonce } = getFrontendConfig();
	const response = await globalThis.fetch( resolveEndpointUrl( path ), {
		method,
		credentials: 'same-origin',
		headers: {
			Accept: 'application/json',
			...( data !== undefined
				? { 'Content-Type': 'application/json' }
				: {} ),
			...( nonce ? { 'X-WP-Nonce': nonce } : {} ),
			...headers,
		},
		...( data !== undefined ? { body: JSON.stringify( data ) } : {} ),
	} );

	let payload = null;
	if ( response.status !== 204 ) {
		const raw = await response.text();
		if ( raw ) {
			try {
				payload = JSON.parse( raw );
			} catch {
				payload = null;
			}
		}
	}

	if ( ! response.ok ) {
		const error = new Error(
			( typeof payload?.message === 'string' && payload.message ) ||
				getMessageText( 'submitError' )
		);
		if ( payload && typeof payload === 'object' ) {
			Object.assign( error, payload );
		}
		error.status = response.status;
		throw error;
	}

	return payload;
};
