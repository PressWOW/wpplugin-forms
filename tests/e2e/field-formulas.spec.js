/**
 * Field default formula authoring and runtime coverage.
 *
 * @package
 */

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

async function waitForEditor( page ) {
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/textfield' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/radio-buttons' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/dropdown' ) &&
			window.wp?.data?.select( 'core/editor' )
	);
}

const leaf = ( name, attributes = {} ) =>
	`<!-- wp:${ name } ${ JSON.stringify( attributes ) } /-->`;
const container = ( name, attributes, content ) =>
	`<!-- wp:${ name } ${ JSON.stringify(
		attributes
	) } -->${ content }<!-- /wp:${ name } -->`;

test.describe( 'Field default formulas', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.deleteAllPages();
		await deleteRecords( requestUtils, 'pwforms_form' );
		await deleteRecords( requestUtils, 'pwforms_submission' );
		await requestUtils
			.rest( {
				method: 'POST',
				path: '/pwforms-test/v1/reset-rate-limit',
			} )
			.catch( () => {} );
	} );

	test( 'authors inserted formulas and keeps choice formulas out of the canvas', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Formula authoring',
		} );
		await waitForEditor( page );

		const ids = await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			const source = createBlock( 'pwforms/textfield', {
				label: 'Source',
				placeholder: 'Enter a number',
			} );
			const calculated = createBlock( 'pwforms/textfield', {
				label: 'Calculated',
				placeholder: 'Calculated placeholder',
			} );
			const radio = createBlock( 'pwforms/radio-buttons', {
				label: 'Plan',
				options: [
					{ value: 'basic', label: 'Basic' },
					{ value: 'pro', label: 'Pro' },
				],
			} );
			const dropdown = createBlock( 'pwforms/dropdown', {
				label: 'Country',
				placeholder: 'Choose a country',
				showPlaceholder: true,
				options: [
					{ value: 'ch', label: 'Switzerland' },
					{ value: 'de', label: 'Germany' },
				],
			} );
			const formPage = createBlock( 'pwforms/page', {}, [
				source,
				calculated,
				radio,
				dropdown,
			] );
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			dispatch.resetBlocks( [ formPage ] );
			dispatch.selectBlock( calculated.clientId );
			return {
				calculated: calculated.clientId,
				radio: radio.clientId,
				dropdown: dropdown.clientId,
			};
		} );

		await editor.openDocumentSettingsSidebar();
		const sidebar = page.getByRole( 'region', { name: 'Editor settings' } );
		const panels = sidebar.locator( '.components-panel__body-toggle' );
		await expect( panels.first() ).toContainText( 'Settings' );
		await expect( panels.first() ).toHaveAttribute(
			'aria-expanded',
			'true'
		);

		const defaultInput = sidebar.getByRole( 'textbox', {
			name: 'Default value',
			exact: true,
		} );
		await defaultInput.fill( '=' );
		await defaultInput.press( 'End' );
		await sidebar
			.getByRole( 'button', {
				name: 'Insert field into Default value',
				exact: true,
			} )
			.click();
		await page
			.getByRole( 'menuitem', {
				name: 'Source — source',
				exact: true,
			} )
			.click();
		await expect( defaultInput ).toHaveValue( '=%source%' );
		await expect(
			editor.canvas.getByRole( 'textbox', {
				name: 'Placeholder for Calculated',
			} )
		).toHaveValue( '=%source%' );

		await page.evaluate( ( clientId ) => {
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( clientId );
		}, ids.radio );
		const radioDefault = sidebar.getByRole( 'combobox', {
			name: 'Default value',
			exact: true,
		} );
		await radioDefault.selectOption( { label: 'Pro' } );
		await expect
			.poll( () =>
				page.evaluate(
					( clientId ) =>
						window.wp.data
							.select( 'core/block-editor' )
							.getBlock( clientId ).attributes.defaultValue,
					ids.radio
				)
			)
			.toBe( 'pro' );
		await radioDefault.selectOption( { label: 'Custom' } );
		const radioFormula = sidebar.getByRole( 'textbox', {
			name: 'Custom default value',
		} );
		await radioFormula.fill( '=if(%Source% > 10, "pro", "basic")' );
		await expect
			.poll( () =>
				page.evaluate( ( clientId ) => {
					const attributes = window.wp.data
						.select( 'core/block-editor' )
						.getBlock( clientId ).attributes;
					return {
						defaultMode: attributes.defaultMode,
						defaultValue: attributes.defaultValue,
					};
				}, ids.radio )
			)
			.toEqual( {
				defaultMode: 'custom',
				defaultValue: '=if(%Source% > 10, "pro", "basic")',
			} );

		await page.evaluate( ( clientId ) => {
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( clientId );
		}, ids.dropdown );
		await expect(
			sidebar.getByRole( 'checkbox', {
				name: 'Show placeholder option',
			} )
		).toBeChecked();
		const dropdownDefault = sidebar.getByRole( 'combobox', {
			name: 'Default value',
			exact: true,
		} );
		await dropdownDefault.selectOption( { label: 'Germany' } );
		await expect(
			editor.canvas.getByText( 'Germany', { exact: true } )
		).toBeVisible();
		await dropdownDefault.selectOption( { label: 'Custom' } );
		await sidebar
			.getByRole( 'textbox', { name: 'Custom default value' } )
			.fill( 'Country: (=%Source%)' );
		await expect
			.poll( () =>
				page.evaluate( ( clientId ) => {
					const attributes = window.wp.data
						.select( 'core/block-editor' )
						.getBlock( clientId ).attributes;
					return {
						defaultMode: attributes.defaultMode,
						defaultValue: attributes.defaultValue,
					};
				}, ids.dropdown )
			)
			.toEqual( {
				defaultMode: 'custom',
				defaultValue: 'Country: (=%Source%)',
			} );

		await page.waitForFunction( () =>
			window.wp.data.select( 'core/editor' ).isEditedPostDirty()
		);
		await editor.saveDraft();
		await page.reload();
		await waitForEditor( page );
		await editor.openDocumentSettingsSidebar();

		const persisted = await page.evaluate( () => {
			const fields = [];
			const walk = ( blocks ) =>
				blocks.forEach( ( block ) => {
					if (
						[
							'pwforms/radio-buttons',
							'pwforms/dropdown',
						].includes( block.name )
					) {
						fields.push( block );
					}
					walk( block.innerBlocks || [] );
				} );
			walk( window.wp.data.select( 'core/block-editor' ).getBlocks() );
			const radio = fields.find(
				( block ) => block.name === 'pwforms/radio-buttons'
			);
			const dropdown = fields.find(
				( block ) => block.name === 'pwforms/dropdown'
			);
			return {
				radio: {
					clientId: radio.clientId,
					defaultMode: radio.attributes.defaultMode,
					defaultValue: radio.attributes.defaultValue,
				},
				dropdown: {
					clientId: dropdown.clientId,
					defaultMode: dropdown.attributes.defaultMode,
					defaultValue: dropdown.attributes.defaultValue,
				},
			};
		} );
		expect( persisted.radio ).toMatchObject( {
			defaultMode: 'custom',
			defaultValue: '=if(%source% > 10, "pro", "basic")',
		} );
		expect( persisted.dropdown ).toMatchObject( {
			defaultMode: 'custom',
			defaultValue: 'Country: (=%source%)',
		} );

		await page.evaluate( ( clientId ) => {
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( clientId );
		}, persisted.radio.clientId );
		await expect(
			sidebar.getByRole( 'textbox', { name: 'Custom default value' } )
		).toHaveValue( '=if(%source% > 10, "pro", "basic")' );
		await expect(
			editor.canvas.getByText( '=if(%source% > 10, "pro", "basic")', {
				exact: true,
			} )
		).toHaveCount( 0 );

		await page.evaluate( ( clientId ) => {
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( clientId );
		}, persisted.dropdown.clientId );
		await expect(
			sidebar.getByRole( 'textbox', { name: 'Custom default value' } )
		).toHaveValue( 'Country: (=%source%)' );
		await expect(
			editor.canvas.getByText( 'Country: (=%source%)', { exact: true } )
		).toHaveCount( 0 );
	} );

	test( 'recalculates two dependent fields immediately on one mounted page', async ( {
		page,
		requestUtils,
	} ) => {
		const fields =
			leaf( 'pwforms/textfield', {
				label: 'Source amount',
				defaultValue: '1',
			} ) +
			leaf( 'pwforms/textfield', {
				label: 'Derived amount',
				defaultValue: '=%Source amount% + 1',
			} ) +
			leaf( 'pwforms/textfield', {
				label: 'Final amount',
				defaultValue: '=%Derived amount% * 2',
			} );
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Live formula chain',
			content: container( 'pwforms/page', { pageIndex: 0 }, fields ),
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Live formula chain landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landing.link );
		const source = page.locator( 'input[name="source-amount"]' );
		const derived = page.locator( 'input[name="derived-amount"]' );
		const final = page.locator( 'input[name="final-amount"]' );
		await expect( source ).toHaveValue( '1' );
		await expect( derived ).toHaveValue( '2' );
		await expect( final ).toHaveValue( '4' );

		await source.fill( '5' );
		await expect( derived ).toHaveValue( '6' );
		await expect( final ).toHaveValue( '12' );
	} );

	test( 'recalculates a multi-page chain, restores an empty touched field, and stores inert output', async ( {
		page,
		requestUtils,
	} ) => {
		const thanks = await requestUtils.createPage( {
			status: 'publish',
			title: 'Formula thanks',
			content: '<p>Formula submission complete.</p>',
		} );
		const buttons = ( previous, next, submit = false ) =>
			container(
				'pwforms/buttons',
				{},
				`${
					previous
						? leaf( 'pwforms/button', {
								text: 'Back',
								action: 'previous',
						  } )
						: ''
				}${
					next
						? leaf( 'pwforms/button', {
								text: 'Next',
								action: 'next',
						  } )
						: ''
				}${
					submit
						? leaf( 'pwforms/button', {
								text: 'Send',
								action: 'submit',
						  } )
						: ''
				}`
			);
		const pageZero = container(
			'pwforms/page',
			{ pageIndex: 0 },
			leaf( 'pwforms/textfield', {
				label: 'Quantity',
				defaultValue: '2',
			} ) + buttons( false, true )
		);
		const pageOne = container(
			'pwforms/page',
			{ pageIndex: 1 },
			leaf( 'pwforms/textfield', {
				label: 'Double',
				defaultValue: '=%Quantity% * 2',
			} ) + buttons( true, true )
		);
		const pageTwo = container(
			'pwforms/page',
			{ pageIndex: 2 },
			leaf( 'pwforms/textfield', {
				label: 'Total',
				defaultValue: '=%Double% + 1',
			} ) +
				leaf( 'pwforms/radio-buttons', {
					label: 'Plan',
					defaultMode: 'custom',
					defaultValue: '=if(%Total% >= 9, "high", "low")',
					options: [
						{ value: 'low', label: 'Low' },
						{ value: 'high', label: 'High' },
					],
				} ) +
				leaf( 'pwforms/dropdown', {
					label: 'Tier',
					placeholder: 'Choose a tier',
					showPlaceholder: true,
					defaultMode: 'custom',
					defaultValue: '=if(%Total% >= 9, "Premium", "Basic")',
					options: [
						{ value: 'basic', label: 'Basic' },
						{ value: 'premium', label: 'Premium' },
					],
				} ) +
				leaf( 'pwforms/textarea', {
					label: 'Inert',
					defaultValue:
						'="</textarea><img src=x onerror=window.__pwformsInjected=1><script>window.__pwformsScriptInjected=1</script>"',
				} ) +
				buttons( true, false, true )
		);
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Formula runtime',
			content: pageZero + pageOne + pageTwo,
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: { meta: { _pwforms_redirect_url: thanks.link } },
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Formula landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landing.link );
		const quantity = page.locator( 'input[name="quantity"]' );
		const double = page.locator( 'input[name="double"]' );
		await expect( quantity ).toHaveValue( '2' );
		await quantity.fill( '3' );
		await page.getByRole( 'button', { name: 'Next' } ).click();
		await expect( double ).toHaveValue( '6' );

		await double.fill( '100' );
		await page.getByRole( 'button', { name: 'Back' } ).click();
		await quantity.fill( '4' );
		await page.getByRole( 'button', { name: 'Next' } ).click();
		await expect( double ).toHaveValue( '8' );
		await page.getByRole( 'button', { name: 'Back' } ).click();
		await expect( quantity ).toHaveValue( '4' );
		await page.getByRole( 'button', { name: 'Next' } ).click();
		await expect( double ).toHaveValue( '8' );

		await double.fill( '' );
		await double.press( 'Backspace' );
		await expect( double ).toHaveValue( '8' );
		await page.getByRole( 'button', { name: 'Next' } ).click();

		await expect( page.locator( 'input[name="total"]' ) ).toHaveValue(
			'9'
		);
		await expect(
			page.locator( 'input[name="plan"][value="high"]' )
		).toBeChecked();
		await expect( page.locator( 'select[name="tier"]' ) ).toHaveValue(
			'premium'
		);
		await expect( page.locator( 'textarea[name="inert"]' ) ).toHaveValue(
			'</textarea><img src=x onerror=window.__pwformsInjected=1><script>window.__pwformsScriptInjected=1</script>'
		);
		await expect( page.locator( 'img[src="x"]' ) ).toHaveCount( 0 );
		expect(
			await page.evaluate( () => window.__pwformsInjected )
		).toBeUndefined();
		expect(
			await page.evaluate( () => window.__pwformsScriptInjected )
		).toBeUndefined();

		await Promise.all( [
			page.waitForURL( thanks.link ),
			page.getByRole( 'button', { name: 'Send' } ).click(),
		] );

		const submissions = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'publish' },
		} );
		expect( submissions ).toHaveLength( 1 );
		expect( submissions[ 0 ].meta._pwforms_payload ).toMatchObject( {
			quantity: '4',
			double: '8',
			total: '9',
			plan: 'high',
			tier: 'premium',
			inert: '',
		} );
	} );
} );
