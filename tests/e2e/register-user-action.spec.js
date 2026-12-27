// Playwright otherwise writes an automatic ARIA snapshot after a failure. That
// snapshot could retain the current value of a Password control.
process.env.PLAYWRIGHT_NO_COPY_PROMPT = '1';

const {
	test,
	expect,
	RequestUtils,
} = require( '@wordpress/e2e-test-utils-playwright' );
const {
	readRenderedGenerationAuthority,
} = require( './helpers/generation-authority' );

test.use( { trace: 'off', screenshot: 'off', video: 'off' } );
test.describe.configure( { mode: 'serial' } );

const EXACT_PASSWORD = 'Exact <&> Password 2026';
const REGISTER_ACTION_ID = '60000000-0000-4000-8000-000000000001';
const CAPTURE_ACTION_ID = '60000000-0000-4000-8000-000000000002';

const field = ( key, label, inputType = 'text', validationRules = [] ) =>
	`<!-- wp:pwforms/textfield ${ JSON.stringify( {
		fieldKey: key,
		label,
		inputType,
		validationRules,
	} ) } /-->`;

const buttons = ( action = 'submit', text = 'Register' ) =>
	`<!-- wp:pwforms/buttons --><!-- wp:pwforms/button ${ JSON.stringify( {
		text,
		action,
	} ) } /--><!-- /wp:pwforms/buttons -->`;

const directContent = ( { explicitUsername = true, profile = false } = {} ) =>
	field( 'email', 'Email', 'email' ) +
	( explicitUsername ? field( 'username', 'Username' ) : '' ) +
	field( 'password', 'Password', 'password' ) +
	( profile
		? field( 'first_name', 'First name' ) +
			field( 'last_name', 'Last name' ) +
			field( 'display_name', 'Display name' ) +
			field( 'website', 'Website', 'url' )
		: '' ) +
	buttons();

const multiPageContent = () =>
	'<!-- wp:pwforms/page {"pageIndex":0} -->' +
	field( 'email', 'Email', 'email' ) +
	field( 'username', 'Username' ) +
	buttons( 'next', 'Next' ) +
	'<!-- /wp:pwforms/page -->' +
	'<!-- wp:pwforms/page {"pageIndex":1} -->' +
	field( 'password', 'Password', 'password' ) +
	field( 'display_name', 'Display name' ) +
	buttons() +
	'<!-- /wp:pwforms/page -->';

const registerAction = ( settings = {} ) => ( {
	id: REGISTER_ACTION_ID,
	type: 'register_user',
	requirement: '',
	settings: {
		emailField: 'email',
		usernameField: 'username',
		passwordField: 'password',
		firstNameField: '',
		lastNameField: '',
		displayNameField: '',
		websiteField: '',
		role: 'subscriber',
		notifyUser: true,
		notifyAdmin: false,
		userIdOutput: 'User ID',
		...settings,
	},
} );

const captureAction = ( outputName = 'User ID' ) => ( {
	id: CAPTURE_ACTION_ID,
	type: 'webhook',
	requirement: '',
	settings: {
		url: `https://example.com/register?user_id=%${ outputName }%`,
		method: 'GET',
		bodyMode: 'none',
		body: '',
		headers: [],
	},
} );

const ordinaryAction = () => ( {
	id: CAPTURE_ACTION_ID,
	type: 'pwforms-test-ordinary',
	requirement: '',
	settings: { template: '%email%' },
} );

async function deleteRecords( requestUtils, postType ) {
	const records = await requestUtils.rest( {
		path: `/wp/v2/${ postType }`,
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
				path: `/wp/v2/${ postType }/${ record.id }`,
				params: { force: true },
			} )
		)
	);
}

async function resetState( requestUtils ) {
	await requestUtils.activatePlugin( 'presswow-forms' );
	await requestUtils.deleteAllPages();
	await deleteRecords( requestUtils, 'pwforms_form' );
	await deleteRecords( requestUtils, 'pwforms_submission' );
	await requestUtils.deleteAllUsers();
	await requestUtils
		.rest( { method: 'DELETE', path: '/pwforms-test/v1/captures' } )
		.catch( () => {} );
	await requestUtils
		.rest( { method: 'POST', path: '/pwforms-test/v1/reset-rate-limit' } )
		.catch( () => {} );
}

async function createForm(
	requestUtils,
	{ title, content = directContent(), actions, redirectUrl = '' }
) {
	const form = await requestUtils.createRecord( 'pwforms_form', {
		status: 'publish',
		title,
		content,
	} );
	await requestUtils.rest( {
		method: 'POST',
		path: `/wp/v2/pwforms_form/${ form.id }`,
		data: {
			meta: {
				_pwforms_actions: actions,
				_pwforms_redirect_url: redirectUrl,
			},
		},
	} );
	return form;
}

async function createLanding( requestUtils, formId, title ) {
	return requestUtils.createPage( {
		status: 'publish',
		title,
		content: `<!-- wp:pwforms/form {"formId":${ formId }} /-->`,
	} );
}

async function getUsers( requestUtils ) {
	return requestUtils.rest( {
		path: '/wp/v2/users',
		params: { context: 'edit', per_page: 100 },
	} );
}

