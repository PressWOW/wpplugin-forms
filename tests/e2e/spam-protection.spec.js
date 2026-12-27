/**
 * PressWOW Forms spam-protection (W4) E2E tests.
 *
 * Verifies the rate limit returns the ordinary success transition after the
 * per-client cap, and that the request carries the X-WP-Nonce header.
 *
 * @package PressWOW\Forms\Tests
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

test.describe( 'PressWOW Forms spam protection', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.deleteAllPages();

		const forms = await requestUtils.rest( {
			path: '/wp/v2/pwforms_form',
			params: {
				context: 'edit',
				per_page: 100,
				status: 'publish,future,draft,pending,private,trash',
			},
		} );

		await Promise.all(
			forms.map( ( form ) =>
				requestUtils.rest( {
					method: 'DELETE',
					path: `/wp/v2/pwforms_form/${ form.id }`,
					params: { force: true },
				} )
			)
		);

		const submissions = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: {
				context: 'edit',
				per_page: 100,
				status: 'publish,future,draft,pending,private,trash',
			},
		} );

		await Promise.all(
			submissions.map( ( submission ) =>
				requestUtils.rest( {
					method: 'DELETE',
					path: `/wp/v2/pwforms_submission/${ submission.id }`,
					params: { force: true },
				} )
			)
		);
	} );

	test( 'the eleventh sequential submission uses ordinary success and is not stored', async ( {
		page,
		context,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'E2E Rate Limit Form',
			content:
				'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email"} /--><!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
		} );

		// No redirect URL: every terminal receipt uses the same inline transition.
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: {
				meta: {
					_pwforms_recipient_email: 'editor@example.org',
				},
			},
		} );

		const landingPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'E2E Rate Limit Page',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		// Remove short-lived client metadata left by other persistent wp-env specs.
		await requestUtils.rest( {
			method: 'POST',
			path: '/pwforms-test/v1/reset-rate-limit',
		} );

		// The default test fixture is authenticated as admin, and logged-in users
		// are exempt from the rate limit. Clear cookies so the visitor is a true
		// anonymous front-end visitor and the per-IP limit applies.
		await context.clearCookies();

		// Submit 11 times as an anonymous visitor. Genuine successes (the first 10)
		// complete inline. The 11th receives the same confirmation, but only ten
		// published submissions are stored.
		const total = 11;
		let nonceObserved = false;

		for ( let i = 0; i < total; i++ ) {
			await page.goto( landingPage.link );
			const isLast = i === total - 1;

			await page.locator( 'input[name="name"]' ).fill( `Visitor ${ i }` );
			await page
				.locator( 'input[name="email"]' )
				.fill( `visitor${ i }@example.org` );

			if ( ! nonceObserved ) {
				const submissionRequest = page.waitForRequest(
					( request ) =>
						request.url().includes( '/pwforms/v1/submissions' ) &&
						request.method() === 'POST'
				);
				await page.getByRole( 'button', { name: 'Send' } ).click();
				const request = await submissionRequest;
				const nonce = request.headers()[ 'x-wp-nonce' ];
				expect( nonce, 'X-WP-Nonce header should be sent' ).toBeTruthy();
				nonceObserved = true;
			} else {
				await page.getByRole( 'button', { name: 'Send' } ).click();
			}

			if ( isLast ) {
				const messageNode = page.locator( '[data-pwforms-message]' );
				await expect( messageNode ).toHaveClass( /is-success/ );
				await expect( messageNode ).not.toHaveClass( /is-error/ );
				const formElement = page.locator( '[data-pwforms-form]' );
				await expect( formElement ).toHaveAttribute(
					'aria-busy',
					'false'
				);
				await expect( formElement.locator( 'input[name="name"]' ) ).toHaveValue( '' );
			} else {
				// A genuine inline success resets and releases the form.
				await expect(
					page.locator( 'input[name="name"]' )
				).toHaveValue( '' );
			}
		}

		const stored = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: {
				context: 'edit',
				per_page: 100,
				status: 'publish',
			},
		} );

		// The 11th confirmation has no corresponding stored post.
		expect( stored.length ).toBe( 10 );
	} );
} );
