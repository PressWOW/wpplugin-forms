const React = require( 'react' );

let baseControlIdCounter = 0;

const Container =
	( marker, tag = 'div' ) =>
	( { children, className, id, role, ...rest } ) =>
		React.createElement(
			tag,
			{
				id,
				role,
				className,
				'data-marker': marker,
				'aria-label': rest[ 'aria-label' ] || rest.label,
			},
			children
		);

const BaseControl = ( { id, label, help, className, children } ) =>
	React.createElement(
		'div',
		{ 'data-marker': 'BaseControl', className, 'data-label': label },
		label
			? React.createElement( 'label', { htmlFor: id }, label )
			: null,
		children,
		help
			? React.createElement(
					'p',
					{ id: id ? `${ id }-help` : undefined },
					help
			  )
			: null
	);

const useBaseControlProps = ( props = {} ) => {
	const id = props.id || `pwforms-base-control-${ ++baseControlIdCounter }`;
	return {
		baseControlProps: {
			id,
			label: props.label,
			help: props.help,
			className: props.className,
		},
		controlProps: {
			id,
			'aria-describedby': props.help ? `${ id }-help` : undefined,
		},
	};
};

const Button = React.forwardRef( ( props, ref ) => {
	const tag = props.href ? 'a' : 'button';
	const domProps = {
		ref,
		id: props.id,
		role: props.role,
		tabIndex: props.tabIndex,
		className: props.className,
		onClick: props.onClick,
		onKeyDown: props.onKeyDown,
		onFocus: props.onFocus,
		onBlur: props.onBlur,
		'aria-label': props[ 'aria-label' ] || props.label,
		'aria-controls': props[ 'aria-controls' ],
		'aria-selected': props[ 'aria-selected' ],
		'aria-expanded': props[ 'aria-expanded' ],
		'aria-haspopup': props[ 'aria-haspopup' ],
		'aria-pressed': props[ 'aria-pressed' ],
		'aria-describedby': props[ 'aria-describedby' ],
		'data-marker': 'Button',
		'data-variant': props.variant,
		'data-next40': props.__next40pxDefaultSize ? '1' : undefined,
	};
	if ( tag === 'a' ) {
		domProps.href = props.href;
		domProps.target = props.target;
		domProps.rel = props.rel;
	} else {
		domProps.type = props.type || 'button';
		domProps.disabled = Boolean( props.disabled );
	}
	return React.createElement( tag, domProps, props.children || props.label );
} );

const TextControl = React.forwardRef( ( props, ref ) => {
	const helpId = props.help && props.id ? `${ props.id }-help` : undefined;
	return React.createElement(
		'div',
		{
			'data-marker': 'TextControl',
			'data-label': props.label,
			'data-value': props.value ?? '',
			'data-next40': props.__next40pxDefaultSize ? '1' : '0',
			'data-nomargin': props.__nextHasNoMarginBottom ? '1' : '0',
			className: props.className,
		},
		props.label
			? React.createElement( 'label', { htmlFor: props.id }, props.label )
			: null,
		React.createElement( 'input', {
			ref,
			id: props.id,
			type: props.type || 'text',
			value: props.value ?? '',
			placeholder: props.placeholder,
			min: props.min,
			max: props.max,
			step: props.step,
			disabled: Boolean( props.disabled ),
			readOnly: Boolean( props.readOnly ),
			'aria-label': props[ 'aria-label' ] || props.label,
			'aria-invalid': props[ 'aria-invalid' ],
			'aria-describedby': props[ 'aria-describedby' ] || helpId,
			onChange: ( event ) => props.onChange?.( event.target.value ),
			onSelect: props.onSelect,
			onFocus: props.onFocus,
			onBlur: props.onBlur,
			onKeyDown: props.onKeyDown,
		} ),
		props.help ? React.createElement( 'p', { id: helpId }, props.help ) : null
	);
} );

