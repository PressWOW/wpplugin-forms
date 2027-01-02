/**
 * Responsive reflow, RTL locale behavior, and keyboard-only navigation /
 * focus-management E2E journeys.
 *
 * @package PressWOW\Forms\Tests
 */

const { test, expect, withAnonymousPage } = require( './helpers/test-fixture' );
const {
	openDropdownOptionsModal,
	openSettingsModal,
	openValidationModal,
	waitForFormsEditorReady,
} = require( './helpers/editor' );
const {
	buttonsMarkup,
	fieldMarkup,
	formColumnsMarkup,
	getSubmissions,
	pageMarkup,
	seedForm,
	seedFormAndPage,
	uuid,
	validationRule,
} = require( './helpers/fixtures' );

const SINGLE_PAGE_CONTENT = [
	fieldMarkup( 'textfield', { fieldKey: 'contact_email', label: 'Contact email', inputType: 'email', placeholder: 'name@example.com', validationRules: [ validationRule( uuid( 1 ), 'required' ) ] } ),
	fieldMarkup( 'textfield', { fieldKey: 'long_label_note', label: 'Optional note with an intentionally long label that must wrap cleanly across narrow viewports without causing horizontal overflow', defaultValue: 'Initial note' } ),
	fieldMarkup( 'textarea', { fieldKey: 'message', label: 'Message', defaultValue: 'Hello' } ),
	fieldMarkup( 'single-checkbox', { fieldKey: 'consent', label: 'I agree to the terms', value: 'yes', defaultChecked: false, validationRules: [ validationRule( uuid( 2 ), 'required' ) ] } ),
	fieldMarkup( 'multiple-checkboxes', { fieldKey: 'topics', label: 'Topics', options: [ { value: 'news', label: 'Product updates', defaultChecked: true }, { value: 'events', label: 'Community events', defaultChecked: false } ] } ),
	fieldMarkup( 'radio-buttons', { fieldKey: 'plan', label: 'Plan', defaultValue: 'starter', options: [ { value: 'starter', label: 'Starter' }, { value: 'pro', label: 'Pro' } ] } ),
	fieldMarkup( 'dropdown', { fieldKey: 'country', label: 'Country', placeholder: 'Choose a country', defaultValue: 'ch', options: [ { value: 'ch', label: 'Switzerland' }, { value: 'de', label: 'Germany' } ] } ),
	buttonsMarkup( [ { text: 'Reset', action: 'reset' }, { text: 'Send form', action: 'submit' } ] ),
].join( '' );

const MULTI_PAGE_CONTENT = [
	pageMarkup(
		[
			fieldMarkup( 'textfield', { fieldKey: 'full_name', label: 'Full name', validationRules: [ validationRule( uuid( 3 ), 'required' ) ] } ),
			buttonsMarkup( [ { text: 'Next', action: 'next' } ] ),
		],
		{ pageIndex: 0 }
	),
	pageMarkup(
		[
			fieldMarkup( 'textarea', { fieldKey: 'details', label: 'Project details' } ),
			buttonsMarkup( [ { text: 'Back', action: 'previous' }, { text: 'Next', action: 'next' } ] ),
		],
		{ pageIndex: 1 }
	),
	pageMarkup(
		[
			fieldMarkup( 'dropdown', { fieldKey: 'priority', label: 'Priority', defaultValue: 'normal', options: [ { value: 'normal', label: 'Normal' }, { value: 'urgent', label: 'Urgent' } ] } ),
			buttonsMarkup( [ { text: 'Back', action: 'previous' }, { text: 'Submit', action: 'submit' } ] ),
		],
		{ pageIndex: 2 }
	),
].join( '' );

async function assertNoHorizontalOverflow( page ) {
	const metrics = await page.evaluate( () => {
		const doc = document.documentElement;
		const viewportWidth = window.innerWidth;
		const clipped = [];
		const nodes = document.querySelectorAll(
			'.pwforms-form, .pwforms-field, .pwforms-field__control, .pwforms-buttons button'
		);
		for ( const el of nodes ) {
			const style = window.getComputedStyle( el );
			if ( style.display === 'none' || style.visibility === 'hidden' || el.offsetParent === null ) {
				continue;
			}
			const rect = el.getBoundingClientRect();
			if ( rect.width === 0 || rect.height === 0 ) {
				continue;
			}
			if ( rect.left < -1 || rect.right > viewportWidth + 1 ) {
				clipped.push( {
					className: el.className,
					left: Math.round( rect.left ),
					right: Math.round( rect.right ),
					viewportWidth,
				} );
			}
		}
		return { scrollWidth: doc.scrollWidth, clientWidth: doc.clientWidth, clipped };
	} );

	expect( metrics.scrollWidth ).toBeLessThanOrEqual( metrics.clientWidth );
	expect( metrics.clipped ).toEqual( [] );
}

