const React = require( 'react' );
const data = require( '@wordpress/data' );
const { act, mount } = require( './helpers/render-react' );

import { collectFormStructureDiagnostics } from '../../src/js/editor/structure/form-structure-diagnostics';
import {
	FORM_STRUCTURE_NOTICE,
	FORM_STRUCTURE_SAVE_LOCK,
	FormStructureSavingLock,
	focusFormStructureDiagnostic,
} from '../../src/js/editor/structure/form-structure-persistence';

const b = ( name, clientId, innerBlocks = [] ) => ( {
	name,
	clientId,
	innerBlocks,
} );

describe( 'form structure diagnostics', () => {
	test( 'reports nested pages and controls outside pages only when root pages exist', () => {
		expect(
			collectFormStructureDiagnostics( [
				b( 'pwforms/page', 'page-1', [
					b( 'core/group', 'group-1', [
						b( 'pwforms/page', 'nested-page' ),
					] ),
				] ),
				b( 'pwforms/page', 'page-2' ),
			] )
		).toEqual( [
			expect.objectContaining( {
				clientId: 'nested-page',
				code: 'nested_page',
			} ),
		] );

		expect(
			collectFormStructureDiagnostics( [
				b( 'core/group', 'group-1', [
					b( 'pwforms/textfield', 'orphan-field' ),
				] ),
				b( 'pwforms/page', 'page-1' ),
			] )
		).toEqual( [
			expect.objectContaining( {
				clientId: 'orphan-field',
				code: 'control_outside_page',
			} ),
		] );

		expect(
			collectFormStructureDiagnostics( [
				b( 'pwforms/textfield', 'legacy-field' ),
				b( 'pwforms/buttons', 'legacy-buttons' ),
			] )
		).toEqual( [] );
	} );

	test( 'focuses invalid blocks in outer document and inside editor-canvas iframe', () => {
		const selectBlock = jest.fn();
		const openListView = jest.fn();
		const focus = jest.fn();
		const setAttribute = jest.fn();
		const syncSchedule = ( cb ) => cb();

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
			syncSchedule
		);
		expect( selectBlock ).toHaveBeenCalledWith( 'nested-page' );
		expect( openListView ).toHaveBeenCalledTimes( 1 );
		expect( setAttribute ).toHaveBeenCalledWith( 'tabindex', '-1' );
		expect( focus ).toHaveBeenCalledTimes( 1 );

		const iframeFocus = jest.fn();
		const iframeSetAttr = jest.fn();
		const iframeQuery = jest.fn( () => ( {
			focus,
			hasAttribute: () => true,
			setAttribute: iframeSetAttr,
		} ) );
		focusFormStructureDiagnostic(
			{ clientId: 'nested-iframe-page' },
			{ selectBlock, openListView },
			{
				querySelector: ( s ) =>
					s === 'iframe[name="editor-canvas"]'
						? {
								contentDocument: {
									defaultView: { focus: iframeFocus },
									querySelector: iframeQuery,
								},
							}
						: null,
			},
			syncSchedule
		);
		expect( iframeQuery ).toHaveBeenCalledWith(
			'[data-block="nested-iframe-page"]'
		);
		expect( iframeSetAttr ).not.toHaveBeenCalled();
		expect( iframeFocus ).toHaveBeenCalledTimes( 1 );
		expect( focus ).toHaveBeenCalledTimes( 2 );
	} );
} );

describe( 'form structure saving lock', () => {
	let blocks;
	let postType;
	let editor;
	let notices;
	let selectBlock;

	beforeEach( () => {
		postType = 'pwforms_form';
		blocks = [
			b( 'pwforms/page', 'page-1', [
				b( 'pwforms/page', 'nested-page' ),
			] ),
		];
		editor = {
			lockPostSaving: jest.fn(),
			unlockPostSaving: jest.fn(),
			lockPostAutosaving: jest.fn(),
			unlockPostAutosaving: jest.fn(),
			setIsListViewOpened: jest.fn(),
		};
		notices = { createErrorNotice: jest.fn(), removeNotice: jest.fn() };
		selectBlock = jest.fn();
		data.__setStores( {
			'core/block-editor': { getBlocks: () => blocks },
			'core/editor': { getCurrentPostType: () => postType },
		} );
		data.__setDispatchers( {
			'core/editor': editor,
			'core/notices': notices,
			'core/block-editor': { selectBlock },
		} );
	} );

	test( 'locks saving with an actionable notice and unlocks after recovery', () => {
		const view = mount( React.createElement( FormStructureSavingLock ) );
		expect( editor.lockPostSaving ).toHaveBeenCalledWith(
			FORM_STRUCTURE_SAVE_LOCK
		);
		expect( editor.lockPostAutosaving ).toHaveBeenCalledWith(
			FORM_STRUCTURE_SAVE_LOCK
		);

		const [ message, settings ] = notices.createErrorNotice.mock.calls[ 0 ];
		expect( message ).toBeTruthy();
		expect( settings ).toMatchObject( {
			id: FORM_STRUCTURE_NOTICE,
			isDismissible: false,
		} );

		act( () => settings.actions[ 0 ].onClick() );
		expect( selectBlock ).toHaveBeenCalledWith( 'nested-page' );
		expect( editor.setIsListViewOpened ).toHaveBeenCalledWith( true );

		blocks = [ b( 'pwforms/page', 'page-1' ) ];
		view.rerender( React.createElement( FormStructureSavingLock ) );
		expect( editor.unlockPostSaving ).toHaveBeenCalledWith(
			FORM_STRUCTURE_SAVE_LOCK
		);
		expect( editor.unlockPostAutosaving ).toHaveBeenCalledWith(
			FORM_STRUCTURE_SAVE_LOCK
		);
		expect( notices.removeNotice ).toHaveBeenCalledWith(
			FORM_STRUCTURE_NOTICE
		);
	} );

	test( 'does not lock a host Page editor', () => {
		postType = 'page';
		mount( React.createElement( FormStructureSavingLock ) );
		expect( editor.lockPostSaving ).not.toHaveBeenCalled();
		expect( editor.unlockPostSaving ).toHaveBeenCalledWith(
			FORM_STRUCTURE_SAVE_LOCK
		);
		expect( editor.unlockPostAutosaving ).toHaveBeenCalledWith(
			FORM_STRUCTURE_SAVE_LOCK
		);
	} );
} );
