/**
 * Per-embed overrides, override modal chrome/seeding, same-page isolation,
 * and frontend label-position override E2E journeys.
 *
 * @package PressWOW\Forms\Tests
 */

const { test, expect } = require( './helpers/test-fixture' );
const {
	buttonsMarkup,
	embedMarkup,
	fieldMarkup,
	getCaptures,
	getSubmissions,
	seedForm,
	seedLandingPage,
	uuid,
	validationRule,
} = require( './helpers/fixtures' );

const SECTION_NAMES = [ 'General', 'Actions', 'Confirmation' ];
const OVERRIDE_TO = 'override-recipient@example.com';
const OVERRIDE_SUBJECT = 'Overridden subject A';

const SAME_PAGE_EMBED_A = '51000000-0000-4000-8000-000000000001';
const SAME_PAGE_EMBED_B = '51000000-0000-4000-8000-000000000002';
const SAME_PAGE_ACTION_A = '52000000-0000-4000-8000-000000000001';
const SAME_PAGE_ACTION_B = '52000000-0000-4000-8000-000000000002';
const SAME_PAGE_TO_A = 'embed-a@example.org';
const SAME_PAGE_SUBJECT_A = 'Embed A subject';
const SAME_PAGE_TO_B = 'embed-b@example.org';
const SAME_PAGE_SUBJECT_B = 'Embed B subject';

const LABEL_OVERRIDE_EMBED_ID = '81000000-0000-4000-8000-000000000001';
const LABEL_INHERIT_EMBED_ID = '81000000-0000-4000-8000-000000000002';

const emailAction = ( id, to, subject ) => ( {
	id,
	type: 'email',
	requirement: '',
	settings: {
		to,
		subject,
		fromName: '',
		replyToField: '',
	},
} );

async function waitForFormEmbedReady( page ) {
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/form' ) &&
			window.wp?.data?.select( 'core/block-editor' )
	);
}

async function selectFormEmbedAt( page, index = 0 ) {
	await page.evaluate( ( targetIndex ) => {
		const embeds = window.wp.data
			.select( 'core/block-editor' )
			.getBlocks()
			.filter( ( block ) => block.name === 'pwforms/form' );
		window.wp.data
			.dispatch( 'core/block-editor' )
			.selectBlock( embeds[ targetIndex ].clientId );
	}, index );
}

const embedAttributes = ( page, index = 0 ) =>
	page.evaluate( ( targetIndex ) => {
		const embeds = window.wp.data
			.select( 'core/block-editor' )
			.getBlocks()
			.filter( ( block ) => block.name === 'pwforms/form' );
		return embeds[ targetIndex ]?.attributes || null;
	}, index );

async function openOverrideModal( page, editor, index = 0 ) {
	await selectFormEmbedAt( page, index );
	await editor.openDocumentSettingsSidebar();
	const trigger = page.getByRole( 'button', {
		name: 'Override form settings',
		exact: true,
	} );
	await expect( trigger ).toBeVisible();
	await trigger.click();
	const modal = page.locator( '.pwforms-embed-overrides-modal' );
	await expect( modal ).toBeVisible();
	return modal;
}

async function openEmbedActionsOverride( page, editor, index = 0 ) {
	const modal = await openOverrideModal( page, editor, index );
	await modal.getByRole( 'tab', { name: 'Actions' } ).click();
	const toggle = modal.getByRole( 'checkbox', {
		name: 'Override form default',
	} );
	await expect( toggle ).toBeEnabled();
	await toggle.click();
	return modal;
}

async function fetchCapturedMail( requestUtils ) {
	const captures = await getCaptures( requestUtils );
	return captures.mail.map( ( mail ) => ( {
		to: Array.isArray( mail.to ) ? mail.to : [ mail.to ],
		subject: mail.subject,
	} ) );
}

async function submitFirstEmbed( page, link ) {
	await page.goto( link );
	await page.locator( 'input[name="name"]' ).first().fill( 'Ada Lovelace' );
	const [ response ] = await Promise.all( [
		page.waitForResponse(
			( res ) =>
				decodeURIComponent( res.url() ).includes(
					'/pwforms/v1/submissions'
				) && res.request().method() === 'POST'
		),
		page.getByRole( 'button', { name: 'Send' } ).first().click(),
	] );
	return response;
}

