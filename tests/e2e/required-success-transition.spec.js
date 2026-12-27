/**
 * Browser regression for successful required-field terminal transitions.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const REQUIRED_FORM =
	'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","validationRules":[{"id":"90000000-0000-4000-8000-000000000001","type":"required","parameters":{},"messageMode":"default","message":""}]} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->';

const REQUIRED_MULTI_PAGE_FORM =
	'<!-- wp:pwforms/page {"pageIndex":0} -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","validationRules":[{"id":"92000000-0000-4000-8000-000000000001","type":"required","parameters":{},"messageMode":"default","message":""}]} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->' +
	'<!-- wp:pwforms/page {"pageIndex":1} -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"message","label":"Message"} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->';

async function deleteRecords( requestUtils, type ) {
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

test.describe( 'required-field success transition', () => {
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
	} );

	test( 'finishes required submissions once per repeated embed', async ( {
		page,
		requestUtils,
	} ) => {
		const formPost = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Required success form',
			content: REQUIRED_FORM,
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Required success landing',
			content:
				`<!-- wp:pwforms/form {"formId":${ formPost.id },"embedId":"91000000-0000-4000-8000-000000000001"} /-->` +
				`<!-- wp:pwforms/form {"formId":${ formPost.id },"embedId":"91000000-0000-4000-8000-000000000002"} /-->`,
		} );

		await page.goto( landing.link );
		const forms = page.locator( '[data-pwforms-form]' );
		await expect( forms ).toHaveCount( 2 );
		const first = forms.nth( 0 );
		const second = forms.nth( 1 );
		await first.getByLabel( 'Name' ).fill( 'First visitor' );
		await second.getByLabel( 'Name' ).fill( 'Second visitor' );

		for ( const [ form, sibling ] of [
			[ first, second ],
			[ second, first ],
		] ) {
			const input = form.getByLabel( 'Name' );
			const siblingValue = await sibling
				.getByLabel( 'Name' )
				.inputValue();
			const inputId = await input.getAttribute( 'id' );
			await page.evaluate( ( id ) => {
				window.location.hash = id;
			}, inputId );

			const responsePromise = page.waitForResponse(
				( response ) =>
					response.request().method() === 'POST' &&
					/\/pwforms\/v1\/submissions(?:\/|\?|$)|pwforms%2Fv1%2Fsubmissions/i.test(
						response.url()
					)
			);
			await form.getByRole( 'button', { name: 'Send' } ).click();
			const response = await responsePromise;
			expect( response.status() ).toBe( 200 );

			await expect( form ).toHaveAttribute( 'aria-busy', 'false' );
			await expect(
				form.getByRole( 'button', { name: 'Send' } )
			).toBeEnabled();
			await expect( input ).toHaveValue( '' );
			const status = form.locator( '[data-pwforms-message]' );
			await expect( status ).toHaveAttribute( 'role', 'status' );
			await expect( status ).toContainText( /submission was sent/i );
			await expect( status ).toBeFocused();
			await expect( sibling.getByLabel( 'Name' ) ).toHaveValue(
				siblingValue
			);
		}
	} );

	test( 'uses ordinary inline confirmation after multi-page completion', async ( {
		page,
		requestUtils,
	} ) => {
		const formPost = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Required multi-page confirmation form',
			content: REQUIRED_MULTI_PAGE_FORM,
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Required multi-page confirmation landing',
			content: `<!-- wp:pwforms/form {"formId":${ formPost.id },"embedId":"93000000-0000-4000-8000-000000000001"} /-->`,
		} );

		await page.goto( landing.link );
		const form = page.locator( '[data-pwforms-form]' );
		await form.getByLabel( 'Name' ).fill( 'Ada' );
		await form.getByRole( 'button', { name: 'Next' } ).click();
		await expect(
			form.locator( '.pwforms-page[data-page-index="1"]' )
		).toBeVisible();
		await form.getByLabel( 'Message' ).fill( 'Complete me' );

		await page.route(
			/\/pwforms\/v1\/responses\/\d+\/complete(?:\/|\?|$)|pwforms%2Fv1%2Fresponses%2F\d+%2Fcomplete/i,
			async ( route ) => {
				await route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( {
						success: true,
						redirect_url: '',
						confirmation: { redirect_url: '' },
					} ),
				} );
			}
		);
		await form.getByRole( 'button', { name: 'Send' } ).click();

		await expect( form ).toHaveAttribute( 'aria-busy', 'false' );
		await expect(
			form.getByRole( 'button', { name: 'Send' } )
		).toBeEnabled();
		await expect(
			form.getByRole( 'button', { name: 'Send' } )
		).not.toHaveClass( /is-busy/ );
		await expect( form.locator( '.pwforms-form__content' ) ).toBeVisible();
		await expect( form.locator( '[data-pwforms-message]' ) ).toHaveClass(
			/is-success/
		);
	} );
} );
