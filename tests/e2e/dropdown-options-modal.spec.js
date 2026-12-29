/**
 * Dropdown options modal functional E2E tests.
 *
 * Verifies canvas preview, placeholder decoupling, open/close draft isolation,
 * focus restoration & trapping, add/edit/remove/reorder options, minimum option
 * guard, validation recovery, one-step Undo/Redo, custom formula preservation,
 * persistence across save/reload, frontend rendering & submission, narrow
 * viewport table-local scrolling, and RTL locale support.
 *
 * @package PressWOW\Forms\Tests
 */

const { test, expect } = require( './helpers/test-fixture' );
const {
	openDropdownOptionsModal,
	saveForm,
	waitForFormsEditorReady,
} = require( './helpers/editor' );
const {
	buttonsMarkup,
	fieldMarkup,
	getSubmissions,
	pageMarkup,
	seedForm,
	seedLandingPage,
} = require( './helpers/fixtures' );

const DESKTOP = { width: 1440, height: 1000 };
const LONG_LABEL =
	'An intentionally long option label that remains editable: Crème brûlée — الخيار العربي — 日本語の選択肢';
const INITIAL_OPTIONS = [
	{ value: 'ch', label: 'Switzerland', integrationProperty: 'preserve-me' },
	{ value: 'de', label: 'Germany' },
	{ value: 'accented', label: 'Crème brûlée' },
	{ value: 'arabic', label: 'الخيار العربي' },
];

const buildDropdownFormContent = ( dropdownOverrides = {} ) =>
	pageMarkup(
		[
			fieldMarkup( 'textfield', {
				fieldKey: 'name',
				label: 'Name',
				placeholder: 'Your name',
			} ),
			fieldMarkup( 'dropdown', {
				defaultValue: 'de',
				fieldKey: 'country',
				label: 'Country',
				options: INITIAL_OPTIONS,
				placeholder: 'Choose a country',
				showPlaceholder: true,
				...dropdownOverrides,
			} ),
			buttonsMarkup(),
		],
		{ pageIndex: 0, pageKey: 'dropdown-options-modal' }
	);

async function waitForEditorBlocks( page ) {
	await waitForFormsEditorReady( page );
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/dropdown' ) &&
			( window.wp?.data?.select( 'core/block-editor' )?.getBlocks()?.length || 0 ) > 0
	);
}

const selectDropdownBlock = ( page ) =>
	page.evaluate( () => {
		const flatten = ( blocks ) =>
			blocks.flatMap( ( b ) => [ b, ...flatten( b.innerBlocks || [] ) ] );
		const dropdown = flatten(
			window.wp.data.select( 'core/block-editor' ).getBlocks()
		).find( ( b ) => b.name === 'pwforms/dropdown' );
		if ( ! dropdown ) {
			throw new Error( 'Dropdown block is not present in the editor.' );
		}
		window.wp.data.dispatch( 'core/block-editor' ).selectBlock( dropdown.clientId );
	} );

const getDropdownAttributes = ( page ) =>
	page.evaluate( () => {
		const flatten = ( blocks ) =>
			blocks.flatMap( ( b ) => [ b, ...flatten( b.innerBlocks || [] ) ] );
		const dropdown = flatten(
			window.wp.data.select( 'core/block-editor' ).getBlocks()
		).find( ( b ) => b.name === 'pwforms/dropdown' );
		if ( ! dropdown ) {
			throw new Error( 'Dropdown block is not present in the editor.' );
		}
		return {
			defaultMode: dropdown.attributes.defaultMode || 'option',
			defaultValue: dropdown.attributes.defaultValue || '',
			fieldKey: dropdown.attributes.fieldKey || '',
			label: dropdown.attributes.label || '',
			options: dropdown.attributes.options,
			placeholder: dropdown.attributes.placeholder || '',
			showPlaceholder: dropdown.attributes.showPlaceholder !== false,
		};
	} );

async function openSeededDropdownEditor(
	{ admin, editor, page, requestUtils },
	{ title = 'Dropdown options modal', status = 'publish', dropdownOverrides = {} } = {}
) {
	const form = await seedForm( requestUtils, {
		status,
		title,
		content: buildDropdownFormContent( dropdownOverrides ),
	} );
	await page.setViewportSize( DESKTOP );
	await admin.editPost( form.id );
	await waitForEditorBlocks( page );
	await selectDropdownBlock( page );
	await editor.openDocumentSettingsSidebar();
	const trigger = page.getByRole( 'button', { name: 'Manage options', exact: true } );
	await expect( trigger ).toBeVisible();
	return { form, trigger };
}

