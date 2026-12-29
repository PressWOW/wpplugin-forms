/**
 * Choice fields, option diagnostics, selector stability, and field transforms.
 *
 * Covers frontend choice layout & placeholder decoupling, blank/duplicate option
 * validation and recovery across Radio/Checkbox/Dropdown fields, unstable
 * selector regressions, choice transform default mapping, and field transform
 * validation & attribute reconciliation through Undo/Redo and submission.
 *
 * @package PressWOW\Forms\Tests
 */

const { test, expect } = require( './helpers/test-fixture' );
const { saveForm, waitForFormsEditorReady } = require( './helpers/editor' );
const {
	buttonsMarkup, embedMarkup, fieldMarkup, getSubmissions,
	pageMarkup, seedForm, seedFormAndPage, seedLandingPage, uuid, validationRule,
} = require( './helpers/fixtures' );

const CHOICE_LAYOUT_CONTENT = [
	fieldMarkup( 'textfield', { fieldKey: 'name', label: 'Your name', inputType: 'text' } ),
	fieldMarkup( 'multiple-checkboxes', {
		fieldKey: 'topics', label: 'Topics',
		options: [ { value: 'one', label: 'Option One' }, { value: 'two', label: 'Option Two' }, { value: 'three', label: 'Option Three' } ],
	} ),
	fieldMarkup( 'radio-buttons', {
		fieldKey: 'plan', label: 'Plan', defaultValue: 'pro',
		options: [ { value: 'basic', label: 'Basic' }, { value: 'pro', label: 'Pro' } ],
	} ),
	fieldMarkup( 'dropdown', {
		fieldKey: 'country', label: 'Country', showPlaceholder: false, defaultValue: 'de',
		options: [ { value: 'ch', label: 'Switzerland' }, { value: 'de', label: 'Germany' } ],
	} ),
	buttonsMarkup(),
].join( '' );

const SELECTOR_WARNING =
	'The useSelect hook returns different values when called with the same state and parameters';

async function waitForEditorBlocks( page ) {
	await waitForFormsEditorReady( page );
	await page.waitForFunction(
		() => ( window.wp?.data?.select( 'core/block-editor' )?.getBlocks()?.length || 0 ) > 0
	);
}

async function reloadEditor( page ) {
	await page.reload();
	await waitForEditorBlocks( page );
}

async function openFormAtFirstField( { admin, page }, formId ) {
	await admin.editPost( formId );
	await waitForEditorBlocks( page );
	await page.evaluate( () => {
		const block = window.wp.data.select( 'core/block-editor' ).getBlocks()[ 0 ].innerBlocks[ 0 ];
		window.wp.data.dispatch( 'core/block-editor' ).selectBlock( block.clientId );
	} );
}

const getEditorFields = ( page ) =>
	page.evaluate( () =>
		Object.fromEntries(
			window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()[ 0 ]
				.innerBlocks.filter( ( b ) => b.name.startsWith( 'pwforms/' ) )
				.map( ( b ) => [ b.name, b.attributes ] )
		)
	);

const getRawForm = ( requestUtils, formId ) =>
	requestUtils.rest( { path: `/wp/v2/pwforms_form/${ formId }`, params: { context: 'edit' } } );

async function expectSaveLocked( page, publishButton ) {
	await expect( publishButton ).toBeDisabled();
	await expect.poll( () =>
		page.evaluate( () => ( {
			save: window.wp.data.select( 'core/editor' ).isPostSavingLocked(),
			autosave: window.wp.data.select( 'core/editor' ).isPostAutosavingLocked(),
		} ) )
	).toEqual( { save: true, autosave: true } );
}

async function expandOptionsPanel( sidebar ) {
	const panel = sidebar.getByRole( 'button', { name: 'Options', exact: true } );
	if ( ( await panel.getAttribute( 'aria-expanded' ) ) !== 'true' ) {
		await panel.click();
	}
}

const getDescribedByText = ( locator ) =>
	locator.evaluate( ( el ) =>
		String( el.getAttribute( 'aria-describedby' ) || '' )
			.split( /\s+/u )
			.filter( Boolean )
			.map( ( id ) => document.getElementById( id )?.textContent || '' )
			.join( ' ' )
	);

async function transformViaToolbar( page, sourceLabel, targetLabel ) {
	const switcher = page
		.getByRole( 'toolbar', { name: 'Block tools' } )
		.getByRole( 'button', { name: sourceLabel, exact: true } );
	await expect( switcher ).toBeVisible();
	await switcher.click();
	const target = page.getByRole( 'menuitem', { name: targetLabel, exact: true } );
	await expect( target ).toBeVisible();
	await target.click();
}

async function expectUndoRedoRoundTrip( page, readState, beforeState, afterState ) {
	await expect.poll( readState ).toEqual( afterState );
	await page.getByRole( 'button', { name: 'Undo' } ).click();
	await expect.poll( readState ).toEqual( beforeState );
	await expect( page.getByRole( 'button', { name: 'Redo' } ) ).toBeEnabled();
	await page.getByRole( 'button', { name: 'Redo' } ).click();
	await expect.poll( readState ).toEqual( afterState );
}

