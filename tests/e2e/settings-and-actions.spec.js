/**
 * PressWOW Forms settings modal, action authoring/execution, and action
 * field-reference integrity E2E journeys.
 *
 * @package PressWOW\Forms\Tests
 */

const { test, expect, withAnonymousPage } = require( './helpers/test-fixture' );
const { openSettingsModal, waitForFormsEditorReady } = require( './helpers/editor' );
const {
	buttonsMarkup,
	fieldMarkup,
	getCaptures,
	seedForm,
	seedLandingPage,
	uuid,
} = require( './helpers/fixtures' );

const btn = ( scope, name ) => scope.getByRole( 'button', { name, exact: true } );
const tab = ( scope, name ) => scope.getByRole( 'tab', { name } );
const textbox = ( scope, name ) => scope.getByRole( 'textbox', { name, exact: true } );
const combo = ( scope, name ) => scope.getByRole( 'combobox', { name, exact: true } );

const modalFrameBox = ( page ) => page.locator( '.pwforms-settings-modal' ).boundingBox();

const redirectInput = ( modal ) =>
	modal
		.locator( '.pwforms-settings-modal__detail' )
		.locator( '.block-editor-url-input input, .pwforms-settings__redirect-url input, input[role="combobox"]' )
		.first();

async function openActionsTab( page, editor ) {
	const { modal } = await openSettingsModal( page, editor );
	await tab( modal, 'Actions' ).click();
	await expect( modal.getByRole( 'heading', { name: 'Actions', exact: true } ) ).toBeVisible();
	return modal;
}

async function addAction( page, modal, actionLabel, useKeyboard = false ) {
	const addButton = btn( modal, 'Add action' );
	if ( useKeyboard ) {
		await addButton.focus();
		await page.keyboard.press( 'Enter' );
	} else {
		await addButton.click();
	}

	const menuItem = page.getByRole( 'menuitem', { name: actionLabel } );
	await expect( menuItem ).toBeVisible();
	if ( useKeyboard ) {
		await menuItem.focus();
		await page.keyboard.press( 'Enter' );
	} else {
		await menuItem.click();
	}
}

async function getFormMeta( requestUtils, formId ) {
	const saved = await requestUtils.rest( {
		path: `/wp/v2/pwforms_form/${ formId }`,
		params: { context: 'edit' },
	} );
	return saved.meta;
}

