const React = require( 'react' );
const { act } = React;
const { createRoot } = require( 'react-dom/client' );

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ), {
	virtual: true,
} );

jest.mock(
	'@wordpress/data',
	() => {
		globalThis.__validationLockPostSaving = jest.fn();
		globalThis.__validationUnlockPostSaving = jest.fn();
		return {
			useDispatch: () => ( {
				lockPostSaving: globalThis.__validationLockPostSaving,
				unlockPostSaving: globalThis.__validationUnlockPostSaving,
			} ),
			useSelect: ( callback ) =>
				callback( () => ( {
					getBlocks: () => globalThis.__validationBlocks || [],
				} ) ),
		};
	},
	{ virtual: true }
);

jest.mock( '@wordpress/plugins', () => ( { registerPlugin: jest.fn() } ), {
	virtual: true,
} );

import { speak as mockSpeak } from '@wordpress/a11y';

jest.mock( '../../src/js/editor/icons', () => ( {
	iconChevronDown: 'down',
	iconChevronUp: 'up',
	iconTrash: 'trash',
} ) );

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
					.map( ( choice ) => choice.key )
					.join( ',' ),
				value: props.value,
				onChange: ( event ) => props.onChange( event.target.value ),
			} ),
	};
} );

jest.mock(
	'@wordpress/components',
	() => {
		const react = require( 'react' );
		const Container =
			( tag = 'div' ) =>
			( props ) =>
				react.createElement(
					tag,
					{ className: props.className },
					props.children
				);
		const Button = react.forwardRef( ( props, ref ) =>
			react.createElement(
				'button',
				{
					ref,
					type: 'button',
					'aria-label': props.label,
					'aria-expanded': props[ 'aria-expanded' ],
					disabled: props.disabled,
					onClick: props.onClick,
				},
				props.children || props.label
			)
		);
		return {
			Button,
			__experimentalToggleGroupControl: ( props ) =>
				react.createElement(
					'div',
					{
						id: props.id,
						role: 'radiogroup',
						'aria-label': props.label,
						'aria-invalid': props[ 'aria-invalid' ],
						'aria-describedby': props[ 'aria-describedby' ],
						tabIndex: props.tabIndex,
					},
					props.children
				),
			__experimentalToggleGroupControlOption: ( props ) =>
				react.createElement(
					'button',
					{
						type: 'button',
						'aria-label': props.label,
						onClick: () => props.onClick?.( props.value ),
					},
					props.label
				),
			Card: Container(),
			CardBody: Container(),
			CardFooter: Container(),
			Dropdown: ( props ) =>
				react.createElement(
					'div',
					null,
					props.renderToggle( { isOpen: true, onToggle: () => {} } ),
					props.renderContent( { onClose: () => {} } )
				),
			MenuGroup: ( props ) =>
				react.createElement(
					'div',
					{ 'aria-label': props.label },
					props.children
				),
			MenuItem: ( props ) =>
				react.createElement(
					'button',
					{ type: 'button', onClick: props.onClick },
					props.children
				),
			Modal: ( props ) =>
				react.createElement(
					'div',
					{ role: 'dialog', 'aria-label': props.title },
					react.createElement(
						'button',
						{
							type: 'button',
							'aria-label': 'Close modal',
							onClick: props.onRequestClose,
						},
						'Close'
					),
					props.children
				),
			Notice: Container(),
			PanelBody: Container(),
			SelectControl: ( props ) =>
				react.createElement(
					'select',
					{
						'aria-label': props.label,
						value: props.value,
						onChange: ( event ) =>
							props.onChange( event.target.value ),
					},
					props.options.map( ( option ) =>
						react.createElement(
							'option',
							{ key: option.value, value: option.value },
							option.label
						)
					)
				),
			TextControl: ( props ) =>
				react.createElement( 'input', {
					id: props.id,
					'aria-label': props.label,
					'aria-invalid': props[ 'aria-invalid' ],
					'aria-describedby': props[ 'aria-describedby' ],
					value: props.value,
					onChange: ( event ) => props.onChange( event.target.value ),
				} ),
			TextareaControl: ( props ) =>
				react.createElement( 'textarea', {
					id: props.id,
					'aria-label': props.label,
					'aria-invalid': props[ 'aria-invalid' ],
					'aria-describedby': props[ 'aria-describedby' ],
					value: props.value,
					onChange: ( event ) => props.onChange( event.target.value ),
				} ),
			ToggleControl: ( props ) =>
				react.createElement( 'input', {
					type: 'checkbox',
					'aria-label': props.label,
					checked: props.checked,
					onChange: ( event ) =>
						props.onChange( event.target.checked ),
				} ),
		};
	},
	{ virtual: true }
);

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
				properties: {
					formula: {
						type: 'string',
						trim: true,
						minCodePoints: 2,
						maxCodePoints: 4096,
					},
				},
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
		minimum_date: {
			type: 'minimum_date',
			label: 'Minimum date',
			description: 'Choose an inclusive minimum date.',
			supportedFields: [ 'date' ],
			singleton: true,
			mandatoryFor: [],
			compiler: 'minimum_date',
			defaultMessage: 'Choose a later date.',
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
								value: {
									type: 'string',
									trim: true,
									format: 'date',
								},
							},
							required: [ 'value' ],
						},
						formula: {
							properties: {
								formula: {
									type: 'string',
									trim: true,
									minCodePoints: 2,
									maxCodePoints: 4096,
								},
							},
							required: [ 'formula' ],
						},
					},
				},
			},
			editor: {
				group: 'standard',
				parameters: [
					{ key: 'mode', type: 'segmented', options: [ 'fixed', 'formula' ] },
					{ key: 'value', type: 'date' },
					{ key: 'formula', type: 'formula' },
				],
			},
		},
	},
};

