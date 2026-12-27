/**
 * Form embed catalogue revalidation integration contract.
 *
 * @package
 */

const React = require( 'react' );
const { act } = require( 'react' );
const { createRoot } = require( 'react-dom/client' );

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const mockApiFetch = jest.fn();
const mockRegisteredBlocks = {};
const mockDisabledContext = React.createContext( false );

jest.mock( '@wordpress/api-fetch', () => mockApiFetch, { virtual: true } );
jest.mock(
	'@wordpress/blocks',
	() => ( {
		registerBlockType: ( name, settings ) => {
			mockRegisteredBlocks[ name ] = settings;
		},
	} ),
	{ virtual: true }
);
jest.mock(
	'@wordpress/block-editor',
	() => {
		const react = require( 'react' );
		return {
			BlockControls: ( { children } ) =>
				react.createElement( react.Fragment, null, children ),
			InspectorControls: ( { children } ) =>
				react.createElement( react.Fragment, null, children ),
			useBlockProps: ( props = {} ) => props,
		};
	},
	{ virtual: true }
);
jest.mock(
	'@wordpress/components',
	() => {
		const react = require( 'react' );
		const Disabled = ( { children } ) =>
			react.createElement( 'div', null, children );
		Disabled.Context = mockDisabledContext;
		const Wrapper = ( { children } ) =>
			react.createElement( 'div', null, children );

		return {
			Button: ( { children, onClick, disabled } ) =>
				react.createElement(
					'button',
					{ type: 'button', onClick, disabled },
					children
				),
			Disabled,
			Notice: ( { children } ) =>
				react.createElement( 'div', { role: 'alert' }, children ),
			PanelBody: Wrapper,
			Placeholder: Wrapper,
			SelectControl: ( { label, value, options, onChange, onFocus } ) =>
				react.createElement(
					'label',
					null,
					label,
					react.createElement(
						'select',
						{
							'aria-label': label,
							value,
							onChange: ( event ) =>
								onChange( event.target.value ),
							onFocus,
						},
						options.map( ( option ) =>
							react.createElement(
								'option',
								{ key: option.value, value: option.value },
								option.label
							)
						)
					)
				),
			Spinner: () =>
				react.createElement( 'div', { 'data-spinner': 'true' } ),
			ToolbarButton: Wrapper,
			ToolbarGroup: Wrapper,
		};
	},
	{ virtual: true }
);
jest.mock(
	'@wordpress/data',
	() => ( {
		useSelect: ( callback ) =>
			callback( () => ( { getCurrentPostId: () => 77 } ) ),
	} ),
	{ virtual: true }
);
jest.mock( '@wordpress/i18n', () => ( { __: ( value ) => value } ), {
	virtual: true,
} );
jest.mock( '@wordpress/plugins', () => ( { registerPlugin: jest.fn() } ), {
	virtual: true,
} );
jest.mock(
	'@wordpress/server-side-render',
	() => {
		const react = require( 'react' );
		return () => react.createElement( 'div', null );
	},
	{ virtual: true }
);
jest.mock(
	'@wordpress/url',
	() => ( {
		addQueryArgs: ( path, args ) =>
			`${ path }?${ new URLSearchParams( args ).toString() }`,
	} ),
	{ virtual: true }
);
jest.mock( '../../src/js/editor/compat/experimental-components', () => {
	const react = require( 'react' );
	return {
		VStack: ( { children } ) =>
			react.createElement( 'div', null, children ),
	};
} );
jest.mock( '../../src/js/editor/icons', () => ( { iconForm: 'form' } ) );
jest.mock( '../../src/js/editor/settings/EmbedOverrides', () => ( {
	EmbedOverrides: () => null,
} ) );

require( '../../src/js/editor/blocks/form-embed' );

const deferred = () => {
	let resolve;
	let reject;
	const promise = new Promise( ( onResolve, onReject ) => {
		resolve = onResolve;
		reject = onReject;
	} );
	return { promise, resolve, reject };
};

const optionLabels = ( container ) =>
	Array.from(
		container.querySelector( 'select' ).querySelectorAll( 'option' )
	).map( ( option ) => option.textContent );

describe( 'form embed catalogue resource integration', () => {
	let container;
	let root;

	beforeEach( () => {
		mockApiFetch.mockReset();
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
	} );

	it( 'revalidates on picker focus, preserves stale choices, and retries errors', async () => {
		const initial = deferred();
		const refresh = deferred();
		const failure = deferred();
		const retry = deferred();
		mockApiFetch
			.mockReturnValueOnce( initial.promise )
			.mockReturnValueOnce( refresh.promise )
			.mockReturnValueOnce( failure.promise )
			.mockReturnValueOnce( retry.promise );
		const Edit = mockRegisteredBlocks[ 'pwforms/form' ].edit;

		await act( async () => {
			root.render(
				React.createElement( Edit, {
					attributes: { formId: 0 },
					setAttributes: jest.fn(),
				} )
			);
		} );
		initial.resolve( [ { id: 1, title: 'Form A' } ] );
		await act( async () => initial.promise );

		let picker = container.querySelector( 'select' );
		expect( optionLabels( container ) ).toEqual( [
			'Select a form',
			'Form A',
		] );
		act( () => picker.focus() );
		expect( mockApiFetch ).toHaveBeenCalledTimes( 2 );
		expect( optionLabels( container ) ).toContain( 'Form A' );
		expect(
			container.querySelector( '[data-spinner="true"]' )
		).not.toBeNull();

		refresh.resolve( [
			{ id: 1, title: 'Form A' },
			{ id: 2, title: 'Form B' },
		] );
		await act( async () => refresh.promise );
		expect( optionLabels( container ) ).toContain( 'Form B' );

		picker = container.querySelector( 'select' );
		act( () => {
			picker.blur();
			picker.focus();
			container
				.querySelectorAll( 'button' )[ 0 ]
				.dispatchEvent(
					new window.MouseEvent( 'click', { bubbles: true } )
				);
		} );
		expect( mockApiFetch ).toHaveBeenCalledTimes( 3 );
		failure.reject( new Error( 'offline' ) );
		await act( async () => failure.promise.catch( () => {} ) );
		expect( optionLabels( container ) ).toContain( 'Form B' );
		expect( container.querySelector( '[role="alert"]' ) ).not.toBeNull();

		const retryButton = Array.from(
			container.querySelectorAll( 'button' )
		).find( ( button ) => button.textContent === 'Retry' );
		act( () => retryButton.click() );
		expect( mockApiFetch ).toHaveBeenCalledTimes( 4 );
		retry.resolve( [ { id: 3, title: 'Form C' } ] );
		await act( async () => retry.promise );
		expect( optionLabels( container ) ).toEqual( [
			'Select a form',
			'Form C',
		] );
	} );
} );
