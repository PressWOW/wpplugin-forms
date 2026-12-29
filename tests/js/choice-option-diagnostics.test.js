const React = require( 'react' );
const data = require( '@wordpress/data' );
const { mount } = require( './helpers/render-react' );

import {
	choiceOptionValueControlId,
	collectChoiceOptionDiagnostics,
	diagnoseChoiceOptionValues,
} from '../../src/js/editor/fields/choice-option-diagnostics';
import {
	CHOICE_OPTION_NOTICE,
	CHOICE_OPTION_SAVE_LOCK,
	ChoiceOptionSavingLock,
	DROPDOWN_OPTIONS_PANEL,
	DROPDOWN_OPTIONS_PANEL_TOGGLE,
	DROPDOWN_OPTIONS_TRIGGER,
	dropdownOptionControlSelector,
	dropdownOptionValueSelector,
	focusChoiceOptionDiagnostic,
} from '../../src/js/editor/fields/choice-option-persistence';

const radio = ( clientId, label, options ) => ( {
	clientId,
	name: 'pwforms/radio-buttons',
	attributes: { label, options },
} );

const dupOptions = [
	{ label: 'First', value: 'same' },
	{ label: 'Second', value: 'same' },
];
const syncSchedule = ( cb ) => cb();

describe( 'choice option diagnostics', () => {
	test( 'reports whitespace-normalized collisions and preserves authored values', () => {
		const options = [
			{ label: 'Basic', value: ' option-1 ' },
			{ label: 'Pro', value: 'option-1' },
			{ label: 'Team', value: 'other' },
		];
		const result = diagnoseChoiceOptionValues( options );

		expect( result ).toMatchObject( {
			isValid: false,
			firstInvalidIndex: 0,
			firstInvalidField: 'value',
			fields: {
				0: { value: expect.any( String ) },
				1: { value: expect.any( String ) },
			},
		} );
		expect( result.errors[ 0 ] ).toContain( 'option-1' );
		expect( result.errors[ 0 ] ).toContain( '2' );
		expect( result.errors[ 1 ] ).toContain( '1' );
		expect( options.map( ( o ) => o.value ) ).toEqual( [
			' option-1 ',
			'option-1',
			'other',
		] );
	} );

	test( 'reports blank labels/values and collects nested fields in document order', () => {
		const blank = diagnoseChoiceOptionValues( [
			{ label: '<br>', value: 'hidden' },
			{ label: 'Blank identity', value: ' ' },
			{ label: 'Visible', value: 'visible' },
		] );
		expect( blank ).toMatchObject( {
			isValid: false,
			firstInvalidIndex: 0,
			firstInvalidField: 'label',
			fields: {
				0: { label: expect.any( String ) },
				1: { value: expect.any( String ) },
			},
		} );
		expect( Object.keys( blank.errors ) ).toEqual( [ '0', '1' ] );

		const diagnostics = collectChoiceOptionDiagnostics( [
			{
				name: 'pwforms/page',
				innerBlocks: [ radio( 'radio/client', 'Plan', dupOptions ) ],
			},
		] );
		expect( diagnostics ).toHaveLength( 1 );
		expect( diagnostics[ 0 ] ).toMatchObject( {
			blockName: 'pwforms/radio-buttons',
			clientId: 'radio/client',
			controlId: 'pwforms-choice-radio-client-option-1-value',
			firstInvalidIndex: 0,
			fieldLabel: 'Plan',
		} );
	} );

	test( 'focuses non-dropdown conflicts in outer document and editor-canvas iframe', () => {
		const selectBlock = jest.fn();
		const openGeneralSidebar = jest.fn();
		const focus = jest.fn();

		focusChoiceOptionDiagnostic(
			{
				blockName: 'pwforms/radio-buttons',
				clientId: 'radio-1',
				controlId: choiceOptionValueControlId( 'radio-1', 0 ),
			},
			{ selectBlock, openGeneralSidebar },
			{ getElementById: () => ( { focus } ) },
			syncSchedule
		);
		expect( selectBlock ).toHaveBeenCalledWith( 'radio-1' );
		expect( openGeneralSidebar ).toHaveBeenCalledWith( 'edit-post/block' );
		expect( focus ).toHaveBeenCalledTimes( 1 );

		const iframeGetById = jest.fn( () => ( { focus } ) );
		const outerGetById = jest.fn( () => null );
		const controlId = choiceOptionValueControlId( 'radio-iframe', 1 );
		focusChoiceOptionDiagnostic(
			{
				blockName: 'pwforms/radio-buttons',
				clientId: 'radio-iframe',
				controlId,
			},
			{ selectBlock, openGeneralSidebar },
			{
				getElementById: outerGetById,
				querySelector: ( s ) =>
					s === 'iframe[name="editor-canvas"]'
						? { contentDocument: { getElementById: iframeGetById } }
						: null,
			},
			syncSchedule
		);
		expect( iframeGetById ).toHaveBeenCalledWith( controlId );
		expect( outerGetById ).not.toHaveBeenCalled();
		expect( focus ).toHaveBeenCalledTimes( 2 );
	} );

	test.each( [
		[ 'label', 0, false, dropdownOptionControlSelector( 0, 'label' ) ],
		[ 'value', 1, true, dropdownOptionValueSelector( 1 ) ],
	] )(
		'opens Dropdown modal (collapsed=%s) and focuses option %d %s control',
		( controlField, firstInvalidIndex, collapsed, targetSelector ) => {
			const selectBlock = jest.fn();
			const openGeneralSidebar = jest.fn();
			const openModal = jest.fn();
			const focus = jest.fn();
			let expanded = ! collapsed;
			const expandPanel = jest.fn( () => {
				expanded = true;
			} );
			const panel = {
				querySelector: ( s ) => {
					if ( s === DROPDOWN_OPTIONS_TRIGGER ) {
						return expanded ? { click: openModal } : null;
					}
					if ( s === DROPDOWN_OPTIONS_PANEL_TOGGLE ) {
						return { click: expandPanel };
					}
					return null;
				},
			};
			const querySelector = jest.fn( ( s ) => {
				if ( s === DROPDOWN_OPTIONS_PANEL ) {
					return panel;
				}
				return s === targetSelector ? { focus } : null;
			} );

			focusChoiceOptionDiagnostic(
				{
					blockName: 'pwforms/dropdown',
					clientId: 'dropdown-1',
					controlField,
					controlId: choiceOptionValueControlId(
						'dropdown-1',
						firstInvalidIndex
					),
					firstInvalidIndex,
				},
				{ selectBlock, openGeneralSidebar },
				{ querySelector },
				syncSchedule
			);
			expect( selectBlock ).toHaveBeenCalledWith( 'dropdown-1' );
			expect( openGeneralSidebar ).toHaveBeenCalledWith(
				'edit-post/block'
			);
			expect( expandPanel ).toHaveBeenCalledTimes( collapsed ? 1 : 0 );
			expect( openModal ).toHaveBeenCalledTimes( 1 );
			expect( querySelector ).toHaveBeenCalledWith( targetSelector );
			expect( focus ).toHaveBeenCalledTimes( 1 );
		}
	);
} );

