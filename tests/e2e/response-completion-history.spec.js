/**
 * Browser-history regression for completed multi-page responses.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const { chromium } = require( '@playwright/test' );

const TWO_PAGE_FORM =
	'<!-- wp:pwforms/page {"pageIndex":0} -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->' +
	'<!-- wp:pwforms/page {"pageIndex":1} -->' +
	'<!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Back","action":"previous"} /--><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->';

const createResponsePattern =
	/\/pwforms\/v1\/responses(?:\/|\?|$)|pwforms%2Fv1%2Fresponses(?:%2F|&|$)/i;

const isCreateResponse = ( response ) =>
	response.request().method() === 'POST' &&
	createResponsePattern.test( response.url() ) &&
	! /responses(?:%2F|\/)\d+/i.test( response.url() );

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

test.describe( 'completed response browser history', () => {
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

	test( 'Back never restores a completed token while a sibling draft remains active', async ( {
		requestUtils,
	} ) => {
		const thanks = await requestUtils.createPage( {
			status: 'publish',
			title: 'Completion history thanks',
			content: '<p>Redirect complete.</p>',
		} );
		const formPost = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Completion history form',
			content: TWO_PAGE_FORM,
			meta: { _pwforms_redirect_url: thanks.link },
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Completion history landing',
			content:
				`<!-- wp:pwforms/form {"formId":${ formPost.id },"embedId":"a1000000-0000-4000-8000-000000000001"} /-->` +
				`<!-- wp:pwforms/form {"formId":${ formPost.id },"embedId":"a1000000-0000-4000-8000-000000000002"} /-->`,
		} );

		// Playwright passes --disable-back-forward-cache and uses headless shell by
		// default; launch full Chromium without that flag so BFCache activates.
		const bfBrowser = await chromium.launch( {
			channel: 'chromium',
			ignoreDefaultArgs: [ '--disable-back-forward-cache' ],
		} );
		const visitorContext = await bfBrowser.newContext( {
			storageState: { cookies: [], origins: [] },
		} );
		// WordPress's do_favicon() returns a 302 redirect on /favicon.ico, which
		// evicts frozen BFCache entries with NetworkRequestRedirected during rapid
		// back/forward navigation in full Chromium.
		await visitorContext.route( '**/favicon.ico', ( route ) =>
			route.fulfill( { status: 204 } )
		);
		const visitor = await visitorContext.newPage();
		try {
			await visitor.goto( landing.link );
			let forms = visitor.locator( '[data-pwforms-form]' );
			await expect( forms ).toHaveCount( 2 );

			const createDraft = async ( index, name, message ) => {
				const instance = forms.nth( index );
				await instance.getByLabel( 'Name' ).fill( name );
				const created = visitor.waitForResponse( isCreateResponse );
				await instance.getByRole( 'button', { name: 'Next' } ).click();
				const body = await ( await created ).json();
				await expect(
					instance.locator( '.pwforms-page[data-page-index="1"]' )
				).toBeVisible();
				await instance.getByLabel( 'Message' ).fill( message );
				return body.response_id;
			};

			const completedId = await createDraft(
				0,
				'Completed visitor',
				'Completed payload'
			);
			const activeId = await createDraft(
				1,
				'Active visitor',
				'Active draft survives'
			);

			await Promise.all( [
				visitor.waitForURL( thanks.link ),
				forms.nth( 0 ).getByRole( 'button', { name: 'Send' } ).click(),
			] );

			const completedRequests = [];
			visitor.on( 'request', ( request ) => {
				if ( request.url().includes( `/responses/${ completedId }` ) ) {
					completedRequests.push( request.url() );
				}
			} );

			const assertRestoredState = async () => {
				forms = visitor.locator( '[data-pwforms-form]' );
				const completed = forms.nth( 0 );
				const active = forms.nth( 1 );
				await expect( completed ).toHaveAttribute(
					'data-pwforms-redirect-completed',
					'true'
				);
				await expect(
					completed.locator( '.pwforms-form__content' )
				).toBeHidden();
				await expect(
					completed.locator( '[data-pwforms-message]' )
				).toContainText( /submission was sent/i );
				await expect( active.getByLabel( 'Message' ) ).toHaveValue(
					'Active draft survives'
				);
				await expect(
					active.getByRole( 'button', { name: 'Send' } )
				).toBeEnabled();
			};

			await visitor.goBack( { waitUntil: 'commit' } );
			await assertRestoredState();
			await visitor.evaluate( () => {
				document
					.querySelector( '[data-pwforms-form]' )
					.dispatchEvent(
						new Event( 'submit', {
							bubbles: true,
							cancelable: true,
						} )
					);
			} );
			await expect.poll( () => completedRequests.length ).toBe( 0 );

			await visitor.goForward( { waitUntil: 'commit' } );
			await expect( visitor ).toHaveURL( thanks.link );
			await visitor.goBack( { waitUntil: 'commit' } );
			await assertRestoredState();
			await expect.poll( () => completedRequests.length ).toBe( 0 );

			// The sibling's unfinished draft and token remain usable after both
			// history restorations.
			const activeCompletion = visitor.waitForRequest( ( request ) =>
				request.url().includes( `/responses/${ activeId }/complete` )
			);
			await forms.nth( 1 ).getByRole( 'button', { name: 'Send' } ).click();
			await activeCompletion;
			await expect( visitor ).toHaveURL( thanks.link );
		} finally {
			await visitorContext.close();
			await bfBrowser.close();
		}
	} );
} );
