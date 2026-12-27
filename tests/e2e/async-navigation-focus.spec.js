/**
 * Browser regression for focus across asynchronous multi-page transitions.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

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

const CONTENT =
	'<!-- wp:pwforms/page {"pageIndex":0} -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- wp:pwforms/button {"text":"Reset","action":"reset"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->' +
	'<!-- wp:pwforms/page {"pageIndex":1} -->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Back","action":"previous"} /--><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->';

const HEADING_CONTENT =
	'<!-- wp:pwforms/page {"pageIndex":0} -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->' +
	'<!-- wp:pwforms/page {"pageIndex":1} -->' +
	'<!-- wp:core/heading {"level":2,"anchor":"review-anchor"} --><h2 class="wp-block-heading" id="review-anchor">Review details</h2><!-- /wp:core/heading -->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Back","action":"previous"} /--><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->';

const COLLAPSED_ROUTE_CONTENT =
	'<!-- wp:pwforms/page {"pageIndex":0} -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"gate","label":"Gate"} /-->' +
	'<!-- /wp:pwforms/page -->' +
	'<!-- wp:pwforms/page {"pageIndex":1,"visibilityCondition":"=isEmpty(%gate%)"} -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"second","label":"Second"} /-->' +
	'<!-- /wp:pwforms/page -->' +
	'<!-- wp:pwforms/page {"pageIndex":2,"visibilityCondition":"=isEmpty(%gate%)"} -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"third","label":"Third"} /-->' +
	'<!-- /wp:pwforms/page -->';

test.describe( 'async navigation focus', () => {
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

	test( 'keeps focus in the form while pending and on an empty destination page', async ( {
		page,
		requestUtils,
	} ) => {
		const formPost = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Async focus form',
			content: CONTENT,
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Async focus landing',
			content: `<!-- wp:pwforms/form {"formId":${ formPost.id }} /--><!-- wp:pwforms/form {"formId":${ formPost.id }} /-->`,
		} );

		await page.goto( landing.link );
		const forms = page.locator( '[data-pwforms-form]' );
		const form = forms.nth( 0 );
		const sibling = forms.nth( 1 );
		const firstPage = form.locator( '.pwforms-page[data-page-index="0"]' );
		const secondPage = form.locator( '.pwforms-page[data-page-index="1"]' );
		const next = firstPage.getByRole( 'button', { name: 'Next' } );
		const reset = firstPage.getByRole( 'button', { name: 'Reset' } );
		await firstPage.getByLabel( 'Name' ).fill( 'Ada' );
		await sibling.getByLabel( 'Name' ).fill( 'Grace' );

		let releaseCreate;
		const responsesEndpoint =
			/\/pwforms\/v1\/responses(?:\/|\?|$)|pwforms%2Fv1%2Fresponses/i;
		await page.route( responsesEndpoint, async ( route ) => {
			const url = new URL( route.request().url() );
			const restRoute = url.searchParams.get( 'rest_route' );
			if (
				route.request().method() !== 'POST' ||
				( restRoute !== '/pwforms/v1/responses' &&
					! url.pathname.endsWith( '/wp-json/pwforms/v1/responses' ) )
			) {
				await route.continue();
				return;
			}
			await new Promise( ( resolve ) => {
				releaseCreate = resolve;
			} );
			await route.continue();
		} );

		await next.focus();
		await next.click();
		await expect.poll( () => typeof releaseCreate ).toBe( 'function' );
		await expect( form ).toHaveAttribute( 'aria-busy', 'true' );
		await expect( next ).toBeDisabled();
		await expect( reset ).toBeDisabled();
		await reset.click( { force: true } );
		await expect( firstPage.getByLabel( 'Name' ) ).toHaveValue( 'Ada' );
		await expect( sibling.getByLabel( 'Name' ) ).toHaveValue( 'Grace' );
		await expect( sibling ).not.toHaveAttribute( 'aria-busy', 'true' );
		await expect(
			sibling.locator( '.pwforms-page[data-page-index="0"]' )
		).toBeVisible();
		expect(
			await form.evaluate( ( formNode ) => {
				const active = formNode.ownerDocument.activeElement;
				return {
					insideForm: formNode.contains( active ),
					tag: active?.tagName,
				};
			} )
		).toEqual( { insideForm: true, tag: expect.any( String ) } );

		releaseCreate();
		await expect( secondPage ).toBeVisible();
		await expect( firstPage ).toBeHidden();
		await expect( form ).toHaveAttribute( 'aria-busy', 'false' );
		await expect( form.locator( '[data-pwforms-progress]' ) ).toHaveText(
			'Step 2 of 2'
		);
		await expect( secondPage ).toBeFocused();
		await expect( secondPage ).toHaveAttribute( 'role', 'group' );
		await expect( secondPage ).toHaveAttribute( 'tabindex', '-1' );
		await expect( secondPage ).toHaveAccessibleName( /Step 2 of 2/i );
		await expect( sibling.getByLabel( 'Name' ) ).toHaveValue( 'Grace' );
		await page.unroute( responsesEndpoint );
	} );

	test( 'restores the activating Next control after navigation fails', async ( {
		page,
		requestUtils,
	} ) => {
		const formPost = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Async failure focus form',
			content: CONTENT,
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Async failure focus landing',
			content: `<!-- wp:pwforms/form {"formId":${ formPost.id }} /-->`,
		} );

		await page.goto( landing.link );
		const form = page.locator( '[data-pwforms-form]' );
		const next = form.getByRole( 'button', { name: 'Next' } );
		const responsesEndpoint =
			/\/pwforms\/v1\/responses(?:\/|\?|$)|pwforms%2Fv1%2Fresponses/i;
		await page.route( responsesEndpoint, async ( route ) => {
			if ( route.request().method() === 'POST' ) {
				await route.abort( 'failed' );
				return;
			}
			await route.continue();
		} );

		await form.getByLabel( 'Name' ).fill( 'Ada' );
		await next.focus();
		await next.click();
		await expect(
			form.locator(
				'[data-pwforms-status-message][role="alert"]:not(:empty)'
			)
		).toBeVisible();
		await expect( form ).toHaveAttribute( 'aria-busy', 'false' );
		await expect( next ).toBeEnabled();
		await expect( next ).toBeFocused();
		await expect( form.getByLabel( 'Name' ) ).toHaveValue( 'Ada' );
		await page.unroute( responsesEndpoint );
	} );

	test( 'isolates managed heading relationships after two embeds navigate', async ( {
		page,
		requestUtils,
	} ) => {
		const formPost = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Managed heading focus form',
			content: HEADING_CONTENT,
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Managed heading focus landing',
			content: `<!-- wp:pwforms/form {"formId":${ formPost.id }} /--><!-- wp:pwforms/form {"formId":${ formPost.id }} /-->`,
		} );

		await page.goto( landing.link );
		const forms = page.locator( '[data-pwforms-form]' );
		await expect( forms ).toHaveCount( 2 );
		for ( let index = 0; index < 2; index++ ) {
			const form = forms.nth( index );
			await form.getByLabel( 'Name' ).fill( `Person ${ index + 1 }` );
			await form.getByRole( 'button', { name: 'Next' } ).click();
			await expect(
				form.locator( '.pwforms-page[data-page-index="1"]' )
			).toBeVisible();
			await expect(
				form.getByRole( 'heading', { name: 'Review details' } )
			).toBeFocused();
		}

		const relationships = await forms.evaluateAll( ( formNodes ) =>
			formNodes.map( ( formNode ) => {
				const destination = formNode.querySelector(
					'.pwforms-page[data-page-index="1"]'
				);
				const reference = destination.getAttribute( 'aria-labelledby' );
				const heading = destination.querySelector( 'h2' );
				const labelTarget = reference
					? formNode.querySelector( `#${ reference }` )
					: null;
				return {
					reference,
					resolvesInsideForm: Boolean( labelTarget ),
					usesDedicatedLabelTarget: Boolean(
						labelTarget?.hasAttribute(
							'data-pwforms-page-heading-label'
						)
					),
					authoredAnchor: heading?.id,
					name: labelTarget?.textContent || '',
				};
			} )
		);
		expect( relationships[ 0 ].reference ).not.toBe(
			relationships[ 1 ].reference
		);
		expect( relationships ).toEqual( [
			expect.objectContaining( {
				resolvesInsideForm: true,
				usesDedicatedLabelTarget: true,
				authoredAnchor: 'review-anchor',
				name: 'Review details',
			} ),
			expect.objectContaining( {
				resolvesInsideForm: true,
				usesDedicatedLabelTarget: true,
				authoredAnchor: 'review-anchor',
				name: 'Review details',
			} ),
		] );
	} );

	test( 'renames the active page when conditional routing collapses to one step', async ( {
		page,
		requestUtils,
	} ) => {
		const formPost = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Collapsed route focus form',
			content: COLLAPSED_ROUTE_CONTENT,
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Collapsed route focus landing',
			content: `<!-- wp:pwforms/form {"formId":${ formPost.id }} /-->`,
		} );

		await page.goto( landing.link );
		const form = page.locator( '[data-pwforms-form]' );
		const activePage = form.locator(
			'.pwforms-page[data-pwforms-nav-active="true"]'
		);
		await expect( activePage ).toHaveAccessibleName( 'Step 1 of 3' );
		await expect( form.locator( '[data-pwforms-progress]' ) ).toHaveText(
			'Step 1 of 3'
		);

		await form.getByLabel( 'Gate' ).fill( 'collapse' );
		await expect( activePage ).toHaveAccessibleName( 'Step 1 of 1' );
		await expect( form.locator( '[data-pwforms-progress]' ) ).toBeHidden();
		await expect( activePage ).toHaveAttribute( 'role', 'group' );
	} );
} );
