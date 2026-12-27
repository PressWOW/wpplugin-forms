const React = require( 'react' );
const { act } = React;
const { createRoot } = require( 'react-dom/client' );

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

jest.mock(
	'@wordpress/i18n',
	() => ( {
		__: ( value ) => value,
		sprintf: ( format, ...values ) =>
			format.replace( /%(?:(\d+)\$)?s/g, ( match, position ) =>
				String( values[ position ? Number( position ) - 1 : 0 ] )
			),
	} ),
	{ virtual: true }
);

jest.mock( '@wordpress/plugins', () => ( { registerPlugin: jest.fn() } ), {
	virtual: true,
} );

jest.mock(
	'@wordpress/data',
	() => ( {
		useSelect: ( callback ) =>
			callback( ( store ) => {
				if ( 'core/block-editor' === store ) {
					return { getBlocks: () => globalThis.__choiceBlocks || [] };
				}
				if ( 'core/editor' === store ) {
					return {
						getCurrentPostType: () =>
							globalThis.__choicePostType || 'pwforms_form',
					};
				}
				return {};
			} ),
		useDispatch: ( store ) => globalThis.__choiceDispatch[ store ] || {},
	} ),
	{ virtual: true }
);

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

describe( 'choice option diagnostics', () => {
	test( 'reports every whitespace-normalized collision and preserves authored values', () => {
		const options = [
			{ label: 'Basic', value: ' option-1 ' },
			{ label: 'Pro', value: 'option-1' },
			{ label: 'Team', value: 'other' },
		];

		expect( diagnoseChoiceOptionValues( options ) ).toEqual( {
			errors: {
				0: 'Value “option-1” is also used by option 2. Enter a unique value.',
				1: 'Value “option-1” is also used by option 1. Enter a unique value.',
			},
			fields: {
				0: {
					value: 'Value “option-1” is also used by option 2. Enter a unique value.',
				},
				1: {
					value: 'Value “option-1” is also used by option 1. Enter a unique value.',
				},
			},
			firstInvalidField: 'value',
			firstInvalidIndex: 0,
			isValid: false,
		} );
		expect( options.map( ( option ) => option.value ) ).toEqual( [
			' option-1 ',
			'option-1',
			'other',
		] );
	} );

	test( 'opens a Dropdown blank-label diagnostic at the label control', () => {
		const openModal = jest.fn();
		const focus = jest.fn();
		const selector = dropdownOptionControlSelector( 0, 'label' );
		const panel = {
			querySelector: ( candidate ) =>
				DROPDOWN_OPTIONS_TRIGGER === candidate
					? { click: openModal }
					: null,
		};
		const documentReference = {
			querySelector: ( candidate ) => {
				if ( DROPDOWN_OPTIONS_PANEL === candidate ) {
					return panel;
				}
				return selector === candidate ? { focus } : null;
			},
		};

		focusChoiceOptionDiagnostic(
			{
				blockName: 'pwforms/dropdown',
				clientId: 'dropdown-1',
				controlField: 'label',
				firstInvalidIndex: 0,
			},
			{},
			documentReference,
			( callback ) => callback()
		);

		expect( openModal ).toHaveBeenCalledTimes( 1 );
		expect( focus ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'reports blank labels and values as incomplete authored rows', () => {
		expect(
			diagnoseChoiceOptionValues( [
				{ label: '<br>', value: 'hidden' },
				{ label: 'Blank identity', value: ' ' },
				{ label: 'Visible', value: 'visible' },
			] )
		).toEqual( {
			errors: {
				0: 'Enter an option label.',
				1: 'Enter an option value.',
			},
			fields: {
				0: { label: 'Enter an option label.' },
				1: { value: 'Enter an option value.' },
			},
			firstInvalidField: 'label',
			firstInvalidIndex: 0,
			isValid: false,
		} );
	} );

	test( 'collects nested fields in document order and identifies a focus target', () => {
		const diagnostics = collectChoiceOptionDiagnostics( [
			{
				name: 'pwforms/page',
				innerBlocks: [
					{
						clientId: 'radio/client',
						name: 'pwforms/radio-buttons',
						attributes: {
							label: 'Plan',
							options: [
								{ label: 'First', value: 'same' },
								{ label: 'Second', value: 'same' },
							],
						},
					},
				],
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

	test( 'selects the field, opens block settings, and focuses the conflict', () => {
		const selectBlock = jest.fn();
		const openGeneralSidebar = jest.fn();
		const focus = jest.fn();
		const schedule = ( callback ) => callback();
		const diagnostic = {
			blockName: 'pwforms/radio-buttons',
			clientId: 'radio-1',
			controlId: choiceOptionValueControlId( 'radio-1', 0 ),
		};

		focusChoiceOptionDiagnostic(
			diagnostic,
			{ selectBlock, openGeneralSidebar },
			{ getElementById: () => ( { focus } ) },
			schedule
		);

		expect( selectBlock ).toHaveBeenCalledWith( 'radio-1' );
		expect( openGeneralSidebar ).toHaveBeenCalledWith( 'edit-post/block' );
		expect( focus ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'focuses non-dropdown option controls inside the editor-canvas iframe', () => {
		const selectBlock = jest.fn();
		const openGeneralSidebar = jest.fn();
		const focus = jest.fn();
		const getElementById = jest.fn( () => ( { focus } ) );
		const outerGetElementById = jest.fn( () => null );
		const diagnostic = {
			blockName: 'pwforms/radio-buttons',
			clientId: 'radio-iframe',
			controlId: choiceOptionValueControlId( 'radio-iframe', 1 ),
		};

		focusChoiceOptionDiagnostic(
			diagnostic,
			{ selectBlock, openGeneralSidebar },
			{
				getElementById: outerGetElementById,
				querySelector: ( selector ) =>
					'iframe[name="editor-canvas"]' === selector
						? { contentDocument: { getElementById } }
						: null,
			},
			( callback ) => callback()
		);

		expect( selectBlock ).toHaveBeenCalledWith( 'radio-iframe' );
		expect( openGeneralSidebar ).toHaveBeenCalledWith( 'edit-post/block' );
		expect( getElementById ).toHaveBeenCalledWith( diagnostic.controlId );
		expect( outerGetElementById ).not.toHaveBeenCalled();
		expect( focus ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'expands collapsed Dropdown options, opens its modal, and focuses the transient conflict', () => {
		const selectBlock = jest.fn();
		const openGeneralSidebar = jest.fn();
		const openModal = jest.fn();
		let expanded = false;
		const expandPanel = jest.fn( () => {
			expanded = true;
		} );
		const focus = jest.fn();
		const panel = {
			querySelector: jest.fn( ( selector ) => {
				if ( DROPDOWN_OPTIONS_TRIGGER === selector ) {
					return expanded ? { click: openModal } : null;
				}
				if ( DROPDOWN_OPTIONS_PANEL_TOGGLE === selector ) {
					return { click: expandPanel };
				}
				return null;
			} ),
		};
		const querySelector = jest.fn( ( selector ) => {
			if ( DROPDOWN_OPTIONS_PANEL === selector ) {
				return panel;
			}
			if ( dropdownOptionValueSelector( 1 ) === selector ) {
				return { focus };
			}
			return null;
		} );

		focusChoiceOptionDiagnostic(
			{
				blockName: 'pwforms/dropdown',
				clientId: 'dropdown-1',
				controlId: choiceOptionValueControlId( 'dropdown-1', 1 ),
				firstInvalidIndex: 1,
			},
			{ selectBlock, openGeneralSidebar },
			{ querySelector },
			( callback ) => callback()
		);

		expect( selectBlock ).toHaveBeenCalledWith( 'dropdown-1' );
		expect( openGeneralSidebar ).toHaveBeenCalledWith( 'edit-post/block' );
		expect( expandPanel ).toHaveBeenCalledTimes( 1 );
		expect( openModal ).toHaveBeenCalledTimes( 1 );
		expect( querySelector ).toHaveBeenCalledWith(
			dropdownOptionValueSelector( 1 )
		);
		expect( focus ).toHaveBeenCalledTimes( 1 );
	} );
} );

describe( 'choice option saving lock', () => {
	let container;
	let root;

	beforeEach( () => {
		globalThis.__choicePostType = 'pwforms_form';
		globalThis.__choiceBlocks = [
			{
				clientId: 'radio-1',
				name: 'pwforms/radio-buttons',
				attributes: {
					label: 'Plan',
					options: [
						{ label: 'First', value: 'same' },
						{ label: 'Second', value: 'same' },
					],
				},
			},
		];
		globalThis.__choiceDispatch = {
			'core/editor': {
				lockPostAutosaving: jest.fn(),
				lockPostSaving: jest.fn(),
				unlockPostAutosaving: jest.fn(),
				unlockPostSaving: jest.fn(),
			},
			'core/notices': {
				createErrorNotice: jest.fn(),
				removeNotice: jest.fn(),
			},
			'core/block-editor': { selectBlock: jest.fn() },
			'core/edit-post': { openGeneralSidebar: jest.fn() },
		};
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
	} );

	test( 'locks saving with a persistent actionable reason and unlocks after recovery', () => {
		act( () =>
			root.render( React.createElement( ChoiceOptionSavingLock ) )
		);

		expect(
			globalThis.__choiceDispatch[ 'core/editor' ].lockPostSaving
		).toHaveBeenCalledWith( CHOICE_OPTION_SAVE_LOCK );
		expect(
			globalThis.__choiceDispatch[ 'core/editor' ].lockPostAutosaving
		).toHaveBeenCalledWith( CHOICE_OPTION_SAVE_LOCK );
		const [ message, settings ] =
			globalThis.__choiceDispatch[ 'core/notices' ].createErrorNotice.mock
				.calls[ 0 ];
		expect( message ).toContain( 'Plan' );
		expect( message ).toContain( 'option 2' );
		expect( settings ).toMatchObject( {
			id: CHOICE_OPTION_NOTICE,
			isDismissible: false,
		} );
		expect( settings.actions[ 0 ].label ).toBe( 'Fix option values' );

		globalThis.__choiceBlocks = [
			{
				clientId: 'radio-1',
				name: 'pwforms/radio-buttons',
				attributes: {
					label: 'Plan',
					options: [
						{ label: 'First', value: 'same' },
						{ label: 'Second', value: 'different' },
					],
				},
			},
		];
		act( () =>
			root.render( React.createElement( ChoiceOptionSavingLock ) )
		);

		expect(
			globalThis.__choiceDispatch[ 'core/editor' ].unlockPostSaving
		).toHaveBeenCalledWith( CHOICE_OPTION_SAVE_LOCK );
		expect(
			globalThis.__choiceDispatch[ 'core/editor' ].unlockPostAutosaving
		).toHaveBeenCalledWith( CHOICE_OPTION_SAVE_LOCK );
		expect(
			globalThis.__choiceDispatch[ 'core/notices' ].removeNotice
		).toHaveBeenCalledWith( CHOICE_OPTION_NOTICE );
	} );

	test( 'holds one save and autosave lock across invalid diagnostic rerenders', () => {
		act( () =>
			root.render( React.createElement( ChoiceOptionSavingLock ) )
		);

		globalThis.__choiceBlocks = [
			{
				clientId: 'radio-1',
				name: 'pwforms/radio-buttons',
				attributes: {
					label: 'Renamed plan',
					options: [
						{ label: 'First', value: 'same' },
						{ label: 'Second', value: 'same' },
					],
				},
			},
		];
		act( () =>
			root.render( React.createElement( ChoiceOptionSavingLock ) )
		);

		const editor = globalThis.__choiceDispatch[ 'core/editor' ];
		expect( editor.lockPostSaving ).toHaveBeenCalledTimes( 1 );
		expect( editor.lockPostAutosaving ).toHaveBeenCalledTimes( 1 );
		expect( editor.unlockPostSaving ).not.toHaveBeenCalled();
		expect( editor.unlockPostAutosaving ).not.toHaveBeenCalled();
	} );

	test( 'never locks a non-Form editor and releases the stable key', () => {
		globalThis.__choicePostType = 'post';
		act( () =>
			root.render( React.createElement( ChoiceOptionSavingLock ) )
		);

		const editor = globalThis.__choiceDispatch[ 'core/editor' ];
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
