const fs = require( 'fs' );
const path = require( 'path' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const {
	cleanValidationRecords,
	openValidationModal,
	rule,
	uuid,
	waitForFormsEditorReady,
} = require( './helpers/validation-fixtures' );

const ARTIFACTS = path.join( __dirname, 'artifacts', 'validation-rules' );
fs.mkdirSync( ARTIFACTS, { recursive: true } );

const seedEditorField = async ( page, attributes = {}, siblings = [] ) =>
	page.evaluate(
		( { fieldAttributes, siblingAttributes } ) => {
			const { createBlock } = window.wp.blocks;
			const blocks = [
				createBlock( 'pwforms/textfield', {
					fieldKey: 'subject',
					label: 'Subject',
					inputType: 'text',
					...fieldAttributes,
				} ),
				...siblingAttributes.map( ( item ) =>
					createBlock( 'pwforms/textfield', item )
				),
			];
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			dispatch.resetBlocks( blocks );
			dispatch.selectBlock( blocks[ 0 ].clientId );
			return blocks[ 0 ].clientId;
		},
		{ fieldAttributes: attributes, siblingAttributes: siblings }
	);

const seedPagedEditorFields = async ( page, currentPage ) =>
	page.evaluate( ( selectedPage ) => {
		const { createBlock } = window.wp.blocks;
		const earlier = createBlock( 'pwforms/textfield', {
			fieldKey: 'earlier',
			label: 'Earlier',
		} );
		const current = createBlock( 'pwforms/textfield', {
			fieldKey: 'current',
			label: 'Current',
		} );
		const later = createBlock( 'pwforms/textfield', {
			fieldKey: 'later',
			label: 'Later',
		} );
		const first = createBlock(
			'pwforms/page',
			{ pageIndex: 0 },
			selectedPage === 0 ? [ current ] : [ earlier ]
		);
		const second = createBlock(
			'pwforms/page',
			{ pageIndex: 1 },
			selectedPage === 0 ? [ later ] : [ current ]
		);
		const dispatch = window.wp.data.dispatch( 'core/block-editor' );
		dispatch.resetBlocks( [ first, second ] );
		dispatch.selectBlock( current.clientId );
	}, currentPage );

test.describe( 'Flexible validation editor', () => {
	test.beforeEach( async ( { admin, page, requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await cleanValidationRecords( requestUtils );
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Flexible validation editor E2E',
		} );
		await waitForFormsEditorReady( page );
	} );

	test( 'localizes every built-in rule and its registry-driven parameter controls', async ( {
		page,
	} ) => {
		const definitions = await page.evaluate( () =>
			Object.fromEntries(
				Object.entries(
					window.pwformsEditorConfig.validationRuleDefinitions
				).map( ( [ type, definition ] ) => [
					type,
					( definition.editor?.parameters || [] ).map(
						( parameter ) => parameter.type
					),
				] )
			)
		);
		expect( definitions ).toEqual( {
			required: [],
			minimum_length: [ 'number' ],
			maximum_length: [ 'number' ],
			minimum_value: [ 'text' ],
			maximum_value: [ 'text' ],
			minimum_date: [ 'segmented', 'date', 'formula' ],
			maximum_date: [ 'segmented', 'date', 'formula' ],
			minimum_time: [ 'segmented', 'time', 'formula' ],
			maximum_time: [ 'segmented', 'time', 'formula' ],
			equals_field: [ 'field', 'toggle' ],
			custom_formula: [ 'formula' ],
			email_format: [],
			phone_format: [],
			url_format: [],
			integer_format: [],
			date_format: [],
			time_format: [],
			decimal_format: [],
			currency_format: [],
			wordpress_email_available: [],
			wordpress_username_available: [],
			wordpress_username_format: [],
		} );
	} );

	test( 'keeps Required synchronized and applies a transactional ordered draft', async ( {
		editor,
		page,
	} ) => {
		const clientId = await seedEditorField( page );
		await editor.openDocumentSettingsSidebar();
		const panel = page.getByRole( 'button', {
			name: 'Validation',
			exact: true,
		} );
		await panel.click();
		await page.getByRole( 'checkbox', { name: 'Required' } ).check();

		let stored = await page.evaluate(
			( id ) =>
				window.wp.data
					.select( 'core/block-editor' )
					.getBlockAttributes( id )
					.validationRules.map( ( item ) => item.type ),
			clientId
		);
		expect( stored ).toEqual( [ 'required' ] );

		const { modal, trigger } = await openValidationModal( page, editor );
		await expect(
			modal.getByText( '1 rule', { exact: true } )
		).toBeVisible();
		await modal.getByRole( 'button', { name: 'Add rule' } ).click();
		await page.getByRole( 'menuitem', { name: 'Minimum length' } ).click();
		await modal.getByLabel( 'Character count' ).fill( '4' );
		await modal
			.getByRole( 'button', { name: 'Move Minimum length up' } )
			.focus();
		await page.keyboard.press( 'Enter' );
		await expect(
			modal.locator( '.pwforms-validation-rule strong' ).first()
		).toHaveText( 'Minimum length' );
		await modal.getByRole( 'button', { name: 'Apply' } ).click();
		await expect( trigger ).toBeFocused();

		stored = await page.evaluate(
			( id ) =>
				window.wp.data
					.select( 'core/block-editor' )
					.getBlockAttributes( id )
					.validationRules.map( ( item ) => ( {
						type: item.type,
						parameters: item.parameters,
					} ) ),
			clientId
		);
		expect( stored ).toEqual( [
			{ type: 'minimum_length', parameters: { length: 4 } },
			{ type: 'required', parameters: {} },
		] );

		await page.getByRole( 'checkbox', { name: 'Required' } ).uncheck();
		await expect
			.poll( async () =>
				page.evaluate(
					( id ) =>
						window.wp.data
							.select( 'core/block-editor' )
							.getBlockAttributes( id )
							.validationRules.some(
								( item ) => item.type === 'required'
							),
					clientId
				)
			)
			.toBe( false );
	} );

	test( 'saves and reloads Textarea validation rules', async ( {
		editor,
		page,
	} ) => {
		await page.evaluate( () => {
			const textarea = window.wp.blocks.createBlock( 'pwforms/textarea', {
				fieldKey: 'message',
				label: 'Message',
				validationRules: [],
			} );
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			dispatch.resetBlocks( [ textarea ] );
			dispatch.selectBlock( textarea.clientId );
		} );

		await editor.openDocumentSettingsSidebar();
		await page
			.getByRole( 'button', { name: 'Validation', exact: true } )
			.click();
		await page.getByRole( 'checkbox', { name: 'Required' } ).check();

		const { modal } = await openValidationModal( page, editor );
		await modal.getByRole( 'button', { name: 'Add rule' } ).click();
		await page.getByRole( 'menuitem', { name: 'Minimum length' } ).click();
		await modal.getByLabel( 'Character count' ).fill( '5' );
		await modal.getByRole( 'button', { name: 'Add rule' } ).click();
		await page.getByRole( 'menuitem', { name: 'Custom formula' } ).click();
		await modal
			.getByRole( 'textbox', {
				name: 'Validation formula',
				exact: true,
			} )
			.fill( '=length(%value%) >= 5' );
		await modal.getByRole( 'button', { name: 'Apply' } ).click();

		await page.evaluate( async () => {
			await window.wp.data.dispatch( 'core/editor' ).savePost();
		} );
		await page.reload();
		await waitForFormsEditorReady( page );
		await page.waitForFunction( () =>
			window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.some( ( block ) => block.name === 'pwforms/textarea' )
		);

		const reloaded = await page.evaluate( () => {
			const textarea = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.find( ( block ) => block.name === 'pwforms/textarea' );
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( textarea.clientId );
			return textarea.attributes.validationRules.map( ( item ) => ( {
				type: item.type,
				parameters: item.parameters,
			} ) );
		} );
		expect( reloaded ).toEqual( [
			{ type: 'required', parameters: [] },
			{ type: 'minimum_length', parameters: { length: 5 } },
			{
				type: 'custom_formula',
				parameters: { formula: '=length(%value%) >= 5' },
			},
		] );

		const reopened = await openValidationModal( page, editor );
		await expect(
			reopened.modal.locator( '.pwforms-validation-rule' )
		).toHaveCount( 3 );
		await expect( reopened.modal ).toContainText( 'Required' );
		await expect( reopened.modal ).toContainText( 'Minimum length' );
		await expect( reopened.modal ).toContainText( 'Custom formula' );
	} );

	test( 'excludes later-page Equals targets', async ( { editor, page } ) => {
		await seedPagedEditorFields( page, 0 );
		const { modal } = await openValidationModal( page, editor );
		await modal.getByRole( 'button', { name: 'Add rule' } ).click();
		await page
			.getByRole( 'menuitem', { name: 'Equals another field' } )
			.click();
		const choices = await modal
			.getByLabel( 'Field to compare' )
			.locator( 'option' )
			.allTextContents();
		expect( choices ).not.toContain( 'Later - Page 2' );
	} );

	test( 'includes preceding-page Equals targets', async ( {
		editor,
		page,
	} ) => {
		await seedPagedEditorFields( page, 1 );
		const { modal } = await openValidationModal( page, editor );
		await modal.getByRole( 'button', { name: 'Add rule' } ).click();
		await page
			.getByRole( 'menuitem', { name: 'Equals another field' } )
			.click();
		await expect( modal.getByLabel( 'Field to compare' ) ).toContainText(
			'Earlier - Page 1'
		);
	} );

	test( 'keeps deleted Equals references invalid until corrected', async ( {
		editor,
		page,
	} ) => {
		await seedEditorField( page, {
			validationRules: [
				rule( uuid( 1 ), 'equals_field', {
					fieldKey: 'deleted',
					caseInsensitive: false,
				} ),
			],
		} );
		const deleted = await openValidationModal( page, editor );
		await expect( deleted.modal ).toContainText(
			'Choose an available field.'
		);
		await expect(
			deleted.modal.getByRole( 'button', { name: 'Apply' } )
		).toBeDisabled();
	} );

	for ( const close of [ 'Cancel', 'close button', 'Escape' ] ) {
		test( `${ close } discards draft changes and restores focus`, async ( {
			editor,
			page,
		} ) => {
			const clientId = await seedEditorField( page );
			const { modal, trigger } = await openValidationModal(
				page,
				editor
			);
			await modal.getByRole( 'button', { name: 'Add rule' } ).click();
			await page
				.getByRole( 'menuitem', { name: 'Minimum length' } )
				.click();
			if ( close === 'Escape' ) {
				await page.keyboard.press( 'Escape' );
			} else if ( close === 'close button' ) {
				await modal
					.locator( '.components-modal__header button' )
					.click();
			} else {
				await modal.getByRole( 'button', { name: close } ).click();
			}
			await expect( modal ).toBeHidden();
			await expect( trigger ).toBeFocused();
			await expect
				.poll( async () =>
					page.evaluate(
						( id ) =>
							window.wp.data
								.select( 'core/block-editor' )
								.getBlockAttributes( id ).validationRules
								.length,
						clientId
					)
				)
				.toBe( 0 );
		} );
	}

	test( 'shows mandatory locked rules, custom messages, grouped Add menu, and the 20-rule cap', async ( {
		editor,
		page,
	} ) => {
		const authored = Array.from( { length: 19 }, ( unused, index ) =>
			rule( uuid( index + 1 ), 'custom_formula', { formula: '=true' } )
		);
		await seedEditorField( page, {
			inputType: 'email',
			validationRules: authored,
		} );
		const { modal } = await openValidationModal( page, editor );
		await expect(
			modal.getByText( '20 rules', { exact: true } )
		).toBeVisible();
		await expect(
			modal.getByText( 'Mandatory', { exact: true } )
		).toBeVisible();
		await expect(
			modal.getByRole( 'button', { name: 'Remove Email format' } )
		).toHaveCount( 0 );
		await expect(
			modal.getByRole( 'button', { name: 'Add rule' } )
		).toBeDisabled();
		await expect( modal ).toContainText( 'maximum of 20 rules' );

		await modal
			.getByRole( 'button', { name: 'Edit Email format' } )
			.click();
		const emailCard = modal
			.locator( '.pwforms-validation-rule' )
			.filter( { hasText: 'Email format' } );
		const message = emailCard.locator( 'textarea' );
		await message.fill( 'Use a real inbox address.' );
		await expect(
			emailCard.getByRole( 'button', { name: 'Reset to default' } )
		).toBeVisible();
		await emailCard
			.getByRole( 'button', { name: 'Reset to default' } )
			.click();
		await expect( message ).toHaveValue( 'Enter a valid email address.' );
	} );

	test( 'filters Equals targets and rejects malformed, reversed, and non-Boolean settings', async ( {
		editor,
		page,
	} ) => {
		const clientId = await seedEditorField(
			page,
			{
				inputType: 'date',
				validationRules: [
					rule( uuid( 1 ), 'minimum_date', {
						mode: 'fixed',
						value: '2026-12-31',
						formula: '',
					} ),
					rule( uuid( 2 ), 'maximum_date', {
						mode: 'fixed',
						value: '2026-01-01',
						formula: '',
					} ),
				],
			},
			[ { fieldKey: 'later', label: 'Later', inputType: 'text' } ]
		);
		const { modal } = await openValidationModal( page, editor );
		await expect(
			modal.getByRole( 'button', { name: 'Apply' } )
		).toBeDisabled();
		await expect( modal ).toContainText(
			'Maximum must be at least the minimum.'
		);
		await expect(
			modal.locator( '.components-notice.is-error' )
		).toContainText( 'Correct the highlighted validation setting' );
		await modal
			.getByRole( 'button', { name: 'Review first error' } )
			.click();
		const maximumDateCard = modal
			.locator( '.pwforms-validation-rule' )
			.filter( { hasText: 'Maximum date' } );
		await expect(
			maximumDateCard.locator( 'input[type="date"]' )
		).toBeFocused();

		await page.keyboard.press( 'Escape' );
		await page.evaluate( ( id ) => {
			window.wp.data
				.dispatch( 'core/block-editor' )
				.updateBlockAttributes( id, {
					inputType: 'text',
					validationRules: [],
				} );
		}, clientId );
		const reopened = await openValidationModal( page, editor );
		await reopened.modal
			.getByRole( 'button', { name: 'Add rule' } )
			.click();
		await page
			.getByRole( 'menuitem', { name: 'Equals another field' } )
			.click();
		const choices = await reopened.modal
			.getByLabel( 'Field to compare' )
			.locator( 'option' )
			.allTextContents();
		expect( choices ).toContain( 'Later - Page 1' );
		await reopened.modal
			.getByLabel( 'Field to compare' )
			.selectOption( 'later' );
		await reopened.modal
			.getByRole( 'button', { name: 'Add rule' } )
			.click();
		await page.getByRole( 'menuitem', { name: 'Custom formula' } ).click();
		await reopened.modal
			.getByRole( 'textbox', {
				name: 'Validation formula',
				exact: true,
			} )
			.fill( '=1 + 2' );
		await expect(
			reopened.modal.getByRole( 'button', { name: 'Apply' } )
		).toBeDisabled();
		await expect( reopened.modal ).toContainText( 'true or false' );
	} );

	test( 'captures populated desktop, narrow, RTL, invalid, and high-contrast modal states without overflow', async ( {
		editor,
		page,
	} ) => {
		await page.setViewportSize( { width: 1440, height: 1000 } );
		await seedEditorField( page, {
			inputType: 'date',
			validationRules: [
				rule( uuid( 1 ), 'required' ),
				rule(
					uuid( 2 ),
					'minimum_date',
					{ mode: 'formula', value: '', formula: '=today()' },
					'Select today or later.'
				),
				rule( uuid( 3 ), 'custom_formula', {
					formula: '=%value% != "2026-01-01"',
				} ),
			],
		} );
		let opened = await openValidationModal( page, editor );
		await opened.modal.getByRole( 'button', { name: 'Add rule' } ).click();
		await page.screenshot( {
			path: path.join( ARTIFACTS, 'editor-desktop-add-menu.png' ),
		} );
		await page.keyboard.press( 'Escape' );
		await opened.modal
			.getByRole( 'button', { name: 'Edit Minimum date' } )
			.click();
		await page.screenshot( {
			path: path.join( ARTIFACTS, 'editor-desktop-populated.png' ),
		} );
		await page.keyboard.press( 'Escape' );

		await page.setViewportSize( { width: 320, height: 800 } );
		opened = await openValidationModal( page, editor );
		await page.screenshot( {
			path: path.join( ARTIFACTS, 'editor-320-populated.png' ),
		} );
		const containment = await opened.modal.evaluate( ( node ) => {
			const box = node.getBoundingClientRect();
			return {
				left: box.left,
				right: box.right,
				width: window.innerWidth,
			};
		} );
		expect( containment.left ).toBeGreaterThanOrEqual( 0 );
		expect( containment.right ).toBeLessThanOrEqual( containment.width );
		await page.keyboard.press( 'Escape' );

		await page.evaluate( () => {
			document.documentElement.dir = 'rtl';
			document.body.classList.add( 'rtl' );
		} );
		opened = await openValidationModal( page, editor );
		await page.screenshot( {
			path: path.join( ARTIFACTS, 'editor-320-rtl.png' ),
		} );
		await page.keyboard.press( 'Escape' );

		await page.evaluate( () => {
			document.documentElement.dir = 'ltr';
			document.body.classList.remove( 'rtl' );
			const selected = window.wp.data
				.select( 'core/block-editor' )
				.getSelectedBlockClientId();
			window.wp.data
				.dispatch( 'core/block-editor' )
				.updateBlockAttributes( selected, {
					validationRules: [
						{
							id: '00000000-0000-4000-8000-000000000099',
							type: 'custom_formula',
							parameters: { formula: '=(broken' },
							messageMode: 'default',
							message: '',
						},
					],
				} );
		} );
		opened = await openValidationModal( page, editor );
		await page.screenshot( {
			path: path.join( ARTIFACTS, 'editor-320-invalid.png' ),
		} );
		await expect(
			opened.modal.getByRole( 'button', { name: 'Apply' } )
		).toBeDisabled();
		await page.keyboard.press( 'Escape' );

		await page.emulateMedia( { forcedColors: 'active' } );
		opened = await openValidationModal( page, editor );
		await page.screenshot( {
			path: path.join( ARTIFACTS, 'editor-320-high-contrast.png' ),
		} );
		await expect(
			opened.modal.getByRole( 'button', { name: 'Cancel' } )
		).toBeVisible();
		await expect(
			opened.modal.getByRole( 'button', { name: 'Apply' } )
		).toBeVisible();
		await page.emulateMedia( { forcedColors: 'none' } );
	} );
} );
