/**
 * Browser regression for destructive multi-page Reset abandonment.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const isSemanticDelete = ( request ) =>
	request.method() === 'DELETE' ||
	( request.method() === 'POST' &&
		request.headers()[ 'x-http-method-override' ]?.toUpperCase() ===
			'DELETE' );

const isAbandonmentResponse = ( response, responseId ) =>
	new URL( response.url() ).pathname.endsWith(
		`/pwforms/v1/responses/${ responseId }`
	) && isSemanticDelete( response.request() );

async function deleteRecords( requestUtils, type ) {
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

test.describe( 'multi-page Reset abandonment', () => {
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

	test( 'Reset erases the old PII draft and the next attempt receives a new identity', async ( {
		page,
		requestUtils,
	} ) => {
		const privateValue = 'PII MUST BE ERASED reset-e2e-1f837';
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Reset abandonment privacy form',
			content:
				'<!-- wp:pwforms/page {"pageIndex":0} -->' +
				'<!-- wp:pwforms/textfield {"fieldKey":"private_name","label":"Private name","defaultValue":"Authored default"} /-->' +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- /wp:pwforms/buttons -->' +
				'<!-- /wp:pwforms/page -->' +
				'<!-- wp:pwforms/page {"pageIndex":1} -->' +
				'<!-- wp:pwforms/textarea {"fieldKey":"notes","label":"Notes","defaultValue":"Authored note"} /-->' +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Back","action":"previous"} /--><!-- wp:pwforms/button {"text":"Reset everything","action":"reset"} /--><!-- /wp:pwforms/buttons -->' +
				'<!-- /wp:pwforms/page -->',
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Reset abandonment landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landing.link );
		const privateInput = page.getByLabel( 'Private name' );
		await privateInput.fill( privateValue );
		const firstCreate = page.waitForResponse(
			( response ) =>
				response.url().includes( '/pwforms/v1/responses' ) &&
				response.request().method() === 'POST' &&
				! response.url().endsWith( '/complete' )
		);
		await page.getByRole( 'button', { name: 'Next' } ).click();
		const firstDraft = await ( await firstCreate ).json();
		await expect( page.getByLabel( 'Notes' ) ).toBeVisible();
		await page.getByLabel( 'Notes' ).fill( 'Unsubmitted page-two text' );

		const resetAccepted = new Promise( ( resolve ) => {
			page.once( 'dialog', async ( dialog ) => {
				await dialog.accept();
				resolve();
			} );
		} );
		const deletion = page.waitForResponse( ( response ) =>
			isAbandonmentResponse( response, firstDraft.response_id )
		);
		await page.getByRole( 'button', { name: 'Reset everything' } ).click();
		await resetAccepted;
		expect( ( await deletion ).status() ).toBe( 204 );

		await expect( privateInput ).toBeVisible();
		await expect( privateInput ).toHaveValue( 'Authored default' );
		const remainingDrafts = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: {
				context: 'edit',
				per_page: 100,
				status: 'draft,pending',
			},
		} );
		expect(
			remainingDrafts.some(
				( draft ) =>
					draft.id === firstDraft.response_id ||
					JSON.stringify( draft ).includes( privateValue )
			)
		).toBe( false );

		const secondCreate = page.waitForResponse(
			( response ) =>
				response.url().includes( '/pwforms/v1/responses' ) &&
				response.request().method() === 'POST' &&
				! response.url().endsWith( '/complete' )
		);
		await page.getByRole( 'button', { name: 'Next' } ).click();
		const secondDraft = await ( await secondCreate ).json();
		expect( secondDraft.response_id ).not.toBe( firstDraft.response_id );
	} );
} );
