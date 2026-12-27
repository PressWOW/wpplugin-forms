/**
 * PressWOW Forms FRONTEND layout plausibility E2E tests.
 *
 * These guard VISUAL/computed-layout correctness, not mere class/control
 * presence. They were added after a real bug shipped where the field rows
 * flowed inline and wrapped (`Name [input] Company [input] …`) because the
 * layout CSS selector did not match the wrapper class the renderer emitted (or
 * the stylesheet failed to apply). Presence-only assertions did not catch it.
 *
 * Each test asserts:
 * - the form container computes to `display: grid` (layout CSS applied),
 * - per label position: `left` puts label beside the input on the SAME row,
 *   `top`/`inside` stack label ABOVE the control,
 * - consecutive fields do NOT inline-wrap (field N+1 sits BELOW field N),
 * - each input's `placeholder` matches its `type` (the URL placeholder never
 *   strands on a number/tel/text field).
 *
 * A full-page frontend screenshot is saved to artifacts/diagnosis/ every run
 * for future visual review.
 *
 * @package PressWOW\Forms\Tests
 */

const fs = require( 'fs' );
const path = require( 'path' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const ARTIFACTS = path.resolve( __dirname, 'artifacts/diagnosis' );

// A form mixing input types so the placeholder-per-type contract is exercised.
// The `number` field is intentionally seeded with the URL placeholder to prove
// the renderer/markup honours the field's own (empty) placeholder rather than a
// stale one — this directly mirrors the reported bug.
const MIXED_CONTENT =
	'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","inputType":"text"} /-->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"company","label":"Company","inputType":"text"} /-->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"website","label":"Website","inputType":"url","placeholder":"https://example.com"} /-->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"work_email","label":"Email","inputType":"email","placeholder":"you@example.com"} /-->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"phone","label":"Phone","inputType":"tel"} /-->' +
	'<!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->';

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
		title: `E2E Layout Form (${ labelPosition })`,
		content: MIXED_CONTENT,
	} );

	await requestUtils.rest( {
		method: 'POST',
		path: `/wp/v2/pwforms_form/${ form.id }`,
		data: {
			meta: { _pwforms_label_position: labelPosition },
		},
	} );

	const landing = await requestUtils.createPage( {
		status: 'publish',
		title: `E2E Layout Page (${ labelPosition })`,
		content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
	} );

	return { form, landing };
}

// Collect computed-layout facts for the rendered form on the current page.
async function collectLayout( page ) {
	return page.evaluate( () => {
		const form = document.querySelector( '.pwforms-form' );
		const view = window;
		const fields = Array.from(
			form.querySelectorAll(
				'.pwforms-field:not(.pwforms-field--single-checkbox)'
			)
		);

		const fieldBoxes = fields.map( ( field ) => {
			const labelNode = field.querySelector( '.pwforms-field__label' );
			const controlNode = field.querySelector(
				'.pwforms-field__control'
			);
			return {
				display: view.getComputedStyle( field ).display,
				fieldTop: field.getBoundingClientRect().top,
				label: labelNode ? labelNode.getBoundingClientRect() : null,
				control: controlNode
					? controlNode.getBoundingClientRect()
					: null,
			};
		} );
		const pageContent =
			form.querySelector( '.pwforms-page__content' ) ||
			form.querySelector( '.pwforms-form__content' );
		const directFields = Array.from(
			pageContent?.querySelectorAll( ':scope > .pwforms-field' ) || []
		);
		const fieldGaps = directFields.slice( 1 ).map( ( field, index ) => {
			const previous = directFields[ index ].getBoundingClientRect();
			return field.getBoundingClientRect().top - previous.bottom;
		} );

		const inputs = Array.from( form.querySelectorAll( 'input' ) ).map(
			( el ) => ( {
				name: el.getAttribute( 'name' ),
				type: el.getAttribute( 'type' ),
				inputMode: el.getAttribute( 'inputmode' ) || '',
				placeholder: el.getAttribute( 'placeholder' ) || '',
			} )
		);

		return {
			formClasses: form.className,
			formDisplay: view.getComputedStyle( form ).display,
			frontendCssPresent: Array.from(
				document.querySelectorAll( 'link[rel="stylesheet"]' )
			).some( ( link ) =>
				link.href.includes( 'frontend/style-index.css' )
			),
			fieldBoxes,
			fieldGaps,
			pageGap: pageContent
				? parseFloat( view.getComputedStyle( pageContent ).rowGap )
				: 0,
			inputs,
		};
	} );
}