async function findUser( requestUtils, login ) {
	const users = await getUsers( requestUtils );
	return users.find( ( user ) => user.username === login );
}

async function submissions( requestUtils ) {
	return requestUtils.rest( {
		path: '/wp/v2/pwforms_submission',
		params: { context: 'edit', per_page: 100, status: 'publish' },
	} );
}

// WordPress sends the admin new-user notification to the site's admin_email setting.
async function siteAdminEmail( requestUtils ) {
	const settings = await requestUtils.rest( { path: '/wp/v2/settings' } );
	expect( settings.email ).toBeTruthy();
	return settings.email;
}

async function captures( requestUtils ) {
	return requestUtils.rest( { path: '/pwforms-test/v1/captures' } );
}

async function submitFrontend(
	page,
	buttonName = 'Register',
	{ completion = false } = {}
) {
	const responsePromise = page
		.waitForResponse( ( response ) => {
			const url = response.url();
			if ( completion ) {
				return (
					response.request().method() === 'POST' &&
					/\/pwforms\/v1\/responses\/\d+\/complete(?:\?|$)/u.test(
						url
					)
				);
			}
			return (
				response.request().method() === 'POST' &&
				( url.includes( '/pwforms/v1/submissions' ) ||
					url.includes( '/pwforms/v1/responses/' ) )
			);
		} )
		.then( async ( response ) => ( {
			status: response.status(),
			body: await response.json().catch( () => null ),
		} ) );
	await page.getByRole( 'button', { name: buttonName, exact: true } ).click();
	return responsePromise;
}

async function loginWithExactPassword( browser, baseURL, username, password ) {
	// A fresh logged-out context: browser.newContext() otherwise inherits the admin storageState.
	const context = await browser.newContext( {
		storageState: { cookies: [], origins: [] },
	} );
	const loginPage = await context.newPage();
	await loginPage.goto( `${ baseURL }/wp-login.php` );
	await loginPage.locator( '#user_login' ).fill( username );
	await loginPage.locator( '#user_pass' ).fill( password );
	await Promise.all( [
		loginPage.waitForURL( /wp-admin|profile\.php/ ),
		loginPage.locator( '#wp-submit' ).click(),
	] );
	await expect( loginPage.locator( '#wpadminbar' ) ).toBeVisible();
	await context.close();
}

async function openActionsTab( page, editor ) {
	await editor.openDocumentSettingsSidebar();
	const panel = page.getByRole( 'button', {
		name: 'Form settings',
		exact: true,
	} );
	if ( 'false' === ( await panel.getAttribute( 'aria-expanded' ) ) ) {
		await panel.click();
	}
	await panel.click();
	const modal = page.locator( '.pwforms-settings-modal' );
	await expect( modal ).toBeVisible();
	await modal.getByRole( 'tab', { name: 'Actions' } ).click();
	return modal;
}

async function directRequest( page, formId, values, password ) {
	const authority = await readRenderedGenerationAuthority( page );
	return page.evaluate(
		async ( payload ) => {
			const response = await fetch( '/wp-json/pwforms/v1/submissions', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( payload ),
			} );
			return { status: response.status, body: await response.json() };
		},
		{
			form_id: formId,
			values,
			sensitive_values: { password },
			source_url: page.url(),
			...authority,
		}
	);
}

