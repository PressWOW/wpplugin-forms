/**
 * PressWOW Forms multi-page pagination, conditional routing, and focus E2E suite.
 *
 * @package
 */

const { test, expect } = require( './helpers/test-fixture' );
const { waitForFormsEditorReady } = require( './helpers/editor' );
const {
	buttonsMarkup,
	fieldMarkup,
	getCaptures,
	getSubmissions,
	pageMarkup,
	seedFormAndPage,
	seedLandingPage,
	uuid,
	validationRule,
} = require( './helpers/fixtures' );

const RESPONSES_RE =
	/\/pwforms\/v1\/responses(?:\/|\?|$)|pwforms%2Fv1%2Fresponses/i;
const txt = ( fieldKey, label, extra = {} ) =>
	fieldMarkup( 'textfield', { fieldKey, label, ...extra } );
const area = ( fieldKey, label, extra = {} ) =>
	fieldMarkup( 'textarea', { fieldKey, label, ...extra } );
const req = ( id ) => [ validationRule( uuid( id ), 'required' ) ];
const btns = ( items ) =>
	buttonsMarkup(
		items.map( ( [ text, action, extra = {} ] ) => ( {
			text,
			action,
			...extra,
		} ) )
	);
const NEXT_BTN = btns( [ [ 'Next', 'next' ] ] );
const BACK_NEXT = btns( [
	[ 'Back', 'previous' ],
	[ 'Next', 'next' ],
] );
const BACK_SEND = btns( [
	[ 'Back', 'previous' ],
	[ 'Send', 'submit' ],
] );
const step = ( pageIndex, body, extra = {} ) =>
	pageMarkup( body, { pageIndex, ...extra } );
const published = ( r ) => getSubmissions( r, { status: 'publish' } );
const drafts = ( r, status = 'draft' ) => getSubmissions( r, { status } );
const pg = ( root, i ) =>
	root.locator( `.pwforms-page[data-page-index="${ i }"]` );
const btn = ( root, name ) => root.getByRole( 'button', { name } );
const field = ( root, name ) => root.locator( `[name="${ name }"]` );

const isCreateRes = ( r ) =>
	r.request().method() === 'POST' &&
	new URL( r.url() ).pathname.endsWith( '/pwforms/v1/responses' );
const isDeleteRes = ( r, id ) =>
	new URL( r.url() ).pathname.endsWith( `/pwforms/v1/responses/${ id }` ) &&
	( r.request().method() === 'DELETE' ||
		( r.request().method() === 'POST' &&
			r.request().headers()[ 'x-http-method-override' ]?.toUpperCase() ===
				'DELETE' ) );
const routeHas = ( r, suffix ) => {
	const d = decodeURIComponent( r.url() );
	return d.includes( '/pwforms/v1/responses/' ) && d.includes( suffix );
};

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

async function resetEditorTree( page, tree, selectKey ) {
	return page.evaluate(
		( { nodes, initialKey } ) => {
			const { createBlock: b } = window.wp.blocks;
			const refs = {};
			const build = ( i ) => {
				const node = b( i.n, i.a || {}, ( i.c || [] ).map( build ) );
				if ( i.r ) {
					refs[ i.r ] = node.clientId;
				}
				return node;
			};
			const d = window.wp.data.dispatch( 'core/block-editor' );
			d.resetBlocks( nodes.map( build ) );
			if ( initialKey && refs[ initialKey ] ) {
				d.selectBlock( refs[ initialKey ] );
			}
			return refs;
		},
		{ nodes: tree, initialKey: selectKey }
	);
}

const pNode = ( pageIndex, c, extra = {} ) => ( {
	n: 'pwforms/page',
	a: { pageIndex, ...extra },
	c,
} );
const bGroup = ( items ) => ( {
	n: 'pwforms/buttons',
	c: items.map( ( [ text, action, r ] ) => ( {
		n: 'pwforms/button',
		a: { text, action },
		r,
	} ) ),
} );
const fNode = ( type, fieldKey, label ) => ( {
	n: `pwforms/${ type }`,
	a: { fieldKey, label },
} );

