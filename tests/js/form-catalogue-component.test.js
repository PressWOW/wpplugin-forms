const React = require( 'react' );
const apiFetch = require( '@wordpress/api-fetch' );
const { registerBlockType } = require( '@wordpress/blocks' );
const data = require( '@wordpress/data' );
const { act, click, mount } = require( './helpers/render-react' );

jest.mock( '../../src/js/editor/settings/EmbedOverrides', () => ( {
	EmbedOverrides: () => null,
} ) );

require( '../../src/js/editor/blocks/form-embed' );
const Edit = registerBlockType.mock.calls.find(
	( [ name ] ) => name === 'pwforms/form'
)[ 1 ].edit;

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
	beforeEach( () => {
		apiFetch.mockReset();
		data.__setStores( {
			'core/editor': { getCurrentPostId: () => 77 },
		} );
	} );

	it( 'revalidates on picker focus, preserves stale choices, and retries errors', async () => {
		const initial = deferred();
		const refresh = deferred();
		const failure = deferred();
		const retry = deferred();
		apiFetch
			.mockReturnValueOnce( initial.promise )
			.mockReturnValueOnce( refresh.promise )
			.mockReturnValueOnce( failure.promise )
			.mockReturnValueOnce( retry.promise );

		const { container } = mount(
			React.createElement( Edit, {
				attributes: { formId: 0 },
				setAttributes: jest.fn(),
			} )
		);
		initial.resolve( [ { id: 1, title: 'Form A' } ] );
		await act( async () => initial.promise );

		let picker = container.querySelector( 'select' );
		expect( optionLabels( container ) ).toEqual( [
			'Select a form',
			'Form A',
		] );

		act( () => picker.focus() );
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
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
		} );
		click( container.querySelector( 'button' ) );
		expect( apiFetch ).toHaveBeenCalledTimes( 3 );

		failure.reject( new Error( 'offline' ) );
		await act( async () => failure.promise.catch( () => {} ) );
		expect( optionLabels( container ) ).toContain( 'Form B' );
		expect( container.querySelector( '[role="alert"]' ) ).not.toBeNull();

		click( container.querySelector( 'button' ) );
		expect( apiFetch ).toHaveBeenCalledTimes( 4 );
		retry.resolve( [ { id: 3, title: 'Form C' } ] );
		await act( async () => retry.promise );
		expect( optionLabels( container ) ).toEqual( [
			'Select a form',
			'Form C',
		] );
	} );
} );
