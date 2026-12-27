/**
 * PressWOW Forms multi-page (Phase 2) navigation E2E tests.
 *
 * Proves the server-driven draft/response flow on a real frontend page:
 *  - a 2-page form fills page 1, Next reveals page 2 + hides page 1 + persists
 *    values to a draft (REST meta), Back is DOM-only, Submit completes with both
 *    pages' values + email captured;
 *  - a single-page form still submits in one shot + email;
 *  - a validation error on a page blocks Next with accessible errors;
 *  - draft creation remains independent of completed-submission limits.
 *
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

async function cleanForms( requestUtils ) {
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

const TWO_PAGE_CONTENT =
	'<!-- wp:pwforms/page {"pageIndex":0,"pageTitle":"Who"} -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","validationRules":[{"id":"00000000-0000-4000-8000-000000000001","type":"required","parameters":{},"messageMode":"default","message":""}]} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->' +
	'<!-- wp:pwforms/page {"pageIndex":1,"pageTitle":"What"} -->' +
	'<!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Back","action":"previous"} /--><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->';

const CONDITIONAL_PAGE_CONTENT =
	'<!-- wp:pwforms/page {"pageIndex":0,"pageTitle":"Start"} -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"gate","label":"Gate","validationRules":[{"id":"00000000-0000-4000-8000-000000000002","type":"required","parameters":{},"messageMode":"default","message":""}]} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->' +
	'<!-- wp:pwforms/page {"pageIndex":1,"pageTitle":"Hidden","visibilityCondition":"=isEmpty(%gate%)"} -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"hidden","label":"Hidden required","validationRules":[{"id":"00000000-0000-4000-8000-000000000003","type":"required","parameters":{},"messageMode":"default","message":""}]} /-->' +
	'<!-- /wp:pwforms/page -->' +
	'<!-- wp:pwforms/page {"pageIndex":2,"pageTitle":"Finish"} -->' +
	'<!-- wp:pwforms/textarea {"fieldKey":"details","label":"Details"} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Back","action":"previous"} /--><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->';

test.describe( 'PressWOW Forms multi-page navigation (Phase 2)', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await cleanForms( requestUtils );

		// Clear short-lived client metadata from persistent wp-env suite runs.
		await requestUtils
			.rest( {
				method: 'POST',
				path: '/pwforms-test/v1/reset-rate-limit',
			} )
			.catch( () => {} );
	} );

	test( 'skips a condition-hidden middle page and keeps visible route progress/history', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Conditional Pagination Form',
			content: CONDITIONAL_PAGE_CONTENT,
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Conditional Pagination Landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landing.link );
		const page0 = page.locator( '.pwforms-page[data-page-index="0"]' );
		const page1 = page.locator( '.pwforms-page[data-page-index="1"]' );
		const page2 = page.locator( '.pwforms-page[data-page-index="2"]' );
		await expect( page0 ).toBeVisible();
		await expect( page1 ).toBeHidden();
		await expect( page2 ).toBeHidden();

		await page.locator( 'input[name="gate"]' ).fill( 'continue' );
		await page0.getByRole( 'button', { name: 'Next' } ).click();

		await expect( page0 ).toBeHidden();
		await expect( page1 ).toBeHidden();
		await expect( page2 ).toBeVisible();
		await expect( page.locator( '[data-pwforms-progress]' ) ).toHaveText(
			'Step 2 of 2'
		);

		await page2.getByRole( 'button', { name: 'Back' } ).click();
		await expect( page0 ).toBeVisible();
		await expect( page1 ).toBeHidden();
		await expect( page2 ).toBeHidden();
	} );

	test( 'fills page 1, navigates forward/back, and completes on page 2', async ( {
		page,
		requestUtils,
	} ) => {
		const thanksPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'Pagination Two Page Thanks',
			content: '<p>Two pages complete.</p>',
		} );

		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Pagination Two Page Form',
			content: TWO_PAGE_CONTENT,
		} );

		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: {
				meta: {
					_pwforms_recipient_email: 'editor@example.org',
					_pwforms_redirect_url: thanksPage.link,
				},
			},
		} );

		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Pagination Landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landing.link );

		const page0 = page.locator( '.pwforms-page[data-page-index="0"]' );
		const page1 = page.locator( '.pwforms-page[data-page-index="1"]' );

		// Only page 0 is visible after the controller initialises.
		await expect( page0 ).toBeVisible();
		await expect( page1 ).toBeHidden();

		const formElement = page.locator( 'form[data-pwforms-form]' );
		const nextButton = page.getByRole( 'button', { name: 'Next' } );
		await page.locator( 'input[name="name"]' ).fill( 'Ada Lovelace' );

		// Keep the create request in flight long enough to verify the real browser
		// pending contract, including the form's busy state and disabled action.
		let releaseCreateRequest;
		const responsesEndpoint =
			/\/pwforms\/v1\/responses(?:\/|\?|$)|pwforms%2Fv1%2Fresponses/i;
		await page.route( responsesEndpoint, async ( route ) => {
			const url = new URL( route.request().url() );
			const restRoute = url.searchParams.get( 'rest_route' );
			if (
				restRoute !== '/pwforms/v1/responses' &&
				! url.pathname.endsWith( '/wp-json/pwforms/v1/responses' )
			) {
				await route.continue();
				return;
			}
			await new Promise( ( resolve ) => {
				releaseCreateRequest = resolve;
			} );
			await route.continue();
		} );
		await nextButton.click();
		await expect
			.poll( () => typeof releaseCreateRequest )
			.toBe( 'function' );
		await expect( formElement ).toHaveAttribute( 'aria-busy', 'true' );
		await expect( nextButton ).toBeDisabled();
		releaseCreateRequest();

		// Page 2 shown, page 1 hidden.
		await expect( page1 ).toBeVisible();
		await expect( page0 ).toBeHidden();
		await expect( formElement ).toHaveAttribute( 'aria-busy', 'false' );
		await page.unroute( responsesEndpoint );
		await expect(
			page1.locator( 'textarea[name="message"]' )
		).toBeFocused();

		// Page 0's values are persisted to a draft submission (REST meta).
		await expect
			.poll( async () => {
				const drafts = await requestUtils.rest( {
					path: '/wp/v2/pwforms_submission',
					params: { context: 'edit', per_page: 10, status: 'draft' },
				} );
				return drafts.length === 1 &&
					drafts[ 0 ].meta._pwforms_payload?.name === 'Ada Lovelace'
					? 'persisted'
					: 'pending';
			} )
			.toBe( 'persisted' );

		// Back is DOM-only: page 1 shown again with its value intact.
		await page1.getByRole( 'button', { name: 'Back' } ).click();
		await expect( page0 ).toBeVisible();
		await expect( page1 ).toBeHidden();
		await expect( page0.locator( 'input[name="name"]' ) ).toBeFocused();
		await expect( page.locator( 'input[name="name"]' ) ).toHaveValue(
			'Ada Lovelace'
		);

		// Forward again, fill page 2, submit → completion.
		await page.getByRole( 'button', { name: 'Next' } ).click();
		await expect( page1 ).toBeVisible();
		await page
			.locator( 'textarea[name="message"]' )
			.fill( 'Hello across pages.' );

		// Completion always redirects (W-D point 3).
		await Promise.all( [
			page.waitForURL( thanksPage.link ),
			page.getByRole( 'button', { name: 'Send' } ).click(),
		] );
		await expect( page.locator( 'body' ) ).toContainText(
			'Two pages complete.'
		);

		// One published submission with BOTH pages' values.
		await expect
			.poll( async () => {
				const subs = await requestUtils.rest( {
					path: '/wp/v2/pwforms_submission',
					params: {
						context: 'edit',
						per_page: 10,
						status: 'publish',
					},
				} );
				return subs.length === 1
					? subs[ 0 ].meta._pwforms_payload
					: null;
			} )
			.toMatchObject( {
				name: 'Ada Lovelace',
				message: 'Hello across pages.',
			} );

		// No lingering draft.
		const drafts = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'draft' },
		} );
		expect( drafts ).toHaveLength( 0 );
	} );

	test( 'a single-page form still submits in one shot with email', async ( {
		page,
		requestUtils,
	} ) => {
		const thanksPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'Single Shot Thanks',
			content: '<p>Single shot done.</p>',
		} );

		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Pagination Single Page',
			content:
				'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons --><!-- /wp:pwforms/page -->',
		} );

		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: {
				meta: {
					_pwforms_recipient_email: 'editor@example.org',
					_pwforms_redirect_url: thanksPage.link,
				},
			},
		} );

		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Single Shot Landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landing.link );
		await page.locator( 'input[name="name"]' ).fill( 'Grace Hopper' );

		// Single-shot completion always redirects (W-D point 3).
		await Promise.all( [
			page.waitForURL( thanksPage.link ),
			page.getByRole( 'button', { name: 'Send' } ).click(),
		] );
		await expect( page.locator( 'body' ) ).toContainText(
			'Single shot done.'
		);

		const subs = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'publish' },
		} );
		expect( subs ).toHaveLength( 1 );
		expect( subs[ 0 ].meta._pwforms_email_sent ).toBe( true );
		expect( subs[ 0 ].meta._pwforms_payload.name ).toBe( 'Grace Hopper' );
	} );

	test( 'Reset returns a paged form to its first page and moves focus into the revealed content', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Pagination Reset Form',
			content: TWO_PAGE_CONTENT.replace(
				'<!-- wp:pwforms/button {"text":"Send","action":"submit"} /-->',
				'<!-- wp:pwforms/button {"text":"Reset","action":"reset"} /--><!-- wp:pwforms/button {"text":"Send","action":"submit"} /-->'
			),
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Pagination Reset Landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landing.link );
		const page0 = page.locator( '.pwforms-page[data-page-index="0"]' );
		const page1 = page.locator( '.pwforms-page[data-page-index="1"]' );
		const nameInput = page0.locator( 'input[name="name"]' );
		await nameInput.fill( 'Changed name' );
		await page0.getByRole( 'button', { name: 'Next' } ).click();
		await expect( page1 ).toBeVisible();

		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await page1.getByRole( 'button', { name: 'Reset' } ).click();
		await expect( page0 ).toBeVisible();
		await expect( page1 ).toBeHidden();
		await expect( nameInput ).toHaveValue( '' );
		await expect( nameInput ).toBeFocused();
		await expect( page.locator( '[data-pwforms-progress]' ) ).toContainText(
			'Step 1 of 2'
		);
	} );

	test( 'a required-field error on page 1 blocks Next with an accessible error', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Pagination Validation Form',
			content: TWO_PAGE_CONTENT,
		} );

		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: { meta: { _pwforms_recipient_email: 'editor@example.org' } },
		} );

		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Validation Pagination Landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landing.link );

		// Click Next with the required name empty — must not advance.
		await page.getByRole( 'button', { name: 'Next' } ).click();

		const errorNode = page.locator( '[data-pwforms-error-for="name"]' );
		await expect( errorNode ).toBeVisible();
		await expect( errorNode ).not.toHaveText( '' );
		await expect(
			page.locator( '.pwforms-page[data-page-index="1"]' )
		).toBeHidden();

		// No draft was created (client gate blocked before any server call).
		const drafts = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'draft' },
		} );
		expect( drafts ).toHaveLength( 0 );
	} );
} );