describe( 'choice option saving lock', () => {
	let blocks;
	let postType;
	let editor;
	let notices;

	beforeEach( () => {
		postType = 'pwforms_form';
		blocks = [ radio( 'radio-1', 'Plan', dupOptions ) ];
		editor = {
			lockPostAutosaving: jest.fn(),
			lockPostSaving: jest.fn(),
			unlockPostAutosaving: jest.fn(),
			unlockPostSaving: jest.fn(),
		};
		notices = { createErrorNotice: jest.fn(), removeNotice: jest.fn() };
		data.__setStores( {
			'core/block-editor': { getBlocks: () => blocks },
			'core/editor': { getCurrentPostType: () => postType },
		} );
		data.__setDispatchers( {
			'core/editor': editor,
			'core/notices': notices,
			'core/block-editor': { selectBlock: jest.fn() },
			'core/edit-post': { openGeneralSidebar: jest.fn() },
		} );
	} );

	test( 'locks saving once across invalid rerenders and unlocks after recovery', () => {
		const view = mount( React.createElement( ChoiceOptionSavingLock ) );
		expect( editor.lockPostSaving ).toHaveBeenCalledWith(
			CHOICE_OPTION_SAVE_LOCK
		);
		expect( editor.lockPostAutosaving ).toHaveBeenCalledWith(
			CHOICE_OPTION_SAVE_LOCK
		);
		const [ message, settings ] = notices.createErrorNotice.mock.calls[ 0 ];
		expect( message ).toContain( 'Plan' );
		expect( settings ).toMatchObject( {
			id: CHOICE_OPTION_NOTICE,
			isDismissible: false,
		} );
		expect( typeof settings.actions[ 0 ].onClick ).toBe( 'function' );

		blocks = [ radio( 'radio-1', 'Renamed plan', dupOptions ) ];
		view.rerender( React.createElement( ChoiceOptionSavingLock ) );
		expect( editor.lockPostSaving ).toHaveBeenCalledTimes( 1 );
		expect( editor.lockPostAutosaving ).toHaveBeenCalledTimes( 1 );
		expect( editor.unlockPostSaving ).not.toHaveBeenCalled();

		blocks = [
			radio( 'radio-1', 'Plan', [
				{ label: 'First', value: 'same' },
				{ label: 'Second', value: 'different' },
			] ),
		];
		view.rerender( React.createElement( ChoiceOptionSavingLock ) );
		expect( editor.unlockPostSaving ).toHaveBeenCalledWith(
			CHOICE_OPTION_SAVE_LOCK
		);
		expect( editor.unlockPostAutosaving ).toHaveBeenCalledWith(
			CHOICE_OPTION_SAVE_LOCK
		);
		expect( notices.removeNotice ).toHaveBeenCalledWith(
			CHOICE_OPTION_NOTICE
		);
	} );

	test( 'never locks a non-Form editor and releases the stable key', () => {
		postType = 'post';
		mount( React.createElement( ChoiceOptionSavingLock ) );
		expect( editor.lockPostSaving ).not.toHaveBeenCalled();
		expect( editor.lockPostAutosaving ).not.toHaveBeenCalled();
		expect( editor.unlockPostSaving ).toHaveBeenCalledWith(
			CHOICE_OPTION_SAVE_LOCK
		);
		expect( editor.unlockPostAutosaving ).toHaveBeenCalledWith(
			CHOICE_OPTION_SAVE_LOCK
		);
	} );
} );