async function submitEmbedById( page, embedId, name ) {
	const form = page.locator( `form[data-pwforms-embed-id="${ embedId }"]` );
	await expect( form ).toBeVisible();
	await form.locator( 'input[name="name"]' ).fill( name );
	const [ response ] = await Promise.all( [
		page.waitForResponse(
			( res ) =>
				decodeURIComponent( res.url() ).includes(
					'/pwforms/v1/submissions'
				) && res.request().method() === 'POST'
		),
		form.getByRole( 'button', { name: 'Send' } ).click(),
	] );
	expect( response.ok() ).toBe( true );
	expect( response.request().postDataJSON().embed_id ).toBe( embedId );
	return response;
}

async function expectSectionLogicalStartsToAlign( modal ) {
	const record = await modal
		.locator( 'fieldset.preferences-modal__section' )
		.evaluate( ( fieldset ) => {
			const selectors = {
				fieldset: null,
				legend: 'legend.preferences-modal__section-legend',
				title: '.preferences-modal__section-title',
				description: '.preferences-modal__section-description',
				content: '.preferences-modal__section-content',
			};
			const direction = window.getComputedStyle( fieldset ).direction;
			const starts = Object.fromEntries(
				Object.entries( selectors ).map( ( [ name, selector ] ) => {
					const element = selector
						? fieldset.querySelector( selector )
						: fieldset;
					const box = element.getBoundingClientRect();
					return [ name, direction === 'rtl' ? box.right : box.left ];
				} )
			);
			const values = Object.values( starts );
			return {
				spread: Math.max( ...values ) - Math.min( ...values ),
			};
		} );
	expect( record.spread ).toBeLessThanOrEqual( 1 );
}

async function collectLabelLayout( page ) {
	return page.evaluate( () => {
		const form = document.querySelector( '.pwforms-form' );
		const fields = Array.from(
			form.querySelectorAll(
				'.pwforms-field:not(.pwforms-field--single-checkbox)'
			)
		);
		return {
			formClasses: form.className,
			formDisplay: window.getComputedStyle( form ).display,
			fieldBoxes: fields.map( ( field ) => {
				const labelNode = field.querySelector( '.pwforms-field__label' );
				const controlNode = field.querySelector(
					'.pwforms-field__control'
				);
				return {
					display: window.getComputedStyle( field ).display,
					label: labelNode ? labelNode.getBoundingClientRect() : null,
					control: controlNode
						? controlNode.getBoundingClientRect()
						: null,
				};
			} ),
		};
	} );
}