async function getFieldLabelAndControlBoxes( page, labelText ) {
	const input = page.getByLabel( labelText );
	const field = input.locator(
		'xpath=ancestor::*[contains(concat(" ", normalize-space(@class), " "), " pwforms-field ")][1]'
	);
	const label = field.locator( '> .pwforms-field__label' );
	const [ labelBox, controlBox ] = await Promise.all( [ label.boundingBox(), input.boundingBox() ] );
	expect( labelBox ).not.toBeNull();
	expect( controlBox ).not.toBeNull();
	return { labelBox, controlBox };
}

async function pressTabUntil( page, locator, maxTabs = 40 ) {
	for ( let step = 0; step < maxTabs; step++ ) {
		await page.keyboard.press( 'Tab' );
		if ( await locator.evaluate( ( el ) => el === el.ownerDocument.activeElement ) ) {
			return true;
		}
	}
	return false;
}

async function setSiteLanguage( requestUtils, language ) {
	await requestUtils.rest( { method: 'POST', path: '/wp/v2/settings', data: { language } } );
}

test.describe( 'Responsive reflow across breakpoints', () => {
	test( 'reflows single-page left-label form cleanly at 320px, 720px, 781px, 782px, and 1440px without overflow', async ( {
		browser,
		requestUtils,
	} ) => {
		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Responsive Left Labels',
			content: SINGLE_PAGE_CONTENT,
			meta: { _pwforms_label_position: 'left' },
		} );

		await withAnonymousPage( browser, async ( anonPage ) => {
			for ( const [ width, height ] of [
				[ 320, 800 ],
				[ 720, 900 ],
				[ 781, 900 ],
				[ 782, 900 ],
				[ 1440, 1000 ],
			] ) {
				await anonPage.setViewportSize( { width, height } );
				await anonPage.goto( landing.link );
				await expect( anonPage.locator( '[data-pwforms-form]' ) ).toBeVisible();
				await assertNoHorizontalOverflow( anonPage );

				const { labelBox, controlBox } = await getFieldLabelAndControlBoxes( anonPage, 'Contact email' );
				if ( width <= 781 ) {
					expect( labelBox.y + labelBox.height ).toBeLessThanOrEqual( controlBox.y + 2 );
				} else {
					expect( labelBox.x + labelBox.width ).toBeLessThanOrEqual( controlBox.x + 2 );
				}
			}

			// Trigger validation errors at 320px and confirm reflow stays contained.
			await anonPage.setViewportSize( { width: 320, height: 800 } );
			await anonPage.getByRole( 'button', { name: 'Send form' } ).click();
			await expect( anonPage.getByLabel( 'Contact email' ) ).toHaveAttribute( 'aria-invalid', 'true' );
			await assertNoHorizontalOverflow( anonPage );
		} );
	} );

	test( 'top and inside label positions stay contained across narrow and wide viewports', async ( {
		browser,
		requestUtils,
	} ) => {
		const topFixture = await seedFormAndPage( requestUtils, {
			title: 'Top Label Form',
			content: SINGLE_PAGE_CONTENT,
			meta: { _pwforms_label_position: 'top' },
		} );
		const insideFixture = await seedFormAndPage( requestUtils, {
			title: 'Inside Label Form',
			content: SINGLE_PAGE_CONTENT,
			meta: { _pwforms_label_position: 'inside' },
		} );

		await withAnonymousPage( browser, async ( anonPage ) => {
			for ( const landing of [ topFixture.landing, insideFixture.landing ] ) {
				for ( const width of [ 320, 781, 1440 ] ) {
					await anonPage.setViewportSize( { width, height: 900 } );
					await anonPage.goto( landing.link );
					await assertNoHorizontalOverflow( anonPage );
				}
			}
		} );
	} );

	test( 'multi-page form navigates and submits without overflow at 320px', async ( {
		browser,
		requestUtils,
	} ) => {
		const { form, landing } = await seedFormAndPage( requestUtils, {
			title: 'Responsive Multi-Page',
			content: MULTI_PAGE_CONTENT,
		} );

		await withAnonymousPage( browser, async ( anonPage ) => {
			await anonPage.setViewportSize( { width: 320, height: 800 } );
			await anonPage.goto( landing.link );
			await assertNoHorizontalOverflow( anonPage );

			await anonPage.getByLabel( 'Full name' ).fill( 'Mobile Visitor' );
			await anonPage.getByRole( 'button', { name: 'Next' } ).click();
			const stepTwo = anonPage.locator( '.pwforms-page[data-page-index="1"]' );
			await expect( stepTwo ).toBeVisible();
			await assertNoHorizontalOverflow( anonPage );

			await anonPage.getByLabel( 'Project details' ).fill( 'Compact screen submission' );
			await stepTwo.getByRole( 'button', { name: 'Next' } ).click();
			await expect( anonPage.locator( '.pwforms-page[data-page-index="2"]' ) ).toBeVisible();
			await assertNoHorizontalOverflow( anonPage );

			await anonPage.getByRole( 'button', { name: 'Submit' } ).click();
			await expect( anonPage.locator( '[data-pwforms-message]' ) ).toBeVisible();
			await assertNoHorizontalOverflow( anonPage );
		} );

		const submissions = await getSubmissions( requestUtils );
		expect( submissions ).toHaveLength( 1 );
		expect( submissions[ 0 ].meta._pwforms_form_id ).toBe( form.id );
	} );

	test( 'renders Form Columns gap matching Core Columns, custom layout controls, label overrides, field-to-buttons vertical rhythm, and multi-button horizontal gap on frontend', async ( {
		browser,
		requestUtils,
	} ) => {
		const coreReferenceColumns =
			'<!-- wp:columns {"className":"core-reference-columns"} --><div class="wp-block-columns core-reference-columns">'
			+ '<!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph --><p>Ref A</p><!-- /wp:paragraph --></div><!-- /wp:column -->'
			+ '<!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph --><p>Ref B</p><!-- /wp:paragraph --></div><!-- /wp:column -->'
			+ '</div><!-- /wp:columns -->';

		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Form Columns And Button Spacing Frontend',
			meta: { _pwforms_label_position: 'left' },
			content: pageMarkup(
				[
					coreReferenceColumns,
					formColumnsMarkup(
						[
							{ blocks: [ fieldMarkup( 'textfield', { fieldKey: 'first_name', label: 'First name' } ) ] },
							{ blocks: [ fieldMarkup( 'textfield', { fieldKey: 'last_name', label: 'Last name' } ) ] },
						],
						{ pwformsLabelPosition: 'top', className: 'default-gap-columns' }
					),
					formColumnsMarkup(
						[
							{ attrs: { width: '30%' }, blocks: [ fieldMarkup( 'textfield', { fieldKey: 'city', label: 'City' } ) ] },
							{ attrs: { width: '70%' }, blocks: [ fieldMarkup( 'textfield', { fieldKey: 'country', label: 'Country' } ) ] },
						],
						{
							pwformsLabelPosition: 'inside',
							isStackedOnMobile: false,
							className: 'custom-gap-columns',
							style: { spacing: { blockGap: { left: '48px' } } },
						}
					),
					fieldMarkup( 'textfield', { fieldKey: 'email', label: 'Email', inputType: 'email' } ),
					fieldMarkup( 'textfield', { fieldKey: 'company', label: 'Company' } ),
					buttonsMarkup( [
						{ text: 'Reset', action: 'reset' },
						{ text: 'Submit', action: 'submit' },
					] ),
				],
				{ pageIndex: 0 }
			),
		} );

		await withAnonymousPage( browser, async ( anonPage ) => {
			await anonPage.setViewportSize( { width: 1280, height: 900 } );
			await anonPage.goto( landing.link );
			await assertNoHorizontalOverflow( anonPage );

			const metrics = await anonPage.evaluate( () => {
				const coreCols = document.querySelectorAll( '.core-reference-columns > .wp-block-column' );
				const defaultCols = document.querySelectorAll( '.default-gap-columns > .wp-block-column' );
				const customCols = document.querySelectorAll( '.custom-gap-columns > .wp-block-column' );
				const emailField = document.querySelector( 'input[name="email"]' ).closest( '.pwforms-field' );
				const emailLabel = emailField.querySelector( '.pwforms-field__label' );
				const emailControl = emailField.querySelector( '.pwforms-field__control' );
				const companyField = document.querySelector( 'input[name="company"]' ).closest( '.pwforms-field' );
				const buttonsWrap = document.querySelector( '.wp-block-buttons' );
				const [ resetBtn, submitBtn ] = buttonsWrap.querySelectorAll( '.wp-block-button' );
				const firstLabel = document.querySelector( 'input[name="first_name"]' ).closest( '.pwforms-field' ).querySelector( '.pwforms-field__label' );
				const firstControl = document.querySelector( 'input[name="first_name"]' );
				const lastControl = document.querySelector( 'input[name="last_name"]' );
				const cityField = document.querySelector( 'input[name="city"]' ).closest( '.pwforms-field' );
				const cityLabel = cityField.querySelector( '.pwforms-field__label' );
				const cityControl = document.querySelector( 'input[name="city"]' );

				const ref0 = coreCols[ 0 ].getBoundingClientRect();
				const ref1 = coreCols[ 1 ].getBoundingClientRect();
				const d0 = defaultCols[ 0 ].getBoundingClientRect();
				const d1 = defaultCols[ 1 ].getBoundingClientRect();
				const c0 = customCols[ 0 ].getBoundingClientRect();
				const c1 = customCols[ 1 ].getBoundingClientRect();
				const rBox = resetBtn.getBoundingClientRect();
				const sBox = submitBtn.getBoundingClientRect();
				const eBox = emailField.getBoundingClientRect();
				const coBox = companyField.getBoundingClientRect();
				const bBox = buttonsWrap.getBoundingClientRect();
				const flBox = firstLabel.getBoundingClientRect();
				const fcBox = firstControl.getBoundingClientRect();
				const lcBox = lastControl.getBoundingClientRect();
				const elBox = emailLabel.getBoundingClientRect();
				const ecBox = emailControl.getBoundingClientRect();

				return {
					coreColGap: ref1.left - ref0.right,
					defaultColGap: d1.left - d0.right,
					defaultControlGap: lcBox.left - fcBox.right,
					customColGap: c1.left - c0.right,
					customWidthRatio: c1.width / c0.width,
					leftBaselineApplied: elBox.right <= ecBox.left + 2,
					topOverrideApplied: flBox.bottom <= fcBox.top + 2,
					insideOverrideApplied:
						cityLabel.classList.contains( 'pwforms-field__label--screen-reader' ) &&
						cityControl.getAttribute( 'placeholder' ) === 'City',
					fieldToFieldGap: coBox.top - eBox.bottom,
					fieldToButtonsGap: bBox.top - coBox.bottom,
					firstButtonTopGap: rBox.top - coBox.bottom,
					buttonHorizontalGap: sBox.left - rBox.right,
				};
			} );

			expect( metrics.defaultColGap ).toBeGreaterThanOrEqual( 12 );
			expect( Math.abs( metrics.defaultColGap - metrics.coreColGap ) ).toBeLessThanOrEqual( 2 );
			expect( metrics.defaultControlGap ).toBeGreaterThanOrEqual( 12 );
			expect( Math.abs( metrics.customColGap - 48 ) ).toBeLessThanOrEqual( 2 );
			expect( metrics.customWidthRatio ).toBeGreaterThan( 1.8 );
			expect( metrics.leftBaselineApplied ).toBe( true );
			expect( metrics.topOverrideApplied ).toBe( true );
			expect( metrics.insideOverrideApplied ).toBe( true );
			expect( metrics.fieldToFieldGap ).toBeGreaterThanOrEqual( 12 );
			expect( Math.abs( metrics.fieldToButtonsGap - metrics.fieldToFieldGap ) ).toBeLessThanOrEqual( 2 );
			expect( metrics.firstButtonTopGap ).toBeGreaterThanOrEqual( metrics.fieldToFieldGap - 2 );
			expect( metrics.buttonHorizontalGap ).toBeGreaterThanOrEqual( 8 );

			// Below 782px, default Form Columns stack vertically while isStackedOnMobile=false stays side by side.
			await anonPage.setViewportSize( { width: 500, height: 900 } );
			await assertNoHorizontalOverflow( anonPage );
			const mobile = await anonPage.evaluate( () => {
				const defaultCols = document.querySelectorAll( '.default-gap-columns > .wp-block-column' );
				const customCols = document.querySelectorAll( '.custom-gap-columns > .wp-block-column' );
				return {
					defaultStacked: defaultCols[ 1 ].getBoundingClientRect().top >= defaultCols[ 0 ].getBoundingClientRect().bottom,
					customSideBySide: customCols[ 1 ].getBoundingClientRect().left >= customCols[ 0 ].getBoundingClientRect().right + 40,
				};
			} );
			expect( mobile.defaultStacked ).toBe( true );
			expect( mobile.customSideBySide ).toBe( true );
		} );
	} );
} );