const TextareaControl = React.forwardRef( ( props, ref ) => {
	const helpId = props.help && props.id ? `${ props.id }-help` : undefined;
	return React.createElement(
		'div',
		{
			'data-marker': 'TextareaControl',
			'data-label': props.label,
			'data-value': props.value ?? '',
			'data-nomargin': props.__nextHasNoMarginBottom ? '1' : '0',
			className: props.className,
		},
		props.label
			? React.createElement( 'label', { htmlFor: props.id }, props.label )
			: null,
		React.createElement( 'textarea', {
			ref,
			id: props.id,
			value: props.value ?? '',
			placeholder: props.placeholder,
			rows: props.rows,
			disabled: Boolean( props.disabled ),
			'aria-label': props[ 'aria-label' ] || props.label,
			'aria-invalid': props[ 'aria-invalid' ],
			'aria-describedby': props[ 'aria-describedby' ] || helpId,
			onChange: ( event ) => props.onChange?.( event.target.value ),
			onSelect: props.onSelect,
			onFocus: props.onFocus,
			onBlur: props.onBlur,
		} ),
		props.help ? React.createElement( 'p', { id: helpId }, props.help ) : null
	);
} );

const SelectControl = ( props ) => {
	const options = Array.isArray( props.options ) ? props.options : [];
	return React.createElement(
		'div',
		{
			'data-marker': 'SelectControl',
			'data-label': props.label,
			'data-value': props.value ?? '',
			'data-next40': props.__next40pxDefaultSize ? '1' : '0',
			'data-nomargin': props.__nextHasNoMarginBottom ? '1' : '0',
			'data-options': JSON.stringify( options.map( ( o ) => o.value ) ),
			'data-disabled-options': JSON.stringify(
				options.filter( ( o ) => o.disabled ).map( ( o ) => o.value )
			),
			className: props.className,
		},
		props.label
			? React.createElement( 'label', { htmlFor: props.id }, props.label )
			: null,
		React.createElement(
			'select',
			{
				id: props.id,
				value: props.value ?? '',
				disabled: Boolean( props.disabled ),
				'aria-label': props[ 'aria-label' ] || props.label,
				'aria-invalid': props[ 'aria-invalid' ],
				'aria-describedby': props[ 'aria-describedby' ],
				onChange: ( event ) => props.onChange?.( event.target.value ),
				onFocus: props.onFocus,
				onBlur: props.onBlur,
			},
			options.map( ( option, index ) =>
				React.createElement(
					'option',
					{
						key: `${ option.value }-${ index }`,
						value: option.value,
						disabled: Boolean( option.disabled ),
					},
					option.label
				)
			)
		),
		props.help ? React.createElement( 'p', null, props.help ) : null
	);
};

const CheckboxControl = ( props ) =>
	React.createElement(
		'label',
		{
			'data-marker': 'CheckboxControl',
			'data-label': props.label,
			'data-nomargin': props.__nextHasNoMarginBottom ? '1' : '0',
			className: props.className,
		},
		React.createElement( 'input', {
			id: props.id,
			type: 'checkbox',
			checked: Boolean( props.checked ),
			disabled: Boolean( props.disabled ),
			'aria-label': props[ 'aria-label' ] || props.label,
			onChange: ( event ) => props.onChange?.( event.target.checked ),
		} ),
		props.label,
		props.help ? React.createElement( 'p', null, props.help ) : null
	);

const ToggleControl = ( props ) =>
	React.createElement(
		'label',
		{
			'data-marker': 'ToggleControl',
			'data-label': props.label,
			'data-checked': props.checked ? '1' : '0',
			'data-nomargin': props.__nextHasNoMarginBottom ? '1' : '0',
			className: props.className,
		},
		React.createElement( 'input', {
			id: props.id,
			type: 'checkbox',
			role: 'switch',
			checked: Boolean( props.checked ),
			disabled: Boolean( props.disabled ),
			'aria-label': props[ 'aria-label' ] || props.label,
			onChange: ( event ) => props.onChange?.( event.target.checked ),
		} ),
		props.label,
		props.help ? React.createElement( 'p', null, props.help ) : null
	);

const RadioControl = ( props ) => {
	const options = Array.isArray( props.options ) ? props.options : [];
	return React.createElement(
		'div',
		{
			'data-marker': 'RadioControl',
			'data-label': props.label,
			'data-value': props.selected ?? '',
			role: 'radiogroup',
			'aria-label': props.label,
			className: props.className,
		},
		options.map( ( option ) =>
			React.createElement(
				'label',
				{ key: option.value },
				React.createElement( 'input', {
					type: 'radio',
					name: props.label || 'radio',
					value: option.value,
					checked: props.selected === option.value,
					onChange: () => props.onChange?.( option.value ),
				} ),
				option.label
			)
		),
		props.help ? React.createElement( 'p', null, props.help ) : null
	);
};

