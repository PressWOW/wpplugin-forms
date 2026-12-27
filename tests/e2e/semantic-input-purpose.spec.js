/**
 * Persisted semantic input-purpose and public autofill regressions.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const statuses = 'publish,future,draft,pending,private,trash';

async function deleteForms( requestUtils ) {
	const forms = await requestUtils.rest( {
		path: '/wp/v2/pwforms_form',
		params: { context: 'edit', per_page: 100, status: statuses },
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

async function waitForStarter( page ) {
	await page.waitForFunction( () => {
		const blocks = window.wp?.data
			?.select( 'core/block-editor' )
			?.getBlocks?.();
		return (
			blocks?.[ 0 ]?.innerBlocks?.filter( ( block ) =>
				[ 'pwforms/textfield', 'pwforms/textarea' ].includes(
					block.name
				)
			).length >= 5
		);
	} );
}

async function starterFieldState( page ) {
	return page.evaluate( () =>
		window.wp.data
			.select( 'core/block-editor' )
			.getBlocks()[ 0 ]
			.innerBlocks.filter( ( block ) =>
				[ 'pwforms/textfield', 'pwforms/textarea' ].includes(
					block.name
				)
			)
			.map( ( block ) => ( {
				clientId: block.clientId,
				label: block.attributes.label,
				purpose: block.attributes.semanticPurpose,
			} ) )
	);
}

async function selectStarterField( page, label ) {
	await page.evaluate( ( fieldLabel ) => {
		const select = window.wp.data.select( 'core/block-editor' );
		const field = select
			.getBlocks()[ 0 ]
			.innerBlocks.find(
				( block ) => block.attributes.label === fieldLabel
			);
		window.wp.data
			.dispatch( 'core/block-editor' )
			.selectBlock( field.clientId );
	}, label );
}

async function savePublishedForm( page ) {
	await page.evaluate( async () => {
		await window.wp.data.dispatch( 'core/editor' ).savePost();
	} );
	await page.waitForFunction(
		() => ! window.wp.data.select( 'core/editor' ).isSavingPost()
	);
}

test.describe( 'Semantic input purpose', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.deleteAllPages();
		await deleteForms( requestUtils );
	} );

	test( 'two UI-authored forms persist starter purposes and an author override', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Semantic starter one',
		} );
		await waitForStarter( page );
		expect(
			( await starterFieldState( page ) ).map(
				( field ) => field.purpose
			)
		).toEqual( [ 'name', 'organization', 'email', 'tel', 'message' ] );
		const firstFormId = await editor.publishPost();

		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Semantic starter two',
		} );
		await waitForStarter( page );
		await selectStarterField( page, 'Name' );
		await editor.openDocumentSettingsSidebar();

		const purposeControl = page.getByLabel( 'Input purpose' );
		await expect( purposeControl ).toHaveValue( 'name' );
		await purposeControl.selectOption( 'inherit' );
		await expect
			.poll(
				async () => ( await starterFieldState( page ) )[ 0 ].purpose
			)
			.toBe( 'inherit' );
		const secondFormId = await editor.publishPost();

		let secondSaved = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ secondFormId }`,
			params: { context: 'edit' },
		} );
		expect( secondSaved.content.raw ).toContain(
			'"semanticPurpose":"inherit"'
		);

		await page.reload();
		await waitForStarter( page );
		await selectStarterField( page, 'Name' );
		await editor.openDocumentSettingsSidebar();
		await expect( page.getByLabel( 'Input purpose' ) ).toHaveValue(
			'inherit'
		);

		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			const pageBlock = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()[ 0 ];
			window.wp.data.dispatch( 'core/block-editor' ).insertBlocks(
				[
					createBlock( 'pwforms/textfield', {
						label: 'Untouched Email',
						inputType: 'email',
					} ),
					createBlock( 'pwforms/textarea', {
						label: 'Untouched Textarea',
					} ),
				],
				undefined,
				pageBlock.clientId
			);
		} );
		await expect
			.poll( async () =>
				( await starterFieldState( page ) )
					.filter( ( field ) =>
						field.label.startsWith( 'Untouched' )
					)
					.map( ( field ) => field.purpose )
			)
			.toEqual( [ 'inherit', 'inherit' ] );

		await selectStarterField( page, 'Company' );
		await page.getByLabel( 'Input purpose' ).selectOption( 'name' );
		await selectStarterField( page, 'Phone' );
		await page.getByLabel( 'Input purpose' ).selectOption( 'organization' );

		const switcher = page
			.getByRole( 'toolbar', { name: 'Block tools' } )
			.getByRole( 'button', { name: 'Phone', exact: true } );
		await expect( switcher ).toBeVisible();
		await switcher.click();
		const textareaTransform = page.getByRole( 'menuitem', {
			name: 'Textarea',
			exact: true,
		} );
		await expect( textareaTransform ).toBeVisible();
		await textareaTransform.click();
		await expect
			.poll( async () => {
				const fields = await starterFieldState( page );
				return fields.find( ( field ) => field.label === 'Phone' );
			} )
			.toMatchObject( { purpose: 'inherit' } );

		await savePublishedForm( page );
		secondSaved = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ secondFormId }`,
			params: { context: 'edit' },
		} );
		expect( secondSaved.content.raw ).toContain(
			'"semanticPurpose":"inherit"'
		);
		expect( secondSaved.content.raw ).toContain(
			'"semanticPurpose":"name"'
		);
		expect( secondSaved.content.raw ).toContain( 'wp:pwforms/textarea' );
		expect(
			secondSaved.content.raw.match( /"semanticPurpose":"inherit"/g )
		).toHaveLength( 4 );

		await page.reload();
		await waitForStarter( page );
		await selectStarterField( page, 'Name' );
		await editor.openDocumentSettingsSidebar();
		await expect( page.getByLabel( 'Input purpose' ) ).toHaveValue(
			'inherit'
		);
		await selectStarterField( page, 'Phone' );
		await expect( page.getByLabel( 'Input purpose' ) ).toHaveValue(
			'inherit'
		);
		await selectStarterField( page, 'Untouched Email' );
		await expect( page.getByLabel( 'Input purpose' ) ).toHaveValue(
			'inherit'
		);
		await selectStarterField( page, 'Untouched Textarea' );
		await expect( page.getByLabel( 'Input purpose' ) ).toHaveValue(
			'inherit'
		);

		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Semantic purpose landing',
			content:
				`<!-- wp:pwforms/form {"formId":${ firstFormId }} /-->` +
				`<!-- wp:pwforms/form {"formId":${ secondFormId }} /-->`,
		} );
		await page.goto( landing.link );

		const forms = page.locator( '[data-pwforms-form]' );
		await expect( forms ).toHaveCount( 2 );
		await expect(
			forms.nth( 0 ).locator( 'input[name="name"]' )
		).toHaveAttribute( 'autocomplete', 'name' );
		await expect(
			forms.nth( 0 ).locator( 'input[name="company"]' )
		).toHaveAttribute( 'autocomplete', 'organization' );
		await expect(
			forms.nth( 0 ).locator( 'input[name="email"]' )
		).toHaveAttribute( 'autocomplete', 'email' );
		await expect(
			forms.nth( 0 ).locator( 'input[name="phone"]' )
		).toHaveAttribute( 'autocomplete', 'tel' );
		await expect(
			forms.nth( 1 ).locator( 'input[name="company"]' )
		).toHaveAttribute( 'autocomplete', 'name' );
		await expect(
			forms.nth( 1 ).locator( 'textarea[name="phone"]' )
		).not.toHaveAttribute( 'autocomplete', /.+/ );
		await expect(
			forms.nth( 1 ).locator( 'input[name="untouched-email"]' )
		).toHaveAttribute( 'autocomplete', 'email' );
	} );
} );
