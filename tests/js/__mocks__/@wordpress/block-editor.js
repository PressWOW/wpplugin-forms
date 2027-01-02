const React = require( 'react' );

const BlockControls = ( { children, className } ) =>
	React.createElement(
		'div',
		{ 'data-marker': 'BlockControls', className },
		children
	);

const InspectorControls = ( { children, group, className } ) =>
	React.createElement(
		'div',
		{
			'data-marker': 'InspectorControls',
			'data-group': group,
			className,
		},
		children
	);

const InnerBlocks = Object.assign(
	( props ) => {
		InnerBlocks.__lastProps = props;
		return React.createElement( 'div', {
			'data-marker': 'InnerBlocks',
			className: props.className,
		} );
	},
	{
		__lastProps: null,
		Content: () => null,
		ButtonBlockAppender: () => null,
	}
);

const RichText = Object.assign(
	( props ) =>
		React.createElement(
			'div',
			{
				'data-marker': 'RichText',
				className: props.className,
				'data-value': props.value,
				'data-placeholder': props.placeholder,
				id: props.id,
				'aria-describedby': props[ 'aria-describedby' ],
				'aria-invalid': props[ 'aria-invalid' ],
			},
			props.children
		),
	{
		Content: ( { value, tagName = 'div', className } ) =>
			React.createElement( tagName, { className }, value ),
	}
);

const URLInput = ( props ) =>
	React.createElement( 'input', {
		type: 'url',
		'data-marker': 'URLInput',
		id: props.id,
		className: props.className,
		value: props.value ?? '',
		placeholder: props.placeholder,
		'aria-label': props.label,
		'aria-describedby': props[ 'aria-describedby' ],
		'aria-invalid': props[ 'aria-invalid' ],
		onChange: ( event ) => props.onChange?.( event.target.value ),
	} );

const PlainText = ( props ) =>
	React.createElement( 'textarea', {
		'data-marker': 'PlainText',
		id: props.id,
		className: props.className,
		value: props.value ?? '',
		placeholder: props.placeholder,
		'aria-label': props.label,
		onChange: ( event ) => props.onChange?.( event.target.value ),
	} );

const Warning = ( { children, className } ) =>
	React.createElement(
		'div',
		{ 'data-marker': 'Warning', role: 'alert', className },
		children
	);

const BlockIcon = ( { icon, className } ) =>
	React.createElement(
		'span',
		{ 'data-marker': 'BlockIcon', className },
		typeof icon === 'string' || React.isValidElement( icon ) ? icon : null
	);

const useBlockProps = Object.assign(
	( props = {} ) => ( { ...props } ),
	{
		save: ( props = {} ) => ( { ...props } ),
	}
);

const useInnerBlocksProps = Object.assign(
	( props = {}, options = {} ) => {
		useInnerBlocksProps.__lastProps = props;
		useInnerBlocksProps.__lastOptions = options;
		return { ...props, 'data-inner-blocks': 'true' };
	},
	{
		__lastProps: null,
		__lastOptions: null,
		save: ( props = {} ) => ( { ...props } ),
	}
);

const __experimentalUseColorProps = ( {
	textColor,
	backgroundColor,
	gradient,
	style: { color = {} } = {},
} = {} ) => {
	const classes = [];
	const style = {};
	const apply = ( preset, custom, base, suffix, prop ) => {
		if ( preset ) {
			classes.push( base, `has-${ preset }-${ suffix }` );
		} else if ( custom ) {
			classes.push( base );
			style[ prop ] = custom;
		}
	};
	apply( textColor, color.text, 'has-text-color', 'color', 'color' );
	apply(
		backgroundColor,
		color.background,
		'has-background',
		'background-color',
		'backgroundColor'
	);
	apply(
		gradient,
		color.gradient,
		'has-background',
		'gradient-background',
		'background'
	);
	return { className: classes.join( ' ' ) || undefined, style };
};

const __experimentalUseBorderProps = ( {
	borderColor,
	style: { border = {} } = {},
} = {} ) => ( {
	className: borderColor
		? `has-border-color has-${ borderColor }-border-color`
		: undefined,
	style: {
		...( ! borderColor && border.color
			? { borderColor: border.color }
			: {} ),
		...( border.width !== undefined ? { borderWidth: border.width } : {} ),
		...( border.style !== undefined ? { borderStyle: border.style } : {} ),
		...( border.radius !== undefined
			? { borderRadius: border.radius }
			: {} ),
	},
} );

const __experimentalGetSpacingClassesAndStyles = ( {
	style: { spacing: { padding } = {} } = {},
} = {} ) => ( {
	style:
		typeof padding === 'string'
			? { padding }
			: Object.fromEntries(
					[ 'top', 'right', 'bottom', 'left' ]
						.filter( ( s ) => padding?.[ s ] )
						.map( ( s ) => [
							`padding${ s[ 0 ].toUpperCase() }${ s.slice( 1 ) }`,
							padding[ s ],
						] )
			  ),
} );

module.exports = {
	BlockControls,
	InspectorControls,
	InnerBlocks,
	RichText,
	URLInput,
	PlainText,
	Warning,
	BlockIcon,
	useBlockProps,
	useInnerBlocksProps,
	__experimentalUseBorderProps,
	__experimentalUseColorProps,
	__experimentalGetSpacingClassesAndStyles,
	store: 'core/block-editor',
};
