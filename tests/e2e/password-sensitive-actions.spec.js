/**
 * Transient Password validation and sensitive-action E2E coverage.
 *
 * @package PressWOW\Forms\Tests
 */

// Playwright otherwise writes an automatic ARIA snapshot after a failure. That
// snapshot could retain the current value of a Password control.
process.env.PLAYWRIGHT_NO_COPY_PROMPT = '1';

const crypto = require( 'crypto' );
const { test, expect } = require( './helpers/test-fixture' );
const { openSettingsModal, waitForFormsEditorReady } = require( './helpers/editor' );
const {
	buttonsMarkup,
	fieldMarkup,
	getCaptures,
	getSubmissions,
	pageMarkup,
	seedFormAndPage,
	uuid,
	validationRule,
} = require( './helpers/fixtures' );
const { readRenderedGenerationAuthority } = require( './helpers/generation-authority' );

test.use( { trace: 'off', screenshot: 'off', video: 'off' } );
test.describe.configure( { mode: 'serial' } );

const hash = ( value ) => crypto.createHash( 'sha256' ).update( value ).digest( 'hex' );
const allowEndpoint = ( fragment ) => ( entry ) =>
	typeof entry.url === 'function' && entry.url().includes( fragment );
const fieldInput = ( scope, name ) => scope.locator( `input[name="${ name }"]` );
const clickButton = ( scope, name ) => scope.getByRole( 'button', { name } ).click();

const isSemanticDelete = ( request ) =>
	request.method() === 'DELETE' ||
	( request.method() === 'POST' &&
		request.headers()[ 'x-http-method-override' ]?.toUpperCase() === 'DELETE' );

const isDraftCreateResponse = ( response ) =>
	response.request().method() === 'POST' &&
	new URL( response.url() ).pathname.endsWith( '/pwforms/v1/responses' );

const isAbandonmentResponse = ( response, responseId ) =>
	new URL( response.url() ).pathname.endsWith( `/pwforms/v1/responses/${ responseId }` ) &&
	isSemanticDelete( response.request() );

const expectSecretValue = async ( locator, expected ) => {
	const actual = await locator.inputValue();
	expect( { sha256: hash( actual ), bytes: Buffer.byteLength( actual ) } ).toEqual( {
		sha256: hash( expected ),
		bytes: Buffer.byteLength( expected ),
	} );
};

const passwordBlock = ( attributes = {} ) =>
	fieldMarkup( 'textfield', {
		fieldKey: 'password',
		label: 'Password',
		inputType: 'password',
		autocomplete: 'new-password',
		...attributes,
	} );

const nextButtons = buttonsMarkup( [ { text: 'Next', action: 'next' } ] );
const multiPageSubmitButtons = buttonsMarkup( [
	{ text: 'Back', action: 'previous' },
	{ text: 'Reset', action: 'reset' },
	{ text: 'Send', action: 'submit' },
] );
const sendButton = buttonsMarkup( [ { text: 'Send', action: 'submit' } ] );

const singlePagePasswordForm = ( { withPublic = true } = {} ) =>
	passwordBlock() +
	( withPublic ? fieldMarkup( 'textfield', { fieldKey: 'public', label: 'Public' } ) : '' ) +
	sendButton;

const twoPagePasswordForm = ( confirmationAttrs ) =>
	pageMarkup(
		[
			passwordBlock( { validationRules: [ validationRule( uuid( 1 ), 'required' ) ] } ),
			nextButtons,
		],
		{ pageIndex: 0 }
	) +
	pageMarkup(
		[
			fieldMarkup( 'textfield', {
				fieldKey: 'confirmation',
				label: 'Confirmation',
				...confirmationAttrs,
			} ),
			multiPageSubmitButtons,
		],
		{ pageIndex: 1 }
	);

const twoPageEqualsPasswordForm = ( caseInsensitive = false ) =>
	twoPagePasswordForm( {
		inputType: 'password',
		autocomplete: 'new-password',
		validationRules: [
			validationRule(
				uuid( 2 ),
				'equals_field',
				{ fieldKey: 'password', caseInsensitive },
				'Values differ.'
			),
		],
	} );

