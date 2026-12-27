const React = require( 'react' );
const { act } = React;
const { createRoot } = require( 'react-dom/client' );

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

jest.mock( '@wordpress/i18n', () => ( { __: ( value ) => value } ), {
	virtual: true,
} );
jest.mock( '@wordpress/plugins', () => ( { registerPlugin: jest.fn() } ), {
	virtual: true,
} );
jest.mock(
	'@wordpress/data',
	() => ( {
		useSelect: ( callback ) =>
			callback( ( store ) => {
				if ( 'core/block-editor' === store ) {
					return {
						getBlocks: () => globalThis.__structureBlocks || [],
					};
				}
				if ( 'core/editor' === store ) {
					return {
						getCurrentPostType: () =>
							globalThis.__structurePostType || 'pwforms_form',
					};
				}
				return {};
			} ),
		useDispatch: ( store ) => globalThis.__structureDispatch[ store ] || {},
	} ),
	{ virtual: true }
);

import { collectFormStructureDiagnostics } from '../../src/js/editor/structure/form-structure-diagnostics';
import {
	FORM_STRUCTURE_NOTICE,
	FORM_STRUCTURE_SAVE_LOCK,
	FormStructureSavingLock,
	focusFormStructureDiagnostic,
} from '../../src/js/editor/structure/form-structure-persistence';

const block = ( name, clientId, innerBlocks = [] ) => ( {
	name,
	clientId,
	innerBlocks,
} );

