const React = require( 'react' );
const { flushSync } = require( 'react-dom' );
const apiFetch = require( '@wordpress/api-fetch' );
const { useViewportMatch } = require( '@wordpress/compose' );
const dataMock = require( '@wordpress/data' );
const {
	act,
	click,
	flushMicrotasks,
	mount,
} = require( './helpers/render-react' );

const ACTION_TYPES = {
	email: {
		type: 'email',
		label: 'Email',
		icon: 'email-alt',
		defaults: { to: '', subject: '', fromName: '', replyToField: '' },
		controls: [
			{ key: 'to', type: 'text', label: 'To', placeholders: true },
			{ key: 'subject', type: 'text', label: 'Subject' },
			{ key: 'fromName', type: 'text', label: 'From name' },
			{
				key: 'replyToField',
				type: 'field',
				label: 'Reply-To field',
				inputTypes: [ 'email' ],
			},
		],
		outputs: {},
	},
};

const FORM_ACTIONS = [
	{
		id: '11111111-1111-4111-8111-111111111111',
		type: 'email',
		requirement: '',
		settings: {
			to: 'admin@site',
			subject: 'Hi',
			fromName: '',
			replyToField: '',
		},
	},
	{
		id: '22222222-2222-4222-8222-222222222222',
		type: 'missing-provider',
		requirement: '',
		settings: {
			headers: [ { key: 'X-Source', value: '%Message%' } ],
			nested: { keep: true },
		},
	},
];

const FORM_FIELDS = [
	{
		key: 'legacy-email',
		name: 'pwforms/textfield',
		label: 'Renamed email',
		inputType: 'email',
	},
	{
		key: 'message',
		name: 'pwforms/textarea',
		label: 'Message',
		inputType: '',
	},
];

window.pwformsEditorConfig = {
	restNamespace: '/pwforms/v1',
	actionTypes: ACTION_TYPES,
};

const {
	EmbedOverrides,
} = require( '../../src/js/editor/settings/EmbedOverrides' );

const btn = ( c, text ) =>
	Array.from( c.querySelectorAll( 'button' ) ).find(
		( node ) => node.textContent.trim() === text
	);
const toggle = ( c ) =>
	c.querySelector(
		'input[role="switch"][aria-label="Override form default"]'
	);
const markers = ( c, m ) => c.querySelectorAll( `[data-marker="${ m }"]` );
const hasTabs = ( c ) => c.querySelector( '[role="tablist"]' ) !== null;
const deferred = () => {
	let resolve;
	let reject;
	const promise = new Promise( ( res, rej ) => {
		resolve = res;
		reject = rej;
	} );
	return { promise, resolve, reject };
};

const payload = ( id ) => ( {
	id,
	title: 'Contact',
	labelPosition: 'inside',
	redirectUrl: 'https://thanks.example/',
	actions: FORM_ACTIONS,
	fields: FORM_FIELDS,
} );

let formIdSeq = 100;
const nextId = () => ++formIdSeq;
const embedEl = ( props = {} ) =>
	React.createElement( EmbedOverrides, {
		formId: nextId(),
		attributes: {},
		setAttributes: jest.fn(),
		...props,
	} );
const mountEmbed = ( props ) => mount( embedEl( props ) );
const openBtn = ( c ) => btn( c, 'Override form settings' );
const openModal = async ( c ) => {
	click( openBtn( c ) );
	await flushMicrotasks();
};

let lockPostSaving;
let lockPostAutosaving;

