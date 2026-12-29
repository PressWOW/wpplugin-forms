/**
 * Browser-compatible UUID v4 helpers for stable editor identifiers.
 *
 * @package
 */

export const UUID_PATTERN =
	/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
export const UUID_V4_PATTERN =
	/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
export const isUuid = ( v ) => typeof v === 'string' && UUID_PATTERN.test( v );
export const isUuidV4 = ( v ) =>
	typeof v === 'string' && UUID_V4_PATTERN.test( v );

export const createUuid = () => {
	const api = globalThis.crypto;
	if ( typeof api?.randomUUID === 'function' ) {
		return api.randomUUID();
	}
	const bytes = new Uint8Array( 16 );
	if ( typeof api?.getRandomValues === 'function' ) {
		api.getRandomValues( bytes );
	} else {
		for ( let i = 0; i < 16; i += 1 ) {
			bytes[ i ] = Math.floor( Math.random() * 256 );
		}
	}
	bytes[ 6 ] = ( bytes[ 6 ] % 16 ) + 64;
	bytes[ 8 ] = ( bytes[ 8 ] % 64 ) + 128;
	return Array.from( bytes, ( b ) => b.toString( 16 ).padStart( 2, '0' ) )
		.join( '' )
		.replace( /^(.{8})(.{4})(.{4})(.{4})(.{12})$/, '$1-$2-$3-$4-$5' );
};
