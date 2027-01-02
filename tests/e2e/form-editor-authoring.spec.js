/**
 * PressWOW Forms Gutenberg editor authoring, variations, field keys,
 * containment, transforms, semantic input purpose, and accessible names.
 *
 * @package PressWOW\Forms\Tests
 */

const { test, expect } = require( './helpers/test-fixture' );
const { openSettingsModal, openValidationModal, openValidationPanel, saveForm, waitForFormsEditorReady } = require( './helpers/editor' );
const { buttonsMarkup, embedMarkup, fieldMarkup, getSubmissions, seedForm, seedLandingPage, uuid, validationRule } = require( './helpers/fixtures' );

const fetchForm = ( requestUtils, id ) => requestUtils.rest( { path: `/wp/v2/pwforms_form/${ id }`, params: { context: 'edit' } } );
const selectBlock = ( page, clientId ) => page.evaluate( ( id ) => window.wp.data.dispatch( 'core/block-editor' ).selectBlock( id ), clientId );
const reloadEditor = async ( page ) => {
	await page.reload();
	await waitForFormsEditorReady( page );
};
const openSidebar = async ( page, editor ) => {
	await editor.openDocumentSettingsSidebar();
	return page.getByRole( 'region', { name: 'Editor settings' } );
};
const openPanel = async ( sidebar, name ) => {
	const toggle = sidebar.getByRole( 'button', { name, exact: true } );
	await expect( toggle ).toBeVisible();
	if ( ( await toggle.getAttribute( 'aria-expanded' ) ) === 'false' ) {
		await toggle.click();
	}
	return toggle;
};
// Build Gutenberg blocks from compact [ name, attrs?, innerSpecs? ] tuples.
const resetBlocks = ( page, specs, selectIndex = null ) =>
	page.evaluate( ( [ items, idx ] ) => {
		const build = ( [ name, attrs = {}, inner = [] ] ) => window.wp.blocks.createBlock( name, attrs, inner.map( build ) );
		const blocks = items.map( build );
		const dispatch = window.wp.data.dispatch( 'core/block-editor' );
		dispatch.resetBlocks( blocks );
		if ( idx !== null && blocks[ idx ] ) {
			dispatch.selectBlock( blocks[ idx ].clientId );
		}
		return blocks.map( ( b ) => b.clientId );
	}, [ specs, selectIndex ] );
const waitForStarterFields = ( page ) =>
	page.waitForFunction( () => {
		const inner = window.wp?.data?.select( 'core/block-editor' )?.getBlocks?.()?.[ 0 ]?.innerBlocks || [];
		return inner.filter( ( b ) => [ 'pwforms/textfield', 'pwforms/textarea' ].includes( b.name ) ).length >= 5;
	} );
const newForm = async ( admin, page, title, waitForStarter = false ) => {
	await admin.createNewPost( { postType: 'pwforms_form', title } );
	await waitForFormsEditorReady( page );
	if ( waitForStarter ) {
		await waitForStarterFields( page );
	}
};
const starterFieldState = ( page ) =>
	page.evaluate( () =>
		window.wp.data.select( 'core/block-editor' ).getBlocks()[ 0 ].innerBlocks
			.filter( ( b ) => [ 'pwforms/textfield', 'pwforms/textarea' ].includes( b.name ) )
			.map( ( b ) => ( { label: b.attributes.label, purpose: b.attributes.semanticPurpose } ) )
	);
const selectStarterField = ( page, label ) =>
	page.evaluate( ( target ) => {
		const field = window.wp.data.select( 'core/block-editor' ).getBlocks()[ 0 ].innerBlocks.find( ( b ) => b.attributes.label === target );
		window.wp.data.dispatch( 'core/block-editor' ).selectBlock( field.clientId );
	}, label );