import { ValidationRulesModal } from '../../src/js/editor/validation/ValidationRulesModal';
import { ValidationPanel } from '../../src/js/editor/validation/ValidationPanel';
import { RuleParameters } from '../../src/js/editor/validation/RuleParameters';
import {
	VALIDATION_SAVE_LOCK,
	ValidationSavingLock,
} from '../../src/js/editor/validation/validation-persistence';

const rule = {
	id: '00000000-0000-4000-8000-000000000001',
	type: 'required',
	parameters: {},
	messageMode: 'default',
	message: '',
};

const changeTextarea = ( textarea, value ) => {
	Object.getOwnPropertyDescriptor(
		HTMLTextAreaElement.prototype,
		'value'
	).set.call( textarea, value );
	textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
};

const renderModal = ( props = {} ) => {
	const container = document.createElement( 'div' );
	document.body.appendChild( container );
	const root = createRoot( container );
	act( () => {
		root.render(
			React.createElement( ValidationRulesModal, {
				blocks: [],
				clientId: 'field',
				fieldType: 'text',
				rules: [ rule ],
				onApply: jest.fn(),
				onCancel: jest.fn(),
				...props,
			} )
		);
	} );
	return {
		container,
		unmount: () =>
			act( () => {
				root.unmount();
				container.remove();
			} ),
	};
};

