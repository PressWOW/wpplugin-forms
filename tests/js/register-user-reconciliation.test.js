const React = require( 'react' );
const { speak: mockSpeak } = require( '@wordpress/a11y' );
const dataMock = require( '@wordpress/data' );
const { mount } = require( './helpers/render-react' );
const {
	makeEditorDataStore,
	makeFieldBlock,
	makeFormBlock,
} = require( './helpers/editor-fixtures' );

const {
	RegisterUserRuleReconciliation,
	embedOverrideActions,
	reconcileRegisterUserFieldRules,
	reconciliationFields,
	registerUserRuleRequirements,
} = require( '../../src/js/editor/validation/register-user-reconciliation' );

const regAction = ( settings, requirement = '' ) => ( {
	id: '11111111-1111-4111-8111-111111111111',
	type: 'register_user',
	requirement,
	settings,
} );

const recField = ( clientId, key, validationRules = [], inputType ) => ( {
	clientId,
	key,
	validationRules,
	...( inputType ? { inputType } : {} ),
} );

const setupEditor = ( options ) => {
	const { stores, dispatchers } = makeEditorDataStore( options );
	dataMock.__setStores( stores );
	dataMock.__setDispatchers( dispatchers );
	return dispatchers[ 'core/block-editor' ].updateBlockAttributes;
};

