/**
 * PressWOW Forms settings modal (UX-C) E2E tests.
 *
 * Opens the Preferences-style master-detail modal from the PRIMARY entry — the
 * "Form settings" document-sidebar panel (mirroring core's Featured Image
 * panel), not the buried Options-menu item. Asserts the desktop layout,
 * viewport-bounded height, narrow-screen navigation, keyboard navigation, and
 * focus management. Sets recipient + redirect URL, closes, reloads, and asserts
 * persistence via REST meta.
 *
 * @package PressWOW\Forms\Tests
 */

const path = require( 'path' );
const fs = require( 'fs' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const ARTIFACTS = path.join( __dirname, 'artifacts' );
const WD_ARTIFACTS = path.join( ARTIFACTS, 'w-d' );
fs.mkdirSync( WD_ARTIFACTS, { recursive: true } );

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
			window.wp?.blocks?.getBlockType( 'pwforms/textfield' ) &&
			window.wp?.data?.select( 'core/editor' )
	);
}

// Open the settings modal from the primary document-sidebar entry.
async function openSettingsModalFromSidebar( page, editor ) {
	await editor.openDocumentSettingsSidebar();

	const trigger = page.getByRole( 'button', {
		name: 'Form settings',
		exact: true,
	} );
	await expect( trigger ).toBeVisible();
	await trigger.click();

	const modal = page.locator( '.pwforms-settings-modal' );
	await expect( modal ).toBeVisible();
	return modal;
}

async function addActionFromDropdown(
	page,
	modal,
	actionLabel,
	useKeyboard = false
) {
	const addButton = modal.getByRole( 'button', {
		name: 'Add action',
		exact: true,
	} );
	if ( useKeyboard ) {
		await addButton.focus();
		await page.keyboard.press( 'Enter' );
	} else {
		await addButton.click();
	}

	const menuItem = page.getByRole( 'menuitem', {
		name: actionLabel,
	} );
	await expect( menuItem ).toBeVisible();
	if ( useKeyboard ) {
		await menuItem.focus();
		await page.keyboard.press( 'Enter' );
	} else {
		await menuItem.click();
	}
}

async function modalFrameBox( page ) {
	return page.locator( '.pwforms-settings-modal' ).boundingBox();
}

