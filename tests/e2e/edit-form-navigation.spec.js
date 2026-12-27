/**
 * PressWOW Forms "Edit form" navigation E2E tests (shipped-regression guard).
 *
 * Regression context: a prior change made the embed block's "Edit form"
 * affordance PREFER the block editor's in-place
 * `getSettings().onNavigateToEntityRecord({ postId, postType })` entity switch.
 * In the POST editor that in-place switch does not load the `pwforms_form` CPT
 * and lands in an EMPTY Gutenberg editor — the form's content never mounts.
 *
 * The fix: the BlockControls toolbar "Edit form" button must full-page navigate
 * to the form CPT's OWN editor at `post.php?post=<formId>&action=edit`, which
 * loads the populated form editor reliably.
 *
 * These tests:
 *   1. seed a published pwforms_form (a pwforms/page with a couple of fields +
 *      a submit button) and a post embedding it via the pwforms/form block,
 *   2. open the post editor, select the embed, click the toolbar "Edit form",
 *   3. assert the browser navigates to post.php?post=<formId>&action=edit AND
 *      that the loaded editor is the FORM editor populated with the form's
 *      content (title matches, the form's blocks are present in the canvas) —
 *      NOT an empty editor,
 *   4. verify the Inspector has no duplicate edit affordance.
 *
 * This spec FAILS against the broken onNavigateToEntityRecord behavior (the
 * in-place switch yields an empty editor with the post title, no form blocks)
 * and PASSES after the fix.
 *
 * @package PressWOW\Forms\Tests
 */

const path = require( 'path' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const FORM_TITLE = 'Edit Form Navigation Target';

const ARTIFACT_DIR = path.resolve(
	__dirname,
	'artifacts',
	'edit-form'
);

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

// Seed a published form whose content is a pwforms/page with two fields and a
// submit button. After clicking "Edit form" we assert these very blocks appear
// in the loaded editor canvas, which proves the FORM editor (not an empty one)
// mounted.
async function seedForm( requestUtils ) {
	return requestUtils.rest( {
		method: 'POST',
		path: '/wp/v2/pwforms_form',
		params: {
			title: FORM_TITLE,
			status: 'publish',
			content:
				'<!-- wp:pwforms/page -->' +
				'<!-- wp:pwforms/textfield {"label":"Full name"} /-->' +
				'<!-- wp:pwforms/textfield {"inputType":"email","label":"Email"} /-->' +
				'<!-- wp:pwforms/buttons -->' +
				'<!-- wp:pwforms/button {"text":"Send","action":"submit"} /-->' +
				'<!-- /wp:pwforms/buttons -->' +
				'<!-- /wp:pwforms/page -->',
		},
	} );
}

async function waitForFormEmbedReady( page ) {
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/form' ) &&
			window.wp?.data?.select( 'core/block-editor' )
	);
}

async function insertEmbed( admin, editor, page, formId ) {
	await admin.createNewPost( { title: 'Edit Form Navigation Host' } );
	await waitForFormEmbedReady( page );
	await editor.insertBlock( {
		name: 'pwforms/form',
		attributes: { formId },
	} );
}

function embedClientId( page ) {
	return page.evaluate( () => {
		const block = window.wp.data
			.select( 'core/block-editor' )
			.getBlocks()
			.find( ( candidate ) => candidate.name === 'pwforms/form' );
		return block ? block.clientId : null;
	} );
}

// After navigation lands on the form CPT editor, this resolves once the editor
// has mounted the form's blocks. Returns the flat list of block names + the
// edited post title so callers can assert the FORM (not an empty editor)
// loaded.
async function readLoadedFormEditor( page ) {
	await page.waitForFunction(
		() =>
			window.wp?.data?.select( 'core/editor' ) &&
			window.wp?.data?.select( 'core/block-editor' ) &&
			// The editor is settled once it has a current post type and the
			// block list is populated (or definitively empty).
			window.wp.data.select( 'core/editor' ).getCurrentPostType() !==
				null
	);

	// Give the editor a beat to deserialize content into the block tree.
	await page.waitForFunction(
		() => {
			const blocks = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks();
			return Array.isArray( blocks );
		}
	);

	return page.evaluate( () => {
		const collect = ( blocks ) =>
			blocks.reduce( ( names, block ) => {
				names.push( block.name );
				if ( block.innerBlocks?.length ) {
					names.push( ...collect( block.innerBlocks ) );
				}
				return names;
			}, [] );

		const editorSelect = window.wp.data.select( 'core/editor' );
		const blocks = window.wp.data
			.select( 'core/block-editor' )
			.getBlocks();

		return {
			postType: editorSelect.getCurrentPostType(),
			title: editorSelect.getEditedPostAttribute( 'title' ),
			blockNames: collect( blocks ),
		};
	} );
}

