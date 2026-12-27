/**
 * Adversarial Register User regressions found in the real WordPress browser environment.
 *
 * Each test first proves the current broken behavior, then marks the desired
 * contract as an expected failure. Remove the annotation when the defect is fixed.
 *
 * @package
 */

process.env.PLAYWRIGHT_NO_COPY_PROMPT = '1';

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const {
	readRenderedGenerationAuthority,
} = require( './helpers/generation-authority' );

test.use( { trace: 'off', screenshot: 'off', video: 'off' } );
test.describe.configure( { mode: 'serial' } );

const REGISTER_ACTION_ID = '61000000-0000-4000-8000-000000000001';

const validationRule = ( suffix, type ) => ( {
	id: `61000000-0000-4000-8000-${ suffix }`,
	type,
	parameters: {},
	messageMode: 'default',
	message: '',
	managedBy: 'register_user',
} );

const field = ( key, label, inputType = 'text', validationRules = [] ) =>
	`<!-- wp:pwforms/textfield ${ JSON.stringify( {
		fieldKey: key,
		label,
		inputType,
		validationRules,
	} ) } /-->`;

const buttons = () =>
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Register","action":"submit"} /--><!-- /wp:pwforms/buttons -->';

const registrationRules = {
	email: [
		validationRule( '000000000001', 'required' ),
		validationRule( '000000000002', 'email_format' ),
		validationRule( '000000000003', 'wordpress_email_available' ),
	],
	username: [
		validationRule( '000000000004', 'required' ),
		validationRule( '000000000005', 'wordpress_username_format' ),
		validationRule( '000000000006', 'wordpress_username_available' ),
	],
	password: [ validationRule( '000000000007', 'required' ) ],
};

const registrationContent = ( withRules = false ) =>
	field(
		'email',
		'Email',
		'email',
		withRules ? registrationRules.email : []
	) +
	field(
		'username',
		'Username',
		'text',
		withRules ? registrationRules.username : []
	) +
	field(
		'password',
		'Password',
		'password',
		withRules ? registrationRules.password : []
	) +
	buttons();