describe( 'EmbedOverrides (modal refactor)', () => {
	beforeEach( () => {
		lockPostSaving = jest.fn();
		lockPostAutosaving = jest.fn();
		useViewportMatch.mockReturnValue( true );
		dataMock.__setStores( {
			'core/block-editor': { getBlocks: () => [] },
		} );
		dataMock.__setDispatchers( {
			'core/editor': {
				editPost: jest.fn(),
				lockPostSaving,
				lockPostAutosaving,
				unlockPostSaving: jest.fn(),
				unlockPostAutosaving: jest.fn(),
			},
		} );
		apiFetch.mockReset();
		apiFetch.mockImplementation( ( { path } ) =>
			Promise.resolve(
				payload( parseInt( path.split( '/' ).pop(), 10 ) )
			)
		);
	} );

	afterEach( () => jest.restoreAllMocks() );

	it( 'renders a dialog trigger button and no inline panel', () => {
		const { container } = mountEmbed();
		const trigger = openBtn( container );

		expect( trigger ).toBeTruthy();
		expect( trigger.getAttribute( 'aria-haspopup' ) ).toBe( 'dialog' );
		expect( markers( container, 'Modal' ) ).toHaveLength( 0 );
	} );

	it( 'guards a stale enabled action override even while the modal is closed', async () => {
		const stale = {
			...FORM_ACTIONS[ 0 ],
			settings: {
				...FORM_ACTIONS[ 0 ].settings,
				replyToField: 'deleted',
			},
		};
		const { container } = mountEmbed( {
			attributes: { overrideActions: true, actions: [ stale ] },
		} );
		await flushMicrotasks();

		expect( markers( container, 'Modal' ) ).toHaveLength( 0 );
		expect( lockPostSaving ).toHaveBeenCalled();
		expect( lockPostAutosaving ).toHaveBeenCalled();
	} );

	it( 'opens modal with three section override toggles and field insertion choices', async () => {
		const errSpy = jest
			.spyOn( console, 'error' )
			.mockImplementation( () => {} );
		const { container } = mountEmbed();
		await openModal( container );

		expect( markers( container, 'Modal' ) ).toHaveLength( 1 );
		expect( container.querySelectorAll( '[role="tab"]' ) ).toHaveLength(
			3
		);
		expect( toggle( container ) ).not.toBeNull();

		click( btn( container, 'Confirmation' ) );
		expect( toggle( container ) ).not.toBeNull();

		click( btn( container, 'Actions' ) );
		expect( toggle( container ) ).not.toBeNull();

		const labels = Array.from(
			container.querySelectorAll( '[data-marker="DropdownMenu"] button' ),
			( b ) => b.textContent
		);
		expect( labels ).toEqual(
			expect.arrayContaining( [
				'Renamed email — legacy-email',
				'Message — message',
			] )
		);
		const dupKeyErrors = errSpy.mock.calls.filter( ( [ msg ] ) =>
			String( msg ).includes(
				'Encountered two children with the same key'
			)
		);
		expect( dupKeyErrors ).toHaveLength( 0 );
	} );

	it( 'fetches current form settings on open and revalidates when reopened', async () => {
		const formId = nextId();
		apiFetch
			.mockResolvedValueOnce( {
				...payload( formId ),
				redirectUrl: 'https://first.example/',
			} )
			.mockResolvedValueOnce( {
				...payload( formId ),
				redirectUrl: 'https://current.example/',
			} );

		const first = mountEmbed( { formId } );
		await openModal( first.container );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: `/pwforms/v1/forms/${ formId }`,
		} );
		click( btn( first.container, 'Confirmation' ) );
		expect( markers( first.container, 'URLInput' )[ 0 ].value ).toBe(
			'https://first.example/'
		);
		first.unmount();

		const setAttributes = jest.fn();
		const second = mountEmbed( { formId, setAttributes } );
		await openModal( second.container );
		click( btn( second.container, 'Confirmation' ) );
		expect( markers( second.container, 'URLInput' )[ 0 ].value ).toBe(
			'https://current.example/'
		);
		click( toggle( second.container ) );
		expect( setAttributes ).toHaveBeenCalledWith( {
			overrideRedirect: true,
			redirectUrl: 'https://current.example/',
		} );
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'coalesces simultaneous reads and fetches again after all consumers close', async () => {
		const formId = nextId();
		const shared = deferred();
		const reopened = deferred();
		apiFetch
			.mockReturnValueOnce( shared.promise )
			.mockReturnValueOnce( reopened.promise );

		const a = mountEmbed( { formId } );
		const b = mountEmbed( { formId } );
		click( openBtn( a.container ) );
		click( openBtn( b.container ) );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( markers( a.container, 'Spinner' ) ).toHaveLength( 1 );
		expect( markers( b.container, 'Spinner' ) ).toHaveLength( 1 );

		await act( async () => {
			shared.resolve( payload( formId ) );
			await shared.promise;
		} );
		expect( hasTabs( a.container ) ).toBe( true );
		expect( hasTabs( b.container ) ).toBe( true );

		click( a.container.querySelector( '[data-modal-close="true"]' ) );
		click( b.container.querySelector( '[data-modal-close="true"]' ) );
		expect( markers( a.container, 'Modal' ) ).toHaveLength( 0 );
		expect( markers( b.container, 'Modal' ) ).toHaveLength( 0 );

		click( openBtn( a.container ) );
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		await act( async () => {
			reopened.resolve( payload( formId ) );
			await reopened.promise;
		} );
		expect( hasTabs( a.container ) ).toBe( true );
	} );

	it( 'evicts a shared rejection and coalesces simultaneous retries', async () => {
		const formId = nextId();
		const fail = deferred();
		const retry = deferred();
		apiFetch
			.mockReturnValueOnce( fail.promise )
			.mockReturnValueOnce( retry.promise );

		const a = mountEmbed( { formId } );
		const b = mountEmbed( { formId } );
		click( openBtn( a.container ) );
		click( openBtn( b.container ) );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );

		await act( async () => {
			fail.reject( new Error( 'Shared failure' ) );
			await fail.promise.catch( () => {} );
		} );
		expect( btn( a.container, 'Retry' ) ).toBeTruthy();
		expect( btn( b.container, 'Retry' ) ).toBeTruthy();

		click( btn( a.container, 'Retry' ) );
		click( btn( b.container, 'Retry' ) );
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );

		await act( async () => {
			retry.resolve( payload( formId ) );
			await retry.promise;
		} );
		expect( hasTabs( a.container ) ).toBe( true );
		expect( hasTabs( b.container ) ).toBe( true );
	} );

	it.each( [
		[
			'label position',
			null,
			{ overrideLabelPosition: true, labelPosition: 'inside' },
		],
		[
			'redirect URL',
			'Confirmation',
			{ overrideRedirect: true, redirectUrl: 'https://thanks.example/' },
		],
	] )(
		'turning ON %s seeds the block attribute from form value',
		async ( _l, tab, patch ) => {
			const setAttributes = jest.fn();
			const { container } = mountEmbed( { setAttributes } );

			await openModal( container );
			if ( tab ) {
				click( btn( container, tab ) );
			}
			click( toggle( container ) );
			expect( setAttributes ).toHaveBeenCalledWith( patch );
		}
	);

	it( 'turning ON actions deep-copies envelopes, nested settings, and unavailable actions', async () => {
		const setAttributes = jest.fn();
		const { container } = mountEmbed( { setAttributes } );

		await openModal( container );
		click( btn( container, 'Actions' ) );
		click( toggle( container ) );

		const call = setAttributes.mock.calls.find(
			( [ p ] ) => p.overrideActions
		);
		const copied = call[ 0 ].actions;
		expect( copied ).toEqual( FORM_ACTIONS );
		expect( copied ).not.toBe( FORM_ACTIONS );
		expect( copied[ 0 ] ).not.toBe( FORM_ACTIONS[ 0 ] );
		expect( copied[ 0 ].settings ).not.toBe( FORM_ACTIONS[ 0 ].settings );
		expect( copied[ 1 ].settings.headers ).not.toBe(
			FORM_ACTIONS[ 1 ].settings.headers
		);
		expect( copied[ 1 ].settings.headers[ 0 ] ).not.toBe(
			FORM_ACTIONS[ 1 ].settings.headers[ 0 ]
		);

		copied[ 1 ].settings.headers[ 0 ].value = 'changed';
		expect( FORM_ACTIONS[ 1 ].settings.headers[ 0 ].value ).toBe(
			'%Message%'
		);
	} );

	it( 'uses shared action definitions and referenced-form descriptors', async () => {
		const { container } = mountEmbed();
		await openModal( container );
		click( btn( container, 'Actions' ) );
		const replyTo = Array.from(
			markers( container, 'SelectControl' )
		).find(
			( el ) => el.getAttribute( 'data-label' ) === 'Reply-To field'
		);

		expect( JSON.parse( replyTo.getAttribute( 'data-options' ) ) ).toEqual(
			[ '', 'legacy-email' ]
		);
		expect( container.textContent ).toContain( 'missing-provider' );
	} );

	it( 'blocks fallback writes after a fetch failure and retries explicitly', async () => {
		const formA = nextId();
		const formB = nextId();
		const setAttributes = jest.fn();
		let formBAttempts = 0;
		apiFetch.mockImplementation( ( { path } ) => {
			const id = parseInt( path.split( '/' ).pop(), 10 );
			if ( id === formB && formBAttempts++ === 0 ) {
				return Promise.reject( new Error( 'Form B unavailable' ) );
			}
			return Promise.resolve( payload( id ) );
		} );

		const view = mountEmbed( { formId: formA, setAttributes } );
		await openModal( view.container );
		click( btn( view.container, 'Actions' ) );

		act( () => {
			flushSync( () =>
				view.root.render( embedEl( { formId: formB, setAttributes } ) )
			);
			expect(
				view.container.querySelectorAll( '.pwforms-actions__card' )
			).toHaveLength( 0 );
		} );

		await flushMicrotasks( 4 );
		expect(
			view.container.querySelector(
				'[role="alert"][data-status="error"]'
			)
		).not.toBeNull();
		expect( toggle( view.container ) ).toBeNull();
		expect( setAttributes ).not.toHaveBeenCalled();

		click( btn( view.container, 'Retry' ) );
		await flushMicrotasks();
		click( btn( view.container, 'Actions' ) );
		click( toggle( view.container ) );

		const call = setAttributes.mock.calls.find(
			( [ p ] ) => p.overrideActions
		);
		expect( call[ 0 ].actions ).toEqual( FORM_ACTIONS );
		expect( formBAttempts ).toBe( 2 );
	} );

	it( 'keeps synthesized action identity across unrelated rerenders', async () => {
		const formId = nextId();
		const uuidSpy = jest
			.spyOn( globalThis.crypto, 'randomUUID' )
			.mockReturnValueOnce( 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa' )
			.mockReturnValue( 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb' );
		const unidentified = [
			{
				type: 'email',
				requirement: '',
				settings: {
					to: 'a@b.org',
					subject: 'S',
					fromName: '',
					replyToField: '',
				},
			},
		];
		const view = mountEmbed( {
			formId,
			attributes: { overrideActions: true, actions: unidentified },
		} );

		await openModal( view.container );
		click( btn( view.container, 'Actions' ) );
		const firstCard = view.container.querySelector(
			'.pwforms-actions__card'
		);

		view.rerender(
			embedEl( {
				formId,
				attributes: {
					overrideActions: true,
					actions: unidentified.map( ( a ) => ( {
						...a,
						settings: { ...a.settings },
					} ) ),
					redirectUrl: '/unrelated/',
				},
			} )
		);
		expect( view.container.querySelector( '.pwforms-actions__card' ) ).toBe(
			firstCard
		);
		expect( uuidSpy ).toHaveBeenCalledTimes( 1 );

		view.rerender(
			embedEl( {
				formId: nextId(),
				attributes: {
					overrideActions: true,
					actions: unidentified.map( ( a ) => ( {
						...a,
						settings: { ...a.settings },
					} ) ),
				},
			} )
		);
		await flushMicrotasks();
		expect( uuidSpy ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'keeps an explicitly empty action override empty', async () => {
		const { container } = mountEmbed( {
			attributes: { overrideActions: true, actions: [] },
		} );
		await openModal( container );
		click( btn( container, 'Actions' ) );
		expect(
			container.querySelectorAll( '.pwforms-actions__card' )
		).toHaveLength( 0 );
	} );

	it( 'shows the block value when ON and reverts to inheriting when turned OFF', async () => {
		const setAttributes = jest.fn();
		const { container } = mountEmbed( {
			attributes: { overrideLabelPosition: true, labelPosition: 'top' },
			setAttributes,
		} );

		await openModal( container );
		const group = markers( container, 'ToggleGroupControl' )[ 0 ];
		expect( group.getAttribute( 'data-value' ) ).toBe( 'top' );

		click( toggle( container ) );
		expect( setAttributes ).toHaveBeenCalledWith( {
			overrideLabelPosition: false,
		} );
	} );
} );
