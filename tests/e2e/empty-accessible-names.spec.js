const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

async function deleteRecords( requestUtils, postType ) {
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

async function waitForFormsEditor( page ) {
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/page' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/dropdown' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/button' ) &&
			window.wp?.data?.select( 'core/block-editor' )
	);
}

test.describe( 'empty field and button accessible names', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.deleteAllPages();
		await deleteRecords( requestUtils, 'pwforms_form' );
		await deleteRecords( requestUtils, 'pwforms_submission' );
	} );

	test( 'Gutenberg preserves blank labels while public controls remain named and operable', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Empty accessible names',
		} );
		await waitForFormsEditor( page );

		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			window.wp.data.dispatch( 'core/block-editor' ).resetBlocks( [
				createBlock( 'pwforms/page', {}, [
					createBlock( 'core/heading', { content: 'Details' } ),
					createBlock( 'pwforms/textfield', {
						fieldKey: 'customer_name',
						label: '',
					} ),
					createBlock( 'pwforms/textarea', {
						fieldKey: 'customer_note',
						label: '',
					} ),
					createBlock( 'pwforms/single-checkbox', {
						fieldKey: 'privacy_consent',
						label: '',
						value: 'yes',
					} ),
					createBlock( 'pwforms/multiple-checkboxes', {
						fieldKey: 'topics',
						label: '',
						options: [
							{
								value: 'strategy',
								label: 'Strategy',
								defaultChecked: false,
							},
						],
					} ),
					createBlock( 'pwforms/radio-buttons', {
						fieldKey: 'contact_method',
						label: '',
						options: [
							{ value: 'email', label: 'Email' },
							{ value: 'phone', label: 'Phone' },
						],
					} ),
					createBlock( 'pwforms/dropdown', {
						fieldKey: 'home_country',
						label: '',
						options: [
							{ value: 'ch', label: 'Switzerland' },
							{ value: 'de', label: 'Germany' },
						],
					} ),
					createBlock( 'pwforms/buttons', {}, [
						createBlock( 'pwforms/button', {
							text: '',
							action: 'next',
						} ),
						createBlock( 'pwforms/button', {
							text: 'Next 1',
							action: 'next',
						} ),
						createBlock( 'pwforms/button', {
							text: '',
							action: 'next',
						} ),
						createBlock( 'pwforms/button', {
							text: '',
							action: 'reset',
						} ),
					] ),
				] ),
				createBlock( 'pwforms/page', {}, [
					createBlock( 'core/heading', { content: 'Finish' } ),
					createBlock( 'pwforms/buttons', {}, [
						createBlock( 'pwforms/button', {
							text: '',
							action: 'previous',
						} ),
						createBlock( 'pwforms/button', {
							text: '',
							action: 'submit',
						} ),
					] ),
				] ),
			] );
		} );

		await expect(
			editor.canvas.getByRole( 'group', { name: 'topics', exact: true } )
		).toBeVisible();
		await expect(
			editor.canvas.getByRole( 'group', {
				name: 'contact method',
				exact: true,
			} )
		).toBeVisible();
		await expect(
			editor.canvas.getByRole( 'textbox', {
				name: 'Placeholder for customer name',
				exact: true,
			} )
		).toBeVisible();
		await expect(
			editor.canvas.getByRole( 'textbox', {
				name: 'Placeholder for customer note',
				exact: true,
			} )
		).toBeVisible();
		await expect(
			editor.canvas.getByRole( 'button', { name: 'Next 2', exact: true } )
		).toHaveCount( 1 );
		await expect(
			editor.canvas.getByRole( 'button', { name: 'Next 3', exact: true } )
		).toHaveCount( 1 );

		await editor.publishPost();
		const formId = await page.evaluate( () =>
			window.wp.data.select( 'core/editor' ).getCurrentPostId()
		);
		await page.reload();
		await waitForFormsEditor( page );
		const saved = await page.evaluate( () => {
			const collect = ( blocks ) =>
				blocks.flatMap( ( block ) => [
					block,
					...collect( block.innerBlocks ),
				] );
			return collect(
				window.wp.data.select( 'core/block-editor' ).getBlocks()
			)
				.filter( ( block ) => block.name.startsWith( 'pwforms/' ) )
				.filter( ( block ) =>
					[ 'label', 'text' ].some( ( key ) =>
						Object.prototype.hasOwnProperty.call(
							block.attributes,
							key
						)
					)
				)
				.map(
					( block ) => block.attributes.label ?? block.attributes.text
				);
		} );
		expect( saved ).toEqual( [
			'',
			'',
			'',
			'',
			'',
			'',
			'',
			'Next 1',
			'',
			'',
			'',
			'',
		] );

		const host = await requestUtils.createPage( {
			status: 'publish',
			title: 'Empty accessible names host',
			content:
				`<!-- wp:pwforms/form {"formId":${ formId },"embedId":"a1100000-0000-4000-8000-000000000001"} /-->` +
				`<!-- wp:pwforms/form {"formId":${ formId },"embedId":"a1100000-0000-4000-8000-000000000002"} /-->`,
		} );

		await page.goto( host.link );
		const forms = page.locator( '[data-pwforms-form]' );
		await expect( forms ).toHaveCount( 2 );
		for ( const form of [ forms.nth( 0 ), forms.nth( 1 ) ] ) {
			for ( const [ role, name ] of [
				[ 'textbox', 'customer name' ],
				[ 'textbox', 'customer note' ],
				[ 'checkbox', 'privacy consent' ],
				[ 'group', 'topics' ],
				[ 'group', 'contact method' ],
				[ 'combobox', 'home country' ],
			] ) {
				await expect(
					form.getByRole( role, { name, exact: true } )
				).toBeVisible();
			}
		}

		const form = forms.nth( 0 );
		const sibling = forms.nth( 1 );
		const firstPage = form.locator( '[data-page-index="0"]' );
		const secondPage = form.locator( '[data-page-index="1"]' );
		const siblingFirstPage = sibling.locator( '[data-page-index="0"]' );
		const siblingSecondPage = sibling.locator( '[data-page-index="1"]' );
		await expect( secondPage ).toBeHidden();
		await expect( siblingFirstPage ).toBeVisible();
		await expect( siblingSecondPage ).toBeHidden();
		expect(
			await firstPage
				.locator( 'button[data-pwforms-action]' )
				.evaluateAll( ( buttons ) =>
					buttons.map( ( button ) => ( {
						name: button.getAttribute( 'aria-label' ),
						text: button.textContent,
						type: button.type,
					} ) )
				)
		).toEqual( [
			{ name: 'Next 2', text: '', type: 'button' },
			{ name: null, text: 'Next 1', type: 'button' },
			{ name: 'Next 3', text: '', type: 'button' },
			{ name: 'Reset', text: '', type: 'button' },
		] );

		await firstPage.getByRole( 'button', { name: 'Next 2' } ).focus();
		await page.keyboard.press( 'Enter' );
		await expect( secondPage ).toBeVisible();
		await expect( siblingFirstPage ).toBeVisible();
		await expect( siblingSecondPage ).toBeHidden();
		await expect(
			secondPage.getByRole( 'button', { name: 'Previous', exact: true } )
		).toBeEnabled();
		await expect(
			secondPage.getByRole( 'button', { name: 'Submit', exact: true } )
		).toHaveAttribute( 'type', 'submit' );
		await secondPage.getByRole( 'button', { name: 'Previous' } ).focus();
		await page.keyboard.press( 'Enter' );
		await expect( firstPage ).toBeVisible();
	} );
} );
