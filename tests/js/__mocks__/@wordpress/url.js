const addQueryArgs = ( url = '', args = {} ) => {
	const [ base, existingQuery = '' ] = String( url ).split( '?' );
	const params = new URLSearchParams( existingQuery );
	for ( const [ key, value ] of Object.entries( args || {} ) ) {
		if ( value !== undefined ) {
			params.set( key, String( value ) );
		}
	}
	const query = params.toString();
	return query ? `${ base }?${ query }` : base;
};

const getQueryArg = ( url = '', arg ) => {
	const query = String( url ).split( '?' )[ 1 ] || '';
	const value = new URLSearchParams( query ).get( arg );
	return value === null ? undefined : value;
};

const removeQueryArgs = ( url = '', ...args ) => {
	const [ base, existingQuery = '' ] = String( url ).split( '?' );
	const params = new URLSearchParams( existingQuery );
	for ( const arg of args ) {
		params.delete( arg );
	}
	const query = params.toString();
	return query ? `${ base }?${ query }` : base;
};

const isURL = ( url ) => /^https?:\/\//i.test( String( url || '' ) );

const cleanForSlug = ( text ) =>
	String( text || '' )
		.toLowerCase()
		.trim()
		.replace( /[^a-z0-9]+/g, '-' )
		.replace( /^-+|-+$/g, '' );

module.exports = {
	addQueryArgs,
	getQueryArg,
	removeQueryArgs,
	isURL,
	cleanForSlug,
};
