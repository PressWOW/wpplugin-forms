/**
 * PressWOW Forms single-page submission, provenance, and spam-protection E2E suite.
 *
 * @package
 */

const crypto = require( 'crypto' );
const { test, expect, withAnonymousPage } = require( './helpers/test-fixture' );
const {
	openSettingsModal,
	waitForFormsEditorReady,
} = require( './helpers/editor' );
const {
	buttonsMarkup,
	embedMarkup,
	fieldMarkup,
	getCaptures,
	getSubmissions,
	pageMarkup,
	seedForm,
	seedFormAndPage,
	seedLandingPage,
	uuid,
	validationRule,
} = require( './helpers/fixtures' );
const {
	readRenderedGenerationAuthority,
} = require( './helpers/generation-authority' );

const sha256 = ( v ) =>
	crypto.createHash( 'sha256' ).update( v ).digest( 'hex' );
const txt = ( fieldKey, label, extra = {} ) =>
	fieldMarkup( 'textfield', { fieldKey, label, ...extra } );
const req = ( id ) => [ validationRule( uuid( id ), 'required' ) ];
const btns = ( items ) =>
	buttonsMarkup( items.map( ( [ text, action ] ) => ( { text, action } ) ) );
const SEND_BTN = btns( [ [ 'Send', 'submit' ] ] );
const emailAction = ( id, to, subject = 'New submission' ) => ( {
	id,
	type: 'email',
	requirement: '',
	settings: { to, subject, fromName: '', replyToField: '' },
} );
const published = ( r ) => getSubmissions( r, { status: 'publish' } );
const field = ( root, name ) => root.locator( `[name="${ name }"]` );
const btn = ( root, name ) => root.getByRole( 'button', { name } );
const isSubPost = ( res ) =>
	decodeURIComponent( res.url() ).includes( '/pwforms/v1/submissions' ) &&
	res.request().method() === 'POST';

async function triggerDialog( page, target, accept ) {
	const done = new Promise( ( resolve ) => {
		page.once( 'dialog', async ( dialog ) => {
			expect( dialog.message() ).not.toBe( '' );
			await ( accept ? dialog.accept() : dialog.dismiss() );
			resolve();
		} );
	} );
	await target.click();
	await done;
}

async function assertRequiredCheckboxFlow( page, landingLink, thanksLink ) {
	await page.goto( landingLink );
	const consent = page.getByRole( 'checkbox', { name: 'Consent' } );
	const error = page.locator( '[data-pwforms-error-for="consent"]' );
	await expect( consent ).toHaveValue( 'yes' );
	await btn( page, 'Send' ).click();
	await expect( error ).toBeVisible();
	await expect( error ).not.toHaveText( '' );
	await consent.check();
	await expect( error ).toBeHidden();
	await Promise.all( [
		page.waitForURL( thanksLink ),
		btn( page, 'Send' ).click(),
	] );
}

function expectProvenance( meta, expected ) {
	expect( Number( meta._pwforms_source_id ) ).toBe( expected.sourceId );
	expect( meta ).toMatchObject( {
		_pwforms_page_url: expected.pageUrl,
		_pwforms_embed_key: expected.embedKey,
		_pwforms_page_title: expected.pageTitle,
		...( expected.sourceUrl !== undefined
			? { _pwforms_source_url: expected.sourceUrl }
			: {} ),
	} );
}

