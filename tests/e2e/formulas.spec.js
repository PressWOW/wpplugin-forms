/**
 * PressWOW Forms field default formulas, persistence validation, visitor-edit
 * semantics, and label-rename stability E2E journeys.
 *
 * @package PressWOW\Forms\Tests
 */

const { test, expect } = require( './helpers/test-fixture' );
const { waitForFormsEditorReady } = require( './helpers/editor' );
const {
	buttonsMarkup,
	clearCaptures,
	fieldMarkup,
	getCaptures,
	getSubmissions,
	pageMarkup,
	seedFormAndPage,
	seedLandingPage,
	uuid,
	validationRule,
} = require( './helpers/fixtures' );

const BUTTON_LABELS = { submit: 'Send', next: 'Next', previous: 'Back' };
const tf = ( attrs ) => fieldMarkup( 'textfield', attrs );
const navButtons = ( actions ) =>
	buttonsMarkup( actions.map( ( action ) => ( { text: BUTTON_LABELS[ action ], action } ) ) );
const groupMarkup = ( attrs, inner ) =>
	`<!-- wp:core/group ${ JSON.stringify( attrs ) } -->${ inner }<!-- /wp:core/group -->`;
const emailAction = ( id, requirement, subject ) => ( {
	id: uuid( id ),
	type: 'email',
	requirement,
	settings: {
		to: 'admin@example.org',
		subject,
		fromName: '',
		replyToField: '',
		additionalContent: '',
	},
} );

async function waitForFormulaEditor( page ) {
	await waitForFormsEditorReady( page );
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/radio-buttons' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/dropdown' )
	);
}

const selectBlock = ( page, clientId ) =>
	page.evaluate( ( id ) => window.wp.data.dispatch( 'core/block-editor' ).selectBlock( id ), clientId );

const readDefaultAttrs = ( page, clientId ) =>
	page.evaluate( ( id ) => {
		const attrs = window.wp.data.select( 'core/block-editor' ).getBlock( id ).attributes;
		return { defaultMode: attrs.defaultMode, defaultValue: attrs.defaultValue };
	}, clientId );

async function expectUnsafeFormRejected( requestUtils, content, meta = {} ) {
	await expect(
		requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Unsafe formula source',
			content,
			meta,
		} )
	).rejects.toMatchObject( { code: 'formula_invalid_source', data: { status: 400 } } );
}

async function seedRenamedLanding( requestUtils, beforeContent, afterContent, meta = {} ) {
	const form = await requestUtils.createRecord( 'pwforms_form', {
		status: 'publish',
		title: 'Formula rename form',
		content: beforeContent,
		meta,
	} );
	await requestUtils.rest( {
		method: 'POST',
		path: `/wp/v2/pwforms_form/${ form.id }`,
		data: { content: afterContent },
	} );
	const landing = await seedLandingPage( requestUtils, { title: 'Formula rename landing', formId: form.id } );
	return { form, landing };
}

async function publishedSubmissions( requestUtils, formId = null ) {
	const items = await getSubmissions( requestUtils, { status: 'publish' } );
	return formId ? items.filter( ( item ) => item.meta._pwforms_form_id === formId ) : items;
}

