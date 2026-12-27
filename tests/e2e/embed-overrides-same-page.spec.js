/**
 * PressWOW Forms — TWO embeds of the SAME form on ONE page (WX-3 edge).
 *
 * The known-unverified WX-3 edge: a single page carries TWO `pwforms/form`
 * embeds of the SAME form, each with a DIFFERENT per-embed override, and each
 * must resolve DISTINCTLY at submit time — proving the server keys the override
 * resolution off the immutable per-embed UUID, not document position or the
 * form ID alone.
 *
 * Setup (all from TRUSTED post content — REST authoring requires edit_post, the
 * same capability the block editor uses; the override VALUES are never read from
 * the request body):
 *   - Embed A: Override actions ON → recipient A / subject A.
 *   - Embed B: Override actions ON → recipient B / subject B.
 *
 * Submitting through each embed on the SAME rendered page must email the matching
 * recipient/subject. This is the gap EmbedSettingsResolverTest covers only at the
 * PHP unit level; here it is proven through the real frontend round-trip, where
 * both forms share one DOM and the controller echoes each embed's own
 * source_id + embed_id.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const TO_A = 'embed-a@example.org';
const SUBJECT_A = 'Embed A subject';
const TO_B = 'embed-b@example.org';
const SUBJECT_B = 'Embed B subject';
const EMBED_A = '51000000-0000-4000-8000-000000000001';
const EMBED_B = '51000000-0000-4000-8000-000000000002';
const ACTION_A = '52000000-0000-4000-8000-000000000001';
const ACTION_B = '52000000-0000-4000-8000-000000000002';

function emailAction( id, to, subject ) {
	return {
		id,
		type: 'email',
		requirement: '',
		settings: {
			to,
			subject,
			fromName: '',
			replyToField: '',
		},
	};
}

async function deleteAll( requestUtils, postType ) {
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

async function fetchMail( requestUtils ) {
	const captures = await requestUtils.rest( {
		path: '/pwforms-test/v1/captures',
	} );
	return captures.mail.map( ( m ) => ( {
		to: Array.isArray( m.to ) ? m.to : [ m.to ],
		subject: m.subject,
	} ) );
}

async function submitEmbedById( page, embedId, name ) {
	const form = page.locator( `form[data-pwforms-embed-id="${ embedId }"]` );
	await expect( form ).toBeVisible();
	await form.locator( 'input[name="name"]' ).fill( name );
	const [ response ] = await Promise.all( [
		page.waitForResponse(
			( res ) =>
				decodeURIComponent( res.url() ).includes(
					'/pwforms/v1/submissions'
				) && res.request().method() === 'POST'
		),
		form.getByRole( 'button', { name: 'Send' } ).click(),
	] );
	expect( response.ok() ).toBe( true );
	// The request must carry the embed's own immutable identity, proving the controller
	// disambiguates the two same-form embeds.
	const sent = response.request().postDataJSON();
	expect( sent.embed_id ).toBe( embedId );
	return response;
}

test.describe( 'PressWOW Forms two same-form embeds with distinct overrides (WX-3)', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await deleteAll( requestUtils, 'pwforms_form' );
		await deleteAll( requestUtils, 'pwforms_submission' );
		await requestUtils.deleteAllPages();
		await requestUtils
			.rest( { method: 'DELETE', path: '/pwforms-test/v1/captures' } )
			.catch( () => {} );
		await requestUtils
			.rest( {
				method: 'POST',
				path: '/pwforms-test/v1/reset-rate-limit',
			} )
			.catch( () => {} );
	} );

	test( 'two embeds of the same form on one page resolve their own override at submit', async ( {
		page,
		requestUtils,
	} ) => {
		// One published form, default admin action.
		const form = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/pwforms_form',
			params: {
				title: 'WX-3 Same-Page Form',
				status: 'publish',
				content:
					'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","validationRules":[{"id":"00000000-0000-4000-8000-000000000001","type":"required","parameters":{},"messageMode":"default","message":""}]} /-->' +
					'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
			},
		} );
		const formId = form.id;

		// One page with TWO embeds of the SAME form, each with its own override.
		// The override attributes live in TRUSTED post content; the server
		// re-reads them by immutable embed UUID, never from request-supplied
		// action settings or document position.
		const blockA = {
			formId,
			embedId: EMBED_A,
			overrideActions: true,
			actions: [ emailAction( ACTION_A, TO_A, SUBJECT_A ) ],
		};
		const blockB = {
			formId,
			embedId: EMBED_B,
			overrideActions: true,
			actions: [ emailAction( ACTION_B, TO_B, SUBJECT_B ) ],
		};
		const content =
			`<!-- wp:pwforms/form ${ JSON.stringify( blockA ) } /-->` +
			`<!-- wp:pwforms/form ${ JSON.stringify( blockB ) } /-->`;

		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'WX-3 Same-Page Landing',
			content,
		} );

		await page.goto( landing.link );

		// Both embeds render with their distinct immutable placement identities.
		await expect(
			page.locator( `form[data-pwforms-embed-id="${ EMBED_A }"]` )
		).toBeVisible();
		await expect(
			page.locator( `form[data-pwforms-embed-id="${ EMBED_B }"]` )
		).toBeVisible();
		await expect( page.locator( 'form[data-pwforms-form]' ) ).toHaveCount(
			2
		);

		// Repeated embeds must not duplicate their field-error IDs. Each input is
		// described by the error node in its own form instance only.
		const renderedForms = page.locator( 'form[data-pwforms-form]' );
		const firstInput = renderedForms
			.nth( 0 )
			.locator( 'input[name="name"]' );
		const secondInput = renderedForms
			.nth( 1 )
			.locator( 'input[name="name"]' );
		const firstError = renderedForms
			.nth( 0 )
			.locator( '[data-pwforms-error-for="name"]' );
		const secondError = renderedForms
			.nth( 1 )
			.locator( '[data-pwforms-error-for="name"]' );
		const firstErrorId = await firstError.getAttribute( 'id' );
		const secondErrorId = await secondError.getAttribute( 'id' );
		expect( firstErrorId ).toBeTruthy();
		expect( secondErrorId ).toBeTruthy();
		expect( firstErrorId ).not.toBe( secondErrorId );
		await expect( firstInput ).toHaveAttribute(
			'aria-describedby',
			firstErrorId
		);
		await expect( secondInput ).toHaveAttribute(
			'aria-describedby',
			secondErrorId
		);

		// Submit through embed A then embed B.
		await submitEmbedById( page, EMBED_A, 'Ada Zero' );
		await submitEmbedById( page, EMBED_B, 'Babbage One' );

		/* ---- Each embed emailed its OWN overridden recipient/subject ---- */
		await expect
			.poll( async () => ( await fetchMail( requestUtils ) ).length )
			.toBe( 2 );
		const mails = await fetchMail( requestUtils );

		const mailA = mails.find( ( m ) => m.to.includes( TO_A ) );
		expect( mailA, 'embed A emailed recipient A' ).toBeTruthy();
		expect( mailA.subject ).toBe( SUBJECT_A );

		const mailB = mails.find( ( m ) => m.to.includes( TO_B ) );
		expect( mailB, 'embed B emailed recipient B' ).toBeTruthy();
		expect( mailB.subject ).toBe( SUBJECT_B );

		// Neither embed leaked the other's recipient (distinct resolution).
		expect( mailA.to ).not.toContain( TO_B );
		expect( mailB.to ).not.toContain( TO_A );

		/* ---- Two distinct stored submissions ---- */
		const subs = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'publish' },
		} );
		expect( subs ).toHaveLength( 2 );
		const names = subs.map( ( s ) => s.meta._pwforms_payload.name ).sort();
		expect( names ).toEqual( [ 'Ada Zero', 'Babbage One' ] );
	} );
} );
