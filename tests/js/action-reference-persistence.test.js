/**
 * Editor action-reference persistence tests.
 *
 * @package
 */

const React = require( 'react' );
const { act } = require( 'react' );
const { createRoot } = require( 'react-dom/client' );

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const mockEditPost = jest.fn();
const mockLockPostSaving = jest.fn();
const mockLockPostAutosaving = jest.fn();
const mockUnlockPostSaving = jest.fn();
const mockUnlockPostAutosaving = jest.fn();
const mockCreateErrorNotice = jest.fn();
const mockRemoveNotice = jest.fn();
let mockBlocks = [];
let mockMeta = {};

window.pwformsEditorConfig = {
	formPostType: 'pwforms_form',
	metaKeys: { actions: '_pwforms_actions' },
	actionTypes: {
		producer: {
			type: 'producer',
			blocking: false,
			defaults: { outputName: '' },
			controls: [
				{ key: 'outputName', type: 'output_name', label: 'Output' },
			],
			outputs: {
				value: { nameSetting: 'outputName', type: 'email' },
			},
		},
		fixture: {
			type: 'fixture',
			blocking: true,
			defaults: { optionalField: '', requiredField: '', template: '' },
			controls: [
				{
					key: 'optionalField',
					type: 'field',
					inputTypes: [ 'email' ],
					required: false,
				},
				{
					key: 'requiredField',
					type: 'field',
					inputTypes: [ 'email' ],
					required: true,
				},
				{
					key: 'template',
					type: 'text',
					placeholders: true,
				},
			],
			outputs: {},
		},
	},
};

jest.mock(
	'@wordpress/data',
	() => ( {
		useDispatch: ( store ) =>
			store === 'core/editor'
				? {
						editPost: mockEditPost,
						lockPostSaving: mockLockPostSaving,
						lockPostAutosaving: mockLockPostAutosaving,
						unlockPostSaving: mockUnlockPostSaving,
						unlockPostAutosaving: mockUnlockPostAutosaving,
				  }
				: {
						createErrorNotice: mockCreateErrorNotice,
						removeNotice: mockRemoveNotice,
				  },
		useSelect: ( selector ) =>
			selector( ( store ) =>
				store === 'core/editor'
					? {
							getCurrentPostType: () => 'pwforms_form',
							getEditedPostAttribute: () => mockMeta,
					  }
					: { getBlocks: () => mockBlocks }
			),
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
		sprintf: ( format, ...values ) =>
			values.reduce(
				( result, value, index ) =>
					result.replace( `%${ index + 1 }$s`, value ),
				format
			),
	} ),
	{ virtual: true }
);

const {
	ActionReferencePersistence,
	ACTION_REFERENCE_SAVE_LOCK,
} = require( '../../src/js/editor/settings/action-reference-persistence' );

const render = () => {
	const host = document.createElement( 'div' );
	const root = createRoot( host );
	act( () =>
		root.render( React.createElement( ActionReferencePersistence ) )
	);
	return () => act( () => root.unmount() );
};

describe( 'action reference editor persistence', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		mockBlocks = [
			{
				clientId: 'email-client',
				name: 'pwforms/textfield',
				attributes: {
					fieldKey: 'email',
					label: 'Email',
					inputType: 'email',
				},
				innerBlocks: [],
			},
		];
		mockMeta = {
			_pwforms_actions: [
				{
					id: '11111111-1111-4111-8111-111111111111',
					type: 'fixture',
					requirement: '',
					settings: {
						optionalField: 'deleted',
						requiredField: 'email',
						template: '',
					},
				},
			],
		};
	} );

	it( 'repairs an optional mapping in the same editor history action', () => {
		const unmount = render();

		expect( mockEditPost ).toHaveBeenCalledWith(
			{
				meta: expect.objectContaining( {
					_pwforms_actions: [
						expect.objectContaining( {
							settings: expect.objectContaining( {
								optionalField: '',
							} ),
						} ),
					],
				} ),
			},
			{ undoIgnore: true }
		);
		expect( mockLockPostSaving ).not.toHaveBeenCalled();
		unmount();
	} );

	it( 'locks manual and automatic saves with a persistent recovery action', () => {
		mockMeta._pwforms_actions[ 0 ].settings.requiredField = 'deleted';
		mockMeta._pwforms_actions[ 0 ].settings.template = '%Also deleted%';
		const unmount = render();

		expect( mockLockPostSaving ).toHaveBeenCalledWith(
			ACTION_REFERENCE_SAVE_LOCK
		);
		expect( mockLockPostAutosaving ).toHaveBeenCalledWith(
			ACTION_REFERENCE_SAVE_LOCK
		);
		expect( mockCreateErrorNotice ).toHaveBeenCalledWith(
			expect.stringContaining( 'action reference' ),
			expect.objectContaining( {
				isDismissible: false,
				actions: [
					expect.objectContaining( { label: 'Fix action settings' } ),
				],
			} )
		);
		unmount();
	} );

	it( 'does not lock when a submitted field wins over a colliding output', () => {
		mockMeta._pwforms_actions = [
			{
				id: '22222222-2222-4222-8222-222222222222',
				type: 'producer',
				requirement: '',
				settings: { outputName: 'Email' },
			},
			{
				id: '11111111-1111-4111-8111-111111111111',
				type: 'fixture',
				requirement: '',
				settings: {
					optionalField: '',
					requiredField: 'email',
					template: '',
				},
			},
		];

		const unmount = render();

		expect( mockLockPostSaving ).not.toHaveBeenCalled();
		expect( mockLockPostAutosaving ).not.toHaveBeenCalled();
		expect( mockCreateErrorNotice ).not.toHaveBeenCalled();
		unmount();
	} );
} );