const optionRows = ( modal ) => modal.locator( '.pwforms-dropdown-options-modal__row' );
const optionLabelInput = ( modal, index ) =>
	optionRows( modal ).nth( index ).locator( '.pwforms-dropdown-options-modal__label input' );
const optionValueInput = ( modal, index ) =>
	optionRows( modal ).nth( index ).locator( '.pwforms-dropdown-options-modal__value input' );
const modalButton = ( modal, name, exact = true ) => modal.getByRole( 'button', { name, exact } );

async function getModalOptions( modal ) {
	const count = await optionRows( modal ).count();
	const result = [];
	for ( let i = 0; i < count; i++ ) {
		result.push( {
			label: await optionLabelInput( modal, i ).inputValue(),
			value: await optionValueInput( modal, i ).inputValue(),
		} );
	}
	return result;
}

const activeElementInsideModal = ( page ) =>
	page.evaluate( () =>
		Boolean( document.activeElement?.closest?.( '.pwforms-dropdown-options-modal' ) )
	);

async function expectUndoRedoDropdown( page, beforeAttrs, afterAttrs ) {
	await page.evaluate( () => window.wp.data.dispatch( 'core/editor' ).undo() );
	await expect.poll( () => getDropdownAttributes( page ) ).toEqual( beforeAttrs );
	await page.evaluate( () => window.wp.data.dispatch( 'core/editor' ).redo() );
	await expect.poll( () => getDropdownAttributes( page ) ).toMatchObject( afterAttrs );
}

async function expectNoHorizontalOverflow( modal ) {
	const metrics = await modal.evaluate( ( modalEl ) => {
		const body = modalEl.querySelector( '.pwforms-dropdown-options-modal__body' );
		const tableScroll = modalEl.querySelector( '.pwforms-dropdown-options-modal__table-scroll' );
		const bodyRect = body.getBoundingClientRect();
		const scrollRect = tableScroll.getBoundingClientRect();
		return {
			docFits: document.documentElement.scrollWidth <= document.documentElement.clientWidth,
			bodyFits: document.body.scrollWidth <= document.body.clientWidth,
			modalFits: modalEl.scrollWidth <= modalEl.clientWidth + 1,
			tableInsideBody:
				scrollRect.left >= bodyRect.left - 1 && scrollRect.right <= bodyRect.right + 1,
		};
	} );
	expect( metrics ).toEqual( {
		docFits: true,
		bodyFits: true,
		modalFits: true,
		tableInsideBody: true,
	} );
}

async function expectRowLayoutAndOrder( modal, direction = 'ltr' ) {
	const rows = await modal.evaluate( ( modalEl ) =>
		Array.from( modalEl.querySelectorAll( '.pwforms-dropdown-options-modal__row' ) ).map(
			( row ) => {
				const rect = ( sel ) => row.querySelector( sel ).getBoundingClientRect();
				const labelBox = rect( '.pwforms-dropdown-options-modal__label input' );
				const valueBox = rect( '.pwforms-dropdown-options-modal__value input' );
				const btnBoxes = Array.from(
					row.querySelectorAll(
						'.pwforms-dropdown-options-modal__order button, .pwforms-dropdown-options-modal__remove button'
					)
				).map( ( btn ) => btn.getBoundingClientRect() );
				return {
					domOrder: Array.from( row.querySelectorAll( 'input, button' ) ).map( ( c ) =>
						c.tagName === 'INPUT' ? c.type : 'button'
					),
					verticalOverflow: row.scrollHeight > row.clientHeight + 1,
					alignedOneLine: [ valueBox, ...btnBoxes ].every(
						( b ) =>
							Math.abs( b.top - labelBox.top ) <= 1 &&
							Math.abs( b.bottom - labelBox.bottom ) <= 1
					),
					columnLefts: [
						rect( '.pwforms-dropdown-options-modal__label' ).left,
						rect( '.pwforms-dropdown-options-modal__value' ).left,
						rect( '.pwforms-dropdown-options-modal__order' ).left,
						rect( '.pwforms-dropdown-options-modal__remove' ).left,
					],
				};
			}
		)
	);

	expect( rows.length ).toBeGreaterThanOrEqual( 2 );
	for ( const row of rows ) {
		expect( row.domOrder ).toEqual( [ 'text', 'text', 'button', 'button', 'button' ] );
		expect( row.verticalOverflow ).toBe( false );
		expect( row.alignedOneLine ).toBe( true );
		for ( let i = 0; i < row.columnLefts.length - 1; i++ ) {
			if ( direction === 'rtl' ) {
				expect( row.columnLefts[ i ] ).toBeGreaterThan( row.columnLefts[ i + 1 ] );
			} else {
				expect( row.columnLefts[ i ] ).toBeLessThan( row.columnLefts[ i + 1 ] );
			}
		}
	}
}

