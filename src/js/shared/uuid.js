/**
 * Browser-compatible UUID v4 generation for stable editor identifiers.
 *
 * @package
 */

/**
 * Generate a standards-shaped UUID v4.
 *
 * Modern browsers use crypto.randomUUID(). The fallback uses getRandomValues()
 * when available and still sets the RFC 4122 version/variant bits. Math.random
 * is the final compatibility path for tests and older editor environments; the
 * identifier is for stable editor identity, not authentication.
 *
 * @return {string} UUID.
 */
export const createUuid = () => {
	const cryptoApi = globalThis.crypto;
	if ( typeof cryptoApi?.randomUUID === 'function' ) {
		return cryptoApi.randomUUID();
	}

	const bytes = new Uint8Array( 16 );
	if ( typeof cryptoApi?.getRandomValues === 'function' ) {
		cryptoApi.getRandomValues( bytes );
	} else {
		for ( let index = 0; index < bytes.length; index += 1 ) {
			bytes[ index ] = Math.floor( Math.random() * 256 );
		}
	}
	bytes[ 6 ] = ( bytes[ 6 ] % 16 ) + 64;
	bytes[ 8 ] = ( bytes[ 8 ] % 64 ) + 128;

	const hex = Array.from( bytes, ( byte ) =>
		byte.toString( 16 ).padStart( 2, '0' )
	).join( '' );

	return `${ hex.slice( 0, 8 ) }-${ hex.slice( 8, 12 ) }-${ hex.slice(
		12,
		16
	) }-${ hex.slice( 16, 20 ) }-${ hex.slice( 20 ) }`;
};
