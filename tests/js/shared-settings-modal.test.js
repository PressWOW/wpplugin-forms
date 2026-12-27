/**
 * Shared form-settings modal component contracts.
 *
 * @package
 */

/* eslint-disable import/no-extraneous-dependencies */

const React = require( 'react' );
const { act } = require( 'react' );
const { createRoot } = require( 'react-dom/client' );

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

jest.mock(
	'@wordpress/components',
	() => {
		const react = require( 'react' );
		return {
			Button: ( props ) =>
				react.createElement(
					'button',
					{
						type: 'button',
						onClick: props.onClick,
						onKeyDown: props.onKeyDown,
						disabled: props.disabled,
						className: props.className,
						role: props.role,
						'aria-selected': props[ 'aria-selected' ],
						'aria-controls': props[ 'aria-controls' ],
						tabIndex: props.tabIndex,
					},
					props.children || props.label
				),
			Modal: ( props ) =>
				react.createElement(
					'div',
					{
						'data-marker': 'Modal',
						'data-title': props.title,
						'data-size': props.size,
						className: props.className,
					},
					props.children
				),
			Notice: ( props ) =>
				react.createElement(
					'div',
					{ 'data-marker': 'Notice', 'data-status': props.status },
					props.children
				),
			Spinner: () =>
				react.createElement( 'div', { 'data-marker': 'Spinner' } ),
			ToggleControl: ( props ) =>
				react.createElement(
					'button',
					{
						type: 'button',
						'data-marker': 'ToggleControl',
						'data-label': props.label,
						'data-checked': props.checked ? '1' : '0',
						disabled: props.disabled,
						onClick: () => props.onChange( ! props.checked ),
					},
					props.label
				),
			SelectControl: ( props ) =>
				react.createElement( 'input', {
					'data-marker': 'SelectControl',
					value: props.value || '',
					readOnly: true,
				} ),
			TextControl: ( props ) =>
				react.createElement( 'input', {
					'data-marker': 'TextControl',
					value: props.value || '',
					readOnly: true,
				} ),
			TextareaControl: ( props ) =>
				react.createElement( 'textarea', {
					'data-marker': 'TextareaControl',
					value: props.value || '',
					readOnly: true,
				} ),
		};
	},
	{ virtual: true }
);

jest.mock(
	'@wordpress/i18n',
	() => ( {
		__: ( text ) => text,
		isRTL: () => false,
		sprintf: ( format, ...values ) =>
			values.reduce(
				( result, value, index ) =>
					result
						.replace( `%${ index + 1 }$s`, value )
						.replace( '%s', value ),
				format
			),
	} ),
	{ virtual: true }
);

jest.mock( '@wordpress/compose', () => ( { useViewportMatch: () => true } ), {
	virtual: true,
} );

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ), {
	virtual: true,
} );

jest.mock( '@wordpress/element', () => require( 'react' ), { virtual: true } );

jest.mock(
	'../../src/js/editor/settings/SettingsNavigation',
	() => {
		const react = require( 'react' );
		return {
			SettingsNavigation: ( { sections } ) =>
				react.createElement(
					'div',
					{
						'data-marker': 'SettingsNavigation',
						'data-sections': sections
							.map( ( section ) => section.name )
							.join( ',' ),
					},
					sections.map( ( section ) =>
						react.createElement(
							'section',
							{ key: section.name, 'data-section': section.name },
							section.content
						)
					)
				),
		};
	}
);

jest.mock(
	'../../src/js/editor/settings/settings-controls',
	() => {
		const react = require( 'react' );
		return {
			LabelPositionControl: ( props ) =>
				react.createElement( 'button', {
					type: 'button',
					'data-marker': 'LabelPositionControl',
					'data-value': props.value,
					onClick: () => props.onChange( 'inside' ),
				} ),
			RedirectUrlField: ( props ) =>
				react.createElement( 'button', {
					type: 'button',
					'data-marker': 'RedirectUrlField',
					'data-value': props.value,
					onClick: () => props.onChange( 'https://new.example/' ),
				} ),
		};
	}
);

jest.mock(
	'../../src/js/editor/settings/ActionsSection',
	() => {
		const react = require( 'react' );
		return {
			ActionsSection: ( props ) =>
				react.createElement( 'button', {
					type: 'button',
					'data-marker': 'ActionsSection',
					'data-count': props.value.length,
					'data-options': props.fields.length,
					onClick: () => props.onChange( [ { type: 'webhook' } ] ),
				} ),
		};
	}
);

jest.mock(
	'../../src/js/editor/compat/experimental-components',
	() => {
		const react = require( 'react' );
		return {
			HStack: ( props ) =>
				react.createElement( 'div', null, props.children ),
			ToggleGroupControl: ( props ) =>
				react.createElement( 'div', null, props.children ),
			ToggleGroupControlOption: ( props ) =>
				react.createElement( 'span', null, props.label ),
			VStack: ( props ) =>
				react.createElement(
					'div',
					{ 'data-marker': 'VStack', className: props.className },
					props.children
				),
		};
	}
);

