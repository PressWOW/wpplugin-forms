const React = require( 'react' );

const Slot = ( marker ) => ( { children, className } ) =>
	React.createElement(
		'div',
		{ 'data-marker': marker, className },
		children
	);

module.exports = {
	PluginPostStatusInfo: Slot( 'PluginPostStatusInfo' ),
	PluginDocumentSettingPanel: Slot( 'PluginDocumentSettingPanel' ),
	store: 'core/edit-post',
};
