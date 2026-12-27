const crypto = require( 'crypto' );
const fs = require( 'fs' );
const path = require( 'path' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const {
	cleanValidationRecords,
	rule,
	seedValidationForm,
	uuid,
	waitForFormsEditorReady,
} = require( './helpers/validation-fixtures' );
const {
	readRenderedGenerationAuthority,
} = require( './helpers/generation-authority' );

test.use( { trace: 'off', screenshot: 'off', video: 'off' } );
test.describe.configure( { mode: 'serial' } );

const ARTIFACTS = path.join( __dirname, 'artifacts', 'validation-rules' );
fs.mkdirSync( ARTIFACTS, { recursive: true } );

const hash = ( value ) =>
	crypto.createHash( 'sha256' ).update( value ).digest( 'hex' );
const isSemanticDelete = ( request ) =>
	request.method() === 'DELETE' ||
	( request.method() === 'POST' &&
		request.headers()[ 'x-http-method-override' ]?.toUpperCase() ===
			'DELETE' );
const isDraftCreateResponse = ( response ) =>
	response.request().method() === 'POST' &&
	new URL( response.url() ).pathname.endsWith( '/pwforms/v1/responses' );
const isAbandonmentResponse = ( response, responseId ) =>
	new URL( response.url() ).pathname.endsWith(
		`/pwforms/v1/responses/${ responseId }`
	) && isSemanticDelete( response.request() );
const expectSecretValue = async ( locator, expected ) => {
	const actual = await locator.inputValue();
	expect( {
		sha256: hash( actual ),
		bytes: Buffer.byteLength( actual ),
	} ).toEqual( {
		sha256: hash( expected ),
		bytes: Buffer.byteLength( expected ),
	} );
};
const passwordBlock = ( attributes = {} ) =>
	`<!-- wp:pwforms/textfield ${ JSON.stringify( {
		fieldKey: 'password',
		label: 'Password',
		inputType: 'password',
		autocomplete: 'new-password',
		...attributes,
	} ) } /-->`;
const nextButtons =
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- /wp:pwforms/buttons -->';
const submitButtons =
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Back","action":"previous"} /--><!-- wp:pwforms/button {"text":"Reset","action":"reset"} /--><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->';

const twoPagePasswordForm = ( caseInsensitive = false ) =>
	'<!-- wp:pwforms/page {"pageIndex":0} -->' +
	passwordBlock( { validationRules: [ rule( uuid( 1 ), 'required' ) ] } ) +
	nextButtons +
	'<!-- /wp:pwforms/page -->' +
	'<!-- wp:pwforms/page {"pageIndex":1} -->' +
	`<!-- wp:pwforms/textfield ${ JSON.stringify( {
		fieldKey: 'confirmation',
		label: 'Confirmation',
		inputType: 'password',
		autocomplete: 'new-password',
		validationRules: [
			rule(
				uuid( 2 ),
				'equals_field',
				{ fieldKey: 'password', caseInsensitive },
				'Values differ.'
			),
		],
	} ) } /-->` +
	submitButtons +
	'<!-- /wp:pwforms/page -->';

const submitDirect = async ( page, formId, values, sensitiveValues ) => {
	const authority = await readRenderedGenerationAuthority( page );
	return page.evaluate(
		async ( payload ) => {
			const response = await fetch( '/wp-json/pwforms/v1/submissions', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( payload ),
			} );
			return { status: response.status, body: await response.json() };
		},
		{
			form_id: formId,
			values,
			sensitive_values: sensitiveValues,
			source_url: page.url(),
			...authority,
		}
	);
};

const openActionsTab = async ( page, editor ) => {
	await editor.openDocumentSettingsSidebar();
	const panel = page.getByRole( 'button', {
		name: 'Form settings',
		exact: true,
	} );
	if ( 'false' === ( await panel.getAttribute( 'aria-expanded' ) ) ) {
		await panel.click();
	}
	await page
		.getByRole( 'button', { name: 'Form settings', exact: true } )
		.click();
	const modal = page.locator( '.pwforms-settings-modal' );
	await expect( modal ).toBeVisible();
	const actionsTab = modal.getByRole( 'tab', { name: 'Actions' } );
	if ( await actionsTab.count() ) {
		await actionsTab.click();
	} else {
		await modal
			.getByRole( 'button', { name: 'Actions', exact: true } )
			.click();
	}
	return modal;
};