async function openLanding( { page, requestUtils }, formId, title, embedAttrs = {} ) {
	const landing = await seedLandingPage( requestUtils, {
		title,
		content: embedMarkup( formId, embedAttrs ),
	} );
	await page.goto( landing.link );
	return landing;
}

async function submitAndExpectOk( page, buttonName = 'Send' ) {
	const resPromise = page.waitForResponse(
		( res ) =>
			res.url().includes( '/pwforms/v1/submissions' ) && res.request().method() === 'POST'
	);
	await page.getByRole( 'button', { name: buttonName } ).click();
	expect( ( await resPromise ).status() ).toBe( 200 );
}

async function waitForSubmission( requestUtils, formId, predicate = () => true ) {
	let matched = null;
	await expect.poll( async () => {
		const submissions = await getSubmissions( requestUtils );
		matched = submissions.find( ( s ) => s.meta._pwforms_form_id === formId && predicate( s ) ) || null;
		return Boolean( matched );
	} ).toBe( true );
	return matched;
}

const getBoxes = ( page, selectors ) =>
	page.evaluate( ( map ) =>
		Object.fromEntries(
			Object.entries( map ).map( ( [ key, sel ] ) => {
				const node = document.querySelector( `.pwforms-form ${ sel }` );
				const r = node ? node.getBoundingClientRect() : null;
				return [ key, r ? { left: r.left, top: r.top, bottom: r.bottom } : null ];
			} )
		),
	selectors );

test.describe( 'Choice field frontend layout and placeholder decoupling', () => {
	const visitLayoutForm = async ( { page, requestUtils }, position ) => {
		const { landing } = await seedFormAndPage( requestUtils, {
			title: `Choice Form (${ position })`,
			content: CHOICE_LAYOUT_CONTENT,
			meta: { _pwforms_label_position: position },
		} );
		await page.setViewportSize( { width: 1100, height: 1000 } );
		await page.goto( landing.link );
		await expect( page.locator( `.pwforms-form.pwforms-form--label-${ position }` ) ).toBeVisible();
	};

	test( 'label LEFT aligns choice-group legends with text labels and decouples dropdown placeholder from default', async ( { page, requestUtils } ) => {
		await visitLayoutForm( { page, requestUtils }, 'left' );
		await expect( page.locator( '.pwforms-field--radio-buttons > .pwforms-field__choices' ) ).toBeVisible();

		const boxes = await getBoxes( page, {
			textLabel: '.pwforms-field--textfield .pwforms-field__label',
			checkboxLegend: '.pwforms-field--multiple-checkboxes > .pwforms-field__label',
			radioLegend: '.pwforms-field--radio-buttons > .pwforms-field__label',
			choices: '.pwforms-field--radio-buttons > .pwforms-field__choices',
		} );
		expect( boxes.textLabel ).not.toBeNull();
		expect( Math.abs( boxes.checkboxLegend.left - boxes.textLabel.left ) ).toBeLessThanOrEqual( 1 );
		expect( Math.abs( boxes.radioLegend.left - boxes.textLabel.left ) ).toBeLessThanOrEqual( 1 );
		expect( boxes.choices.left ).toBeGreaterThan( boxes.radioLegend.left + 10 );

		const dropdown = page.locator( '.pwforms-field--dropdown select' );
		await expect( dropdown.locator( 'option[value=""]' ) ).toHaveCount( 0 );
		await expect( dropdown ).toHaveValue( 'de' );
	} );

	test( 'label TOP stacks choice-group legends above their options', async ( { page, requestUtils } ) => {
		await visitLayoutForm( { page, requestUtils }, 'top' );
		const { legend, choices } = await getBoxes( page, {
			legend: '.pwforms-field--radio-buttons > .pwforms-field__label',
			choices: '.pwforms-field--radio-buttons > .pwforms-field__choices',
		} );
		expect( choices.top ).toBeGreaterThanOrEqual( legend.bottom - 1 );
		expect( Math.abs( choices.left - legend.left ) ).toBeLessThanOrEqual( 1 );
	} );
} );