test.describe( 'RTL locale layout, mirroring, and submission', () => {
	test( 'renders mirrored RTL layout without overflow and submits Arabic input across single and multi-page forms', async ( {
		browser,
		requestUtils,
	} ) => {
		const rtlSingle = await seedFormAndPage( requestUtils, {
			title: 'نموذج التواصل',
			content: [
				fieldMarkup( 'textfield', {
					fieldKey: 'arabic_name',
					label: 'الاسم الكامل',
					validationRules: [ validationRule( uuid( 4 ), 'required' ) ],
				} ),
				fieldMarkup( 'dropdown', {
					fieldKey: 'region',
					label: 'المنطقة',
					defaultValue: 'mena',
					options: [
						{ value: 'mena', label: 'الشرق الأوسط' },
						{ value: 'eu', label: 'أوروبا' },
					],
				} ),
				buttonsMarkup( [ { text: 'إرسال', action: 'submit' } ] ),
			].join( '' ),
			meta: { _pwforms_label_position: 'left' },
		} );
		const rtlMulti = await seedFormAndPage( requestUtils, {
			title: 'نموذج متعدد الصفحات',
			content: MULTI_PAGE_CONTENT,
		} );

		await setSiteLanguage( requestUtils, 'ar' );
		try {
			await withAnonymousPage( browser, async ( anonPage ) => {
				await anonPage.setViewportSize( { width: 1440, height: 900 } );
				await anonPage.goto( rtlSingle.landing.link );

				const dir = await anonPage.evaluate( () => ( {
					docDir: document.documentElement.getAttribute( 'dir' ),
					formDir: window.getComputedStyle( document.querySelector( '[data-pwforms-form]' ) ).direction,
				} ) );
				expect( dir.docDir ).toBe( 'rtl' );
				expect( dir.formDir ).toBe( 'rtl' );
				await assertNoHorizontalOverflow( anonPage );

				// In RTL desktop left-label mode, inline-start label sits to the right of its control.
				const { labelBox, controlBox } = await getFieldLabelAndControlBoxes( anonPage, 'الاسم الكامل' );
				expect( labelBox.x ).toBeGreaterThanOrEqual( controlBox.x + controlBox.width - 2 );

				// Narrow RTL stacks without overflow and completes Arabic submission.
				await anonPage.setViewportSize( { width: 320, height: 800 } );
				await assertNoHorizontalOverflow( anonPage );
				await anonPage.getByLabel( 'الاسم الكامل' ).fill( 'ليلى حسن' );
				await anonPage.getByRole( 'button', { name: 'إرسال' } ).click();
				await expect( anonPage.locator( '[data-pwforms-message]' ) ).toBeVisible();

				// Multi-page RTL navigation and submission.
				await anonPage.setViewportSize( { width: 1440, height: 900 } );
				await anonPage.goto( rtlMulti.landing.link );
				await assertNoHorizontalOverflow( anonPage );
				await anonPage.getByLabel( 'Full name' ).fill( 'أحمد علي' );
				await anonPage.getByRole( 'button', { name: 'Next' } ).click();
				await anonPage.getByLabel( 'Project details' ).fill( 'تفاصيل المشروع' );
				await anonPage.locator( '.pwforms-page[data-page-index="1"]' ).getByRole( 'button', { name: 'Next' } ).click();
				await anonPage.getByRole( 'button', { name: 'Submit' } ).click();
				await expect( anonPage.locator( '[data-pwforms-message]' ) ).toBeVisible();
			} );

			const submissions = await getSubmissions( requestUtils );
			expect( submissions ).toHaveLength( 2 );
			const singleSub = submissions.find( ( s ) => s.meta._pwforms_form_id === rtlSingle.form.id );
			const multiSub = submissions.find( ( s ) => s.meta._pwforms_form_id === rtlMulti.form.id );
			expect( singleSub.meta._pwforms_payload.arabic_name ).toBe( 'ليلى حسن' );
			expect( multiSub.meta._pwforms_payload.full_name ).toBe( 'أحمد علي' );
			expect( multiSub.meta._pwforms_payload.details ).toBe( 'تفاصيل المشروع' );
		} finally {
			await setSiteLanguage( requestUtils, '' );
		}
	} );

	test( 'form editor renders in RTL locale without horizontal overflow', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const form = await seedForm( requestUtils, { title: 'محرر النموذج', content: SINGLE_PAGE_CONTENT } );

		await setSiteLanguage( requestUtils, 'ar' );
		try {
			await admin.editPost( form.id );
			await waitForFormsEditorReady( page );

			const editorState = await page.evaluate( () => ( {
				dir: document.documentElement.getAttribute( 'dir' ),
				scrollWidth: document.documentElement.scrollWidth,
				clientWidth: document.documentElement.clientWidth,
			} ) );
			expect( editorState.dir ).toBe( 'rtl' );
			expect( editorState.scrollWidth ).toBeLessThanOrEqual( editorState.clientWidth );
		} finally {
			await setSiteLanguage( requestUtils, '' );
		}
	} );
} );

