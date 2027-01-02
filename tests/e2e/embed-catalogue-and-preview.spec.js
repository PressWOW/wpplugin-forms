/**
 * Embed block catalogue, first-page preview, immutable placement identity, and
 * source-resource boundary E2E journeys.
 *
 * @package PressWOW\Forms\Tests
 */

const { test, expect } = require( './helpers/test-fixture' );
const { saveForm } = require( './helpers/editor' );
const {
	buttonsMarkup,
	embedMarkup,
	fieldMarkup,
	formColumnsMarkup,
	getCaptures,
	pageMarkup,
	seedForm,
	seedLandingPage,
	uuid,
	validationRule,
} = require( './helpers/fixtures' );

const EMBED_A = '10000000-0000-4000-8000-000000000001';
const EMBED_B = '10000000-0000-4000-8000-000000000002';
const ACTION_A = '20000000-0000-4000-8000-000000000001';
const ACTION_B = '20000000-0000-4000-8000-000000000002';
const TO_A = 'immutable-embed-a@example.org';
const TO_B = 'immutable-embed-b@example.org';
const SUBJECT_A = 'Immutable embed A';
const SUBJECT_B = 'Immutable embed B';

const SIMPLE_FORM_CONTENT =
	fieldMarkup( 'textfield', { label: 'Full name' } ) +
	buttonsMarkup( [ { text: 'Send', action: 'submit' } ] );

const DIRECT_FORM_CONTENT =
	fieldMarkup( 'textfield', {
		label: 'Name',
		fieldKey: 'name',
		validationRules: [ { id: '30000000-0000-4000-8000-000000000001', type: 'required', parameters: {}, messageMode: 'default', message: '' } ],
	} ) +
	fieldMarkup( 'textfield', {
		label: 'Email',
		fieldKey: 'email',
		inputType: 'email',
		validationRules: [ { id: '30000000-0000-4000-8000-000000000002', type: 'required', parameters: {}, messageMode: 'default', message: '' } ],
	} ) +
	buttonsMarkup( [ { text: 'Send', action: 'submit' } ] );

const TWO_PAGE_CONTENT =
	pageMarkup(
		[
			'<!-- wp:core/heading {"level":2} --><h2>Your details</h2><!-- /wp:core/heading -->',
			fieldMarkup( 'textfield', { fieldKey: 'first-name', label: 'First name' } ),
			buttonsMarkup( [
				{ text: 'Reset', action: 'reset' },
				{ text: 'Next', action: 'next' },
			] ),
		],
		{ pageIndex: 0 }
	) +
	pageMarkup(
		[
			'<!-- wp:core/heading {"level":2} --><h2>Your message</h2><!-- /wp:core/heading -->',
			fieldMarkup( 'textarea', { fieldKey: 'secret-message', label: 'Secret message' } ),
			buttonsMarkup( [
				{ text: 'Back', action: 'previous' },
				{ text: 'Send', action: 'submit' },
			] ),
		],
		{ pageIndex: 1 }
	);

const emailAction = ( id, to, subject, replyToField = '' ) => ( {
	id,
	type: 'email',
	requirement: '',
	settings: { to, subject, fromName: '', replyToField },
} );

async function waitForFormEmbedReady( page ) {
	await page.waitForFunction(
		() => window.wp?.blocks?.getBlockType( 'pwforms/form' ) && window.wp?.data?.select( 'core/block-editor' )
	);
}

async function insertEmbedHost( { admin, editor, page }, title, attributes = {}, { openSidebar = false } = {} ) {
	await admin.createNewPost( { postType: 'page', title } );
	await waitForFormEmbedReady( page );
	await editor.insertBlock( { name: 'pwforms/form', attributes } );
	if ( openSidebar ) {
		await editor.openDocumentSettingsSidebar();
	}
}

async function closeSettingsSidebar( page ) {
	await page.evaluate( () => {
		if ( window.wp?.data?.select( 'core/edit-post' )?.isEditorSidebarOpened?.() ) {
			window.wp.data.dispatch( 'core/edit-post' ).closeGeneralSidebar();
		}
	} );
	await page.waitForFunction( () => ! window.wp?.data?.select( 'core/edit-post' )?.isEditorSidebarOpened?.() );
}

const embedBlocks = ( page ) =>
	page.evaluate( () =>
		window.wp.data
			.select( 'core/block-editor' )
			.getBlocks()
			.filter( ( b ) => b.name === 'pwforms/form' )
			.map( ( b ) => ( { clientId: b.clientId, attributes: b.attributes } ) )
	);

const embedAttributes = async ( page ) => ( await embedBlocks( page ) )[ 0 ]?.attributes || null;

const selectFormAttr = ( page, clientId, formId ) =>
	page.evaluate(
		( args ) => {
			window.wp.data.dispatch( 'core/block-editor' ).updateBlockAttributes( args.clientId, { formId: args.formId } );
			return window.wp.data.select( 'core/block-editor' ).getBlockAttributes( args.clientId ).formId;
		},
		{ clientId, formId }
	);

