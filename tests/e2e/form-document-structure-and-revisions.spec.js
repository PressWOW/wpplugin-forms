/**
 * PressWOW Forms document structural boundary, revision restoration guard,
 * and "Edit form" navigation from the embedded form block.
 *
 * @package PressWOW\Forms\Tests
 */

const { test, expect } = require( './helpers/test-fixture' );
const {
	buttonsMarkup,
	embedMarkup,
	fieldMarkup,
	getSubmissions,
	pageMarkup,
	seedForm,
	seedLandingPage,
	uuid,
	validationRule,
} = require( './helpers/fixtures' );

const fetchForm = ( requestUtils, formId ) =>
	requestUtils.rest( {
		path: `/wp/v2/pwforms_form/${ formId }`,
		params: { context: 'edit' },
	} );

const seedRevision = ( requestUtils, formId, content ) =>
	requestUtils.rest( {
		method: 'POST',
		path: '/pwforms-test/v1/revisions',
		data: { post_id: formId, content },
	} );

const headingMarkup = ( text ) =>
	`<!-- wp:heading {"level":2} --><h2 class="wp-block-heading">${ text }</h2><!-- /wp:heading -->`;

async function restoreRevisionThroughUi( page, revisionId ) {
	await page.goto(
		`/wp-admin/revision.php?revision=${ revisionId }&action=edit`
	);
	await page.getByRole( 'button', { name: 'Restore This Revision' } ).click();
}

async function insertAndSelectEmbed( admin, editor, page, formId ) {
	await admin.createNewPost( { title: 'Edit Form Navigation Host' } );
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/form' ) &&
			window.wp?.data?.select( 'core/block-editor' )
	);
	await editor.insertBlock( {
		name: 'pwforms/form',
		attributes: { formId },
	} );
	await page.evaluate( () => {
		const block = window.wp.data
			.select( 'core/block-editor' )
			.getBlocks()
			.find( ( candidate ) => candidate.name === 'pwforms/form' );
		window.wp.data
			.dispatch( 'core/block-editor' )
			.selectBlock( block.clientId );
	} );
}

async function readLoadedFormEditor( page ) {
	await page.waitForFunction(
		() =>
			window.wp?.data?.select( 'core/editor' ) &&
			window.wp?.data?.select( 'core/block-editor' ) &&
			window.wp.data.select( 'core/editor' ).getCurrentPostType() !== null
	);
	await page.waitForFunction( () =>
		Array.isArray(
			window.wp.data.select( 'core/block-editor' ).getBlocks()
		)
	);

	return page.evaluate( () => {
		const collect = ( blocks ) =>
			blocks.flatMap( ( block ) => [
				block.name,
				...collect( block.innerBlocks || [] ),
			] );
		const editorSelect = window.wp.data.select( 'core/editor' );
		return {
			postType: editorSelect.getCurrentPostType(),
			title: editorSelect.getEditedPostAttribute( 'title' ),
			blockNames: collect(
				window.wp.data.select( 'core/block-editor' ).getBlocks()
			),
		};
	} );
}

