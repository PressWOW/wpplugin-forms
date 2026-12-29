/**
 * PressWOW Forms response lifecycle, BFCache history, draft retention, and
 * frozen schema generation E2E suite.
 *
 * Covers browser Back/Forward restoration after completion (with a live sibling
 * draft), destructive multi-page Reset erasure, draft expiration and cleanup
 * enforcement, and schema-snapshot pinning across concurrent Gutenberg edits.
 *
 * @package
 */

const { createHash } = require( 'node:crypto' );
const { chromium } = require( '@playwright/test' );
const {
	attachHealthGuards,
	expect,
	test,
	withAnonymousPage,
} = require( './helpers/test-fixture' );
const { saveForm, waitForFormsEditorReady } = require( './helpers/editor' );
const {
	buttonsMarkup,
	embedMarkup,
	fieldMarkup,
	getCaptures,
	getSubmissions,
	pageMarkup,
	seedForm,
	seedFormAndPage,
	seedLandingPage,
	uuid,
	validationRule,
} = require( './helpers/fixtures' );

const CREATE_RESPONSE_PATTERN =
	/\/pwforms\/v1\/responses(?:\/|\?|$)|pwforms%2Fv1%2Fresponses(?:%2F|&|$)/i;

const isCreateResponse = ( response ) =>
	response.request().method() === 'POST' &&
	CREATE_RESPONSE_PATTERN.test( response.url() ) &&
	! /responses(?:%2F|\/)\d+/i.test( response.url() );

const isSemanticDelete = ( request ) =>
	request.method() === 'DELETE' ||
	( request.method() === 'POST' &&
		request.headers()[ 'x-http-method-override' ]?.toUpperCase() ===
			'DELETE' );

const isAbandonmentResponse = ( response, responseId ) =>
	new URL( response.url() ).pathname.endsWith(
		`/pwforms/v1/responses/${ responseId }`
	) && isSemanticDelete( response.request() );

const TWO_PAGE_FORM =
	pageMarkup(
		[
			fieldMarkup( 'textfield', { fieldKey: 'name', label: 'Name' } ),
			buttonsMarkup( [ { text: 'Next', action: 'next' } ] ),
		],
		{ pageIndex: 0 }
	) +
	pageMarkup(
		[
			fieldMarkup( 'textarea', {
				fieldKey: 'message',
				label: 'Message',
			} ),
			buttonsMarkup( [
				{ text: 'Back', action: 'previous' },
				{ text: 'Send', action: 'submit' },
			] ),
		],
		{ pageIndex: 1 }
	);