const {
	FormSettingsModal,
	SettingsModalBody,
	SETTINGS_SECTION_NAMES,
	createFormSettingsSections,
} = require( '../../src/js/editor/settings/SettingsModal' );

const render = ( element ) => {
	const container = document.createElement( 'div' );
	document.body.appendChild( container );
	const root = createRoot( container );
	act( () => root.render( element ) );
	return {
		container,
		unmount: () =>
			act( () => {
				root.unmount();
				container.remove();
			} ),
	};
};

const settings = ( changes = {} ) => ( {
	labelPosition: {
		value: 'top',
		onChange: jest.fn(),
	},
	actions: {
		value: [ { type: 'email' } ],
		onChange: jest.fn(),
		fields: [ { key: 'email', label: 'Email', inputType: 'email' } ],
		loading: false,
		error: false,
	},
	redirectUrl: {
		value: 'https://thanks.example/',
		onChange: jest.fn(),
	},
	...changes,
} );

describe( 'shared FormSettingsModal', () => {
	it( 'exports the canonical General, Actions, Confirmation order', () => {
		expect( SETTINGS_SECTION_NAMES ).toEqual( [
			'general',
			'actions',
			'confirmation',
		] );
		expect(
			createFormSettingsSections( { settings: settings() } ).map(
				( section ) => section.name
			)
		).toEqual( SETTINGS_SECTION_NAMES );
	} );

	it( 'owns one canonical public Modal shell and navigation body', () => {
		const { container, unmount } = render(
			React.createElement( FormSettingsModal, {
				settings: settings(),
				onClose: jest.fn(),
			} )
		);
		const modal = container.querySelector( '[data-marker="Modal"]' );
		expect( modal.dataset.title ).toBe( 'Form settings' );
		expect( modal.dataset.size ).toBe( 'large' );
		expect( modal.className.split( ' ' ) ).toEqual(
			expect.arrayContaining( [
				'preferences-modal',
				'pwforms-preferences-modal',
				'pwforms-settings-modal',
			] )
		);
		expect(
			container.querySelector( '[data-marker="SettingsNavigation"]' )
				.dataset.sections
		).toBe( 'general,actions,confirmation' );
		expect(
			container.querySelectorAll( '[data-marker="ToggleControl"]' )
		).toHaveLength( 0 );
		unmount();
	} );

	it( 'adds embed chrome and renders inherited controls inert while overrides are off', () => {
		const overrides = {
			labelPosition: {
				enabled: false,
				onToggle: jest.fn(),
				busy: false,
			},
			actions: {
				enabled: false,
				onToggle: jest.fn(),
				busy: false,
			},
			redirectUrl: {
				enabled: false,
				onToggle: jest.fn(),
				busy: false,
			},
		};
		const { container, unmount } = render(
			React.createElement( FormSettingsModal, {
				settings: settings(),
				overrides,
				onClose: jest.fn(),
			} )
		);

		expect(
			container
				.querySelector( '[data-marker="Modal"]' )
				.classList.contains( 'pwforms-embed-overrides-modal' )
		).toBe( true );
		const toggles = Array.from(
			container.querySelectorAll( '[data-marker="ToggleControl"]' )
		);
		expect( toggles ).toHaveLength( 3 );
		expect( toggles.map( ( toggle ) => toggle.dataset.checked ) ).toEqual( [
			'0',
			'0',
			'0',
		] );
		expect(
			container.querySelectorAll(
				'.pwforms-embed-overrides__inherited[inert]'
			)
		).toHaveLength( 3 );
		unmount();
	} );

	it( 'owns modal loading, warning, and action-descriptor states', () => {
		const loading = render(
			React.createElement( FormSettingsModal, {
				settings: settings(),
				isLoading: true,
				onClose: jest.fn(),
			} )
		);
		expect(
			loading.container.querySelector( '[data-marker="Spinner"]' )
		).not.toBeNull();
		expect(
			loading.container.querySelector(
				'[data-marker="SettingsNavigation"]'
			)
		).toBeNull();
		loading.unmount();

		const error = render(
			React.createElement( FormSettingsModal, {
				settings: settings( {
					actions: {
						...settings().actions,
						error: true,
					},
				} ),
				isError: true,
				onClose: jest.fn(),
			} )
		);
		expect(
			error.container.querySelectorAll( '[data-marker="Notice"]' )
		).toHaveLength( 1 );
		expect(
			error.container.querySelector(
				'[data-marker="SettingsNavigation"]'
			)
		).toBeNull();
		error.unmount();
	} );

	it( 'keeps SettingsModalBody as the shared navigation seam', () => {
		const { container, unmount } = render(
			React.createElement( SettingsModalBody, {
				sections: createFormSettingsSections( {
					settings: settings(),
				} ),
			} )
		);
		expect(
			container.querySelector( '[data-marker="SettingsNavigation"]' )
		).not.toBeNull();
		unmount();
	} );
} );
