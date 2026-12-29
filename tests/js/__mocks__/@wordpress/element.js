const React = require( 'react' );

const RawHTML = ( { children, ...props } ) =>
	React.createElement( 'div', {
		className: props.className,
		dangerouslySetInnerHTML: { __html: String( children || '' ) },
	} );

module.exports = {
	...React,
	RawHTML,
};
