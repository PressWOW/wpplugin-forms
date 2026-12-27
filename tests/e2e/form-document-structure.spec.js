/**
 * Form document structural persistence boundary.
 *
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const statuses = 'publish,future,draft,pending,private,trash';

async function deleteRecords( requestUtils, postType ) {
	const records = await requestUtils.rest( {
		path: `/wp/v2/${ postType }`,
		params: { context: 'edit', per_page: 100, status: statuses },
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

const validContent =
	'<!-- wp:pwforms/page {"pageIndex":0} -->' +
	'<!-- wp:heading {"level":2} --><h2 class="wp-block-heading">Contact</h2><!-- /wp:heading -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Continue","action":"next"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->' +
	'<!-- wp:pwforms/page {"pageIndex":1} -->' +
	'<!-- wp:heading {"level":2} --><h2 class="wp-block-heading">Message</h2><!-- /wp:heading -->' +
	'<!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->';

test.describe( 'Form document structural boundary', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.deleteAllPages();
		await deleteRecords( requestUtils, 'pwforms_form' );
		await deleteRecords( requestUtils, 'pwforms_submission' );
	} );

	test( 'blocks a nested Form Page, focuses it, then publishes a repaired route', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'draft',
			title: 'Structural route recovery',
			content: validContent,
		} );
		await admin.editPost( form.id );
		await page.waitForFunction( () =>
			window.wp?.blocks?.getBlockType( 'pwforms/page' )
		);

		const nestedPageId = await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			const store = window.wp.data.select( 'core/block-editor' );
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			const rootPage = store.getBlocks()[ 0 ];
			const required = createBlock( 'pwforms/textfield', {
				fieldKey: 'hidden_required',
				label: 'Hidden required',
				validationRules: [
					{
						id: '81000000-0000-4000-8000-000000000001',
						type: 'required',
						parameters: {},
						messageMode: 'default',
						message: '',
					},
				],
			} );
			const nested = createBlock( 'pwforms/page', { pageIndex: 1 }, [
				required,
			] );
			dispatch.replaceInnerBlocks( rootPage.clientId, [
				...rootPage.innerBlocks,
				nested,
			] );
			return nested.clientId;
		} );

		await expect(
			page
				.locator( '.editor-notices, .components-notice' )
				.filter( { hasText: 'Form Pages must be top-level blocks.' } )
				.first()
		).toBeVisible();
		await expect(
			page.getByRole( 'button', { name: /Publish/ } ).first()
		).toBeDisabled();
		await expect
			.poll( () =>
				page.evaluate( () =>
					window.wp.data
						.select( 'core/editor' )
						.isPostAutosavingLocked()
				)
			)
			.toBe( true );

		await page
			.getByRole( 'button', { name: 'Fix form structure' } )
			.click();
		await expect
			.poll( () =>
				page.evaluate( () =>
					window.wp.data
						.select( 'core/block-editor' )
						.getSelectedBlockClientId()
				)
			)
			.toBe( nestedPageId );
		await expect(
			editor.canvas.locator( `[data-block="${ nestedPageId }"]` )
		).toBeFocused();

		await page.evaluate( ( clientId ) => {
			window.wp.data
				.dispatch( 'core/block-editor' )
				.removeBlock( clientId, false );
		}, nestedPageId );
		await expect(
			page.getByRole( 'button', { name: 'Fix form structure' } )
		).toHaveCount( 0 );
		await expect(
			page.getByRole( 'button', { name: /Publish/ } ).first()
		).toBeEnabled();
		await expect
			.poll( () =>
				page.evaluate( () =>
					window.wp.data
						.select( 'core/editor' )
						.isPostAutosavingLocked()
				)
			)
			.toBe( false );
		await editor.publishPost();
		await page.reload();
		await page.waitForFunction(
			() =>
				window.wp?.data?.select( 'core/block-editor' )?.getBlocks()
					?.length
		);
		const persisted = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ form.id }`,
			params: { context: 'edit' },
		} );
		expect( persisted.content.raw ).not.toContain( 'Hidden required' );
		expect( persisted.status ).toBe( 'publish' );

		const embedId = '82000000-0000-4000-8000-000000000001';
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Structural route recovery landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id },"embedId":"${ embedId }"} /-->`,
		} );
		await page.goto( landing.link );
		await page.getByRole( 'textbox', { name: 'Name' } ).fill( 'Steffi' );
		await page.getByRole( 'button', { name: 'Continue' } ).click();
		await expect(
			page.getByRole( 'textbox', { name: 'Message' } )
		).toBeVisible();
		await page
			.getByRole( 'textbox', { name: 'Message' } )
			.fill( 'Reachable second page' );
		const completion = page.waitForResponse(
			( response ) =>
				response.url().includes( '/pwforms/v1/responses/' ) &&
				'POST' === response.request().method()
		);
		await page.getByRole( 'button', { name: 'Send' } ).click();
		expect( ( await completion ).status() ).toBe( 200 );
		await expect
			.poll( async () => {
				const submissions = await requestUtils.rest( {
					path: '/wp/v2/pwforms_submission',
					params: { context: 'edit', per_page: 100 },
				} );
				return submissions.some(
					( submission ) =>
						submission.meta._pwforms_form_id === form.id &&
						submission.meta._pwforms_payload.message ===
							'Reachable second page'
				);
			} )
			.toBe( true );
	} );
} );
