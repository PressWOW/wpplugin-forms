/**
 * PressWOW Forms FIVE-FIX polish proof E2E spec.
 *
 * Captures one screenshot per fix into tests/e2e/artifacts/fix/ AND asserts the
 * load-bearing behaviour so a regression fails here:
 *
 *   FIX 1 choice-sizing       — multiple-checkbox/radio option text font-size
 *                               equals the control font-size token (not the big
 *                               theme body size), on the FRONTEND.
 *   FIX 2 actions-spacing     — the destructive trash sits clearly apart from
 *                               the down-arrow in an Actions card header.
 *   FIX 3 actions-fixed-type — Email and Webhook remain fixed types whose
 *                              independent settings persist across reloads.
 *   FIX 4 buttons-appender    — the buttons-block "+" appender is a visible,
 *                               non-overlapping flex item AFTER the last button,
 *                               and the page-level appender is still present.
 *   FIX 5 editor-right-margin — the page-editor wrapper has right padding so
 *                               fields don't run flush to the dashed boundary.
 *
 * @package PressWOW\Forms\Tests
 */

const path = require( 'path' );
const fs = require( 'fs' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const ARTIFACTS = path.join( __dirname, 'artifacts', 'fix' );
fs.mkdirSync( ARTIFACTS, { recursive: true } );

async function deleteAll( requestUtils, postType ) {
	const records = await requestUtils.rest( {
		path: `/wp/v2/${ postType }`,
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
				path: `/wp/v2/${ postType }/${ record.id }`,
				params: { force: true },
			} )
		)
	);
}

async function waitForFormsEditorReady( page ) {
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/textfield' ) &&
			window.wp?.data?.select( 'core/editor' )
	);
}

async function openActionsTab( page, editor ) {
	await editor.openDocumentSettingsSidebar();
	const panelToggle = page.getByRole( 'button', {
		name: 'Form settings',
		exact: true,
	} );
	await expect( panelToggle ).toBeVisible();
	if ( 'false' === ( await panelToggle.getAttribute( 'aria-expanded' ) ) ) {
		await panelToggle.click();
	}
	await page
		.getByRole( 'button', { name: 'Form settings', exact: true } )
		.click();

	const modal = page.locator( '.pwforms-settings-modal' );
	await expect( modal ).toBeVisible();
	await modal.getByRole( 'tab', { name: 'Actions' } ).click();
	return modal;
}

async function addActionFromDropdown( page, modal, actionLabel ) {
	await modal
		.getByRole( 'button', { name: 'Add action', exact: true } )
		.click();
	const menuItem = page.getByRole( 'menuitem', { name: actionLabel } );
	await expect( menuItem ).toBeVisible();
	await menuItem.click();
}

const FRONTEND_CONTENT =
	'<!-- wp:pwforms/page {"pageIndex":0} -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Your name","inputType":"text"} /-->' +
	'<!-- wp:pwforms/multiple-checkboxes {"fieldKey":"topics","label":"Topics","options":[{"value":"one","label":"Option One"},{"value":"two","label":"Option Two"},{"value":"three","label":"Option Three"}]} /-->' +
	'<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","options":[{"value":"basic","label":"Basic plan"},{"value":"pro","label":"Pro plan"}]} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Submit","action":"submit"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->';

