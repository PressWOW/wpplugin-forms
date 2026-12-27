/**
 * Register User validation reconciliation tests.
 *
 * @package
 */

const React = require( 'react' );
const { act } = require( 'react' );
const { createRoot } = require( 'react-dom/client' );

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const mockSpeak = jest.fn();
const mockUpdateBlockAttributes = jest.fn();
let mockPostType = 'pwforms_form';
let mockActions = [];
let mockBlocks = [];

jest.mock( '@wordpress/a11y', () => ( { speak: mockSpeak } ), {
	virtual: true,
} );
jest.mock(
	'@wordpress/data',
	() => ( {
		useDispatch: () => ( {
			updateBlockAttributes: mockUpdateBlockAttributes,
		} ),
		useSelect: ( selector ) =>
			selector( ( store ) => {
				if ( store === 'core/editor' ) {
					return {
						getCurrentPostType: () => mockPostType,
						getEditedPostAttribute: () => ( {
							_pwforms_actions: mockActions,
						} ),
					};
				}
				return { getBlocks: () => mockBlocks };
			} ),
	} ),
	{ virtual: true }
);
jest.mock( '@wordpress/plugins', () => ( { registerPlugin: jest.fn() } ), {
	virtual: true,
} );
jest.mock(
	'@wordpress/i18n',
	() => ( {
		__: ( text ) => text,
		sprintf: ( format, value ) => format.replace( '%d', value ),
	} ),
	{ virtual: true }
);

const {
	RegisterUserRuleReconciliation,
	embedOverrideActions,
	reconcileRegisterUserFieldRules,
	reconciliationFields,
	registerUserRuleRequirements,
} = require( '../../src/js/editor/validation/register-user-reconciliation' );

const action = ( settings, requirement = '' ) => ( {
	id: '11111111-1111-4111-8111-111111111111',
	type: 'register_user',
	requirement,
	settings,
} );

