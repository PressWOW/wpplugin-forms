/**
 * Editor-side semantic validation rule normalization tests.
 *
 * @package
 */

const {
	mandatoryId,
	normalizeValidationRules,
	reconcileValidationRulesForFieldChange,
	sanitizeValidationPlainText,
	synchronizeRequiredRule,
} = require( '../../src/js/validation/rule-schema' );
const { createUuid } = require( '../../src/js/shared/uuid' );
const {
	parameterCases,
} = require( '../fixtures/validation-rule-normalization.json' );

const ALL_FIELDS =
	'text textarea password email tel url number date time decimal currency single-checkbox multiple-checkboxes radio-buttons dropdown'.split(
		' '
	);
const uuid = ( n ) =>
	`00000000-0000-4000-8000-${ n.toString( 16 ).padStart( 12, '0' ) }`;
const schema = ( properties = {}, required = [], extra = {} ) => ( {
	properties,
	required,
	additionalProperties: false,
	...extra,
} );
const formulaProp = {
	type: 'string',
	trim: true,
	scrubInvalidUtf8: true,
	minCodePoints: 1,
	maxCodePoints: 4096,
};
const def = ( type, supportedFields, opts = {} ) => ( {
	type,
	supportedFields,
	singleton: opts.singleton ?? true,
	mandatoryFor: opts.mandatoryFor ?? [],
	...( opts.mandatoryId ? { mandatoryId: opts.mandatoryId } : {} ),
	compiler: type,
	defaultMessage: 'Invalid.',
	parameterSchema: opts.parameterSchema ?? schema(),
	editor: { group: opts.group ?? 'standard', parameters: [] },
} );
const rule = ( id, type, parameters = {}, extra = {} ) => ( {
	id,
	type,
	parameters,
	messageMode: 'default',
	message: '',
	...extra,
} );
const norm = ( inputType, validationRules, defs = definitions ) =>
	normalizeValidationRules( { inputType, validationRules }, defs );

const definitions = {
	required: def( 'required', ALL_FIELDS ),
	minimum_length: def( 'minimum_length', [ 'text', 'textarea', 'password' ], {
		parameterSchema: schema(
			{
				length: {
					type: 'integer',
					coerce: 'digit_string',
					minimum: 0,
					maximum: 100000,
				},
			},
			[ 'length' ]
		),
	} ),
	minimum_value: def( 'minimum_value', [ 'number', 'decimal', 'currency' ], {
		parameterSchema: schema(
			{
				value: {
					type: 'string',
					trim: true,
					format: 'canonical_decimal',
				},
			},
			[ 'value' ]
		),
	} ),
	minimum_date: def( 'minimum_date', [ 'date' ], {
		parameterSchema: schema(
			{
				mode: {
					type: 'string',
					enum: [ 'fixed', 'formula' ],
					default: 'fixed',
				},
			},
			[],
			{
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
							properties: { formula: formulaProp },
							required: [ 'formula' ],
						},
					},
				},
			}
		),
	} ),
	equals_field: def( 'equals_field', ALL_FIELDS, {
		parameterSchema: schema(
			{
				fieldKey: { type: 'string', trim: true, format: 'key' },
				caseInsensitive: {
					type: 'boolean',
					coerce: 'php_boolean',
					default: false,
				},
			},
			[ 'fieldKey' ]
		),
	} ),
	custom_formula: def( 'custom_formula', ALL_FIELDS, {
		singleton: false,
		group: 'custom',
		parameterSchema: schema( { formula: formulaProp }, [ 'formula' ] ),
	} ),
	email_format: def( 'email_format', [ 'email' ], {
		mandatoryFor: [ 'email' ],
		group: 'mandatory',
	} ),
	phone_format: def( 'phone_format', [ 'tel' ], {
		mandatoryFor: [ 'tel' ],
		group: 'mandatory',
	} ),
};

describe( 'shared UUID generation', () => {
	const UUID_V4 =
		/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;

	it( 'formats UUID v4 fallbacks from getRandomValues and Math.random', () => {
		const desc = Object.getOwnPropertyDescriptor( globalThis, 'crypto' );
		const setCrypto = ( value ) =>
			Object.defineProperty( globalThis, 'crypto', {
				configurable: true,
				value,
			} );
		const spy = jest.spyOn( Math, 'random' ).mockReturnValue( 0 );
		try {
			setCrypto( { getRandomValues: ( b ) => b.fill( 0 ) } );
			expect( createUuid() ).toMatch( UUID_V4 );
			setCrypto( undefined );
			expect( createUuid() ).toMatch( UUID_V4 );
		} finally {
			spy.mockRestore();
			Object.defineProperty( globalThis, 'crypto', desc );
		}
	} );
} );