const insertButtonFor = ( control ) =>
	control
		.locator(
			'xpath=ancestor::*[contains(@class,"pwforms-actions__placeholder-control")]'
		)
		.getByRole( 'button', { name: /^Insert field into / } );

const addAction = async ( page, modal, label ) => {
	await modal
		.getByRole( 'button', { name: 'Add action', exact: true } )
		.click();
	await page.getByRole( 'menuitem', { name: label } ).click();
};

test.describe( 'Transient Password validation and sensitive actions', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await cleanValidationRecords( requestUtils );
		await requestUtils
			.rest( { method: 'DELETE', path: '/pwforms-test/v1/captures' } )
			.catch( () => {} );
	} );

	test( 'scopes Password insertion to approved action bodies with a sensitive notice', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Sensitive action picker scope',
		} );
		await waitForFormsEditorReady( page );
		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			window.wp.data.dispatch( 'core/block-editor' ).resetBlocks( [
				createBlock( 'pwforms/textfield', {
					fieldKey: 'primary-password',
					label: 'Access code',
					inputType: 'password',
				} ),
				createBlock( 'pwforms/textfield', {
					fieldKey: 'public-note',
					label: 'Public note',
					inputType: 'text',
				} ),
			] );
		} );

		const modal = await openActionsTab( page, editor );
		const email = modal.locator( '.pwforms-actions__card' ).first();
		for ( const forbidden of [ 'Recipient email', 'Subject' ] ) {
			const control = email.getByRole( 'textbox', {
				name: forbidden,
				exact: true,
			} );
			await insertButtonFor( control ).click();
			await expect(
				page.getByRole( 'menuitem', {
					name: 'Access code — primary-password',
					exact: true,
				} )
			).toHaveCount( 0 );
			await insertButtonFor( control ).click();
		}

		const additional = email.getByRole( 'textbox', {
			name: 'Additional content',
			exact: true,
		} );
		const emailSensitive = additional.locator(
			'xpath=ancestor::*[contains(@class,"pwforms-actions__sensitive-control")]'
		);
		await expect( emailSensitive.getByText( 'Sensitive' ) ).toBeVisible();
		await expect( emailSensitive ).toContainText(
			'Use only a destination you trust.'
		);
		await insertButtonFor( additional ).click();
		await page
			.getByRole( 'menuitem', {
				name: 'Access code — primary-password',
				exact: true,
			} )
			.click();
		await expect( additional ).toHaveValue( '%primary-password%' );
		await emailSensitive.scrollIntoViewIfNeeded();
		await page.screenshot( {
			path: path.join( ARTIFACTS, 'editor-sensitive-action-desktop.png' ),
		} );

		await addAction( page, modal, 'Webhook' );
		const webhook = modal.locator( '.pwforms-actions__card' ).nth( 1 );
		const url = webhook.getByRole( 'textbox', {
			name: 'URL',
			exact: true,
		} );
		await insertButtonFor( url ).click();
		await expect(
			page.getByRole( 'menuitem', {
				name: 'Access code — primary-password',
				exact: true,
			} )
		).toHaveCount( 0 );
		await insertButtonFor( url ).click();
		await webhook
			.getByRole( 'combobox', { name: 'Body', exact: true } )
			.selectOption( 'raw' );
		const body = webhook.getByRole( 'textbox', {
			name: 'Raw body',
			exact: true,
		} );
		const webhookSensitive = body.locator(
			'xpath=ancestor::*[contains(@class,"pwforms-actions__sensitive-control")]'
		);
		await expect( webhookSensitive.getByText( 'Sensitive' ) ).toBeVisible();
		await insertButtonFor( body ).click();
		await page
			.getByRole( 'menuitem', {
				name: 'Access code — primary-password',
				exact: true,
			} )
			.click();
		await expect( body ).toHaveValue( '%primary-password%' );

		await page.setViewportSize( { width: 320, height: 800 } );
		await modal
			.getByRole( 'button', { name: 'Actions', exact: true } )
			.click();
		const narrowSensitive = modal
			.locator( '.pwforms-actions__sensitive-control' )
			.last();
		await narrowSensitive.scrollIntoViewIfNeeded();
		await page.screenshot( {
			path: path.join( ARTIFACTS, 'editor-sensitive-action-320.png' ),
		} );
		const bounds = await modal.evaluate( ( node ) => {
			const box = node.getBoundingClientRect();
			return {
				left: box.left,
				right: box.right,
				width: window.innerWidth,
			};
		} );
		expect( bounds.left ).toBeGreaterThanOrEqual( 0 );
		expect( bounds.right ).toBeLessThanOrEqual( bounds.width );
	} );

	test( 'preserves exact code points across pages, Back, and dependency revalidation', async ( {
		page,
		requestUtils,
	} ) => {
		const value = [ ' ', 'Cafe\u0301', ' ' ].join( '' );
		const composed = [ ' ', 'Caf\u00e9', ' ' ].join( '' );
		const { landing } = await seedValidationForm( requestUtils, {
			title: 'Password exact comparison',
			content: twoPagePasswordForm( false ),
		} );
		await page.goto( landing.link );
		const first = page.locator( 'input[name="password"]' );
		await first.fill( value );
		await page.getByRole( 'button', { name: 'Next' } ).click();
		const confirmation = page.locator( 'input[name="confirmation"]' );
		await confirmation.fill( composed );
		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect( confirmation ).toHaveAttribute( 'aria-invalid', 'true' );
		await confirmation.fill( value );
		await page.getByRole( 'button', { name: 'Back' } ).click();
		await expectSecretValue( first, value );
		await first.fill( `${ value }x` );
		await page.getByRole( 'button', { name: 'Next' } ).click();
		await expect( confirmation ).toHaveValue( '' );
		await confirmation.fill( value );
		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect( confirmation ).toHaveAttribute( 'aria-invalid', 'true' );
	} );

	test( 'supports explicit case-insensitive comparison while retaining surrounding spaces', async ( {
		page,
		requestUtils,
	} ) => {
		const firstValue = [ ' ', 'MiXeD', ' ' ].join( '' );
		const secondValue = [ ' ', 'mixed', ' ' ].join( '' );
		const { landing } = await seedValidationForm( requestUtils, {
			title: 'Password folded comparison',
			content: twoPagePasswordForm( true ),
		} );
		await page.goto( landing.link );
		await page.locator( 'input[name="password"]' ).fill( firstValue );
		await page.getByRole( 'button', { name: 'Next' } ).click();
		await page.locator( 'input[name="confirmation"]' ).fill( secondValue );
		const renderedForm = page.locator( '[data-pwforms-form]' );
		const locationBeforeSubmit = page.url();
		const completion = page.waitForResponse(
			( response ) =>
				response.request().method() === 'POST' &&
				/\/pwforms\/v1\/responses\/\d+\/complete(?:\?|$)/u.test(
					response.url()
				) &&
				response.status() === 200
		);
		await Promise.all( [
			completion,
			page.getByRole( 'button', { name: 'Send' } ).click(),
		] );
		expect( page.url() ).toBe( locationBeforeSubmit );
		const status = renderedForm.locator( '[data-pwforms-message]' );
		await expect( status ).toHaveClass( /is-success/ );
		await expect( status ).toBeFocused();
		await expect( renderedForm ).not.toHaveAttribute( 'aria-busy', 'true' );
		await expect( page.locator( 'input[name="password"]' ) ).toHaveValue(
			''
		);
		await expect( page.locator( 'input[name="confirmation"]' ) ).toHaveValue(
			''
		);
	} );

	test( 'reload clears memory-only values and Reset clears both visible and retained values', async ( {
		page,
		requestUtils,
	} ) => {
		const value = [ 'reload', '-', String( Date.now() ) ].join( '' );
		const { landing } = await seedValidationForm( requestUtils, {
			title: 'Password memory lifecycle',
			content: twoPagePasswordForm(),
		} );
		await page.goto( landing.link );
		await page.locator( 'input[name="password"]' ).fill( value );
		await page.getByRole( 'button', { name: 'Next' } ).click();
		await page.reload();
		await expect( page.locator( 'input[name="password"]' ) ).toHaveValue(
			''
		);

		await page.locator( 'input[name="password"]' ).fill( value );
		const secondCreate = page.waitForResponse( isDraftCreateResponse );
		await page.getByRole( 'button', { name: 'Next' } ).click();
		const secondDraft = await ( await secondCreate ).json();
		await page.locator( 'input[name="confirmation"]' ).fill( value );
		page.once( 'dialog', ( dialog ) => dialog.accept() );
		const abandonment = page.waitForResponse( ( response ) =>
			isAbandonmentResponse( response, secondDraft.response_id )
		);
		await page.getByRole( 'button', { name: 'Reset' } ).click();
		expect( ( await abandonment ).status() ).toBe( 204 );
		await expect(
			page.locator( '.pwforms-page[data-page-index="0"]' )
		).toBeVisible();
		await expect( page.locator( 'input[name="password"]' ) ).toHaveValue(
			''
		);
	} );

	test( 'retains memory after a failed request and retries one navigation sequence', async ( {
		page,
		requestUtils,
	} ) => {
		const value = [ 'retry', '-', String( Date.now() ) ].join( '' );
		const { landing } = await seedValidationForm( requestUtils, {
			title: 'Password network retry',
			content: twoPagePasswordForm(),
		} );
		await page.goto( landing.link );
		let failed = false;
		await page.route( '**/pwforms/v1/responses**', async ( route ) => {
			if ( ! failed ) {
				failed = true;
				await route.abort( 'failed' );
				return;
			}
			await route.continue();
		} );
		const first = page.locator( 'input[name="password"]' );
		await first.fill( value );
		await page.getByRole( 'button', { name: 'Next' } ).click();
		await expectSecretValue( first, value );
		await page.getByRole( 'button', { name: 'Next' } ).click();
		await expect(
			page.locator( '.pwforms-page[data-page-index="1"]' )
		).toBeVisible();
		await page.unroute( '**/pwforms/v1/responses**' );
	} );

	test( 'keeps two form instances isolated', async ( {
		page,
		requestUtils,
	} ) => {
		const value = [ 'isolated', '-', String( Date.now() ) ].join( '' );
		const { landing } = await seedValidationForm( requestUtils, {
			title: 'Password instance isolation',
			content: twoPagePasswordForm(),
			embedCount: 2,
		} );
		await page.goto( landing.link );
		const forms = page.locator( 'form[data-pwforms-form]' );
		await forms.nth( 0 ).locator( 'input[name="password"]' ).fill( value );
		await forms.nth( 0 ).getByRole( 'button', { name: 'Next' } ).click();
		await expect(
			forms.nth( 0 ).locator( '.pwforms-page[data-page-index="1"]' )
		).toBeVisible();
		await expect(
			forms.nth( 1 ).locator( '.pwforms-page[data-page-index="0"]' )
		).toBeVisible();
		await expect(
			forms.nth( 1 ).locator( 'input[name="password"]' )
		).toHaveValue( '' );
	} );

	test( 'uses a preceding Password only in Boolean validation and never persists it', async ( {
		page,
		requestUtils,
	} ) => {
		const shortValue = crypto.randomBytes( 3 ).toString( 'hex' );
		const acceptedValue = crypto.randomBytes( 12 ).toString( 'hex' );
		const content =
			'<!-- wp:pwforms/page {"pageIndex":0} -->' +
			passwordBlock( {
				validationRules: [ rule( uuid( 1 ), 'required' ) ],
			} ) +
			nextButtons +
			'<!-- /wp:pwforms/page -->' +
			'<!-- wp:pwforms/page {"pageIndex":1} -->' +
			`<!-- wp:pwforms/textfield ${ JSON.stringify( {
				fieldKey: 'confirmation',
				label: 'Confirmation',
				validationRules: [
					rule(
						uuid( 2 ),
						'custom_formula',
						{ formula: '=length(%password%) >= 12' },
						'Password condition failed.'
					),
				],
			} ) } /-->` +
			submitButtons +
			'<!-- /wp:pwforms/page -->';
		const { form, landing } = await seedValidationForm( requestUtils, {
			title: 'Password Boolean validation scope',
			content,
		} );

		await page.goto( landing.link );
		await page.locator( 'input[name="password"]' ).fill( shortValue );
		await page.getByRole( 'button', { name: 'Next' } ).click();
		const confirmation = page.locator( 'input[name="confirmation"]' );
		await confirmation.fill( 'Ready' );
		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect( confirmation ).toHaveAttribute( 'aria-invalid', 'true' );
		await expect(
			page.getByText( 'Password condition failed.', { exact: true } )
		).toBeVisible();

		await page.getByRole( 'button', { name: 'Back' } ).click();
		await page.locator( 'input[name="password"]' ).fill( acceptedValue );
		await page.getByRole( 'button', { name: 'Next' } ).click();
		await confirmation.fill( 'Ready' );
		const renderedForm = page.locator( '[data-pwforms-form]' );
		const locationBeforeSubmit = page.url();
		const completion = page.waitForResponse(
			( response ) =>
				response.request().method() === 'POST' &&
				/\/pwforms\/v1\/responses\/\d+\/complete(?:\?|$)/u.test(
					response.url()
				) &&
				response.status() === 200
		);
		await Promise.all( [
			completion,
			page.getByRole( 'button', { name: 'Send' } ).click(),
		] );
		expect( page.url() ).toBe( locationBeforeSubmit );
		const status = renderedForm.locator( '[data-pwforms-message]' );
		await expect( status ).toHaveClass( /is-success/ );
		await expect( status ).toBeFocused();
		await expect( renderedForm ).not.toHaveAttribute( 'aria-busy', 'true' );
		await expect( page.locator( 'input[name="password"]' ) ).toHaveValue(
			''
		);
		await expect( confirmation ).toHaveValue( '' );

		const saved = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ form.id }`,
			params: { context: 'edit' },
		} );
		const serialized = JSON.stringify( saved );
		expect( serialized.includes( shortValue ) ).toBe( false );
		expect( serialized.includes( acceptedValue ) ).toBe( false );
		expect( serialized ).not.toContain( 'defaultValue' );
		expect( serialized ).not.toContain( 'visibilityRules' );
	} );

	test( 'delivers only explicitly selected values and redacts automatic output and stored records', async ( {
		page,
		requestUtils,
	} ) => {
		const value = [ 'action', '-', String( Date.now() ), '-value' ].join(
			''
		);
		const digest = hash( value );
		const actions = [
			{
				id: '11111111-1111-4111-8111-111111111111',
				type: 'email',
				requirement: '',
				settings: {
					to: 'capture@example.org',
					subject: 'Sensitive action proof',
					fromName: '',
					replyToField: '',
					additionalContent: '%Password%',
				},
			},
			{
				id: '22222222-2222-4222-8222-222222222222',
				type: 'webhook',
				requirement: '',
				settings: {
					url: 'https://example.com/capture',
					method: 'POST',
					headers: [],
					bodyMode: 'raw',
					body: '%Password%',
				},
			},
		];
		const { landing } = await seedValidationForm( requestUtils, {
			title: 'Sensitive action delivery',
			content:
				passwordBlock() +
				'<!-- wp:pwforms/textfield {"fieldKey":"public","label":"Public"} /-->' +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
			meta: { _pwforms_actions: actions },
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/pwforms-test/v1/captures/probe',
			data: { sha256: digest, bytes: Buffer.byteLength( value ) },
		} );
		await page.goto( landing.link );
		await page.locator( 'input[name="password"]' ).fill( value );
		await page.locator( 'input[name="public"]' ).fill( 'Safe value' );
		const submission = page.waitForResponse(
			( response ) =>
				response.request().method() === 'POST' &&
				response.url().includes( '/pwforms/v1/submissions' ) &&
				response.status() === 200
		);
		await page.getByRole( 'button', { name: 'Send' } ).click();
		await submission;
		await expect( page.locator( 'input[name="password"]' ) ).toHaveValue(
			''
		);

		const captures = await requestUtils.rest( {
			path: '/pwforms-test/v1/captures',
		} );
		expect( captures.mail ).toHaveLength( 1 );
		expect( captures.mail[ 0 ].probe_match ).toBe( true );
		expect( captures.webhooks ).toHaveLength( 1 );
		expect( captures.webhooks[ 0 ].body_sha256 ).toBe( digest );
		expect( captures.webhooks[ 0 ].body_bytes ).toBe(
			Buffer.byteLength( value )
		);

		const submissions = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'publish' },
		} );
		expect( submissions ).toHaveLength( 1 );
		const serialized = JSON.stringify( submissions[ 0 ] );
		expect( hash( serialized ) ).not.toBe( digest );
		expect( serialized.includes( value ) ).toBe( false );
		expect( serialized ).toContain( 'Safe value' );
	} );

	test( 'ignores dormant raw-body Password text for JSON and no-body Webhooks', async ( {
		page,
		requestUtils,
	} ) => {
		for ( const bodyMode of [ 'json', 'none' ] ) {
			const { landing } = await seedValidationForm( requestUtils, {
				title: `Dormant sensitive Webhook ${ bodyMode }`,
				content:
					passwordBlock() +
					'<!-- wp:pwforms/textfield {"fieldKey":"public","label":"Public"} /-->' +
					'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
				meta: {
					_pwforms_actions: [
						{
							id: uuid( bodyMode === 'json' ? 31 : 32 ),
							type: 'webhook',
							requirement: '',
							settings: {
								url: 'https://example.com/capture',
								method: 'POST',
								headers: [],
								bodyMode,
								body: '%Missing Password%',
							},
						},
					],
				},
			} );
			await page.goto( landing.link );
			await page.locator( 'input[name="public"]' ).fill( 'Safe value' );
			const submission = page.waitForResponse(
				( response ) =>
					response.request().method() === 'POST' &&
					response.url().includes( '/pwforms/v1/submissions' ) &&
					response.status() === 200
			);
			await page.getByRole( 'button', { name: 'Send' } ).click();
			await submission;
		}

		const captures = await requestUtils.rest( {
			path: '/pwforms-test/v1/captures',
		} );
		expect( captures.webhooks ).toHaveLength( 2 );
		const submissions = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'publish' },
		} );
		expect( submissions ).toHaveLength( 2 );
		expect( JSON.stringify( submissions ) ).not.toContain(
			'Missing Password'
		);
	} );

	test( 'rejects missing and forged Webhook Password destinations before storage or transport', async ( {
		page,
		requestUtils,
	} ) => {
		const cases = [
			{
				title: 'Missing raw-body Password',
				url: 'https://example.com/capture',
				headers: [],
				body: '%Password%',
				fillPassword: false,
			},
			{
				title: 'Forged Password URL',
				url: 'https://example.com/%Password%',
				headers: [],
				body: 'Safe body',
				fillPassword: true,
			},
			{
				title: 'Forged Password header',
				url: 'https://example.com/capture',
				headers: [ { key: 'X-Secret', value: '%Password%' } ],
				body: 'Safe body',
				fillPassword: true,
			},
			{
				title: 'Forged Password formula',
				url: 'https://example.com/capture',
				headers: [],
				body: '(=%Password%)',
				fillPassword: true,
			},
		];

		for ( const [ index, fixture ] of cases.entries() ) {
			const action = {
				id: uuid( 40 + index ),
				type: 'webhook',
				requirement: '',
				settings: {
					url: 'https://example.com/capture',
					method: 'POST',
					headers: [],
					bodyMode: 'raw',
					body: 0 === index ? '%Password%' : 'Safe body',
				},
			};
			const { form, landing } = await seedValidationForm( requestUtils, {
				title: fixture.title,
				content:
					passwordBlock() +
					'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
				meta: { _pwforms_actions: [ action ] },
			} );
			if ( 0 !== index ) {
				const historical = structuredClone( action );
				historical.settings.url = fixture.url;
				historical.settings.headers = fixture.headers;
				historical.settings.body = fixture.body;
				await requestUtils.rest( {
					method: 'POST',
					path: `/pwforms-test/v1/raw-actions/${ form.id }`,
					data: { actions: [ historical ] },
				} );
			}
			await page.goto( landing.link );
			if ( fixture.fillPassword ) {
				await page.locator( 'input[name="password"]' ).fill( 'secret' );
			}
			const rejection = page.waitForResponse(
				( response ) =>
					response.request().method() === 'POST' &&
					response.url().includes( '/pwforms/v1/submissions' ) &&
					response.status() === 400
			);
			await page.getByRole( 'button', { name: 'Send' } ).click();
			await rejection;
		}

		const captures = await requestUtils.rest( {
			path: '/pwforms-test/v1/captures',
		} );
		expect( captures.webhooks ).toHaveLength( 0 );
		const submissions = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'publish,draft' },
		} );
		expect( submissions ).toHaveLength( 0 );
	} );

	test( 'rejects malformed sensitive request members without persistence or actions', async ( {
		page,
		requestUtils,
	} ) => {
		const value = [ 'edge', '-', String( Date.now() ) ].join( '' );
		const { form, landing } = await seedValidationForm( requestUtils, {
			title: 'Sensitive request boundary',
			content:
				passwordBlock() +
				'<!-- wp:pwforms/textfield {"fieldKey":"public","label":"Public"} /-->' +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
		} );
		await page.goto( landing.link );
		const cases = [
			{ unknown: value },
			{ public: value },
			{ password: [ value ] },
			{ password: `${ value }\u0001` },
			{ password: 'x'.repeat( 4097 ) },
		];
		for ( const sensitive of cases ) {
			const response = await submitDirect(
				page,
				form.id,
				{ public: 'Safe' },
				sensitive
			);
			expect( response.status ).toBe( 400 );
		}
		const submissions = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'publish,draft' },
		} );
		expect( submissions ).toHaveLength( 0 );
		const captures = await requestUtils.rest( {
			path: '/pwforms-test/v1/captures',
		} );
		expect( captures.mail ).toHaveLength( 0 );
		expect( captures.webhooks ).toHaveLength( 0 );
	} );
} );
