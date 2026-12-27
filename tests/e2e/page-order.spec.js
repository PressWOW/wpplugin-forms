/**
 * Form Page indexes follow authored root document order after reordering.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const statuses = 'publish,future,draft,pending,private,trash';

test.describe( 'Canonical Form Page order', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		const forms = await requestUtils.rest( {
			path: '/wp/v2/pwforms_form',
			params: { context: 'edit', per_page: 100, status: statuses },
		} );
		await Promise.all(
			forms.map( ( form ) =>
				requestUtils.rest( {
					method: 'DELETE',
					path: `/wp/v2/pwforms_form/${ form.id }`,
					params: { force: true },
				} )
			)
		);
	} );

	test( 'reordering pages saves contiguous indexes and navigates without a blank step', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Canonical page order',
			content:
				'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:heading --><h2>First authored</h2><!-- /wp:heading --><!-- wp:pwforms/textfield {"fieldKey":"first","label":"First"} /--><!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- /wp:pwforms/buttons --><!-- /wp:pwforms/page -->' +
				'<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:heading --><h2>Second authored</h2><!-- /wp:heading --><!-- wp:pwforms/textfield {"fieldKey":"second","label":"Second"} /--><!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Continue","action":"next"} /--><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons --><!-- /wp:pwforms/page -->',
		} );

		await admin.visitAdminPage(
			'post.php',
			`post=${ form.id }&action=edit`
		);
		await page.waitForFunction(
			() =>
				window.wp?.blocks?.getBlockType( 'pwforms/page' ) &&
				window.wp?.data?.select( 'core/block-editor' )?.getBlocks()
					?.length === 2
		);

		await page.evaluate( () => {
			const select = window.wp.data.select( 'core/block-editor' );
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			const blocks = select.getBlocks();
			dispatch.resetBlocks( [ blocks[ 1 ], blocks[ 0 ] ] );
		} );
		await expect
			.poll( () =>
				page.evaluate( () =>
					window.wp.data
						.select( 'core/block-editor' )
						.getBlocks()
						.map( ( block ) => block.attributes.pageIndex )
				)
			)
			.toEqual( [ 0, 1 ] );

		await page.evaluate( async () => {
			await window.wp.data.dispatch( 'core/editor' ).savePost();
		} );
		await expect
			.poll( () =>
				page.evaluate(
					() =>
						! window.wp.data.select( 'core/editor' ).isSavingPost()
				)
			)
			.toBe( true );

		await page.reload();
		await page.waitForFunction(
			() =>
				window.wp?.data?.select( 'core/block-editor' )?.getBlocks()
					?.length
		);
		const saved = await page.evaluate( () =>
			window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.map( ( block ) => ( {
					index: block.attributes.pageIndex,
					heading: block.innerBlocks.find(
						( child ) => child.name === 'core/heading'
					)?.attributes.content,
				} ) )
		);
		expect( saved ).toEqual( [
			{ index: 0, heading: 'Second authored' },
			{ index: 1, heading: 'First authored' },
		] );

		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Canonical page order landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );
		await page.goto( landing.link );
		await expect(
			page.getByRole( 'heading', { name: 'Second authored' } )
		).toBeVisible();
		await page.locator( 'input[name="second"]' ).fill( 'Second value' );
		await page.getByRole( 'button', { name: 'Continue' } ).click();
		await expect(
			page.locator( '.pwforms-page[data-page-index="1"]' )
		).toBeVisible();
		await expect(
			page.getByRole( 'heading', { name: 'First authored' } )
		).toBeVisible();
	} );
} );
