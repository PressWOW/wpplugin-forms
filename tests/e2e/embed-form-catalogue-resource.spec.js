/**
 * Reusable-form catalogue resource-state regressions.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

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

const seedForm = ( requestUtils, title ) =>
	requestUtils.createRecord( 'pwforms_form', {
		status: 'publish',
		title,
		content:
			'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->' +
			'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
	} );

async function insertEmbed( { admin, editor, page }, title ) {
	await admin.createNewPost( { title } );
	await page.waitForFunction( () =>
		Boolean( window.wp?.blocks?.getBlockType( 'pwforms/form' ) )
	);
	await editor.insertBlock( { name: 'pwforms/form' } );
	await editor.openDocumentSettingsSidebar();
}

const selectedFormPicker = ( page ) =>
	page.getByRole( 'combobox', { name: 'Selected form' } );

test.describe( 'embed form catalogue resource state', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await deleteExistingForms( requestUtils );
	} );

	test( 'revalidates after a form is published while Gutenberg remains mounted', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await seedForm( requestUtils, 'Catalogue Form A' );
		await insertEmbed( { admin, editor, page }, 'Catalogue Host' );

		const picker = selectedFormPicker( page );
		await expect( picker.locator( 'option' ) ).toContainText( [
			'Select a form',
			'Catalogue Form A',
		] );

		await seedForm( requestUtils, 'Catalogue Form B' );
		await page.getByRole( 'heading', { name: 'Catalogue Host' } ).focus();
		await picker.focus();

		await expect( picker.locator( 'option' ) ).toContainText( [
			'Select a form',
			'Catalogue Form A',
			'Catalogue Form B',
		] );
	} );

	test( 'an older catalogue response cannot replace a newer selected-form generation', async ( {
		admin,
		editor,
		page,
	} ) => {
		let releaseOlder;
		const olderReleased = new Promise( ( resolve ) => {
			releaseOlder = resolve;
		} );
		let olderRequestSeen;
		const olderSeen = new Promise( ( resolve ) => {
			olderRequestSeen = resolve;
		} );

		await page.route( '**/wp-json/pwforms/v1/forms**', async ( route ) => {
			const url = new URL( route.request().url() );
			const selected = url.searchParams.get( 'selected_form_id' );
			if ( selected === '0' ) {
				olderRequestSeen();
				await olderReleased;
				await route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( [
						{ id: 1, title: 'Stale Catalogue Form' },
					] ),
				} );
				return;
			}

			await route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify( [
					{ id: 999, title: 'Newest Catalogue Form' },
				] ),
			} );
		} );

		await insertEmbed( { admin, editor, page }, 'Catalogue Ordering Host' );
		await olderSeen;
		await page.evaluate( () => {
			const store = window.wp.data.select( 'core/block-editor' );
			const embed = store
				.getBlocks()
				.find( ( block ) => block.name === 'pwforms/form' );
			window.wp.data
				.dispatch( 'core/block-editor' )
				.updateBlockAttributes( embed.clientId, { formId: 999 } );
		} );

		const picker = selectedFormPicker( page );
		await expect( picker.locator( 'option' ) ).toContainText( [
			'Select a form',
			'Newest Catalogue Form',
		] );
		releaseOlder();
		await expect(
			picker.locator( 'option', { hasText: 'Stale Catalogue Form' } )
		).toHaveCount( 0 );
	} );
} );
