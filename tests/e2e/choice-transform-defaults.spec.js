const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

async function deleteExistingContent( requestUtils ) {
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
}

async function waitForChoiceBlocks( page ) {
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/page' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/multiple-checkboxes' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/radio-buttons' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/dropdown' )
	);
}

async function seedAndSelectChoice( page, name, attributes ) {
	await page.evaluate(
		( choice ) => {
			const { createBlock } = window.wp.blocks;
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			const field = createBlock( choice.name, choice.attributes );
			const formPage = createBlock( 'pwforms/page', { pageIndex: 0 }, [
				field,
			] );
			dispatch.resetBlocks( [ formPage ] );
			dispatch.selectBlock( field.clientId );
		},
		{ name, attributes }
	);
}

async function transformThroughToolbar( page, sourceLabel, targetLabel ) {
	const switcher = page
		.getByRole( 'toolbar', { name: 'Block tools' } )
		.getByRole( 'button', { name: sourceLabel, exact: true } );
	await expect( switcher ).toBeVisible();
	await switcher.click();

	const transform = page.getByRole( 'menuitem', {
		name: targetLabel,
		exact: true,
	} );
	await expect( transform ).toBeVisible();
	await transform.click();
}

async function selectedChoiceAttributes( page ) {
	return page.evaluate( () => {
		const select = window.wp.data.select( 'core/block-editor' );
		const clientId = select.getSelectedBlockClientId();
		const block = select.getBlock( clientId );
		return { name: block.name, attributes: block.attributes };
	} );
}

async function publishAndOpenFrontend( editor, page, requestUtils, title ) {
	const formId = await editor.publishPost();
	const landing = await requestUtils.createPage( {
		status: 'publish',
		title: `${ title } landing`,
		content: `<!-- wp:pwforms/form {"formId":${ formId }} /-->`,
	} );

	await page.goto( landing.link );
	await page.reload();
}

test.describe( 'choice transform defaults', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await deleteExistingContent( requestUtils );
	} );

	for ( const target of [
		{
			name: 'pwforms/radio-buttons',
			label: 'Radio Buttons',
			assertDefault: async ( page ) => {
				await expect(
					page.getByRole( 'radio', { name: 'Pro', exact: true } )
				).toBeChecked();
			},
		},
		{
			name: 'pwforms/dropdown',
			label: 'Dropdown',
			assertDefault: async ( page ) => {
				await expect(
					page.getByRole( 'combobox', { name: 'Plan', exact: true } )
				).toHaveValue( 'pro' );
			},
		},
	] ) {
		test( `keeps the first checkbox default when transformed to ${ target.label } and reloaded`, async ( {
			admin,
			editor,
			page,
			requestUtils,
		} ) => {
			const title = `Multiple to ${ target.label }`;
			await admin.createNewPost( {
				postType: 'pwforms_form',
				title,
			} );
			await waitForChoiceBlocks( page );
			await seedAndSelectChoice( page, 'pwforms/multiple-checkboxes', {
				fieldKey: 'plan',
				label: 'Plan',
				validationRules: [
					{
						id: '00000000-0000-4000-8000-000000000001',
						type: 'required',
						parameters: {},
						messageMode: 'default',
						message: '',
					},
				],
				options: [
					{
						value: 'basic',
						label: 'Basic',
						defaultChecked: false,
					},
					{
						value: 'pro',
						label: 'Pro',
						defaultChecked: true,
					},
					{
						value: 'team',
						label: 'Team',
						defaultChecked: true,
					},
				],
			} );

			await transformThroughToolbar(
				page,
				'Multiple Checkboxes',
				target.label
			);

			const transformed = await selectedChoiceAttributes( page );
			expect( transformed.name ).toBe( target.name );
			expect( transformed.attributes ).toMatchObject( {
				fieldKey: 'plan',
				label: 'Plan',
				defaultMode: 'option',
				defaultValue: 'pro',
				validationRules: [
					expect.objectContaining( { type: 'required' } ),
				],
			} );
			expect(
				transformed.attributes.options.map( ( option ) => option.value )
			).toEqual( [ 'basic', 'pro', 'team' ] );

			await publishAndOpenFrontend( editor, page, requestUtils, title );
			await target.assertDefault( page );
		} );
	}

	test( 'carries a Dropdown default back to the matching checkbox after save and reload', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const title = 'Dropdown to Multiple Checkboxes';
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title,
		} );
		await waitForChoiceBlocks( page );
		await seedAndSelectChoice( page, 'pwforms/dropdown', {
			fieldKey: 'plan',
			label: 'Plan',
			placeholder: 'Choose a plan',
			showPlaceholder: false,
			defaultMode: 'option',
			defaultValue: 'pro',
			validationRules: [
				{
					id: '00000000-0000-4000-8000-000000000001',
					type: 'required',
					parameters: {},
					messageMode: 'default',
					message: '',
				},
			],
			options: [
				{ value: 'basic', label: 'Basic', defaultChecked: true },
				{ value: 'pro', label: 'Pro' },
			],
		} );

		await transformThroughToolbar(
			page,
			'Dropdown',
			'Multiple Checkboxes'
		);

		const transformed = await selectedChoiceAttributes( page );
		expect( transformed.name ).toBe( 'pwforms/multiple-checkboxes' );
		expect( transformed.attributes ).toMatchObject( {
			fieldKey: 'plan',
			label: 'Plan',
			validationRules: [
				expect.objectContaining( { type: 'required' } ),
			],
		} );
		expect(
			transformed.attributes.options.map( ( option ) => ( {
				value: option.value,
				defaultChecked: option.defaultChecked,
			} ) )
		).toEqual( [
			{ value: 'basic', defaultChecked: false },
			{ value: 'pro', defaultChecked: true },
		] );

		await publishAndOpenFrontend( editor, page, requestUtils, title );
		await expect(
			page.getByRole( 'checkbox', { name: 'Basic', exact: true } )
		).not.toBeChecked();
		await expect(
			page.getByRole( 'checkbox', { name: 'Pro', exact: true } )
		).toBeChecked();
	} );
} );