const selectedFormPicker = ( page ) => page.getByRole( 'combobox', { name: 'Selected form' } );

async function openOverridesModal( page ) {
	await page.getByRole( 'button', { name: 'Override form settings', exact: true } ).click();
	const modal = page.locator( '.pwforms-embed-overrides-modal' );
	await expect( modal ).toBeVisible();
	return modal;
}

test.describe( 'Embed catalogue, preview, identity, and resource boundaries', () => {
	test( 'empty embed uses a full-width native SelectControl with stable geometry and persists formId', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const seededA = await seedForm( requestUtils, { title: 'Embed Target Form A', content: SIMPLE_FORM_CONTENT } );
		await seedForm( requestUtils, { title: 'Embed Target Form B', content: SIMPLE_FORM_CONTENT } );
		await insertEmbedHost( { admin, editor, page }, 'Embed Host Empty' );

		const placeholder = editor.canvas.locator( '.pwforms-embed-placeholder' ).first();
		await expect( placeholder ).toBeVisible();
		const nativeSelect = placeholder.locator( 'select' );
		await expect( nativeSelect ).toBeVisible();
		await expect( placeholder.locator( '.components-combobox-control' ) ).toHaveCount( 0 );

		const geometry = await placeholder.evaluate( ( node ) => {
			const view = node.ownerDocument.defaultView;
			const ps = view.getComputedStyle( node );
			const outer = node.closest( '.pwforms-editor-placeholder' );
			const os = view.getComputedStyle( outer );
			return {
				borderWidth: ps.borderTopWidth,
				boxShadow: ps.boxShadow,
				maxWidth: ps.maxWidth,
				paddingInlineStart: ps.paddingInlineStart,
				placeholderWidth: node.getBoundingClientRect().width,
				outerContentWidth: outer.clientWidth - parseFloat( os.paddingInlineStart ) - parseFloat( os.paddingInlineEnd ),
				selectWidth: node.querySelector( 'select' ).getBoundingClientRect().width,
			};
		} );
		expect( geometry.borderWidth ).toBe( '0px' );
		expect( geometry.boxShadow ).toBe( 'none' );
		expect( geometry.maxWidth ).toBe( 'none' );
		expect( geometry.paddingInlineStart ).toBe( '0px' );
		expect( Math.abs( geometry.placeholderWidth - geometry.outerContentWidth ) ).toBeLessThanOrEqual( 1 );
		expect( Math.abs( geometry.selectWidth - geometry.placeholderWidth ) ).toBeLessThanOrEqual( 1 );

		const beforeBox = await placeholder.boundingBox();
		await nativeSelect.focus();
		await nativeSelect.evaluate( ( node ) => node.click() );
		const afterBox = await placeholder.boundingBox();
		expect( Math.abs( afterBox.height - beforeBox.height ) ).toBeLessThanOrEqual( 1 );
		expect( Math.abs( afterBox.width - beforeBox.width ) ).toBeLessThanOrEqual( 1 );

		const [ { clientId } ] = await embedBlocks( page );
		expect( await selectFormAttr( page, clientId, seededA.id ) ).toBe( seededA.id );
	} );

	test( 'selected form renders a readonly, non-interactive SSR preview with frontend grid layout', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const seeded = await seedForm( requestUtils, { title: 'Preview Source Form', content: SIMPLE_FORM_CONTENT } );
		await insertEmbedHost( { admin, editor, page }, 'Embed Host Preview', { formId: seeded.id } );

		const preview = editor.canvas.locator( '.pwforms-embed-preview' );
		await expect( preview ).toBeVisible();
		await expect( preview.locator( '.pwforms-form' ) ).toContainText( 'Full name' );
		const control = preview.locator( '.pwforms-field__control' ).first();
		await expect( control ).toBeVisible();

		const canvasLayout = await preview.locator( '.pwforms-form' ).first().evaluate( ( form ) => {
			const view = form.ownerDocument.defaultView;
			return {
				formDisplay: view.getComputedStyle( form ).display,
				fieldDisplays: Array.from( form.querySelectorAll( '.pwforms-field' ) ).map( ( f ) => view.getComputedStyle( f ).display ),
			};
		} );
		expect( canvasLayout.formDisplay ).toBe( 'grid' );
		expect( canvasLayout.fieldDisplays.length ).toBeGreaterThan( 0 );
		for ( const display of canvasLayout.fieldDisplays ) {
			expect( display ).toBe( 'grid' );
		}

		expect(
			await preview.evaluate( ( node ) => node.ownerDocument.defaultView.getComputedStyle( node ).pointerEvents )
		).toBe( 'none' );
		expect(
			await control.evaluate(
				( node ) => node.disabled === true || node.hasAttribute( 'disabled' ) || node.closest( '[inert], .components-disabled' ) !== null
			)
		).toBe( true );
	} );

	test( 'toolbar Edit form navigates to form editor without duplicate sidebar edit actions', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const seeded = await seedForm( requestUtils, { title: 'Edit Target Form', content: SIMPLE_FORM_CONTENT } );
		await insertEmbedHost( { admin, editor, page }, 'Embed Host Edit', { formId: seeded.id }, { openSidebar: true } );
		const [ { clientId } ] = await embedBlocks( page );
		await page.evaluate( ( id ) => window.wp.data.dispatch( 'core/block-editor' ).selectBlock( id ), clientId );

		const toolbarButton = page.locator( 'button[aria-label="Edit form"]' ).first();
		await expect( toolbarButton ).toBeVisible();
		await expect( page.locator( 'a', { hasText: 'Edit in new tab' } ) ).toHaveCount( 0 );
		await expect( page.locator( 'button', { hasText: 'Edit this form' } ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'button', { name: 'Override form settings', exact: true } ) ).toBeVisible();

		await Promise.all( [ page.waitForURL( /post\.php\?post=\d+/, { timeout: 15000 } ), toolbarButton.click() ] );
		expect( page.url() ).toContain( `post=${ seeded.id }` );
		expect( page.url() ).toContain( 'action=edit' );
	} );

	test( 'handles empty catalogue and deleted form preview gracefully without crashing', async ( {
		admin,
		editor,
		page,
		requestUtils,
		allowFailedResponses,
	} ) => {
		await insertEmbedHost( { admin, editor, page }, 'Embed Host Empty Edge' );

		const placeholder = editor.canvas.locator( '.pwforms-embed-placeholder' ).first();
		await expect( placeholder ).toBeVisible();
		await expect( placeholder.locator( '.pwforms-embed-placeholder__empty' ) ).toBeVisible();
		await expect( placeholder.locator( 'select' ) ).toHaveCount( 0 );

		const seeded = await seedForm( requestUtils, { title: 'Soon Deleted Form', content: SIMPLE_FORM_CONTENT } );
		const [ { clientId: firstId } ] = await embedBlocks( page );
		await selectFormAttr( page, firstId, seeded.id );
		await expect( editor.canvas.locator( '.pwforms-embed-preview' ) ).toBeVisible();

		allowFailedResponses(
			( entry ) =>
				typeof entry.status === 'function' &&
				entry.status() === 404 &&
				decodeURIComponent( entry.url() ).includes( `/pwforms/v1/forms/${ seeded.id }` )
		);
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/pwforms_form/${ seeded.id }`, params: { force: true } } );

		await editor.insertBlock( { name: 'pwforms/form' } );
		const embeds = await embedBlocks( page );
		await selectFormAttr( page, embeds.at( -1 ).clientId, seeded.id );

		const deletedPreview = editor.canvas.locator( '.pwforms-embed-preview' ).last();
		await expect( deletedPreview ).toBeVisible();
		await expect( deletedPreview.locator( 'input[name]' ) ).toHaveCount( 0 );
		await expect( deletedPreview ).not.toBeEmpty();
	} );

	test( 'multi-page embed preview renders only page 1 with badge, zero chrome, and non-overlapping buttons', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await page.setViewportSize( { width: 1440, height: 1000 } );
		const form = await seedForm( requestUtils, { title: 'Embed Preview Multi Page', content: TWO_PAGE_CONTENT } );
		await insertEmbedHost( { admin, editor, page }, 'Embed Preview Host', { formId: form.id } );
		await closeSettingsSidebar( page );

		const selectedWrapper = editor.canvas.locator( '.pwforms-embed-selected' );
		await expect( selectedWrapper ).toBeVisible();
		const form0 = editor.canvas.locator( '.pwforms-embed-preview .pwforms-form' ).first();
		await expect( form0 ).toBeVisible();
		await expect( form0.locator( '.pwforms-page' ) ).toHaveCount( 1 );
		await expect( form0.locator( '.pwforms-page[data-page-index="0"]' ) ).toHaveCount( 1 );
		await expect( form0.locator( 'input[name="first-name"]' ) ).toHaveCount( 1 );
		await expect( form0.locator( 'textarea[name="secret-message"]' ) ).toHaveCount( 0 );

		const badge = form0.locator( '.pwforms-form__page-badge' );
		await expect( badge ).toBeVisible();
		await expect( badge ).toContainText( '1' );
		await expect( badge ).toContainText( '2' );

		const boxStyles = await selectedWrapper.evaluate( ( wrapper ) => {
			const view = wrapper.ownerDocument.defaultView;
			const sides = ( s, p ) => [ s[ `${ p }Top` ], s[ `${ p }Right` ], s[ `${ p }Bottom` ], s[ `${ p }Left` ] ];
			const borders = ( s ) => [ s.borderTopWidth, s.borderRightWidth, s.borderBottomWidth, s.borderLeftWidth ];
			const w = view.getComputedStyle( wrapper );
			const f = view.getComputedStyle( wrapper.querySelector( '.pwforms-form' ) );
			const p = view.getComputedStyle( wrapper.querySelector( '.pwforms-page' ) );
			return {
				wrapperBorders: borders( w ),
				wrapperPadding: sides( w, 'padding' ),
				formMargin: sides( f, 'margin' ),
				pageBorders: borders( p ),
				pageMargin: sides( p, 'margin' ),
				pagePadding: sides( p, 'padding' ),
			};
		} );
		const zeroSides = [ '0px', '0px', '0px', '0px' ];
		for ( const values of Object.values( boxStyles ) ) {
			expect( values ).toEqual( zeroSides );
		}

		const selectedBox = await selectedWrapper.boundingBox();
		const previewFieldBox = await form0.locator( '.pwforms-field' ).first().boundingBox();
		expect( Math.abs( selectedBox.width - previewFieldBox.width ) ).toBeLessThanOrEqual( 1 );

		const buttons = await form0.locator( '.wp-block-buttons' ).first().locator( '.wp-block-button' ).all();
		expect( buttons ).toHaveLength( 2 );
		const firstBox = await buttons[ 0 ].boundingBox();
		const secondBox = await buttons[ 1 ].boundingBox();
		expect( secondBox.x - ( firstBox.x + firstBox.width ) ).toBeGreaterThanOrEqual( 8 );
	} );

	test( 'embed preview renders Form Columns gap, custom block spacing, column widths, mobile stacking, label override, and button spacing', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await page.setViewportSize( { width: 1440, height: 1000 } );
		const form = await seedForm( requestUtils, {
			title: 'Embed Preview Form Columns',
			meta: { _pwforms_label_position: 'left' },
			content: pageMarkup(
				[
					formColumnsMarkup(
						[
							{ blocks: [ fieldMarkup( 'textfield', { fieldKey: 'first_name', label: 'First name' } ) ] },
							{ blocks: [ fieldMarkup( 'textfield', { fieldKey: 'last_name', label: 'Last name' } ) ] },
						],
						{ pwformsLabelPosition: 'top', className: 'preview-default-cols' }
					),
					formColumnsMarkup(
						[
							{ attrs: { width: '30%' }, blocks: [ fieldMarkup( 'textfield', { fieldKey: 'city', label: 'City' } ) ] },
							{ attrs: { width: '70%' }, blocks: [ fieldMarkup( 'textfield', { fieldKey: 'country', label: 'Country' } ) ] },
						],
						{
							pwformsLabelPosition: 'top',
							isStackedOnMobile: false,
							className: 'preview-custom-cols',
							style: { spacing: { blockGap: { left: '44px' } } },
						}
					),
					fieldMarkup( 'textfield', { fieldKey: 'email', label: 'Email', inputType: 'email' } ),
					fieldMarkup( 'textfield', { fieldKey: 'company', label: 'Company' } ),
					buttonsMarkup( [
						{ text: 'Reset', action: 'reset' },
						{ text: 'Send', action: 'submit' },
					] ),
				],
				{ pageIndex: 0 }
			),
		} );

		await insertEmbedHost( { admin, editor, page }, 'Embed Preview Form Columns Host', { formId: form.id } );
		await closeSettingsSidebar( page );
		await expect( page.getByRole( 'region', { name: 'Editor settings' } ) ).toBeHidden();

		const previewForm = editor.canvas.locator( '.pwforms-embed-preview .pwforms-form' ).first();
		await expect( previewForm.locator( 'input[name="first_name"]' ) ).toBeVisible();
		await expect( previewForm.locator( '.wp-block-buttons > .wp-block-button' ) ).toHaveCount( 2 );

		const metrics = await previewForm.evaluate( ( formEl ) => {
			const defCols = formEl.querySelectorAll( '.preview-default-cols > .wp-block-column' );
			const custCols = formEl.querySelectorAll( '.preview-custom-cols > .wp-block-column' );
			const buttonsWrap = formEl.querySelector( '.wp-block-buttons' );
			const [ resetBtn, sendBtn ] = buttonsWrap.querySelectorAll( ':scope > .wp-block-button' );
			const firstField = formEl.querySelector( 'input[name="first_name"]' ).closest( '.pwforms-field' );
			const firstLabel = firstField.querySelector( '.pwforms-field__label' );
			const firstControl = firstField.querySelector( '.pwforms-field__control' );
			const lastControl = formEl.querySelector( 'input[name="last_name"]' );
			const emailField = formEl.querySelector( 'input[name="email"]' ).closest( '.pwforms-field' );
			const emailLabel = emailField.querySelector( '.pwforms-field__label' );
			const emailControl = emailField.querySelector( '.pwforms-field__control' );
			const companyField = formEl.querySelector( 'input[name="company"]' ).closest( '.pwforms-field' );

			const d0 = defCols[ 0 ].getBoundingClientRect();
			const d1 = defCols[ 1 ].getBoundingClientRect();
			const c0 = custCols[ 0 ].getBoundingClientRect();
			const c1 = custCols[ 1 ].getBoundingClientRect();
			const eBox = emailField.getBoundingClientRect();
			const coBox = companyField.getBoundingClientRect();
			const bBox = buttonsWrap.getBoundingClientRect();
			const rBox = resetBtn.getBoundingClientRect();
			const sBox = sendBtn.getBoundingClientRect();
			return {
				defaultColGap: d1.left - d0.right,
				defaultControlGap: lastControl.getBoundingClientRect().left - firstControl.getBoundingClientRect().right,
				customColGap: c1.left - c0.right,
				customWidthRatio: c1.width / c0.width,
				leftBaselineApplied: emailLabel.getBoundingClientRect().right <= emailControl.getBoundingClientRect().left + 2,
				topOverrideApplied: firstLabel.getBoundingClientRect().bottom <= firstControl.getBoundingClientRect().top + 2,
				fieldToFieldGap: coBox.top - eBox.bottom,
				fieldToButtonsGap: bBox.top - coBox.bottom,
				buttonHorizontalGap: sBox.left - rBox.right,
			};
		} );

		expect( metrics.defaultColGap ).toBeGreaterThanOrEqual( 12 );
		expect( metrics.defaultControlGap ).toBeGreaterThanOrEqual( 12 );
		expect( Math.abs( metrics.customColGap - 44 ) ).toBeLessThanOrEqual( 2 );
		expect( metrics.customWidthRatio ).toBeGreaterThan( 1.8 );
		expect( metrics.leftBaselineApplied ).toBe( true );
		expect( metrics.topOverrideApplied ).toBe( true );
		expect( metrics.fieldToFieldGap ).toBeGreaterThanOrEqual( 12 );
		expect( Math.abs( metrics.fieldToButtonsGap - metrics.fieldToFieldGap ) ).toBeLessThanOrEqual( 2 );
		expect( metrics.buttonHorizontalGap ).toBeGreaterThanOrEqual( 8 );

		// Below 782px, preview Form Columns stacks by default while isStackedOnMobile=false stays side by side.
		await page.setViewportSize( { width: 500, height: 1000 } );
		await expect
			.poll( () =>
				previewForm.evaluate( ( formEl ) => {
					const defCols = formEl.querySelectorAll( '.preview-default-cols > .wp-block-column' );
					const custCols = formEl.querySelectorAll( '.preview-custom-cols > .wp-block-column' );
					return {
						defaultStacked: defCols[ 1 ].getBoundingClientRect().top >= defCols[ 0 ].getBoundingClientRect().bottom,
						customSideBySide: custCols[ 1 ].getBoundingClientRect().left >= custCols[ 0 ].getBoundingClientRect().right + 40,
					};
				} )
			)
			.toEqual( { defaultStacked: true, customSideBySide: true } );
	} );

	test( 'frontend renders the full multi-page form without preview markers', async ( { page, requestUtils } ) => {
		const form = await seedForm( requestUtils, { title: 'Embed Preview Frontend Full Form', content: TWO_PAGE_CONTENT } );
		const landing = await seedLandingPage( requestUtils, { title: 'Embed Preview Frontend Landing', formId: form.id } );

		await page.goto( landing.link );
		await expect( page.locator( '.pwforms-page[data-page-index="0"]' ) ).toHaveCount( 1 );
		await expect( page.locator( '.pwforms-page[data-page-index="1"]' ) ).toHaveCount( 1 );
		await expect( page.locator( 'input[name="first-name"]' ) ).toHaveCount( 1 );
		await expect( page.locator( 'textarea[name="secret-message"]' ) ).toHaveCount( 1 );
		await expect( page.locator( '.pwforms-form__page-badge' ) ).toHaveCount( 0 );
		await expect( page.locator( '.pwforms-form--preview-page' ) ).toHaveCount( 0 );
	} );

	test( 'stale A,B page still executes embed A after the host page is reordered to B,A', async ( { page, requestUtils } ) => {
		const form = await seedForm( requestUtils, {
			title: 'Immutable embed form',
			content:
				fieldMarkup( 'textfield', { fieldKey: 'name', label: 'Name', validationRules: [ validationRule( uuid( 1 ), 'required' ) ] } ) +
				buttonsMarkup( [ { text: 'Send', action: 'submit' } ] ),
		} );
		const blockA = { embedId: EMBED_A, overrideActions: true, actions: [ emailAction( ACTION_A, TO_A, SUBJECT_A ) ] };
		const blockB = { embedId: EMBED_B, overrideActions: true, actions: [ emailAction( ACTION_B, TO_B, SUBJECT_B ) ] };
		const landing = await seedLandingPage( requestUtils, {
			title: 'Immutable embed host',
			content: embedMarkup( form.id, blockA ) + embedMarkup( form.id, blockB ),
		} );

		await page.goto( landing.link );
		const staleA = page.locator( `form[data-pwforms-embed-id="${ EMBED_A }"]` );
		await expect( staleA ).toBeVisible();
		await expect( page.locator( `form[data-pwforms-embed-id="${ EMBED_B }"]` ) ).toBeVisible();
		await staleA.locator( 'input[name="name"]' ).fill( 'Stale A visitor' );

		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pages/${ landing.id }`,
			data: { content: embedMarkup( form.id, blockB ) + embedMarkup( form.id, blockA ) },
		} );

		const [ response ] = await Promise.all( [
			page.waitForResponse( ( res ) => decodeURIComponent( res.url() ).includes( '/pwforms/v1/submissions' ) ),
			staleA.getByRole( 'button', { name: 'Send' } ).click(),
		] );
		expect( response.ok() ).toBe( true );
		expect( response.request().postDataJSON() ).toMatchObject( { source_id: landing.id, embed_id: EMBED_A } );

		await expect
			.poll( async () => {
				const captures = await getCaptures( requestUtils );
				return captures.mail.map( ( m ) => ( { to: Array.isArray( m.to ) ? m.to : [ m.to ], subject: m.subject } ) );
			} )
			.toEqual( [ { to: [ TO_A ], subject: SUBJECT_A } ] );
	} );

	test( 'duplicating an embed assigns new embed and action identities atomically across Undo, Redo, and reload', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const form = await seedForm( requestUtils, {
			title: 'Embed identity copy form',
			content: fieldMarkup( 'textfield', { fieldKey: 'name', label: 'Name' } ) + buttonsMarkup( [ { text: 'Send', action: 'submit' } ] ),
		} );
		const landing = await seedLandingPage( requestUtils, {
			title: 'Embed identity copy host',
			formId: form.id,
			embedAttrs: { embedId: EMBED_A, overrideActions: true, actions: [ emailAction( ACTION_A, TO_A, SUBJECT_A ) ] },
		} );

		await admin.visitAdminPage( 'post.php', `post=${ landing.id }&action=edit` );
		await waitForFormEmbedReady( page );
		const welcome = page.getByText( 'Welcome to the editor', { exact: true } );
		if ( await welcome.isVisible() ) {
			await page.keyboard.press( 'Escape' );
		}

		await page.getByRole( 'button', { name: 'Document Overview' } ).click();
		const menus = page.locator( '.block-editor-list-view-block__menu' );
		await expect( menus ).toHaveCount( 1 );
		await menus.first().click();
		await page.getByRole( 'menuitem', { name: 'Duplicate' } ).click();

		const identitySnapshot = async () =>
			( await embedBlocks( page ) ).map( ( { attributes } ) => ( {
				embedId: attributes.embedId || '',
				actionIds: ( attributes.actions || [] ).map( ( action ) => action.id ),
			} ) );
		const waitForTwoDistinctEmbeds = () =>
			page.waitForFunction( () => {
				const embeds = window.wp.data.select( 'core/block-editor' ).getBlocks().filter( ( b ) => b.name === 'pwforms/form' );
				return embeds.length === 2 && embeds.every( ( b ) => b.attributes.embedId ) && new Set( embeds.map( ( b ) => b.attributes.embedId ) ).size === 2;
			} );

		await waitForTwoDistinctEmbeds();
		const duplicated = await identitySnapshot();
		expect( duplicated[ 0 ].embedId ).toBe( EMBED_A );
		expect( duplicated[ 1 ].embedId ).not.toBe( EMBED_A );
		expect( duplicated[ 0 ].actionIds ).toEqual( [ ACTION_A ] );
		expect( duplicated[ 1 ].actionIds ).toHaveLength( 1 );
		expect( duplicated[ 1 ].actionIds[ 0 ] ).not.toBe( ACTION_A );

		await page.getByRole( 'button', { name: 'Undo' } ).click();
		await page.waitForFunction( () => window.wp.data.select( 'core/block-editor' ).getBlocks().filter( ( b ) => b.name === 'pwforms/form' ).length === 1 );
		await page.getByRole( 'button', { name: 'Redo' } ).click();
		await waitForTwoDistinctEmbeds();
		expect( ( await identitySnapshot() ).map( ( b ) => b.embedId ) ).toEqual( duplicated.map( ( b ) => b.embedId ) );

		await saveForm( page, { viaButton: true } );
		await page.reload();
		await waitForFormEmbedReady( page );
		expect( ( await identitySnapshot() ).map( ( b ) => b.embedId ) ).toEqual( duplicated.map( ( b ) => b.embedId ) );
	} );

	test( 'form catalogue revalidates when a new form is published while Gutenberg remains mounted', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await seedForm( requestUtils, { title: 'Catalogue Form A', content: SIMPLE_FORM_CONTENT } );
		await insertEmbedHost( { admin, editor, page }, 'Catalogue Host', {}, { openSidebar: true } );

		const picker = selectedFormPicker( page );
		await expect( picker.locator( 'option' ) ).toContainText( [ 'Select a form', 'Catalogue Form A' ] );

		await seedForm( requestUtils, { title: 'Catalogue Form B', content: SIMPLE_FORM_CONTENT } );
		await page.getByRole( 'heading', { name: 'Catalogue Host' } ).focus();
		await picker.focus();
		await expect( picker.locator( 'option' ) ).toContainText( [ 'Select a form', 'Catalogue Form A', 'Catalogue Form B' ] );
	} );

	test( 'older catalogue response cannot replace a newer selected-form generation', async ( { admin, editor, page } ) => {
		let releaseOlder;
		let olderRequestSeen;
		const olderReleased = new Promise( ( resolve ) => {
			releaseOlder = resolve;
		} );
		const olderSeen = new Promise( ( resolve ) => {
			olderRequestSeen = resolve;
		} );

		await page.route( '**/wp-json/pwforms/v1/forms**', async ( route ) => {
			const selected = new URL( route.request().url() ).searchParams.get( 'selected_form_id' );
			if ( selected === '0' ) {
				olderRequestSeen();
				await olderReleased;
				await route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( [ { id: 1, title: 'Stale Catalogue Form' } ] ),
				} );
				return;
			}
			await route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify( [ { id: 999, title: 'Newest Catalogue Form' } ] ),
			} );
		} );

		await insertEmbedHost( { admin, editor, page }, 'Catalogue Ordering Host', {}, { openSidebar: true } );
		await olderSeen;
		const [ { clientId } ] = await embedBlocks( page );
		await selectFormAttr( page, clientId, 999 );

		const picker = selectedFormPicker( page );
		await expect( picker.locator( 'option' ) ).toContainText( [ 'Select a form', 'Newest Catalogue Form' ] );
		releaseOlder();
		await expect( picker.locator( 'option', { hasText: 'Stale Catalogue Form' } ) ).toHaveCount( 0 );
	} );

	test( 'revalidates source settings on reopen and persists the current redirect seed', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const first = await seedLandingPage( requestUtils, { title: 'Embed stale first', content: 'First confirmation' } );
		const current = await seedLandingPage( requestUtils, { title: 'Embed stale current', content: 'Current confirmation' } );
		const form = await seedForm( requestUtils, {
			title: 'Embed freshness form',
			content: DIRECT_FORM_CONTENT,
			meta: { _pwforms_redirect_url: first.link },
		} );
		await insertEmbedHost( { admin, editor, page }, 'Embed freshness host', { formId: form.id }, { openSidebar: true } );

		let modal = await openOverridesModal( page );
		await expect( modal.getByRole( 'tab', { name: 'General' } ) ).toBeVisible();
		await modal.getByRole( 'button', { name: 'Close' } ).click();

		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: { meta: { _pwforms_redirect_url: current.link } },
		} );

		modal = await openOverridesModal( page );
		await modal.getByRole( 'tab', { name: 'Confirmation' } ).click();
		await modal.getByRole( 'checkbox', { name: 'Override form default' } ).click();
		await expect( modal.getByRole( 'combobox', { name: 'URL' } ) ).toHaveValue( current.link );
		await modal.getByRole( 'button', { name: 'Close' } ).click();

		await editor.saveDraft();
		await page.reload();
		await waitForFormEmbedReady( page );
		expect( await embedAttributes( page ) ).toMatchObject( { overrideRedirect: true, redirectUrl: current.link } );
	} );

	test( 'keeps overrides fetch failure non-destructive and recovers on Retry', async ( {
		admin,
		editor,
		page,
		requestUtils,
		allowFailedResponses,
	} ) => {
		const confirmation = await seedLandingPage( requestUtils, { title: 'Embed retry confirmation', content: 'Retry confirmation' } );
		const form = await seedForm( requestUtils, {
			title: 'Embed retry form',
			content: DIRECT_FORM_CONTENT,
			meta: { _pwforms_redirect_url: confirmation.link },
		} );
		const existingOverrides = {
			overrideLabelPosition: true,
			labelPosition: 'top',
			overrideRedirect: true,
			redirectUrl: 'https://existing-retry.example/',
			overrideActions: true,
			actions: [ emailAction( '11111111-1111-4111-8111-111111111111', 'existing@example.org', 'Existing override', 'email' ) ],
		};
		await insertEmbedHost(
			{ admin, editor, page },
			'Embed retry host',
			{ formId: form.id, ...existingOverrides },
			{ openSidebar: true }
		);
		const before = await embedAttributes( page );
		expect( before ).toMatchObject( existingOverrides );

		allowFailedResponses( ( entry ) => decodeURIComponent( entry.url() ).includes( `/pwforms/v1/forms/${ form.id }` ) );
		let attempts = 0;
		let notifyFirst;
		let releaseFirst;
		const firstSeen = new Promise( ( resolve ) => {
			notifyFirst = resolve;
		} );
		await page.route( `**/pwforms/v1/forms/${ form.id }*`, async ( route ) => {
			attempts += 1;
			if ( attempts === 1 ) {
				notifyFirst();
				await new Promise( ( resolve ) => {
					releaseFirst = resolve;
				} );
				await route.abort( 'failed' );
				return;
			}
			await route.continue();
		} );

		const modal = await openOverridesModal( page );
		await firstSeen;
		await expect( modal.locator( '.pwforms-embed-overrides-modal__loading' ) ).toBeVisible();
		await expect( modal.getByRole( 'checkbox', { name: 'Override form default' } ) ).toHaveCount( 0 );
		expect( await embedAttributes( page ) ).toEqual( before );

		releaseFirst();
		const retryButton = modal.getByRole( 'button', { name: 'Retry' } );
		await expect( retryButton ).toBeVisible();
		await expect( modal.getByRole( 'checkbox', { name: 'Override form default' } ) ).toHaveCount( 0 );
		expect( await embedAttributes( page ) ).toEqual( before );

		await retryButton.click();
		await expect( modal.getByRole( 'tab', { name: 'General' } ) ).toBeVisible();
		expect( attempts ).toBe( 2 );
		expect( await embedAttributes( page ) ).toEqual( before );
	} );

	test( 'switching forms clears stale overrides through reload and executes the new form defaults on submit', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const staleConfirmation = await seedLandingPage( requestUtils, { title: 'Stale embed confirmation', content: 'Stale confirmation' } );
		const overrideConfirmation = await seedLandingPage( requestUtils, { title: 'Override embed confirmation', content: 'Override confirmation' } );
		const newConfirmation = await seedLandingPage( requestUtils, { title: 'New embed confirmation', content: 'New confirmation' } );
		const staleActionTo = 'stale-action@example.org';
		const newActionTo = 'new-action@example.org';
		const formA = await seedForm( requestUtils, {
			title: 'Embed switch form A',
			content: DIRECT_FORM_CONTENT,
			meta: {
				_pwforms_redirect_url: staleConfirmation.link,
				_pwforms_actions: [ emailAction( '22222222-2222-4222-8222-222222222222', 'form-a@example.org', 'Form A action' ) ],
			},
		} );
		const formB = await seedForm( requestUtils, {
			title: 'Embed switch form B',
			content: DIRECT_FORM_CONTENT,
			meta: {
				_pwforms_redirect_url: newConfirmation.link,
				_pwforms_actions: [ emailAction( '33333333-3333-4333-8333-333333333333', newActionTo, 'Form B action' ) ],
			},
		} );
		await insertEmbedHost( { admin, editor, page }, 'Embed switch host', { formId: formA.id }, { openSidebar: true } );

		const modal = await openOverridesModal( page );
		await modal.getByRole( 'checkbox', { name: 'Override form default' } ).click();
		await modal.getByRole( 'radio', { name: 'Top' } ).click();

		await modal.getByRole( 'tab', { name: 'Actions' } ).click();
		await modal.getByRole( 'checkbox', { name: 'Override form default' } ).click();
		const actionCard = modal.locator( '.pwforms-actions__card' ).first();
		await actionCard.getByRole( 'textbox', { name: 'Recipient email', exact: true } ).fill( staleActionTo );
		await actionCard.getByRole( 'combobox', { name: 'Reply-To field' } ).selectOption( 'email' );

		await modal.getByRole( 'tab', { name: 'Confirmation' } ).click();
		await modal.getByRole( 'checkbox', { name: 'Override form default' } ).click();
		await modal.getByRole( 'combobox', { name: 'URL' } ).fill( overrideConfirmation.link );

		const beforeSwitch = await embedAttributes( page );
		expect( beforeSwitch ).toMatchObject( {
			formId: formA.id,
			overrideLabelPosition: true,
			labelPosition: 'top',
			overrideRedirect: true,
			redirectUrl: overrideConfirmation.link,
			overrideActions: true,
		} );
		expect( beforeSwitch.actions ).toHaveLength( 1 );
		expect( beforeSwitch.actions[ 0 ].settings ).toMatchObject( { to: staleActionTo, replyToField: 'email' } );
		await modal.getByRole( 'button', { name: 'Close' } ).click();

		await selectedFormPicker( page ).selectOption( { label: 'Embed switch form B' } );
		const clearedState = {
			formId: formB.id,
			overrideLabelPosition: false,
			labelPosition: 'left',
			overrideRedirect: false,
			redirectUrl: '',
			overrideActions: false,
			actions: [],
		};
		expect( await embedAttributes( page ) ).toMatchObject( clearedState );

		await editor.publishPost();
		const publicUrl = await page.evaluate( () => window.wp.data.select( 'core/editor' ).getPermalink() );
		await page.reload();
		await waitForFormEmbedReady( page );
		expect( await embedAttributes( page ) ).toMatchObject( clearedState );

		await page.goto( publicUrl );
		await page.locator( 'input[name="name"]' ).fill( 'Resource boundary' );
		await page.locator( 'input[name="email"]' ).fill( 'visitor@example.org' );
		await Promise.all( [
			page.waitForResponse(
				( res ) => decodeURIComponent( res.url() ).includes( '/pwforms/v1/submissions' ) && res.request().method() === 'POST'
			),
			page.getByRole( 'button', { name: 'Send' } ).click(),
		] );
		await expect( page ).toHaveURL( newConfirmation.link );

		const captures = await getCaptures( requestUtils );
		const recipients = captures.mail.flatMap( ( m ) => ( Array.isArray( m.to ) ? m.to : [ m.to ] ) );
		expect( recipients ).toContain( newActionTo );
		expect( recipients ).not.toContain( staleActionTo );
	} );
} );
