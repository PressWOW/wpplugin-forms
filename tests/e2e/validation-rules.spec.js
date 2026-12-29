/**
 * PressWOW Forms validation rules E2E journeys across editor authoring,
 * frontend built-in/custom rules, multi-page & calculated dependencies,
 * terminal success transitions, and server authority.
 *
 * @package PressWOW\Forms\Tests
 */

const { test, expect } = require( './helpers/test-fixture' );
const {
	openValidationModal,
	openValidationPanel,
	saveForm,
	waitForFormsEditorReady,
} = require( './helpers/editor' );
const {
	buttonsMarkup,
	embedMarkup,
	fieldMarkup,
	getCaptures,
	getSubmissions,
	pageMarkup,
	resetTestState,
	seedForm,
	seedFormAndPage,
	seedLandingPage,
	uuid,
	validationRule,
} = require( './helpers/fixtures' );
const { readRenderedGenerationAuthority } = require( './helpers/generation-authority' );
const dependencyFixture = require( '../fixtures/calculated-validation-dependencies.json' );

const SEND_BUTTONS = buttonsMarkup( [ { text: 'Send', action: 'submit' } ] );
const NEXT_BUTTONS = buttonsMarkup( [ { text: 'Next', action: 'next' } ] );
const tf = ( attrs ) => fieldMarkup( 'textfield', attrs );
const vRule = ( id, type, params = {}, msg = '' ) => validationRule( uuid( id ), type, params, msg );
const sendBtn = ( scope ) => scope.getByRole( 'button', { name: 'Send' } );
const applyBtn = ( modal ) => modal.getByRole( 'button', { name: 'Apply' } );

const addRule = async ( page, modal, label ) => {
	await modal.getByRole( 'button', { name: 'Add rule' } ).click();
	await page.getByRole( 'menuitem', { name: label } ).click();
};

const getBlockRules = ( page, clientId ) =>
	page.evaluate(
		( id ) =>
			window.wp.data
				.select( 'core/block-editor' )
				.getBlockAttributes( id )
				.validationRules.map( ( item ) => ( { type: item.type, parameters: item.parameters } ) ),
		clientId
	);

const updateBlockAttrs = ( page, clientId, attrs ) =>
	page.evaluate(
		( { id, next } ) => window.wp.data.dispatch( 'core/block-editor' ).updateBlockAttributes( id, next ),
		{ id: clientId, next: attrs }
	);

const seedEditorField = ( page, attributes = {}, siblings = [] ) =>
	page.evaluate(
		( { fieldAttributes, siblingAttributes } ) => {
			const { createBlock } = window.wp.blocks;
			const blocks = [
				createBlock( 'pwforms/textfield', { fieldKey: 'subject', label: 'Subject', inputType: 'text', ...fieldAttributes } ),
				...siblingAttributes.map( ( item ) => createBlock( 'pwforms/textfield', item ) ),
			];
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			dispatch.resetBlocks( blocks );
			dispatch.selectBlock( blocks[ 0 ].clientId );
			return blocks[ 0 ].clientId;
		},
		{ fieldAttributes: attributes, siblingAttributes: siblings }
	);

const seedPagedEditorFields = ( page, currentPage ) =>
	page.evaluate( ( selectedPage ) => {
		const { createBlock } = window.wp.blocks;
		const earlier = createBlock( 'pwforms/textfield', { fieldKey: 'earlier', label: 'Earlier' } );
		const current = createBlock( 'pwforms/textfield', { fieldKey: 'current', label: 'Current' } );
		const later = createBlock( 'pwforms/textfield', { fieldKey: 'later', label: 'Later' } );
		const first = createBlock( 'pwforms/page', { pageIndex: 0 }, selectedPage === 0 ? [ current ] : [ earlier ] );
		const second = createBlock( 'pwforms/page', { pageIndex: 1 }, selectedPage === 0 ? [ later ] : [ current ] );
		const dispatch = window.wp.data.dispatch( 'core/block-editor' );
		dispatch.resetBlocks( [ first, second ] );
		dispatch.selectBlock( current.clientId );
	}, currentPage );

const submitDirect = async ( page, formId, values, extra = {} ) => {
	const authority = await readRenderedGenerationAuthority( page );
	return page.evaluate(
		async ( payload ) => {
			const response = await fetch( '/wp-json/pwforms/v1/submissions', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( payload ),
			} );
			return { status: response.status, body: await response.json() };
		},
		{ form_id: formId, values, source_url: page.url(), ...extra, ...authority }
	);
};

const formSubmissions = async ( requestUtils, formId ) =>
	( await getSubmissions( requestUtils, { status: 'publish' } ) ).filter(
		( item ) => item.meta._pwforms_form_id === formId
	);

