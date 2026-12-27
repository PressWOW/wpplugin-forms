/**
 * Shared Form settings modal parity.
 *
 * Proves that the form editor and the Form Block render the same modal shell,
 * sections, geometry, and responsive navigation. The embed adds only its
 * disabled-by-default override controls.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const DESKTOP_VIEWPORT = { width: 1440, height: 1000 };
const NARROW_VIEWPORT = { width: 781, height: 900 };
const SECTION_NAMES = [ 'General', 'Actions', 'Confirmation' ];
const BASE_MODAL_CLASSES = [
	'has-size-large',
	'preferences-modal',
	'pwforms-preferences-modal',
	'pwforms-settings-modal',
];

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

async function waitForEditor( page, blockName ) {
	await page.waitForFunction(
		( name ) =>
			window.wp?.blocks?.getBlockType( name ) &&
			window.wp?.data?.select( 'core/editor' ) &&
			window.wp?.data?.select( 'core/block-editor' ),
		blockName
	);
}

async function waitForSettingsLayout( modal, layout ) {
	if ( layout === 'narrow' ) {
		await expect(
			modal.locator( '.pwforms-settings-modal__navigator' )
		).toBeVisible();
		await expect(
			modal.locator( '.pwforms-settings-modal__category' )
		).toHaveCount( SECTION_NAMES.length );
		return;
	}

	await expect(
		modal.locator( '.pwforms-settings-modal__layout' )
	).toBeVisible();
}

async function openFormSettingsModal( page, editor, layout = 'desktop' ) {
	await editor.openDocumentSettingsSidebar();
	const trigger = page.getByRole( 'button', {
		name: 'Form settings',
		exact: true,
	} );
	await expect( trigger ).toBeVisible();
	await trigger.click();

	const modal = page.locator(
		'.components-modal__frame.pwforms-settings-modal'
	);
	await expect( modal ).toBeVisible();
	await waitForSettingsLayout( modal, layout );
	return modal;
}

async function openEmbedSettingsModal( page, editor, layout = 'desktop' ) {
	await editor.openDocumentSettingsSidebar();
	const trigger = page.getByRole( 'button', {
		name: 'Override form settings',
		exact: true,
	} );
	await expect( trigger ).toBeVisible();
	await trigger.click();

	const modal = page.locator(
		'.components-modal__frame.pwforms-embed-overrides-modal'
	);
	await expect( modal ).toBeVisible();
	await expect(
		modal.locator( '.pwforms-embed-overrides-modal__loading' )
	).toHaveCount( 0 );
	await waitForSettingsLayout( modal, layout );
	return modal;
}

async function closeModal( modal ) {
	await modal.getByRole( 'button', { name: 'Close', exact: true } ).click();
	await expect( modal ).toHaveCount( 0 );
}

async function collectSettingsTriggerFacts( trigger ) {
	return trigger.evaluate( ( element ) => {
		const box = element.getBoundingClientRect();
		const style =
			element.ownerDocument.defaultView.getComputedStyle( element );

		return {
			classes: Array.from( element.classList ).sort(),
			width: box.width,
			height: box.height,
			boxShadow: style.boxShadow,
			backgroundColor: style.backgroundColor,
			color: style.color,
			padding: style.padding,
			ariaHasPopup: element.getAttribute( 'aria-haspopup' ),
		};
	} );
}

async function collectDesktopFacts( modal ) {
	return modal.evaluate( ( element ) => {
		const rect = ( selector ) => {
			const box = element
				.querySelector( selector )
				.getBoundingClientRect();
			return {
				x: box.x,
				y: box.y,
				width: box.width,
				height: box.height,
			};
		};
		const frame = element.getBoundingClientRect();
		const tabs = Array.from( element.querySelectorAll( '[role="tab"]' ) );

		return {
			classes: Array.from( element.classList ).sort(),
			frame: {
				x: frame.x,
				y: frame.y,
				width: frame.width,
				height: frame.height,
			},
			title:
				element.querySelector( '.components-modal__header-heading' )
					?.textContent || '',
			tabs: tabs.map( ( tab ) => tab.textContent.trim() ),
			navigation: rect( '.preferences__tabs-tablist' ),
			activeTab: {
				height: tabs[ 0 ].getBoundingClientRect().height,
			},
			detail: rect( '.pwforms-settings-modal__detail' ),
			overflowsHorizontally: element.scrollWidth > element.clientWidth,
		};
	} );
}

async function collectNarrowFacts( modal ) {
	return modal.evaluate( ( element ) => ( {
		classes: Array.from( element.classList ).sort(),
		title:
			element.querySelector( '.components-modal__header-heading' )
				?.textContent || '',
		categories: Array.from(
			element.querySelectorAll(
				'.pwforms-settings-modal__category'
			)
		).map( ( category ) => category.textContent.trim() ),
		hasTablist: !! element.querySelector( '[role="tablist"]' ),
		overflowsHorizontally: element.scrollWidth > element.clientWidth,
	} ) );
}

async function embedOverrideFlags( page ) {
	return page.evaluate( () => {
		const block = window.wp.data
			.select( 'core/block-editor' )
			.getBlocks()
			.find( ( candidate ) => candidate.name === 'pwforms/form' );

		return {
			overrideLabelPosition:
				block?.attributes.overrideLabelPosition ?? false,
			overrideActions: block?.attributes.overrideActions ?? false,
			overrideRedirect: block?.attributes.overrideRedirect ?? false,
		};
	} );
}

async function expectInactiveOverride( modal, label ) {
	const toggle = modal.getByRole( 'checkbox', { name: label, exact: true } );
	await expect( toggle ).not.toBeChecked();

	const inherited = modal.locator( '.pwforms-embed-overrides__inherited' );
	await expect( inherited ).toHaveCount( 1 );
	await expect( inherited ).toHaveAttribute( 'aria-disabled', 'true' );
	await expect( inherited ).toHaveAttribute( 'inert', '' );
}

function normalizedEmbedClasses( classes ) {
	return classes.filter(
		( className ) => className !== 'pwforms-embed-overrides-modal'
	);
}

test.describe( 'PressWOW Forms shared settings modal parity', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await deleteExistingForms( requestUtils );
		await requestUtils.deleteAllPages();
	} );

	test( 'uses one modal contract with disabled embed overrides', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/pwforms_form',
			data: {
				title: 'Shared Modal Parity Form',
				status: 'publish',
				content:
					'<!-- wp:pwforms/textfield {"label":"Email","inputType":"email"} /-->' +
					'<!-- wp:pwforms/buttons -->' +
					'<!-- wp:pwforms/button {"text":"Send","action":"submit"} /-->' +
					'<!-- /wp:pwforms/buttons -->',
			},
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: { meta: { _pwforms_label_position: 'inside' } },
		} );

		await page.setViewportSize( DESKTOP_VIEWPORT );
		await page.goto( `/wp-admin/post.php?post=${ form.id }&action=edit` );
		await waitForEditor( page, 'pwforms/textfield' );
		await editor.openDocumentSettingsSidebar();
		const formTriggerFacts = await collectSettingsTriggerFacts(
			page.getByRole( 'button', { name: 'Form settings', exact: true } )
		);

		const formModal = await openFormSettingsModal( page, editor );
		const formDesktop = await collectDesktopFacts( formModal );
		await closeModal( formModal );

		await page.setViewportSize( NARROW_VIEWPORT );
		const formNarrowModal = await openFormSettingsModal(
			page,
			editor,
			'narrow'
		);
		const formNarrow = await collectNarrowFacts( formNarrowModal );
		await closeModal( formNarrowModal );

		await page.setViewportSize( DESKTOP_VIEWPORT );
		await admin.createNewPost( { title: 'Shared Modal Parity Host' } );
		await waitForEditor( page, 'pwforms/form' );
		await editor.insertBlock( {
			name: 'pwforms/form',
			attributes: { formId: form.id },
		} );

		expect( await embedOverrideFlags( page ) ).toEqual( {
			overrideLabelPosition: false,
			overrideActions: false,
			overrideRedirect: false,
		} );
		await editor.openDocumentSettingsSidebar();
		const embedTriggerFacts = await collectSettingsTriggerFacts(
			page.getByRole( 'button', {
				name: 'Override form settings',
				exact: true,
			} )
		);

		const embedModal = await openEmbedSettingsModal( page, editor );
		const embedDesktop = await collectDesktopFacts( embedModal );

		await expectInactiveOverride( embedModal, 'Override form default' );
		await embedModal
			.getByRole( 'tab', { name: 'Actions', exact: true } )
			.click();
		await expectInactiveOverride( embedModal, 'Override form default' );
		await embedModal
			.getByRole( 'tab', { name: 'Confirmation', exact: true } )
			.click();
		await expectInactiveOverride( embedModal, 'Override form default' );

		await embedModal
			.getByRole( 'tab', { name: 'General', exact: true } )
			.click();
		await embedModal
			.getByRole( 'checkbox', {
				name: 'Override form default',
				exact: true,
			} )
			.click();
		await expect(
			embedModal.getByRole( 'radio', {
				name: 'In field',
				exact: true,
			} )
		).toBeChecked();
		expect( await embedOverrideFlags( page ) ).toEqual( {
			overrideLabelPosition: true,
			overrideActions: false,
			overrideRedirect: false,
		} );
		await closeModal( embedModal );

		await page.setViewportSize( NARROW_VIEWPORT );
		const embedNarrowModal = await openEmbedSettingsModal(
			page,
			editor,
			'narrow'
		);
		const embedNarrow = await collectNarrowFacts( embedNarrowModal );
		await closeModal( embedNarrowModal );

		expect( formDesktop.title ).toBe( 'Form settings' );
		expect( embedDesktop.title ).toBe( 'Form settings' );
		expect( formDesktop.tabs ).toEqual( SECTION_NAMES );
		expect( embedDesktop.tabs ).toEqual( SECTION_NAMES );
		expect( formDesktop.classes ).toEqual(
			expect.arrayContaining( BASE_MODAL_CLASSES )
		);
		expect( embedDesktop.classes ).toEqual(
			expect.arrayContaining( BASE_MODAL_CLASSES )
		);
		expect( normalizedEmbedClasses( embedDesktop.classes ) ).toEqual(
			formDesktop.classes
		);
		expect( formTriggerFacts.classes ).toContain(
			'pwforms-settings-panel__toggle'
		);
		expect( embedTriggerFacts.classes ).toEqual(
			expect.arrayContaining( [
				'pwforms-embed-overrides__open',
				'pwforms-settings-panel__toggle',
			] )
		);
		expect( embedTriggerFacts.classes ).not.toContain( 'is-secondary' );
		expect( embedTriggerFacts.width ).toBeCloseTo(
			formTriggerFacts.width,
			0
		);
		expect( embedTriggerFacts.height ).toBeCloseTo(
			formTriggerFacts.height,
			0
		);
		expect( embedTriggerFacts.boxShadow ).toBe(
			formTriggerFacts.boxShadow
		);
		expect( embedTriggerFacts.backgroundColor ).toBe(
			formTriggerFacts.backgroundColor
		);
		expect( embedTriggerFacts.color ).toBe( formTriggerFacts.color );
		expect( embedTriggerFacts.padding ).toBe( formTriggerFacts.padding );
		expect( embedTriggerFacts.ariaHasPopup ).toBe( 'dialog' );

		expect( formDesktop.frame.width ).toBeCloseTo( 750, 0 );
		expect( formDesktop.frame.height ).toBeCloseTo( 700, 0 );
		for ( const property of [ 'x', 'y', 'width', 'height' ] ) {
			expect( embedDesktop.frame[ property ] ).toBeCloseTo(
				formDesktop.frame[ property ],
				0
			);
		}
		expect( embedDesktop.navigation.width ).toBeCloseTo(
			formDesktop.navigation.width,
			0
		);
		expect( embedDesktop.activeTab.height ).toBeCloseTo(
			formDesktop.activeTab.height,
			0
		);
		expect( embedDesktop.detail.x - embedDesktop.frame.x ).toBeCloseTo(
			formDesktop.detail.x - formDesktop.frame.x,
			0
		);
		expect( formDesktop.overflowsHorizontally ).toBe( false );
		expect( embedDesktop.overflowsHorizontally ).toBe( false );

		expect( formNarrow.title ).toBe( 'Form settings' );
		expect( embedNarrow.title ).toBe( 'Form settings' );
		expect( formNarrow.categories ).toEqual( SECTION_NAMES );
		expect( embedNarrow.categories ).toEqual( SECTION_NAMES );
		expect( formNarrow.hasTablist ).toBe( false );
		expect( embedNarrow.hasTablist ).toBe( false );
		expect( formNarrow.overflowsHorizontally ).toBe( false );
		expect( embedNarrow.overflowsHorizontally ).toBe( false );
	} );
} );