describe( 'form structure diagnostics', () => {
	test( 'reports nested pages in document order', () => {
		const diagnostics = collectFormStructureDiagnostics( [
			block( 'pwforms/page', 'page-1', [
				block( 'core/group', 'group-1', [
					block( 'pwforms/page', 'nested-page' ),
				] ),
			] ),
			block( 'pwforms/page', 'page-2' ),
		] );

		expect( diagnostics ).toEqual( [
			expect.objectContaining( {
				clientId: 'nested-page',
				code: 'nested_page',
			} ),
		] );
	} );

	test( 'reports Forms controls outside pages only when explicit pages exist', () => {
		const paged = collectFormStructureDiagnostics( [
			block( 'core/group', 'group-1', [
				block( 'pwforms/textfield', 'orphan-field' ),
			] ),
			block( 'pwforms/page', 'page-1' ),
		] );
		const legacy = collectFormStructureDiagnostics( [
			block( 'pwforms/textfield', 'legacy-field' ),
			block( 'pwforms/buttons', 'legacy-buttons' ),
		] );

		expect( paged ).toEqual( [
			expect.objectContaining( {
				clientId: 'orphan-field',
				code: 'control_outside_page',
			} ),
		] );
		expect( legacy ).toEqual( [] );
	} );

	test( 'reports a legacy submit button stranded outside a root page', () => {
		expect(
			collectFormStructureDiagnostics( [
				block( 'pwforms/submit-button', 'legacy-submit' ),
				block( 'pwforms/page', 'page-1' ),
			] )
		).toEqual( [
			expect.objectContaining( {
				clientId: 'legacy-submit',
				code: 'control_outside_page',
			} ),
		] );
	} );

	test( 'selects and focuses the invalid block', () => {
		const selectBlock = jest.fn();
		const openListView = jest.fn();
		const focus = jest.fn();
		const setAttribute = jest.fn();
		const schedule = ( callback ) => callback();

		focusFormStructureDiagnostic(
			{ clientId: 'nested-page' },
			{ selectBlock, openListView },
			{
				querySelector: () => ( {
					focus,
					hasAttribute: () => false,
					setAttribute,
				} ),
			},
			schedule
		);

		expect( selectBlock ).toHaveBeenCalledWith( 'nested-page' );
		expect( openListView ).toHaveBeenCalledTimes( 1 );
		expect( setAttribute ).toHaveBeenCalledWith( 'tabindex', '-1' );
		expect( focus ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'resolves the target block inside the editor-canvas iframe', () => {
		const selectBlock = jest.fn();
		const openListView = jest.fn();
		const focus = jest.fn();
		const setAttribute = jest.fn();
		const iframeQuerySelector = jest.fn( () => ( {
			focus,
			hasAttribute: () => true,
			setAttribute,
		} ) );
		const iframeFocus = jest.fn();
		const documentReference = {
			querySelector: jest.fn( ( selector ) =>
				'iframe[name="editor-canvas"]' === selector
					? {
							contentDocument: {
								defaultView: { focus: iframeFocus },
								querySelector: iframeQuerySelector,
							},
					  }
					: null
			),
		};

		focusFormStructureDiagnostic(
			{ clientId: 'nested-iframe-page' },
			{ selectBlock, openListView },
			documentReference,
			( callback ) => callback()
		);

		expect( selectBlock ).toHaveBeenCalledWith( 'nested-iframe-page' );
		expect( openListView ).toHaveBeenCalledTimes( 1 );
		expect( iframeQuerySelector ).toHaveBeenCalledWith(
			'[data-block="nested-iframe-page"]'
		);
		expect( setAttribute ).not.toHaveBeenCalled();
		expect( iframeFocus ).toHaveBeenCalledTimes( 1 );
		expect( focus ).toHaveBeenCalledTimes( 1 );
	} );
} );

describe( 'form structure saving lock', () => {
	let container;
	let root;

	beforeEach( () => {
		globalThis.__structurePostType = 'pwforms_form';
		globalThis.__structureBlocks = [
			block( 'pwforms/page', 'page-1', [
				block( 'pwforms/page', 'nested-page' ),
			] ),
		];
		globalThis.__structureDispatch = {
			'core/editor': {
				lockPostSaving: jest.fn(),
				unlockPostSaving: jest.fn(),
				lockPostAutosaving: jest.fn(),
				unlockPostAutosaving: jest.fn(),
				setIsListViewOpened: jest.fn(),
			},
			'core/notices': {
				createErrorNotice: jest.fn(),
				removeNotice: jest.fn(),
			},
			'core/block-editor': { selectBlock: jest.fn() },
		};
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
	} );

	test( 'locks saving with an actionable notice and unlocks after recovery', () => {
		act( () =>
			root.render( React.createElement( FormStructureSavingLock ) )
		);

		expect(
			globalThis.__structureDispatch[ 'core/editor' ].lockPostSaving
		).toHaveBeenCalledWith( FORM_STRUCTURE_SAVE_LOCK );
		expect(
			globalThis.__structureDispatch[ 'core/editor' ].lockPostAutosaving
		).toHaveBeenCalledWith( FORM_STRUCTURE_SAVE_LOCK );
		const [ message, settings ] =
			globalThis.__structureDispatch[ 'core/notices' ].createErrorNotice
				.mock.calls[ 0 ];
		expect( message ).toContain( 'top-level' );
		expect( settings ).toMatchObject( {
			id: FORM_STRUCTURE_NOTICE,
			isDismissible: false,
		} );
		expect( settings.actions[ 0 ].label ).toBe( 'Fix form structure' );

		act( () => settings.actions[ 0 ].onClick() );
		expect(
			globalThis.__structureDispatch[ 'core/block-editor' ].selectBlock
		).toHaveBeenCalledWith( 'nested-page' );
		expect(
			globalThis.__structureDispatch[ 'core/editor' ].setIsListViewOpened
		).toHaveBeenCalledWith( true );

		globalThis.__structureBlocks = [ block( 'pwforms/page', 'page-1' ) ];
		act( () =>
			root.render( React.createElement( FormStructureSavingLock ) )
		);
		expect(
			globalThis.__structureDispatch[ 'core/editor' ].unlockPostSaving
		).toHaveBeenCalledWith( FORM_STRUCTURE_SAVE_LOCK );
		expect(
			globalThis.__structureDispatch[ 'core/editor' ].unlockPostAutosaving
		).toHaveBeenCalledWith( FORM_STRUCTURE_SAVE_LOCK );
		expect(
			globalThis.__structureDispatch[ 'core/notices' ].removeNotice
		).toHaveBeenCalledWith( FORM_STRUCTURE_NOTICE );
	} );

	test( 'does not lock a host Page editor', () => {
		globalThis.__structurePostType = 'page';
		act( () =>
			root.render( React.createElement( FormStructureSavingLock ) )
		);

		expect(
			globalThis.__structureDispatch[ 'core/editor' ].lockPostSaving
		).not.toHaveBeenCalled();
		expect(
			globalThis.__structureDispatch[ 'core/editor' ].unlockPostSaving
		).toHaveBeenCalledWith( FORM_STRUCTURE_SAVE_LOCK );
		expect(
			globalThis.__structureDispatch[ 'core/editor' ].unlockPostAutosaving
		).toHaveBeenCalledWith( FORM_STRUCTURE_SAVE_LOCK );
	} );
} );
