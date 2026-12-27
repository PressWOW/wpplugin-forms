/**
 * PressWOW Forms field typography E2E coverage.
 *
 * @package
 */

const fs = require( 'fs' );
const path = require( 'path' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const ARTIFACTS = path.join( __dirname, 'artifacts', 'field-typography' );
const DESKTOP = { width: 1440, height: 1000 };
const MOBILE = { width: 320, height: 800 };

async function deleteExistingForms( requestUtils ) {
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

async function waitForFormsEditorReady( page ) {
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/page' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/textfield' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/textarea' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/single-checkbox' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/multiple-checkboxes' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/radio-buttons' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/dropdown' ) &&
			window.wp?.data?.select( 'core/block-editor' )
	);
}

async function seedTypographyFixture( page ) {
	return page.evaluate( () => {
		const { createBlock } = window.wp.blocks;
		const preset = { fontSize: 'large' };
		const custom = {
			style: { typography: { fontSize: '30px' } },
		};
		const choices = [
			{ value: 'one', label: 'First option' },
			{ value: 'two', label: 'Second option' },
		];
		const textfield = createBlock( 'pwforms/textfield', {
			fieldKey: 'typography_text',
			label: 'Typography text',
			placeholder: 'Text value',
		} );
		const textarea = createBlock( 'pwforms/textarea', {
			...custom,
			fieldKey: 'typography_message',
			label: 'Typography message',
			placeholder: 'Message value',
		} );
		const dropdown = createBlock( 'pwforms/dropdown', {
			...preset,
			fieldKey: 'typography_dropdown',
			label: 'Typography dropdown',
			placeholder: 'Choose a value',
			options: choices,
		} );
		const radio = createBlock( 'pwforms/radio-buttons', {
			fieldKey: 'typography_radio',
			label: 'Typography radio',
			options: choices,
		} );
		const multiple = createBlock( 'pwforms/multiple-checkboxes', {
			...preset,
			fieldKey: 'typography_multiple',
			label: 'Typography multiple',
			options: choices,
		} );
		const single = createBlock( 'pwforms/single-checkbox', {
			...custom,
			fieldKey: 'typography_consent',
			label: 'Typography consent',
			value: 'yes',
		} );
		const pageBlock = createBlock(
			'pwforms/page',
			{ pageIndex: 0, pageKey: 'typography' },
			[ textfield, textarea, dropdown, radio, multiple, single ]
		);

		window.wp.data.dispatch( 'core/editor' ).editPost( {
			meta: { _pwforms_label_position: 'top' },
		} );
		window.wp.data
			.dispatch( 'core/block-editor' )
			.resetBlocks( [ pageBlock ] );
		window.wp.data
			.dispatch( 'core/block-editor' )
			.selectBlock( textfield.clientId );

		return {
			textfield: textfield.clientId,
			radio: radio.clientId,
		};
	} );
}

async function openBlockStyles( page, editor ) {
	await editor.openDocumentSettingsSidebar();
	const sidebar = page.getByRole( 'region', { name: 'Editor settings' } );
	await expect( sidebar ).toBeVisible();
	const stylesTab = sidebar.getByRole( 'tab', {
		name: 'Styles',
		exact: true,
	} );
	if ( await stylesTab.isVisible().catch( () => false ) ) {
		await stylesTab.click();
	}
	return sidebar;
}

async function closeSettingsSidebar( page ) {
	await page.evaluate( () => {
		const editorStore = window.wp?.data?.select( 'core/edit-post' );
		if ( editorStore?.isEditorSidebarOpened?.() ) {
			window.wp.data.dispatch( 'core/edit-post' ).closeGeneralSidebar();
		}
	} );
	await page.waitForFunction(
		() =>
			! window.wp?.data
				?.select( 'core/edit-post' )
				?.isEditorSidebarOpened?.()
	);
}

async function revealFontSizePicker( page, sidebar ) {
	const picker = sidebar.locator( '.components-font-size-picker' ).first();
	if ( ! ( await picker.isVisible().catch( () => false ) ) ) {
		await sidebar
			.getByRole( 'button', {
				name: 'Typography options',
				exact: true,
			} )
			.click();
		await page
			.getByRole( 'menuitemcheckbox', {
				name: /^(?:Show Size|Size, show)$/,
			} )
			.first()
			.click();
		const openMenuItem = page
			.getByRole( 'menuitemcheckbox', {
				name: /^(?:Hide and reset Size|Size, hide and reset)$/,
			} )
			.first();
		if ( await openMenuItem.isVisible().catch( () => false ) ) {
			await page.keyboard.press( 'Escape' );
		}
	}
	await expect( picker ).toBeVisible();
	return picker;
}

async function resetFontSize( page, sidebar ) {
	await sidebar
		.getByRole( 'button', {
			name: 'Typography options',
			exact: true,
		} )
		.click();
	await page
		.getByRole( 'menuitemcheckbox', {
			name: /^(?:Hide and reset Size|Size, hide and reset)$/,
		} )
		.first()
		.click();
	const openMenuItem = page
		.getByRole( 'menuitemcheckbox', {
			name: /^(?:Show Size|Size, show)$/,
		} )
		.first();
	if ( await openMenuItem.isVisible().catch( () => false ) ) {
		await page.keyboard.press( 'Escape' );
	}
}

async function chooseLargePreset( page, picker ) {
	const radio = picker.getByRole( 'radio', {
		name: 'Large',
		exact: true,
	} );
	if ( await radio.isVisible().catch( () => false ) ) {
		await radio.check();
		return;
	}

	const button = picker.getByRole( 'button', {
		name: 'Large',
		exact: true,
	} );
	if ( await button.isVisible().catch( () => false ) ) {
		await button.click();
		return;
	}

	const select = picker.getByRole( 'combobox', {
		name: 'Font size',
		exact: true,
	} );
	await select.click();
	await page.getByRole( 'option', { name: /Large/ } ).click();
}

async function chooseCustomSize( picker, value ) {
	await picker
		.getByRole( 'button', { name: 'Set custom size', exact: true } )
		.click();
	await picker
		.getByRole( 'combobox', { name: 'Select unit', exact: true } )
		.selectOption( 'px' );
	const input = picker.getByRole( 'spinbutton', {
		name: 'Font size',
		exact: true,
	} );
	await input.fill( String( value ) );
	await input.blur();
}

async function blockAttributesByLabel( page ) {
	return page.evaluate( () => {
		const flatten = ( blocks ) =>
			blocks.flatMap( ( block ) => [
				block,
				...flatten( block.innerBlocks || [] ),
			] );
		return Object.fromEntries(
			flatten( window.wp.data.select( 'core/block-editor' ).getBlocks() )
				.filter( ( block ) => block.attributes?.label )
				.map( ( block ) => [
					block.attributes.label,
					block.attributes,
				] )
		);
	} );
}

async function editorFieldMetrics( editor, clientId, textSelector ) {
	return editor.canvas
		.locator( `[data-block="${ clientId }"]` )
		.evaluate( ( field, selector ) => {
			const view = field.ownerDocument.defaultView;
			const text = field.querySelector( selector );
			const label = field.querySelector(
				'.pwforms-field:not(.pwforms-field--single-checkbox) > .pwforms-field__label'
			);
			const glyph = field.querySelector(
				'.pwforms-field__choice input, .pwforms-field--single-checkbox > input'
			);
			return {
				rootFontSize: view.getComputedStyle( field ).fontSize,
				textFontSize: view.getComputedStyle( text ).fontSize,
				labelFontSize: label
					? view.getComputedStyle( label ).fontSize
					: null,
				glyphWidth: glyph
					? parseFloat( view.getComputedStyle( glyph ).width )
					: null,
			};
		}, textSelector );
}

async function collectEditorMetrics( editor ) {
	return editor.canvas.locator( 'body' ).evaluate( ( body ) => {
		const doc = body.ownerDocument;
		const view = doc.defaultView;
		const specs = [
			{
				kind: 'textfield',
				root: '.pwforms-field--textfield',
				text: '.pwforms-field__control',
				size: 'preset',
			},
			{
				kind: 'textarea',
				root: '.pwforms-field--textarea',
				text: '.pwforms-field__control',
				size: 'custom',
			},
			{
				kind: 'dropdown',
				root: '.pwforms-field--dropdown',
				text: '.pwforms-field__control',
				size: 'preset',
			},
			{
				kind: 'radio',
				root: '.pwforms-field--radio-buttons',
				text: '.pwforms-field__choice span',
				size: 'custom',
			},
			{
				kind: 'multiple',
				root: '.pwforms-field--multiple-checkboxes',
				text: '.pwforms-field__choice span',
				size: 'preset',
			},
			{
				kind: 'single',
				root: '.pwforms-field--single-checkbox',
				text: '.pwforms-field__label',
				size: 'custom',
			},
		];
		const wrappers = Array.from(
			doc.querySelectorAll( '.pwforms-field-editor' )
		);
		const fields = specs.map( ( spec ) => {
			const wrapper = wrappers.find( ( candidate ) =>
				candidate.querySelector( spec.root )
			);
			const field = wrapper.querySelector( spec.root );
			const text = field.querySelector( spec.text );
			const label =
				spec.kind === 'single'
					? null
					: field.querySelector( ':scope > .pwforms-field__label' );
			const wrapperBox = wrapper.getBoundingClientRect();
			const textBox = text.getBoundingClientRect();
			return {
				kind: spec.kind,
				size: spec.size,
				className: wrapper.className,
				style: wrapper.getAttribute( 'style' ) || '',
				rootFontSize: view.getComputedStyle( wrapper ).fontSize,
				textFontSize: view.getComputedStyle( text ).fontSize,
				labelFontSize: label
					? view.getComputedStyle( label ).fontSize
					: null,
				contained:
					textBox.left >= wrapperBox.left - 1 &&
					textBox.right <= wrapperBox.right + 1,
				wrapperContained:
					wrapperBox.left >= -1 &&
					wrapperBox.right <= doc.documentElement.clientWidth + 1,
			};
		} );
		const glyphs = Array.from(
			doc.querySelectorAll(
				'.pwforms-field__choice input, .pwforms-field--single-checkbox > input'
			)
		).map( ( glyph ) => ( {
			width: parseFloat( view.getComputedStyle( glyph ).width ),
			height: parseFloat( view.getComputedStyle( glyph ).height ),
		} ) );
		const tokenProbe = doc.createElement( 'span' );
		tokenProbe.style.display = 'block';
		tokenProbe.style.width = 'var(--pwforms-choice-control-size)';
		wrappers[ 0 ].appendChild( tokenProbe );
		const choiceTokenSize = parseFloat(
			view.getComputedStyle( tokenProbe ).width
		);
		tokenProbe.remove();
		return {
			fields,
			glyphs,
			choiceTokenSize,
			overflow:
				doc.documentElement.scrollWidth -
				doc.documentElement.clientWidth,
		};
	} );
}

async function collectFrontendMetrics( page ) {
	return page.locator( '.pwforms-form' ).evaluate( ( form ) => {
		const view = form.ownerDocument.defaultView;
		const specs = [
			{
				kind: 'textfield',
				root: '.pwforms-field--textfield',
				text: '.pwforms-field__control',
				size: 'preset',
			},
			{
				kind: 'textarea',
				root: '.pwforms-field--textarea',
				text: '.pwforms-field__control',
				size: 'custom',
			},
			{
				kind: 'dropdown',
				root: '.pwforms-field--dropdown',
				text: '.pwforms-field__control',
				size: 'preset',
			},
			{
				kind: 'radio',
				root: '.pwforms-field--radio-buttons',
				text: '.pwforms-field__choice span',
				size: 'custom',
			},
			{
				kind: 'multiple',
				root: '.pwforms-field--multiple-checkboxes',
				text: '.pwforms-field__choice span',
				size: 'preset',
			},
			{
				kind: 'single',
				root: '.pwforms-field--single-checkbox',
				text: '.pwforms-field__label',
				size: 'custom',
			},
		];
		const fields = specs.map( ( spec ) => {
			const root = form.querySelector( spec.root );
			const text = root.querySelector( spec.text );
			const label =
				spec.kind === 'single'
					? null
					: root.querySelector( ':scope > .pwforms-field__label' );
			const rootBox = root.getBoundingClientRect();
			const textBox = text.getBoundingClientRect();
			return {
				kind: spec.kind,
				size: spec.size,
				className: root.className,
				style: root.getAttribute( 'style' ) || '',
				rootFontSize: view.getComputedStyle( root ).fontSize,
				textFontSize: view.getComputedStyle( text ).fontSize,
				labelFontSize: label
					? view.getComputedStyle( label ).fontSize
					: null,
				contained:
					textBox.left >= rootBox.left - 1 &&
					textBox.right <= rootBox.right + 1,
			};
		} );
		const glyphs = Array.from(
			form.querySelectorAll(
				'.pwforms-field__choice input, .pwforms-field--single-checkbox > input'
			)
		).map( ( glyph ) => ( {
			width: parseFloat( view.getComputedStyle( glyph ).width ),
			height: parseFloat( view.getComputedStyle( glyph ).height ),
		} ) );
		const tokenProbe = form.ownerDocument.createElement( 'span' );
		tokenProbe.style.display = 'block';
		tokenProbe.style.width = 'var(--pwforms-choice-control-size)';
		form.appendChild( tokenProbe );
		const choiceTokenSize = parseFloat(
			view.getComputedStyle( tokenProbe ).width
		);
		tokenProbe.remove();
		return {
			fields,
			glyphs,
			choiceTokenSize,
			overflow:
				form.ownerDocument.documentElement.scrollWidth -
				form.ownerDocument.documentElement.clientWidth,
		};
	} );
}

function expectFrontendTypography( metrics ) {
	const presetSize = parseFloat(
		metrics.fields.find( ( field ) => field.kind === 'textfield' )
			.textFontSize
	);
	const customSize = parseFloat(
		metrics.fields.find( ( field ) => field.kind === 'textarea' )
			.textFontSize
	);
	for ( const field of metrics.fields ) {
		const textSize = parseFloat( field.textFontSize );
		if ( field.size === 'custom' ) {
			expect( textSize ).toBeCloseTo( customSize, 1 );
			expect( field.style ).toContain( 'font-size' );
			expect( field.style ).toContain( 'clamp(' );
		} else {
			expect( textSize ).toBeCloseTo( presetSize, 1 );
			expect( field.className ).toContain( 'has-large-font-size' );
		}
		expect( field.rootFontSize ).toBe( field.textFontSize );
		expect( field.contained ).toBe( true );
		if ( field.labelFontSize ) {
			expect( field.labelFontSize ).toBe( field.rootFontSize );
		}
	}
	for ( const glyph of metrics.glyphs ) {
		expect( glyph.width ).toBeCloseTo( metrics.choiceTokenSize, 1 );
		expect( glyph.height ).toBeCloseTo( metrics.choiceTokenSize, 1 );
	}
	expect( metrics.overflow ).toBeLessThanOrEqual( 0 );
}

function expectEditorTypography( metrics ) {
	expect( metrics.fields ).toHaveLength( 6 );
	const presetSize = parseFloat(
		metrics.fields.find( ( field ) => field.kind === 'textfield' )
			.textFontSize
	);
	const customSize = parseFloat(
		metrics.fields.find( ( field ) => field.kind === 'textarea' )
			.textFontSize
	);
	for ( const field of metrics.fields ) {
		const textSize = parseFloat( field.textFontSize );
		if ( field.size === 'custom' ) {
			expect( textSize ).toBeCloseTo( customSize, 1 );
			expect( field.style ).toContain( 'font-size' );
			expect( field.style ).toContain( 'clamp(' );
		} else {
			expect( textSize ).toBeCloseTo( presetSize, 1 );
			expect( field.className ).toContain( 'has-large-font-size' );
		}
		expect( field.rootFontSize ).toBe( field.textFontSize );
		expect( field.contained ).toBe( true );
		expect( field.wrapperContained ).toBe( true );
		if ( field.labelFontSize ) {
			expect( field.labelFontSize ).toBe( field.rootFontSize );
		}
	}
	for ( const glyph of metrics.glyphs ) {
		expect( glyph.width ).toBeCloseTo( metrics.choiceTokenSize, 1 );
		expect( glyph.height ).toBeCloseTo( metrics.choiceTokenSize, 1 );
	}
	expect( metrics.overflow ).toBeLessThanOrEqual( 0 );
}

test.describe( 'PressWOW Forms field typography', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		fs.mkdirSync( ARTIFACTS, { recursive: true } );
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.deleteAllPages();
		await deleteExistingForms( requestUtils );
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await requestUtils.deleteAllPages();
		await deleteExistingForms( requestUtils );
	} );

	test( 'Core font sizes style field text and labels across the editor and frontend without resizing glyphs', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await page.setViewportSize( DESKTOP );
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Field Typography E2E',
		} );
		await waitForFormsEditorReady( page );
		const fixture = await seedTypographyFixture( page );
		const baselineTextMetrics = await editorFieldMetrics(
			editor,
			fixture.textfield,
			'.pwforms-field__control'
		);

		const sidebar = await openBlockStyles( page, editor );
		const textPicker = await revealFontSizePicker( page, sidebar );
		await chooseLargePreset( page, textPicker );
		await expect
			.poll( async () => {
				const attributes = await blockAttributesByLabel( page );
				return attributes[ 'Typography text' ]?.fontSize;
			} )
			.toBe( 'large' );

		const textMetrics = await editorFieldMetrics(
			editor,
			fixture.textfield,
			'.pwforms-field__control'
		);
		expect( textMetrics.textFontSize ).toBe( textMetrics.rootFontSize );
		expect( textMetrics.labelFontSize ).toBe( textMetrics.rootFontSize );

		await resetFontSize( page, sidebar );
		await expect
			.poll( async () => {
				const attributes = await blockAttributesByLabel( page );
				return attributes[ 'Typography text' ]?.fontSize;
			} )
			.toBeUndefined();
		const resetTextMetrics = await editorFieldMetrics(
			editor,
			fixture.textfield,
			'.pwforms-field__control'
		);
		expect( resetTextMetrics.textFontSize ).toBe(
			baselineTextMetrics.textFontSize
		);

		const restoredTextPicker = await revealFontSizePicker( page, sidebar );
		await chooseLargePreset( page, restoredTextPicker );
		await expect
			.poll( async () => {
				const attributes = await blockAttributesByLabel( page );
				return attributes[ 'Typography text' ]?.fontSize;
			} )
			.toBe( 'large' );

		const radioBefore = await editorFieldMetrics(
			editor,
			fixture.radio,
			'.pwforms-field__choice span'
		);
		await page.evaluate( ( clientId ) => {
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( clientId );
		}, fixture.radio );
		await expect
			.poll( () =>
				page.evaluate( () =>
					window.wp.data
						.select( 'core/block-editor' )
						.getSelectedBlockClientId()
				)
			)
			.toBe( fixture.radio );
		const radioSidebar = await openBlockStyles( page, editor );
		const radioPicker = await revealFontSizePicker( page, radioSidebar );
		await chooseCustomSize( radioPicker, 30 );
		await expect
			.poll( async () => {
				const attributes = await blockAttributesByLabel( page );
				return attributes[ 'Typography radio' ]?.style?.typography
					?.fontSize;
			} )
			.toBe( '30px' );

		const radioMetrics = await editorFieldMetrics(
			editor,
			fixture.radio,
			'.pwforms-field__choice span'
		);
		expect( radioMetrics.textFontSize ).toBe( radioMetrics.rootFontSize );
		expect( radioMetrics.labelFontSize ).toBe( radioMetrics.rootFontSize );
		expect( radioMetrics.glyphWidth ).toBe( radioBefore.glyphWidth );

		await page.screenshot( {
			animations: 'disabled',
			path: path.join( ARTIFACTS, 'editor-1440x1000.png' ),
		} );

		await closeSettingsSidebar( page );
		await page.setViewportSize( MOBILE );
		const narrowPage = editor.canvas
			.locator( '.pwforms-page-editor' )
			.first();
		await expect( narrowPage ).toBeVisible();
		await narrowPage.scrollIntoViewIfNeeded();
		const narrowEditorMetrics = await collectEditorMetrics( editor );
		expectEditorTypography( narrowEditorMetrics );
		await page.screenshot( {
			animations: 'disabled',
			fullPage: true,
			path: path.join( ARTIFACTS, 'editor-320x800.png' ),
		} );
		await page.setViewportSize( DESKTOP );

		await editor.saveDraft();
		const formId = Number(
			new URL( page.url() ).searchParams.get( 'post' )
		);
		await page.reload();
		await waitForFormsEditorReady( page );
		const reloaded = await blockAttributesByLabel( page );
		expect( reloaded[ 'Typography text' ].fontSize ).toBe( 'large' );
		expect( reloaded[ 'Typography radio' ].style.typography.fontSize ).toBe(
			'30px'
		);

		const reloadedIds = await page.evaluate( () => {
			const flatten = ( blocks ) =>
				blocks.flatMap( ( block ) => [
					block,
					...flatten( block.innerBlocks || [] ),
				] );
			return Object.fromEntries(
				flatten(
					window.wp.data.select( 'core/block-editor' ).getBlocks()
				)
					.filter( ( block ) => block.attributes?.label )
					.map( ( block ) => [
						block.attributes.label,
						block.clientId,
					] )
			);
		} );
		const reloadedTextMetrics = await editorFieldMetrics(
			editor,
			reloadedIds[ 'Typography text' ],
			'.pwforms-field__control'
		);
		const reloadedRadioMetrics = await editorFieldMetrics(
			editor,
			reloadedIds[ 'Typography radio' ],
			'.pwforms-field__choice span'
		);
		expect( reloadedTextMetrics.textFontSize ).toBe(
			reloadedTextMetrics.rootFontSize
		);
		expect( reloadedRadioMetrics.textFontSize ).toBe(
			reloadedRadioMetrics.rootFontSize
		);
		expect( reloadedRadioMetrics.labelFontSize ).toBe(
			reloadedRadioMetrics.rootFontSize
		);

		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ formId }`,
			data: { status: 'publish' },
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Field Typography Landing',
			content: `<!-- wp:pwforms/form {"formId":${ formId }} /-->`,
		} );

		let desktopFrontendMetrics;
		for ( const [ viewport, artifact ] of [
			[ DESKTOP, 'frontend-1440x1000.png' ],
			[ MOBILE, 'frontend-320x800.png' ],
		] ) {
			await page.setViewportSize( viewport );
			await page.goto( landing.link );
			await expect( page.locator( '.pwforms-form' ) ).toBeVisible();
			const metrics = await collectFrontendMetrics( page );
			expectFrontendTypography( metrics );
			if ( viewport === DESKTOP ) {
				desktopFrontendMetrics = metrics;
			} else {
				for ( const mobileField of metrics.fields.filter(
					( field ) => field.size === 'custom'
				) ) {
					const desktopField = desktopFrontendMetrics.fields.find(
						( field ) => field.kind === mobileField.kind
					);
					expect(
						parseFloat( mobileField.textFontSize )
					).toBeLessThan( parseFloat( desktopField.textFontSize ) );
				}
			}
			await page.screenshot( {
				animations: 'disabled',
				fullPage: true,
				path: path.join( ARTIFACTS, artifact ),
			} );
		}
	} );
} );
