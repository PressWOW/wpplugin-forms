/**
 * PressWOW Forms Actions settings UI (WX-2) E2E test.
 *
 * Proves the form modal's "Actions" tab is a clean, ordered action editor AND
 * that the actions it writes actually RUN end to end:
 *
 *   1. Open the settings modal → the Actions tab shows ONE default email action
 *      addressed to the site admin (the seeded server default).
 *   2. Add Webhook and Email from the fixed-type dropdown, enter a URL with
 *      %Label% placeholders, and set the second Email recipient to %Email%.
 *   3. Save, reload, reopen → assert all three persisted via REST `_pwforms_actions`.
 *   4. Submit the form on the frontend → assert (via the capture mu-plugin) that
 *      BOTH emails are sent (admin + the %Email%-resolved submitter) and the
 *      webhook fires to the placeholder-resolved, URL-encoded URL.
 *
 * Captures a screenshot of the Actions tab (with an email + a webhook action)
 * into tests/e2e/artifacts/wx-2/actions-tab.png for visual cleanliness review.
 *
 * @package PressWOW\Forms\Tests
 */

const path = require( 'path' );
const fs = require( 'fs' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const ARTIFACTS = path.join( __dirname, 'artifacts', 'wx-2' );
fs.mkdirSync( ARTIFACTS, { recursive: true } );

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

async function openActionsTab( page, editor ) {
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
	await modal.getByRole( 'tab', { name: 'Actions' } ).click();
	await expect(
		modal.getByRole( 'heading', { name: 'Actions', exact: true } )
	).toBeVisible();
	return modal;
}

async function addActionFromDropdown( page, modal, actionLabel ) {
	await modal
		.getByRole( 'button', { name: 'Add action', exact: true } )
		.click();
	const menuItem = page.getByRole( 'menuitem', { name: actionLabel } );
	await expect( menuItem ).toBeVisible();
	await menuItem.click();
}

test.describe( 'PressWOW Forms Actions settings UI', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await deleteAll( requestUtils, 'pwforms_form' );
		await deleteAll( requestUtils, 'pwforms_submission' );
		await requestUtils.deleteAllPages();
		await requestUtils.rest( {
			method: 'DELETE',
			path: '/pwforms-test/v1/captures',
		} );
	} );

	test( 'keeps placeholder insertion inside text fields and textareas with keyboard and RTL support', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Placeholder insertion controls',
		} );
		await waitForFormsEditorReady( page );
		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			window.wp.data.dispatch( 'core/block-editor' ).resetBlocks( [
				createBlock( 'pwforms/textfield', {
					label: 'Name',
					inputType: 'text',
				} ),
			] );
		} );

		const modal = await openActionsTab( page, editor );
		const emailCard = modal.locator( '.pwforms-actions__card' ).first();
		const insertionNames = [
			'Requirement',
			'Recipient email',
			'Subject',
			'From name',
			'Additional content',
		].map( ( target ) => `Insert field into ${ target }` );
		for ( const name of insertionNames ) {
			await expect(
				emailCard.getByRole( 'button', { name, exact: true } )
			).toHaveCount( 1 );
		}
		expect( new Set( insertionNames ).size ).toBe( insertionNames.length );
		await expect(
			emailCard.getByRole( 'button', {
				name: 'Insert field',
				exact: true,
			})
		).toHaveCount( 0 );
		const recipient = emailCard.getByRole( 'textbox', {
			name: 'Recipient email',
			exact: true,
		} );
		const recipientControl = recipient.locator(
			'xpath=ancestor::*[contains(@class,"pwforms-actions__placeholder-control")]'
		);
		const recipientInsert = recipientControl.getByRole( 'button', {
			name: 'Insert field into Recipient email',
			exact: true,
		} );
		await expect( recipientInsert ).toBeEnabled();

		const inputBox = await recipient.boundingBox();
		const inputButtonBox = await recipientInsert.boundingBox();
		expect( inputButtonBox.x ).toBeGreaterThanOrEqual( inputBox.x );
		expect( inputButtonBox.x + inputButtonBox.width ).toBeLessThanOrEqual(
			inputBox.x + inputBox.width + 1
		);
		expect( inputButtonBox.y ).toBeGreaterThanOrEqual( inputBox.y );
		expect( inputButtonBox.y + inputButtonBox.height ).toBeLessThanOrEqual(
			inputBox.y + inputBox.height + 1
		);
		expect(
			inputBox.x + inputBox.width - ( inputButtonBox.x + inputButtonBox.width )
		).toBeLessThanOrEqual( 6 );

		const help = recipientControl.locator( '.components-base-control__help' );
		const helpBox = await help.boundingBox();
		expect( helpBox.y ).toBeGreaterThanOrEqual(
			inputBox.y + inputBox.height
		);

		await recipient.fill( 'Hello world' );
		await recipient.evaluate( ( element ) => {
			element.focus();
			element.setSelectionRange( 6, 11 );
			element.dispatchEvent( new Event( 'select', { bubbles: true } ) );
		} );
		await recipientInsert.focus();
		await page.keyboard.press( 'Enter' );
		const nameItem = page.getByRole( 'menuitem', {
			name: 'Name — name',
			exact: true,
		} );
		await expect( nameItem ).toBeVisible();
		await nameItem.focus();
		await page.keyboard.press( 'Enter' );
		await expect( recipient ).toHaveValue( 'Hello %name%' );
		await expect( recipient ).toBeFocused();

		await addActionFromDropdown( page, modal, 'Webhook' );
		const webhookCard = modal.locator( '.pwforms-actions__card' ).nth( 1 );
		await webhookCard
			.getByRole( 'combobox', { name: 'Body', exact: true } )
			.selectOption( 'raw' );
		const textarea = webhookCard.getByRole( 'textbox', {
			name: 'Raw body',
			exact: true,
		} );
		const textareaControl = textarea.locator(
			'xpath=ancestor::*[contains(@class,"pwforms-actions__placeholder-control")]'
		);
		const textareaInsert = textareaControl.getByRole( 'button', {
			name: 'Insert field into Raw body',
			exact: true,
		} );
		const textareaBox = await textarea.boundingBox();
		const textareaButtonBox = await textareaInsert.boundingBox();
		expect( textareaButtonBox.x ).toBeGreaterThanOrEqual( textareaBox.x );
		expect(
			textareaButtonBox.x + textareaButtonBox.width
		).toBeLessThanOrEqual( textareaBox.x + textareaBox.width + 1 );
		expect( textareaButtonBox.y ).toBeGreaterThanOrEqual( textareaBox.y );
		expect(
			textareaButtonBox.y + textareaButtonBox.height
		).toBeLessThanOrEqual( textareaBox.y + textareaBox.height + 1 );

		const originalDirection = await page.evaluate(
			() => document.documentElement.dir
		);
		await page.evaluate( () => {
			document.documentElement.dir = 'rtl';
		} );
		const rtlInputBox = await recipient.boundingBox();
		const rtlButtonBox = await recipientInsert.boundingBox();
		expect( rtlButtonBox.x - rtlInputBox.x ).toBeLessThanOrEqual( 6 );
		expect( rtlButtonBox.x ).toBeGreaterThanOrEqual( rtlInputBox.x );
		await page.evaluate( ( direction ) => {
			document.documentElement.dir = direction;
		}, originalDirection );
	} );

	test( 'authors email + webhook actions in the modal, persists them, and runs them on submit', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'WX-2 Actions Form',
		} );
		await waitForFormsEditorReady( page );

		// A form with a Name + an Email field, so %name% / %email% placeholders
		// resolve and the email field can be a Reply-To source.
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

		const modal = await openActionsTab( page, editor );

		/* ---- 1. Default: ONE email action to the site admin ---- */
		const cards = modal.locator( '.pwforms-actions__card' );
		await expect( cards ).toHaveCount( 1 );
		const adminEmail = await page.evaluate(
			() => window.pwformsEditorConfig.siteAdminEmail
		);
		const firstTo = cards.nth( 0 ).getByRole( 'textbox', {
			name: 'Recipient email',
			exact: true,
		} );
		await expect( firstTo ).toHaveValue( adminEmail );
		const firstRequirement = '=%name% == "Ada Lovelace"';
		await cards
			.nth( 0 )
			.getByRole( 'textbox', { name: 'Requirement', exact: true } )
			.fill( firstRequirement );

		/* ---- 2. Add a webhook action ---- */
		await addActionFromDropdown( page, modal, 'Webhook' );
		await expect( cards ).toHaveCount( 2 );
		await expect( cards.nth( 1 ) ).toHaveAccessibleName(
			'Webhook action 2 of 2'
		);
		await expect( cards.getByRole( 'radiogroup' ) ).toHaveCount( 0 );
		const webhookUrl = 'https://example.com/hook?name=%name%&email=%email%';
		await cards
			.nth( 1 )
			.getByRole( 'textbox', { name: 'URL', exact: true } )
			.fill( webhookUrl );

	/* ---- 3. Add a third email action To = %email% ---- */
		await addActionFromDropdown( page, modal, 'Email' );
		await expect( cards ).toHaveCount( 3 );
		await cards
			.nth( 2 )
			.getByRole( 'textbox', {
				name: 'Recipient email',
				exact: true,
			} )
			.fill( '%email%' );
		await cards
			.nth( 2 )
			.getByRole( 'textbox', { name: 'Subject', exact: true } )
			.fill( 'Thanks %name%' );

		/* ---- Screenshot: an email + a webhook action, for cleanliness review ---- */
		await modal
			.locator( '.pwforms-settings-modal__detail' )
			.screenshot( { path: path.join( ARTIFACTS, 'actions-tab.png' ) } );

		/* ---- Save + reload + reopen → persisted via REST ---- */
		await modal.getByRole( 'button', { name: 'Close' } ).click();
		await page.waitForFunction( () =>
			window.wp.data.select( 'core/editor' ).isEditedPostDirty()
		);
		await editor.saveDraft();
		const formId = Number(
			new URL( page.url() ).searchParams.get( 'post' )
		);

		await page.reload();
		await waitForFormsEditorReady( page );
		const reopened = await openActionsTab( page, editor );
		await expect(
			reopened.locator( '.pwforms-actions__card' )
		).toHaveCount( 3 );
		await reopened.getByRole( 'button', { name: 'Close' } ).click();

		const saved = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ formId }`,
			params: { context: 'edit' },
		} );
		const savedActions = saved.meta._pwforms_actions;
		expect( Array.isArray( savedActions ) ).toBe( true );
		expect( savedActions ).toHaveLength( 3 );
		expect( savedActions[ 0 ] ).toMatchObject( {
			type: 'email',
			requirement: firstRequirement,
			settings: { to: adminEmail },
		} );
		expect( savedActions[ 1 ] ).toMatchObject( {
			type: 'webhook',
			settings: { url: webhookUrl },
		} );
		expect( savedActions[ 2 ] ).toMatchObject( {
			type: 'email',
			settings: { to: '%email%' },
		} );

		/* ---- 4. Submit the form → actions actually run ---- */
		// Publish the form + embed it on a public page.
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ formId }`,
			data: { status: 'publish' },
		} );
		const landingPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'WX-2 Actions Landing',
			content: `<!-- wp:pwforms/form {"formId":${ formId }} /-->`,
		} );

		await page.goto( landingPage.link );
		await page.locator( 'input[name="name"]' ).fill( 'Ada Lovelace' );
		await page.locator( 'input[name="email"]' ).fill( 'ada@example.org' );

		const [ submitResponse ] = await Promise.all( [
			page.waitForResponse(
				( response ) =>
					response.url().includes( '/pwforms/v1/submissions' ) &&
					response.request().method() === 'POST'
			),
			page.getByRole( 'button', { name: 'Send' } ).click(),
		] );
		expect( submitResponse.ok() ).toBe( true );

		/* ---- Assert the UI-configured actions ran ---- */
		const captures = await requestUtils.rest( {
			path: '/pwforms-test/v1/captures',
		} );

		// BOTH emails sent: one to the admin (action #1), one to the %Email%-
		// resolved submitter (action #3).
		const recipients = captures.mail
			.map( ( m ) => ( Array.isArray( m.to ) ? m.to : [ m.to ] ) )
			.flat();
		expect( recipients ).toContain( adminEmail );
		expect( recipients ).toContain( 'ada@example.org' );
		expect( captures.mail.length ).toBeGreaterThanOrEqual( 2 );

		// The webhook fired to the placeholder-resolved, URL-encoded URL
		// (action #2). %Name% → Ada%20Lovelace, %Email% → ada%40example.org.
		expect( captures.webhooks.length ).toBe( 1 );
		const firedUrl = captures.webhooks[ 0 ].url;
		expect( firedUrl ).toContain( 'https://example.com/hook' );
		expect( firedUrl ).toContain( 'name=Ada%20Lovelace' );
		expect( firedUrl ).toContain( 'email=ada%40example.org' );
		// No unresolved placeholder leaked into the URL.
		expect( firedUrl ).not.toContain( '%Name%' );
		expect( firedUrl ).not.toContain( '%Email%' );

		test.info().annotations.push( {
			type: 'wx-2-actions',
			description: `Captured ${ captures.mail.length } emails + ${ captures.webhooks.length } webhook to ${ firedUrl }`,
		} );
	} );
} );
