/** Form revision restoration structural boundary. */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const currentContent =
	'<!-- wp:pwforms/page {"pageIndex":0} -->' +
	'<!-- wp:heading {"level":2} --><h2 class="wp-block-heading">Current form</h2><!-- /wp:heading -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"current_name","label":"Current name"} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->';

async function seedRevision( requestUtils, formId, content ) {
	return requestUtils.rest( {
		method: 'POST',
		path: '/pwforms-test/v1/revisions',
		data: { post_id: formId, content },
	} );
}

async function restoreThroughUi( page, revisionId ) {
	await page.goto(
		`/wp-admin/revision.php?revision=${ revisionId }&action=edit`
	);
	await page.getByRole( 'button', { name: 'Restore This Revision' } ).click();
}

test.describe( 'Form revision restore boundary', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.deleteAllPages();
	} );

	test( 'rejects an invalid historical graph before changing the published form', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Revision restore guard',
			content: currentContent,
		} );
		const invalid =
			'<!-- wp:pwforms/page {"pageIndex":0} -->' +
			'<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"fieldKey":"hidden","label":"Hidden"} /--><!-- /wp:pwforms/page -->' +
			'<!-- /wp:pwforms/page -->';
		const revision = await seedRevision( requestUtils, form.id, invalid );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Rejected revision public form',
			content: `<!-- wp:pwforms/form {"formId":${ form.id },"embedId":"95000000-0000-4000-8000-000000000001"} /-->`,
		} );

		await restoreThroughUi( page, revision.id );

		await expect( page ).toHaveTitle(
			/This form revision cannot be restored/
		);
		await expect(
			page.getByText( 'Form Pages must be top-level blocks.', {
				exact: false,
			} )
		).toBeVisible();
		const persisted = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ form.id }`,
			params: { context: 'edit' },
		} );
		expect( persisted.status ).toBe( 'publish' );
		expect( persisted.content.raw ).toBe( currentContent );
		await page.goto( landing.link );
		await expect(
			page.getByRole( 'textbox', { name: 'Current name' } )
		).toBeVisible();
		await expect(
			page.getByRole( 'textbox', { name: 'Hidden' } )
		).toHaveCount( 0 );

		await admin.editPost( form.id );
		await page.waitForFunction(
			() =>
				window.wp?.data?.select( 'core/block-editor' )?.getBlocks()
					?.length
		);
		const editorLabels = await page.evaluate( () => {
			const flatten = ( blocks ) =>
				blocks.flatMap( ( block ) => [
					block.attributes?.label,
					...flatten( block.innerBlocks || [] ),
				] );
			return flatten(
				window.wp.data.select( 'core/block-editor' ).getBlocks()
			).filter( Boolean );
		} );
		expect( editorLabels ).toContain( 'Current name' );
		expect( editorLabels ).not.toContain( 'Hidden' );
	} );

	test( 'restores a valid historical Form through the real Revisions UI', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Valid revision restore',
			content: currentContent,
		} );
		const restoredContent = currentContent.replaceAll(
			'Current name',
			'Restored name'
		);
		const revision = await seedRevision(
			requestUtils,
			form.id,
			restoredContent
		);
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Restored revision public form',
			content: `<!-- wp:pwforms/form {"formId":${ form.id },"embedId":"95000000-0000-4000-8000-000000000002"} /-->`,
		} );

		await restoreThroughUi( page, revision.id );
		await expect( page ).toHaveURL(
			new RegExp( `/wp-admin/post.php\\?post=${ form.id }&action=edit` )
		);
		await expect
			.poll( async () => {
				const persisted = await requestUtils.rest( {
					path: `/wp/v2/pwforms_form/${ form.id }`,
					params: { context: 'edit' },
				} );
				return persisted.content.raw;
			} )
			.toBe( restoredContent );
		await page.goto( landing.link );
		await expect(
			page.getByRole( 'textbox', { name: 'Restored name' } )
		).toBeVisible();
	} );
} );