const THREE_PAGE_CONTENT =
	step( 0, [
		'<!-- wp:core/heading {"level":2} --><h2>Who</h2><!-- /wp:core/heading -->',
		txt( 'name', 'Name', {
			defaultValue: 'Authored name',
			validationRules: req( 1 ),
		} ),
		NEXT_BTN,
	] ) +
	step( 1, [
		'<!-- wp:core/heading {"level":2} --><h2>Contact</h2><!-- /wp:core/heading -->',
		txt( 'email', 'Email', {
			inputType: 'email',
			defaultValue: 'authored@example.org',
			validationRules: req( 2 ),
		} ),
		btns( [
			[ 'Back', 'previous' ],
			[ 'Reset', 'reset' ],
			[ 'Next', 'next' ],
		] ),
	] ) +
	step( 2, [
		'<!-- wp:core/heading {"level":2} --><h2>Message</h2><!-- /wp:core/heading -->',
		area( 'message', 'Message' ),
		BACK_SEND,
	] );

test.describe( 'PressWOW Forms multi-page pagination', () => {
	test( 'navigates a 3-page form with validation, DOM-only Back, Reset abandonment, single email, and redirect', async ( {
		page,
		requestUtils,
	} ) => {
		const recipient = 'multi-page-target@example.org';
		const subject = 'Multi page authored subject';
		const thanks = await seedLandingPage( requestUtils, {
			title: 'Multi Page Functional Thanks',
			content: '<p>Multi-page functional flow complete.</p>',
		} );
		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Multi Page Functional Form',
			content: THREE_PAGE_CONTENT,
			meta: {
				_pwforms_redirect_url: thanks.link,
				_pwforms_actions: [
					{
						id: '11111111-1111-4111-8111-111111111111',
						type: 'email',
						requirement: '',
						settings: {
							to: recipient,
							subject,
							fromName: '',
							replyToField: '',
						},
					},
				],
			},
		} );

		await page.goto( landing.link );
		const [ p0, p1, p2 ] = [ 0, 1, 2 ].map( ( i ) => pg( page, i ) );
		await expect( p0 ).toBeVisible();
		await expect( p1 ).toBeHidden();
		await expect( p2 ).toBeHidden();

		await field( page, 'name' ).fill( '' );
		await btn( p0, 'Next' ).click();
		const nameErr = page.locator( '[data-pwforms-error-for="name"]' );
		await expect( nameErr ).toBeVisible();
		await expect( nameErr ).not.toHaveText( '' );
		await expect( p1 ).toBeHidden();
		expect( await drafts( requestUtils ) ).toHaveLength( 0 );

		await field( page, 'name' ).fill( 'Ada Lovelace' );
		const firstCreate = page.waitForResponse( isCreateRes );
		await btn( p0, 'Next' ).click();
		const firstDraft = await ( await firstCreate ).json();
		await expect( p1 ).toBeVisible();
		await expect
			.poll(
				async () =>
					( await drafts( requestUtils ) )[ 0 ]?.meta._pwforms_payload
						?.name || ''
			)
			.toBe( 'Ada Lovelace' );
		expect( ( await getCaptures( requestUtils ) ).mail ).toHaveLength( 0 );

		const resReqs = [];
		page.on( 'request', ( r ) => {
			if ( r.url().includes( '/pwforms/v1/responses' ) ) {
				resReqs.push( r.url() );
			}
		} );
		await btn( p1, 'Back' ).click();
		await expect( p0 ).toBeVisible();
		await expect( field( p0, 'name' ) ).toHaveValue( 'Ada Lovelace' );
		expect( resReqs ).toHaveLength( 0 );

		await btn( p0, 'Next' ).click();
		await expect( p1 ).toBeVisible();
		const beforeReset = resReqs.length;
		await field( page, 'email' ).fill( 'changed@example.org' );
		await triggerDialog( page, btn( p1, 'Reset' ), false );
		await expect( field( page, 'email' ) ).toHaveValue(
			'changed@example.org'
		);
		await expect( field( page, 'email' ) ).toBeFocused();
		expect( resReqs ).toHaveLength( beforeReset );

		const abandon = page.waitForResponse( ( r ) =>
			isDeleteRes( r, firstDraft.response_id )
		);
		await triggerDialog( page, btn( p1, 'Reset' ), true );
		expect( ( await abandon ).status() ).toBe( 204 );
		await expect( p0 ).toBeVisible();
		await expect( field( page, 'name' ) ).toHaveValue( 'Authored name' );
		await expect( field( page, 'email' ) ).toHaveValue(
			'authored@example.org'
		);
		await expect( page.locator( '[data-pwforms-progress]' ) ).toContainText(
			/1\D+3/
		);
		expect(
			( await drafts( requestUtils, 'draft,pending' ) ).some(
				( d ) =>
					d.id === firstDraft.response_id ||
					JSON.stringify( d ).includes( 'Ada Lovelace' )
			)
		).toBe( false );

		await field( page, 'name' ).fill( 'Ada Lovelace' );
		const secondCreate = page.waitForResponse( isCreateRes );
		await btn( p0, 'Next' ).click();
		const secondDraft = await ( await secondCreate ).json();
		await expect( p1 ).toBeVisible();
		expect( secondDraft.response_id ).not.toBe( firstDraft.response_id );
		expect( secondDraft.attempt_id ).not.toBe( firstDraft.attempt_id );

		await field( page, 'email' ).fill( 'ada@example.org' );
		await btn( p1, 'Next' ).click();
		await expect( p2 ).toBeVisible();
		expect( ( await getCaptures( requestUtils ) ).mail ).toHaveLength( 0 );

		await field( page, 'message' ).fill( 'Across three pages.' );
		await Promise.all( [
			page.waitForURL( thanks.link ),
			btn( p2, 'Send' ).click(),
		] );
		await expect( page.locator( 'body' ) ).toContainText(
			'Multi-page functional flow complete.'
		);
		await expect
			.poll(
				async () => ( await getCaptures( requestUtils ) ).mail.length
			)
			.toBe( 1 );
		const [ mail ] = ( await getCaptures( requestUtils ) ).mail;
		expect( Array.isArray( mail.to ) ? mail.to : [ mail.to ] ).toContain(
			recipient
		);
		expect( mail.subject ).toBe( subject );

		const [ sub ] = await published( requestUtils );
		expect( sub.meta._pwforms_payload ).toMatchObject( {
			name: 'Ada Lovelace',
			email: 'ada@example.org',
			message: 'Across three pages.',
		} );
		expect( await drafts( requestUtils ) ).toHaveLength( 0 );
	} );

	test( 'submits a single-page wrapped form in one shot and moves focus between headingless paged steps', async ( {
		page,
		requestUtils,
	} ) => {
		const thanks = await seedLandingPage( requestUtils, {
			title: 'Single Shot Thanks',
			content: '<p>Single shot done.</p>',
		} );
		const { landing: singleLanding } = await seedFormAndPage(
			requestUtils,
			{
				title: 'Pagination Single Page',
				content: step( 0, [
					txt( 'name', 'Name' ),
					btns( [ [ 'Send', 'submit' ] ] ),
				] ),
				meta: { _pwforms_redirect_url: thanks.link },
			}
		);
		await page.goto( singleLanding.link );
		await field( page, 'name' ).fill( 'Grace Hopper' );
		await Promise.all( [
			page.waitForURL( thanks.link ),
			btn( page, 'Send' ).click(),
		] );
		const [ singleSub ] = await published( requestUtils );
		expect( singleSub.meta._pwforms_payload.name ).toBe( 'Grace Hopper' );
		expect( singleSub.meta._pwforms_action_results[ 0 ] ).toMatchObject( {
			type: 'email',
			success: true,
		} );

		const { landing: twoLanding } = await seedFormAndPage( requestUtils, {
			title: 'Headingless Focus Form',
			content:
				step( 0, [ txt( 'name', 'Name' ), NEXT_BTN ] ) +
				step( 1, [ area( 'message', 'Message' ), BACK_SEND ] ),
		} );
		await page.goto( twoLanding.link );
		const [ p0, p1 ] = [ pg( page, 0 ), pg( page, 1 ) ];
		await field( p0, 'name' ).fill( 'Ada' );
		await btn( p0, 'Next' ).click();
		await expect( p1 ).toBeVisible();
		await expect( field( p1, 'message' ) ).toBeFocused();
		await btn( p1, 'Back' ).click();
		await expect( p0 ).toBeVisible();
		await expect( field( p0, 'name' ) ).toBeFocused();
	} );

	test( 'skips hidden conditional pages and preserves forward state until route invalidation', async ( {
		page,
		requestUtils,
	} ) => {
		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Forward state form',
			content:
				step( 0, [ txt( 'gate', 'Gate' ), NEXT_BTN ] ) +
				step( 1, [ txt( 'details', 'Details' ), BACK_NEXT ], {
					visibilityCondition: '=%gate% == "show"',
				} ) +
				step( 2, [ txt( 'finish', 'Finish' ), BACK_SEND ] ),
		} );

		await page.goto( landing.link );
		const [ p0, p1, p2 ] = [ 0, 1, 2 ].map( ( i ) => pg( page, i ) );
		const gate = field( p0, 'gate' );

		await gate.fill( 'show' );
		await btn( p0, 'Next' ).click();
		await expect( p1 ).toBeVisible();
		await field( p1, 'details' ).fill( 'Keep me' );
		await btn( p1, 'Next' ).click();
		await expect( p2 ).toBeVisible();
		await btn( p2, 'Back' ).click();
		await btn( p1, 'Back' ).click();

		await btn( p0, 'Next' ).click();
		await expect( field( p1, 'details' ) ).toHaveValue( 'Keep me' );

		await btn( p1, 'Back' ).click();
		await gate.fill( 'hide' );
		await btn( p0, 'Next' ).click();
		await expect( p1 ).toBeHidden();
		await expect( p2 ).toBeVisible();
		await expect( page.locator( '[data-pwforms-progress]' ) ).toContainText(
			/2\D+2/
		);
		await btn( p2, 'Back' ).click();
		await expect( p0 ).toBeVisible();

		await gate.fill( 'show' );
		await btn( p0, 'Next' ).click();
		await expect( p1 ).toBeVisible();
		await expect( field( p1, 'details' ) ).toHaveValue( '' );
		await expect( field( p1, 'details' ) ).toBeEnabled();
	} );

	test( 'Enter discovers a terminal route without completing and isolates the authored Submit proxy', async ( {
		page,
		requestUtils,
	} ) => {
		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Conditional terminal form',
			content:
				step( 0, [
					txt( 'gate', 'Gate' ),
					btns( [ [ 'Continue', 'next' ] ] ),
				] ) +
				step(
					1,
					[
						txt( 'details', 'Details' ),
						btns( [
							[ 'Back', 'previous' ],
							[
								'Send application',
								'submit',
								{
									className:
										'is-style-outline terminal-submit-style',
								},
							],
						] ),
					],
					{ visibilityCondition: '=%gate% == "show"' }
				),
			embedCount: 2,
		} );

		let completions = 0;
		page.on( 'request', ( r ) => {
			if ( routeHas( r, '/complete' ) ) {
				completions += 1;
			}
		} );

		await page.goto( landing.link );
		const forms = page.locator( 'form[data-pwforms-form]' );
		await expect( forms ).toHaveCount( 2 );
		const [ first, second ] = [ forms.nth( 0 ), forms.nth( 1 ) ];

		await field( first, 'gate' ).fill( 'hide' );
		await field( first, 'gate' ).press( 'Enter' );

		await expect(
			first.locator( '[data-pwforms-action="next"]' )
		).toBeDisabled();
		const wrapper = first.locator(
			'[data-pwforms-terminal-submit-proxy="true"]'
		);
		const submit = wrapper.locator( '[data-pwforms-action="submit"]' );
		await expect( wrapper ).toHaveCount( 1 );
		await expect( wrapper ).toHaveClass( /terminal-submit-style/ );
		await expect( wrapper ).toHaveClass( /is-style-outline/ );
		await expect( submit ).toHaveClass( /pwforms-submit__button/ );
		await expect( submit ).toHaveText( 'Send application' );
		expect( completions ).toBe( 0 );

		await expect(
			second.locator( '[data-pwforms-terminal-submit-proxy="true"]' )
		).toHaveCount( 0 );
		await expect(
			second.locator( '[data-pwforms-action="next"]' )
		).toBeEnabled();

		await submit.click();
		await expect.poll( () => completions ).toBe( 1 );
		await expect( first.locator( '[data-pwforms-message]' ) ).toHaveClass(
			/is-success/
		);
		await expect( field( second, 'gate' ) ).toBeEnabled();
	} );

	test( 'completion error on an earlier hidden page reveals and focuses that field', async ( {
		allowFailedResponses,
		page,
		requestUtils,
	} ) => {
		allowFailedResponses( ( e ) =>
			decodeURIComponent( e.url() ).includes( '/pwforms/v1/responses' )
		);
		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Earlier error form',
			content:
				step( 0, [ txt( 'email', 'Email' ), NEXT_BTN ] ) +
				step( 1, [ txt( 'message', 'Message' ), BACK_SEND ] ),
		} );

		await page.route( '**/*', async ( route ) => {
			if ( routeHas( route.request(), '/complete' ) ) {
				await route.fulfill( {
					status: 400,
					contentType: 'application/json',
					body: JSON.stringify( {
						code: 'pwforms_test_earlier_error',
						message: 'Validation failed.',
						data: {
							status: 400,
							field_errors: {
								email: [ 'This email is already in use.' ],
							},
						},
					} ),
				} );
				return;
			}
			await route.continue();
		} );

		await page.goto( landing.link );
		const [ p0, p1 ] = [ pg( page, 0 ), pg( page, 1 ) ];
		const email = field( p0, 'email' );
		await email.fill( 'used@example.org' );
		await btn( p0, 'Next' ).click();
		await expect( p1 ).toBeVisible();
		await field( p1, 'message' ).fill( 'Finish' );
		await btn( p1, 'Send' ).click();

		await expect( p0 ).toBeVisible();
		await expect( p1 ).toBeHidden();
		await expect( email ).toHaveAttribute( 'aria-invalid', 'true' );
		await expect( email ).toBeFocused();
		await expect(
			p0.locator( '[data-pwforms-error-for="email"]' )
		).toContainText( 'This email is already in use.' );
	} );

	test( 'editor diagnoses unavailable boundary actions and frontend enforces dynamic availability', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const selectBlock = ( id ) =>
			page.evaluate(
				( cid ) =>
					window.wp.data
						.dispatch( 'core/block-editor' )
						.selectBlock( cid ),
				id
			);
		const warning = page
			.getByRole( 'region', { name: 'Editor settings' } )
			.locator( '.components-notice.is-warning' );

		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'One Page Availability',
		} );
		await waitForFormsEditorReady( page );
		const singleRefs = await resetEditorTree(
			page,
			[
				pNode( 0, [
					bGroup( [
						[ 'Authored Back', 'previous', 'prev' ],
						[ 'Authored Continue', 'next', 'next' ],
						[ 'Authored Send', 'submit', 'submit' ],
					] ),
				] ),
			],
			'prev'
		);
		await editor.openDocumentSettingsSidebar();
		await expect( warning ).toBeVisible();
		await selectBlock( singleRefs.next );
		await expect( warning ).toBeVisible();
		await selectBlock( singleRefs.submit );
		await expect( warning ).toHaveCount( 0 );

		const singleLanding = await seedLandingPage( requestUtils, {
			title: 'One Page Availability Landing',
			formId: await editor.publishPost(),
		} );
		await page.goto( singleLanding.link );
		const pub = page.locator( 'form[data-pwforms-form]' );
		for ( const [ label, reason ] of [
			[ 'Authored Back', 'no-previous-page' ],
			[ 'Authored Continue', 'no-next-page' ],
		] ) {
			await expect( btn( pub, label ) ).toBeDisabled();
			await expect( btn( pub, label ) ).toHaveAttribute(
				'data-pwforms-action-unavailable',
				reason
			);
		}
		await expect( btn( pub, 'Authored Send' ) ).toBeEnabled();

		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Conditional Availability',
		} );
		await waitForFormsEditorReady( page );
		const multiRefs = await resetEditorTree(
			page,
			[
				pNode( 0, [
					fNode( 'textfield', 'gate', 'Gate' ),
					bGroup( [
						[ 'Start Back', 'previous', 'firstPrev' ],
						[ 'Start Continue', 'next' ],
					] ),
				] ),
				pNode(
					1,
					[
						fNode( 'textfield', 'middle', 'Middle' ),
						bGroup( [
							[ 'Middle Back', 'previous' ],
							[ 'Middle Continue', 'next' ],
							[ 'Middle Clear', 'reset' ],
						] ),
					],
					{ visibilityCondition: '=isEmpty(%gate%)' }
				),
				pNode( 2, [
					fNode( 'textarea', 'details', 'Details' ),
					bGroup( [
						[ 'Final Back', 'previous' ],
						[ 'Final Continue', 'next', 'finalNext' ],
						[ 'Finish', 'submit' ],
						[ 'Clear Route', 'reset' ],
					] ),
				] ),
			],
			'firstPrev'
		);

		await editor.openDocumentSettingsSidebar();
		await expect( warning ).toBeVisible();
		await selectBlock( multiRefs.finalNext );
		await expect( warning ).toBeVisible();

		const multiLanding = await seedLandingPage( requestUtils, {
			title: 'Conditional Availability Landing',
			formId: await editor.publishPost(),
		} );
		await page.goto( multiLanding.link );
		const [ p0, p1, p2 ] = [ 0, 1, 2 ].map( ( i ) => pg( page, i ) );
		await expect( btn( p0, 'Start Back' ) ).toBeDisabled();
		await expect( btn( p0, 'Start Continue' ) ).toBeEnabled();

		await field( p0, 'gate' ).fill( 'skip' );
		await btn( p0, 'Start Continue' ).click();
		await expect( p1 ).toBeHidden();
		await expect( p2 ).toBeVisible();
		await expect( btn( p2, 'Final Back' ) ).toBeEnabled();
		await expect( btn( p2, 'Final Continue' ) ).toBeDisabled();
		await expect( btn( p2, 'Finish' ) ).toBeEnabled();

		await btn( p2, 'Final Back' ).click();
		await field( p0, 'gate' ).fill( '' );
		await btn( p0, 'Start Continue' ).click();
		await expect( p1 ).toBeVisible();
		await expect( btn( p1, 'Middle Back' ) ).toBeEnabled();
		await expect( btn( p1, 'Middle Continue' ) ).toBeEnabled();

		await triggerDialog( page, btn( p1, 'Middle Clear' ), true );
		await expect( p0 ).toBeVisible();
		await expect( field( p0, 'gate' ) ).toBeFocused();
	} );

	test( 'contains focus while pending, focuses empty destination page, and restores Next on failure', async ( {
		allowFailedResponses,
		page,
		requestUtils,
	} ) => {
		allowFailedResponses( ( e ) =>
			decodeURIComponent( e.url() ).includes( '/pwforms/v1/responses' )
		);
		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Async focus form',
			content:
				step( 0, [
					txt( 'name', 'Name' ),
					btns( [
						[ 'Next', 'next' ],
						[ 'Reset', 'reset' ],
					] ),
				] ) + step( 1, [ BACK_SEND ] ),
			embedCount: 2,
		} );

		await page.goto( landing.link );
		const forms = page.locator( '[data-pwforms-form]' );
		const [ form, sibling ] = [ forms.nth( 0 ), forms.nth( 1 ) ];
		const [ p0, p1 ] = [ pg( form, 0 ), pg( form, 1 ) ];
		const next = btn( p0, 'Next' );
		const reset = btn( p0, 'Reset' );

		await field( p0, 'name' ).fill( 'Ada' );
		await field( sibling, 'name' ).fill( 'Grace' );

		let releaseCreate;
		await page.route( RESPONSES_RE, async ( route ) => {
			const u = new URL( route.request().url() );
			const isCreate =
				route.request().method() === 'POST' &&
				( u.searchParams.get( 'rest_route' ) ===
					'/pwforms/v1/responses' ||
					u.pathname.endsWith( '/wp-json/pwforms/v1/responses' ) );
			if ( isCreate ) {
				await new Promise( ( resolve ) => {
					releaseCreate = resolve;
				} );
			}
			await route.continue();
		} );
		await next.focus();
		await next.click();
		await expect.poll( () => typeof releaseCreate ).toBe( 'function' );
		await expect( form ).toHaveAttribute( 'aria-busy', 'true' );
		await expect( next ).toBeDisabled();
		await expect( reset ).toBeDisabled();
		await reset.click( { force: true } );
		await expect( field( p0, 'name' ) ).toHaveValue( 'Ada' );
		await expect( sibling ).not.toHaveAttribute( 'aria-busy', 'true' );
		expect(
			await form.evaluate( ( n ) =>
				n.contains( n.ownerDocument.activeElement )
			)
		).toBe( true );

		releaseCreate();
		await expect( p1 ).toBeVisible();
		await expect( form ).toHaveAttribute( 'aria-busy', 'false' );
		await expect( p1 ).toBeFocused();
		await expect( p1 ).toHaveAttribute( 'role', 'group' );
		await expect( p1 ).toHaveAttribute( 'tabindex', '-1' );
		await expect( p1 ).toHaveAccessibleName( /2\D+2/ );
		await page.unroute( RESPONSES_RE );

		const sibNext = btn( sibling, 'Next' );
		await page.route( RESPONSES_RE, async ( route ) => {
			if ( route.request().method() === 'POST' ) {
				await route.abort( 'failed' );
				return;
			}
			await route.continue();
		} );
		await sibNext.focus();
		await sibNext.click();
		await expect(
			sibling.locator(
				'[data-pwforms-status-message][role="alert"]:not(:empty)'
			)
		).toBeVisible();
		await expect( sibling ).toHaveAttribute( 'aria-busy', 'false' );
		await expect( sibNext ).toBeEnabled();
		await expect( sibNext ).toBeFocused();
		await expect( field( sibling, 'name' ) ).toHaveValue( 'Grace' );
		await page.unroute( RESPONSES_RE );
	} );

	test( 'isolates managed heading aria-labelledby across embeds and renames collapsed single-step routes', async ( {
		page,
		requestUtils,
	} ) => {
		const { landing: headingLanding } = await seedFormAndPage(
			requestUtils,
			{
				title: 'Managed heading focus form',
				content:
					step( 0, [ txt( 'name', 'Name' ), NEXT_BTN ] ) +
					step( 1, [
						'<!-- wp:core/heading {"level":2,"anchor":"review-anchor"} --><h2 class="wp-block-heading" id="review-anchor">Review details</h2><!-- /wp:core/heading -->',
						BACK_SEND,
					] ),
				embedCount: 2,
			}
		);

		await page.goto( headingLanding.link );
		const forms = page.locator( '[data-pwforms-form]' );
		await expect( forms ).toHaveCount( 2 );
		for ( let i = 0; i < 2; i++ ) {
			const f = forms.nth( i );
			await field( f, 'name' ).fill( `Person ${ i + 1 }` );
			await btn( f, 'Next' ).click();
			await expect( pg( f, 1 ) ).toBeVisible();
			await expect(
				f.getByRole( 'heading', { name: 'Review details' } )
			).toBeFocused();
		}

		const rels = await forms.evaluateAll( ( nodes ) =>
			nodes.map( ( node ) => {
				const dest = node.querySelector(
					'.pwforms-page[data-page-index="1"]'
				);
				const ref = dest.getAttribute( 'aria-labelledby' );
				const target = ref ? node.querySelector( `#${ ref }` ) : null;
				return {
					ref,
					inForm: Boolean( target ),
					dedicated: Boolean(
						target?.hasAttribute(
							'data-pwforms-page-heading-label'
						)
					),
					anchor: dest.querySelector( 'h2' )?.id,
					name: target?.textContent || '',
				};
			} )
		);
		expect( rels[ 0 ].ref ).not.toBe( rels[ 1 ].ref );
		for ( const rel of rels ) {
			expect( rel ).toMatchObject( {
				inForm: true,
				dedicated: true,
				anchor: 'review-anchor',
				name: 'Review details',
			} );
		}

		const { landing: collapsedLanding } = await seedFormAndPage(
			requestUtils,
			{
				title: 'Collapsed route focus form',
				content:
					step( 0, txt( 'gate', 'Gate' ) ) +
					step( 1, txt( 'second', 'Second' ), {
						visibilityCondition: '=isEmpty(%gate%)',
					} ) +
					step( 2, txt( 'third', 'Third' ), {
						visibilityCondition: '=isEmpty(%gate%)',
					} ),
			}
		);

		await page.goto( collapsedLanding.link );
		const form = page.locator( '[data-pwforms-form]' );
		const active = form.locator(
			'.pwforms-page[data-pwforms-nav-active="true"]'
		);
		await expect( active ).toHaveAccessibleName( /1\D+3/ );
		await expect( form.locator( '[data-pwforms-progress]' ) ).toContainText(
			/1\D+3/
		);
		await field( form, 'gate' ).fill( 'collapse' );
		await expect( active ).toHaveAccessibleName( /1\D+1/ );
		await expect( form.locator( '[data-pwforms-progress]' ) ).toBeHidden();
		await expect( active ).toHaveAttribute( 'role', 'group' );
	} );
} );