const ComboboxControl = ( props ) =>
	SelectControl( { ...props, options: props.options || [] } );

const RangeControl = ( props ) =>
	TextControl( { ...props, type: 'range' } );

const NumberControl = ( props ) =>
	TextControl( { ...props, type: 'number' } );

const Notice = ( { children, status, className, onRemove, isDismissible } ) =>
	React.createElement(
		'div',
		{
			'data-marker': 'Notice',
			'data-status': status,
			role: 'alert',
			className,
		},
		children,
		isDismissible !== false && typeof onRemove === 'function'
			? React.createElement(
					'button',
					{
						type: 'button',
						'aria-label': 'Dismiss',
						onClick: onRemove,
					},
					'Dismiss'
			  )
			: null
	);

const PanelBody = ( { title, initialOpen, children, className } ) =>
	React.createElement(
		'div',
		{
			'data-marker': 'PanelBody',
			'data-title': title,
			'data-initial-open':
				initialOpen === true
					? 'true'
					: initialOpen === false
					? 'false'
					: undefined,
			className,
		},
		title ? React.createElement( 'h3', null, title ) : null,
		children
	);

const PanelRow = Container( 'PanelRow' );
const Card = Container( 'Card' );
const CardHeader = Container( 'CardHeader' );
const CardBody = Container( 'CardBody' );
const CardFooter = Container( 'CardFooter' );
const Flex = Container( 'Flex' );
const FlexBlock = Container( 'FlexBlock' );
const FlexItem = Container( 'FlexItem' );
const Placeholder = ( { label, instructions, children, className } ) =>
	React.createElement(
		'div',
		{ 'data-marker': 'Placeholder', 'data-label': label, className },
		label ? React.createElement( 'div', null, label ) : null,
		instructions ? React.createElement( 'p', null, instructions ) : null,
		children
	);

const DisabledContext = React.createContext( false );
const Disabled = Object.assign(
	( { children, className } ) =>
		React.createElement(
			DisabledContext.Provider,
			{ value: true },
			React.createElement(
				'div',
				{ 'data-marker': 'Disabled', className },
				children
			)
		),
	{ Context: DisabledContext }
);

const Spinner = ( { className } ) =>
	React.createElement( 'div', {
		'data-marker': 'Spinner',
		'data-spinner': 'true',
		role: 'status',
		className,
	} );

const Icon = ( { icon, className } ) =>
	React.createElement(
		'span',
		{ 'data-marker': 'Icon', className },
		typeof icon === 'string' || React.isValidElement( icon ) ? icon : null
	);

const Tooltip = ( { text, children } ) =>
	React.createElement(
		'span',
		{ 'data-marker': 'Tooltip', 'data-tooltip': text },
		children
	);

const ExternalLink = ( { href, children, className } ) =>
	React.createElement(
		'a',
		{ href, className, target: '_blank', rel: 'noopener noreferrer' },
		children
	);

const Modal = ( { title, onRequestClose, children, className } ) =>
	React.createElement(
		'div',
		{
			'data-marker': 'Modal',
			role: 'dialog',
			'aria-label': title,
			className,
		},
		React.createElement(
			'button',
			{
				type: 'button',
				'data-modal-close': 'true',
				'aria-label': 'Close',
				onClick: onRequestClose,
			},
			'Close'
		),
		children
	);

const Dropdown = ( { renderToggle, renderContent, className } ) => {
	const [ isOpen, setOpen ] = React.useState( false );
	const onToggle = () => setOpen( ( current ) => ! current );
	const onClose = () => setOpen( false );
	return React.createElement(
		'div',
		{ 'data-marker': 'Dropdown', className },
		renderToggle?.( { isOpen, onToggle, onClose } ),
		isOpen ? renderContent?.( { isOpen, onToggle, onClose } ) : null
	);
};

