/**
 * PressWOW Forms per-embed LABEL-POSITION override FRONTEND E2E test (WX-3 fix).
 *
 * Regression guard for a real shipped bug: an embed block overriding the form's
 * label position from "top" to "left" was applied in the Gutenberg editor
 * PREVIEW but NOT on the published FRONTEND page — visitors saw the form's
 * default (labels on top) instead of the overridden side layout.
 *
 * This proves the override now reaches the front end VISUALLY (computed layout),
 * not merely as a class string:
 *
 *   1. A published form whose own label position is "top".
 *   2. A page embedding that form WITH `overrideLabelPosition:true,
 *      labelPosition:"left"` authored straight into the embed block attributes
 *      (the trusted saved post content).
 *   3. A sibling page embedding the SAME form WITHOUT any override → it must keep
 *      inheriting the form default "top" (no regression).
 *
 * On the override page the rendered form must carry `--label-left` AND each field
 * must compute to a side-by-side row (label LEFT of the control, same row). On the
 * inheriting page it must carry `--label-top` and stack the label ABOVE.
 *
 * Screenshot: tests/e2e/artifacts/fix2/label-override-frontend.png.
 *
 * @package
 */

const fs = require( 'fs' );
const path = require( 'path' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const ARTIFACTS = path.resolve( __dirname, 'artifacts/fix2' );
const OVERRIDE_EMBED_ID = '81000000-0000-4000-8000-000000000001';
const INHERIT_EMBED_ID = '81000000-0000-4000-8000-000000000002';

// A couple of text fields so the row geometry (label beside vs. above control)
// is unambiguous. The form's OWN default is set to "top" via meta below.
const FORM_CONTENT =
	'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","inputType":"text"} /-->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"company","label":"Company","inputType":"text"} /-->' +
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
				label: labelNode ? labelNode.getBoundingClientRect() : null,
				control: controlNode
					? controlNode.getBoundingClientRect()
					: null,
			};
		} );

		return {
			formClasses: form.className,
			formDisplay: view.getComputedStyle( form ).display,
			fieldBoxes,
		};
	} );
}

test.describe( 'PressWOW Forms per-embed label-position override (frontend)', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		ensureArtifactsDir();
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.deleteAllPages();
		await deleteAllForms( requestUtils );
	} );

	test( 'embed override LEFT reaches the FRONTEND; a sibling without override inherits the form default TOP', async ( {
		page,
		requestUtils,
	} ) => {
		// A published form whose OWN label position is "top".
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Label Override Form',
			content: FORM_CONTENT,
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: { meta: { _pwforms_label_position: 'top' } },
		} );

		// Override page: the embed overrides label position to "left".
		const overridePage = await requestUtils.createPage( {
			status: 'publish',
			title: 'Label Override Page',
			content: `<!-- wp:pwforms/form {"formId":${ form.id },"embedId":"${ OVERRIDE_EMBED_ID }","overrideLabelPosition":true,"labelPosition":"left"} /-->`,
		} );

		// Inherit page: same form, NO override → keeps the form default "top".
		const inheritPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'Label Inherit Page',
			content: `<!-- wp:pwforms/form {"formId":${ form.id },"embedId":"${ INHERIT_EMBED_ID }"} /-->`,
		} );

		/* ---- Override page: must compute the LEFT (side-by-side) layout ---- */
		await page.goto( overridePage.link );
		await page.locator( '.pwforms-form' ).waitFor();

		await page.screenshot( {
			path: path.join( ARTIFACTS, 'label-override-frontend.png' ),
			fullPage: true,
		} );

		const overrideLayout = await collectLayout( page );

		// The rendered class reflects the OVERRIDE, not the form default.
		expect( overrideLayout.formClasses ).toContain(
			'pwforms-form--label-left'
		);
		expect( overrideLayout.formClasses ).not.toContain(
			'pwforms-form--label-top'
		);
		expect( overrideLayout.formDisplay ).toBe( 'grid' );
		expect( overrideLayout.fieldBoxes.length ).toBeGreaterThanOrEqual( 2 );

		// VISUAL proof: each field's label sits on the SAME row as, and to the
		// LEFT of, its control (the side layout). This is the assertion that
		// would have FAILED before the fix, when the frontend kept "top".
		overrideLayout.fieldBoxes.forEach( ( box ) => {
			expect( box.label ).not.toBeNull();
			expect( box.control ).not.toBeNull();
			expect(
				Math.abs( box.label.top - box.control.top )
			).toBeLessThanOrEqual( 8 );
			expect( box.label.left ).toBeLessThan( box.control.left );
		} );

		/* ---- Inherit page: must keep the form default TOP (no regression) ---- */
		await page.goto( inheritPage.link );
		await page.locator( '.pwforms-form' ).waitFor();

		const inheritLayout = await collectLayout( page );
		expect( inheritLayout.formClasses ).toContain(
			'pwforms-form--label-top'
		);
		expect( inheritLayout.formClasses ).not.toContain(
			'pwforms-form--label-left'
		);

		// VISUAL proof of inheritance: label stacks ABOVE the control.
		inheritLayout.fieldBoxes.forEach( ( box ) => {
			expect( box.label ).not.toBeNull();
			expect( box.control ).not.toBeNull();
			expect( box.label.top ).toBeLessThan( box.control.top );
			expect( box.control.top - box.label.top ).toBeGreaterThan( 4 );
		} );

		test.info().annotations.push( {
			type: 'wx-3-label-override',
			description:
				'Override page rendered LEFT (side-by-side) on the frontend; sibling without override inherited the form default TOP.',
		} );
	} );
} );
