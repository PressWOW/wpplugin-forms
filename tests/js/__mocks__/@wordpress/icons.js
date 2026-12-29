const React = require( 'react' );

const makeIcon = ( name ) =>
	React.createElement(
		'svg',
		{ 'data-wp-icon': name, 'aria-hidden': 'true' },
		React.createElement( 'path', { d: 'M0 0' } )
	);

module.exports = {
	chevronDown: makeIcon( 'chevron-down' ),
	chevronUp: makeIcon( 'chevron-up' ),
	chevronLeft: makeIcon( 'chevron-left' ),
	chevronRight: makeIcon( 'chevron-right' ),
	trash: makeIcon( 'trash' ),
	plus: makeIcon( 'plus' ),
	close: makeIcon( 'close' ),
	moreVertical: makeIcon( 'more-vertical' ),
	settings: makeIcon( 'settings' ),
	cog: makeIcon( 'cog' ),
	check: makeIcon( 'check' ),
	warning: makeIcon( 'warning' ),
	info: makeIcon( 'info' ),
	arrowLeft: makeIcon( 'arrow-left' ),
	arrowRight: makeIcon( 'arrow-right' ),
	dragHandle: makeIcon( 'drag-handle' ),
};