const DropdownMenu = ( props ) => {
	const controls = Array.isArray( props.controls ) ? props.controls : [];
	if ( ! controls.length && typeof props.children !== 'function' ) {
		return null;
	}
	return React.createElement(
		'div',
		{
			'data-marker': 'DropdownMenu',
			className: props.className,
		},
		React.createElement(
			'button',
			{
				ref: props.toggleProps?.ref,
				type: 'button',
				disabled: Boolean( props.toggleProps?.disabled ),
				'aria-label': props.label,
				'data-icon':
					typeof props.icon === 'string' ? props.icon : undefined,
				'data-show-tooltip': props.toggleProps?.showTooltip ? '1' : '0',
			},
			props.label
		),
		controls.map( ( control, index ) =>
			React.createElement(
				'button',
				{
					key: `${ control.title || index }-${ index }`,
					type: 'button',
					disabled: Boolean( control.isDisabled ),
					'data-dropdown-action': control.title,
					onClick: control.onClick,
				},
				control.title
			)
		),
		typeof props.children === 'function'
			? props.children( { onClose: () => {} } )
			: null
	);
};

const ToolbarDropdownMenu = DropdownMenu;
const ToolbarGroup = Container( 'ToolbarGroup' );
const ToolbarButton = Button;

const MenuGroup = ( { label, children, className } ) =>
	React.createElement(
		'div',
		{ 'data-marker': 'MenuGroup', 'aria-label': label, className },
		children
	);

const MenuItem = ( { children, onClick, disabled, info, className } ) =>
	React.createElement(
		'button',
		{
			type: 'button',
			'data-marker': 'MenuItem',
			disabled: Boolean( disabled ),
			onClick,
			className,
		},
		children,
		info ? React.createElement( 'span', null, info ) : null
	);

const Popover = Container( 'Popover' );
const SlotFillProvider = ( { children } ) =>
	React.createElement( React.Fragment, null, children );

const NavigatorContext = React.createContext( {
	path: '/',
	setPath: () => {},
} );

const Navigator = ( { initialPath = '/', children, className } ) => {
	const [ path, setPath ] = React.useState( initialPath );
	return React.createElement(
		NavigatorContext.Provider,
		{ value: { path, setPath } },
		React.createElement(
			'div',
			{ 'data-marker': 'Navigator', className },
			children
		)
	);
};
Navigator.Screen = ( { path, children, className } ) => {
	const navigator = React.useContext( NavigatorContext );
	return navigator.path === path
		? React.createElement(
				'div',
				{
					'data-marker': 'NavigatorScreen',
					'data-path': path,
					className,
				},
				children
		  )
		: null;
};
Navigator.Button = ( { path, onClick, children, className } ) => {
	const navigator = React.useContext( NavigatorContext );
	return React.createElement(
		'button',
		{
			type: 'button',
			className,
			'data-path': path,
			onClick: ( event ) => {
				onClick?.( event );
				navigator.setPath( path );
			},
		},
		children
	);
};
Navigator.BackButton = React.forwardRef(
	( { onClick, children, label, className }, ref ) => {
		const navigator = React.useContext( NavigatorContext );
		return React.createElement(
			'button',
			{
				ref,
				type: 'button',
				className,
				'aria-label': label,
				onClick: ( event ) => {
					onClick?.( event );
					navigator.setPath( '/' );
				},
			},
			children || label
		);
	}
);

const TabsContext = React.createContext( {
	activeTab: '',
	setActiveTab: () => {},
} );

const Tabs = ( { defaultTabId = '', selectedTabId, onSelect, children } ) => {
	const [ internalTab, setInternalTab ] = React.useState( defaultTabId );
	const activeTab = selectedTabId !== undefined ? selectedTabId : internalTab;
	const setActiveTab = ( tabId ) => {
		setInternalTab( tabId );
		onSelect?.( tabId );
	};
	return React.createElement(
		TabsContext.Provider,
		{ value: { activeTab, setActiveTab } },
		React.createElement( 'div', { 'data-marker': 'Tabs' }, children )
	);
};
Tabs.TabList = ( { children, className } ) =>
	React.createElement(
		'div',
		{ role: 'tablist', className },
		children
	);
Tabs.Tab = ( { tabId, children, className } ) => {
	const ctx = React.useContext( TabsContext );
	return React.createElement(
		'button',
		{
			type: 'button',
			role: 'tab',
			'aria-selected': ctx.activeTab === tabId,
			className,
			onClick: () => ctx.setActiveTab( tabId ),
		},
		children
	);
};
Tabs.TabPanel = ( { tabId, children, className } ) => {
	const ctx = React.useContext( TabsContext );
	return ctx.activeTab === tabId
		? React.createElement( 'div', { role: 'tabpanel', className }, children )
		: null;
};

