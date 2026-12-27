/**
 * Stage 0 pagination/frontend acceptance regressions.
 *
 * Covers forward-page state, conditionally revealed server HTML, earlier-page
 * error recovery, implicit Enter routing, explicit terminal consent, and
 * repeated-embed isolation in a real browser.
 *
 * @package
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

const routeMatches = ( request, suffix ) => {
	const decoded = decodeURIComponent( request.url() );
	return (
		decoded.includes( '/pwforms/v1/responses/' ) &&
		decoded.includes( suffix )
	);
};

const FORWARD_STATE_CONTENT =
	'<!-- wp:pwforms/page {"pageIndex":0,"pageTitle":"Decision"} -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"gate","label":"Gate"} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->' +
	'<!-- wp:pwforms/page {"pageIndex":1,"pageTitle":"Conditional details","visibilityCondition":"=%gate% == \\"show\\""} -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"details","label":"Details"} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Back","action":"previous"} /--><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->' +
	'<!-- wp:pwforms/page {"pageIndex":2,"pageTitle":"Finish"} -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"finish","label":"Finish"} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Back","action":"previous"} /--><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->';

const CONDITIONAL_TERMINAL_CONTENT =
	'<!-- wp:pwforms/page {"pageIndex":0,"pageTitle":"Decision"} -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"gate","label":"Gate"} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Continue","action":"next"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->' +
	'<!-- wp:pwforms/page {"pageIndex":1,"pageTitle":"Optional details","visibilityCondition":"=%gate% == \\"show\\""} -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"details","label":"Details"} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Back","action":"previous"} /--><!-- wp:pwforms/button {"text":"Send application","action":"submit","className":"is-style-outline terminal-submit-style"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->';

const EARLIER_ERROR_CONTENT =
	'<!-- wp:pwforms/page {"pageIndex":0,"pageTitle":"Account"} -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email"} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->' +
	'<!-- wp:pwforms/page {"pageIndex":1,"pageTitle":"Finish"} -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"message","label":"Message"} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Back","action":"previous"} /--><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->';

test.describe( 'Stage 0 pagination baseline', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await cleanForms( requestUtils );
		await requestUtils
			.rest( {
				method: 'POST',
				path: '/pwforms-test/v1/reset-rate-limit',
			} )
			.catch( () => {} );
	} );

	test( 'preserves a visited forward page, then refreshes it only after route invalidation', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Forward state form',
			content: FORWARD_STATE_CONTENT,
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Forward state landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landing.link );
		const first = page.locator( '.pwforms-page[data-page-index="0"]' );
		const conditional = page.locator(
			'.pwforms-page[data-page-index="1"]'
		);
		const finish = page.locator( '.pwforms-page[data-page-index="2"]' );
		const gate = first.locator( 'input[name="gate"]' );

		await gate.fill( 'show' );
		await first.getByRole( 'button', { name: 'Next' } ).click();
		await expect( conditional ).toBeVisible();
		await expect(
			conditional.locator( 'input[name="details"]' )
		).toBeEnabled();
		await conditional.locator( 'input[name="details"]' ).fill( 'Keep me' );
		await conditional.getByRole( 'button', { name: 'Next' } ).click();
		await expect( finish ).toBeVisible();
		await finish.getByRole( 'button', { name: 'Back' } ).click();
		await conditional.getByRole( 'button', { name: 'Back' } ).click();

		await first.getByRole( 'button', { name: 'Next' } ).click();
		await expect(
			conditional.locator( 'input[name="details"]' )
		).toHaveValue( 'Keep me' );

		await conditional.getByRole( 'button', { name: 'Back' } ).click();
		await gate.fill( 'hide' );
		await expect( conditional ).toBeHidden();
		await first.getByRole( 'button', { name: 'Next' } ).click();
		await expect( finish ).toBeVisible();
		await finish.getByRole( 'button', { name: 'Back' } ).click();
		await expect( first ).toBeVisible();

		await gate.fill( 'show' );
		await first.getByRole( 'button', { name: 'Next' } ).click();
		await expect( conditional ).toBeVisible();
		await expect(
			conditional.locator( 'input[name="details"]' )
		).toHaveValue( '' );
		await expect(
			conditional.locator( 'input[name="details"]' )
		).toBeEnabled();
	} );

	test( 'Enter discovers a terminal route without completing and exposes one isolated authored Submit proxy', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Conditional terminal form',
			content: CONDITIONAL_TERMINAL_CONTENT,
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Conditional terminal landing',
			content:
				`<!-- wp:pwforms/form {"formId":${ form.id }} /-->` +
				'<p>Between forms</p>' +
				`<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );
		let completions = 0;
		page.on( 'request', ( request ) => {
			if ( routeMatches( request, '/complete' ) ) {
				completions += 1;
			}
		} );

		await page.goto( landing.link );
		const forms = page.locator( 'form[data-pwforms-form]' );
		await expect( forms ).toHaveCount( 2 );
		const first = forms.nth( 0 );
		const second = forms.nth( 1 );
		const gate = first.locator( 'input[name="gate"]' );
		await gate.fill( 'hide' );
		await gate.press( 'Enter' );

		await expect(
			first.locator( '[data-pwforms-action="next"]' )
		).toBeDisabled();
		const submitWrapper = first.locator(
			'[data-pwforms-terminal-submit-proxy="true"]'
		);
		const submit = submitWrapper.locator(
			'[data-pwforms-action="submit"]'
		);
		await expect( submitWrapper ).toHaveCount( 1 );
		await expect( submitWrapper ).toHaveClass( /terminal-submit-style/ );
		await expect( submitWrapper ).toHaveClass( /is-style-outline/ );
		await expect( submit ).toHaveClass( /pwforms-submit__button/ );
		await expect( submit ).toHaveText( 'Send application' );
		await expect( submit ).toHaveAttribute(
			'data-pwforms-action',
			'submit'
		);
		expect( completions ).toBe( 0 );
		await expect(
			second.locator( '[data-pwforms-terminal-submit-proxy="true"]' )
		).toHaveCount( 0 );
		await expect(
			second.locator( '[data-pwforms-action="next"]' )
		).toBeEnabled();

		await submit.click();
		await expect.poll( () => completions ).toBe( 1 );
		await expect( first.locator( '[data-pwforms-message]' ) ).toContainText(
			'Thanks. Your submission was sent.'
		);
		await expect( second.locator( 'input[name="gate"]' ) ).toBeEnabled();
	} );

	test( 'a completion error reveals and focuses its field on the earlier hidden page', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Earlier error form',
			content: EARLIER_ERROR_CONTENT,
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Earlier error landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );
		await page.route( '**/*', async ( route ) => {
			if ( routeMatches( route.request(), '/complete' ) ) {
				await route.fulfill( {
					status: 400,
					contentType: 'application/json',
					body: JSON.stringify( {
						code: 'pwforms_test_earlier_error',
						message: 'Please correct the highlighted fields.',
						data: {
							status: 400,
							field_errors: {
								email: [ 'This email is already in use.' ],
							},
						},
					} ),
				} );
				return;
			}
			await route.continue();
		} );

		await page.goto( landing.link );
		const first = page.locator( '.pwforms-page[data-page-index="0"]' );
		const second = page.locator( '.pwforms-page[data-page-index="1"]' );
		const email = first.locator( 'input[name="email"]' );
		await email.fill( 'used@example.org' );
		await first.getByRole( 'button', { name: 'Next' } ).click();
		await expect( second ).toBeVisible();
		await second.locator( 'input[name="message"]' ).fill( 'Finish' );
		await second.getByRole( 'button', { name: 'Send' } ).click();

		await expect( first ).toBeVisible();
		await expect( second ).toBeHidden();
		await expect( email ).toHaveAttribute( 'aria-invalid', 'true' );
		await expect( email ).toBeFocused();
		await expect(
			first.locator( '[data-pwforms-error-for="email"]' )
		).toContainText( 'This email is already in use.' );
	} );
} );