test.describe( 'Form document structural boundary', () => {
	test( 'blocks a nested Form Page, focuses it, then publishes a repaired route', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const validContent =
			pageMarkup(
				[
					headingMarkup( 'Contact' ),
					fieldMarkup( 'textfield', {
						fieldKey: 'name',
						label: 'Name',
					} ),
					buttonsMarkup( [ { text: 'Continue', action: 'next' } ] ),
				],
				{ pageIndex: 0 }
			) +
			pageMarkup(
				[
					headingMarkup( 'Message' ),
					fieldMarkup( 'textarea', {
						fieldKey: 'message',
						label: 'Message',
					} ),
					buttonsMarkup( [ { text: 'Send', action: 'submit' } ] ),
				],
				{ pageIndex: 1 }
			);

		const form = await seedForm( requestUtils, {
			status: 'draft',
			title: 'Structural route recovery',
			content: validContent,
		} );

		await admin.editPost( form.id );
		await page.waitForFunction( () =>
			window.wp?.blocks?.getBlockType( 'pwforms/page' )
		);

		const nestedRule = validationRule(
			'81000000-0000-4000-8000-000000000001',
			'required'
		);
		const nestedPageId = await page.evaluate( ( rule ) => {
			const { createBlock } = window.wp.blocks;
			const rootPage = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()[ 0 ];
			const nested = createBlock( 'pwforms/page', { pageIndex: 1 }, [
				createBlock( 'pwforms/textfield', {
					fieldKey: 'hidden_required',
					label: 'Hidden required',
					validationRules: [ rule ],
				} ),
			] );
			window.wp.data
				.dispatch( 'core/block-editor' )
				.replaceInnerBlocks( rootPage.clientId, [
					...rootPage.innerBlocks,
					nested,
				] );
			return nested.clientId;
		}, nestedRule );

		await expect(
			page
				.locator( '.editor-notices, .components-notice' )
				.filter( { hasText: 'Form Pages must be top-level blocks.' } )
				.first()
		).toBeVisible();
		await expect(
			page.getByRole( 'button', { name: /Publish/ } ).first()
		).toBeDisabled();
		await expect
			.poll( () =>
				page.evaluate( () =>
					window.wp.data
						.select( 'core/editor' )
						.isPostAutosavingLocked()
				)
			)
			.toBe( true );

		await page
			.getByRole( 'button', { name: 'Fix form structure' } )
			.click();
		await expect
			.poll( () =>
				page.evaluate( () =>
					window.wp.data
						.select( 'core/block-editor' )
						.getSelectedBlockClientId()
				)
			)
			.toBe( nestedPageId );
		await expect(
			editor.canvas.locator( `[data-block="${ nestedPageId }"]` )
		).toBeFocused();

		await page.evaluate( ( clientId ) => {
			window.wp.data
				.dispatch( 'core/block-editor' )
				.removeBlock( clientId, false );
		}, nestedPageId );
		await expect(
			page.getByRole( 'button', { name: 'Fix form structure' } )
		).toHaveCount( 0 );
		await expect(
			page.getByRole( 'button', { name: /Publish/ } ).first()
		).toBeEnabled();
		await expect
			.poll( () =>
				page.evaluate( () =>
					window.wp.data
						.select( 'core/editor' )
						.isPostAutosavingLocked()
				)
			)
			.toBe( false );

		await editor.publishPost();
		await page.reload();
		await page.waitForFunction(
			() =>
				window.wp?.data?.select( 'core/block-editor' )?.getBlocks()
					?.length
		);
		const persisted = await fetchForm( requestUtils, form.id );
		expect( persisted.content.raw ).not.toContain( 'Hidden required' );
		expect( persisted.status ).toBe( 'publish' );

		const landing = await seedLandingPage( requestUtils, {
			title: 'Structural route recovery landing',
			content: embedMarkup( form.id, {
				embedId: '82000000-0000-4000-8000-000000000001',
			} ),
		} );
		await page.goto( landing.link );
		await page.getByRole( 'textbox', { name: 'Name' } ).fill( 'Steffi' );
		await page.getByRole( 'button', { name: 'Continue' } ).click();
		await expect(
			page.getByRole( 'textbox', { name: 'Message' } )
		).toBeVisible();
		await page
			.getByRole( 'textbox', { name: 'Message' } )
			.fill( 'Reachable second page' );

		const completion = page.waitForResponse(
			( response ) =>
				response.url().includes( '/pwforms/v1/responses/' ) &&
				response.request().method() === 'POST'
		);
		await page.getByRole( 'button', { name: 'Send' } ).click();
		expect( ( await completion ).status() ).toBe( 200 );

		await expect
			.poll( async () => {
				const submissions = await getSubmissions( requestUtils );
				return submissions.some(
					( submission ) =>
						submission.meta._pwforms_form_id === form.id &&
						submission.meta._pwforms_payload.message ===
							'Reachable second page'
				);
			} )
			.toBe( true );
	} );
} );

