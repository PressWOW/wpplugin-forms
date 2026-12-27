/**
 * PressWOW Forms editor E2E tests.
 *
 * @package PressWOW\Forms\Tests
 */

const path = require( 'path' );
const fs = require( 'fs' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const WA_ARTIFACT_DIR = path.resolve( __dirname, 'artifacts', 'w-a' );
const WC_ARTIFACT_DIR = path.resolve( __dirname, 'artifacts', 'w-c' );
const WD_ARTIFACT_DIR = path.resolve( __dirname, 'artifacts', 'w-d' );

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
			window.wp?.blocks?.getBlockType( 'pwforms/textarea' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/multiple-checkboxes' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/radio-buttons' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/dropdown' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/buttons' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/button' ) &&
			window.wp?.data?.select( 'core/editor' )
	);
}

test.describe( 'PressWOW Forms editor', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await deleteExistingForms( requestUtils );
	} );

	test( 'saves fields with implicit mandatory checks without opening their inspectors', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/pwforms_form',
			data: {
				title: 'Older form',
				status: 'publish',
				content: [
					'<!-- wp:pwforms/textfield {"fieldKey":"email","inputType":"email","label":"E-Mail"} /-->',
					'<!-- wp:pwforms/textfield {"fieldKey":"phone","inputType":"tel","label":"Telefon"} /-->',
				].join( '\n' ),
			},
		} );
		await admin.editPost( form.id );
		await waitForFormsEditorReady( page );
		await page.evaluate( () => {
			window.wp.data.dispatch( 'core/editor' ).editPost( {
				title: 'Older form updated',
			} );
		} );
		const save = page.getByRole( 'button', { name: 'Save', exact: true } );
		await expect( save ).toBeEnabled();
		await save.click();
		await expect
			.poll( async () => {
				const saved = await requestUtils.rest( {
					path: `/wp/v2/pwforms_form/${ form.id }`,
					params: { context: 'edit' },
				} );
				return saved.title.raw;
			} )
			.toBe( 'Older form updated' );
		await page.reload();
		await waitForFormsEditorReady( page );
		await expect
			.poll( () =>
				page.evaluate( () =>
					window.wp.data.select( 'core/editor' ).isPostSavingLocked()
				)
			)
			.toBe( false );
	} );

	test( 'serializes form field blocks and persists form settings meta', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'E2E Editor Form',
		} );
		await waitForFormsEditorReady( page );

		const editedState = await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			const blockEditorDispatch =
				window.wp.data.dispatch( 'core/block-editor' );
			const editorDispatch = window.wp.data.dispatch( 'core/editor' );
			const editorSelect = window.wp.data.select( 'core/editor' );

			editorDispatch.editPost( {
				meta: {
					_pwforms_redirect_url: 'https://example.org/thanks/',
					_pwforms_recipient_email: 'editor@example.org',
					_pwforms_email_subject: 'Editor E2E Submission',
					_pwforms_label_position: 'inside',
				},
			} );

			blockEditorDispatch.resetBlocks( [
				createBlock( 'pwforms/textfield', {
					fieldKey: 'email',
					label: 'Email Address',
					placeholder: 'you@example.org',
					defaultValue: 'reader@example.org',
				} ),
				createBlock( 'pwforms/textarea', {
					fieldKey: 'message',
					label: 'Message',
					placeholder: 'How can we help?',
				} ),
				createBlock( 'pwforms/multiple-checkboxes', {
					fieldKey: 'topics',
					label: 'Topics',
					options: [
						{
							value: 'strategy',
							label: 'Strategy',
							defaultChecked: true,
						},
						{
							value: 'implementation',
							label: 'Implementation',
							defaultChecked: false,
						},
					],
				} ),
				createBlock( 'pwforms/radio-buttons', {
					fieldKey: 'plan',
					label: 'Plan',
					defaultValue: 'pro',
					options: [
						{
							value: 'basic',
							label: 'Basic',
						},
						{
							value: 'pro',
							label: 'Pro',
						},
					],
				} ),
				createBlock( 'pwforms/dropdown', {
					fieldKey: 'country',
					label: 'Country',
					placeholder: 'Choose',
					defaultValue: 'ch',
					options: [
						{
							value: 'ch',
							label: 'Switzerland',
						},
						{
							value: 'de',
							label: 'Germany',
						},
					],
				} ),
				createBlock(
					'core/columns',
					{
						className:
							'pwforms-form-columns pwforms-label-position-top',
					},
					[
						createBlock( 'core/column', {}, [
							createBlock( 'pwforms/textfield', {
								fieldKey: 'column_name',
								label: 'Column name',
							} ),
						] ),
					]
				),
				createBlock( 'pwforms/buttons', {}, [
					createBlock( 'pwforms/button', {
						text: 'Request consult',
						action: 'submit',
					} ),
					createBlock( 'pwforms/button', {
						text: 'Clear',
						action: 'reset',
					} ),
				] ),
			] );

			return {
				content: editorSelect.getEditedPostContent(),
				meta: editorSelect.getEditedPostAttribute( 'meta' ),
				blocks: window.wp.data
					.select( 'core/block-editor' )
					.getBlocks()
					.map( ( block ) => block.name ),
			};
		} );

		expect( editedState.blocks ).toEqual( [
			'pwforms/textfield',
			'pwforms/textarea',
			'pwforms/multiple-checkboxes',
			'pwforms/radio-buttons',
			'pwforms/dropdown',
			'core/columns',
			'pwforms/buttons',
		] );
		expect( editedState.content ).toContain( '<!-- wp:pwforms/textfield' );
		expect( editedState.content ).toContain( '"fieldKey":"email"' );
		expect( editedState.content ).toContain( '"label":"Email Address"' );
		expect( editedState.content ).toContain(
			'<!-- wp:pwforms/multiple-checkboxes'
		);
		expect( editedState.content ).toContain( '"defaultChecked":true' );
		expect( editedState.content ).toContain(
			'<!-- wp:pwforms/radio-buttons'
		);
		expect( editedState.content ).toContain( '<!-- wp:pwforms/dropdown' );
		expect( editedState.content ).toContain(
			'pwforms-form-columns pwforms-label-position-top'
		);
		expect( editedState.content ).toContain( '<!-- wp:pwforms/buttons' );
		expect( editedState.content ).toContain( '<!-- wp:pwforms/button' );
		expect( editedState.content ).toContain( '"action":"reset"' );
		expect( editedState.meta._pwforms_redirect_url ).toBe(
			'https://example.org/thanks/'
		);
		expect( editedState.meta._pwforms_recipient_email ).toBe(
			'editor@example.org'
		);
		expect( editedState.meta._pwforms_label_position ).toBe( 'inside' );

		await page.waitForFunction( () =>
			window.wp.data.select( 'core/editor' ).isEditedPostDirty()
		);
		await editor.saveDraft();

		const formId = Number(
			new URL( page.url() ).searchParams.get( 'post' )
		);
		const saved = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ formId }`,
			params: { context: 'edit' },
		} );

		expect( saved.title.raw ).toBe( 'E2E Editor Form' );
		expect( saved.meta._pwforms_redirect_url ).toBe(
			'https://example.org/thanks/'
		);
		expect( saved.meta._pwforms_recipient_email ).toBe(
			'editor@example.org'
		);
		expect( saved.meta._pwforms_email_subject ).toBe(
			'Editor E2E Submission'
		);
		expect( saved.meta._pwforms_label_position ).toBe( 'inside' );
		expect( saved.content.raw ).toContain( '<!-- wp:pwforms/textfield' );
		expect( saved.content.raw ).toContain( '"fieldKey":"email"' );
		expect( saved.content.raw ).toContain(
			'<!-- wp:pwforms/radio-buttons'
		);
		expect( saved.content.raw ).toContain( '<!-- wp:pwforms/dropdown' );
		expect( saved.content.raw ).toContain(
			'pwforms-form-columns pwforms-label-position-top'
		);
		expect( saved.content.raw ).toContain( '"Request consult"' );
		expect( saved.content.raw ).toContain( '"action":"reset"' );
	} );

	test( 'field formula diagnostics follow document order and never block publishing', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'E2E Formula Diagnostics Form',
		} );
		await waitForFormsEditorReady( page );

		const ids = await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			const source = createBlock( 'pwforms/textfield', {
				label: 'Source',
			} );
			const current = createBlock( 'pwforms/textfield', {
				label: 'Current',
			} );
			const later = createBlock( 'pwforms/textfield', {
				label: 'Later',
			} );
			const formPage = createBlock( 'pwforms/page', {}, [
				source,
				current,
				later,
			] );
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			dispatch.resetBlocks( [ formPage ] );
			dispatch.selectBlock( current.clientId );
			return {
				page: formPage.clientId,
				source: source.clientId,
				current: current.clientId,
				later: later.clientId,
			};
		} );

		await editor.openDocumentSettingsSidebar();
		const sidebar = page.getByRole( 'region', { name: 'Editor settings' } );
		const defaultControl = sidebar.getByRole( 'textbox', {
			name: 'Default value',
			exact: true,
		} );
		await defaultControl.fill( '=%Later% + %Current% + %Missing%' );

		const diagnostics = sidebar.locator(
			'.pwforms-formula-control__diagnostic'
		);
		await expect( diagnostics ).toContainText( [
			'formula_forward_reference',
			'formula_self_reference',
			'formula_unknown_variable',
		] );

		// Moving the referenced block before the calculated field immediately
		// removes only the forward-reference warning; source remains unchanged.
		await page.evaluate( ( blockIds ) => {
			const select = window.wp.data.select( 'core/block-editor' );
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			const formPage = select.getBlock( blockIds.page );
			const byId = new Map(
				formPage.innerBlocks.map( ( block ) => [
					block.clientId,
					block,
				] )
			);
			dispatch.replaceInnerBlocks(
				blockIds.page,
				[
					byId.get( blockIds.source ),
					byId.get( blockIds.later ),
					byId.get( blockIds.current ),
				],
				false
			);
			dispatch.selectBlock( blockIds.current );
		}, ids );
		await expect(
			diagnostics.filter( { hasText: 'formula_forward_reference' } )
		).toHaveCount( 0 );
		await expect(
			diagnostics.filter( { hasText: 'formula_self_reference' } )
		).toHaveCount( 1 );
		await expect(
			diagnostics.filter( { hasText: 'formula_unknown_variable' } )
		).toHaveCount( 1 );
		await expect( defaultControl ).toHaveValue(
			'=%Later% + %Current% + %Missing%'
		);

		// Static-limit warnings are author guidance only and remain publishable.
		const overLimit = Array.from( { length: 101 }, () => '%Source%' ).join(
			''
		);
		const canonicalOverLimit = Array.from(
			{ length: 101 },
			() => '%source%'
		).join( '' );
		await defaultControl.fill( overLimit );
		await expect( diagnostics ).toContainText(
			'formula_too_many_segments'
		);
		await expect(
			page.getByRole( 'button', { name: /Publish/ } ).first()
		).toBeEnabled();

		await editor.publishPost();
		const formId = Number(
			new URL( page.url() ).searchParams.get( 'post' )
		);
		const saved = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ formId }`,
			params: { context: 'edit' },
		} );
		expect( saved.status ).toBe( 'publish' );
		expect( saved.content.raw ).toContain( canonicalOverLimit );
	} );

	test( 'opens, edits, and serializes representative legacy page and submit markup without recovery', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'draft',
			title: 'Legacy Editor Form',
			content:
				'<!-- wp:pwforms/page {"pageIndex":0,"pageKey":"legacy-page","branchingRules":[]} -->' +
				'<!-- wp:pwforms/textfield {"fieldKey":"legacy_name","label":"Legacy name"} /-->' +
				'<!-- wp:pwforms/submit-button {"label":"Legacy send","align":"right"} /-->' +
				'<!-- /wp:pwforms/page -->',
		} );

		await admin.editPost( form.id );
		await waitForFormsEditorReady( page );
		await expect( page.getByText( 'Attempt Block Recovery' ) ).toHaveCount(
			0
		);

		const loaded = await page.evaluate( () => {
			const select = window.wp.data.select( 'core/block-editor' );
			const [ formPage ] = select.getBlocks();
			const legacySubmit = formPage.innerBlocks.find(
				( block ) => block.name === 'pwforms/submit-button'
			);

			return {
				page: formPage.name,
				innerBlocks: formPage.innerBlocks.map(
					( block ) => block.name
				),
				label: legacySubmit.attributes.label,
				isInsertable: select.canInsertBlockType(
					'pwforms/submit-button',
					formPage.clientId
				),
			};
		} );

		expect( loaded.page ).toBe( 'pwforms/page' );
		expect( loaded.innerBlocks ).toEqual( [
			'pwforms/textfield',
			'pwforms/submit-button',
		] );
		expect( loaded.label ).toBe( 'Legacy send' );
		expect( loaded.isInsertable ).toBe( false );

		const legacyLabel = editor.canvas.locator(
			'.pwforms-submit-editor [contenteditable="true"]'
		);
		await expect( legacyLabel ).toHaveText( 'Legacy send' );
		await legacyLabel.fill( 'Updated legacy send' );
		await expect
			.poll( () =>
				page.evaluate(
					() =>
						window.wp.data
							.select( 'core/block-editor' )
							.getBlocks()[ 0 ]
							.innerBlocks.find(
								( block ) =>
									block.name === 'pwforms/submit-button'
							).attributes.label
				)
			)
			.toBe( 'Updated legacy send' );

		await editor.saveDraft();
		const saved = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ form.id }`,
			params: { context: 'edit' },
		} );
		expect( saved.content.raw ).toContain( '<!-- wp:pwforms/page' );
		expect( saved.content.raw ).toContain( '"fieldKey":"legacy_name"' );
		expect( saved.content.raw ).toContain(
			'"label":"Updated legacy send"'
		);
		expect( saved.content.raw ).not.toContain( '"align":"right"' );
	} );

	test( 'button action is a segmented ToggleGroupControl (W-D point 15)', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'E2E Button Action Form',
		} );
		await waitForFormsEditorReady( page );

		// Seed a Buttons block with one button (default action: submit).
		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			window.wp.data.dispatch( 'core/block-editor' ).resetBlocks( [
				createBlock( 'pwforms/buttons', {}, [
					createBlock( 'pwforms/button', {
						text: 'Send',
						action: 'submit',
					} ),
				] ),
			] );
		} );

		// Select the inner button block so its Inspector renders.
		const buttonClientId = await page.evaluate( () => {
			const blocks = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks();
			const buttons = blocks.find(
				( block ) => block.name === 'pwforms/buttons'
			);
			const button = buttons.innerBlocks[ 0 ];
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( button.clientId );
			return button.clientId;
		} );

		await editor.openDocumentSettingsSidebar();

		// The Action control is a ToggleGroupControl (radiogroup) with the four
		// actions as segmented options — NOT a SelectControl, and no stray icon.
		const actionGroup = page.getByRole( 'radiogroup', { name: 'Action' } );
		await expect( actionGroup ).toBeVisible();
		for ( const name of [ 'Submit', 'Reset', 'Next', 'Previous' ] ) {
			await expect(
				actionGroup.getByRole( 'radio', { name, exact: true } )
			).toBeVisible();
		}
		// The legacy SelectControl-based action picker is gone from the inspector.
		await expect(
			page.locator( '.pwforms-button-editor__action-icon' )
		).toHaveCount( 0 );

		// Capture the segmented control for visual review (W-D).
		fs.mkdirSync( WD_ARTIFACT_DIR, { recursive: true } );
		await actionGroup.screenshot( {
			path: path.join( WD_ARTIFACT_DIR, 'button-action-toggle.png' ),
		} );

		// Exercise the control: choose "Next" and assert the attribute is written.
		await actionGroup
			.getByRole( 'radio', { name: 'Next', exact: true } )
			.click();
		await expect
			.poll( async () =>
				page.evaluate(
					( clientId ) =>
						window.wp.data
							.select( 'core/block-editor' )
							.getBlockAttributes( clientId ).action,
					buttonClientId
				)
			)
			.toBe( 'next' );

		// And "Previous", proving each option writes through.
		await actionGroup
			.getByRole( 'radio', { name: 'Previous', exact: true } )
			.click();
		await expect
			.poll( async () =>
				page.evaluate(
					( clientId ) =>
						window.wp.data
							.select( 'core/block-editor' )
							.getBlockAttributes( clientId ).action,
					buttonClientId
				)
			)
			.toBe( 'previous' );
	} );

	test( 'the Form Buttons parent panel stays synchronized with its child blocks', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'E2E Form Buttons Panel',
		} );
		await waitForFormsEditorReady( page );

		await page.waitForFunction( () => {
			const firstPage = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.find( ( block ) => block.name === 'pwforms/page' );
			return firstPage?.innerBlocks.some(
				( block ) =>
					block.name === 'pwforms/buttons' &&
					block.innerBlocks.length === 1
			);
		} );

		let buttonsClientId = await page.evaluate( () => {
			const firstPage = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.find( ( block ) => block.name === 'pwforms/page' );
			const buttons = firstPage.innerBlocks.find(
				( block ) => block.name === 'pwforms/buttons'
			);
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( buttons.clientId );
			return buttons.clientId;
		} );

		const actions = () =>
			page.evaluate( ( clientId ) => {
				const buttons = window.wp.data
					.select( 'core/block-editor' )
					.getBlock( clientId );
				return buttons.innerBlocks.map(
					( block ) => block.attributes.action
				);
			}, buttonsClientId );

		expect( await actions() ).toEqual( [ 'submit' ] );
		await editor.openDocumentSettingsSidebar();

		const sidebar = page.getByRole( 'region', {
			name: 'Editor settings',
		} );
		const panelToggle = sidebar.getByRole( 'button', {
			name: 'Buttons',
			exact: true,
		} );
		await expect( panelToggle ).toBeVisible();
		if (
			'false' === ( await panelToggle.getAttribute( 'aria-expanded' ) )
		) {
			await panelToggle.click();
		}

		const previousGroup = sidebar.getByRole( 'group', {
			name: 'Previous',
		} );
		await previousGroup
			.getByRole( 'checkbox', { name: 'Previous button' } )
			.click();
		await expect.poll( actions ).toEqual( [ 'submit', 'previous' ] );

		await previousGroup
			.getByRole( 'textbox', { name: 'Label' } )
			.fill( 'Back' );
		await expect
			.poll( () =>
				page.evaluate( ( clientId ) => {
					const buttons = window.wp.data
						.select( 'core/block-editor' )
						.getBlock( clientId );
					return buttons.innerBlocks.find(
						( block ) => block.attributes.action === 'previous'
					)?.attributes.text;
				}, buttonsClientId )
			)
			.toBe( 'Back' );
		await expect(
			editor.canvas.getByText( 'Back', { exact: true } )
		).toBeVisible();

		const duplicateClientId = await page.evaluate( ( clientId ) => {
			const select = window.wp.data.select( 'core/block-editor' );
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			const buttons = select.getBlock( clientId );
			const previous = buttons.innerBlocks.find(
				( block ) => block.attributes.action === 'previous'
			);
			const duplicate = window.wp.blocks.createBlock( 'pwforms/button', {
				...previous.attributes,
			} );
			dispatch.insertBlock(
				duplicate,
				buttons.innerBlocks.length,
				clientId,
				false
			);
			return duplicate.clientId;
		}, buttonsClientId );

		await expect(
			previousGroup.getByRole( 'checkbox', {
				name: 'Previous button 1',
			} )
		).toBeVisible();
		await expect(
			previousGroup.getByRole( 'checkbox', {
				name: 'Previous button 2',
			} )
		).toBeVisible();

		await page.evaluate( ( clientId ) => {
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( clientId );
		}, duplicateClientId );
		const actionGroup = sidebar.getByRole( 'radiogroup', {
			name: 'Action',
		} );
		await actionGroup
			.getByRole( 'radio', { name: 'Next', exact: true } )
			.click();
		await expect
			.poll( () =>
				page.evaluate(
					( clientId ) =>
						window.wp.data
							.select( 'core/block-editor' )
							.getBlockAttributes( clientId ).action,
					duplicateClientId
				)
			)
			.toBe( 'next' );

		await page.evaluate( ( clientId ) => {
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( clientId );
		}, buttonsClientId );
		await expect(
			sidebar.getByRole( 'checkbox', { name: 'Next button' } )
		).toBeChecked();
		await previousGroup
			.getByRole( 'checkbox', { name: 'Previous button' } )
			.click();
		await expect.poll( actions ).toEqual( [ 'submit', 'next' ] );

		await sidebar.getByRole( 'checkbox', { name: 'Next button' } ).click();
		await sidebar
			.getByRole( 'checkbox', { name: 'Submit button' } )
			.click();
		await expect.poll( actions ).toEqual( [] );
		await editor.saveDraft();
		await page.reload();
		await waitForFormsEditorReady( page );
		buttonsClientId = await page.evaluate( () => {
			const firstPage = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.find( ( block ) => block.name === 'pwforms/page' );
			const buttons = firstPage.innerBlocks.find(
				( block ) => block.name === 'pwforms/buttons'
			);
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( buttons.clientId );
			return buttons.clientId;
		} );
		await editor.openDocumentSettingsSidebar();
		if (
			'false' === ( await panelToggle.getAttribute( 'aria-expanded' ) )
		) {
			await panelToggle.click();
		}
		await expect.poll( actions ).toEqual( [] );

		const resetGroup = sidebar.getByRole( 'group', { name: 'Reset' } );
		await expect(
			resetGroup.getByRole( 'textbox', { name: 'Label' } )
		).toBeDisabled();
		await resetGroup
			.getByRole( 'checkbox', { name: 'Reset button' } )
			.click();
		await expect.poll( actions ).toEqual( [ 'reset' ] );
		const freshReset = await page.evaluate( ( clientId ) => {
			const reset = window.wp.data
				.select( 'core/block-editor' )
				.getBlock( clientId ).innerBlocks[ 0 ];
			return reset.attributes;
		}, buttonsClientId );
		expect( freshReset.text ).toBe( 'Reset' );
		expect( freshReset.className ).toBeUndefined();
		expect( freshReset.style ).toBeUndefined();

		await editor.saveDraft();
		await page.reload();
		await waitForFormsEditorReady( page );
		buttonsClientId = await page.evaluate( () => {
			const firstPage = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.find( ( block ) => block.name === 'pwforms/page' );
			return firstPage.innerBlocks.find(
				( block ) => block.name === 'pwforms/buttons'
			).clientId;
		} );
		await expect.poll( actions ).toEqual( [ 'reset' ] );

		await page.evaluate( ( clientId ) => {
			const reset = window.wp.data
				.select( 'core/block-editor' )
				.getBlock( clientId ).innerBlocks[ 0 ];
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( reset.clientId );
		}, buttonsClientId );
		await editor.openDocumentSettingsSidebar();
		await expect(
			sidebar.getByRole( 'radiogroup', { name: 'Action' } )
		).toBeVisible();
		await expect(
			sidebar.getByRole( 'button', { name: 'Buttons', exact: true } )
		).toHaveCount( 0 );
	} );

	test( 'loads the corrected editor stylesheet (build/editor/index.css)', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'E2E Editor Styles Form',
		} );
		await waitForFormsEditorReady( page );

		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			window.wp.data.dispatch( 'core/block-editor' ).resetBlocks( [
				createBlock( 'pwforms/textfield', {
					fieldKey: 'name',
					label: 'Name',
				} ),
			] );
		} );

		// W5 fixes the editor enqueue: the stylesheet link must point at the
		// emitted build/editor/index.css, never the old non-existent
		// build/editor/style-index.css. (In-canvas preview styling via
		// editorStyle is W6's block.json wiring, not W5.)
		const editorStylesheets = await page.evaluate( () =>
			Array.from(
				document.querySelectorAll( 'link[rel="stylesheet"]' )
			).map( ( link ) => link.href )
		);

		expect(
			editorStylesheets.some( ( href ) =>
				href.includes( 'build/editor/index.css' )
			)
		).toBe( true );
		expect(
			editorStylesheets.some( ( href ) =>
				href.includes( 'build/editor/style-index.css' )
			)
		).toBe( false );

		// The field block renders in canvas with its documented BEM control class.
		await expect(
			editor.canvas.locator( '.pwforms-field__control' ).first()
		).toBeVisible();
	} );

	test( 'field blocks are not insertable on a normal post but are inside the form editor (containment)', async ( {
		admin,
		page,
	} ) => {
		// A normal post: the editor-context scoping filter must hide the fields.
		await admin.createNewPost( { title: 'E2E Normal Post' } );
		await waitForFormsEditorReady( page );

		const onNormalPost = await page.evaluate( () => {
			const select = window.wp.data.select( 'core/block-editor' );
			return {
				textfield: select.canInsertBlockType( 'pwforms/textfield' ),
				dropdown: select.canInsertBlockType( 'pwforms/dropdown' ),
				buttons: select.canInsertBlockType( 'pwforms/buttons' ),
			};
		} );

		expect( onNormalPost.textfield ).toBe( false );
		expect( onNormalPost.dropdown ).toBe( false );
		expect( onNormalPost.buttons ).toBe( false );

		// The form CPT editor: fields now declare ancestor pwforms/page, so they
		// insert INSIDE a page (not at the document root). The default template
		// already seeds one page, so query insertability against it.
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'E2E Ancestor Form',
		} );
		await waitForFormsEditorReady( page );
		await page.waitForFunction( () =>
			window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.some( ( block ) => block.name === 'pwforms/page' )
		);

		const inFormEditor = await page.evaluate( () => {
			const select = window.wp.data.select( 'core/block-editor' );
			const pageClientId = select
				.getBlocks()
				.find( ( block ) => block.name === 'pwforms/page' ).clientId;
			return {
				// Inside a page: fields + buttons are insertable.
				textfieldInPage: select.canInsertBlockType(
					'pwforms/textfield',
					pageClientId
				),
				dropdownInPage: select.canInsertBlockType(
					'pwforms/dropdown',
					pageClientId
				),
				buttonsInPage: select.canInsertBlockType(
					'pwforms/buttons',
					pageClientId
				),
				// At the document root: fields are NOT insertable (ancestor
				// enforcement), but the page container IS.
				textfieldAtRoot:
					select.canInsertBlockType( 'pwforms/textfield' ),
				pageAtRoot: select.canInsertBlockType( 'pwforms/page' ),
			};
		} );

		expect( inFormEditor.textfieldInPage ).toBe( true );
		expect( inFormEditor.dropdownInPage ).toBe( true );
		expect( inFormEditor.buttonsInPage ).toBe( true );
		expect( inFormEditor.textfieldAtRoot ).toBe( false );
		expect( inFormEditor.pageAtRoot ).toBe( true );
	} );

	test( 'transforms a textfield into a textarea in the canvas, carrying shared attributes', async ( {
		admin,
		page,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'E2E Transform Form',
		} );
		await waitForFormsEditorReady( page );

		const result = await page.evaluate( () => {
			const { createBlock, switchToBlockType } = window.wp.blocks;
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			const select = window.wp.data.select( 'core/block-editor' );

			const textfield = createBlock( 'pwforms/textfield', {
				fieldKey: 'subject',
				label: 'Subject',
				validationRules: [
					{
						id: '00000000-0000-4000-8000-000000000001',
						type: 'required',
						parameters: {},
						messageMode: 'default',
						message: '',
					},
				],
			} );
			dispatch.resetBlocks( [ textfield ] );

			const [ original ] = select.getBlocks();
			const transformed = switchToBlockType(
				original,
				'pwforms/textarea'
			);

			return {
				name: transformed?.[ 0 ]?.name,
				attributes: transformed?.[ 0 ]?.attributes,
			};
		} );

		expect( result.name ).toBe( 'pwforms/textarea' );
		expect( result.attributes.fieldKey ).toBe( 'subject' );
		expect( result.attributes.label ).toBe( 'Subject' );
		expect( result.attributes.validationRules ).toEqual( [
			expect.objectContaining( { type: 'required', parameters: {} } ),
		] );
	} );

	test( 'field Settings own defaults while the options table edits Label/Value rows (W-C 12a)', async ( {
		admin,
		editor,
		page,
	} ) => {
		fs.mkdirSync( WC_ARTIFACT_DIR, { recursive: true } );

		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'E2E Options Table Form',
		} );
		await waitForFormsEditorReady( page );

		// Seed a radio block with three options and select it.
		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			const radio = createBlock( 'pwforms/radio-buttons', {
				label: 'Plan',
				options: [
					{ value: 'free', label: 'Free' },
					{ value: 'pro', label: 'Pro' },
					{ value: 'team', label: 'Team' },
				],
			} );
			dispatch.resetBlocks( [ radio ] );
			dispatch.selectBlock( radio.clientId );
		} );

		await editor.openDocumentSettingsSidebar();

		const sidebar = page.getByRole( 'region', {
			name: 'Editor settings',
		} );
		const panelToggles = sidebar.locator(
			'.components-panel__body-toggle'
		);
		await expect( panelToggles.first() ).toContainText( 'Settings' );
		await expect( panelToggles.first() ).toHaveAttribute(
			'aria-expanded',
			'true'
		);
		const optionsPanel = sidebar.locator(
			'.components-panel__body-toggle',
			{ hasText: 'Options' }
		);
		await expect( optionsPanel ).toBeVisible();
		if (
			'false' === ( await optionsPanel.getAttribute( 'aria-expanded' ) )
		) {
			await optionsPanel.click();
		}

		// A tidy option-definition table replaces the old stacked Cards.
		const table = sidebar.locator( '.pwforms-options-table' );
		await expect( table ).toBeVisible();
		await expect(
			page.locator( '.components-card.pwforms-field-editor__options' )
		).toHaveCount( 0 );

		// Defaults are no longer duplicated in the option-definition table.
		const head = table.locator( '.pwforms-options-table__head' );
		await expect( head ).toContainText( 'Label' );
		await expect( head ).toContainText( 'Value' );
		await expect( head ).not.toContainText( 'Default' );

		// Three rows for three options.
		await expect(
			table.locator( '.pwforms-options-table__row' )
		).toHaveCount( 3 );

		// Single-select default lives in Settings as one always-visible selector.
		await expect(
			table.locator( '.pwforms-options-table__radio' )
		).toHaveCount( 0 );
		const defaultSelect = sidebar.getByRole( 'combobox', {
			name: 'Default value',
			exact: true,
		} );
		await expect( defaultSelect ).toBeVisible();
		// Technical default selection belongs only in the inspector. Canvas
		// controls are an inert visual preview and are excluded from the
		// accessibility tree, while visitor-visible option text stays visible.
		await expect( editor.canvas.getByRole( 'radio' ) ).toHaveCount( 0 );
		await expect(
			editor.canvas.getByText( 'Pro', { exact: true } )
		).toBeVisible();

		// SCREENSHOT the clean table editor for human review.
		await sidebar.screenshot( {
			path: path.join( WC_ARTIFACT_DIR, 'options-table-editor.png' ),
		} );

		const blockAttr = ( prop ) =>
			page.evaluate(
				( p ) =>
					window.wp.data
						.select( 'core/block-editor' )
						.getBlocks()[ 0 ].attributes[ p ],
				prop
			);
		const optionValues = async () =>
			( await blockAttr( 'options' ) ).map( ( o ) => o.value );
		const optionCount = async () => ( await blockAttr( 'options' ) ).length;

		expect( await optionCount() ).toBe( 3 );

		// SET DEFAULT: selecting the second option sets option mode and value.
		await defaultSelect.selectOption( { label: 'Pro' } );
		await expect.poll( () => blockAttr( 'defaultValue' ) ).toBe( 'pro' );
		await expect.poll( () => blockAttr( 'defaultMode' ) ).toBe( 'option' );

		// The selector exposes an explicit way back to no default.
		await defaultSelect.selectOption( { label: 'No default' } );
		await expect.poll( () => blockAttr( 'defaultValue' ) ).toBe( '' );

		// Custom keeps the selector visible and reveals formula authoring without
		// replacing the normal radio presentation on the canvas.
		await defaultSelect.selectOption( { label: 'Custom' } );
		await sidebar
			.getByRole( 'textbox', { name: 'Custom default value' } )
			.fill( '=(%price% > 10)' );
		await expect.poll( () => blockAttr( 'defaultMode' ) ).toBe( 'custom' );
		await expect
			.poll( () => blockAttr( 'defaultValue' ) )
			.toBe( '=(%price% > 10)' );
		await expect(
			editor.canvas.getByText( '=(%price% > 10)', { exact: true } )
		).toHaveCount( 0 );

		// REORDER: move the first row down; values swap order.
		await table
			.locator( '.pwforms-options-table__row' )
			.first()
			.getByRole( 'button', { name: 'Move down' } )
			.click();
		await expect.poll( optionValues ).toEqual( [ 'pro', 'free', 'team' ] );

		// ADD: append a fourth option.
		await sidebar.getByRole( 'button', { name: 'Add option' } ).click();
		await expect.poll( optionCount ).toBe( 4 );

		// REMOVE: drop one back to three.
		await table
			.locator( '.pwforms-options-table__row' )
			.first()
			.getByRole( 'button', { name: 'Remove option' } )
			.click();
		await expect.poll( optionCount ).toBe( 3 );

		// EDIT: change the first row's Value field.
		await table
			.getByLabel( 'Option value', { exact: true } )
			.first()
			.fill( 'starter' );
		await expect
			.poll( async () => ( await blockAttr( 'options' ) )[ 0 ].value )
			.toBe( 'starter' );
	} );

	test( 'multiple-checkboxes allows multiple checkbox defaults; dropdown has the showPlaceholder toggle (W-C 12a/13)', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'E2E Choice Defaults Form',
		} );
		await waitForFormsEditorReady( page );

		// Multiple checkboxes: Settings has a checkbox per option, so more than
		// one can be set at once.
		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			const block = createBlock( 'pwforms/multiple-checkboxes', {
				label: 'Topics',
				options: [
					{ value: 'a', label: 'Alpha', defaultChecked: false },
					{ value: 'b', label: 'Beta', defaultChecked: false },
				],
			} );
			dispatch.resetBlocks( [ block ] );
			dispatch.selectBlock( block.clientId );
		} );

		await editor.openDocumentSettingsSidebar();
		const sidebar = page.getByRole( 'region', {
			name: 'Editor settings',
		} );
		const cbPanel = sidebar.locator( '.components-panel__body-toggle', {
			hasText: 'Settings',
		} );
		if ( 'false' === ( await cbPanel.getAttribute( 'aria-expanded' ) ) ) {
			await cbPanel.click();
		}

		const cbTable = sidebar.locator( '.pwforms-options-table' );
		// No single-select defaults remain in the Options table.
		await expect(
			cbTable.locator( '.pwforms-options-table__radio' )
		).toHaveCount( 0 );
		const defaultCheckboxes = sidebar.getByRole( 'checkbox', {
			name: /^Default:/,
		} );
		await expect( defaultCheckboxes ).toHaveCount( 2 );

		// Check BOTH defaults — multiple defaults are allowed for checkboxes.
		await defaultCheckboxes.nth( 0 ).check();
		await defaultCheckboxes.nth( 1 ).check();
		await expect
			.poll( () =>
				page.evaluate(
					() =>
						window.wp.data
							.select( 'core/block-editor' )
							.getBlocks()[ 0 ]
							.attributes.options.filter(
								( o ) => o.defaultChecked
							).length
				)
			)
			.toBe( 2 );

		// Dropdown: a "Show placeholder option" toggle exists, independent of
		// the default value.
		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			const block = createBlock( 'pwforms/dropdown', {
				label: 'Country',
				options: [
					{ value: 'ch', label: 'Switzerland' },
					{ value: 'de', label: 'Germany' },
				],
			} );
			dispatch.resetBlocks( [ block ] );
			dispatch.selectBlock( block.clientId );
		} );

		const placeholderToggle = sidebar.getByRole( 'checkbox', {
			name: 'Show placeholder option',
		} );
		await expect( placeholderToggle ).toBeVisible();
		await expect( placeholderToggle ).toBeChecked();

		// Turning it off persists showPlaceholder=false.
		await placeholderToggle.uncheck();
		await expect
			.poll( () =>
				page.evaluate(
					() =>
						window.wp.data
							.select( 'core/block-editor' )
							.getBlocks()[ 0 ].attributes.showPlaceholder
				)
			)
			.toBe( false );
	} );

	test( 'the empty form embed shows the Placeholder picker and persists the selected formId', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		// Seed a published form to embed.
		const seeded = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/pwforms_form',
			params: {
				title: 'E2E Embed Target',
				status: 'publish',
				content:
					'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			},
		} );

		await admin.createNewPost( { title: 'E2E Embed Host' } );
		await page.waitForFunction(
			() =>
				window.wp?.blocks?.getBlockType( 'pwforms/form' ) &&
				window.wp?.data?.select( 'core/block-editor' )
		);

		await editor.insertBlock( { name: 'pwforms/form' } );

		// The empty embed renders the core Placeholder picker in the canvas.
		await expect(
			editor.canvas.locator( '.components-placeholder' ).first()
		).toBeVisible();

		// Select the seeded form and assert the attribute persists.
		const persistedFormId = await page.evaluate( ( formId ) => {
			const select = window.wp.data.select( 'core/block-editor' );
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			const block = select
				.getBlocks()
				.find( ( candidate ) => candidate.name === 'pwforms/form' );

			dispatch.updateBlockAttributes( block.clientId, { formId } );

			return select.getBlockAttributes( block.clientId ).formId;
		}, seeded.id );

		expect( persistedFormId ).toBe( seeded.id );
	} );

	test( 'a field control in the canvas has non-default computed styling (editorStyle reaches the canvas)', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'E2E Canvas Styling Form',
		} );
		await waitForFormsEditorReady( page );

		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			window.wp.data.dispatch( 'core/block-editor' ).resetBlocks( [
				createBlock( 'pwforms/textfield', {
					fieldKey: 'styled',
					label: 'Styled',
				} ),
			] );
		} );

		const control = editor.canvas
			.locator( '.pwforms-field__control' )
			.first();
		await expect( control ).toBeVisible();

		// The editor stylesheet (build/editor/index.css) sets the control to full
		// width with a token-driven min-height (`--pwforms-control-min-height`, the
		// same 44px baseline as the front end so the canvas is WYSIWYG). An unstyled
		// <input> would not. This proves the editorStyle handle was injected into
		// the canvas iframe.
		const computed = await control.evaluate( ( node ) => {
			const style =
				node.ownerDocument.defaultView.getComputedStyle( node );
			return {
				width: node.getBoundingClientRect().width,
				minHeight: parseFloat( style.minHeight ),
				parentWidth: node
					.closest( '.pwforms-field' )
					.getBoundingClientRect().width,
			};
		} );

		// 2.75rem == 44px, the shared control min-height token.
		expect( computed.minHeight ).toBeGreaterThanOrEqual( 40 );
		expect( computed.width ).toBeGreaterThan( 100 );
	} );

	// W-A: page authoring simplification (UX overhaul points 1 & 2).
	test( 'W-A: the default page shows H2 + fields + an empty paragraph + buttons, a second page seeds the same shape, and the page Inspector is minimal', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		fs.mkdirSync( WA_ARTIFACT_DIR, { recursive: true } );

		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'E2E W-A Page Authoring',
		} );
		await waitForFormsEditorReady( page );

		// The CPT default template seeds one pwforms/page. Read back the editor
		// block tree to prove the page content shape: an H2 heading FIRST, the
		// starter fields, an empty paragraph BETWEEN the fields and the buttons,
		// then the pwforms/buttons (submit).
		await page.waitForFunction( () =>
			window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.some( ( block ) => block.name === 'pwforms/page' )
		);

		const shape = await page.evaluate( () => {
			const blocks = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks();
			const pageBlock = blocks.find(
				( block ) => block.name === 'pwforms/page'
			);
			const inner = pageBlock.innerBlocks.map( ( block ) => ( {
				name: block.name,
				level: block.attributes.level,
				attributes: block.attributes,
			} ) );
			const starters = inner.filter( ( block ) =>
				[ 'pwforms/textfield', 'pwforms/textarea' ].includes(
					block.name
				)
			);
			const blocksStore = window.wp.data.select( 'core/blocks' );
			const email = starters.find(
				( block ) => block.attributes.label === 'Email'
			);
			const phone = starters.find(
				( block ) => block.attributes.label === 'Phone'
			);
			return {
				firstName: inner[ 0 ]?.name,
				firstLevel: inner[ 0 ]?.level,
				lastName: inner[ inner.length - 1 ]?.name,
				hasParagraph: inner.some(
					( block ) => block.name === 'core/paragraph'
				),
				// Index of the empty paragraph vs the buttons block: the paragraph
				// must sit BEFORE the buttons (it is the "add a control" point).
				paragraphIndex: inner.findIndex(
					( block ) => block.name === 'core/paragraph'
				),
				buttonsIndex: inner.findIndex(
					( block ) => block.name === 'pwforms/buttons'
				),
				fieldCount: inner.filter( ( block ) =>
					block.name.startsWith( 'pwforms/' )
				).length,
				starterAttributes: starters.map(
					( block ) => block.attributes
				),
				emailVariation: blocksStore.getActiveBlockVariation(
					'pwforms/textfield',
					email.attributes
				)?.name,
				phoneVariation: blocksStore.getActiveBlockVariation(
					'pwforms/textfield',
					phone.attributes
				)?.name,
				buttonActions:
					pageBlock.innerBlocks
						.find( ( block ) => block.name === 'pwforms/buttons' )
						?.innerBlocks.map(
							( block ) => block.attributes.action
						) || [],
			};
		} );

		expect( shape.firstName ).toBe( 'core/heading' );
		expect( shape.firstLevel ).toBe( 2 );
		expect( shape.hasParagraph ).toBe( true );
		expect( shape.paragraphIndex ).toBeGreaterThan( 0 );
		expect( shape.paragraphIndex ).toBeLessThan( shape.buttonsIndex );
		expect( shape.lastName ).toBe( 'pwforms/buttons' );
		// Five starter fields + the buttons block.
		expect( shape.fieldCount ).toBeGreaterThanOrEqual( 6 );
		expect(
			shape.starterAttributes.every(
				( attributes ) =>
					typeof attributes.fieldKey === 'string' &&
					attributes.fieldKey.length > 0
			)
		).toBe( true );
		expect(
			shape.starterAttributes.find(
				( attributes ) => attributes.label === 'Email'
			).inputType
		).toBe( 'email' );
		expect(
			shape.starterAttributes.find(
				( attributes ) => attributes.label === 'Phone'
			).inputType
		).toBe( 'tel' );
		expect( shape.emailVariation ).toBe( 'email' );
		expect( shape.phoneVariation ).toBe( 'tel' );
		expect( shape.buttonActions ).toEqual( [ 'submit' ] );

		// The default page is rendered in the editor canvas: assert the H2, an
		// input, a paragraph affordance and a submit button are all present.
		const pageCanvas = editor.canvas
			.locator( '.pwforms-page-editor' )
			.first();
		await expect( pageCanvas ).toBeVisible();
		await expect( pageCanvas.locator( 'h2' ).first() ).toBeVisible();
		await expect(
			pageCanvas.locator( '.pwforms-field__control' ).first()
		).toBeVisible();
		await expect( pageCanvas.locator( 'p' ).first() ).toBeVisible();
		await expect(
			pageCanvas
				.locator(
					'[data-pwforms-action="submit"], .pwforms-submit__button'
				)
				.first()
		).toBeVisible();

		// Screenshot the simplified page in the editor canvas for visual proof. The
		// element screenshot captures the whole .pwforms-page-editor box: H2 title,
		// the five fields, the empty paragraph affordance, and the submit buttons.
		await pageCanvas
			.locator(
				'[data-pwforms-action="submit"], .pwforms-submit__button'
			)
			.first()
			.scrollIntoViewIfNeeded();
		await pageCanvas.screenshot( {
			path: path.join( WA_ARTIFACT_DIR, 'default-page-canvas.png' ),
		} );

		await editor.saveDraft();
		const formId = Number(
			new URL( page.url() ).searchParams.get( 'post' )
		);
		const savedStarter = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ formId }`,
			params: { context: 'edit' },
		} );
		expect( savedStarter.content.raw ).toContain(
			'"fieldKey":"email"'
		);
		expect( savedStarter.content.raw ).toContain(
			'"fieldKey":"phone"'
		);
		expect( savedStarter.content.raw ).toContain(
			'"label":"Email","inputType":"email"'
		);
		expect( savedStarter.content.raw ).toContain(
			'"label":"Phone","inputType":"tel"'
		);

		// Insert a SECOND pwforms/page. The InnerBlocks template is applied by the
		// block's edit() on mount, not synchronously at createBlock time, so insert
		// the block, remember its clientId, then wait for the editor to seed the
		// template before reading the shape.
		const secondClientId = await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			const second = createBlock( 'pwforms/page', { pageIndex: 1 } );
			dispatch.insertBlock( second );
			return second.clientId;
		} );

		await page.waitForFunction( ( clientId ) => {
			const block = window.wp.data
				.select( 'core/block-editor' )
				.getBlock( clientId );
			return block && block.innerBlocks.length > 0;
		}, secondClientId );

		const secondPageShape = await page.evaluate( ( clientId ) => {
			const select = window.wp.data.select( 'core/block-editor' );
			const inserted = select.getBlock( clientId );
			const firstPage = select
				.getBlocks()
				.find( ( block ) => block.name === 'pwforms/page' );
			const inner = inserted.innerBlocks.map( ( block ) => ( {
				name: block.name,
				level: block.attributes.level,
			} ) );
			return {
				firstName: inner[ 0 ]?.name,
				firstLevel: inner[ 0 ]?.level,
				paragraphIndex: inner.findIndex(
					( block ) => block.name === 'core/paragraph'
				),
				buttonsIndex: inner.findIndex(
					( block ) => block.name === 'pwforms/buttons'
				),
				buttonActions:
					inserted.innerBlocks
						.find( ( block ) => block.name === 'pwforms/buttons' )
						?.innerBlocks.map(
							( block ) => block.attributes.action
						) || [],
				firstPageButtonActions:
					firstPage.innerBlocks
						.find( ( block ) => block.name === 'pwforms/buttons' )
						?.innerBlocks.map(
							( block ) => block.attributes.action
						) || [],
			};
		}, secondClientId );

		expect( secondPageShape.firstName ).toBe( 'core/heading' );
		expect( secondPageShape.firstLevel ).toBe( 2 );
		expect( secondPageShape.paragraphIndex ).toBeGreaterThan( -1 );
		expect( secondPageShape.paragraphIndex ).toBeLessThan(
			secondPageShape.buttonsIndex
		);
		expect( secondPageShape.buttonActions ).toEqual( [
			'previous',
			'next',
		] );
		expect( secondPageShape.firstPageButtonActions ).toEqual( [
			'submit',
		] );

		// Select the (first) page block and open the Inspector; it must NOT show
		// any of the removed title/description/button controls.
		await page.evaluate( () => {
			const pageBlock = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.find( ( block ) => block.name === 'pwforms/page' );
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( pageBlock.clientId );
		} );

		await editor.openDocumentSettingsSidebar();

		const sidebar = page.getByRole( 'region', {
			name: 'Editor settings',
		} );

		// Assert there are no labeled CONTROLS for the removed settings. Checking
		// for controls (textbox/checkbox) rather than substring-matching the panel
		// prose avoids false positives from the help copy (which mentions "page
		// title" only to explain the H2 is the title).
		for ( const removedTextbox of [
			'Page title',
			'Description',
			'Back button text',
			'Next button text',
			'Submit button text',
		] ) {
			await expect(
				sidebar.getByRole( 'textbox', { name: removedTextbox } )
			).toHaveCount( 0 );
		}
		for ( const removedToggle of [
			'Show Back button',
			'Show Next button',
		] ) {
			await expect(
				sidebar.getByRole( 'checkbox', { name: removedToggle } )
			).toHaveCount( 0 );
		}
	} );
} );
