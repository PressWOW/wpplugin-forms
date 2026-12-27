/**
 * Choice-field selector stability in the real Gutenberg editor.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const SELECTOR_WARNING =
	'The useSelect hook returns different values when called with the same state and parameters';

const selectFormPage = async ( page ) => {
	await page.evaluate( () => {
		const { createBlock } = window.wp.blocks;
		const formPage = createBlock( 'pwforms/page' );
		const dispatch = window.wp.data.dispatch( 'core/block-editor' );
		dispatch.resetBlocks( [ formPage ] );
		dispatch.selectBlock( formPage.clientId );
	} );
};

const insertAndSelectChoice = async ( page, name ) => {
	await page.evaluate( ( blockName ) => {
		const pageBlock = window.wp.data
			.select( 'core/block-editor' )
			.getBlocks()[ 0 ];
		const choice = window.wp.blocks.createBlock( blockName );
		const dispatch = window.wp.data.dispatch( 'core/block-editor' );
		dispatch.insertBlock( choice, undefined, pageBlock.clientId );
		dispatch.selectBlock( choice.clientId );
	}, name );
};

const editSelectedChoice = async ( sidebar, defaultLabel, value ) => {
	const optionsPanel = sidebar.locator( '.components-panel__body-toggle', {
		hasText: 'Options',
	} );
	if ( 'false' === ( await optionsPanel.getAttribute( 'aria-expanded' ) ) ) {
		await optionsPanel.click();
	}
	await sidebar
		.getByLabel( 'Option value', { exact: true } )
		.first()
		.fill( value );
	await sidebar
		.getByRole( 'combobox', { name: 'Default value', exact: true } )
		.selectOption( { label: defaultLabel } );
};

test.describe( 'Choice-field selector stability', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
	} );

	test( 'editing Radio Buttons and Dropdown emits no unstable selector warning', async ( {
		admin,
		editor,
		page,
	} ) => {
		const warnings = [];
		page.on( 'console', ( message ) => {
			if (
				message.type() === 'warning' &&
				message.text().includes( SELECTOR_WARNING ) &&
				/choices|diagnostics/u.test( message.text() )
			) {
				warnings.push( message.text() );
			}
		} );

		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Choice selector stability',
		} );
		await page.waitForFunction( () =>
			window.wp?.blocks?.getBlockType( 'pwforms/radio-buttons' )
		);
		await selectFormPage( page );
		await insertAndSelectChoice( page, 'pwforms/radio-buttons' );
		await editor.openDocumentSettingsSidebar();

		const sidebar = page.getByRole( 'region', { name: 'Editor settings' } );
		await editSelectedChoice( sidebar, 'Option 2', 'radio-edited' );

		await insertAndSelectChoice( page, 'pwforms/dropdown' );
		await sidebar
			.getByLabel( 'Label', { exact: true } )
			.fill( 'Dropdown edited' );
		await sidebar
			.getByRole( 'combobox', { name: 'Default value', exact: true } )
			.selectOption( { label: 'Option 2' } );

		await expect
			.poll( async () =>
				page.evaluate( () =>
					window.wp.data
						.select( 'core/block-editor' )
						.getBlocks()[ 0 ].innerBlocks.filter( ( block ) =>
							[ 'pwforms/radio-buttons', 'pwforms/dropdown' ].includes(
								block.name
							)
						).length
				)
			)
			.toBe( 2 );
		expect( warnings ).toEqual( [] );
	} );
} );
