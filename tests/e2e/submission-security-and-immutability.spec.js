/**
 * PressWOW Forms render-generation authority, retry idempotency, and submission
 * immutability E2E suite.
 *
 * @package
 */

const { RequestUtils } = require( '@wordpress/e2e-test-utils-playwright' );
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
} = require( './helpers/fixtures' );
const {
	readRenderedGenerationAuthority,
} = require( './helpers/generation-authority' );

const UUID_V4 =
	/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
const txt = ( fieldKey, label, extra = {} ) =>
	fieldMarkup( 'textfield', { fieldKey, label, ...extra } );
const btns = ( items ) =>
	buttonsMarkup( items.map( ( [ text, action ] ) => ( { text, action } ) ) );
const btn = ( root, name ) => root.getByRole( 'button', { name } );
const subsByStatus = ( r, status ) => getSubmissions( r, { status } );

async function saveBlocks( admin, page, formId, blocks ) {
	await admin.editPost( formId );
	await waitForFormsEditorReady( page );
	await page.evaluate( ( nextBlocks ) => {
		const { createBlock } = window.wp.blocks;
		const build = ( i ) =>
			createBlock(
				i.name,
				i.attrs || {},
				( i.inner || [] ).map( build )
			);
		window.wp.data
			.dispatch( 'core/block-editor' )
			.resetBlocks( nextBlocks.map( build ) );
	}, blocks );
	await saveForm( page );
}

async function openGuardedVisitors( browser, count, urlSegment ) {
	const allowResponse = ( e ) =>
		decodeURIComponent( e.url() ).includes( urlSegment ) &&
		typeof e.status === 'function' &&
		e.status() === 409;
	const contexts = await Promise.all(
		Array.from( { length: count }, () =>
			browser.newContext( { storageState: { cookies: [], origins: [] } } )
		)
	);
	const pages = await Promise.all( contexts.map( ( c ) => c.newPage() ) );
	const guards = pages.map( ( v ) =>
		attachHealthGuards( v, { allowResponse } )
	);
	return {
		pages,
		async close() {
			for ( const g of guards ) {
				g.detach();
				g.assertHealthy();
			}
			await Promise.all( contexts.map( ( c ) => c.close() ) );
		},
	};
}

async function assertStaleRejects409(
	visitors,
	urlSegment,
	buttonName,
	fieldLabel,
	expectedValue
) {
	for ( const visitor of visitors ) {
		const res = visitor.waitForResponse( ( item ) =>
			decodeURIComponent( item.url() ).includes( urlSegment )
		);
		await btn( visitor, buttonName ).click();
		expect( ( await res ).status() ).toBe( 409 );
		const alert = visitor.getByRole( 'alert' );
		await expect( alert ).toBeVisible();
		await expect( alert ).not.toHaveText( '' );
		await expect( visitor.getByLabel( fieldLabel ) ).toHaveValue(
			expectedValue
		);
	}
}

async function loginPage( page, username, password ) {
	await page.goto( '/wp-login.php', { waitUntil: 'load' } );
	await page.locator( '#user_login' ).fill( username );
	await page.locator( '#user_pass' ).fill( password );
	await expect( page.locator( '#user_pass' ) ).toHaveValue( password );
	await Promise.all( [
		page.waitForURL( /wp-admin|profile\.php/ ),
		page.locator( '#wp-submit' ).click(),
	] );
}