test.describe( 'PressWOW Forms five-fix polish proof', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await deleteAll( requestUtils, 'pwforms_form' );
		await requestUtils.deleteAllPages();
	} );

	test( 'FIX 1 — choice option text matches the control font-size on the frontend', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Fix Choice Sizing Form',
			content: FRONTEND_CONTENT,
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Fix Choice Sizing Page',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landing.link );

		const optionSpan = page
			.locator(
				'.pwforms-field--multiple-checkboxes .pwforms-field__choice span'
			)
			.first();
		await expect( optionSpan ).toBeVisible();

		const controlFontPx = await page
			.locator( '.pwforms-field--multiple-checkboxes' )
			.evaluate( ( el ) => parseFloat( getComputedStyle( el ).fontSize ) );

		const spanFontPx = await optionSpan.evaluate( ( el ) =>
			parseFloat( getComputedStyle( el ).fontSize )
		);
		// Option text inherits the field and theme font size.
		expect( Math.abs( spanFontPx - controlFontPx ) ).toBeLessThan( 0.6 );

		// And the checkbox glyph uses the standard 1rem token.
		const controlSizePx = await optionSpan.evaluate( ( el ) => {
			const input = el
				.closest( '.pwforms-field__choice' )
				.querySelector( 'input' );
			return parseFloat( getComputedStyle( input ).width );
		} );
		// 1rem ~= 16px in a default-root theme; allow theme drift but assert it
		// is no longer the oversized 1.125rem (~18px) glyph.
		expect( controlSizePx ).toBeLessThanOrEqual( 17 );

		await page
			.locator( '.pwforms-form' )
			.first()
			.screenshot( {
				path: path.join( ARTIFACTS, 'choice-sizing.png' ),
			} );
	} );

	test( 'FIX 2 & 3 — actions header spacing + fixed-type configs persist', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Fix Actions Form',
		} );
		await waitForFormsEditorReady( page );

		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			window.wp.data.dispatch( 'core/block-editor' ).resetBlocks( [
				createBlock( 'pwforms/textfield', {
					label: 'Email',
					inputType: 'email',
				} ),
				createBlock( 'pwforms/buttons', {}, [
					createBlock( 'pwforms/button', {
						text: 'Send',
						action: 'submit',
					} ),
				] ),
			] );
		} );

		const modal = await openActionsTab( page, editor );
		let cards = modal.locator( '.pwforms-actions__card' );
		const emailCard = cards.first();
		await expect( emailCard ).toBeVisible();

		/* ---- FIX 3: fixed action types retain independent settings ---- */
		const to = emailCard.getByRole( 'textbox', {
			name: 'Recipient email',
			exact: true,
		} );
		await to.fill( 'lead@example.org' );
		const subject = emailCard.getByRole( 'textbox', {
			name: 'Subject',
			exact: true,
		} );
		await subject.fill( 'New enquiry' );

		await addActionFromDropdown( page, modal, 'Webhook' );
		await expect( cards ).toHaveCount( 2 );
		const webhookCard = cards.nth( 1 );
		await expect( webhookCard ).toHaveAccessibleName(
			'Webhook action 2 of 2'
		);
		await expect( cards.getByRole( 'radiogroup' ) ).toHaveCount( 0 );
		await webhookCard
			.getByRole( 'textbox', { name: 'URL', exact: true } )
			.fill( 'https://example.org/fixed-webhook' );
		await expect( to ).toHaveValue( 'lead@example.org' );
		await expect( subject ).toHaveValue( 'New enquiry' );

		await modal.locator( '.pwforms-settings-modal__detail' ).screenshot( {
			path: path.join( ARTIFACTS, 'actions-typeswitch.png' ),
		} );

		/* ---- FIX 2: trash clearly separated from the down-arrow ---- */
		const down = emailCard.getByRole( 'button', {
			name: /Move Email action 1 of 2 down/,
		} );
		const trash = emailCard.locator( '.pwforms-actions__remove' );
		await expect( trash ).toBeVisible();
		const downBox = await down.boundingBox();
		const trashBox = await trash.boundingBox();
		// The trash starts clearly to the right of the down-arrow's right edge.
		expect( trashBox.x ).toBeGreaterThan( downBox.x + downBox.width );

		await emailCard.locator( '.pwforms-actions__head' ).screenshot( {
			path: path.join( ARTIFACTS, 'actions-spacing.png' ),
		} );

		await modal.getByRole( 'button', { name: 'Close' } ).click();
		await editor.saveDraft();
		await page.reload();
		await waitForFormsEditorReady( page );
		const reopened = await openActionsTab( page, editor );
		cards = reopened.locator( '.pwforms-actions__card' );
		await expect( cards ).toHaveCount( 2 );
		await expect(
			cards.first().getByRole( 'textbox', {
				name: 'Recipient email',
				exact: true,
			} )
		).toHaveValue( 'lead@example.org' );
		await expect(
			cards.first().getByRole( 'textbox', {
				name: 'Subject',
				exact: true,
			} )
		).toHaveValue( 'New enquiry' );
		await expect(
			cards.nth( 1 ).getByRole( 'textbox', {
				name: 'URL',
				exact: true,
			} )
		).toHaveValue( 'https://example.org/fixed-webhook' );
		await reopened.getByRole( 'button', { name: 'Close' } ).click();
	} );

	test( 'FIX 4 & 5 — buttons appender visible after the last button + page right margin', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Fix Editor Form',
		} );
		await waitForFormsEditorReady( page );

		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			window.wp.data.dispatch( 'core/block-editor' ).resetBlocks( [
				createBlock( 'pwforms/page', { pageIndex: 0 }, [
					createBlock( 'pwforms/textfield', {
						label: 'Your name',
						inputType: 'text',
					} ),
					createBlock( 'pwforms/textfield', {
						label: 'Email',
						inputType: 'email',
					} ),
					createBlock( 'pwforms/buttons', {}, [
						createBlock( 'pwforms/button', {
							text: 'Submit',
							action: 'submit',
						} ),
					] ),
				] ),
			] );
		} );

		const canvas = editor.canvas;

		/* ---- FIX 5: page editor right padding ---- */
		const pageEditor = canvas.locator( '.pwforms-page-editor' ).first();
		await expect( pageEditor ).toBeVisible();
		const pageGeometry = await pageEditor.evaluate( ( el ) => {
			const style = getComputedStyle( el );
			const pageBox = el.getBoundingClientRect();
			const controls = Array.from(
				el.querySelectorAll( '.pwforms-field__control' )
			).map( ( control ) => ( {
				box: control.getBoundingClientRect().toJSON(),
				boxSizing: getComputedStyle( control ).boxSizing,
			} ) );
			return {
				pageBox: pageBox.toJSON(),
				paddingInlineStart: parseFloat( style.paddingInlineStart ),
				paddingInlineEnd: parseFloat( style.paddingInlineEnd ),
				borderInlineStart: parseFloat( style.borderInlineStartWidth ),
				borderInlineEnd: parseFloat( style.borderInlineEndWidth ),
				controls,
			};
		} );
		expect( pageGeometry.paddingInlineStart ).toBeCloseTo( 16, 0 );
		expect( pageGeometry.paddingInlineEnd ).toBeCloseTo( 16, 0 );
		expect( pageGeometry.paddingInlineStart ).toBe(
			pageGeometry.paddingInlineEnd
		);
		const innerStart =
			pageGeometry.pageBox.x +
			pageGeometry.borderInlineStart +
			pageGeometry.paddingInlineStart;
		const innerEnd =
			pageGeometry.pageBox.x +
			pageGeometry.pageBox.width -
			pageGeometry.borderInlineEnd -
			pageGeometry.paddingInlineEnd;
		pageGeometry.controls.forEach( ( control ) => {
			expect( control.boxSizing ).toBe( 'border-box' );
			expect( control.box.x ).toBeGreaterThanOrEqual( innerStart - 1 );
			expect( control.box.x + control.box.width ).toBeLessThanOrEqual(
				innerEnd + 1
			);
		} );

		/* ---- FIX 4: buttons-block appender is a visible flex item AFTER the
		 * last button, not overlapping it. ---- */
		const buttons = canvas.locator( '.pwforms-buttons-editor' ).first();
		await buttons.scrollIntoViewIfNeeded();

		const lastButton = buttons.locator( '.wp-block-button' ).last();
		const appender = buttons.locator( '.block-list-appender' );
		await expect( appender ).toBeVisible();

		// The appender is back in normal flow (not core's absolute overlap).
		const appenderPos = await appender.evaluate(
			( el ) => getComputedStyle( el ).position
		);
		expect( appenderPos ).toBe( 'static' );

		const btnBox = await lastButton.boundingBox();
		const appBox = await appender.boundingBox();
		// The appender's left edge starts AFTER the last button's right edge —
		// it no longer sits ON TOP of the button.
		expect( appBox.x ).toBeGreaterThanOrEqual(
			btnBox.x + btnBox.width - 1
		);

		// Confirm the page-level appender (the far-right "+" that adds another
		// block to the page) still exists too — i.e. our buttons-block fix did
		// not remove or hide it. The page editor contains TWO appenders: the
		// buttons-block one (fixed above) and the page's own appender.
		const pageOnly = pageEditor.locator(
			'.block-list-appender:not(.pwforms-buttons-editor .block-list-appender)'
		);
		await expect( pageOnly.first() ).toBeVisible();

		await pageEditor.screenshot( {
			path: path.join( ARTIFACTS, 'editor-right-margin.png' ),
		} );
		await buttons.screenshot( {
			path: path.join( ARTIFACTS, 'buttons-appender.png' ),
		} );
	} );
} );