test.describe( 'Dropdown options modal', () => {
	test( 'renders default preview on canvas, toggles placeholder, isolates cancelled drafts, and exposes accessible modal structure', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const { trigger } = await openSeededDropdownEditor(
			{ admin, editor, page, requestUtils },
			{ title: 'Dropdown canvas and draft isolation' }
		);
		await expect( trigger ).toHaveAttribute( 'aria-haspopup', 'dialog' );

		const readCanvas = () =>
			editor.canvas.locator( '.pwforms-field--dropdown' ).evaluate( ( dropdown ) => ( {
				editableText: Array.from(
					dropdown.querySelectorAll( '[contenteditable="true"]' )
				).map( ( el ) => el.textContent.trim() ),
				fallback:
					dropdown.querySelector( '.pwforms-dropdown-editor__value' )?.textContent?.trim() ||
					'',
				horizontalOverflow: dropdown.scrollWidth > dropdown.clientWidth + 1,
				optionEditorCount: dropdown.querySelectorAll(
					'.pwforms-options-table, .pwforms-field__choice'
				).length,
			} ) );

		expect( await readCanvas() ).toEqual( {
			editableText: [ 'Country' ],
			fallback: 'Germany',
			horizontalOverflow: false,
			optionEditorCount: 0,
		} );

		const sidebar = page.getByRole( 'region', { name: 'Editor settings' } );
		await sidebar.getByRole( 'checkbox', { name: 'Show placeholder option' } ).uncheck();
		await expect
			.poll( () => getDropdownAttributes( page ) )
			.toMatchObject( { showPlaceholder: false } );
		expect( await readCanvas() ).toMatchObject( {
			editableText: [ 'Country' ],
			fallback: 'Germany',
			optionEditorCount: 0,
		} );

		const beforeDraft = await getDropdownAttributes( page );
		for ( const dismiss of [
			{ label: 'Cancelled', run: ( m ) => modalButton( m, 'Cancel' ).click() },
			{ label: 'Escaped', run: () => page.keyboard.press( 'Escape' ) },
			{ label: 'Closed', run: ( m ) => modalButton( m, 'Close' ).click() },
		] ) {
			const { modal } = await openDropdownOptionsModal( page, editor );
			await optionLabelInput( modal, 0 ).fill( dismiss.label );
			await dismiss.run( modal );
			await expect( modal ).toBeHidden();
			await expect( trigger ).toBeFocused();
			expect( await getDropdownAttributes( page ) ).toEqual( beforeDraft );
		}

		const { modal } = await openDropdownOptionsModal( page, editor );
		await expect( optionRows( modal ) ).toHaveCount( INITIAL_OPTIONS.length );
		const tableScroll = modal.locator( '.pwforms-dropdown-options-modal__table-scroll' );
		expect(
			await tableScroll.evaluate( ( el ) => ( {
				tabIndex: el.tabIndex,
				hasAccessibleName: Boolean(
					el.getAttribute( 'aria-label' ) || el.getAttribute( 'aria-labelledby' )
				),
			} ) )
		).toEqual( { tabIndex: 0, hasAccessibleName: true } );
		await expect( modal.getByRole( 'radio' ) ).toHaveCount( 0 );
		await expect( modalButton( modal, 'Clear' ) ).toHaveCount( 0 );
		await expect( modal.getByRole( 'combobox' ) ).toHaveCount( 0 );
		await expectNoHorizontalOverflow( modal );
		await expectRowLayoutAndOrder( modal, 'ltr' );

		await modalButton( modal, 'Cancel' ).click();
		await expect( modal ).toBeHidden();
		expect( await getDropdownAttributes( page ) ).toEqual( beforeDraft );
	} );

	test( 'removing the default option clears defaultValue in one undoable step and enforces the 2-option minimum', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const { trigger } = await openSeededDropdownEditor(
			{ admin, editor, page, requestUtils },
			{ title: 'Dropdown default removal and minimum guard' }
		);
		const beforeDraft = await getDropdownAttributes( page );

		let { modal } = await openDropdownOptionsModal( page, editor );
		await modalButton( modal, 'Remove option 2', false ).click();
		await modalButton( modal, 'Apply' ).click();
		await expect( modal ).toBeHidden();
		await expect( trigger ).toBeFocused();

		const afterRemoval = {
			defaultValue: '',
			options: [ INITIAL_OPTIONS[ 0 ], INITIAL_OPTIONS[ 2 ], INITIAL_OPTIONS[ 3 ] ],
		};
		await expect.poll( () => getDropdownAttributes( page ) ).toMatchObject( afterRemoval );
		await expectUndoRedoDropdown( page, beforeDraft, afterRemoval );

		( { modal } = await openDropdownOptionsModal( page, editor ) );
		await modalButton( modal, 'Remove option 3', false ).click();
		await expect( optionRows( modal ) ).toHaveCount( 2 );
		await expect( modalButton( modal, 'Remove option 1', false ) ).toBeDisabled();
		await expect( modalButton( modal, 'Remove option 2', false ) ).toBeDisabled();
	} );

	test( 'persists edited, reordered, and multilingual options with validation recovery, focus trap, reload, and frontend submission', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const { form, trigger } = await openSeededDropdownEditor(
			{ admin, editor, page, requestUtils },
			{
				title: 'Dropdown modal full persistence',
				dropdownOverrides: { showPlaceholder: false },
			}
		);
		const attributesBeforeEdit = await getDropdownAttributes( page );

		const { modal } = await openDropdownOptionsModal( page, editor );
		await optionValueInput( modal, 1 ).fill( 'de-renamed' );
		await modalButton( modal, 'Move option 2 up', false ).click();
		await expect( optionLabelInput( modal, 0 ) ).toHaveValue( 'Germany' );
		await modalButton( modal, 'Remove option 3', false ).click();
		await modalButton( modal, 'Add option' ).click();
		const lastIndex = ( await optionRows( modal ).count() ) - 1;
		await optionLabelInput( modal, lastIndex ).fill( LONG_LABEL );
		await optionValueInput( modal, lastIndex ).fill( 'global-response' );

		expect( await getModalOptions( modal ) ).toEqual( [
			{ label: 'Germany', value: 'de-renamed' },
			{ label: 'Switzerland', value: 'ch' },
			{ label: 'الخيار العربي', value: 'arabic' },
			{ label: LONG_LABEL, value: 'global-response' },
		] );

		// Blank label blocks Apply, focuses invalid input, shows error, and leaves block untouched.
		await optionLabelInput( modal, 0 ).fill( '' );
		await modalButton( modal, 'Apply' ).click();
		await expect( modal ).toBeVisible();
		await expect( optionLabelInput( modal, 0 ) ).toBeFocused();
		await expect( optionLabelInput( modal, 0 ) ).toHaveAttribute( 'aria-invalid', 'true' );
		await expect( modal.locator( '.components-notice.is-error' ) ).toBeVisible();
		expect( await getDropdownAttributes( page ) ).toEqual( attributesBeforeEdit );

		await optionLabelInput( modal, 0 ).fill( 'Germany' );
		await modalButton( modal, 'Apply' ).focus();
		await page.keyboard.press( 'Tab' );
		expect( await activeElementInsideModal( page ) ).toBe( true );
		await modalButton( modal, 'Close' ).focus();
		await page.keyboard.press( 'Shift+Tab' );
		expect( await activeElementInsideModal( page ) ).toBe( true );

		await modalButton( modal, 'Apply' ).click();
		await expect( modal ).toBeHidden();
		await expect( trigger ).toBeFocused();

		const applied = await getDropdownAttributes( page );
		expect( applied ).toMatchObject( {
			defaultValue: 'de-renamed',
			fieldKey: 'country',
			label: 'Country',
			options: [
				{ label: 'Germany', value: 'de-renamed' },
				{ integrationProperty: 'preserve-me', label: 'Switzerland', value: 'ch' },
				{ label: 'الخيار العربي', value: 'arabic' },
				{ label: LONG_LABEL, value: 'global-response' },
			],
			showPlaceholder: false,
		} );
		expect( applied.options.some( ( o ) => '_editorKey' in o ) ).toBe( false );
		await expectUndoRedoDropdown( page, attributesBeforeEdit, applied );

		await saveForm( page );
		await page.reload();
		await waitForEditorBlocks( page );
		await expect.poll( () => getDropdownAttributes( page ) ).toEqual( applied );

		const saved = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ form.id }`,
			params: { context: 'edit' },
		} );
		expect( saved.content.raw ).toContain( '"defaultValue":"de-renamed"' );
		expect( saved.content.raw ).toContain( '"integrationProperty":"preserve-me"' );
		expect( saved.content.raw ).not.toContain( '_editorKey' );

		const landing = await seedLandingPage( requestUtils, {
			title: 'Dropdown options frontend',
			formId: form.id,
		} );
		await page.goto( landing.link );
		const frontendDropdown = page.getByLabel( 'Country' );
		await expect( frontendDropdown ).toBeVisible();
		await expect( frontendDropdown ).toHaveValue( 'de-renamed' );
		await expect( frontendDropdown.locator( 'option' ) ).toHaveCount( 4 );
		await expect( frontendDropdown.locator( 'option[value=""]' ) ).toHaveCount( 0 );
		expect(
			await frontendDropdown
				.locator( 'option' )
				.evaluateAll( ( opts ) => opts.map( ( o ) => o.textContent.trim() ) )
		).toEqual( [ 'Germany', 'Switzerland', 'الخيار العربي', LONG_LABEL ] );

		await frontendDropdown.selectOption( 'global-response' );
		const formEl = page.locator( '[data-pwforms-form]' );
		const urlBeforeSubmit = page.url();
		const submissionResponse = page.waitForResponse(
			( res ) =>
				res.url().includes( '/pwforms/v1/submissions' ) &&
				res.request().method() === 'POST'
		);
		await page.getByRole( 'button', { name: 'Submit', exact: true } ).click();
		expect( ( await submissionResponse ).status() ).toBe( 200 );

		const statusMessage = formEl.locator( '[data-pwforms-status-message]' );
		await expect( statusMessage ).toHaveClass( /is-success/ );
		await expect( statusMessage ).toBeFocused();
		await expect( formEl ).not.toHaveAttribute( 'aria-busy', 'true' );
		expect( page.url() ).toBe( urlBeforeSubmit );

		await expect
			.poll( async () => {
				const submissions = await getSubmissions( requestUtils );
				return submissions.find( ( s ) => s.meta._pwforms_form_id === form.id )?.meta
					._pwforms_payload.country;
			} )
			.toBe( 'global-response' );
	} );

	test( 'preserves a custom formula default across modal option edits', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const formula = '=(toUpper(%country%))';
		const { trigger } = await openSeededDropdownEditor(
			{ admin, editor, page, requestUtils },
			{
				title: 'Dropdown custom formula default',
				dropdownOverrides: { defaultMode: 'custom', defaultValue: formula },
			}
		);

		const { modal } = await openDropdownOptionsModal( page, editor );
		await expect( modal.getByRole( 'radio' ) ).toHaveCount( 0 );
		await expect( modalButton( modal, 'Clear' ) ).toHaveCount( 0 );
		await optionLabelInput( modal, 0 ).fill( 'Swiss option' );
		await modalButton( modal, 'Apply' ).click();
		await expect( modal ).toBeHidden();
		await expect( trigger ).toBeFocused();

		await expect
			.poll( () => getDropdownAttributes( page ) )
			.toMatchObject( {
				defaultMode: 'custom',
				defaultValue: formula,
				options: [
					{ ...INITIAL_OPTIONS[ 0 ], label: 'Swiss option' },
					...INITIAL_OPTIONS.slice( 1 ),
				],
			} );
	} );

	test( 'reflows across narrow viewports with pinned footer, table-local scroll, and keyboard reachability', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await openSeededDropdownEditor(
			{ admin, editor, page, requestUtils },
			{ title: 'Dropdown modal responsive reflow' }
		);
		const { modal } = await openDropdownOptionsModal( page, editor );

		for ( const { viewport, requiresLocalScroll } of [
			{ viewport: { width: 320, height: 800 }, requiresLocalScroll: true },
			{ viewport: { width: 720, height: 900 }, requiresLocalScroll: true },
			{ viewport: { width: 782, height: 900 }, requiresLocalScroll: false },
		] ) {
			await page.setViewportSize( viewport );
			const tableScroll = modal.locator( '.pwforms-dropdown-options-modal__table-scroll' );
			await tableScroll.evaluate( ( region ) => {
				region.scrollLeft = 0;
				region.ownerDocument.activeElement?.blur();
			} );

			await expectNoHorizontalOverflow( modal );
			await expectRowLayoutAndOrder( modal, 'ltr' );

			const scrollMetrics = await tableScroll.evaluate( ( region ) => ( {
				overflowX: window.getComputedStyle( region ).overflowX,
				scrollWidth: region.scrollWidth,
				clientWidth: region.clientWidth,
			} ) );
			expect( [ 'auto', 'scroll' ] ).toContain( scrollMetrics.overflowX );
			if ( requiresLocalScroll ) {
				expect( scrollMetrics.scrollWidth ).toBeGreaterThan( scrollMetrics.clientWidth );
			} else {
				expect( scrollMetrics.scrollWidth ).toBeLessThanOrEqual(
					scrollMetrics.clientWidth
				);
			}

			const footer = modal.locator( '.pwforms-dropdown-options-modal__footer' );
			const footerBeforeScroll = await footer.boundingBox();
			await modal
				.locator( '.pwforms-dropdown-options-modal__body' )
				.evaluate( ( body ) => {
					body.scrollTop = body.scrollHeight;
				} );
			expect( await footer.boundingBox() ).toEqual( footerBeforeScroll );

			if ( requiresLocalScroll ) {
				await tableScroll.evaluate( ( region ) => {
					region.scrollLeft = 0;
				} );
				await tableScroll.focus();
				await expect( tableScroll ).toBeFocused();
				const lastRemove = optionRows( modal )
					.last()
					.locator( '.pwforms-dropdown-options-modal__remove' )
					.getByRole( 'button' );
				const targetLabel = await lastRemove.getAttribute( 'aria-label' );
				for ( let press = 0; press < 30; press++ ) {
					await page.keyboard.press( 'Tab' );
					if (
						( await page.evaluate( () =>
							document.activeElement?.getAttribute( 'aria-label' )
						) ) === targetLabel
					) {
						break;
					}
				}
				await expect( lastRemove ).toBeFocused();
				expect(
					await lastRemove.evaluate( ( btn ) => {
						const r = btn
							.closest( '.pwforms-dropdown-options-modal__table-scroll' )
							.getBoundingClientRect();
						const b = btn.getBoundingClientRect();
						return b.left >= r.left - 1 && b.right <= r.right + 1;
					} )
				).toBe( true );
			}
		}
	} );

	test( 'preserves option order, RTL column direction, and containment in Arabic locale', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const form = await seedForm( requestUtils, {
			status: 'draft',
			title: 'Dropdown modal RTL locale',
			content: buildDropdownFormContent(),
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/settings',
			data: { language: 'ar' },
		} );
		try {
			await page.setViewportSize( DESKTOP );
			await admin.editPost( form.id );
			await waitForEditorBlocks( page );
			await selectDropdownBlock( page );
			await page.evaluate( () =>
				window.wp.data
					.dispatch( 'core/edit-post' )
					.openGeneralSidebar( 'edit-post/block' )
			);

			const trigger = page.getByRole( 'button', { name: 'Manage options', exact: true } );
			await expect( trigger ).toBeVisible();
			await trigger.click();
			const modal = page.locator( '.pwforms-dropdown-options-modal' );
			await expect( modal ).toBeVisible();

			await optionLabelInput( modal, 0 ).fill( LONG_LABEL );
			await optionValueInput( modal, 0 ).fill( 'long-safe-value' );

			expect(
				await modal.evaluate( ( el ) => window.getComputedStyle( el ).direction )
			).toBe( 'rtl' );
			expect( ( await getModalOptions( modal ) ).map( ( o ) => o.label ) ).toEqual( [
				LONG_LABEL,
				'Germany',
				'Crème brûlée',
				'الخيار العربي',
			] );
			await expectRowLayoutAndOrder( modal, 'rtl' );
			await expectNoHorizontalOverflow( modal );
		} finally {
			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: { language: '' },
			} );
		}
	} );
} );
