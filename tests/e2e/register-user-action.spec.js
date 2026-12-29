/**
 * Register User submission action E2E coverage.
 *
 * @package PressWOW\Forms\Tests
 */

// Playwright otherwise writes an automatic ARIA snapshot after a failure. That
// snapshot could retain the current value of a Password control.
process.env.PLAYWRIGHT_NO_COPY_PROMPT = '1';

const { RequestUtils } = require( '@wordpress/e2e-test-utils-playwright' );
const { test, expect, withAnonymousPage } = require( './helpers/test-fixture' );
const { openSettingsModal, waitForFormsEditorReady } = require( './helpers/editor' );
const {
	buttonsMarkup,
	clearCaptures,
	createUser,
	fieldMarkup,
	getCaptures,
	getSubmissions,
	getUsers,
	pageMarkup,
	seedForm,
	seedFormAndPage,
	seedLandingPage,
} = require( './helpers/fixtures' );
const { readRenderedGenerationAuthority } = require( './helpers/generation-authority' );

test.use( { trace: 'off', screenshot: 'off', video: 'off' } );
test.describe.configure( { mode: 'serial' } );

const EXACT_PASSWORD = 'Exact <&> Password 2026';
const REGISTER_ACTION_ID = '60000000-0000-4000-8000-000000000001';
const CAPTURE_ACTION_ID = '60000000-0000-4000-8000-000000000002';

const allowSubmissionResponse = ( entry ) =>
	typeof entry.url === 'function' && entry.url().includes( '/pwforms/v1/submissions' );

const field = ( key, label, inputType = 'text', validationRules = [] ) =>
	fieldMarkup( 'textfield', { fieldKey: key, label, inputType, validationRules } );

const actionButton = ( action = 'submit', text = 'Register' ) =>
	buttonsMarkup( [ { text, action } ] );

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
	actionButton();

const multiPageContent = () =>
	pageMarkup(
		[
			field( 'email', 'Email', 'email' ),
			field( 'username', 'Username' ),
			actionButton( 'next', 'Next' ),
		],
		{ pageIndex: 0 }
	) +
	pageMarkup(
		[
			field( 'password', 'Password', 'password' ),
			field( 'display_name', 'Display name' ),
			actionButton(),
		],
		{ pageIndex: 1 }
	);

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

const seedRegistration = (
	requestUtils,
	{ title, content = directContent(), actions, redirectUrl = '' }
) =>
	seedFormAndPage( requestUtils, {
		title,
		content,
		meta: { _pwforms_actions: actions, _pwforms_redirect_url: redirectUrl },
	} );

const readFormEdit = ( requestUtils, formId ) =>
	requestUtils.rest( { path: `/wp/v2/pwforms_form/${ formId }`, params: { context: 'edit' } } );

const findUser = async ( requestUtils, login ) =>
	( await getUsers( requestUtils ) ).find( ( user ) => user.username === login );

const publishedSubmissions = ( requestUtils ) =>
	getSubmissions( requestUtils, { status: 'publish' } );

// WordPress sends the admin new-user notification to the site's admin_email setting.
const siteAdminEmail = async ( requestUtils ) => {
	const settings = await requestUtils.rest( { path: '/wp/v2/settings' } );
	expect( settings.email ).toBeTruthy();
	return settings.email;
};

const mailRecipients = ( captured ) =>
	captured.mail.flatMap( ( mail ) => ( Array.isArray( mail.to ) ? mail.to : [ mail.to ] ) );

const fillFields = async ( page, values ) => {
	for ( const [ name, value ] of Object.entries( values ) ) {
		await page.locator( `input[name="${ name }"]` ).fill( value );
	}
};

const addAction = async ( page, modal, label ) => {
	await modal.getByRole( 'button', { name: 'Add action', exact: true } ).click();
	await page.getByRole( 'menuitem', { name: label } ).click();
};

async function submitFrontend( page, buttonName = 'Register', { completion = false } = {} ) {
	const responsePromise = page
		.waitForResponse( ( response ) => {
			if ( response.request().method() !== 'POST' ) {
				return false;
			}
			const url = response.url();
			return completion
				? /\/pwforms\/v1\/responses\/\d+\/complete(?:\?|$)/u.test( url )
				: url.includes( '/pwforms/v1/submissions' ) ||
						url.includes( '/pwforms/v1/responses/' );
		} )
		.then( async ( response ) => ( {
			status: response.status(),
			body: await response.json().catch( () => null ),
		} ) );
	await page.getByRole( 'button', { name: buttonName, exact: true } ).click();
	return responsePromise;
}