test.describe( 'Choice option completeness and identity diagnostics', () => {
	test( 'blocks blank labels and values across choice types while keeping defaults separate', async ( { admin, editor, page, requestUtils } ) => {
		const form = await seedForm( requestUtils, {
			status: 'draft',
			title: 'Choice completeness',
			content: pageMarkup( [
				fieldMarkup( 'radio-buttons', {
					fieldKey: 'plan', label: 'Plan', defaultMode: 'option', defaultValue: 'pro',
					options: [ { value: 'basic', label: 'Basic' }, { value: 'pro', label: 'Professional' } ],
				} ),
				fieldMarkup( 'multiple-checkboxes', {
					fieldKey: 'topics', label: 'Topics',
					options: [ { value: 'updates', label: 'Updates', defaultChecked: true } ],
				} ),
				fieldMarkup( 'dropdown', {
					fieldKey: 'country', label: 'Country', defaultMode: 'option', defaultValue: 'ch',
					options: [ { value: 'ch', label: 'Switzerland' }, { value: 'de', label: 'Germany' } ],
				} ),
				buttonsMarkup( [ { text: 'Send', action: 'submit' } ] ),
			] ),
		} );

		await openFormAtFirstField( { admin, page }, form.id );
		await editor.openDocumentSettingsSidebar();
		const publish = page.getByRole( 'button', { name: /Publish/ } ).first();
		const fixButton = page.getByRole( 'button', { name: 'Fix option values' } );
		const sidebar = page.getByRole( 'region', { name: 'Editor settings' } );

		const recoverInvalid = async ( target, value, { checkLock = false, describedBy = null, checkInvalid = true } = {} ) => {
			if ( checkLock ) {
				await expectSaveLocked( page, publish );
			} else {
				await expect( publish ).toBeDisabled();
			}
			await fixButton.click();
			await expect( target ).toBeFocused();
			if ( describedBy ) {
				await expect( target ).toHaveAttribute( 'aria-describedby', describedBy );
			}
			if ( checkInvalid ) {
				await expect( target ).toHaveAttribute( 'aria-invalid', 'true' );
			}
			await target.fill( value );
		};

		const blankFirstOptionLabel = ( blockIndex ) =>
			page.evaluate( ( idx ) => {
				const b = window.wp.data.select( 'core/block-editor' ).getBlocks()[ 0 ].innerBlocks[ idx ];
				window.wp.data.dispatch( 'core/block-editor' ).updateBlockAttributes( b.clientId, {
					options: b.attributes.options.map( ( o, i ) => ( { ...o, label: i === 0 ? '' : o.label } ) ),
				} );
			}, blockIndex );

		// Blank radio label keeps value and default intact while locking save & autosave.
		const radioLabel = editor.canvas
			.locator( '.pwforms-field--radio-buttons .pwforms-field__choice [contenteditable="true"]' )
			.nth( 1 );
		await radioLabel.fill( '' );
		await expect.poll( () => getEditorFields( page ) ).toMatchObject( {
			'pwforms/radio-buttons': {
				defaultMode: 'option',
				defaultValue: 'pro',
				options: [ { value: 'basic', label: 'Basic' }, { value: 'pro', label: '' } ],
			},
		} );
		await recoverInvalid( radioLabel, 'Professional renamed', {
			checkLock: true,
			describedBy: /pwforms-choice-.*-option-2-label-error/,
		} );

		// Blank radio value locks save, then clearing default preserves options.
		await expandOptionsPanel( sidebar );
		const radioValue = sidebar.getByLabel( 'Option value', { exact: true } ).nth( 1 );
		await radioValue.fill( '' );
		await recoverInvalid( radioValue, 'pro', { checkLock: true } );

		const defaultSelect = sidebar.getByRole( 'combobox', { name: 'Default value', exact: true } );
		await expect( defaultSelect ).toHaveValue( 'option:1' );
		await defaultSelect.selectOption( 'none' );
		await expect.poll( () => getEditorFields( page ) ).toMatchObject( {
			'pwforms/radio-buttons': {
				defaultMode: 'option',
				defaultValue: '',
				options: [ { value: 'basic', label: 'Basic' }, { value: 'pro', label: 'Professional renamed' } ],
			},
		} );

		// Blank multiple-checkboxes label and value recovery.
		await blankFirstOptionLabel( 1 );
		await recoverInvalid(
			editor.canvas.locator( '.pwforms-field--multiple-checkboxes .pwforms-field__choice [contenteditable="true"]' ),
			'Updates restored',
			{ checkInvalid: false }
		);
		await expandOptionsPanel( sidebar );
		const multipleValue = sidebar.getByLabel( 'Option value', { exact: true } );
		await multipleValue.fill( '' );
		await recoverInvalid( multipleValue, 'updates' );

		// Blank dropdown label and value recovery via Dropdown options dialog.
		await blankFirstOptionLabel( 2 );
		const dialog = page.getByRole( 'dialog', { name: 'Dropdown options' } );
		const ddLabel = dialog.getByLabel( 'Label', { exact: true } ).nth( 0 );
		const ddValue = dialog.getByLabel( 'Value', { exact: true } ).nth( 0 );
		await recoverInvalid( ddLabel, 'Switzerland restored' );

		await ddValue.fill( '' );
		await expect( ddValue ).toHaveAttribute( 'aria-invalid', 'true' );
		await dialog.getByRole( 'button', { name: 'Apply' } ).click();
		await expect( dialog ).toBeVisible();
		await expect( dialog.locator( '.components-notice.is-error' ) ).toBeVisible();
		await expect( ddValue ).toBeFocused();
		await ddValue.fill( 'ch' );
		await dialog.getByRole( 'button', { name: 'Apply' } ).click();
		await expect( dialog ).toHaveCount( 0 );
		await expect( publish ).toBeEnabled();

		await editor.publishPost();
		await reloadEditor( page );
		await expect.poll( () => getEditorFields( page ) ).toMatchObject( {
			'pwforms/radio-buttons': {
				defaultMode: 'option', defaultValue: '',
				options: [ { value: 'basic', label: 'Basic' }, { value: 'pro', label: 'Professional renamed' } ],
			},
			'pwforms/multiple-checkboxes': {
				options: [ { value: 'updates', label: 'Updates restored', defaultChecked: true } ],
			},
			'pwforms/dropdown': {
				defaultValue: 'ch',
				options: [ { value: 'ch', label: 'Switzerland restored' }, { value: 'de', label: 'Germany' } ],
			},
		} );

		await openLanding( { page, requestUtils }, form.id, 'Choice completeness landing', { embedId: uuid( 28 ) } );
		await expect( page.getByRole( 'radio', { name: 'Professional renamed' } ) ).not.toBeChecked();
		await expect( page.getByRole( 'checkbox', { name: 'Updates restored' } ) ).toBeChecked();
		await expect( page.getByRole( 'combobox', { name: 'Country' } ) ).toHaveValue( 'ch' );
		await page.getByRole( 'radio', { name: 'Professional renamed' } ).check();
		await submitAndExpectOk( page, 'Send' );
		const submission = await waitForSubmission( requestUtils, form.id );
		expect( submission.meta._pwforms_payload ).toMatchObject( { plan: 'pro', topics: [ 'updates' ], country: 'ch' } );
	} );

	test( 'explains duplicate Radio values, blocks saving, focuses recovery, and submits distinguishable choices', async ( { admin, editor, page, requestUtils } ) => {
		const form = await seedForm( requestUtils, {
			status: 'draft',
			title: 'Unique choice values',
			content: pageMarkup( [
				fieldMarkup( 'radio-buttons', {
					fieldKey: 'plan', label: 'Plan', defaultValue: 'professional',
					options: [ { value: 'option-1', label: 'Basic' }, { value: 'professional', label: 'Professional' } ],
				} ),
				fieldMarkup( 'textfield', {
					fieldKey: 'professional_note', label: 'Professional note',
					defaultValue: 'professional branch', visibilityCondition: '=%plan% == "professional"',
				} ),
				buttonsMarkup( [ { text: 'Send', action: 'submit' } ] ),
			], { pageIndex: 0 } ),
		} );

		await openFormAtFirstField( { admin, page }, form.id );
		await editor.openDocumentSettingsSidebar();
		const sidebar = page.getByRole( 'region', { name: 'Editor settings' } );
		await expandOptionsPanel( sidebar );
		const values = sidebar.getByLabel( 'Option value', { exact: true } );
		await expect( values ).toHaveCount( 2 );
		await values.nth( 1 ).fill( 'option-1' );

		await expect( values.nth( 0 ) ).toHaveAttribute( 'aria-invalid', 'true' );
		await expect( values.nth( 1 ) ).toHaveAttribute( 'aria-invalid', 'true' );
		await expect( values.nth( 0 ) ).toHaveAttribute( 'aria-describedby', /pwforms-choice-.*-option-1-value-error/ );
		const errorText = await getDescribedByText( values.nth( 0 ) );
		expect( errorText ).toContain( 'option-1' );
		expect( errorText ).toContain( '2' );

		const publish = page.getByRole( 'button', { name: /Publish/ } ).first();
		await expectSaveLocked( page, publish );
		await publish.evaluate( ( btn ) => btn.click() );
		expect( await page.evaluate( () => window.wp.data.select( 'core/editor' ).isSavingPost() ) ).toBe( false );
		const blocked = await getRawForm( requestUtils, form.id );
		expect( blocked.status ).toBe( 'draft' );
		expect( blocked.content.raw ).toContain( '"value":"professional"' );
		expect( blocked.content.raw ).not.toContain( '"value":"option-1","label":"Professional"' );

		const fix = page.getByRole( 'button', { name: 'Fix option values' } );
		await fix.click();
		await expect( values.nth( 0 ) ).toBeFocused();
		await values.nth( 1 ).fill( 'professional' );
		await expect( values.nth( 0 ) ).not.toHaveAttribute( 'aria-invalid', 'true' );
		await expect( fix ).toHaveCount( 0 );
		await expect( publish ).toBeEnabled();

		await editor.publishPost();
		await reloadEditor( page );
		const persisted = await getEditorFields( page );
		expect( {
			defaultValue: persisted[ 'pwforms/radio-buttons' ].defaultValue,
			options: persisted[ 'pwforms/radio-buttons' ].options.map( ( o ) => o.value ),
			visibilityCondition: persisted[ 'pwforms/textfield' ].visibilityCondition,
		} ).toEqual( {
			defaultValue: 'professional',
			options: [ 'option-1', 'professional' ],
			visibilityCondition: '=%plan% == "professional"',
		} );

		await openLanding( { page, requestUtils }, form.id, 'Unique choice values landing', { embedId: uuid( 6001 ) } );
		const professional = page.getByRole( 'radio', { name: 'Professional' } );
		const basic = page.getByRole( 'radio', { name: 'Basic' } );
		const note = page.getByRole( 'textbox', { name: 'Professional note' } );
		await expect( professional ).toBeChecked();
		await expect( note ).toBeVisible();

		for ( const [ control, expectedValue, noteVisible ] of [
			[ professional, 'professional', true ],
			[ basic, 'option-1', false ],
		] ) {
			await control.check();
			await expect( note )[ noteVisible ? 'toBeVisible' : 'toBeHidden' ]();
			await submitAndExpectOk( page, 'Send' );
			const stored = await waitForSubmission(
				requestUtils,
				form.id,
				( s ) => s.meta._pwforms_payload.plan === expectedValue
			);
			expect( stored.content.raw ).toContain( expectedValue );
			if ( noteVisible ) {
				expect( stored.meta._pwforms_payload.professional_note ).toBe( 'professional branch' );
			} else {
				expect( stored.meta._pwforms_payload ).not.toHaveProperty( 'professional_note' );
			}
		}
	} );

	test( 'opens a raw invalid Dropdown at its conflicting Value even when panel is collapsed and recovers publishing', async ( { admin, editor, page, requestUtils } ) => {
		const validContent = pageMarkup( [
			fieldMarkup( 'dropdown', {
				fieldKey: 'plan',
				label: 'Plan',
				options: [ { value: 'basic', label: 'Basic' }, { value: 'professional', label: 'Professional' } ],
			} ),
			buttonsMarkup( [ { text: 'Send', action: 'submit' } ] ),
		], { pageIndex: 0 } );
		const form = await seedForm( requestUtils, {
			status: 'draft',
			title: 'Raw duplicate Dropdown recovery',
			content: validContent,
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/pwforms-test/v1/raw-form-content/${ form.id }`,
			data: { content: validContent.replace( '"value":"professional"', '"value":"basic"' ) },
		} );

		await openFormAtFirstField( { admin, page }, form.id );
		await editor.openDocumentSettingsSidebar();
		const optionsPanel = page.locator( '.pwforms-dropdown-options-panel' );
		const optionsToggle = optionsPanel.locator( '.components-panel__body-toggle' );
		if ( ( await optionsToggle.getAttribute( 'aria-expanded' ) ) === 'true' ) {
			await optionsToggle.click();
		}
		await expect( optionsToggle ).toHaveAttribute( 'aria-expanded', 'false' );
		await expect( optionsPanel.getByRole( 'button', { name: 'Manage options' } ) ).toHaveCount( 0 );

		const publish = page.getByRole( 'button', { name: /Publish/ } ).first();
		await expect( publish ).toBeDisabled();
		const fix = page.getByRole( 'button', { name: 'Fix option values' } );
		await fix.click();

		const modal = page.getByRole( 'dialog', { name: 'Dropdown options' } );
		await expect( modal ).toBeVisible();
		const values = modal.getByLabel( 'Value', { exact: true } );
		await expect( values ).toHaveCount( 2 );
		await expect( values.nth( 0 ) ).toBeFocused();
		await expect( values.nth( 0 ) ).toHaveAttribute( 'aria-invalid', 'true' );
		await expect( values.nth( 1 ) ).toHaveAttribute( 'aria-invalid', 'true' );
		for ( const [ index, otherOption ] of [ [ 0, '2' ], [ 1, '1' ] ] ) {
			const desc = await getDescribedByText( values.nth( index ) );
			expect( desc ).toContain( 'basic' );
			expect( desc ).toContain( otherOption );
		}

		await values.nth( 1 ).fill( 'professional' );
		await expect( values.nth( 0 ) ).not.toHaveAttribute( 'aria-invalid', 'true' );
		await modal.getByRole( 'button', { name: 'Apply' } ).click();
		await expect( modal ).toHaveCount( 0 );
		await expect( fix ).toHaveCount( 0 );
		await expect( publish ).toBeEnabled();

		await editor.publishPost();
		await reloadEditor( page );
		const fields = await getEditorFields( page );
		expect( fields[ 'pwforms/dropdown' ].options.map( ( { label, value } ) => ( { label, value } ) ) ).toEqual( [
			{ label: 'Basic', value: 'basic' },
			{ label: 'Professional', value: 'professional' },
		] );
	} );
} );

test.describe( 'Choice-field selector stability', () => {
	test( 'editing Radio Buttons and Dropdown emits no unstable useSelect warning', async ( { admin, editor, page } ) => {
		const warnings = [];
		page.on( 'console', ( msg ) => {
			if (
				msg.type() === 'warning' &&
				msg.text().includes( SELECTOR_WARNING ) &&
				/choices|diagnostics/u.test( msg.text() )
			) {
				warnings.push( msg.text() );
			}
		} );

		await admin.createNewPost( { postType: 'pwforms_form', title: 'Choice selector stability' } );
		await waitForFormsEditorReady( page );
		await page.evaluate( () => {
			const formPage = window.wp.blocks.createBlock( 'pwforms/page' );
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			dispatch.resetBlocks( [ formPage ] );
			dispatch.selectBlock( formPage.clientId );
		} );
		const insertChoice = async ( blockName ) => {
			await page.evaluate( ( name ) => {
				const formPage = window.wp.data.select( 'core/block-editor' ).getBlocks()[ 0 ];
				const choice = window.wp.blocks.createBlock( name );
				const dispatch = window.wp.data.dispatch( 'core/block-editor' );
				dispatch.insertBlock( choice, undefined, formPage.clientId );
				dispatch.selectBlock( choice.clientId );
			}, blockName );
			await expect.poll( () =>
				page.evaluate( () => window.wp.data.select( 'core/block-editor' ).getSelectedBlock()?.name ?? null )
			).toBe( blockName );
		};

		await insertChoice( 'pwforms/radio-buttons' );
		await editor.openDocumentSettingsSidebar();
		const sidebar = page.getByRole( 'region', { name: 'Editor settings' } );
		await expandOptionsPanel( sidebar );
		await sidebar.getByLabel( 'Option value', { exact: true } ).first().fill( 'radio-edited' );
		await sidebar.getByRole( 'combobox', { name: 'Default value', exact: true } ).selectOption( { label: 'Option 2' } );

		await insertChoice( 'pwforms/dropdown' );
		await sidebar.getByLabel( 'Label', { exact: true } ).fill( 'Dropdown edited' );
		await sidebar.getByRole( 'combobox', { name: 'Default value', exact: true } ).selectOption( { label: 'Option 2' } );

		await expect.poll( () =>
			page.evaluate( () =>
				window.wp.data.select( 'core/block-editor' ).getBlocks()[ 0 ].innerBlocks.filter(
					( b ) => [ 'pwforms/radio-buttons', 'pwforms/dropdown' ].includes( b.name )
				).length
			)
		).toBe( 2 );
		expect( warnings ).toEqual( [] );
	} );
} );

test.describe( 'Choice and field transform reconciliation', () => {
	const selectedBlock = ( page ) =>
		page.evaluate( () => {
			const select = window.wp.data.select( 'core/block-editor' );
			const block = select.getBlock( select.getSelectedBlockClientId() );
			return { name: block.name, attributes: block.attributes };
		} );

	const readFirstField = ( page, attrKeys = [] ) =>
		page.evaluate( ( keys ) => {
			const f = window.wp.data.select( 'core/block-editor' ).getBlocks()[ 0 ].innerBlocks[ 0 ];
			return {
				name: f.name,
				rules: f.attributes.validationRules.map( ( r ) => r.type ),
				...Object.fromEntries( keys.map( ( k ) => [ k, f.attributes[ k ] ] ) ),
			};
		}, attrKeys );

	const MULTI_CHECKBOX_SOURCE = {
		fieldKey: 'plan',
		label: 'Plan',
		validationRules: [ validationRule( uuid( 1 ), 'required' ) ],
		options: [
			{ value: 'basic', label: 'Basic', defaultChecked: false },
			{ value: 'pro', label: 'Pro', defaultChecked: true },
			{ value: 'team', label: 'Team', defaultChecked: true },
		],
	};

	const assertSingleChoiceTarget = ( attrs ) => {
		expect( attrs ).toMatchObject( {
			fieldKey: 'plan',
			label: 'Plan',
			defaultMode: 'option',
			defaultValue: 'pro',
			validationRules: [ expect.objectContaining( { type: 'required' } ) ],
		} );
		expect( attrs.options.map( ( o ) => o.value ) ).toEqual( [ 'basic', 'pro', 'team' ] );
	};

	for ( const scenario of [
		{
			title: 'Multiple to Radio Buttons', sourceBlock: 'multiple-checkboxes', sourceLabel: 'Multiple Checkboxes',
			targetName: 'pwforms/radio-buttons', targetLabel: 'Radio Buttons',
			sourceAttrs: MULTI_CHECKBOX_SOURCE, assertTransformed: assertSingleChoiceTarget,
			assertFrontend: ( p ) => expect( p.getByRole( 'radio', { name: 'Pro', exact: true } ) ).toBeChecked(),
		},
		{
			title: 'Multiple to Dropdown', sourceBlock: 'multiple-checkboxes', sourceLabel: 'Multiple Checkboxes',
			targetName: 'pwforms/dropdown', targetLabel: 'Dropdown',
			sourceAttrs: MULTI_CHECKBOX_SOURCE, assertTransformed: assertSingleChoiceTarget,
			assertFrontend: ( p ) => expect( p.getByRole( 'combobox', { name: 'Plan', exact: true } ) ).toHaveValue( 'pro' ),
		},
		{
			title: 'Dropdown to Multiple Checkboxes', sourceBlock: 'dropdown', sourceLabel: 'Dropdown',
			targetName: 'pwforms/multiple-checkboxes', targetLabel: 'Multiple Checkboxes',
			sourceAttrs: {
				fieldKey: 'plan', label: 'Plan', placeholder: 'Choose a plan', showPlaceholder: false,
				defaultMode: 'option', defaultValue: 'pro',
				validationRules: [ validationRule( uuid( 1 ), 'required' ) ],
				options: [ { value: 'basic', label: 'Basic', defaultChecked: true }, { value: 'pro', label: 'Pro' } ],
			},
			assertTransformed: ( attrs ) => {
				expect( attrs ).toMatchObject( {
					fieldKey: 'plan', label: 'Plan',
					validationRules: [ expect.objectContaining( { type: 'required' } ) ],
				} );
				expect( attrs.options.map( ( { value, defaultChecked } ) => ( { value, defaultChecked } ) ) ).toEqual( [
					{ value: 'basic', defaultChecked: false },
					{ value: 'pro', defaultChecked: true },
				] );
			},
			assertFrontend: async ( p ) => {
				await expect( p.getByRole( 'checkbox', { name: 'Basic', exact: true } ) ).not.toBeChecked();
				await expect( p.getByRole( 'checkbox', { name: 'Pro', exact: true } ) ).toBeChecked();
			},
		},
	] ) {
		test( `maps choice defaults on ${ scenario.title } and persists across reload`, async ( { admin, editor, page, requestUtils } ) => {
			const form = await seedForm( requestUtils, {
				status: 'draft',
				title: scenario.title,
				content: pageMarkup( [ fieldMarkup( scenario.sourceBlock, scenario.sourceAttrs ) ], { pageIndex: 0 } ),
			} );
			await openFormAtFirstField( { admin, page }, form.id );
			await transformViaToolbar( page, scenario.sourceLabel, scenario.targetLabel );

			const transformed = await selectedBlock( page );
			expect( transformed.name ).toBe( scenario.targetName );
			scenario.assertTransformed( transformed.attributes );

			await editor.publishPost();
			await openLanding( { page, requestUtils }, form.id, `${ scenario.title } landing` );
			await page.reload();
			await scenario.assertFrontend( page );
		} );
	}

	test( 'Email to Textarea preserves visibility and drops email_format through Undo, Redo, save, and submit', async ( { admin, page, requestUtils } ) => {
		const form = await seedForm( requestUtils, {
			title: 'Textarea atomic transform',
			content: pageMarkup( [
				fieldMarkup( 'textfield', {
					fieldKey: 'message',
					label: 'Message',
					inputType: 'email',
					visibilityCondition: '=true',
					validationRules: [
						validationRule( uuid( 1 ), 'required' ),
						validationRule( 'mandatory-email-format', 'email_format' ),
					],
				} ),
				buttonsMarkup( [ { text: 'Send', action: 'submit' } ] ),
			] ),
		} );

		await openFormAtFirstField( { admin, page }, form.id );
		await transformViaToolbar( page, 'Email', 'Textarea' );

		const state = () => readFirstField( page, [ 'visibilityCondition' ] );
		const afterState = { name: 'pwforms/textarea', visibilityCondition: '=true', rules: [ 'required' ] };
		await expectUndoRedoRoundTrip(
			page,
			state,
			{ name: 'pwforms/textfield', visibilityCondition: '=true', rules: [ 'required', 'email_format' ] },
			afterState
		);

		await saveForm( page );
		const persisted = await getRawForm( requestUtils, form.id );
		expect( persisted.content.raw ).toContain( 'wp:pwforms/textarea' );
		expect( persisted.content.raw ).toContain( '"visibilityCondition":"=true"' );
		expect( persisted.content.raw ).toContain( '"type":"required"' );
		expect( persisted.content.raw ).not.toContain( 'email_format' );

		await reloadEditor( page );
		await expect.poll( state ).toEqual( afterState );

		await openLanding( { page, requestUtils }, form.id, 'Textarea atomic transform landing' );
		const textarea = page.locator( 'textarea[name="message"]' );
		await expect( textarea ).toBeVisible();
		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect( textarea ).toHaveAttribute( 'aria-invalid', 'true' );

		const ordinaryText = 'Ordinary textarea content, deliberately not an email.';
		await textarea.fill( ordinaryText );
		await submitAndExpectOk( page, 'Send' );
		const submission = await waitForSubmission( requestUtils, form.id );
		expect( submission.meta._pwforms_payload.message ).toBe( ordinaryText );
	} );

	test( 'Currency to Email clears source-only attributes through Undo, Redo, save, and reload', async ( { admin, page, requestUtils } ) => {
		const sourceOnlyAttrs = {
			autocomplete: 'current-password', formatPattern: 'DD.MM.YYYY',
			decimalPlaces: 4, decimalSeparator: ',', groupingSeparator: "'",
			currencySymbol: 'CHF', currencyPosition: 'right',
		};
		const attrKeys = Object.keys( sourceOnlyAttrs );
		const form = await seedForm( requestUtils, {
			title: 'Structured attribute cleanup',
			content: pageMarkup( [
				fieldMarkup( 'textfield', {
					fieldKey: 'amount', label: 'Amount', inputType: 'currency', ...sourceOnlyAttrs,
					validationRules: [
						validationRule( uuid( 1 ), 'required' ),
						validationRule( 'mandatory-currency-format', 'currency_format' ),
					],
				} ),
			] ),
		} );

		await openFormAtFirstField( { admin, page }, form.id );
		await page.getByRole( 'button', { name: 'Change field type: Currency Amount' } ).click();
		await page.getByRole( 'menuitem', { name: 'Email' } ).click();

		const fieldState = () => readFirstField( page, [ 'inputType', ...attrKeys ] );
		const emailCleared = {
			name: 'pwforms/textfield',
			inputType: 'email',
			rules: [ 'required', 'email_format' ],
			...Object.fromEntries( attrKeys.map( ( k ) => [ k, undefined ] ) ),
		};
		await expectUndoRedoRoundTrip(
			page,
			fieldState,
			{ name: 'pwforms/textfield', inputType: 'currency', rules: [ 'required', 'currency_format' ], ...sourceOnlyAttrs },
			emailCleared
		);

		await saveForm( page );
		const persisted = await getRawForm( requestUtils, form.id );
		expect( persisted.content.raw ).toContain( '"inputType":"email"' );
		expect( persisted.content.raw ).toContain( 'email_format' );
		expect( persisted.content.raw ).not.toContain( 'currency_format' );
		for ( const attr of attrKeys ) {
			expect( persisted.content.raw ).not.toContain( `"${ attr }"` );
		}

		await reloadEditor( page );
		await expect.poll( fieldState ).toEqual( {
			name: 'pwforms/textfield', inputType: 'email', rules: [ 'required', 'email_format' ],
			autocomplete: 'off', formatPattern: '', decimalPlaces: 2,
			decimalSeparator: '.', groupingSeparator: '', currencySymbol: '', currencyPosition: 'left',
		} );
	} );

	test( 'Email to Phone reconciles format validation in one undoable transaction and validates on frontend', async ( { admin, page, requestUtils } ) => {
		const form = await seedForm( requestUtils, {
			title: 'Transform validation form',
			content: pageMarkup( [
				fieldMarkup( 'textfield', {
					fieldKey: 'message',
					label: 'Message',
					inputType: 'email',
					validationRules: [
						validationRule( uuid( 1 ), 'required', {}, 'Please enter a phone number.' ),
						validationRule( 'mandatory-email-format', 'email_format', {}, 'Use a work address.' ),
					],
				} ),
				buttonsMarkup( [ { text: 'Send', action: 'submit' } ] ),
			] ),
		} );

		await openFormAtFirstField( { admin, page }, form.id );
		await page.getByRole( 'button', { name: 'Change field type: Email' } ).click();
		await page.getByRole( 'menuitem', { name: 'Phone' } ).click();

		const fieldState = () => readFirstField( page, [ 'inputType' ] );
		const phoneState = { name: 'pwforms/textfield', inputType: 'tel', rules: [ 'required', 'phone_format' ] };
		await expectUndoRedoRoundTrip(
			page,
			fieldState,
			{ name: 'pwforms/textfield', inputType: 'email', rules: [ 'required', 'email_format' ] },
			phoneState
		);

		await saveForm( page );
		expect( await page.evaluate( () => window.wp.data.select( 'core/editor' ).isPostSavingLocked() ) ).toBe( false );
		const persisted = await getRawForm( requestUtils, form.id );
		expect( persisted.content.raw ).toContain( '"inputType":"tel"' );
		expect( persisted.content.raw ).not.toContain( 'email_format' );
		expect( persisted.content.raw ).toContain( 'phone_format' );

		await reloadEditor( page );
		await expect.poll( fieldState ).toEqual( phoneState );

		await openLanding( { page, requestUtils }, form.id, 'Transform validation landing' );
		const phone = page.locator( 'input[name="message"]' );
		await expect( phone ).toHaveAttribute( 'type', 'tel' );
		await phone.fill( 'deliberately not a phone' );
		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect( phone ).toHaveAttribute( 'aria-invalid', 'true' );

		await phone.fill( '+41 44 123 45 67' );
		await submitAndExpectOk( page, 'Send' );
		const submission = await waitForSubmission( requestUtils, form.id );
		expect( submission.meta._pwforms_payload.message ).toBe( '+41 44 123 45 67' );
	} );
} );
