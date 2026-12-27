/**
 * Pagination action availability regressions for ISSUE-017.
 *
 * @package PressWOW\Forms\Tests
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

async function cleanContent( requestUtils ) {
	await requestUtils.deleteAllPages();
	for ( const type of [ 'pwforms_form', 'pwforms_submission' ] ) {
		const records = await requestUtils.rest( {
			path: `/wp/v2/${ type }`,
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
					path: `/wp/v2/${ type }/${ record.id }`,
					params: { force: true },
				} )
			)
		);
	}
}

async function waitForFormsEditor( page ) {
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/page' ) &&
			window.wp?.data?.select( 'core/block-editor' )
	);
}

async function publishedForm( requestUtils, title ) {
	const forms = await requestUtils.rest( {
		path: '/wp/v2/pwforms_form',
		params: {
			context: 'edit',
			search: title,
			per_page: 10,
			status: 'publish',
		},
	} );
	return forms.find( ( form ) => form.title.raw === title );
}

async function publicLanding( requestUtils, formId, title ) {
	return requestUtils.createPage( {
		status: 'publish',
		title,
		content: `<!-- wp:pwforms/form {"formId":${ formId }} /-->`,
	} );
}

test.describe( 'pagination action availability', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await cleanContent( requestUtils );
		await requestUtils
			.rest( {
				method: 'POST',
				path: '/pwforms-test/v1/reset-rate-limit',
			} )
			.catch( () => {} );
	} );

	test( 'the editor diagnoses single-page Next and Previous and the public form disables both', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const title = 'ISSUE-017 One Page Availability';
		await admin.createNewPost( { postType: 'pwforms_form', title } );
		await waitForFormsEditor( page );

		const ids = await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			const previous = createBlock( 'pwforms/button', {
				text: 'Authored Back',
				action: 'previous',
			} );
			const next = createBlock( 'pwforms/button', {
				text: 'Authored Continue',
				action: 'next',
			} );
			const submit = createBlock( 'pwforms/button', {
				text: 'Authored Send',
				action: 'submit',
			} );
			const buttons = createBlock( 'pwforms/buttons', {}, [
				previous,
				next,
				submit,
			] );
			const formPage = createBlock(
				'pwforms/page',
				{ pageIndex: 0 },
				[ buttons ]
			);
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			dispatch.resetBlocks( [ formPage ] );
			dispatch.selectBlock( previous.clientId );
			return { previous: previous.clientId, next: next.clientId };
		} );

		await editor.openDocumentSettingsSidebar();
		const sidebar = page.getByRole( 'region', { name: 'Editor settings' } );
		await expect(
			sidebar.getByText( 'Previous has no earlier Form Page.', {
				exact: false,
			} )
		).toBeVisible();
		await page.evaluate( ( clientId ) => {
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( clientId );
		}, ids.next );
		await expect(
			sidebar.getByText( 'Next has no later Form Page.', { exact: false } )
		).toBeVisible();

		await editor.publishPost();
		const form = await publishedForm( requestUtils, title );
		expect( form ).toBeDefined();
		const landing = await publicLanding(
			requestUtils,
			form.id,
			'ISSUE-017 One Page Landing'
		);

		await page.goto( landing.link );
		const publicForm = page.locator( 'form[data-pwforms-form]' );
		const previous = publicForm.getByRole( 'button', {
			name: 'Authored Back',
		} );
		const next = publicForm.getByRole( 'button', {
			name: 'Authored Continue',
		} );
		await expect( previous ).toBeDisabled();
		await expect( previous ).toHaveAttribute(
			'data-pwforms-action-unavailable',
			'no-previous-page'
		);
		await expect( next ).toBeDisabled();
		await expect( next ).toHaveAttribute(
			'data-pwforms-action-unavailable',
			'no-next-page'
		);
		await expect(
			publicForm.getByRole( 'button', { name: 'Authored Send' } )
		).toBeEnabled();
	} );

	test( 'first and final boundaries follow conditional route changes without disabling valid controls', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const title = 'ISSUE-017 Conditional Availability';
		await admin.createNewPost( { postType: 'pwforms_form', title } );
		await waitForFormsEditor( page );

		const ids = await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			const button = ( text, action ) =>
				createBlock( 'pwforms/button', { text, action } );
			const firstPrevious = button( 'Start Back', 'previous' );
			const firstNext = button( 'Start Continue', 'next' );
			const finalPrevious = button( 'Final Back', 'previous' );
			const finalNext = button( 'Final Continue', 'next' );
			const finalSubmit = button( 'Finish', 'submit' );
			const finalReset = button( 'Clear Route', 'reset' );
			const pages = [
				createBlock( 'pwforms/page', { pageIndex: 0 }, [
					createBlock( 'pwforms/textfield', {
						fieldKey: 'gate',
						label: 'Gate',
					} ),
					createBlock( 'pwforms/buttons', {}, [
						firstPrevious,
						firstNext,
					] ),
				] ),
				createBlock(
					'pwforms/page',
					{
						pageIndex: 1,
						visibilityCondition: '=isEmpty(%gate%)',
					},
					[
						createBlock( 'pwforms/textfield', {
							fieldKey: 'middle',
							label: 'Middle',
						} ),
						createBlock( 'pwforms/buttons', {}, [
							button( 'Middle Back', 'previous' ),
							button( 'Middle Continue', 'next' ),
							button( 'Middle Clear', 'reset' ),
						] ),
					]
				),
				createBlock( 'pwforms/page', { pageIndex: 2 }, [
					createBlock( 'pwforms/textarea', {
						fieldKey: 'details',
						label: 'Details',
					} ),
					createBlock( 'pwforms/buttons', {}, [
						finalPrevious,
						finalNext,
						finalSubmit,
						finalReset,
					] ),
				] ),
			];
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			dispatch.resetBlocks( pages );
			dispatch.selectBlock( firstPrevious.clientId );
			return {
				firstPrevious: firstPrevious.clientId,
				finalNext: finalNext.clientId,
			};
		} );

		await editor.openDocumentSettingsSidebar();
		const sidebar = page.getByRole( 'region', { name: 'Editor settings' } );
		await expect(
			sidebar.getByText( 'Previous has no earlier Form Page.', {
				exact: false,
			} )
		).toBeVisible();
		await page.evaluate( ( clientId ) => {
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( clientId );
		}, ids.finalNext );
		await expect(
			sidebar.getByText( 'Next has no later Form Page.', { exact: false } )
		).toBeVisible();

		await editor.publishPost();
		const form = await publishedForm( requestUtils, title );
		expect( form ).toBeDefined();
		const landing = await publicLanding(
			requestUtils,
			form.id,
			'ISSUE-017 Conditional Landing'
		);

		await page.goto( landing.link );
		const page0 = page.locator( '.pwforms-page[data-page-index="0"]' );
		const page1 = page.locator( '.pwforms-page[data-page-index="1"]' );
		const page2 = page.locator( '.pwforms-page[data-page-index="2"]' );
		await expect( page0 ).toBeVisible();
		await expect(
			page0.getByRole( 'button', { name: 'Start Back' } )
		).toBeDisabled();
		await expect(
			page0.getByRole( 'button', { name: 'Start Continue' } )
		).toBeEnabled();

		await page0.getByRole( 'textbox', { name: 'Gate' } ).fill( 'skip' );
		await page0
			.getByRole( 'button', { name: 'Start Continue' } )
			.click();
		await expect( page1 ).toBeHidden();
		await expect( page2 ).toBeVisible();
		await expect(
			page2.getByRole( 'button', { name: 'Final Back' } )
		).toBeEnabled();
		await expect(
			page2.getByRole( 'button', { name: 'Final Continue' } )
		).toBeDisabled();
		await expect(
			page2.getByRole( 'button', { name: 'Finish' } )
		).toBeEnabled();
		await expect(
			page2.getByRole( 'button', { name: 'Clear Route' } )
		).toBeEnabled();

		await page2.getByRole( 'button', { name: 'Final Back' } ).click();
		await expect( page0 ).toBeVisible();
		await page0.getByRole( 'textbox', { name: 'Gate' } ).fill( '' );
		await page0
			.getByRole( 'button', { name: 'Start Continue' } )
			.click();
		await expect( page1 ).toBeVisible();
		await expect(
			page1.getByRole( 'button', { name: 'Middle Back' } )
		).toBeEnabled();
		await expect(
			page1.getByRole( 'button', { name: 'Middle Continue' } )
		).toBeEnabled();
		await expect(
			page1.getByRole( 'button', { name: 'Middle Clear' } )
		).toBeEnabled();

		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await page1.getByRole( 'button', { name: 'Middle Clear' } ).click();
		await expect( page0 ).toBeVisible();
	} );
} );
