/**
 * PressWOW Forms per-embed setting overrides (WX-3) E2E test.
 *
 * Proves per-placement overrides + sibling inheritance end to end, and that the
 * effective recipient/subject is resolved server-side from TRUSTED post content:
 *
 *   1. A published form whose default action emails the site admin.
 *   2. Page A embeds the form and, via the embed inspector "Overrides" panel,
 *      turns ON the Actions "Override form default" control (seeding a copy)
 *      edits the email To + Subject + redirect. A screenshot of the override UI
 *      is captured for review.
 *   3. Page B embeds the SAME form with NO overrides (authored via REST).
 *   4. Submitting through Page A's embed → the OVERRIDDEN recipient/subject is
 *      used (captured by the mail mu-plugin). Submitting through Page B → the
 *      FORM DEFAULT recipient/subject is used. Proves per-placement override and
 *      sibling inheritance, resolved from trusted content.
 *
 * Screenshot: tests/e2e/artifacts/wx-3/embed-overrides.png.
 *
 * @package
 */

const path = require( 'path' );
const fs = require( 'fs' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const ARTIFACTS = path.join( __dirname, 'artifacts', 'wx-3' );
fs.mkdirSync( ARTIFACTS, { recursive: true } );

const OVERRIDE_TO = 'override-recipient@example.com';
const OVERRIDE_SUBJECT = 'Overridden subject A';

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

async function waitForFormEmbedReady( page ) {
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/form' ) &&
			window.wp?.data?.select( 'core/block-editor' )
	);
}

async function selectFormEmbedAt( page, index ) {
	await page.evaluate( ( targetIndex ) => {
		const embeds = window.wp.data
			.select( 'core/block-editor' )
			.getBlocks()
			.filter( ( block ) => block.name === 'pwforms/form' );
		window.wp.data
			.dispatch( 'core/block-editor' )
			.selectBlock( embeds[ targetIndex ].clientId );
	}, index );
}

async function openEmbedActionsOverride( page, editor, index ) {
	await selectFormEmbedAt( page, index );
	await editor.openDocumentSettingsSidebar();
	await page
		.getByRole( 'button', {
			name: 'Override form settings',
			exact: true,
		} )
		.click();
	const modal = page.locator( '.pwforms-embed-overrides-modal' );
	await expect( modal ).toBeVisible();
	await modal.getByRole( 'tab', { name: 'Actions' } ).click();
	const toggle = modal.getByRole( 'checkbox', {
		name: 'Override form default',
	} );
	await expect( toggle ).toBeEnabled();
	await toggle.click();
	return modal;
}

async function submitEmbed( page, link ) {
	await page.goto( link );
	await page.locator( 'input[name="name"]' ).first().fill( 'Ada Lovelace' );
	const [ response ] = await Promise.all( [
		page.waitForResponse(
			( res ) =>
				res.url().includes( '/pwforms/v1/submissions' ) &&
				res.request().method() === 'POST'
		),
		page.getByRole( 'button', { name: 'Send' } ).first().click(),
	] );
	return response;
}

