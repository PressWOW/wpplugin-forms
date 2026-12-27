/**
 * Stale public HTML must never create state against an unseen form generation.
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

async function deleteRecords( requestUtils, type ) {
	const records = await requestUtils.rest( {
		path: `/wp/v2/${ type }`,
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
				path: `/wp/v2/${ type }/${ record.id }`,
				params: { force: true },
			} )
		)
	);
}

async function saveBlocks( admin, page, formId, blocks ) {
	await admin.editPost( formId );
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/page' ) &&
			window.wp?.data?.dispatch( 'core/block-editor' )
	);
	await page.evaluate( async ( nextBlocks ) => {
		const { createBlock } = window.wp.blocks;
		const build = ( item ) =>
			createBlock(
				item.name,
				item.attributes || {},
				( item.inner || [] ).map( build )
			);
		window.wp.data
			.dispatch( 'core/block-editor' )
			.resetBlocks( nextBlocks.map( build ) );
		await window.wp.data.dispatch( 'core/editor' ).savePost();
	}, blocks );
	await expect
		.poll( () =>
			page.evaluate(
				() => ! window.wp.data.select( 'core/editor' ).isSavingPost()
			)
		)
		.toBe( true );
}

test.describe( 'public render generation token', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.deleteAllPages();
		await deleteRecords( requestUtils, 'pwforms_form' );
		await deleteRecords( requestUtils, 'pwforms_submission' );
	} );

	test( 'ambiguous historical embed identity renders accessible non-interactive failures', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Ambiguous generation',
			content:
				'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->' +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
		} );
		const embedId = '95000000-0000-4000-8000-000000000001';
		const secondEmbedId = '95000000-0000-4000-8000-000000000002';
		const embed = `<!-- wp:pwforms/form {"formId":${ form.id },"embedId":"${ embedId }"} /-->`;
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Ambiguous generation landing',
			content:
				embed +
				`<!-- wp:pwforms/form {"formId":${ form.id },"embedId":"${ secondEmbedId }"} /-->`,
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/pwforms-test/v1/raw-post-content/${ landing.id }`,
			data: { content: embed + embed },
		} );

		await page.goto( landing.link );
		await expect( page.getByRole( 'alert' ) ).toHaveCount( 2 );
		await expect( page.getByRole( 'alert' ).first() ).toContainText(
			'Reload the page'
		);
		await expect( page.locator( '[data-pwforms-form]' ) ).toHaveCount( 0 );
		await expect(
			page
				.locator( '[data-pwforms-form-unavailable]' )
				.locator( 'form, input, button' )
		).toHaveCount( 0 );
	} );

	test( 'two stale single-page and page-one sessions fail before persistence, then reload succeeds', async ( {
		admin,
		browser,
		page,
		requestUtils,
	} ) => {
		const single = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Stale direct generation',
			content:
				'<!-- wp:pwforms/textfield {"fieldKey":"contact","label":"Contact"} /-->' +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
		} );
		const singleLanding = await requestUtils.createPage( {
			status: 'publish',
			title: 'Stale direct landing',
			content: `<!-- wp:pwforms/form {"formId":${ single.id },"embedId":"91000000-0000-4000-8000-000000000001"} /-->`,
		} );
		const directContexts = await Promise.all(
			[ 0, 1 ].map( () => browser.newContext() )
		);
		const directPages = await Promise.all(
			directContexts.map( ( context ) => context.newPage() )
		);
		for ( const visitor of directPages ) {
			await visitor.goto( singleLanding.link );
			await visitor.getByLabel( 'Contact' ).fill( 'preserve me' );
		}

		await saveBlocks( admin, page, single.id, [
			{
				name: 'pwforms/textfield',
				attributes: {
					fieldKey: 'contact',
					label: 'Current Contact',
					validationRules: [
						{
							id: '91000000-0000-4000-8000-000000000011',
							type: 'required',
							parameters: [],
							messageMode: 'default',
							message: '',
						},
					],
				},
			},
			{
				name: 'pwforms/buttons',
				inner: [
					{
						name: 'pwforms/button',
						attributes: { text: 'Send', action: 'submit' },
					},
				],
			},
		] );

		for ( const visitor of directPages ) {
			const response = visitor.waitForResponse( ( item ) =>
				item.url().includes( '/pwforms/v1/submissions' )
			);
			await visitor.getByRole( 'button', { name: 'Send' } ).click();
			expect( ( await response ).status() ).toBe( 409 );
			await expect( visitor.getByRole( 'alert' ) ).toContainText(
				'This form changed'
			);
			await expect( visitor.getByLabel( 'Contact' ) ).toHaveValue(
				'preserve me'
			);
		}

		let records = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', status: 'publish,draft', per_page: 100 },
		} );
		expect( records ).toHaveLength( 0 );

		await directPages[ 0 ].reload();
		await directPages[ 0 ].getByLabel( 'Current Contact' ).fill( 'fresh' );
		await directPages[ 0 ]
			.getByRole( 'button', { name: /submit|send/i } )
			.click();
		await expect
			.poll( async () => {
				records = await requestUtils.rest( {
					path: '/wp/v2/pwforms_submission',
					params: {
						context: 'edit',
						status: 'publish',
						per_page: 100,
					},
				} );
				return records.length;
			} )
			.toBe( 1 );
		await Promise.all(
			directContexts.map( ( context ) => context.close() )
		);

		await deleteRecords( requestUtils, 'pwforms_submission' );
		const multi = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Stale page-one generation',
			content:
				'<!-- wp:pwforms/page {"pageKey":"one"} --><!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- /wp:pwforms/buttons --><!-- /wp:pwforms/page -->' +
				'<!-- wp:pwforms/page {"pageKey":"two"} --><!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /--><!-- /wp:pwforms/page -->',
		} );
		const multiLanding = await requestUtils.createPage( {
			status: 'publish',
			title: 'Stale page-one landing',
			content: `<!-- wp:pwforms/form {"formId":${ multi.id },"embedId":"92000000-0000-4000-8000-000000000001"} /-->`,
		} );
		const pageContexts = await Promise.all(
			[ 0, 1 ].map( () => browser.newContext() )
		);
		const stalePages = await Promise.all(
			pageContexts.map( ( context ) => context.newPage() )
		);
		for ( const visitor of stalePages ) {
			await visitor.goto( multiLanding.link );
			await visitor.getByLabel( 'Name' ).fill( 'not an email' );
		}
		await saveBlocks( admin, page, multi.id, [
			{
				name: 'pwforms/page',
				attributes: { pageKey: 'one' },
				inner: [
					{
						name: 'pwforms/textfield',
						attributes: {
							fieldKey: 'name',
							label: 'Email',
							inputType: 'email',
						},
					},
					{
						name: 'pwforms/buttons',
						inner: [
							{
								name: 'pwforms/button',
								attributes: { text: 'Next', action: 'next' },
							},
						],
					},
				],
			},
			{
				name: 'pwforms/page',
				attributes: { pageKey: 'two' },
				inner: [
					{
						name: 'pwforms/textarea',
						attributes: { fieldKey: 'message', label: 'Message' },
					},
				],
			},
		] );
		for ( const visitor of stalePages ) {
			const response = visitor.waitForResponse( ( item ) =>
				item.url().includes( '/pwforms/v1/responses' )
			);
			await visitor.getByRole( 'button', { name: 'Next' } ).click();
			expect( ( await response ).status() ).toBe( 409 );
			await expect( visitor.getByRole( 'alert' ) ).toContainText(
				'This form changed'
			);
			await expect( visitor.getByLabel( 'Name' ) ).toHaveValue(
				'not an email'
			);
		}
		records = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', status: 'publish,draft', per_page: 100 },
		} );
		expect( records ).toHaveLength( 0 );
		await stalePages[ 0 ].reload();
		await stalePages[ 0 ].getByLabel( 'Email' ).fill( 'fresh@example.org' );
		await stalePages[ 0 ].getByRole( 'button', { name: 'Next' } ).click();
		await expect
			.poll( async () => {
				records = await requestUtils.rest( {
					path: '/wp/v2/pwforms_submission',
					params: { context: 'edit', status: 'draft', per_page: 100 },
				} );
				return records.length;
			} )
			.toBe( 1 );
		await Promise.all( pageContexts.map( ( context ) => context.close() ) );
	} );
} );
