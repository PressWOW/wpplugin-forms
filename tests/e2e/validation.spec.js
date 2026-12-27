/**
 * PressWOW Forms validation E2E (W-B, points 10, 16, 17).
 *
 * Proves, on a real frontend form, that EACH field type's built-in rule blocks
 * an invalid value with an accessible per-field error and the summary above the
 * form buttons (scrolled into view + focused), then accepts the value once
 * corrected. The server stays authoritative (the page POSTs to the REST API).
 *
 * Captures two screenshots into tests/e2e/artifacts/w-b/:
 *  - validation-errors-buttons.png   — the summary above the form buttons.
 *  - validation-long-form-scrolled.png — a long form scrolled up to the summary.
 *
 * @package
 */

const path = require( 'path' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const {
	readRenderedGenerationAuthority,
} = require( './helpers/generation-authority' );
const { rule, uuid } = require( './helpers/validation-fixtures' );

const ARTIFACT_DIR = path.join( __dirname, 'artifacts', 'w-b' );
const fieldBlock = ( attributes ) =>
	`<!-- wp:pwforms/textfield ${ JSON.stringify( attributes ) } /-->`;
const requiredRule = () => rule( uuid( 1 ), 'required' );

const cleanForms = async ( requestUtils ) => {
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
};

// Seed a published form + recipient meta + redirect target, embed it on a page,
// and return the landing + thanks links.
const seedForm = async ( requestUtils, { title, content } ) => {
	const thanksPage = await requestUtils.createPage( {
		status: 'publish',
		title: `${ title } Thanks`,
		content: '<p>Thanks for using PressWOW Forms.</p>',
	} );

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
				_pwforms_recipient_email: 'editor@example.org',
				_pwforms_redirect_url: thanksPage.link,
			},
		},
	} );

	const landingPage = await requestUtils.createPage( {
		status: 'publish',
		title: `${ title } Page`,
		content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
	} );

	return { form, landingPage, thanksPage };
};