describe( 'Register User rule reconciliation', () => {
	const emailRules = [
		'required',
		'email_format',
		'wordpress_email_available',
	];
	const userRules = [
		'wordpress_username_format',
		'wordpress_username_available',
	];

	it.each( [
		[
			'email-derived username and password',
			[
				regAction( {
					emailField: 'email',
					usernameField: '',
					passwordField: 'pw',
				} ),
			],
			{ email: [ ...emailRules, ...userRules ], pw: [ 'required' ] },
		],
		[
			'explicit username and password',
			[
				regAction( {
					emailField: 'email',
					usernameField: 'user',
					passwordField: 'pw',
				} ),
			],
			{
				email: emailRules,
				user: [ 'required', ...userRules ],
				pw: [ 'required' ],
			},
		],
		[
			'conditional action left to runtime validation',
			[
				regAction(
					{
						emailField: 'email',
						usernameField: 'user',
						passwordField: 'pw',
					},
					'=isNotEmpty(%create%)'
				),
			],
			{},
		],
	] )(
		'derives singleton requirements for %s',
		( _label, actions, expected ) => {
			const reqs = registerUserRuleRequirements( actions );
			const actual = Object.fromEntries(
				Array.from( reqs.entries(), ( [ k, s ] ) => [ k, [ ...s ] ] )
			);
			expect( actual ).toEqual( expected );
		}
	);

	it( 'preserves custom messages and IDs, restores rules, and deduplicates singletons', () => {
		const custom = {
			id: 'existing-email',
			type: 'email_format',
			parameters: {},
			messageMode: 'custom',
			message: 'Use your work address.',
		};
		let i = 0;
		const fields = [
			recField( 'email-client', 'email', [
				custom,
				{ ...custom, id: 'duplicate-email' },
			] ),
		];
		const patches = reconcileRegisterUserFieldRules(
			[ regAction( { emailField: 'email' } ) ],
			fields,
			() => `generated-${ ++i }`
		);

		expect( patches ).toHaveLength( 1 );
		const rules = patches[ 0 ].validationRules;
		expect( rules.filter( ( r ) => r.type === 'email_format' ) ).toEqual( [
			custom,
		] );
		expect( rules.map( ( r ) => r.type ) ).toEqual( [
			'email_format',
			'required',
			'wordpress_email_available',
			...userRules,
		] );
		expect( rules ).toEqual(
			expect.arrayContaining( [
				expect.objectContaining( {
					type: 'required',
					managedBy: 'register_user',
				} ),
			] )
		);
	} );

	it( 'reconciles mapping changes without touching unrelated fields', () => {
		const fields = [
			recField( 'old', 'old-email' ),
			recField( 'new', 'new-email' ),
			recField( 'other', 'other' ),
		];
		const patches = reconcileRegisterUserFieldRules(
			[ regAction( { emailField: 'new-email' } ) ],
			fields,
			() => 'generated-id'
		);
		expect( patches.map( ( p ) => p.clientId ) ).toEqual( [ 'new' ] );
	} );

	it( 'removes only Register User-owned rules that are no longer required', () => {
		const base = {
			type: 'required',
			parameters: {},
			messageMode: 'default',
			message: '',
		};
		const managed = { ...base, id: 'managed', managedBy: 'register_user' };
		const manual = {
			...base,
			id: 'manual',
			messageMode: 'custom',
			message: 'Keep.',
		};
		const patches = reconcileRegisterUserFieldRules(
			[],
			[
				recField( 'managed-field', 'managed', [ managed ] ),
				recField( 'manual-field', 'manual', [ manual ] ),
			]
		);

		expect( patches ).toEqual( [
			{ clientId: 'managed-field', validationRules: [] },
		] );
	} );

	it.each( [
		[ 'email', 'mandatory-email-format' ],
		[ 'text', 'generated-id' ],
	] )(
		'assigns expected email_format rule ID for inputType=%s',
		( type, expectedId ) => {
			const patches = reconcileRegisterUserFieldRules(
				[ regAction( { emailField: 'email' } ) ],
				[ recField( 'client', 'email', [], type ) ],
				() => 'generated-id'
			);
			expect( patches[ 0 ].validationRules ).toEqual(
				expect.arrayContaining( [
					expect.objectContaining( {
						id: expectedId,
						type: 'email_format',
						managedBy: 'register_user',
					} ),
				] )
			);
		}
	);

	it( 'collects embed override actions and behaves identically in an RTL document', () => {
		document.documentElement.dir = 'rtl';
		const blocks = [
			makeFormBlock( {
				overrideActions: true,
				actions: [ regAction( { emailField: 'email' } ) ],
			} ),
		];
		const found = embedOverrideActions( blocks );
		expect( found ).toHaveLength( 1 );
		expect( registerUserRuleRequirements( found ).has( 'email' ) ).toBe(
			true
		);
		document.documentElement.removeAttribute( 'dir' );
	} );

	it( 'updates only mapped block attributes and announces restoration politely', () => {
		const updateBlockAttributes = setupEditor( {
			meta: {
				_pwforms_actions: [ regAction( { emailField: 'email' } ) ],
			},
			blocks: [
				makeFieldBlock( 'pwforms/textfield', {
					clientId: 'email-client',
					label: 'Email',
					fieldKey: 'email',
					inputType: 'email',
					validationRules: [],
				} ),
			],
		} );

		mount( React.createElement( RegisterUserRuleReconciliation ) );

		expect( updateBlockAttributes ).toHaveBeenCalledTimes( 1 );
		expect( updateBlockAttributes ).toHaveBeenCalledWith(
			'email-client',
			expect.objectContaining( { validationRules: expect.any( Array ) } )
		);
		expect( mockSpeak ).toHaveBeenCalledWith(
			expect.stringContaining( '1' ),
			'polite'
		);
	} );

	it( 'derives collision-safe field keys while retaining each block client ID', () => {
		const mk = ( clientId ) =>
			makeFieldBlock( 'pwforms/textfield', {
				clientId,
				label: 'Name',
				fieldKey: '',
				validationRules: [],
			} );
		const fields = reconciliationFields( [
			mk( 'first' ),
			mk( 'second' ),
		] );
		expect( fields.map( ( f ) => [ f.clientId, f.key ] ) ).toEqual( [
			[ 'first', 'name' ],
			[ 'second', 'name-2' ],
		] );
	} );

	it( 'returns a stable frozen fallback actions array on non-form posts', () => {
		const updateBlockAttributes = setupEditor( {
			postType: 'page',
			meta: {},
		} );
		let first = null;
		let second = null;
		dataMock.useSelect.mockImplementation( ( selector ) => {
			first = selector( dataMock.select );
			second = selector( dataMock.select );
			return first;
		} );

		mount( React.createElement( RegisterUserRuleReconciliation ) );

		expect( first.actions ).toBe( second.actions );
		expect( Object.isFrozen( first.actions ) ).toBe( true );
		expect( updateBlockAttributes ).not.toHaveBeenCalled();
	} );
} );