test.describe( 'Field formulas and edge regressions', () => {
	test( 'authors inserted formulas and keeps choice formulas out of the editor canvas', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( { postType: 'pwforms_form', title: 'Formula authoring' } );
		await waitForFormulaEditor( page );

		const ids = await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			const source = createBlock( 'pwforms/textfield', { label: 'Source', placeholder: 'Enter a number' } );
			const calculated = createBlock( 'pwforms/textfield', {
				label: 'Calculated',
				placeholder: 'Calculated placeholder',
			} );
			const radio = createBlock( 'pwforms/radio-buttons', {
				label: 'Plan',
				options: [
					{ value: 'basic', label: 'Basic' },
					{ value: 'pro', label: 'Pro' },
				],
			} );
			const dropdown = createBlock( 'pwforms/dropdown', {
				label: 'Country',
				placeholder: 'Choose a country',
				showPlaceholder: true,
				options: [
					{ value: 'ch', label: 'Switzerland' },
					{ value: 'de', label: 'Germany' },
				],
			} );
			const formPage = createBlock( 'pwforms/page', {}, [ source, calculated, radio, dropdown ] );
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			dispatch.resetBlocks( [ formPage ] );
			dispatch.selectBlock( calculated.clientId );
			return { calculated: calculated.clientId, radio: radio.clientId, dropdown: dropdown.clientId };
		} );

		await editor.openDocumentSettingsSidebar();
		const sidebar = page.getByRole( 'region', { name: 'Editor settings' } );
		const firstPanel = sidebar.locator( '.components-panel__body-toggle' ).first();
		await expect( firstPanel ).toContainText( 'Settings' );
		await expect( firstPanel ).toHaveAttribute( 'aria-expanded', 'true' );

		const defaultInput = sidebar.getByRole( 'textbox', { name: 'Default value', exact: true } );
		await defaultInput.fill( '=' );
		await defaultInput.press( 'End' );
		await sidebar.getByRole( 'button', { name: 'Insert field into Default value', exact: true } ).click();
		await page.getByRole( 'menuitem', { name: 'Source — source', exact: true } ).click();
		await expect( defaultInput ).toHaveValue( '=%source%' );
		await expect( editor.canvas.getByRole( 'textbox', { name: 'Placeholder for Calculated' } ) ).toHaveValue(
			'=%source%'
		);

		// Radio choice default + custom formula mode.
		await selectBlock( page, ids.radio );
		const radioDefault = sidebar.getByRole( 'combobox', { name: 'Default value', exact: true } );
		await radioDefault.selectOption( { label: 'Pro' } );
		await expect.poll( async () => ( await readDefaultAttrs( page, ids.radio ) ).defaultValue ).toBe( 'pro' );
		await radioDefault.selectOption( { label: 'Custom' } );
		await sidebar.getByRole( 'textbox', { name: 'Custom default value' } ).fill( '=if(%Source% > 10, "pro", "basic")' );
		await expect.poll( () => readDefaultAttrs( page, ids.radio ) ).toEqual( {
			defaultMode: 'custom',
			defaultValue: '=if(%Source% > 10, "pro", "basic")',
		} );

		// Dropdown choice default + custom formula mode.
		await selectBlock( page, ids.dropdown );
		await expect( sidebar.getByRole( 'checkbox', { name: 'Show placeholder option' } ) ).toBeChecked();
		const dropdownDefault = sidebar.getByRole( 'combobox', { name: 'Default value', exact: true } );
		await dropdownDefault.selectOption( { label: 'Germany' } );
		await expect( editor.canvas.getByText( 'Germany', { exact: true } ) ).toBeVisible();
		await dropdownDefault.selectOption( { label: 'Custom' } );
		await sidebar.getByRole( 'textbox', { name: 'Custom default value' } ).fill( 'Country: (=%Source%)' );
		await expect.poll( () => readDefaultAttrs( page, ids.dropdown ) ).toEqual( {
			defaultMode: 'custom',
			defaultValue: 'Country: (=%Source%)',
		} );

		await page.waitForFunction( () => window.wp.data.select( 'core/editor' ).isEditedPostDirty() );
		await editor.saveDraft();
		await page.reload();
		await waitForFormulaEditor( page );
		await editor.openDocumentSettingsSidebar();

		const persisted = await page.evaluate( () => {
			const found = {};
			const walk = ( blocks ) =>
				blocks.forEach( ( block ) => {
					if ( block.name === 'pwforms/radio-buttons' ) {
						found.radio = block;
					} else if ( block.name === 'pwforms/dropdown' ) {
						found.dropdown = block;
					}
					walk( block.innerBlocks || [] );
				} );
			walk( window.wp.data.select( 'core/block-editor' ).getBlocks() );
			return {
				radio: {
					clientId: found.radio.clientId,
					defaultMode: found.radio.attributes.defaultMode,
					defaultValue: found.radio.attributes.defaultValue,
				},
				dropdown: {
					clientId: found.dropdown.clientId,
					defaultMode: found.dropdown.attributes.defaultMode,
					defaultValue: found.dropdown.attributes.defaultValue,
				},
			};
		} );
		expect( persisted.radio ).toMatchObject( {
			defaultMode: 'custom',
			defaultValue: '=if(%source% > 10, "pro", "basic")',
		} );
		expect( persisted.dropdown ).toMatchObject( {
			defaultMode: 'custom',
			defaultValue: 'Country: (=%source%)',
		} );

		for ( const [ clientId, expected ] of [
			[ persisted.radio.clientId, '=if(%source% > 10, "pro", "basic")' ],
			[ persisted.dropdown.clientId, 'Country: (=%source%)' ],
		] ) {
			await selectBlock( page, clientId );
			await expect( sidebar.getByRole( 'textbox', { name: 'Custom default value' } ) ).toHaveValue( expected );
			await expect( editor.canvas.getByText( expected, { exact: true } ) ).toHaveCount( 0 );
		}
	} );

	test( 'recalculates live chains on one page and restores cleared calculated defaults with Delete and Backspace', async ( {
		page,
		requestUtils,
	} ) => {
		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Live formula chain',
			content: pageMarkup(
				[
					tf( { label: 'Source amount', defaultValue: '1' } ),
					tf( { label: 'Derived amount', defaultValue: '=%Source amount% + 1' } ),
					tf( { label: 'Final amount', defaultValue: '=%Derived amount% * 2' } ),
				],
				{ pageIndex: 0 }
			),
		} );

		await page.goto( landing.link );
		const source = page.locator( 'input[name="source-amount"]' );
		const derived = page.locator( 'input[name="derived-amount"]' );
		const finalField = page.locator( 'input[name="final-amount"]' );
		await expect( source ).toHaveValue( '1' );
		await expect( derived ).toHaveValue( '2' );
		await expect( finalField ).toHaveValue( '4' );

		await source.fill( '5' );
		await expect( derived ).toHaveValue( '6' );
		await expect( finalField ).toHaveValue( '12' );

		await derived.fill( '' );
		await derived.press( 'Delete' );
		await expect( derived ).toHaveValue( '6' );

		await derived.fill( '' );
		await derived.press( 'Backspace' );
		await expect( derived ).toHaveValue( '6' );
	} );

	test( 'recalculates a multi-page chain, restores cleared touched fields, and stores inert output', async ( {
		page,
		requestUtils,
	} ) => {
		const thanks = await seedLandingPage( requestUtils, {
			title: 'Formula thanks',
			content: '<p>Formula submission complete.</p>',
		} );
		const content =
			pageMarkup( [ tf( { label: 'Quantity', defaultValue: '2' } ), navButtons( [ 'next' ] ) ], { pageIndex: 0 } ) +
			pageMarkup(
				[ tf( { label: 'Double', defaultValue: '=%Quantity% * 2' } ), navButtons( [ 'previous', 'next' ] ) ],
				{ pageIndex: 1 }
			) +
			pageMarkup(
				[
					tf( { label: 'Total', defaultValue: '=%Double% + 1' } ),
					fieldMarkup( 'radio-buttons', {
						label: 'Plan',
						defaultMode: 'custom',
						defaultValue: '=if(%Total% >= 9, "high", "low")',
						options: [
							{ value: 'low', label: 'Low' },
							{ value: 'high', label: 'High' },
						],
					} ),
					fieldMarkup( 'dropdown', {
						label: 'Tier',
						placeholder: 'Choose a tier',
						showPlaceholder: true,
						defaultMode: 'custom',
						defaultValue: '=if(%Total% >= 9, "Premium", "Basic")',
						options: [
							{ value: 'basic', label: 'Basic' },
							{ value: 'premium', label: 'Premium' },
						],
					} ),
					fieldMarkup( 'textarea', {
						label: 'Inert',
						defaultValue:
							'="</textarea><img src=x onerror=window.__pwformsInjected=1><script>window.__pwformsScriptInjected=1</script>"',
					} ),
					navButtons( [ 'previous', 'submit' ] ),
				],
				{ pageIndex: 2 }
			);
		const { form, landing } = await seedFormAndPage( requestUtils, {
			title: 'Formula runtime',
			content,
			meta: { _pwforms_redirect_url: thanks.link },
		} );

		await page.goto( landing.link );
		const quantity = page.locator( 'input[name="quantity"]' );
		const double = page.locator( 'input[name="double"]' );
		await expect( quantity ).toHaveValue( '2' );
		await quantity.fill( '3' );
		await page.getByRole( 'button', { name: 'Next' } ).click();
		await expect( double ).toHaveValue( '6' );

		await double.fill( '100' );
		await page.getByRole( 'button', { name: 'Back' } ).click();
		await quantity.fill( '4' );
		await page.getByRole( 'button', { name: 'Next' } ).click();
		await expect( double ).toHaveValue( '8' );
		await page.getByRole( 'button', { name: 'Back' } ).click();
		await expect( quantity ).toHaveValue( '4' );
		await page.getByRole( 'button', { name: 'Next' } ).click();
		await expect( double ).toHaveValue( '8' );

		await double.fill( '' );
		await double.press( 'Backspace' );
		await expect( double ).toHaveValue( '8' );
		await page.getByRole( 'button', { name: 'Next' } ).click();

		await expect( page.locator( 'input[name="total"]' ) ).toHaveValue( '9' );
		await expect( page.locator( 'input[name="plan"][value="high"]' ) ).toBeChecked();
		await expect( page.locator( 'select[name="tier"]' ) ).toHaveValue( 'premium' );
		await expect( page.locator( 'textarea[name="inert"]' ) ).toHaveValue(
			'</textarea><img src=x onerror=window.__pwformsInjected=1><script>window.__pwformsScriptInjected=1</script>'
		);
		await expect( page.locator( 'img[src="x"]' ) ).toHaveCount( 0 );
		expect( await page.evaluate( () => window.__pwformsInjected ) ).toBeUndefined();
		expect( await page.evaluate( () => window.__pwformsScriptInjected ) ).toBeUndefined();

		await Promise.all( [
			page.waitForURL( thanks.link ),
			page.getByRole( 'button', { name: 'Send' } ).click(),
		] );

		const stored = await publishedSubmissions( requestUtils, form.id );
		expect( stored ).toHaveLength( 1 );
		expect( stored[ 0 ].meta._pwforms_payload ).toMatchObject( {
			quantity: '4',
			double: '8',
			total: '9',
			plan: 'high',
			tier: 'premium',
			inert: '',
		} );
	} );

	test( 'rejects unsafe formula sources across all persistence boundaries before WordPress rewrites them', async ( {
		allowFailedResponses,
		requestUtils,
	} ) => {
		allowFailedResponses( ( entry ) => entry.url().includes( '/wp/v2/pwforms_form' ) );

		const unsafeCases = [
			{ content: tf( { fieldKey: 'conditional', label: 'Conditional', visibilityCondition: '=true\u0001' } ) },
			{
				content: pageMarkup( [ tf( { fieldKey: 'name', label: 'Name' } ) ], {
					pageIndex: 0,
					visibilityCondition: '=true\u0001',
				} ),
			},
			{
				content: groupMarkup(
					{ visibilityCondition: '=true\u0001' },
					tf( { fieldKey: 'name', label: 'Name' } )
				),
			},
			{
				content: tf( {
					fieldKey: 'name',
					label: 'Name',
					validationRules: [ validationRule( uuid( 1 ), 'custom_formula', { formula: '=true\u0001' } ) ],
				} ),
			},
			{
				content: tf( {
					fieldKey: 'appointment',
					label: 'Appointment',
					inputType: 'date',
					validationRules: [
						validationRule( uuid( 2 ), 'minimum_date', { mode: 'formula', formula: '=today()\u0001' } ),
					],
				} ),
			},
			{
				content: tf( {
					fieldKey: 'appointment-time',
					label: 'Appointment time',
					inputType: 'time',
					validationRules: [
						validationRule( uuid( 3 ), 'maximum_time', { mode: 'formula', formula: '=now()\u0001' } ),
					],
				} ),
			},
			{
				content: tf( { fieldKey: 'name', label: 'Name' } ),
				meta: { _pwforms_actions: [ emailAction( 4, '=true\u0001', 'Formula requirement' ) ] },
			},
		];

		for ( const current of unsafeCases ) {
			await expectUnsafeFormRejected( requestUtils, current.content, current.meta || {} );
		}
	} );

	test( 'persists visitor-edited calculated values in single-page and multi-page forms', async ( {
		page,
		requestUtils,
	} ) => {
		const single = await seedFormAndPage( requestUtils, {
			title: 'Single-page edited calculated',
			content:
				tf( { fieldKey: 'quantity', label: 'Quantity', defaultValue: '2' } ) +
				tf( { fieldKey: 'double', label: 'Double', defaultValue: '=%quantity% * 2' } ) +
				navButtons( [ 'submit' ] ),
		} );
		await page.goto( single.landing.link );
		await expect( page.locator( 'input[name="double"]' ) ).toHaveValue( '4' );
		await page.locator( 'input[name="double"]' ).fill( '100' );
		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect.poll( async () => ( await publishedSubmissions( requestUtils, single.form.id ) ).length ).toBe( 1 );
		expect( ( await publishedSubmissions( requestUtils, single.form.id ) )[ 0 ].meta._pwforms_payload.double ).toBe(
			'100'
		);

		const multi = await seedFormAndPage( requestUtils, {
			title: 'Multi-page edited calculated',
			content:
				pageMarkup(
					[ tf( { fieldKey: 'quantity', label: 'Quantity', defaultValue: '2' } ), navButtons( [ 'next' ] ) ],
					{ pageIndex: 0 }
				) +
				pageMarkup(
					[
						tf( { fieldKey: 'double', label: 'Double', defaultValue: '=%quantity% * 2' } ),
						navButtons( [ 'previous', 'submit' ] ),
					],
					{ pageIndex: 1 }
				),
		} );
		await page.goto( multi.landing.link );
		await page.getByRole( 'button', { name: 'Next' } ).click();
		await expect( page.locator( 'input[name="double"]' ) ).toHaveValue( '4' );
		await page.locator( 'input[name="double"]' ).fill( '100' );
		await page.getByRole( 'button', { name: 'Send' } ).click();
		await expect.poll( async () => ( await publishedSubmissions( requestUtils, multi.form.id ) ).length ).toBe( 1 );
		expect( ( await publishedSubmissions( requestUtils, multi.form.id ) )[ 0 ].meta._pwforms_payload.double ).toBe(
			'100'
		);
	} );

	test( 'applies visitor-edited calculated values consistently across visibility, validation, and action requirements', async ( {
		page,
		requestUtils,
	} ) => {
		const { form, landing } = await seedFormAndPage( requestUtils, {
			title: 'Edited calculated visibility, validation, and actions',
			content:
				tf( { fieldKey: 'gate', label: 'Gate', defaultValue: 'hide' } ) +
				tf( { fieldKey: 'conditional', label: 'Conditional', visibilityCondition: '=%gate% == "show"' } ) +
				tf( { fieldKey: 'quantity', label: 'Quantity', defaultValue: '2' } ) +
				tf( { fieldKey: 'double', label: 'Double', defaultValue: '=%quantity% * 2' } ) +
				tf( { fieldKey: 'explanation', label: 'Explanation', visibilityCondition: '=%double% == 100' } ) +
				tf( {
					fieldKey: 'confirmation',
					label: 'Confirmation',
					validationRules: [
						validationRule( uuid( 5 ), 'custom_formula', { formula: '=%double% == 100' }, 'Double must remain 100.' ),
					],
				} ) +
				navButtons( [ 'submit' ] ),
			meta: { _pwforms_actions: [ emailAction( 6, '=%double% == 100', 'Touched formula action' ) ] },
		} );

		await page.goto( landing.link );
		const conditional = page.locator( 'input[name="conditional"]' );
		await expect( conditional ).toBeDisabled();
		await expect( conditional.locator( 'xpath=ancestor::*[contains(@class,"pwforms-field")]' ) ).toBeHidden();

		const explanation = page.locator( 'input[name="explanation"]' );
		await expect( explanation ).toBeDisabled();

		await page.locator( 'input[name="double"]' ).fill( '100' );
		await expect( explanation ).toBeEnabled();
		await explanation.fill( 'Shown because Double is 100' );
		await page.locator( 'input[name="confirmation"]' ).fill( 'Confirmed' );
		await page.getByRole( 'button', { name: 'Send' } ).click();

		await expect.poll( async () => ( await publishedSubmissions( requestUtils, form.id ) ).length ).toBe( 1 );
		await expect( page.getByText( 'Double must remain 100.' ) ).toHaveCount( 0 );
		expect( ( await publishedSubmissions( requestUtils, form.id ) )[ 0 ].meta._pwforms_payload ).toMatchObject( {
			double: '100',
			explanation: 'Shown because Double is 100',
		} );
		expect( ( await getCaptures( requestUtils ) ).mail ).toHaveLength( 1 );
	} );

	test( 'keeps defaults, choice defaults, page visibility, validation, and actions connected across label renames and duplicate labels', async ( {
		page,
		requestUtils,
	} ) => {
		// 1. Calculated default + choice default survive source label rename.
		const sourceAmt = ( label ) => tf( { fieldKey: 'source-amount', label, defaultValue: '2' } );
		const sourceChoice = ( label ) => tf( { fieldKey: 'source-answer', label, defaultValue: 'yes' } );
		const dependents =
			tf( { fieldKey: 'total', label: 'Total', defaultValue: '=%Source amount% + 1' } ) +
			fieldMarkup( 'radio-buttons', {
				fieldKey: 'plan',
				label: 'Plan',
				defaultMode: 'custom',
				defaultValue: '=if(%Source answer% == "yes", "pro", "basic")',
				options: [
					{ value: 'basic', label: 'Basic' },
					{ value: 'pro', label: 'Professional' },
				],
			} );
		const renamedDefaults = await seedRenamedLanding(
			requestUtils,
			sourceAmt( 'Source amount' ) + sourceChoice( 'Source answer' ) + dependents,
			sourceAmt( 'Renamed amount' ) + sourceChoice( 'Renamed answer' ) + dependents
		);
		await page.goto( renamedDefaults.landing.link );
		await expect( page.locator( 'input[name="total"]' ) ).toHaveValue( '3' );
		await expect( page.locator( 'input[name="plan"][value="pro"]' ) ).toBeChecked();

		// 2. Calculated default stays bound to original field when a later field duplicates its label.
		const original = tf( { fieldKey: 'original-amount', label: 'Amount', defaultValue: '2' } );
		const duplicate = tf( { fieldKey: 'duplicate-amount', label: 'Amount', defaultValue: '99' } );
		const totalField = tf( { fieldKey: 'total', label: 'Total', defaultValue: '=%Amount% + 1' } );
		const duplicateLabel = await seedRenamedLanding(
			requestUtils,
			original + totalField,
			original + duplicate + totalField
		);
		await page.goto( duplicateLabel.landing.link );
		await expect( page.locator( 'input[name="total"]' ) ).toHaveValue( '3' );

		// 3. Page visibility stays connected when its source label is renamed.
		const firstPage = ( label ) =>
			pageMarkup(
				[ tf( { fieldKey: 'source-answer', label, defaultValue: 'show' } ), navButtons( [ 'next' ] ) ],
				{ pageIndex: 0 }
			);
		const secondPage = pageMarkup(
			[ tf( { fieldKey: 'details', label: 'Details' } ), navButtons( [ 'previous', 'submit' ] ) ],
			{ pageIndex: 1, visibilityCondition: '=%Source answer% == "show"' }
		);
		const renamedPage = await seedRenamedLanding(
			requestUtils,
			firstPage( 'Source answer' ) + secondPage,
			firstPage( 'Renamed answer' ) + secondPage
		);
		await page.goto( renamedPage.landing.link );
		await expect( page.locator( '[data-pwforms-progress]' ) ).toHaveText( 'Step 1 of 2' );
		await page.getByRole( 'button', { name: 'Next' } ).click();
		await expect( page.locator( 'input[name="details"]' ) ).toBeVisible();

		// 4. Custom validation, action requirement, and action template survive source label rename.
		await clearCaptures( requestUtils );
		const answerSource = ( label ) => tf( { fieldKey: 'source-answer', label, defaultValue: 'allowed' } );
		const validatedField =
			tf( {
				fieldKey: 'validated',
				label: 'Validated',
				validationRules: [
					validationRule(
						uuid( 7 ),
						'custom_formula',
						{ formula: '=%Source answer% == "allowed"' },
						'The renamed dependency was lost.'
					),
				],
			} ) + navButtons( [ 'submit' ] );
		const renamedActions = await seedRenamedLanding(
			requestUtils,
			answerSource( 'Source answer' ) + validatedField,
			answerSource( 'Renamed answer' ) + validatedField,
			{
				_pwforms_actions: [
					emailAction( 8, '=%Source answer% == "allowed"', 'Result: (=toUpper(%Source answer%))' ),
				],
			}
		);
		await page.goto( renamedActions.landing.link );
		await page.locator( 'input[name="validated"]' ).fill( 'Evidence' );
		await page.getByRole( 'button', { name: 'Send' } ).click();

		await expect
			.poll( async () => ( await publishedSubmissions( requestUtils, renamedActions.form.id ) ).length )
			.toBe( 1 );
		const captures = await getCaptures( requestUtils );
		expect( captures.mail ).toHaveLength( 1 );
		expect( captures.mail[ 0 ].subject ).toBe( 'Result: ALLOWED' );
	} );
} );