test.describe( 'PressWOW Forms validation (W-B)', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.deleteAllPages();
		await cleanForms( requestUtils );
		// Completed-submission client metadata persists across wp-env specs. Clear
		// it so each validation case reaches its real response boundary.
		await requestUtils
			.rest( {
				method: 'POST',
				path: '/pwforms-test/v1/reset-rate-limit',
			} )
			.catch( () => {} );
	} );

	// Single field, one rule: invalid blocks with an accessible error and the
	// button-adjacent summary (focused), then the corrected value submits.
	const ruleCases = [
		{
			name: 'email',
			content: fieldBlock( {
				fieldKey: 'email',
				label: 'Email',
				inputType: 'email',
				validationRules: [ requiredRule() ],
			} ),
			selector: 'input[name="email"]',
			// a@b has an @ but fails the shared dotted-domain email rule.
			invalid: 'a@b',
			valid: 'ada@example.org',
			type: 'text',
			inputmode: 'email',
		},
		{
			name: 'phone',
			content: fieldBlock( {
				fieldKey: 'phone',
				label: 'Phone',
				inputType: 'tel',
				validationRules: [ requiredRule() ],
			} ),
			selector: 'input[name="phone"]',
			invalid: '12 3',
			valid: '+41 79 123 45 67',
			type: 'tel',
			error: 'Enter a valid phone number.',
		},
		{
			name: 'url',
			content: fieldBlock( {
				fieldKey: 'site',
				label: 'Website',
				inputType: 'url',
				validationRules: [ requiredRule() ],
			} ),
			selector: 'input[name="site"]',
			invalid: 'notaurl',
			valid: 'example.com/path?q=1',
			type: 'text',
			inputmode: 'url',
		},
		{
			name: 'number',
			content: fieldBlock( {
				fieldKey: 'qty',
				label: 'Quantity',
				inputType: 'number',
				validationRules: [ requiredRule() ],
			} ),
			selector: 'input[name="qty"]',
			invalid: '12a',
			valid: '12345',
		},
		{
			name: 'minLength',
			content: fieldBlock( {
				fieldKey: 'code',
				label: 'Code',
				validationRules: [
					requiredRule(),
					rule( uuid( 2 ), 'minimum_length', { length: 4 } ),
				],
			} ),
			selector: 'input[name="code"]',
			invalid: 'ab',
			valid: 'abcd',
		},
		{
			name: 'maxLength',
			content: fieldBlock( {
				fieldKey: 'code',
				label: 'Code',
				validationRules: [
					requiredRule(),
					rule( uuid( 2 ), 'maximum_length', { length: 3 } ),
				],
			} ),
			selector: 'input[name="code"]',
			invalid: 'abcd',
			valid: 'abc',
		},
	];

	for ( const currentRule of ruleCases ) {
		test( `${ currentRule.name }: invalid blocks then valid submits + redirects`, async ( {
			page,
			requestUtils,
		} ) => {
			const { landingPage, thanksPage } = await seedForm( requestUtils, {
				title: `E2E Validation ${ currentRule.name }`,
				content:
					currentRule.content +
					'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
			} );

			await page.goto( landingPage.link );

			const control = page.locator( currentRule.selector );
			await expect( control ).toBeVisible();
			if ( currentRule.type ) {
				await expect( control ).toHaveAttribute(
					'type',
					currentRule.type
				);
			}
			if ( currentRule.inputmode ) {
				await expect( control ).toHaveAttribute(
					'inputmode',
					currentRule.inputmode
				);
			}

			// No regex pattern attribute is ever emitted (point 10).
			await expect( control ).not.toHaveAttribute( 'pattern', /.*/ );

			// Enter an invalid value.
			await control.fill( currentRule.invalid );
			await page.getByRole( 'button', { name: 'Send' } ).click();

			// The per-field error is shown and the control flagged.
			const errorNode = page.locator(
				`#${ await control.getAttribute( 'aria-describedby' ) }`
			);
			await expect( errorNode ).toBeVisible();
			await expect( errorNode ).not.toHaveText( '' );
			if ( currentRule.error ) {
				await expect( errorNode ).toHaveText( currentRule.error );
			}
			await expect( control ).toHaveAttribute( 'aria-invalid', 'true' );

			// The summary above Form Buttons is visible, populated, and focused.
			const summary = page.locator( '[data-pwforms-validation-message]' );
			await expect( summary ).toBeVisible();
			await expect( summary ).toContainText(
				'Please correct the highlighted fields.'
			);
			await expect( summary ).toBeFocused();

			// Correct the value -> success + redirect.
			await control.fill( currentRule.valid );
			await page.getByRole( 'button', { name: 'Send' } ).click();
			await page.waitForURL( thanksPage.link );
			await expect( page.locator( 'body' ) ).toContainText(
				'Thanks for using PressWOW Forms.'
			);
		} );
	}

	test( 'the number field renders type=text + inputmode=numeric (point 17)', async ( {
		page,
		requestUtils,
	} ) => {
		const { landingPage } = await seedForm( requestUtils, {
			title: 'E2E Number Field',
			content:
				'<!-- wp:pwforms/textfield {"fieldKey":"qty","label":"Quantity","inputType":"number"} /--><!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
		} );

		await page.goto( landingPage.link );
		const control = page.locator( 'input[name="qty"]' );
		await expect( control ).toHaveAttribute( 'type', 'text' );
		await expect( control ).toHaveAttribute( 'inputmode', 'numeric' );
	} );

	test( 'error summary renders above Form Buttons and scrolls into view (screenshots)', async ( {
		page,
		requestUtils,
	} ) => {
		// A deliberately long form with the summary next to the off-screen button.
		const fields = [];
		for ( let i = 0; i < 12; i++ ) {
			fields.push(
				`<!-- wp:pwforms/textfield {"fieldKey":"field-${ i }","label":"Field ${ i }"} /-->`
			);
		}
		const required = fieldBlock( {
			fieldKey: 'email',
			label: 'Email',
			inputType: 'email',
			validationRules: [ requiredRule() ],
		} );

		const { landingPage } = await seedForm( requestUtils, {
			title: 'E2E Long Validation Form',
			content:
				required +
				fields.join( '' ) +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
		} );

		await page.goto( landingPage.link );
		await page.setViewportSize( { width: 900, height: 600 } );

		// Assert that the summary is directly before the Core Buttons wrapper.
		const summaryPrecedesButtons = await page.evaluate( () => {
			const form = document.querySelector( 'form[data-pwforms-form]' );
			const summary = form.querySelector(
				'[data-pwforms-validation-message]'
			);
			return summary.nextElementSibling?.matches( '.wp-block-buttons' );
		} );
		expect( summaryPrecedesButtons ).toBe( true );

		// Enter a bad email, then submit from the bottom.
		await page.locator( 'input[name="email"]' ).fill( 'a@b' );
		await page.locator( 'button[type="submit"]' ).scrollIntoViewIfNeeded();

		// Submit: the controller focuses the button-adjacent summary.
		await page.getByRole( 'button', { name: 'Send' } ).click();

		const summary = page.locator( '[data-pwforms-validation-message]' );
		await expect( summary ).toBeFocused();
		await expect( summary ).toBeVisible();
		await expect( summary ).toBeInViewport();

		// Screenshot 1: the validation summary above the buttons.
		await page.screenshot( {
			path: path.join( ARTIFACT_DIR, 'validation-errors-buttons.png' ),
		} );

		// Screenshot 2: the full long form with the summary in context.
		await page.screenshot( {
			path: path.join(
				ARTIFACT_DIR,
				'validation-long-form-scrolled.png'
			),
			fullPage: true,
		} );
	} );

	test( 'server rejects an invalid value even when the client is bypassed (POST directly)', async ( {
		page,
		requestUtils,
	} ) => {
		const { landingPage, form } = await seedForm( requestUtils, {
			title: 'E2E Server Authoritative',
			content:
				fieldBlock( {
					fieldKey: 'email',
					label: 'Email',
					inputType: 'email',
					validationRules: [ requiredRule() ],
				} ) +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
		} );

		await page.goto( landingPage.link );
		const authority = await readRenderedGenerationAuthority( page );

		// POST straight to the REST endpoint with an invalid email, bypassing all
		// client validation. The server must still return a 400 field_errors.
		const result = await page.evaluate( async ( payload ) => {
			const response = await fetch( '/wp-json/pwforms/v1/submissions', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( payload ),
			} );
			return { status: response.status, body: await response.json() };
		}, {
			form_id: form.id,
			values: { email: 'a@b' },
			source_url: page.url(),
			...authority,
		} );

		expect( result.status ).toBe( 400 );
		expect( result.body.data.field_errors ).toHaveProperty( 'email' );
	} );
} );