async function submitAnonymousRejected(
	browser,
	url,
	values,
	expectedField,
	{ expectValidationBanner = false } = {}
) {
	await withAnonymousPage(
		browser,
		async ( visitor ) => {
			await visitor.goto( url );
			await fillFields( visitor, values );
			const failed = await submitFrontend( visitor );
			await visitor.locator( 'input[name="password"]' ).fill( '' );
			expect( failed.status ).toBe( 400 );
			expect( failed.body.data.field_errors ).toHaveProperty( expectedField );
			expect( visitor.url() ).toBe( url );
			if ( expectValidationBanner ) {
				await expect( visitor.locator( '[data-pwforms-validation-message]' ) ).toBeVisible();
			}
		},
		{ allowResponse: allowSubmissionResponse }
	);
}

async function loginWithExactPassword( browser, baseURL, username, password ) {
	await withAnonymousPage( browser, async ( loginPage ) => {
		await loginPage.goto( `${ baseURL }/wp-login.php` );
		await loginPage.locator( '#user_login' ).fill( username );
		await loginPage.locator( '#user_pass' ).fill( password );
		await Promise.all( [
			loginPage.waitForURL( /wp-admin|profile\.php/ ),
			loginPage.locator( '#wp-submit' ).click(),
		] );
		await expect( loginPage.locator( '#wpadminbar' ) ).toBeVisible();
	} );
}

