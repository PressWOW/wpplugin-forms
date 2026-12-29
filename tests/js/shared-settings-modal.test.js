/**
 * Shared form-settings modal component contracts.
 *
 * @package
 */

const React = require( 'react' );
const { mount, click } = require( './helpers/render-react' );

const stubBtn = ( r, marker, value, next, onChange ) =>
	r.createElement( 'button', {
		type: 'button',
		'data-marker': marker,
		'data-value': value,
		onClick: () => onChange( next ),
	} );

jest.mock( '../../src/js/editor/settings/SettingsNavigation', () => {
	const r = require( 'react' );
	return {
		SettingsNavigation: ( { sections } ) =>
			r.createElement(
				'div',
				{
					'data-marker': 'SettingsNavigation',
					'data-sections': sections
						.map( ( s ) => s.name )
						.join( ',' ),
				},
				sections.map( ( s ) =>
					r.createElement( 'section', { key: s.name }, s.content )
				)
			),
	};
} );

jest.mock( '../../src/js/editor/settings/settings-controls', () => {
	const r = require( 'react' );
	return {
		LabelPositionControl: ( p ) =>
			stubBtn( r, 'LabelPositionControl', p.value, 'inside', p.onChange ),
		RedirectUrlField: ( p ) =>
			stubBtn(
				r,
				'RedirectUrlField',
				p.value,
				'https://new.example/',
				p.onChange
			),
	};
} );

jest.mock( '../../src/js/editor/settings/ActionsSection', () => {
	const r = require( 'react' );
	return {
		ActionsSection: ( p ) =>
			stubBtn(
				r,
				'ActionsSection',
				String( p.value.length ),
				[ { type: 'webhook' } ],
				p.onChange
			),
	};
} );

const {
	FormSettingsModal,
	SettingsModalBody,
	SETTINGS_SECTION_NAMES,
	createFormSettingsSections,
} = require( '../../src/js/editor/settings/SettingsModal' );

const makeSettings = ( changes = {} ) => ( {
	labelPosition: { value: 'top', onChange: jest.fn() },
	actions: {
		value: [ { type: 'email' } ],
		onChange: jest.fn(),
		fields: [ { key: 'email', label: 'Email', inputType: 'email' } ],
		loading: false,
		error: false,
	},
	redirectUrl: { value: 'https://thanks.example/', onChange: jest.fn() },
	...changes,
} );

const makeOverrides = ( enabled = false ) =>
	Object.fromEntries(
		[ 'labelPosition', 'actions', 'redirectUrl' ].map( ( k ) => [
			k,
			{ enabled, onToggle: jest.fn(), busy: false },
		] )
	);

const q = ( c, sel ) => c.querySelector( sel );
const qa = ( c, sel ) => Array.from( c.querySelectorAll( sel ) );
const renderModal = ( props = {} ) =>
	mount(
		React.createElement( FormSettingsModal, {
			settings: makeSettings(),
			onClose: jest.fn(),
			...props,
		} )
	);

describe( 'shared FormSettingsModal', () => {
	it( 'exports the canonical General, Actions, Confirmation section order', () => {
		expect( SETTINGS_SECTION_NAMES ).toEqual( [
			'general',
			'actions',
			'confirmation',
		] );
		expect(
			createFormSettingsSections( { settings: makeSettings() } ).map(
				( s ) => s.name
			)
		).toEqual( SETTINGS_SECTION_NAMES );
	} );

	it( 'owns one dialog shell, navigation body, close handler, and control callbacks', () => {
		const onClose = jest.fn();
		const settings = makeSettings();
		const { container } = renderModal( { settings, onClose } );

		const modal = q( container, '[data-marker="Modal"]' );
		expect( modal.getAttribute( 'role' ) ).toBe( 'dialog' );
		expect( modal.getAttribute( 'aria-label' ) ).toBe( 'Form settings' );
		expect( modal.className.split( ' ' ) ).toEqual(
			expect.arrayContaining( [
				'preferences-modal',
				'pwforms-preferences-modal',
				'pwforms-settings-modal',
			] )
		);
		expect(
			q( container, '[data-marker="SettingsNavigation"]' ).dataset
				.sections
		).toBe( 'general,actions,confirmation' );
		expect( qa( container, '[data-marker="ToggleControl"]' ) ).toHaveLength(
			0
		);

		click( q( container, '[data-marker="LabelPositionControl"]' ) );
		click( q( container, '[data-marker="ActionsSection"]' ) );
		click( q( container, '[data-marker="RedirectUrlField"]' ) );
		click( q( container, '[data-modal-close="true"]' ) );

		expect( settings.labelPosition.onChange ).toHaveBeenCalledWith(
			'inside'
		);
		expect( settings.actions.onChange ).toHaveBeenCalledWith( [
			{ type: 'webhook' },
		] );
		expect( settings.redirectUrl.onChange ).toHaveBeenCalledWith(
			'https://new.example/'
		);
		expect( onClose ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'adds embed chrome, makes inherited controls inert while overrides are off, and forwards toggles', () => {
		const overrides = makeOverrides( false );
		const { container, rerender } = renderModal( { overrides } );

		expect(
			q( container, '[data-marker="Modal"]' ).classList.contains(
				'pwforms-embed-overrides-modal'
			)
		).toBe( true );
		const toggles = qa( container, '[data-marker="ToggleControl"]' );
		expect( toggles.map( ( t ) => t.dataset.checked ) ).toEqual( [
			'0',
			'0',
			'0',
		] );
		expect(
			qa( container, '.pwforms-embed-overrides__inherited[inert]' )
		).toHaveLength( 3 );

		click( q( toggles[ 0 ], 'input[type="checkbox"]' ) );
		expect( overrides.labelPosition.onToggle ).toHaveBeenCalledWith( true );

		rerender(
			React.createElement( FormSettingsModal, {
				settings: makeSettings(),
				overrides: makeOverrides( true ),
				onClose: jest.fn(),
			} )
		);
		expect(
			qa( container, '.pwforms-embed-overrides__inherited[inert]' )
		).toHaveLength( 0 );
	} );

	it.each( [
		[
			'loading',
			{ isLoading: true },
			'[data-marker="Spinner"]',
			undefined,
		],
		[ 'error', { isError: true }, '[data-marker="Notice"]', 'error' ],
	] )(
		'replaces navigation body during modal %s state',
		( _name, extra, sel, status ) => {
			const { container } = renderModal( extra );
			const marker = q( container, sel );
			expect( marker ).not.toBeNull();
			expect( marker.dataset.status ).toBe( status );
			expect(
				q( container, '[data-marker="SettingsNavigation"]' )
			).toBeNull();
		}
	);

	it( 'invokes onRetry from the error notice and surfaces Actions diagnostics/loading/warning', () => {
		const onRetry = jest.fn();
		const errView = renderModal( { isError: true, onRetry } );
		click( q( errView.container, '[data-marker="Notice"] button' ) );
		expect( onRetry ).toHaveBeenCalledTimes( 1 );

		const settings = makeSettings( {
			actions: {
				...makeSettings().actions,
				loading: true,
				error: true,
				diagnostics: [
					{
						controlKey: 'to',
						code: 'action_field_reference_missing',
					},
				],
			},
		} );
		const { container } = mount(
			React.createElement( SettingsModalBody, {
				sections: createFormSettingsSections( { settings } ),
			} )
		);
		expect( q( container, '[data-marker="Spinner"]' ) ).not.toBeNull();
		expect(
			qa( container, '[data-marker="Notice"]' ).map(
				( n ) => n.dataset.status
			)
		).toEqual( [ 'error', 'warning' ] );
	} );
} );