test.describe( 'PressWOW Forms single-page submission', () => {
	test( 'authors a form in Gutenberg, configures its email action and redirect, and submits end to end', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const recipient = 'single-page-target@example.org';
		const subject = 'Single page authored subject';
		const thanks = await seedLandingPage( requestUtils, {
			title: 'Single Page Functional Thanks',
			content: '<p>Single-page functional flow complete.</p>',
		} );

		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Single Page Functional Form',
		} );
		await waitForFormsEditorReady( page );
		await page.evaluate( () => {
			const { createBlock: b } = window.wp.blocks;
			window.wp.data.dispatch( 'core/block-editor' ).resetBlocks( [
				b( 'pwforms/textfield', { label: 'Name', inputType: 'text' } ),
				b( 'pwforms/textfield', {
					label: 'Email',
					inputType: 'email',
				} ),
				b( 'pwforms/buttons', {}, [
					b( 'pwforms/button', { text: 'Send', action: 'submit' } ),
				] ),
			] );
		} );

		const { modal } = await openSettingsModal( page, editor );
		await modal.getByRole( 'tab', { name: 'Actions' } ).click();
		const card = modal.locator( '.pwforms-actions__card' ).first();
		await expect( card ).toBeVisible();
		await card
			.getByRole( 'textbox', { name: 'Recipient email', exact: true } )
			.fill( recipient );
		await card
			.getByRole( 'textbox', { name: 'Subject', exact: true } )
			.fill( subject );

		await modal.getByRole( 'tab', { name: 'Confirmation' } ).click();
		const redirectInput = modal
			.locator( '.pwforms-settings-modal__detail' )
			.locator(
				'.block-editor-url-input input, .pwforms-settings__redirect-url input, input[role="combobox"]'
			)
			.first();
		await expect( redirectInput ).toBeVisible();
		await redirectInput.fill( thanks.link );
		await modal.getByRole( 'tab', { name: 'General' } ).click();
		await modal.getByRole( 'tab', { name: 'Confirmation' } ).click();
		await expect( redirectInput ).toHaveValue( thanks.link );

		await btn( modal, 'Close' ).click();
		await page.waitForFunction( () =>
			window.wp.data.select( 'core/editor' ).isEditedPostDirty()
		);
		await editor.saveDraft();

		const formId = Number(
			new URL( page.url() ).searchParams.get( 'post' )
		);
		const saved = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ formId }`,
			params: { context: 'edit' },
		} );
		expect( saved.meta._pwforms_actions[ 0 ] ).toMatchObject( {
			type: 'email',
			settings: { to: recipient, subject },
		} );
		expect( saved.meta._pwforms_redirect_url ).toBe( thanks.link );

		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ formId }`,
			data: { status: 'publish' },
		} );
		const landing = await seedLandingPage( requestUtils, {
			title: 'Single Page Functional Landing',
			formId,
		} );

		await page.goto( landing.link );
		await field( page, 'name' ).fill( 'Ada Lovelace' );
		await field( page, 'email' ).fill( 'ada@example.org' );

		let submitPayload = null;
		const resPromise = page.waitForResponse( isSubPost ).then( async ( res ) => {
			expect( res.ok() ).toBe( true );
			submitPayload = await res.json().catch( () => null );
		} );
		await Promise.all( [
			resPromise,
			page.waitForURL( thanks.link ),
			btn( page, 'Send' ).click(),
		] );
		if ( submitPayload ) {
			expect( submitPayload ).toMatchObject( {
				success: true,
				confirmation: { redirect_url: thanks.link },
			} );
		}
		await expect( page.locator( 'body' ) ).toContainText(
			'Single-page functional flow complete.'
		);

		const { mail } = await getCaptures( requestUtils );
		expect(
			mail.flatMap( ( m ) => ( Array.isArray( m.to ) ? m.to : [ m.to ] ) )
		).toContain( recipient );
		expect( mail.find( ( m ) => m.subject === subject ) ).toBeTruthy();

		const [ sub ] = await published( requestUtils );
		expect( sub.meta._pwforms_payload ).toMatchObject( {
			name: 'Ada Lovelace',
			email: 'ada@example.org',
		} );
		expect( sub.meta._pwforms_action_results[ 0 ] ).toMatchObject( {
			type: 'email',
			success: true,
		} );
	} );

	test( 'completes inline when no redirect URL is set, focuses status, and honours stylesheet tokens', async ( {
		page,
		requestUtils,
	} ) => {
		const { form, landing } = await seedFormAndPage( requestUtils, {
			title: 'Inline Submission Form',
			content:
				txt( 'name', 'Name' ) +
				fieldMarkup( 'textarea', {
					fieldKey: 'message',
					label: 'Message',
				} ) +
				SEND_BTN,
			meta: {
				_pwforms_redirect_url: '',
				_pwforms_actions: [
					emailAction(
						uuid( 101 ),
						'editor@example.org',
						'Inline E2E Submission'
					),
				],
			},
		} );

		await page.goto( landing.link );
		// Verify frontend stylesheet and CSS custom property override surface.
		expect(
			await page.evaluate( () =>
				Array.from(
					document.querySelectorAll( 'link[rel="stylesheet"]' )
				).some( ( l ) =>
					l.href.includes( 'build/frontend/style-index.css' )
				)
			)
		).toBe( true );
		const control = page.locator( '.pwforms-field__control' ).first();
		expect(
			await control.evaluate(
				( n ) => window.getComputedStyle( n ).borderTopLeftRadius
			)
		).not.toBe( '0px' );
		await page.evaluate( () => {
			const s = document.createElement( 'style' );
			s.textContent = '.pwforms-form{--pwforms-control-radius:0px}';
			document.head.appendChild( s );
		} );
		await expect
			.poll( () =>
				control.evaluate(
					( n ) => window.getComputedStyle( n ).borderTopLeftRadius
				)
			)
			.toBe( '0px' );

		const formEl = page.locator( '[data-pwforms-form]' );
		await field( page, 'name' ).fill( 'Ada Lovelace' );
		await field( page, 'message' ).fill( 'Hello from Playwright.' );
		const beforeUrl = page.url();

		const [ res ] = await Promise.all( [
			page.waitForResponse( isSubPost ),
			btn( page, 'Send' ).click(),
		] );
		expect( res.status() ).toBe( 200 );
		expect( await res.json() ).toMatchObject( {
			success: true,
			confirmation: { redirect_url: '' },
		} );
		expect( page.url() ).toBe( beforeUrl );

		const status = formEl.locator( '[data-pwforms-message]' );
		await expect( status ).toHaveClass( /is-success/ );
		await expect( status ).toBeFocused();
		await expect( formEl ).not.toHaveAttribute( 'aria-busy', 'true' );
		await expect( field( page, 'name' ) ).toHaveValue( '' );
		await expect( field( page, 'message' ) ).toHaveValue( '' );

		const [ sub ] = await published( requestUtils );
		expect( sub.meta._pwforms_form_id ).toBe( form.id );
		expect( sub.meta._pwforms_payload ).toMatchObject( {
			name: 'Ada Lovelace',
			message: 'Hello from Playwright.',
		} );
		expect( sub.meta._pwforms_action_results[ 0 ] ).toMatchObject( {
			type: 'email',
			success: true,
		} );
		const { mail } = await getCaptures( requestUtils );
		expect( mail ).toHaveLength( 1 );
		expect( mail[ 0 ].subject ).toBe( 'Inline E2E Submission' );
	} );

	test( 'Reset confirms before restoring defaults without network traffic, and choice fields serialize on redirect', async ( {
		page,
		requestUtils,
	} ) => {
		const thanks = await seedLandingPage( requestUtils, {
			title: 'Forms Redirect Target',
			content: '<p>Thanks for using PressWOW Forms.</p>',
		} );
		const { form, landing } = await seedFormAndPage( requestUtils, {
			title: 'Reset And Choice Serialization Form',
			content:
				txt( 'name', 'Name', { defaultValue: 'Authored name' } ) +
				fieldMarkup( 'single-checkbox', {
					fieldKey: 'consent',
					label: 'I agree',
					value: 'yes',
					defaultChecked: true,
				} ) +
				fieldMarkup( 'multiple-checkboxes', {
					fieldKey: 'topics',
					label: 'Topics',
					options: [
						{ value: 'alpha', label: 'Alpha' },
						{ value: 'beta', label: 'Beta' },
					],
				} ) +
				fieldMarkup( 'radio-buttons', {
					fieldKey: 'plan',
					label: 'Plan',
					defaultValue: 'basic',
					options: [
						{ value: 'basic', label: 'Basic' },
						{ value: 'pro', label: 'Pro' },
					],
				} ) +
				fieldMarkup( 'dropdown', {
					fieldKey: 'country',
					label: 'Country',
					defaultValue: 'ch',
					options: [
						{ value: 'ch', label: 'Switzerland' },
						{ value: 'de', label: 'Germany' },
					],
				} ) +
				btns( [
					[ 'Reset', 'reset' ],
					[ 'Send', 'submit' ],
				] ),
			meta: { _pwforms_redirect_url: thanks.link },
		} );

		const apiRequests = [];
		page.on( 'request', ( r ) => {
			if ( r.url().includes( '/pwforms/v1/' ) ) {
				apiRequests.push( r.url() );
			}
		} );

		await page.goto( landing.link );
		await field( page, 'name' ).fill( 'Changed' );
		await field( page, 'consent' ).uncheck();
		await page.getByLabel( 'Alpha' ).check();
		await page.locator( 'input[name="plan"][value="pro"]' ).check();
		await field( page, 'country' ).selectOption( 'de' );
		await field( page, 'country' ).focus();

		await triggerDialog( page, btn( page, 'Reset' ), false );
		await expect( field( page, 'name' ) ).toHaveValue( 'Changed' );
		await expect( field( page, 'country' ) ).toHaveValue( 'de' );
		await expect( field( page, 'country' ) ).toBeFocused();

		await triggerDialog( page, btn( page, 'Reset' ), true );
		await expect( field( page, 'name' ) ).toHaveValue( 'Authored name' );
		await expect( field( page, 'consent' ) ).toBeChecked();
		await expect( page.getByLabel( 'Alpha' ) ).not.toBeChecked();
		await expect(
			page.locator( 'input[name="plan"][value="basic"]' )
		).toBeChecked();
		await expect( field( page, 'country' ) ).toHaveValue( 'ch' );
		expect( apiRequests ).toHaveLength( 0 );

		await Promise.all( [
			page.waitForURL( thanks.link ),
			btn( page, 'Send' ).click(),
		] );
		const [ restoredSub ] = await published( requestUtils );
		expect( restoredSub.meta._pwforms_form_id ).toBe( form.id );
		expect( restoredSub.meta._pwforms_payload ).toMatchObject( {
			name: 'Authored name',
			consent: 'yes',
			plan: 'basic',
			country: 'ch',
		} );

		await page.goto( landing.link );
		await field( page, 'name' ).fill( 'Grace Hopper' );
		await page.getByLabel( 'Alpha' ).check();
		await page.getByLabel( 'Beta' ).check();
		await page.getByLabel( 'Pro' ).check();
		await field( page, 'country' ).selectOption( 'de' );
		await Promise.all( [
			page.waitForURL( thanks.link ),
			btn( page, 'Send' ).click(),
		] );

		const choiceSub = ( await published( requestUtils ) ).find(
			( s ) => s.meta._pwforms_payload?.name === 'Grace Hopper'
		);
		expect( choiceSub.meta._pwforms_action_results[ 0 ] ).toMatchObject( {
			type: 'email',
			success: true,
		} );
		expect( choiceSub.meta._pwforms_payload ).toMatchObject( {
			name: 'Grace Hopper',
			consent: 'yes',
			topics: [ 'alpha', 'beta' ],
			plan: 'pro',
			country: 'de',
		} );
	} );

	test( 'shows accessible validation errors with full-row checkbox geometry, then submits when fixed', async ( {
		page,
		requestUtils,
	} ) => {
		const thanks = await seedLandingPage( requestUtils, {
			title: 'Forms Validation Thanks',
			content: '<p>Validated and sent.</p>',
		} );
		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Validation Form',
			content:
				txt( 'email', 'Email', {
					inputType: 'email',
					validationRules: req( 1 ),
				} ) +
				fieldMarkup( 'single-checkbox', {
					fieldKey: 'consent',
					label: 'I agree',
					value: 'yes',
					validationRules: req( 2 ),
				} ) +
				SEND_BTN,
			meta: { _pwforms_redirect_url: thanks.link },
		} );

		await page.goto( landing.link );
		const email = field( page, 'email' );
		const emailError = page.locator( '[data-pwforms-error-for="email"]' );
		await expect( email ).not.toHaveAttribute( 'required', /.*/ );
		await expect( email ).toHaveAttribute( 'aria-required', 'true' );
		await expect( email ).toHaveAttribute( 'aria-invalid', 'false' );
		expect( await email.getAttribute( 'aria-describedby' ) ).toBe(
			await emailError.getAttribute( 'id' )
		);

		const consentField = page.locator( '.pwforms-field--single-checkbox' );
		await email.fill( 'ada@example.org' );
		await btn( page, 'Send' ).click();
		await expect(
			consentField.locator( '[data-pwforms-error-for="consent"]' )
		).toBeVisible();
		const geom = await consentField.evaluate( ( node ) => {
			const err = node.querySelector( '.pwforms-field__error' );
			const lbl = node.querySelector( '.pwforms-field__label' );
			const cs = window.getComputedStyle( err );
			return {
				start: cs.gridColumnStart,
				end: cs.gridColumnEnd,
				top: err.getBoundingClientRect().top,
				bottom: lbl.getBoundingClientRect().bottom,
			};
		} );
		expect( geom.start ).toBe( '1' );
		expect( geom.end ).toBe( '-1' );
		expect( geom.top ).toBeGreaterThanOrEqual( geom.bottom );
		await consentField.getByRole( 'checkbox', { name: 'I agree' } ).check();

		await email.fill( 'a@b' );
		await btn( page, 'Send' ).click();
		await expect( emailError ).toBeVisible();
		await expect( emailError ).not.toHaveText( '' );
		await expect( email ).toHaveAttribute( 'aria-invalid', 'true' );
		const summary = page.locator( '[data-pwforms-validation-message]' );
		await expect( summary ).toBeFocused();
		await expect( summary ).not.toHaveText( '' );

		await email.fill( 'ada@example.org' );
		await Promise.all( [
			page.waitForURL( thanks.link ),
			btn( page, 'Send' ).click(),
		] );
		const [ sub ] = await published( requestUtils );
		expect( sub.meta._pwforms_payload.email ).toBe( 'ada@example.org' );
	} );

	test( 'repairs blank and untouched required single-checkbox values to canonical yes', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const thanks = await seedLandingPage( requestUtils, {
			title: 'Required Checkbox Thanks',
			content: '<p>Checkbox accepted.</p>',
		} );
		const { landing: blankLanding } = await seedFormAndPage( requestUtils, {
			title: 'Blank Required Checkbox',
			content:
				fieldMarkup( 'single-checkbox', {
					fieldKey: 'consent',
					label: 'Consent',
					value: '',
					validationRules: req( 11 ),
				} ) + SEND_BTN,
			meta: { _pwforms_redirect_url: thanks.link },
		} );
		await assertRequiredCheckboxFlow(
			page,
			blankLanding.link,
			thanks.link
		);

		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Untouched Required Checkbox',
		} );
		await waitForFormsEditorReady( page );
		await page.evaluate( ( validationRules ) => {
			const { createBlock: b } = window.wp.blocks;
			window.wp.data.dispatch( 'core/block-editor' ).resetBlocks( [
				b( 'pwforms/page', { pageIndex: 0 }, [
					b( 'pwforms/single-checkbox', {
						fieldKey: 'consent',
						label: 'Consent',
						validationRules,
					} ),
					b( 'pwforms/buttons', {}, [
						b( 'pwforms/button', {
							text: 'Send',
							action: 'submit',
						} ),
					] ),
				] ),
			] );
		}, req( 12 ) );
		const formId = await editor.publishPost();
		const savedForm = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ formId }`,
			params: { context: 'edit' },
		} );
		expect( savedForm.content.raw ).toContain(
			'<!-- wp:pwforms/single-checkbox'
		);
		expect( savedForm.content.raw ).not.toContain( '"value":""' );

		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ formId }`,
			data: { meta: { _pwforms_redirect_url: thanks.link } },
		} );
		const untouchedLanding = await seedLandingPage( requestUtils, {
			title: 'Untouched Checkbox Landing',
			formId,
		} );
		await assertRequiredCheckboxFlow(
			page,
			untouchedLanding.link,
			thanks.link
		);

		const subs = await published( requestUtils );
		expect( subs ).toHaveLength( 2 );
		expect(
			subs.every( ( i ) => i.meta._pwforms_payload.consent === 'yes' )
		).toBe( true );
	} );

	test( 'enforces server-owned provenance across forged browser URLs, mismatched hosts, and legacy embeds', async ( {
		page,
		requestUtils,
	} ) => {
		const sourceEmbedId = '93000000-0000-4000-8000-000000000001';
		const multiEmbedId = '93000000-0000-4000-8000-000000000002';
		const form = await seedForm( requestUtils, {
			title: 'Source provenance form',
			content: txt( 'name', 'Name' ) + SEND_BTN,
			meta: {
				_pwforms_actions: [
					emailAction(
						uuid( 102 ),
						'provenance@example.org',
						'Provenance Subject'
					),
				],
			},
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Canonical provenance landing',
			slug: 'canonical-provenance-landing',
			content: embedMarkup( form.id, { embedId: sourceEmbedId } ),
		} );
		const canonical = new URL( landing.link ).toString();
		const forged =
			'https://attacker.example/forged/path?campaign=trusted#fragment';
		let forgedSent = false;

		const forgeHandler = async ( route ) => {
			const r = route.request();
			forgedSent = true;
			await route.continue( {
				postData: JSON.stringify( {
					...r.postDataJSON(),
					source_url: forged,
				} ),
				headers: { ...r.headers(), 'content-type': 'application/json' },
			} );
		};
		await page.route( /pwforms\/v1\/submissions/, forgeHandler );

		await page.goto( landing.link );
		const authority = await readRenderedGenerationAuthority( page );
		await page.getByLabel( 'Name' ).fill( 'Browser provenance proof' );
		await Promise.all( [
			page.waitForResponse( isSubPost ),
			btn( page, 'Send' ).click(),
		] );
		expect( forgedSent ).toBe( true );
		await page.unroute( /pwforms\/v1\/submissions/, forgeHandler );

		const mismatch = await seedLandingPage( requestUtils, {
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
					source_url: 'https://phish.example/admin#proof',
					...authority,
					source_id: mismatch.id,
				},
			} )
		).rejects.toMatchObject( {
			code: 'pwforms_render_generation_conflict',
			data: { status: 409 },
		} );

		const subs = await published( requestUtils );
		const record = subs.find(
			( i ) =>
				i.meta?._pwforms_payload?.name === 'Browser provenance proof'
		);
		expect( record ).toBeTruthy();
		expect(
			subs.find(
				( i ) =>
					i.meta?._pwforms_payload?.name === 'REST mismatch proof'
			)
		).toBeUndefined();
		expectProvenance( record.meta, {
			sourceId: landing.id,
			pageUrl: canonical,
			sourceUrl: forged,
			embedKey: sourceEmbedId,
			pageTitle: 'Canonical provenance landing',
		} );
		expect( record.content.raw ).toContain( canonical );
		expect( record.content.raw ).toContain( 'attacker.example' );
		expect( record.content.raw ).not.toContain( `href="${ forged }"` );

		// Multi-page drafts also record canonical provenance separately from source_url.
		const multiForm = await seedForm( requestUtils, {
			title: 'Multi-page provenance form',
			content:
				pageMarkup( txt( 'name', 'Name' ), { pageIndex: 0 } ) +
				pageMarkup( txt( 'email', 'Email' ), { pageIndex: 1 } ),
		} );
		const multiLanding = await requestUtils.createPage( {
			status: 'publish',
			title: 'Canonical multi-page landing',
			slug: 'canonical-multi-page-landing',
			content: embedMarkup( multiForm.id, { embedId: multiEmbedId } ),
		} );
		const reportedMulti = `${ multiLanding.link }?utm_source=browser#form`;
		await page.goto( multiLanding.link );
		const created = await requestUtils.rest( {
			method: 'POST',
			path: '/pwforms/v1/responses',
			data: {
				form_id: multiForm.id,
				source_url: reportedMulti,
				...( await readRenderedGenerationAuthority( page ) ),
			},
		} );
		const draft = await requestUtils.rest( {
			path: `/wp/v2/pwforms_submission/${ created.response_id }`,
			params: { context: 'edit' },
		} );
		expect( draft.status ).toBe( 'draft' );
		expectProvenance( draft.meta, {
			sourceId: multiLanding.id,
			pageUrl: new URL( multiLanding.link ).toString(),
			sourceUrl: reportedMulti,
			embedKey: multiEmbedId,
			pageTitle: 'Canonical multi-page landing',
		} );

		// Legacy embed without embedId still records canonical page title and URL in record + email.
		const legacyLanding = await requestUtils.createPage( {
			status: 'publish',
			title: 'Legacy No-UUID Landing Page',
			slug: 'legacy-no-uuid-landing',
			content: embedMarkup( form.id ),
		} );
		const legacyCanonical = new URL( legacyLanding.link ).toString();
		await page.goto( legacyLanding.link );
		const legacyAuth = await readRenderedGenerationAuthority( page );
		expect( Number( legacyAuth.source_id ) ).toBe( legacyLanding.id );
		expect( legacyAuth.embed_id ).toBeUndefined();

		await page.getByLabel( 'Name' ).fill( 'Legacy E2E Visitor' );
		await Promise.all( [
			page.waitForResponse( isSubPost ),
			btn( page, 'Send' ).click(),
		] );
		const legacyRecord = ( await published( requestUtils ) ).find(
			( i ) => i.meta?._pwforms_payload?.name === 'Legacy E2E Visitor'
		);
		expectProvenance( legacyRecord.meta, {
			sourceId: legacyLanding.id,
			pageUrl: legacyCanonical,
			embedKey: '',
			pageTitle: 'Legacy No-UUID Landing Page',
		} );

		await expect
			.poll(
				async () => ( await getCaptures( requestUtils ) ).mail.length
			)
			.toBe( 2 );
		const { mail } = await getCaptures( requestUtils );
		const legacyMail = mail[ mail.length - 1 ];
		expect( legacyMail.to ).toEqual( [ 'provenance@example.org' ] );
		expect( legacyMail.text_fragment_sha256 ).toContain(
			sha256( 'Legacy No-UUID Landing Page' )
		);
		expect( legacyMail.text_fragment_sha256 ).toContain(
			sha256( legacyCanonical )
		);
	} );

	test( 'anonymous rate limit caps stored submissions at ten while returning ordinary inline success', async ( {
		browser,
		requestUtils,
	} ) => {
		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Rate Limit Form',
			content:
				txt( 'name', 'Name' ) +
				txt( 'email', 'Email', { inputType: 'email' } ) +
				SEND_BTN,
			meta: { _pwforms_redirect_url: '' },
		} );

		await withAnonymousPage( browser, async ( visitor ) => {
			let nonceObserved = false;
			for ( let i = 0; i < 11; i++ ) {
				await visitor.goto( landing.link );
				await field( visitor, 'name' ).fill( `Visitor ${ i }` );
				await field( visitor, 'email' ).fill(
					`visitor${ i }@example.org`
				);

				const resPromise = visitor.waitForResponse( isSubPost );
				if ( ! nonceObserved ) {
					const reqPromise = visitor.waitForRequest(
						( r ) =>
							r.url().includes( '/pwforms/v1/submissions' ) &&
							r.method() === 'POST'
					);
					await btn( visitor, 'Send' ).click();
					expect(
						( await reqPromise ).headers()[ 'x-wp-nonce' ]
					).toBeTruthy();
					nonceObserved = true;
				} else {
					await btn( visitor, 'Send' ).click();
				}

				const res = await resPromise;
				expect( res.status() ).toBe( 200 );
				if ( i === 10 ) {
					expect( await res.json() ).toMatchObject( {
						success: true,
						confirmation: { redirect_url: '' },
					} );
					const msg = visitor.locator( '[data-pwforms-message]' );
					await expect( msg ).toHaveClass( /is-success/ );
					await expect( msg ).not.toHaveClass( /is-error/ );
					await expect(
						visitor.locator( '[data-pwforms-form]' )
					).toHaveAttribute( 'aria-busy', 'false' );
				}
				await expect( field( visitor, 'name' ) ).toHaveValue( '' );
			}
		} );

		expect( await published( requestUtils ) ).toHaveLength( 10 );
	} );
} );
