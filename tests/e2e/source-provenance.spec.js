/**
 * Browser and REST regression for server-owned submission provenance.
 *
 * @package
 */

const crypto = require( 'crypto' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const {
	readRenderedGenerationAuthority,
} = require( './helpers/generation-authority' );

function sha256( value ) {
	return crypto.createHash( 'sha256' ).update( value ).digest( 'hex' );
}

const SOURCE_EMBED_ID = '93000000-0000-4000-8000-000000000001';
const MULTI_PAGE_EMBED_ID = '93000000-0000-4000-8000-000000000002';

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

test.describe( 'submission source provenance', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.deleteAllPages();
		await deleteRecords( requestUtils, 'pwforms_form' );
		await deleteRecords( requestUtils, 'pwforms_submission' );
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

	test( 'never promotes forged browser URLs into canonical page details', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Source provenance form',
			content:
				'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->' +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Canonical provenance landing',
			slug: 'canonical-provenance-landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id },"embedId":"${ SOURCE_EMBED_ID }"} /-->`,
		} );
		const canonical = new URL( landing.link ).toString();
		const forged =
			'https://attacker.example/forged/path?campaign=trusted#fragment';
		let forgedBrowserRequest = false;

		await page.route( /pwforms\/v1\/submissions/, async ( route ) => {
			const request = route.request();
			const body = request.postDataJSON();
			forgedBrowserRequest = true;
			await route.continue( {
				postData: JSON.stringify( { ...body, source_url: forged } ),
				headers: {
					...request.headers(),
					'content-type': 'application/json',
				},
			} );
		} );
		await page.goto( landing.link );
		const authority = await readRenderedGenerationAuthority( page );
		await page.getByLabel( 'Name' ).fill( 'Browser provenance proof' );
		await page.getByRole( 'button', { name: /submit|send/i } ).click();
		await expect.poll( () => forgedBrowserRequest ).toBe( true );

		const secondForged =
			'https://phish.example/admin-looking?source=official#proof';
		const mismatch = await requestUtils.createPage( {
			status: 'publish',
			title: 'Mismatched host',
			content: '<p>No matching form embed here.</p>',
		} );
		await expect(
			requestUtils.rest( {
				method: 'POST',
				path: '/pwforms/v1/submissions',
				data: {
					form_id: form.id,
					values: { name: 'REST mismatch proof' },
					source_url: secondForged,
					...authority,
					source_id: mismatch.id,
				},
			} )
		).rejects.toMatchObject( {
			code: 'pwforms_render_generation_conflict',
			data: { status: 409 },
		} );

		const submissions = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', status: 'publish', per_page: 10 },
		} );
		const browserRecord = submissions.find(
			( item ) =>
				item.meta?._pwforms_payload?.name === 'Browser provenance proof'
		);
		const mismatchRecord = submissions.find(
			( item ) =>
				item.meta?._pwforms_payload?.name === 'REST mismatch proof'
		);
		expect( browserRecord ).toBeTruthy();
		expect( mismatchRecord ).toBeUndefined();
		expect( browserRecord.meta._pwforms_source_url ).toBe( forged );
		expect( browserRecord.meta._pwforms_page_url ).toBe( canonical );
		expect( Number( browserRecord.meta._pwforms_source_id ) ).toBe(
			landing.id
		);
		expect( browserRecord.meta._pwforms_embed_key ).toBe(
			SOURCE_EMBED_ID
		);
		expect( browserRecord.meta._pwforms_page_title ).toBe(
			'Canonical provenance landing'
		);
		expect( browserRecord.content.raw ).toContain( canonical );
		expect( browserRecord.content.raw ).toContain(
			'Browser-reported URL (untrusted)'
		);
		expect( browserRecord.content.raw ).toContain( 'attacker.example' );
		expect( browserRecord.content.raw ).not.toContain(
			`href="${ forged }"`
		);
		const multiPageForm = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Multi-page provenance form',
			content:
				'<!-- wp:pwforms/page {"pageIndex":0} --><!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /--><!-- /wp:pwforms/page -->' +
				'<!-- wp:pwforms/page {"pageIndex":1} --><!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email"} /--><!-- /wp:pwforms/page -->',
		} );
		const multiPageLanding = await requestUtils.createPage( {
			status: 'publish',
			title: 'Canonical multi-page landing',
			slug: 'canonical-multi-page-landing',
			content: `<!-- wp:pwforms/form {"formId":${ multiPageForm.id },"embedId":"${ MULTI_PAGE_EMBED_ID }"} /-->`,
		} );
		const reportedMultiPage = `${ multiPageLanding.link }?utm_source=browser#form`;
		await page.goto( multiPageLanding.link );
		const multiPageAuthority =
			await readRenderedGenerationAuthority( page );
		const createdDraft = await requestUtils.rest( {
			method: 'POST',
			path: '/pwforms/v1/responses',
			data: {
				form_id: multiPageForm.id,
				source_url: reportedMultiPage,
				...multiPageAuthority,
			},
		} );
		const draft = await requestUtils.rest( {
			path: `/wp/v2/pwforms_submission/${ createdDraft.response_id }`,
			params: { context: 'edit' },
		} );
		expect( draft.status ).toBe( 'draft' );
		expect( draft.meta._pwforms_source_url ).toBe( reportedMultiPage );
		expect( draft.meta._pwforms_page_url ).toBe(
			new URL( multiPageLanding.link ).toString()
		);
		expect( Number( draft.meta._pwforms_source_id ) ).toBe(
			multiPageLanding.id
		);
		expect( draft.meta._pwforms_embed_key ).toBe( MULTI_PAGE_EMBED_ID );
		expect( draft.meta._pwforms_page_title ).toBe(
			'Canonical multi-page landing'
		);
	} );

	test( 'legacy embed without embedId still records page title and URL in submission and notification email', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Legacy Provenance E2E Form',
			meta: {
				_pwforms_recipient_email: 'provenance@example.org',
			},
			content:
				'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->' +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Legacy No-UUID Landing Page',
			slug: 'legacy-no-uuid-landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );
		const canonical = new URL( landing.link ).toString();

		await page.goto( landing.link );
		const authority = await readRenderedGenerationAuthority( page );
		expect( Number( authority.source_id ) ).toBe( landing.id );
		expect( authority.embed_id ).toBeUndefined();

		await page.getByLabel( 'Name' ).fill( 'Legacy E2E Visitor' );
		await Promise.all( [
			page.waitForResponse( ( response ) =>
				decodeURIComponent( response.url() ).includes(
					'/pwforms/v1/submissions'
				)
			),
			page.getByRole( 'button', { name: /submit|send/i } ).click(),
		] );

		const submissions = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', status: 'publish', per_page: 10 },
		} );
		const record = submissions.find(
			( item ) =>
				item.meta?._pwforms_payload?.name === 'Legacy E2E Visitor'
		);
		expect( record ).toBeTruthy();
		expect( Number( record.meta._pwforms_source_id ) ).toBe( landing.id );
		expect( record.meta._pwforms_embed_key ).toBe( '' );
		expect( record.meta._pwforms_page_title ).toBe(
			'Legacy No-UUID Landing Page'
		);
		expect( record.meta._pwforms_page_url ).toBe( canonical );

		await expect
			.poll( async () => {
				const captures = await requestUtils.rest( {
					path: '/pwforms-test/v1/captures',
				} );
				return captures.mail.length;
			} )
			.toBe( 1 );

		const captures = await requestUtils.rest( {
			path: '/pwforms-test/v1/captures',
		} );
		const mail = captures.mail[ 0 ];
		expect( mail.to ).toEqual( [ 'provenance@example.org' ] );
		expect( mail.text_fragment_sha256 ).toContain( sha256( 'Page Title:' ) );
		expect( mail.text_fragment_sha256 ).toContain(
			sha256( 'Legacy No-UUID Landing Page' )
		);
		expect( mail.text_fragment_sha256 ).toContain( sha256( 'Page URL:' ) );
		expect( mail.text_fragment_sha256 ).toContain( sha256( canonical ) );
	} );
} );