describe( 'Register User rule reconciliation', () => {
	beforeEach( () => {
		mockSpeak.mockClear();
		mockUpdateBlockAttributes.mockClear();
		mockPostType = 'pwforms_form';
		mockActions = [];
		mockBlocks = [];
	} );

	it( 'maps email-derived usernames, explicit usernames, and passwords to the stable singleton keys', () => {
		const derived = registerUserRuleRequirements( [
			action( {
				emailField: 'email',
				usernameField: '',
				passwordField: 'password',
			} ),
		] );
		expect( [ ...derived.get( 'email' ) ] ).toEqual( [
			'required',
			'email_format',
			'wordpress_email_available',
			'wordpress_username_format',
			'wordpress_username_available',
		] );
		expect( [ ...derived.get( 'password' ) ] ).toEqual( [ 'required' ] );

		const explicit = registerUserRuleRequirements( [
			action( {
				emailField: 'email',
				usernameField: 'username',
				passwordField: 'password',
			} ),
		] );
		expect( [ ...explicit.get( 'username' ) ] ).toEqual( [
			'required',
			'wordpress_username_format',
			'wordpress_username_available',
		] );
		expect(
			explicit.get( 'email' ).has( 'wordpress_username_format' )
		).toBe( false );
	} );

	it( 'leaves conditional Register User actions to runtime validation', () => {
		const requirements = registerUserRuleRequirements( [
			action(
				{
					emailField: 'email',
					usernameField: 'username',
					passwordField: 'password',
				},
				'=isNotEmpty(%create-account%)'
			),
		] );

		expect( requirements.size ).toBe( 0 );
	} );

	it( 'preserves custom messages and IDs, restores deleted rules, and removes required singleton duplicates', () => {
		const custom = {
			id: 'existing-email',
			type: 'email_format',
			parameters: {},
			messageMode: 'custom',
			message: 'Use your work address.',
		};
		const patches = reconcileRegisterUserFieldRules(
			[ action( { emailField: 'email' } ) ],
			[
				{
					clientId: 'email-client',
					key: 'email',
					validationRules: [
						custom,
						{ ...custom, id: 'duplicate-email' },
					],
				},
			],
			( () => {
				let index = 0;
				return () => `generated-${ ++index }`;
			} )()
		);
		expect( patches ).toHaveLength( 1 );
		const rules = patches[ 0 ].validationRules;
		expect(
			rules.filter( ( rule ) => rule.type === 'email_format' )
		).toEqual( [ custom ] );
		expect( rules.map( ( rule ) => rule.type ) ).toEqual( [
			'email_format',
			'required',
			'wordpress_email_available',
			'wordpress_username_format',
			'wordpress_username_available',
		] );
	} );

	it( 'reconciles mapping changes without touching unrelated fields or removing prior ordinary rules', () => {
		const fields = [
			{ clientId: 'old', key: 'old-email', validationRules: [] },
			{ clientId: 'new', key: 'new-email', validationRules: [] },
			{ clientId: 'other', key: 'other', validationRules: [] },
		];
		const patches = reconcileRegisterUserFieldRules(
			[ action( { emailField: 'new-email' } ) ],
			fields,
			() => 'generated-id'
		);
		expect( patches.map( ( patch ) => patch.clientId ) ).toEqual( [
			'new',
		] );
	} );

	it( 'removes only Register User-owned rules that are no longer required', () => {
		const managedRequired = {
			id: 'managed-required',
			type: 'required',
			parameters: {},
			messageMode: 'default',
			message: '',
			managedBy: 'register_user',
		};
		const manualRequired = {
			id: 'manual-required',
			type: 'required',
			parameters: {},
			messageMode: 'custom',
			message: 'Keep this rule.',
		};
		const patches = reconcileRegisterUserFieldRules(
			[],
			[
				{
					clientId: 'managed-field',
					key: 'managed',
					validationRules: [ managedRequired ],
				},
				{
					clientId: 'manual-field',
					key: 'manual',
					validationRules: [ manualRequired ],
				},
			]
		);

		expect( patches ).toEqual( [
			{ clientId: 'managed-field', validationRules: [] },
		] );
	} );

	it( 'marks newly restored rules as Register User-owned', () => {
		const patches = reconcileRegisterUserFieldRules(
			[ action( { emailField: 'email' } ) ],
			[ { clientId: 'email-field', key: 'email', validationRules: [] } ],
			() => 'generated-id'
		);

		expect( patches[ 0 ].validationRules ).toEqual(
			expect.arrayContaining( [
				expect.objectContaining( {
					type: 'required',
					managedBy: 'register_user',
				} ),
			] )
		);
	} );

	it( 'collects embed override actions and behaves identically in an RTL document', () => {
		document.documentElement.dir = 'rtl';
		const blocks = [
			{
				name: 'pwforms/form',
				attributes: {
					overrideActions: true,
					actions: [ action( { emailField: 'email' } ) ],
				},
				innerBlocks: [],
			},
		];
		expect( embedOverrideActions( blocks ) ).toHaveLength( 1 );
		expect(
			registerUserRuleRequirements( embedOverrideActions( blocks ) ).has(
				'email'
			)
		).toBe( true );
		document.documentElement.removeAttribute( 'dir' );
	} );

	it( 'updates only mapped block attributes and announces restoration accessibly without a save loop', () => {
		mockActions = [ action( { emailField: 'email' } ) ];
		mockBlocks = [
			{
				clientId: 'email-client',
				name: 'pwforms/textfield',
				attributes: {
					label: 'Email',
					fieldKey: 'email',
					inputType: 'email',
					validationRules: [],
				},
				innerBlocks: [],
			},
		];
		const host = document.createElement( 'div' );
		const root = createRoot( host );
		act( () =>
			root.render( React.createElement( RegisterUserRuleReconciliation ) )
		);
		expect( mockUpdateBlockAttributes ).toHaveBeenCalledTimes( 1 );
		expect( mockUpdateBlockAttributes ).toHaveBeenCalledWith(
			'email-client',
			expect.objectContaining( { validationRules: expect.any( Array ) } )
		);
		expect( mockSpeak ).toHaveBeenCalledWith(
			'Registration validation restored on 1 mapped field(s).',
			'polite'
		);
		act( () => root.unmount() );
	} );

	it( 'assigns canonical mandatory-email-format ID only when emailField uses inputType email', () => {
		const emailPatches = reconcileRegisterUserFieldRules(
			[ action( { emailField: 'email' } ) ],
			[
				{
					clientId: 'email-client',
					key: 'email',
					inputType: 'email',
					validationRules: [],
				},
			],
			() => 'generated-id'
		);
		expect( emailPatches[ 0 ].validationRules ).toEqual(
			expect.arrayContaining( [
				expect.objectContaining( {
					id: 'mandatory-email-format',
					type: 'email_format',
					managedBy: 'register_user',
				} ),
			] )
		);

		const textPatches = reconcileRegisterUserFieldRules(
			[ action( { emailField: 'email' } ) ],
			[
				{
					clientId: 'text-client',
					key: 'email',
					inputType: 'text',
					validationRules: [],
				},
			],
			() => 'generated-id'
		);
		expect( textPatches[ 0 ].validationRules ).toEqual(
			expect.arrayContaining( [
				expect.objectContaining( {
					id: 'generated-id',
					type: 'email_format',
					managedBy: 'register_user',
				} ),
			] )
		);
	} );

	it( 'derives collision-safe field keys while retaining each block client ID', () => {
		const fields = reconciliationFields( [
			{
				clientId: 'first',
				name: 'pwforms/textfield',
				attributes: { label: 'Name', validationRules: [] },
			},
			{
				clientId: 'second',
				name: 'pwforms/textfield',
				attributes: { label: 'Name', validationRules: [] },
			},
		] );
		expect(
			fields.map( ( field ) => [ field.clientId, field.key ] )
		).toEqual( [
			[ 'first', 'name' ],
			[ 'second', 'name-2' ],
		] );
	} );

	it( 'returns a stable frozen fallback actions array on non-form posts', () => {
		const { useSelect } = require( '@wordpress/data' );
		const spy = jest.spyOn(
			require( '@wordpress/data' ),
			'useSelect'
		);
		let firstSnapshot = null;
		let secondSnapshot = null;

		spy.mockImplementation( ( selector ) => {
			const select = ( store ) => {
				if ( store === 'core/editor' ) {
					return {
						getCurrentPostType: () => 'page',
						getEditedPostAttribute: () => ( {} ),
					};
				}
				return { getBlocks: () => mockBlocks };
			};
			firstSnapshot = selector( select );
			secondSnapshot = selector( select );
			return firstSnapshot;
		} );

		mockPostType = 'page';
		const host = document.createElement( 'div' );
		const root = createRoot( host );
		act( () =>
			root.render( React.createElement( RegisterUserRuleReconciliation ) )
		);

		expect( firstSnapshot ).not.toBeNull();
		expect( firstSnapshot.actions ).toBe( secondSnapshot.actions );
		expect( Object.isFrozen( firstSnapshot.actions ) ).toBe( true );
		expect( mockUpdateBlockAttributes ).not.toHaveBeenCalled();

		act( () => root.unmount() );
		spy.mockRestore();
		expect( useSelect ).toBeDefined();
	} );
} );
