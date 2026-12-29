const React = require( 'react' );

const ServerSideRender = ( { block, attributes = {}, className } ) =>
	React.createElement( 'div', {
		'data-marker': 'ServerSideRender',
		'data-pwforms-ssr': block,
		'data-attributes': JSON.stringify( attributes ),
		className,
	} );

module.exports = ServerSideRender;