test.describe( 'Form revision restore boundary', () => {
	const currentContent = pageMarkup(
		[
			headingMarkup( 'Current form' ),
			fieldMarkup( 'textfield', {
				fieldKey: 'current_name',
				label: 'Current name',
			} ),
			buttonsMarkup( [ { text: 'Send', action: 'submit' } ] ),
		],
		{ pageIndex: 0 }
	);

	test( 'rejects an invalid historical graph before changing the published form', async ( {
		admin,
		allowFailedResponses,
		page,
		requestUtils,
	} ) => {
		const form = await seedForm( requestUtils, {
			title: 'Revision restore guard',
			content: currentContent,
		} );
		const invalidContent = pageMarkup(
			pageMarkup(
				fieldMarkup( 'textfield', {
					fieldKey: 'hidden',
					label: 'Hidden',
				} ),
				{ pageIndex: 1 }
			),
			{ pageIndex: 0 }
		);
		const revision = await seedRevision(
			requestUtils,
			form.id,
			invalidContent
		);
		const landing = await seedLandingPage( requestUtils, {
			title: 'Rejected revision public form',
			content: embedMarkup( form.id, { embedId: uuid( 9501 ) } ),
		} );

		allowFailedResponses(
			( entry ) =>
				entry.url().includes( 'revision.php' ) &&
				typeof entry.status === 'function' &&
				entry.status() === 400
		);

		await restoreRevisionThroughUi( page, revision.id );

		await expect( page ).toHaveTitle(
			/This form revision cannot be restored/
		);
		await expect(
			page.getByText( 'Form Pages must be top-level blocks.', {
				exact: false,
			} )
		).toBeVisible();

		const persisted = await fetchForm( requestUtils, form.id );
		expect( persisted.status ).toBe( 'publish' );
		expect( persisted.content.raw ).toBe( currentContent );

		await page.goto( landing.link );
		await expect(
			page.getByRole( 'textbox', { name: 'Current name' } )
		).toBeVisible();
		await expect(
			page.getByRole( 'textbox', { name: 'Hidden' } )
		).toHaveCount( 0 );

		await admin.editPost( form.id );
		await page.waitForFunction(
			() =>
				window.wp?.data?.select( 'core/block-editor' )?.getBlocks()
					?.length
		);
		const editorLabels = await page.evaluate( () => {
			const flatten = ( blocks ) =>
				blocks.flatMap( ( block ) => [
					block.attributes?.label,
					...flatten( block.innerBlocks || [] ),
				] );
			return flatten(
				window.wp.data.select( 'core/block-editor' ).getBlocks()
			).filter( Boolean );
		} );
		expect( editorLabels ).toContain( 'Current name' );
		expect( editorLabels ).not.toContain( 'Hidden' );
	} );

	test( 'restores a valid historical Form through the real Revisions UI', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await seedForm( requestUtils, {
			title: 'Valid revision restore',
			content: currentContent,
		} );
		const restoredContent = currentContent.replaceAll(
			'Current name',
			'Restored name'
		);
		const revision = await seedRevision(
			requestUtils,
			form.id,
			restoredContent
		);
		const landing = await seedLandingPage( requestUtils, {
			title: 'Restored revision public form',
			content: embedMarkup( form.id, { embedId: uuid( 9502 ) } ),
		} );

		await restoreRevisionThroughUi( page, revision.id );
		await expect( page ).toHaveURL(
			new RegExp( `/wp-admin/post.php\\?post=${ form.id }&action=edit` )
		);
		await expect
			.poll(
				async () =>
					( await fetchForm( requestUtils, form.id ) ).content.raw
			)
			.toBe( restoredContent );

		await page.goto( landing.link );
		await expect(
			page.getByRole( 'textbox', { name: 'Restored name' } )
		).toBeVisible();
	} );
} );

test.describe( '"Edit form" navigation from embedded form block', () => {
	const targetTitle = 'Edit Form Navigation Target';
	const targetContent = pageMarkup( [
		fieldMarkup( 'textfield', { label: 'Full name' } ),
		fieldMarkup( 'textfield', { inputType: 'email', label: 'Email' } ),
		buttonsMarkup( [ { text: 'Send', action: 'submit' } ] ),
	] );

	test( 'toolbar "Edit form" navigates to the populated form editor', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const seeded = await seedForm( requestUtils, {
			title: targetTitle,
			content: targetContent,
		} );
		await insertAndSelectEmbed( admin, editor, page, seeded.id );

		const toolbarButton = page
			.locator( 'button[aria-label="Edit form"]' )
			.first();
		await expect( toolbarButton ).toBeVisible();

		await Promise.all( [
			page.waitForURL(
				new RegExp(
					`post\\.php\\?post=${ seeded.id }(&|&amp;).*action=edit`
				),
				{ timeout: 20000 }
			),
			toolbarButton.click(),
		] );
		expect( page.url() ).toContain( `post=${ seeded.id }` );
		expect( page.url() ).toContain( 'action=edit' );

		const loaded = await readLoadedFormEditor( page );
		expect( loaded.postType ).toBe( 'pwforms_form' );
		expect( loaded.title ).toBe( targetTitle );
		expect( loaded.blockNames ).toContain( 'pwforms/page' );
		expect(
			loaded.blockNames.filter( ( name ) => name === 'pwforms/textfield' )
				.length
		).toBeGreaterThanOrEqual( 2 );
		expect( loaded.blockNames ).toContain( 'pwforms/button' );

		await expect(
			editor.canvas
				.locator( '.pwforms-page-editor, .pwforms-field-editor' )
				.first()
		).toBeVisible( { timeout: 15000 } );
	} );

	test( 'the Form panel has no duplicate edit action and offers "Override form settings"', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const seeded = await seedForm( requestUtils, {
			title: targetTitle,
			content: targetContent,
		} );
		await insertAndSelectEmbed( admin, editor, page, seeded.id );

		await editor.openDocumentSettingsSidebar();
		await expect(
			page.locator( 'a', { hasText: 'Edit in new tab' } )
		).toHaveCount( 0 );
		await expect(
			page.locator( 'button', { hasText: 'Edit this form' } )
		).toHaveCount( 0 );
		await expect(
			page
				.locator( 'button', { hasText: 'Override form settings' } )
				.first()
		).toBeVisible();
	} );
} );