test.describe( 'PressWOW Forms editor authoring', () => {
	test( 'default page template, canvas styling, serialization, and Phase A default action', async ( { admin, editor, page, requestUtils } ) => {
		await newForm( admin, page, 'E2E Page Authoring', true );

		// Phase A contract: brand-new forms start with 1 canonical Email action; editor CSS loads cleanly.
		const env = await page.evaluate( () => ( {
			actions: window.wp.data.select( 'core/editor' ).getEditedPostAttribute( 'meta' )?._pwforms_actions || [],
			hrefs: Array.from( document.querySelectorAll( 'link[rel="stylesheet"]' ) ).map( ( l ) => l.href ),
		} ) );
		expect( env.actions ).toHaveLength( 1 );
		expect( env.actions[ 0 ] ).toMatchObject( { type: 'email', settings: expect.objectContaining( { subject: 'New submission' } ) } );
		expect( env.actions[ 0 ].settings.to ).toMatch( /@/ );
		expect( env.hrefs.some( ( h ) => h.includes( 'build/editor/index.css' ) ) ).toBe( true );
		expect( env.hrefs.some( ( h ) => h.includes( 'build/editor/style-index.css' ) ) ).toBe( false );

		const readPageShape = ( clientId = null ) =>
			page.evaluate( ( id ) => {
				const select = window.wp.data.select( 'core/block-editor' );
				const pageBlock = id ? select.getBlock( id ) : select.getBlocks().find( ( b ) => b.name === 'pwforms/page' );
				const inner = pageBlock.innerBlocks;
				const starters = inner.filter( ( b ) => [ 'pwforms/textfield', 'pwforms/textarea' ].includes( b.name ) );
				const store = window.wp.data.select( 'core/blocks' );
				const varOf = ( lbl ) => {
					const b = starters.find( ( s ) => s.attributes.label === lbl );
					return b && [ b.attributes.inputType, store.getActiveBlockVariation( 'pwforms/textfield', b.attributes )?.name ];
				};
				return {
					clientId: pageBlock.clientId,
					firstName: inner[ 0 ]?.name,
					firstLevel: inner[ 0 ]?.attributes?.level,
					lastName: inner[ inner.length - 1 ]?.name,
					paragraphIndex: inner.findIndex( ( b ) => b.name === 'core/paragraph' ),
					buttonsIndex: inner.findIndex( ( b ) => b.name === 'pwforms/buttons' ),
					fieldCount: inner.filter( ( b ) => b.name.startsWith( 'pwforms/' ) ).length,
					allHaveKeys: starters.every( ( b ) => Boolean( b.attributes.fieldKey ) ),
					email: varOf( 'Email' ),
					phone: varOf( 'Phone' ),
					actions: inner.find( ( b ) => b.name === 'pwforms/buttons' )?.innerBlocks.map( ( b ) => b.attributes.action ) || [],
				};
			}, clientId );

		const shape = await readPageShape();
		expect( shape ).toMatchObject( {
			firstName: 'core/heading', firstLevel: 2, lastName: 'pwforms/buttons',
			allHaveKeys: true, email: [ 'email', 'email' ], phone: [ 'tel', 'tel' ], actions: [ 'submit' ],
		} );
		expect( shape.paragraphIndex ).toBeGreaterThan( 0 );
		expect( shape.paragraphIndex ).toBeLessThan( shape.buttonsIndex );
		expect( shape.fieldCount ).toBeGreaterThanOrEqual( 6 );

		const pageCanvas = editor.canvas.locator( '.pwforms-page-editor' ).first();
		for ( const sel of [ 'h2', 'p', '[data-pwforms-action="submit"]', '.pwforms-field__control' ] ) {
			await expect( pageCanvas.locator( sel ).first() ).toBeVisible();
		}
		const computed = await pageCanvas.locator( '.pwforms-field__control' ).first().evaluate( ( n ) => ( {
			width: n.getBoundingClientRect().width,
			minHeight: parseFloat( n.ownerDocument.defaultView.getComputedStyle( n ).minHeight ),
		} ) );
		expect( computed.minHeight ).toBeGreaterThanOrEqual( 40 );
		expect( computed.width ).toBeGreaterThan( 100 );

		await editor.saveDraft();
		const formId = Number( new URL( page.url() ).searchParams.get( 'post' ) );
		const savedStarter = await fetchForm( requestUtils, formId );
		for ( const s of [ '"fieldKey":"email"', '"fieldKey":"phone"', '"label":"Email","inputType":"email"', '"label":"Phone","inputType":"tel"' ] ) {
			expect( savedStarter.content.raw ).toContain( s );
		}

		// Second page seeds H2 + paragraph + Previous/Next without altering page 1; Inspector stays minimal.
		const secondId = await page.evaluate( () => {
			const second = window.wp.blocks.createBlock( 'pwforms/page', { pageIndex: 1 } );
			window.wp.data.dispatch( 'core/block-editor' ).insertBlock( second );
			return second.clientId;
		} );
		await page.waitForFunction( ( id ) => Boolean( window.wp.data.select( 'core/block-editor' ).getBlock( id )?.innerBlocks.length ), secondId );
		const secondShape = await readPageShape( secondId );
		expect( secondShape ).toMatchObject( { firstName: 'core/heading', firstLevel: 2, actions: [ 'previous', 'next' ] } );
		expect( secondShape.paragraphIndex ).toBeGreaterThan( -1 );
		expect( secondShape.paragraphIndex ).toBeLessThan( secondShape.buttonsIndex );
		expect( ( await readPageShape( shape.clientId ) ).actions ).toEqual( [ 'submit' ] );

		await selectBlock( page, shape.clientId );
		const sidebar = await openSidebar( page, editor );
		for ( const [ role, name ] of [
			[ 'textbox', 'Page title' ], [ 'textbox', 'Description' ], [ 'textbox', 'Back button text' ],
			[ 'textbox', 'Next button text' ], [ 'textbox', 'Submit button text' ],
			[ 'checkbox', 'Show Back button' ], [ 'checkbox', 'Show Next button' ],
		] ) {
			await expect( sidebar.getByRole( role, { name } ) ).toHaveCount( 0 );
		}

		// Serialize all field block types, columns wrapper, buttons, and form settings meta.
		await page.evaluate( ( actionId ) => {
			window.wp.data.dispatch( 'core/editor' ).editPost( {
				title: 'E2E Serialized Form',
				meta: {
					_pwforms_redirect_url: 'https://example.org/thanks/',
					_pwforms_label_position: 'inside',
					_pwforms_actions: [ { id: actionId, type: 'email', requirement: '', settings: { to: 'editor@example.org', subject: 'Editor E2E Submission', fromName: '', replyToField: '', additionalContent: '' } } ],
				},
			} );
		}, uuid( 11 ) );
		await resetBlocks( page, [
			[ 'pwforms/textfield', { fieldKey: 'email', label: 'Email Address', placeholder: 'you@example.org', defaultValue: 'reader@example.org' } ],
			[ 'pwforms/textarea', { fieldKey: 'message', label: 'Message', placeholder: 'How can we help?' } ],
			[ 'pwforms/multiple-checkboxes', { fieldKey: 'topics', label: 'Topics', options: [ { value: 'strategy', label: 'Strategy', defaultChecked: true }, { value: 'implementation', label: 'Implementation', defaultChecked: false } ] } ],
			[ 'pwforms/radio-buttons', { fieldKey: 'plan', label: 'Plan', defaultValue: 'pro', options: [ { value: 'basic', label: 'Basic' }, { value: 'pro', label: 'Pro' } ] } ],
			[ 'pwforms/dropdown', { fieldKey: 'country', label: 'Country', placeholder: 'Choose', defaultValue: 'ch', options: [ { value: 'ch', label: 'Switzerland' }, { value: 'de', label: 'Germany' } ] } ],
			[ 'core/columns', { pwformsRole: 'form-columns', pwformsLabelPosition: 'top', className: 'pwforms-form-columns' }, [ [ 'core/column', {}, [ [ 'pwforms/textfield', { fieldKey: 'column_name', label: 'Column name' } ] ] ] ] ],
			[ 'pwforms/buttons', {}, [ [ 'pwforms/button', { text: 'Request consult', action: 'submit' } ], [ 'pwforms/button', { text: 'Clear', action: 'reset' } ] ] ],
		] );

		await saveForm( page );
		const saved = await fetchForm( requestUtils, formId );
		expect( saved.title.raw ).toBe( 'E2E Serialized Form' );
		expect( saved.meta ).toMatchObject( { _pwforms_redirect_url: 'https://example.org/thanks/', _pwforms_label_position: 'inside' } );
		expect( saved.meta._pwforms_actions[ 0 ].settings ).toMatchObject( { to: 'editor@example.org', subject: 'Editor E2E Submission' } );
		for ( const s of [
			'<!-- wp:pwforms/textfield', '"fieldKey":"email"', '<!-- wp:pwforms/multiple-checkboxes', '"defaultChecked":true',
			'<!-- wp:pwforms/radio-buttons', '<!-- wp:pwforms/dropdown', '"pwformsLabelPosition":"top"',
			'<!-- wp:pwforms/buttons', '"Request consult"', '"action":"reset"',
		] ) {
			expect( saved.content.raw ).toContain( s );
		}
	} );

	test( 'saves fields with implicit mandatory checks without opening their inspectors', async ( { admin, page, requestUtils } ) => {
		const form = await seedForm( requestUtils, {
			title: 'Older form',
			content:
				fieldMarkup( 'textfield', { fieldKey: 'email', inputType: 'email', label: 'E-Mail' } ) +
				fieldMarkup( 'textfield', { fieldKey: 'phone', inputType: 'tel', label: 'Telefon' } ),
		} );
		await admin.editPost( form.id );
		await waitForFormsEditorReady( page );
		await page.evaluate( () => window.wp.data.dispatch( 'core/editor' ).editPost( { title: 'Older form updated' } ) );
		await saveForm( page, { viaButton: true } );
		expect( ( await fetchForm( requestUtils, form.id ) ).title.raw ).toBe( 'Older form updated' );

		await reloadEditor( page );
		await expect.poll( () => page.evaluate( () => window.wp.data.select( 'core/editor' ).isPostSavingLocked() ) ).toBe( false );
	} );

	test( 'field formula diagnostics follow document order and never block publishing', async ( { admin, editor, page, requestUtils } ) => {
		await newForm( admin, page, 'E2E Formula Diagnostics Form' );
		const [ pageId ] = await resetBlocks( page, [ [ 'pwforms/page', {}, [
			[ 'pwforms/textfield', { label: 'Source' } ],
			[ 'pwforms/textfield', { label: 'Current' } ],
			[ 'pwforms/textfield', { label: 'Later' } ],
		] ] ] );
		const ids = await page.evaluate( ( id ) => {
			const [ source, current, later ] = window.wp.data.select( 'core/block-editor' ).getBlock( id ).innerBlocks;
			window.wp.data.dispatch( 'core/block-editor' ).selectBlock( current.clientId );
			return { page: id, source: source.clientId, current: current.clientId, later: later.clientId };
		}, pageId );

		const sidebar = await openSidebar( page, editor );
		const defaultControl = sidebar.getByRole( 'textbox', { name: 'Default value', exact: true } );
		await defaultControl.fill( '=%Later% + %Current% + %Missing%' );

		const diagnostics = sidebar.locator( '.pwforms-formula-control__diagnostic' );
		await expect( diagnostics ).toContainText( [ 'formula_forward_reference', 'formula_self_reference', 'formula_unknown_variable' ] );

		// Moving Later before Current removes only the forward-reference diagnostic.
		await page.evaluate( ( b ) => {
			const byId = new Map( window.wp.data.select( 'core/block-editor' ).getBlock( b.page ).innerBlocks.map( ( blk ) => [ blk.clientId, blk ] ) );
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			dispatch.replaceInnerBlocks( b.page, [ byId.get( b.source ), byId.get( b.later ), byId.get( b.current ) ], false );
			dispatch.selectBlock( b.current );
		}, ids );
		await expect( diagnostics.filter( { hasText: 'formula_forward_reference' } ) ).toHaveCount( 0 );
		await expect( diagnostics.filter( { hasText: 'formula_self_reference' } ) ).toHaveCount( 1 );
		await expect( diagnostics.filter( { hasText: 'formula_unknown_variable' } ) ).toHaveCount( 1 );
		await expect( defaultControl ).toHaveValue( '=%Later% + %Current% + %Missing%' );

		await defaultControl.fill( '%Source%'.repeat( 101 ) );
		await expect( diagnostics ).toContainText( 'formula_too_many_segments' );
		await expect( page.getByRole( 'button', { name: /Publish/ } ).first() ).toBeEnabled();

		await editor.publishPost();
		const saved = await fetchForm( requestUtils, Number( new URL( page.url() ).searchParams.get( 'post' ) ) );
		expect( saved.status ).toBe( 'publish' );
		expect( saved.content.raw ).toContain( '%source%'.repeat( 101 ) );
	} );

	test( 'Form Buttons parent panel and child Action toggle stay synchronized across reload', async ( { admin, editor, page } ) => {
		await newForm( admin, page, 'E2E Form Buttons Panel', true );

		const selectButtons = () =>
			page.evaluate( () => {
				const buttons = window.wp.data.select( 'core/block-editor' ).getBlocks().find( ( b ) => b.name === 'pwforms/page' )
					.innerBlocks.find( ( b ) => b.name === 'pwforms/buttons' );
				window.wp.data.dispatch( 'core/block-editor' ).selectBlock( buttons.clientId );
				return buttons.clientId;
			} );

		let buttonsId = await selectButtons();
		const actions = () =>
			page.evaluate( ( id ) => window.wp.data.select( 'core/block-editor' ).getBlock( id ).innerBlocks.map( ( b ) => b.attributes.action ), buttonsId );
		expect( await actions() ).toEqual( [ 'submit' ] );

		const sidebar = await openSidebar( page, editor );
		await openPanel( sidebar, 'Buttons' );
		const previousGroup = sidebar.getByRole( 'group', { name: 'Previous' } );
		await previousGroup.getByRole( 'checkbox', { name: 'Previous button' } ).click();
		await expect.poll( actions ).toEqual( [ 'submit', 'previous' ] );
		await previousGroup.getByRole( 'textbox', { name: 'Label' } ).fill( 'Back' );
		await expect( editor.canvas.getByText( 'Back', { exact: true } ) ).toBeVisible();

		const duplicateId = await page.evaluate( ( id ) => {
			const buttons = window.wp.data.select( 'core/block-editor' ).getBlock( id );
			const prev = buttons.innerBlocks.find( ( b ) => b.attributes.action === 'previous' );
			const dup = window.wp.blocks.createBlock( 'pwforms/button', { ...prev.attributes } );
			window.wp.data.dispatch( 'core/block-editor' ).insertBlock( dup, buttons.innerBlocks.length, id, false );
			return dup.clientId;
		}, buttonsId );
		await expect( previousGroup.getByRole( 'checkbox', { name: 'Previous button 1' } ) ).toBeVisible();
		await expect( previousGroup.getByRole( 'checkbox', { name: 'Previous button 2' } ) ).toBeVisible();

		// Child button exposes the segmented Action radiogroup and hides parent Buttons panel.
		await selectBlock( page, duplicateId );
		const actionGroup = sidebar.getByRole( 'radiogroup', { name: 'Action' } );
		for ( const name of [ 'Submit', 'Reset', 'Next', 'Previous' ] ) {
			await expect( actionGroup.getByRole( 'radio', { name, exact: true } ) ).toBeVisible();
		}
		await expect( page.locator( '.pwforms-button-editor__action-icon' ) ).toHaveCount( 0 );
		await expect( sidebar.getByRole( 'button', { name: 'Buttons', exact: true } ) ).toHaveCount( 0 );

		await actionGroup.getByRole( 'radio', { name: 'Next', exact: true } ).click();
		await expect.poll( () => page.evaluate( ( id ) => window.wp.data.select( 'core/block-editor' ).getBlockAttributes( id ).action, duplicateId ) ).toBe( 'next' );

		await selectBlock( page, buttonsId );
		await expect( sidebar.getByRole( 'checkbox', { name: 'Next button' } ) ).toBeChecked();
		await previousGroup.getByRole( 'checkbox', { name: 'Previous button' } ).click();
		await expect.poll( actions ).toEqual( [ 'submit', 'next' ] );

		await sidebar.getByRole( 'checkbox', { name: 'Next button' } ).click();
		await sidebar.getByRole( 'checkbox', { name: 'Submit button' } ).click();
		await expect.poll( actions ).toEqual( [] );

		await editor.saveDraft();
		await reloadEditor( page );
		buttonsId = await selectButtons();
		await openSidebar( page, editor );
		await openPanel( sidebar, 'Buttons' );
		await expect.poll( actions ).toEqual( [] );

		const resetGroup = sidebar.getByRole( 'group', { name: 'Reset' } );
		await expect( resetGroup.getByRole( 'textbox', { name: 'Label' } ) ).toBeDisabled();
		await resetGroup.getByRole( 'checkbox', { name: 'Reset button' } ).click();
		await expect.poll( actions ).toEqual( [ 'reset' ] );
		const freshReset = await page.evaluate( ( id ) => window.wp.data.select( 'core/block-editor' ).getBlock( id ).innerBlocks[ 0 ].attributes, buttonsId );
		expect( freshReset ).toMatchObject( { text: 'Reset' } );
		expect( freshReset.className ).toBeUndefined();
		expect( freshReset.style ).toBeUndefined();

		await editor.saveDraft();
		await reloadEditor( page );
		buttonsId = await selectButtons();
		await expect.poll( actions ).toEqual( [ 'reset' ] );
	} );

	test( 'choice field Settings own defaults while Options table edits rows and Dropdown toggles placeholder', async ( { admin, editor, page } ) => {
		await newForm( admin, page, 'E2E Choice Editor Form' );
		await resetBlocks( page, [ [ 'pwforms/radio-buttons', {
			label: 'Plan',
			options: [ { value: 'free', label: 'Free' }, { value: 'pro', label: 'Pro' }, { value: 'team', label: 'Team' } ],
		} ] ], 0 );

		const sidebar = await openSidebar( page, editor );
		const firstToggle = sidebar.locator( '.components-panel__body-toggle' ).first();
		await expect( firstToggle ).toContainText( 'Settings' );
		await expect( firstToggle ).toHaveAttribute( 'aria-expanded', 'true' );
		await openPanel( sidebar, 'Options' );

		const table = sidebar.locator( '.pwforms-options-table' );
		const head = table.locator( '.pwforms-options-table__head' );
		await expect( head ).toContainText( 'Label' );
		await expect( head ).toContainText( 'Value' );
		await expect( head ).not.toContainText( 'Default' );
		await expect( page.locator( '.components-card.pwforms-field-editor__options' ) ).toHaveCount( 0 );
		await expect( table.locator( '.pwforms-options-table__radio' ) ).toHaveCount( 0 );
		await expect( table.locator( '.pwforms-options-table__row' ) ).toHaveCount( 3 );
		await expect( editor.canvas.getByRole( 'radio' ) ).toHaveCount( 0 );
		await expect( editor.canvas.getByText( 'Pro', { exact: true } ) ).toBeVisible();

		const blockAttr = ( key ) => page.evaluate( ( k ) => window.wp.data.select( 'core/block-editor' ).getBlocks()[ 0 ].attributes[ k ], key );
		const defaultSelect = sidebar.getByRole( 'combobox', { name: 'Default value', exact: true } );
		await defaultSelect.selectOption( { label: 'Pro' } );
		await expect.poll( () => blockAttr( 'defaultValue' ) ).toBe( 'pro' );
		await expect.poll( () => blockAttr( 'defaultMode' ) ).toBe( 'option' );
		await defaultSelect.selectOption( { label: 'No default' } );
		await expect.poll( () => blockAttr( 'defaultValue' ) ).toBe( '' );
		await defaultSelect.selectOption( { label: 'Custom' } );
		await sidebar.getByRole( 'textbox', { name: 'Custom default value' } ).fill( '=(%price% > 10)' );
		await expect.poll( () => blockAttr( 'defaultMode' ) ).toBe( 'custom' );
		await expect.poll( () => blockAttr( 'defaultValue' ) ).toBe( '=(%price% > 10)' );
		await expect( editor.canvas.getByText( '=(%price% > 10)', { exact: true } ) ).toHaveCount( 0 );

		await table.locator( '.pwforms-options-table__row' ).first().getByRole( 'button', { name: 'Move down' } ).click();
		await expect.poll( async () => ( await blockAttr( 'options' ) ).map( ( o ) => o.value ) ).toEqual( [ 'pro', 'free', 'team' ] );
		await sidebar.getByRole( 'button', { name: 'Add option' } ).click();
		await expect.poll( async () => ( await blockAttr( 'options' ) ).length ).toBe( 4 );
		await table.locator( '.pwforms-options-table__row' ).first().getByRole( 'button', { name: 'Remove option' } ).click();
		await expect.poll( async () => ( await blockAttr( 'options' ) ).length ).toBe( 3 );
		await table.getByLabel( 'Option value', { exact: true } ).first().fill( 'starter' );
		await expect.poll( async () => ( await blockAttr( 'options' ) )[ 0 ].value ).toBe( 'starter' );

		await resetBlocks( page, [ [ 'pwforms/multiple-checkboxes', {
			label: 'Topics',
			options: [ { value: 'a', label: 'Alpha', defaultChecked: false }, { value: 'b', label: 'Beta', defaultChecked: false } ],
		} ] ], 0 );
		const defaultCheckboxes = sidebar.getByRole( 'checkbox', { name: /^Default:/ } );
		await expect( defaultCheckboxes ).toHaveCount( 2 );
		await defaultCheckboxes.nth( 0 ).check();
		await defaultCheckboxes.nth( 1 ).check();
		await expect.poll( async () => ( await blockAttr( 'options' ) ).filter( ( o ) => o.defaultChecked ).length ).toBe( 2 );

		await resetBlocks( page, [ [ 'pwforms/dropdown', {
			label: 'Country',
			options: [ { value: 'ch', label: 'Switzerland' }, { value: 'de', label: 'Germany' } ],
		} ] ], 0 );
		const placeholderToggle = sidebar.getByRole( 'checkbox', { name: 'Show placeholder option' } );
		await expect( placeholderToggle ).toBeChecked();
		await placeholderToggle.uncheck();
		await expect.poll( () => blockAttr( 'showPlaceholder' ) ).toBe( false );
	} );

	test( 'textfield variations switch via toolbar without stranding placeholders and use the validation modal', async ( { admin, editor, page } ) => {
		await newForm( admin, page, 'E2E Textfield Variations' );

		const registry = await page.evaluate( () => {
			const store = window.wp.data.select( 'core/blocks' );
			return {
				defaultName: store.getDefaultBlockVariation( 'pwforms/textfield', 'inserter' )?.name,
				variations: store.getBlockVariations( 'pwforms/textfield' ).map( ( v ) => ( {
					name: v.name, inputType: v.attributes?.inputType, placeholder: v.attributes?.placeholder, isActive: v.isActive, scope: v.scope,
				} ) ),
			};
		} );
		expect( registry.defaultName ).toBe( 'text' );
		expect( registry.variations.map( ( v ) => v.name ) ).toEqual( [ 'text', 'email', 'tel', 'url', 'number', 'password', 'date', 'time', 'decimal', 'currency' ] );
		for ( const v of registry.variations ) {
			expect( v ).toMatchObject( { inputType: v.name, isActive: [ 'inputType' ], scope: [ 'inserter', 'block' ] } );
			expect( v.placeholder ).not.toBeUndefined();
		}
		expect( Object.fromEntries( registry.variations.map( ( v ) => [ v.name, v.placeholder ] ) ) ).toMatchObject( { email: 'you@example.com', url: 'https://example.com', number: '' } );

		// Switching URL -> Integer via toolbar clears the stale URL placeholder.
		const [ clientId ] = await resetBlocks( page, [ [ 'pwforms/textfield', { fieldKey: 'field', label: 'Website', inputType: 'url', placeholder: 'https://example.com' } ] ], 0 );
		const activeState = () => page.evaluate( ( id ) => {
			const a = window.wp.data.select( 'core/block-editor' ).getBlockAttributes( id );
			return { inputType: a.inputType, placeholder: a.placeholder, active: window.wp.data.select( 'core/blocks' ).getActiveBlockVariation( 'pwforms/textfield', a )?.name };
		}, clientId );

		const switcher = page.locator( '.block-editor-block-toolbar, .block-editor-block-contextual-toolbar' ).getByRole( 'button', { name: /^Change field type:/ } ).first();
		for ( const [ label, expected ] of [
			[ 'Integer', { inputType: 'number', placeholder: '', active: 'number' } ],
			[ 'Password', { inputType: 'password', placeholder: '', active: 'password' } ],
			[ 'Text', { inputType: 'text', placeholder: '', active: 'text' } ],
		] ) {
			await switcher.click();
			await page.getByRole( 'menuitem', { name: label } ).or( page.getByRole( 'menuitemradio', { name: label } ) ).first().click();
			await expect.poll( activeState ).toEqual( expected );
		}

		await editor.openDocumentSettingsSidebar();
		await expect( page.getByRole( 'button', { name: 'Validation', exact: true } ) ).toHaveCount( 1 );
		await expect( page.getByRole( 'combobox', { name: 'Input type' } ) ).toHaveCount( 0 );

		await openValidationPanel( page, editor );
		await expect( page.getByRole( 'switch', { name: 'Required' } ).or( page.getByRole( 'checkbox', { name: 'Required' } ) ).first() ).toBeVisible();
		await expect( page.getByRole( 'textbox', { name: 'Pattern (regular expression)' } ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'spinbutton', { name: 'Minimum length' } ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'spinbutton', { name: 'Maximum length' } ) ).toHaveCount( 0 );

		const { modal } = await openValidationModal( page, editor );

		for ( const [ label, val ] of [ [ 'Minimum length', '3' ], [ 'Maximum length', '12' ] ] ) {
			await modal.getByRole( 'button', { name: 'Add rule' } ).click();
			await page.getByRole( 'menuitem', { name: label } ).click();
			await modal.getByLabel( 'Character count' ).last().fill( val );
		}
		await modal.getByRole( 'button', { name: 'Apply' } ).click();

		await expect.poll( () => page.evaluate( ( id ) => {
			const a = window.wp.data.select( 'core/block-editor' ).getBlockAttributes( id );
			return { pattern: a.pattern, rules: a.validationRules.map( ( r ) => ( { type: r.type, parameters: r.parameters } ) ) };
		}, clientId ) ).toEqual( {
			pattern: undefined,
			rules: [ { type: 'minimum_length', parameters: { length: 3 } }, { type: 'maximum_length', parameters: { length: 12 } } ],
		} );
	} );

	test( 'saved email and password fields resolve to their variations, heal legacy defaults, and render native controls', async ( { admin, editor, page, requestUtils } ) => {
		const form = await seedForm( requestUtils, {
			title: 'E2E Saved Email And Password',
			content:
				fieldMarkup( 'textfield', { fieldKey: 'email', label: 'Email Address', inputType: 'email', placeholder: 'you@example.com' } ) +
				fieldMarkup( 'textfield', { fieldKey: 'password', label: 'Password', inputType: 'password', autocomplete: 'new-password', defaultValue: 'legacy-default' } ),
		} );
		const landing = await seedLandingPage( requestUtils, { title: 'E2E Saved Email Password Host', formId: form.id } );

		await admin.editPost( form.id );
		await waitForFormsEditorReady( page );

		const resolved = await page.evaluate( () => {
			const store = window.wp.data.select( 'core/blocks' );
			return window.wp.data.select( 'core/block-editor' ).getBlocks().map( ( b ) => ( {
				clientId: b.clientId, fieldKey: b.attributes.fieldKey, inputType: b.attributes.inputType,
				autocomplete: b.attributes.autocomplete, defaultValue: b.attributes.defaultValue,
				active: store.getActiveBlockVariation( 'pwforms/textfield', b.attributes )?.name,
			} ) );
		} );
		expect( resolved ).toEqual( [
			expect.objectContaining( { fieldKey: 'email', inputType: 'email', active: 'email' } ),
			expect.objectContaining( { fieldKey: 'password', inputType: 'password', autocomplete: 'new-password', defaultValue: '', active: 'password' } ),
		] );

		await selectBlock( page, resolved[ 1 ].clientId );
		await editor.openDocumentSettingsSidebar();
		const autocomplete = page.getByRole( 'combobox', { name: 'Autocomplete' } );
		await expect( autocomplete.locator( 'option' ) ).toHaveText( [ 'Off', 'Current password', 'New password' ] );
		await autocomplete.selectOption( 'current-password' );
		await expect.poll( () => page.evaluate( () => {
			const a = window.wp.data.select( 'core/block-editor' ).getSelectedBlock().attributes;
			return { autocomplete: a.autocomplete, defaultValue: a.defaultValue };
		} ) ).toEqual( { autocomplete: 'current-password', defaultValue: '' } );
		await autocomplete.selectOption( 'new-password' );
		await expect( editor.canvas.locator( '.pwforms-field__control[type="password"]' ) ).toHaveCount( 1 );

		await page.goto( landing.link );
		for ( const [ sel, attr, val ] of [
			[ 'input[name="email"]', 'type', 'text' ],
			[ 'input[name="email"]', 'inputmode', 'email' ],
			[ 'input[name="email"]', 'autocomplete', 'email' ],
			[ 'input[name="password"]', 'type', 'password' ],
			[ 'input[name="password"]', 'autocomplete', 'new-password' ],
		] ) {
			await expect( page.locator( sel ) ).toHaveAttribute( attr, val );
		}
		await expect( page.locator( 'input[name="password"]' ) ).not.toHaveAttribute( 'inputmode', /.+/ );
	} );

	test( 'derived field keys submit duplicate and empty labels distinctly, hide key inputs, and persist Reply-To', async ( { admin, editor, page, requestUtils } ) => {
		const form = await seedForm( requestUtils, {
			title: 'E2E Derived Field Keys Form',
			content:
				fieldMarkup( 'textfield', { label: 'Email', inputType: 'email' } ) +
				fieldMarkup( 'textfield', { label: 'Email', inputType: 'email' } ) +
				fieldMarkup( 'textfield', { label: '' } ) +
				buttonsMarkup( [ { text: 'Send', action: 'submit' } ] ),
		} );
		const landing = await seedLandingPage( requestUtils, { title: 'E2E Derived Field Keys Page', formId: form.id } );

		await page.goto( landing.link );
		const [ first, second, unlabeled ] = [ 'email', 'email-2', 'field' ].map( ( n ) => page.locator( `input[name="${ n }"]` ) );
		await first.fill( 'primary@example.org' );
		await second.fill( 'secondary@example.org' );
		await unlabeled.fill( 'a value' );

		const renderedForm = page.locator( '[data-pwforms-form]' );
		const status = renderedForm.locator( '[data-pwforms-status-message]' );
		const locationBefore = page.url();
		const [ submitResponse ] = await Promise.all( [
			page.waitForResponse( ( r ) => r.url().includes( '/pwforms/v1/submissions' ) && r.request().method() === 'POST' ),
			page.getByRole( 'button', { name: 'Send' } ).click(),
		] );
		expect( submitResponse.ok() ).toBe( true );
		await expect( status ).toHaveClass( /is-success/ );
		await expect( status ).toBeFocused();
		await expect( renderedForm ).not.toHaveAttribute( 'aria-busy', 'true' );
		expect( page.url() ).toBe( locationBefore );
		for ( const input of [ first, second, unlabeled ] ) {
			await expect( input ).toHaveValue( '' );
		}

		const submissions = await getSubmissions( requestUtils, { status: 'publish' } );
		expect( submissions ).toHaveLength( 1 );
		expect( submissions[ 0 ].meta._pwforms_payload ).toMatchObject( { email: 'primary@example.org', 'email-2': 'secondary@example.org', field: 'a value' } );
		expect( submissions[ 0 ].meta._pwforms_labels ).toMatchObject( { email: 'Email', 'email-2': 'Email' } );

		// Inspector exposes no field-key/id input; unsaved rename resolves Reply-To via server descriptor.
		await newForm( admin, page, 'E2E Server Field Descriptor Form' );
		const [ fieldId ] = await resetBlocks( page, [ [ 'pwforms/textfield', { label: 'Old email', inputType: 'email' } ] ], 0 );

		await editor.openDocumentSettingsSidebar();
		await expect( editor.canvas.locator( '.pwforms-field__label [contenteditable="true"]' ) ).toBeVisible();
		await expect( page.getByRole( 'textbox', { name: 'Label', exact: true } ) ).toHaveCount( 1 );
		await expect( page.getByRole( 'textbox', { name: /field key|field id/i } ) ).toHaveCount( 0 );

		await page.evaluate( () => {
			window.wp.data.dispatch( 'core/block-editor' ).clearSelectedBlock();
			window.wp.data.dispatch( 'core/edit-post' )?.openGeneralSidebar?.( 'edit-post/document' );
		} );
		const { modal } = await openSettingsModal( page, editor );
		const renamedLabel = 'Über E-Mail 名前';
		const descriptorPromise = page.waitForResponse( ( r ) =>
			decodeURIComponent( r.url() ).includes( '/pwforms/v1/forms/field-descriptors' ) &&
			r.request().method() === 'POST' && Boolean( r.request().postData()?.includes( renamedLabel ) )
		);
		await page.evaluate( ( [ id, label ] ) => window.wp.data.dispatch( 'core/block-editor' ).updateBlockAttributes( id, { label } ), [ fieldId, renamedLabel ] );
		const serverKey = ( await ( await descriptorPromise ).json() ).fields[ 0 ].key;

		await modal.getByRole( 'tab', { name: 'Actions' } ).click();
		const replyTo = modal.getByRole( 'combobox', { name: 'Reply-To field' } );
		await expect( replyTo.locator( `option[value="${ serverKey }"]` ) ).toHaveText( renamedLabel );
		await replyTo.selectOption( serverKey );
		await modal.getByRole( 'button', { name: 'Close' } ).click();
		await editor.saveDraft();
		expect( ( await fetchForm( requestUtils, Number( new URL( page.url() ).searchParams.get( 'post' ) ) ) ).meta._pwforms_actions[ 0 ].settings.replyToField ).toBe( serverKey );
	} );

	test( 'block containment, embed picker, textfield-to-textarea, and group-to-page transforms respect post types', async ( { admin, editor, page, requestUtils } ) => {
		const targetForm = await seedForm( requestUtils, {
			title: 'E2E Embed Target',
			content: fieldMarkup( 'textfield', { fieldKey: 'name', label: 'Name' } ),
		} );

		await newForm( admin, page, 'E2E Containment And Transforms', true );
		const inFormEditor = await page.evaluate( () => {
			const select = window.wp.data.select( 'core/block-editor' );
			const pageId = select.getBlocks().find( ( b ) => b.name === 'pwforms/page' ).clientId;
			return {
				inPage: [ 'pwforms/textfield', 'pwforms/dropdown', 'pwforms/buttons', 'pwforms/form' ].map( ( n ) => select.canInsertBlockType( n, pageId ) ),
				atRoot: [ 'pwforms/textfield', 'pwforms/form', 'pwforms/page' ].map( ( n ) => select.canInsertBlockType( n ) ),
			};
		} );
		expect( inFormEditor ).toEqual( { inPage: [ true, true, true, false ], atRoot: [ false, false, true ] } );

		const transformed = await page.evaluate( ( rule ) => {
			const { createBlock, switchToBlockType } = window.wp.blocks;
			const [ next ] = switchToBlockType(
				createBlock( 'pwforms/textfield', { fieldKey: 'subject', label: 'Subject', validationRules: [ rule ] } ),
				'pwforms/textarea'
			);
			return { name: next?.name, attributes: next?.attributes };
		}, validationRule( uuid( 1 ), 'required' ) );
		expect( transformed.name ).toBe( 'pwforms/textarea' );
		expect( transformed.attributes ).toMatchObject( {
			fieldKey: 'subject', label: 'Subject',
			validationRules: [ expect.objectContaining( { type: 'required', parameters: {} } ) ],
		} );

		// core/group -> pwforms/page transform works in form editor via toolbar switcher.
		const [ groupId ] = await resetBlocks( page, [ [ 'core/group', {}, [ [ 'pwforms/textfield', { label: 'Name' } ] ] ] ], 0 );
		expect( await page.evaluate( ( id ) =>
			window.wp.blocks.getPossibleBlockTransformations( [ window.wp.data.select( 'core/block-editor' ).getBlock( id ) ] ).map( ( t ) => t.name ),
			groupId
		) ).toContain( 'pwforms/page' );

		await page.getByRole( 'toolbar', { name: 'Block tools' } ).getByRole( 'button', { name: 'Group', exact: true } ).click();
		await page.getByRole( 'menuitem', { name: 'Form Page' } ).click();
		expect( await page.evaluate( () => {
			const blocks = window.wp.data.select( 'core/block-editor' ).getBlocks();
			const p = blocks.find( ( b ) => b.name === 'pwforms/page' );
			return { topLevel: blocks.map( ( b ) => b.name ), inner: p?.innerBlocks.map( ( b ) => b.name ), pageIndex: p?.attributes?.pageIndex };
		} ) ).toEqual( { topLevel: [ 'pwforms/page' ], inner: [ 'pwforms/textfield' ], pageIndex: 0 } );

		// Normal page hides page/field blocks & group->page transform, while keeping embed picker.
		await admin.createNewPost( { postType: 'page', title: 'Normal Page' } );
		await page.waitForFunction( () => window.wp?.blocks?.getBlockType( 'pwforms/form' ) && window.wp?.data?.select( 'core/block-editor' ) );

		const onNormalPage = await page.evaluate( () => {
			const select = window.wp.data.select( 'core/block-editor' );
			const { createBlock, getPossibleBlockTransformations } = window.wp.blocks;
			const group = createBlock( 'core/group', {}, [ createBlock( 'core/paragraph', { content: 'Hello' } ) ] );
			return {
				insertable: [ 'pwforms/page', 'pwforms/textfield', 'pwforms/dropdown', 'pwforms/buttons', 'pwforms/form' ].map( ( n ) => select.canInsertBlockType( n ) ),
				groupTargets: getPossibleBlockTransformations( [ group ] ).map( ( t ) => t.name ),
			};
		} );
		expect( onNormalPage.insertable ).toEqual( [ false, false, false, false, true ] );
		expect( onNormalPage.groupTargets ).not.toContain( 'pwforms/page' );

		await editor.insertBlock( { name: 'pwforms/form' } );
		await expect( editor.canvas.locator( '.components-placeholder' ).first() ).toBeVisible();
		expect( await page.evaluate( ( formId ) => {
			const select = window.wp.data.select( 'core/block-editor' );
			const block = select.getBlocks().find( ( b ) => b.name === 'pwforms/form' );
			window.wp.data.dispatch( 'core/block-editor' ).updateBlockAttributes( block.clientId, { formId } );
			return select.getBlockAttributes( block.clientId ).formId;
		}, targetForm.id ) ).toBe( targetForm.id );
	} );

	test( 'semantic input purpose persists starter values, overrides, transform resets, and public autofill', async ( { admin, editor, page, requestUtils } ) => {
		await newForm( admin, page, 'Semantic starter one', true );
		expect( ( await starterFieldState( page ) ).map( ( f ) => f.purpose ) ).toEqual( [ 'name', 'organization', 'email', 'tel', 'message' ] );
		const firstFormId = await editor.publishPost();

		await newForm( admin, page, 'Semantic starter two', true );
		await selectStarterField( page, 'Name' );
		await editor.openDocumentSettingsSidebar();

		const purposeControl = page.getByLabel( 'Input purpose' );
		await expect( purposeControl ).toHaveValue( 'name' );
		await purposeControl.selectOption( 'inherit' );
		await expect.poll( async () => ( await starterFieldState( page ) )[ 0 ].purpose ).toBe( 'inherit' );
		const secondFormId = await editor.publishPost();
		expect( ( await fetchForm( requestUtils, secondFormId ) ).content.raw ).toContain( '"semanticPurpose":"inherit"' );

		await reloadEditor( page );
		await waitForStarterFields( page );
		await selectStarterField( page, 'Name' );
		await editor.openDocumentSettingsSidebar();
		await expect( page.getByLabel( 'Input purpose' ) ).toHaveValue( 'inherit' );

		await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			const pageId = window.wp.data.select( 'core/block-editor' ).getBlocks()[ 0 ].clientId;
			window.wp.data.dispatch( 'core/block-editor' ).insertBlocks( [
				createBlock( 'pwforms/textfield', { label: 'Untouched Email', inputType: 'email' } ),
				createBlock( 'pwforms/textarea', { label: 'Untouched Textarea' } ),
			], undefined, pageId );
		} );
		await expect.poll( async () => ( await starterFieldState( page ) ).filter( ( f ) => f.label.startsWith( 'Untouched' ) ).map( ( f ) => f.purpose ) ).toEqual( [ 'inherit', 'inherit' ] );

		await selectStarterField( page, 'Company' );
		await page.getByLabel( 'Input purpose' ).selectOption( 'name' );
		await selectStarterField( page, 'Phone' );
		await page.getByLabel( 'Input purpose' ).selectOption( 'organization' );
		await page.getByRole( 'toolbar', { name: 'Block tools' } ).getByRole( 'button', { name: 'Phone', exact: true } ).click();
		await page.getByRole( 'menuitem', { name: 'Textarea', exact: true } ).click();
		await expect.poll( async () => ( await starterFieldState( page ) ).find( ( f ) => f.label === 'Phone' ) ).toMatchObject( { purpose: 'inherit' } );

		await saveForm( page );
		const secondSaved = await fetchForm( requestUtils, secondFormId );
		expect( secondSaved.content.raw ).toContain( '"semanticPurpose":"name"' );
		expect( secondSaved.content.raw ).toContain( 'wp:pwforms/textarea' );
		expect( secondSaved.content.raw.match( /"semanticPurpose":"inherit"/g ) ).toHaveLength( 4 );

		await reloadEditor( page );
		await waitForStarterFields( page );
		await editor.openDocumentSettingsSidebar();
		for ( const label of [ 'Name', 'Phone', 'Untouched Email', 'Untouched Textarea' ] ) {
			await selectStarterField( page, label );
			await expect( page.getByLabel( 'Input purpose' ) ).toHaveValue( 'inherit' );
		}

		const landing = await seedLandingPage( requestUtils, {
			title: 'Semantic purpose landing',
			content: embedMarkup( firstFormId ) + embedMarkup( secondFormId ),
		} );
		await page.goto( landing.link );
		const forms = page.locator( '[data-pwforms-form]' );
		await expect( forms ).toHaveCount( 2 );
		for ( const [ idx, sel, attr ] of [
			[ 0, 'input[name="name"]', 'name' ], [ 0, 'input[name="company"]', 'organization' ],
			[ 0, 'input[name="email"]', 'email' ], [ 0, 'input[name="phone"]', 'tel' ],
			[ 1, 'input[name="company"]', 'name' ], [ 1, 'input[name="untouched-email"]', 'email' ],
		] ) {
			await expect( forms.nth( idx ).locator( sel ) ).toHaveAttribute( 'autocomplete', attr );
		}
		await expect( forms.nth( 1 ).locator( 'textarea[name="phone"]' ) ).not.toHaveAttribute( 'autocomplete', /.+/ );
	} );

	test( 'blank labels stay empty in Gutenberg while public controls remain named and keyboard operable', async ( { admin, editor, page, requestUtils } ) => {
		await newForm( admin, page, 'Empty accessible names' );
		await resetBlocks( page, [
			[ 'pwforms/page', {}, [
				[ 'core/heading', { content: 'Details' } ],
				[ 'pwforms/textfield', { fieldKey: 'customer_name', label: '' } ],
				[ 'pwforms/textarea', { fieldKey: 'customer_note', label: '' } ],
				[ 'pwforms/single-checkbox', { fieldKey: 'privacy_consent', label: '', value: 'yes' } ],
				[ 'pwforms/multiple-checkboxes', { fieldKey: 'topics', label: '', options: [ { value: 'strategy', label: 'Strategy', defaultChecked: false } ] } ],
				[ 'pwforms/radio-buttons', { fieldKey: 'contact_method', label: '', options: [ { value: 'email', label: 'Email' }, { value: 'phone', label: 'Phone' } ] } ],
				[ 'pwforms/dropdown', { fieldKey: 'home_country', label: '', options: [ { value: 'ch', label: 'Switzerland' }, { value: 'de', label: 'Germany' } ] } ],
				[ 'pwforms/buttons', {}, [
					[ 'pwforms/button', { text: '', action: 'next' } ],
					[ 'pwforms/button', { text: 'Next 1', action: 'next' } ],
					[ 'pwforms/button', { text: '', action: 'next' } ],
					[ 'pwforms/button', { text: '', action: 'reset' } ],
				] ],
			] ],
			[ 'pwforms/page', {}, [
				[ 'core/heading', { content: 'Finish' } ],
				[ 'pwforms/buttons', {}, [
					[ 'pwforms/button', { text: '', action: 'previous' } ],
					[ 'pwforms/button', { text: '', action: 'submit' } ],
				] ],
			] ],
		] );

		for ( const [ role, name ] of [
			[ 'group', 'topics' ], [ 'group', 'contact method' ],
			[ 'textbox', 'Placeholder for customer name' ], [ 'textbox', 'Placeholder for customer note' ],
		] ) {
			await expect( editor.canvas.getByRole( role, { name, exact: true } ) ).toBeVisible();
		}
		await expect( editor.canvas.getByRole( 'button', { name: 'Next 2', exact: true } ) ).toHaveCount( 1 );
		await expect( editor.canvas.getByRole( 'button', { name: 'Next 3', exact: true } ) ).toHaveCount( 1 );

		const formId = await editor.publishPost();
		await reloadEditor( page );
		expect( await page.evaluate( () => {
			const collect = ( blocks ) => blocks.flatMap( ( b ) => [ b, ...collect( b.innerBlocks ) ] );
			return collect( window.wp.data.select( 'core/block-editor' ).getBlocks() )
				.filter( ( b ) => b.name.startsWith( 'pwforms/' ) && ( 'label' in b.attributes || 'text' in b.attributes ) )
				.map( ( b ) => b.attributes.label ?? b.attributes.text );
		} ) ).toEqual( [ '', '', '', '', '', '', '', 'Next 1', '', '', '', '' ] );

		const host = await seedLandingPage( requestUtils, {
			title: 'Empty accessible names host',
			content:
				embedMarkup( formId, { embedId: 'a1100000-0000-4000-8000-000000000001' } ) +
				embedMarkup( formId, { embedId: 'a1100000-0000-4000-8000-000000000002' } ),
		} );
		await page.goto( host.link );

		const forms = page.locator( '[data-pwforms-form]' );
		await expect( forms ).toHaveCount( 2 );
		for ( const form of [ forms.nth( 0 ), forms.nth( 1 ) ] ) {
			for ( const [ role, name ] of [
				[ 'textbox', 'customer name' ], [ 'textbox', 'customer note' ], [ 'checkbox', 'privacy consent' ],
				[ 'group', 'topics' ], [ 'group', 'contact method' ], [ 'combobox', 'home country' ],
			] ) {
				await expect( form.getByRole( role, { name, exact: true } ) ).toBeVisible();
			}
		}

		const [ firstPage, secondPage, siblingFirst, siblingSecond ] = [
			forms.nth( 0 ).locator( '[data-page-index="0"]' ), forms.nth( 0 ).locator( '[data-page-index="1"]' ),
			forms.nth( 1 ).locator( '[data-page-index="0"]' ), forms.nth( 1 ).locator( '[data-page-index="1"]' ),
		];
		await expect( secondPage ).toBeHidden();
		await expect( siblingFirst ).toBeVisible();
		await expect( siblingSecond ).toBeHidden();
		expect( await firstPage.locator( 'button[data-pwforms-action]' ).evaluateAll( ( btns ) =>
			btns.map( ( b ) => ( { name: b.getAttribute( 'aria-label' ), text: b.textContent, type: b.type } ) )
		) ).toEqual( [
			{ name: 'Next 2', text: '', type: 'button' }, { name: null, text: 'Next 1', type: 'button' },
			{ name: 'Next 3', text: '', type: 'button' }, { name: 'Reset', text: '', type: 'button' },
		] );

		await firstPage.getByRole( 'button', { name: 'Next 2' } ).focus();
		await page.keyboard.press( 'Enter' );
		await expect( secondPage ).toBeVisible();
		await expect( siblingFirst ).toBeVisible();
		await expect( siblingSecond ).toBeHidden();
		await expect( secondPage.getByRole( 'button', { name: 'Previous', exact: true } ) ).toBeEnabled();
		await expect( secondPage.getByRole( 'button', { name: 'Submit', exact: true } ) ).toHaveAttribute( 'type', 'submit' );

		await secondPage.getByRole( 'button', { name: 'Previous' } ).focus();
		await page.keyboard.press( 'Enter' );
		await expect( firstPage ).toBeVisible();
	} );

	test( 'form editor preserves vertical gap before Form Buttons, horizontal gap in Form Columns, and horizontal gap between Form Buttons', async ( {
		admin,
		editor,
		page,
	} ) => {
		await page.setViewportSize( { width: 1440, height: 1000 } );
		await newForm( admin, page, 'Editor Spacing Regression' );
		await resetBlocks( page, [
			[ 'pwforms/page', { pageIndex: 0 }, [
				[ 'core/columns', { pwformsRole: 'form-columns', pwformsLabelPosition: 'top', className: 'pwforms-form-columns' }, [
					[ 'core/column', {}, [ [ 'pwforms/textfield', { fieldKey: 'first_name', label: 'First name' } ] ] ],
					[ 'core/column', {}, [ [ 'pwforms/textfield', { fieldKey: 'last_name', label: 'Last name' } ] ] ],
				] ],
				[ 'pwforms/textfield', { fieldKey: 'full_name', label: 'Full name' } ],
				[ 'pwforms/textfield', { fieldKey: 'email', label: 'Email', inputType: 'email' } ],
				[ 'pwforms/buttons', {}, [
					[ 'pwforms/button', { text: 'Reset', action: 'reset' } ],
					[ 'pwforms/button', { text: 'Next step', action: 'next' } ],
				] ],
			] ],
		] );

		const pageEditor = editor.canvas.locator( '.pwforms-page-editor' ).first();
		await expect( pageEditor.locator( '.pwforms-buttons-editor .wp-block-button' ) ).toHaveCount( 2 );
		await expect( pageEditor.locator( '.pwforms-form-columns > .wp-block-column' ) ).toHaveCount( 2 );
		await expect( pageEditor.locator( '.pwforms-form-columns .pwforms-field__control' ) ).toHaveCount( 2 );
		await expect( pageEditor.locator( '.pwforms-field-editor' ) ).toHaveCount( 4 );

		const metrics = await pageEditor.evaluate( ( root ) => {
			const standaloneFields = Array.from( root.querySelectorAll( '.pwforms-field-editor' ) ).filter(
				( el ) => ! el.closest( '.pwforms-form-columns' )
			);
			const columnsWrap = root.querySelector( '.pwforms-form-columns' );
			const buttonsWrap = root.querySelector( '.pwforms-buttons-editor' );
			const buttons = buttonsWrap.querySelectorAll( '.wp-block-button' );
			const cols = columnsWrap.querySelectorAll( ':scope > .wp-block-column' );
			const col0Field = cols[ 0 ].querySelector( '.pwforms-field-editor' );
			const col1Field = cols[ 1 ].querySelector( '.pwforms-field-editor' );

			const colsBox = columnsWrap.getBoundingClientRect();
			const f0 = standaloneFields[ 0 ].getBoundingClientRect();
			const f1 = standaloneFields[ 1 ].getBoundingClientRect();
			const btnWrapBox = buttonsWrap.getBoundingClientRect();
			const b0 = buttons[ 0 ].getBoundingClientRect();
			const b1 = buttons[ 1 ].getBoundingClientRect();
			const c0 = cols[ 0 ].getBoundingClientRect();
			const c1 = cols[ 1 ].getBoundingClientRect();
			const f0Label = standaloneFields[ 0 ].querySelector( '.pwforms-field__label' ).getBoundingClientRect();
			const f0Control = standaloneFields[ 0 ].querySelector( '.pwforms-field__control' ).getBoundingClientRect();
			const col0Label = col0Field.querySelector( '.pwforms-field__label' ).getBoundingClientRect();
			const col0Control = col0Field.querySelector( '.pwforms-field__control' ).getBoundingClientRect();
			const col1Control = col1Field.querySelector( '.pwforms-field__control' ).getBoundingClientRect();

			return {
				columnsToFieldGap: f0.top - colsBox.bottom,
				fieldToFieldGap: f1.top - f0.bottom,
				fieldToButtonsGap: btnWrapBox.top - f1.bottom,
				firstButtonTopGap: b0.top - f1.bottom,
				buttonHorizontalGap: b1.left - b0.right,
				buttonsSameRow: Math.abs( b0.top - b1.top ) <= 4,
				columnsHorizontalGap: c1.left - c0.right,
				columnsControlGap: col1Control.left - col0Control.right,
				leftBaselineApplied: f0Label.right <= f0Control.left + 2,
				columnsTopOverride: col0Label.bottom <= col0Control.top + 2,
			};
		} );

		expect( metrics.fieldToFieldGap ).toBeGreaterThanOrEqual( 12 );
		expect( Math.abs( metrics.columnsToFieldGap - metrics.fieldToFieldGap ) ).toBeLessThanOrEqual( 2 );
		expect( Math.abs( metrics.fieldToButtonsGap - metrics.fieldToFieldGap ) ).toBeLessThanOrEqual( 2 );
		expect( metrics.firstButtonTopGap ).toBeGreaterThanOrEqual( metrics.fieldToFieldGap - 2 );
		expect( metrics.buttonsSameRow ).toBe( true );
		expect( metrics.buttonHorizontalGap ).toBeGreaterThanOrEqual( 8 );
		expect( metrics.columnsHorizontalGap ).toBeGreaterThanOrEqual( 12 );
		expect( metrics.columnsControlGap ).toBeGreaterThanOrEqual( 12 );
		expect( metrics.leftBaselineApplied ).toBe( true );
		expect( metrics.columnsTopOverride ).toBe( true );
	} );
} );
