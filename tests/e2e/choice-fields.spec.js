/**
 * PressWOW Forms CHOICE-FIELD E2E tests (W-C points 12b, 13).
 *
 * Functional + VISUAL proof that, on the FRONTEND:
 *   - choice-group legends follow the form label position — in `left` mode they
 *     sit in the label column beside the options (aligned with text-field
 *     labels), and in `top` mode they stack above the options;
 *   - a dropdown with `showPlaceholder` off renders NO leading prompt option
 *     while a default value still pre-selects a real option.
 *
 * Screenshots are saved to artifacts/w-c/ for human review:
 *   - choice-groups-label-left.png
 *   - choice-groups-label-top.png
 *
 * @package PressWOW\Forms\Tests
 */

const fs = require( 'fs' );
const path = require( 'path' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const ARTIFACTS = path.resolve( __dirname, 'artifacts/w-c' );

// A form with a text field (to establish the label column), a checkbox group,
// a radio group, and a dropdown whose placeholder is OFF but with a default —
// proving placeholder and default are decoupled (point 13).
const CONTENT =
	'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Your name","inputType":"text"} /-->' +
	'<!-- wp:pwforms/multiple-checkboxes {"fieldKey":"topics","label":"Topics","options":[{"value":"one","label":"Option One"},{"value":"two","label":"Option Two"},{"value":"three","label":"Option Three"}]} /-->' +
	'<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","defaultValue":"pro","options":[{"value":"basic","label":"Basic"},{"value":"pro","label":"Pro"}]} /-->' +
	'<!-- wp:pwforms/dropdown {"fieldKey":"country","label":"Country","showPlaceholder":false,"defaultValue":"de","options":[{"value":"ch","label":"Switzerland"},{"value":"de","label":"Germany"}]} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Submit","action":"submit"} /--><!-- /wp:pwforms/buttons -->';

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
		title: `E2E Choice Form (${ labelPosition })`,
		content: CONTENT,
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
		title: `E2E Choice Page (${ labelPosition })`,
		content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
	} );

	return { form, landing };
}

// Left edge (viewport-relative) of the first node matching the selector.
function boxLeft( page, selector ) {
	return page.evaluate( ( sel ) => {
		const node = document.querySelector( `.pwforms-form ${ sel }` );
		return node ? node.getBoundingClientRect().left : null;
	}, selector );
}

test.describe( 'PressWOW Forms choice fields (W-C)', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		ensureArtifactsDir();
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.deleteAllPages();
		await deleteAllForms( requestUtils );
	} );

	test( 'label LEFT: choice-group legends align in the label column like text labels (12b)', async ( {
		page,
		requestUtils,
	} ) => {
		const { landing } = await seedLandingPage( requestUtils, 'left' );
		// A wide viewport so the left-label two-column grid is active (>781px).
		await page.setViewportSize( { width: 1100, height: 1000 } );
		await page.goto( landing.link );
		await page.locator( '.pwforms-form' ).waitFor();

		await page.screenshot( {
			path: path.join( ARTIFACTS, 'choice-groups-label-left.png' ),
			fullPage: true,
		} );

		// The form root carries the left label-position class.
		await expect(
			page.locator( '.pwforms-form.pwforms-form--label-left' )
		).toBeVisible();

		// The options wrapper exists inside each choice group.
		await expect(
			page.locator(
				'.pwforms-field--radio-buttons > .pwforms-field__choices'
			)
		).toBeVisible();

		// ALIGNMENT: the text-field label, the checkbox-group legend and the
		// radio-group legend all share (within 1px) the same left edge — they
		// sit in the same label column.
		const textLabelLeft = await boxLeft(
			page,
			'.pwforms-field--textfield .pwforms-field__label'
		);
		const checkboxLegendLeft = await boxLeft(
			page,
			'.pwforms-field--multiple-checkboxes > .pwforms-field__label'
		);
		const radioLegendLeft = await boxLeft(
			page,
			'.pwforms-field--radio-buttons > .pwforms-field__label'
		);

		expect( textLabelLeft ).not.toBeNull();
		expect( checkboxLegendLeft ).not.toBeNull();
		expect( radioLegendLeft ).not.toBeNull();
		expect( Math.abs( checkboxLegendLeft - textLabelLeft ) ).toBeLessThanOrEqual( 1 );
		expect( Math.abs( radioLegendLeft - textLabelLeft ) ).toBeLessThanOrEqual( 1 );

		// The options sit to the RIGHT of the legend (they are in the control
		// column, not stacked under the legend).
		const choicesLeft = await boxLeft(
			page,
			'.pwforms-field--radio-buttons > .pwforms-field__choices'
		);
		expect( choicesLeft ).toBeGreaterThan( radioLegendLeft + 10 );

		// Point 13: the dropdown with showPlaceholder OFF has no empty prompt
		// option, but the default pre-selects Germany.
		const dropdown = page.locator(
			'.pwforms-field--dropdown select'
		);
		await expect(
			dropdown.locator( 'option[value=""]' )
		).toHaveCount( 0 );
		await expect( dropdown ).toHaveValue( 'de' );
	} );

	test( 'label TOP: choice-group legends stack above their options (12b)', async ( {
		page,
		requestUtils,
	} ) => {
		const { landing } = await seedLandingPage( requestUtils, 'top' );
		await page.setViewportSize( { width: 1100, height: 1000 } );
		await page.goto( landing.link );
		await page.locator( '.pwforms-form' ).waitFor();

		await page.screenshot( {
			path: path.join( ARTIFACTS, 'choice-groups-label-top.png' ),
			fullPage: true,
		} );

		await expect(
			page.locator( '.pwforms-form.pwforms-form--label-top' )
		).toBeVisible();

		// In top mode the legend sits ABOVE the options: the legend's bottom is
		// at or above the options wrapper's top, and they share the left edge.
		const geometry = await page.evaluate( () => {
			const legend = document.querySelector(
				'.pwforms-form .pwforms-field--radio-buttons > .pwforms-field__label'
			);
			const choices = document.querySelector(
				'.pwforms-form .pwforms-field--radio-buttons > .pwforms-field__choices'
			);
			if ( ! legend || ! choices ) {
				return null;
			}
			const l = legend.getBoundingClientRect();
			const c = choices.getBoundingClientRect();
			return {
				legendBottom: l.bottom,
				choicesTop: c.top,
				legendLeft: l.left,
				choicesLeft: c.left,
			};
		} );

		expect( geometry ).not.toBeNull();
		// Stacked: options begin at or below the legend bottom.
		expect( geometry.choicesTop ).toBeGreaterThanOrEqual(
			geometry.legendBottom - 1
		);
		// Same column (not offset to the right as in left mode).
		expect(
			Math.abs( geometry.choicesLeft - geometry.legendLeft )
		).toBeLessThanOrEqual( 1 );
	} );
} );
