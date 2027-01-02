/**
 * Editor action-reference persistence tests.
 *
 * @package
 */

const React = require( 'react' );
const dataMock = require( '@wordpress/data' );
const { registerPlugin } = require( '@wordpress/plugins' );

const { mount } = require( './helpers/render-react' );
const {
	makeFieldBlock,
	resetBlockCounter,
} = require( './helpers/editor-fixtures' );

const emailFieldCtrl = ( key, required ) => ( {
	key,
	type: 'field',
	inputTypes: [ 'email' ],
	required,
} );

window.pwformsEditorConfig = {
	formPostType: 'pwforms_form',
	metaKeys: { actions: '_pwforms_actions' },
	actionTypes: {
		producer: {
			type: 'producer',
			blocking: false,
			defaults: { outputName: '' },
			controls: [
				{ key: 'outputName', type: 'output_name', label: 'Out' },
			],
			outputs: { value: { nameSetting: 'outputName', type: 'email' } },
		},
		fixture: {
			type: 'fixture',
			blocking: true,
			defaults: { optionalField: '', requiredField: '', template: '' },
			controls: [
				emailFieldCtrl( 'optionalField', false ),
				emailFieldCtrl( 'requiredField', true ),
				{ key: 'template', type: 'text', placeholders: true },
			],
			outputs: {},
		},
	},
};

const {
	ActionReferencePersistence,
	ACTION_REFERENCE_NOTICE,
	ACTION_REFERENCE_SAVE_LOCK,
	openActionSettings,
} = require( '../../src/js/editor/settings/action-reference-persistence' );

const registered = [ ...registerPlugin.mock.calls ];
const ID1 = '11111111-1111-4111-8111-111111111111';
const ID2 = '22222222-2222-4222-8222-222222222222';
const fix = ( settings, id = ID1 ) => ( {
	id,
	type: 'fixture',
	requirement: '',
	settings: {
		optionalField: '',
		requiredField: 'email',
		template: '',
		...settings,
	},
} );

describe( 'action reference editor persistence', () => {
	let editor;
	let notices;

	const setup = ( actions, postType = 'pwforms_form' ) => {
		const blocks = [
			makeFieldBlock( 'pwforms/textfield', {
				clientId: 'email-client',
				fieldKey: 'email',
				label: 'Email',
				inputType: 'email',
			} ),
		];
		const meta = { _pwforms_actions: actions };
		dataMock.__setStores( {
			'core/editor': {
				getCurrentPostType: () => postType,
				getEditedPostAttribute: () => meta,
			},
			'core/block-editor': { getBlocks: () => blocks },
		} );
		dataMock.__setDispatchers( {
			'core/editor': editor,
			'core/notices': notices,
		} );
		return mount( React.createElement( ActionReferencePersistence ) );
	};

	beforeEach( () => {
		resetBlockCounter();
		editor = {
			editPost: jest.fn(),
			lockPostSaving: jest.fn(),
			lockPostAutosaving: jest.fn(),
			unlockPostSaving: jest.fn(),
			unlockPostAutosaving: jest.fn(),
		};
		notices = { createErrorNotice: jest.fn(), removeNotice: jest.fn() };
	} );

	it( 'registers the plugin and repairs optional mappings without locking saves', () => {
		expect( registered ).toContainEqual( [
			'pwforms-action-reference-persistence',
			expect.objectContaining( { render: ActionReferencePersistence } ),
		] );

		setup( [ fix( { optionalField: 'deleted' } ) ] );

		const [ patch, options ] = editor.editPost.mock.calls[ 0 ];
		expect( patch.meta._pwforms_actions[ 0 ].settings.optionalField ).toBe(
			''
		);
		expect( options ).toEqual( { undoIgnore: true } );
		expect( editor.lockPostSaving ).not.toHaveBeenCalled();
		expect( notices.removeNotice ).toHaveBeenCalledWith(
			ACTION_REFERENCE_NOTICE
		);
	} );

	it( 'locks manual and auto saves with a recovery notice and unlocks on unmount', () => {
		const view = setup( [
			fix( { requiredField: 'deleted', template: '%Also deleted%' } ),
		] );

		expect( editor.lockPostSaving ).toHaveBeenCalledWith(
			ACTION_REFERENCE_SAVE_LOCK
		);
		expect( editor.lockPostAutosaving ).toHaveBeenCalledWith(
			ACTION_REFERENCE_SAVE_LOCK
		);
		expect( notices.createErrorNotice ).toHaveBeenCalledWith(
			expect.any( String ),
			expect.objectContaining( {
				id: ACTION_REFERENCE_NOTICE,
				isDismissible: false,
				actions: [
					expect.objectContaining( {
						onClick: expect.any( Function ),
					} ),
				],
			} )
		);

		view.unmount();
		expect( editor.unlockPostSaving ).toHaveBeenCalledWith(
			ACTION_REFERENCE_SAVE_LOCK
		);
		expect( editor.unlockPostAutosaving ).toHaveBeenCalledWith(
			ACTION_REFERENCE_SAVE_LOCK
		);
	} );

	it( 'skips locking when a submitted field wins over a colliding output or outside form posts', () => {
		const prod = {
			id: ID2,
			type: 'producer',
			requirement: '',
			settings: { outputName: 'Email' },
		};
		setup( [ prod, fix() ] );
		expect( editor.lockPostSaving ).not.toHaveBeenCalled();
		expect( notices.createErrorNotice ).not.toHaveBeenCalled();

		setup(
			[ fix( { optionalField: 'gone', requiredField: 'gone' } ) ],
			'post'
		);
		expect( editor.editPost ).not.toHaveBeenCalled();
		expect( editor.lockPostSaving ).not.toHaveBeenCalled();
	} );

	it( 'opens the Actions tab by locale-independent selector in non-English admin locales', () => {
		jest.useFakeTimers();
		try {
			const toggle = document.createElement( 'button' );
			toggle.className = 'pwforms-settings-panel__toggle';
			const toggleClick = jest.fn();
			toggle.addEventListener( 'click', toggleClick );

			const tab = document.createElement( 'button' );
			tab.id = 'pwforms-settings-actions-tab';
			tab.setAttribute( 'role', 'tab' );
			tab.setAttribute( 'data-pwforms-settings-section', 'actions' );
			tab.textContent = 'Aktionen';
			const tabClick = jest.fn();
			tab.addEventListener( 'click', tabClick );

			const card = document.createElement( 'div' );
			card.className = 'pwforms-actions__card';
			card.tabIndex = -1;
			const cardFocus = jest.spyOn( card, 'focus' );

			const root = document.createElement( 'div' );
			root.append( toggle, tab, card );

			openActionSettings( root );
			jest.runAllTimers();

			expect( toggleClick ).toHaveBeenCalledTimes( 1 );
			expect( tabClick ).toHaveBeenCalledTimes( 1 );
			expect( cardFocus ).toHaveBeenCalledTimes( 1 );
		} finally {
			jest.useRealTimers();
		}
	} );
} );
