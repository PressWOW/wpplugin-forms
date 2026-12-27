/**
 * Browser/API regression for expired multi-page drafts.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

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

test.describe( 'multi-page draft retention', () => {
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
		await requestUtils
			.rest( {
				method: 'POST',
				path: '/pwforms-test/v1/retention/reset',
			} )
			.catch( () => {} );
	} );

	test( 'rejects an aged browser credential and cleanup erases the entire draft aggregate', async ( {
		page,
		requestUtils,
	} ) => {
		const marker = 'EXPIRED DRAFT PII e2e-37ac9';
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Expired draft retention form',
			content:
				'<!-- wp:pwforms/page {"pageIndex":0} -->' +
				'<!-- wp:pwforms/textfield {"fieldKey":"private_name","label":"Private name"} /-->' +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- /wp:pwforms/buttons -->' +
				'<!-- /wp:pwforms/page -->' +
				'<!-- wp:pwforms/page {"pageIndex":1} -->' +
				'<!-- wp:pwforms/textarea {"fieldKey":"notes","label":"Notes"} /-->' +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Back","action":"previous"} /--><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->' +
				'<!-- /wp:pwforms/page -->',
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Expired draft retention landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landing.link );
		await page.getByLabel( 'Private name' ).fill( marker );
		const created = page.waitForResponse(
			( response ) =>
				response.request().method() === 'POST' &&
				new URL( response.url() ).pathname.endsWith(
					'/pwforms/v1/responses'
				)
		);
		await page.getByRole( 'button', { name: 'Next' } ).click();
		const draft = await ( await created ).json();
		await expect( page.getByLabel( 'Notes' ) ).toBeVisible();
		await page.getByRole( 'button', { name: 'Back' } ).click();
		await expect( page.getByLabel( 'Private name' ) ).toHaveValue( marker );

		await requestUtils.rest( {
			method: 'POST',
			path: `/pwforms-test/v1/retention/expire/${ draft.response_id }`,
		} );
		const changedMarker = `${ marker } changed after expiry`;
		await page.getByLabel( 'Private name' ).fill( changedMarker );
		const rejected = page.waitForResponse(
			( response ) =>
				new URL( response.url() ).pathname.endsWith(
					`/pwforms/v1/responses/${ draft.response_id }`
				) && [ 'PATCH', 'POST' ].includes( response.request().method() )
		);
		await page.getByRole( 'button', { name: 'Next' } ).click();
		expect( ( await rejected ).status() ).toBe( 403 );
		await expect( page.getByRole( 'alert' ) ).toContainText(
			'This saved form response has expired'
		);
		await expect( page.getByLabel( 'Private name' ) ).toHaveValue(
			changedMarker
		);

		const report = await requestUtils.rest( {
			method: 'POST',
			path: '/pwforms-test/v1/retention/cleanup',
		} );
		expect( report.deleted ).toBe( 1 );
		const erased = await requestUtils.rest( {
			path: `/pwforms-test/v1/retention/response/${ draft.response_id }`,
		} );
		expect( erased ).toEqual( { exists: false, meta_count: 0 } );
		for ( const operation of [
			{
				method: 'PATCH',
				suffix: '',
				data: { page_index: 0, values: { private_name: marker } },
			},
			{ method: 'POST', suffix: '/complete', data: { values: {} } },
			{ method: 'DELETE', suffix: '' },
		] ) {
			const denied = await page.request.fetch(
				new URL(
					`/wp-json/pwforms/v1/responses/${ draft.response_id }${ operation.suffix }`,
					landing.link
				).toString(),
				{
					method: operation.method,
					headers: {
						'Content-Type': 'application/json',
						'X-PWForms-Token': draft.token,
					},
					data: operation.data,
				}
			);
			expect( denied.status() ).toBeGreaterThanOrEqual( 400 );
			expect( denied.status() ).toBeLessThan( 500 );
		}

		await page.reload();
		await page.getByLabel( 'Private name' ).fill( 'fresh attempt' );
		const recreated = page.waitForResponse(
			( response ) =>
				response.request().method() === 'POST' &&
				new URL( response.url() ).pathname.endsWith(
					'/pwforms/v1/responses'
				)
		);
		await page.getByRole( 'button', { name: 'Next' } ).click();
		const nextDraft = await ( await recreated ).json();
		expect( nextDraft.response_id ).not.toBe( draft.response_id );
	} );
} );
