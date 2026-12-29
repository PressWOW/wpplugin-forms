const React = require( 'react' );
const { speak: mockSpeak } = require( '@wordpress/a11y' );
const dataMock = require( '@wordpress/data' );
const { changeValue, click, mount } = require( './helpers/render-react' );
const { makeFieldBlock } = require( './helpers/editor-fixtures' );

jest.mock( '../../src/js/editor/formulas/FormulaTextControl', () => {
	const react = require( 'react' );
	return {
		FormulaTextControl: ( props ) =>
			react.createElement( 'input', {
				id: props.id,
				'aria-label': props.label,
				'aria-invalid': props[ 'aria-invalid' ],
				'aria-describedby': props[ 'aria-describedby' ],
				'data-choices': ( props.choices || [] )
					.map( ( c ) => c.key )
					.join( ',' ),
				value: props.value,
				onChange: ( e ) => props.onChange( e.target.value ),
			} ),
	};
} );

const formulaProp = {
	type: 'string',
	trim: true,
	minCodePoints: 2,
	maxCodePoints: 4096,
};
const temporalDef = ( type, kind ) => ( {
	type,
	label: kind === 'date' ? 'Minimum date' : 'Minimum time',
	supportedFields: [ kind ],
	singleton: true,
	mandatoryFor: [],
	compiler: type,
	defaultMessage: 'Invalid.',
	parameterSchema: {
		properties: {
			mode: {
				type: 'string',
				enum: [ 'fixed', 'formula' ],
				default: 'fixed',
			},
		},
		required: [],
		additionalProperties: false,
		discriminator: {
			property: 'mode',
			mapping: {
				fixed: {
					properties: {
						value: { type: 'string', trim: true, format: kind },
					},
					required: [ 'value' ],
				},
				formula: {
					properties: { formula: formulaProp },
					required: [ 'formula' ],
				},
			},
		},
	},
	editor: {
		group: 'standard',
		parameters: [
			{ key: 'mode', type: 'segmented', options: [ 'fixed', 'formula' ] },
			{ key: 'value', type: kind },
			{ key: 'formula', type: 'formula' },
		],
	},
} );

globalThis.pwformsEditorConfig = {
	validationRuleDefinitions: {
		required: {
			type: 'required',
			label: 'Required',
			description: 'Require a value.',
			supportedFields: [ 'text', 'date' ],
			singleton: true,
			mandatoryFor: [],
			defaultMessage: 'This field is required.',
			compiler: 'required',
			parameterSchema: {
				properties: [],
				required: [],
				additionalProperties: false,
			},
			editor: { group: 'standard', parameters: [] },
		},
		custom_formula: {
			type: 'custom_formula',
			label: 'Custom formula',
			description: 'Use a Boolean formula.',
			supportedFields: [ 'text' ],
			singleton: false,
			mandatoryFor: [],
			defaultMessage: 'This value is invalid.',
			compiler: 'custom_formula',
			parameterSchema: {
				properties: { formula: formulaProp },
				required: [ 'formula' ],
				additionalProperties: false,
			},
			editor: {
				group: 'custom',
				parameters: [
					{
						key: 'formula',
						type: 'formula',
						label: 'Validation formula',
						resultType: 'boolean',
					},
				],
			},
		},
		minimum_date: temporalDef( 'minimum_date', 'date' ),
	},
};

import { ValidationRulesModal } from '../../src/js/editor/validation/ValidationRulesModal';
import { ValidationPanel } from '../../src/js/editor/validation/ValidationPanel';
import { RuleParameters } from '../../src/js/editor/validation/RuleParameters';
import {
	VALIDATION_SAVE_LOCK,
	ValidationSavingLock,
} from '../../src/js/editor/validation/validation-persistence';

const rule = ( type, parameters = {}, suffix = '01' ) => ( {
	id: `00000000-0000-4000-8000-0000000000${ suffix }`,
	type,
	parameters,
	messageMode: 'default',
	message: '',
} );
const requiredRule = rule( 'required' );

const byLabel = ( c, label ) => c.querySelector( `[aria-label="${ label }"]` );
const btn = ( c, text ) =>
	Array.from( c.querySelectorAll( 'button' ) ).find(
		( b ) => b.textContent.trim() === text
	);

const mountModal = ( props = {} ) =>
	mount(
		React.createElement( ValidationRulesModal, {
			blocks: [],
			clientId: 'field',
			fieldType: 'text',
			rules: [ requiredRule ],
			onApply: jest.fn(),
			onCancel: jest.fn(),
			...props,
		} )
	);

let lockPostSaving;
let unlockPostSaving;
let storeBlocks;