const webhookAction = ( id, settings = {} ) => ( {
	id,
	type: 'webhook',
	requirement: '',
	settings: {
		url: 'https://example.com/capture',
		method: 'POST',
		headers: [],
		bodyMode: 'raw',
		body: '%Password%',
		...settings,
	},
} );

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
	const { modal } = await openSettingsModal( page, editor );
	const actionsTab = modal.getByRole( 'tab', { name: 'Actions' } );
	if ( await actionsTab.count() ) {
		await actionsTab.click();
	} else {
		await modal.getByRole( 'button', { name: 'Actions', exact: true } ).click();
	}
	await expect( modal.locator( '.pwforms-settings__field-descriptors-loading' ) ).toHaveCount( 0 );
	return modal;
};

const insertButtonFor = ( control ) =>
	control
		.locator( 'xpath=ancestor::*[contains(@class,"pwforms-actions__placeholder-control")]' )
		.getByRole( 'button', { name: /^Insert field into / } );

const addAction = async ( page, modal, label ) => {
	await modal.getByRole( 'button', { name: 'Add action', exact: true } ).click();
	await page.getByRole( 'menuitem', { name: label } ).click();
};

const waitForSubmission = ( page, expectedStatus ) =>
	page.waitForResponse(
		( response ) =>
			response.request().method() === 'POST' &&
			response.url().includes( '/pwforms/v1/submissions' ) &&
			response.status() === expectedStatus
	);

const completeAndVerifyReset = async ( page, clearedFieldNames ) => {
	const renderedForm = page.locator( '[data-pwforms-form]' );
	const locationBeforeSubmit = page.url();
	const completion = page.waitForResponse(
		( response ) =>
			response.request().method() === 'POST' &&
			/\/pwforms\/v1\/responses\/\d+\/complete(?:\?|$)/u.test( response.url() ) &&
			response.status() === 200
	);
	const [ response ] = await Promise.all( [ completion, clickButton( page, 'Send' ) ] );
	expect( await response.json() ).toMatchObject( {
		success: true,
		confirmation: { redirect_url: '' },
	} );
	expect( page.url() ).toBe( locationBeforeSubmit );
	const status = renderedForm.locator( '[data-pwforms-message]' );
	await expect( status ).toHaveClass( /is-success/ );
	await expect( status ).toBeFocused();
	await expect( renderedForm ).not.toHaveAttribute( 'aria-busy', 'true' );
	for ( const name of clearedFieldNames ) {
		await expect( fieldInput( page, name ) ).toHaveValue( '' );
	}
};