const TabPanel = ( { tabs = [], initialTabName, onSelect, children } ) => {
	const [ activeName, setActiveName ] = React.useState(
		initialTabName || tabs[ 0 ]?.name || ''
	);
	const activeTab = tabs.find( ( t ) => t.name === activeName ) || tabs[ 0 ];
	return React.createElement(
		'div',
		{ 'data-marker': 'TabPanel' },
		React.createElement(
			'div',
			{ role: 'tablist' },
			tabs.map( ( tab ) =>
				React.createElement(
					'button',
					{
						key: tab.name,
						type: 'button',
						role: 'tab',
						'aria-selected': tab.name === activeTab?.name,
						onClick: () => {
							setActiveName( tab.name );
							onSelect?.( tab.name );
						},
					},
					tab.title
				)
			)
		),
		activeTab ? children?.( activeTab ) : null
	);
};

const ToggleGroupContext = React.createContext( null );

const ToggleGroupControl = ( props ) =>
	React.createElement(
		ToggleGroupContext.Provider,
		{ value: { value: props.value, onChange: props.onChange } },
		React.createElement(
			'div',
			{
				id: props.id,
				role: 'radiogroup',
				'data-marker': 'ToggleGroupControl',
				'data-label': props.label,
				'data-value': props.value ?? '',
				'aria-label': props[ 'aria-label' ] || props.label,
				'aria-invalid': props[ 'aria-invalid' ],
				'aria-describedby': props[ 'aria-describedby' ],
				tabIndex: props.tabIndex,
				className: props.className,
			},
			props.children,
			props.help ? React.createElement( 'p', null, props.help ) : null
		)
	);

const ToggleGroupControlOption = ( props ) => {
	const ctx = React.useContext( ToggleGroupContext );
	const selected = ctx ? ctx.value === props.value : false;
	return React.createElement(
		'button',
		{
			type: 'button',
			role: 'radio',
			'aria-checked': selected,
			'aria-label': props[ 'aria-label' ] || props.label,
			'data-value': props.value,
			onClick: () => {
				props.onClick?.( props.value );
				ctx?.onChange?.( props.value );
			},
		},
		props.label
	);
};

const Grid = Container( 'Grid' );
const HStack = Container( 'HStack' );
const VStack = Container( 'VStack' );
const ItemGroup = Container( 'ItemGroup' );
const Item = ( { children, className, onClick } ) =>
	React.createElement(
		'div',
		{ 'data-marker': 'Item', className, onClick },
		children
	);
const Text = Container( 'Text', 'span' );
const Heading = Container( 'Heading', 'h2' );
const Truncate = Container( 'Truncate', 'span' );

module.exports = {
	BaseControl,
	useBaseControlProps,
	Button,
	Card,
	CardBody,
	CardFooter,
	CardHeader,
	CheckboxControl,
	ComboboxControl,
	Disabled,
	Dropdown,
	DropdownMenu,
	ExternalLink,
	Flex,
	FlexBlock,
	FlexItem,
	Grid,
	Heading,
	HStack,
	Icon,
	Item,
	ItemGroup,
	MenuGroup,
	MenuItem,
	Modal,
	Navigator,
	Notice,
	NumberControl,
	PanelBody,
	PanelRow,
	Placeholder,
	Popover,
	RadioControl,
	RangeControl,
	SelectControl,
	SlotFillProvider,
	Spinner,
	TabPanel,
	Tabs,
	Text,
	TextControl,
	TextareaControl,
	ToggleControl,
	ToggleGroupControl,
	ToggleGroupControlOption,
	ToolbarButton,
	ToolbarDropdownMenu,
	ToolbarGroup,
	Tooltip,
	Truncate,
	VStack,
	__experimentalGrid: Grid,
	__experimentalHeading: Heading,
	__experimentalHStack: HStack,
	__experimentalItem: Item,
	__experimentalItemGroup: ItemGroup,
	__experimentalNumberControl: NumberControl,
	__experimentalText: Text,
	__experimentalToggleGroupControl: ToggleGroupControl,
	__experimentalToggleGroupControlOption: ToggleGroupControlOption,
	__experimentalTruncate: Truncate,
	__experimentalVStack: VStack,
};
