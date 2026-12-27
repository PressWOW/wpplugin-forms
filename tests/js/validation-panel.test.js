const emptySchema = {
	properties: {},
	required: [],
	additionalProperties: false,
};

const DEFINITIONS = {
	required: {
		type: 'required',
		label: 'Required',
		description: 'Require a value.',
		supportedFields: [ 'text', 'email', 'date', 'time', 'number' ],
		singleton: true,
		mandatoryFor: [],
		defaultMessage: 'This field is required.',
		parameterSchema: emptySchema,
		compiler: 'required',
		editor: {
			group: 'standard',
			parameters: [],
		},
	},
	minimum_length: {
		type: 'minimum_length',
		label: 'Minimum length',
		description: 'Require enough characters.',
		supportedFields: [ 'text', 'email' ],
		singleton: true,
		mandatoryFor: [],
		defaultMessage: 'This value is too short.',
		compiler: 'minimum_length',
		parameterSchema: {
			properties: {
				length: {
					type: 'integer',
					coerce: 'digit_string',
					minimum: 0,
					maximum: 100000,
				},
			},
			required: [ 'length' ],
			additionalProperties: false,
		},
		editor: {
			group: 'standard',
			parameters: [
				{ key: 'length', type: 'number', min: 0, max: 100000 },
			],
		},
	},
	equals_field: {
		type: 'equals_field',
		label: 'Equals another field',
		description: 'Compare values.',
		supportedFields: [ 'text', 'email' ],
		singleton: true,
		mandatoryFor: [],
		defaultMessage: 'This value does not match.',
		compiler: 'equals_field',
		parameterSchema: {
			properties: {
				fieldKey: { type: 'string', trim: true, format: 'key' },
				caseInsensitive: { type: 'boolean', default: false },
			},
			required: [ 'fieldKey' ],
			additionalProperties: false,
		},
		editor: {
			group: 'standard',
			parameters: [
				{ key: 'fieldKey', type: 'field' },
				{ key: 'caseInsensitive', type: 'toggle' },
			],
		},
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
			parameters: [ { key: 'formula', type: 'formula' } ],
		},
	},
	email_format: {
		type: 'email_format',
		label: 'Email format',
		description: 'Required for Email.',
		supportedFields: [ 'email' ],
		singleton: true,
		mandatoryFor: [ 'email' ],
		defaultMessage: 'Enter a valid email address.',
		compiler: 'email_format',
		parameterSchema: emptySchema,
		editor: { group: 'mandatory', parameters: [] },
	},
	phone_format: {
		type: 'phone_format',
		label: 'Phone format',
		description: 'Required for Phone.',
		supportedFields: [ 'tel' ],
		singleton: true,
		mandatoryFor: [ 'tel' ],
		defaultMessage: 'Enter a valid phone number.',
		compiler: 'phone_format',
		parameterSchema: emptySchema,
		editor: { group: 'mandatory', parameters: [] },
	},
};

globalThis.pwformsEditorConfig = { validationRuleDefinitions: DEFINITIONS };

import {
	addValidationRule,
	cloneValidationDraft,
	commitValidationDraft,
	getAddableValidationDefinitions,
	getEqualsFieldChoices,
	getValidationSummary,
	moveValidationRule,
	removeValidationRule,
	synchronizeRequiredWithinLimit,
	updateValidationRule,
} from '../../src/js/editor/validation/validation-model';
import {
	compareCanonicalValidationNumbers,
	hasInvalidEditorValidation,
	validateValidationRules,
} from '../../src/js/editor/validation/validation-diagnostics';

const idFactory = ( () => {
	let index = 0;
	return () =>
		`00000000-0000-4000-8000-${ String( ++index ).padStart( 12, '0' ) }`;
} )();

