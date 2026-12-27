/**
 * PressWOW Forms VISUAL POLISH plausibility E2E tests.
 *
 * These guard the polish baseline shipped after a visual-QA sweep found real
 * rendering defects (inside-mode hidden choice labels, raw fieldset boxing,
 * native validation bubbles, hairline success messages, a clashing pill submit
 * button, a too-wide label gutter). They assert COMPUTED style/behaviour — not
 * mere class presence — so a regression fails here, and they save AFTER
 * screenshots to artifacts/polish/ for human review.
 *
 * The form mirrors the QA-sweep comprehensive form (every field type incl.
 * choice groups + select + submit).
 *
 * @package PressWOW\Forms\Tests
 */

const fs = require( 'fs' );
const path = require( 'path' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const ARTIFACTS = path.resolve( __dirname, 'artifacts/polish' );

// Every field type, mirroring the QA-sweep form. The dropdown intentionally
// carries NO placeholder so the renderer's generic prompt is exercised.
const FULL_CONTENT =
	'<!-- wp:pwforms/textfield {"fieldKey":"text","label":"Text","inputType":"text"} /-->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email","placeholder":"you@example.com","validationRules":[{"id":"00000000-0000-4000-8000-000000000001","type":"required","parameters":{},"messageMode":"default","message":""}]} /-->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"number","label":"Number","inputType":"number"} /-->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"phone","label":"Phone","inputType":"tel"} /-->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"url","label":"URL","inputType":"url","placeholder":"https://example.com"} /-->' +
	'<!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /-->' +
	'<!-- wp:pwforms/single-checkbox {"fieldKey":"consent","label":"I agree to the terms","value":"yes"} /-->' +
	'<!-- wp:pwforms/multiple-checkboxes {"fieldKey":"topics","label":"Topics","options":[{"value":"one","label":"Option One"},{"value":"two","label":"Option Two"},{"value":"three","label":"Option Three"}]} /-->' +
	'<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","options":[{"value":"basic","label":"Basic"},{"value":"pro","label":"Pro"},{"value":"team","label":"Team"}]} /-->' +
	'<!-- wp:pwforms/dropdown {"fieldKey":"country","label":"Country","options":[{"value":"ch","label":"Switzerland"},{"value":"de","label":"Germany"}]} /-->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"your_name","label":"Your name","inputType":"text","validationRules":[{"id":"00000000-0000-4000-8000-000000000002","type":"required","parameters":{},"messageMode":"default","message":""}]} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Submit","action":"submit"} /--><!-- wp:pwforms/button {"text":"Reset","action":"reset"} /--><!-- /wp:pwforms/buttons -->';

function ensureArtifactsDir() {
	fs.mkdirSync( ARTIFACTS, { recursive: true } );
}

async function deleteAllForms( requestUtils ) {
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

async function seedLandingPage( requestUtils, labelPosition ) {
	const form = await requestUtils.createRecord( 'pwforms_form', {
		status: 'publish',
		title: `E2E Polish Form (${ labelPosition })`,
		content: FULL_CONTENT,
	} );

	await requestUtils.rest( {
		method: 'POST',
		path: `/wp/v2/pwforms_form/${ form.id }`,
		data: {
			meta: {
				_pwforms_label_position: labelPosition,
				_pwforms_recipient_email: 'editor@example.org',
			},
		},
	} );

	const landing = await requestUtils.createPage( {
		status: 'publish',
		title: `E2E Polish Page (${ labelPosition })`,
		content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
	} );

	return { form, landing };
}

// Helper: computed style of the first node matching `selector` inside the form.
function computed( page, selector, prop ) {
	return page.evaluate(
		( [ sel, p ] ) => {
			const node = document.querySelector( `.pwforms-form ${ sel }` );
			if ( ! node ) {
				return null;
			}
			return window.getComputedStyle( node )[ p ];
		},
		[ selector, prop ]
	);
}

test.describe( 'PressWOW Forms frontend polish', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		ensureArtifactsDir();
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.deleteAllPages();
		await deleteAllForms( requestUtils );
	} );

	for ( const labelPosition of [ 'left', 'top', 'inside' ] ) {
		test( `label ${ labelPosition }: full form renders polished and is screenshotted`, async ( {
			page,
			requestUtils,
		} ) => {
			const { landing } = await seedLandingPage(
				requestUtils,
				labelPosition
			);
			await page.goto( landing.link );
			await page.locator( '.pwforms-form' ).waitFor();

			await page.screenshot( {
				path: path.join(
					ARTIFACTS,
					`frontend-label-${ labelPosition }.png`
				),
				fullPage: true,
			} );

			// Defect A — INSIDE mode keeps choice-group + select labels VISIBLE.
			if ( labelPosition === 'inside' ) {
				const visibility = await page.evaluate( () => {
					const isVisible = ( node ) => {
						if ( ! node ) {
							return false;
						}
						const rect = node.getBoundingClientRect();
						const style = window.getComputedStyle( node );
						return (
							rect.width > 2 &&
							rect.height > 2 &&
							style.visibility !== 'hidden' &&
							style.display !== 'none' &&
							! node.classList.contains(
								'pwforms-field__label--screen-reader'
							)
						);
					};
					const legends = Array.from(
						document.querySelectorAll(
							'.pwforms-form fieldset > .pwforms-field__label'
						)
					);
					const selectLabel = document.querySelector(
						'.pwforms-form .pwforms-field--dropdown > .pwforms-field__label'
					);
					// The text field, by contrast, IS screen-reader hidden.
					const textLabel = document.querySelector(
						'.pwforms-form .pwforms-field--textfield .pwforms-field__label'
					);
					return {
						legendsVisible:
							legends.length >= 2 && legends.every( isVisible ),
						selectVisible: isVisible( selectLabel ),
						textHidden:
							!! textLabel &&
							textLabel.classList.contains(
								'pwforms-field__label--screen-reader'
							),
					};
				} );
				expect( visibility.legendsVisible ).toBe( true );
				expect( visibility.selectVisible ).toBe( true );
				expect( visibility.textHidden ).toBe( true );

				// And the text field uses placeholder-as-label.
				expect(
					await page
						.locator( 'input[name="text"]' )
						.getAttribute( 'placeholder' )
				).toBe( 'Text' );
				// The select prompt is not a duplicate of its visible label.
				const promptText = await page
					.locator( 'select[name="country"] option[value=""]' )
					.textContent();
				expect( ( promptText || '' ).trim() ).not.toBe( 'Country' );
			}

			// Defect B — choice-group fieldset uses the plugin's box in top/inside
			// modes (border + token padding, no browser artifact). In LEFT mode the
			// box is intentionally dropped (W-C 12b): the legend joins the label
			// column aligned with text-field labels, so the group reads as plain
			// label+control rows rather than a boxed island. Assert per-mode.
			const groupBorder = await computed(
				page,
				'.pwforms-field--radio-buttons',
				'borderTopWidth'
			);
			const groupPadding = await computed(
				page,
				'.pwforms-field--radio-buttons',
				'paddingTop'
			);
			if ( labelPosition === 'left' ) {
				expect( groupBorder ).toBe( '0px' );
				expect( parseFloat( groupPadding ) ).toBe( 0 );
				// The legend sits in the label column, aligned (within 1px) with
				// the text-field labels above/below it.
				const legendLeft = await page.evaluate( () => {
					const n = document.querySelector(
						'.pwforms-form .pwforms-field--radio-buttons > .pwforms-field__label'
					);
					return n ? n.getBoundingClientRect().left : null;
				} );
				const textLabelLeft = await page.evaluate( () => {
					const n = document.querySelector(
						'.pwforms-form .pwforms-field--textfield .pwforms-field__label'
					);
					return n ? n.getBoundingClientRect().left : null;
				} );
				expect( legendLeft ).not.toBeNull();
				expect( textLabelLeft ).not.toBeNull();
				expect(
					Math.abs( legendLeft - textLabelLeft )
				).toBeLessThanOrEqual( 1 );
			} else {
				expect( groupBorder ).not.toBe( '0px' );
				// Browser-default fieldset padding is 0.35em ~ wildly different from
				// our token; assert a real, non-trivial token padding is applied.
				expect( parseFloat( groupPadding ) ).toBeGreaterThan( 4 );
			}

		} );
	}

	test( 'validation: empty required shows the plugin styled error (no native bubble) and screenshots', async ( {
		page,
		requestUtils,
	} ) => {
		const { landing } = await seedLandingPage( requestUtils, 'top' );
		await page.goto( landing.link );
		await page.locator( '.pwforms-form' ).waitFor();

		// The form opts out of native validation.
		await expect( page.locator( '.pwforms-form' ) ).toHaveAttribute(
			'novalidate',
			''
		);

		// Submit empty: the two required fields (email, your_name) must error.
		await page.getByRole( 'button', { name: 'Submit' } ).click();

		const emailError = page.locator( '[data-pwforms-error-for="email"]' );
		await expect( emailError ).toBeVisible();
		await expect( emailError ).not.toHaveText( '' );

		const emailInput = page.locator( 'input[name="email"]' );
		await expect( emailInput ).toHaveAttribute( 'aria-invalid', 'true' );

		// The summary above Form Buttons is populated, styled, and focused.
		const summary = page.locator( '[data-pwforms-validation-message]' );
		await expect( summary ).toBeFocused();
		await expect( summary ).not.toHaveText( '' );
		await expect( summary ).toHaveClass( /is-error/ );

		// Defect D — invalid control has the error-token border. The border
		// transitions over ~120ms, so poll until it settles on the error token
		// (#d63638 == rgb(214, 54, 56)) rather than reading a mid-animation frame.
		await expect
			.poll( () =>
				emailInput.evaluate(
					( node ) => window.getComputedStyle( node ).borderTopColor
				)
			)
			.toBe( 'rgb(214, 54, 56)' );

		// No native bubble appeared (the styled error is the only feedback).
		await page.screenshot( {
			path: path.join( ARTIFACTS, 'validation-errors.png' ),
			fullPage: true,
		} );

		// Defect C — an invalid EMAIL FORMAT also routes through the styled error.
		await emailInput.fill( 'not-an-email' );
		await page.getByRole( 'button', { name: 'Submit' } ).click();
		await expect( emailError ).toBeVisible();
		await expect( emailError ).not.toHaveText( '' );
	} );

	test( 'success message renders as a finished card (padding + background), then screenshots', async ( {
		page,
		context,
		requestUtils,
	} ) => {
		// With no redirect configured, ordinary completion shows the inline card.
		const { landing } = await seedLandingPage( requestUtils, 'top' );

		await requestUtils.rest( {
			method: 'POST',
			path: '/pwforms-test/v1/reset-rate-limit',
		} );
		await context.clearCookies();

		await page.goto( landing.link );
		await page.locator( '.pwforms-form' ).waitFor();
		await page.locator( 'input[name="email"]' ).fill( 'visitor@example.org' );
		await page.locator( 'input[name="your_name"]' ).fill( 'Visitor' );
		await page.getByRole( 'button', { name: 'Submit' } ).click();

		const message = page.locator( '[data-pwforms-message]' );
		await expect( message ).toContainText(
			'Thanks. Your submission was sent.'
		);
		await expect( message ).toHaveClass( /is-success/ );
		await expect( message ).toHaveAttribute( 'role', 'status' );

		// Defect E — the success region is a card: real padding and a background,
		// distinct from the error styling (success-token border color).
		const card = await message.evaluate( ( node ) => {
			const style = window.getComputedStyle( node );
			return {
				paddingTop: parseFloat( style.paddingTop ),
				background: style.backgroundColor,
				borderColor: style.borderTopColor,
			};
		} );
		expect( card.paddingTop ).toBeGreaterThan( 0 );
		// A non-transparent background (#edf7ed) — not a bare rule.
		expect( card.background ).not.toBe( 'rgba(0, 0, 0, 0)' );
		// Success border is the success token (#008a20 == rgb(0,138,32)), NOT the
		// error token — proving success and error treatments are distinct.
		expect( card.borderColor ).toBe( 'rgb(0, 138, 32)' );

		await page.screenshot( {
			path: path.join( ARTIFACTS, 'success-message.png' ),
			fullPage: true,
		} );
	} );

	test( 'label-left: all controls align on one column edge (tidy two-column form)', async ( {
		page,
		requestUtils,
	} ) => {
		const { landing } = await seedLandingPage( requestUtils, 'left' );
		await page.goto( landing.link );
		await page.locator( '.pwforms-form' ).waitFor();

		// W-F: the defining trait of a tidy two-column form is that EVERY control
		// starts on the same vertical edge regardless of its label's length. The
		// label column is a single fixed track (`--pwforms-label-col`), so the
		// control column's left edge is identical across rows of different label
		// widths.
		const lefts = await page.evaluate( () => {
			const controls = Array.from(
				document.querySelectorAll(
					'.pwforms-form--label-left .pwforms-field--textfield .pwforms-field__control, ' +
						'.pwforms-form--label-left .pwforms-field--textarea .pwforms-field__control, ' +
						'.pwforms-form--label-left .pwforms-field--dropdown .pwforms-field__control'
				)
			);
			return controls.map( ( c ) =>
				Math.round( c.getBoundingClientRect().left )
			);
		} );
		expect( lefts.length ).toBeGreaterThanOrEqual( 3 );
		const first = lefts[ 0 ];
		// Every control's left edge matches the first within 1px.
		for ( const left of lefts ) {
			expect( Math.abs( left - first ) ).toBeLessThanOrEqual( 1 );
		}

		// And the gutter is sensible: the control column starts within a
		// reasonable distance of a short label, never stranding it.
		const gap = await page.evaluate( () => {
			const field = document.querySelector(
				'.pwforms-form--label-left .pwforms-field--textfield'
			);
			const label = field.querySelector( '.pwforms-field__label' );
			const control = field.querySelector( '.pwforms-field__control' );
			return (
				control.getBoundingClientRect().left -
				label.getBoundingClientRect().left
			);
		} );
		// The label column + gap ≈ 11rem + 1.5rem = 12.5rem (200px). Bound it so a
		// runaway gutter still fails.
		expect( gap ).toBeGreaterThan( 0 );
		expect( gap ).toBeLessThan( 260 );
	} );

	test( 'W-F baseline: control min-height, styled select, and accent focus ring', async ( {
		page,
		requestUtils,
	} ) => {
		const { landing } = await seedLandingPage( requestUtils, 'top' );
		await page.goto( landing.link );
		await page.locator( '.pwforms-form' ).waitFor();

		// Controls have a real, comfortable min-height (not the browser default).
		const minHeight = await computed(
			page,
			'.pwforms-field--textfield .pwforms-field__control',
			'minHeight'
		);
		expect( parseFloat( minHeight ) ).toBeGreaterThanOrEqual( 40 );

		// Textarea has its own, larger min-height.
		const textareaMin = await computed(
			page,
			'textarea.pwforms-field__control',
			'minHeight'
		);
		expect( parseFloat( textareaMin ) ).toBeGreaterThan(
			parseFloat( minHeight )
		);

		for ( const selector of [
			'.pwforms-field--textfield .pwforms-field__control',
			'textarea.pwforms-field__control',
			'select.pwforms-field__control',
		] ) {
			expect(
				await computed( page, selector, 'backgroundColor' )
			).toBe( 'rgb(255, 255, 255)' );
			expect( await computed( page, selector, 'color' ) ).toBe(
				'rgb(0, 0, 0)'
			);
		}

		// The <select> is custom-styled: native appearance removed and a chevron
		// affordance drawn (either a background image on the select or the masked
		// pseudo-element on the dropdown field).
		const selectStyling = await page.evaluate( () => {
			const select = document.querySelector(
				'.pwforms-form select.pwforms-field__control'
			);
			const field = select.closest( '.pwforms-field--dropdown' );
			const selectStyle = window.getComputedStyle( select );
			const afterBg = field
				? window.getComputedStyle( field, '::after' ).maskImage ||
				  window.getComputedStyle( field, '::after' ).webkitMaskImage
				: 'none';
			return {
				appearance:
					selectStyle.appearance || selectStyle.webkitAppearance,
				selectBg: selectStyle.backgroundImage,
				afterMask: afterBg,
				padInlineEnd: parseFloat( selectStyle.paddingRight ),
			};
		} );
		expect( selectStyling.appearance ).toBe( 'none' );
		// A chevron is present: either a background-image on the select OR a mask
		// on the ::after pseudo-element.
		const hasChevron =
			( selectStyling.selectBg && selectStyling.selectBg !== 'none' ) ||
			( selectStyling.afterMask && selectStyling.afterMask !== 'none' );
		expect( hasChevron ).toBe( true );
		// Room is reserved on the inline-end so text never collides with it.
		expect( selectStyling.padInlineEnd ).toBeGreaterThan( 24 );

		// Checkbox/radio carry the accent color.
		const accentColor = await computed(
			page,
			'.pwforms-field--radio-buttons input[type="radio"]',
			'accentColor'
		);
		// Default accent (#2563eb) resolves to a real color, not `auto`.
		expect( accentColor ).not.toBe( 'auto' );

	} );

	test( 'W-F: ordinary theme selectors style labels, controls, and buttons', async ( {
		page,
		requestUtils,
	} ) => {
		const { landing } = await seedLandingPage( requestUtils, 'top' );
		await page.goto( landing.link );
		await page.locator( '.pwforms-form' ).waitFor();

		// These are ordinary theme selectors, with no PressWOW-specific classes.
		await page.addStyleTag( {
			content: `
				label, legend { color: rgb(17, 34, 51); font-weight: 800; }
				input, textarea, select { border-radius: 19px; }
				.wp-element-button { background: rgb(91, 33, 182); border-radius: 23px; color: rgb(255, 255, 255); }
			`,
		} );

		expect(
			await computed(
				page,
				'.pwforms-field--textfield .pwforms-field__label',
				'color'
			)
		).toBe( 'rgb(17, 34, 51)' );
		expect(
			await computed(
				page,
				'.pwforms-field--textfield .pwforms-field__control',
				'borderTopLeftRadius'
			)
		).toBe( '19px' );
		expect(
			await computed(
				page,
				'.pwforms-submit__button',
				'backgroundColor'
			)
		).toBe( 'rgb(91, 33, 182)' );
		expect(
			await computed(
				page,
				'.pwforms-submit__button',
				'borderTopLeftRadius'
			)
		).toBe( '23px' );

		// Plugin fallback tokens remain available for controls and choices.
		await page.addStyleTag( {
			content:
				'.pwforms-form{--pwforms-accent:#ff0000;--pwforms-control-min-height:3.5rem}',
		} );
		const accentColor = await computed(
			page,
			'.pwforms-field--radio-buttons input[type="radio"]',
			'accentColor'
		);
		expect( accentColor ).toBe( 'rgb(255, 0, 0)' );

		const minHeight = await computed(
			page,
			'.pwforms-field--textfield .pwforms-field__control',
			'minHeight'
		);
		// 3.5rem == 56px
		expect( parseFloat( minHeight ) ).toBe( 56 );
	} );
} );