test.describe( 'PressWOW Forms settings modal', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await deleteExistingForms( requestUtils );
	} );

	test( 'sidebar entry opens a bounded desktop modal, supports keyboard navigation and focus management, and persists meta', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await page.setViewportSize( { width: 1440, height: 1000 } );
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'E2E Settings Modal Form',
		} );
		await waitForFormsEditorReady( page );
		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			window.wp.data.dispatch( 'core/block-editor' ).resetBlocks( [
				createBlock( 'pwforms/textarea', {
					fieldKey: 'message',
					label: 'Message',
				} ),
			] );
		} );

		// Insert an email field so the Reply-To field options are populated.
		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			window.wp.data.dispatch( 'core/block-editor' ).resetBlocks( [
				createBlock( 'pwforms/textfield', {
					label: 'Email Address',
					inputType: 'email',
				} ),
			] );
		} );

		// PRIMARY ENTRY: the document-sidebar panel must exist and read like a
		// document panel (a prominent full-width button), not be buried in the
		// Options ⋮ menu.
		await editor.openDocumentSettingsSidebar();
		const openBtn = page.getByRole( 'button', {
			name: 'Form settings',
			exact: true,
		} );
		await expect( openBtn ).toBeVisible();
		const slim = page.locator( '.pwforms-settings-panel' );
		await expect( slim ).toBeVisible();
		await expect( openBtn ).toHaveText( 'Form settings' );
		await expect( openBtn ).toHaveAttribute( 'aria-haspopup', 'dialog' );
		await expect( openBtn ).not.toHaveClass( /is-secondary/ );
		const openButtonStyle = await openBtn.evaluate( ( element ) => {
			const style = window.getComputedStyle( element );
			return { color: style.color, boxShadow: style.boxShadow };
		} );
		expect( openButtonStyle.color ).toBe( 'rgb(30, 30, 30)' );
		expect( openButtonStyle.boxShadow ).toContain( 'rgb(219, 219, 219)' );
		// The button is full-width (Featured-Image-style prominence): it spans
		// nearly the whole panel column.
		const panelBox = await slim.boundingBox();
		const btnBox = await openBtn.boundingBox();
		expect( btnBox.width ).toBeGreaterThan( panelBox.width * 0.8 );

		// Capture the Featured-Image-style settings entry (W-D point 14) for
		// visual review BEFORE opening the modal.
		await slim.screenshot( {
			path: path.join( ARTIFACTS, 'w-d', 'form-settings-entry.png' ),
		} );

		await openBtn.click();
		const modal = page.locator( '.pwforms-settings-modal' );
		await expect( modal ).toBeVisible();
		const generalBox = await modalFrameBox( page );
		expect( generalBox.width ).toBeCloseTo( 750, 0 );
		expect( generalBox.height ).toBeCloseTo( 700, 0 );

		// LEFT vertical category nav (master) + RIGHT detail (detail), driven
		// by the stable TabPanel.
		const tablist = modal.locator( '[role="tablist"]' );
		await expect( tablist ).toHaveAttribute(
			'aria-orientation',
			'vertical'
		);
		const tabs = modal.getByRole( 'tab' );
		await expect( tabs ).toHaveCount( 3 );
		await expect(
			modal.getByRole( 'tab', { name: 'General' } )
		).toBeVisible();
		await expect(
			modal.getByRole( 'tab', { name: 'Actions' } )
		).toBeVisible();
		await expect(
			modal.getByRole( 'tab', { name: 'Confirmation' } )
		).toBeVisible();

		// Core Preferences geometry: 160-pixel navigation, 40-pixel rows, and a
		// 184-pixel detail offset from the modal edge.
		const navBox = await modal
			.locator( '.preferences__tabs-tablist' )
			.boundingBox();
		const activeTab = modal.getByRole( 'tab', { name: 'General' } );
		const activeTabBox = await activeTab.boundingBox();
		const detailBox = await modal
			.locator( '.pwforms-settings-modal__detail' )
			.boundingBox();
		expect( navBox.width ).toBeCloseTo( 160, 0 );
		expect( activeTabBox.height ).toBeCloseTo( 40, 0 );
		expect( detailBox.x - generalBox.x ).toBeCloseTo( 184, 0 );

		// Capture the open modal for visual review of Preferences parity.
		await modal.screenshot( {
			path: path.join( ARTIFACTS, 'settings-modal.png' ),
		} );

		// Vertical TabPanel keyboard navigation follows the visual order.
		const generalTab = modal.getByRole( 'tab', { name: 'General' } );
		await generalTab.focus();
		await page.keyboard.press( 'ArrowDown' );
		await expect(
			modal.getByRole( 'tab', { name: 'Actions' } )
		).toHaveAttribute( 'aria-selected', 'true' );

		/* ---- EDGE: long content scrolls inside the detail pane ---- */
		// The detail pane is the scroll container (overflow-y:auto). Force it
		// to overflow and confirm the modal frame is unchanged while the pane
		// scrolls internally.
		await modal.getByRole( 'tab', { name: 'Actions' } ).click();
		expect( await modalFrameBox( page ) ).toEqual( generalBox );
		for ( let index = 0; index < 4; index++ ) {
			await addActionFromDropdown( page, modal, 'Email' );
		}
		const detail = modal.locator( '.pwforms-settings-modal__detail' );
		const overflow = await detail.evaluate(
			( el ) => window.getComputedStyle( el ).overflowY
		);
		expect( overflow ).toBe( 'auto' );

		const { canScroll, scrolledTo } = await detail.evaluate( ( el ) => {
			el.scrollTop = el.scrollHeight; // attempt to scroll to the bottom
			return {
				canScroll: el.scrollHeight > el.clientHeight,
				scrolledTo: el.scrollTop,
			};
		} );
		expect( canScroll ).toBe( true );
		expect( scrolledTo ).toBeGreaterThan( 0 );

		// Successive Tab presses stay inside the modal. Escape closes it and
		// returns focus to the trigger.
		await modal.getByRole( 'button', { name: 'Close' } ).focus();
		for ( let index = 0; index < 8; index++ ) {
			await page.keyboard.press( 'Tab' );
			expect(
				await modal.evaluate( ( element ) =>
					element.contains( element.ownerDocument.activeElement )
				)
			).toBe( true );
		}
		await page.keyboard.press( 'Escape' );
		await expect( modal ).toBeHidden();
		await expect( openBtn ).toBeFocused();
		await openBtn.click();
		await expect( modal ).toBeVisible();

		/* ---- Persist: an action recipient + redirect URL ---- */
		// The Actions tab seeds one email action; set its To to a known address so
		// the persisted `_pwforms_actions` array is deterministic.
		await modal.getByRole( 'tab', { name: 'Actions' } ).click();
		await modal
			.locator( '.pwforms-actions__card' )
			.first()
			.getByRole( 'textbox', {
				name: 'Recipient email',
				exact: true,
			} )
			.fill( 'a@example.com' );

		await modal.getByRole( 'tab', { name: 'Confirmation' } ).click();
		expect( await modalFrameBox( page ) ).toEqual( generalBox );
		// Confirmation is always a redirect (W-D point 3): the tab shows ONLY the
		// Redirect URL control — no mode toggle, no success-message textarea.
		await expect(
			modal.getByRole( 'radio', { name: 'Redirect', exact: true } )
		).toHaveCount( 0 );
		await expect(
			modal.getByRole( 'textbox', { name: 'Success message' } )
		).toHaveCount( 0 );

		// The Redirect URL uses URLInput (W-D point 4): a combobox with
		// site-content suggestions while typing, but any URL is accepted. Scope to
		// the URLInput wrapper's input inside the Confirmation detail pane.
		const detailPane = modal.locator( '.pwforms-settings-modal__detail' );
		const redirectField = detailPane
			.locator(
				'.block-editor-url-input input, .pwforms-settings__redirect-url input, input[role="combobox"]'
			)
			.first();
		await expect( redirectField ).toBeVisible();
		// Type a query that should surface a site-content suggestion list.
		await redirectField.fill( 'sample' );
		// URLInput renders an aria-owned listbox of suggestions; wait briefly for
		// it (non-fatal — the field still accepts free text either way).
		const suggestions = page.locator(
			'.block-editor-url-input__suggestions [role="option"], [role="listbox"][id*="url-input"] [role="option"]'
		);
		await suggestions
			.first()
			.waitFor( { state: 'visible', timeout: 4000 } )
			.catch( () => {} );
		const suggestionCount = await suggestions.count();

		// Capture the Confirmation tab (URL-only) for visual review (W-D).
		await modal.locator( '.pwforms-settings-modal__detail' ).screenshot( {
			path: path.join( ARTIFACTS, 'w-d', 'confirmation-tab-url.png' ),
		} );

		// Any URL is accepted (not just site content): set an external URL.
		await redirectField.fill( 'https://example.org/thanks/' );
		// Dismiss any open suggestion popover by moving focus to the tab nav (do
		// NOT press Escape — that closes the whole Modal).
		await modal.getByRole( 'tab', { name: 'General' } ).click();
		await modal.getByRole( 'tab', { name: 'Confirmation' } ).click();
		await expect( redirectField ).toHaveValue(
			'https://example.org/thanks/'
		);

		await modal.getByRole( 'button', { name: 'Close' } ).click();
		await expect( page.locator( '.pwforms-settings-modal' ) ).toBeHidden();

		await page.waitForFunction( () =>
			window.wp.data.select( 'core/editor' ).isEditedPostDirty()
		);
		await editor.saveDraft();

		const formId = Number(
			new URL( page.url() ).searchParams.get( 'post' )
		);

		// Reload, reopen from the sidebar, assert the controls persisted.
		await page.reload();
		await waitForFormsEditorReady( page );
		const reopened = await openSettingsModalFromSidebar( page, editor );
		await reopened.getByRole( 'tab', { name: 'Actions' } ).click();
		await expect(
			reopened
				.locator( '.pwforms-actions__card' )
				.first()
				.getByRole( 'textbox', {
					name: 'Recipient email',
					exact: true,
				} )
		).toHaveValue( 'a@example.com' );
		await reopened.getByRole( 'tab', { name: 'Confirmation' } ).click();
		await expect(
			reopened
				.locator( '.pwforms-settings-modal__detail' )
				.locator(
					'.block-editor-url-input input, .pwforms-settings__redirect-url input, input[role="combobox"]'
				)
				.first()
		).toHaveValue( 'https://example.org/thanks/' );
		await reopened.getByRole( 'button', { name: 'Close' } ).click();

		// Assert persistence via REST meta. The confirmation-mode/message meta no
		// longer exist (W-D point 3).
		const saved = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ formId }`,
			params: { context: 'edit' },
		} );
		// The Actions array persisted with the edited recipient on its first action.
		expect( Array.isArray( saved.meta._pwforms_actions ) ).toBe( true );
		expect( saved.meta._pwforms_actions[ 0 ] ).toMatchObject( {
			type: 'email',
			settings: { to: 'a@example.com' },
		} );
		expect( saved.meta._pwforms_redirect_url ).toBe(
			'https://example.org/thanks/'
		);
		expect( saved.meta._pwforms_confirmation_mode ).toBeUndefined();
		expect( saved.meta._pwforms_success_message ).toBeUndefined();

		// Note the suggestion count for the run log (suggestions are best-effort;
		// the field always accepts free text).
		test.info().annotations.push( {
			type: 'urlinput-suggestions',
			description: `Redirect URL suggestion options seen: ${ suggestionCount }`,
		} );
	} );

	test( 'adds fixed Email and Webhook actions, persists provider settings, and contains them at 320px RTL', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await page.setViewportSize( { width: 1440, height: 1000 } );
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Fixed action authoring',
		} );
		await waitForFormsEditorReady( page );

		const modal = await openSettingsModalFromSidebar( page, editor );
		await modal.getByRole( 'tab', { name: 'Actions' } ).click();
		const cards = modal.locator( '.pwforms-actions__card' );
		await expect( cards ).toHaveCount( 1 );
		const addButton = modal.getByRole( 'button', {
			name: 'Add action',
			exact: true,
		} );
		await expect( addButton ).toHaveCount( 1 );
		await expect( modal.locator( '.pwforms-actions__toolbar' ) ).toHaveCount(
			1
		);
		await expect( modal.locator( '.pwforms-actions__list' ) ).toHaveCount( 1 );
		expect(
			await modal.locator( '.pwforms-actions' ).evaluate( ( actions ) => {
				const toolbar = actions.querySelector(
					'.pwforms-actions__toolbar'
				);
				const list = actions.querySelector( '.pwforms-actions__list' );
				return !! (
					toolbar.compareDocumentPosition( list ) &
					Node.DOCUMENT_POSITION_FOLLOWING
				);
			} )
		).toBe( true );

		await addActionFromDropdown( page, modal, 'Email' );
		await expect( cards ).toHaveCount( 2 );
		await expect( cards.nth( 1 ) ).toHaveAccessibleName(
			'Email action 2 of 2'
		);

		await addActionFromDropdown( page, modal, 'Webhook', true );
		await expect( cards ).toHaveCount( 3 );
		const webhook = cards.nth( 2 );
		await expect( webhook ).toHaveAccessibleName( 'Webhook action 3 of 3' );
		await expect( webhook ).toBeFocused();

		// Fixed-type cards expose their settings, never a type-switching control.
		await expect( cards.getByRole( 'radiogroup' ) ).toHaveCount( 0 );
		await expect(
			cards.getByRole( 'radio', { name: 'Email', exact: true } )
		).toHaveCount( 0 );
		await expect(
			cards.getByRole( 'radio', { name: 'Webhook', exact: true } )
		).toHaveCount( 0 );

		await cards
			.nth( 1 )
			.getByRole( 'textbox', {
				name: 'Recipient email',
				exact: true,
			} )
			.fill( 'second@example.org' );
		await webhook
			.getByRole( 'combobox', { name: 'Method', exact: true } )
			.selectOption( 'POST' );
		await webhook
			.getByRole( 'textbox', { name: 'URL', exact: true } )
			.fill( 'https://example.org/action-hook' );
		await webhook
			.getByRole( 'button', { name: 'Add Headers row', exact: true } )
			.click();
		await webhook
			.getByRole( 'textbox', { name: 'Headers key 1', exact: true } )
			.fill( 'X-Source' );
		await webhook
			.getByRole( 'textbox', { name: 'Headers value 1', exact: true } )
			.fill( '%message%' );
		await webhook
			.getByRole( 'combobox', { name: 'Body', exact: true } )
			.selectOption( 'raw' );
		await webhook
			.getByRole( 'textbox', { name: 'Raw body', exact: true } )
			.fill( '{"message":"%message%"}' );

		await modal.getByRole( 'button', { name: 'Close' } ).click();
		await editor.saveDraft();
		const formId = Number(
			new URL( page.url() ).searchParams.get( 'post' )
		);
		await page.reload();
		await waitForFormsEditorReady( page );

		const reopened = await openSettingsModalFromSidebar( page, editor );
		await reopened.getByRole( 'tab', { name: 'Actions' } ).click();
		const persistedCards = reopened.locator( '.pwforms-actions__card' );
		await expect( persistedCards ).toHaveCount( 3 );
		await expect( persistedCards.nth( 0 ) ).toHaveAccessibleName(
			'Email action 1 of 3'
		);
		await expect( persistedCards.nth( 1 ) ).toHaveAccessibleName(
			'Email action 2 of 3'
		);
		await expect( persistedCards.nth( 2 ) ).toHaveAccessibleName(
			'Webhook action 3 of 3'
		);
		await expect(
			persistedCards.nth( 1 ).getByRole( 'textbox', {
				name: 'Recipient email',
				exact: true,
			} )
		).toHaveValue( 'second@example.org' );
		await expect(
			persistedCards
				.nth( 2 )
				.getByRole( 'combobox', { name: 'Method', exact: true } )
		).toHaveValue( 'POST' );
		await expect(
			persistedCards.nth( 2 ).getByRole( 'textbox', {
				name: 'Headers value 1',
				exact: true,
			} )
		).toHaveValue( '%message%' );
		await expect(
			persistedCards
				.nth( 2 )
				.getByRole( 'textbox', { name: 'Raw body', exact: true } )
		).toHaveValue( '{"message":"%message%"}' );

		const saved = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ formId }`,
			params: { context: 'edit' },
		} );
		expect( saved.meta._pwforms_actions ).toHaveLength( 3 );
		expect( saved.meta._pwforms_actions[ 1 ] ).toMatchObject( {
			id: expect.any( String ),
			type: 'email',
			settings: { to: 'second@example.org' },
		} );
		expect( saved.meta._pwforms_actions[ 2 ] ).toMatchObject( {
			id: expect.any( String ),
			type: 'webhook',
			settings: {
				method: 'POST',
				url: 'https://example.org/action-hook',
				headers: [ { key: 'X-Source', value: '%message%' } ],
				bodyMode: 'raw',
				body: '{"message":"%message%"}',
			},
		} );

		// Action cards and their header controls remain inside the narrow RTL modal.
		await reopened.getByRole( 'button', { name: 'Close' } ).click();
		await page.setViewportSize( { width: 320, height: 800 } );
		await page.evaluate( () => {
			window.wp.i18n.setLocaleData(
				{ 'text direction\u0004ltr': [ 'rtl' ] },
				'default'
			);
			document.documentElement.dir = 'rtl';
			document.body.classList.add( 'rtl' );
		} );
		const narrow = await openSettingsModalFromSidebar( page, editor );
		await narrow
			.getByRole( 'button', { name: 'Actions', exact: true } )
			.click();
		const containment = await narrow.evaluate( ( element ) => {
			const detail = element.querySelector(
				'.pwforms-settings-modal__mobile-body'
			);
			const detailBox = detail.getBoundingClientRect();
			const cards = [
				...detail.querySelectorAll( '.pwforms-actions__card' ),
			];
			const toolbar = detail.querySelector( '.pwforms-actions__toolbar' );
			const addButton = toolbar.querySelector(
				'button[aria-label="Add action"]'
			);
			const toolbarBox = toolbar.getBoundingClientRect();
			const addButtonBox = addButton.getBoundingClientRect();
			return {
				direction: window.getComputedStyle( detail ).direction,
				modalContained: element.scrollWidth <= element.clientWidth,
				detailContained: detail.scrollWidth <= detail.clientWidth,
				addButtonContained:
					addButtonBox.left >= detailBox.left - 1 &&
					addButtonBox.right <= detailBox.right + 1,
				addButtonAtInlineEnd:
					Math.abs( addButtonBox.left - toolbarBox.left ) <= 1,
				cardsContained: cards.every( ( card ) => {
					const box = card.getBoundingClientRect();
					return (
						box.left >= detailBox.left - 1 &&
						box.right <= detailBox.right + 1
					);
				} ),
			};
		} );
		expect( containment ).toEqual( {
			direction: 'rtl',
			modalContained: true,
			detailContained: true,
			addButtonContained: true,
			addButtonAtInlineEnd: true,
			cardsContained: true,
		} );
		await narrow.getByRole( 'button', { name: 'Close' } ).click();
	} );

	test( 'uses category and detail navigation below the Core medium breakpoint', async ( {
		admin,
		editor,
		page,
	} ) => {
		for ( const viewport of [
			{ width: 781, height: 900 },
			{ width: 720, height: 900 },
			{ width: 320, height: 800 },
		] ) {
			await page.setViewportSize( viewport );
			await admin.createNewPost( {
				postType: 'pwforms_form',
				title: `Responsive settings ${ viewport.width }`,
			} );
			await waitForFormsEditorReady( page );

			const modal = await openSettingsModalFromSidebar( page, editor );
			await expect( modal.getByRole( 'tab' ) ).toHaveCount( 0 );
			await expect(
				modal.getByRole( 'button', { name: 'Actions', exact: true } )
			).toBeVisible();

			const box = await modalFrameBox( page );
			expect( box.x ).toBeGreaterThanOrEqual( 0 );
			expect( box.x + box.width ).toBeLessThanOrEqual( viewport.width );
			expect(
				await modal.evaluate(
					( element ) => element.scrollWidth <= element.clientWidth
				)
			).toBe( true );

			await modal
				.getByRole( 'button', { name: 'Actions', exact: true } )
				.click();
			await expect(
				modal.getByRole( 'button', { name: 'Back', exact: true } )
			).toBeVisible();
			await expect(
				modal
					.getByRole( 'button', { name: 'Back', exact: true } )
					.locator( '..' )
			).toContainText( 'Actions' );

			await modal
				.getByRole( 'button', { name: 'Back', exact: true } )
				.click();
			await expect(
				modal.getByRole( 'button', { name: 'Actions', exact: true } )
			).toBeFocused();
			await page.keyboard.press( 'Escape' );
			await expect( modal ).toBeHidden();
		}
	} );

	test( 'switches navigation exactly at the Core 782px medium breakpoint and supports the complete desktop tab key model', async ( {
		admin,
		editor,
		page,
	} ) => {
		for ( const width of [ 783, 782, 781 ] ) {
			await page.setViewportSize( { width, height: 900 } );
			await admin.createNewPost( {
				postType: 'pwforms_form',
				title: `Settings breakpoint ${ width }`,
			} );
			await waitForFormsEditorReady( page );

			const modal = await openSettingsModalFromSidebar( page, editor );
			const tabs = modal.getByRole( 'tab' );

			if ( width >= 782 ) {
				await expect( tabs ).toHaveCount( 3 );
				const general = modal.getByRole( 'tab', { name: 'General' } );
				const actions = modal.getByRole( 'tab', { name: 'Actions' } );
				const confirmation = modal.getByRole( 'tab', {
					name: 'Confirmation',
				} );

				await general.focus();
				await page.keyboard.press( 'Tab' );
				const detail = modal.locator(
					'.pwforms-settings-modal__detail'
				);
				expect(
					await detail.evaluate(
						( element ) =>
							element.contains(
								element.ownerDocument.activeElement
							) && element !== element.ownerDocument.activeElement
					)
				).toBe( true );
				await page.keyboard.press( 'Shift+Tab' );
				await expect( general ).toBeFocused();
				await general.focus();
				await page.keyboard.press( 'End' );
				await expect( confirmation ).toBeFocused();
				await expect( confirmation ).toHaveAttribute(
					'aria-selected',
					'true'
				);
				await page.keyboard.press( 'ArrowUp' );
				await expect( actions ).toBeFocused();
				await page.keyboard.press( 'Home' );
				await expect( general ).toBeFocused();
				await page.keyboard.press( 'ArrowUp' );
				await expect( confirmation ).toBeFocused();
			} else {
				await expect( tabs ).toHaveCount( 0 );
				const actionsButton = modal.getByRole( 'button', {
					name: 'Actions',
					exact: true,
				} );
				await expect( actionsButton ).toBeVisible();
				await actionsButton.focus();
				await page.keyboard.press( 'Shift+Tab' );
				expect(
					await modal.evaluate( ( element ) =>
						element.contains( element.ownerDocument.activeElement )
					)
				).toBe( true );
			}

			await page.keyboard.press( 'Escape' );
			await expect( modal ).toBeHidden();
		}
	} );
} );
