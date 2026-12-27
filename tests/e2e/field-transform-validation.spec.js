/**
 * Explicit field transforms must reconcile validation rules for the target.
 *
 * @package
 */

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

test.describe( 'Field transform validation reconciliation', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.deleteAllPages();
		await deleteRecords( requestUtils, 'pwforms_form' );
		await deleteRecords( requestUtils, 'pwforms_submission' );
	} );

	test( 'Email to Textarea preserves visibility and rules through UI Undo and Redo', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Textarea atomic transform',
			content:
				'<!-- wp:pwforms/page --><!-- wp:pwforms/textfield {"fieldKey":"message","label":"Message","inputType":"email","visibilityCondition":"=true","validationRules":[{"id":"00000000-0000-4000-8000-000000000001","type":"required","parameters":{},"messageMode":"default","message":""},{"id":"mandatory-email-format","type":"email_format","parameters":{},"messageMode":"default","message":""}]} /--><!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons --><!-- /wp:pwforms/page -->',
		} );

		await admin.visitAdminPage(
			'post.php',
			`post=${ form.id }&action=edit`
		);
		await page.waitForFunction(
			() =>
				window.wp?.data?.select( 'core/block-editor' )?.getBlocks()
					?.length
		);
		await page.evaluate( () => {
			const field = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()[ 0 ].innerBlocks[ 0 ];
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( field.clientId );
		} );

		const switcher = page
			.getByRole( 'toolbar', { name: 'Block tools' } )
			.getByRole( 'button', { name: 'Email', exact: true } );
		await switcher.click();
		await page
			.getByRole( 'menuitem', { name: 'Textarea', exact: true } )
			.click();

		const state = () =>
			page.evaluate( () => {
				const field = window.wp.data
					.select( 'core/block-editor' )
					.getBlocks()[ 0 ].innerBlocks[ 0 ];
				return {
					name: field.name,
					visibility: field.attributes.visibilityCondition,
					rules: field.attributes.validationRules.map(
						( rule ) => rule.type
					),
				};
			} );
		await expect.poll( state ).toEqual( {
			name: 'pwforms/textarea',
			visibility: '=true',
			rules: [ 'required' ],
		} );

		await page.getByRole( 'button', { name: 'Undo' } ).click();
		await expect.poll( state ).toEqual( {
			name: 'pwforms/textfield',
			visibility: '=true',
			rules: [ 'required', 'email_format' ],
		} );
		await page.getByRole( 'button', { name: 'Redo' } ).click();
		await expect.poll( state ).toEqual( {
			name: 'pwforms/textarea',
			visibility: '=true',
			rules: [ 'required' ],
		} );

		await page.evaluate( async () => {
			await window.wp.data.dispatch( 'core/editor' ).savePost();
		} );
		const persisted = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ form.id }`,
			params: { context: 'edit' },
		} );
		expect( persisted.content.raw ).toContain( 'wp:pwforms/textarea' );
		expect( persisted.content.raw ).toContain(
			'"visibilityCondition":"=true"'
		);
		expect( persisted.content.raw ).toContain( '"type":"required"' );
		expect( persisted.content.raw ).not.toContain( 'email_format' );

		await page.reload();
		await page.waitForFunction(
			() =>
				window.wp?.data?.select( 'core/block-editor' )?.getBlocks()
					?.length
		);
		await expect.poll( state ).toEqual( {
			name: 'pwforms/textarea',
			visibility: '=true',
			rules: [ 'required' ],
		} );

		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Textarea atomic transform landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );
		await page.goto( landing.link );
		const textarea = page.locator( 'textarea[name="message"]' );
		await expect( textarea ).toBeVisible();
		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect( textarea ).toHaveAttribute( 'aria-invalid', 'true' );

		const ordinaryText =
			'Ordinary textarea content, deliberately not an email.';
		await textarea.fill( ordinaryText );
		const responsePromise = page.waitForResponse(
			( response ) =>
				response.url().includes( '/pwforms/v1/submissions' ) &&
				response.request().method() === 'POST'
		);
		await page.getByRole( 'button', { name: 'Send' } ).click();
		const response = await responsePromise;
		expect( response.ok() ).toBe( true );

		const submissions = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', status: 'publish', per_page: 10 },
		} );
		expect( submissions ).toHaveLength( 1 );
		expect( submissions[ 0 ].meta._pwforms_payload.message ).toBe(
			ordinaryText
		);
	} );

	test( 'Currency to Email clears source-only attributes through UI Undo, Redo, save, and reload', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Structured attribute cleanup',
			content:
				'<!-- wp:pwforms/page --><!-- wp:pwforms/textfield {"fieldKey":"amount","label":"Amount","inputType":"currency","autocomplete":"current-password","formatPattern":"DD.MM.YYYY","decimalPlaces":4,"decimalSeparator":",","groupingSeparator":"\u0027","currencySymbol":"CHF","currencyPosition":"right","validationRules":[{"id":"00000000-0000-4000-8000-000000000001","type":"required","parameters":{},"messageMode":"default","message":""},{"id":"mandatory-currency-format","type":"currency_format","parameters":{},"messageMode":"default","message":""}]} /--><!-- /wp:pwforms/page -->',
		} );

		await admin.visitAdminPage(
			'post.php',
			`post=${ form.id }&action=edit`
		);
		await page.waitForFunction(
			() =>
				window.wp?.blocks?.getBlockType( 'pwforms/textfield' ) &&
				window.wp?.data?.select( 'core/block-editor' )?.getBlocks()
					?.length
		);
		await page.evaluate( () => {
			const field = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()[ 0 ].innerBlocks[ 0 ];
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( field.clientId );
		} );

		await page
			.getByRole( 'button', {
				name: 'Change field type: Currency Amount',
			} )
			.click();
		await page.getByRole( 'menuitem', { name: 'Email' } ).click();

		const fieldState = () =>
			page.evaluate( () => {
				const attributes = window.wp.data
					.select( 'core/block-editor' )
					.getBlocks()[ 0 ].innerBlocks[ 0 ].attributes;
				return {
					inputType: attributes.inputType,
					rules: attributes.validationRules.map(
						( rule ) => rule.type
					),
					autocomplete: attributes.autocomplete,
					formatPattern: attributes.formatPattern,
					decimalPlaces: attributes.decimalPlaces,
					decimalSeparator: attributes.decimalSeparator,
					groupingSeparator: attributes.groupingSeparator,
					currencySymbol: attributes.currencySymbol,
					currencyPosition: attributes.currencyPosition,
				};
			} );

		await expect.poll( fieldState ).toEqual( {
			inputType: 'email',
			rules: [ 'required', 'email_format' ],
			autocomplete: undefined,
			formatPattern: undefined,
			decimalPlaces: undefined,
			decimalSeparator: undefined,
			groupingSeparator: undefined,
			currencySymbol: undefined,
			currencyPosition: undefined,
		} );

		await page.getByRole( 'button', { name: 'Undo' } ).click();
		await expect.poll( fieldState ).toEqual( {
			inputType: 'currency',
			rules: [ 'required', 'currency_format' ],
			autocomplete: 'current-password',
			formatPattern: 'DD.MM.YYYY',
			decimalPlaces: 4,
			decimalSeparator: ',',
			groupingSeparator: "'",
			currencySymbol: 'CHF',
			currencyPosition: 'right',
		} );
		await page.getByRole( 'button', { name: 'Redo' } ).click();
		await expect.poll( fieldState ).toEqual( {
			inputType: 'email',
			rules: [ 'required', 'email_format' ],
			autocomplete: undefined,
			formatPattern: undefined,
			decimalPlaces: undefined,
			decimalSeparator: undefined,
			groupingSeparator: undefined,
			currencySymbol: undefined,
			currencyPosition: undefined,
		} );

		await page.evaluate( async () => {
			await window.wp.data.dispatch( 'core/editor' ).savePost();
		} );
		const persisted = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ form.id }`,
			params: { context: 'edit' },
		} );
		expect( persisted.content.raw ).toContain( '"inputType":"email"' );
		expect( persisted.content.raw ).toContain( 'email_format' );
		expect( persisted.content.raw ).not.toContain( 'currency_format' );
		[
			'autocomplete',
			'formatPattern',
			'decimalPlaces',
			'decimalSeparator',
			'groupingSeparator',
			'currencySymbol',
			'currencyPosition',
		].forEach( ( attribute ) => {
			expect( persisted.content.raw ).not.toContain( `"${ attribute }"` );
		} );

		await page.reload();
		await page.waitForFunction(
			() =>
				window.wp?.data?.select( 'core/block-editor' )?.getBlocks()
					?.length
		);
		await expect.poll( fieldState ).toEqual( {
			inputType: 'email',
			rules: [ 'required', 'email_format' ],
			autocomplete: 'off',
			formatPattern: '',
			decimalPlaces: 2,
			decimalSeparator: '.',
			groupingSeparator: '',
			currencySymbol: '',
			currencyPosition: 'left',
		} );
	} );

	test( 'Email to Phone is one undoable validation transaction and persists Phone validation', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const required = {
			id: '00000000-0000-4000-8000-000000000001',
			type: 'required',
			parameters: {},
			messageMode: 'custom',
			message: 'Please enter a phone number.',
		};
		const emailFormat = {
			id: 'mandatory-email-format',
			type: 'email_format',
			parameters: {},
			messageMode: 'custom',
			message: 'Use a work address.',
		};
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Transform validation form',
			content: `<!-- wp:pwforms/page --><!-- wp:pwforms/textfield ${ JSON.stringify(
				{
					fieldKey: 'message',
					label: 'Message',
					inputType: 'email',
					validationRules: [ required, emailFormat ],
				}
			) } /--><!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons --><!-- /wp:pwforms/page -->`,
		} );

		await admin.visitAdminPage(
			'post.php',
			`post=${ form.id }&action=edit`
		);
		await page.waitForFunction(
			() =>
				window.wp?.blocks?.getBlockType( 'pwforms/textfield' ) &&
				window.wp?.data?.select( 'core/block-editor' )?.getBlocks()
					?.length
		);

		await page.evaluate( () => {
			const field = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()[ 0 ]
				.innerBlocks.find(
					( block ) => block.name === 'pwforms/textfield'
				);
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( field.clientId );
		} );

		await page
			.getByRole( 'button', { name: 'Change field type: Email' } )
			.click();
		await page.getByRole( 'menuitem', { name: 'Phone' } ).click();

		const fieldState = () =>
			page.evaluate( () => {
				const field = window.wp.data
					.select( 'core/block-editor' )
					.getBlocks()[ 0 ]
					.innerBlocks.find(
						( block ) => block.name === 'pwforms/textfield'
					);
				return {
					inputType: field.attributes.inputType,
					rules: field.attributes.validationRules.map(
						( rule ) => rule.type
					),
				};
			} );

		await expect.poll( fieldState ).toEqual( {
			inputType: 'tel',
			rules: [ 'required', 'phone_format' ],
		} );

		await page.getByRole( 'button', { name: 'Undo' } ).click();
		await expect.poll( fieldState ).toEqual( {
			inputType: 'email',
			rules: [ 'required', 'email_format' ],
		} );
		await expect(
			page.getByRole( 'button', { name: 'Redo' } )
		).toBeEnabled();
		await page.getByRole( 'button', { name: 'Redo' } ).click();
		await expect.poll( fieldState ).toEqual( {
			inputType: 'tel',
			rules: [ 'required', 'phone_format' ],
		} );

		const save = await page.evaluate( async () => {
			const dispatch = window.wp.data.dispatch( 'core/editor' );
			await dispatch.savePost();
			const select = window.wp.data.select( 'core/editor' );
			return {
				locked: select.isPostSavingLocked(),
				saving: select.isSavingPost(),
			};
		} );
		expect( save ).toEqual( { locked: false, saving: false } );

		const persisted = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ form.id }`,
			params: { context: 'edit' },
		} );
		expect( persisted.content.raw ).toContain( '"inputType":"tel"' );
		expect( persisted.content.raw ).not.toContain( 'email_format' );
		expect( persisted.content.raw ).toContain( 'phone_format' );

		await page.reload();
		await page.waitForFunction(
			() =>
				window.wp?.data?.select( 'core/block-editor' )?.getBlocks()
					?.length
		);
		const reloadedTypes = await page.evaluate( () => {
			const pageBlock = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()[ 0 ];
			const field = pageBlock.innerBlocks.find(
				( block ) => block.name === 'pwforms/textfield'
			);
			return {
				inputType: field.attributes.inputType,
				rules: field.attributes.validationRules.map(
					( rule ) => rule.type
				),
			};
		} );
		expect( reloadedTypes ).toEqual( {
			inputType: 'tel',
			rules: [ 'required', 'phone_format' ],
		} );

		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Transform validation landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );
		await page.goto( landing.link );
		const phone = page.locator( 'input[name="message"]' );
		await expect( phone ).toHaveAttribute( 'type', 'tel' );
		await phone.fill( 'deliberately not a phone' );
		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect( phone ).toHaveAttribute( 'aria-invalid', 'true' );
		await phone.fill( '+41 44 123 45 67' );
		const responsePromise = page.waitForResponse(
			( response ) =>
				response.url().includes( '/pwforms/v1/submissions' ) &&
				response.request().method() === 'POST'
		);
		await page.getByRole( 'button', { name: 'Send' } ).click();
		const response = await responsePromise;
		expect( response.ok() ).toBe( true );

		const submissions = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', status: 'publish', per_page: 10 },
		} );
		expect( submissions ).toHaveLength( 1 );
		expect( submissions[ 0 ].meta._pwforms_payload.message ).toBe(
			'+41 44 123 45 67'
		);
	} );
} );