test.describe( 'Keyboard-only navigation and focus management', () => {
	test( 'visitor completes single-page form via keyboard only with focus on validation errors and completion status', async ( {
		browser,
		requestUtils,
	} ) => {
		const { form, landing } = await seedFormAndPage( requestUtils, {
			title: 'Keyboard Single Page',
			content: SINGLE_PAGE_CONTENT,
		} );

		await withAnonymousPage( browser, async ( anonPage ) => {
			await anonPage.goto( landing.link );

			const emailInput = anonPage.getByLabel( 'Contact email' );
			const submitButton = anonPage.getByRole( 'button', { name: 'Send form' } );

			// Enter on Submit triggers validation and moves focus to the assertive error summary.
			await submitButton.focus();
			await anonPage.keyboard.press( 'Enter' );
			const errorSummary = anonPage.locator( '.pwforms-form__validation-message' );
			await expect( errorSummary ).toBeVisible();
			await expect( errorSummary ).toBeFocused();
			await expect( emailInput ).toHaveAttribute( 'aria-invalid', 'true' );
			const describedBy = await emailInput.getAttribute( 'aria-describedby' );
			expect( describedBy ).toBeTruthy();
			await expect( anonPage.locator( `#${ describedBy }` ) ).toBeVisible();

			// Complete fields via keyboard: navigate to email, type email, Space checkbox, ArrowDown radio & select, Enter submit.
			await emailInput.focus();
			await anonPage.keyboard.type( 'keyboard@example.com' );

			const consent = anonPage.getByLabel( 'I agree to the terms' );
			expect( await pressTabUntil( anonPage, consent ) ).toBe( true );
			await anonPage.keyboard.press( 'Space' );
			await expect( consent ).toBeChecked();

			const starterRadio = anonPage.getByRole( 'radio', { name: 'Starter' } );
			expect( await pressTabUntil( anonPage, starterRadio ) ).toBe( true );
			await anonPage.keyboard.press( 'ArrowDown' );
			await expect( anonPage.getByRole( 'radio', { name: 'Pro' } ) ).toBeChecked();

			const countrySelect = anonPage.getByLabel( 'Country' );
			expect( await pressTabUntil( anonPage, countrySelect ) ).toBe( true );
			await anonPage.keyboard.press( 'ArrowDown' );

			expect( await pressTabUntil( anonPage, submitButton ) ).toBe( true );
			await anonPage.keyboard.press( 'Enter' );

			const statusMessage = anonPage.locator( '[data-pwforms-message]' );
			await expect( statusMessage ).toBeVisible();
			await expect( statusMessage ).toHaveAttribute( 'role', 'status' );
			await expect( statusMessage ).toBeFocused();
		} );

		const submissions = await getSubmissions( requestUtils );
		expect( submissions ).toHaveLength( 1 );
		expect( submissions[ 0 ].meta._pwforms_form_id ).toBe( form.id );
		expect( submissions[ 0 ].meta._pwforms_payload.contact_email ).toBe( 'keyboard@example.com' );
		expect( submissions[ 0 ].meta._pwforms_payload.plan ).toBe( 'pro' );
		expect( submissions[ 0 ].meta._pwforms_payload.consent ).toBe( 'yes' );
	} );

	test( 'visitor navigates multi-page form via keyboard with focus advancing into each active step', async ( {
		browser,
		requestUtils,
	} ) => {
		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Keyboard Multi Page',
			content: MULTI_PAGE_CONTENT,
		} );

		await withAnonymousPage( browser, async ( anonPage ) => {
			await anonPage.goto( landing.link );

			await anonPage.getByLabel( 'Full name' ).focus();
			await anonPage.keyboard.type( 'Keyboard Stepper' );
			await anonPage.keyboard.press( 'Tab' );
			await expect( anonPage.getByRole( 'button', { name: 'Next' } ) ).toBeFocused();
			await anonPage.keyboard.press( 'Enter' );

			const stepTwo = anonPage.locator( '.pwforms-page[data-page-index="1"]' );
			await expect( stepTwo ).toBeVisible();
			await expect( stepTwo.getByLabel( 'Project details' ) ).toBeFocused();

			await anonPage.keyboard.type( 'Entered via keyboard' );
			const stepTwoNext = stepTwo.getByRole( 'button', { name: 'Next' } );
			expect( await pressTabUntil( anonPage, stepTwoNext ) ).toBe( true );
			await anonPage.keyboard.press( 'Enter' );

			const stepThree = anonPage.locator( '.pwforms-page[data-page-index="2"]' );
			await expect( stepThree ).toBeVisible();
			await expect( stepThree.getByLabel( 'Priority' ) ).toBeFocused();

			// Navigate back via keyboard, then advance and submit via keyboard.
			const backButton = stepThree.getByRole( 'button', { name: 'Back' } );
			expect( await pressTabUntil( anonPage, backButton ) ).toBe( true );
			await anonPage.keyboard.press( 'Enter' );
			await expect( stepTwo ).toBeVisible();
			await expect( stepTwo.getByLabel( 'Project details' ) ).toBeFocused();

			await stepTwoNext.focus();
			await anonPage.keyboard.press( 'Enter' );
			await expect( stepThree ).toBeVisible();
			await stepThree.getByRole( 'button', { name: 'Submit' } ).focus();
			await anonPage.keyboard.press( 'Enter' );
			await expect( anonPage.locator( '[data-pwforms-message]' ) ).toBeFocused();
		} );
	} );

	test( 'editor modals trap focus and restore trigger focus on Escape', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const form = await seedForm( requestUtils, {
			title: 'Keyboard Modals Form',
			content:
				fieldMarkup( 'dropdown', {
					fieldKey: 'color',
					label: 'Color',
					options: [
						{ value: 'red', label: 'Red' },
						{ value: 'blue', label: 'Blue' },
					],
				} ) + buttonsMarkup(),
		} );

		await admin.editPost( form.id );
		await waitForFormsEditorReady( page );

		const assertModalKeyboardCycle = async ( openFn ) => {
			const { modal, trigger } = await openFn( page, editor );
			await page.keyboard.press( 'Tab' );
			expect( await modal.evaluate( ( el ) => el.contains( el.ownerDocument.activeElement ) ) ).toBe( true );
			await page.keyboard.press( 'Escape' );
			await expect( modal ).toBeHidden();
			await expect( trigger ).toBeFocused();
		};

		await assertModalKeyboardCycle( openSettingsModal );

		await editor.canvas.locator( '[data-type="pwforms/dropdown"]' ).click();
		await assertModalKeyboardCycle( openDropdownOptionsModal );
		await assertModalKeyboardCycle( openValidationModal );
	} );

	test( 'loads native ESM Script Module and binds dynamically inserted forms once without double submission', async ( {
		browser,
		requestUtils,
	} ) => {
		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Dynamic ESM Form',
			content:
				fieldMarkup( 'textfield', { fieldKey: 'visitor', label: 'Visitor' } ) +
				buttonsMarkup( [ { text: 'Send', action: 'submit' } ] ),
		} );

		await withAnonymousPage( browser, async ( anonPage ) => {
			await anonPage.goto( landing.link );
			await expect( anonPage.locator( 'script#wp-script-module-data-pwforms-frontend[type="application/json"]' ) ).toHaveCount( 1 );
			await expect( anonPage.locator( 'script[type="module"][src*="build/frontend/index.js"]' ) ).toHaveCount( 1 );

			// Dynamically inject a second form instance into the DOM after load (e.g., modal/popup).
			await anonPage.evaluate( () => {
				const original = document.querySelector( '[data-pwforms-form]' );
				const clone = original.cloneNode( true );
				delete clone.dataset.pwformsBound;
				clone.dataset.dynamicClone = 'true';
				const host = document.createElement( 'div' );
				host.id = 'pwforms-dynamic-host';
				host.appendChild( clone );
				document.body.appendChild( host );
			} );

			const dynamicForm = anonPage.locator( '[data-pwforms-form][data-dynamic-clone="true"]' );
			await expect( dynamicForm ).toBeVisible();

			let postCount = 0;
			anonPage.on( 'request', ( req ) => {
				if ( req.method() === 'POST' && /\/pwforms\/v1\/submissions/i.test( req.url() ) ) {
					postCount += 1;
				}
			} );

			await dynamicForm.getByLabel( 'Visitor' ).fill( 'Dynamic Ada' );
			await dynamicForm.getByRole( 'button', { name: 'Send' } ).click();
			await expect( dynamicForm.locator( '[data-pwforms-message]' ) ).toHaveClass( /is-success/ );
			expect( postCount ).toBe( 1 );
		} );

		const submissions = await getSubmissions( requestUtils, { status: 'publish' } );
		expect( submissions ).toHaveLength( 1 );
		expect( JSON.stringify( submissions[ 0 ] ) ).toContain( 'Dynamic Ada' );
	} );

	test( 'applies select chevron color token in LTR and RTL, busy vs disabled cursors, and block style supports', async ( {
		browser,
		requestUtils,
	} ) => {
		const { landing } = await seedFormAndPage( requestUtils, {
			title: 'Visual Styling Tokens',
			content: pageMarkup(
				[
					fieldMarkup( 'dropdown', {
						fieldKey: 'topic',
						label: 'Topic',
						className: 'custom-dropdown-class',
						style: { spacing: { margin: { top: '20px', bottom: '24px' } } },
						options: [
							{ value: 'a', label: 'Alpha' },
							{ value: 'b', label: 'Beta' },
						],
					} ),
					buttonsMarkup(
						[
							{ text: 'Back', action: 'previous' },
							{
								text: 'Send',
								action: 'submit',
								style: {
									color: { text: '#ffffff', background: '#112233' },
									spacing: { padding: { top: '12px', right: '26px', bottom: '12px', left: '26px' } },
									border: { color: '#445566', width: '2px', radius: '8px' },
								},
							},
						],
						{
							anchor: 'visual-actions',
							className: 'custom-buttons-wrap',
							layout: { type: 'flex', justifyContent: 'center' },
							style: { spacing: { blockGap: '28px', margin: { top: '16px', bottom: '18px' } } },
						}
					),
				],
				{ pageIndex: 0 }
			),
			embedAttrs: {
				align: 'wide',
				anchor: 'visual-form',
				className: 'custom-form-wrap',
				style: { spacing: { margin: { top: '30px', bottom: '32px' } } },
			},
		} );

		await withAnonymousPage( browser, async ( anonPage ) => {
			await anonPage.goto( landing.link );

			const checkChevronColors = async () =>
				anonPage.evaluate( () => {
					const form = document.querySelector( '[data-pwforms-form]' );
					const select = form.querySelector( 'select.pwforms-field__control' );
					form.style.setProperty( '--pwforms-control-color', 'rgb(12, 134, 56)' );
					const inherited = window.getComputedStyle( select ).backgroundImage;
					form.style.setProperty( '--pwforms-select-chevron-color', 'rgb(210, 30, 45)' );
					const overridden = window.getComputedStyle( select ).backgroundImage;
					const pos = window.getComputedStyle( select ).backgroundPosition;
					return { inherited, overridden, pos };
				} );

			const ltr = await checkChevronColors();
			expect( ltr.inherited ).toContain( 'rgb(12, 134, 56)' );
			expect( ltr.overridden ).toContain( 'rgb(210, 30, 45)' );

			// Busy submit button shows wait cursor while unavailable Previous button keeps not-allowed cursor.
			const cursors = await anonPage.evaluate( () => {
				const form = document.querySelector( '[data-pwforms-form]' );
				const prev = form.querySelector( 'button[data-pwforms-action="previous"]' );
				const submit = form.querySelector( 'button[data-pwforms-action="submit"]' );
				submit.disabled = true;
				submit.classList.add( 'is-busy' );
				const result = {
					prevDisabled: prev.disabled,
					prevCursor: window.getComputedStyle( prev ).cursor,
					busyCursor: window.getComputedStyle( submit ).cursor,
					formId: form.id,
					formMarginTop: window.getComputedStyle( form ).marginTop,
					fieldMarginTop: window.getComputedStyle( form.querySelector( '.custom-dropdown-class' ) ).marginTop,
					buttonsJustify: window.getComputedStyle( form.querySelector( '#visual-actions' ) ).justifyContent,
					buttonsGap: window.getComputedStyle( form.querySelector( '#visual-actions' ) ).columnGap,
					submitBg: window.getComputedStyle( submit ).backgroundColor,
					submitPaddingRight: window.getComputedStyle( submit ).paddingRight,
					submitBorderRadius: window.getComputedStyle( submit ).borderTopLeftRadius,
				};
				submit.disabled = false;
				submit.classList.remove( 'is-busy' );
				return result;
			} );

			expect( cursors.prevDisabled ).toBe( true );
			expect( cursors.prevCursor ).toBe( 'not-allowed' );
			expect( cursors.busyCursor ).toBe( 'wait' );
			expect( cursors.formId ).toBe( 'visual-form' );
			expect( cursors.formMarginTop ).toBe( '30px' );
			expect( cursors.fieldMarginTop ).toBe( '20px' );
			expect( cursors.buttonsJustify ).toBe( 'center' );
			expect( cursors.buttonsGap ).toBe( '28px' );
			expect( cursors.submitBg ).toBe( 'rgb(17, 34, 51)' );
			expect( cursors.submitPaddingRight ).toBe( '26px' );
			expect( cursors.submitBorderRadius ).toBe( '8px' );
		} );

		await setSiteLanguage( requestUtils, 'ar' );
		try {
			await withAnonymousPage( browser, async ( anonPage ) => {
				await anonPage.goto( landing.link );
				const rtl = await anonPage.evaluate( () => {
					const form = document.querySelector( '[data-pwforms-form]' );
					const select = form.querySelector( 'select.pwforms-field__control' );
					form.style.setProperty( '--pwforms-select-chevron-color', 'rgb(18, 99, 200)' );
					const style = window.getComputedStyle( select );
					return {
						dir: style.direction,
						bgImage: style.backgroundImage,
						bgPos: style.backgroundPosition,
					};
				} );
				expect( rtl.dir ).toBe( 'rtl' );
				expect( rtl.bgImage ).toContain( 'rgb(18, 99, 200)' );
				expect( rtl.bgPos ).toMatch( /^12px\b/ );
			} );
		} finally {
			await setSiteLanguage( requestUtils, '' );
		}
	} );
} );