test.describe( 'PressWOW Forms submission security and immutability', () => {
	test( 'ambiguous historical embed identities render accessible non-interactive failures', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await seedForm( requestUtils, {
			title: 'Ambiguous generation',
			content: txt( 'name', 'Name' ) + btns( [ [ 'Send', 'submit' ] ] ),
		} );
		const dup = embedMarkup( form.id, {
			embedId: '95000000-0000-4000-8000-000000000001',
		} );
		const landing = await seedLandingPage( requestUtils, {
			title: 'Ambiguous generation landing',
			content:
				dup +
				embedMarkup( form.id, {
					embedId: '95000000-0000-4000-8000-000000000002',
				} ),
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/pwforms-test/v1/raw-post-content/${ landing.id }`,
			data: { content: dup + dup },
		} );

		await page.goto( landing.link );
		const alerts = page.getByRole( 'alert' );
		await expect( alerts ).toHaveCount( 2 );
		await expect( alerts.first() ).toBeVisible();
		await expect( alerts.first() ).not.toHaveText( '' );
		await expect( page.locator( '[data-pwforms-form]' ) ).toHaveCount( 0 );
		await expect(
			page
				.locator( '[data-pwforms-form-unavailable]' )
				.locator( 'form, input, button' )
		).toHaveCount( 0 );
	} );

	test( 'stale single-page sessions fail with 409 before persistence, then reload succeeds', async ( {
		admin,
		browser,
		page,
		requestUtils,
	} ) => {
		const { form, landing } = await seedFormAndPage( requestUtils, {
			title: 'Stale direct generation',
			content:
				txt( 'contact', 'Contact' ) + btns( [ [ 'Send', 'submit' ] ] ),
			embedAttrs: { embedId: '91000000-0000-4000-8000-000000000001' },
		} );

		const visitors = await openGuardedVisitors(
			browser,
			2,
			'/pwforms/v1/submissions'
		);
		try {
			for ( const v of visitors.pages ) {
				await v.goto( landing.link );
				await v.getByLabel( 'Contact' ).fill( 'preserve me' );
			}

			await saveBlocks( admin, page, form.id, [
				{
					name: 'pwforms/textfield',
					attrs: {
						fieldKey: 'contact',
						label: 'Current Contact',
						validationRules: [
							{
								id: '91000000-0000-4000-8000-000000000011',
								type: 'required',
								parameters: [],
								messageMode: 'default',
								message: '',
							},
						],
					},
				},
				{
					name: 'pwforms/buttons',
					inner: [
						{
							name: 'pwforms/button',
							attrs: { text: 'Send', action: 'submit' },
						},
					],
				},
			] );

			await assertStaleRejects409(
				visitors.pages,
				'/pwforms/v1/submissions',
				'Send',
				'Contact',
				'preserve me'
			);
			expect(
				await subsByStatus( requestUtils, 'publish,draft' )
			).toHaveLength( 0 );

			const first = visitors.pages[ 0 ];
			await first.reload();
			await first.getByLabel( 'Current Contact' ).fill( 'fresh' );
			const freshRes = first.waitForResponse( ( i ) =>
				decodeURIComponent( i.url() ).includes(
					'/pwforms/v1/submissions'
				)
			);
			await btn( first, 'Send' ).click();
			const ok = await freshRes;
			expect( ok.status() ).toBe( 200 );
			expect( await ok.json() ).toMatchObject( {
				success: true,
				confirmation: { redirect_url: '' },
			} );
			expect(
				await subsByStatus( requestUtils, 'publish' )
			).toHaveLength( 1 );
		} finally {
			await visitors.close();
		}
	} );

	test( 'stale multi-page sessions fail with 409 before draft creation, then reload succeeds', async ( {
		admin,
		browser,
		page,
		requestUtils,
	} ) => {
		const { form, landing } = await seedFormAndPage( requestUtils, {
			title: 'Stale page-one generation',
			content:
				pageMarkup(
					[ txt( 'name', 'Name' ), btns( [ [ 'Next', 'next' ] ] ) ],
					{ pageKey: 'one' }
				) +
				pageMarkup(
					fieldMarkup( 'textarea', {
						fieldKey: 'message',
						label: 'Message',
					} ),
					{ pageKey: 'two' }
				),
			embedAttrs: { embedId: '92000000-0000-4000-8000-000000000001' },
		} );

		const visitors = await openGuardedVisitors(
			browser,
			2,
			'/pwforms/v1/responses'
		);
		try {
			for ( const v of visitors.pages ) {
				await v.goto( landing.link );
				await v.getByLabel( 'Name' ).fill( 'not an email' );
			}

			await saveBlocks( admin, page, form.id, [
				{
					name: 'pwforms/page',
					attrs: { pageKey: 'one' },
					inner: [
						{
							name: 'pwforms/textfield',
							attrs: {
								fieldKey: 'name',
								label: 'Email',
								inputType: 'email',
							},
						},
						{
							name: 'pwforms/buttons',
							inner: [
								{
									name: 'pwforms/button',
									attrs: { text: 'Next', action: 'next' },
								},
							],
						},
					],
				},
				{
					name: 'pwforms/page',
					attrs: { pageKey: 'two' },
					inner: [
						{
							name: 'pwforms/textarea',
							attrs: { fieldKey: 'message', label: 'Message' },
						},
					],
				},
			] );

			await assertStaleRejects409(
				visitors.pages,
				'/pwforms/v1/responses',
				'Next',
				'Name',
				'not an email'
			);
			expect(
				await subsByStatus( requestUtils, 'publish,draft' )
			).toHaveLength( 0 );

			const first = visitors.pages[ 0 ];
			await first.reload();
			await first.getByLabel( 'Email' ).fill( 'fresh@example.org' );
			await btn( first, 'Next' ).click();
			await expect
				.poll(
					async () =>
						( await subsByStatus( requestUtils, 'draft' ) ).length
				)
				.toBe( 1 );
		} finally {
			await visitors.close();
		}
	} );

	test( 'lost direct submission response replays one attempt UUID, one submission, and one email action', async ( {
		page,
		requestUtils,
	} ) => {
		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Lost response retry',
			content: txt( 'name', 'Name' ) + btns( [ [ 'Send', 'submit' ] ] ),
			embedAttrs: { embedId: '98000000-0000-4000-8000-000000000001' },
			meta: {
				_pwforms_actions: [
					{
						id: uuid( 801 ),
						type: 'email',
						requirement: '',
						settings: {
							to: 'retry@example.org',
							subject: 'Lost response retry',
							fromName: '',
							replyToField: '',
						},
					},
				],
			},
		} );

		const bodies = [];
		page.on( 'request', ( r ) => {
			if (
				r.method() === 'POST' &&
				decodeURIComponent( r.url() ).includes(
					'/pwforms/v1/submissions'
				)
			) {
				bodies.push( r.postDataJSON() );
			}
		} );

		await page.goto( landing.link );
		await page.evaluate( () => {
			const orig = window.fetch.bind( window );
			let dropNext = true;
			window.fetch = async ( input, init ) => {
				const res = await orig( input, init );
				const u = typeof input === 'string' ? input : input.url;
				if (
					dropNext &&
					u.includes( '/pwforms/v1/submissions' ) &&
					( init?.method || 'GET' ).toUpperCase() === 'POST'
				) {
					dropNext = false;
					await res.clone().text();
					throw new TypeError( 'The accepted response was lost.' );
				}
				return res;
			};
		} );

		await page.getByLabel( 'Name' ).fill( 'Retry visitor' );
		await btn( page, 'Send' ).click();
		await expect( page.getByRole( 'alert' ) ).toBeVisible();
		await expect( page.getByLabel( 'Name' ) ).toHaveValue(
			'Retry visitor'
		);

		const replay = page.waitForResponse(
			( r ) =>
				r.request().method() === 'POST' &&
				decodeURIComponent( r.url() ).includes(
					'/pwforms/v1/submissions'
				)
		);
		await btn( page, 'Send' ).click();
		const ok = await replay;
		expect( ok.status() ).toBe( 200 );
		expect( await ok.json() ).toMatchObject( {
			success: true,
			confirmation: { redirect_url: '' },
		} );
		const status = page.locator( '[data-pwforms-message]' );
		await expect( status ).toHaveClass( /is-success/ );
		await expect( status ).not.toHaveText( '' );

		expect( bodies ).toHaveLength( 2 );
		expect( bodies[ 0 ].attempt_id ).toMatch( UUID_V4 );
		expect( bodies[ 1 ].attempt_id ).toBe( bodies[ 0 ].attempt_id );

		const subs = await subsByStatus( requestUtils, 'publish' );
		expect( subs ).toHaveLength( 1 );
		expect( subs[ 0 ].meta._pwforms_attempt_id ).toBeUndefined();
		expect( subs[ 0 ].meta._pwforms_action_results[ 0 ] ).toMatchObject( {
			type: 'email',
			success: true,
		} );
		const { mail } = await getCaptures( requestUtils );
		expect(
			mail.filter( ( m ) => m.subject === 'Lost response retry' )
		).toHaveLength( 1 );
	} );

	test( 'blocks author and editor creation/editing across REST, wp-admin, and app passwords while admin inspects and deletes', async ( {
		browser,
		page,
		requestUtils,
	} ) => {
		const marker = 'IMMUTABLE BROWSER PII 8f2c7';
		const { form, landing } = await seedFormAndPage( requestUtils, {
			title: 'Immutable submission fixture',
			content: txt( 'name', 'Name' ),
		} );

		await page.goto( landing.link );
		const authority = await readRenderedGenerationAuthority( page );
		expect(
			await requestUtils.rest( {
				method: 'POST',
				path: '/pwforms/v1/submissions',
				data: {
					form_id: form.id,
					values: { name: marker },
					source_url: page.url(),
					...authority,
				},
			} )
		).toMatchObject( {
			success: true,
			confirmation: { redirect_url: '' },
		} );

		const [ genuine ] = await subsByStatus( requestUtils, 'publish' );
		expect( genuine?.meta?._pwforms_payload?.name ).toBe( marker );

		const users = [];
		for ( const role of [ 'author', 'editor' ] ) {
			const password = `Immutable ${ role } password 2026`;
			const username = `immutable-${ role }`;
			const user = await requestUtils.createUser( {
				username,
				email: `${ username }@example.org`,
				password,
				roles: [ role ],
			} );
			users.push( { ...user, role, username, password } );
		}

		for ( const user of users ) {
			const lower = await RequestUtils.setup( {
				user: { username: user.username, password: user.password },
				baseURL: requestUtils.baseURL,
			} );
			await lower.setupRest();

			await expect(
				lower.rest( {
					method: 'POST',
					path: '/wp/v2/pwforms_submission',
					data: {
						status: 'publish',
						title: `${ user.role } forged submission`,
						content: '<p>Forged content</p>',
					},
				} )
			).rejects.toMatchObject( { data: { status: 403 } } );
			await expect(
				lower.rest( {
					method: 'POST',
					path: `/wp/v2/pwforms_submission/${ genuine.id }`,
					data: { title: `${ user.role } replacement` },
				} )
			).rejects.toMatchObject( { data: { status: 403 } } );

			await withAnonymousPage(
				browser,
				async ( lowerPage ) => {
					await loginPage( lowerPage, user.username, user.password );
					await expect(
						lowerPage.getByRole( 'link', {
							name: 'Submissions',
							exact: true,
						} )
					).toHaveCount( 0 );
					for ( const path of [
						'/wp-admin/post-new.php?post_type=pwforms_submission',
						`/wp-admin/post.php?post=${ genuine.id }&action=edit`,
					] ) {
						const resp = await lowerPage.goto( path );
						expect( resp.status() ).toBe( 403 );
						await expect(
							lowerPage.locator( '.edit-post-layout' )
						).toHaveCount( 0 );
					}
				},
				{
					contextOptions: { baseURL: requestUtils.baseURL },
					allowResponse: ( e ) =>
						typeof e.status === 'function' && e.status() === 403,
				}
			);
		}

		// Application-password auth must not reopen core submission creation.
		const author = users.find( ( u ) => u.role === 'author' );
		const appPassword = await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/users/${ author.id }/application-passwords`,
			data: { name: 'Immutable submission regression' },
		} );
		const forged = await page.request.post(
			`${ requestUtils.baseURL }/index.php?rest_route=/wp/v2/pwforms_submission`,
			{
				headers: {
					Authorization: `Basic ${ Buffer.from(
						`${ author.username }:${ appPassword.password }`
					).toString( 'base64' ) }`,
					'Content-Type': 'application/json',
				},
				data: {
					status: 'publish',
					title: 'Application-password forgery',
					content: '<p>Forged through application password</p>',
				},
			}
		);
		expect( forged.status(), await forged.text() ).toBe( 403 );

		await page.goto( '/wp-admin/edit.php?post_type=pwforms_submission' );
		await expect(
			page.getByRole( 'heading', { name: 'Submissions' } )
		).toBeVisible();
		await expect(
			page.getByText( marker, { exact: false } )
		).toBeVisible();
		await expect(
			page.getByRole( 'link', { name: 'Add New Submission' } )
		).toHaveCount( 0 );
		await expect(
			page.locator( `#post-${ genuine.id } a[href*="action=edit"]` )
		).toHaveCount( 0 );
		await expect(
			page.getByRole( 'option', { name: 'Bulk edit' } )
		).toHaveCount( 0 );

		const deleted = await requestUtils.rest( {
			method: 'DELETE',
			path: `/wp/v2/pwforms_submission/${ genuine.id }`,
			params: { force: true },
		} );
		expect( deleted.deleted ).toBe( true );
	} );
} );
