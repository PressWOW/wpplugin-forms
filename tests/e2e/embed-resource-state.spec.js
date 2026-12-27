/**
 * Embed source-resource boundary regressions.
 *
 * Covers current-settings revalidation, non-destructive fetch failure/retry,
 * and atomic override reset when an embed changes to another form.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const directFormContent = () =>
	'<!-- wp:pwforms/textfield {"label":"Name","fieldKey":"name","required":true} /-->' +
	'<!-- wp:pwforms/textfield {"label":"Email","fieldKey":"email","inputType":"email","required":true} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->';

const emailAction = ( id, to, subject, replyToField = '' ) => ( {
	id,
	type: 'email',
	requirement: '',
	settings: {
		to,
		subject,
		fromName: '',
		replyToField,
	},
} );

async function createForm( requestUtils, title, redirectUrl, actions = [] ) {
	const form = await requestUtils.rest( {
		method: 'POST',
		path: '/wp/v2/pwforms_form',
		data: {
			title,
			status: 'publish',
			content: directFormContent(),
		},
	} );
	await requestUtils.rest( {
		method: 'POST',
		path: `/wp/v2/pwforms_form/${ form.id }`,
		data: {
			meta: {
				_pwforms_redirect_url: redirectUrl,
				_pwforms_actions: actions,
			},
		},
	} );
	return form;
}

async function createEmbedHost(
	{ admin, editor, page },
	title,
	formId,
	attributes = {}
) {
	await admin.createNewPost( { title } );
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/form' ) &&
			window.wp?.data?.select( 'core/block-editor' )
	);
	await editor.insertBlock( {
		name: 'pwforms/form',
		attributes: { formId, ...attributes },
	} );
	await editor.openDocumentSettingsSidebar();
}

async function openOverrides( page ) {
	await page
		.getByRole( 'button', { name: 'Override form settings', exact: true } )
		.click();
	const modal = page.locator( '.pwforms-embed-overrides-modal' );
	await expect( modal ).toBeVisible();
	return modal;
}

async function embedAttributes( page ) {
	return page.evaluate( () => {
		const block = window.wp.data
			.select( 'core/block-editor' )
			.getBlocks()
			.find( ( candidate ) => candidate.name === 'pwforms/form' );
		return block?.attributes || null;
	} );
}

test.describe( 'embed source resource state', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.rest( {
			method: 'DELETE',
			path: '/pwforms-test/v1/captures',
		} );
	} );

	test( 'revalidates source settings on reopen and persists the current redirect seed', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const suffix = Date.now();
		const first = await requestUtils.createPage( {
			title: `Embed stale first ${ suffix }`,
			status: 'publish',
			content: 'First confirmation',
		} );
		const current = await requestUtils.createPage( {
			title: `Embed stale current ${ suffix }`,
			status: 'publish',
			content: 'Current confirmation',
		} );
		const form = await createForm(
			requestUtils,
			`Embed freshness form ${ suffix }`,
			first.link
		);
		await createEmbedHost(
			{ admin, editor, page },
			`Embed freshness host ${ suffix }`,
			form.id
		);

		let modal = await openOverrides( page );
		await expect(
			modal.getByRole( 'tab', { name: 'General' } )
		).toBeVisible();
		await modal.getByRole( 'button', { name: 'Close' } ).click();

		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: { meta: { _pwforms_redirect_url: current.link } },
		} );

		modal = await openOverrides( page );
		await modal.getByRole( 'tab', { name: 'Confirmation' } ).click();
		await modal
			.getByRole( 'checkbox', { name: 'Override form default' } )
			.click();
		await expect(
			modal.getByRole( 'combobox', { name: 'URL' } )
		).toHaveValue( current.link );
		await modal.getByRole( 'button', { name: 'Close' } ).click();

		await editor.saveDraft();
		await page.reload();
		await page.waitForFunction( () =>
			window.wp?.data?.select( 'core/editor' )
		);
		const persisted = await embedAttributes( page );
		expect( persisted.overrideRedirect ).toBe( true );
		expect( persisted.redirectUrl ).toBe( current.link );
	} );

	test( 'keeps fetch failure non-destructive and provides a working retry', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const suffix = Date.now();
		const confirmation = await requestUtils.createPage( {
			title: `Embed retry confirmation ${ suffix }`,
			status: 'publish',
			content: 'Retry confirmation',
		} );
		const form = await createForm(
			requestUtils,
			`Embed retry form ${ suffix }`,
			confirmation.link
		);
		const existingOverrides = {
			overrideLabelPosition: true,
			labelPosition: 'top',
			overrideRedirect: true,
			redirectUrl: `https://existing-${ suffix }.example/`,
			overrideActions: true,
			actions: [
				emailAction(
					'11111111-1111-4111-8111-111111111111',
					'existing@example.org',
					'Existing override',
					'email'
				),
			],
		};
		await createEmbedHost(
			{ admin, editor, page },
			`Embed retry host ${ suffix }`,
			form.id,
			existingOverrides
		);
		const before = await embedAttributes( page );
		expect( before ).toMatchObject( existingOverrides );
		let attempts = 0;
		let notifyFirstRequest;
		let releaseFirstRequest;
		const firstRequestSeen = new Promise( ( resolve ) => {
			notifyFirstRequest = resolve;
		} );
		await page.route(
			`**/pwforms/v1/forms/${ form.id }*`,
			async ( route ) => {
				attempts += 1;
				if ( attempts === 1 ) {
					notifyFirstRequest();
					await new Promise( ( resolve ) => {
						releaseFirstRequest = resolve;
					} );
					await route.abort( 'failed' );
					return;
				}
				await route.continue();
			}
		);

		const modal = await openOverrides( page );
		await firstRequestSeen;
		await expect(
			modal.locator( '.pwforms-embed-overrides-modal__loading' )
		).toBeVisible();
		await expect(
			modal.getByRole( 'checkbox', { name: 'Override form default' } )
		).toHaveCount( 0 );
		expect( await embedAttributes( page ) ).toEqual( before );
		releaseFirstRequest();
		await expect(
			modal.getByText(
				'Existing inherited settings and overrides have not been changed.',
				{ exact: false }
			)
		).toBeVisible();
		await expect(
			modal.getByRole( 'checkbox', { name: 'Override form default' } )
		).toHaveCount( 0 );
		expect( await embedAttributes( page ) ).toEqual( before );

		await modal.getByRole( 'button', { name: 'Retry' } ).click();
		await expect(
			modal.getByRole( 'tab', { name: 'General' } )
		).toBeVisible();
		expect( attempts ).toBe( 2 );
		expect( await embedAttributes( page ) ).toEqual( before );
	} );

	test( 'switching forms clears stale overrides through reload and uses the new form redirect', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const suffix = Date.now();
		const staleConfirmation = await requestUtils.createPage( {
			title: `Stale embed confirmation ${ suffix }`,
			status: 'publish',
			content: 'Stale confirmation',
		} );
		const overrideConfirmation = await requestUtils.createPage( {
			title: `Override embed confirmation ${ suffix }`,
			status: 'publish',
			content: 'Override confirmation',
		} );
		const newConfirmation = await requestUtils.createPage( {
			title: `New embed confirmation ${ suffix }`,
			status: 'publish',
			content: 'New confirmation',
		} );
		const staleActionTo = `stale-action-${ suffix }@example.org`;
		const newActionTo = `new-action-${ suffix }@example.org`;
		const formA = await createForm(
			requestUtils,
			`Embed switch form A ${ suffix }`,
			staleConfirmation.link,
			[
				emailAction(
					'22222222-2222-4222-8222-222222222222',
					`form-a-${ suffix }@example.org`,
					'Form A action'
				),
			]
		);
		const formB = await createForm(
			requestUtils,
			`Embed switch form B ${ suffix }`,
			newConfirmation.link,
			[
				emailAction(
					'33333333-3333-4333-8333-333333333333',
					newActionTo,
					'Form B action'
				),
			]
		);
		await createEmbedHost(
			{ admin, editor, page },
			`Embed switch host ${ suffix }`,
			formA.id
		);

		const modal = await openOverrides( page );
		await modal
			.getByRole( 'checkbox', { name: 'Override form default' } )
			.click();
		await modal.getByRole( 'radio', { name: 'Top' } ).click();

		await modal.getByRole( 'tab', { name: 'Actions' } ).click();
		await modal
			.getByRole( 'checkbox', { name: 'Override form default' } )
			.click();
		const actionCard = modal.locator( '.pwforms-actions__card' ).first();
		await actionCard
			.getByRole( 'textbox', { name: 'Recipient email', exact: true } )
			.fill( staleActionTo );
		await actionCard
			.getByRole( 'combobox', { name: 'Reply-To field' } )
			.selectOption( 'email' );

		await modal.getByRole( 'tab', { name: 'Confirmation' } ).click();
		await modal
			.getByRole( 'checkbox', { name: 'Override form default' } )
			.click();
		await modal
			.getByRole( 'combobox', { name: 'URL' } )
			.fill( overrideConfirmation.link );
		const beforeSwitch = await embedAttributes( page );
		expect( beforeSwitch ).toMatchObject( {
			formId: formA.id,
			overrideLabelPosition: true,
			labelPosition: 'top',
			overrideRedirect: true,
			redirectUrl: overrideConfirmation.link,
			overrideActions: true,
		} );
		expect( beforeSwitch.actions ).toHaveLength( 1 );
		expect( beforeSwitch.actions[ 0 ].settings ).toMatchObject( {
			to: staleActionTo,
			replyToField: 'email',
		} );
		await modal.getByRole( 'button', { name: 'Close' } ).click();

		await page
			.getByRole( 'combobox', { name: 'Selected form' } )
			.selectOption( { label: `Embed switch form B ${ suffix }` } );
		const clearedState = {
			formId: formB.id,
			overrideLabelPosition: false,
			labelPosition: 'left',
			overrideRedirect: false,
			redirectUrl: '',
			overrideActions: false,
			actions: [],
		};
		expect( await embedAttributes( page ) ).toMatchObject( clearedState );

		await editor.publishPost();
		const publicUrl = await page.evaluate( () =>
			window.wp.data.select( 'core/editor' ).getPermalink()
		);
		await page.reload();
		await page.waitForFunction( () =>
			window.wp?.data?.select( 'core/editor' )
		);
		expect( await embedAttributes( page ) ).toMatchObject( clearedState );

		await page.goto( publicUrl );
		await page.locator( 'input[name="name"]' ).fill( 'Resource boundary' );
		await page
			.locator( 'input[name="email"]' )
			.fill( `visitor-${ suffix }@example.org` );
		await Promise.all( [
			page.waitForResponse(
				( response ) =>
					response.url().includes( '/pwforms/v1/submissions' ) &&
					response.request().method() === 'POST'
			),
			page.getByRole( 'button', { name: 'Send' } ).click(),
		] );
		await expect( page ).toHaveURL( newConfirmation.link );

		const captures = await requestUtils.rest( {
			path: '/pwforms-test/v1/captures',
		} );
		const recipients = captures.mail.flatMap( ( mail ) =>
			Array.isArray( mail.to ) ? mail.to : [ mail.to ]
		);
		expect( recipients ).toContain( newActionTo );
		expect( recipients ).not.toContain( staleActionTo );
	} );
} );
