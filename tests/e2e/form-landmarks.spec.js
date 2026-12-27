/*
 * Frontend form-landmark accessibility regressions.
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

async function deleteAllForms( requestUtils ) {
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
}

async function publishForm( requestUtils, title, fieldLabel ) {
	return requestUtils.createRecord( 'pwforms_form', {
		status: 'publish',
		title,
		content:
			`<!-- wp:pwforms/textfield ${ JSON.stringify( {
				label: fieldLabel,
			} ) } /-->` +
			'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
	} );
}

test.describe( 'PressWOW Forms frontend landmarks', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.deleteAllPages();
		await deleteAllForms( requestUtils );
	} );

	test( 'two saved forms are exposed as distinctly named form landmarks', async ( {
		page,
		requestUtils,
	} ) => {
		const contact = await publishForm(
			requestUtils,
			'Customer Contact',
			'Full name'
		);
		const quote = await publishForm(
			requestUtils,
			'Project Quote',
			'Work email'
		);
		const hostPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'Two Forms',
			content:
				`<!-- wp:pwforms/form {"formId":${ contact.id }} /-->` +
				`<!-- wp:pwforms/form {"formId":${ quote.id }} /-->`,
		} );

		await page.goto( hostPage.link );

		await expect(
			page.getByRole( 'form', { name: 'Customer Contact' } )
		).toHaveCount( 1 );
		await expect(
			page.getByRole( 'form', { name: 'Project Quote' } )
		).toHaveCount( 1 );
		await expect( page.getByRole( 'form' ) ).toHaveCount( 2 );
		await expect( page.locator( 'form[aria-labelledby]' ) ).toHaveCount(
			0
		);
	} );
} );
