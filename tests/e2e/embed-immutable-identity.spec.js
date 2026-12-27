/**
 * Immutable embed placement identity regressions.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const EMBED_A = '10000000-0000-4000-8000-000000000001';
const EMBED_B = '10000000-0000-4000-8000-000000000002';
const ACTION_A = '20000000-0000-4000-8000-000000000001';
const ACTION_B = '20000000-0000-4000-8000-000000000002';
const TO_A = 'immutable-embed-a@example.org';
const TO_B = 'immutable-embed-b@example.org';
const SUBJECT_A = 'Immutable embed A';
const SUBJECT_B = 'Immutable embed B';

const emailAction = ( id, to, subject ) => ( {
	id,
	type: 'email',
	requirement: '',
	settings: {
		to,
		subject,
		fromName: '',
		replyToField: '',
	},
} );

const embedMarkup = ( attributes ) =>
	`<!-- wp:pwforms/form ${ JSON.stringify( attributes ) } /-->`;

async function resetFixture( requestUtils ) {
	await requestUtils.activatePlugin( 'presswow-forms' );
	await requestUtils.deleteAllPages();
	for ( const postType of [ 'pwforms_form', 'pwforms_submission' ] ) {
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
	await requestUtils
		.rest( { method: 'DELETE', path: '/pwforms-test/v1/captures' } )
		.catch( () => {} );
	await requestUtils
		.rest( { method: 'POST', path: '/pwforms-test/v1/reset-rate-limit' } )
		.catch( () => {} );
}

test.describe( 'immutable reusable-form embed identity', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await resetFixture( requestUtils );
	} );

	test( 'a stale A,B page still executes A after the host is reordered B,A', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/pwforms_form',
			params: {
				status: 'publish',
				title: 'Immutable embed form',
				content:
					'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","validationRules":[{"id":"30000000-0000-4000-8000-000000000001","type":"required","parameters":{},"messageMode":"default","message":""}]} /-->' +
					'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
			},
		} );

		const blockA = {
			formId: form.id,
			embedId: EMBED_A,
			overrideActions: true,
			actions: [ emailAction( ACTION_A, TO_A, SUBJECT_A ) ],
		};
		const blockB = {
			formId: form.id,
			embedId: EMBED_B,
			overrideActions: true,
			actions: [ emailAction( ACTION_B, TO_B, SUBJECT_B ) ],
		};
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Immutable embed host',
			content: embedMarkup( blockA ) + embedMarkup( blockB ),
		} );

		await page.goto( landing.link );
		const staleA = page.locator(
			`form[data-pwforms-embed-id="${ EMBED_A }"]`
		);
		await expect( staleA ).toBeVisible();
		await expect(
			page.locator( `form[data-pwforms-embed-id="${ EMBED_B }"]` )
		).toBeVisible();
		await staleA.locator( 'input[name="name"]' ).fill( 'Stale A visitor' );

		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pages/${ landing.id }`,
			params: {
				content: embedMarkup( blockB ) + embedMarkup( blockA ),
			},
		} );

		const [ response ] = await Promise.all( [
			page.waitForResponse( ( candidate ) =>
				decodeURIComponent( candidate.url() ).includes(
					'/pwforms/v1/submissions'
				)
			),
			staleA.getByRole( 'button', { name: 'Send' } ).click(),
		] );
		expect( response.ok() ).toBe( true );
		expect( response.request().postDataJSON() ).toMatchObject( {
			source_id: landing.id,
			embed_id: EMBED_A,
		} );

		await expect
			.poll( async () => {
				const captures = await requestUtils.rest( {
					path: '/pwforms-test/v1/captures',
				} );
				return captures.mail.map( ( mail ) => ( {
					to: Array.isArray( mail.to ) ? mail.to : [ mail.to ],
					subject: mail.subject,
				} ) );
			} )
			.toEqual( [ { to: [ TO_A ], subject: SUBJECT_A } ] );

		const captures = await requestUtils.rest( {
			path: '/pwforms-test/v1/captures',
		} );
		expect(
			captures.mail.some( ( mail ) =>
				( Array.isArray( mail.to ) ? mail.to : [ mail.to ] ).includes(
					TO_B
				)
			)
		).toBe( false );
	} );

	test( 'Gutenberg duplicates an embed as one atomic identity transaction', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/pwforms_form',
			params: {
				status: 'publish',
				title: 'Embed identity copy form',
				content:
					'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->' +
					'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
			},
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Embed identity copy host',
			content: embedMarkup( {
				formId: form.id,
				embedId: EMBED_A,
				overrideActions: true,
				actions: [ emailAction( ACTION_A, TO_A, SUBJECT_A ) ],
			} ),
		} );

		await admin.visitAdminPage(
			'post.php',
			`post=${ landing.id }&action=edit`
		);
		await page.waitForFunction( () =>
			Boolean( window.wp?.blocks?.getBlockType( 'pwforms/form' ) )
		);
		const welcome = page.getByText( 'Welcome to the editor', {
			exact: true,
		} );
		if ( await welcome.isVisible() ) {
			await page.keyboard.press( 'Escape' );
		}

		await page.getByRole( 'button', { name: 'Document Overview' } ).click();
		const menus = page.locator( '.block-editor-list-view-block__menu' );
		await expect( menus ).toHaveCount( 1 );
		await menus.first().click();
		await page.getByRole( 'menuitem', { name: 'Duplicate' } ).click();

		const identitySnapshot = () =>
			window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.filter( ( block ) => block.name === 'pwforms/form' )
				.map( ( block ) => ( {
					clientId: block.clientId,
					embedId: block.attributes.embedId || '',
					actionIds: ( block.attributes.actions || [] ).map(
						( action ) => action.id
					),
				} ) );
		await page.waitForFunction( () => {
			const embeds = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.filter( ( block ) => block.name === 'pwforms/form' );
			return (
				embeds.length === 2 &&
				embeds.every( ( block ) => block.attributes.embedId ) &&
				new Set( embeds.map( ( block ) => block.attributes.embedId ) )
					.size === 2
			);
		} );
		const duplicated = await page.evaluate( identitySnapshot );
		expect( duplicated ).toHaveLength( 2 );
		expect( duplicated[ 0 ].embedId ).toBe( EMBED_A );
		expect( duplicated[ 1 ].embedId ).not.toBe( EMBED_A );
		expect( duplicated[ 0 ].actionIds ).toEqual( [ ACTION_A ] );
		expect( duplicated[ 1 ].actionIds ).toHaveLength( 1 );
		expect( duplicated[ 1 ].actionIds[ 0 ] ).not.toBe( ACTION_A );

		await page.getByRole( 'button', { name: 'Undo' } ).click();
		await page.waitForFunction(
			() =>
				window.wp.data
					.select( 'core/block-editor' )
					.getBlocks()
					.filter( ( block ) => block.name === 'pwforms/form' )
					.length === 1
		);
		await page.getByRole( 'button', { name: 'Redo' } ).click();
		await page.waitForFunction( () => {
			const embeds = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.filter( ( block ) => block.name === 'pwforms/form' );
			return (
				embeds.length === 2 &&
				new Set( embeds.map( ( block ) => block.attributes.embedId ) )
					.size === 2
			);
		} );
		const redone = await page.evaluate( identitySnapshot );
		expect( redone.map( ( block ) => block.embedId ) ).toEqual(
			duplicated.map( ( block ) => block.embedId )
		);

		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect(
			page
				.locator( '.components-snackbar__content' )
				.getByText( 'Page updated.' )
		).toBeVisible();
		await page.reload();
		await page.waitForFunction( () =>
			Boolean( window.wp?.data?.select( 'core/block-editor' ) )
		);
		const reloaded = await page.evaluate( identitySnapshot );
		expect( reloaded.map( ( block ) => block.embedId ) ).toEqual(
			duplicated.map( ( block ) => block.embedId )
		);
	} );
} );