test.describe( 'Register User action', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await resetState( requestUtils );
	} );

	test( 'authors and persists mappings, then creates the chosen role with an exact accepted Password, profile data, notifications, and a later user-ID action', async ( {
		admin,
		browser,
		editor,
		page,
		requestUtils,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Register User authored action',
		} );
		await page.waitForFunction(
			() =>
				window.wp?.blocks?.getBlockType( 'pwforms/textfield' ) &&
				window.wp?.data?.select( 'core/editor' )
		);
		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			window.wp.data.dispatch( 'core/block-editor' ).resetBlocks( [
				createBlock( 'pwforms/textfield', {
					fieldKey: 'email',
					label: 'Email',
					inputType: 'email',
				} ),
				createBlock( 'pwforms/textfield', {
					fieldKey: 'username',
					label: 'Username',
					inputType: 'text',
				} ),
				createBlock( 'pwforms/textfield', {
					fieldKey: 'password',
					label: 'Password',
					inputType: 'password',
				} ),
				createBlock( 'pwforms/textfield', {
					fieldKey: 'first_name',
					label: 'First name',
					inputType: 'text',
				} ),
				createBlock( 'pwforms/textfield', {
					fieldKey: 'last_name',
					label: 'Last name',
					inputType: 'text',
				} ),
				createBlock( 'pwforms/textfield', {
					fieldKey: 'display_name',
					label: 'Display name',
					inputType: 'text',
				} ),
				createBlock( 'pwforms/textfield', {
					fieldKey: 'website',
					label: 'Website',
					inputType: 'url',
				} ),
				createBlock( 'pwforms/buttons', {}, [
					createBlock( 'pwforms/button', {
						text: 'Register',
						action: 'submit',
					} ),
				] ),
			] );
		} );

		const actionTypeKeys = await page.evaluate( () =>
			Object.keys( window.pwformsEditorConfig?.actionTypes || {} )
		);
		expect( actionTypeKeys ).toContain( 'register_user' );
		const modal = await openActionsTab( page, editor );
		await modal
			.getByRole( 'button', { name: 'Add action', exact: true } )
			.click();
		await page.getByRole( 'menuitem', { name: 'Register User' } ).click();
		const cards = modal.locator( '.pwforms-actions__card' );
		const emailCard = cards.first();
		await emailCard
			.getByRole( 'button', { name: /Remove Email action/ } )
			.click();
		const register = cards.first();
		await register
			.getByRole( 'combobox', { name: 'Email field' } )
			.selectOption( 'email' );
		await register
			.getByRole( 'combobox', { name: 'Username field' } )
			.selectOption( 'username' );
		await register
			.getByRole( 'combobox', { name: 'Password field' } )
			.selectOption( 'password' );
		await register
			.getByRole( 'combobox', { name: 'First name field' } )
			.selectOption( 'first_name' );
		await register
			.getByRole( 'combobox', { name: 'Last name field' } )
			.selectOption( 'last_name' );
		await register
			.getByRole( 'combobox', { name: 'Display name field' } )
			.selectOption( 'display_name' );
		await register
			.getByRole( 'combobox', { name: 'Website field' } )
			.selectOption( 'website' );
		await register
			.getByRole( 'combobox', { name: 'Role' } )
			.selectOption( 'author' );
		await register
			.getByRole( 'checkbox', { name: 'Notify administrator' } )
			.check();
		await register
			.getByRole( 'textbox', { name: 'User ID output' } )
			.fill( 'Created User ID' );

		await modal
			.getByRole( 'button', { name: 'Add action', exact: true } )
			.click();
		await page.getByRole( 'menuitem', { name: 'Webhook' } ).click();
		const webhook = cards.nth( 1 );
		await webhook
			.getByRole( 'textbox', { name: 'URL', exact: true } )
			.fill( 'https://example.com/register?user_id=%Created User ID%' );
		await modal.getByRole( 'button', { name: 'Close' } ).click();
		await editor.saveDraft();

		const formId = Number(
			new URL( page.url() ).searchParams.get( 'post' )
		);
		const saved = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ formId }`,
			params: { context: 'edit' },
		} );
		expect( saved.meta._pwforms_actions ).toHaveLength( 2 );
		expect( saved.meta._pwforms_actions[ 0 ] ).toMatchObject( {
			type: 'register_user',
			settings: {
				emailField: 'email',
				usernameField: 'username',
				passwordField: 'password',
				firstNameField: 'first_name',
				lastNameField: 'last_name',
				displayNameField: 'display_name',
				websiteField: 'website',
				role: 'author',
				notifyUser: true,
				notifyAdmin: true,
				userIdOutput: 'Created User ID',
			},
		} );

		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ formId }`,
			data: { status: 'publish' },
		} );
		const landing = await createLanding(
			requestUtils,
			formId,
			'Authored registration landing'
		);
		const anonymous = await browser.newContext();
		const visitor = await anonymous.newPage();
		await visitor.goto( landing.link );
		await visitor
			.locator( 'input[name="email"]' )
			.fill( 'ada@example.org' );
		await visitor
			.locator( 'input[name="username"]' )
			.fill( 'ada-lovelace' );
		await visitor
			.locator( 'input[name="password"]' )
			.fill( EXACT_PASSWORD );
		await visitor.locator( 'input[name="first_name"]' ).fill( 'Ada' );
		await visitor.locator( 'input[name="last_name"]' ).fill( 'Lovelace' );
		await visitor
			.locator( 'input[name="display_name"]' )
			.fill( 'Ada Byron' );
		await visitor
			.locator( 'input[name="website"]' )
			.fill( 'https://example.org/ada' );
		const result = await submitFrontend( visitor );
		expect( result.status ).toBe( 200 );
		await anonymous.close();

		const created = await findUser( requestUtils, 'ada-lovelace' );
		expect( created ).toMatchObject( {
			email: 'ada@example.org',
			first_name: 'Ada',
			last_name: 'Lovelace',
			name: 'Ada Byron',
			url: 'https://example.org/ada',
			roles: [ 'author' ],
		} );
		await loginWithExactPassword(
			browser,
			new URL( landing.link ).origin,
			'ada-lovelace',
			EXACT_PASSWORD
		);

		const sideEffects = await captures( requestUtils );
		const recipients = sideEffects.mail.flatMap( ( mail ) =>
			Array.isArray( mail.to ) ? mail.to : [ mail.to ]
		);
		expect( recipients ).toContain( await siteAdminEmail( requestUtils ) );
		expect( recipients ).toContain( 'ada@example.org' );
		expect( sideEffects.webhooks ).toHaveLength( 1 );
		expect( sideEffects.webhooks[ 0 ].url ).toContain(
			`user_id=${ created.id }`
		);

		const [ submission ] = await submissions( requestUtils );
		const stored = JSON.stringify( submission.meta );
		expect( stored ).not.toContain( EXACT_PASSWORD );
		expect( stored ).not.toContain( 'user_pass' );
		expect( submission.meta._pwforms_action_results[ 0 ] ).toMatchObject( {
			type: 'register_user',
			success: true,
			meta: {
				userId: created.id,
				username: 'ada-lovelace',
				role: 'author',
				notifyUser: true,
				notifyAdmin: true,
			},
		} );
		expect(
			submission.meta._pwforms_action_results[ 0 ].outputs[ 0 ]
		).toMatchObject( {
			label: 'Created User ID',
			type: 'number',
			value: created.id,
		} );
	} );

	test( 'runs all four core notification combinations', async ( {
		page,
		requestUtils,
	} ) => {
		const combinations = [
			{ notifyUser: false, notifyAdmin: false },
			{ notifyUser: true, notifyAdmin: false },
			{ notifyUser: false, notifyAdmin: true },
			{ notifyUser: true, notifyAdmin: true },
		];

		const adminEmail = await siteAdminEmail( requestUtils );

		for ( const [ index, combination ] of combinations.entries() ) {
			await requestUtils.rest( {
				method: 'DELETE',
				path: '/pwforms-test/v1/captures',
			} );
			await requestUtils.rest( {
				method: 'POST',
				path: '/pwforms-test/v1/reset-rate-limit',
			} );
			const username = `notification-${ index }`;
			const email = `${ username }@example.org`;
			const form = await createForm( requestUtils, {
				title: `Notification combination ${ index }`,
				actions: [ registerAction( combination ) ],
			} );
			const landing = await createLanding(
				requestUtils,
				form.id,
				`Notification combination ${ index } landing`
			);
			await page.goto( landing.link );
			const result = await directRequest(
				page,
				form.id,
				{ email, username },
				`Notification password ${ index }`
			);
			expect( result.status ).toBe( 200 );

			const mail = await captures( requestUtils );
			const recipients = mail.mail.flatMap( ( message ) =>
				Array.isArray( message.to ) ? message.to : [ message.to ]
			);
			expect( recipients.includes( email ) ).toBe(
				combination.notifyUser
			);
			expect( recipients.includes( adminEmail ) ).toBe(
				combination.notifyAdmin
			);
		}
	} );

	test( 'rejects Password edge whitespace without creating a user or retaining the secret', async ( {
		browser,
		requestUtils,
	} ) => {
		const form = await createForm( requestUtils, {
			title: 'Password edge whitespace rejection',
			actions: [ registerAction( { notifyUser: false } ) ],
		} );
		const landing = await createLanding(
			requestUtils,
			form.id,
			'Password edge whitespace landing'
		);
		const context = await browser.newContext();
		const visitor = await context.newPage();
		const edgedPassword = [
			' ',
			'Edge whitespace password 2026',
			' ',
		].join( '' );
		await visitor.goto( landing.link );
		await visitor
			.locator( 'input[name="email"]' )
			.fill( 'edge@example.org' );
		await visitor.locator( 'input[name="username"]' ).fill( 'edge-user' );
		await visitor.locator( 'input[name="password"]' ).fill( edgedPassword );
		const failed = await submitFrontend( visitor );
		await visitor.locator( 'input[name="password"]' ).fill( '' );
		expect( failed.status ).toBe( 400 );
		expect( failed.body.data.field_errors ).toHaveProperty( 'password' );
		expect( await findUser( requestUtils, 'edge-user' ) ).toBeUndefined();
		const stored = await submissions( requestUtils );
		expect( JSON.stringify( stored ) ).not.toContain( edgedPassword );
		await context.close();
	} );

	test( 'completes a multi-page registration and registers from a logged-in frontend with an email-derived username', async ( {
		browser,
		page,
		requestUtils,
	} ) => {
		const multi = await createForm( requestUtils, {
			title: 'Multi-page registration',
			content: multiPageContent(),
			actions: [
				registerAction( {
					displayNameField: 'display_name',
					notifyUser: false,
				} ),
			],
		} );
		const multiLanding = await createLanding(
			requestUtils,
			multi.id,
			'Multi-page register landing'
		);
		const anonymous = await browser.newContext();
		const visitor = await anonymous.newPage();
		await visitor.goto( multiLanding.link );
		await visitor
			.locator( 'input[name="email"]' )
			.fill( 'multi@example.org' );
		await visitor.locator( 'input[name="username"]' ).fill( 'multi-user' );
		await visitor.getByRole( 'button', { name: 'Next' } ).click();
		await expect(
			visitor.locator( '.pwforms-page[data-page-index="1"]' )
		).toBeVisible();
		await visitor
			.locator( 'input[name="password"]' )
			.fill( 'Multi-page password 2026' );
		await visitor
			.locator( 'input[name="display_name"]' )
			.fill( 'Multi Page User' );
		const completed = await submitFrontend( visitor, 'Register', {
			completion: true,
		} );
		expect( completed.status ).toBe( 200 );
		await anonymous.close();
		expect( await findUser( requestUtils, 'multi-user' ) ).toMatchObject( {
			email: 'multi@example.org',
			name: 'Multi Page User',
			roles: [ 'subscriber' ],
		} );

		const loggedIn = await createForm( requestUtils, {
			title: 'Logged-in email username registration',
			content: directContent( { explicitUsername: false } ),
			actions: [
				registerAction( { usernameField: '', notifyUser: false } ),
			],
		} );
		const loggedInLanding = await createLanding(
			requestUtils,
			loggedIn.id,
			'Logged-in register landing'
		);
		await page.goto( loggedInLanding.link );
		await expect( page.locator( '#wpadminbar' ) ).toBeVisible();
		await page
			.locator( 'input[name="email"]' )
			.fill( 'logged-in@example.org' );
		await page
			.locator( 'input[name="password"]' )
			.fill( 'Logged-in password 2026' );
		const loggedInResult = await submitFrontend( page );
		expect( loggedInResult.status ).toBe( 200 );
		expect(
			await findUser( requestUtils, 'logged-in@example.org' )
		).toMatchObject( {
			email: 'logged-in@example.org',
			roles: [ 'subscriber' ],
		} );
	} );

	test( 'returns mapped duplicate errors without redirecting, stores a safe blocker, and stops later actions', async ( {
		browser,
		requestUtils,
	} ) => {
		await requestUtils.createUser( {
			username: 'already-used',
			email: 'already-used@example.org',
			password: 'Existing user password 2026',
			roles: [ 'subscriber' ],
		} );
		const thanks = await requestUtils.createPage( {
			status: 'publish',
			title: 'Registration should not redirect here',
			content: '<p>Wrong redirect.</p>',
		} );
		const form = await createForm( requestUtils, {
			title: 'Duplicate registration blocker',
			actions: [ captureAction(), registerAction() ],
			redirectUrl: thanks.link,
		} );
		const landing = await createLanding(
			requestUtils,
			form.id,
			'Duplicate register landing'
		);

		for ( const duplicate of [
			{
				email: 'already-used@example.org',
				username: 'fresh-username',
				field: 'email',
			},
			{
				email: 'fresh-address@example.org',
				username: 'already-used',
				field: 'username',
			},
		] ) {
			await requestUtils.rest( {
				method: 'POST',
				path: '/pwforms-test/v1/reset-rate-limit',
			} );
			const context = await browser.newContext();
			const visitor = await context.newPage();
			await visitor.goto( landing.link );
			await visitor
				.locator( 'input[name="email"]' )
				.fill( duplicate.email );
			await visitor
				.locator( 'input[name="username"]' )
				.fill( duplicate.username );
			await visitor
				.locator( 'input[name="password"]' )
				.fill( 'Duplicate password 2026' );
			const failed = await submitFrontend( visitor );
			await visitor.locator( 'input[name="password"]' ).fill( '' );
			expect( failed.status ).toBe( 400 );
			expect( failed.body.data.field_errors ).toHaveProperty(
				duplicate.field
			);
			expect( visitor.url() ).toBe( landing.link );
			await expect(
				visitor.locator( '[data-pwforms-validation-message]' )
			).toBeVisible();
			await context.close();
		}

		expect( ( await captures( requestUtils ) ).webhooks ).toHaveLength( 0 );
		const stored = await submissions( requestUtils );
		expect( stored ).toHaveLength( 2 );
		for ( const submission of stored ) {
			const results = submission.meta._pwforms_action_results;
			expect( results ).toHaveLength( 1 );
			expect( results[ 0 ] ).toMatchObject( {
				type: 'register_user',
				success: false,
			} );
			expect( JSON.stringify( results ) ).not.toContain(
				'Duplicate password 2026'
			);
		}
	} );

	test( 'heals stale duplicate Register User actions before one account is created', async ( {
		page,
		requestUtils,
	} ) => {
		const first = registerAction();
		const second = {
			...registerAction(),
			id: '60000000-0000-4000-8000-000000000003',
		};
		const form = await createForm( requestUtils, {
			title: 'Stale duplicate registration',
			actions: [ first ],
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/pwforms-test/v1/raw-actions/${ form.id }`,
			data: { actions: [ first, second ] },
		} );
		const landing = await createLanding(
			requestUtils,
			form.id,
			'Stale duplicate registration landing'
		);

		await page.goto( landing.link );
		await page
			.locator( 'input[name="email"]' )
			.fill( 'single@example.org' );
		await page.locator( 'input[name="username"]' ).fill( 'single-user' );
		await page
			.locator( 'input[name="password"]' )
			.fill( 'Single password 2026' );
		const response = await submitFrontend( page );
		await page.locator( 'input[name="password"]' ).fill( '' );

		expect( response.status ).toBe( 200 );
		expect( await findUser( requestUtils, 'single-user' ) ).toMatchObject( {
			email: 'single@example.org',
		} );
		const stored = await submissions( requestUtils );
		expect( stored ).toHaveLength( 1 );
		expect( stored[ 0 ].meta._pwforms_action_results ).toHaveLength( 1 );
		const persisted = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ form.id }`,
			params: { context: 'edit' },
		} );
		expect( persisted.meta._pwforms_actions ).toHaveLength( 2 );
		expect( persisted.meta._pwforms_actions ).toEqual( [ first, second ] );
	} );

	test( 'runs an extension blocker dependency closure before an earlier-authored ordinary action', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await createForm( requestUtils, {
			title: 'Extension blocker dependency closure',
			actions: [
				ordinaryAction(),
				{
					id: '70000000-0000-4000-8000-000000000001',
					type: 'pwforms-test-producer',
					requirement: '',
					settings: { outputName: 'Gate Token' },
				},
				{
					id: '70000000-0000-4000-8000-000000000002',
					type: 'pwforms-test-chain',
					requirement: '',
					settings: {
						outputName: 'Second Gate',
						template: '%Gate Token%',
					},
				},
				{
					id: '70000000-0000-4000-8000-000000000003',
					type: 'pwforms-test-blocker',
					requirement: '=%Second Gate% == "ready"',
					settings: {},
				},
			],
		} );
		const landing = await createLanding(
			requestUtils,
			form.id,
			'Extension blocker landing'
		);
		await page.goto( landing.link );
		await page
			.locator( 'input[name="email"]' )
			.fill( 'closure@example.org' );
		await page.locator( 'input[name="username"]' ).fill( 'closure-user' );
		await page
			.locator( 'input[name="password"]' )
			.fill( 'Closure password 2026' );

		const response = await submitFrontend( page );
		await page.locator( 'input[name="password"]' ).fill( '' );
		expect( response.status ).toBe( 400 );
		const captured = await captures( requestUtils );
		expect( captured.webhooks ).toHaveLength( 0 );
		expect( captured.action_events ).toEqual( [
			'producer',
			'chain:Second Gate',
			'blocker',
		] );
		const stored = await submissions( requestUtils );
		expect(
			stored[ 0 ].meta._pwforms_action_results.map(
				( result ) => result.type
			)
		).toEqual( [
			'pwforms-test-producer',
			'pwforms-test-chain',
			'pwforms-test-blocker',
		] );
	} );

	test( 'preflights a malformed blocker before any ordinary side effect', async ( {
		page,
		requestUtils,
	} ) => {
		const historicalActions = [
			ordinaryAction(),
			{
				id: '71000000-0000-4000-8000-000000000001',
				type: 'pwforms-test-blocker',
				requirement: '=(broken',
				settings: {},
			},
		];
		const canonicalActions = structuredClone( historicalActions );
		canonicalActions[ 1 ].requirement = '';
		const malformed = await createForm( requestUtils, {
			title: 'Malformed blocker preflight',
			actions: canonicalActions,
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/pwforms-test/v1/raw-actions/${ malformed.id }`,
			data: { actions: historicalActions },
		} );
		const landing = await createLanding(
			requestUtils,
			malformed.id,
			'Malformed blocker preflight landing'
		);
		await page.goto( landing.link );
		const response = await directRequest(
			page,
			malformed.id,
			{ email: 'malformed@example.org', username: 'malformed' },
			'Malformed password 2026'
		);
		const cycleCaptures = await captures( requestUtils );
		const cycleSubmissions = await submissions( requestUtils );
		expect( response.status ).toBe( 400 );
		expect( cycleCaptures ).toMatchObject( {
			webhooks: [],
			action_events: [],
		} );
		expect( cycleSubmissions ).toHaveLength( 0 );
	} );

	test( 'preflights an invalid nonblocking prerequisite inherited by a blocker', async ( {
		page,
		requestUtils,
	} ) => {
		const historicalActions = [
			ordinaryAction(),
			{
				id: '71500000-0000-4000-8000-000000000001',
				type: 'pwforms-test-chain',
				requirement: '',
				settings: {
					outputName: 'Second Gate',
					template: '%Missing%',
				},
			},
			{
				id: '71500000-0000-4000-8000-000000000002',
				type: 'pwforms-test-blocker',
				requirement: '=%Second Gate% == "ready"',
				settings: {},
			},
		];
		const canonicalActions = structuredClone( historicalActions );
		canonicalActions[ 1 ].settings.template = '%email%';
		const form = await createForm( requestUtils, {
			title: 'Invalid transitive blocker prerequisite',
			actions: canonicalActions,
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/pwforms-test/v1/raw-actions/${ form.id }`,
			data: { actions: historicalActions },
		} );
		const landing = await createLanding(
			requestUtils,
			form.id,
			'Invalid transitive blocker prerequisite landing'
		);
		await page.goto( landing.link );
		const response = await directRequest(
			page,
			form.id,
			{ email: 'transitive-invalid@example.org' },
			'Transitive invalid password 2026'
		);
		expect( response.status ).toBe( 400 );
		expect( await captures( requestUtils ) ).toMatchObject( {
			webhooks: [],
			action_events: [],
		} );
		expect( await submissions( requestUtils ) ).toHaveLength( 0 );
	} );

	test( 'does not invent a field owner for a blank configured output name', async ( {
		page,
		requestUtils,
	} ) => {
		const historicalActions = [
			ordinaryAction(),
			{
				id: '71600000-0000-4000-8000-000000000001',
				type: 'pwforms-test-chain',
				requirement: '',
				settings: { outputName: '', template: '' },
			},
			{
				id: '71600000-0000-4000-8000-000000000002',
				type: 'pwforms-test-blocker',
				requirement: '=%field% == "ready"',
				settings: {},
			},
		];
		const canonicalActions = structuredClone( historicalActions );
		canonicalActions[ 1 ].settings.outputName = 'Field Output';
		canonicalActions[ 2 ].requirement = '=%Field Output% == "ready"';
		const form = await createForm( requestUtils, {
			title: 'Blank action output name',
			actions: canonicalActions,
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/pwforms-test/v1/raw-actions/${ form.id }`,
			data: { actions: historicalActions },
		} );
		const landing = await createLanding(
			requestUtils,
			form.id,
			'Blank action output name landing'
		);
		await page.goto( landing.link );
		const response = await directRequest(
			page,
			form.id,
			{ email: 'blank-output@example.org' },
			'Blank output password 2026'
		);
		expect( response.status ).toBe( 400 );
		expect( await captures( requestUtils ) ).toMatchObject( {
			webhooks: [],
			action_events: [],
		} );
		expect( await submissions( requestUtils ) ).toHaveLength( 0 );
	} );

	test( 'uses the registered default output name when a legacy envelope omits it', async ( {
		page,
		requestUtils,
	} ) => {
		const legacyActions = [
			ordinaryAction(),
			{
				id: '71700000-0000-4000-8000-000000000001',
				type: 'pwforms-test-chain',
				requirement: '',
				settings: { template: '' },
			},
			{
				id: '71700000-0000-4000-8000-000000000002',
				type: 'pwforms-test-blocker',
				requirement: '=%Chain Output% == "ready"',
				settings: {},
			},
		];
		const form = await createForm( requestUtils, {
			title: 'Default action output name',
			actions: legacyActions,
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/pwforms-test/v1/raw-actions/${ form.id }`,
			data: { actions: legacyActions },
		} );
		const persisted = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ form.id }`,
			params: { context: 'edit' },
		} );
		expect(
			persisted.meta._pwforms_actions[ 1 ].settings
		).not.toHaveProperty( 'outputName' );
		const landing = await createLanding(
			requestUtils,
			form.id,
			'Default action output name landing'
		);
		await page.goto( landing.link );
		const response = await directRequest(
			page,
			form.id,
			{ email: 'default-output@example.org' },
			'Default output password 2026'
		);
		expect( response.status ).toBe( 400 );
		const captured = await captures( requestUtils );
		expect( captured.webhooks ).toEqual( [] );
		expect( captured.action_events ).toEqual( [
			'chain:Chain Output',
			'blocker',
		] );
		const [ submission ] = await submissions( requestUtils );
		expect(
			submission.meta._pwforms_action_results.map(
				( result ) => result.type
			)
		).toEqual( [ 'pwforms-test-chain', 'pwforms-test-blocker' ] );
	} );

	test( 'preflights a blocker dependency cycle before any ordinary side effect', async ( {
		page,
		requestUtils,
	} ) => {
		const cycle = await createForm( requestUtils, {
			title: 'Blocking dependency cycle',
			actions: [
				ordinaryAction(),
				{
					id: '71000000-0000-4000-8000-000000000002',
					type: 'pwforms-test-chain',
					requirement: '=%Beta Output% == "ready"',
					settings: {
						outputName: 'Alpha Output',
						template: '',
					},
				},
				{
					id: '71000000-0000-4000-8000-000000000003',
					type: 'pwforms-test-chain',
					requirement: '=%Alpha Output% == "ready"',
					settings: {
						outputName: 'Beta Output',
						template: '',
					},
				},
				{
					id: '71000000-0000-4000-8000-000000000004',
					type: 'pwforms-test-blocker',
					requirement: '=%Alpha Output% == "ready"',
					settings: {},
				},
			],
		} );
		const persistedCycle = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ cycle.id }`,
			params: { context: 'edit' },
		} );
		expect(
			persistedCycle.meta._pwforms_actions.map(
				( action ) => action.requirement
			)
		).toEqual( [
			'',
			'=%Beta Output% == "ready"',
			'=%alpha-output% == "ready"',
			'=%alpha-output% == "ready"',
		] );
		const landing = await createLanding(
			requestUtils,
			cycle.id,
			'Blocking dependency cycle landing'
		);
		await page.goto( landing.link );
		const response = await directRequest(
			page,
			cycle.id,
			{ email: 'cycle@example.org', username: 'cycle' },
			'Cycle password 2026'
		);
		const cycleCaptures = await captures( requestUtils );
		const cycleSubmissions = await submissions( requestUtils );
		expect( cycleCaptures ).toMatchObject( {
			webhooks: [],
			action_events: [],
		} );
		expect( cycleSubmissions ).toHaveLength( 0 );
		expect( response.status ).toBe( 400 );
	} );

	test( 'keeps submitted field provenance ahead of a colliding action output', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await createForm( requestUtils, {
			title: 'Submitted output collision',
			content: directContent() + field( 'status', 'Status' ),
			actions: [
				{
					id: '72000000-0000-4000-8000-000000000001',
					type: 'pwforms-test-chain',
					requirement: '',
					settings: { outputName: 'Status', template: '' },
				},
				{
					id: '72000000-0000-4000-8000-000000000002',
					type: 'pwforms-test-blocker',
					requirement: '=%status% == "submitted"',
					settings: {},
				},
				ordinaryAction(),
			],
		} );
		const landing = await createLanding(
			requestUtils,
			form.id,
			'Submitted output collision landing'
		);
		await page.goto( landing.link );
		const response = await directRequest(
			page,
			form.id,
			{
				email: 'collision@example.org',
				username: 'collision',
				status: 'submitted',
			},
			'Collision password 2026'
		);
		expect( response.status ).toBe( 400 );
		const captured = await captures( requestUtils );
		expect( captured.action_events ).toEqual( [ 'blocker' ] );
		expect( captured.webhooks ).toEqual( [] );
	} );

	test( 'blocks invalid embed-override registration without materializing rules in the reusable form', async ( {
		browser,
		requestUtils,
	} ) => {
		await requestUtils.createUser( {
			username: 'override-existing',
			email: 'override-existing@example.org',
			password: 'Existing override user 2026',
			roles: [ 'subscriber' ],
		} );
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Reusable form without registration rules',
			content: directContent(),
		} );
		const sourceBefore = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ form.id }`,
			params: { context: 'edit' },
		} );
		expect( sourceBefore.content.raw ).not.toContain(
			'wordpress_email_available'
		);
		expect( sourceBefore.content.raw ).not.toContain(
			'wordpress_username_available'
		);

		const override = {
			formId: form.id,
			embedId: '73000000-0000-4000-8000-000000000001',
			overrideActions: true,
			actions: [ registerAction( { notifyUser: false } ) ],
		};
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Register User override landing',
			content: `<!-- wp:pwforms/form ${ JSON.stringify(
				override
			) } /-->`,
		} );
		const context = await browser.newContext();
		const visitor = await context.newPage();
		await visitor.goto( landing.link );
		await visitor
			.locator( 'input[name="email"]' )
			.fill( 'override-existing@example.org' );
		await visitor
			.locator( 'input[name="username"]' )
			.fill( 'override-fresh' );
		await visitor
			.locator( 'input[name="password"]' )
			.fill( 'Override rejection password 2026' );
		const failed = await submitFrontend( visitor );
		await visitor.locator( 'input[name="password"]' ).fill( '' );
		expect( failed.status ).toBe( 400 );
		expect( failed.body.data.field_errors ).toHaveProperty( 'email' );
		expect( visitor.url() ).toBe( landing.link );
		expect(
			await findUser( requestUtils, 'override-fresh' )
		).toBeUndefined();
		await context.close();

		const sourceAfter = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ form.id }`,
			params: { context: 'edit' },
		} );
		expect( sourceAfter.content.raw ).toBe( sourceBefore.content.raw );
	} );

	test( 'keeps higher roles disabled for a lower-capability editor and rejects forged role metadata while preserving an unchanged saved action', async ( {
		browser,
		requestUtils,
	} ) => {
		const authorPassword = 'Lower capability password 2026';
		await requestUtils.createUser( {
			username: 'forms-author',
			email: 'forms-author@example.org',
			password: authorPassword,
			roles: [ 'author' ],
		} );
		const lower = await RequestUtils.setup( {
			user: { username: 'forms-author', password: authorPassword },
			baseURL: requestUtils.baseURL,
		} );
		await lower.setupRest();
		const form = await lower.createRecord( 'pwforms_form', {
			status: 'draft',
			title: 'Higher role preservation',
			content: directContent(),
		} );
		const elevated = registerAction( { role: 'administrator' } );
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: { meta: { _pwforms_actions: [ elevated ] } },
		} );

		const lowerContext = await browser.newContext( {
			baseURL: requestUtils.baseURL,
			storageState: { cookies: [], origins: [] },
		} );
		const lowerPage = await lowerContext.newPage();
		await lowerPage.goto( '/wp-login.php' );
		await lowerPage.locator( '#user_login' ).fill( 'forms-author' );
		await lowerPage.locator( '#user_pass' ).fill( authorPassword );
		await Promise.all( [
			lowerPage.waitForURL( /wp-admin|profile\.php/ ),
			lowerPage.locator( '#wp-submit' ).click(),
		] );
		await lowerPage.goto(
			`/wp-admin/post.php?post=${ form.id }&action=edit`
		);
		await lowerPage.waitForFunction(
			() => window.pwformsEditorConfig?.actionTypes?.register_user
		);
		const roleOptions = await lowerPage.evaluate( () => {
			const definition =
				window.pwformsEditorConfig.actionTypes.register_user;
			return definition.controls.find(
				( control ) => control.key === 'role'
			).options;
		} );
		expect(
			roleOptions.find( ( option ) => option.value === 'subscriber' )
				.disabled || false
		).toBe( false );
		expect(
			roleOptions.find( ( option ) => option.value === 'administrator' )
				.disabled
		).toBe( true );
		expect(
			roleOptions.find( ( option ) => option.value === 'editor' ).disabled
		).toBe( true );

		await lower.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: {
				title: 'Unrelated title edit by author',
				meta: { _pwforms_actions: [ elevated ] },
			},
		} );
		let stored = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ form.id }`,
			params: { context: 'edit' },
		} );
		expect( stored.meta._pwforms_actions[ 0 ].settings.role ).toBe(
			'administrator'
		);

		await expect(
			lower.rest( {
				method: 'POST',
				path: `/wp/v2/pwforms_form/${ form.id }`,
				data: {
					meta: {
						_pwforms_actions: [
							registerAction( { role: 'editor' } ),
						],
					},
				},
			} )
		).rejects.toMatchObject( {
			code: 'pwforms_action_settings_forbidden',
			data: { status: 403 },
		} );
		stored = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ form.id }`,
			params: { context: 'edit' },
		} );
		expect( stored.meta._pwforms_actions[ 0 ].settings.role ).toBe(
			'administrator'
		);

		await lowerContext.close();
		await lower.request.dispose();
	} );
} );
