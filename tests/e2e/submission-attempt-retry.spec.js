/**
 * Visitor retries reuse the submission post after a lost HTTP response.
 *
 * @package PressWOW\Forms\Tests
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

test.describe( 'submission attempt replay', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.deleteAllPages();
		await deleteRecords( requestUtils, 'pwforms_form' );
		await deleteRecords( requestUtils, 'pwforms_submission' );
		await requestUtils
			.rest( { method: 'DELETE', path: '/pwforms-test/v1/captures' } )
			.catch( () => {} );
		await requestUtils
			.rest( {
				method: 'POST',
				path: '/pwforms-test/v1/reset-rate-limit',
			} )
			.catch( () => {} );
	} );

	test( 'reuses one UUID, result, submission, and action after a lost direct response', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Lost response retry',
			content:
				'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->' +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: {
				meta: {
					_pwforms_recipient_email: 'retry@example.org',
					_pwforms_email_subject: 'Lost response retry',
				},
			},
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Lost response landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id },"embedId":"98000000-0000-4000-8000-000000000001"} /-->`,
		} );

		const requestBodies = [];
		page.on( 'request', ( request ) => {
			if (
				'POST' === request.method() &&
				request.url().includes( '/pwforms/v1/submissions' )
			) {
				requestBodies.push( request.postDataJSON() );
			}
		} );

		await page.goto( landing.link );
		await page.evaluate( () => {
			const originalFetch = window.fetch.bind( window );
			let loseNextAcceptedResponse = true;
			window.fetch = async ( input, init ) => {
				const response = await originalFetch( input, init );
				const url = 'string' === typeof input ? input : input.url;
				if (
					loseNextAcceptedResponse &&
					url.includes( '/pwforms/v1/submissions' ) &&
					'POST' === ( init?.method || 'GET' ).toUpperCase()
				) {
					loseNextAcceptedResponse = false;
					await response.clone().text();
					throw new TypeError( 'The accepted response was lost.' );
				}
				return response;
			};
		} );
		await page.getByLabel( 'Name' ).fill( 'Retry visitor' );
		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect( page.getByRole( 'alert' ) ).toBeVisible();
		await expect( page.getByLabel( 'Name' ) ).toHaveValue( 'Retry visitor' );

		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect( page.getByRole( 'status' ) ).toContainText(
			'Thanks. Your submission was sent.'
		);

		expect( requestBodies ).toHaveLength( 2 );
		expect( requestBodies[ 0 ].attempt_id ).toMatch(
			/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/
		);
		expect( requestBodies[ 1 ].attempt_id ).toBe(
			requestBodies[ 0 ].attempt_id
		);

		const submissions = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'publish' },
		} );
		expect( submissions ).toHaveLength( 1 );
		expect( submissions[ 0 ].meta._pwforms_attempt_id ).toBeUndefined();

		const captures = await requestUtils.rest( {
			path: '/pwforms-test/v1/captures',
		} );
		expect(
			captures.mail.filter(
				( message ) => 'Lost response retry' === message.subject
			)
		).toHaveLength( 1 );
	} );
} );
