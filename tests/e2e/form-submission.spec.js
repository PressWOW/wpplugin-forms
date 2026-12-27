/**
 * PressWOW Forms frontend E2E tests.
 *
 * @package PressWOW\Forms\Tests
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

test.describe( 'PressWOW Forms frontend submission', () => {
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

	test( 'submits a form from a clean WordPress frontend page', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'E2E Contact Form',
			content:
				'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /--><!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- wp:pwforms/button {"text":"Clear","action":"reset"} /--><!-- /wp:pwforms/buttons -->',
		} );

		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: {
				meta: {
					_pwforms_recipient_email: 'editor@example.org',
					_pwforms_email_subject: 'E2E Form Submission',
				},
			},
		} );

		const landingPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'E2E Form Page',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landingPage.link );
		await page.locator( 'input[name="name"]' ).fill( 'Ada Lovelace' );
		await page
			.locator( 'textarea[name="message"]' )
			.fill( 'Hello from Playwright.' );
		const resetRequests = [];
		page.on( 'request', ( request ) => {
			if ( request.url().includes( '/pwforms/v1/' ) ) {
				resetRequests.push( request.url() );
			}
		} );

		const dismissed = new Promise( ( resolve ) => {
			page.once( 'dialog', async ( dialog ) => {
				expect( dialog.message() ).toBe(
					'Are you sure you want to empty all fields?'
				);
				await dialog.dismiss();
				resolve();
			} );
		} );
		await page.getByRole( 'button', { name: 'Clear' } ).click();
		await dismissed;
		await expect( page.locator( 'input[name="name"]' ) ).toHaveValue(
			'Ada Lovelace'
		);
		await expect( page.locator( 'textarea[name="message"]' ) ).toHaveValue(
			'Hello from Playwright.'
		);
		await expect(
			page.locator( 'textarea[name="message"]' )
		).toBeFocused();

		const accepted = new Promise( ( resolve ) => {
			page.once( 'dialog', async ( dialog ) => {
				await dialog.accept();
				resolve();
			} );
		} );
		await page.getByRole( 'button', { name: 'Clear' } ).click();
		await accepted;
		await expect( page.locator( 'input[name="name"]' ) ).toHaveValue( '' );
		await expect( page.locator( 'textarea[name="message"]' ) ).toHaveValue(
			''
		);
		expect( resetRequests ).toHaveLength( 0 );

		await page.locator( 'input[name="name"]' ).fill( 'Ada Lovelace' );
		await page
			.locator( 'textarea[name="message"]' )
			.fill( 'Hello from Playwright.' );

		const renderedForm = page.locator( '[data-pwforms-form]' );
		const locationBeforeSubmit = page.url();
		const [ submitResponse ] = await Promise.all( [
			page.waitForResponse(
				( response ) =>
					response.url().includes( '/pwforms/v1/submissions' ) &&
					response.request().method() === 'POST' &&
					response.status() === 200
			),
			page.getByRole( 'button', { name: 'Send' } ).click(),
		] );
		expect( submitResponse.status() ).toBe( 200 );
		expect( page.url() ).toBe( locationBeforeSubmit );
		const status = renderedForm.locator( '[data-pwforms-message]' );
		await expect( status ).toHaveClass( /is-success/ );
		await expect( status ).toBeFocused();
		await expect( renderedForm ).not.toHaveAttribute( 'aria-busy', 'true' );
		await expect( page.locator( 'input[name="name"]' ) ).toHaveValue( '' );
		await expect( page.locator( 'textarea[name="message"]' ) ).toHaveValue(
			''
		);

		const submissions = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: {
				context: 'edit',
				per_page: 10,
				status: 'publish',
			},
		} );

		expect( submissions ).toHaveLength( 1 );
		expect( submissions[ 0 ].meta._pwforms_form_id ).toBe( form.id );
		expect( submissions[ 0 ].meta._pwforms_email_sent ).toBe( true );
		expect( submissions[ 0 ].meta._pwforms_payload.name ).toBe(
			'Ada Lovelace'
		);
	} );

	test( 'redirects after submission and serializes checkbox values', async ( {
		page,
		requestUtils,
	} ) => {
		const thanksPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'Forms Redirect Target',
			content: '<p>Thanks for using PressWOW Forms.</p>',
		} );

		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'E2E Checkbox Redirect Form',
			content:
				'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- wp:pwforms/single-checkbox {"fieldKey":"consent","label":"I agree","value":"yes"} /--><!-- wp:pwforms/multiple-checkboxes {"fieldKey":"topics","label":"Topics","options":[{"value":"alpha","label":"Alpha"},{"value":"beta","label":"Beta"}]} /--><!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","options":[{"value":"basic","label":"Basic"},{"value":"pro","label":"Pro"}]} /--><!-- wp:pwforms/dropdown {"fieldKey":"country","label":"Country","placeholder":"Choose","options":[{"value":"ch","label":"Switzerland"},{"value":"de","label":"Germany"}]} /--><!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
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
			title: 'E2E Redirect Form Page',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landingPage.link );
		await page.locator( 'input[name="name"]' ).fill( 'Grace Hopper' );
		await page.getByLabel( 'I agree' ).check();
		await page.getByLabel( 'Alpha' ).check();
		await page.getByLabel( 'Beta' ).check();
		await page.getByLabel( 'Pro' ).check();
		await page.getByLabel( 'Country' ).selectOption( 'ch' );
		await page.getByRole( 'button', { name: 'Send' } ).click();

		await page.waitForURL( thanksPage.link );
		await expect( page.locator( 'body' ) ).toContainText(
			'Thanks for using PressWOW Forms.'
		);

		const submissions = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: {
				context: 'edit',
				per_page: 10,
				status: 'publish',
			},
		} );

		expect( submissions ).toHaveLength( 1 );
		expect( submissions[ 0 ].meta._pwforms_form_id ).toBe( form.id );
		expect( submissions[ 0 ].meta._pwforms_email_sent ).toBe( true );
		expect( submissions[ 0 ].meta._pwforms_payload ).toMatchObject( {
			name: 'Grace Hopper',
			consent: 'yes',
			topics: [ 'alpha', 'beta' ],
			plan: 'pro',
			country: 'ch',
		} );
	} );

	test( 'completes inline when no redirect URL is set', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'E2E Empty Redirect Form',
			content:
				'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
		} );

		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: {
				meta: {
					_pwforms_recipient_email: 'editor@example.org',
					_pwforms_redirect_url: '',
				},
			},
		} );

		const landingPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'E2E Empty Redirect Page',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landingPage.link );
		const renderedForm = page.locator( '[data-pwforms-form]' );
		const nameInput = page.locator( 'input[name="name"]' );
		await nameInput.fill( 'Ada Lovelace' );
		const locationBeforeSubmit = page.url();

		const [ submitResponse ] = await Promise.all( [
			page.waitForResponse(
				( response ) =>
					response.url().includes( '/pwforms/v1/submissions' ) &&
					response.request().method() === 'POST' &&
					response.status() === 200
			),
			page.getByRole( 'button', { name: 'Send' } ).click(),
		] );
		expect( submitResponse.status() ).toBe( 200 );
		expect( page.url() ).toBe( locationBeforeSubmit );
		const status = renderedForm.locator( '[data-pwforms-message]' );
		await expect( status ).toHaveClass( /is-success/ );
		await expect( status ).toBeFocused();
		await expect( renderedForm ).not.toHaveAttribute( 'aria-busy', 'true' );
		await expect( nameInput ).toHaveValue( '' );

		const submissions = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'publish' },
		} );
		expect( submissions ).toHaveLength( 1 );
	} );

	test( 'shows accessible validation errors then succeeds when corrected', async ( {
		page,
		requestUtils,
	} ) => {
		const thanksPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'Forms Validation Thanks',
			content: '<p>Validated and sent.</p>',
		} );

		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'E2E Validation Form',
			content:
				'<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email","validationRules":[{"id":"00000000-0000-4000-8000-000000000001","type":"required","parameters":{},"messageMode":"default","message":""}]} /--><!-- wp:pwforms/single-checkbox {"fieldKey":"consent","label":"I agree","value":"yes","validationRules":[{"id":"00000000-0000-4000-8000-000000000002","type":"required","parameters":{},"messageMode":"default","message":""}]} /--><!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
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
			title: 'E2E Validation Page',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landingPage.link );

		const emailInput = page.locator( 'input[name="email"]' );

		// Plugin validation owns authority without triggering a native browser
		// bubble, while the control retains its accessible required wiring.
		await expect( emailInput ).not.toHaveAttribute( 'required', /.*/ );
		await expect( emailInput ).toHaveAttribute( 'aria-required', 'true' );
		await expect( emailInput ).toHaveAttribute( 'aria-invalid', 'false' );
		const emailError = page.locator( '[data-pwforms-error-for="email"]' );
		await expect( emailError ).toHaveCount( 1 );
		expect( await emailInput.getAttribute( 'aria-describedby' ) ).toBe(
			await emailError.getAttribute( 'id' )
		);

		// A single-checkbox validation message occupies its own full grid row;
		// it must not squeeze beside or overlap the checkbox label.
		const consentField = page.locator( '.pwforms-field--single-checkbox' );
		const consentInput = consentField.getByRole( 'checkbox', {
			name: 'I agree',
		} );
		const consentError = consentField.locator(
			'[data-pwforms-error-for="consent"]'
		);
		await emailInput.fill( 'ada@example.org' );
		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect( consentError ).toBeVisible();
		const consentGeometry = await consentField.evaluate( ( field ) => {
			const error = field.querySelector( '.pwforms-field__error' );
			const label = field.querySelector( '.pwforms-field__label' );
			const errorBox = error.getBoundingClientRect();
			const labelBox = label.getBoundingClientRect();
			const styles = window.getComputedStyle( error );
			return {
				columnStart: styles.gridColumnStart,
				columnEnd: styles.gridColumnEnd,
				errorTop: errorBox.top,
				labelBottom: labelBox.bottom,
			};
		} );
		expect( consentGeometry.columnStart ).toBe( '1' );
		expect( consentGeometry.columnEnd ).toBe( '-1' );
		expect( consentGeometry.errorTop ).toBeGreaterThanOrEqual(
			consentGeometry.labelBottom
		);
		await consentInput.check();

		// `a@b` fails the shared dotted-domain email rule.
		await emailInput.fill( 'a@b' );
		await page.getByRole( 'button', { name: 'Send' } ).click();

		const errorNode = emailError;
		await expect( errorNode ).toBeVisible();
		await expect( errorNode ).not.toHaveText( '' );
		await expect( emailInput ).toHaveAttribute( 'aria-invalid', 'true' );
		// Focus moves to the error summary above Form Buttons, not the field.
		const summary = page.locator( '[data-pwforms-validation-message]' );
		await expect( summary ).toBeFocused();
		await expect( summary ).toContainText(
			'Please correct the highlighted fields.'
		);

		// Correcting the value clears the error and submits successfully, which
		// always redirects to the configured thank-you page.
		await emailInput.fill( 'ada@example.org' );
		await Promise.all( [
			page.waitForURL( thanksPage.link ),
			page.getByRole( 'button', { name: 'Send' } ).click(),
		] );
		await expect( page.locator( 'body' ) ).toContainText(
			'Validated and sent.'
		);

		const submissions = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: {
				context: 'edit',
				per_page: 10,
				status: 'publish',
			},
		} );

		expect( submissions ).toHaveLength( 1 );
		expect( submissions[ 0 ].meta._pwforms_payload.email ).toBe(
			'ada@example.org'
		);
	} );

	test( 'repairs a blank authored value without treating an unchecked required checkbox as checked', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Blank required checkbox value',
			content:
				'<!-- wp:pwforms/single-checkbox {"fieldKey":"consent","label":"Consent","value":"","validationRules":[{"id":"00000000-0000-4000-8000-000000000011","type":"required","parameters":{},"messageMode":"default","message":""}]} /--><!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
		} );
		const thanksPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'Blank required checkbox thanks',
			content: '<p>Checkbox accepted.</p>',
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: { meta: { _pwforms_redirect_url: thanksPage.link } },
		} );
		const landingPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'Blank required checkbox landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landingPage.link );
		const consent = page.getByRole( 'checkbox', { name: 'Consent' } );
		const error = page.locator( '[data-pwforms-error-for="consent"]' );

		await expect( consent ).toHaveValue( 'yes' );
		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect( error ).toHaveText( 'This field is required.' );

		await consent.check();
		await expect( error ).toBeHidden();
		await Promise.all( [
			page.waitForURL( thanksPage.link ),
			page.getByRole( 'button', { name: 'Send' } ).click(),
		] );
		await expect( page.locator( 'body' ) ).toContainText(
			'Checkbox accepted.'
		);

		const submissions = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'publish' },
		} );
		expect( submissions ).toHaveLength( 1 );
		expect( submissions[ 0 ].meta._pwforms_payload.consent ).toBe( 'yes' );
	} );

	test( 'saves an untouched required checkbox with a canonical checked value and submits it', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Untouched required checkbox value',
		} );
		await page.waitForFunction(
			() =>
				window.wp?.blocks?.getBlockType( 'pwforms/page' ) &&
				window.wp?.blocks?.getBlockType( 'pwforms/single-checkbox' ) &&
				window.wp?.blocks?.getBlockType( 'pwforms/buttons' ) &&
				window.wp?.blocks?.getBlockType( 'pwforms/button' )
		);
		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			window.wp.data.dispatch( 'core/block-editor' ).resetBlocks( [
				createBlock( 'pwforms/page', { pageIndex: 0 }, [
					createBlock( 'pwforms/single-checkbox', {
						fieldKey: 'consent',
						label: 'Consent',
						validationRules: [
							{
								id: '00000000-0000-4000-8000-000000000011',
								type: 'required',
								parameters: {},
								messageMode: 'default',
								message: '',
							},
						],
					} ),
					createBlock( 'pwforms/buttons', {}, [
						createBlock( 'pwforms/button', {
							text: 'Send',
							action: 'submit',
						} ),
					] ),
				] ),
			] );
		} );
		const formId = await editor.publishPost();
		const savedForm = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ formId }`,
			params: { context: 'edit' },
		} );
		expect( savedForm.content.raw ).toContain(
			'<!-- wp:pwforms/single-checkbox'
		);
		expect( savedForm.content.raw ).not.toContain( '"value":""' );

		const thanksPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'Untouched required checkbox thanks',
			content: '<p>Checkbox accepted.</p>',
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ formId }`,
			data: { meta: { _pwforms_redirect_url: thanksPage.link } },
		} );
		const landingPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'Untouched required checkbox landing',
			content: `<!-- wp:pwforms/form {"formId":${ formId }} /-->`,
		} );

		await page.goto( landingPage.link );
		const consent = page.getByRole( 'checkbox', { name: 'Consent' } );
		const error = page.locator( '[data-pwforms-error-for="consent"]' );

		await expect( consent ).toHaveValue( 'yes' );
		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect( error ).toHaveText( 'This field is required.' );

		await consent.check();
		await expect( error ).toBeHidden();
		await Promise.all( [
			page.waitForURL( thanksPage.link ),
			page.getByRole( 'button', { name: 'Send' } ).click(),
		] );
		await expect( page.locator( 'body' ) ).toContainText(
			'Checkbox accepted.'
		);

		const submissions = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'publish' },
		} );
		expect( submissions ).toHaveLength( 1 );
		expect( submissions[ 0 ].meta._pwforms_payload.consent ).toBe( 'yes' );
	} );

	test( 'loads the frontend stylesheet and honours the token override surface', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'E2E Styling Form',
			content:
				'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
		} );

		const landingPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'E2E Styling Page',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landingPage.link );

		// The block-declared frontend stylesheet must be present.
		expect(
			await page.evaluate( () =>
				Array.from(
					document.querySelectorAll( 'link[rel="stylesheet"]' )
				).some( ( link ) =>
					link.href.includes( 'build/frontend/style-index.css' )
				)
			)
		).toBe( true );

		const control = page.locator( '.pwforms-field__control' ).first();
		await expect( control ).toBeVisible();

		const defaultRadius = await control.evaluate(
			( node ) => window.getComputedStyle( node ).borderTopLeftRadius
		);
		// Default token is 4px; baseline should be a non-zero radius.
		expect( defaultRadius ).not.toBe( '0px' );

		// Overriding the token via an injected style must change the computed value.
		await page.evaluate( () => {
			const style = document.createElement( 'style' );
			style.textContent = '.pwforms-form{--pwforms-control-radius:0px}';
			document.head.appendChild( style );
		} );

		await expect
			.poll( () =>
				control.evaluate(
					( node ) =>
						window.getComputedStyle( node ).borderTopLeftRadius
				)
			)
			.toBe( '0px' );
	} );
} );