beforeEach( () => {
	lockPostSaving = jest.fn();
	unlockPostSaving = jest.fn();
	storeBlocks = [];
	dataMock.__setStores( {
		'core/block-editor': { getBlocks: () => storeBlocks },
	} );
	dataMock.__setDispatchers( {
		'core/editor': { lockPostSaving, unlockPostSaving },
	} );
} );

describe( 'ValidationRulesModal transaction and accessibility', () => {
	test.each( [
		[ 'empty', [] ],
		[ 'populated', [ requiredRule ] ],
		[
			'expanded invalid',
			[ rule( 'custom_formula', { formula: '=%value%' }, '15' ) ],
		],
	] )( 'keeps the %s body before a reachable footer', ( _label, rules ) => {
		const { container } = mountModal( { rules } );
		const body = container.querySelector(
			'.pwforms-validation-modal__body'
		);
		const footer = container.querySelector(
			'.pwforms-validation-modal__footer'
		);

		expect( body ).not.toBeNull();
		expect( footer ).not.toBeNull();
		expect( body.compareDocumentPosition( footer ) ).toBe(
			window.Node.DOCUMENT_POSITION_FOLLOWING
		);
		const labels = Array.from(
			footer.querySelectorAll( 'button' ),
			( b ) => b.textContent
		);
		expect( labels ).toEqual( [ 'Cancel', 'Apply' ] );
	} );

	test( 'starts valid cards collapsed and discards edited drafts on modal close', () => {
		const onApply = jest.fn();
		const onCancel = jest.fn();
		const { container } = mountModal( { onApply, onCancel } );

		expect( container.querySelector( 'textarea' ) ).toBeNull();
		click( byLabel( container, 'Edit Required' ) );
		changeValue( container.querySelector( 'textarea' ), 'Draft only' );
		click( container.querySelector( '[data-modal-close="true"]' ) );

		expect( onCancel ).toHaveBeenCalledTimes( 1 );
		expect( onApply ).not.toHaveBeenCalled();
	} );

	test( 'Apply commits draft changes once and disables boundary reorder controls', () => {
		const onApply = jest.fn();
		const { container } = mountModal( { onApply } );

		click( byLabel( container, 'Edit Required' ) );
		changeValue( container.querySelector( 'textarea' ), 'Custom message' );
		expect( byLabel( container, 'Move Required up' ).disabled ).toBe(
			true
		);
		expect( byLabel( container, 'Move Required down' ).disabled ).toBe(
			true
		);

		click( btn( container, 'Apply' ) );
		expect( onApply ).toHaveBeenCalledWith( [
			expect.objectContaining( {
				messageMode: 'custom',
				message: 'Custom message',
			} ),
		] );
	} );

	test( 'announces add operations and expands the new rule', () => {
		const { container } = mountModal();

		click( btn( container, 'Add rule' ) );
		const item = Array.from(
			container.querySelectorAll( '[data-marker="MenuItem"]' )
		).find( ( el ) => el.textContent.includes( 'Custom formula' ) );
		click( item );

		expect( mockSpeak ).toHaveBeenCalledWith(
			expect.stringContaining( 'Custom formula' ),
			'assertive'
		);
		expect( byLabel( container, 'Validation formula' ) ).not.toBeNull();
	} );

	test( 'expands invalid rules, wires ARIA attributes, and focuses first error on review', () => {
		const { container } = mountModal( {
			rules: [ rule( 'custom_formula', { formula: '=%value%' }, '02' ) ],
		} );
		const formula = byLabel( container, 'Validation formula' );

		expect( formula ).not.toBeNull();
		expect( formula.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( formula.getAttribute( 'aria-describedby' ) ).toBeTruthy();

		click( btn( container, 'Review first error' ) );
		expect( document.activeElement ).toBe( formula );
		expect( mockSpeak ).toHaveBeenCalledWith(
			expect.any( String ),
			'assertive'
		);
	} );

	test( 'includes Password only in Boolean validation formula choices', () => {
		const mk = ( clientId, inputType, label, fieldKey ) =>
			makeFieldBlock( 'pwforms/textfield', {
				clientId,
				inputType,
				label,
				fieldKey,
			} );
		const blocks = [
			mk( 'name', 'text', 'Name', 'name' ),
			mk( 'secret', 'password', 'Password', 'password' ),
			mk( 'field', 'text', 'Current', 'current' ),
		];

		const boolModal = mountModal( {
			blocks,
			rules: [ rule( 'custom_formula', { formula: '=true' }, '03' ) ],
		} );
		click( byLabel( boolModal.container, 'Edit Custom formula' ) );
		const boolChoices = byLabel( boolModal.container, 'Validation formula' )
			.dataset.choices;
		expect( boolChoices ).toContain( 'name' );
		expect( boolChoices ).toContain( 'password' );
		boolModal.unmount();

		const dateBlocks = blocks.map( ( b ) =>
			b.clientId === 'field'
				? mk( 'field', 'date', 'Current', 'current' )
				: b
		);
		const tempModal = mountModal( {
			blocks: dateBlocks,
			fieldType: 'date',
			rules: [
				rule(
					'minimum_date',
					{ mode: 'formula', formula: '=today()' },
					'13'
				),
			],
		} );
		click( byLabel( tempModal.container, 'Edit Minimum date' ) );
		const tempChoices = byLabel( tempModal.container, 'Date formula' )
			.dataset.choices;
		expect( tempChoices ).toContain( 'name' );
		expect( tempChoices ).not.toContain( 'password' );
	} );

	test.each( [
		[ 'fixed bound', { mode: 'fixed', value: '' }, 'Date' ],
		[ 'formula bound', { mode: 'formula', formula: '' }, 'Date formula' ],
	] )(
		'focuses invalid %s instead of valid mode selector',
		( _label, params, targetLabel ) => {
			const { container } = mountModal( {
				fieldType: 'date',
				rules: [ rule( 'minimum_date', params, '04' ) ],
			} );
			const mode = byLabel( container, 'Bound source' );
			const target = byLabel( container, targetLabel );

			expect( mode.id ).toContain( '-mode' );
			expect( mode.tabIndex ).toBe( -1 );
			expect( mode.getAttribute( 'aria-invalid' ) ).toBeNull();
			expect( target.getAttribute( 'aria-invalid' ) ).toBe( 'true' );

			click( btn( container, 'Review first error' ) );
			expect( document.activeElement ).toBe( target );
		}
	);

	test( 'makes an invalid segmented selector an accessible focus target', () => {
		const { container } = mount(
			React.createElement( RuleParameters, {
				definition:
					globalThis.pwformsEditorConfig.validationRuleDefinitions
						.minimum_date,
				rule: rule( 'minimum_date', { mode: 'unknown' }, '05' ),
				errors: { mode: 'Choose a valid source.' },
				onChange: jest.fn(),
			} )
		);
		const mode = byLabel( container, 'Bound source' );
		expect( mode.id ).toContain( '-mode' );
		expect( mode.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( mode.getAttribute( 'aria-describedby' ) ).toBe(
			`${ mode.id }-status`
		);
		expect( mode.tabIndex ).toBe( -1 );
	} );
} );

describe( 'ValidationPanel Inspector integration', () => {
	const panelEl = ( fieldType, validationRules, setAttributes ) =>
		React.createElement( ValidationPanel, {
			attributes: { inputType: fieldType, validationRules },
			clientId: 'field',
			fieldType,
			setAttributes,
		} );

	test( 'preserves an unrelated invalid rule while Required is toggled and later repaired', () => {
		const dateRule = rule(
			'minimum_date',
			{ mode: 'fixed', value: '' },
			'14'
		);
		const setAttributes = jest.fn();
		const view = mount( panelEl( 'date', [ dateRule ], setAttributes ) );

		click( view.container.querySelector( 'input[aria-label="Required"]' ) );
		const afterToggle =
			setAttributes.mock.calls.at( -1 )[ 0 ].validationRules;
		expect( afterToggle[ 0 ] ).toMatchObject( {
			type: 'required',
			parameters: {},
		} );
		expect( afterToggle[ 1 ] ).toEqual( dateRule );

		view.rerender( panelEl( 'date', afterToggle, setAttributes ) );
		click( btn( view.container, 'Manage validation rules' ) );
		const value = byLabel( view.container, 'Date' );
		expect( value.value ).toBe( '' );
		changeValue( value, '2026-01-01' );
		click( btn( view.container, 'Apply' ) );

		const applied = setAttributes.mock.calls.at( -1 )[ 0 ].validationRules;
		expect( applied ).toHaveLength( 2 );
		expect( applied[ 0 ].type ).toBe( 'required' );
		expect( applied[ 1 ].parameters ).toEqual( {
			mode: 'fixed',
			value: '2026-01-01',
		} );
	} );

	test( 'keeps a quick-toggled Required rule valid after Inspector re-render', () => {
		const setAttributes = jest.fn();
		const view = mount( panelEl( 'text', [], setAttributes ) );

		click( view.container.querySelector( 'input[aria-label="Required"]' ) );
		const persisted =
			setAttributes.mock.calls.at( -1 )[ 0 ].validationRules;
		expect( persisted[ 0 ] ).toMatchObject( {
			type: 'required',
			parameters: {},
		} );

		view.rerender( panelEl( 'text', persisted, setAttributes ) );
		click( btn( view.container, 'Manage validation rules' ) );
		expect( btn( view.container, 'Apply' ).disabled ).toBe( false );
		expect(
			view.container.querySelector( '[data-status="error"]' )
		).toBeNull();
	} );

	test( 'keeps invalid authored bounds unchanged until repaired in the modal', () => {
		const dateRule = rule(
			'minimum_date',
			{ mode: 'fixed', value: '' },
			'07'
		);
		const setAttributes = jest.fn();
		const { container } = mount(
			panelEl( 'date', [ dateRule ], setAttributes )
		);

		expect( setAttributes ).not.toHaveBeenCalled();
		click( btn( container, 'Manage validation rules' ) );
		const value = byLabel( container, 'Date' );
		expect( value.value ).toBe( '' );
		expect( value.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( setAttributes ).not.toHaveBeenCalled();

		changeValue( value, '2026-01-01' );
		click( btn( container, 'Apply' ) );
		expect( setAttributes ).toHaveBeenCalledTimes( 1 );
		expect( setAttributes ).toHaveBeenCalledWith( {
			validationRules: [
				{
					...dateRule,
					parameters: { mode: 'fixed', value: '2026-01-01' },
				},
			],
		} );
	} );
} );

describe( 'validation parameter controls and saving lock', () => {
	const paramDefs = {
		minimum_length: {
			editor: {
				parameters: [
					{ key: 'length', type: 'number', min: 0, max: 100000 },
				],
			},
			parameterSchema: {
				properties: {
					length: { type: 'integer', minimum: 0, maximum: 100000 },
				},
			},
		},
		minimum_value: {
			editor: { parameters: [ { key: 'value', type: 'text' } ] },
			parameterSchema: { properties: { value: { type: 'string' } } },
		},
		equals_field: {
			editor: {
				parameters: [
					{ key: 'fieldKey', type: 'field' },
					{ key: 'caseInsensitive', type: 'toggle' },
				],
			},
			parameterSchema: {
				properties: {
					fieldKey: { type: 'string' },
					caseInsensitive: { type: 'boolean' },
				},
			},
		},
		custom_formula:
			globalThis.pwformsEditorConfig.validationRuleDefinitions
				.custom_formula,
		minimum_date: temporalDef( 'minimum_date', 'date' ),
		minimum_time: temporalDef( 'minimum_time', 'time' ),
	};

	test.each( [
		[ 'minimum_length', { length: 2 }, 'Character count' ],
		[ 'minimum_value', { value: '2.5' }, 'Inclusive value' ],
		[ 'minimum_date', { mode: 'fixed', value: '2026-01-01' }, 'Date' ],
		[
			'minimum_date',
			{ mode: 'formula', formula: '=today()' },
			'Date formula',
		],
		[ 'minimum_time', { mode: 'fixed', value: '12:00' }, 'Time' ],
		[
			'minimum_time',
			{ mode: 'formula', formula: '=now()' },
			'Time formula',
		],
		[
			'equals_field',
			{ fieldKey: 'name', caseInsensitive: true },
			'Field to compare',
		],
		[ 'custom_formula', { formula: '=true' }, 'Validation formula' ],
	] )( 'renders the %s parameter editor', ( type, parameters, label ) => {
		const { container } = mount(
			React.createElement( RuleParameters, {
				definition: paramDefs[ type ],
				rule: { type, parameters },
				equalsChoices: [
					{ key: 'name', label: 'Name', pageLabel: 'Page 1' },
				],
				onChange: jest.fn(),
			} )
		);
		expect( byLabel( container, label ) ).not.toBeNull();
	} );

	test( 'locks and unlocks Gutenberg saving as persisted validation becomes valid', () => {
		const bad = rule( 'custom_formula', { formula: '=%value%' }, '09' );
		const mk = ( rules ) =>
			makeFieldBlock( 'pwforms/textfield', {
				clientId: 'field',
				inputType: 'text',
				label: 'Name',
				validationRules: rules,
			} );

		storeBlocks = [ mk( [ bad ] ) ];
		const view = mount( React.createElement( ValidationSavingLock ) );
		expect( lockPostSaving ).toHaveBeenCalledWith( VALIDATION_SAVE_LOCK );

		storeBlocks = [
			mk( [
				{ ...bad, parameters: { formula: '=isNotEmpty(%value%)' } },
			] ),
		];
		view.rerender( React.createElement( ValidationSavingLock ) );
		expect( unlockPostSaving ).toHaveBeenCalledWith( VALIDATION_SAVE_LOCK );
	} );

	test( 'announces a live valid Boolean formula result via status role', () => {
		const { container } = mount(
			React.createElement( RuleParameters, {
				definition: paramDefs.custom_formula,
				rule: rule( 'custom_formula', { formula: '=true' }, '10' ),
				results: { formula: { type: 'boolean', value: true } },
				onChange: jest.fn(),
			} )
		);
		const status = container.querySelector( '[role="status"]' );
		expect( status ).not.toBeNull();
		expect( status.textContent ).toContain( 'true' );
	} );
} );
