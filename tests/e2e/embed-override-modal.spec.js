/**
 * PressWOW Forms per-embed override MODAL E2E (refactor).
 *
 * Proves the override editing UI after the modal refactor, end to end:
 *
 *   1. A published form with a non-default label position ("inside") so the seed
 *      is observably different from the bare default.
 *   2. A host page embeds the form. The embed's Form inspector panel has no
 *      duplicate edit action and shows an "Override form settings" button.
 *      (Screenshot: panel.png.)
 *   3. Clicking the button opens a master-detail modal — the same chrome as the
 *      form settings modal. Enabling "Override form default" SEEDS the control
 *      from the FORM'S current value ("inside"), not a blank default; the author
 *      changes it to "top". (Screenshot: modal.png, showing the toggle on + the
 *      seeded/edited field.)
 *   4. Closing the modal + reloading the editor persists the block attributes
 *      (overrideLabelPosition:true, labelPosition:'top').
 *
 * Screenshots: tests/e2e/artifacts/embed-modal/{panel.png, modal.png}.
 *
 * @package
 */

const path = require( 'path' );
const fs = require( 'fs' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const ARTIFACTS = path.join( __dirname, 'artifacts', 'embed-modal' );
const SECTION_NAMES = [ 'General', 'Actions', 'Confirmation' ];
fs.mkdirSync( ARTIFACTS, { recursive: true } );

async function deleteExistingForms( requestUtils ) {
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

async function waitForFormEmbedReady( page ) {
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/form' ) &&
			window.wp?.data?.select( 'core/block-editor' )
	);
}

function embedAttributes( page ) {
	return page.evaluate( () => {
		const block = window.wp.data
			.select( 'core/block-editor' )
			.getBlocks()
			.find( ( candidate ) => candidate.name === 'pwforms/form' );
		return block ? block.attributes : null;
	} );
}

async function selectFormEmbedBlock( page ) {
	await page.evaluate( () => {
		const formEmbed = window.wp.data
			.select( 'core/block-editor' )
			.getBlocks()
			.find( ( block ) => 'pwforms/form' === block.name );
		window.wp.data
			.dispatch( 'core/block-editor' )
			.selectBlock( formEmbed.clientId );
	} );
}

async function openOverrideModal( page, editor ) {
	await selectFormEmbedBlock( page );
	await editor.openDocumentSettingsSidebar();
	const trigger = page.getByRole( 'button', {
		name: 'Override form settings',
		exact: true,
	} );
	await expect( trigger ).toBeVisible();
	await trigger.click();
	const modal = page.locator( '.pwforms-embed-overrides-modal' );
	await expect( modal ).toBeVisible();
	return modal;
}

async function sectionLogicalStartRecord( modal ) {
	return modal
		.locator( 'fieldset.preferences-modal__section' )
		.evaluate( ( fieldset ) => {
			const selectors = {
				fieldset: null,
				legend: 'legend.preferences-modal__section-legend',
				title: '.preferences-modal__section-title',
				description: '.preferences-modal__section-description',
				content: '.preferences-modal__section-content',
			};
			const direction = window.getComputedStyle( fieldset ).direction;
			const starts = Object.fromEntries(
				Object.entries( selectors ).map( ( [ name, selector ] ) => {
					const element = selector
						? fieldset.querySelector( selector )
						: fieldset;
					const box = element.getBoundingClientRect();
					return [ name, 'rtl' === direction ? box.right : box.left ];
				} )
			);
			const values = Object.values( starts );
			return {
				direction,
				starts,
				spread: Math.max( ...values ) - Math.min( ...values ),
			};
		} );
}

async function expectSectionLogicalStartsToAlign( modal ) {
	const record = await sectionLogicalStartRecord( modal );
	expect( record.spread ).toBeLessThanOrEqual( 1 );
	return record;
}

async function createOverrideAlignmentFixture( {
	admin,
	editor,
	page,
	requestUtils,
} ) {
	const form = await requestUtils.rest( {
		method: 'POST',
		path: '/wp/v2/pwforms_form',
		data: {
			title: 'Override alignment form',
			status: 'publish',
			content:
				'<!-- wp:pwforms/textfield {"label":"Email","inputType":"email"} /-->',
		},
	} );

	await admin.createNewPost( { title: 'Override alignment host' } );
	await waitForFormEmbedReady( page );
	await editor.insertBlock( {
		name: 'pwforms/form',
		attributes: { formId: form.id },
	} );
	await editor.openDocumentSettingsSidebar();
}

test.describe( 'PressWOW Forms embed override modal (refactor)', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await deleteExistingForms( requestUtils );
		await requestUtils.deleteAllPages();
	} );

	test( 'Form panel opens a seeded override modal; the seed comes from the form value', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		// A form whose label position is "inside" — set via the form's REST meta so
		// the seed is observably different from the "left" default.
		const form = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/pwforms_form',
			data: {
				title: 'Override Modal Form',
				status: 'publish',
				content:
					'<!-- wp:pwforms/textfield {"label":"Renamed email","inputType":"email","fieldKey":"legacy-email"} /-->' +
					'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->',
			},
		} );
		const formId = form.id;

		// Set the form's label position to "inside" so the override seed is
		// observably different from the bare "left" default (separate POST, as the
		// create endpoint does not accept a `meta` write).
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ formId }`,
			data: { meta: { _pwforms_label_position: 'inside' } },
		} );

		await admin.createNewPost( { title: 'Override Modal Host' } );
		await waitForFormEmbedReady( page );
		await editor.insertBlock( {
			name: 'pwforms/form',
			attributes: { formId },
		} );

		await editor.openDocumentSettingsSidebar();

		/* ---- The simplified Form panel ---- */
		// Edit actions are absent from the sidebar; settings remain available.
		await expect(
			page.locator( 'a', { hasText: 'Edit in new tab' } )
		).toHaveCount( 0 );
		await expect(
			page.locator( 'button', { hasText: 'Edit this form' } )
		).toHaveCount( 0 );
		const overrideButton = page
			.locator( 'button', { hasText: 'Override form settings' } )
			.first();
		await expect( overrideButton ).toBeVisible();

		// Screenshot of the simplified Form panel.
		const panel = page
			.locator( '.pwforms-settings-panel, .components-panel__body' )
			.filter( { has: overrideButton } )
			.first();
		const panelTarget = ( await panel.count() )
			? panel
			: page.locator( '.interface-interface-skeleton__sidebar' );
		await panelTarget.screenshot( {
			path: path.join( ARTIFACTS, 'panel.png' ),
		} );

		/* ---- Open the override modal ---- */
		await overrideButton.click();
		const modal = page.locator( '.pwforms-embed-overrides-modal' );
		await expect( modal ).toBeVisible();

		// General is active first. Enable its override: it SEEDS
		// from the form's current value ("inside").
		const labelToggle = modal.getByRole( 'checkbox', {
			name: 'Override form default',
		} );
		await labelToggle.click();

		// The seeded segmented control shows "In field" (= 'inside') selected, not
		// the bare "left" default — proving the override seeds from the form value.
		const inFieldOption = modal.getByRole( 'radio', { name: 'In field' } );
		await expect( inFieldOption ).toBeChecked();

		await modal.getByRole( 'tab', { name: 'Actions' } ).click();
		const replyTo = modal.getByRole( 'combobox', {
			name: 'Reply-To field',
		} );
		await expect(
			replyTo.locator( 'option[value="legacy-email"]' )
		).toHaveText( 'Renamed email' );
		await modal.getByRole( 'tab', { name: 'General' } ).click();

		// Change the override to "Top".
		await modal.getByRole( 'radio', { name: 'Top' } ).click();

		// Screenshot of the override modal: toggle on + seeded/edited field.
		await modal.screenshot( { path: path.join( ARTIFACTS, 'modal.png' ) } );

		// Block attributes now carry the override + the chosen value.
		const afterEdit = await embedAttributes( page );
		expect( afterEdit.overrideLabelPosition ).toBe( true );
		expect( afterEdit.labelPosition ).toBe( 'top' );

		// Close the modal cleanly.
		await modal.getByRole( 'button', { name: 'Close' } ).click();
		await expect( modal ).toHaveCount( 0 );

		/* ---- Persistence: save + reload ---- */
		await editor.saveDraft();
		await page.reload();
		await waitForFormEmbedReady( page );

		const afterReload = await embedAttributes( page );
		expect( afterReload.overrideLabelPosition ).toBe( true );
		expect( afterReload.labelPosition ).toBe( 'top' );

		test.info().annotations.push( {
			type: 'embed-override-modal',
			description:
				'Panel dropped "Edit in new tab"; "Override form settings" opens a modal; label override seeded from form "inside", set to "top", persisted on reload.',
		} );
	} );

	test( 'aligns every section intro with its content across desktop, narrow, and RTL layouts', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await createOverrideAlignmentFixture( {
			admin,
			editor,
			page,
			requestUtils,
		} );

		const records = {};
		for ( const state of [
			{ width: 1440, height: 1000, direction: 'ltr' },
			{ width: 782, height: 900, direction: 'ltr' },
			{ width: 781, height: 900, direction: 'ltr' },
			{ width: 320, height: 800, direction: 'ltr' },
			{ width: 320, height: 800, direction: 'rtl' },
		] ) {
			await page.setViewportSize( {
				width: state.width,
				height: state.height,
			} );
			if ( 'rtl' === state.direction ) {
				await page.evaluate( () => {
					window.wp.i18n.setLocaleData(
						{ 'text direction\u0004ltr': [ 'rtl' ] },
						'default'
					);
					document.documentElement.dir = 'rtl';
					document.body.classList.add( 'rtl' );
				} );
			}

			const modal = await openOverrideModal( page, editor );
			const stateKey = `${ state.width }x${ state.height }-${ state.direction }`;
			records[ stateKey ] = {};
			if ( state.width >= 782 ) {
				for ( const name of SECTION_NAMES ) {
					await modal.getByRole( 'tab', { name } ).click();
					records[ stateKey ][ name ] =
						await expectSectionLogicalStartsToAlign( modal );
				}
			} else {
				for ( const name of SECTION_NAMES ) {
					const category = modal.getByRole( 'button', {
						name,
						exact: true,
					} );
					await category.click();
					records[ stateKey ][ name ] =
						await expectSectionLogicalStartsToAlign( modal );
					await modal
						.getByRole( 'button', { name: 'Back', exact: true } )
						.click();
				}
			}

			await modal.getByRole( 'button', { name: 'Close' } ).click();
			await expect( modal ).toBeHidden();
		}

		test.info().annotations.push( {
			type: 'embed-override-alignment',
			description: JSON.stringify( records ),
		} );
	} );
} );
