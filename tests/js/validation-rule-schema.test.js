/**
 * Editor-side semantic validation rule normalization tests.
 *
 * @package
 */

const {
	cloneValidationJsonSafe,
	normalizeValidationRules,
	reconcileValidationRulesForFieldChange,
	resetRuleMessage,
	synchronizeRequiredRule,
} = require( '../../src/js/validation/rule-schema' );
const { createUuid } = require( '../../src/js/shared/uuid' );
const normalizationFixture = require( '../fixtures/validation-rule-normalization.json' );

const uuid = ( suffix ) =>
	`00000000-0000-4000-8000-${ suffix.toString( 16 ).padStart( 12, '0' ) }`;

describe( 'shared UUID generation', () => {
	const UUID_V4_PATTERN =
		/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;

	const withCrypto = ( cryptoApi, callback ) => {
		const descriptor = Object.getOwnPropertyDescriptor( globalThis, 'crypto' );
		Object.defineProperty( globalThis, 'crypto', {
			configurable: true,
			value: cryptoApi,
		} );
		try {
			callback();
		} finally {
			Object.defineProperty( globalThis, 'crypto', descriptor );
		}
	};

	it( 'formats UUID v4 fallbacks from getRandomValues and Math.random', () => {
		withCrypto(
			{
				getRandomValues: ( bytes ) => bytes.fill( 0 ),
			},
			() => expect( createUuid() ).toMatch( UUID_V4_PATTERN )
		);

		const random = jest.spyOn( Math, 'random' ).mockReturnValue( 0 );
		try {
			withCrypto( undefined, () =>
				expect( createUuid() ).toMatch( UUID_V4_PATTERN )
			);
		} finally {
			random.mockRestore();
		}
	} );
} );

const definition = ( type, supportedFields, options = {} ) => ( {
	type,
	supportedFields,
	singleton: options.singleton ?? true,
	mandatoryFor: options.mandatoryFor ?? [],
	compiler: type,
	defaultMessage: options.defaultMessage ?? 'Invalid.',
	parameterSchema: options.parameterSchema ?? {
		properties: {},
		required: [],
		additionalProperties: false,
	},
	editor: {
		group: options.group ?? 'standard',
		parameters: options.parameters ?? [],
	},
} );

const definitions = {
	required: definition( 'required', [
		'text',
		'textarea',
		'password',
		'email',
		'tel',
		'url',
		'number',
		'date',
		'time',
		'decimal',
		'currency',
		'single-checkbox',
		'multiple-checkboxes',
		'radio-buttons',
		'dropdown',
	] ),
	minimum_length: definition(
		'minimum_length',
		[ 'text', 'textarea', 'password' ],
		{
			parameters: [
				{ key: 'length', type: 'number', min: 0, max: 100000 },
			],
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
		}
	),
	minimum_value: definition(
		'minimum_value',
		[ 'number', 'decimal', 'currency' ],
		{
			parameters: [ { key: 'value', type: 'text' } ],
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
		}
	),
	minimum_date: definition( 'minimum_date', [ 'date' ], {
		parameters: [
			{
				key: 'mode',
				type: 'segmented',
				options: [ 'fixed', 'formula' ],
			},
			{ key: 'value', type: 'date' },
			{ key: 'formula', type: 'formula' },
		],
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
								scrubInvalidUtf8: true,
								minCodePoints: 1,
								maxCodePoints: 4096,
							},
						},
						required: [ 'formula' ],
					},
				},
			},
		},
	} ),
	equals_field: definition( 'equals_field', definitionsPlaceholder(), {
		parameters: [
			{ key: 'fieldKey', type: 'field' },
			{ key: 'caseInsensitive', type: 'toggle' },
		],
		parameterSchema: {
			properties: {
				fieldKey: { type: 'string', trim: true, format: 'key' },
				caseInsensitive: {
					type: 'boolean',
					coerce: 'php_boolean',
					default: false,
				},
			},
			required: [ 'fieldKey' ],
			additionalProperties: false,
		},
	} ),
	custom_formula: definition( 'custom_formula', definitionsPlaceholder(), {
		singleton: false,
		group: 'custom',
		parameters: [ { key: 'formula', type: 'formula' } ],
		parameterSchema: {
			properties: {
				formula: {
					type: 'string',
					trim: true,
					scrubInvalidUtf8: true,
					minCodePoints: 1,
					maxCodePoints: 4096,
				},
			},
			required: [ 'formula' ],
			additionalProperties: false,
		},
	} ),
	email_format: definition( 'email_format', [ 'email' ], {
		mandatoryFor: [ 'email' ],
		group: 'mandatory',
	} ),
	phone_format: definition( 'phone_format', [ 'tel' ], {
		mandatoryFor: [ 'tel' ],
		group: 'mandatory',
	} ),
};

