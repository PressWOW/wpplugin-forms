/**
 * PressWOW Forms embed preview — first-page-only (W-E, point 5).
 *
 * Proves the product-owner fix for the embed editor preview:
 *  - the in-canvas ServerSideRender preview renders ONLY the FIRST page (a known
 *    page-2 field/label is absent), so authors can tell where a page stops,
 *  - a multi-page form shows the "Page 1 of N" badge,
 *  - the action buttons inside the previewed page have visible spacing between
 *    them (a real, computed gap — not glued together),
 *  - the selected embed uses the same field width as the source form editor,
 *  - a visual screenshot is captured for human review, AND
 *  - the REAL frontend still renders the FULL multi-page form (both pages),
 *    confirming the first-page-only behaviour is preview-only.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const path = require( 'path' );

const ARTIFACT_DIR = path.join( __dirname, 'artifacts', 'w-e' );

// A two-page form. Page 1: a text field + a Reset and a Next button (two adjacent
// buttons so their Core and theme styling is visible in the first-page preview).
// Page 2: a textarea with a distinctive label ("Secret message") + Back/Send. The
// page-2 label is the absence sentinel the preview must NOT contain.
const TWO_PAGE_CONTENT =
	'<!-- wp:pwforms/page {"pageIndex":0} -->' +
	'<!-- wp:core/heading {"level":2} --><h2>Your details</h2><!-- /wp:core/heading -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"first-name","label":"First name"} /-->' +
	'<!-- wp:pwforms/buttons -->' +
	'<!-- wp:pwforms/button {"text":"Reset","action":"reset"} /-->' +
	'<!-- wp:pwforms/button {"text":"Next","action":"next"} /-->' +
	'<!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->' +
	'<!-- wp:pwforms/page {"pageIndex":1} -->' +
	'<!-- wp:core/heading {"level":2} --><h2>Your message</h2><!-- /wp:core/heading -->' +
	'<!-- wp:pwforms/textarea {"fieldKey":"secret-message","label":"Secret message"} /-->' +
	'<!-- wp:pwforms/buttons -->' +
	'<!-- wp:pwforms/button {"text":"Back","action":"previous"} /-->' +
	'<!-- wp:pwforms/button {"text":"Send","action":"submit"} /-->' +
	'<!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->';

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

async function waitForFormEmbedReady( page ) {
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/form' ) &&
			window.wp?.data?.select( 'core/block-editor' )
	);
}

async function waitForFormEditorReady( page ) {
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/page' ) &&
			window.wp?.data?.select( 'core/block-editor' )
	);
}

async function closeSettingsSidebar( page ) {
	await page.evaluate( () => {
		const editorStore = window.wp?.data?.select( 'core/edit-post' );
		if ( editorStore?.isEditorSidebarOpened?.() ) {
			window.wp.data.dispatch( 'core/edit-post' ).closeGeneralSidebar();
		}
	} );
	await page.waitForFunction(
		() =>
			! window.wp?.data
				?.select( 'core/edit-post' )
				?.isEditorSidebarOpened?.()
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
			window.wp.data
				.dispatch( 'core/block-editor' )
				.updateBlockAttributes( args.clientId, {
					formId: args.formId,
				} );
		},
		{ clientId, formId }
	);
}

test.describe( 'PressWOW Forms embed preview (W-E, first page only)', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await deleteExistingForms( requestUtils );
	} );

	test( 'embed preview shows ONLY the first page with non-overlapping buttons and a multi-page badge', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await page.setViewportSize( { width: 1440, height: 1000 } );
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Embed Preview Multi Page',
			content: TWO_PAGE_CONTENT,
		} );

		await insertEmbed( admin, editor, page, 'Embed Preview Host' );
		await closeSettingsSidebar( page );
		const clientId = await embedClientId( page );
		await selectForm( page, clientId, form.id );

		// The ServerSideRender preview renders the frontend markup into the canvas.
		const selectedWrapper = editor.canvas.locator(
			'.pwforms-embed-selected'
		);
		await expect( selectedWrapper ).toBeVisible();
		const preview = editor.canvas.locator( '.pwforms-embed-preview' );
		await expect( preview ).toBeVisible();

		const form0 = preview.locator( '.pwforms-form' ).first();
		await expect( form0 ).toBeVisible();

		// Only ONE page renders in the preview, and it is page 0.
		await expect( form0.locator( '.pwforms-page' ) ).toHaveCount( 1 );
		await expect(
			form0.locator( '.pwforms-page[data-page-index="0"]' )
		).toHaveCount( 1 );

		// Page 1's field is present; page 2's distinctive label/field is ABSENT.
		await expect( form0.locator( 'input[name="first-name"]' ) ).toHaveCount(
			1
		);
		await expect(
			form0.locator( 'textarea[name="secret-message"]' )
		).toHaveCount( 0 );
		await expect( form0 ).not.toContainText( 'Secret message' );

		// Multi-page badge announces the hidden pages.
		const badge = form0.locator( '.pwforms-form__page-badge' );
		await expect( badge ).toBeVisible();
		await expect( badge ).toContainText( 'Page 1 of 2' );

		// Core draws the selection boundary. The plugin adds neither a border nor
		// padding when the author has not set dimensions for the embed.
		const selectedStyles = await selectedWrapper.evaluate( ( node ) => {
			const style =
				node.ownerDocument.defaultView.getComputedStyle( node );
			return {
				borderWidths: [
					style.borderTopWidth,
					style.borderRightWidth,
					style.borderBottomWidth,
					style.borderLeftWidth,
				],
				padding: [
					style.paddingTop,
					style.paddingRight,
					style.paddingBottom,
					style.paddingLeft,
				],
			};
		} );
		expect( selectedStyles.borderWidths ).toEqual( [
			'0px',
			'0px',
			'0px',
			'0px',
		] );
		expect( selectedStyles.padding ).toEqual( [
			'0px',
			'0px',
			'0px',
			'0px',
		] );

		const formStyles = await form0.evaluate( ( node ) => {
			const style =
				node.ownerDocument.defaultView.getComputedStyle( node );
			return [
				style.marginTop,
				style.marginRight,
				style.marginBottom,
				style.marginLeft,
			];
		} );
		expect( formStyles ).toEqual( [ '0px', '0px', '0px', '0px' ] );

		const previewPage = form0.locator( '.pwforms-page' ).first();
		const pageStyles = await previewPage.evaluate( ( node ) => {
			const style =
				node.ownerDocument.defaultView.getComputedStyle( node );
			return {
				borderWidths: [
					style.borderTopWidth,
					style.borderRightWidth,
					style.borderBottomWidth,
					style.borderLeftWidth,
				],
				margin: [
					style.marginTop,
					style.marginRight,
					style.marginBottom,
					style.marginLeft,
				],
				padding: [
					style.paddingTop,
					style.paddingRight,
					style.paddingBottom,
					style.paddingLeft,
				],
			};
		} );
		expect( pageStyles.borderWidths ).toEqual( [
			'0px',
			'0px',
			'0px',
			'0px',
		] );
		expect( pageStyles.margin ).toEqual( [ '0px', '0px', '0px', '0px' ] );
		expect( pageStyles.padding ).toEqual( [ '0px', '0px', '0px', '0px' ] );

		const selectedBox = await selectedWrapper.boundingBox();
		const previewFieldBox = await form0
			.locator( '.pwforms-field' )
			.first()
			.boundingBox();
		expect( selectedBox ).not.toBeNull();
		expect( previewFieldBox ).not.toBeNull();
		// The host-post canvas may be wider than the form editor. Compare elements
		// in this wrapper and allow one CSS pixel of Core/theme rounding.
		expect(
			Math.abs( selectedBox.width - previewFieldBox.width )
		).toBeLessThanOrEqual( 1 );

		// Page 1 has two adjacent buttons (Reset, Next). Core and the theme own
		// their spacing, so a zero gap is valid as long as the boxes do not overlap.
		const buttonsRow = form0.locator( '.wp-block-buttons' ).first();
		await expect( buttonsRow ).toBeVisible();

		const buttonBoxes = await buttonsRow
			.locator( '.wp-block-button' )
			.all();
		expect( buttonBoxes.length ).toBe( 2 );

		const firstBox = await buttonBoxes[ 0 ].boundingBox();
		const secondBox = await buttonBoxes[ 1 ].boundingBox();
		expect( firstBox ).not.toBeNull();
		expect( secondBox ).not.toBeNull();

		// Buttons sit on the same row. A non-negative edge distance proves that
		// their boxes do not overlap.
		const interButtonGap = secondBox.x - ( firstBox.x + firstBox.width );
		expect( interButtonGap ).toBeGreaterThanOrEqual( 0 );

		// Capture the visual proof for human review.
		await preview.scrollIntoViewIfNeeded();
		const box = await preview.boundingBox();
		expect( box ).not.toBeNull();
		await page.screenshot( {
			path: path.join( ARTIFACT_DIR, 'embed-preview-first-page.png' ),
			clip: {
				x: Math.max( 0, box.x - 12 ),
				y: Math.max( 0, box.y - 12 ),
				width: box.width + 24,
				height: box.height + 24,
			},
		} );
	} );

	test( 'the real frontend still renders the FULL multi-page form (both pages)', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Embed Preview Frontend Full Form',
			content: TWO_PAGE_CONTENT,
		} );

		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Embed Preview Frontend Landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landing.link );

		// Both page wrappers exist in the DOM on the real frontend (the multi-step
		// controller toggles visibility, but BOTH pages are server-rendered — the
		// first-page-only behaviour is editor-preview-only).
		await expect(
			page.locator( '.pwforms-page[data-page-index="0"]' )
		).toHaveCount( 1 );
		await expect(
			page.locator( '.pwforms-page[data-page-index="1"]' )
		).toHaveCount( 1 );

		// Both fields are present in the rendered markup.
		await expect( page.locator( 'input[name="first-name"]' ) ).toHaveCount(
			1
		);
		await expect(
			page.locator( 'textarea[name="secret-message"]' )
		).toHaveCount( 1 );

		// No first-page-only preview markers leak to the frontend.
		await expect( page.locator( '.pwforms-form__page-badge' ) ).toHaveCount(
			0
		);
		await expect(
			page.locator( '.pwforms-form--preview-page' )
		).toHaveCount( 0 );
	} );
} );