test.describe( 'Per-embed overrides and override modal', () => {
	test( 'deep-copies nested action settings independently for sibling embeds without mutating source form', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const form = await seedForm( requestUtils, {
			title: 'Nested embed action source',
			content: fieldMarkup( 'textfield', { label: 'Name' } ),
			meta: {
				_pwforms_actions: [
					emailAction(
						'11111111-1111-4111-8111-111111111111',
						'form@example.org',
						'Form default'
					),
					{
						id: '22222222-2222-4222-8222-222222222222',
						type: 'webhook',
						requirement: '',
						settings: {
							method: 'POST',
							url: 'https://example.org/default-hook',
							headers: [
								{ key: 'X-Source', value: 'form-default' },
							],
							bodyMode: 'raw',
							body: '{"source":"form"}',
						},
					},
				],
			},
		} );

		await admin.createNewPost( {
			postType: 'page',
			title: 'Sibling embed action copies',
		} );
		await waitForFormEmbedReady( page );
		await editor.insertBlock( {
			name: 'pwforms/form',
			attributes: { formId: form.id },
		} );
		await editor.insertBlock( {
			name: 'pwforms/form',
			attributes: { formId: form.id },
		} );

		const firstModal = await openEmbedActionsOverride( page, editor, 0 );
		const firstCards = firstModal.locator( '.pwforms-actions__card' );
		await expect( firstCards ).toHaveCount( 2 );
		await expect( firstCards.nth( 0 ) ).toHaveAccessibleName(
			'Email action 1 of 2'
		);
		await expect( firstCards.nth( 1 ) ).toHaveAccessibleName(
			'Webhook action 2 of 2'
		);
		await expect( firstCards.getByRole( 'radiogroup' ) ).toHaveCount( 0 );
		await firstCards
			.nth( 0 )
			.getByRole( 'textbox', { name: 'Requirement', exact: true } )
			.fill( '=%Name% == "First"' );
		await firstCards
			.nth( 1 )
			.getByRole( 'textbox', { name: 'Headers value 1', exact: true } )
			.fill( 'first-embed-only' );
		await firstCards
			.nth( 1 )
			.getByRole( 'textbox', { name: 'Raw body', exact: true } )
			.fill( '{"source":"first-embed"}' );
		await firstModal.getByRole( 'button', { name: 'Close' } ).click();

		const secondModal = await openEmbedActionsOverride( page, editor, 1 );
		const secondCards = secondModal.locator( '.pwforms-actions__card' );
		await expect(
			secondCards
				.nth( 1 )
				.getByRole( 'textbox', { name: 'Headers value 1', exact: true } )
		).toHaveValue( 'form-default' );
		await expect(
			secondCards
				.nth( 1 )
				.getByRole( 'textbox', { name: 'Raw body', exact: true } )
		).toHaveValue( '{"source":"form"}' );
		await expect(
			secondCards
				.nth( 0 )
				.getByRole( 'textbox', { name: 'Requirement', exact: true } )
		).toHaveValue( '' );

		const copies = await page.evaluate( () => {
			const embeds = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.filter( ( block ) => block.name === 'pwforms/form' )
				.map( ( block ) => block.attributes );
			return {
				firstRequirement: embeds[ 0 ].actions[ 0 ].requirement,
				secondRequirement: embeds[ 1 ].actions[ 0 ].requirement,
				firstHeader:
					embeds[ 0 ].actions[ 1 ].settings.headers[ 0 ].value,
				secondHeader:
					embeds[ 1 ].actions[ 1 ].settings.headers[ 0 ].value,
				firstBody: embeds[ 0 ].actions[ 1 ].settings.body,
				secondBody: embeds[ 1 ].actions[ 1 ].settings.body,
				distinctActions: embeds[ 0 ].actions !== embeds[ 1 ].actions,
				distinctSettings:
					embeds[ 0 ].actions[ 1 ].settings !==
					embeds[ 1 ].actions[ 1 ].settings,
				distinctHeaders:
					embeds[ 0 ].actions[ 1 ].settings.headers !==
					embeds[ 1 ].actions[ 1 ].settings.headers,
			};
		} );
		expect( copies ).toEqual( {
			firstRequirement: '=%Name% == "First"',
			secondRequirement: '',
			firstHeader: 'first-embed-only',
			secondHeader: 'form-default',
			firstBody: '{"source":"first-embed"}',
			secondBody: '{"source":"form"}',
			distinctActions: true,
			distinctSettings: true,
			distinctHeaders: true,
		} );

		const storedForm = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ form.id }`,
			params: { context: 'edit' },
		} );
		expect(
			storedForm.meta._pwforms_actions[ 1 ].settings.headers[ 0 ].value
		).toBe( 'form-default' );
		await secondModal.getByRole( 'button', { name: 'Close' } ).click();
	} );

	test( 'page A overrides canonical email action while page B inherits the form default', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const adminEmail = await requestUtils
			.rest( { path: '/wp/v2/settings' } )
			.then( ( settings ) => settings.email )
			.catch( () => '' );

		// Brand-new form starts with 1 canonical Email action (admin_email, 'New submission').
		const form = await seedForm( requestUtils, {
			title: 'Per-Embed Override Form',
			content:
				fieldMarkup( 'textfield', { label: 'Name' } ) +
				buttonsMarkup( [ { text: 'Send', action: 'submit' } ] ),
		} );

		await admin.createNewPost( {
			postType: 'page',
			title: 'Override Page A',
		} );
		await waitForFormEmbedReady( page );
		await editor.insertBlock( {
			name: 'pwforms/form',
			attributes: { formId: form.id },
		} );

		const modal = await openEmbedActionsOverride( page, editor, 0 );
		const card = modal.locator( '.pwforms-actions__card' ).first();
		await expect( card ).toBeVisible();
		await card
			.getByRole( 'textbox', { name: 'Recipient email', exact: true } )
			.fill( OVERRIDE_TO );
		await card
			.getByRole( 'textbox', { name: 'Subject', exact: true } )
			.fill( OVERRIDE_SUBJECT );
		const overrideRequirement = '=%Name% == "Ada Lovelace"';
		await card
			.getByRole( 'textbox', { name: 'Requirement', exact: true } )
			.fill( overrideRequirement );

		await modal.getByRole( 'button', { name: 'Close' } ).click();
		await expect( modal ).toHaveCount( 0 );

		await editor.publishPost();
		const { postId, pageAUrl } = await page.evaluate( () => {
			const editorStore = window.wp.data.select( 'core/editor' );
			return {
				postId: editorStore.getCurrentPostId(),
				pageAUrl: editorStore.getPermalink(),
			};
		} );
		const storedPageA = await requestUtils.rest( {
			path: `/wp/v2/pages/${ postId }`,
			params: { context: 'edit' },
		} );
		const storedOverrideRequirement = await page.evaluate( ( content ) => {
			const embed = window.wp.blocks
				.parse( content )
				.find( ( block ) => block.name === 'pwforms/form' );
			return embed?.attributes?.actions?.[ 0 ]?.requirement;
		}, storedPageA.content.raw );
		expect( storedOverrideRequirement ).toBe( overrideRequirement );

		const pageB = await seedLandingPage( requestUtils, {
			title: 'Inherit Page B',
			formId: form.id,
		} );

		const respA = await submitFirstEmbed( page, pageAUrl );
		expect( respA.ok() ).toBe( true );
		const respB = await submitFirstEmbed( page, pageB.link );
		expect( respB.ok() ).toBe( true );

		await expect
			.poll( async () => ( await fetchCapturedMail( requestUtils ) ).length )
			.toBe( 2 );
		const mails = await fetchCapturedMail( requestUtils );

		const overridden = mails.find( ( mail ) =>
			mail.to.includes( OVERRIDE_TO )
		);
		expect( overridden ).toBeTruthy();
		expect( overridden.subject ).toBe( OVERRIDE_SUBJECT );

		const inherited = mails.find(
			( mail ) => ! mail.to.includes( OVERRIDE_TO )
		);
		expect( inherited ).toBeTruthy();
		if ( adminEmail ) {
			expect( inherited.to ).toContain( adminEmail );
		}
		expect( inherited.subject ).toBe( 'New submission' );
	} );

	test( 'two embeds of the same form on one page isolate field-error IDs and resolve distinct overrides', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await seedForm( requestUtils, {
			title: 'Same-Page Override Form',
			content:
				fieldMarkup( 'textfield', {
					fieldKey: 'name',
					label: 'Name',
					validationRules: [ validationRule( uuid( 1 ), 'required' ) ],
				} ) + buttonsMarkup( [ { text: 'Send', action: 'submit' } ] ),
		} );

		const landing = await seedLandingPage( requestUtils, {
			title: 'Same-Page Override Landing',
			content:
				embedMarkup( form.id, {
					embedId: SAME_PAGE_EMBED_A,
					overrideActions: true,
					actions: [
						emailAction(
							SAME_PAGE_ACTION_A,
							SAME_PAGE_TO_A,
							SAME_PAGE_SUBJECT_A
						),
					],
				} ) +
				embedMarkup( form.id, {
					embedId: SAME_PAGE_EMBED_B,
					overrideActions: true,
					actions: [
						emailAction(
							SAME_PAGE_ACTION_B,
							SAME_PAGE_TO_B,
							SAME_PAGE_SUBJECT_B
						),
					],
				} ),
		} );

		await page.goto( landing.link );

		const renderedForms = page.locator( 'form[data-pwforms-form]' );
		await expect( renderedForms ).toHaveCount( 2 );
		await expect(
			page.locator( `form[data-pwforms-embed-id="${ SAME_PAGE_EMBED_A }"]` )
		).toBeVisible();
		await expect(
			page.locator( `form[data-pwforms-embed-id="${ SAME_PAGE_EMBED_B }"]` )
		).toBeVisible();

		const firstErrorId = await renderedForms
			.nth( 0 )
			.locator( '[data-pwforms-error-for="name"]' )
			.getAttribute( 'id' );
		const secondErrorId = await renderedForms
			.nth( 1 )
			.locator( '[data-pwforms-error-for="name"]' )
			.getAttribute( 'id' );
		expect( firstErrorId ).toBeTruthy();
		expect( secondErrorId ).toBeTruthy();
		expect( firstErrorId ).not.toBe( secondErrorId );
		await expect(
			renderedForms.nth( 0 ).locator( 'input[name="name"]' )
		).toHaveAttribute( 'aria-describedby', firstErrorId );
		await expect(
			renderedForms.nth( 1 ).locator( 'input[name="name"]' )
		).toHaveAttribute( 'aria-describedby', secondErrorId );

		await submitEmbedById( page, SAME_PAGE_EMBED_A, 'Ada Zero' );
		await submitEmbedById( page, SAME_PAGE_EMBED_B, 'Babbage One' );

		await expect
			.poll( async () => ( await fetchCapturedMail( requestUtils ) ).length )
			.toBe( 2 );
		const mails = await fetchCapturedMail( requestUtils );
		const mailA = mails.find( ( mail ) =>
			mail.to.includes( SAME_PAGE_TO_A )
		);
		const mailB = mails.find( ( mail ) =>
			mail.to.includes( SAME_PAGE_TO_B )
		);
		expect( mailA ).toBeTruthy();
		expect( mailA.subject ).toBe( SAME_PAGE_SUBJECT_A );
		expect( mailA.to ).not.toContain( SAME_PAGE_TO_B );
		expect( mailB ).toBeTruthy();
		expect( mailB.subject ).toBe( SAME_PAGE_SUBJECT_B );
		expect( mailB.to ).not.toContain( SAME_PAGE_TO_A );

		const subs = await getSubmissions( requestUtils, { status: 'publish' } );
		expect( subs ).toHaveLength( 2 );
		expect(
			subs.map( ( sub ) => sub.meta._pwforms_payload.name ).sort()
		).toEqual( [ 'Ada Zero', 'Babbage One' ] );
	} );

	test( 'Form panel opens override modal seeded from form values, exposes renamed Reply-To field, and persists on reload', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const form = await seedForm( requestUtils, {
			title: 'Override Modal Form',
			content:
				fieldMarkup( 'textfield', {
					label: 'Renamed email',
					inputType: 'email',
					fieldKey: 'legacy-email',
				} ) + buttonsMarkup( [ { text: 'Send', action: 'submit' } ] ),
			meta: { _pwforms_label_position: 'inside' },
		} );

		await admin.createNewPost( {
			postType: 'page',
			title: 'Override Modal Host',
		} );
		await waitForFormEmbedReady( page );
		await editor.insertBlock( {
			name: 'pwforms/form',
			attributes: { formId: form.id },
		} );
		await editor.openDocumentSettingsSidebar();

		await expect(
			page.locator( 'a', { hasText: 'Edit in new tab' } )
		).toHaveCount( 0 );
		await expect(
			page.locator( 'button', { hasText: 'Edit this form' } )
		).toHaveCount( 0 );

		const modal = await openOverrideModal( page, editor, 0 );
		await modal
			.getByRole( 'checkbox', { name: 'Override form default' } )
			.click();
		await expect(
			modal.getByRole( 'radio', { name: 'In field' } )
		).toBeChecked();

		await modal.getByRole( 'tab', { name: 'Actions' } ).click();
		await expect(
			modal
				.getByRole( 'combobox', { name: 'Reply-To field' } )
				.locator( 'option[value="legacy-email"]' )
		).toHaveText( 'Renamed email' );

		await modal.getByRole( 'tab', { name: 'General' } ).click();
		await modal.getByRole( 'radio', { name: 'Top' } ).click();

		const afterEdit = await embedAttributes( page );
		expect( afterEdit.overrideLabelPosition ).toBe( true );
		expect( afterEdit.labelPosition ).toBe( 'top' );

		await modal.getByRole( 'button', { name: 'Close' } ).click();
		await expect( modal ).toHaveCount( 0 );

		await editor.saveDraft();
		await page.reload();
		await waitForFormEmbedReady( page );

		const afterReload = await embedAttributes( page );
		expect( afterReload.overrideLabelPosition ).toBe( true );
		expect( afterReload.labelPosition ).toBe( 'top' );
	} );

	test( 'override modal aligns every section intro with its content across desktop, narrow, and RTL layouts', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const form = await seedForm( requestUtils, {
			title: 'Override alignment form',
			content: fieldMarkup( 'textfield', {
				label: 'Email',
				inputType: 'email',
			} ),
		} );

		await admin.createNewPost( {
			postType: 'page',
			title: 'Override alignment host',
		} );
		await waitForFormEmbedReady( page );
		await editor.insertBlock( {
			name: 'pwforms/form',
			attributes: { formId: form.id },
		} );

		for ( const state of [
			{ width: 1440, height: 1000, direction: 'ltr' },
			{ width: 782, height: 900, direction: 'ltr' },
			{ width: 781, height: 900, direction: 'ltr' },
			{ width: 320, height: 800, direction: 'ltr' },
			{ width: 320, height: 800, direction: 'rtl' },
		] ) {
			await page.setViewportSize( {
				width: state.width,
				height: state.height,
			} );
			if ( state.direction === 'rtl' ) {
				await page.evaluate( () => {
					window.wp.i18n.setLocaleData(
						{ 'text direction\u0004ltr': [ 'rtl' ] },
						'default'
					);
					document.documentElement.dir = 'rtl';
					document.body.classList.add( 'rtl' );
				} );
			}

			const modal = await openOverrideModal( page, editor, 0 );
			if ( state.width >= 782 ) {
				for ( const name of SECTION_NAMES ) {
					await modal.getByRole( 'tab', { name } ).click();
					await expectSectionLogicalStartsToAlign( modal );
				}
			} else {
				for ( const name of SECTION_NAMES ) {
					await modal
						.getByRole( 'button', { name, exact: true } )
						.click();
					await expectSectionLogicalStartsToAlign( modal );
					await modal
						.getByRole( 'button', { name: 'Back', exact: true } )
						.click();
				}
			}
			await modal.getByRole( 'button', { name: 'Close' } ).click();
			await expect( modal ).toBeHidden();
		}
	} );

	test( 'per-embed label-position override reaches the frontend visually while a sibling inherits form default', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await seedForm( requestUtils, {
			title: 'Label Override Form',
			content:
				fieldMarkup( 'textfield', {
					fieldKey: 'name',
					label: 'Name',
					inputType: 'text',
				} ) +
				fieldMarkup( 'textfield', {
					fieldKey: 'company',
					label: 'Company',
					inputType: 'text',
				} ) +
				buttonsMarkup( [ { text: 'Send', action: 'submit' } ] ),
			meta: { _pwforms_label_position: 'top' },
		} );

		const overridePage = await seedLandingPage( requestUtils, {
			title: 'Label Override Page',
			formId: form.id,
			embedAttrs: {
				embedId: LABEL_OVERRIDE_EMBED_ID,
				overrideLabelPosition: true,
				labelPosition: 'left',
			},
		} );
		const inheritPage = await seedLandingPage( requestUtils, {
			title: 'Label Inherit Page',
			formId: form.id,
			embedAttrs: { embedId: LABEL_INHERIT_EMBED_ID },
		} );

		await page.goto( overridePage.link );
		await page.locator( '.pwforms-form' ).waitFor();
		const overrideLayout = await collectLabelLayout( page );
		expect( overrideLayout.formClasses ).toContain(
			'pwforms-form--label-left'
		);
		expect( overrideLayout.formClasses ).not.toContain(
			'pwforms-form--label-top'
		);
		expect( overrideLayout.formDisplay ).toBe( 'grid' );
		expect( overrideLayout.fieldBoxes.length ).toBeGreaterThanOrEqual( 2 );
		for ( const box of overrideLayout.fieldBoxes ) {
			expect( box.label ).not.toBeNull();
			expect( box.control ).not.toBeNull();
			expect(
				Math.abs( box.label.top - box.control.top )
			).toBeLessThanOrEqual( 8 );
			expect( box.label.left ).toBeLessThan( box.control.left );
		}

		await page.goto( inheritPage.link );
		await page.locator( '.pwforms-form' ).waitFor();
		const inheritLayout = await collectLabelLayout( page );
		expect( inheritLayout.formClasses ).toContain(
			'pwforms-form--label-top'
		);
		expect( inheritLayout.formClasses ).not.toContain(
			'pwforms-form--label-left'
		);
		for ( const box of inheritLayout.fieldBoxes ) {
			expect( box.label ).not.toBeNull();
			expect( box.control ).not.toBeNull();
			expect( box.label.top ).toBeLessThan( box.control.top );
			expect( box.control.top - box.label.top ).toBeGreaterThan( 4 );
		}
	} );
} );