test.describe( 'Validation rules editor', () => {
	test.beforeEach( async ( { admin, page } ) => {
		await admin.createNewPost( { postType: 'pwforms_form', title: 'Validation rules editor E2E' } );
		await waitForFormsEditorReady( page );
	} );

	test( 'keeps Required synchronized, applies transactional ordered drafts, and persists Textarea rules across reload', async ( {
		editor,
		page,
	} ) => {
		const clientId = await seedEditorField( page );
		await openValidationPanel( page, editor );
		await page.getByRole( 'checkbox', { name: 'Required' } ).check();
		expect( ( await getBlockRules( page, clientId ) ).map( ( r ) => r.type ) ).toEqual( [ 'required' ] );

		const { modal, trigger } = await openValidationModal( page, editor );
		await expect( modal.getByText( '1 rule', { exact: true } ) ).toBeVisible();
		await addRule( page, modal, 'Minimum length' );
		await modal.getByLabel( 'Character count' ).fill( '4' );
		await modal.getByRole( 'button', { name: 'Move Minimum length up' } ).focus();
		await page.keyboard.press( 'Enter' );
		await expect( modal.locator( '.pwforms-validation-rule strong' ).first() ).toHaveText( 'Minimum length' );
		await applyBtn( modal ).click();
		await expect( trigger ).toBeFocused();

		expect( await getBlockRules( page, clientId ) ).toEqual( [
			{ type: 'minimum_length', parameters: { length: 4 } },
			{ type: 'required', parameters: {} },
		] );

		await page.getByRole( 'checkbox', { name: 'Required' } ).uncheck();
		await expect
			.poll( async () => ( await getBlockRules( page, clientId ) ).some( ( r ) => r.type === 'required' ) )
			.toBe( false );

		// Textarea persistence round-trip with Required + Minimum length + Custom formula.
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
		await openValidationPanel( page, editor );
		await page.getByRole( 'checkbox', { name: 'Required' } ).check();

		const { modal: textareaModal } = await openValidationModal( page, editor );
		await addRule( page, textareaModal, 'Minimum length' );
		await textareaModal.getByLabel( 'Character count' ).fill( '5' );
		await addRule( page, textareaModal, 'Custom formula' );
		await textareaModal.getByRole( 'textbox', { name: 'Validation formula', exact: true } ).fill( '=length(%value%) >= 5' );
		await applyBtn( textareaModal ).click();

		await saveForm( page );
		await page.reload();
		await waitForFormsEditorReady( page );
		await page.waitForFunction( () =>
			window.wp.data.select( 'core/block-editor' ).getBlocks().some( ( b ) => b.name === 'pwforms/textarea' )
		);

		const reloaded = await page.evaluate( () => {
			const textarea = window.wp.data.select( 'core/block-editor' ).getBlocks().find( ( b ) => b.name === 'pwforms/textarea' );
			window.wp.data.dispatch( 'core/block-editor' ).selectBlock( textarea.clientId );
			return textarea.attributes.validationRules.map( ( r ) => ( { type: r.type, parameters: r.parameters } ) );
		} );
		expect( reloaded ).toEqual( [
			{ type: 'required', parameters: [] },
			{ type: 'minimum_length', parameters: { length: 5 } },
			{ type: 'custom_formula', parameters: { formula: '=length(%value%) >= 5' } },
		] );
		const reopened = await openValidationModal( page, editor );
		await expect( reopened.modal.locator( '.pwforms-validation-rule' ) ).toHaveCount( 3 );
	} );

	test( 'scopes Equals targets across pages, blocks deleted targets, and discards drafts on Cancel, close, and Escape', async ( {
		editor,
		page,
	} ) => {
		// Page 1 excludes later-page targets; Page 2 includes preceding-page targets.
		await seedPagedEditorFields( page, 0 );
		let opened = await openValidationModal( page, editor );
		await addRule( page, opened.modal, 'Equals another field' );
		expect( await opened.modal.getByLabel( 'Field to compare' ).locator( 'option' ).allTextContents() ).not.toContain(
			'Later - Page 2'
		);
		await page.keyboard.press( 'Escape' );

		await seedPagedEditorFields( page, 1 );
		opened = await openValidationModal( page, editor );
		await addRule( page, opened.modal, 'Equals another field' );
		await expect( opened.modal.getByLabel( 'Field to compare' ) ).toContainText( 'Earlier - Page 1' );
		await page.keyboard.press( 'Escape' );

		// Deleted Equals reference stays invalid and disables Apply.
		await seedEditorField( page, {
			validationRules: [ vRule( 1, 'equals_field', { fieldKey: 'deleted', caseInsensitive: false } ) ],
		} );
		const deleted = await openValidationModal( page, editor );
		await expect( applyBtn( deleted.modal ) ).toBeDisabled();
		await expect( deleted.modal.locator( '.pwforms-validation-rule__error' ).first() ).toBeVisible();
		await page.keyboard.press( 'Escape' );

		// Cancel, header close button, and Escape all discard draft edits and restore focus.
		for ( const dismiss of [ 'Cancel', 'close button', 'Escape' ] ) {
			const clientId = await seedEditorField( page );
			const { modal, trigger } = await openValidationModal( page, editor );
			await addRule( page, modal, 'Minimum length' );
			if ( dismiss === 'Escape' ) {
				await page.keyboard.press( 'Escape' );
			} else if ( dismiss === 'close button' ) {
				await modal.locator( '.components-modal__header button' ).click();
			} else {
				await modal.getByRole( 'button', { name: 'Cancel' } ).click();
			}
			await expect( modal ).toBeHidden();
			await expect( trigger ).toBeFocused();
			await expect.poll( async () => ( await getBlockRules( page, clientId ) ).length ).toBe( 0 );
		}
	} );

	test( 'enforces mandatory rules, custom message reset, 20-rule cap, invalid draft errors, and 320px/RTL/forced-colors containment', async ( {
		editor,
		page,
	} ) => {
		const authored = Array.from( { length: 19 }, ( _, i ) => vRule( i + 1, 'custom_formula', { formula: '=true' } ) );
		await seedEditorField( page, { inputType: 'email', validationRules: authored } );
		const { modal } = await openValidationModal( page, editor );
		await expect( modal.getByText( '20 rules', { exact: true } ) ).toBeVisible();
		await expect( modal.locator( '.pwforms-validation-rule__mandatory' ) ).toHaveCount( 1 );
		await expect( modal.getByRole( 'button', { name: 'Remove Email format' } ) ).toHaveCount( 0 );
		await expect( modal.getByRole( 'button', { name: 'Add rule' } ) ).toBeDisabled();

		await modal.getByRole( 'button', { name: 'Edit Email format' } ).click();
		const emailCard = modal.locator( '.pwforms-validation-rule' ).filter( { hasText: 'Email format' } );
		const message = emailCard.locator( 'textarea' );
		const defaultMessage = await message.inputValue();
		await message.fill( 'Use a real inbox address.' );
		await emailCard.getByRole( 'button', { name: 'Reset to default' } ).click();
		await expect( message ).toHaveValue( defaultMessage );
		await page.keyboard.press( 'Escape' );

		// Reversed date bounds disable Apply and Review first error focuses Maximum date input.
		const clientId = await seedEditorField(
			page,
			{
				inputType: 'date',
				validationRules: [
					vRule( 1, 'minimum_date', { mode: 'fixed', value: '2026-12-31', formula: '' } ),
					vRule( 2, 'maximum_date', { mode: 'fixed', value: '2026-01-01', formula: '' } ),
				],
			},
			[ { fieldKey: 'later', label: 'Later', inputType: 'text' } ]
		);
		const invalidDate = await openValidationModal( page, editor );
		await expect( applyBtn( invalidDate.modal ) ).toBeDisabled();
		await expect( invalidDate.modal.locator( '.components-notice.is-error' ) ).toBeVisible();
		await invalidDate.modal.getByRole( 'button', { name: 'Review first error' } ).click();
		await expect(
			invalidDate.modal
				.locator( '.pwforms-validation-rule' )
				.filter( { hasText: 'Maximum date' } )
				.locator( 'input[type="date"]' )
		).toBeFocused();
		await page.keyboard.press( 'Escape' );

		// Same-page Equals includes sibling; non-Boolean custom formula disables Apply.
		await updateBlockAttrs( page, clientId, { inputType: 'text', validationRules: [] } );
		const reopened = await openValidationModal( page, editor );
		await addRule( page, reopened.modal, 'Equals another field' );
		expect( await reopened.modal.getByLabel( 'Field to compare' ).locator( 'option' ).allTextContents() ).toContain(
			'Later - Page 1'
		);
		await reopened.modal.getByLabel( 'Field to compare' ).selectOption( 'later' );
		await addRule( page, reopened.modal, 'Custom formula' );
		await reopened.modal.getByRole( 'textbox', { name: 'Validation formula', exact: true } ).fill( '=1 + 2' );
		await expect( applyBtn( reopened.modal ) ).toBeDisabled();
		await page.keyboard.press( 'Escape' );

		// 320px narrow, RTL, broken formula, and forced-colors modal containment.
		await page.setViewportSize( { width: 320, height: 800 } );
		await updateBlockAttrs( page, clientId, {
			validationRules: [ vRule( 99, 'custom_formula', { formula: '=(broken' } ) ],
		} );
		const narrow = await openValidationModal( page, editor );
		const bounds = await narrow.modal.evaluate( ( node ) => {
			const box = node.getBoundingClientRect();
			return { left: box.left, right: box.right, width: window.innerWidth };
		} );
		expect( bounds.left ).toBeGreaterThanOrEqual( 0 );
		expect( bounds.right ).toBeLessThanOrEqual( bounds.width );
		await expect( applyBtn( narrow.modal ) ).toBeDisabled();
		await page.keyboard.press( 'Escape' );

		await page.evaluate( () => {
			document.documentElement.dir = 'rtl';
			document.body.classList.add( 'rtl' );
		} );
		await page.emulateMedia( { forcedColors: 'active' } );
		const highContrast = await openValidationModal( page, editor );
		await expect( highContrast.modal.getByRole( 'button', { name: 'Cancel' } ) ).toBeVisible();
		await expect( applyBtn( highContrast.modal ) ).toBeVisible();
		await page.emulateMedia( { forcedColors: 'none' } );
	} );
} );