function definitionsPlaceholder() {
	return [
		'text',
		'textarea',
		'password',
		'email',
		'tel',
		'url',
		'number',
		'date',
		'time',
		'decimal',
		'currency',
		'single-checkbox',
		'multiple-checkboxes',
		'radio-buttons',
		'dropdown',
	];
}

const rule = ( id, type, parameters = {} ) => ( {
	id,
	type,
	parameters,
	messageMode: 'default',
	message: '',
} );

describe( 'validation rule schema', () => {
	it( 'accepts PHP-localized empty schema properties for parameterless rules', () => {
		const localizedRequired = definition( 'required', [ 'text' ], {
			parameterSchema: {
				properties: [],
				required: [],
				additionalProperties: false,
			},
		} );
		const [ normalized ] = normalizeValidationRules(
			{
				inputType: 'text',
				validationRules: [ rule( uuid( 1 ), 'required' ) ],
			},
			{ required: localizedRequired }
		);

		expect( normalized ).toMatchObject( {
			type: 'required',
			compiler: 'required',
			parameters: {},
		} );
		expect( normalized.invalid ).toBeUndefined();

		const localizedMandatory = definition( 'email_format', [ 'email' ], {
			mandatoryFor: [ 'email' ],
			parameterSchema: {
				properties: [],
				required: [],
				additionalProperties: false,
			},
		} );
		const [ mandatory ] = normalizeValidationRules(
			{
				inputType: 'email',
				validationRules: [
					{
						...rule( 'mandatory-email-format', 'email_format' ),
					},
				],
			},
			{ email_format: localizedMandatory }
		);
		expect( mandatory ).toMatchObject( {
			id: 'mandatory-email-format',
			compiler: 'email_format',
			mandatory: true,
			parameters: {},
		} );
		expect( mandatory.invalid ).toBeUndefined();
	} );

	it( 'clones nested JSON arrays exactly once per element', () => {
		const source = {
			required: [ 'mode', 'value' ],
			nested: {
				enum: [ 'fixed', 'formula' ],
				matrix: [ [ 1, 2 ], [ 'a', 'b' ] ],
			},
		};

		expect( cloneValidationJsonSafe( source ) ).toEqual( {
			valid: true,
			value: source,
		} );
	} );

	it( 'normalizes an empty plain-text rule list to an empty array', () => {
		expect(
			normalizeValidationRules(
				{ inputType: 'text', validationRules: [] },
				definitions
			)
		).toEqual( [] );
	} );

	it.each( [
		[ 'email', 'email_format', 'mandatory-email-format' ],
		[ 'tel', 'phone_format', 'mandatory-phone-format' ],
	] )(
		'inserts the deterministic mandatory rule for %s',
		( inputType, type, id ) => {
			const first = normalizeValidationRules(
				{ inputType },
				definitions
			);
			const second = normalizeValidationRules(
				{ inputType },
				definitions
			);

			expect( first ).toEqual( second );
			expect( first ).toEqual( [
				expect.objectContaining( {
					id,
					type,
					mandatory: true,
				} ),
			] );
		}
	);

	it( 'uses collision-free PHP-compatible IDs for extension mandatory rules', () => {
		const extensionDefinitions = {
			foo_bar: definition( 'foo_bar', [ 'text' ], {
				mandatoryFor: [ 'text' ],
			} ),
			'foo-bar': definition( 'foo-bar', [ 'text' ], {
				mandatoryFor: [ 'text' ],
			} ),
		};

		expect(
			normalizeValidationRules(
				{ inputType: 'text' },
				extensionDefinitions
			).map( ( item ) => item.id )
		).toEqual( [
			'mandatory-foo-bar-4928cae8b37b3d1113f5e01e60c967df6c2b9e826dc7d91488d23a62fec715ba',
			'mandatory-foo-bar-7d89c4f517e3bd4b5e8e76687937005b602ea00c5cba3e25ef1fc6575a55103e',
		] );
	} );

	it( 'preserves stable authored UUIDs and marks missing, invalid, or duplicate IDs invalid', () => {
		const stable = 'C24675D8-DC4D-41AB-A6BA-BB083F340F59';
		const normalized = normalizeValidationRules(
			{
				inputType: 'text',
				validationRules: [
					rule( stable, 'custom_formula', { formula: 'true' } ),
					{ type: 'custom_formula', parameters: { formula: 'true' } },
					rule( 'not-a-uuid', 'custom_formula', {
						formula: 'true',
					} ),
					rule( stable.toLowerCase(), 'custom_formula', {
						formula: 'false',
					} ),
				],
			},
			definitions
		);

		expect( normalized[ 0 ].id ).toBe( stable );
		expect( normalized[ 0 ].invalid ).toBeUndefined();
		expect( normalized.slice( 1 ).map( ( item ) => item.invalid ) ).toEqual(
			[ true, true, true ]
		);
		expect(
			normalized.slice( 1 ).map( ( item ) => item.compiler )
		).toEqual( [ 'invalid', 'invalid', 'invalid' ] );
	} );

	it( 'normalizes PHP-round-tripped empty parameter arrays but rejects non-empty arrays', () => {
		const normalized = normalizeValidationRules(
			{
				inputType: 'text',
				validationRules: [
					{ ...rule( uuid( 1 ), 'required' ), parameters: [] },
					{
						...rule( uuid( 2 ), 'required' ),
						parameters: [ 'unexpected' ],
					},
				],
			},
			{
				...definitions,
				required: { ...definitions.required, singleton: false },
			}
		);

		expect( normalized[ 0 ].parameters ).toEqual( {} );
		expect( normalized[ 0 ].invalid ).toBeUndefined();
		expect( normalized[ 1 ].invalid ).toBe( true );
	} );

	it( 'synchronizes Required without changing the order of other rules', () => {
		const existing = [
			rule( uuid( 1 ), 'minimum_length', { length: 2 } ),
			rule( uuid( 2 ), 'custom_formula', { formula: 'true' } ),
		];
		const requiredId = uuid( 9 );
		const enabled = synchronizeRequiredRule( existing, true, {
			idFactory: () => requiredId,
		} );

		expect( enabled.map( ( item ) => item.type ) ).toEqual( [
			'required',
			'minimum_length',
			'custom_formula',
		] );
		expect( enabled[ 0 ].id ).toBe( requiredId );
		expect( synchronizeRequiredRule( enabled, true ) ).toBe( enabled );
		expect( synchronizeRequiredRule( enabled, false ) ).toEqual( existing );
	} );

	it( 'allocates a valid unique Required ID when the UUID source fails', () => {
		const existing = [ rule( uuid( 1 ), 'minimum_length', { length: 2 } ) ];
		const [ required ] = synchronizeRequiredRule( existing, true, {
			idFactory: () => uuid( 1 ),
		} );

		expect( required.id ).toBe( uuid( 2 ) );
	} );

	describe( 'field type reconciliation', () => {
		const formatTypes = {
			email: 'email_format',
			tel: 'phone_format',
			url: 'url_format',
			number: 'integer_format',
			date: 'date_format',
			time: 'time_format',
			decimal: 'decimal_format',
			currency: 'currency_format',
		};
		const reconciliationDefinitions = {
			...definitions,
			...Object.fromEntries(
				Object.entries( formatTypes ).map( ( [ fieldType, type ] ) => [
					type,
					definition( type, [ fieldType ], {
						mandatoryFor: [ fieldType ],
						group: 'mandatory',
					} ),
				] )
			),
		};

		it( 'preserves supported authored records while removing an obsolete mandatory rule', () => {
			const required = {
				...rule( uuid( 1 ), 'required' ),
				messageMode: 'custom',
				message: 'Please tell us.',
			};
			const formula = rule( uuid( 2 ), 'custom_formula', {
				formula: '=true',
			} );
			const email = {
				...rule( 'mandatory-email-format', 'email_format' ),
				messageMode: 'custom',
				message: 'Use a work address.',
			};

			expect(
				reconcileValidationRulesForFieldChange(
					[ required, email, formula ],
					'email',
					'textarea',
					reconciliationDefinitions
				)
			).toEqual( [ required, formula ] );
		} );

		it.each( Object.entries( formatTypes ) )(
			'replaces obsolete mandatory rules with the rule required by %s',
			( targetType, targetRuleType ) => {
				const authored = rule( uuid( 1 ), 'custom_formula', {
					formula: '=true',
				} );
				const sourceMandatory = rule(
					'mandatory-email-format',
					'email_format'
				);
				const reconciled = reconcileValidationRulesForFieldChange(
					[ authored, sourceMandatory ],
					'email',
					targetType,
					reconciliationDefinitions
				);

				expect( reconciled.map( ( item ) => item.type ) ).toEqual( [
					'custom_formula',
					targetRuleType,
				] );
				expect( reconciled[ 0 ] ).toBe( authored );
				expect( reconciled[ 1 ] ).toMatchObject( {
					id: `mandatory-${ targetRuleType.replace( /_/g, '-' ) }`,
					parameters: {},
					messageMode: 'default',
					message: '',
				} );
			}
		);

		it( 'removes valid unsupported optional rules but retains malformed and unknown records fail-closed', () => {
			const validValueRule = rule( uuid( 1 ), 'minimum_value', {
				value: '1.5',
			} );
			const malformedValueRule = rule( uuid( 2 ), 'minimum_value', {
				value: 'not-a-number',
			} );
			const unknownRule = rule( uuid( 3 ), 'extension_rule', {} );
			const malformedMandatory = rule(
				'mandatory-email-format',
				'email_format',
				'not-an-object'
			);

			expect(
				reconcileValidationRulesForFieldChange(
					[ validValueRule, malformedValueRule, unknownRule ],
					'decimal',
					'text',
					reconciliationDefinitions
				)
			).toEqual( [ malformedValueRule, unknownRule ] );
			expect(
				reconcileValidationRulesForFieldChange(
					[ malformedMandatory ],
					'email',
					'textarea',
					reconciliationDefinitions
				)
			).toEqual( [ malformedMandatory ] );
		} );

		it( 'returns the original array when the field type does not change', () => {
			const authored = [ rule( uuid( 1 ), 'required' ) ];
			expect(
				reconcileValidationRulesForFieldChange(
					authored,
					'text',
					'text',
					reconciliationDefinitions
				)
			).toBe( authored );
		} );
	} );

	it( 'keeps the first singleton rule and permits repeated non-singletons', () => {
		const normalized = normalizeValidationRules(
			{
				inputType: 'text',
				validationRules: [
					rule( uuid( 1 ), 'required' ),
					rule( uuid( 2 ), 'required' ),
					rule( uuid( 3 ), 'custom_formula', { formula: 'true' } ),
					rule( uuid( 4 ), 'custom_formula', { formula: 'false' } ),
				],
			},
			definitions
		);

		expect( normalized.map( ( item ) => item.type ) ).toEqual( [
			'required',
			'custom_formula',
			'custom_formula',
		] );
	} );

	it( 'normalizes parameters from editor definitions and removes extra keys', () => {
		const normalized = normalizeValidationRules(
			{
				inputType: 'text',
				validationRules: [
					rule( uuid( 1 ), 'minimum_length', {
						length: '12',
						ignored: true,
					} ),
					rule( uuid( 2 ), 'equals_field', {
						fieldKey: ' Other_Field ',
						caseInsensitive: 1,
					} ),
				],
			},
			definitions
		);

		expect( normalized[ 0 ].parameters ).toEqual( { length: 12 } );
		expect( normalized[ 1 ].parameters ).toEqual( {
			caseInsensitive: true,
			fieldKey: 'other_field',
		} );
	} );

	it( 'uses a filtered replacement parameter schema instead of its built-in type', () => {
		const replacement = definition( 'minimum_value', [ 'number' ], {
			parameters: [ { key: 'value', type: 'text' } ],
			parameterSchema: {
				properties: {
					value: {
						type: 'string',
						trim: true,
						minCodePoints: 1,
						maxCodePoints: 20,
					},
				},
				required: [ 'value' ],
				additionalProperties: false,
			},
		} );
		const [ normalized ] = normalizeValidationRules(
			{
				inputType: 'number',
				validationRules: [
					rule( uuid( 1 ), 'minimum_value', {
						value: ' custom ',
					} ),
				],
			},
			{ minimum_value: replacement }
		);

		expect( normalized.parameters ).toEqual( { value: 'custom' } );
	} );

	it.each( normalizationFixture.parameterCases )(
		'uses PHP boolean coercion for $name',
		( { input, expected } ) => {
			const equalsDefinition = {
				...definitions.equals_field,
				parameterSchema: {
					properties: {
						fieldKey: {
							type: 'string',
							trim: true,
							format: 'key',
						},
						caseInsensitive: {
							type: 'boolean',
							coerce: 'php_boolean',
							default: false,
						},
					},
					required: [ 'fieldKey' ],
					additionalProperties: false,
				},
			};
			const [ normalized ] = normalizeValidationRules(
				{
					inputType: 'text',
					validationRules: [
						rule( uuid( 1 ), 'equals_field', {
							fieldKey: 'other_field',
							caseInsensitive: input,
						} ),
					],
				},
				{ equals_field: equalsDefinition }
			);

			expect( normalized.parameters.caseInsensitive ).toBe( expected );
		}
	);

	it( 'normalizes fixed and formula bounds to the selected mode', () => {
		const normalized = normalizeValidationRules(
			{
				inputType: 'date',
				validationRules: [
					rule( uuid( 1 ), 'minimum_date', {
						mode: 'fixed',
						value: '2028-02-29',
						formula: '=today()',
					} ),
					rule( uuid( 2 ), 'minimum_date', {
						mode: 'formula',
						value: '2026-01-01',
						formula: ' =today() ',
					} ),
				],
			},
			{
				...definitions,
				minimum_date: {
					...definitions.minimum_date,
					singleton: false,
				},
			}
		);

		expect( normalized.map( ( item ) => item.parameters ) ).toEqual( [
			{ mode: 'fixed', value: '2028-02-29' },
			{ mode: 'formula', formula: '=today()' },
		] );
	} );

	it.each( [
		[ 'minimum_length', { length: 'many' } ],
		[ 'minimum_value', { value: '01.5' } ],
		[ 'custom_formula', { formula: '' } ],
	] )( 'marks malformed %s parameters invalid', ( type, parameters ) => {
		const inputType = type === 'minimum_value' ? 'decimal' : 'text';
		const [ normalized ] = normalizeValidationRules(
			{
				inputType,
				validationRules: [ rule( uuid( 1 ), type, parameters ) ],
			},
			definitions
		);

		expect( normalized.invalid ).toBe( true );
	} );

	it( 'reserves a mandatory slot before applying the 20-rule cap', () => {
		const authored = Array.from( { length: 20 }, ( ignored, index ) =>
			rule( uuid( index + 1 ), 'custom_formula', { formula: 'true' } )
		);
		authored.push( {
			id: 'mandatory-email-format',
			type: 'email_format',
			parameters: {},
			messageMode: 'custom',
			message: 'Use a work address.',
		} );

		const normalized = normalizeValidationRules(
			{ inputType: 'email', validationRules: authored },
			definitions
		);

		expect( normalized ).toHaveLength( 20 );
		expect( normalized.slice( 0, 19 ) ).toHaveLength( 19 );
		expect( normalized[ 19 ] ).toEqual(
			expect.objectContaining( {
				id: 'mandatory-email-format',
				type: 'email_format',
				message: 'Use a work address.',
			} )
		);
	} );

	it( 'normalizes message mode and limits plain text to 500 Unicode code points', () => {
		const message = `<b>Hello</b> ${ 'é🙂'.repeat( 300 ) }`;
		const normalized = normalizeValidationRules(
			{
				inputType: 'text',
				validationRules: [
					{
						...rule( uuid( 1 ), 'required' ),
						messageMode: 'custom',
						message,
					},
					{
						...rule( uuid( 2 ), 'minimum_length', { length: 2 } ),
						messageMode: 'unsupported',
						message,
					},
				],
			},
			definitions
		);

		expect( normalized[ 0 ].messageMode ).toBe( 'custom' );
		expect( normalized[ 1 ].messageMode ).toBe( 'default' );
		expect( normalized[ 0 ].message ).not.toContain( '<b>' );
		expect( Array.from( normalized[ 0 ].message ) ).toHaveLength( 500 );
		expect( resetRuleMessage( normalized[ 0 ] ) ).toEqual( {
			...normalized[ 0 ],
			messageMode: 'default',
			message: '',
		} );
	} );

	it.each( normalizationFixture.messageCases )(
		'matches WordPress message sanitization for $name',
		( messageCase ) => {
			const message = messageCase.inputRepeat
				? messageCase.inputRepeat.repeat( messageCase.repeat )
				: messageCase.input;
			const expected = messageCase.expectedRepeat
				? messageCase.expectedRepeat.repeat( messageCase.expectedCount )
				: messageCase.expected;
			const [ normalized ] = normalizeValidationRules(
				{
					inputType: 'text',
					validationRules: [
						{
							...rule( uuid( 1 ), 'required' ),
							messageMode: 'custom',
							message,
						},
					],
				},
				{ required: definitions.required }
			);

			expect( normalized.message ).toBe( expected );
		}
	);

	it( 'marks rules unsupported by the field input type invalid', () => {
		const [ normalized ] = normalizeValidationRules(
			{
				inputType: 'text',
				validationRules: [
					rule( uuid( 1 ), 'minimum_value', { value: '1.5' } ),
				],
			},
			definitions
		);

		expect( normalized ).toEqual(
			expect.objectContaining( {
				type: 'minimum_value',
				compiler: 'invalid',
				invalid: true,
			} )
		);
	} );

	it( 'produces deterministic JSON-safe output from unsafe or malformed values', () => {
		const circular = {};
		circular.self = circular;
		const field = {
			inputType: 'text',
			validationRules: [
				rule( uuid( 1 ), 'custom_formula', circular ),
				rule( uuid( 2 ), 'custom_formula', { formula: 'true' } ),
			],
		};

		const first = normalizeValidationRules( field, definitions );
		const second = normalizeValidationRules( field, definitions );

		expect( first ).toEqual( second );
		expect( first[ 0 ].invalid ).toBe( true );
		expect( () => JSON.stringify( first ) ).not.toThrow();
		expect( JSON.stringify( first ) ).toBe( JSON.stringify( second ) );
	} );
} );
