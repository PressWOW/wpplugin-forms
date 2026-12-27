const { expect } = require( '@wordpress/e2e-test-utils-playwright' );

const statuses = 'publish,future,draft,pending,private,trash';

const rule = ( id, type, parameters = {}, message = '' ) => ( {
	id,
	type,
	parameters,
	messageMode: message ? 'custom' : 'default',
	message,
} );

const uuid = ( suffix ) =>
	`00000000-0000-4000-8000-${ String( suffix ).padStart( 12, '0' ) }`;

const cleanValidationRecords = async ( requestUtils ) => {
	await requestUtils.deleteAllPages();
	for ( const postType of [ 'pwforms_form', 'pwforms_submission' ] ) {
		const records = await requestUtils.rest( {
			path: `/wp/v2/${ postType }`,
			params: { context: 'edit', per_page: 100, status: statuses },
		} );
		await Promise.all(
			records.map( ( record ) =>
				requestUtils.rest( {
					method: 'DELETE',
					path: `/wp/v2/${ postType }/${ record.id }`,
					params: { force: true },
				} )
			)
		);
	}
	await requestUtils
		.rest( { method: 'POST', path: '/pwforms-test/v1/reset-rate-limit' } )
		.catch( () => {} );
};

const seedValidationForm = async (
	requestUtils,
	{ title, content, meta = {}, embedCount = 1 }
) => {
	const form = await requestUtils.createRecord( 'pwforms_form', {
		status: 'publish',
		title,
		content,
	} );
	if ( Object.keys( meta ).length ) {
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: { meta },
		} );
	}
	const embeds = Array.from(
		{ length: embedCount },
		() => `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`
	).join( '' );
	const landing = await requestUtils.createPage( {
		status: 'publish',
		title: `${ title } Landing`,
		content: embeds,
	} );
	return { form, landing };
};

const waitForFormsEditorReady = async ( page ) => {
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/textfield' ) &&
			window.wp?.data?.select( 'core/editor' )
	);
};

const openValidationPanel = async ( page, editor ) => {
	await editor.openDocumentSettingsSidebar();
	const toggle = page.getByRole( 'button', {
		name: 'Validation',
		exact: true,
	} );
	await expect( toggle ).toBeVisible();
	if ( 'false' === ( await toggle.getAttribute( 'aria-expanded' ) ) ) {
		await toggle.click();
	}
	return toggle;
};

const openValidationModal = async ( page, editor ) => {
	await openValidationPanel( page, editor );
	const trigger = page.getByRole( 'button', {
		name: 'Manage validation rules',
		exact: true,
	} );
	await trigger.click();
	const modal = page.locator( '.pwforms-validation-modal' );
	await expect( modal ).toBeVisible();
	return { modal, trigger };
};

module.exports = {
	cleanValidationRecords,
	openValidationModal,
	openValidationPanel,
	rule,
	seedValidationForm,
	uuid,
	waitForFormsEditorReady,
};