describe( 'validation rule schema', () => {
	it( 'resolves mandatory IDs from PHP definitions, built-ins, and kebab fallback', () => {
		expect(
			mandatoryId( 'foo_bar', { mandatoryId: ' mandatory-ext-1 ' } )
		).toBe( 'mandatory-ext-1' );
		expect( mandatoryId( 'email_format', {} ) ).toBe(
			'mandatory-email-format'
		);
		expect( mandatoryId( 'custom_ext_rule', {} ) ).toBe(
			'mandatory-custom-ext-rule'
		);
	} );

	it( 'accepts PHP-localized empty schema properties for optional and mandatory rules', () => {
		const emptySchema = schema( [] );
		const [ opt ] = norm( 'text', [ rule( uuid( 1 ), 'required' ) ], {
			required: def( 'required', [ 'text' ], {
				parameterSchema: emptySchema,
			} ),
		} );
		const [ mand ] = norm(
			'email',
			[ rule( 'mandatory-email-format', 'email_format' ) ],
			{
				email_format: def( 'email_format', [ 'email' ], {
					mandatoryFor: [ 'email' ],
					parameterSchema: emptySchema,
				} ),
			}
		);

		expect( opt ).toMatchObject( {
			type: 'required',
			compiler: 'required',
			parameters: {},
		} );
		expect( opt.invalid ).toBeUndefined();
		expect( mand ).toMatchObject( {
			id: 'mandatory-email-format',
			compiler: 'email_format',
			mandatory: true,
			parameters: {},
		} );
		expect( mand.invalid ).toBeUndefined();
	} );

	it( 'normalizes empty lists and inserts built-in and PHP-supplied extension mandatory rules', () => {
		expect( norm( 'text', [] ) ).toEqual( [] );
		for ( const [ inputType, type, id ] of [
			[ 'email', 'email_format', 'mandatory-email-format' ],
			[ 'tel', 'phone_format', 'mandatory-phone-format' ],
		] ) {
			const first = norm( inputType );
			expect( first ).toEqual( norm( inputType ) );
			expect( first ).toEqual( [
				expect.objectContaining( { id, type, mandatory: true } ),
			] );
		}

		const extDefs = {
			foo_bar: def( 'foo_bar', [ 'text' ], {
				mandatoryFor: [ 'text' ],
				mandatoryId: 'mandatory-foo-bar-a',
			} ),
			'foo-bar': def( 'foo-bar', [ 'text' ], {
				mandatoryFor: [ 'text' ],
				mandatoryId: 'mandatory-foo-bar-b',
			} ),
		};
		expect(
			norm( 'text', undefined, extDefs ).map( ( r ) => r.id )
		).toEqual( [ 'mandatory-foo-bar-a', 'mandatory-foo-bar-b' ] );
	} );

	it( 'validates authored UUIDs and PHP-round-tripped parameter arrays', () => {
		const stable = 'C24675D8-DC4D-41AB-A6BA-BB083F340F59';
		const idChecked = norm( 'text', [
			rule( stable, 'custom_formula', { formula: 'true' } ),
			{ type: 'custom_formula', parameters: { formula: 'true' } },
			rule( 'not-a-uuid', 'custom_formula', { formula: 'true' } ),
			rule( stable.toLowerCase(), 'custom_formula', {
				formula: 'false',
			} ),
		] );
		expect( idChecked[ 0 ].id ).toBe( stable );
		expect( idChecked[ 0 ].invalid ).toBeUndefined();
		expect(
			idChecked
				.slice( 1 )
				.every( ( r ) => r.invalid && r.compiler === 'invalid' )
		).toBe( true );

		const arrChecked = norm(
			'text',
			[
				rule( uuid( 1 ), 'required', [] ),
				rule( uuid( 2 ), 'required', [ 'unexpected' ] ),
			],
			{
				...definitions,
				required: { ...definitions.required, singleton: false },
			}
		);
		expect( arrChecked[ 0 ].parameters ).toEqual( {} );
		expect( arrChecked[ 0 ].invalid ).toBeUndefined();
		expect( arrChecked[ 1 ].invalid ).toBe( true );
	} );

	it( 'deduplicates singletons, strips extra params, honors replacement schemas, and discriminates modes', () => {
		const list = norm( 'text', [
			rule( uuid( 1 ), 'required' ),
			rule( uuid( 2 ), 'required' ),
			rule( uuid( 3 ), 'minimum_length', {
				length: '12',
				ignored: true,
			} ),
			rule( uuid( 4 ), 'equals_field', {
				fieldKey: ' Other_Field ',
				caseInsensitive: 1,
			} ),
			rule( uuid( 5 ), 'custom_formula', { formula: 'true' } ),
			rule( uuid( 6 ), 'custom_formula', { formula: 'false' } ),
		] );
		expect( list.map( ( r ) => r.type ) ).toEqual( [
			'required',
			'minimum_length',
			'equals_field',
			'custom_formula',
			'custom_formula',
		] );
		expect( list[ 1 ].parameters ).toEqual( { length: 12 } );
		expect( list[ 2 ].parameters ).toEqual( {
			caseInsensitive: true,
			fieldKey: 'other_field',
		} );

		const replacement = def( 'minimum_value', [ 'number' ], {
			parameterSchema: schema(
				{
					value: {
						type: 'string',
						trim: true,
						minCodePoints: 1,
						maxCodePoints: 20,
					},
				},
				[ 'value' ]
			),
		} );
		expect(
			norm(
				'number',
				[ rule( uuid( 1 ), 'minimum_value', { value: ' custom ' } ) ],
				{ minimum_value: replacement }
			)[ 0 ].parameters
		).toEqual( { value: 'custom' } );

		const bounded = norm(
			'date',
			[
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
			{
				...definitions,
				minimum_date: { ...definitions.minimum_date, singleton: false },
			}
		);
		expect( bounded.map( ( r ) => r.parameters ) ).toEqual( [
			{ mode: 'fixed', value: '2028-02-29' },
			{ mode: 'formula', formula: '=today()' },
		] );
	} );

	it.each( parameterCases )(
		'uses PHP boolean coercion for $name',
		( { input, expected } ) => {
			const [ r ] = norm(
				'text',
				[
					rule( uuid( 1 ), 'equals_field', {
						fieldKey: 'other_field',
						caseInsensitive: input,
					} ),
				],
				{ equals_field: definitions.equals_field }
			);
			expect( r.parameters.caseInsensitive ).toBe( expected );
		}
	);

	it.each( [
		[ 'text', 'minimum_length', { length: 'many' } ],
		[ 'decimal', 'minimum_value', { value: '01.5' } ],
		[ 'text', 'custom_formula', { formula: '' } ],
		[ 'text', 'minimum_value', { value: '1.5' } ],
	] )(
		'marks malformed or unsupported %s/%s invalid',
		( ft, type, params ) => {
			expect(
				norm( ft, [ rule( uuid( 1 ), type, params ) ] )[ 0 ]
			).toMatchObject( { invalid: true, compiler: 'invalid' } );
		}
	);

	it( 'reserves mandatory slots under the 20-rule cap, sanitizes messages, and handles circular params fail-closed', () => {
		const authored = Array.from( { length: 20 }, ( _, i ) =>
			rule( uuid( i + 1 ), 'custom_formula', { formula: 'true' } )
		);
		authored.push(
			rule(
				'mandatory-email-format',
				'email_format',
				{},
				{ messageMode: 'custom', message: 'Work email.' }
			)
		);
		const capped = norm( 'email', authored );
		expect( capped ).toHaveLength( 20 );
		expect( capped[ 19 ] ).toMatchObject( {
			id: 'mandatory-email-format',
			message: 'Work email.',
		} );

		const raw = `<b>Hello</b><script>x()</script> ${ 'é🙂'.repeat( 300 ) }`;
		const msgs = norm( 'text', [
			rule(
				uuid( 1 ),
				'required',
				{},
				{ messageMode: 'custom', message: raw }
			),
			rule(
				uuid( 2 ),
				'minimum_length',
				{ length: 2 },
				{ messageMode: 'unsupported', message: raw }
			),
		] );
		expect( msgs.map( ( m ) => m.messageMode ) ).toEqual( [
			'custom',
			'default',
		] );
		expect( msgs[ 0 ].message ).not.toMatch( /<b>|x\(\)/ );
		expect( Array.from( msgs[ 0 ].message ) ).toHaveLength( 500 );
		expect( sanitizeValidationPlainText( 'keep %20 2 < 3\u0007' ) ).toBe(
			'keep 2 &lt; 3'
		);

		const circular = {};
		circular.self = circular;
		const rules = [
			rule( uuid( 1 ), 'custom_formula', circular ),
			rule( uuid( 2 ), 'custom_formula', { formula: 'true' } ),
		];
		const first = norm( 'text', rules );
		expect( first ).toEqual( norm( 'text', rules ) );
		expect( first[ 0 ].invalid ).toBe( true );
		expect( () => JSON.stringify( first ) ).not.toThrow();
	} );

	it( 'synchronizes Required without reordering other rules and avoids ID collisions', () => {
		const existing = [
			rule( uuid( 1 ), 'minimum_length', { length: 2 } ),
			rule( uuid( 2 ), 'custom_formula', { formula: 'true' } ),
		];
		const enabled = synchronizeRequiredRule( existing, true, {
			idFactory: () => uuid( 9 ),
		} );
		expect( enabled.map( ( r ) => r.type ) ).toEqual( [
			'required',
			'minimum_length',
			'custom_formula',
		] );
		expect( enabled[ 0 ].id ).toBe( uuid( 9 ) );
		expect( synchronizeRequiredRule( enabled, true ) ).toBe( enabled );
		expect( synchronizeRequiredRule( enabled, false ) ).toEqual( existing );
		expect(
			synchronizeRequiredRule( existing, true, {
				idFactory: () => uuid( 1 ),
			} )[ 0 ].id
		).toBe( uuid( 3 ) );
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
		const reconDefs = {
			...definitions,
			...Object.fromEntries(
				Object.entries( formatTypes ).map( ( [ ft, type ] ) => [
					type,
					def( type, [ ft ], {
						mandatoryFor: [ ft ],
						group: 'mandatory',
					} ),
				] )
			),
		};

		it( 'preserves supported rules, drops valid unsupported rules, retains malformed/unknown fail-closed, and no-ops same type', () => {
			const req = rule(
				uuid( 1 ),
				'required',
				{},
				{ messageMode: 'custom', message: 'Req.' }
			);
			const form = rule( uuid( 2 ), 'custom_formula', {
				formula: '=true',
			} );
			expect(
				reconcileValidationRulesForFieldChange(
					[
						req,
						rule( 'mandatory-email-format', 'email_format' ),
						form,
					],
					'email',
					'textarea',
					reconDefs
				)
			).toEqual( [ req, form ] );

			const unchanged = [ req ];
			expect(
				reconcileValidationRulesForFieldChange(
					unchanged,
					'text',
					'text',
					reconDefs
				)
			).toBe( unchanged );

			const badOpt = rule( uuid( 2 ), 'minimum_value', {
				value: 'nope',
			} );
			const unknown = rule( uuid( 3 ), 'extension_rule', {} );
			const badMand = rule(
				'mandatory-email-format',
				'email_format',
				'not-an-object'
			);
			expect(
				reconcileValidationRulesForFieldChange(
					[
						rule( uuid( 1 ), 'minimum_value', { value: '1.5' } ),
						badOpt,
						unknown,
					],
					'decimal',
					'text',
					reconDefs
				)
			).toEqual( [ badOpt, unknown ] );
			expect(
				reconcileValidationRulesForFieldChange(
					[ badMand ],
					'email',
					'textarea',
					reconDefs
				)
			).toEqual( [ badMand ] );
		} );

		it.each( Object.entries( formatTypes ) )(
			'replaces obsolete mandatory rule with %s mandatory rule',
			( targetType, targetRuleType ) => {
				const authored = rule( uuid( 1 ), 'custom_formula', {
					formula: '=true',
				} );
				const reconciled = reconcileValidationRulesForFieldChange(
					[
						authored,
						rule( 'mandatory-email-format', 'email_format' ),
					],
					'email',
					targetType,
					reconDefs
				);
				expect( reconciled.map( ( r ) => r.type ) ).toEqual( [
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
	} );
} );
