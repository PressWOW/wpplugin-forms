const {
	makeFieldBlock,
	makePageBlock,
} = require( './helpers/editor-fixtures' );

const emptySchema = {
	properties: {},
	required: [],
	additionalProperties: false,
};
const strProp = ( extra ) => ( { type: 'string', trim: true, ...extra } );
const intProp = ( min, max ) => ( {
	type: 'integer',
	coerce: 'digit_string',
	minimum: min,
	maximum: max,
} );
const formulaProp = strProp( { minCodePoints: 2, maxCodePoints: 4096 } );

const ruleDef = ( type, extra = {} ) => ( {
	type,
	label: type,
	supportedFields: [ 'text', 'email' ],
	singleton: true,
	mandatoryFor: [],
	defaultMessage: 'Invalid.',
	compiler: type,
	parameterSchema: emptySchema,
	editor: { group: 'standard', parameters: [] },
	...extra,
} );

const decimalDef = ( type ) =>
	ruleDef( type, {
		supportedFields: [ 'number' ],
		parameterSchema: {
			properties: { value: strProp( { format: 'canonical_decimal' } ) },
			required: [ 'value' ],
			additionalProperties: false,
		},
		editor: { parameters: [ { key: 'value', type: 'text' } ] },
	} );

const temporalDef = ( type, kind ) =>
	ruleDef( type, {
		supportedFields: [ kind ],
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
						properties: { value: strProp( { format: kind } ) },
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

const DEFINITIONS = {
	required: ruleDef( 'required', {
		supportedFields: [ 'text', 'email', 'date', 'time', 'number' ],
	} ),
	minimum_length: ruleDef( 'minimum_length', {
		parameterSchema: {
			properties: { length: intProp( 0, 100000 ) },
			required: [ 'length' ],
			additionalProperties: false,
		},
		editor: {
			group: 'standard',
			parameters: [
				{ key: 'length', type: 'number', min: 0, max: 100000 },
			],
		},
	} ),
	equals_field: ruleDef( 'equals_field', {
		parameterSchema: {
			properties: {
				fieldKey: strProp( { format: 'key' } ),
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
	} ),
	custom_formula: ruleDef( 'custom_formula', {
		supportedFields: [ 'text' ],
		singleton: false,
		parameterSchema: {
			properties: { formula: formulaProp },
			required: [ 'formula' ],
			additionalProperties: false,
		},
		editor: {
			group: 'custom',
			parameters: [ { key: 'formula', type: 'formula' } ],
		},
	} ),
	email_format: ruleDef( 'email_format', {
		supportedFields: [ 'email' ],
		mandatoryFor: [ 'email' ],
		editor: { group: 'mandatory', parameters: [] },
	} ),
	phone_format: ruleDef( 'phone_format', {
		supportedFields: [ 'tel' ],
		mandatoryFor: [ 'tel' ],
		editor: { group: 'mandatory', parameters: [] },
	} ),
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

let seq = 0;
const uid = () =>
	`00000000-0000-4000-8000-${ String( ++seq ).padStart( 12, '0' ) }`;
const rule = ( type, parameters = {}, extra = {} ) => ( {
	id: uid(),
	type,
	parameters,
	messageMode: 'default',
	message: '',
	...extra,
} );
const formulaRule = ( formula, extra ) =>
	rule( 'custom_formula', { formula }, extra );
const field = ( clientId, validationRules, extra = {} ) =>
	makeFieldBlock( 'pwforms/textfield', {
		clientId,
		inputType: 'text',
		label: clientId,
		fieldKey: clientId,
		...( validationRules !== undefined ? { validationRules } : {} ),
		...extra,
	} );

describe( 'validation editor model', () => {
	test.each( [
		[ 'email', undefined ],
		[ 'email', [] ],
		[ 'tel', undefined ],
		[ 'tel', [] ],
	] )(
		'allows unselected %s fields without mandatory rules',
		( inputType, rules ) => {
			const blocks = [ field( 'unselected', rules, { inputType } ) ];
			const before = JSON.stringify( blocks );
			expect( hasInvalidEditorValidation( blocks, DEFINITIONS ) ).toBe(
				false
			);
			expect( JSON.stringify( blocks ) ).toBe( before );
		}
	);

	test( 'accepts authored rules with implicit mandatory formats', () => {
		const ctx = { fieldType: 'email', definitions: DEFINITIONS };
		expect(
			validateValidationRules( [ rule( 'required' ) ], ctx ).isValid
		).toBe( true );
	} );

	test.each( [
		[ 'malformed id', () => [ rule( 'required', {}, { id: 'bad' } ) ] ],
		[ 'unknown rule type', () => [ rule( 'unknown_rule' ) ] ],
		[ 'non-object parameters', () => [ rule( 'required', [ 'bad' ] ) ] ],
		[
			'out-of-range length',
			() => [ rule( 'minimum_length', { length: -1 } ) ],
		],
		[
			'duplicate rule id',
			() => {
				const r = rule( 'required' );
				return [ r, r ];
			},
		],
		[
			'duplicate singleton',
			() => [ rule( 'required' ), rule( 'required' ) ],
		],
	] )( 'rejects invalid rule configuration: %s', ( _label, build ) => {
		const ctx = { fieldType: 'email', definitions: DEFINITIONS };
		expect( validateValidationRules( build(), ctx ).isValid ).toBe( false );
	} );

	test( 'counts implicit mandatory formats toward the 20-rule limit', () => {
		const definitions = {
			...DEFINITIONS,
			custom_formula: {
				...DEFINITIONS.custom_formula,
				supportedFields: [ 'text', 'email' ],
			},
		};
		const rules = Array.from( { length: 20 }, () =>
			formulaRule( '=isNotEmpty(%value%)' )
		);
		const ctx = { fieldType: 'email', definitions };
		expect(
			validateValidationRules( rules.slice( 0, 19 ), ctx ).isValid
		).toBe( true );
		expect( validateValidationRules( rules, ctx ).isValid ).toBe( false );
	} );

	test( 'keeps PHP-localized parameterless rules valid and preserves Register User ownership', () => {
		const localized = {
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
			rule( 'required', {}, { managedBy: 'register_user' } ),
		];
		const draft = cloneValidationDraft(
			{ inputType: 'text', validationRules: authored },
			localized
		);

		expect( draft[ 0 ] ).toMatchObject( {
			compiler: 'required',
			parameters: {},
		} );
		expect( draft[ 0 ].invalid ).toBeUndefined();
		expect( commitValidationDraft( draft, 'text', localized ) ).toEqual(
			authored
		);
	} );

	test( 'heals mandatory rules without disturbing authored order or duplicate custom rules', () => {
		const authored = [
			formulaRule( '=true' ),
			formulaRule( '=false', {
				messageMode: 'custom',
				message: 'Second',
			} ),
		];
		const draft = cloneValidationDraft(
			{ inputType: 'email', validationRules: authored },
			DEFINITIONS
		);

		expect( draft.map( ( r ) => r.type ) ).toEqual( [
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
		let rules = addValidationRule( [], 'custom_formula', DEFINITIONS, uid );
		rules = addValidationRule( rules, 'custom_formula', DEFINITIONS, uid );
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

		let rules = addValidationRule( [], 'required', DEFINITIONS, uid );
		expect( addValidationRule( rules, 'required', DEFINITIONS, uid ) ).toBe(
			rules
		);
		for ( let i = 0; i < 19; i++ ) {
			rules = addValidationRule(
				rules,
				'custom_formula',
				DEFINITIONS,
				uid
			);
		}
		expect( rules ).toHaveLength( 20 );
		expect(
			addValidationRule( rules, 'custom_formula', DEFINITIONS, uid )
		).toBe( rules );

		const fullCustom = rules.map( ( r ) => ( {
			...r,
			type: 'custom_formula',
			id: uid(),
		} ) );
		expect( synchronizeRequiredWithinLimit( fullCustom, true ) ).toBe(
			fullCustom
		);
	} );

	test( 'groups only field-supported add choices and omits used singletons', () => {
		const groups = getAddableValidationDefinitions(
			'text',
			[ { type: 'minimum_length' } ],
			DEFINITIONS
		);
		expect( groups.standard.map( ( i ) => i.type ) ).toEqual( [
			'required',
			'equals_field',
		] );
		expect( groups.custom.map( ( i ) => i.type ) ).toEqual( [
			'custom_formula',
		] );
		expect( groups.fieldSpecific ).toEqual( [] );
	} );

	test( 'equals targets include previous and current pages in any order, never self or later pages', () => {
		const blocks = [
			makePageBlock(
				[
					field( 'prev', undefined, {
						inputType: 'email',
						fieldKey: 'acct-email',
					} ),
				],
				{ clientId: 'page-a' }
			),
			makePageBlock(
				[
					field( 'current', undefined, {
						fieldKey: 'confirm-email',
					} ),
					field( 'same-page', undefined, { fieldKey: 'nickname' } ),
				],
				{ clientId: 'page-b' }
			),
			makePageBlock(
				[ field( 'later', undefined, { fieldKey: 'later' } ) ],
				{
					clientId: 'page-c',
				}
			),
		];
		const choices = getEqualsFieldChoices( blocks, 'current' );
		expect( choices.map( ( c ) => c.key ) ).toEqual( [
			'acct-email',
			'nickname',
		] );
		expect( choices.map( ( c ) => c.pageIndex ) ).toEqual( [ 0, 1 ] );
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
				rule(
					'minimum_length',
					{ length: 0 },
					{ messageMode: 'custom' }
				),
				rule( 'equals_field', {
					fieldKey: 'missing',
					caseInsensitive: false,
				} ),
				formulaRule( '=%value%', {
					messageMode: 'custom',
					message: 'x'.repeat( 501 ),
				} ),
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
		expect( invalid.rules[ 1 ].parameters.fieldKey ).toBeTruthy();
		expect( invalid.rules[ 2 ].parameters.formula ).toBeTruthy();
		expect( invalid.rules[ 2 ].message ).toBeTruthy();

		const reversed = validateValidationRules(
			[
				rule( 'minimum_value', { value: '10' } ),
				rule( 'maximum_value', { value: '2' } ),
			],
			{
				fieldType: 'number',
				descriptors,
				currentClientId: 'confirm',
				definitions: {
					...DEFINITIONS,
					minimum_value: decimalDef( 'minimum_value' ),
					maximum_value: decimalDef( 'maximum_value' ),
				},
			}
		);
		expect( reversed.isValid ).toBe( false );
		expect( reversed.rules[ 1 ].parameters.value ).toBeTruthy();
	} );

	test( 'normalizes IDs, exact coercion, extension parameters, and schema-derived defaults', () => {
		const extDefs = {
			...DEFINITIONS,
			extension_limit: ruleDef( 'extension_limit', {
				supportedFields: [ 'text' ],
				singleton: false,
				parameterSchema: {
					properties: {
						amount: intProp( 0, 9 ),
						enabled: { type: 'boolean', default: true },
					},
					required: [ 'amount' ],
					additionalProperties: false,
				},
				editor: {
					group: 'field-specific',
					parameters: [
						{ key: 'amount', type: 'number', min: 0, max: 9 },
						{ key: 'enabled', type: 'toggle' },
					],
				},
			} ),
		};
		const dupId = uid();
		const rules = [
			rule( 'minimum_length', { length: '1e2' }, { id: 'bad-id' } ),
			rule(
				'extension_limit',
				{ amount: '0', ignored: true },
				{ id: dupId }
			),
			rule( 'extension_limit', { amount: '2' }, { id: dupId } ),
		];
		const diag = validateValidationRules( rules, {
			fieldType: 'text',
			definitions: extDefs,
			descriptors: [],
			currentClientId: 'current',
		} );

		expect( diag.isValid ).toBe( false );
		expect( diag.rules[ 0 ].general ).toBeTruthy();
		expect( diag.rules[ 1 ].general ).toBe( '' );
		expect( diag.rules[ 2 ].general ).toBeTruthy();

		const healed = cloneValidationDraft(
			{ inputType: 'text', validationRules: rules },
			extDefs
		);
		expect( healed[ 0 ] ).toMatchObject( {
			invalid: true,
			compiler: 'invalid',
		} );
		expect( healed[ 1 ].parameters ).toEqual( {
			amount: 0,
			enabled: true,
		} );

		const added = addValidationRule( [], 'extension_limit', extDefs, uid );
		expect( added[ 0 ].parameters ).toEqual( {
			amount: '0',
			enabled: true,
		} );
	} );

	test( 'resolves formula date bounds deterministically while allowing overnight time bounds', () => {
		const definitions = {
			minimum_date: temporalDef( 'minimum_date', 'date' ),
			maximum_date: temporalDef( 'maximum_date', 'date' ),
			minimum_time: temporalDef( 'minimum_time', 'time' ),
			maximum_time: temporalDef( 'maximum_time', 'time' ),
		};
		const dates = validateValidationRules(
			[
				rule( 'minimum_date', {
					mode: 'formula',
					formula: "='2026-01-03'",
				} ),
				rule( 'maximum_date', {
					mode: 'formula',
					formula: '=today()',
				} ),
			],
			{
				fieldType: 'date',
				definitions,
				descriptors: [],
				currentClientId: 'date',
			}
		);
		expect( dates.isValid ).toBe( false );
		expect( dates.rules[ 1 ].parameters.formula ).toBeTruthy();

		const times = validateValidationRules(
			[
				rule( 'minimum_time', {
					mode: 'formula',
					formula: "='22:00'",
				} ),
				rule( 'maximum_time', {
					mode: 'formula',
					formula: "='06:00'",
				} ),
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

	test.each( [
		[ '9007199254740993', '9007199254740992' ],
		[ '0.9007199254740993', '0.9007199254740992' ],
		[ '999999999999999', '999999999999998' ],
		[ '99999999999999.9', '99999999999999.8' ],
	] )(
		'compares canonical numeric bounds without precision loss (%s > %s)',
		( min, max ) => {
			expect( compareCanonicalValidationNumbers( min, max ) ).toBe( 1 );
			const definitions = {
				minimum_value: decimalDef( 'minimum_value' ),
				maximum_value: decimalDef( 'maximum_value' ),
			};
			const result = validateValidationRules(
				[
					rule( 'minimum_value', { value: min } ),
					rule( 'maximum_value', { value: max } ),
				],
				{ fieldType: 'number', definitions }
			);
			expect( result.isValid ).toBe( false );
			expect( result.rules[ 1 ].parameters.value ).toBeTruthy();
		}
	);

	test( 'commits a sanitized deep copy and reports synchronized summary state', () => {
		const rules = [
			rule( 'required' ),
			formulaRule( '=true', {
				messageMode: 'custom',
				message: ' <strong>Custom</strong> ',
			} ),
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

	test.each( [
		[
			'invalid formula locks',
			() => [ field( 'f', [ formulaRule( '=%value%' ) ] ) ],
			true,
		],
		[
			'repaired formula unlocks',
			() => [ field( 'f', [ formulaRule( '=isNotEmpty(%value%)' ) ] ) ],
			false,
		],
		[ 'empty blocks unlock', () => [], false ],
		[
			'copied authored UUID locks',
			() => {
				const r = rule( 'required' );
				return [ field( 'a', [ r ] ), field( 'b', [ r ] ) ];
			},
			true,
		],
		[
			'distinct authored UUIDs stay valid',
			() => [
				field( 'a', [ rule( 'required' ) ] ),
				field( 'b', [ rule( 'required' ) ] ),
			],
			false,
		],
		[
			'shared mandatory IDs stay valid',
			() => {
				const m = rule(
					'email_format',
					{},
					{ id: 'mandatory-email-format' }
				);
				return [
					field( 'a', [ m ], { inputType: 'email' } ),
					field( 'b', [ m ], { inputType: 'email' } ),
				];
			},
			false,
		],
	] )( 'save-lock signal: %s', ( _label, build, expected ) => {
		expect( hasInvalidEditorValidation( build(), DEFINITIONS ) ).toBe(
			expected
		);
	} );

	test( 'allows preceding Password dependencies for Boolean validation formulas only', () => {
		const pw = {
			clientId: 'pw',
			inputType: 'password',
			key: 'password',
			label: 'Password',
		};
		const cur = {
			clientId: 'cur',
			inputType: 'text',
			key: 'current',
			label: 'Current',
		};
		const boolRes = validateValidationRules(
			[ formulaRule( '=isNotEmpty(%Password%)' ) ],
			{
				fieldType: 'text',
				definitions: DEFINITIONS,
				descriptors: [ pw, cur ],
				currentClientId: 'cur',
			}
		);
		expect( boolRes.isValid ).toBe( true );
		expect( boolRes.rules[ 0 ].parameters ).toEqual( {} );

		const dateRes = validateValidationRules(
			[
				rule( 'minimum_date', {
					mode: 'formula',
					formula: '=%Password%',
				} ),
			],
			{
				fieldType: 'date',
				definitions: {
					minimum_date: temporalDef( 'minimum_date', 'date' ),
				},
				descriptors: [ pw, { ...cur, inputType: 'date' } ],
				currentClientId: 'cur',
			}
		);
		expect( dateRes.isValid ).toBe( false );
		expect( dateRes.rules[ 0 ].parameters.formula ).toBeTruthy();
	} );
} );
