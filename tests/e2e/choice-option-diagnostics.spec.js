/**
 * Choice option identity diagnostics.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const statuses = 'publish,future,draft,pending,private,trash';

async function deleteRecords( requestUtils, postType ) {
	const records = await requestUtils.rest( {
		path: `/wp/v2/${ postType }`,
		params: { context: 'edit', per_page: 100, status: statuses },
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

test.describe( 'Choice option identity diagnostics', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.deleteAllPages();
		await deleteRecords( requestUtils, 'pwforms_form' );
		await deleteRecords( requestUtils, 'pwforms_submission' );
	} );

	test( 'explains a duplicate Radio value, focuses recovery, then publishes distinguishable choices', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'draft',
			title: 'Unique choice values',
			content:
				'<!-- wp:pwforms/page {"pageIndex":0} -->' +
				'<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","defaultValue":"professional","options":[{"value":"option-1","label":"Basic"},{"value":"professional","label":"Professional"}]} /-->' +
				'<!-- wp:pwforms/textfield {"fieldKey":"professional_note","label":"Professional note","defaultValue":"professional branch","visibilityCondition":"=%plan% == \\"professional\\""} /-->' +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->' +
				'<!-- /wp:pwforms/page -->',
		} );

		await admin.editPost( form.id );
		await page.waitForFunction( () =>
			window.wp?.blocks?.getBlockType( 'pwforms/radio-buttons' )
		);
		await page.evaluate( () => {
			const radio = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()[ 0 ].innerBlocks[ 0 ];
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( radio.clientId );
		} );
		await editor.openDocumentSettingsSidebar();

		const sidebar = page.getByRole( 'region', { name: 'Editor settings' } );
		const optionsPanel = sidebar.getByRole( 'button', {
			name: 'Options',
			exact: true,
		} );
		if (
			( await optionsPanel.getAttribute( 'aria-expanded' ) ) !== 'true'
		) {
			await optionsPanel.click();
		}
		const values = sidebar.getByLabel( 'Option value', { exact: true } );
		await expect( values ).toHaveCount( 2 );
		await values.nth( 1 ).fill( 'option-1' );

		await expect( values.nth( 0 ) ).toHaveAttribute(
			'aria-invalid',
			'true'
		);
		await expect( values.nth( 1 ) ).toHaveAttribute(
			'aria-invalid',
			'true'
		);
		await expect( values.nth( 0 ) ).toHaveAttribute(
			'aria-describedby',
			/pwforms-choice-.*-option-1-value-error/
		);
		await expect( sidebar ).toContainText(
			'Value “option-1” is also used by option 2.'
		);
		await expect(
			page.getByRole( 'button', { name: /Publish/ } ).first()
		).toBeDisabled();
		await expect
			.poll( () =>
				page.evaluate( () => ( {
					save: window.wp.data
						.select( 'core/editor' )
						.isPostSavingLocked(),
					autosave: window.wp.data
						.select( 'core/editor' )
						.isPostAutosavingLocked(),
				} ) )
			)
			.toEqual( { save: true, autosave: true } );

		// Exercise the real publish control instead of trusting its appearance.
		// Gutenberg must suppress the click while the stable save lock is held,
		// leaving the server's last valid document untouched.
		await page
			.getByRole( 'button', { name: /Publish/ } )
			.first()
			.evaluate( ( button ) => button.click() );
		await page.waitForTimeout( 250 );
		const blocked = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ form.id }`,
			params: { context: 'edit' },
		} );
		expect( blocked.status ).toBe( 'draft' );
		expect( blocked.content.raw ).toContain( '"value":"professional"' );
		expect( blocked.content.raw ).not.toContain(
			'"value":"option-1","label":"Professional"'
		);

		const fix = page.getByRole( 'button', { name: 'Fix option values' } );
		await expect( fix ).toBeVisible();
		await fix.click();
		await expect( values.nth( 0 ) ).toBeFocused();

		await values.nth( 1 ).fill( 'professional' );
		await expect( values.nth( 0 ) ).not.toHaveAttribute(
			'aria-invalid',
			'true'
		);
		await expect( fix ).toHaveCount( 0 );
		await expect(
			page.getByRole( 'button', { name: /Publish/ } ).first()
		).toBeEnabled();

		await editor.publishPost();
		await page.reload();
		await page.waitForFunction( () =>
			window.wp?.blocks?.getBlockType( 'pwforms/radio-buttons' )
		);
		const persisted = await page.evaluate( () => {
			const radio = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()[ 0 ].innerBlocks[ 0 ];
			const dependent = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()[ 0 ].innerBlocks[ 1 ];
			return {
				defaultValue: radio.attributes.defaultValue,
				options: radio.attributes.options.map(
					( option ) => option.value
				),
				visibilityCondition: dependent.attributes.visibilityCondition,
			};
		} );
		expect( persisted ).toEqual( {
			defaultValue: 'professional',
			options: [ 'option-1', 'professional' ],
			visibilityCondition: '=%plan% == "professional"',
		} );

		const embedId = '60000000-0000-4000-8000-000000000001';
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Unique choice values landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id },"embedId":"${ embedId }"} /-->`,
		} );
		await page.goto( landing.link );
		const professional = page.getByRole( 'radio', {
			name: 'Professional',
		} );
		const basic = page.getByRole( 'radio', { name: 'Basic' } );
		const professionalNote = page.getByRole( 'textbox', {
			name: 'Professional note',
		} );
		await expect( professional ).toBeChecked();
		await expect( professionalNote ).toBeVisible();

		for ( const [ control, expectedValue, noteVisible ] of [
			[ professional, 'professional', true ],
			[ basic, 'option-1', false ],
		] ) {
			await control.check();
			if ( noteVisible ) {
				await expect( professionalNote ).toBeVisible();
			} else {
				await expect( professionalNote ).toBeHidden();
			}
			const response = page.waitForResponse(
				( candidate ) =>
					candidate.url().includes( '/pwforms/v1/submissions' ) &&
					'POST' === candidate.request().method()
			);
			await page.getByRole( 'button', { name: 'Send' } ).click();
			expect( ( await response ).status() ).toBe( 200 );
			await expect
				.poll( async () => {
					const submissions = await requestUtils.rest( {
						path: '/wp/v2/pwforms_submission',
						params: { context: 'edit', per_page: 100 },
					} );
					return submissions.some(
						( submission ) =>
							submission.meta._pwforms_form_id === form.id &&
							submission.meta._pwforms_payload.plan ===
								expectedValue
					);
				} )
				.toBe( true );
			const submissions = await requestUtils.rest( {
				path: '/wp/v2/pwforms_submission',
				params: { context: 'edit', per_page: 100 },
			} );
			const stored = submissions.find(
				( submission ) =>
					submission.meta._pwforms_form_id === form.id &&
					submission.meta._pwforms_payload.plan === expectedValue
			);
			expect( stored.content.raw ).toContain(
				`<strong>Plan:</strong><br>${ expectedValue }`
			);
			if ( noteVisible ) {
				expect( stored.meta._pwforms_payload.professional_note ).toBe(
					'professional branch'
				);
			} else {
				expect( stored.meta._pwforms_payload ).not.toHaveProperty(
					'professional_note'
				);
			}
		}
	} );

	test( 'opens a raw invalid Dropdown at its conflicting Value and recovers publishing', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const validContent =
			'<!-- wp:pwforms/page {"pageIndex":0} -->' +
			'<!-- wp:pwforms/dropdown {"fieldKey":"plan","label":"Plan","options":[{"value":"basic","label":"Basic"},{"value":"professional","label":"Professional"}]} /-->' +
			'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->' +
			'<!-- /wp:pwforms/page -->';
		const rawDuplicateContent = validContent.replace(
			'"value":"professional"',
			'"value":"basic"'
		);
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'draft',
			title: 'Raw duplicate Dropdown recovery',
			content: validContent,
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/pwforms-test/v1/raw-form-content/${ form.id }`,
			data: { content: rawDuplicateContent },
		} );

		await admin.editPost( form.id );
		await page.waitForFunction( () =>
			window.wp?.blocks?.getBlockType( 'pwforms/dropdown' )
		);
		await page.evaluate( () => {
			const dropdown = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()[ 0 ].innerBlocks[ 0 ];
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( dropdown.clientId );
		} );
		await editor.openDocumentSettingsSidebar();
		const optionsPanel = page.locator( '.pwforms-dropdown-options-panel' );
		const optionsToggle = optionsPanel.locator(
			'.components-panel__body-toggle'
		);
		if (
			'true' === ( await optionsToggle.getAttribute( 'aria-expanded' ) )
		) {
			await optionsToggle.click();
		}
		await expect( optionsToggle ).toHaveAttribute(
			'aria-expanded',
			'false'
		);
		await expect(
			optionsPanel.getByRole( 'button', { name: 'Manage options' } )
		).toHaveCount( 0 );
		const publish = page.getByRole( 'button', { name: /Publish/ } ).first();
		await expect( publish ).toBeDisabled();

		const fix = page.getByRole( 'button', { name: 'Fix option values' } );
		await expect( fix ).toBeVisible();
		await fix.click();

		const modal = page.getByRole( 'dialog', { name: 'Dropdown options' } );
		await expect( modal ).toBeVisible();
		const values = modal.getByLabel( 'Value', { exact: true } );
		await expect( values ).toHaveCount( 2 );
		await expect( values.nth( 0 ) ).toBeFocused();
		await expect( values.nth( 0 ) ).toHaveAttribute(
			'aria-invalid',
			'true'
		);
		await expect( values.nth( 1 ) ).toHaveAttribute(
			'aria-invalid',
			'true'
		);
		await expect( values.nth( 0 ) ).toHaveAttribute(
			'aria-describedby',
			/.+/
		);
		for ( const [ index, otherOption ] of [
			[ 0, 2 ],
			[ 1, 1 ],
		] ) {
			const descriptions = await values
				.nth( index )
				.evaluate( ( input ) =>
					String( input.getAttribute( 'aria-describedby' ) || '' )
						.split( /\s+/u )
						.filter( Boolean )
						.map(
							( id ) =>
								document.getElementById( id )?.textContent || ''
						)
				);
			expect( descriptions.join( ' ' ) ).toContain(
				`Value “basic” is also used by option ${ otherOption }.`
			);
		}
		await expect( modal ).toContainText(
			'Value “basic” is also used by option 2.'
		);

		await values.nth( 1 ).fill( 'professional' );
		await expect( values.nth( 0 ) ).not.toHaveAttribute(
			'aria-invalid',
			'true'
		);
		await modal.getByRole( 'button', { name: 'Apply' } ).click();
		await expect( modal ).toHaveCount( 0 );
		await expect( fix ).toHaveCount( 0 );
		await expect( publish ).toBeEnabled();

		await editor.publishPost();
		await page.reload();
		await page.waitForFunction( () =>
			window.wp?.blocks?.getBlockType( 'pwforms/dropdown' )
		);
		const persisted = await page.evaluate( () => {
			const dropdown = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()[ 0 ].innerBlocks[ 0 ];
			return dropdown.attributes.options.map( ( option ) => ( {
				label: option.label,
				value: option.value,
			} ) );
		} );
		expect( persisted ).toEqual( [
			{ label: 'Basic', value: 'basic' },
			{ label: 'Professional', value: 'professional' },
		] );
	} );
} );
