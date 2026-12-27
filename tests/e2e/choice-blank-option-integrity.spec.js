/** Choice option completeness and default identity regression. */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const statuses = 'publish,future,draft,pending,private,trash';

async function deleteRecords( requestUtils, postType ) {
	const records = await requestUtils.rest( {
		path: `/wp/v2/${ postType }`,
		params: { context: 'edit', per_page: 100, status: statuses },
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

const editorFields = ( page ) =>
	page.evaluate( () => {
		const fields = window.wp.data
			.select( 'core/block-editor' )
			.getBlocks()[ 0 ].innerBlocks;
		return Object.fromEntries(
			fields
				.filter( ( block ) => block.name.startsWith( 'pwforms/' ) )
				.map( ( block ) => [ block.name, block.attributes ] )
		);
	} );

test.describe( 'Choice option completeness', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.deleteAllPages();
		await deleteRecords( requestUtils, 'pwforms_form' );
		await deleteRecords( requestUtils, 'pwforms_submission' );
	} );

	test( 'blocks blank rows while keeping labels separate from values and defaults', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Choice completeness',
		} );
		await page.waitForFunction( () =>
			window.wp?.blocks?.getBlockType( 'pwforms/radio-buttons' )
		);
		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			const pageBlock = createBlock( 'pwforms/page', {}, [
				createBlock( 'pwforms/radio-buttons', {
					fieldKey: 'plan',
					label: 'Plan',
					defaultMode: 'option',
					defaultValue: 'pro',
					options: [
						{ value: 'basic', label: 'Basic' },
						{ value: 'pro', label: 'Professional' },
					],
				} ),
				createBlock( 'pwforms/multiple-checkboxes', {
					fieldKey: 'topics',
					label: 'Topics',
					options: [
						{
							value: 'updates',
							label: 'Updates',
							defaultChecked: true,
						},
					],
				} ),
				createBlock( 'pwforms/dropdown', {
					fieldKey: 'country',
					label: 'Country',
					defaultMode: 'option',
					defaultValue: 'ch',
					options: [
						{ value: 'ch', label: 'Switzerland' },
						{ value: 'de', label: 'Germany' },
					],
				} ),
				createBlock( 'pwforms/buttons', {}, [
					createBlock( 'pwforms/button', {
						text: 'Send',
						action: 'submit',
					} ),
				] ),
			] );
			window.wp.data
				.dispatch( 'core/block-editor' )
				.resetBlocks( [ pageBlock ] );
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( pageBlock.innerBlocks[ 0 ].clientId );
		} );

		await editor.openDocumentSettingsSidebar();
		const radioLabels = editor.canvas.locator(
			'.pwforms-field--radio-buttons .pwforms-field__choice [contenteditable="true"]'
		);
		await radioLabels.nth( 1 ).fill( '' );
		await expect
			.poll( () => editorFields( page ) )
			.toMatchObject( {
				'pwforms/radio-buttons': {
					defaultMode: 'option',
					defaultValue: 'pro',
					options: [
						{ value: 'basic', label: 'Basic' },
						{ value: 'pro', label: '' },
					],
				},
			} );
		const publish = page.getByRole( 'button', { name: /Publish/ } ).first();
		await expect( publish ).toBeDisabled();
		await expect
			.poll( () =>
				page.evaluate( () => ( {
					save: window.wp.data
						.select( 'core/editor' )
						.isPostSavingLocked(),
					autosave: window.wp.data
						.select( 'core/editor' )
						.isPostAutosavingLocked(),
				} ) )
			)
			.toEqual( { save: true, autosave: true } );
		const fix = page.getByRole( 'button', { name: 'Fix option values' } );
		await fix.click();
		await expect( radioLabels.nth( 1 ) ).toBeFocused();
		await expect( radioLabels.nth( 1 ) ).toHaveAttribute(
			'aria-describedby',
			/pwforms-choice-.*-option-2-label-error/
		);
		await expect( radioLabels.nth( 1 ) ).toHaveAttribute(
			'aria-invalid',
			'true'
		);
		await radioLabels.nth( 1 ).fill( 'Professional renamed' );

		const sidebar = page.getByRole( 'region', { name: 'Editor settings' } );
		const optionsPanel = sidebar.getByRole( 'button', {
			name: 'Options',
			exact: true,
		} );
		if (
			( await optionsPanel.getAttribute( 'aria-expanded' ) ) !== 'true'
		) {
			await optionsPanel.click();
		}
		const radioValues = sidebar.getByLabel( 'Option value', {
			exact: true,
		} );
		await radioValues.nth( 1 ).fill( '' );
		await expect( publish ).toBeDisabled();
		await expect
			.poll( () =>
				page.evaluate( () => ( {
					save: window.wp.data
						.select( 'core/editor' )
						.isPostSavingLocked(),
					autosave: window.wp.data
						.select( 'core/editor' )
						.isPostAutosavingLocked(),
				} ) )
			)
			.toEqual( { save: true, autosave: true } );
		await page.getByRole( 'button', { name: 'Fix option values' } ).click();
		await expect( radioValues.nth( 1 ) ).toBeFocused();
		await expect( radioValues.nth( 1 ) ).toHaveAttribute(
			'aria-invalid',
			'true'
		);
		await radioValues.nth( 1 ).fill( 'pro' );

		const defaultSelect = sidebar.getByRole( 'combobox', {
			name: 'Default value',
			exact: true,
		} );
		await expect( defaultSelect ).toHaveValue( 'option:1' );
		await defaultSelect.selectOption( 'none' );
		await expect
			.poll( () => editorFields( page ) )
			.toMatchObject( {
				'pwforms/radio-buttons': {
					defaultMode: 'option',
					defaultValue: '',
					options: [
						{ value: 'basic', label: 'Basic' },
						{ value: 'pro', label: 'Professional renamed' },
					],
				},
			} );

		await page.evaluate( () => {
			const multiple = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()[ 0 ].innerBlocks[ 1 ];
			window.wp.data
				.dispatch( 'core/block-editor' )
				.updateBlockAttributes( multiple.clientId, {
					options: [
						{
							...multiple.attributes.options[ 0 ],
							label: '',
						},
					],
				} );
		} );
		await expect( publish ).toBeDisabled();
		await page.getByRole( 'button', { name: 'Fix option values' } ).click();
		const multipleLabel = editor.canvas.locator(
			'.pwforms-field--multiple-checkboxes .pwforms-field__choice [contenteditable="true"]'
		);
		await expect( multipleLabel ).toBeFocused();
		await multipleLabel.fill( 'Updates restored' );
		if (
			( await optionsPanel.getAttribute( 'aria-expanded' ) ) !== 'true'
		) {
			await optionsPanel.click();
		}
		const multipleValue = sidebar.getByLabel( 'Option value', {
			exact: true,
		} );
		await multipleValue.fill( '' );
		await expect( publish ).toBeDisabled();
		await page.getByRole( 'button', { name: 'Fix option values' } ).click();
		await expect( multipleValue ).toBeFocused();
		await expect( multipleValue ).toHaveAttribute( 'aria-invalid', 'true' );
		await multipleValue.fill( 'updates' );

		await page.evaluate( () => {
			const dropdown = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()[ 0 ].innerBlocks[ 2 ];
			window.wp.data
				.dispatch( 'core/block-editor' )
				.updateBlockAttributes( dropdown.clientId, {
					options: dropdown.attributes.options.map(
						( option, index ) => ( {
							...option,
							label: 0 === index ? '' : option.label,
						} )
					),
				} );
		} );
		await expect( publish ).toBeDisabled();
		await page.getByRole( 'button', { name: 'Fix option values' } ).click();
		const dropdownDialog = page.getByRole( 'dialog', {
			name: 'Dropdown options',
		} );
		const dropdownLabels = dropdownDialog.getByLabel( 'Label', {
			exact: true,
		} );
		await expect( dropdownLabels.nth( 0 ) ).toBeFocused();
		await expect( dropdownLabels.nth( 0 ) ).toHaveAttribute(
			'aria-invalid',
			'true'
		);
		await dropdownLabels.nth( 0 ).fill( 'Switzerland restored' );
		const dropdownValues = dropdownDialog.getByLabel( 'Value', {
			exact: true,
		} );
		await dropdownValues.nth( 0 ).fill( '' );
		await expect( dropdownValues.nth( 0 ) ).toHaveAttribute(
			'aria-invalid',
			'true'
		);
		await dropdownDialog.getByRole( 'button', { name: 'Apply' } ).click();
		await expect( dropdownDialog ).toBeVisible();
		await expect( dropdownDialog ).toContainText(
			'Fix the option errors below.'
		);
		await expect( dropdownValues.nth( 0 ) ).toBeFocused();
		await dropdownValues.nth( 0 ).fill( 'ch' );
		await dropdownDialog.getByRole( 'button', { name: 'Apply' } ).click();
		await expect( dropdownDialog ).toHaveCount( 0 );
		await expect( publish ).toBeEnabled();

		await editor.publishPost();
		const formId = Number(
			new URL( page.url() ).searchParams.get( 'post' )
		);
		await page.reload();
		await page.waitForFunction( () =>
			window.wp?.blocks?.getBlockType( 'pwforms/radio-buttons' )
		);
		await expect
			.poll( () => editorFields( page ) )
			.toMatchObject( {
				'pwforms/radio-buttons': {
					defaultMode: 'option',
					defaultValue: '',
					options: [
						{ value: 'basic', label: 'Basic' },
						{ value: 'pro', label: 'Professional renamed' },
					],
				},
				'pwforms/multiple-checkboxes': {
					options: [
						{
							value: 'updates',
							label: 'Updates restored',
							defaultChecked: true,
						},
					],
				},
				'pwforms/dropdown': {
					defaultValue: 'ch',
					options: [
						{ value: 'ch', label: 'Switzerland restored' },
						{ value: 'de', label: 'Germany' },
					],
				},
			} );

		const embedId = '28000000-0000-4000-8000-000000000028';
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Choice completeness landing',
			content: `<!-- wp:pwforms/form {"formId":${ formId },"embedId":"${ embedId }"} /-->`,
		} );
		await page.goto( landing.link );
		await expect(
			page.getByRole( 'radio', { name: 'Professional renamed' } )
		).not.toBeChecked();
		await expect(
			page.getByRole( 'checkbox', { name: 'Updates restored' } )
		).toBeChecked();
		await expect(
			page.getByRole( 'combobox', { name: 'Country' } )
		).toHaveValue( 'ch' );
		await page
			.getByRole( 'radio', { name: 'Professional renamed' } )
			.check();
		const submitted = page.waitForResponse(
			( response ) =>
				response.url().includes( '/pwforms/v1/submissions' ) &&
				'POST' === response.request().method()
		);
		await page.getByRole( 'button', { name: 'Send' } ).click();
		expect( ( await submitted ).status() ).toBe( 200 );
		await expect
			.poll( async () => {
				const submissions = await requestUtils.rest( {
					path: '/wp/v2/pwforms_submission',
					params: { context: 'edit', per_page: 100 },
				} );
				return submissions.find(
					( submission ) =>
						submission.meta._pwforms_form_id === formId
				)?.meta._pwforms_payload;
			} )
			.toMatchObject( {
				plan: 'pro',
				topics: [ 'updates' ],
				country: 'ch',
			} );
	} );
} );
