/**
 * Browser and authenticated REST regression for immutable submissions.
 *
 * @package
 */

const {
	test,
	expect,
	RequestUtils,
} = require( '@wordpress/e2e-test-utils-playwright' );
const {
	readRenderedGenerationAuthority,
} = require( './helpers/generation-authority' );

const FORM_CONTENT =
	'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->';

async function loginPage( page, username, password ) {
	await page.goto( '/wp-login.php', { waitUntil: 'load' } );
	const userInput = page.locator( '#user_login' );
	const passInput = page.locator( '#user_pass' );
	await userInput.fill( username );
	await passInput.fill( password );
	await expect( passInput ).toHaveValue( password );
	await Promise.all( [
		page.waitForURL( /wp-admin|profile\.php/ ),
		page.locator( '#wp-submit' ).click(),
	] );
}

async function createGenuineSubmission( page, requestUtils, marker ) {
	const form = await requestUtils.createRecord( 'pwforms_form', {
		status: 'publish',
		title: 'Immutable submission fixture',
		content: FORM_CONTENT,
	} );
	const landing = await requestUtils.createPage( {
		status: 'publish',
		title: 'Immutable submission landing',
		content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
	} );
	await page.goto( landing.link );
	const authority = await readRenderedGenerationAuthority( page );
	const response = await requestUtils.rest( {
		method: 'POST',
		path: '/pwforms/v1/submissions',
		data: {
			form_id: form.id,
			values: { name: marker },
			source_url: page.url(),
			...authority,
		},
	} );
	expect( response.success ).toBe( true );

	const submissions = await requestUtils.rest( {
		path: '/wp/v2/pwforms_submission',
		params: { context: 'edit', status: 'publish', per_page: 10 },
	} );
	return submissions.find(
		( submission ) => submission.meta?._pwforms_payload?.name === marker
	);
}

test.describe( 'immutable submission administration', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.deleteAllUsers();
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
	} );

	test( 'keeps author and editor out of creation/editing while administrators inspect and delete', async ( {
		browser,
		page,
		requestUtils,
	} ) => {
		const marker = 'IMMUTABLE BROWSER PII 8f2c7';
		const genuine = await createGenuineSubmission(
			page,
			requestUtils,
			marker
		);
		expect( genuine ).toBeTruthy();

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

			const context = await browser.newContext( {
				baseURL: requestUtils.baseURL,
				storageState: { cookies: [], origins: [] },
			} );
			const lowerPage = await context.newPage();
			await loginPage( lowerPage, user.username, user.password );
			await expect(
				lowerPage.getByRole( 'link', {
					name: 'Submissions',
					exact: true,
				} )
			).toHaveCount( 0 );

			await lowerPage.goto(
				'/wp-admin/post-new.php?post_type=pwforms_submission'
			);
			await expect( lowerPage.locator( 'body' ) ).toContainText(
				/not allowed|not permitted/i
			);
			await expect(
				lowerPage.locator( '.edit-post-layout' )
			).toHaveCount( 0 );

			await lowerPage.goto(
				`/wp-admin/post.php?post=${ genuine.id }&action=edit`
			);
			await expect( lowerPage.locator( 'body' ) ).toContainText(
				/not allowed|not permitted/i
			);
			await expect(
				lowerPage.locator( '.edit-post-layout' )
			).toHaveCount( 0 );
			await context.close();
		}

		// App-password authentication must not reopen the core create endpoint.
		const author = users.find( ( user ) => user.role === 'author' );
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
