/**
 * A live visitor keeps the form generation accepted when its draft began.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const { createHash } = require( 'node:crypto' );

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

test.describe( 'frozen response schema generation', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.rest( {
			method: 'DELETE',
			path: '/pwforms-test/v1/captures',
		} );
		await requestUtils.deleteAllPages();
		await deleteRecords( requestUtils, 'pwforms_form' );
		await deleteRecords( requestUtils, 'pwforms_submission' );
	} );

	test( 'visitor completes the draft generation after Gutenberg removes page-one fields', async ( {
		admin,
		browser,
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Frozen visitor generation',
			content:
				'<!-- wp:pwforms/page {"pageIndex":0} -->' +
				'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","validationRules":[{"id":"00000000-0000-4000-8000-000000000901","type":"required","parameters":[],"messageMode":"default","message":""}]} /-->' +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- /wp:pwforms/buttons -->' +
				'<!-- /wp:pwforms/page -->' +
				'<!-- wp:pwforms/page {"pageIndex":1} -->' +
				'<!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /-->' +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->' +
				'<!-- /wp:pwforms/page -->',
			meta: { _pwforms_recipient_email: 'editor@example.org' },
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Frozen response landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		const visitorContext = await browser.newContext();
		const visitor = await visitorContext.newPage();
		try {
			await visitor.goto( landing.link );
			await visitor.getByLabel( 'Name' ).fill( 'Ada Lovelace' );
			await visitor.getByRole( 'button', { name: 'Next' } ).click();
			await expect( visitor.getByLabel( 'Message' ) ).toBeVisible();

			await admin.editPost( form.id );
			await page.waitForFunction(
				() =>
					window.wp?.blocks?.getBlockType( 'pwforms/page' ) &&
					window.wp?.data?.dispatch( 'core/block-editor' ) &&
					window.wp?.data?.dispatch( 'core/editor' )
			);
			await page.evaluate( async () => {
				const { createBlock } = window.wp.blocks;
				window.wp.data.dispatch( 'core/block-editor' ).resetBlocks( [
					createBlock( 'pwforms/page', { pageIndex: 0 }, [
						createBlock( 'pwforms/textarea', {
							fieldKey: 'replacement',
							label: 'Replacement',
						} ),
					] ),
				] );
				await window.wp.data.dispatch( 'core/editor' ).savePost();
			} );
			await expect
				.poll( () =>
					page.evaluate(
						() =>
							! window.wp.data
								.select( 'core/editor' )
								.isSavingPost()
					)
				)
				.toBe( true );

			await visitor.getByLabel( 'Message' ).fill( 'Generation pinned' );
			await visitor.getByRole( 'button', { name: 'Send' } ).click();
			await expect
				.poll( async () => {
					const records = await requestUtils.rest( {
						path: '/wp/v2/pwforms_submission',
						params: {
							context: 'edit',
							status: 'publish',
							per_page: 10,
						},
					} );
					return records.some(
						( record ) =>
							record.meta?._pwforms_payload?.name ===
							'Ada Lovelace'
					);
				} )
				.toBe( true );

			const submissions = await requestUtils.rest( {
				path: '/wp/v2/pwforms_submission',
				params: { context: 'edit', status: 'publish', per_page: 10 },
			} );
			const stored = submissions.find(
				( record ) =>
					record.meta?._pwforms_payload?.name === 'Ada Lovelace'
			);
			expect( stored ).toBeTruthy();
			expect( stored.meta._pwforms_payload ).toEqual( {
				name: 'Ada Lovelace',
				message: 'Generation pinned',
			} );
			expect( stored.meta._pwforms_labels ).toEqual( {
				name: 'Name',
				message: 'Message',
			} );
			expect( stored.content.raw ).toContain( 'Ada Lovelace' );
			expect( stored.content.raw ).toContain( 'Generation pinned' );
			expect( stored.content.raw ).not.toContain( 'Replacement' );
			expect( stored.meta._pwforms_action_results ).toHaveLength( 1 );
			expect( stored.meta._pwforms_action_results[ 0 ] ).toMatchObject( {
				type: 'email',
				success: true,
			} );

			const captures = await requestUtils.rest( {
				path: '/pwforms-test/v1/captures',
			} );
			expect( captures.mail ).toHaveLength( 1 );
			expect( captures.mail[ 0 ].to ).toContain( 'editor@example.org' );
			expect( captures.mail[ 0 ].text_token_sha256 ).toContain(
				createHash( 'sha256' ).update( 'Ada' ).digest( 'hex' )
			);
		} finally {
			await visitorContext.close();
		}
	} );
} );
