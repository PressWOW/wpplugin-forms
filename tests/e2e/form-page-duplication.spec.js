/**
 * Form Page duplication must preserve a saveable, independently keyed form.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const {
	readRenderedGenerationAuthority,
} = require( './helpers/generation-authority' );

const statuses = 'publish,future,draft,pending,private,trash';

const requiredRule = ( id ) => ( {
	id,
	type: 'required',
	parameters: {},
	messageMode: 'default',
	message: '',
} );

const graphUuid = ( suffix ) =>
	`00000000-0000-4000-8000-${ String( suffix ).padStart( 12, '0' ) }`;
const graphLeaf = ( name, attributes = {} ) =>
	`<!-- wp:${ name } ${ JSON.stringify( attributes ) } /-->`;
const graphContainer = ( name, attributes, content ) =>
	`<!-- wp:${ name } ${ JSON.stringify(
		attributes
	) } -->${ content }<!-- /wp:${ name } -->`;
const graphButtons = ( action ) =>
	graphContainer(
		'pwforms/buttons',
		{},
		graphLeaf( 'pwforms/button', {
			text: action === 'submit' ? 'Send' : 'Next',
			action,
		} )
	);
const referenceGraphPage = () =>
	graphContainer(
		'pwforms/page',
		{},
		graphLeaf( 'pwforms/textfield', {
			fieldKey: 'source',
			label: 'Source',
			inputType: 'text',
			validationRules: [],
		} ) +
			graphLeaf( 'pwforms/textfield', {
				fieldKey: 'calculated',
				label: 'Calculated',
				inputType: 'text',
				defaultValue: '=%Source%',
				validationRules: [],
			} ) +
			graphButtons( 'next' )
	);
const referenceDependentPage = () =>
	graphContainer(
		'pwforms/page',
		{},
		graphLeaf( 'pwforms/textfield', {
			fieldKey: 'confirm',
			label: 'Confirmation',
			inputType: 'text',
			visibilityCondition: '=%source% == "Clone"',
			validationRules: [
				{
					id: graphUuid( 1 ),
					type: 'equals_field',
					parameters: {
						fieldKey: 'source',
						caseInsensitive: false,
					},
					messageMode: 'custom',
					message: 'Match this page source.',
				},
			],
		} ) + graphButtons( 'next' )
	);
const referenceFinalPage = () =>
	graphContainer(
		'pwforms/page',
		{},
		graphLeaf( 'pwforms/textfield', {
			fieldKey: 'final',
			label: 'Final',
			inputType: 'text',
			validationRules: [],
		} ) + graphButtons( 'submit' )
	);

const pageBlock = ( { heading, fieldKey, label, ruleId, action } ) =>
	`<!-- wp:pwforms/page --><!-- wp:heading --><h2 class="wp-block-heading">${ heading }</h2><!-- /wp:heading --><!-- wp:pwforms/textfield ${ JSON.stringify(
		{
			fieldKey,
			label,
			inputType: 'text',
			validationRules: [ requiredRule( ruleId ) ],
		}
	) } /--><!-- wp:pwforms/buttons --><!-- wp:pwforms/button ${ JSON.stringify(
		{ text: action === 'submit' ? 'Submit' : 'Next', action }
	) } /--><!-- /wp:pwforms/buttons --><!-- /wp:pwforms/page -->`;

const editorIdentitySnapshot = () => {
	const pages = window.wp.data
		.select( 'core/block-editor' )
		.getBlocks()
		.filter( ( block ) => block.name === 'pwforms/page' );
	const fields = pages.map( ( block ) =>
		block.innerBlocks.find(
			( child ) => child.name === 'pwforms/textfield'
		)
	);
	return {
		pageClientIds: pages.map( ( block ) => block.clientId ),
		fieldClientIds: fields.map( ( field ) => field.clientId ),
		fieldKeys: fields.map( ( field ) => field.attributes.fieldKey ),
		ruleIds: fields.flatMap( ( field ) =>
			field.attributes.validationRules.map( ( rule ) => rule.id )
		),
	};
};

const editorReferenceSnapshot = () => {
	const pages = window.wp.data
		.select( 'core/block-editor' )
		.getBlocks()
		.filter( ( block ) => block.name === 'pwforms/page' );
	return pages.map( ( formPage ) => {
		const fields = formPage.innerBlocks.filter(
			( block ) => block.attributes?.fieldKey
		);
		const source = fields.find( ( block ) =>
			block.attributes.fieldKey.startsWith( 'source' )
		);
		const calculated = fields.find( ( block ) =>
			block.attributes.fieldKey.startsWith( 'calculated' )
		);
		const confirmation = fields.find( ( block ) =>
			block.attributes.fieldKey.startsWith( 'confirm' )
		);
		return {
			sourceKey: source?.attributes.fieldKey || '',
			calculatedKey: calculated?.attributes.fieldKey || '',
			calculatedDefault: calculated?.attributes.defaultValue || '',
			confirmationKey: confirmation?.attributes.fieldKey || '',
			confirmationDependency:
				confirmation?.attributes.validationRules?.[ 0 ]?.parameters
					?.fieldKey || '',
			confirmationRuleId:
				confirmation?.attributes.validationRules?.[ 0 ]?.id || '',
		};
	} );
};

test.describe( 'Form Page duplication', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		const forms = await requestUtils.rest( {
			path: '/wp/v2/pwforms_form',
			params: { context: 'edit', per_page: 100, status: statuses },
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
	} );

	test( 'duplicates through List View and saves independent field and rule identities', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Duplicate Form Page',
			content:
				pageBlock( {
					heading: 'Details',
					fieldKey: 'name',
					label: 'Name',
					ruleId: '00000000-0000-4000-8000-000000000001',
					action: 'next',
				} ) +
				pageBlock( {
					heading: 'Confirmation',
					fieldKey: 'confirmation',
					label: 'Confirmation',
					ruleId: '00000000-0000-4000-8000-000000000002',
					action: 'submit',
				} ),
		} );

		await admin.visitAdminPage(
			'post.php',
			`post=${ form.id }&action=edit`
		);
		await page.waitForFunction(
			() =>
				window.wp?.blocks?.getBlockType( 'pwforms/page' ) &&
				window.wp?.data?.select( 'core/editor' )
		);
		const welcome = page.getByText( 'Welcome to the editor', {
			exact: true,
		} );
		if ( await welcome.isVisible() ) {
			await page.keyboard.press( 'Escape' );
			await expect( welcome ).toBeHidden();
		}

		await page.getByRole( 'button', { name: 'Document Overview' } ).click();
		const pageMenus = page.locator( '.block-editor-list-view-block__menu' );
		await expect( pageMenus ).toHaveCount( 2 );
		await pageMenus.first().click();
		await page.getByRole( 'menuitem', { name: 'Duplicate' } ).click();

		await page.waitForFunction(
			() =>
				window.wp.data
					.select( 'core/block-editor' )
					.getBlocks()
					.filter( ( block ) => block.name === 'pwforms/page' )
					.length === 3
		);
		await page.waitForFunction(
			() => ! window.wp.data.select( 'core/editor' ).isPostSavingLocked()
		);

		const beforeSave = await page.evaluate( editorIdentitySnapshot );
		expect( new Set( beforeSave.pageClientIds ).size ).toBe( 3 );
		expect( new Set( beforeSave.fieldClientIds ).size ).toBe( 3 );
		expect( new Set( beforeSave.fieldKeys ).size ).toBe( 3 );
		expect( new Set( beforeSave.ruleIds ).size ).toBe( 3 );

		const save = page.getByRole( 'button', { name: 'Save', exact: true } );
		await expect( save ).not.toHaveAttribute( 'aria-disabled', 'true' );
		await save.click();
		await expect(
			page
				.locator( '.components-snackbar__content' )
				.getByText( 'Form updated.' )
		).toBeVisible();

		await page.reload();
		await page.waitForFunction(
			() =>
				window.wp?.blocks?.getBlockType( 'pwforms/page' ) &&
				window.wp.data
					.select( 'core/block-editor' )
					.getBlocks()
					.filter( ( block ) => block.name === 'pwforms/page' )
					.length === 3
		);

		const afterReload = await page.evaluate( editorIdentitySnapshot );
		expect( new Set( afterReload.fieldKeys ).size ).toBe( 3 );
		expect( new Set( afterReload.ruleIds ).size ).toBe( 3 );
		expect(
			await page.evaluate( () =>
				window.wp.data.select( 'core/editor' ).isPostSavingLocked()
			)
		).toBe( false );
	} );

	test( 'persists cloned references and uses them in the rendered response workflow', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Duplicate reference graph',
			content:
				referenceGraphPage() +
				referenceDependentPage() +
				referenceFinalPage(),
		} );

		await admin.visitAdminPage(
			'post.php',
			`post=${ form.id }&action=edit`
		);
		await page.waitForFunction(
			() =>
				window.wp?.blocks?.getBlockType( 'pwforms/page' ) &&
				window.wp?.data?.select( 'core/editor' )
		);
		const welcome = page.getByText( 'Welcome to the editor', {
			exact: true,
		} );
		if ( await welcome.isVisible() ) {
			await page.keyboard.press( 'Escape' );
			await expect( welcome ).toBeHidden();
		}

		await page.getByRole( 'button', { name: 'Document Overview' } ).click();
		const pageMenus = page.locator( '.block-editor-list-view-block__menu' );
		await expect( pageMenus ).toHaveCount( 3 );
		const pageRows = page
			.getByRole( 'treegrid', { name: 'Block navigation structure' } )
			.getByRole( 'link', { name: 'Form Page' } );
		await expect( pageRows ).toHaveCount( 3 );
		await pageRows.nth( 0 ).click();
		await pageRows.nth( 1 ).click( { modifiers: [ 'Shift' ] } );
		const primaryModifier = await page.evaluate( () =>
			/Mac|iPod|iPhone|iPad/.test( window.navigator.platform )
				? 'Meta'
				: 'Control'
		);
		await page.keyboard.press( `${ primaryModifier }+Shift+d` );
		await page.waitForFunction( () => {
			const pages = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.filter( ( block ) => block.name === 'pwforms/page' );
			const cloneSourceFields = pages[ 2 ]?.innerBlocks.filter(
				( block ) => block.attributes?.fieldKey
			);
			const cloneDependentFields = pages[ 3 ]?.innerBlocks.filter(
				( block ) => block.attributes?.fieldKey
			);
			const calculated = cloneSourceFields?.find( ( block ) =>
				block.attributes.fieldKey.startsWith( 'calculated' )
			);
			const confirmation = cloneDependentFields?.find( ( block ) =>
				block.attributes.fieldKey.startsWith( 'confirm' )
			);
			return (
				pages.length === 5 &&
				calculated?.attributes.defaultValue === '=%source-2%' &&
				confirmation?.attributes.validationRules?.[ 0 ]?.parameters
					?.fieldKey === 'source-2' &&
				confirmation?.attributes.visibilityCondition ===
					'=%source-2% == "Clone"'
			);
		} );

		await page.getByRole( 'button', { name: 'Undo' } ).click();
		await page.waitForFunction(
			() =>
				window.wp.data
					.select( 'core/block-editor' )
					.getBlocks()
					.filter( ( block ) => block.name === 'pwforms/page' )
					.length === 3
		);
		await page.getByRole( 'button', { name: 'Redo' } ).click();
		await page.waitForFunction( () => {
			const pages = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.filter( ( block ) => block.name === 'pwforms/page' );
			const calculated = pages[ 2 ]?.innerBlocks.find( ( block ) =>
				block.attributes?.fieldKey?.startsWith( 'calculated' )
			);
			const confirmation = pages[ 3 ]?.innerBlocks.find( ( block ) =>
				block.attributes?.fieldKey?.startsWith( 'confirm' )
			);
			return (
				pages.length === 5 &&
				calculated?.attributes.defaultValue === '=%source-2%' &&
				confirmation?.attributes.validationRules?.[ 0 ]?.parameters
					?.fieldKey === 'source-2'
			);
		} );

		const save = page.getByRole( 'button', { name: 'Save', exact: true } );
		await save.click();
		await expect(
			page
				.locator( '.components-snackbar__content' )
				.getByText( 'Form updated.' )
		).toBeVisible();
		await page.reload();
		await page.waitForFunction(
			() =>
				window.wp?.blocks?.getBlockType( 'pwforms/page' ) &&
				window.wp.data
					.select( 'core/block-editor' )
					.getBlocks()
					.filter( ( block ) => block.name === 'pwforms/page' )
					.length === 5
		);
		const persisted = await page.evaluate( editorReferenceSnapshot );
		expect( persisted[ 0 ] ).toMatchObject( {
			sourceKey: 'source',
			calculatedDefault: '=%source%',
		} );
		expect( persisted[ 1 ] ).toMatchObject( {
			confirmationDependency: 'source',
		} );
		expect( persisted[ 2 ] ).toMatchObject( {
			sourceKey: 'source-2',
			calculatedKey: 'calculated-2',
			calculatedDefault: '=%source-2%',
		} );
		expect( persisted[ 3 ] ).toMatchObject( {
			confirmationKey: 'confirm-2',
			confirmationDependency: 'source-2',
		} );
		expect( persisted[ 3 ].confirmationRuleId ).not.toBe(
			persisted[ 1 ].confirmationRuleId
		);

		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Duplicate reference graph landing',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );
		await page.goto( landing.link );
		const renderedPages = page.locator( '.pwforms-page' );
		await expect( renderedPages ).toHaveCount( 5 );
		await renderedPages
			.nth( 0 )
			.locator( 'input[name="source"]' )
			.fill( 'Original' );
		await expect(
			renderedPages.nth( 0 ).locator( 'input[name="calculated"]' )
		).toHaveValue( 'Original' );
		await renderedPages
			.nth( 0 )
			.getByRole( 'button', { name: 'Next' } )
			.click();
		await expect( renderedPages.nth( 1 ) ).toBeVisible();
		await expect(
			renderedPages.nth( 1 ).locator( 'input[name="confirm"]' )
		).toBeHidden();
		await renderedPages
			.nth( 1 )
			.getByRole( 'button', { name: 'Next' } )
			.click();
		await expect( renderedPages.nth( 2 ) ).toBeVisible();
		await expect(
			renderedPages.nth( 2 ).locator( 'input[name="calculated-2"]' )
		).toHaveValue( '' );
		await renderedPages
			.nth( 2 )
			.locator( 'input[name="source-2"]' )
			.fill( 'Clone' );
		await expect(
			renderedPages.nth( 2 ).locator( 'input[name="calculated-2"]' )
		).toHaveValue( 'Clone' );
		await renderedPages
			.nth( 2 )
			.getByRole( 'button', { name: 'Next' } )
			.click();
		await expect( renderedPages.nth( 3 ) ).toBeVisible();
		await expect(
			renderedPages.nth( 3 ).locator( 'input[name="confirm-2"]' )
		).toBeVisible();

		const authority = await readRenderedGenerationAuthority( page );
		const runtimeValidation = await page.evaluate( async ( fixture ) => {
			const request = async ( path, method, data, token = '' ) => {
				const response = await fetch( `/wp-json${ path }`, {
					method,
					headers: {
						'Content-Type': 'application/json',
						...( token ? { 'X-PWForms-Token': token } : {} ),
					},
					body: JSON.stringify( data ),
				} );
				return { status: response.status, body: await response.json() };
			};
			const created = await request( '/pwforms/v1/responses', 'POST', {
				form_id: fixture.formId,
				source_url: window.location.href,
				...fixture.authority,
			} );
			const path = `/pwforms/v1/responses/${ created.body.response_id }`;
			const token = created.body.token;
			const original = await request(
				path,
				'PATCH',
				{
					page_index: 0,
					values: { source: 'Original' },
				},
				token
			);
			const originalDependent = await request(
				path,
				'PATCH',
				{
					page_index: 1,
					values: { confirm: 'Original' },
				},
				token
			);
			const cloneSource = await request(
				path,
				'PATCH',
				{
					page_index: 2,
					values: { 'source-2': 'Clone' },
				},
				token
			);
			const mismatch = await request(
				path,
				'PATCH',
				{
					page_index: 3,
					values: { 'confirm-2': 'Original' },
				},
				token
			);
			const corrected = await request(
				path,
				'PATCH',
				{
					page_index: 3,
					values: { 'confirm-2': 'Clone' },
				},
				token
			);
			return {
				created,
				original,
				originalDependent,
				cloneSource,
				mismatch,
				corrected,
			};
		}, { formId: form.id, authority } );

		expect( runtimeValidation.created.status ).toBe( 201 );
		expect( runtimeValidation.original.status ).toBe( 200 );
		expect( runtimeValidation.originalDependent.status ).toBe( 200 );
		expect( runtimeValidation.cloneSource.status ).toBe( 200 );
		expect( runtimeValidation.mismatch.status ).toBe( 400 );
		expect(
			runtimeValidation.mismatch.body.data.field_errors
		).toHaveProperty( 'confirm-2' );
		expect( runtimeValidation.corrected.status ).toBe( 200 );
		expect( runtimeValidation.corrected.body.next_page_index ).toBe( 4 );
	} );
} );
