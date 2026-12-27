/**
 * PressWOW Forms block-containment E2E tests (Phase 1).
 *
 * Proves the in-place "Edit form" switch bug is fixed at the block-model level:
 * after landing in the form editor (the editor the in-place switch opens), the
 * FIELD blocks are insertable INSIDE a pwforms/page, while the recursive
 * pwforms/form embed is NOT insertable anywhere in the form editor. The mirror
 * case — a normal post/page editor — must NOT offer the page/field blocks, and
 * a field block must not be nestable outside a page (ancestor enforcement).
 *
 * @package PressWOW\Forms\Tests
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

async function deleteExistingForms( requestUtils ) {
	const forms = await requestUtils.rest( {
		path: '/wp/v2/pwforms_form',
		params: {
			context: 'edit',
			per_page: 100,
			status: 'publish,future,draft,pending,private,trash',
		},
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
}

async function waitForFormsEditorReady( page ) {
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/page' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/textfield' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/buttons' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/form' ) &&
			window.wp?.data?.select( 'core/block-editor' )
	);
}

test.describe( 'PressWOW Forms block containment', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await deleteExistingForms( requestUtils );
		await requestUtils.deleteAllPages();
	} );

	test( 'the in-place Edit-form switch surfaces field blocks inside a page, never the form embed', async ( {
		admin,
		page,
	} ) => {
		// The in-place "Edit form" switch lands the author in the pwforms_form
		// editor. Recreate that destination directly and prove containment there.
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Containment Form',
		} );
		await waitForFormsEditorReady( page );

		// Seed a single page wrapping a field + buttons, like the default
		// template, then let the store settle before querying insertability.
		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			const blockEditor = window.wp.data.dispatch( 'core/block-editor' );

			const field = createBlock( 'pwforms/textfield', { label: 'Name' } );
			const buttons = createBlock( 'pwforms/buttons', {}, [
				createBlock( 'pwforms/button', {
					text: 'Submit',
					action: 'submit',
				} ),
			] );
			const pageBlock = createBlock( 'pwforms/page', { pageIndex: 0 }, [
				field,
				buttons,
			] );

			blockEditor.resetBlocks( [ pageBlock ] );
		} );

		await page.waitForFunction(
			() =>
				window.wp.data
					.select( 'core/block-editor' )
					.getBlocks()
					.some( ( block ) => block.name === 'pwforms/page' )
		);

		const result = await page.evaluate( () => {
			const select = window.wp.data.select( 'core/block-editor' );
			const pageClientId = select
				.getBlocks()
				.find( ( block ) => block.name === 'pwforms/page' ).clientId;

			return {
				// A field block IS insertable inside the page (the switch-bug fix).
				fieldInsertableInPage: select.canInsertBlockType(
					'pwforms/textfield',
					pageClientId
				),
				// A field block is NOT insertable at the document root (outside any
				// page) — ancestor enforcement.
				fieldInsertableAtRoot: select.canInsertBlockType(
					'pwforms/textfield'
				),
				// The recursive form embed is NOT insertable anywhere in the form
				// editor (kept out by the CPT-scoped allowed_block_types filter).
				formEmbedInsertableInPage: select.canInsertBlockType(
					'pwforms/form',
					pageClientId
				),
				formEmbedInsertableAtRoot:
					select.canInsertBlockType( 'pwforms/form' ),
				// The page container itself is available at the form-editor root.
				pageInsertableAtRoot:
					select.canInsertBlockType( 'pwforms/page' ),
			};
		} );

		expect( result.fieldInsertableInPage ).toBe( true );
		expect( result.fieldInsertableAtRoot ).toBe( false );
		expect( result.formEmbedInsertableInPage ).toBe( false );
		expect( result.formEmbedInsertableAtRoot ).toBe( false );
		expect( result.pageInsertableAtRoot ).toBe( true );
	} );

	test( 'a normal page editor hides the page + field blocks and the form embed stays available', async ( {
		admin,
		page,
	} ) => {
		await admin.createNewPost( { postType: 'page', title: 'Normal Page' } );
		await page.waitForFunction(
			() =>
				window.wp?.blocks?.getBlockType( 'pwforms/form' ) &&
				window.wp?.data?.select( 'core/block-editor' )
		);

		const result = await page.evaluate( () => {
			const select = window.wp.data.select( 'core/block-editor' );

			return {
				pageInsertable: select.canInsertBlockType( 'pwforms/page' ),
				fieldInsertable:
					select.canInsertBlockType( 'pwforms/textfield' ),
				formEmbedInsertable:
					select.canInsertBlockType( 'pwforms/form' ),
			};
		} );

		// The page + field blocks are kept out of the normal-post inserter; the
		// embed stays available so forms can be placed on content.
		expect( result.pageInsertable ).toBe( false );
		expect( result.fieldInsertable ).toBe( false );
		expect( result.formEmbedInsertable ).toBe( true );
	} );
} );
