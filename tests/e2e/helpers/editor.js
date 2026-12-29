/**
 * Shared Gutenberg editor helpers for PressWOW Forms E2E specs.
 *
 * @package PressWOW\Forms\Tests
 */

const { expect } = require( '@wordpress/e2e-test-utils-playwright' );

async function waitForFormsEditorReady( page ) {
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/textfield' ) &&
			window.wp?.data?.select( 'core/editor' )
	);
}

async function openSettingsModal( page, editor ) {
	await editor.openDocumentSettingsSidebar();
	const trigger = page.getByRole( 'button', {
		name: 'Form settings',
		exact: true,
	} );
	await expect( trigger ).toBeVisible();
	await trigger.click();
	const modal = page.locator( '.pwforms-settings-modal' );
	await expect( modal ).toBeVisible();
	return { modal, trigger };
}

async function openValidationPanel( page, editor ) {
	await editor.openDocumentSettingsSidebar();
	const toggle = page.getByRole( 'button', {
		name: 'Validation',
		exact: true,
	} );
	await expect( toggle ).toBeVisible();
	if ( ( await toggle.getAttribute( 'aria-expanded' ) ) === 'false' ) {
		await toggle.click();
	}
	return toggle;
}

async function openValidationModal( page, editor ) {
	await openValidationPanel( page, editor );
	const trigger = page.getByRole( 'button', {
		name: 'Manage validation rules',
		exact: true,
	} );
	await expect( trigger ).toBeVisible();
	await trigger.click();
	const modal = page.locator( '.pwforms-validation-modal' );
	await expect( modal ).toBeVisible();
	// Wait for Modal focusOnMount to settle so immediately opening the Add rule Dropdown does not blur-close it.
	await page.waitForFunction( () =>
		Boolean(
			document
				.querySelector( '.pwforms-validation-modal' )
				?.contains( document.activeElement )
		)
	);
	return { modal, trigger };
}

async function openDropdownOptionsModal( page, editor ) {
	await editor.openDocumentSettingsSidebar();
	const trigger = page.getByRole( 'button', {
		name: 'Manage options',
		exact: true,
	} );
	await expect( trigger ).toBeVisible();
	await trigger.click();
	const modal = page.locator( '.pwforms-dropdown-options-modal' );
	await expect( modal ).toBeVisible();
	return { modal, trigger };
}

async function saveForm( page, { viaButton = false } = {} ) {
	if ( viaButton ) {
		const saveButton = page.getByRole( 'button', {
			name: 'Save',
			exact: true,
		} );
		await expect( saveButton ).toBeEnabled();
		await saveButton.click();
	} else {
		await page.evaluate( () =>
			window.wp.data.dispatch( 'core/editor' ).savePost()
		);
	}
	await page.waitForFunction( () => {
		const editor = window.wp?.data?.select( 'core/editor' );
		return (
			Boolean( editor ) &&
			! editor.isSavingPost() &&
			! editor.isAutosavingPost() &&
			! editor.isEditedPostDirty()
		);
	} );
}

module.exports = {
	openDropdownOptionsModal,
	openSettingsModal,
	openValidationModal,
	openValidationPanel,
	saveForm,
	waitForFormsEditorReady,
};