test.describe( 'Validation rules frontend and server authority', () => {
	test( 'blocks invalid built-in field types with accessible errors and summary above buttons, then submits and redirects', async ( {
		page,
		requestUtils,
	} ) => {
		const thanksPage = await seedLandingPage( requestUtils, {
			title: 'Validation Thanks',
			content: '<p>Validation complete.</p>',
		} );
		const req = () => vRule( 1, 'required' );
		const ruleCases = [
			[ 'email', { fieldKey: 'email', label: 'Email', inputType: 'email', validationRules: [ req() ] }, 'a@b', 'ada@example.org', 'text', 'email' ],
			[ 'phone', { fieldKey: 'phone', label: 'Phone', inputType: 'tel', validationRules: [ req() ] }, '12 3', '+41 79 123 45 67', 'tel', null ],
			[ 'url', { fieldKey: 'site', label: 'Website', inputType: 'url', validationRules: [ req() ] }, 'notaurl', 'example.com/path?q=1', 'text', 'url' ],
			[ 'number', { fieldKey: 'qty', label: 'Quantity', inputType: 'number', validationRules: [ req() ] }, '12a', '12345', 'text', 'numeric' ],
			[ 'minLength', { fieldKey: 'code', label: 'Code', validationRules: [ req(), vRule( 2, 'minimum_length', { length: 4 } ) ] }, 'ab', 'abcd', null, null ],
			[ 'maxLength', { fieldKey: 'code', label: 'Code', validationRules: [ req(), vRule( 2, 'maximum_length', { length: 3 } ) ] }, 'abcd', 'abc', null, null ],
		];

		for ( const [ name, attrs, invalid, valid, type, inputmode ] of ruleCases ) {
			const { landing } = await seedFormAndPage( requestUtils, {
				title: `Validation ${ name }`,
				content: tf( attrs ) + SEND_BUTTONS,
				meta: { _pwforms_redirect_url: thanksPage.link },
			} );

			await page.goto( landing.link );
			const control = page.locator( `input[name="${ attrs.fieldKey }"]` );
			await expect( control ).toBeVisible();
			if ( type ) {
				await expect( control ).toHaveAttribute( 'type', type );
			}
			if ( inputmode ) {
				await expect( control ).toHaveAttribute( 'inputmode', inputmode );
			}
			await expect( control ).not.toHaveAttribute( 'pattern', /.*/ );

			await control.fill( invalid );
			await sendBtn( page ).click();

			const errorNode = page.locator( `#${ await control.getAttribute( 'aria-describedby' ) }` );
			await expect( errorNode ).toBeVisible();
			await expect( errorNode ).not.toHaveText( '' );
			await expect( control ).toHaveAttribute( 'aria-invalid', 'true' );

			const summary = page.locator( '[data-pwforms-validation-message]' );
			await expect( summary ).toBeVisible();
			await expect( summary ).toBeFocused();

			await control.fill( valid );
			await Promise.all( [ page.waitForURL( thanksPage.link ), sendBtn( page ).click() ] );
		}

		// Long form: summary precedes Core Buttons and scrolls into view on submit.
		const filler = Array.from( { length: 12 }, ( _, i ) => tf( { fieldKey: `field-${ i }`, label: `Field ${ i }` } ) ).join( '' );
		const { landing: longLanding } = await seedFormAndPage( requestUtils, {
			title: 'Long Validation Form',
			content: tf( { fieldKey: 'email', label: 'Email', inputType: 'email', validationRules: [ req() ] } ) + filler + SEND_BUTTONS,
		} );
		await page.setViewportSize( { width: 900, height: 600 } );
		await page.goto( longLanding.link );
		expect(
			await page.evaluate( () =>
				document
					.querySelector( 'form[data-pwforms-form] [data-pwforms-validation-message]' )
					.nextElementSibling?.matches( '.wp-block-buttons' )
			)
		).toBe( true );
		await page.locator( 'input[name="email"]' ).fill( 'a@b' );
		await page.locator( 'button[type="submit"]' ).scrollIntoViewIfNeeded();
		await sendBtn( page ).click();
		const longSummary = page.locator( '[data-pwforms-validation-message]' );
		await expect( longSummary ).toBeFocused();
		await expect( longSummary ).toBeInViewport();
	} );

	test( 'skips optional empty values, renders ordered duplicate messages with summary links, and suppresses later rules on format failure', async ( {
		page,
		requestUtils,
	} ) => {
		const { form, landing } = await seedFormAndPage( requestUtils, {
			title: 'Ordered validation messages',
			content:
				tf( {
					fieldKey: 'code',
					label: 'Code',
					validationRules: [
						vRule( 1, 'minimum_length', { length: 5 }, 'Same message' ),
						vRule( 2, 'custom_formula', { formula: '=false' }, 'Same message' ),
					],
				} ) + SEND_BUTTONS,
		} );
		await page.goto( landing.link );
		expect( ( await submitDirect( page, form.id, { code: '' } ) ).status ).toBe( 200 );

		await page.goto( landing.link );
		const input = page.locator( 'input[name="code"]' );
		await input.fill( 'x' );
		await sendBtn( page ).click();
		const fieldMessages = page.locator( '.pwforms-field__error li' );
		await expect( fieldMessages ).toHaveCount( 2 );
		await expect( fieldMessages.nth( 0 ) ).toHaveText( 'Same message' );
		await expect( fieldMessages.nth( 1 ) ).toHaveText( 'Same message' );
		const summary = page.locator( '[data-pwforms-validation-message]' );
		await expect( summary ).toBeFocused();
		await expect( summary.getByRole( 'link', { name: /Code.*Same message/ } ) ).toHaveCount( 2 );
		await summary.getByRole( 'link' ).first().click();
		await expect( input ).toBeFocused();

		// Structural format failure suppresses later custom rule and keeps HTML inert.
		const { landing: formatLanding } = await seedFormAndPage( requestUtils, {
			title: 'Format suppression',
			content:
				tf( {
					fieldKey: 'qty',
					label: 'Quantity',
					inputType: 'number',
					validationRules: [
						vRule( 3, 'custom_formula', { formula: '=false' }, '<img src=x onerror=alert(1)>Later failure' ),
					],
				} ) + SEND_BUTTONS,
		} );
		await page.goto( formatLanding.link );
		let dialogs = 0;
		page.on( 'dialog', async ( dialog ) => {
			dialogs++;
			await dialog.dismiss();
		} );
		await page.locator( 'input[name="qty"]' ).fill( '1.2' );
		await sendBtn( page ).click();
		const error = page.locator( '.pwforms-field__error' );
		await expect( error ).toBeVisible();
		await expect( error ).not.toContainText( 'Later failure' );
		await expect( error.locator( 'img' ) ).toHaveCount( 0 );
		expect( dialogs ).toBe( 0 );
	} );

	test( 'enforces inclusive canonical Integer, Date, Time, Decimal, and Currency boundaries on the server', async ( {
		allowFailedResponses,
		page,
		requestUtils,
	} ) => {
		allowFailedResponses( ( entry ) => entry.url().includes( '/pwforms/v1/submissions' ) );
		const cases = [
			[ 'integer', 'number', [ vRule( 1, 'minimum_value', { value: '-2' } ), vRule( 2, 'maximum_value', { value: '2' } ) ], [ '-2', '2' ], [ '+2', '2.0', '3' ] ],
			[ 'date', 'date', [ vRule( 3, 'minimum_date', { mode: 'fixed', value: '2024-02-29', formula: '' } ), vRule( 4, 'maximum_date', { mode: 'fixed', value: '2024-03-01', formula: '' } ) ], [ '2024-02-29', '2024-03-01' ], [ '2023-02-29', '2024-03-02' ] ],
			[ 'time', 'time', [ vRule( 5, 'minimum_time', { mode: 'fixed', value: '22:00', formula: '' } ), vRule( 6, 'maximum_time', { mode: 'fixed', value: '02:00', formula: '' } ) ], [ '22:00', '23:59', '00:00', '02:00' ], [ '12:00', '24:00' ] ],
			[ 'decimal', 'decimal', [ vRule( 7, 'minimum_value', { value: '1.25' } ), vRule( 8, 'maximum_value', { value: '2.50' } ) ], [ '1.25', '2,50' ], [ '1e2', '2.51' ] ],
			[ 'currency', 'currency', [ vRule( 9, 'minimum_value', { value: '10' } ), vRule( 10, 'maximum_value', { value: '20' } ) ], [ '10.00', '20,00' ], [ 'CHF 12', '20.01' ] ],
		];

		for ( const [ key, inputType, rules, passValues, failValues ] of cases ) {
			const { form, landing } = await seedFormAndPage( requestUtils, {
				title: `Canonical ${ key }`,
				content: tf( { fieldKey: key, label: key, inputType, validationRules: rules } ) + SEND_BUTTONS,
			} );
			await page.goto( landing.link );
			for ( const value of passValues ) {
				const res = await submitDirect( page, form.id, { [ key ]: value } );
				expect( res.status, `${ key } accepts ${ value }` ).toBe( 200 );
			}
			for ( const value of failValues ) {
				const res = await submitDirect( page, form.id, { [ key ]: value } );
				expect( res.status, `${ key } rejects ${ value }` ).toBe( 400 );
				expect( res.body.data.field_errors ).toHaveProperty( key );
			}
			await resetTestState( requestUtils );
		}
	} );

	test( 'revalidates same-page and previous-page Equals and Custom formula dependencies', async ( {
		page,
		requestUtils,
	} ) => {
		const { landing: samePage } = await seedFormAndPage( requestUtils, {
			title: 'Equals same page',
			content:
				tf( {
					fieldKey: 'confirm',
					label: 'Confirmation',
					validationRules: [ vRule( 1, 'equals_field', { fieldKey: 'source', caseInsensitive: false }, 'Values differ.' ) ],
				} ) +
				tf( { fieldKey: 'source', label: 'Source' } ) +
				SEND_BUTTONS,
		} );
		await page.goto( samePage.link );
		const confirm = page.locator( 'input[name="confirm"]' );
		const source = page.locator( 'input[name="source"]' );
		await confirm.fill( 'Alpha' );
		await source.fill( 'alpha' );
		await sendBtn( page ).click();
		await expect( confirm ).toHaveAttribute( 'aria-invalid', 'true' );
		await source.fill( 'Alpha' );
		await expect( confirm ).toHaveAttribute( 'aria-invalid', 'false' );

		// Previous-page value drives case-insensitive Equals + Custom formula completion.
		const { landing: multiPage } = await seedFormAndPage( requestUtils, {
			title: 'Previous page validation',
			content:
				pageMarkup( [ tf( { fieldKey: 'seed', label: 'Seed' } ), NEXT_BUTTONS ], { pageIndex: 0 } ) +
				pageMarkup(
					[
						tf( {
							fieldKey: 'confirm',
							label: 'Confirmation',
							validationRules: [
								vRule( 1, 'equals_field', { fieldKey: 'seed', caseInsensitive: true }, 'Must match.' ),
								vRule( 2, 'custom_formula', { formula: '=%seed% != "blocked"' }, 'Seed is blocked.' ),
							],
						} ),
						SEND_BUTTONS,
					],
					{ pageIndex: 1 }
				),
		} );
		await page.goto( multiPage.link );
		await page.locator( 'input[name="seed"]' ).fill( 'Alpha' );
		await page.getByRole( 'button', { name: 'Next' } ).click();
		await expect( page.locator( '.pwforms-page[data-page-index="1"]' ) ).toBeVisible();
		await page.locator( 'input[name="confirm"]' ).fill( 'alpha' );

		const renderedForm = page.locator( '[data-pwforms-form]' );
		const urlBefore = page.url();
		const [ completion ] = await Promise.all( [
			page.waitForResponse(
				( res ) => res.request().method() === 'POST' && /\/pwforms\/v1\/responses\/\d+\/complete(?:\?|$)/u.test( res.url() )
			),
			sendBtn( page ).click(),
		] );
		expect( completion.status() ).toBe( 200 );
		expect( page.url() ).toBe( urlBefore );
		const status = renderedForm.locator( '[data-pwforms-message]' );
		await expect( status ).toHaveClass( /is-success/ );
		await expect( status ).toBeFocused();
		await expect( renderedForm ).not.toHaveAttribute( 'aria-busy', 'true' );
		await expect( page.locator( 'input[name="seed"]' ) ).toHaveValue( '' );
		await expect( page.locator( 'input[name="confirm"]' ) ).toHaveValue( '' );
	} );

	test( 'isolates repeated embeds, deduplicates double-click submits, and handles terminal required-field transitions', async ( {
		page,
		requestUtils,
	} ) => {
		const formPost = await seedForm( requestUtils, {
			title: 'Required success form',
			content: tf( { fieldKey: 'name', label: 'Name', validationRules: [ vRule( 9001, 'required' ) ] } ) + SEND_BUTTONS,
		} );
		const landing = await seedLandingPage( requestUtils, {
			title: 'Required success landing',
			content:
				embedMarkup( formPost.id, { embedId: uuid( 9101 ) } ) +
				embedMarkup( formPost.id, { embedId: uuid( 9102 ) } ),
		} );

		await page.goto( landing.link );
		const forms = page.locator( 'form[data-pwforms-form]' );
		await expect( forms ).toHaveCount( 2 );
		const [ first, second ] = [ forms.nth( 0 ), forms.nth( 1 ) ];

		await sendBtn( first ).click();
		await expect( first.locator( '.pwforms-field__error' ) ).toBeVisible();
		await expect( second.locator( '.pwforms-field__error' ) ).toBeHidden();

		await first.getByLabel( 'Name' ).fill( 'First visitor' );
		await second.getByLabel( 'Name' ).fill( 'Second visitor' );

		const requests = [];
		page.on( 'request', ( req ) => {
			if ( req.method() === 'POST' && req.url().includes( '/pwforms/v1/submissions' ) ) {
				requests.push( req.url() );
			}
		} );

		for ( const [ index, [ activeForm, siblingForm ] ] of [
			[ first, second ],
			[ second, first ],
		].entries() ) {
			const input = activeForm.getByLabel( 'Name' );
			const siblingValue = await siblingForm.getByLabel( 'Name' ).inputValue();
			const inputId = await input.getAttribute( 'id' );
			await page.evaluate( ( id ) => {
				window.location.hash = id;
			}, inputId );

			const button = sendBtn( activeForm );
			const [ res ] = await Promise.all( [
				page.waitForResponse(
					( r ) =>
						r.request().method() === 'POST' &&
						/\/pwforms\/v1\/submissions(?:\/|\?|$)|pwforms%2Fv1%2Fsubmissions/i.test( r.url() )
				),
				index === 0 ? button.dblclick() : button.click(),
			] );
			expect( res.status() ).toBe( 200 );

			await expect( activeForm ).toHaveAttribute( 'aria-busy', 'false' );
			await expect( button ).toBeEnabled();
			await expect( input ).toHaveValue( '' );
			const status = activeForm.locator( '[data-pwforms-message]' );
			await expect( status ).toHaveAttribute( 'role', 'status' );
			await expect( status ).toHaveClass( /is-success/ );
			await expect( status ).toBeFocused();
			await expect( siblingForm.getByLabel( 'Name' ) ).toHaveValue( siblingValue );
		}
		expect( requests ).toHaveLength( 2 );

		// Multi-page required form uses ordinary inline confirmation when redirect_url is empty.
		const multiPageForm = await seedForm( requestUtils, {
			title: 'Required multi-page confirmation form',
			content:
				pageMarkup(
					[ tf( { fieldKey: 'name', label: 'Name', validationRules: [ vRule( 9201, 'required' ) ] } ), NEXT_BUTTONS ],
					{ pageIndex: 0 }
				) +
				pageMarkup( [ tf( { fieldKey: 'message', label: 'Message' } ), SEND_BUTTONS ], { pageIndex: 1 } ),
		} );
		const multiLanding = await seedLandingPage( requestUtils, {
			title: 'Required multi-page confirmation landing',
			content: embedMarkup( multiPageForm.id, { embedId: uuid( 9301 ) } ),
		} );

		await page.goto( multiLanding.link );
		const form = page.locator( '[data-pwforms-form]' );
		await form.getByLabel( 'Name' ).fill( 'Ada' );
		await form.getByRole( 'button', { name: 'Next' } ).click();
		await expect( form.locator( '.pwforms-page[data-page-index="1"]' ) ).toBeVisible();
		await form.getByLabel( 'Message' ).fill( 'Complete me' );

		const [ completeRes ] = await Promise.all( [
			page.waitForResponse(
				( r ) =>
					r.request().method() === 'POST' &&
					/\/pwforms\/v1\/responses\/\d+\/complete(?:\/|\?|$)|pwforms%2Fv1%2Fresponses%2F\d+%2Fcomplete/i.test( r.url() )
			),
			sendBtn( form ).click(),
		] );
		expect( completeRes.status() ).toBe( 200 );

		await expect( form ).toHaveAttribute( 'aria-busy', 'false' );
		await expect( sendBtn( form ) ).toBeEnabled();
		await expect( sendBtn( form ) ).not.toHaveClass( /is-busy/ );
		await expect( form.locator( '.pwforms-form__content' ) ).toBeVisible();
		await expect( form.locator( '[data-pwforms-message]' ) ).toHaveClass( /is-success/ );
	} );

	test( 'server rejects bypassed invalid values, forged shapes/choices/unknown fields, and malformed rules without persistence', async ( {
		allowFailedResponses,
		page,
		requestUtils,
	} ) => {
		allowFailedResponses( ( entry ) => entry.url().includes( '/pwforms/v1/submissions' ) );

		const { form, landing } = await seedFormAndPage( requestUtils, {
			title: 'Server authoritative validation',
			content:
				tf( { fieldKey: 'email', label: 'Email', inputType: 'email', validationRules: [ vRule( 1, 'required' ) ] } ) +
				tf( { fieldKey: 'name', label: 'Name' } ) +
				fieldMarkup( 'dropdown', {
					fieldKey: 'country',
					label: 'Country',
					options: [ { value: 'ch', label: 'Switzerland' } ],
				} ) +
				fieldMarkup( 'multiple-checkboxes', {
					fieldKey: 'topics',
					label: 'Topics',
					options: [ { value: 'alpha', label: 'Alpha' } ],
				} ) +
				SEND_BUTTONS,
		} );
		await page.goto( landing.link );

		const invalidEmail = await submitDirect( page, form.id, { email: 'a@b' } );
		expect( invalidEmail.status ).toBe( 400 );
		expect( invalidEmail.body.data.field_errors ).toHaveProperty( 'email' );

		for ( const values of [
			{ email: 'ada@example.org', name: [ 'array' ] },
			{ email: 'ada@example.org', name: { nested: true } },
			{ email: 'ada@example.org', name: 'Ada', unknown: 'forged' },
			{ email: 'ada@example.org', name: 'Ada', country: 'forged' },
			{ email: 'ada@example.org', name: 'Ada', topics: [ 'alpha', 'forged' ] },
		] ) {
			expect( ( await submitDirect( page, form.id, values ) ).status ).toBe( 400 );
		}

		const malformed = await seedFormAndPage( requestUtils, {
			title: 'Malformed compiled validation',
			content:
				tf( {
					fieldKey: 'name',
					label: 'Name',
					validationRules: [ vRule( 2, 'minimum_length', { length: 'wrong' } ) ],
				} ) + SEND_BUTTONS,
		} );
		await page.goto( malformed.landing.link );
		expect( ( await submitDirect( page, malformed.form.id, { name: 'Ada' } ) ).status ).toBe( 400 );
		expect( await getSubmissions( requestUtils ) ).toHaveLength( 0 );
	} );

	test( 'revalidates activated rules through transitive calculated fields and keeps rounded currency canonical end-to-end', async ( {
		page,
		requestUtils,
	} ) => {
		const dependencyBlocks = dependencyFixture.fields
			.map( ( field, index ) =>
				tf( {
					fieldKey: field.key,
					label: field.label,
					defaultValue: field.authoredDefault,
					...( field.validation
						? {
								validationRules: [
									vRule(
										index + 1,
										'equals_field',
										{ fieldKey: field.validation.fieldKey, caseInsensitive: false },
										field.validation.message
									),
								],
						  }
						: {} ),
				} )
			)
			.join( '' );

		const { landing: depLanding } = await seedFormAndPage( requestUtils, {
			title: 'Calculated dependency closure',
			content: dependencyBlocks + SEND_BUTTONS,
		} );
		await page.goto( depLanding.link );

		await sendBtn( page ).click();
		await expect( page.locator( 'input[name="confirm-derived"]' ) ).toHaveAttribute( 'aria-invalid', 'true' );
		await expect( page.locator( 'input[name="confirm-transitive"]' ) ).toHaveAttribute( 'aria-invalid', 'true' );

		await page.locator( 'input[name="source"]' ).fill( dependencyFixture.changedSource );
		await expect( page.locator( 'input[name="derived"]' ) ).toHaveValue( dependencyFixture.changedSource );
		await expect( page.locator( 'input[name="transitive"]' ) ).toHaveValue( dependencyFixture.changedSource );
		await expect( page.locator( 'input[name="confirm-derived"]' ) ).toHaveAttribute( 'aria-invalid', 'false' );
		await expect( page.locator( 'input[name="confirm-transitive"]' ) ).toHaveAttribute( 'aria-invalid', 'false' );
		await expect( page.locator( 'input[name="dormant"]' ) ).toHaveAttribute( 'aria-invalid', 'false' );

		// Rounded currency path stays canonical across browser submit, storage, descendants, and actions.
		const currency = ( fieldKey, label, defaultValue, extra = {} ) =>
			tf( {
				fieldKey,
				label,
				inputType: 'currency',
				defaultValue,
				decimalPlaces: 2,
				decimalSeparator: '.',
				groupingSeparator: "'",
				currencySymbol: 'CHF',
				currencyPosition: 'left',
				...extra,
			} );

		const { form, landing: currencyLanding } = await seedFormAndPage( requestUtils, {
			title: 'Rounded currency path',
			content:
				currency( 'subtotal', 'Subtotal', '=round(1450 * 2, 2)' ) +
				currency( 'discount', 'Discount', '=round(%subtotal% * 0.1, 2)' ) +
				currency( 'tax', 'Tax', '=round((%subtotal% - %discount%) * 0.081, 2)' ) +
				currency( 'final_total', 'Final Total', '=round(%subtotal% - %discount% + %tax%, 2)', {
					validationRules: [
						vRule( 21, 'custom_formula', { formula: '=%value% == round(%subtotal% - %discount% + %tax%, 2)' }, 'Total mismatch' ),
					],
				} ) +
				currency( 'dependent', 'Dependent', '=%final_total%' ) +
				SEND_BUTTONS,
			meta: {
				_pwforms_actions: [
					{
						id: uuid( 22 ),
						type: 'email',
						requirement: '=%final_total% == 2821.41',
						settings: { to: 'editor@example.org', subject: 'Currency path', fromName: '', replyToField: '', additionalContent: '' },
					},
				],
			},
		} );

		for ( const touched of [ false, true ] ) {
			await page.goto( currencyLanding.link );
			const total = page.locator( 'input[name="final_total"]' );
			await expect( total ).toHaveValue( "2'821.41" );
			await expect( page.locator( 'input[name="dependent"]' ) ).toHaveValue( "2'821.41" );
			if ( touched ) {
				await total.fill( '2821.41' );
			}

			const [ request ] = await Promise.all( [
				page.waitForRequest( ( req ) => req.method() === 'POST' && req.url().includes( '/pwforms/v1/submissions' ) ),
				sendBtn( page ).click(),
			] );
			const body = request.postDataJSON();
			expect( body.values.final_total ).toBe( '2821.41' );
			expect( body.values.dependent ).toBe( '2821.41' );
			expect( body.touched_fields.includes( 'final_total' ) ).toBe( touched );

			await expect.poll( async () => ( await formSubmissions( requestUtils, form.id ) ).length ).toBe( touched ? 2 : 1 );
		}

		const stored = await formSubmissions( requestUtils, form.id );
		expect( stored ).toHaveLength( 2 );
		for ( const submission of stored ) {
			expect( submission.meta._pwforms_payload.final_total ).toBe( '2821.41' );
			expect( submission.meta._pwforms_payload.dependent ).toBe( '2821.41' );
			expect( submission.meta._pwforms_action_results ).toHaveLength( 1 );
			expect( submission.meta._pwforms_action_results[ 0 ] ).toMatchObject( { type: 'email', success: true } );
		}
		expect( ( await getCaptures( requestUtils ) ).mail ).toHaveLength( 2 );
	} );
} );
