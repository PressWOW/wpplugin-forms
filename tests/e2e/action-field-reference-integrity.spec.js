/**
 * Real editor and public-flow coverage for stale action field references.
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

test.describe( 'Action field-reference integrity', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.deleteAllPages();
		await deleteRecords( requestUtils, 'pwforms_form' );
		await deleteRecords( requestUtils, 'pwforms_submission' );
	} );

	test( 'blocks a stale sensitive mapping in the editor and fails closed on the public form', async ( {
		admin,
		browser,
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Stale action reference',
			content:
				'<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /-->' +
				'<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password"} /-->' +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Register","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: {
				meta: {
					_pwforms_actions: [
						{
							id: '91000000-0000-4000-8000-000000000001',
							type: 'register_user',
							requirement: '',
							settings: {
								emailField: 'email',
								usernameField: '',
								passwordField: 'password',
								firstNameField: '',
								lastNameField: '',
								displayNameField: '',
								websiteField: '',
								role: 'subscriber',
								notifyUser: false,
								notifyAdmin: false,
								userIdOutput: 'User ID',
							},
						},
					],
				},
			},
		} );

		await admin.editPost( form.id );
		await page.waitForFunction( () =>
			window.wp?.blocks?.getBlockType( 'pwforms/textfield' )
		);
		await page.evaluate( () => {
			const store = window.wp.data.select( 'core/block-editor' );
			const password = store
				.getBlocks()
				.find( ( block ) => block.attributes?.fieldKey === 'password' );
			window.wp.data
				.dispatch( 'core/block-editor' )
				.removeBlock( password.clientId );
		} );

		const actionReferenceNotice = page
			.locator( '.editor-notices, .components-notice' )
			.filter( { hasText: /invalid action reference/i } )
			.first();
		await expect( actionReferenceNotice ).toBeVisible();
		await expect
			.poll( () =>
				page.evaluate( () =>
					window.wp.data.select( 'core/editor' ).isPostSavingLocked()
				)
			)
			.toBe( true );
		await expect(
			page.getByRole( 'button', { name: /Save/ } ).first()
		).toBeDisabled();

		await page.evaluate( () =>
			window.wp.data.dispatch( 'core/editor' ).undo()
		);
		await expect
			.poll( () =>
				page.evaluate( () =>
					window.wp.data.select( 'core/editor' ).isPostSavingLocked()
				)
			)
			.toBe( false );

		const stored = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ form.id }`,
			params: { context: 'edit' },
		} );
		const staleActions = structuredClone( stored.meta._pwforms_actions );
		staleActions[ 0 ].settings.passwordField = 'deleted';
		await requestUtils.rest( {
			method: 'POST',
			path: `/pwforms-test/v1/raw-actions/${ form.id }`,
			data: { actions: staleActions },
		} );
		await page.reload();
		await expect( actionReferenceNotice ).toBeVisible();

		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Stale action public landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );
		const context = await browser.newContext();
		const visitor = await context.newPage();
		await visitor.goto( landing.link );
		await visitor.getByLabel( 'Email' ).fill( 'person@example.org' );
		await visitor.getByLabel( 'Password' ).fill( 'Exact password 2026' );
		const response = visitor.waitForResponse(
			( candidate ) =>
				candidate.request().method() === 'POST' &&
				candidate.url().includes( '/pwforms/v1/submissions' )
		);
		await visitor.getByRole( 'button', { name: 'Register' } ).click();
		expect( ( await response ).status() ).toBe( 400 );
		await context.close();
	} );
} );
