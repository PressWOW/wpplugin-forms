/**
 * PressWOW Forms group -> Form Page transform E2E tests.
 *
 * Proves the `core/group` -> `pwforms/page` block transform is offered ONLY in
 * the `pwforms_form` CPT editor, never in a normal post/page editor (the
 * isMatch CPT-scoping gate), and that transforming actually produces a
 * pwforms/page carrying the group's inner field block.
 *
 * Robust assertions go through the core transforms API
 * (`wp.blocks.getPossibleBlockTransformations`), which is exactly what the
 * editor's block-switcher menu is built from; the screenshot additionally
 * captures the real "Transform to" menu showing the "Form Page" option.
 *
 * @package PressWOW\Forms\Tests
 */

const path = require( 'path' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const ARTIFACT_DIR = path.join( __dirname, 'artifacts', 'group-transform' );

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

async function waitForEditorReady( page ) {
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/page' ) &&
			window.wp?.blocks?.getBlockType( 'core/group' ) &&
			window.wp?.data?.select( 'core/block-editor' )
	);
}

// Seed a core/group wrapping a single pwforms/textfield, select the group, and
// return the names of the blocks the editor would offer it to transform INTO.
async function groupTransformTargets( page ) {
	return page.evaluate( () => {
		const { createBlock, getPossibleBlockTransformations } = window.wp.blocks;
		const blockEditor = window.wp.data.dispatch( 'core/block-editor' );

		const field = createBlock( 'pwforms/textfield', { label: 'Name' } );
		const group = createBlock( 'core/group', {}, [ field ] );
		blockEditor.resetBlocks( [ group ] );
		blockEditor.selectBlock( group.clientId );

		const selected = window.wp.data
			.select( 'core/block-editor' )
			.getBlock( group.clientId );

		return getPossibleBlockTransformations( [ selected ] ).map(
			( type ) => type.name
		);
	} );
}

test.describe( 'PressWOW Forms group -> Form Page transform', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await deleteExistingForms( requestUtils );
		await requestUtils.deleteAllPages();
	} );

	test( 'offers Form Page as a group transform in the form editor and carries the field across', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Group Transform Form',
		} );
		await waitForEditorReady( page );

		// The core transforms API (what the switcher menu is built from) offers
		// Form Page for the selected group inside the form CPT editor.
		const targets = await groupTransformTargets( page );
		expect( targets ).toContain( 'pwforms/page' );

		// VISUAL PROOF: open the real block-switcher "Transform to" menu and
		// capture the "Form Page" option.
		const switcher = page
			.getByRole( 'toolbar', { name: 'Block tools' } )
			.getByRole( 'button', { name: 'Group', exact: true } );
		await switcher.click();

		const transformMenuItem = page.getByRole( 'menuitem', {
			name: 'Form Page',
		} );
		await expect( transformMenuItem ).toBeVisible();

		await page.screenshot( {
			path: path.join( ARTIFACT_DIR, 'transform-menu.png' ),
		} );

		// Perform the transform and prove the result is a pwforms/page that
		// still contains the field block (inner blocks carried across).
		await transformMenuItem.click();

		const result = await page.evaluate( () => {
			const blocks = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks();
			const pageBlock = blocks.find(
				( block ) => block.name === 'pwforms/page'
			);
			return {
				topLevelNames: blocks.map( ( block ) => block.name ),
				pageInnerNames: pageBlock
					? pageBlock.innerBlocks.map( ( inner ) => inner.name )
					: [],
				pageIndex: pageBlock?.attributes?.pageIndex,
			};
		} );

		expect( result.topLevelNames ).toContain( 'pwforms/page' );
		expect( result.topLevelNames ).not.toContain( 'core/group' );
		expect( result.pageInnerNames ).toContain( 'pwforms/textfield' );
		expect( result.pageIndex ).toBe( 0 );
	} );

	test( 'does NOT offer Form Page as a group transform in a normal post editor', async ( {
		admin,
		page,
	} ) => {
		await admin.createNewPost( { postType: 'post', title: 'Normal Post' } );
		await waitForEditorReady( page );

		const targets = await groupTransformTargets( page );

		// The isMatch CPT-scoping gate keeps Form Page out of a normal post.
		expect( targets ).not.toContain( 'pwforms/page' );
	} );
} );