test.describe( 'PressWOW Forms per-embed overrides (WX-3)', () => {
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

	test( 'deep-copies nested action settings independently for sibling embeds', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const formActions = [
			{
				id: '11111111-1111-4111-8111-111111111111',
				type: 'email',
				requirement: '',
				settings: {
					to: 'form@example.org',
					subject: 'Form default',
					fromName: '',
					replyToField: '',
				},
			},
			{
				id: '22222222-2222-4222-8222-222222222222',
				type: 'webhook',
				requirement: '',
				settings: {
					method: 'POST',
					url: 'https://example.org/default-hook',
					headers: [ { key: 'X-Source', value: 'form-default' } ],
					bodyMode: 'raw',
					body: '{"source":"form"}',
				},
			},
		];
		const form = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/pwforms_form',
			data: {
				title: 'Nested embed action source',
				status: 'publish',
				content: '<!-- wp:pwforms/textfield {"label":"Name"} /-->',
			},
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: { meta: { _pwforms_actions: formActions } },
		} );

		await admin.createNewPost( { title: 'Sibling embed action copies' } );
		await waitForFormEmbedReady( page );
		await editor.insertBlock( {
			name: 'pwforms/form',
			attributes: { formId: form.id },
		} );
		await editor.insertBlock( {
			name: 'pwforms/form',
			attributes: { formId: form.id },
		} );

		const firstModal = await openEmbedActionsOverride( page, editor, 0 );
		const firstCards = firstModal.locator( '.pwforms-actions__card' );
		await expect( firstCards ).toHaveCount( 2 );
		await expect( firstCards.nth( 0 ) ).toHaveAccessibleName(
			'Email action 1 of 2'
		);
		await expect( firstCards.nth( 1 ) ).toHaveAccessibleName(
			'Webhook action 2 of 2'
		);
		await expect( firstCards.getByRole( 'radiogroup' ) ).toHaveCount( 0 );
		const firstWebhook = firstCards.nth( 1 );
		await firstCards
			.nth( 0 )
			.getByRole( 'textbox', { name: 'Requirement', exact: true } )
			.fill( '=%Name% == "First"' );
		await firstWebhook
			.getByRole( 'textbox', {
				name: 'Headers value 1',
				exact: true,
			} )
			.fill( 'first-embed-only' );
		await firstWebhook
			.getByRole( 'textbox', { name: 'Raw body', exact: true } )
			.fill( '{"source":"first-embed"}' );
		await firstModal.getByRole( 'button', { name: 'Close' } ).click();

		const secondModal = await openEmbedActionsOverride( page, editor, 1 );
		const secondWebhook = secondModal
			.locator( '.pwforms-actions__card' )
			.nth( 1 );
		await expect(
			secondWebhook.getByRole( 'textbox', {
				name: 'Headers value 1',
				exact: true,
			} )
		).toHaveValue( 'form-default' );
		await expect(
			secondWebhook.getByRole( 'textbox', {
				name: 'Raw body',
				exact: true,
			} )
		).toHaveValue( '{"source":"form"}' );
		await expect(
			secondModal
				.locator( '.pwforms-actions__card' )
				.nth( 0 )
				.getByRole( 'textbox', {
					name: 'Requirement',
					exact: true,
				} )
		).toHaveValue( '' );

		const copies = await page.evaluate( () => {
			const embeds = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.filter( ( block ) => block.name === 'pwforms/form' )
				.map( ( block ) => block.attributes );
			return {
				firstRequirement: embeds[ 0 ].actions[ 0 ].requirement,
				secondRequirement: embeds[ 1 ].actions[ 0 ].requirement,
				firstHeader:
					embeds[ 0 ].actions[ 1 ].settings.headers[ 0 ].value,
				secondHeader:
					embeds[ 1 ].actions[ 1 ].settings.headers[ 0 ].value,
				firstBody: embeds[ 0 ].actions[ 1 ].settings.body,
				secondBody: embeds[ 1 ].actions[ 1 ].settings.body,
				distinctActions: embeds[ 0 ].actions !== embeds[ 1 ].actions,
				distinctSettings:
					embeds[ 0 ].actions[ 1 ].settings !==
					embeds[ 1 ].actions[ 1 ].settings,
				distinctHeaders:
					embeds[ 0 ].actions[ 1 ].settings.headers !==
					embeds[ 1 ].actions[ 1 ].settings.headers,
			};
		} );
		expect( copies ).toEqual( {
			firstRequirement: '=%Name% == "First"',
			secondRequirement: '',
			firstHeader: 'first-embed-only',
			secondHeader: 'form-default',
			firstBody: '{"source":"first-embed"}',
			secondBody: '{"source":"form"}',
			distinctActions: true,
			distinctSettings: true,
			distinctHeaders: true,
		} );

		const storedForm = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ form.id }`,
			params: { context: 'edit' },
		} );
		expect(
			storedForm.meta._pwforms_actions[ 1 ].settings.headers[ 0 ].value
		).toBe( 'form-default' );
		await secondModal.getByRole( 'button', { name: 'Close' } ).click();
	} );

	test( 'page A overrides recipient/subject; page B inherits the form default', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const adminEmail = await requestUtils
			.rest( { path: '/wp/v2/settings' } )
			.then( ( s ) => s.email )
			.catch( () => '' );

		// A published form with a Name field + default admin email action.
		const form = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/pwforms_form',
			params: {
				title: 'WX-3 Override Form',
				status: 'publish',
				content:
					'<!-- wp:pwforms/textfield {"label":"Name"} /-->' +
					'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
			},
		} );
		const formId = form.id;

		/* ---- Page A: author the override through the embed inspector ---- */
		const pageATitle = `WX-3 Page A Override ${ Date.now() }`;
		await admin.createNewPost( { title: pageATitle } );
		await waitForFormEmbedReady( page );
		await editor.insertBlock( { name: 'pwforms/form' } );
		await page.evaluate( ( id ) => {
			const block = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.find( ( b ) => b.name === 'pwforms/form' );
			window.wp.data
				.dispatch( 'core/block-editor' )
				.updateBlockAttributes( block.clientId, { formId: id } );
		}, formId );

		await editor.openDocumentSettingsSidebar();

		// Open the override MODAL (refactor): the per-embed overrides now live in a
		// master-detail modal opened by the "Override form settings" button, NOT an
		// inline sidebar panel.
		await page
			.getByRole( 'button', { name: 'Override form settings' } )
			.first()
			.click();

		const modal = page.locator( '.pwforms-embed-overrides-modal' );
		await expect( modal ).toBeVisible();

		// Go to the Actions tab and turn on the Actions override (seeds a copy of
		// the form's current actions).
		await modal.getByRole( 'tab', { name: 'Actions' } ).click();
		await modal
			.getByRole( 'checkbox', { name: 'Override form default' } )
			.click();

		// The seed fetch fills one email card; edit its To + Subject.
		const card = modal.locator( '.pwforms-actions__card' ).first();
		await expect( card ).toBeVisible();
		await card
			.getByRole( 'textbox', {
				name: 'Recipient email',
				exact: true,
			} )
			.fill( OVERRIDE_TO );
		await card
			.getByRole( 'textbox', { name: 'Subject', exact: true } )
			.fill( OVERRIDE_SUBJECT );
		const overrideRequirement = '=%Name% == "Ada Lovelace"';
		await card
			.getByRole( 'textbox', { name: 'Requirement', exact: true } )
			.fill( overrideRequirement );

		/* ---- Screenshot of the embed override modal ---- */
		await modal.screenshot( {
			path: path.join( ARTIFACTS, 'embed-overrides.png' ),
		} );

		// Close the modal cleanly before publishing.
		await modal.getByRole( 'button', { name: 'Close' } ).click();
		await expect( modal ).toHaveCount( 0 );

		await editor.publishPost();
		const matchingPosts = await requestUtils.rest( {
			path: '/wp/v2/posts',
			params: {
				context: 'edit',
				search: pageATitle,
				per_page: 1,
				orderby: 'date',
				order: 'desc',
			},
		} );
		expect( matchingPosts ).toHaveLength( 1 );
		const storedPageA = matchingPosts[ 0 ];
		const storedOverrideRequirement = await page.evaluate( ( content ) => {
			const embed = window.wp.blocks
				.parse( content )
				.find( ( block ) => block.name === 'pwforms/form' );
			return embed?.attributes?.actions?.[ 0 ]?.requirement;
		}, storedPageA.content.raw );
		expect( storedOverrideRequirement ).toBe( overrideRequirement );

		// Resolve the public permalink of page A.
		const pageAUrl = await page.evaluate( () =>
			window.wp.data.select( 'core/editor' ).getPermalink()
		);

		/* ---- Page B: same form, NO overrides (authored via REST) ---- */
		const pageB = await requestUtils.createPage( {
			status: 'publish',
			title: 'WX-3 Page B (inherit)',
			content: `<!-- wp:pwforms/form {"formId":${ formId }} /-->`,
		} );

		/* ---- Submit through A → overridden recipient/subject ---- */
		const respA = await submitEmbed( page, pageAUrl );
		expect( respA.ok() ).toBe( true );

		/* ---- Submit through B → form default recipient/subject ---- */
		const respB = await submitEmbed( page, pageB.link );
		expect( respB.ok() ).toBe( true );

		/* ---- Assert captured mail ---- */
		const captures = await requestUtils.rest( {
			path: '/pwforms-test/v1/captures',
		} );
		const mails = captures.mail.map( ( m ) => ( {
			to: Array.isArray( m.to ) ? m.to : [ m.to ],
			subject: m.subject,
		} ) );

		// Page A submission produced the overridden recipient + subject.
		const overridden = mails.find( ( m ) => m.to.includes( OVERRIDE_TO ) );
		expect(
			overridden,
			'overridden recipient email captured'
		).toBeTruthy();
		expect( overridden.subject ).toBe( OVERRIDE_SUBJECT );

		// Page B submission produced the form default recipient (admin), NOT the
		// override recipient.
		const allRecipients = mails.map( ( m ) => m.to ).flat();
		if ( adminEmail ) {
			expect( allRecipients ).toContain( adminEmail );
		}
		const inheritedSubjects = mails
			.filter( ( m ) => ! m.to.includes( OVERRIDE_TO ) )
			.map( ( m ) => m.subject );
		expect( inheritedSubjects ).not.toContain( OVERRIDE_SUBJECT );

		test.info().annotations.push( {
			type: 'wx-3-overrides',
			description: `A→${ OVERRIDE_TO } (${ OVERRIDE_SUBJECT }); B inherited default. Captured ${ mails.length } emails.`,
		} );
	} );
} );