describe( 'ValidationRulesModal transaction and accessibility', () => {
	test.each( [
		[ 'empty', [] ],
		[ 'populated', [ rule ] ],
		[
			'expanded invalid',
			[
				{
					id: '00000000-0000-4000-8000-000000000015',
					type: 'custom_formula',
					parameters: { formula: '=%value%' },
					messageMode: 'default',
					message: '',
				},
			],
		],
	] )( 'keeps the %s body before a reachable transactional footer', ( label, rules ) => {
		const { container, unmount } = renderModal( { rules } );
		const body = container.querySelector( '.pwforms-validation-modal__body' );
		const footer = container.querySelector(
			'.pwforms-validation-modal__footer'
		);
		expect( body ).not.toBeNull();
		expect( footer ).not.toBeNull();
		expect( body.compareDocumentPosition( footer ) ).toBe(
			Node.DOCUMENT_POSITION_FOLLOWING
		);
		expect(
			Array.from( footer.querySelectorAll( 'button' ) ).map(
				( button ) => button.textContent
			)
		).toEqual( [ 'Cancel', 'Apply' ] );
		unmount();
	} );

	test( 'starts valid cards collapsed and hides parameters and messages', () => {
		const { container, unmount } = renderModal();
		expect( container.querySelector( 'textarea' ) ).toBeNull();
		expect(
			container.querySelector( '[aria-label="Edit Required"]' )
		).not.toBeNull();
		unmount();
	} );

	test( 'Cancel and the modal close button discard an edited draft', () => {
		const onApply = jest.fn();
		const onCancel = jest.fn();
		const { container, unmount } = renderModal( { onApply, onCancel } );
		act( () => {
			container.querySelector( '[aria-label="Edit Required"]' ).click();
		} );
		act( () => {
			const message = container.querySelector( 'textarea' );
			changeTextarea( message, 'Draft only' );
			container.querySelector( '[aria-label="Close modal"]' ).click();
		} );
		expect( onCancel ).toHaveBeenCalledTimes( 1 );
		expect( onApply ).not.toHaveBeenCalled();
		unmount();
	} );

	test( 'Apply commits all draft changes once and exposes keyboard reorder labels', () => {
		const onApply = jest.fn();
		const { container, unmount } = renderModal( { onApply } );
		act( () => {
			container.querySelector( '[aria-label="Edit Required"]' ).click();
		} );
		act( () => {
			const message = container.querySelector( 'textarea' );
			changeTextarea( message, 'Translated custom message' );
		} );
		expect(
			container.querySelector( '[aria-label="Move Required up"]' )
		).toHaveProperty( 'disabled', true );
		expect(
			container.querySelector( '[aria-label="Move Required down"]' )
		).toHaveProperty( 'disabled', true );
		act( () => {
			Array.from( container.querySelectorAll( 'button' ) )
				.find( ( button ) => button.textContent === 'Apply' )
				.click();
		} );
		expect( onApply ).toHaveBeenCalledWith( [
			expect.objectContaining( {
				messageMode: 'custom',
				message: 'Translated custom message',
			} ),
		] );
		unmount();
	} );

	test( 'announces add operations and expands the new rule', () => {
		const { container, unmount } = renderModal();
		act( () => {
			Array.from( container.querySelectorAll( 'button' ) )
				.find( ( button ) => button.textContent === 'Custom formula' )
				.click();
		} );
		expect( mockSpeak ).toHaveBeenCalledWith(
			'Added Custom formula at position 2.',
			'assertive'
		);
		expect(
			container.querySelector( '[aria-label="Validation formula"]' )
		).not.toBeNull();
		unmount();
	} );

	test( 'expands invalid rules and connects errors to their controls', () => {
		const invalidRule = {
			id: '00000000-0000-4000-8000-000000000002',
			type: 'custom_formula',
			parameters: { formula: '=%value%' },
			messageMode: 'default',
			message: '',
		};
		const { container, unmount } = renderModal( {
			rules: [ invalidRule ],
		} );
		const formula = container.querySelector(
			'[aria-label="Validation formula"]'
		);
		expect( formula ).not.toBeNull();
		expect( formula.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( formula.getAttribute( 'aria-describedby' ) ).toBeTruthy();
		expect( container.textContent ).toMatch( /Boolean/ );
		act( () => {
			Array.from( container.querySelectorAll( 'button' ) )
				.find( ( button ) => button.textContent === 'Review first error' )
				.click();
		} );
		expect( document.activeElement ).toBe( formula );
		expect( mockSpeak ).toHaveBeenCalledWith(
			'Moved to the first invalid validation setting.',
			'assertive'
		);
		unmount();
	} );

	test( 'includes Password only in Boolean validation formula choices', () => {
		const blocks = [
			{
				name: 'pwforms/textfield',
				clientId: 'name',
				attributes: {
					inputType: 'text',
					label: 'Name',
					fieldKey: 'name',
				},
				innerBlocks: [],
			},
			{
				name: 'pwforms/textfield',
				clientId: 'secret',
				attributes: {
					inputType: 'password',
					label: 'Password',
					fieldKey: 'password',
				},
				innerBlocks: [],
			},
			{
				name: 'pwforms/textfield',
				clientId: 'field',
				attributes: {
					inputType: 'text',
					label: 'Current',
					fieldKey: 'current',
				},
				innerBlocks: [],
			},
		];
		const formulaRule = {
			id: '00000000-0000-4000-8000-000000000003',
			type: 'custom_formula',
			parameters: { formula: '=true' },
			messageMode: 'default',
			message: '',
		};
		const { container, unmount } = renderModal( {
			blocks,
			rules: [ formulaRule ],
		} );
		act( () => {
			container
				.querySelector( '[aria-label="Edit Custom formula"]' )
				.click();
		} );
		const choices = container.querySelector(
			'[aria-label="Validation formula"]'
		).dataset.choices;
		expect( choices ).toContain( 'name' );
		expect( choices ).toContain( 'password' );
		unmount();

		const temporalRule = {
			id: '00000000-0000-4000-8000-000000000013',
			type: 'minimum_date',
			parameters: { mode: 'formula', formula: '=today()' },
			messageMode: 'default',
			message: '',
		};
		const temporal = renderModal( {
			blocks: blocks.map( ( block ) =>
				block.clientId === 'field'
					? {
							...block,
							attributes: {
								...block.attributes,
								inputType: 'date',
							},
					  }
					: block
			),
			fieldType: 'date',
			rules: [ temporalRule ],
		} );
		act( () => {
			temporal.container
				.querySelector( '[aria-label="Edit Minimum date"]' )
				?.click();
		} );
		const temporalChoices = temporal.container.querySelector(
			'[aria-label="Date formula"]'
		).dataset.choices;
		expect( temporalChoices ).toContain( 'name' );
		expect( temporalChoices ).not.toContain( 'password' );
		temporal.unmount();
	} );

	test( 'focuses the invalid fixed bound instead of its valid mode selector', () => {
		const dateRule = {
			id: '00000000-0000-4000-8000-000000000004',
			type: 'minimum_date',
			parameters: { mode: 'fixed', value: '' },
			messageMode: 'default',
			message: '',
		};
		const { container, unmount } = renderModal( {
			fieldType: 'date',
			rules: [ dateRule ],
		} );
		const mode = container.querySelector( '[aria-label="Bound source"]' );
		const value = container.querySelector( '[aria-label="Date"]' );
		expect( mode.id ).toContain( '-mode' );
		expect( mode.tabIndex ).toBe( -1 );
		expect( mode.getAttribute( 'aria-invalid' ) ).toBeNull();
		expect( value.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		act( () => {
			Array.from( container.querySelectorAll( 'button' ) )
				.find( ( button ) => button.textContent === 'Review first error' )
				.click();
		} );
		expect( document.activeElement ).toBe( value );
		unmount();
	} );

	test( 'focuses a missing formula in the active formula branch', () => {
		const dateRule = {
			id: '00000000-0000-4000-8000-000000000006',
			type: 'minimum_date',
			parameters: { mode: 'formula', formula: '' },
			messageMode: 'default',
			message: '',
		};
		const { container, unmount } = renderModal( {
			fieldType: 'date',
			rules: [ dateRule ],
		} );
		const formula = container.querySelector(
			'[aria-label="Date formula"]'
		);
		expect( formula.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		act( () => {
			Array.from( container.querySelectorAll( 'button' ) )
				.find( ( button ) => button.textContent === 'Review first error' )
				.click();
		} );
		expect( document.activeElement ).toBe( formula );
		unmount();
	} );

	test( 'makes an invalid segmented selector an accessible focus target', () => {
		const container = document.createElement( 'div' );
		document.body.appendChild( container );
		const root = createRoot( container );
		act( () => {
			root.render(
				React.createElement( RuleParameters, {
					definition:
						globalThis.pwformsEditorConfig.validationRuleDefinitions.minimum_date,
					rule: {
						id: '00000000-0000-4000-8000-000000000005',
						type: 'minimum_date',
						parameters: { mode: 'unknown' },
					},
					errors: { mode: 'Choose a valid source.' },
					onChange: jest.fn(),
				} )
			);
		} );
		const mode = container.querySelector( '[aria-label="Bound source"]' );
		expect( mode.id ).toContain( '-mode' );
		expect( mode.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( mode.getAttribute( 'aria-describedby' ) ).toBe(
			`${ mode.id }-status`
		);
		expect( mode.tabIndex ).toBe( -1 );
		act( () => root.unmount() );
		container.remove();
	} );
} );

describe( 'ValidationPanel Inspector integration', () => {
	test( 'preserves an unrelated invalid rule while Required is toggled and later repaired', () => {
		const dateRule = {
			id: '00000000-0000-4000-8000-000000000014',
			type: 'minimum_date',
			parameters: { mode: 'fixed', value: '' },
			messageMode: 'default',
			message: '',
		};
		const setAttributes = jest.fn();
		const container = document.createElement( 'div' );
		document.body.appendChild( container );
		const root = createRoot( container );
		const renderPanel = ( validationRules ) => {
			root.render(
				React.createElement( ValidationPanel, {
					attributes: {
						inputType: 'date',
						validationRules,
					},
					clientId: 'field',
					fieldType: 'date',
					setAttributes,
				} )
			);
		};

		act( () => renderPanel( [ dateRule ] ) );
		act( () => {
			container.querySelector( '[aria-label="Required"]' ).click();
		} );
		const afterToggle = setAttributes.mock.calls.at( -1 )[ 0 ]
			.validationRules;
		expect( afterToggle[ 0 ] ).toMatchObject( {
			type: 'required',
			parameters: {},
		} );
		expect( afterToggle[ 1 ] ).toEqual( dateRule );

		act( () => renderPanel( afterToggle ) );
		act( () => {
			Array.from( container.querySelectorAll( 'button' ) )
				.find(
					( button ) =>
						button.textContent === 'Manage validation rules'
				)
				.click();
		} );
		const value = container.querySelector( '[aria-label="Date"]' );
		expect( value.value ).toBe( '' );
		act( () => {
			Object.getOwnPropertyDescriptor(
				HTMLInputElement.prototype,
				'value'
			).set.call( value, '2026-01-01' );
			value.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		act( () => {
			Array.from( container.querySelectorAll( 'button' ) )
				.find( ( button ) => button.textContent === 'Apply' )
				.click();
		} );
		const applied = setAttributes.mock.calls.at( -1 )[ 0 ].validationRules;
		expect( applied ).toHaveLength( 2 );
		expect( applied[ 1 ].parameters ).toEqual( {
			mode: 'fixed',
			value: '2026-01-01',
		} );
		expect( applied[ 0 ].type ).toBe( 'required' );

		act( () => root.unmount() );
		container.remove();
	} );

	test( 'keeps a quick-toggled Required rule valid after the Inspector re-renders', () => {
		const setAttributes = jest.fn();
		const container = document.createElement( 'div' );
		document.body.appendChild( container );
		const root = createRoot( container );
		const renderPanel = ( validationRules ) => {
			root.render(
				React.createElement( ValidationPanel, {
					attributes: { inputType: 'text', validationRules },
					clientId: 'field',
					fieldType: 'text',
					setAttributes,
				} )
			);
		};

		act( () => renderPanel( [] ) );
		act( () => {
			container.querySelector( '[aria-label="Required"]' ).click();
		} );
		const persisted = setAttributes.mock.calls.at( -1 )[ 0 ]
			.validationRules;
		expect( persisted[ 0 ] ).toMatchObject( {
			type: 'required',
			parameters: {},
		} );

		act( () => renderPanel( persisted ) );
		act( () => {
			Array.from( container.querySelectorAll( 'button' ) )
				.find(
					( button ) =>
						button.textContent === 'Manage validation rules'
				)
				.click();
		} );
		const apply = Array.from( container.querySelectorAll( 'button' ) ).find(
			( button ) => button.textContent === 'Apply'
		);
		expect( apply.disabled ).toBe( false );
		expect( container.textContent ).not.toContain(
			'This validation rule is invalid.'
		);

		act( () => root.unmount() );
		container.remove();
	} );

	test( 'keeps invalid authored bounds unchanged and opens their recovery draft', () => {
		const dateRule = {
			id: '00000000-0000-4000-8000-000000000007',
			type: 'minimum_date',
			parameters: { mode: 'fixed', value: '' },
			messageMode: 'default',
			message: '',
		};
		const setAttributes = jest.fn();
		const container = document.createElement( 'div' );
		document.body.appendChild( container );
		const root = createRoot( container );
		act( () => {
			root.render(
				React.createElement( ValidationPanel, {
					attributes: {
						inputType: 'date',
						validationRules: [ dateRule ],
					},
					clientId: 'field',
					fieldType: 'date',
					setAttributes,
				} )
			);
		} );

		expect( setAttributes ).not.toHaveBeenCalled();
		act( () => {
			Array.from( container.querySelectorAll( 'button' ) )
				.find(
					( button ) =>
						button.textContent === 'Manage validation rules'
				)
				.click();
		} );
		const value = container.querySelector( '[aria-label="Date"]' );
		expect( value ).not.toBeNull();
		expect( value.value ).toBe( '' );
		expect( value.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( setAttributes ).not.toHaveBeenCalled();
		act( () => {
			Object.getOwnPropertyDescriptor(
				HTMLInputElement.prototype,
				'value'
			).set.call( value, '2026-01-01' );
			value.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		act( () => {
			Array.from( container.querySelectorAll( 'button' ) )
				.find( ( button ) => button.textContent === 'Apply' )
				.click();
		} );
		expect( setAttributes ).toHaveBeenCalledTimes( 1 );
		expect( setAttributes ).toHaveBeenCalledWith( {
			validationRules: [
				{
					id: dateRule.id,
					type: 'minimum_date',
					parameters: {
						mode: 'fixed',
						value: '2026-01-01',
					},
					messageMode: 'default',
					message: '',
				},
			],
		} );

		act( () => root.unmount() );
		container.remove();
	} );
} );

describe( 'validation parameter controls and saving lock', () => {
	const parameterDefinition = ( type ) => {
		if ( type === 'minimum_length' ) {
			return {
				editor: {
					parameters: [
						{ key: 'length', type: 'number', min: 0, max: 100000 },
					],
				},
				parameterSchema: {
					properties: {
						length: {
							type: 'integer',
							minimum: 0,
							maximum: 100000,
						},
					},
				},
			};
		}
		if ( type === 'minimum_value' ) {
			return {
				editor: { parameters: [ { key: 'value', type: 'text' } ] },
				parameterSchema: { properties: { value: { type: 'string' } } },
			};
		}
		if ( type === 'equals_field' ) {
			return {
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
			};
		}
		if ( type === 'custom_formula' ) {
			return globalThis.pwformsEditorConfig.validationRuleDefinitions
				.custom_formula;
		}
		const kind = type.endsWith( 'date' ) ? 'date' : 'time';
		return {
			editor: {
				parameters: [
					{
						key: 'mode',
						type: 'segmented',
						options: [ 'fixed', 'formula' ],
					},
					{ key: 'value', type: kind },
					{ key: 'formula', type: 'formula' },
				],
			},
			parameterSchema: {
				properties: { mode: { type: 'string' } },
				discriminator: {
					property: 'mode',
					mapping: {
						fixed: { properties: { value: { type: 'string' } } },
						formula: {
							properties: { formula: { type: 'string' } },
						},
					},
				},
			},
		};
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
		const container = document.createElement( 'div' );
		document.body.appendChild( container );
		const root = createRoot( container );
		act( () => {
			root.render(
				React.createElement( RuleParameters, {
					definition: parameterDefinition( type ),
					rule: { type, parameters },
					equalsChoices: [
						{ key: 'name', label: 'Name', pageLabel: 'Page 1' },
					],
					onChange: jest.fn(),
				} )
			);
		} );
		expect(
			container.querySelector( `[aria-label="${ label }"]` )
		).not.toBeNull();
		act( () => root.unmount() );
		container.remove();
	} );

	test( 'locks and unlocks Gutenberg saving as persisted validation becomes valid', () => {
		const invalidRule = {
			id: '00000000-0000-4000-8000-000000000009',
			type: 'custom_formula',
			parameters: { formula: '=%value%' },
			messageMode: 'default',
			message: '',
		};
		const makeField = ( validationRules ) => ( {
			name: 'pwforms/textfield',
			clientId: 'field',
			attributes: { inputType: 'text', label: 'Name', validationRules },
			innerBlocks: [],
		} );
		globalThis.__validationBlocks = [ makeField( [ invalidRule ] ) ];
		const container = document.createElement( 'div' );
		document.body.appendChild( container );
		const root = createRoot( container );
		act( () => root.render( React.createElement( ValidationSavingLock ) ) );
		expect( globalThis.__validationLockPostSaving ).toHaveBeenCalledWith(
			VALIDATION_SAVE_LOCK
		);

		globalThis.__validationBlocks = [
			makeField( [
				{
					...invalidRule,
					parameters: { formula: '=isNotEmpty(%value%)' },
				},
			] ),
		];
		act( () => root.render( React.createElement( ValidationSavingLock ) ) );
		expect( globalThis.__validationUnlockPostSaving ).toHaveBeenCalledWith(
			VALIDATION_SAVE_LOCK
		);
		act( () => root.unmount() );
		container.remove();
	} );

	test( 'announces a live valid Boolean formula result and type', () => {
		const container = document.createElement( 'div' );
		document.body.appendChild( container );
		const root = createRoot( container );
		act( () => {
			root.render(
				React.createElement( RuleParameters, {
					definition: parameterDefinition( 'custom_formula' ),
					rule: {
						id: '00000000-0000-4000-8000-000000000010',
						type: 'custom_formula',
						parameters: { formula: '=true' },
					},
					results: {
						formula: { type: 'boolean', value: true },
					},
					onChange: jest.fn(),
				} )
			);
		} );
		expect( container.textContent ).toContain(
			'Valid Boolean result: true'
		);
		act( () => root.unmount() );
		container.remove();
	} );
} );
