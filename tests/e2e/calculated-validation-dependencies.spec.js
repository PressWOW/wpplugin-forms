const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const fixture = require( '../fixtures/calculated-validation-dependencies.json' );
const {
	cleanValidationRecords,
	rule,
	seedValidationForm,
	uuid,
} = require( './helpers/validation-fixtures' );

const block = ( field, index ) => {
	const attributes = {
		fieldKey: field.key,
		label: field.label,
		defaultValue: field.authoredDefault,
	};
	if ( field.validation ) {
		attributes.validationRules = [
			rule(
				uuid( index + 1 ),
				'equals_field',
				{
					fieldKey: field.validation.fieldKey,
					caseInsensitive: false,
				},
				field.validation.message
			),
		];
	}
	return `<!-- wp:pwforms/textfield ${ JSON.stringify( attributes ) } /-->`;
};

test.describe( 'Calculated validation dependency closure', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await cleanValidationRecords( requestUtils );
		await requestUtils
			.rest( {
				method: 'DELETE',
				path: '/pwforms-test/v1/captures',
			} )
			.catch( () => {} );
	} );

	test( 'revalidates activated rules through transitive calculated fields', async ( {
		page,
		requestUtils,
	} ) => {
		const content =
			fixture.fields.map( block ).join( '' ) +
			'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->';
		const { landing } = await seedValidationForm( requestUtils, {
			title: 'Calculated dependency closure',
			content,
		} );
		await page.goto( landing.link );

		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect(
			page.locator( 'input[name="confirm-derived"]' )
		).toHaveAttribute( 'aria-invalid', 'true' );
		await expect(
			page.locator( 'input[name="confirm-transitive"]' )
		).toHaveAttribute( 'aria-invalid', 'true' );

		await page
			.locator( 'input[name="source"]' )
			.fill( fixture.changedSource );

		await expect( page.locator( 'input[name="derived"]' ) ).toHaveValue(
			fixture.changedSource
		);
		await expect( page.locator( 'input[name="transitive"]' ) ).toHaveValue(
			fixture.changedSource
		);
		await expect(
			page.locator( 'input[name="confirm-derived"]' )
		).toHaveAttribute( 'aria-invalid', 'false' );
		await expect(
			page.locator( 'input[name="confirm-transitive"]' )
		).toHaveAttribute( 'aria-invalid', 'false' );
		await expect( page.locator( 'input[name="dormant"]' ) ).toHaveAttribute(
			'aria-invalid',
			'false'
		);
	} );

	test( 'keeps rounded currency canonical through browser submission, storage, descendants, and actions', async ( {
		page,
		requestUtils,
	} ) => {
		const currency = ( fieldKey, label, defaultValue, extra = {} ) =>
			`<!-- wp:pwforms/textfield ${ JSON.stringify( {
				fieldKey,
				label,
				inputType: 'currency',
				defaultValue,
				decimalPlaces: 2,
				decimalSeparator: '.',
				groupingSeparator: "'",
				currencySymbol: 'CHF',
				currencyPosition: 'left',
				...extra,
			} ) } /-->`;
		const content =
			currency( 'subtotal', 'Subtotal', '=round(1450 * 2, 2)' ) +
			currency( 'discount', 'Discount', '=round(%subtotal% * 0.1, 2)' ) +
			currency(
				'tax',
				'Tax',
				'=round((%subtotal% - %discount%) * 0.081, 2)'
			) +
			currency(
				'final_total',
				'Final Total',
				'=round(%subtotal% - %discount% + %tax%, 2)',
				{
					validationRules: [
						rule(
							uuid( 21 ),
							'custom_formula',
							{
								formula:
									'=%value% == round(%subtotal% - %discount% + %tax%, 2)',
							},
							'Total mismatch'
						),
					],
				}
			) +
			currency( 'dependent', 'Dependent', '=%final_total%' ) +
			'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->';
		const { form, landing } = await seedValidationForm( requestUtils, {
			title: 'Rounded currency path',
			content,
			meta: {
				_pwforms_actions: [
					{
						id: uuid( 22 ),
						type: 'email',
						requirement: '=%final_total% == 2821.41',
						settings: {
							to: 'editor@example.org',
							subject: 'Currency path',
							fromName: '',
							replyToField: '',
							additionalContent: '',
						},
					},
				],
			},
		} );

		for ( const touched of [ false, true ] ) {
			await page.goto( landing.link );
			const total = page.locator( 'input[name="final_total"]' );
			await expect( total ).toHaveValue( "2'821.41" );
			await expect(
				page.locator( 'input[name="dependent"]' )
			).toHaveValue( "2'821.41" );
			if ( touched ) {
				await total.fill( '2821.41' );
			}

			const requestPromise = page.waitForRequest(
				( request ) =>
					request.method() === 'POST' &&
					request.url().includes( '/pwforms/v1/submissions' )
			);
			await page.getByRole( 'button', { name: 'Send' } ).click();
			const request = await requestPromise;
			const body = request.postDataJSON();
			expect( body.values.final_total ).toBe( '2821.41' );
			expect( body.values.dependent ).toBe( '2821.41' );
			expect( body.touched_fields.includes( 'final_total' ) ).toBe(
				touched
			);
			await expect
				.poll( async () => {
					const submissions = await requestUtils.rest( {
						path: '/wp/v2/pwforms_submission',
						params: {
							context: 'edit',
							per_page: 10,
							status: 'publish',
						},
					} );
					return submissions.filter(
						( submission ) =>
							submission.meta._pwforms_form_id === form.id
					).length;
				} )
				.toBe( touched ? 2 : 1 );
		}

		const submissions = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'publish' },
		} );
		const stored = submissions.filter(
			( submission ) => submission.meta._pwforms_form_id === form.id
		);
		expect( stored ).toHaveLength( 2 );
		for ( const submission of stored ) {
			expect( submission.meta._pwforms_payload.final_total ).toBe(
				'2821.41'
			);
			expect( submission.meta._pwforms_payload.dependent ).toBe(
				'2821.41'
			);
			expect( submission.meta._pwforms_action_results ).toHaveLength( 1 );
			expect(
				submission.meta._pwforms_action_results[ 0 ]
			).toMatchObject( {
				type: 'email',
				success: true,
			} );
		}
		const captures = await requestUtils.rest( {
			path: '/pwforms-test/v1/captures',
		} );
		expect( captures.mail ).toHaveLength( 2 );
	} );
} );