test.describe( 'PressWOW Forms response lifecycle and retention', () => {
	test( 'BFCache Back never restores a completed token while a sibling draft remains usable', async ( {
		requestUtils,
	} ) => {
		const thanks = await seedLandingPage( requestUtils, {
			title: 'Completion history thanks',
			content: '<p>Redirect complete.</p>',
		} );
		const formPost = await seedForm( requestUtils, {
			title: 'Completion history form',
			content: TWO_PAGE_FORM,
			meta: { _pwforms_redirect_url: thanks.link },
		} );
		const landing = await seedLandingPage( requestUtils, {
			title: 'Completion history landing',
			content:
				embedMarkup( formPost.id, {
					embedId: 'a1000000-0000-4000-8000-000000000001',
				} ) +
				embedMarkup( formPost.id, {
					embedId: 'a1000000-0000-4000-8000-000000000002',
				} ),
		} );

		// Playwright passes --disable-back-forward-cache by default; launch full
		// Chromium without that flag so BFCache activates on history navigation.
		const bfBrowser = await chromium.launch( {
			channel: 'chromium',
			ignoreDefaultArgs: [ '--disable-back-forward-cache' ],
		} );
		const visitorContext = await bfBrowser.newContext( {
			storageState: { cookies: [], origins: [] },
		} );
		// WordPress's do_favicon() returns a 302 redirect on /favicon.ico, which
		// evicts frozen BFCache entries with NetworkRequestRedirected.
		await visitorContext.route( '**/favicon.ico', ( route ) =>
			route.fulfill( { status: 204 } )
		);
		const visitor = await visitorContext.newPage();
		const guard = attachHealthGuards( visitor );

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
				const statusMsg = completed.locator( '[data-pwforms-message]' );
				await expect( statusMsg ).toBeVisible();
				await expect( statusMsg ).toHaveClass( /is-success/ );
				await expect( statusMsg ).not.toHaveText( '' );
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
				document.querySelector( '[data-pwforms-form]' ).dispatchEvent(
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

			// Sibling's unfinished draft and token remain usable after both restorations.
			const activeCompletion = visitor.waitForRequest( ( request ) =>
				request.url().includes( `/responses/${ activeId }/complete` )
			);
			await Promise.all( [
				visitor.waitForURL( thanks.link ),
				forms.nth( 1 ).getByRole( 'button', { name: 'Send' } ).click(),
			] );
			await activeCompletion;
			guard.assertHealthy();
		} finally {
			guard.detach();
			await visitorContext.close();
			await bfBrowser.close();
		}

		expect(
			await getSubmissions( requestUtils, { status: 'publish' } )
		).toHaveLength( 2 );
		expect(
			await getSubmissions( requestUtils, { status: 'draft' } )
		).toHaveLength( 0 );
	} );

	test( 'multi-page Reset erases the old PII draft aggregate and mints a new identity on retry', async ( {
		page,
		requestUtils,
	} ) => {
		const privateValue = 'PII MUST BE ERASED reset-e2e-1f837';
		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Reset abandonment privacy form',
			content:
				pageMarkup(
					[
						fieldMarkup( 'textfield', {
							fieldKey: 'private_name',
							label: 'Private name',
							defaultValue: 'Authored default',
						} ),
						buttonsMarkup( [ { text: 'Next', action: 'next' } ] ),
					],
					{ pageIndex: 0 }
				) +
				pageMarkup(
					[
						fieldMarkup( 'textarea', {
							fieldKey: 'notes',
							label: 'Notes',
							defaultValue: 'Authored note',
						} ),
						buttonsMarkup( [
							{ text: 'Back', action: 'previous' },
							{ text: 'Reset everything', action: 'reset' },
						] ),
					],
					{ pageIndex: 1 }
				),
		} );

		await page.goto( landing.link );
		const privateInput = page.getByLabel( 'Private name' );
		await privateInput.fill( privateValue );
		const firstCreate = page.waitForResponse( isCreateResponse );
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
		const remainingDrafts = await getSubmissions( requestUtils, {
			status: 'draft,pending',
		} );
		expect(
			remainingDrafts.some(
				( draft ) =>
					draft.id === firstDraft.response_id ||
					JSON.stringify( draft ).includes( privateValue )
			)
		).toBe( false );

		const erased = await requestUtils.rest( {
			path: `/pwforms-test/v1/retention/response/${ firstDraft.response_id }`,
		} );
		expect( erased ).toEqual( { exists: false, meta_count: 0 } );

		const secondCreate = page.waitForResponse( isCreateResponse );
		await page.getByRole( 'button', { name: 'Next' } ).click();
		const secondDraft = await ( await secondCreate ).json();
		expect( secondDraft.response_id ).not.toBe( firstDraft.response_id );
		expect( secondDraft.attempt_id ).not.toBe( firstDraft.attempt_id );
	} );

	test( 'expired drafts reject mutations with 403, cleanup erases all rows, and reload starts fresh', async ( {
		allowFailedResponses,
		page,
		requestUtils,
	} ) => {
		allowFailedResponses( ( entry ) =>
			decodeURIComponent( entry.url() ).includes(
				'/pwforms/v1/responses'
			)
		);
		const marker = 'EXPIRED DRAFT PII e2e-37ac9';
		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Expired draft retention form',
			content:
				pageMarkup(
					[
						fieldMarkup( 'textfield', {
							fieldKey: 'private_name',
							label: 'Private name',
						} ),
						buttonsMarkup( [ { text: 'Next', action: 'next' } ] ),
					],
					{ pageIndex: 0 }
				) +
				pageMarkup(
					[
						fieldMarkup( 'textarea', {
							fieldKey: 'notes',
							label: 'Notes',
						} ),
						buttonsMarkup( [
							{ text: 'Back', action: 'previous' },
							{ text: 'Send', action: 'submit' },
						] ),
					],
					{ pageIndex: 1 }
				),
		} );

		await page.goto( landing.link );
		await page.getByLabel( 'Private name' ).fill( marker );
		const created = page.waitForResponse( isCreateResponse );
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
		const alert = page.getByRole( 'alert' );
		await expect( alert ).toBeVisible();
		await expect( alert ).not.toHaveText( '' );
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
		const recreated = page.waitForResponse( isCreateResponse );
		await page.getByRole( 'button', { name: 'Next' } ).click();
		const nextDraft = await ( await recreated ).json();
		expect( nextDraft.response_id ).not.toBe( draft.response_id );
	} );

	test( 'live visitor completes its frozen draft generation after Gutenberg replaces page-one fields', async ( {
		admin,
		browser,
		page,
		requestUtils,
	} ) => {
		const { form, landing } = await seedFormAndPage( requestUtils, {
			title: 'Frozen visitor generation',
			content:
				pageMarkup(
					[
						fieldMarkup( 'textfield', {
							fieldKey: 'name',
							label: 'Name',
							validationRules: [
								validationRule( uuid( 901 ), 'required' ),
							],
						} ),
						buttonsMarkup( [ { text: 'Next', action: 'next' } ] ),
					],
					{ pageIndex: 0 }
				) +
				pageMarkup(
					[
						fieldMarkup( 'textarea', {
							fieldKey: 'message',
							label: 'Message',
						} ),
						buttonsMarkup( [ { text: 'Send', action: 'submit' } ] ),
					],
					{ pageIndex: 1 }
				),
			meta: {
				_pwforms_actions: [
					{
						id: uuid( 902 ),
						type: 'email',
						requirement: '',
						settings: {
							to: 'editor@example.org',
							subject: 'Frozen generation submission',
							fromName: '',
							replyToField: '',
						},
					},
				],
			},
		} );

		await withAnonymousPage( browser, async ( visitor ) => {
			await visitor.goto( landing.link );
			await visitor.getByLabel( 'Name' ).fill( 'Ada Lovelace' );
			await visitor.getByRole( 'button', { name: 'Next' } ).click();
			await expect( visitor.getByLabel( 'Message' ) ).toBeVisible();

			// Concurrently replace the form schema in Gutenberg while the draft is open.
			await admin.editPost( form.id );
			await waitForFormsEditorReady( page );
			await page.evaluate( () => {
				const { createBlock } = window.wp.blocks;
				window.wp.data.dispatch( 'core/block-editor' ).resetBlocks( [
					createBlock( 'pwforms/page', { pageIndex: 0 }, [
						createBlock( 'pwforms/textarea', {
							fieldKey: 'replacement',
							label: 'Replacement',
						} ),
					] ),
				] );
			} );
			await saveForm( page );

			// Visitor completes using the draft's pinned generation snapshot.
			await visitor.getByLabel( 'Message' ).fill( 'Generation pinned' );
			await Promise.all( [
				visitor.waitForResponse(
					( response ) =>
						decodeURIComponent( response.url() ).includes(
							'/complete'
						) && response.status() === 200
				),
				visitor.getByRole( 'button', { name: 'Send' } ).click(),
			] );
		} );

		const submissions = await getSubmissions( requestUtils, {
			status: 'publish',
		} );
		const stored = submissions.find(
			( record ) => record.meta?._pwforms_payload?.name === 'Ada Lovelace'
		);
		expect( stored ).toBeTruthy();
		expect( stored.meta._pwforms_payload ).toEqual( {
			name: 'Ada Lovelace',
			message: 'Generation pinned',
		} );
		expect( stored.meta._pwforms_labels ).toEqual( {
			name: 'Name',
			message: 'Message',
		} );
		expect( stored.content.raw ).toContain( 'Ada Lovelace' );
		expect( stored.content.raw ).toContain( 'Generation pinned' );
		expect( stored.content.raw ).not.toContain( 'Replacement' );
		expect( stored.meta._pwforms_action_results ).toHaveLength( 1 );
		expect( stored.meta._pwforms_action_results[ 0 ] ).toMatchObject( {
			type: 'email',
			success: true,
		} );

		const captures = await getCaptures( requestUtils );
		expect( captures.mail ).toHaveLength( 1 );
		expect( captures.mail[ 0 ].to ).toContain( 'editor@example.org' );
		expect( captures.mail[ 0 ].text_token_sha256 ).toContain(
			createHash( 'sha256' ).update( 'Ada' ).digest( 'hex' )
		);
	} );
} );