describe( 'validation editor model', () => {
	test.each( [ 'email', 'tel' ] )(
		'allows unselected %s fields without persisted mandatory rules',
		( inputType ) => {
			for ( const attributes of [
				{ inputType },
				{ inputType, validationRules: [] },
			] ) {
				const blocks = [
					{
						name: 'pwforms/textfield',
						clientId: 'unselected-field',
						attributes,
						innerBlocks: [],
					},
				];
				const before = JSON.stringify( blocks );
				expect( hasInvalidEditorValidation( blocks, DEFINITIONS ) ).toBe(
					false
				);
				expect( JSON.stringify( blocks ) ).toBe( before );
			}
		}
	);

	test( 'accepts authored rules with implicit formats while retaining invalid-rule locks', () => {
		const required = {
			id: idFactory(),
			type: 'required',
			parameters: {},
			messageMode: 'default',
			message: '',
		};
		const context = { fieldType: 'email', definitions: DEFINITIONS };
		expect( validateValidationRules( [ required ], context ).isValid ).toBe(
			true
		);
		for ( const rules of [
			[ { ...required, id: 'malformed' } ],
			[ { ...required, type: 'unknown_rule' } ],
			[ { ...required, parameters: [ 'invalid' ] } ],
			[
				{
					...required,
					type: 'minimum_length',
					parameters: { length: -1 },
				},
			],
			[ required, required ],
			[ required, { ...required, id: idFactory() } ],
		] ) {
			expect( validateValidationRules( rules, context ).isValid ).toBe(
				false
			);
		}
	} );

	test( 'counts implicit mandatory formats toward the 20-rule limit', () => {
		const definitions = {
			...DEFINITIONS,
			custom_formula: {
				...DEFINITIONS.custom_formula,
				supportedFields: [ 'text', 'email' ],
			},
		};
		const rules = Array.from( { length: 20 }, () => ( {
			id: idFactory(),
			type: 'custom_formula',
			parameters: { formula: '=isNotEmpty(%value%)' },
			messageMode: 'default',
			message: '',
		} ) );
		const context = { fieldType: 'email', definitions };
		expect(
			validateValidationRules( rules.slice( 0, 19 ), context ).isValid
		).toBe( true );
		expect( validateValidationRules( rules, context ).isValid ).toBe( false );
	} );

	test( 'keeps PHP-localized parameterless rules valid across draft cloning and commit', () => {
		const localizedDefinitions = {
			required: {
				...DEFINITIONS.required,
				parameterSchema: {
					properties: [],
					required: [],
					additionalProperties: false,
				},
			},
		};
		const authored = [
			{
				id: '00000000-0000-4000-8000-000000000099',
				type: 'required',
				parameters: {},
				messageMode: 'default',
				message: '',
			},
		];

		const draft = cloneValidationDraft(
			{ inputType: 'text', validationRules: authored },
			localizedDefinitions
		);
		const committed = commitValidationDraft(
			draft,
			'text',
			localizedDefinitions
		);

		expect( draft[ 0 ] ).toMatchObject( {
			compiler: 'required',
			parameters: {},
		} );
		expect( draft[ 0 ].invalid ).toBeUndefined();
		expect( committed ).toEqual( authored );
	} );

	test( 'preserves Register User ownership across validation editing', () => {
		const authored = [
			{
				id: '00000000-0000-4000-8000-000000000098',
				type: 'required',
				parameters: {},
				messageMode: 'default',
				message: '',
				managedBy: 'register_user',
			},
		];
		const draft = cloneValidationDraft(
			{ inputType: 'text', validationRules: authored },
			DEFINITIONS
		);
		const committed = commitValidationDraft(
			draft,
			'text',
			DEFINITIONS
		);

		expect( committed ).toEqual( authored );
	} );

	test( 'heals mandatory rules without disturbing authored order or duplicate custom rules', () => {
		const authored = [
			{
				id: idFactory(),
				type: 'custom_formula',
				parameters: { formula: '=true' },
				messageMode: 'default',
				message: '',
			},
			{
				id: idFactory(),
				type: 'custom_formula',
				parameters: { formula: '=false' },
				messageMode: 'custom',
				message: 'Second',
			},
		];
		const draft = cloneValidationDraft(
			{ inputType: 'email', validationRules: authored },
			DEFINITIONS
		);

		expect( draft.map( ( rule ) => rule.type ) ).toEqual( [
			'email_format',
			'custom_formula',
			'custom_formula',
		] );
		expect( draft[ 0 ] ).toMatchObject( {
			id: 'mandatory-email-format',
			mandatory: true,
		} );
	} );

	test( 'adds, updates, reorders and removes rules immutably while preserving duplicate custom types', () => {
		let rules = [];
		rules = addValidationRule(
			rules,
			'custom_formula',
			DEFINITIONS,
			idFactory
		);
		rules = addValidationRule(
			rules,
			'custom_formula',
			DEFINITIONS,
			idFactory
		);
		rules = updateValidationRule( rules, rules[ 1 ].id, {
			parameters: { formula: '=true' },
			messageMode: 'custom',
			message: '<b>Keep me</b>',
		} );
		const moved = moveValidationRule( rules, 1, 0 );
		const removed = removeValidationRule( moved, moved[ 1 ].id );

		expect( rules ).toHaveLength( 2 );
		expect( moved[ 0 ].message ).toBe( '<b>Keep me</b>' );
		expect( removed ).toHaveLength( 1 );
		expect( rules[ 0 ] ).not.toBe( moved[ 0 ] );
	} );

	test( 'locks mandatory removal and enforces singleton and 20-rule cap', () => {
		const mandatory = {
			id: 'mandatory-email-format',
			type: 'email_format',
			mandatory: true,
		};
		expect( removeValidationRule( [ mandatory ], mandatory.id ) ).toEqual( [
			mandatory,
		] );

		let rules = addValidationRule( [], 'required', DEFINITIONS, idFactory );
		expect(
			addValidationRule( rules, 'required', DEFINITIONS, idFactory )
		).toBe( rules );
		for ( let index = 0; index < 19; index++ ) {
			rules = addValidationRule(
				rules,
				'custom_formula',
				DEFINITIONS,
				idFactory
			);
		}
		expect( rules ).toHaveLength( 20 );
		expect(
			addValidationRule( rules, 'custom_formula', DEFINITIONS, idFactory )
		).toBe( rules );
		const fullWithoutRequired = rules.map( ( item, index ) => ( {
			...item,
			type: 'custom_formula',
			id: `10000000-0000-4000-8000-${ String( index ).padStart(
				12,
				'0'
			) }`,
		} ) );
		expect(
			synchronizeRequiredWithinLimit( fullWithoutRequired, true )
		).toBe( fullWithoutRequired );
	} );

	test( 'groups only field-supported add choices and omits used singletons', () => {
		const groups = getAddableValidationDefinitions(
			'text',
			[ { type: 'minimum_length' } ],
			DEFINITIONS
		);
		expect( groups.standard.map( ( item ) => item.type ) ).toEqual( [
			'required',
			'equals_field',
		] );
		expect( groups.custom.map( ( item ) => item.type ) ).toEqual( [
			'custom_formula',
		] );
		expect( groups.fieldSpecific ).toEqual( [] );
	} );

	test( 'equals targets include previous and current pages in any order, never self or later pages', () => {
		const blocks = [
			{
				name: 'pwforms/page',
				clientId: 'page-a',
				innerBlocks: [
					{
						name: 'pwforms/textfield',
						clientId: 'previous',
						attributes: {
							label: 'Account email',
							inputType: 'email',
							fieldKey: 'account-email',
						},
						innerBlocks: [],
					},
				],
			},
			{
				name: 'pwforms/page',
				clientId: 'page-b',
				innerBlocks: [
					{
						name: 'pwforms/textfield',
						clientId: 'current',
						attributes: {
							label: 'Confirm email',
							inputType: 'text',
							fieldKey: 'confirm-email',
						},
						innerBlocks: [],
					},
					{
						name: 'pwforms/textfield',
						clientId: 'later-same-page',
						attributes: {
							label: 'Nickname',
							inputType: 'text',
							fieldKey: 'nickname',
						},
						innerBlocks: [],
					},
				],
			},
			{
				name: 'pwforms/page',
				clientId: 'page-c',
				innerBlocks: [
					{
						name: 'pwforms/textfield',
						clientId: 'later-page',
						attributes: {
							label: 'Later',
							inputType: 'text',
							fieldKey: 'later',
						},
						innerBlocks: [],
					},
				],
			},
		];
		const choices = getEqualsFieldChoices( blocks, 'current' );
		expect( choices.map( ( choice ) => choice.key ) ).toEqual( [
			'account-email',
			'nickname',
		] );
		expect( choices.map( ( choice ) => choice.pageLabel ) ).toEqual( [
			'Page 1',
			'Page 2',
		] );
	} );

	test( 'validates parameters, references, strict Boolean formulas, ranges, and custom messages', () => {
		const descriptors = [
			{
				key: 'name',
				label: 'Name',
				clientId: 'name',
				index: 0,
				pageIndex: 0,
			},
			{
				key: 'confirm',
				label: 'Confirm',
				clientId: 'confirm',
				index: 1,
				pageIndex: 0,
			},
		];
		const invalid = validateValidationRules(
			[
				{
					id: idFactory(),
					type: 'minimum_length',
					parameters: { length: 0 },
					messageMode: 'custom',
					message: '',
				},
				{
					id: idFactory(),
					type: 'equals_field',
					parameters: { fieldKey: 'missing', caseInsensitive: false },
					messageMode: 'default',
					message: '',
				},
				{
					id: idFactory(),
					type: 'custom_formula',
					parameters: { formula: '=%value%' },
					messageMode: 'custom',
					message: 'x'.repeat( 501 ),
				},
			],
			{
				fieldType: 'text',
				descriptors,
				currentClientId: 'confirm',
				definitions: DEFINITIONS,
			}
		);

		expect( invalid.isValid ).toBe( false );
		expect( invalid.rules[ 0 ].parameters.length ).toBeUndefined();
		expect( invalid.rules[ 1 ].parameters.fieldKey ).toMatch(
			/available field/i
		);
		expect( invalid.rules[ 2 ].parameters.formula ).toMatch( /Boolean/i );
		expect( invalid.rules[ 2 ].message ).toMatch( /500/ );

		const reversed = validateValidationRules(
			[
				{
					id: idFactory(),
					type: 'minimum_value',
					parameters: { value: '10' },
					messageMode: 'default',
					message: '',
				},
				{
					id: idFactory(),
					type: 'maximum_value',
					parameters: { value: '2' },
					messageMode: 'default',
					message: '',
				},
			],
			{
				fieldType: 'number',
				descriptors,
				currentClientId: 'confirm',
				definitions: {
					...DEFINITIONS,
					minimum_value: {
						type: 'minimum_value',
						supportedFields: [ 'number' ],
						singleton: true,
						mandatoryFor: [],
						compiler: 'minimum_value',
						parameterSchema: {
							properties: {
								value: {
									type: 'string',
									trim: true,
									format: 'canonical_decimal',
								},
							},
							required: [ 'value' ],
							additionalProperties: false,
						},
						editor: {
							parameters: [ { key: 'value', type: 'text' } ],
						},
					},
					maximum_value: {
						type: 'maximum_value',
						supportedFields: [ 'number' ],
						singleton: true,
						mandatoryFor: [],
						compiler: 'maximum_value',
						parameterSchema: {
							properties: {
								value: {
									type: 'string',
									trim: true,
									format: 'canonical_decimal',
								},
							},
							required: [ 'value' ],
							additionalProperties: false,
						},
						editor: {
							parameters: [ { key: 'value', type: 'text' } ],
						},
					},
				},
			}
		);
		expect( reversed.rules[ 1 ].parameters.value ).toMatch( /maximum/i );
	} );

	test( 'uses schema normalization for IDs, exact coercion, and extension parameters', () => {
		const extensionDefinitions = {
			...DEFINITIONS,
			extension_limit: {
				type: 'extension_limit',
				label: 'Extension limit',
				supportedFields: [ 'text' ],
				singleton: false,
				mandatoryFor: [],
				compiler: 'extension_limit',
				defaultMessage: 'Extension invalid.',
				parameterSchema: {
					properties: {
						amount: {
							type: 'integer',
							coerce: 'digit_string',
							minimum: 0,
							maximum: 9,
						},
					},
					required: [ 'amount' ],
					additionalProperties: false,
				},
				editor: {
					group: 'field-specific',
					parameters: [
						{ key: 'amount', type: 'number', min: 0, max: 9 },
					],
				},
			},
		};
		const duplicateId = idFactory();
		const rules = [
			{
				id: 'bad-id',
				type: 'minimum_length',
				parameters: { length: '1e2' },
				messageMode: 'default',
				message: '',
			},
			{
				id: duplicateId,
				type: 'extension_limit',
				parameters: { amount: '0', ignored: true },
				messageMode: 'default',
				message: '',
			},
			{
				id: duplicateId,
				type: 'extension_limit',
				parameters: { amount: '2' },
				messageMode: 'default',
				message: '',
			},
		];
		const diagnostics = validateValidationRules( rules, {
			fieldType: 'text',
			definitions: extensionDefinitions,
			descriptors: [],
			currentClientId: 'current',
		} );

		expect( diagnostics.isValid ).toBe( false );
		expect( diagnostics.rules[ 0 ].general ).toMatch( /invalid/i );
		expect( diagnostics.rules[ 1 ].general ).toBe( '' );
		expect( diagnostics.rules[ 2 ].general ).toMatch( /invalid/i );
		const healed = cloneValidationDraft(
			{ inputType: 'text', validationRules: rules },
			extensionDefinitions
		);
		expect( healed[ 0 ] ).toMatchObject( {
			invalid: true,
			compiler: 'invalid',
		} );
		expect( healed[ 1 ].parameters ).toEqual( { amount: 0 } );
	} );

	test( 'creates extension rule defaults from editor and schema metadata', () => {
		const definitions = {
			extension: {
				type: 'extension',
				supportedFields: [ 'text' ],
				singleton: false,
				mandatoryFor: [],
				parameterSchema: {
					properties: {
						count: {
							type: 'integer',
							coerce: 'digit_string',
							minimum: 0,
							maximum: 10,
						},
						enabled: { type: 'boolean', default: true },
					},
					required: [ 'count' ],
					additionalProperties: false,
				},
				editor: {
					group: 'custom',
					parameters: [
						{ key: 'count', type: 'number' },
						{ key: 'enabled', type: 'toggle' },
					],
				},
			},
		};
		const added = addValidationRule(
			[],
			'extension',
			definitions,
			idFactory
		);
		expect( added[ 0 ].parameters ).toEqual( {
			count: '0',
			enabled: true,
		} );
	} );

	test( 'resolves formula date bounds deterministically while allowing overnight time bounds', () => {
		const temporal = ( type, kind ) => ( {
			type,
			supportedFields: [ kind ],
			singleton: true,
			mandatoryFor: [],
			compiler: type,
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
									format: kind,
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
					{
						key: 'mode',
						type: 'segmented',
						options: [ 'fixed', 'formula' ],
					},
					{ key: 'value', type: kind },
					{ key: 'formula', type: 'formula' },
				],
			},
		} );
		const definitions = {
			minimum_date: temporal( 'minimum_date', 'date' ),
			maximum_date: temporal( 'maximum_date', 'date' ),
			minimum_time: temporal( 'minimum_time', 'time' ),
			maximum_time: temporal( 'maximum_time', 'time' ),
		};
		const rule = ( type, formula ) => ( {
			id: idFactory(),
			type,
			parameters: { mode: 'formula', formula },
			messageMode: 'default',
			message: '',
		} );
		const dates = validateValidationRules(
			[
				rule( 'minimum_date', "='2026-01-03'" ),
				rule( 'maximum_date', '=today()' ),
			],
			{
				fieldType: 'date',
				definitions,
				descriptors: [],
				currentClientId: 'date',
			}
		);
		expect( dates.rules[ 1 ].parameters.formula ).toMatch( /maximum/i );
		const times = validateValidationRules(
			[
				rule( 'minimum_time', "='22:00'" ),
				rule( 'maximum_time', "='06:00'" ),
			],
			{
				fieldType: 'time',
				definitions,
				descriptors: [],
				currentClientId: 'time',
			}
		);
		expect( times.isValid ).toBe( true );
	} );

	test( 'compares canonical numeric bounds without IEEE-754 precision loss', () => {
		expect(
			compareCanonicalValidationNumbers(
				'9007199254740993',
				'9007199254740992'
			)
		).toBe( 1 );
		expect(
			compareCanonicalValidationNumbers(
				'0.9007199254740993',
				'0.9007199254740992'
			)
		).toBe( 1 );

		const definition = ( type ) => ( {
			type,
			supportedFields: [ 'number' ],
			singleton: true,
			mandatoryFor: [],
			compiler: type,
			parameterSchema: {
				properties: {
					value: {
						type: 'string',
						trim: true,
						format: 'canonical_decimal',
					},
				},
				required: [ 'value' ],
				additionalProperties: false,
			},
			editor: { parameters: [ { key: 'value', type: 'text' } ] },
		} );
		const definitions = {
			minimum_value: definition( 'minimum_value' ),
			maximum_value: definition( 'maximum_value' ),
		};
		const diagnose = ( minimum, maximum ) =>
			validateValidationRules(
				[
					{ id: idFactory(), type: 'minimum_value', parameters: { value: minimum }, messageMode: 'default', message: '' },
					{ id: idFactory(), type: 'maximum_value', parameters: { value: maximum }, messageMode: 'default', message: '' },
				],
				{ fieldType: 'number', definitions }
			);

		expect(
			diagnose( '999999999999999', '999999999999998' ).rules[ 1 ]
				.parameters.value
		).toMatch( /maximum/i );
		expect(
			diagnose( '99999999999999.9', '99999999999999.8' ).rules[ 1 ]
				.parameters.value
		).toMatch( /maximum/i );
	} );

	test( 'commits a sanitized deep copy and reports synchronized summary state', () => {
		const rules = [
			{
				id: idFactory(),
				type: 'required',
				parameters: {},
				messageMode: 'default',
				message: '',
			},
			{
				id: idFactory(),
				type: 'custom_formula',
				parameters: { formula: '=true' },
				messageMode: 'custom',
				message: ' <strong>Custom</strong> ',
			},
		];
		const committed = commitValidationDraft( rules );
		expect( committed[ 1 ].message ).toBe( 'Custom' );
		expect( committed ).not.toBe( rules );
		expect( getValidationSummary( committed ) ).toEqual( {
			additional: 2,
			customizedMessages: 1,
			mandatory: 0,
			required: true,
			total: 2,
		} );
	} );

	test( 'drives the save-lock signal from invalid formulas and clears after correction or removal', () => {
		const invalidRule = {
			id: idFactory(),
			type: 'custom_formula',
			parameters: { formula: '=%value%' },
			messageMode: 'default',
			message: '',
		};
		const field = ( validationRules ) => ( {
			name: 'pwforms/textfield',
			clientId: 'field',
			attributes: {
				inputType: 'text',
				label: 'Name',
				fieldKey: 'name',
				validationRules,
			},
			innerBlocks: [],
		} );

		expect(
			hasInvalidEditorValidation(
				[ field( [ invalidRule ] ) ],
				DEFINITIONS
			)
		).toBe( true );
		expect(
			hasInvalidEditorValidation(
				[
					field( [
						{
							...invalidRule,
							parameters: {
								formula: '=isNotEmpty(%value%)',
							},
						},
					] ),
				],
				DEFINITIONS
			)
		).toBe( false );
		expect( hasInvalidEditorValidation( [], DEFINITIONS ) ).toBe( false );
	} );

	test( 'locks transient copied authored rule UUIDs across fields but ignores field-local mandatory IDs', () => {
		const authored = {
			id: idFactory(),
			type: 'required',
			parameters: {},
			messageMode: 'default',
			message: '',
		};
		const field = ( clientId, validationRules, inputType = 'text' ) => ( {
			name: 'pwforms/textfield',
			clientId,
			attributes: { inputType, label: clientId, validationRules },
			innerBlocks: [],
		} );

		expect(
			hasInvalidEditorValidation(
				[
					field( 'first', [ authored ] ),
					field( 'copy', [ authored ] ),
				],
				DEFINITIONS
			)
		).toBe( true );
		expect(
			hasInvalidEditorValidation(
				[
					field( 'first', [ authored ] ),
					field( 'second', [ { ...authored, id: idFactory() } ] ),
				],
				DEFINITIONS
			)
		).toBe( false );
		expect(
			hasInvalidEditorValidation(
				[
					field(
						'first',
						[
							{
								...authored,
								id: 'mandatory-email-format',
								type: 'email_format',
							},
						],
						'email'
					),
					field(
						'second',
						[
							{
								...authored,
								id: 'mandatory-email-format',
								type: 'email_format',
							},
						],
						'email'
					),
				],
				DEFINITIONS
			)
		).toBe( false );
	} );

	test( 'allows preceding Password dependencies for Boolean validation formulas only', () => {
		const formulaRule = {
			id: idFactory(),
			type: 'custom_formula',
			parameters: { formula: '=isNotEmpty(%Password%)' },
			messageMode: 'default',
			message: '',
		};
		const diagnostics = validateValidationRules( [ formulaRule ], {
			fieldType: 'text',
			definitions: DEFINITIONS,
			descriptors: [
				{
					clientId: 'password',
					inputType: 'password',
					key: 'password',
					label: 'Password',
				},
				{
					clientId: 'current',
					inputType: 'text',
					key: 'current',
					label: 'Current',
				},
			],
			currentClientId: 'current',
		} );
		expect( diagnostics.isValid ).toBe( true );
		expect( diagnostics.rules[ 0 ].parameters ).toEqual( {} );

		const temporalRule = {
			id: idFactory(),
			type: 'minimum_date',
			parameters: {
				mode: 'formula',
				formula: '=%Password%',
			},
			messageMode: 'default',
			message: '',
		};
		const temporalDefinition = {
			type: 'minimum_date',
			supportedFields: [ 'date' ],
			singleton: true,
			mandatoryFor: [],
			compiler: 'minimum_date',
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
				parameters: [
					{
						key: 'mode',
						type: 'segmented',
						options: [ 'fixed', 'formula' ],
					},
					{ key: 'value', type: 'date' },
					{ key: 'formula', type: 'formula' },
				],
			},
		};
		const temporal = validateValidationRules( [ temporalRule ], {
			fieldType: 'date',
			definitions: { minimum_date: temporalDefinition },
			descriptors: [
				{
					clientId: 'password',
					inputType: 'password',
					key: 'password',
					label: 'Password',
				},
				{
					clientId: 'current',
					inputType: 'date',
					key: 'current',
					label: 'Current',
				},
			],
			currentClientId: 'current',
		} );
		expect( temporal.rules[ 0 ].parameters.formula ).toMatch(
			/non-password/i
		);
	} );
} );