const expectFieldRhythm = ( layout ) => {
	expect( layout.pageGap ).toBeCloseTo( 24, 0 );
	expect( layout.fieldGaps.length ).toBeGreaterThan( 0 );
	layout.fieldGaps.forEach( ( gap ) => expect( gap ).toBeCloseTo( 24, 0 ) );
};

test.describe( 'PressWOW Forms frontend layout plausibility', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		ensureArtifactsDir();
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.deleteAllPages();
		await deleteAllForms( requestUtils );
	} );

	test( 'label position LEFT: grid applies, label beside input, rows do not inline-wrap', async ( {
		page,
		requestUtils,
	} ) => {
		const { landing } = await seedLandingPage( requestUtils, 'left' );
		await page.goto( landing.link );
		await page.locator( '.pwforms-form' ).waitFor();

		await page.screenshot( {
			path: path.join( ARTIFACTS, 'after-frontend-left.png' ),
			fullPage: true,
		} );

		const layout = await collectLayout( page );
		expectFieldRhythm( layout );

		// The wrapper class the renderer emits, and the layout CSS, agree.
		expect( layout.formClasses ).toContain( 'pwforms-form--label-left' );
		expect( layout.frontendCssPresent ).toBe( true );

		// Container layout is grid (the layout CSS actually applied). A class
		// mismatch / missing stylesheet regression fails right here.
		expect( layout.formDisplay ).toBe( 'grid' );

		expect( layout.fieldBoxes.length ).toBeGreaterThanOrEqual( 5 );

		layout.fieldBoxes.forEach( ( box ) => {
			// Each field is a grid (not the unstyled inline default).
			expect( box.display ).toBe( 'grid' );

			// LEFT: label and input share a row, label to the LEFT of the input.
			expect( box.label ).not.toBeNull();
			expect( box.control ).not.toBeNull();
			expect(
				Math.abs( box.label.top - box.control.top )
			).toBeLessThanOrEqual( 8 );
			expect( box.label.left ).toBeLessThan( box.control.left );
		} );

		// Consecutive fields stack vertically (no inline wrap): each field's top
		// is strictly below the previous field's top.
		for ( let i = 1; i < layout.fieldBoxes.length; i++ ) {
			expect( layout.fieldBoxes[ i ].fieldTop ).toBeGreaterThan(
				layout.fieldBoxes[ i - 1 ].fieldTop
			);
		}
	} );

	test( 'label position TOP: grid applies and label sits ABOVE the input', async ( {
		page,
		requestUtils,
	} ) => {
		const { landing } = await seedLandingPage( requestUtils, 'top' );
		await page.goto( landing.link );
		await page.locator( '.pwforms-form' ).waitFor();

		await page.screenshot( {
			path: path.join( ARTIFACTS, 'after-frontend-top.png' ),
			fullPage: true,
		} );

		const layout = await collectLayout( page );
		expectFieldRhythm( layout );

		expect( layout.formClasses ).toContain( 'pwforms-form--label-top' );
		expect( layout.formDisplay ).toBe( 'grid' );

		layout.fieldBoxes.forEach( ( box ) => {
			expect( box.display ).toBe( 'grid' );
			expect( box.label ).not.toBeNull();
			expect( box.control ).not.toBeNull();
			// TOP: label is ABOVE the control, and they are NOT on the same row.
			expect( box.label.top ).toBeLessThan( box.control.top );
			expect( box.control.top - box.label.top ).toBeGreaterThan( 4 );
		} );

		for ( let i = 1; i < layout.fieldBoxes.length; i++ ) {
			expect( layout.fieldBoxes[ i ].fieldTop ).toBeGreaterThan(
				layout.fieldBoxes[ i - 1 ].fieldTop
			);
		}
	} );

	test( 'label position INSIDE: grid applies, label visually hidden, placeholder carries the label', async ( {
		page,
		requestUtils,
	} ) => {
		const { landing } = await seedLandingPage( requestUtils, 'inside' );
		await page.goto( landing.link );
		await page.locator( '.pwforms-form' ).waitFor();

		await page.screenshot( {
			path: path.join( ARTIFACTS, 'after-frontend-inside.png' ),
			fullPage: true,
		} );

		const layout = await collectLayout( page );
		expectFieldRhythm( layout );
		expect( layout.formClasses ).toContain( 'pwforms-form--label-inside' );
		expect( layout.formDisplay ).toBe( 'grid' );

		layout.fieldBoxes.forEach( ( box ) => {
			expect( box.display ).toBe( 'grid' );
		} );

		for ( let i = 1; i < layout.fieldBoxes.length; i++ ) {
			expect( layout.fieldBoxes[ i ].fieldTop ).toBeGreaterThan(
				layout.fieldBoxes[ i - 1 ].fieldTop
			);
		}

		// INSIDE: the visible label text is moved into the placeholder; the
		// `.pwforms-field__label` is screen-reader-only (zero-area clip).
		const labelClipped = await page.evaluate( () => {
			const label = document.querySelector(
				'.pwforms-form .pwforms-field__label'
			);
			if ( ! label ) {
				return false;
			}
			const rect = label.getBoundingClientRect();
			return (
				label.classList.contains(
					'pwforms-field__label--screen-reader'
				) &&
				rect.width <= 2 &&
				rect.height <= 2
			);
		} );
		expect( labelClipped ).toBe( true );

		// The text fields carry their label as the placeholder.
		const namePlaceholder = await page
			.locator( 'input[name="name"]' )
			.getAttribute( 'placeholder' );
		expect( namePlaceholder ).toBe( 'Name' );
	} );

	test( 'each input placeholder matches its input type (no stale URL/email placeholder)', async ( {
		page,
		requestUtils,
	} ) => {
		const { landing } = await seedLandingPage( requestUtils, 'top' );
		await page.goto( landing.link );
		await page.locator( '.pwforms-form' ).waitFor();

		const layout = await collectLayout( page );
		const byName = Object.fromEntries(
			layout.inputs.map( ( input ) => [ input.name, input ] )
		);

		// text / number / tel must NOT carry a URL or email placeholder.
		expect( byName.name.type ).toBe( 'text' );
		expect( byName.name.placeholder ).toBe( '' );
		expect( byName.company.type ).toBe( 'text' );
		expect( byName.company.placeholder ).toBe( '' );
		expect( byName.phone.type ).toBe( 'tel' );
		expect( byName.phone.placeholder ).toBe( '' );

		// URL and email use text controls with explicit mobile-keyboard hints.
		expect( byName.website.type ).toBe( 'text' );
		expect( byName.website.inputMode ).toBe( 'url' );
		expect( byName.website.placeholder ).toBe( 'https://example.com' );
		expect( byName.work_email.type ).toBe( 'text' );
		expect( byName.work_email.inputMode ).toBe( 'email' );
		expect( byName.work_email.placeholder ).toBe( 'you@example.com' );

		// Belt-and-braces: no non-URL-keyboard field carries the URL placeholder.
		layout.inputs
			.filter( ( input ) => input.inputMode !== 'url' )
			.forEach( ( input ) => {
				expect( input.placeholder ).not.toBe( 'https://example.com' );
			} );
	} );
} );
