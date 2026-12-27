/** PressWOW Forms Polylang integration tests. */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const LANGUAGES = [
	{ slug: 'en', locale: 'en_US', name: 'English', flag_code: 'us' },
	{ slug: 'de', locale: 'de_DE', name: 'Deutsch', flag_code: 'de' },
];

async function setTranslations( requestUtils, translations ) {
	return requestUtils.rest( {
		method: 'POST',
		path: '/pwforms-test/v1/polylang/translations',
		data: { translations },
	} );
}

test.describe( 'PressWOW Forms Polylang integration', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.rest( {
			method: 'POST',
			path: '/pwforms-test/v1/plugins/activate',
			data: { plugin: 'polylang/polylang.php' },
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/pwforms-test/v1/polylang/languages',
			data: { languages: LANGUAGES },
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/pwforms-test/v1/polylang/flush-rewrites',
		} );
	} );

	test( 'resolves the embedded form and picker to the host post language', async ( {
		page,
		requestUtils,
	} ) => {
		const english = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'English contact form',
			content:
				'<!-- wp:pwforms/textfield {"label":"English name","fieldKey":"name"} /-->',
		} );
		const german = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Deutsches Kontaktformular',
			content:
				'<!-- wp:pwforms/textfield {"label":"Deutscher Name","fieldKey":"name"} /-->',
		} );
		await setTranslations( requestUtils, {
			en: english.id,
			de: german.id,
		} );

		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Deutsche Formularseite',
			content: `<!-- wp:pwforms/form {"formId":${ english.id }} /-->`,
		} );
		await setTranslations( requestUtils, { de: landing.id } );

		const picker = await requestUtils.rest( {
			path: '/pwforms/v1/forms',
			params: {
				context_post_id: landing.id,
				selected_form_id: english.id,
			},
		} );
		expect( picker ).toEqual(
			expect.arrayContaining( [
				expect.objectContaining( { id: german.id } ),
			] )
		);

		const response = await page.goto( `/?page_id=${ landing.id }&lang=de` );
		expect( response ).not.toBeNull();
		expect( response.status() ).toBe( 200 );
		await expect( page.getByText( 'Deutscher Name' ) ).toBeVisible();
		await expect( page.getByText( 'English name' ) ).toHaveCount( 0 );
	} );
} );