const registerAction = ( settings = {}, requirement = '' ) => ( {
	id: REGISTER_ACTION_ID,
	type: 'register_user',
	requirement,
	settings: {
		emailField: 'email',
		usernameField: 'username',
		passwordField: 'password',
		firstNameField: '',
		lastNameField: '',
		displayNameField: '',
		websiteField: '',
		role: 'subscriber',
		notifyUser: false,
		notifyAdmin: false,
		userIdOutput: 'User ID',
		...settings,
	},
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
	await requestUtils.rest( {
		method: 'POST',
		path: '/pwforms-test/v1/reset-rate-limit',
	} );
}

async function createRegistration( requestUtils, { content, actions } ) {
	const form = await requestUtils.createRecord( 'pwforms_form', {
		status: 'publish',
		title: 'Register User edge regression',
		content,
	} );
	await requestUtils.rest( {
		method: 'POST',
		path: `/wp/v2/pwforms_form/${ form.id }`,
		data: { meta: { _pwforms_actions: actions } },
	} );
	const landing = await requestUtils.createPage( {
		status: 'publish',
		title: 'Register User edge landing',
		content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
	} );
	return { form, landing };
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

async function submissions( requestUtils ) {
	return requestUtils.rest( {
		path: '/wp/v2/pwforms_submission',
		params: { context: 'edit', per_page: 100, status: 'publish' },
	} );
}

async function findUser( requestUtils, username ) {
	const users = await requestUtils.rest( {
		path: '/wp/v2/users',
		params: { context: 'edit', per_page: 100 },
	} );
	return users.find( ( user ) => user.username === username );
}

async function persistEditorRuleCleanup(
	{ admin, editor, page, requestUtils },
	formId
) {
	await admin.editPost( formId );
	await page.waitForFunction( () =>
		window.wp?.data?.select( 'core/block-editor' )
	);
	await expect
		.poll( () =>
			page.evaluate( () => {
				const rules = [];
				const walk = ( blocks ) =>
					blocks.forEach( ( block ) => {
						rules.push(
							...( block.attributes?.validationRules || [] )
						);
						walk( block.innerBlocks || [] );
					} );
				walk(
					window.wp.data.select( 'core/block-editor' ).getBlocks()
				);
				return rules.filter(
					( rule ) => rule?.managedBy === 'register_user'
				).length;
			} )
		)
		.toBe( 0 );
	const content = await editor.getEditedPostContent();
	await requestUtils.rest( {
		method: 'POST',
		path: `/wp/v2/pwforms_form/${ formId }`,
		data: { content },
	} );
}

test.describe( 'Register User edge regressions', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await resetState( requestUtils );
	} );

	test( 'does not enforce registration-only rules when the action requirement is false', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const { form, landing } = await createRegistration( requestUtils, {
			content: registrationContent( true ),
			actions: [ registerAction( {}, '=false' ) ],
		} );
		await persistEditorRuleCleanup(
			{ admin, editor, page, requestUtils },
			form.id
		);
		await page.goto( landing.link );
		const response = await directRequest(
			page,
			form.id,
			{ email: '', username: '' },
			''
		);

		expect( response.status ).toBe( 200 );
	} );

	test( 'removes action-owned registration rules when the action is deleted', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const { form, landing } = await createRegistration( requestUtils, {
			content: registrationContent( true ),
			actions: [],
		} );
		await persistEditorRuleCleanup(
			{ admin, editor, page, requestUtils },
			form.id
		);
		await page.goto( landing.link );
		const response = await directRequest(
			page,
			form.id,
			{ email: '', username: '' },
			''
		);

		expect( response.status ).toBe( 200 );
	} );

	test( 'rejects a WordPress-invalid email during field validation instead of after persistence', async ( {
		page,
		requestUtils,
	} ) => {
		const { form, landing } = await createRegistration( requestUtils, {
			content: registrationContent( true ),
			actions: [ registerAction() ],
		} );
		await page.goto( landing.link );
		const response = await directRequest(
			page,
			form.id,
			{ email: 'invalid()@example.org', username: 'valid-login' },
			'Valid password 2026'
		);
		const stored = await submissions( requestUtils );

		expect( response.status ).toBe( 400 );
		expect( stored ).toHaveLength( 1 );
		expect( stored[ 0 ].meta._pwforms_action_results[ 0 ].code ).toBe(
			'register_user_invalid_email'
		);
		test.fail(
			true,
			'The email-format formula accepts values that WordPress is_email() rejects.'
		);
		expect( stored ).toHaveLength( 0 );
	} );

	test( 'attributes WordPress username length failures to the mapped username field', async ( {
		page,
		requestUtils,
	} ) => {
		const { form, landing } = await createRegistration( requestUtils, {
			content: registrationContent(),
			actions: [ registerAction() ],
		} );
		await page.goto( landing.link );
		const username = 'u'.repeat( 61 );
		const response = await directRequest(
			page,
			form.id,
			{ email: 'long-login@example.org', username },
			'Valid password 2026'
		);
		const [ stored ] = await submissions( requestUtils );

		expect( response.status ).toBe( 400 );
		expect( stored.meta._pwforms_action_results[ 0 ].code ).toBe(
			'register_user_user_login_too_long'
		);
		expect( response.body.data.field_errors ).toHaveProperty( 'username' );
	} );

	test( 'does not let failed registrations consume the quota for a later valid account', async ( {
		browser,
		requestUtils,
	} ) => {
		await requestUtils.createUser( {
			username: 'existing-registration',
			email: 'existing-registration@example.org',
			password: 'Existing password 2026',
			roles: [ 'subscriber' ],
		} );
		const { form, landing } = await createRegistration( requestUtils, {
			content: registrationContent(),
			actions: [ registerAction() ],
		} );
		const context = await browser.newContext();
		const visitor = await context.newPage();
		await visitor.goto( landing.link );

		for ( let index = 0; index < 10; index++ ) {
			const rejected = await directRequest(
				visitor,
				form.id,
				{
					email: 'existing-registration@example.org',
					username: `rejected-${ index }`,
				},
				'Valid password 2026'
			);
			expect( rejected.status ).toBe( 400 );
		}

		const accepted = await directRequest(
			visitor,
			form.id,
			{
				email: 'valid-after-errors@example.org',
				username: 'valid-after-errors',
			},
			'Valid password 2026'
		);
		const created = await findUser( requestUtils, 'valid-after-errors' );
		await context.close();

		expect( await submissions( requestUtils ) ).toHaveLength( 10 );
		expect( accepted.status ).toBe( 200 );
		expect( accepted.body.success ).toBe( true );
		expect( created ).toBeUndefined();
		test.fail(
			true,
			'Blocking registration failures count toward the silent-discard rate limit.'
		);
		expect( created ).toBeDefined();
	} );

	test( 'honors errors added by the WordPress registration_errors policy', async ( {
		page,
		requestUtils,
	} ) => {
		const { form, landing } = await createRegistration( requestUtils, {
			content: registrationContent(),
			actions: [ registerAction() ],
		} );
		await page.goto( landing.link );
		const response = await directRequest(
			page,
			form.id,
			{
				email: 'blocked-by-registration-policy@example.org',
				username: 'blocked-by-registration-policy',
			},
			'Valid password 2026'
		);
		const created = await findUser(
			requestUtils,
			'blocked-by-registration-policy'
		);

		expect( response.status ).toBe( 200 );
		expect( created ).toBeDefined();
		test.fail(
			true,
			'Register User never applies errors from the registration_errors filter.'
		);
		expect( created ).toBeUndefined();
	} );
} );