test.describe( 'PressWOW Forms "Edit form" opens the populated form editor', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await deleteExistingForms( requestUtils );
	} );

	test( 'toolbar "Edit form" navigates to the form editor populated with the form content', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const seeded = await seedForm( requestUtils );

		await insertEmbed( admin, editor, page, seeded.id );
		const clientId = await embedClientId( page );

		// Select the block so its toolbar renders.
		await page.evaluate( ( id ) => {
			window.wp.data.dispatch( 'core/block-editor' ).selectBlock( id );
		}, clientId );

		const toolbarButton = page
			.locator( 'button[aria-label="Edit form"]' )
			.first();
		await expect( toolbarButton ).toBeVisible();

		// Click "Edit form" and assert a FULL-PAGE navigation to the form CPT
		// editor URL. The broken onNavigateToEntityRecord behavior would do an
		// in-place switch (no navigation, empty editor) and fail this.
		await Promise.all( [
			page.waitForURL(
				new RegExp( `post\\.php\\?post=${ seeded.id }(&|&amp;).*action=edit` ),
				{ timeout: 20000 }
			),
			toolbarButton.click(),
		] );

		expect( page.url() ).toContain( `post=${ seeded.id }` );
		expect( page.url() ).toContain( 'action=edit' );

		// The loaded editor is the FORM editor populated with the form content:
		// the post type is the form CPT, the title matches the seeded form, and
		// the form's blocks are present in the canvas — NOT an empty editor.
		const loaded = await readLoadedFormEditor( page );

		expect( loaded.postType ).toBe( 'pwforms_form' );
		expect( loaded.title ).toBe( FORM_TITLE );
		// The page container + at least one field block must be present. An
		// empty editor (the regression) would have an empty blockNames array.
		expect( loaded.blockNames ).toContain( 'pwforms/page' );
		expect(
			loaded.blockNames.filter( ( name ) => name === 'pwforms/textfield' )
				.length
		).toBeGreaterThanOrEqual( 1 );
		expect( loaded.blockNames ).toContain( 'pwforms/button' );

		// VISUAL PROOF: capture the populated form editor.
		await editor.canvas
			.locator( '.pwforms-page-editor, .pwforms-field-editor' )
			.first()
			.waitFor( { state: 'visible', timeout: 15000 } );
		await page.screenshot( {
			path: path.join( ARTIFACT_DIR, 'edit-form-loaded.png' ),
			fullPage: true,
		} );
	} );

	test( 'the Form panel has no duplicate edit action and offers "Override form settings"', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const seeded = await seedForm( requestUtils );

		await insertEmbed( admin, editor, page, seeded.id );
		const clientId = await embedClientId( page );

		await page.evaluate( ( id ) => {
			window.wp.data.dispatch( 'core/block-editor' ).selectBlock( id );
		}, clientId );

		await editor.openDocumentSettingsSidebar();

		// The "Edit in new tab" link was REMOVED in the override-modal refactor.
		await expect(
			page.locator( 'a', { hasText: 'Edit in new tab' } )
		).toHaveCount( 0 );

		// Editing is available only in the selected block's toolbar.
		await expect(
			page.locator( 'button', { hasText: 'Edit this form' } ).first()
		).toHaveCount( 0 );

		// The override editing UI is now a button that opens a modal.
		await expect(
			page
				.locator( 'button', { hasText: 'Override form settings' } )
				.first()
		).toBeVisible();
	} );
} );