test.describe( 'PressWOW Forms editor polish', () => {
	async function waitForFormsEditorReady( page ) {
		await page.waitForFunction(
			() =>
				window.wp?.blocks?.getBlockType( 'pwforms/textfield' ) &&
				window.wp?.blocks?.getBlockType(
					'pwforms/multiple-checkboxes'
				) &&
				window.wp?.blocks?.getBlockType( 'pwforms/radio-buttons' ) &&
				window.wp?.blocks?.getBlockType( 'pwforms/dropdown' ) &&
				window.wp?.data?.select( 'core/editor' )
		);
	}

	async function seedEditorCanvas( page, labelPosition ) {
		await page.evaluate( ( position ) => {
			const { createBlock } = window.wp.blocks;
			const blockEditor = window.wp.data.dispatch( 'core/block-editor' );
			window.wp.data.dispatch( 'core/editor' ).editPost( {
				meta: { _pwforms_label_position: position },
			} );
			blockEditor.resetBlocks( [
				createBlock( 'pwforms/textfield', {
					fieldKey: 'text',
					label: 'Text',
				} ),
				createBlock( 'pwforms/textfield', {
					fieldKey: 'email',
					label: 'Email',
					inputType: 'email',
				} ),
				createBlock( 'pwforms/textarea', {
					fieldKey: 'message',
					label: 'Message',
				} ),
				createBlock( 'pwforms/single-checkbox', {
					fieldKey: 'consent',
					label: 'I agree to the terms',
				} ),
				createBlock( 'pwforms/multiple-checkboxes', {
					fieldKey: 'topics',
					label: 'Topics',
					options: [
						{ value: 'one', label: 'Option One' },
						{ value: 'two', label: 'Option Two' },
						{ value: 'three', label: 'Option Three' },
					],
				} ),
				createBlock( 'pwforms/radio-buttons', {
					fieldKey: 'plan',
					label: 'Plan',
					options: [
						{ value: 'basic', label: 'Basic' },
						{ value: 'pro', label: 'Pro' },
						{ value: 'team', label: 'Team' },
					],
				} ),
				createBlock( 'pwforms/dropdown', {
					fieldKey: 'country',
					label: 'Country',
					options: [ { value: 'ch', label: 'Switzerland' } ],
				} ),
				createBlock( 'pwforms/buttons', {}, [
					createBlock( 'pwforms/button', {
						text: 'Submit',
						action: 'submit',
					} ),
				] ),
			] );
		}, labelPosition );
	}

	test.beforeEach( async ( { requestUtils } ) => {
		ensureArtifactsDir();
		await requestUtils.activatePlugin( 'presswow-forms' );
		await deleteAllForms( requestUtils );
	} );

	for ( const labelPosition of [ 'left', 'inside' ] ) {
		test( `editor canvas (${ labelPosition }): choice groups boxed like the front end, screenshotted`, async ( {
			admin,
			editor,
			page,
		} ) => {
			await admin.createNewPost( {
				postType: 'pwforms_form',
				title: `E2E Editor Polish (${ labelPosition })`,
			} );
			await waitForFormsEditorReady( page );
			await seedEditorCanvas( page, labelPosition );

			// Wait for the choice-group fieldset preview to render in-canvas (the
			// editor canvas lives in an iframe — use the editor fixture's canvas).
			const radioFieldset = editor.canvas
				.locator( '.pwforms-field--radio-buttons' )
				.first();
			await radioFieldset.waitFor();

			await page.screenshot( {
				path: path.join(
					ARTIFACTS,
					`editor-${
						labelPosition === 'inside'
							? 'label-inside'
							: 'every-field'
					}.png`
				),
			} );

			// Editor/frontend parity: in inside mode the canvas fieldset carries a
			// real border (the token box). In LEFT mode the box is dropped (W-C
			// 12b) so the legend can align in the label column, exactly mirroring
			// the front end — so assert per-mode.
			const borderWidth = await radioFieldset.evaluate(
				( node ) => window.getComputedStyle( node ).borderTopWidth
			);
			if ( labelPosition === 'inside' ) {
				expect( parseFloat( borderWidth ) ).toBeGreaterThan( 0 );
			} else {
				expect( parseFloat( borderWidth ) ).toBe( 0 );
			}

			// Defect A parity: the choice-group legend is VISIBLE in inside mode.
			const legend = editor.canvas
				.locator(
					'.pwforms-field--radio-buttons .pwforms-field__label'
				)
				.first();
			await expect( legend ).toBeVisible();
			const legendVisible = await legend.evaluate(
				( node ) =>
					! node.classList.contains(
						'pwforms-field__label--screen-reader'
					) &&
					node.getBoundingClientRect().width > 2 &&
					node.getBoundingClientRect().height > 2
			);
			expect( legendVisible ).toBe( true );
		} );
	}
} );
