/**
 * PressWOW Forms derived-field-key E2E tests (UX-E).
 *
 * Editors never enter a field key/id. The submission key is derived from the
 * field LABEL by the server, identically for the input `name` and the schema.
 * These tests prove that end to end through the real UI:
 *   - two fields with the SAME label submit BOTH values distinctly (proving the
 *     derived keys are unique: `email` and `email-2`);
 *   - a field with an EMPTY label still submits without error;
 *   - the editor field Inspector exposes no field-key/id input.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

async function deleteForms( requestUtils ) {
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

async function deleteSubmissions( requestUtils ) {
	const submissions = await requestUtils.rest( {
		path: '/wp/v2/pwforms_submission',
		params: {
			context: 'edit',
			per_page: 100,
			status: 'publish,future,draft,pending,private,trash',
		},
	} );
	await Promise.all(
		submissions.map( ( submission ) =>
			requestUtils.rest( {
				method: 'DELETE',
				path: `/wp/v2/pwforms_submission/${ submission.id }`,
				params: { force: true },
			} )
		)
	);
}

test.describe( 'PressWOW Forms derived field keys (UX-E)', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.deleteAllPages();
		await deleteForms( requestUtils );
		await deleteSubmissions( requestUtils );
	} );

	test( 'two fields with the same label submit both values under distinct derived keys', async ( {
		page,
		requestUtils,
	} ) => {
		// No fieldKey attributes anywhere: keys are derived from the labels.
		// Two "Email" fields must derive `email` and `email-2`.
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'E2E Duplicate Label Form',
			content:
				'<!-- wp:pwforms/textfield {"label":"Email","inputType":"email"} /-->' +
				'<!-- wp:pwforms/textfield {"label":"Email","inputType":"email"} /-->' +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
		} );

		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: { meta: { _pwforms_recipient_email: 'editor@example.org' } },
		} );

		const landingPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'E2E Duplicate Label Page',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landingPage.link );

		// The two inputs carry the distinct derived names.
		const first = page.locator( 'input[name="email"]' );
		const second = page.locator( 'input[name="email-2"]' );
		await expect( first ).toBeVisible();
		await expect( second ).toBeVisible();

		await first.fill( 'primary@example.org' );
		await second.fill( 'secondary@example.org' );

		// An empty redirect completes inline, resets the form, and keeps the
		// visitor on the current page.
		const renderedForm = page.locator( '[data-pwforms-form]' );
		const locationBeforeSubmit = page.url();
		const [ submitResponse ] = await Promise.all( [
			page.waitForResponse(
				( response ) =>
					response.url().includes( '/pwforms/v1/submissions' ) &&
					response.request().method() === 'POST'
			),
			page.getByRole( 'button', { name: 'Send' } ).click(),
		] );
		expect( submitResponse.ok() ).toBe( true );
		await expect(
			renderedForm.locator( '[data-pwforms-status-message]' )
		).toHaveClass( /is-success/ );
		await expect(
			renderedForm.locator( '[data-pwforms-status-message]' )
		).toBeFocused();
		await expect( renderedForm ).not.toHaveAttribute( 'aria-busy', 'true' );
		expect( page.url() ).toBe( locationBeforeSubmit );
		await expect( first ).toHaveValue( '' );
		await expect( second ).toHaveValue( '' );

		const submissions = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'publish' },
		} );

		expect( submissions ).toHaveLength( 1 );
		expect( submissions[ 0 ].meta._pwforms_payload ).toMatchObject( {
			email: 'primary@example.org',
			'email-2': 'secondary@example.org',
		} );
		// Both fields keep the same human-facing label.
		expect( submissions[ 0 ].meta._pwforms_labels ).toMatchObject( {
			email: 'Email',
			'email-2': 'Email',
		} );
	} );

	test( 'a field with an empty label still submits without error', async ( {
		page,
		requestUtils,
	} ) => {
		// Empty label derives the `field` fallback key.
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'E2E Empty Label Form',
			content:
				'<!-- wp:pwforms/textfield {"label":""} /-->' +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
		} );

		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: { meta: { _pwforms_recipient_email: 'editor@example.org' } },
		} );

		const landingPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'E2E Empty Label Page',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landingPage.link );

		const input = page.locator( 'input[name="field"]' );
		await expect( input ).toBeVisible();
		await input.fill( 'a value' );

		// An empty redirect completes inline, resets the form, and keeps the
		// visitor on the current page.
		const renderedForm = page.locator( '[data-pwforms-form]' );
		const locationBeforeSubmit = page.url();
		const [ submitResponse ] = await Promise.all( [
			page.waitForResponse(
				( response ) =>
					response.url().includes( '/pwforms/v1/submissions' ) &&
					response.request().method() === 'POST'
			),
			page.getByRole( 'button', { name: 'Send' } ).click(),
		] );
		expect( submitResponse.ok() ).toBe( true );
		await expect(
			renderedForm.locator( '[data-pwforms-status-message]' )
		).toHaveClass( /is-success/ );
		await expect(
			renderedForm.locator( '[data-pwforms-status-message]' )
		).toBeFocused();
		await expect( renderedForm ).not.toHaveAttribute( 'aria-busy', 'true' );
		expect( page.url() ).toBe( locationBeforeSubmit );
		await expect( input ).toHaveValue( '' );

		const submissions = await requestUtils.rest( {
			path: '/wp/v2/pwforms_submission',
			params: { context: 'edit', per_page: 10, status: 'publish' },
		} );

		expect( submissions ).toHaveLength( 1 );
		expect( submissions[ 0 ].meta._pwforms_payload.field ).toBe(
			'a value'
		);
	} );

	test( 'the field block Inspector has no field-key / id input', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'E2E No Field Key Control Form',
		} );
		await page.waitForFunction(
			() =>
				window.wp?.blocks?.getBlockType( 'pwforms/textfield' ) &&
				window.wp?.data?.select( 'core/editor' )
		);

		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			window.wp.data
				.dispatch( 'core/block-editor' )
				.resetBlocks( [
					createBlock( 'pwforms/textfield', { label: 'Email' } ),
				] );
		} );

		// Select the field block so its Inspector controls mount.
		await page.evaluate( () => {
			const select = window.wp.data.select( 'core/block-editor' );
			const [ block ] = select.getBlocks();
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( block.clientId );
		} );

		await editor.openDocumentSettingsSidebar();

		// Visible labels stay in the canvas and are synchronized with Settings.
		// The Inspector still exposes no field-key or field-id control.
		await expect(
			editor.canvas.locator(
				'.pwforms-field__label [contenteditable="true"]'
			)
		).toBeVisible();
		await expect(
			page.getByRole( 'textbox', { name: 'Label', exact: true } )
		).toHaveCount( 1 );
		await expect(
			page.getByRole( 'textbox', { name: /field key/i } )
		).toHaveCount( 0 );
		await expect(
			page.getByRole( 'textbox', { name: /field id/i } )
		).toHaveCount( 0 );
	} );

	test( 'an unsaved rename persists Reply-To from the server descriptor only', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'E2E Server Field Descriptor Form',
		} );
		await page.waitForFunction(
			() =>
				window.wp?.blocks?.getBlockType( 'pwforms/textfield' ) &&
				window.wp?.data?.select( 'core/editor' )
		);

		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			window.wp.data.dispatch( 'core/block-editor' ).resetBlocks( [
				createBlock( 'pwforms/textfield', {
					label: 'Old email',
					inputType: 'email',
				} ),
			] );
		} );

		await editor.openDocumentSettingsSidebar();
		const panelToggle = page.getByRole( 'button', {
			name: 'Form settings',
			exact: true,
		} );
		if (
			'false' === ( await panelToggle.getAttribute( 'aria-expanded' ) )
		) {
			await panelToggle.click();
		}

		await page
			.getByRole( 'button', { name: 'Form settings', exact: true } )
			.click();

		const modal = page.locator( '.pwforms-settings-modal' );
		await expect( modal ).toBeVisible();

		const renamedLabel = 'Über E-Mail 名前';
		const descriptorResponsePromise = page.waitForResponse(
			( response ) => {
				if (
					! decodeURIComponent( response.url() ).includes(
						'/pwforms/v1/forms/field-descriptors'
					) ||
					response.request().method() !== 'POST'
				) {
					return false;
				}

				return (
					response.request().postData()?.includes( renamedLabel ) ||
					false
				);
			}
		);
		await page.evaluate( ( label ) => {
			const [ block ] = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks();
			window.wp.data
				.dispatch( 'core/block-editor' )
				.updateBlockAttributes( block.clientId, { label } );
		}, renamedLabel );
		const descriptorResponse = await descriptorResponsePromise;
		const descriptorPayload = await descriptorResponse.json();
		const serverKey = descriptorPayload.fields[ 0 ].key;

		await modal.getByRole( 'tab', { name: 'Actions' } ).click();
		const replyTo = modal.getByRole( 'combobox', {
			name: 'Reply-To field',
		} );
		await expect(
			replyTo.locator( `option[value="${ serverKey }"]` )
		).toHaveText( renamedLabel );
		await replyTo.selectOption( serverKey );
		await modal.getByRole( 'button', { name: 'Close' } ).click();
		await editor.saveDraft();

		const formId = Number(
			new URL( page.url() ).searchParams.get( 'post' )
		);
		const saved = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ formId }`,
			params: { context: 'edit' },
		} );
		expect( saved.meta._pwforms_actions[ 0 ].settings.replyToField ).toBe(
			serverKey
		);
	} );
} );
