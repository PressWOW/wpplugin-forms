const fs = require( 'fs' );
const path = require( 'path' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const {
	cleanValidationRecords,
	rule,
	seedValidationForm,
	uuid,
} = require( './helpers/validation-fixtures' );
const {
	readRenderedGenerationAuthority,
} = require( './helpers/generation-authority' );

const ARTIFACTS = path.join( __dirname, 'artifacts', 'validation-rules' );
fs.mkdirSync( ARTIFACTS, { recursive: true } );
const buttons =
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->';

const block = ( attributes ) =>
	`<!-- wp:pwforms/textfield ${ JSON.stringify( attributes ) } /-->`;

const submitDirect = async ( page, formId, values, extra = {} ) => {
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
			source_url: page.url(),
			...extra,
			...authority,
		}
	);
};

test.describe( 'Flexible validation frontend', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await cleanValidationRecords( requestUtils );
	} );

	test( 'skips optional empty values and renders ordered duplicate messages with summary links', async ( {
		page,
		requestUtils,
	} ) => {
		const rules = [
			rule( uuid( 1 ), 'minimum_length', { length: 5 }, 'Same message' ),
			rule(
				uuid( 2 ),
				'custom_formula',
				{ formula: '=false' },
				'Same message'
			),
		];
		const { form, landing } = await seedValidationForm( requestUtils, {
			title: 'Ordered validation messages',
			content:
				block( {
					fieldKey: 'code',
					label: 'Code',
					validationRules: rules,
				} ) + buttons,
		} );
		await page.goto( landing.link );

		const empty = await submitDirect( page, form.id, { code: '' } );
		expect( empty.status ).toBe( 200 );

		await page.goto( landing.link );
		const input = page.locator( 'input[name="code"]' );
		await input.fill( 'x' );
		await page.getByRole( 'button', { name: 'Send' } ).click();
		const fieldMessages = page.locator( '.pwforms-field__error li' );
		await expect( fieldMessages ).toHaveCount( 2 );
		await expect( fieldMessages.nth( 0 ) ).toHaveText( 'Same message' );
		await expect( fieldMessages.nth( 1 ) ).toHaveText( 'Same message' );
		const summary = page.locator( '[data-pwforms-validation-message]' );
		await expect( summary ).toBeFocused();
		await expect(
			summary.getByRole( 'link', { name: /Code.*Same message/ } )
		).toHaveCount( 2 );
		await summary.getByRole( 'link' ).first().click();
		await expect( input ).toBeFocused();
		await page.screenshot( {
			path: path.join( ARTIFACTS, 'frontend-multiple-errors.png' ),
		} );
	} );

	test( 'structural format failure suppresses later rules and custom message HTML stays inert', async ( {
		page,
		requestUtils,
	} ) => {
		const rules = [
			rule(
				uuid( 1 ),
				'custom_formula',
				{ formula: '=false' },
				'<img src=x onerror=alert(1)>Later failure'
			),
		];
		const { landing } = await seedValidationForm( requestUtils, {
			title: 'Format suppression',
			content:
				block( {
					fieldKey: 'qty',
					label: 'Quantity',
					inputType: 'number',
					validationRules: rules,
				} ) + buttons,
		} );
		await page.goto( landing.link );
		let dialogs = 0;
		page.on( 'dialog', async ( dialog ) => {
			dialogs++;
			await dialog.dismiss();
		} );
		await page.locator( 'input[name="qty"]' ).fill( '1.2' );
		await page.getByRole( 'button', { name: 'Send' } ).click();
		const error = page.locator( '.pwforms-field__error' );
		await expect( error ).toContainText( 'Enter a valid integer.' );
		await expect( error ).not.toContainText( 'Later failure' );
		await expect( error.locator( 'img' ) ).toHaveCount( 0 );
		expect( dialogs ).toBe( 0 );
	} );

	test( 'enforces inclusive canonical Integer, Date, Time, Decimal, and Currency boundaries', async ( {
		page,
		requestUtils,
	} ) => {
		const cases = [
			{
				key: 'integer',
				inputType: 'number',
				rules: [
					rule( uuid( 1 ), 'minimum_value', { value: '-2' } ),
					rule( uuid( 2 ), 'maximum_value', { value: '2' } ),
				],
				pass: [ '-2', '2' ],
				fail: [ '+2', '2.0', '3' ],
			},
			{
				key: 'date',
				inputType: 'date',
				rules: [
					rule( uuid( 3 ), 'minimum_date', {
						mode: 'fixed',
						value: '2024-02-29',
						formula: '',
					} ),
					rule( uuid( 4 ), 'maximum_date', {
						mode: 'fixed',
						value: '2024-03-01',
						formula: '',
					} ),
				],
				pass: [ '2024-02-29', '2024-03-01' ],
				fail: [ '2023-02-29', '2024-03-02' ],
			},
			{
				key: 'time',
				inputType: 'time',
				rules: [
					rule( uuid( 5 ), 'minimum_time', {
						mode: 'fixed',
						value: '22:00',
						formula: '',
					} ),
					rule( uuid( 6 ), 'maximum_time', {
						mode: 'fixed',
						value: '02:00',
						formula: '',
					} ),
				],
				pass: [ '22:00', '23:59', '00:00', '02:00' ],
				fail: [ '12:00', '24:00' ],
			},
			{
				key: 'decimal',
				inputType: 'decimal',
				rules: [
					rule( uuid( 7 ), 'minimum_value', { value: '1.25' } ),
					rule( uuid( 8 ), 'maximum_value', { value: '2.50' } ),
				],
				pass: [ '1.25', '2,50' ],
				fail: [ '1e2', '2.51' ],
			},
			{
				key: 'currency',
				inputType: 'currency',
				rules: [
					rule( uuid( 9 ), 'minimum_value', { value: '10' } ),
					rule( uuid( 10 ), 'maximum_value', { value: '20' } ),
				],
				pass: [ '10.00', '20,00' ],
				fail: [ 'CHF 12', '20.01' ],
			},
		];

		for ( const current of cases ) {
			const { form, landing } = await seedValidationForm( requestUtils, {
				title: `Canonical ${ current.key }`,
				content:
					block( {
						fieldKey: current.key,
						label: current.key,
						inputType: current.inputType,
						validationRules: current.rules,
					} ) + buttons,
			} );
			await page.goto( landing.link );
			for ( const value of current.pass ) {
				await requestUtils.rest( {
					method: 'POST',
					path: '/pwforms-test/v1/reset-rate-limit',
				} );
				const response = await submitDirect( page, form.id, {
					[ current.key ]: value,
				} );
				expect(
					response.status,
					`${ current.key } accepts boundary value`
				).toBe( 200 );
			}
			for ( const value of current.fail ) {
				await requestUtils.rest( {
					method: 'POST',
					path: '/pwforms-test/v1/reset-rate-limit',
				} );
				const response = await submitDirect( page, form.id, {
					[ current.key ]: value,
				} );
				expect(
					response.status,
					`${ current.key } rejects malformed/out-of-range value`
				).toBe( 400 );
				expect( response.body.data.field_errors ).toHaveProperty(
					current.key
				);
			}
			await cleanValidationRecords( requestUtils );
		}
	} );

	test( 'compares same-page fields exactly or case-insensitively and revalidates dependencies', async ( {
		page,
		requestUtils,
	} ) => {
		const compare = rule(
			uuid( 1 ),
			'equals_field',
			{
				fieldKey: 'source',
				caseInsensitive: false,
			},
			'Values differ.'
		);
		const { landing } = await seedValidationForm( requestUtils, {
			title: 'Equals same page',
			content:
				block( {
					fieldKey: 'confirm',
					label: 'Confirmation',
					validationRules: [ compare ],
				} ) +
				block( { fieldKey: 'source', label: 'Source' } ) +
				buttons,
		} );
		await page.goto( landing.link );
		const confirm = page.locator( 'input[name="confirm"]' );
		const source = page.locator( 'input[name="source"]' );
		await confirm.fill( 'Alpha' );
		await source.fill( 'alpha' );
		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect( confirm ).toHaveAttribute( 'aria-invalid', 'true' );
		await source.fill( 'Alpha' );
		await expect( confirm ).toHaveAttribute( 'aria-invalid', 'false' );
	} );

	test( 'uses the previous-page value for Equals and Custom formula validation', async ( {
		page,
		requestUtils,
	} ) => {
		const content =
			'<!-- wp:pwforms/page {"pageIndex":0} -->' +
			block( { fieldKey: 'seed', label: 'Seed' } ) +
			'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- /wp:pwforms/buttons -->' +
			'<!-- /wp:pwforms/page -->' +
			'<!-- wp:pwforms/page {"pageIndex":1} -->' +
			block( {
				fieldKey: 'confirm',
				label: 'Confirmation',
				validationRules: [
					rule(
						uuid( 1 ),
						'equals_field',
						{ fieldKey: 'seed', caseInsensitive: true },
						'Must match.'
					),
					rule(
						uuid( 2 ),
						'custom_formula',
						{ formula: '=%seed% != "blocked"' },
						'Seed is blocked.'
					),
				],
			} ) +
			buttons +
			'<!-- /wp:pwforms/page -->';
		const { landing } = await seedValidationForm( requestUtils, {
			title: 'Previous page validation',
			content,
		} );
		await page.goto( landing.link );
		await page.locator( 'input[name="seed"]' ).fill( 'Alpha' );
		await page.getByRole( 'button', { name: 'Next' } ).click();
		await expect(
			page.locator( '.pwforms-page[data-page-index="1"]' )
		).toBeVisible();
		await page.locator( 'input[name="confirm"]' ).fill( 'alpha' );
		const renderedForm = page.locator( '[data-pwforms-form]' );
		const locationBeforeSubmit = page.url();
		const completion = page.waitForResponse(
			( response ) =>
				response.request().method() === 'POST' &&
				/\/pwforms\/v1\/responses\/\d+\/complete(?:\?|$)/u.test(
					response.url()
				) &&
				response.status() === 200
		);
		await page.getByRole( 'button', { name: 'Send' } ).click();
		await completion;
		expect( page.url() ).toBe( locationBeforeSubmit );
		await expect(
			page.locator( '.pwforms-page[data-page-index="1"]' )
		).toBeVisible();
		const status = renderedForm.locator( '[data-pwforms-message]' );
		await expect( status ).toHaveClass( /is-success/ );
		await expect( status ).toBeFocused();
		await expect( renderedForm ).not.toHaveAttribute( 'aria-busy', 'true' );
		await expect( page.locator( 'input[name="seed"]' ) ).toHaveValue( '' );
		await expect( page.locator( 'input[name="confirm"]' ) ).toHaveValue( '' );
	} );

	test( 'keeps two embeds isolated, binds once, and sends one request per action', async ( {
		page,
		requestUtils,
	} ) => {
		const { landing } = await seedValidationForm( requestUtils, {
			title: 'Two isolated validation forms',
			embedCount: 2,
			content:
				block( {
					fieldKey: 'name',
					label: 'Name',
					validationRules: [ rule( uuid( 1 ), 'required' ) ],
				} ) + buttons,
		} );
		await page.goto( landing.link );
		const forms = page.locator( 'form[data-pwforms-form]' );
		await expect( forms ).toHaveCount( 2 );
		const requests = [];
		page.on( 'request', ( request ) => {
			if (
				request.method() === 'POST' &&
				request.url().includes( '/pwforms/v1/submissions' )
			) {
				requests.push( request.url() );
			}
		} );
		await forms.nth( 0 ).getByRole( 'button', { name: 'Send' } ).click();
		await expect(
			forms.nth( 0 ).locator( '.pwforms-field__error' )
		).toBeVisible();
		await expect(
			forms.nth( 1 ).locator( '.pwforms-field__error' )
		).toBeHidden();
		await forms.nth( 1 ).locator( 'input[name="name"]' ).fill( 'Ada' );
		const submission = page.waitForResponse(
			( response ) =>
				response.request().method() === 'POST' &&
				response.url().includes( '/pwforms/v1/submissions' ) &&
				response.status() === 200
		);
		await forms.nth( 1 ).getByRole( 'button', { name: 'Send' } ).dblclick();
		await submission;
		await expect( page.locator( 'form[data-pwforms-form]' ) ).toHaveCount(
			2
		);
		await expect(
			page
				.locator( 'form[data-pwforms-form]' )
				.nth( 1 )
				.locator( 'input[name="name"]' )
		).toHaveValue( '' );
		expect( requests ).toHaveLength( 1 );
	} );

	test( 'server rejects forged shapes, choices, unknown fields, and invalid rule payloads without persistence', async ( {
		page,
		requestUtils,
	} ) => {
		const valid = await seedValidationForm( requestUtils, {
			title: 'Wrong request shapes',
			content:
				block( { fieldKey: 'name', label: 'Name' } ) +
				'<!-- wp:pwforms/dropdown {"fieldKey":"country","label":"Country","options":[{"value":"ch","label":"Switzerland"}]} /-->' +
				'<!-- wp:pwforms/multiple-checkboxes {"fieldKey":"topics","label":"Topics","options":[{"value":"alpha","label":"Alpha"}]} /-->' +
				buttons,
		} );
		await page.goto( valid.landing.link );
		for ( const values of [
			{ name: [ 'array' ] },
			{ name: { nested: true } },
			{ name: 'Ada', unknown: 'forged' },
			{ name: 'Ada', country: 'forged' },
			{ name: 'Ada', topics: [ 'alpha', 'forged' ] },
		] ) {
			const response = await submitDirect( page, valid.form.id, values );
			expect( response.status ).toBe( 400 );
		}

		const malformedRule = {
			id: uuid( 1 ),
			type: 'minimum_length',
			parameters: { length: 'wrong' },
			messageMode: 'default',
			message: '',
		};
		const malformed = await seedValidationForm( requestUtils, {
			title: 'Malformed compiled validation',
			content:
				block( {
					fieldKey: 'name',
					label: 'Name',
					validationRules: [ malformedRule ],
				} ) + buttons,
		} );
		await page.goto( malformed.landing.link );
		const response = await submitDirect( page, malformed.form.id, {
			name: 'Ada',
		} );
		expect( response.status ).toBe( 400 );
		const submissions = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: {
				context: 'edit',
				per_page: 100,
				status: 'publish,draft,trash',
			},
		} );
		expect( submissions ).toHaveLength( 0 );
	} );
} );
