/**
 * Formula regressions found through adversarial browser-environment testing.
 *
 * These tests use the real WordPress REST persistence boundary and public form
 * renderer. Each case names the user-visible contract that is currently broken.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const uuid = ( suffix ) => `00000000-0000-4000-8000-${ suffix }`;
const leaf = ( name, attributes = {} ) =>
	`<!-- wp:${ name } ${ JSON.stringify( attributes ) } /-->`;
const container = ( name, attributes, content ) =>
	`<!-- wp:${ name } ${ JSON.stringify(
		attributes
	) } -->${ content }<!-- /wp:${ name } -->`;
const buttonText = { submit: 'Send', next: 'Next', previous: 'Back' };

const buttons = ( actions ) =>
	container(
		'pwforms/buttons',
		{},
		actions
			.map( ( action ) =>
				leaf( 'pwforms/button', {
					text: buttonText[ action ],
					action,
				} )
			)
			.join( '' )
	);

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

const expectUnsafeFormRejected = async ( requestUtils, content, meta = {} ) => {
	await expect(
		requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Unsafe formula source',
			content,
			meta,
		} )
	).rejects.toMatchObject( {
		code: 'formula_invalid_source',
		data: { status: 400 },
	} );
};

async function createLanding( requestUtils, content, meta = {} ) {
	const form = await requestUtils.createRecord( 'pwforms_form', {
		status: 'publish',
		title: 'Formula edge form',
		content,
		meta,
	} );
	const landing = await requestUtils.createPage( {
		status: 'publish',
		title: 'Formula edge landing',
		content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
	} );
	return { form, landing };
}

async function createRenamedLanding(
	requestUtils,
	beforeContent,
	afterContent,
	meta = {}
) {
	const form = await requestUtils.createRecord( 'pwforms_form', {
		status: 'publish',
		title: 'Formula rename form',
		content: beforeContent,
		meta,
	} );
	await requestUtils.rest( {
		method: 'POST',
		path: `/wp/v2/pwforms_form/${ form.id }`,
		data: { content: afterContent },
	} );
	const landing = await requestUtils.createPage( {
		status: 'publish',
		title: 'Formula rename landing',
		content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
	} );
	return { form, landing };
}

async function submissions( requestUtils ) {
	return requestUtils.rest( {
		path: '/wp/v2/pwforms_submission',
		params: { context: 'edit', per_page: 100, status: 'publish' },
	} );
}

test.describe( 'Formula edge regressions', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.deleteAllPages();
		await deleteRecords( requestUtils, 'pwforms_form' );
		await deleteRecords( requestUtils, 'pwforms_submission' );
		await requestUtils
			.rest( {
				method: 'POST',
				path: '/pwforms-test/v1/reset-rate-limit',
			} )
			.catch( () => {} );
		await requestUtils
			.rest( {
				method: 'DELETE',
				path: '/pwforms-test/v1/captures',
			} )
			.catch( () => {} );
	} );

	test( 'rejects unsafe field visibility formulas before WordPress rewrites them', async ( {
		requestUtils,
	} ) => {
		await expectUnsafeFormRejected(
			requestUtils,
			leaf( 'pwforms/textfield', {
				fieldKey: 'conditional',
				label: 'Conditional',
				visibilityCondition: '=true\u0001',
			} )
		);
	} );

	test( 'rejects unsafe page visibility formulas before WordPress rewrites them', async ( {
		requestUtils,
	} ) => {
		await expectUnsafeFormRejected(
			requestUtils,
			container(
				'pwforms/page',
				{ pageIndex: 0, visibilityCondition: '=true\u0001' },
				leaf( 'pwforms/textfield', {
					fieldKey: 'name',
					label: 'Name',
				} )
			)
		);
	} );

	test( 'rejects unsafe core-block visibility formulas before WordPress rewrites them', async ( {
		requestUtils,
	} ) => {
		await expectUnsafeFormRejected(
			requestUtils,
			container(
				'core/group',
				{ visibilityCondition: '=true\u0001' },
				leaf( 'pwforms/textfield', {
					fieldKey: 'name',
					label: 'Name',
				} )
			)
		);
	} );

	test( 'rejects unsafe custom validation formulas before WordPress rewrites them', async ( {
		requestUtils,
	} ) => {
		await expectUnsafeFormRejected(
			requestUtils,
			leaf( 'pwforms/textfield', {
				fieldKey: 'name',
				label: 'Name',
				validationRules: [
					{
						id: uuid( '000000000001' ),
						type: 'custom_formula',
						parameters: { formula: '=true\u0001' },
						messageMode: 'default',
						message: '',
					},
				],
			} )
		);
	} );

	test( 'rejects unsafe formula-backed date bounds before WordPress rewrites them', async ( {
		requestUtils,
	} ) => {
		await expectUnsafeFormRejected(
			requestUtils,
			leaf( 'pwforms/textfield', {
				fieldKey: 'appointment',
				label: 'Appointment',
				inputType: 'date',
				validationRules: [
					{
						id: uuid( '000000000002' ),
						type: 'minimum_date',
						parameters: {
							mode: 'formula',
							formula: '=today()\u0001',
						},
						messageMode: 'default',
						message: '',
					},
				],
			} )
		);
	} );

	test( 'rejects unsafe formula-backed time bounds before WordPress rewrites them', async ( {
		requestUtils,
	} ) => {
		await expectUnsafeFormRejected(
			requestUtils,
			leaf( 'pwforms/textfield', {
				fieldKey: 'appointment-time',
				label: 'Appointment time',
				inputType: 'time',
				validationRules: [
					{
						id: uuid( '000000000003' ),
						type: 'maximum_time',
						parameters: {
							mode: 'formula',
							formula: '=now()\u0001',
						},
						messageMode: 'default',
						message: '',
					},
				],
			} )
		);
	} );

	test( 'rejects unsafe action requirement formulas instead of replacing them', async ( {
		requestUtils,
	} ) => {
		await expectUnsafeFormRejected(
			requestUtils,
			leaf( 'pwforms/textfield', {
				fieldKey: 'name',
				label: 'Name',
			} ),
			{
				_pwforms_actions: [
					{
						id: uuid( '000000000004' ),
						type: 'email',
						requirement: '=true\u0001',
						settings: {
							to: 'admin@example.org',
							subject: 'Formula requirement',
							fromName: '',
							replyToField: '',
							additionalContent: '',
						},
					},
				],
			}
		);
	} );

	test( 'stores an explicitly edited calculated value in a single-page form', async ( {
		page,
		requestUtils,
	} ) => {
		const content =
			leaf( 'pwforms/textfield', {
				fieldKey: 'quantity',
				label: 'Quantity',
				defaultValue: '2',
			} ) +
			leaf( 'pwforms/textfield', {
				fieldKey: 'double',
				label: 'Double',
				defaultValue: '=%quantity% * 2',
			} ) +
			buttons( [ 'submit' ] );
		const { landing } = await createLanding( requestUtils, content );

		await page.goto( landing.link );
		await expect( page.locator( 'input[name="double"]' ) ).toHaveValue(
			'4'
		);
		await page.locator( 'input[name="double"]' ).fill( '100' );
		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect
			.poll( async () => ( await submissions( requestUtils ) ).length )
			.toBe( 1 );

		const stored = await submissions( requestUtils );
		expect( stored[ 0 ].meta._pwforms_payload.double ).toBe( '100' );
	} );

	test( 'stores an explicitly edited calculated value in a multi-page form', async ( {
		page,
		requestUtils,
	} ) => {
		const pageZero = container(
			'pwforms/page',
			{ pageIndex: 0 },
			leaf( 'pwforms/textfield', {
				fieldKey: 'quantity',
				label: 'Quantity',
				defaultValue: '2',
			} ) + buttons( [ 'next' ] )
		);
		const pageOne = container(
			'pwforms/page',
			{ pageIndex: 1 },
			leaf( 'pwforms/textfield', {
				fieldKey: 'double',
				label: 'Double',
				defaultValue: '=%quantity% * 2',
			} ) + buttons( [ 'previous', 'submit' ] )
		);
		const { landing } = await createLanding(
			requestUtils,
			pageZero + pageOne
		);

		await page.goto( landing.link );
		await page.getByRole( 'button', { name: 'Next' } ).click();
		await expect( page.locator( 'input[name="double"]' ) ).toHaveValue(
			'4'
		);
		await page.locator( 'input[name="double"]' ).fill( '100' );
		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect
			.poll( async () => ( await submissions( requestUtils ) ).length )
			.toBe( 1 );

		const stored = await submissions( requestUtils );
		expect( stored[ 0 ].meta._pwforms_payload.double ).toBe( '100' );
	} );

	test( 'keeps stored calculated values consistent with visibility driven by the visitor edit', async ( {
		page,
		requestUtils,
	} ) => {
		const content =
			leaf( 'pwforms/textfield', {
				fieldKey: 'quantity',
				label: 'Quantity',
				defaultValue: '2',
			} ) +
			leaf( 'pwforms/textfield', {
				fieldKey: 'double',
				label: 'Double',
				defaultValue: '=%quantity% * 2',
			} ) +
			leaf( 'pwforms/textfield', {
				fieldKey: 'explanation',
				label: 'Explanation',
				visibilityCondition: '=%double% == 100',
			} ) +
			buttons( [ 'submit' ] );
		const { landing } = await createLanding( requestUtils, content );

		await page.goto( landing.link );
		const explanation = page.locator( 'input[name="explanation"]' );
		await expect( explanation ).toBeDisabled();
		await page.locator( 'input[name="double"]' ).fill( '100' );
		await expect( explanation ).toBeEnabled();
		await explanation.fill( 'Shown because Double is 100' );
		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect
			.poll( async () => ( await submissions( requestUtils ) ).length )
			.toBe( 1 );

		const payload = ( await submissions( requestUtils ) )[ 0 ].meta
			._pwforms_payload;
		expect( payload ).toMatchObject( {
			double: '100',
			explanation: 'Shown because Double is 100',
		} );
	} );

	test( 'visually hides a field whose formula visibility condition is false', async ( {
		page,
		requestUtils,
	} ) => {
		const content =
			leaf( 'pwforms/textfield', {
				fieldKey: 'gate',
				label: 'Gate',
				defaultValue: 'hide',
			} ) +
			leaf( 'pwforms/textfield', {
				fieldKey: 'conditional',
				label: 'Conditional',
				visibilityCondition: '=%gate% == "show"',
			} ) +
			buttons( [ 'submit' ] );
		const { landing } = await createLanding( requestUtils, content );

		await page.goto( landing.link );
		const conditional = page.locator( 'input[name="conditional"]' );
		const conditionalField = conditional.locator(
			'xpath=ancestor::*[contains(@class,"pwforms-field")]'
		);
		await expect( conditional ).toBeDisabled();
		await expect( conditionalField ).toBeHidden();
	} );

	test( 'validates later fields against the calculated value the visitor edited', async ( {
		page,
		requestUtils,
	} ) => {
		const content =
			leaf( 'pwforms/textfield', {
				fieldKey: 'quantity',
				label: 'Quantity',
				defaultValue: '2',
			} ) +
			leaf( 'pwforms/textfield', {
				fieldKey: 'double',
				label: 'Double',
				defaultValue: '=%quantity% * 2',
			} ) +
			leaf( 'pwforms/textfield', {
				fieldKey: 'confirmation',
				label: 'Confirmation',
				validationRules: [
					{
						id: uuid( '000000000005' ),
						type: 'custom_formula',
						parameters: { formula: '=%double% == 100' },
						messageMode: 'custom',
						message: 'Double must remain 100.',
					},
				],
			} ) +
			buttons( [ 'submit' ] );
		const { landing } = await createLanding( requestUtils, content );

		await page.goto( landing.link );
		await page.locator( 'input[name="double"]' ).fill( '100' );
		await page.locator( 'input[name="confirmation"]' ).fill( 'Confirmed' );
		await page.getByRole( 'button', { name: 'Send' } ).click();

		await expect
			.poll( async () => ( await submissions( requestUtils ) ).length )
			.toBe( 1 );
		await expect( page.getByText( 'Double must remain 100.' ) ).toHaveCount(
			0
		);
	} );

	test( 'runs action requirements against the calculated value the visitor edited', async ( {
		page,
		requestUtils,
	} ) => {
		const content =
			leaf( 'pwforms/textfield', {
				fieldKey: 'quantity',
				label: 'Quantity',
				defaultValue: '2',
			} ) +
			leaf( 'pwforms/textfield', {
				fieldKey: 'double',
				label: 'Double',
				defaultValue: '=%quantity% * 2',
			} ) +
			buttons( [ 'submit' ] );
		const actions = [
			{
				id: uuid( '000000000006' ),
				type: 'email',
				requirement: '=%double% == 100',
				settings: {
					to: 'admin@example.org',
					subject: 'Touched formula action',
					fromName: '',
					replyToField: '',
					additionalContent: '',
				},
			},
		];
		const { landing } = await createLanding( requestUtils, content, {
			_pwforms_actions: actions,
		} );

		await page.goto( landing.link );
		await page.locator( 'input[name="double"]' ).fill( '100' );
		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect
			.poll( async () => ( await submissions( requestUtils ) ).length )
			.toBe( 1 );

		const captures = await requestUtils.rest( {
			path: '/pwforms-test/v1/captures',
		} );
		expect( captures.mail ).toHaveLength( 1 );
	} );

	test( 'keeps a calculated default connected when its source label is renamed', async ( {
		page,
		requestUtils,
	} ) => {
		const source = ( label ) =>
			leaf( 'pwforms/textfield', {
				fieldKey: 'source-amount',
				label,
				defaultValue: '2',
			} );
		const dependent = leaf( 'pwforms/textfield', {
			fieldKey: 'total',
			label: 'Total',
			defaultValue: '=%Source amount% + 1',
		} );
		const { landing } = await createRenamedLanding(
			requestUtils,
			source( 'Source amount' ) + dependent,
			source( 'Renamed amount' ) + dependent
		);

		await page.goto( landing.link );
		await expect( page.locator( 'input[name="total"]' ) ).toHaveValue(
			'3'
		);
	} );

	test( 'keeps custom validation connected when its source label is renamed', async ( {
		page,
		requestUtils,
	} ) => {
		const source = ( label ) =>
			leaf( 'pwforms/textfield', {
				fieldKey: 'source-answer',
				label,
				defaultValue: 'allow',
			} );
		const validated =
			leaf( 'pwforms/textfield', {
				fieldKey: 'validated',
				label: 'Validated',
				validationRules: [
					{
						id: uuid( '000000000007' ),
						type: 'custom_formula',
						parameters: {
							formula: '=%Source answer% == "allow"',
						},
						messageMode: 'custom',
						message: 'The renamed dependency was lost.',
					},
				],
			} ) + buttons( [ 'submit' ] );
		const { landing } = await createRenamedLanding(
			requestUtils,
			source( 'Source answer' ) + validated,
			source( 'Renamed answer' ) + validated
		);

		await page.goto( landing.link );
		await page.locator( 'input[name="validated"]' ).fill( 'Evidence' );
		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect
			.poll( async () => ( await submissions( requestUtils ) ).length )
			.toBe( 1 );
	} );

	test( 'keeps an action requirement connected when its source label is renamed', async ( {
		page,
		requestUtils,
	} ) => {
		const source = ( label ) =>
			leaf( 'pwforms/textfield', {
				fieldKey: 'source-answer',
				label,
				defaultValue: 'allow',
			} ) + buttons( [ 'submit' ] );
		const actions = [
			{
				id: uuid( '000000000008' ),
				type: 'email',
				requirement: '=%Source answer% == "allow"',
				settings: {
					to: 'admin@example.org',
					subject: 'Renamed requirement',
					fromName: '',
					replyToField: '',
					additionalContent: '',
				},
			},
		];
		const { landing } = await createRenamedLanding(
			requestUtils,
			source( 'Source answer' ),
			source( 'Renamed answer' ),
			{ _pwforms_actions: actions }
		);

		await page.goto( landing.link );
		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect
			.poll( async () => ( await submissions( requestUtils ) ).length )
			.toBe( 1 );
		const captures = await requestUtils.rest( {
			path: '/pwforms-test/v1/captures',
		} );
		expect( captures.mail ).toHaveLength( 1 );
	} );

	test( 'keeps an action formula template connected when its source label is renamed', async ( {
		page,
		requestUtils,
	} ) => {
		const source = ( label ) =>
			leaf( 'pwforms/textfield', {
				fieldKey: 'source-answer',
				label,
				defaultValue: 'allowed',
			} ) + buttons( [ 'submit' ] );
		const actions = [
			{
				id: uuid( '000000000009' ),
				type: 'email',
				requirement: '=true',
				settings: {
					to: 'admin@example.org',
					subject: 'Result: (=toUpper(%Source answer%))',
					fromName: '',
					replyToField: '',
					additionalContent: '',
				},
			},
		];
		const { landing } = await createRenamedLanding(
			requestUtils,
			source( 'Source answer' ),
			source( 'Renamed answer' ),
			{ _pwforms_actions: actions }
		);

		await page.goto( landing.link );
		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect
			.poll( async () => ( await submissions( requestUtils ) ).length )
			.toBe( 1 );
		const captures = await requestUtils.rest( {
			path: '/pwforms-test/v1/captures',
		} );
		expect( captures.mail ).toHaveLength( 1 );
		expect( captures.mail[ 0 ].subject ).toBe( 'Result: ALLOWED' );
	} );

	test( 'keeps a calculated default connected when a later field duplicates its source label', async ( {
		page,
		requestUtils,
	} ) => {
		const original = leaf( 'pwforms/textfield', {
			fieldKey: 'original-amount',
			label: 'Amount',
			defaultValue: '2',
		} );
		const duplicate = leaf( 'pwforms/textfield', {
			fieldKey: 'duplicate-amount',
			label: 'Amount',
			defaultValue: '99',
		} );
		const dependent = leaf( 'pwforms/textfield', {
			fieldKey: 'total',
			label: 'Total',
			defaultValue: '=%Amount% + 1',
		} );
		const { landing } = await createRenamedLanding(
			requestUtils,
			original + dependent,
			original + duplicate + dependent
		);

		await page.goto( landing.link );
		await expect( page.locator( 'input[name="total"]' ) ).toHaveValue(
			'3'
		);
	} );

	test( 'keeps a calculated choice default connected when its source label is renamed', async ( {
		page,
		requestUtils,
	} ) => {
		const source = ( label ) =>
			leaf( 'pwforms/textfield', {
				fieldKey: 'source-answer',
				label,
				defaultValue: 'yes',
			} );
		const choice = leaf( 'pwforms/radio-buttons', {
			fieldKey: 'plan',
			label: 'Plan',
			defaultMode: 'custom',
			defaultValue: '=if(%Source answer% == "yes", "pro", "basic")',
			options: [
				{ value: 'basic', label: 'Basic' },
				{ value: 'pro', label: 'Professional' },
			],
		} );
		const { landing } = await createRenamedLanding(
			requestUtils,
			source( 'Source answer' ) + choice,
			source( 'Renamed answer' ) + choice
		);

		await page.goto( landing.link );
		await expect(
			page.locator( 'input[name="plan"][value="pro"]' )
		).toBeChecked();
	} );

	test( 'keeps page visibility connected when its source label is renamed', async ( {
		page,
		requestUtils,
	} ) => {
		const first = ( label ) =>
			container(
				'pwforms/page',
				{ pageIndex: 0 },
				leaf( 'pwforms/textfield', {
					fieldKey: 'source-answer',
					label,
					defaultValue: 'show',
				} ) + buttons( [ 'next' ] )
			);
		const second = container(
			'pwforms/page',
			{
				pageIndex: 1,
				visibilityCondition: '=%Source answer% == "show"',
			},
			leaf( 'pwforms/textfield', {
				fieldKey: 'details',
				label: 'Details',
			} ) + buttons( [ 'previous', 'submit' ] )
		);
		const { landing } = await createRenamedLanding(
			requestUtils,
			first( 'Source answer' ) + second,
			first( 'Renamed answer' ) + second
		);

		await page.goto( landing.link );
		await expect( page.locator( '[data-pwforms-progress]' ) ).toHaveText(
			'Step 1 of 2'
		);
		await page.getByRole( 'button', { name: 'Next' } ).click();
		await expect( page.locator( 'input[name="details"]' ) ).toBeVisible();
	} );

	test( 'restores a cleared calculated default with Delete as well as Backspace', async ( {
		page,
		requestUtils,
	} ) => {
		const content =
			leaf( 'pwforms/textfield', {
				fieldKey: 'quantity',
				label: 'Quantity',
				defaultValue: '2',
			} ) +
			leaf( 'pwforms/textfield', {
				fieldKey: 'double',
				label: 'Double',
				defaultValue: '=%quantity% * 2',
			} );
		const { landing } = await createLanding( requestUtils, content );

		await page.goto( landing.link );
		const calculated = page.locator( 'input[name="double"]' );
		await calculated.fill( '' );
		await calculated.press( 'Delete' );
		await expect( calculated ).toHaveValue( '4' );
	} );
} );
