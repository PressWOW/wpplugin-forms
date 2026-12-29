/**
 * Form Pages authoring, duplication, reference rewriting, and canonical order E2E journeys.
 *
 * @package PressWOW\Forms\Tests
 */

const { test, expect } = require( './helpers/test-fixture' );
const { saveForm } = require( './helpers/editor' );
const {
	buttonsMarkup,
	embedMarkup,
	fieldMarkup,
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

const headingMarkup = ( text = '', attrs = {} ) => {
	const json = Object.keys( attrs ).length ? ` ${ JSON.stringify( attrs ) }` : '';
	return `<!-- wp:core/heading${ json } --><h2 class="wp-block-heading">${ text }</h2><!-- /wp:core/heading -->`;
};

const authoredPageBlock = ( { heading, fieldKey, label, ruleId, action } ) =>
	pageMarkup( [
		headingMarkup( heading ),
		fieldMarkup( 'textfield', {
			fieldKey,
			label,
			inputType: 'text',
			validationRules: [ validationRule( ruleId, 'required' ) ],
		} ),
		buttonsMarkup( [ { text: action === 'submit' ? 'Submit' : 'Next', action } ] ),
	] );

const referenceGraphContent = () =>
	pageMarkup( [
		fieldMarkup( 'textfield', { fieldKey: 'source', label: 'Source', inputType: 'text', validationRules: [] } ),
		fieldMarkup( 'textfield', {
			fieldKey: 'calculated',
			label: 'Calculated',
			inputType: 'text',
			defaultValue: '=%Source%',
			validationRules: [],
		} ),
		buttonsMarkup( [ { text: 'Next', action: 'next' } ] ),
	] ) +
	pageMarkup( [
		fieldMarkup( 'textfield', {
			fieldKey: 'confirm',
			label: 'Confirmation',
			inputType: 'text',
			visibilityCondition: '=%source% == "Clone"',
			validationRules: [
				validationRule( uuid( 1 ), 'equals_field', { fieldKey: 'source', caseInsensitive: false }, 'Match this page source.' ),
			],
		} ),
		buttonsMarkup( [ { text: 'Next', action: 'next' } ] ),
	] ) +
	pageMarkup( [
		fieldMarkup( 'textfield', { fieldKey: 'final', label: 'Final', inputType: 'text', validationRules: [] } ),
		buttonsMarkup( [ { text: 'Send', action: 'submit' } ] ),
	] );

async function waitForPageBlocks( page, count = 1 ) {
	await page.waitForFunction(
		( expected ) =>
			Boolean( window.wp?.blocks?.getBlockType( 'pwforms/page' ) ) &&
			( window.wp?.data?.select( 'core/block-editor' )?.getBlocks()?.filter( ( b ) => b.name === 'pwforms/page' ).length ?? 0 ) >= expected,
		count
	);
}

async function dismissWelcomeGuide( page ) {
	const welcome = page.getByText( 'Welcome to the editor', { exact: true } );
	if ( await welcome.isVisible() ) {
		await page.keyboard.press( 'Escape' );
		await expect( welcome ).toBeHidden();
	}
}

async function selectFormPage( page, index = 0 ) {
	await page.evaluate( ( idx ) => {
		const pages = window.wp.data.select( 'core/block-editor' ).getBlocks().filter( ( b ) => b.name === 'pwforms/page' );
		window.wp.data.dispatch( 'core/block-editor' ).selectBlock( pages[ idx ].clientId );
	}, index );
}

const firstPageInnerSnapshot = ( page ) =>
	page.evaluate( () => {
		const pageBlock = window.wp.data.select( 'core/block-editor' ).getBlocks().find( ( b ) => b.name === 'pwforms/page' );
		return pageBlock.innerBlocks.map( ( b ) => ( {
			name: b.name,
			level: b.attributes.level,
			content: String( b.attributes.content ?? '' ),
		} ) );
	} );

const editorIdentitySnapshot = () => {
	const pages = window.wp.data.select( 'core/block-editor' ).getBlocks().filter( ( b ) => b.name === 'pwforms/page' );
	const fields = pages.map( ( b ) => b.innerBlocks.find( ( c ) => c.name === 'pwforms/textfield' ) );
	return {
		pageClientIds: pages.map( ( b ) => b.clientId ),
		fieldClientIds: fields.map( ( f ) => f.clientId ),
		fieldKeys: fields.map( ( f ) => f.attributes.fieldKey ),
		ruleIds: fields.flatMap( ( f ) => f.attributes.validationRules.map( ( r ) => r.id ) ),
	};
};

const editorReferenceSnapshot = () => {
	const pages = window.wp.data.select( 'core/block-editor' ).getBlocks().filter( ( b ) => b.name === 'pwforms/page' );
	return pages.map( ( formPage ) => {
		const fields = formPage.innerBlocks.filter( ( b ) => b.attributes?.fieldKey );
		const find = ( prefix ) => fields.find( ( b ) => b.attributes.fieldKey.startsWith( prefix ) );
		const source = find( 'source' );
		const calculated = find( 'calculated' );
		const confirmation = find( 'confirm' );
		return {
			sourceKey: source?.attributes.fieldKey || '',
			calculatedKey: calculated?.attributes.fieldKey || '',
			calculatedDefault: calculated?.attributes.defaultValue || '',
			confirmationKey: confirmation?.attributes.fieldKey || '',
			confirmationDependency: confirmation?.attributes.validationRules?.[ 0 ]?.parameters?.fieldKey || '',
			confirmationRuleId: confirmation?.attributes.validationRules?.[ 0 ]?.id || '',
		};
	} );
};

test.describe( 'Form Pages, duplication, and canonical order', () => {
	test( 'new form default template wraps starter blocks in one Form Page and keeps the heading selector stable', async ( {
		admin,
		editor,
		page,
	} ) => {
		const selectorWarnings = [];
		page.on( 'console', ( message ) => {
			if ( message.text().includes( 'useSelect hook returns different values when called with the same state and parameters' ) ) {
				selectorWarnings.push( message.text() );
			}
		} );

		await admin.createNewPost( { postType: 'pwforms_form', title: 'Default Template Form' } );
		await waitForPageBlocks( page, 1 );

		const rootBlocks = await page.evaluate( () =>
			window.wp.data.select( 'core/block-editor' ).getBlocks().map( ( block ) => ( {
				name: block.name,
				inner: block.innerBlocks.map( ( child ) => child.name ),
				headingLevel: block.innerBlocks[ 0 ]?.attributes?.level,
				headingPlaceholder: block.innerBlocks[ 0 ]?.attributes?.placeholder || '',
			} ) )
		);
		expect( rootBlocks ).toHaveLength( 1 );
		expect( rootBlocks[ 0 ].name ).toBe( 'pwforms/page' );
		expect( rootBlocks[ 0 ].inner[ 0 ] ).toBe( 'core/heading' );
		expect( rootBlocks[ 0 ].headingLevel ).toBe( 2 );
		expect( rootBlocks[ 0 ].headingPlaceholder.length ).toBeGreaterThan( 0 );
		expect( rootBlocks[ 0 ].inner ).toContain( 'pwforms/textfield' );
		expect( rootBlocks[ 0 ].inner ).toContain( 'pwforms/textarea' );
		expect( rootBlocks[ 0 ].inner ).toContain( 'core/paragraph' );
		expect( rootBlocks[ 0 ].inner.at( -1 ) ).toBe( 'pwforms/buttons' );

		await selectFormPage( page, 0 );
		await editor.openDocumentSettingsSidebar();
		const headingToggle = page.getByRole( 'region', { name: 'Editor settings' } ).getByRole( 'checkbox', { name: 'Heading', exact: true } );
		await expect( headingToggle ).toBeChecked();

		await editor.insertBlock( { name: 'pwforms/page' } );
		await waitForPageBlocks( page, 2 );
		await selectFormPage( page, 1 );
		await expect( headingToggle ).toBeChecked();
		expect( selectorWarnings ).toEqual( [] );
	} );

	test( 'Form Page inspector manages only its first-child H2 across canvas edits, toggle, and reload', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( { postType: 'pwforms_form', title: 'Managed Page Heading Form' } );
		await waitForPageBlocks( page, 1 );

		await page.evaluate( () => {
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			const pageBlock = window.wp.data.select( 'core/block-editor' ).getBlocks().find( ( b ) => b.name === 'pwforms/page' );
			dispatch.updateBlockAttributes( pageBlock.innerBlocks[ 0 ].clientId, { content: 'Details' } );
			dispatch.insertBlock(
				window.wp.blocks.createBlock( 'core/heading', { level: 2, content: 'Ordinary heading' } ),
				pageBlock.innerBlocks.length,
				pageBlock.clientId,
				false
			);
		} );

		await selectFormPage( page, 0 );
		await editor.openDocumentSettingsSidebar();
		const sidebar = page.getByRole( 'region', { name: 'Editor settings' } );
		const headingCheckbox = sidebar.getByRole( 'checkbox', { name: 'Heading', exact: true } );
		const headingText = sidebar.getByRole( 'textbox', { name: 'Text', exact: true } );

		await expect( headingCheckbox ).toBeChecked();
		await expect( headingText ).toHaveValue( 'Details' );

		await page.evaluate( () => {
			const pageBlock = window.wp.data.select( 'core/block-editor' ).getBlocks().find( ( b ) => b.name === 'pwforms/page' );
			window.wp.data.dispatch( 'core/block-editor' ).updateBlockAttributes( pageBlock.innerBlocks[ 0 ].clientId, { content: 'From canvas' } );
		} );
		await expect( headingText ).toHaveValue( 'From canvas' );

		await headingText.fill( 'From sidebar' );
		await expect.poll( async () => ( await firstPageInnerSnapshot( page ) )[ 0 ].content ).toBe( 'From sidebar' );

		await headingCheckbox.uncheck();
		await expect( headingCheckbox ).not.toBeChecked();
		await expect( headingText ).toBeDisabled();

		const afterUncheck = await firstPageInnerSnapshot( page );
		expect( afterUncheck[ 0 ].name ).not.toBe( 'core/heading' );
		expect( afterUncheck.filter( ( b ) => b.name === 'core/heading' ).map( ( b ) => b.content ) ).toEqual( [ 'Ordinary heading' ] );

		await editor.saveDraft();
		await page.reload();
		await waitForPageBlocks( page, 1 );
		await selectFormPage( page, 0 );
		await editor.openDocumentSettingsSidebar();

		await expect( headingCheckbox ).not.toBeChecked();
		await expect( headingText ).toBeDisabled();
		await headingCheckbox.check();
		await expect( headingCheckbox ).toBeChecked();
		await expect( headingText ).toBeEnabled();
		await expect( headingText ).toHaveValue( '' );

		const afterRecheck = await firstPageInnerSnapshot( page );
		expect( afterRecheck[ 0 ] ).toEqual( { name: 'core/heading', level: 2, content: '' } );
		expect( afterRecheck.filter( ( b ) => b.name === 'core/heading' ).map( ( b ) => b.content ) ).toEqual( [ '', 'Ordinary heading' ] );

		await editor.saveDraft();
		await page.reload();
		await waitForPageBlocks( page, 1 );
		const persisted = await firstPageInnerSnapshot( page );
		expect( persisted[ 0 ] ).toEqual( { name: 'core/heading', level: 2, content: '' } );
		expect( persisted.some( ( b ) => b.name === 'core/heading' && b.content === 'Ordinary heading' ) ).toBe( true );
	} );

	test( 'empty page headings stay out of heading navigation while authored headings remain named', async ( {
		page,
		requestUtils,
	} ) => {
		const disabled = await seedForm( requestUtils, {
			title: 'Disabled page heading',
			content: pageMarkup(
				[
					headingMarkup( '', { placeholder: 'Form Page Title' } ),
					fieldMarkup( 'textfield', { fieldKey: 'name', label: 'Name' } ),
					buttonsMarkup( [ { text: 'Send', action: 'submit' } ] ),
				],
				{ pageIndex: 0 }
			),
		} );
		const enabled = await seedForm( requestUtils, {
			title: 'Enabled page heading',
			content: pageMarkup(
				[
					headingMarkup( 'Contact details', { level: 2, placeholder: 'Form Page Title' } ),
					fieldMarkup( 'textfield', { fieldKey: 'email', label: 'Email', inputType: 'email' } ),
					buttonsMarkup( [ { text: 'Send', action: 'submit' } ] ),
				],
				{ pageIndex: 0 }
			),
		} );
		const landing = await seedLandingPage( requestUtils, {
			title: 'Page heading accessibility',
			content: embedMarkup( disabled.id ) + embedMarkup( enabled.id ),
		} );

		await page.goto( landing.link );
		const forms = page.locator( 'form[data-pwforms-form]' );
		await expect( forms ).toHaveCount( 2 );
		await expect( forms.nth( 0 ).getByRole( 'heading' ) ).toHaveCount( 0 );
		await expect( forms.nth( 1 ).getByRole( 'heading', { level: 2, name: 'Contact details', exact: true } ) ).toBeVisible();
	} );

	test( 'single-page form submits, redirects to confirmation, and stores payload', async ( {
		page,
		requestUtils,
	} ) => {
		const thanksPage = await seedLandingPage( requestUtils, {
			title: 'Single Page Thanks',
			content: '<p>Single page received.</p>',
		} );
		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Single Page Form',
			content: pageMarkup(
				[
					fieldMarkup( 'textfield', { fieldKey: 'name', label: 'Name' } ),
					buttonsMarkup( [ { text: 'Send', action: 'submit' } ] ),
				],
				{ pageIndex: 0 }
			),
			meta: { _pwforms_redirect_url: thanksPage.link },
			pageTitle: 'Single Page Landing',
		} );

		await page.goto( landing.link );
		await expect( page.locator( '.pwforms-page' ) ).toBeVisible();
		await page.locator( 'input[name="name"]' ).fill( 'Ada Lovelace' );

		let submitPayload = null;
		const captureResponse = page.waitForResponse(
			( res ) => decodeURIComponent( res.url() ).includes( '/pwforms/v1/submissions' ) && res.request().method() === 'POST'
		).then( async ( res ) => {
			expect( res.ok() ).toBe( true );
			submitPayload = await res.json().catch( () => null );
		} );
		await Promise.all( [
			captureResponse,
			page.waitForURL( thanksPage.link ),
			page.getByRole( 'button', { name: 'Send' } ).click(),
		] );
		if ( submitPayload ) {
			expect( submitPayload ).toMatchObject( {
				success: true,
				confirmation: { redirect_url: thanksPage.link },
			} );
		}
		await expect( page.locator( 'body' ) ).toContainText( 'Single page received.' );

		const submissions = await getSubmissions( requestUtils, { status: 'publish' } );
		expect( submissions ).toHaveLength( 1 );
		expect( submissions[ 0 ].meta._pwforms_payload.name ).toBe( 'Ada Lovelace' );
	} );

	test( 'two-page form renders both page wrappers with only page 0 visible and inert navigation buttons', async ( {
		page,
		requestUtils,
	} ) => {
		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Two Page Form',
			content:
				pageMarkup(
					[
						fieldMarkup( 'textfield', { fieldKey: 'name', label: 'Name' } ),
						buttonsMarkup( [ { text: 'Next', action: 'next' } ] ),
					],
					{ pageIndex: 0 }
				) +
				pageMarkup(
					[
						fieldMarkup( 'textarea', { fieldKey: 'message', label: 'Message' } ),
						buttonsMarkup( [
							{ text: 'Back', action: 'previous' },
							{ text: 'Send', action: 'submit' },
						] ),
					],
					{ pageIndex: 1 }
				),
			pageTitle: 'Two Page Landing',
		} );

		await page.goto( landing.link );
		await expect( page.locator( '.pwforms-page' ) ).toHaveCount( 2 );
		await expect( page.locator( '.pwforms-page[data-page-index="0"]' ) ).toBeVisible();
		await expect( page.locator( '.pwforms-page[data-page-index="1"]' ) ).toBeHidden();

		const next = page.locator( '[data-pwforms-action="next"]' );
		await expect( next ).toBeVisible();
		await expect( next ).toHaveAttribute( 'type', 'button' );
		await expect( page.locator( '[data-pwforms-action="previous"]' ) ).toHaveAttribute( 'type', 'button' );
	} );

	test( 'duplicates a Form Page through List View and saves independent field and rule identities', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const form = await seedForm( requestUtils, {
			title: 'Duplicate Form Page',
			content:
				authoredPageBlock( { heading: 'Details', fieldKey: 'name', label: 'Name', ruleId: uuid( 1 ), action: 'next' } ) +
				authoredPageBlock( { heading: 'Confirmation', fieldKey: 'confirmation', label: 'Confirmation', ruleId: uuid( 2 ), action: 'submit' } ),
		} );

		await admin.visitAdminPage( 'post.php', `post=${ form.id }&action=edit` );
		await waitForPageBlocks( page, 2 );
		await dismissWelcomeGuide( page );

		await page.getByRole( 'button', { name: 'Document Overview' } ).click();
		const pageMenus = page.locator( '.block-editor-list-view-block__menu' );
		await expect( pageMenus ).toHaveCount( 2 );
		await pageMenus.first().click();
		await page.getByRole( 'menuitem', { name: 'Duplicate' } ).click();

		await waitForPageBlocks( page, 3 );
		await page.waitForFunction( () => ! window.wp.data.select( 'core/editor' ).isPostSavingLocked() );

		const beforeSave = await page.evaluate( editorIdentitySnapshot );
		expect( new Set( beforeSave.pageClientIds ).size ).toBe( 3 );
		expect( new Set( beforeSave.fieldClientIds ).size ).toBe( 3 );
		expect( new Set( beforeSave.fieldKeys ).size ).toBe( 3 );
		expect( new Set( beforeSave.ruleIds ).size ).toBe( 3 );

		await saveForm( page, { viaButton: true } );
		await page.reload();
		await waitForPageBlocks( page, 3 );

		const afterReload = await page.evaluate( editorIdentitySnapshot );
		expect( new Set( afterReload.fieldKeys ).size ).toBe( 3 );
		expect( new Set( afterReload.ruleIds ).size ).toBe( 3 );
		expect( await page.evaluate( () => window.wp.data.select( 'core/editor' ).isPostSavingLocked() ) ).toBe( false );
	} );

	test( 'persists cloned references across Undo/Redo and enforces them in the response workflow', async ( {
		admin,
		page,
		requestUtils,
		allowFailedResponses,
	} ) => {
		const form = await seedForm( requestUtils, {
			title: 'Duplicate reference graph',
			content: referenceGraphContent(),
		} );

		await admin.visitAdminPage( 'post.php', `post=${ form.id }&action=edit` );
		await waitForPageBlocks( page, 3 );
		await dismissWelcomeGuide( page );

		await page.getByRole( 'button', { name: 'Document Overview' } ).click();
		const pageRows = page
			.getByRole( 'treegrid', { name: 'Block navigation structure' } )
			.getByRole( 'link', { name: 'Form Page' } );
		await expect( pageRows ).toHaveCount( 3 );
		await pageRows.nth( 0 ).click();
		await pageRows.nth( 1 ).click( { modifiers: [ 'Shift' ] } );

		const mod = await page.evaluate( () => ( /Mac|iPod|iPhone|iPad/.test( window.navigator.platform ) ? 'Meta' : 'Control' ) );
		await page.keyboard.press( `${ mod }+Shift+d` );

		const waitForRewrittenClone = () =>
			page.waitForFunction( () => {
				const pages = window.wp.data.select( 'core/block-editor' ).getBlocks().filter( ( b ) => b.name === 'pwforms/page' );
				const calc = pages[ 2 ]?.innerBlocks.find( ( b ) => b.attributes?.fieldKey?.startsWith( 'calculated' ) );
				const conf = pages[ 3 ]?.innerBlocks.find( ( b ) => b.attributes?.fieldKey?.startsWith( 'confirm' ) );
				return (
					pages.length === 5 &&
					calc?.attributes.defaultValue === '=%source-2%' &&
					conf?.attributes.validationRules?.[ 0 ]?.parameters?.fieldKey === 'source-2' &&
					conf?.attributes.visibilityCondition === '=%source-2% == "Clone"'
				);
			} );

		await waitForRewrittenClone();
		await page.getByRole( 'button', { name: 'Undo' } ).click();
		await page.waitForFunction( () => window.wp.data.select( 'core/block-editor' ).getBlocks().filter( ( b ) => b.name === 'pwforms/page' ).length === 3 );
		await page.getByRole( 'button', { name: 'Redo' } ).click();
		await waitForRewrittenClone();

		await saveForm( page, { viaButton: true } );
		await page.reload();
		await waitForPageBlocks( page, 5 );

		const persisted = await page.evaluate( editorReferenceSnapshot );
		expect( persisted[ 0 ] ).toMatchObject( { sourceKey: 'source', calculatedDefault: '=%source%' } );
		expect( persisted[ 1 ] ).toMatchObject( { confirmationDependency: 'source' } );
		expect( persisted[ 2 ] ).toMatchObject( { sourceKey: 'source-2', calculatedKey: 'calculated-2', calculatedDefault: '=%source-2%' } );
		expect( persisted[ 3 ] ).toMatchObject( { confirmationKey: 'confirm-2', confirmationDependency: 'source-2' } );
		expect( persisted[ 3 ].confirmationRuleId ).not.toBe( persisted[ 1 ].confirmationRuleId );

		const landing = await seedLandingPage( requestUtils, { title: 'Duplicate reference graph landing', formId: form.id } );
		await page.goto( landing.link );
		const renderedPages = page.locator( '.pwforms-page' );
		await expect( renderedPages ).toHaveCount( 5 );

		await renderedPages.nth( 0 ).locator( 'input[name="source"]' ).fill( 'Original' );
		await expect( renderedPages.nth( 0 ).locator( 'input[name="calculated"]' ) ).toHaveValue( 'Original' );
		await renderedPages.nth( 0 ).getByRole( 'button', { name: 'Next' } ).click();
		await expect( renderedPages.nth( 1 ) ).toBeVisible();
		await expect( renderedPages.nth( 1 ).locator( 'input[name="confirm"]' ) ).toBeHidden();
		await renderedPages.nth( 1 ).getByRole( 'button', { name: 'Next' } ).click();
		await expect( renderedPages.nth( 2 ) ).toBeVisible();
		await expect( renderedPages.nth( 2 ).locator( 'input[name="calculated-2"]' ) ).toHaveValue( '' );
		await renderedPages.nth( 2 ).locator( 'input[name="source-2"]' ).fill( 'Clone' );
		await expect( renderedPages.nth( 2 ).locator( 'input[name="calculated-2"]' ) ).toHaveValue( 'Clone' );
		await renderedPages.nth( 2 ).getByRole( 'button', { name: 'Next' } ).click();
		await expect( renderedPages.nth( 3 ) ).toBeVisible();
		await expect( renderedPages.nth( 3 ).locator( 'input[name="confirm-2"]' ) ).toBeVisible();

		allowFailedResponses(
			( entry ) =>
				typeof entry.status === 'function' &&
				entry.status() === 400 &&
				decodeURIComponent( entry.url() ).includes( '/pwforms/v1/responses/' )
		);
		const authority = await readRenderedGenerationAuthority( page );
		const runtimeValidation = await page.evaluate(
			async ( fixture ) => {
				const send = async ( path, method, data, token = '' ) => {
					const res = await fetch( `/wp-json${ path }`, {
						method,
						headers: { 'Content-Type': 'application/json', ...( token ? { 'X-PWForms-Token': token } : {} ) },
						body: JSON.stringify( data ),
					} );
					return { status: res.status, body: await res.json() };
				};
				const created = await send( '/pwforms/v1/responses', 'POST', {
					form_id: fixture.formId,
					source_url: window.location.href,
					...fixture.authority,
				} );
				const path = `/pwforms/v1/responses/${ created.body.response_id }`;
				const { token } = created.body;
				return {
					created,
					original: await send( path, 'PATCH', { page_index: 0, values: { source: 'Original' } }, token ),
					originalDependent: await send( path, 'PATCH', { page_index: 1, values: { confirm: 'Original' } }, token ),
					cloneSource: await send( path, 'PATCH', { page_index: 2, values: { 'source-2': 'Clone' } }, token ),
					mismatch: await send( path, 'PATCH', { page_index: 3, values: { 'confirm-2': 'Original' } }, token ),
					corrected: await send( path, 'PATCH', { page_index: 3, values: { 'confirm-2': 'Clone' } }, token ),
				};
			},
			{ formId: form.id, authority }
		);

		expect( runtimeValidation.created.status ).toBe( 201 );
		expect( runtimeValidation.original.status ).toBe( 200 );
		expect( runtimeValidation.originalDependent.status ).toBe( 200 );
		expect( runtimeValidation.cloneSource.status ).toBe( 200 );
		expect( runtimeValidation.mismatch.status ).toBe( 400 );
		expect( runtimeValidation.mismatch.body.data.field_errors ).toHaveProperty( 'confirm-2' );
		expect( runtimeValidation.corrected.status ).toBe( 200 );
		expect( runtimeValidation.corrected.body.next_page_index ).toBe( 4 );
	} );

	test( 'reordering Form Pages saves contiguous indexes and navigates without a blank step', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const form = await seedForm( requestUtils, {
			title: 'Canonical page order',
			content:
				pageMarkup(
					[
						headingMarkup( 'First authored' ),
						fieldMarkup( 'textfield', { fieldKey: 'first', label: 'First' } ),
						buttonsMarkup( [ { text: 'Next', action: 'next' } ] ),
					],
					{ pageIndex: 0 }
				) +
				pageMarkup(
					[
						headingMarkup( 'Second authored' ),
						fieldMarkup( 'textfield', { fieldKey: 'second', label: 'Second' } ),
						buttonsMarkup( [
							{ text: 'Continue', action: 'next' },
							{ text: 'Send', action: 'submit' },
						] ),
					],
					{ pageIndex: 1 }
				),
		} );

		await admin.visitAdminPage( 'post.php', `post=${ form.id }&action=edit` );
		await waitForPageBlocks( page, 2 );

		await page.evaluate( () => {
			const blocks = window.wp.data.select( 'core/block-editor' ).getBlocks();
			window.wp.data.dispatch( 'core/block-editor' ).resetBlocks( [ blocks[ 1 ], blocks[ 0 ] ] );
		} );
		await expect
			.poll( () => page.evaluate( () => window.wp.data.select( 'core/block-editor' ).getBlocks().map( ( b ) => b.attributes.pageIndex ) ) )
			.toEqual( [ 0, 1 ] );

		await saveForm( page );
		await page.reload();
		await waitForPageBlocks( page, 2 );

		const saved = await page.evaluate( () =>
			window.wp.data.select( 'core/block-editor' ).getBlocks().map( ( b ) => ( {
				index: b.attributes.pageIndex,
				heading: b.innerBlocks.find( ( c ) => c.name === 'core/heading' )?.attributes.content,
			} ) )
		);
		expect( saved ).toEqual( [
			{ index: 0, heading: 'Second authored' },
			{ index: 1, heading: 'First authored' },
		] );

		const landing = await seedLandingPage( requestUtils, { title: 'Canonical page order landing', formId: form.id } );
		await page.goto( landing.link );
		await expect( page.getByRole( 'heading', { name: 'Second authored' } ) ).toBeVisible();
		await page.locator( 'input[name="second"]' ).fill( 'Second value' );
		await page.getByRole( 'button', { name: 'Continue' } ).click();
		await expect( page.locator( '.pwforms-page[data-page-index="1"]' ) ).toBeVisible();
		await expect( page.getByRole( 'heading', { name: 'First authored' } ) ).toBeVisible();
	} );
} );
