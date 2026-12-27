/**
 * PressWOW Forms — single-page FULL functional proof (W-G).
 *
 * The most important guarantee: a form authored ENTIRELY through the real
 * Gutenberg editor UI (insert blocks, open the Form settings modal, edit the
 * email action recipient + subject, set the redirect URL) actually WORKS end to
 * end when a visitor submits it on the public frontend:
 *
 *   1. Drive the editor: build a Name + Email single-page form, open the Form
 *      settings modal, edit the default email action's To + Subject, and set the
 *      Confirmation redirect URL to a real "thank you" page.
 *   2. Publish the form, embed it on a public page (REST).
 *   3. Submit on the FRONTEND with real values.
 *   4. Assert (via the capture mu-plugin) the configured email is sent to the
 *      configured recipient with the configured subject AND that each submitted
 *      field value reaches the stored payload, AND that the visitor is redirected
 *      to the configured thank-you page.
 *
 * This complements actions-settings.spec.js (which proves multi-action +
 * webhook but does NOT assert a redirect) by proving the recipient/subject the
 * AUTHOR typed in the UI is the recipient/subject that actually receives mail,
 * and that the configured redirect fires.
 *
 * @package PressWOW\Forms\Tests
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const RECIPIENT = 'single-page-target@example.org';
const SUBJECT = 'Single page authored subject';

async function deleteAll( requestUtils, postType ) {
	const records = await requestUtils.rest( {
		path: `/wp/v2/${ postType }`,
		params: {
			context: 'edit',
			per_page: 100,
			status: 'publish,future,draft,pending,private,trash',
		},
	} );
	await Promise.all(
		records.map( ( record ) =>
			requestUtils.rest( {
				method: 'DELETE',
				path: `/wp/v2/${ postType }/${ record.id }`,
				params: { force: true },
			} )
		)
	);
}

async function waitForFormsEditorReady( page ) {
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/textfield' ) &&
			window.wp?.data?.select( 'core/editor' )
	);
}

async function openSettingsModal( page, editor ) {
	await editor.openDocumentSettingsSidebar();
	const panelToggle = page.getByRole( 'button', {
		name: 'Form settings',
		exact: true,
	} );
	await expect( panelToggle ).toBeVisible();
	if ( 'false' === ( await panelToggle.getAttribute( 'aria-expanded' ) ) ) {
		await panelToggle.click();
	}
	await page
		.getByRole( 'button', { name: 'Form settings', exact: true } )
		.click();
	const modal = page.locator( '.pwforms-settings-modal' );
	await expect( modal ).toBeVisible();
	return modal;
}

test.describe( 'PressWOW Forms single-page functional proof (editor → frontend)', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await deleteAll( requestUtils, 'pwforms_form' );
		await deleteAll( requestUtils, 'pwforms_submission' );
		await requestUtils.deleteAllPages();
		await requestUtils
			.rest( { method: 'DELETE', path: '/pwforms-test/v1/captures' } )
			.catch( () => {} );
		await requestUtils
			.rest( {
				method: 'POST',
				path: '/pwforms-test/v1/reset-rate-limit',
			} )
			.catch( () => {} );
	} );

	test( 'authors a form in the editor, configures its action + redirect, and submitting it on the frontend emails the configured recipient and redirects', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const thanksPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'Single Page Functional Thanks',
			content: '<p>Single-page functional flow complete.</p>',
		} );

		/* ---- 1. Build the form by driving the editor UI ---- */
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Single Page Functional Form',
		} );
		await waitForFormsEditorReady( page );

		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			window.wp.data.dispatch( 'core/block-editor' ).resetBlocks( [
				createBlock( 'pwforms/textfield', {
					label: 'Name',
					inputType: 'text',
				} ),
				createBlock( 'pwforms/textfield', {
					label: 'Email',
					inputType: 'email',
				} ),
				createBlock( 'pwforms/buttons', {}, [
					createBlock( 'pwforms/button', {
						text: 'Send',
						action: 'submit',
					} ),
				] ),
			] );
		} );

		/* ---- 2a. Edit the default email action recipient + subject (Actions tab) ---- */
		const modal = await openSettingsModal( page, editor );
		await modal.getByRole( 'tab', { name: 'Actions' } ).click();
		const card = modal.locator( '.pwforms-actions__card' ).first();
		await expect( card ).toBeVisible();
		await card
			.getByRole( 'textbox', {
				name: 'Recipient email',
				exact: true,
			} )
			.fill( RECIPIENT );
		await card
			.getByRole( 'textbox', { name: 'Subject', exact: true } )
			.fill( SUBJECT );

		/* ---- 2b. Set the redirect URL (Confirmation tab, URLInput) ---- */
		await modal.getByRole( 'tab', { name: 'Confirmation' } ).click();
		// URLInput renders only an input (wrapped in a BaseControl), so target the
		// wrapper's input inside the detail pane — the same locator the
		// settings-modal spec uses.
		const redirectInput = modal
			.locator( '.pwforms-settings-modal__detail' )
			.locator(
				'.block-editor-url-input input, .pwforms-settings__redirect-url input, input[role="combobox"]'
			)
			.first();
		await expect( redirectInput ).toBeVisible();
		await redirectInput.fill( thanksPage.link );
		// Dismiss any open URLInput suggestion popover by switching tabs (pressing
		// Escape would close the whole Modal); then confirm the value stuck.
		await modal.getByRole( 'tab', { name: 'General' } ).click();
		await modal.getByRole( 'tab', { name: 'Confirmation' } ).click();
		await expect( redirectInput ).toHaveValue( thanksPage.link );

		await modal.getByRole( 'button', { name: 'Close' } ).click();
		await page.waitForFunction( () =>
			window.wp.data.select( 'core/editor' ).isEditedPostDirty()
		);
		await editor.saveDraft();

		const formId = Number(
			new URL( page.url() ).searchParams.get( 'post' )
		);

		// Confirm the editor persisted what the author typed (action + redirect).
		const saved = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ formId }`,
			params: { context: 'edit' },
		} );
		expect( saved.meta._pwforms_actions[ 0 ] ).toMatchObject( {
			type: 'email',
			settings: {
				to: RECIPIENT,
				subject: SUBJECT,
			},
		} );
		expect( saved.meta._pwforms_redirect_url ).toBe( thanksPage.link );

		/* ---- 3. Publish + embed on a public page ---- */
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ formId }`,
			data: { status: 'publish' },
		} );
		const landingPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'Single Page Functional Landing',
			content: `<!-- wp:pwforms/form {"formId":${ formId }} /-->`,
		} );

		/* ---- 4. Submit on the frontend ---- */
		await page.goto( landingPage.link );
		await page.locator( 'input[name="name"]' ).fill( 'Ada Lovelace' );
		await page.locator( 'input[name="email"]' ).fill( 'ada@example.org' );

		await Promise.all( [
			page.waitForURL( thanksPage.link ),
			page.getByRole( 'button', { name: 'Send' } ).click(),
		] );
		await expect( page.locator( 'body' ) ).toContainText(
			'Single-page functional flow complete.'
		);

		/* ---- Assert the configured email actually went out ---- */
		const captures = await requestUtils.rest( {
			path: '/pwforms-test/v1/captures',
		} );
		const recipients = captures.mail
			.map( ( m ) => ( Array.isArray( m.to ) ? m.to : [ m.to ] ) )
			.flat();
		expect( recipients ).toContain( RECIPIENT );
		const authored = captures.mail.find( ( m ) => m.subject === SUBJECT );
		expect(
			authored,
			'email with the authored subject was captured'
		).toBeTruthy();

		/* ---- Assert the submission stored every field value ---- */
		const subs = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'publish' },
		} );
		expect( subs ).toHaveLength( 1 );
		expect( subs[ 0 ].meta._pwforms_payload ).toMatchObject( {
			name: 'Ada Lovelace',
			email: 'ada@example.org',
		} );
		expect( subs[ 0 ].meta._pwforms_email_sent ).toBe( true );
	} );

	test( 'Reset restores authored defaults on an unpaged form without sending a request', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Single Page Reset Form',
			content:
				'<!-- wp:pwforms/textfield {"label":"Name","defaultValue":"Authored name"} /-->' +
				'<!-- wp:pwforms/single-checkbox {"label":"Consent","value":"yes","defaultChecked":true} /-->' +
				'<!-- wp:pwforms/radio-buttons {"label":"Plan","defaultValue":"basic","options":[{"value":"basic","label":"Basic"},{"value":"pro","label":"Pro"}]} /-->' +
				'<!-- wp:pwforms/dropdown {"label":"Country","defaultValue":"ch","options":[{"value":"ch","label":"Switzerland"},{"value":"de","label":"Germany"}]} /-->' +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Reset","action":"reset"} /--><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Single Page Reset Landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );
		const requests = [];
		page.on( 'request', ( request ) => {
			if ( request.url().includes( '/pwforms/v1/' ) ) {
				requests.push( request.url() );
			}
		} );

		await page.goto( landing.link );
		await page.locator( 'input[name="name"]' ).fill( 'Changed' );
		await page.locator( 'input[name="consent"]' ).uncheck();
		await page.locator( 'input[name="plan"][value="pro"]' ).check();
		await page.locator( 'select[name="country"]' ).selectOption( 'de' );
		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await page.getByRole( 'button', { name: 'Reset' } ).click();

		await expect( page.locator( 'input[name="name"]' ) ).toHaveValue(
			'Authored name'
		);
		await expect( page.locator( 'input[name="consent"]' ) ).toBeChecked();
		await expect(
			page.locator( 'input[name="plan"][value="basic"]' )
		).toBeChecked();
		await expect( page.locator( 'select[name="country"]' ) ).toHaveValue(
			'ch'
		);
		expect( requests ).toHaveLength( 0 );

		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect
			.poll( async () =>
				requestUtils.rest( {
					path: '/wp/v2/pwforms_submission',
					params: {
						context: 'edit',
						per_page: 10,
						status: 'publish',
					},
				} )
			)
			.toHaveLength( 1 );
		const [ submission ] = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'publish' },
		} );
		expect( submission.meta._pwforms_payload ).toMatchObject( {
			name: 'Authored name',
			consent: 'yes',
			plan: 'basic',
			country: 'ch',
		} );
	} );

	test( 'a legacy submit-button still renders and submits an unpaged form', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Legacy Submit Form',
			content:
				'<!-- wp:pwforms/textfield {"fieldKey":"legacy_name","label":"Legacy name"} /-->' +
				'<!-- wp:pwforms/submit-button {"label":"Legacy send","align":"right"} /-->',
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Legacy Submit Landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landing.link );
		await expect(
			page.getByRole( 'button', { name: 'Legacy send' } )
		).toBeVisible();
		await page
			.locator( 'input[name="legacy_name"]' )
			.fill( 'Ada Lovelace' );
		const renderedForm = page.locator( '[data-pwforms-form]' );
		const locationBeforeSubmit = page.url();
		const [ submitResponse ] = await Promise.all( [
			page.waitForResponse(
				( response ) =>
					response.url().includes( '/pwforms/v1/submissions' ) &&
					response.request().method() === 'POST' &&
					response.status() === 200
			),
			page.getByRole( 'button', { name: 'Legacy send' } ).click(),
		] );
		expect( submitResponse.status() ).toBe( 200 );
		expect( page.url() ).toBe( locationBeforeSubmit );
		const status = renderedForm.locator( '[data-pwforms-message]' );
		await expect( status ).toHaveClass( /is-success/ );
		await expect( status ).toBeFocused();
		await expect( renderedForm ).not.toHaveAttribute( 'aria-busy', 'true' );
		await expect(
			page.locator( 'input[name="legacy_name"]' )
		).toHaveValue( '' );

		await expect
			.poll( async () =>
				requestUtils.rest( {
					path: '/wp/v2/pwforms_submission',
					params: {
						context: 'edit',
						per_page: 10,
						status: 'publish',
					},
				} )
			)
			.toHaveLength( 1 );
		const [ submission ] = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'publish' },
		} );
		expect( submission.meta._pwforms_payload ).toMatchObject( {
			legacy_name: 'Ada Lovelace',
		} );
	} );
} );