test.describe( 'PressWOW Forms settings modal and actions', () => {
	test( 'sidebar entry opens a bounded desktop modal, supports keyboard navigation and focus management, and persists meta', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await page.setViewportSize( { width: 1440, height: 1000 } );
		await admin.createNewPost( { postType: 'pwforms_form', title: 'E2E Settings Modal Form' } );
		await waitForFormsEditorReady( page );

		// Insert an email field so Reply-To field options are populated.
		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			window.wp.data.dispatch( 'core/block-editor' ).resetBlocks( [
				createBlock( 'pwforms/textfield', { label: 'Email Address', inputType: 'email' } ),
			] );
		} );

		// Primary entry lives in the document sidebar as a prominent full-width button.
		await editor.openDocumentSettingsSidebar();
		const openBtn = btn( page, 'Form settings' );
		const panel = page.locator( '.pwforms-settings-panel' );
		await expect( panel ).toBeVisible();
		await expect( openBtn ).toBeVisible();
		await expect( openBtn ).toHaveAttribute( 'aria-haspopup', 'dialog' );
		await expect( openBtn ).not.toHaveClass( /is-secondary/ );
		const panelBox = await panel.boundingBox();
		const btnBox = await openBtn.boundingBox();
		expect( btnBox.width ).toBeGreaterThan( panelBox.width * 0.8 );

		await openBtn.click();
		const modal = page.locator( '.pwforms-settings-modal' );
		await expect( modal ).toBeVisible();
		const generalBox = await modalFrameBox( page );
		expect( generalBox.width ).toBeCloseTo( 750, 0 );
		expect( generalBox.height ).toBeCloseTo( 700, 0 );

		// Vertical master-detail tablist matching Core Preferences geometry.
		await expect( modal.locator( '[role="tablist"]' ) ).toHaveAttribute( 'aria-orientation', 'vertical' );
		await expect( modal.getByRole( 'tab' ) ).toHaveCount( 3 );
		await expect( tab( modal, 'General' ) ).toBeVisible();
		await expect( tab( modal, 'Actions' ) ).toBeVisible();
		await expect( tab( modal, 'Confirmation' ) ).toBeVisible();

		const navBox = await modal.locator( '.preferences__tabs-tablist' ).boundingBox();
		const activeTabBox = await tab( modal, 'General' ).boundingBox();
		const detailBox = await modal.locator( '.pwforms-settings-modal__detail' ).boundingBox();
		expect( navBox.width ).toBeCloseTo( 160, 0 );
		expect( activeTabBox.height ).toBeCloseTo( 40, 0 );
		expect( detailBox.x - generalBox.x ).toBeCloseTo( 184, 0 );

		// Vertical ArrowDown moves selection in visual order.
		await tab( modal, 'General' ).focus();
		await page.keyboard.press( 'ArrowDown' );
		await expect( tab( modal, 'Actions' ) ).toHaveAttribute( 'aria-selected', 'true' );

		// Overflow scrolls inside the detail pane without resizing the modal frame.
		expect( await modalFrameBox( page ) ).toEqual( generalBox );
		for ( let i = 0; i < 4; i++ ) {
			await addAction( page, modal, 'Email' );
		}
		const detail = modal.locator( '.pwforms-settings-modal__detail' );
		expect( await detail.evaluate( ( el ) => window.getComputedStyle( el ).overflowY ) ).toBe( 'auto' );
		const scrollState = await detail.evaluate( ( el ) => {
			el.scrollTop = el.scrollHeight;
			return { canScroll: el.scrollHeight > el.clientHeight, scrolledTo: el.scrollTop };
		} );
		expect( scrollState.canScroll ).toBe( true );
		expect( scrollState.scrolledTo ).toBeGreaterThan( 0 );

		// Focus stays trapped inside the modal; Escape closes and returns focus.
		await modal.getByRole( 'button', { name: 'Close' } ).focus();
		for ( let i = 0; i < 8; i++ ) {
			await page.keyboard.press( 'Tab' );
			expect(
				await modal.evaluate( ( el ) => el.contains( el.ownerDocument.activeElement ) )
			).toBe( true );
		}
		await page.keyboard.press( 'Escape' );
		await expect( modal ).toBeHidden();
		await expect( openBtn ).toBeFocused();

		// Reopen, edit seeded Email action + Confirmation redirect URL, and persist.
		await openBtn.click();
		await expect( modal ).toBeVisible();
		await tab( modal, 'Actions' ).click();
		await textbox( modal.locator( '.pwforms-actions__card' ).first(), 'Recipient email' ).fill(
			'a@example.com'
		);

		await tab( modal, 'Confirmation' ).click();
		expect( await modalFrameBox( page ) ).toEqual( generalBox );
		await expect( modal.getByRole( 'radio', { name: 'Redirect', exact: true } ) ).toHaveCount( 0 );
		await expect( modal.getByRole( 'textbox', { name: 'Success message' } ) ).toHaveCount( 0 );

		const redirectField = redirectInput( modal );
		await expect( redirectField ).toBeVisible();
		await redirectField.fill( 'https://example.org/thanks/' );
		await tab( modal, 'General' ).click();
		await tab( modal, 'Confirmation' ).click();
		await expect( redirectField ).toHaveValue( 'https://example.org/thanks/' );

		await modal.getByRole( 'button', { name: 'Close' } ).click();
		await expect( modal ).toBeHidden();
		await page.waitForFunction( () => window.wp.data.select( 'core/editor' ).isEditedPostDirty() );
		await editor.saveDraft();

		const formId = Number( new URL( page.url() ).searchParams.get( 'post' ) );

		// Reload and verify UI + REST meta persistence.
		await page.reload();
		await waitForFormsEditorReady( page );
		const { modal: reopened } = await openSettingsModal( page, editor );
		await tab( reopened, 'Actions' ).click();
		await expect(
			textbox( reopened.locator( '.pwforms-actions__card' ).first(), 'Recipient email' )
		).toHaveValue( 'a@example.com' );
		await tab( reopened, 'Confirmation' ).click();
		await expect( redirectInput( reopened ) ).toHaveValue( 'https://example.org/thanks/' );
		await reopened.getByRole( 'button', { name: 'Close' } ).click();

		const meta = await getFormMeta( requestUtils, formId );
		expect( Array.isArray( meta._pwforms_actions ) ).toBe( true );
		expect( meta._pwforms_actions[ 0 ] ).toMatchObject( {
			type: 'email',
			settings: { to: 'a@example.com' },
		} );
		expect( meta._pwforms_redirect_url ).toBe( 'https://example.org/thanks/' );
		expect( meta._pwforms_confirmation_mode ).toBeUndefined();
		expect( meta._pwforms_success_message ).toBeUndefined();
	} );

	test( 'adds fixed Email and Webhook actions, persists provider settings, and contains them at 320px RTL', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await page.setViewportSize( { width: 1440, height: 1000 } );
		await admin.createNewPost( { postType: 'pwforms_form', title: 'Fixed action authoring' } );
		await waitForFormsEditorReady( page );

		const modal = await openActionsTab( page, editor );
		const cards = modal.locator( '.pwforms-actions__card' );

		// Brand-new form starts with 1 canonical seeded Email action.
		await expect( cards ).toHaveCount( 1 );
		const adminEmail = await page.evaluate( () => window.pwformsEditorConfig.siteAdminEmail );
		await expect( textbox( cards.first(), 'Recipient email' ) ).toHaveValue( adminEmail );
		await expect( textbox( cards.first(), 'Subject' ) ).toHaveValue( 'New submission' );

		await expect( btn( modal, 'Add action' ) ).toHaveCount( 1 );
		expect(
			await modal.locator( '.pwforms-actions' ).evaluate( ( actions ) => {
				const toolbar = actions.querySelector( '.pwforms-actions__toolbar' );
				const list = actions.querySelector( '.pwforms-actions__list' );
				return Boolean(
					toolbar && list && toolbar.compareDocumentPosition( list ) & Node.DOCUMENT_POSITION_FOLLOWING
				);
			} )
		).toBe( true );

		await addAction( page, modal, 'Email' );
		await expect( cards ).toHaveCount( 2 );
		await expect( cards.nth( 1 ) ).toHaveAccessibleName( 'Email action 2 of 2' );

		await addAction( page, modal, 'Webhook', true );
		await expect( cards ).toHaveCount( 3 );
		const webhook = cards.nth( 2 );
		await expect( webhook ).toHaveAccessibleName( 'Webhook action 3 of 3' );
		await expect( webhook ).toBeFocused();

		// Fixed-type cards never expose a type-switching control.
		await expect( cards.getByRole( 'radiogroup' ) ).toHaveCount( 0 );
		await expect( cards.getByRole( 'radio', { name: 'Email', exact: true } ) ).toHaveCount( 0 );
		await expect( cards.getByRole( 'radio', { name: 'Webhook', exact: true } ) ).toHaveCount( 0 );

		await textbox( cards.nth( 1 ), 'Recipient email' ).fill( 'second@example.org' );
		await combo( webhook, 'Method' ).selectOption( 'POST' );
		await textbox( webhook, 'URL' ).fill( 'https://example.org/action-hook' );
		await btn( webhook, 'Add Headers row' ).click();
		await textbox( webhook, 'Headers key 1' ).fill( 'X-Source' );
		await textbox( webhook, 'Headers value 1' ).fill( '%message%' );
		await combo( webhook, 'Body' ).selectOption( 'raw' );
		await textbox( webhook, 'Raw body' ).fill( '{"message":"%message%"}' );

		await modal.getByRole( 'button', { name: 'Close' } ).click();
		await editor.saveDraft();
		const formId = Number( new URL( page.url() ).searchParams.get( 'post' ) );

		await page.reload();
		await waitForFormsEditorReady( page );
		const reopened = await openActionsTab( page, editor );
		const persistedCards = reopened.locator( '.pwforms-actions__card' );
		await expect( persistedCards ).toHaveCount( 3 );
		await expect( persistedCards.nth( 0 ) ).toHaveAccessibleName( 'Email action 1 of 3' );
		await expect( persistedCards.nth( 1 ) ).toHaveAccessibleName( 'Email action 2 of 3' );
		await expect( persistedCards.nth( 2 ) ).toHaveAccessibleName( 'Webhook action 3 of 3' );
		await expect( textbox( persistedCards.nth( 1 ), 'Recipient email' ) ).toHaveValue( 'second@example.org' );
		await expect( combo( persistedCards.nth( 2 ), 'Method' ) ).toHaveValue( 'POST' );
		await expect( textbox( persistedCards.nth( 2 ), 'Headers value 1' ) ).toHaveValue( '%message%' );
		await expect( textbox( persistedCards.nth( 2 ), 'Raw body' ) ).toHaveValue( '{"message":"%message%"}' );

		const meta = await getFormMeta( requestUtils, formId );
		expect( meta._pwforms_actions ).toHaveLength( 3 );
		expect( meta._pwforms_actions[ 1 ] ).toMatchObject( {
			id: expect.any( String ),
			type: 'email',
			settings: { to: 'second@example.org' },
		} );
		expect( meta._pwforms_actions[ 2 ] ).toMatchObject( {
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

		// Action cards and toolbar remain contained at 320px RTL.
		await reopened.getByRole( 'button', { name: 'Close' } ).click();
		await page.setViewportSize( { width: 320, height: 800 } );
		await page.evaluate( () => {
			window.wp.i18n.setLocaleData( { 'text direction\u0004ltr': [ 'rtl' ] }, 'default' );
			document.documentElement.dir = 'rtl';
			document.body.classList.add( 'rtl' );
		} );
		const { modal: narrow } = await openSettingsModal( page, editor );
		await btn( narrow, 'Actions' ).click();
		const containment = await narrow.evaluate( ( element ) => {
			const detail = element.querySelector( '.pwforms-settings-modal__mobile-body' );
			const detailBox = detail.getBoundingClientRect();
			const cardNodes = [ ...detail.querySelectorAll( '.pwforms-actions__card' ) ];
			const toolbar = detail.querySelector( '.pwforms-actions__toolbar' );
			const addButton = toolbar.querySelector( 'button[aria-label="Add action"]' );
			const toolbarBox = toolbar.getBoundingClientRect();
			const addButtonBox = addButton.getBoundingClientRect();
			return {
				direction: window.getComputedStyle( detail ).direction,
				modalContained: element.scrollWidth <= element.clientWidth,
				detailContained: detail.scrollWidth <= detail.clientWidth,
				addButtonContained:
					addButtonBox.left >= detailBox.left - 1 && addButtonBox.right <= detailBox.right + 1,
				addButtonAtInlineEnd: Math.abs( addButtonBox.left - toolbarBox.left ) <= 1,
				cardsContained: cardNodes.every( ( card ) => {
					const box = card.getBoundingClientRect();
					return box.left >= detailBox.left - 1 && box.right <= detailBox.right + 1;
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

	test( 'switches responsive navigation at the 782px breakpoint and supports full desktop and mobile keyboard navigation', async ( {
		admin,
		editor,
		page,
	} ) => {
		// Narrow viewports use category list + Back detail navigation with no horizontal overflow.
		for ( const viewport of [
			{ width: 720, height: 900 },
			{ width: 320, height: 800 },
		] ) {
			await page.setViewportSize( viewport );
			await admin.createNewPost( { postType: 'pwforms_form', title: `Responsive ${ viewport.width }` } );
			await waitForFormsEditorReady( page );

			const { modal } = await openSettingsModal( page, editor );
			await expect( modal.getByRole( 'tab' ) ).toHaveCount( 0 );
			const actionsButton = btn( modal, 'Actions' );
			await expect( actionsButton ).toBeVisible();

			const box = await modalFrameBox( page );
			expect( box.x ).toBeGreaterThanOrEqual( 0 );
			expect( box.x + box.width ).toBeLessThanOrEqual( viewport.width );
			expect( await modal.evaluate( ( el ) => el.scrollWidth <= el.clientWidth ) ).toBe( true );

			await actionsButton.click();
			const backButton = btn( modal, 'Back' );
			await expect( backButton ).toBeVisible();
			await expect( backButton.locator( '..' ) ).toContainText( 'Actions' );
			await backButton.click();
			await expect( actionsButton ).toBeFocused();
			await page.keyboard.press( 'Escape' );
			await expect( modal ).toBeHidden();
		}

		// Exact 782px Core medium breakpoint boundary and complete desktop tab keyboard model.
		for ( const width of [ 783, 782, 781 ] ) {
			await page.setViewportSize( { width, height: 900 } );
			await admin.createNewPost( { postType: 'pwforms_form', title: `Breakpoint ${ width }` } );
			await waitForFormsEditorReady( page );

			const { modal } = await openSettingsModal( page, editor );
			if ( width >= 782 ) {
				await expect( modal.getByRole( 'tab' ) ).toHaveCount( 3 );
				const general = tab( modal, 'General' );
				const actions = tab( modal, 'Actions' );
				const confirmation = tab( modal, 'Confirmation' );

				await general.focus();
				await page.keyboard.press( 'Tab' );
				const detail = modal.locator( '.pwforms-settings-modal__detail' );
				expect(
					await detail.evaluate(
						( el ) =>
							el.contains( el.ownerDocument.activeElement ) &&
							el !== el.ownerDocument.activeElement
					)
				).toBe( true );
				await page.keyboard.press( 'Shift+Tab' );
				await expect( general ).toBeFocused();
				await page.keyboard.press( 'End' );
				await expect( confirmation ).toBeFocused();
				await expect( confirmation ).toHaveAttribute( 'aria-selected', 'true' );
				await page.keyboard.press( 'ArrowUp' );
				await expect( actions ).toBeFocused();
				await page.keyboard.press( 'Home' );
				await expect( general ).toBeFocused();
				await page.keyboard.press( 'ArrowUp' );
				await expect( confirmation ).toBeFocused();
			} else {
				await expect( modal.getByRole( 'tab' ) ).toHaveCount( 0 );
				const actionsButton = btn( modal, 'Actions' );
				await expect( actionsButton ).toBeVisible();
				await actionsButton.focus();
				await page.keyboard.press( 'Shift+Tab' );
				expect(
					await modal.evaluate( ( el ) => el.contains( el.ownerDocument.activeElement ) )
				).toBe( true );
			}

			await page.keyboard.press( 'Escape' );
			await expect( modal ).toBeHidden();
		}
	} );

	test( 'keeps placeholder insertion inside text inputs and textareas with keyboard replacement and RTL alignment', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( { postType: 'pwforms_form', title: 'Placeholder insertion controls' } );
		await waitForFormsEditorReady( page );
		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			window.wp.data.dispatch( 'core/block-editor' ).resetBlocks( [
				createBlock( 'pwforms/textfield', { label: 'Name', inputType: 'text' } ),
			] );
		} );

		const modal = await openActionsTab( page, editor );
		const emailCard = modal.locator( '.pwforms-actions__card' ).first();
		for ( const target of [ 'Requirement', 'Recipient email', 'Subject', 'From name', 'Additional content' ] ) {
			await expect( btn( emailCard, `Insert field into ${ target }` ) ).toHaveCount( 1 );
		}
		await expect( btn( emailCard, 'Insert field' ) ).toHaveCount( 0 );

		const recipient = textbox( emailCard, 'Recipient email' );
		const recipientControl = recipient.locator(
			'xpath=ancestor::*[contains(@class,"pwforms-actions__placeholder-control")]'
		);
		const recipientInsert = btn( recipientControl, 'Insert field into Recipient email' );
		await expect( recipientInsert ).toBeEnabled();

		const inputBox = await recipient.boundingBox();
		const inputBtnBox = await recipientInsert.boundingBox();
		expect( inputBtnBox.x ).toBeGreaterThanOrEqual( inputBox.x );
		expect( inputBtnBox.x + inputBtnBox.width ).toBeLessThanOrEqual( inputBox.x + inputBox.width + 1 );
		expect( inputBtnBox.y ).toBeGreaterThanOrEqual( inputBox.y );
		expect( inputBtnBox.y + inputBtnBox.height ).toBeLessThanOrEqual( inputBox.y + inputBox.height + 1 );
		expect( inputBox.x + inputBox.width - ( inputBtnBox.x + inputBtnBox.width ) ).toBeLessThanOrEqual( 6 );

		const helpBox = await recipientControl.locator( '.components-base-control__help' ).boundingBox();
		expect( helpBox.y ).toBeGreaterThanOrEqual( inputBox.y + inputBox.height );

		// Keyboard selection replacement inserts %name% and returns focus.
		await recipient.fill( 'Hello world' );
		await recipient.evaluate( ( el ) => {
			el.focus();
			el.setSelectionRange( 6, 11 );
			el.dispatchEvent( new Event( 'select', { bubbles: true } ) );
		} );
		await recipientInsert.focus();
		await page.keyboard.press( 'Enter' );
		const nameItem = page.getByRole( 'menuitem', { name: 'Name — name', exact: true } );
		await expect( nameItem ).toBeVisible();
		await nameItem.focus();
		await page.keyboard.press( 'Enter' );
		await expect( recipient ).toHaveValue( 'Hello %name%' );
		await expect( recipient ).toBeFocused();

		// Textarea placeholder control sits inside the textarea bounds.
		await addAction( page, modal, 'Webhook' );
		const webhookCard = modal.locator( '.pwforms-actions__card' ).nth( 1 );
		await combo( webhookCard, 'Body' ).selectOption( 'raw' );
		const textarea = textbox( webhookCard, 'Raw body' );
		const textareaInsert = btn(
			textarea.locator( 'xpath=ancestor::*[contains(@class,"pwforms-actions__placeholder-control")]' ),
			'Insert field into Raw body'
		);
		const textareaBox = await textarea.boundingBox();
		const textareaBtnBox = await textareaInsert.boundingBox();
		expect( textareaBtnBox.x ).toBeGreaterThanOrEqual( textareaBox.x );
		expect( textareaBtnBox.x + textareaBtnBox.width ).toBeLessThanOrEqual( textareaBox.x + textareaBox.width + 1 );
		expect( textareaBtnBox.y ).toBeGreaterThanOrEqual( textareaBox.y );
		expect( textareaBtnBox.y + textareaBtnBox.height ).toBeLessThanOrEqual( textareaBox.y + textareaBox.height + 1 );

		// RTL flips the embedded insert button to the inline-end (left) edge.
		const originalDirection = await page.evaluate( () => document.documentElement.dir );
		await page.evaluate( () => {
			document.documentElement.dir = 'rtl';
		} );
		const rtlInputBox = await recipient.boundingBox();
		const rtlBtnBox = await recipientInsert.boundingBox();
		expect( rtlBtnBox.x - rtlInputBox.x ).toBeLessThanOrEqual( 6 );
		expect( rtlBtnBox.x ).toBeGreaterThanOrEqual( rtlInputBox.x );
		await page.evaluate( ( dir ) => {
			document.documentElement.dir = dir;
		}, originalDirection );
	} );

	test( 'authors email and webhook actions in the modal, persists them, and executes them on frontend submit', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await admin.createNewPost( { postType: 'pwforms_form', title: 'Actions Execution Form' } );
		await waitForFormsEditorReady( page );

		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			window.wp.data.dispatch( 'core/block-editor' ).resetBlocks( [
				createBlock( 'pwforms/textfield', { label: 'Name', inputType: 'text' } ),
				createBlock( 'pwforms/textfield', { label: 'Email', inputType: 'email' } ),
				createBlock( 'pwforms/buttons', {}, [
					createBlock( 'pwforms/button', { text: 'Send', action: 'submit' } ),
				] ),
			] );
		} );

		const modal = await openActionsTab( page, editor );
		const cards = modal.locator( '.pwforms-actions__card' );
		await expect( cards ).toHaveCount( 1 );

		const adminEmail = await page.evaluate( () => window.pwformsEditorConfig.siteAdminEmail );
		await expect( textbox( cards.nth( 0 ), 'Recipient email' ) ).toHaveValue( adminEmail );
		const firstRequirement = '=%name% == "Ada Lovelace"';
		await textbox( cards.nth( 0 ), 'Requirement' ).fill( firstRequirement );

		await addAction( page, modal, 'Webhook' );
		await expect( cards ).toHaveCount( 2 );
		const webhookUrl = 'https://example.com/hook?name=%name%&email=%email%';
		await textbox( cards.nth( 1 ), 'URL' ).fill( webhookUrl );

		await addAction( page, modal, 'Email' );
		await expect( cards ).toHaveCount( 3 );
		await textbox( cards.nth( 2 ), 'Recipient email' ).fill( '%email%' );
		await textbox( cards.nth( 2 ), 'Subject' ).fill( 'Thanks %name%' );

		await modal.getByRole( 'button', { name: 'Close' } ).click();
		await page.waitForFunction( () => window.wp.data.select( 'core/editor' ).isEditedPostDirty() );
		await editor.saveDraft();
		const formId = Number( new URL( page.url() ).searchParams.get( 'post' ) );

		await page.reload();
		await waitForFormsEditorReady( page );
		const reopened = await openActionsTab( page, editor );
		await expect( reopened.locator( '.pwforms-actions__card' ) ).toHaveCount( 3 );
		await reopened.getByRole( 'button', { name: 'Close' } ).click();

		const meta = await getFormMeta( requestUtils, formId );
		expect( meta._pwforms_actions ).toHaveLength( 3 );
		expect( meta._pwforms_actions[ 0 ] ).toMatchObject( {
			type: 'email',
			requirement: firstRequirement,
			settings: { to: adminEmail },
		} );
		expect( meta._pwforms_actions[ 1 ] ).toMatchObject( {
			type: 'webhook',
			settings: { url: webhookUrl },
		} );
		expect( meta._pwforms_actions[ 2 ] ).toMatchObject( {
			type: 'email',
			settings: { to: '%email%' },
		} );

		// Publish form, embed on a landing page, and submit end to end.
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ formId }`,
			data: { status: 'publish' },
		} );
		const landing = await seedLandingPage( requestUtils, { title: 'Actions Execution Landing', formId } );

		await page.goto( landing.link );
		await page.locator( 'input[name="name"]' ).fill( 'Ada Lovelace' );
		await page.locator( 'input[name="email"]' ).fill( 'ada@example.org' );

		const [ submitResponse ] = await Promise.all( [
			page.waitForResponse(
				( res ) => res.url().includes( '/pwforms/v1/submissions' ) && res.request().method() === 'POST'
			),
			page.getByRole( 'button', { name: 'Send' } ).click(),
		] );
		expect( submitResponse.ok() ).toBe( true );
		expect( await submitResponse.json() ).toMatchObject( {
			success: true,
			confirmation: { redirect_url: expect.any( String ) },
		} );

		const captures = await getCaptures( requestUtils );
		const recipients = captures.mail.flatMap( ( entry ) =>
			Array.isArray( entry.to ) ? entry.to : [ entry.to ]
		);
		expect( recipients ).toContain( adminEmail );
		expect( recipients ).toContain( 'ada@example.org' );
		expect( captures.mail.length ).toBeGreaterThanOrEqual( 2 );

		expect( captures.webhooks ).toHaveLength( 1 );
		const firedUrl = captures.webhooks[ 0 ].url;
		expect( firedUrl ).toContain( 'https://example.com/hook' );
		expect( firedUrl ).toContain( 'name=Ada%20Lovelace' );
		expect( firedUrl ).toContain( 'email=ada%40example.org' );
		expect( firedUrl ).not.toContain( '%name%' );
		expect( firedUrl ).not.toContain( '%email%' );
	} );

	test( 'blocks a stale sensitive action mapping in the editor and fails closed on the public form', async ( {
		admin,
		browser,
		page,
		requestUtils,
	} ) => {
		const form = await seedForm( requestUtils, {
			title: 'Stale action reference',
			content:
				fieldMarkup( 'textfield', { fieldKey: 'email', label: 'Email', inputType: 'email' } ) +
				fieldMarkup( 'textfield', { fieldKey: 'password', label: 'Password', inputType: 'password' } ) +
				buttonsMarkup( [ { text: 'Register', action: 'submit' } ] ),
			meta: {
				_pwforms_actions: [
					{
						id: uuid( 9101 ),
						type: 'register_user',
						requirement: '',
						settings: {
							emailField: 'email',
							usernameField: '',
							passwordField: 'password',
							firstNameField: '',
							lastNameField: '',
							displayNameField: '',
							websiteField: '',
							role: 'subscriber',
							notifyUser: false,
							notifyAdmin: false,
							userIdOutput: 'User ID',
						},
					},
				],
			},
		} );

		await admin.editPost( form.id );
		await waitForFormsEditorReady( page );
		await page.evaluate( () => {
			const password = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.find( ( block ) => block.attributes?.fieldKey === 'password' );
			window.wp.data.dispatch( 'core/block-editor' ).removeBlock( password.clientId );
		} );

		const actionReferenceNotice = page
			.locator( '.editor-notices, .components-notice' )
			.filter( { hasText: /invalid action reference/i } )
			.first();
		await expect( actionReferenceNotice ).toBeVisible();
		await expect
			.poll( () => page.evaluate( () => window.wp.data.select( 'core/editor' ).isPostSavingLocked() ) )
			.toBe( true );
		await expect( page.getByRole( 'button', { name: /Save/ } ).first() ).toBeDisabled();

		await page.evaluate( () => window.wp.data.dispatch( 'core/editor' ).undo() );
		await expect
			.poll( () => page.evaluate( () => window.wp.data.select( 'core/editor' ).isPostSavingLocked() ) )
			.toBe( false );

		const staleActions = structuredClone( ( await getFormMeta( requestUtils, form.id ) )._pwforms_actions );
		staleActions[ 0 ].settings.passwordField = 'deleted';
		await requestUtils.rest( {
			method: 'POST',
			path: `/pwforms-test/v1/raw-actions/${ form.id }`,
			data: { actions: staleActions },
		} );
		await page.reload();
		await waitForFormsEditorReady( page );
		await expect( actionReferenceNotice ).toBeVisible();

		const landing = await seedLandingPage( requestUtils, {
			title: 'Stale action public landing',
			formId: form.id,
		} );

		await withAnonymousPage(
			browser,
			async ( visitor ) => {
				await visitor.goto( landing.link );
				await visitor.getByLabel( 'Email' ).fill( 'person@example.org' );
				await visitor.getByLabel( 'Password' ).fill( 'Exact password 2026' );
				const [ response ] = await Promise.all( [
					visitor.waitForResponse(
						( res ) => res.request().method() === 'POST' && res.url().includes( '/pwforms/v1/submissions' )
					),
					visitor.getByRole( 'button', { name: 'Register' } ).click(),
				] );
				expect( response.status() ).toBe( 400 );
			},
			{ allowResponse: ( entry ) => entry.url().includes( '/pwforms/v1/submissions' ) }
		);
	} );
} );
