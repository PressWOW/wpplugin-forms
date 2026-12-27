/**
 * PressWOW Forms — multi-page FULL functional proof (W-G).
 *
 * Proves the draft/response lifecycle is COMPLETELY functional end to end with
 * the configured action and redirect:
 *
 *   - A 3-page form runs through the real frontend controller (Next persists a
 *     page draft, Back is DOM-only, Submit completes).
 *   - The configured email action fires EXACTLY ONCE, on completion — captured by
 *     the mail mu-plugin with the authored recipient + subject, and NOT after each
 *     intermediate page save.
 *   - The completed submission stores every page's values.
 *   - The visitor is redirected to the configured thank-you page.
 *
 * Complements form-pagination.spec.js (which asserts only the _pwforms_email_sent
 * meta flag) by asserting the ACTUAL captured mail (recipient + subject) and the
 * "exactly once" timing across page saves.
 *
 * @package PressWOW\Forms\Tests
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const RECIPIENT = 'multi-page-target@example.org';
const SUBJECT = 'Multi page authored subject';

const isSemanticDelete = ( request ) =>
	request.method() === 'DELETE' ||
	( request.method() === 'POST' &&
		request.headers()[ 'x-http-method-override' ]?.toUpperCase() ===
			'DELETE' );

const isDraftCreateResponse = ( response ) =>
	response.request().method() === 'POST' &&
	new URL( response.url() ).pathname.endsWith( '/pwforms/v1/responses' );

const isAbandonmentResponse = ( response, responseId ) =>
	new URL( response.url() ).pathname.endsWith(
		`/pwforms/v1/responses/${ responseId }`
	) && isSemanticDelete( response.request() );

const THREE_PAGE_CONTENT =
	'<!-- wp:pwforms/page {"pageIndex":0} -->' +
	'<!-- wp:core/heading {"level":2} --><h2>Who</h2><!-- /wp:core/heading -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","defaultValue":"Authored name","validationRules":[{"id":"00000000-0000-4000-8000-000000000001","type":"required","parameters":{},"messageMode":"default","message":""}]} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->' +
	'<!-- wp:pwforms/page {"pageIndex":1} -->' +
	'<!-- wp:core/heading {"level":2} --><h2>Contact</h2><!-- /wp:core/heading -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email","defaultValue":"authored@example.org","validationRules":[{"id":"00000000-0000-4000-8000-000000000002","type":"required","parameters":{},"messageMode":"default","message":""}]} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Back","action":"previous"} /--><!-- wp:pwforms/button {"text":"Reset","action":"reset"} /--><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->' +
	'<!-- wp:pwforms/page {"pageIndex":2} -->' +
	'<!-- wp:core/heading {"level":2} --><h2>Message</h2><!-- /wp:core/heading -->' +
	'<!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Back","action":"previous"} /--><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->';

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

async function fetchMail( requestUtils ) {
	const captures = await requestUtils.rest( {
		path: '/pwforms-test/v1/captures',
	} );
	return captures.mail;
}

test.describe( 'PressWOW Forms multi-page functional proof (frontend → email + redirect)', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await cleanForms( requestUtils );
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

	test( 'navigates a 3-page form, emails the configured recipient exactly once on completion, and redirects', async ( {
		page,
		requestUtils,
	} ) => {
		const thanksPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'Multi Page Functional Thanks',
			content: '<p>Multi-page functional flow complete.</p>',
		} );

		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Multi Page Functional Form',
			content: THREE_PAGE_CONTENT,
		} );

		// Configure the action recipient/subject + redirect via meta so the
		// captured mail is deterministically identifiable.
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: {
				meta: {
					_pwforms_redirect_url: thanksPage.link,
					_pwforms_actions: [
						{
							id: '11111111-1111-4111-8111-111111111111',
							type: 'email',
							requirement: '',
							settings: {
								to: RECIPIENT,
								subject: SUBJECT,
								fromName: '',
								replyToField: '',
							},
						},
					],
				},
			},
		} );

		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Multi Page Functional Landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landing.link );

		const page0 = page.locator( '.pwforms-page[data-page-index="0"]' );
		const page1 = page.locator( '.pwforms-page[data-page-index="1"]' );
		const page2 = page.locator( '.pwforms-page[data-page-index="2"]' );

		await expect( page0 ).toBeVisible();
		await expect( page1 ).toBeHidden();
		await expect( page2 ).toBeHidden();

		/* ---- Page 0 → Next ---- */
		await page.locator( 'input[name="name"]' ).fill( 'Ada Lovelace' );
		const firstCreate = page.waitForResponse( isDraftCreateResponse );
		await page0.getByRole( 'button', { name: 'Next' } ).click();
		const firstDraft = await ( await firstCreate ).json();
		await expect( page1 ).toBeVisible();

		// A draft now exists, but NO mail has fired yet (email only on complete).
		await expect
			.poll( async () => {
				const drafts = await requestUtils.rest( {
					path: '/wp/v2/pwforms_submission',
					params: { context: 'edit', per_page: 10, status: 'draft' },
				} );
				return drafts.length;
			} )
			.toBe( 1 );
		expect( await fetchMail( requestUtils ) ).toHaveLength( 0 );
		const draftBeforeReset = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'draft,pending' },
		} );
		expect( draftBeforeReset ).toHaveLength( 1 );
		expect( draftBeforeReset[ 0 ].id ).toBe( firstDraft.response_id );
		const responseRequests = [];
		page.on( 'request', ( request ) => {
			if ( request.url().includes( '/pwforms/v1/responses' ) ) {
				responseRequests.push( request.url() );
			}
		} );

		await page
			.locator( 'input[name="email"]' )
			.fill( 'changed@example.org' );
		const dismissed = new Promise( ( resolve ) => {
			page.once( 'dialog', async ( dialog ) => {
				expect( dialog.message() ).toBe(
					'Are you sure you want to empty all fields?'
				);
				await dialog.dismiss();
				resolve();
			} );
		} );
		await page1.getByRole( 'button', { name: 'Reset' } ).click();
		await dismissed;
		await expect( page1 ).toBeVisible();
		await expect( page.locator( 'input[name="name"]' ) ).toHaveValue(
			'Ada Lovelace'
		);
		await expect( page.locator( 'input[name="email"]' ) ).toHaveValue(
			'changed@example.org'
		);
		await expect( page.locator( 'input[name="email"]' ) ).toBeFocused();
		expect( responseRequests ).toHaveLength( 0 );

		const accepted = new Promise( ( resolve ) => {
			page.once( 'dialog', async ( dialog ) => {
				await dialog.accept();
				resolve();
			} );
		} );
		const abandonment = page.waitForResponse( ( response ) =>
			isAbandonmentResponse( response, firstDraft.response_id )
		);
		await page1.getByRole( 'button', { name: 'Reset' } ).click();
		await accepted;
		expect( ( await abandonment ).status() ).toBe( 204 );
		await expect( page0 ).toBeVisible();
		await expect( page1 ).toBeHidden();
		await expect( page.locator( 'input[name="name"]' ) ).toHaveValue(
			'Authored name'
		);
		await expect( page.locator( 'input[name="email"]' ) ).toHaveValue(
			'authored@example.org'
		);
		await expect( page.locator( '[data-pwforms-progress]' ) ).toHaveText(
			'Step 1 of 3'
		);
		expect( responseRequests ).toHaveLength( 1 );
		const draftAfterReset = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'draft,pending' },
		} );
		expect(
			draftAfterReset.some(
				( draft ) =>
					draft.id === firstDraft.response_id ||
					JSON.stringify( draft ).includes( 'Ada Lovelace' )
			)
		).toBe( false );

		await page.locator( 'input[name="name"]' ).fill( 'Ada Lovelace' );
		const secondCreate = page.waitForResponse( isDraftCreateResponse );
		await page0.getByRole( 'button', { name: 'Next' } ).click();
		const secondDraft = await ( await secondCreate ).json();
		await expect( page1 ).toBeVisible();
		expect( secondDraft.response_id ).not.toBe( firstDraft.response_id );
		expect( secondDraft.attempt_id ).not.toBe( firstDraft.attempt_id );
		const draftsAfterReuse = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'draft' },
		} );
		expect( draftsAfterReuse ).toHaveLength( 1 );
		expect( draftsAfterReuse[ 0 ].id ).toBe( secondDraft.response_id );

		/* ---- Page 1 → Next ---- */
		await page.locator( 'input[name="email"]' ).fill( 'ada@example.org' );
		await page1.getByRole( 'button', { name: 'Next' } ).click();
		await expect( page2 ).toBeVisible();

		// Still no mail after the second page save.
		expect( await fetchMail( requestUtils ) ).toHaveLength( 0 );

		/* ---- Page 2 → Submit → completion + redirect ---- */
		await page
			.locator( 'textarea[name="message"]' )
			.fill( 'Across three pages.' );
		await Promise.all( [
			page.waitForURL( thanksPage.link ),
			page2.getByRole( 'button', { name: 'Send' } ).click(),
		] );
		await expect( page.locator( 'body' ) ).toContainText(
			'Multi-page functional flow complete.'
		);

		/* ---- Exactly ONE captured email, to the authored recipient/subject ---- */
		await expect
			.poll( async () => ( await fetchMail( requestUtils ) ).length )
			.toBe( 1 );
		const mail = ( await fetchMail( requestUtils ) )[ 0 ];
		const to = Array.isArray( mail.to ) ? mail.to : [ mail.to ];
		expect( to ).toContain( RECIPIENT );
		expect( mail.subject ).toBe( SUBJECT );

		/* ---- One published submission with every page's values, no draft ---- */
		const subs = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'publish' },
		} );
		expect( subs ).toHaveLength( 1 );
		expect( subs[ 0 ].meta._pwforms_payload ).toMatchObject( {
			name: 'Ada Lovelace',
			email: 'ada@example.org',
			message: 'Across three pages.',
		} );

		const drafts = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'draft' },
		} );
		expect( drafts ).toHaveLength( 0 );
	} );
} );
