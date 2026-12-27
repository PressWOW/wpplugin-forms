/**
 * PressWOW Forms multi-page (Phase 1) E2E tests.
 *
 * These tests prove the structural pieces: (1) a new form's default template
 * wraps the starter fields in a pwforms/page, (2) a single-page form still
 * submits + shows confirmation, (3) a two-page form renders both page wrappers
 * and the authored next/previous buttons with data-pwforms-action. Full Phase 2
 * page navigation + completion is covered in form-pagination.spec.js.
 *
 * @package PressWOW\Forms\Tests
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

async function cleanForms( requestUtils ) {
	await requestUtils.deleteAllPages();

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

	const submissions = await requestUtils.rest( {
		path: '/wp/v2/pwforms_submission',
		params: {
			context: 'edit',
			per_page: 100,
			status: 'publish,future,draft,pending,private,trash',
		},
	} );
	await Promise.all(
		submissions.map( ( submission ) =>
			requestUtils.rest( {
				method: 'DELETE',
				path: `/wp/v2/pwforms_submission/${ submission.id }`,
				params: { force: true },
			} )
		)
	);
}

test.describe( 'PressWOW Forms multi-page (Phase 1, non-breaking)', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await cleanForms( requestUtils );
	} );

	test( 'a new form default template wraps the starter fields in one page', async ( {
		admin,
		page,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Default Template Form',
		} );
		await page.waitForFunction(
			() =>
				window.wp?.blocks?.getBlockType( 'pwforms/page' ) &&
				window.wp?.data?.select( 'core/block-editor' )?.getBlocks()
					?.length
		);

		const rootBlocks = await page.evaluate( () =>
			window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.map( ( block ) => ( {
					name: block.name,
					inner: block.innerBlocks.map( ( child ) => child.name ),
					headingPlaceholder:
						block.innerBlocks[ 0 ]?.attributes?.placeholder || '',
				} ) )
		);

		// Exactly one root block — a pwforms/page — wrapping an H2 heading (the
		// visible page title), the starter fields, an empty paragraph (an "add a
		// control here" insertion point), then the submit buttons.
		expect( rootBlocks ).toHaveLength( 1 );
		expect( rootBlocks[ 0 ].name ).toBe( 'pwforms/page' );
		expect( rootBlocks[ 0 ].headingPlaceholder ).toBe( 'Form Page Title' );
		expect( rootBlocks[ 0 ].inner ).toEqual( [
			'core/heading',
			'pwforms/textfield',
			'pwforms/textfield',
			'pwforms/textfield',
			'pwforms/textfield',
			'pwforms/textarea',
			'core/paragraph',
			'pwforms/buttons',
		] );
	} );

	test( 'Form Page selection and insertion keep the heading selector stable', async ( {
		admin,
		editor,
		page,
	} ) => {
		const selectorWarnings = [];
		page.on( 'console', ( message ) => {
			if (
				message
					.text()
					.includes(
						'useSelect hook returns different values when called with the same state and parameters'
					)
			) {
				selectorWarnings.push( message.text() );
			}
		} );

		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Stable Form Page Heading Selector',
		} );
		await page.waitForFunction( () =>
			window.wp?.data
				?.select( 'core/block-editor' )
				?.getBlocks()
				?.some( ( block ) => block.name === 'pwforms/page' )
		);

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
		await expect(
			sidebar.getByRole( 'checkbox', {
				name: 'Heading',
				exact: true,
			} )
		).toBeChecked();

		await editor.insertBlock( { name: 'pwforms/page' } );
		await page.waitForFunction(
			() =>
				window.wp.data
					.select( 'core/block-editor' )
					.getBlocks()
					.filter( ( block ) => block.name === 'pwforms/page' )
					.length === 2
		);
		await page.evaluate( () => {
			const pageBlocks = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.filter( ( block ) => block.name === 'pwforms/page' );
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( pageBlocks[ 1 ].clientId );
		} );
		await expect(
			sidebar.getByRole( 'checkbox', {
				name: 'Heading',
				exact: true,
			} )
		).toBeChecked();

		expect( selectorWarnings ).toEqual( [] );
	} );

	test( 'the Form Page inspector manages only its first-child H2', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Managed Page Heading Form',
		} );
		await page.waitForFunction(
			() =>
				window.wp?.blocks?.getBlockType( 'pwforms/page' ) &&
				window.wp?.data
					?.select( 'core/block-editor' )
					?.getBlocks()
					?.some( ( block ) => block.name === 'pwforms/page' )
		);

		const selectPage = async () => {
			await page.evaluate( () => {
				const select = window.wp.data.select( 'core/block-editor' );
				const pageBlock = select
					.getBlocks()
					.find( ( block ) => block.name === 'pwforms/page' );
				window.wp.data
					.dispatch( 'core/block-editor' )
					.selectBlock( pageBlock.clientId );
			} );
		};

		await page.evaluate( () => {
			const select = window.wp.data.select( 'core/block-editor' );
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			const pageBlock = select
				.getBlocks()
				.find( ( block ) => block.name === 'pwforms/page' );
			const managedHeading = pageBlock.innerBlocks[ 0 ];
			dispatch.updateBlockAttributes( managedHeading.clientId, {
				content: 'Details',
			} );
			dispatch.insertBlock(
				window.wp.blocks.createBlock( 'core/heading', {
					level: 2,
					content: 'Ordinary heading',
				} ),
				pageBlock.innerBlocks.length,
				pageBlock.clientId,
				false
			);
		} );

		await selectPage();
		await editor.openDocumentSettingsSidebar();
		const sidebar = page.getByRole( 'region', {
			name: 'Editor settings',
		} );
		const headingCheckbox = sidebar.getByRole( 'checkbox', {
			name: 'Heading',
			exact: true,
		} );
		const headingText = sidebar.getByRole( 'textbox', {
			name: 'Text',
			exact: true,
		} );

		await expect( headingCheckbox ).toBeChecked();
		await expect( headingText ).toHaveValue( 'Details' );

		await page.evaluate( () => {
			const pageBlock = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.find( ( block ) => block.name === 'pwforms/page' );
			window.wp.data
				.dispatch( 'core/block-editor' )
				.updateBlockAttributes( pageBlock.innerBlocks[ 0 ].clientId, {
					content: 'From canvas',
				} );
		} );
		await expect( headingText ).toHaveValue( 'From canvas' );

		await headingText.fill( 'From sidebar' );
		await expect
			.poll( () =>
				page.evaluate( () => {
					const pageBlock = window.wp.data
						.select( 'core/block-editor' )
						.getBlocks()
						.find( ( block ) => block.name === 'pwforms/page' );
					return pageBlock.innerBlocks[ 0 ].attributes.content;
				} )
			)
			.toBe( 'From sidebar' );

		await headingCheckbox.uncheck();
		await expect( headingCheckbox ).not.toBeChecked();
		await expect( headingText ).toBeDisabled();

		const removedShape = await page.evaluate( () => {
			const pageBlock = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.find( ( block ) => block.name === 'pwforms/page' );
			return {
				firstName: pageBlock.innerBlocks[ 0 ]?.name,
				headings: pageBlock.innerBlocks
					.filter( ( block ) => block.name === 'core/heading' )
					.map( ( block ) => block.attributes.content ),
			};
		} );
		expect( removedShape.firstName ).not.toBe( 'core/heading' );
		expect( removedShape.headings ).toEqual( [ 'Ordinary heading' ] );

		await editor.saveDraft();
		await page.reload();
		await page.waitForFunction( () =>
			window.wp?.data
				?.select( 'core/block-editor' )
				?.getBlocks()
				?.some( ( block ) => block.name === 'pwforms/page' )
		);
		await selectPage();
		await editor.openDocumentSettingsSidebar();

		await expect( headingCheckbox ).not.toBeChecked();
		await expect( headingText ).toBeDisabled();
		await headingCheckbox.check();
		await expect( headingCheckbox ).toBeChecked();
		await expect( headingText ).toBeEnabled();
		await expect( headingText ).toHaveValue( '' );

		const insertedShape = await page.evaluate( () => {
			const pageBlock = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.find( ( block ) => block.name === 'pwforms/page' );
			return {
				firstName: pageBlock.innerBlocks[ 0 ]?.name,
				firstLevel: pageBlock.innerBlocks[ 0 ]?.attributes.level,
				firstContent: String(
					pageBlock.innerBlocks[ 0 ]?.attributes.content ?? ''
				),
				headings: pageBlock.innerBlocks
					.filter( ( block ) => block.name === 'core/heading' )
					.map( ( block ) =>
						String( block.attributes.content ?? '' )
					),
			};
		} );
		expect( insertedShape ).toEqual( {
			firstName: 'core/heading',
			firstLevel: 2,
			firstContent: '',
			headings: [ '', 'Ordinary heading' ],
		} );

		await editor.saveDraft();
		await page.reload();
		await page.waitForFunction( () =>
			window.wp?.data
				?.select( 'core/block-editor' )
				?.getBlocks()
				?.some( ( block ) => block.name === 'pwforms/page' )
		);
		const persistedShape = await page.evaluate( () => {
			const pageBlock = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.find( ( block ) => block.name === 'pwforms/page' );
			return pageBlock.innerBlocks.map( ( block ) => ( {
				name: block.name,
				level: block.attributes.level,
				content: String( block.attributes.content ?? '' ),
			} ) );
		} );
		expect( persistedShape[ 0 ] ).toEqual( {
			name: 'core/heading',
			level: 2,
			content: '',
		} );
		expect(
			persistedShape.some(
				( block ) =>
					block.name === 'core/heading' &&
					block.content === 'Ordinary heading'
			)
		).toBe( true );
	} );

	test( 'disabled page headings are absent from heading navigation while authored headings remain named', async ( {
		page,
		requestUtils,
	} ) => {
		const disabled = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Disabled page heading',
			content:
				'<!-- wp:pwforms/page {"pageIndex":0} -->' +
				'<!-- wp:core/heading {"placeholder":"Form Page Title"} --><h2 class="wp-block-heading"></h2><!-- /wp:core/heading -->' +
				'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->' +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->' +
				'<!-- /wp:pwforms/page -->',
		} );
		const enabled = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Enabled page heading',
			content:
				'<!-- wp:pwforms/page {"pageIndex":0} -->' +
				'<!-- wp:core/heading {"level":2,"placeholder":"Form Page Title"} --><h2 class="wp-block-heading">Contact details</h2><!-- /wp:core/heading -->' +
				'<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->' +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->' +
				'<!-- /wp:pwforms/page -->',
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Page heading accessibility',
			content:
				`<!-- wp:pwforms/form {"formId":${ disabled.id }} /-->` +
				`<!-- wp:pwforms/form {"formId":${ enabled.id }} /-->`,
		} );

		await page.goto( landing.link );

		const forms = page.locator( 'form[data-pwforms-form]' );
		await expect( forms ).toHaveCount( 2 );
		await expect( forms.nth( 0 ).getByRole( 'heading' ) ).toHaveCount( 0 );
		await expect(
			forms.nth( 1 ).getByRole( 'heading', {
				level: 2,
				name: 'Contact details',
				exact: true,
			} )
		).toBeVisible();
	} );

	test( 'a single-page form still submits and shows the confirmation (non-breaking)', async ( {
		page,
		requestUtils,
	} ) => {
		const thanksPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'Single Page Thanks',
			content: '<p>Single page received.</p>',
		} );

		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Single Page Form',
			content:
				'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons --><!-- /wp:pwforms/page -->',
		} );

		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: {
				meta: {
					_pwforms_recipient_email: 'editor@example.org',
					_pwforms_redirect_url: thanksPage.link,
				},
			},
		} );

		const landingPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'Single Page Landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landingPage.link );

		// The page wrapper renders and is VISIBLE (Phase 1, no display:none).
		await expect( page.locator( '.pwforms-page' ) ).toBeVisible();
		await page.locator( 'input[name="name"]' ).fill( 'Ada Lovelace' );

		// Confirmation always redirects (W-D point 3).
		await Promise.all( [
			page.waitForURL( thanksPage.link ),
			page.getByRole( 'button', { name: 'Send' } ).click(),
		] );
		await expect( page.locator( 'body' ) ).toContainText(
			'Single page received.'
		);

		const submissions = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'publish' },
		} );
		expect( submissions ).toHaveLength( 1 );
		expect( submissions[ 0 ].meta._pwforms_payload.name ).toBe(
			'Ada Lovelace'
		);
	} );

	test( 'a two-page form renders both page wrappers and the authored buttons', async ( {
		page,
		requestUtils,
	} ) => {
		// Phase 2: a multi-page form is server-driven. The controller hides all
		// but the active page; only page 0 is visible on load. Full forward/back
		// navigation + completion is covered in form-pagination.spec.js.
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Two Page Form',
			content:
				'<!-- wp:pwforms/page {"pageIndex":0,"pageTitle":"Who"} --><!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- /wp:pwforms/buttons --><!-- /wp:pwforms/page --><!-- wp:pwforms/page {"pageIndex":1,"pageTitle":"What"} --><!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /--><!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Back","action":"previous"} /--><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons --><!-- /wp:pwforms/page -->',
		} );

		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: {
				meta: {
					_pwforms_recipient_email: 'editor@example.org',
				},
			},
		} );

		const landingPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'Two Page Landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landingPage.link );

		// Both page wrappers exist; the controller reveals only page 0.
		await expect( page.locator( '.pwforms-page' ) ).toHaveCount( 2 );
		await expect(
			page.locator( '.pwforms-page[data-page-index="0"]' )
		).toBeVisible();
		await expect(
			page.locator( '.pwforms-page[data-page-index="1"]' )
		).toBeHidden();

		// Authored next/previous buttons render with their action attribute and
		// are inert type=button — the controller binds clicks by the attribute.
		const next = page.locator( '[data-pwforms-action="next"]' );
		await expect( next ).toBeVisible();
		await expect( next ).toHaveAttribute( 'type', 'button' );
		await expect(
			page.locator( '[data-pwforms-action="previous"]' )
		).toHaveAttribute( 'type', 'button' );
	} );
} );