async function openActionsTab( page, editor ) {
	const { modal } = await openSettingsModal( page, editor );
	await modal.getByRole( 'tab', { name: 'Actions' } ).click();
	await expect( modal.locator( '.pwforms-settings__field-descriptors-loading' ) ).toHaveCount( 0 );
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
		await waitForFormsEditorReady( page );
		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			const fields = [
				[ 'email', 'Email', 'email' ],
				[ 'username', 'Username', 'text' ],
				[ 'password', 'Password', 'password' ],
				[ 'first_name', 'First name', 'text' ],
				[ 'last_name', 'Last name', 'text' ],
				[ 'display_name', 'Display name', 'text' ],
				[ 'website', 'Website', 'url' ],
			].map( ( [ fieldKey, label, inputType ] ) =>
				createBlock( 'pwforms/textfield', { fieldKey, label, inputType } )
			);
			window.wp.data.dispatch( 'core/block-editor' ).resetBlocks( [
				...fields,
				createBlock( 'pwforms/buttons', {}, [
					createBlock( 'pwforms/button', { text: 'Register', action: 'submit' } ),
				] ),
			] );
		} );

		const actionTypeKeys = await page.evaluate( () =>
			Object.keys( window.pwformsEditorConfig?.actionTypes || {} )
		);
		expect( actionTypeKeys ).toContain( 'register_user' );

		const modal = await openActionsTab( page, editor );
		await addAction( page, modal, 'Register User' );

		// Brand-new forms start with one canonical Email action; remove it so
		// Register User becomes the first action before the follow-up Webhook.
		const cards = modal.locator( '.pwforms-actions__card' );
		await cards.first().getByRole( 'button', { name: /Remove Email action/ } ).click();

		const register = cards.first();
		for ( const [ label, option ] of [
			[ 'Email field', 'email' ],
			[ 'Username field', 'username' ],
			[ 'Password field', 'password' ],
			[ 'First name field', 'first_name' ],
			[ 'Last name field', 'last_name' ],
			[ 'Display name field', 'display_name' ],
			[ 'Website field', 'website' ],
			[ 'Role', 'author' ],
		] ) {
			await register.getByRole( 'combobox', { name: label } ).selectOption( option );
		}
		await register.getByRole( 'checkbox', { name: 'Notify administrator' } ).check();
		await register.getByRole( 'textbox', { name: 'User ID output' } ).fill( 'Created User ID' );

		await addAction( page, modal, 'Webhook' );
		await cards
			.nth( 1 )
			.getByRole( 'textbox', { name: 'URL', exact: true } )
			.fill( 'https://example.com/register?user_id=%Created User ID%' );
		await modal.getByRole( 'button', { name: 'Close' } ).click();
		await editor.saveDraft();

		const formId = Number( new URL( page.url() ).searchParams.get( 'post' ) );
		const saved = await readFormEdit( requestUtils, formId );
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
		const landing = await seedLandingPage( requestUtils, {
			formId,
			title: 'Authored registration landing',
		} );

		await withAnonymousPage( browser, async ( visitor ) => {
			await visitor.goto( landing.link );
			await fillFields( visitor, {
				email: 'ada@example.org',
				username: 'ada-lovelace',
				password: EXACT_PASSWORD,
				first_name: 'Ada',
				last_name: 'Lovelace',
				display_name: 'Ada Byron',
				website: 'https://example.org/ada',
			} );
			const result = await submitFrontend( visitor );
			expect( result.status ).toBe( 200 );
			expect( result.body ).toMatchObject( {
				success: true,
				confirmation: { redirect_url: '' },
			} );
		} );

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

		const sideEffects = await getCaptures( requestUtils );
		const recipients = mailRecipients( sideEffects );
		expect( recipients ).toContain( await siteAdminEmail( requestUtils ) );
		expect( recipients ).toContain( 'ada@example.org' );
		expect( sideEffects.webhooks ).toHaveLength( 1 );
		expect( sideEffects.webhooks[ 0 ].url ).toContain( `user_id=${ created.id }` );

		const [ submission ] = await publishedSubmissions( requestUtils );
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
		expect( submission.meta._pwforms_action_results[ 0 ].outputs[ 0 ] ).toMatchObject( {
			label: 'Created User ID',
			type: 'number',
			value: created.id,
		} );
	} );

	test( 'runs all four core notification combinations', async ( { page, requestUtils } ) => {
		const combinations = [
			{ notifyUser: false, notifyAdmin: false },
			{ notifyUser: true, notifyAdmin: false },
			{ notifyUser: false, notifyAdmin: true },
			{ notifyUser: true, notifyAdmin: true },
		];
		const adminEmail = await siteAdminEmail( requestUtils );

		for ( const [ index, combination ] of combinations.entries() ) {
			await clearCaptures( requestUtils );
			const username = `notification-${ index }`;
			const email = `${ username }@example.org`;
			const { form, landing } = await seedRegistration( requestUtils, {
				title: `Notification combination ${ index }`,
				actions: [ registerAction( combination ) ],
			} );

			await page.goto( landing.link );
			const result = await directRequest(
				page,
				form.id,
				{ email, username },
				`Notification password ${ index }`
			);
			expect( result.status ).toBe( 200 );

			const recipients = mailRecipients( await getCaptures( requestUtils ) );
			expect( recipients.includes( email ) ).toBe( combination.notifyUser );
			expect( recipients.includes( adminEmail ) ).toBe( combination.notifyAdmin );
		}
	} );

	test( 'rejects Password edge whitespace without creating a user or retaining the secret', async ( {
		browser,
		requestUtils,
	} ) => {
		const { landing } = await seedRegistration( requestUtils, {
			title: 'Password edge whitespace rejection',
			actions: [ registerAction( { notifyUser: false } ) ],
		} );
		const edgedPassword = ' Edge whitespace password 2026 ';

		await submitAnonymousRejected(
			browser,
			landing.link,
			{ email: 'edge@example.org', username: 'edge-user', password: edgedPassword },
			'password'
		);

		expect( await findUser( requestUtils, 'edge-user' ) ).toBeUndefined();
		expect( JSON.stringify( await publishedSubmissions( requestUtils ) ) ).not.toContain(
			edgedPassword
		);
	} );

	test( 'completes a multi-page registration and registers from a logged-in frontend with an email-derived username', async ( {
		browser,
		page,
		requestUtils,
	} ) => {
		const { landing: multiLanding } = await seedRegistration( requestUtils, {
			title: 'Multi-page registration',
			content: multiPageContent(),
			actions: [ registerAction( { displayNameField: 'display_name', notifyUser: false } ) ],
		} );

		await withAnonymousPage( browser, async ( visitor ) => {
			await visitor.goto( multiLanding.link );
			await fillFields( visitor, { email: 'multi@example.org', username: 'multi-user' } );
			await visitor.getByRole( 'button', { name: 'Next' } ).click();
			await expect( visitor.locator( '.pwforms-page[data-page-index="1"]' ) ).toBeVisible();
			await fillFields( visitor, {
				password: 'Multi-page password 2026',
				display_name: 'Multi Page User',
			} );
			const completed = await submitFrontend( visitor, 'Register', { completion: true } );
			expect( completed.status ).toBe( 200 );
			expect( completed.body ).toMatchObject( {
				success: true,
				confirmation: { redirect_url: '' },
			} );
		} );
		expect( await findUser( requestUtils, 'multi-user' ) ).toMatchObject( {
			email: 'multi@example.org',
			name: 'Multi Page User',
			roles: [ 'subscriber' ],
		} );

		const { landing: loggedInLanding } = await seedRegistration( requestUtils, {
			title: 'Logged-in email username registration',
			content: directContent( { explicitUsername: false } ),
			actions: [ registerAction( { usernameField: '', notifyUser: false } ) ],
		} );
		await page.goto( loggedInLanding.link );
		await expect( page.locator( '#wpadminbar' ) ).toBeVisible();
		await fillFields( page, {
			email: 'logged-in@example.org',
			password: 'Logged-in password 2026',
		} );
		expect( ( await submitFrontend( page ) ).status ).toBe( 200 );
		expect( await findUser( requestUtils, 'logged-in@example.org' ) ).toMatchObject( {
			email: 'logged-in@example.org',
			roles: [ 'subscriber' ],
		} );
	} );

	test( 'returns mapped duplicate errors without redirecting, stores a safe blocker, and stops later actions', async ( {
		browser,
		requestUtils,
	} ) => {
		await createUser( requestUtils, {
			username: 'already-used',
			email: 'already-used@example.org',
			password: 'Existing user password 2026',
			roles: [ 'subscriber' ],
		} );
		const thanks = await seedLandingPage( requestUtils, {
			title: 'Registration should not redirect here',
			content: '<p>Wrong redirect.</p>',
		} );
		const { landing } = await seedRegistration( requestUtils, {
			title: 'Duplicate registration blocker',
			// Webhook is authored before Register User to prove the blocking
			// action runs first and prevents ordinary side effects on failure.
			actions: [ captureAction(), registerAction() ],
			redirectUrl: thanks.link,
		} );

		for ( const duplicate of [
			{ email: 'already-used@example.org', username: 'fresh-username', field: 'email' },
			{ email: 'fresh-address@example.org', username: 'already-used', field: 'username' },
		] ) {
			await submitAnonymousRejected(
				browser,
				landing.link,
				{
					email: duplicate.email,
					username: duplicate.username,
					password: 'Duplicate password 2026',
				},
				duplicate.field,
				{ expectValidationBanner: true }
			);
		}

		expect( ( await getCaptures( requestUtils ) ).webhooks ).toHaveLength( 0 );
		const stored = await publishedSubmissions( requestUtils );
		expect( stored ).toHaveLength( 2 );
		for ( const submission of stored ) {
			const results = submission.meta._pwforms_action_results;
			expect( results ).toHaveLength( 1 );
			expect( results[ 0 ] ).toMatchObject( { type: 'register_user', success: false } );
			expect( JSON.stringify( results ) ).not.toContain( 'Duplicate password 2026' );
		}
	} );

	test( 'heals stale duplicate Register User actions before one account is created', async ( {
		page,
		requestUtils,
	} ) => {
		const first = registerAction();
		const second = { ...registerAction(), id: '60000000-0000-4000-8000-000000000003' };
		const { form, landing } = await seedRegistration( requestUtils, {
			title: 'Stale duplicate registration',
			actions: [ first ],
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/pwforms-test/v1/raw-actions/${ form.id }`,
			data: { actions: [ first, second ] },
		} );

		await page.goto( landing.link );
		await fillFields( page, {
			email: 'single@example.org',
			username: 'single-user',
			password: 'Single password 2026',
		} );
		const response = await submitFrontend( page );
		await page.locator( 'input[name="password"]' ).fill( '' );

		expect( response.status ).toBe( 200 );
		expect( await findUser( requestUtils, 'single-user' ) ).toMatchObject( {
			email: 'single@example.org',
		} );
		const stored = await publishedSubmissions( requestUtils );
		expect( stored ).toHaveLength( 1 );
		expect( stored[ 0 ].meta._pwforms_action_results ).toHaveLength( 1 );
		const persisted = await readFormEdit( requestUtils, form.id );
		expect( persisted.meta._pwforms_actions ).toEqual( [ first, second ] );
	} );

	test( 'blocks invalid embed-override registration without materializing rules in the reusable form', async ( {
		browser,
		requestUtils,
	} ) => {
		await createUser( requestUtils, {
			username: 'override-existing',
			email: 'override-existing@example.org',
			password: 'Existing override user 2026',
			roles: [ 'subscriber' ],
		} );
		const form = await seedForm( requestUtils, {
			title: 'Reusable form without registration rules',
			content: directContent(),
		} );
		const sourceBefore = await readFormEdit( requestUtils, form.id );
		expect( sourceBefore.content.raw ).not.toContain( 'wordpress_email_available' );
		expect( sourceBefore.content.raw ).not.toContain( 'wordpress_username_available' );

		const landing = await seedLandingPage( requestUtils, {
			title: 'Register User override landing',
			formId: form.id,
			embedAttrs: {
				embedId: '73000000-0000-4000-8000-000000000001',
				overrideActions: true,
				actions: [ registerAction( { notifyUser: false } ) ],
			},
		} );

		await submitAnonymousRejected(
			browser,
			landing.link,
			{
				email: 'override-existing@example.org',
				username: 'override-fresh',
				password: 'Override rejection password 2026',
			},
			'email'
		);

		expect( await findUser( requestUtils, 'override-fresh' ) ).toBeUndefined();
		const sourceAfter = await readFormEdit( requestUtils, form.id );
		expect( sourceAfter.content.raw ).toBe( sourceBefore.content.raw );
	} );

	test( 'keeps higher roles disabled for a lower-capability editor and rejects forged role metadata while preserving an unchanged saved action', async ( {
		browser,
		requestUtils,
	} ) => {
		const authorPassword = 'Lower capability password 2026';
		await createUser( requestUtils, {
			username: 'forms-author',
			email: 'forms-author@example.org',
			password: authorPassword,
			roles: [ 'author' ],
		} );
		const lower = await RequestUtils.setup( {
			user: { username: 'forms-author', password: authorPassword },
			baseURL: requestUtils.baseURL,
		} );
		try {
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

			await withAnonymousPage(
				browser,
				async ( lowerPage ) => {
					await lowerPage.goto( '/wp-login.php' );
					await lowerPage.locator( '#user_login' ).fill( 'forms-author' );
					await lowerPage.locator( '#user_pass' ).fill( authorPassword );
					await Promise.all( [
						lowerPage.waitForURL( /wp-admin|profile\.php/ ),
						lowerPage.locator( '#wp-submit' ).click(),
					] );
					await lowerPage.goto( `/wp-admin/post.php?post=${ form.id }&action=edit` );
					await lowerPage.waitForFunction(
						() => window.pwformsEditorConfig?.actionTypes?.register_user
					);
					const roleOptions = await lowerPage.evaluate( () => {
						const definition = window.pwformsEditorConfig.actionTypes.register_user;
						return definition.controls.find( ( control ) => control.key === 'role' )
							.options;
					} );
					expect(
						roleOptions.find( ( option ) => option.value === 'subscriber' ).disabled ||
							false
					).toBe( false );
					expect(
						roleOptions.find( ( option ) => option.value === 'administrator' ).disabled
					).toBe( true );
					expect(
						roleOptions.find( ( option ) => option.value === 'editor' ).disabled
					).toBe( true );
				},
				{ contextOptions: { baseURL: requestUtils.baseURL } }
			);

			await lower.rest( {
				method: 'POST',
				path: `/wp/v2/pwforms_form/${ form.id }`,
				data: {
					title: 'Unrelated title edit by author',
					meta: { _pwforms_actions: [ elevated ] },
				},
			} );
			expect(
				( await readFormEdit( requestUtils, form.id ) ).meta._pwforms_actions[ 0 ].settings
					.role
			).toBe( 'administrator' );

			await expect(
				lower.rest( {
					method: 'POST',
					path: `/wp/v2/pwforms_form/${ form.id }`,
					data: {
						meta: { _pwforms_actions: [ registerAction( { role: 'editor' } ) ] },
					},
				} )
			).rejects.toMatchObject( {
				code: 'pwforms_action_settings_forbidden',
				data: { status: 403 },
			} );
			expect(
				( await readFormEdit( requestUtils, form.id ) ).meta._pwforms_actions[ 0 ].settings
					.role
			).toBe( 'administrator' );
		} finally {
			await lower.request.dispose();
		}
	} );
} );
