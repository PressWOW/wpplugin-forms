/**
 * PressWOW Forms embed-block overhaul E2E tests (UX-B).
 *
 * Covers the happy path AND edge cases for the form-embed block rework:
 * - the empty embed renders a fixed-width Placeholder with a native
 *   SelectControl (not the old ComboboxControl) and selecting a form persists
 *   `formId`,
 * - a selected form renders a readonly, frontend-accurate ServerSideRender
 *   preview (a known field label appears) that is non-interactive,
 * - the toolbar "Edit form" button targets post.php?post=<id>&action=edit, and
 *   duplicate sidebar edit actions are absent,
 * - EDGE: no published forms shows an empty-state message, no crash,
 * - EDGE: a selected-but-deleted form renders the SSR placeholder gracefully,
 * - EDGE: opening the picker does not change the block's bounding box.
 *
 * The native <select> dropdown is OS-rendered, so geometry assertions target
 * the block/placeholder box (stable max-width + height around selection), not
 * the OS overlay itself.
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

async function seedForm( requestUtils, { title, status = 'publish' } ) {
	return requestUtils.rest( {
		method: 'POST',
		path: '/wp/v2/pwforms_form',
		params: {
			title,
			status,
			content:
				'<!-- wp:pwforms/textfield {"label":"Full name"} /-->' +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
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

async function insertEmbed( admin, editor, page, title ) {
	await admin.createNewPost( { title } );
	await waitForFormEmbedReady( page );
	await editor.insertBlock( { name: 'pwforms/form' } );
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

async function selectForm( page, clientId, formId ) {
	return page.evaluate(
		( args ) => {
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			dispatch.updateBlockAttributes( args.clientId, {
				formId: args.formId,
			} );
			return window.wp.data
				.select( 'core/block-editor' )
				.getBlockAttributes( args.clientId ).formId;
		},
		{ clientId, formId }
	);
}

test.describe( 'PressWOW Forms embed block (UX-B)', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await deleteExistingForms( requestUtils );
	} );

	test( 'empty embed shows one outer border, uses a full-width native SelectControl, and persists the selected formId', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const seeded = await seedForm( requestUtils, {
			title: 'Embed Target Form',
		} );

		await insertEmbed( admin, editor, page, 'Embed Host Empty' );

		const placeholder = editor.canvas
			.locator( '.pwforms-embed-placeholder' )
			.first();
		await expect( placeholder ).toBeVisible();

		// The picker is a native SelectControl (a real <select>), never the old
		// ComboboxControl (a text input + listbox).
		const nativeSelect = placeholder.locator( 'select' );
		await expect( nativeSelect ).toBeVisible();
		await expect(
			placeholder.locator( '.components-combobox-control' )
		).toHaveCount( 0 );

		// The outer block provides the only border and padding. The Placeholder
		// has neither, and the picker fills the available width.
		const geometry = await placeholder.evaluate( ( node ) => {
			const view = node.ownerDocument.defaultView;
			const placeholderStyle = view.getComputedStyle( node );
			const outer = node.closest( '.pwforms-editor-placeholder' );
			const outerStyle = view.getComputedStyle( outer );
			const select = node.querySelector( 'select' );

			return {
				borderWidth: placeholderStyle.borderTopWidth,
				boxShadow: placeholderStyle.boxShadow,
				maxWidth: placeholderStyle.maxWidth,
				paddingInlineStart: placeholderStyle.paddingInlineStart,
				placeholderWidth: node.getBoundingClientRect().width,
				outerContentWidth:
					outer.clientWidth -
					parseFloat( outerStyle.paddingInlineStart ) -
					parseFloat( outerStyle.paddingInlineEnd ),
				selectWidth: select.getBoundingClientRect().width,
			};
		} );
		expect( geometry.borderWidth ).toBe( '0px' );
		expect( geometry.boxShadow ).toBe( 'none' );
		expect( geometry.maxWidth ).toBe( 'none' );
		expect( geometry.paddingInlineStart ).toBe( '0px' );
		expect(
			Math.abs(
				geometry.placeholderWidth - geometry.outerContentWidth
			)
		).toBeLessThanOrEqual( 1 );
		expect(
			Math.abs( geometry.selectWidth - geometry.placeholderWidth )
		).toBeLessThanOrEqual( 1 );

		// Selecting a form persists the attribute.
		const clientId = await embedClientId( page );
		const persisted = await selectForm( page, clientId, seeded.id );
		expect( persisted ).toBe( seeded.id );
	} );

	test( 'a selected form renders a readonly, frontend-accurate SSR preview that is non-interactive', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const seeded = await seedForm( requestUtils, {
			title: 'Preview Source Form',
		} );

		await insertEmbed( admin, editor, page, 'Embed Host Preview' );
		const clientId = await embedClientId( page );
		await selectForm( page, clientId, seeded.id );

		// ServerSideRender renders the frontend markup into the canvas.
		const preview = editor.canvas.locator( '.pwforms-embed-preview' );
		await expect( preview ).toBeVisible();

		// A known field label from the seeded form appears in the SSR output.
		await expect(
			preview.locator( '.pwforms-form' )
		).toContainText( 'Full name' );

		// The input control rendered (proves frontend styles + markup reached
		// the canvas, since editorStyle now includes pwforms-frontend).
		const control = preview.locator( '.pwforms-field__control' ).first();
		await expect( control ).toBeVisible();

		// PLAUSIBILITY: the frontend LAYOUT CSS must actually APPLY inside the
		// canvas iframe — not merely be "present". The regression this guards:
		// the embed preview is real frontend markup, but the frontend stylesheet
		// did not reach the iframed canvas, so `.pwforms-field` fell back to
		// `display:inline` and the rows flowed inline and wrapped (label/input on
		// one line). The computed grid is the true signal and fails loudly on any
		// renderer/CSS/asset-injection drift.
		const canvasLayout = await preview
			.locator( '.pwforms-form' )
			.first()
			.evaluate( ( form ) => {
				const view = form.ownerDocument.defaultView;
				const fields = Array.from(
					form.querySelectorAll( '.pwforms-field' )
				);
				return {
					formDisplay: view.getComputedStyle( form ).display,
					fieldDisplays: fields.map(
						( field ) => view.getComputedStyle( field ).display
					),
				};
			} );
		expect( canvasLayout.formDisplay ).toBe( 'grid' );
		expect( canvasLayout.fieldDisplays.length ).toBeGreaterThan( 0 );
		// No field may be left as unstyled inline flow.
		canvasLayout.fieldDisplays.forEach( ( display ) => {
			expect( display ).toBe( 'grid' );
		} );

		// Non-interactive: the core <Disabled> boundary plus pointer-events:none.
		const pointerEvents = await preview.evaluate(
			( node ) =>
				node.ownerDocument.defaultView.getComputedStyle( node )
					.pointerEvents
		);
		expect( pointerEvents ).toBe( 'none' );

		// The disabled boundary marks descendant controls disabled / inert.
		const isInert = await control.evaluate( ( node ) => {
			return (
				node.disabled === true ||
				node.hasAttribute( 'disabled' ) ||
				node.closest( '[inert]' ) !== null ||
				node.closest( '.components-disabled' ) !== null
			);
		} );
		expect( isInert ).toBe( true );
	} );

	test( 'toolbar Edit form targets post.php without a duplicate sidebar edit control', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const seeded = await seedForm( requestUtils, {
			title: 'Edit Target Form',
		} );

		await insertEmbed( admin, editor, page, 'Embed Host Edit' );
		const clientId = await embedClientId( page );
		await selectForm( page, clientId, seeded.id );

		// Select the block so its toolbar renders.
		await page.evaluate( ( id ) => {
			window.wp.data.dispatch( 'core/block-editor' ).selectBlock( id );
		}, clientId );

		// Toolbar "Edit form" button (BlockControls group="other").
		const toolbarButton = page
			.locator( 'button[aria-label="Edit form"]' )
			.first();
		await expect( toolbarButton ).toBeVisible();

		// Open the block settings sidebar. Editing remains in the toolbar; the
		// sidebar only exposes form selection and per-embed settings.
		await editor.openDocumentSettingsSidebar();
		await expect(
			page.locator( 'a', { hasText: 'Edit in new tab' } )
		).toHaveCount( 0 );

		// The duplicate sidebar edit action is absent.
		await expect(
			page.locator( 'button', { hasText: 'Edit this form' } ).first()
		).toHaveCount( 0 );

		// And the "Override form settings" button is present.
		await expect(
			page
				.locator( 'button', { hasText: 'Override form settings' } )
				.first()
		).toBeVisible();

		// Clicking "Edit form" uses the shared handler. Whether the runtime
		// exposes getSettings().onNavigateToEntityRecord (which the post editor's
		// implementation resolves to a navigation) or we fall back to a plain
		// post.php navigation, the result is the same: we land on the form's
		// editor at post.php?post=<id>&action=edit.
		await Promise.all( [
			page.waitForURL( /post\.php\?post=\d+/, { timeout: 15000 } ),
			toolbarButton.click(),
		] );
		expect( page.url() ).toContain( `post=${ seeded.id }` );
		expect( page.url() ).toContain( 'action=edit' );
	} );

	test( 'EDGE: with no published forms the Placeholder shows an empty state and does not crash', async ( {
		admin,
		editor,
		page,
	} ) => {
		// No forms seeded (beforeEach deleted them all).
		await insertEmbed( admin, editor, page, 'Embed Host No Forms' );

		const placeholder = editor.canvas
			.locator( '.pwforms-embed-placeholder' )
			.first();
		await expect( placeholder ).toBeVisible();

		// Empty-state message, no picker, no crash.
		await expect(
			placeholder.locator( '.pwforms-embed-placeholder__empty' )
		).toBeVisible();
		await expect( placeholder.locator( 'select' ) ).toHaveCount( 0 );

		// The block is still selectable/intact.
		const clientId = await embedClientId( page );
		expect( clientId ).not.toBeNull();
	} );

	test( 'EDGE: a selected-but-deleted form renders the SSR placeholder gracefully', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const seeded = await seedForm( requestUtils, {
			title: 'Soon Deleted Form',
		} );

		await insertEmbed( admin, editor, page, 'Embed Host Deleted' );
		const clientId = await embedClientId( page );
		await selectForm( page, clientId, seeded.id );

		// Confirm the preview rendered first.
		await expect(
			editor.canvas.locator( '.pwforms-embed-preview' )
		).toBeVisible();

		// Delete the underlying form, then force the SSR preview to re-fetch by
		// re-setting the same attribute (triggers a re-render of the block).
		await requestUtils.rest( {
			method: 'DELETE',
			path: `/wp/v2/pwforms_form/${ seeded.id }`,
			params: { force: true },
		} );

		// Re-select the (now deleted) form on a freshly inserted embed so the SSR
		// request resolves against a missing post. A fresh embed has no prior
		// content cached, so the readonly preview shows the renderer's graceful
		// missing-form message rather than stale markup.
		await editor.insertBlock( { name: 'pwforms/form' } );
		const freshClientId = await page.evaluate( () => {
			const blocks = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.filter( ( candidate ) => candidate.name === 'pwforms/form' );
			return blocks[ blocks.length - 1 ].clientId;
		} );
		await selectForm( page, freshClientId, seeded.id );

		// No crash: the canvas still shows an embed preview, and the SSR renders
		// a graceful message/empty placeholder rather than throwing.
		const previews = editor.canvas.locator( '.pwforms-embed-preview' );
		await expect( previews.last() ).toBeVisible();
		// The renderer's preview branch returns "Select a published form." for a
		// missing form; SSR may alternatively show its "Block rendered as empty"
		// placeholder. Either is a graceful, non-crashing outcome.
		await expect( previews.last() ).toContainText(
			/published form|rendered as empty/i
		);
	} );

	test( 'EDGE: opening the picker does not change the block bounding box', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await seedForm( requestUtils, { title: 'Geometry Form A' } );
		await seedForm( requestUtils, { title: 'Geometry Form B' } );

		await insertEmbed( admin, editor, page, 'Embed Host Geometry' );

		const placeholder = editor.canvas
			.locator( '.pwforms-embed-placeholder' )
			.first();
		await expect( placeholder ).toBeVisible();

		const before = await placeholder.boundingBox();

		// Focus + open the native <select>. The OS overlay is rendered outside
		// the document, so the placeholder box must not grow.
		const nativeSelect = placeholder.locator( 'select' );
		await nativeSelect.focus();
		await nativeSelect.evaluate( ( node ) => node.click() );

		const after = await placeholder.boundingBox();

		// The placeholder height (and width) stay stable when the picker opens.
		expect( Math.abs( after.height - before.height ) ).toBeLessThanOrEqual(
			1
		);
		expect( Math.abs( after.width - before.width ) ).toBeLessThanOrEqual(
			1
		);

		// Opening the picker does not restore the old width constraint.
		const maxWidth = await placeholder.evaluate(
			( node ) =>
				node.ownerDocument.defaultView.getComputedStyle( node )
					.maxWidth
		);
		expect( maxWidth ).toBe( 'none' );
	} );
} );