test.describe( 'Transient Password validation and sensitive actions', () => {
	test( 'scopes Password insertion to approved action bodies with a sensitive notice', async ( { admin, editor, page } ) => {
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
		const passwordMenuItem = page.getByRole( 'menuitem', {
			name: 'Access code — primary-password',
			exact: true,
		} );
		const expectPasswordExcluded = async ( control ) => {
			await insertButtonFor( control ).click();
			await expect( passwordMenuItem ).toHaveCount( 0 );
			await insertButtonFor( control ).click();
		};
		const insertPasswordIntoSensitive = async ( control ) => {
			const container = control.locator(
				'xpath=ancestor::*[contains(@class,"pwforms-actions__sensitive-control")]'
			);
			await expect( container ).toBeVisible();
			await insertButtonFor( control ).click();
			await passwordMenuItem.click();
			await expect( control ).toHaveValue( '%primary-password%' );
		};

		// Brand-new forms start with one canonical Email action.
		const email = modal.locator( '.pwforms-actions__card' ).first();
		for ( const forbidden of [ 'Recipient email', 'Subject' ] ) {
			await expectPasswordExcluded(
				email.getByRole( 'textbox', { name: forbidden, exact: true } )
			);
		}
		await insertPasswordIntoSensitive(
			email.getByRole( 'textbox', { name: 'Additional content', exact: true } ),
			true
		);

		await addAction( page, modal, 'Webhook' );
		const webhook = modal.locator( '.pwforms-actions__card' ).nth( 1 );
		await expectPasswordExcluded( webhook.getByRole( 'textbox', { name: 'URL', exact: true } ) );
		await webhook.getByRole( 'combobox', { name: 'Body', exact: true } ).selectOption( 'raw' );
		await insertPasswordIntoSensitive(
			webhook.getByRole( 'textbox', { name: 'Raw body', exact: true } )
		);

		await page.setViewportSize( { width: 320, height: 800 } );
		await modal.getByRole( 'button', { name: 'Actions', exact: true } ).click();
		const bounds = await modal.evaluate( ( node ) => {
			const box = node.getBoundingClientRect();
			return { left: box.left, right: box.right, width: window.innerWidth };
		} );
		expect( bounds.left ).toBeGreaterThanOrEqual( 0 );
		expect( bounds.right ).toBeLessThanOrEqual( bounds.width );
	} );

	test( 'preserves exact code points across pages, Back, and dependency revalidation', async ( { allowFailedResponses, page, requestUtils } ) => {
		allowFailedResponses( allowEndpoint( '/pwforms/v1/responses' ) );
		const value = ' Cafe\u0301 ';
		const composed = ' Caf\u00e9 ';
		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Password exact comparison',
			content: twoPageEqualsPasswordForm( false ),
		} );

		await page.goto( landing.link );
		const first = fieldInput( page, 'password' );
		await first.fill( value );
		await clickButton( page, 'Next' );
		const confirmation = fieldInput( page, 'confirmation' );
		await confirmation.fill( composed );
		await clickButton( page, 'Send' );
		await expect( confirmation ).toHaveAttribute( 'aria-invalid', 'true' );

		await confirmation.fill( value );
		await clickButton( page, 'Back' );
		await expectSecretValue( first, value );
		await first.fill( `${ value }x` );
		await clickButton( page, 'Next' );
		await expect( confirmation ).toHaveValue( '' );
		await confirmation.fill( value );
		await clickButton( page, 'Send' );
		await expect( confirmation ).toHaveAttribute( 'aria-invalid', 'true' );
	} );

	test( 'supports explicit case-insensitive comparison while retaining surrounding spaces', async ( { page, requestUtils } ) => {
		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Password folded comparison',
			content: twoPageEqualsPasswordForm( true ),
		} );

		await page.goto( landing.link );
		await fieldInput( page, 'password' ).fill( ' MiXeD ' );
		await clickButton( page, 'Next' );
		await fieldInput( page, 'confirmation' ).fill( ' mixed ' );
		await completeAndVerifyReset( page, [ 'password', 'confirmation' ] );
	} );

	test( 'reload clears memory-only values and Reset clears both visible and retained values', async ( { page, requestUtils } ) => {
		const value = `reload-${ Date.now() }`;
		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Password memory lifecycle',
			content: twoPageEqualsPasswordForm(),
		} );

		await page.goto( landing.link );
		await fieldInput( page, 'password' ).fill( value );
		await clickButton( page, 'Next' );
		await page.reload();
		await expect( fieldInput( page, 'password' ) ).toHaveValue( '' );

		await fieldInput( page, 'password' ).fill( value );
		const secondCreate = page.waitForResponse( isDraftCreateResponse );
		await clickButton( page, 'Next' );
		const secondDraft = await ( await secondCreate ).json();
		await fieldInput( page, 'confirmation' ).fill( value );
		page.once( 'dialog', ( dialog ) => dialog.accept() );
		const abandonment = page.waitForResponse( ( response ) =>
			isAbandonmentResponse( response, secondDraft.response_id )
		);
		await clickButton( page, 'Reset' );
		expect( ( await abandonment ).status() ).toBe( 204 );
		await expect( page.locator( '.pwforms-page[data-page-index="0"]' ) ).toBeVisible();
		await expect( fieldInput( page, 'password' ) ).toHaveValue( '' );
	} );

	test( 'retains memory after a failed request and retries one navigation sequence', async ( { allowFailedResponses, page, requestUtils } ) => {
		allowFailedResponses( allowEndpoint( '/pwforms/v1/responses' ) );
		const value = `retry-${ Date.now() }`;
		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Password network retry',
			content: twoPageEqualsPasswordForm(),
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
		const first = fieldInput( page, 'password' );
		await first.fill( value );
		await clickButton( page, 'Next' );
		await expectSecretValue( first, value );
		await clickButton( page, 'Next' );
		await expect( page.locator( '.pwforms-page[data-page-index="1"]' ) ).toBeVisible();
		await page.unroute( '**/pwforms/v1/responses**' );
	} );

	test( 'keeps two form instances isolated', async ( { page, requestUtils } ) => {
		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Password instance isolation',
			content: twoPageEqualsPasswordForm(),
			embedCount: 2,
		} );

		await page.goto( landing.link );
		const forms = page.locator( 'form[data-pwforms-form]' );
		await fieldInput( forms.nth( 0 ), 'password' ).fill( `isolated-${ Date.now() }` );
		await clickButton( forms.nth( 0 ), 'Next' );
		await expect( forms.nth( 0 ).locator( '.pwforms-page[data-page-index="1"]' ) ).toBeVisible();
		await expect( forms.nth( 1 ).locator( '.pwforms-page[data-page-index="0"]' ) ).toBeVisible();
		await expect( fieldInput( forms.nth( 1 ), 'password' ) ).toHaveValue( '' );
	} );

	test( 'uses a preceding Password only in Boolean validation and never persists it', async ( { allowFailedResponses, page, requestUtils } ) => {
		allowFailedResponses( allowEndpoint( '/pwforms/v1/responses' ) );
		const shortValue = crypto.randomBytes( 3 ).toString( 'hex' );
		const acceptedValue = crypto.randomBytes( 12 ).toString( 'hex' );
		const { form, landing } = await seedFormAndPage( requestUtils, {
			title: 'Password Boolean validation scope',
			content: twoPagePasswordForm( {
				validationRules: [
					validationRule(
						uuid( 2 ),
						'custom_formula',
						{ formula: '=length(%password%) >= 12' },
						'Password condition failed.'
					),
				],
			} ),
		} );

		await page.goto( landing.link );
		await fieldInput( page, 'password' ).fill( shortValue );
		await clickButton( page, 'Next' );
		const confirmation = fieldInput( page, 'confirmation' );
		await confirmation.fill( 'Ready' );
		await clickButton( page, 'Send' );
		await expect( confirmation ).toHaveAttribute( 'aria-invalid', 'true' );
		await expect( page.getByText( 'Password condition failed.', { exact: true } ) ).toBeVisible();

		await clickButton( page, 'Back' );
		await fieldInput( page, 'password' ).fill( acceptedValue );
		await clickButton( page, 'Next' );
		await confirmation.fill( 'Ready' );
		await completeAndVerifyReset( page, [ 'password', 'confirmation' ] );

		const submissions = await getSubmissions( requestUtils, { per_page: 10, status: 'publish,draft' } );
		expect( submissions ).toHaveLength( 1 );
		const serializedSubmission = JSON.stringify( submissions[ 0 ] );
		expect( serializedSubmission.includes( shortValue ) ).toBe( false );
		expect( serializedSubmission.includes( acceptedValue ) ).toBe( false );
		expect( serializedSubmission ).toContain( 'Ready' );

		const savedForm = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ form.id }`,
			params: { context: 'edit' },
		} );
		const serializedForm = JSON.stringify( savedForm );
		expect( serializedForm.includes( shortValue ) ).toBe( false );
		expect( serializedForm.includes( acceptedValue ) ).toBe( false );
	} );

	test( 'delivers only explicitly selected values and redacts automatic output and stored records', async ( { page, requestUtils } ) => {
		const value = `action-${ Date.now() }-value`;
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
			webhookAction( '22222222-2222-4222-8222-222222222222' ),
		];
		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Sensitive action delivery',
			content: singlePagePasswordForm(),
			meta: { _pwforms_actions: actions },
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/pwforms-test/v1/captures/probe',
			data: { sha256: digest, bytes: Buffer.byteLength( value ) },
		} );

		await page.goto( landing.link );
		await fieldInput( page, 'password' ).fill( value );
		await fieldInput( page, 'public' ).fill( 'Safe value' );
		const submission = waitForSubmission( page, 200 );
		await clickButton( page, 'Send' );
		expect( await ( await submission ).json() ).toMatchObject( {
			success: true,
			confirmation: { redirect_url: '' },
		} );
		await expect( fieldInput( page, 'password' ) ).toHaveValue( '' );

		const captures = await getCaptures( requestUtils );
		expect( captures.mail ).toHaveLength( 1 );
		expect( captures.mail[ 0 ].probe_match ).toBe( true );
		expect( captures.webhooks ).toHaveLength( 1 );
		expect( captures.webhooks[ 0 ].body_sha256 ).toBe( digest );
		expect( captures.webhooks[ 0 ].body_bytes ).toBe( Buffer.byteLength( value ) );

		const submissions = await getSubmissions( requestUtils, { per_page: 10, status: 'publish' } );
		expect( submissions ).toHaveLength( 1 );
		const serialized = JSON.stringify( submissions[ 0 ] );
		expect( serialized.includes( value ) ).toBe( false );
		expect( serialized ).toContain( 'Safe value' );
	} );

	test( 'ignores dormant raw-body Password text for JSON and no-body Webhooks', async ( { page, requestUtils } ) => {
		for ( const bodyMode of [ 'json', 'none' ] ) {
			const { landing } = await seedFormAndPage( requestUtils, {
				title: `Dormant sensitive Webhook ${ bodyMode }`,
				content: singlePagePasswordForm(),
				meta: {
					_pwforms_actions: [
						webhookAction( uuid( bodyMode === 'json' ? 31 : 32 ), {
							bodyMode,
							body: '%Missing Password%',
						} ),
					],
				},
			} );
			await page.goto( landing.link );
			await fieldInput( page, 'public' ).fill( 'Safe value' );
			const submission = waitForSubmission( page, 200 );
			await clickButton( page, 'Send' );
			await submission;
		}

		expect( ( await getCaptures( requestUtils ) ).webhooks ).toHaveLength( 2 );
		const submissions = await getSubmissions( requestUtils, { per_page: 10, status: 'publish' } );
		expect( submissions ).toHaveLength( 2 );
		expect( JSON.stringify( submissions ) ).not.toContain( 'Missing Password' );
	} );

	test( 'rejects missing and forged Webhook Password destinations before storage or transport', async ( { allowFailedResponses, page, requestUtils } ) => {
		allowFailedResponses( allowEndpoint( '/pwforms/v1/submissions' ) );
		const cases = [
			{ title: 'Missing raw-body Password', body: '%Password%', fillPassword: false },
			{ title: 'Forged Password URL', url: 'https://example.com/%Password%' },
			{ title: 'Forged Password header', headers: [ { key: 'X-Secret', value: '%Password%' } ] },
			{ title: 'Forged Password formula', body: '(=%Password%)' },
		];

		for ( const [ index, fixture ] of cases.entries() ) {
			const action = webhookAction( uuid( 40 + index ), {
				body: index === 0 ? '%Password%' : 'Safe body',
			} );
			const { form, landing } = await seedFormAndPage( requestUtils, {
				title: fixture.title,
				content: singlePagePasswordForm( { withPublic: false } ),
				meta: { _pwforms_actions: [ action ] },
			} );
			if ( index !== 0 ) {
				const historical = webhookAction( action.id, {
					url: fixture.url ?? 'https://example.com/capture',
					headers: fixture.headers ?? [],
					body: fixture.body ?? 'Safe body',
				} );
				await requestUtils.rest( {
					method: 'POST',
					path: `/pwforms-test/v1/raw-actions/${ form.id }`,
					data: { actions: [ historical ] },
				} );
			}
			await page.goto( landing.link );
			if ( fixture.fillPassword ?? true ) {
				await fieldInput( page, 'password' ).fill( 'secret' );
			}
			const rejection = waitForSubmission( page, 400 );
			await clickButton( page, 'Send' );
			await rejection;
		}

		expect( ( await getCaptures( requestUtils ) ).webhooks ).toHaveLength( 0 );
		expect(
			await getSubmissions( requestUtils, { per_page: 10, status: 'publish,draft' } )
		).toHaveLength( 0 );
	} );

	test( 'rejects malformed sensitive request members without persistence or actions', async ( { allowFailedResponses, page, requestUtils } ) => {
		allowFailedResponses( allowEndpoint( '/pwforms/v1/submissions' ) );
		const value = `edge-${ Date.now() }`;
		const { form, landing } = await seedFormAndPage( requestUtils, {
			title: 'Sensitive request boundary',
			content: singlePagePasswordForm(),
		} );
		await page.goto( landing.link );

		for ( const sensitive of [
			{ unknown: value },
			{ public: value },
			{ password: [ value ] },
			{ password: `${ value }\u0001` },
			{ password: 'x'.repeat( 4097 ) },
		] ) {
			const response = await submitDirect( page, form.id, { public: 'Safe' }, sensitive );
			expect( response.status ).toBe( 400 );
		}

		expect(
			await getSubmissions( requestUtils, { per_page: 10, status: 'publish,draft' } )
		).toHaveLength( 0 );
		const captures = await getCaptures( requestUtils );
		expect( captures.mail ).toHaveLength( 0 );
		expect( captures.webhooks ).toHaveLength( 0 );
	} );
} );
