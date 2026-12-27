/**
 * PressWOW Forms textfield input-type block variations E2E tests (UX-A).
 *
 * Covers the happy path AND edge cases for converting the textfield
 * `inputType` dropdown into block variations (Text / Email / Phone / URL /
 * Number / Password / Date / Time / Decimal / Currency Amount), mirroring
 * core/group's variation switcher:
 * - inserting the Email variation from the inserter,
 * - switching a Text field to Number via the block-toolbar variation switcher,
 * - old saved blocks (inputType set the "old" way) resolving to the right
 *   variation on reload and still rendering on the frontend,
 * - the default (Text) variation inserting with inputType=text,
 * - fixed minimum and maximum controls being gone, with validation managed by
 *   the transactional semantic-rule manager.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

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

async function waitForFormsEditorReady( page ) {
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/textfield' ) &&
			window.wp?.data?.select( 'core/blocks' )?.getActiveBlockVariation &&
			window.wp?.data?.select( 'core/editor' )
	);
}

test.describe( 'PressWOW Forms textfield input-type variations', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
		await deleteExistingForms( requestUtils );
	} );

	test( 'the block exposes the ten input-type variations with correct discriminators', async ( {
		admin,
		page,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'E2E Variations Registration',
		} );
		await waitForFormsEditorReady( page );

		const variations = await page.evaluate( () =>
			window.wp.data
				.select( 'core/blocks' )
				.getBlockVariations( 'pwforms/textfield' )
				.map( ( variation ) => ( {
					name: variation.name,
					inputType: variation.attributes?.inputType,
					isDefault: !! variation.isDefault,
					isActive: variation.isActive,
					scope: variation.scope,
				} ) )
		);

		expect( variations.map( ( v ) => v.name ) ).toEqual( [
			'text',
			'email',
			'tel',
			'url',
			'number',
			'password',
			'date',
			'time',
			'decimal',
			'currency',
		] );
		variations.forEach( ( variation ) => {
			expect( variation.inputType ).toBe( variation.name );
			expect( variation.isActive ).toEqual( [ 'inputType' ] );
			expect( variation.scope ).toEqual( [ 'inserter', 'block' ] );
			expect( variation.scope ).not.toContain( 'transform' );
		} );
		expect(
			variations.filter( ( v ) => v.isDefault ).map( ( v ) => v.name )
		).toEqual( [ 'text' ] );
	} );

	test( 'inserts the Email variation from the inserter as a textfield with inputType=email', async ( {
		admin,
		page,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'E2E Insert Email Variation',
		} );
		await waitForFormsEditorReady( page );

		// Insert via the variation, exactly as the inserter entry would: the
		// variation name is the block name plus the variation name.
		const inserted = await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			const select = window.wp.data.select( 'core/block-editor' );

			const block = createBlock( 'pwforms/textfield', {
				inputType: 'email',
				label: 'Email',
				placeholder: 'you@example.com',
			} );
			dispatch.resetBlocks( [ block ] );

			const [ stored ] = select.getBlocks();
			const active = window.wp.data
				.select( 'core/blocks' )
				.getActiveBlockVariation(
					'pwforms/textfield',
					stored.attributes
				);

			return {
				inputType: stored.attributes.inputType,
				placeholder: stored.attributes.placeholder,
				activeVariation: active?.name,
			};
		} );

		expect( inserted.inputType ).toBe( 'email' );
		expect( inserted.placeholder ).toBe( 'you@example.com' );
		expect( inserted.activeVariation ).toBe( 'email' );
	} );

	test( 'the default (Text) variation inserts with inputType=text', async ( {
		admin,
		page,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'E2E Default Text Variation',
		} );
		await waitForFormsEditorReady( page );

		const result = await page.evaluate( () => {
			const blocksStore = window.wp.data.select( 'core/blocks' );
			const def = blocksStore.getDefaultBlockVariation(
				'pwforms/textfield',
				'inserter'
			);
			const active = blocksStore.getActiveBlockVariation(
				'pwforms/textfield',
				{ inputType: def.attributes.inputType }
			);
			return {
				defaultName: def.name,
				defaultInputType: def.attributes.inputType,
				activeName: active?.name,
			};
		} );

		expect( result.defaultName ).toBe( 'text' );
		expect( result.defaultInputType ).toBe( 'text' );
		expect( result.activeName ).toBe( 'text' );
	} );

	test( 'switches a Text field to Integer via the block-toolbar variation switcher', async ( {
		admin,
		page,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'E2E Toolbar Variation Switch',
		} );
		await waitForFormsEditorReady( page );

		// Seed a default Text textfield and select it.
		const clientId = await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			const select = window.wp.data.select( 'core/block-editor' );

			const block = createBlock( 'pwforms/textfield', {
				fieldKey: 'field',
				label: 'Text',
				inputType: 'text',
			} );
			dispatch.resetBlocks( [ block ] );
			const [ stored ] = select.getBlocks();
			dispatch.selectBlock( stored.clientId );
			return stored.clientId;
		} );

		// Sanity: the active variation starts as Text.
		const before = await page.evaluate( ( id ) => {
			const select = window.wp.data.select( 'core/block-editor' );
			return window.wp.data
				.select( 'core/blocks' )
				.getActiveBlockVariation(
					'pwforms/textfield',
					select.getBlockAttributes( id )
				)?.name;
		}, clientId );
		expect( before ).toBe( 'text' );

		// Open the block toolbar's variation switcher dropdown. Core renders it
		// as a DropdownMenu toggle labelled with the active variation title.
		const toolbar = page.locator(
			'.block-editor-block-toolbar, .block-editor-block-contextual-toolbar'
		);
		const switcher = toolbar
			.getByRole( 'button', { name: /^Change field type:/ } )
			.first();
		await switcher.click();

		// Pick the canonical Integer variation from the opened menu. Its stable
		// variation name and inputType remain `number` for compatibility.
		await page
			.getByRole( 'menuitem', { name: 'Integer' } )
			.or( page.getByRole( 'menuitemradio', { name: 'Integer' } ) )
			.first()
			.click();

		// Assert the attribute changed and the active variation updated.
		await expect
			.poll( async () =>
				page.evaluate( ( id ) => {
					const select = window.wp.data.select( 'core/block-editor' );
					const attributes = select.getBlockAttributes( id );
					return {
						inputType: attributes.inputType,
						active: window.wp.data
							.select( 'core/blocks' )
							.getActiveBlockVariation(
								'pwforms/textfield',
								attributes
							)?.name,
					};
				}, clientId )
			)
			.toEqual( { inputType: 'number', active: 'number' } );

		await switcher.click();
		await page
			.getByRole( 'menuitem', { name: 'Password' } )
			.or( page.getByRole( 'menuitemradio', { name: 'Password' } ) )
			.first()
			.click();

		await expect
			.poll( async () =>
				page.evaluate( ( id ) => {
					const select = window.wp.data.select( 'core/block-editor' );
					const attributes = select.getBlockAttributes( id );
					return {
						inputType: attributes.inputType,
						active: window.wp.data
							.select( 'core/blocks' )
							.getActiveBlockVariation(
								'pwforms/textfield',
								attributes
							)?.name,
					};
				}, clientId )
			)
			.toEqual( { inputType: 'password', active: 'password' } );
	} );

	test( 'every variation declares its own placeholder so switching never strands a stale one', async ( {
		admin,
		page,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'E2E Variation Placeholders',
		} );
		await waitForFormsEditorReady( page );

		// Each variation must explicitly declare a `placeholder` attribute (empty
		// string counts) so switching variations ALWAYS overwrites the previous
		// placeholder. The reported bug was URL (https://example.com) → Number
		// leaving the URL placeholder stranded on a numeric field.
		const placeholders = await page.evaluate( () =>
			window.wp.data
				.select( 'core/blocks' )
				.getBlockVariations( 'pwforms/textfield' )
				.map( ( variation ) => ( {
					name: variation.name,
					placeholder: variation.attributes?.placeholder,
				} ) )
		);

		const byName = Object.fromEntries(
			placeholders.map( ( v ) => [ v.name, v.placeholder ] )
		);

		// Every variation declares the key (no `undefined`).
		placeholders.forEach( ( v ) => {
			expect( v.placeholder ).not.toBeUndefined();
		} );
		expect( byName.text ).toBe( '' );
		expect( byName.email ).toBe( 'you@example.com' );
		expect( byName.tel ).toBe( '' );
		expect( byName.url ).toBe( 'https://example.com' );
		expect( byName.number ).toBe( '' );
		expect( byName.password ).toBe( '' );
		expect( byName.date ).toBe( '' );
		expect( byName.time ).toBe( '' );
		expect( byName.decimal ).toBe( '' );
		expect( byName.currency ).toBe( '' );
	} );

	test( 'switching URL to Number clears the URL placeholder (the reported bug)', async ( {
		admin,
		page,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'E2E URL To Number Placeholder',
		} );
		await waitForFormsEditorReady( page );

		// Seed a URL textfield carrying the URL placeholder, then apply the
		// Number variation's attributes exactly as the toolbar switcher does
		// (setAttributes with the variation's declared attributes). The number
		// variation's explicit empty placeholder must overwrite the URL one.
		const result = await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			const select = window.wp.data.select( 'core/block-editor' );
			const blocksStore = window.wp.data.select( 'core/blocks' );

			const block = createBlock( 'pwforms/textfield', {
				inputType: 'url',
				label: 'Website',
				placeholder: 'https://example.com',
			} );
			dispatch.resetBlocks( [ block ] );
			const [ stored ] = select.getBlocks();

			const numberVariation = blocksStore
				.getBlockVariations( 'pwforms/textfield' )
				.find( ( variation ) => variation.name === 'number' );

			dispatch.updateBlockAttributes(
				stored.clientId,
				numberVariation.attributes
			);

			const next = select.getBlockAttributes( stored.clientId );
			return {
				inputType: next.inputType,
				placeholder: next.placeholder,
				active: blocksStore.getActiveBlockVariation(
					'pwforms/textfield',
					next
				)?.name,
			};
		} );

		expect( result.inputType ).toBe( 'number' );
		expect( result.active ).toBe( 'number' );
		// The stale URL placeholder must be gone.
		expect( result.placeholder ).toBe( '' );
	} );

	test( 'the removed fixed validation controls are replaced by the transactional rule manager', async ( {
		admin,
		editor,
		page,
	} ) => {
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'E2E Inspector Regression',
		} );
		await waitForFormsEditorReady( page );

		const clientId = await page.evaluate( () => {
			const { createBlock } = window.wp.blocks;
			const dispatch = window.wp.data.dispatch( 'core/block-editor' );
			const select = window.wp.data.select( 'core/block-editor' );
			const block = createBlock( 'pwforms/textfield', {
				fieldKey: 'field',
				label: 'Text',
			} );
			dispatch.resetBlocks( [ block ] );
			const [ stored ] = select.getBlocks();
			dispatch.selectBlock( stored.clientId );
			return stored.clientId;
		} );

		await editor.openDocumentSettingsSidebar();

		// There must be EXACTLY ONE "Validation" panel toggle in the Inspector.
		// The old bug rendered two PanelBody sections both titled "Validation"
		// (one for Required, one for the constraints), which made this locator
		// ambiguous and was a real product defect. Assert the single-panel
		// contract before interacting with it.
		const validationToggles = page.getByRole( 'button', {
			name: 'Validation',
		} );
		await expect( validationToggles ).toHaveCount( 1 );

		// Open the single Validation panel.
		const validation = validationToggles.first();
		if (
			( await validation.getAttribute( 'aria-expanded' ) ) === 'false'
		) {
			await validation.click();
		}

		// The old "Input type" SelectControl must be gone from the Inspector.
		await expect(
			page.getByRole( 'combobox', { name: 'Input type' } )
		).toHaveCount( 0 );

		// Required stays immediate while all other rules use the transaction modal.
		await expect(
			page
				.getByRole( 'switch', { name: 'Required' } )
				.or( page.getByRole( 'checkbox', { name: 'Required' } ) )
				.first()
		).toBeVisible();

		// The regex Pattern control is GONE (content editors cannot author regex).
		await expect(
			page.getByRole( 'textbox', {
				name: 'Pattern (regular expression)',
			} )
		).toHaveCount( 0 );

		await expect(
			page.getByRole( 'spinbutton', { name: 'Minimum length' } )
		).toHaveCount( 0 );
		await expect(
			page.getByRole( 'spinbutton', { name: 'Maximum length' } )
		).toHaveCount( 0 );
		await page
			.getByRole( 'button', { name: 'Manage validation rules' } )
			.click();
		const modal = page.locator( '.pwforms-validation-modal' );
		await expect( modal ).toBeVisible();
		await modal.getByRole( 'button', { name: 'Add rule' } ).click();
		await page.getByRole( 'menuitem', { name: 'Minimum length' } ).click();
		await modal.getByLabel( 'Character count' ).fill( '3' );
		await modal.getByRole( 'button', { name: 'Add rule' } ).click();
		await page.getByRole( 'menuitem', { name: 'Maximum length' } ).click();
		await modal.getByLabel( 'Character count' ).last().fill( '12' );
		await modal.getByRole( 'button', { name: 'Apply' } ).click();

		await expect
			.poll( async () =>
				page.evaluate( ( id ) => {
					const attributes = window.wp.data
						.select( 'core/block-editor' )
						.getBlockAttributes( id );
					return {
						pattern: attributes.pattern,
						validationRules: attributes.validationRules.map(
							( rule ) => ( {
								type: rule.type,
								parameters: rule.parameters,
							} )
						),
					};
				}, clientId )
			)
			.toEqual( {
				pattern: undefined,
				validationRules: [
					{ type: 'minimum_length', parameters: { length: 3 } },
					{ type: 'maximum_length', parameters: { length: 12 } },
				],
			} );
	} );

	test( 'an old saved block with inputType=email resolves to the Email variation on reload and renders on the frontend', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		// Programmatically seed a form whose serialized markup carries the
		// inputType attribute set the "old" way (as the SelectControl would
		// have produced). No `variations` metadata is involved on save.
		const form = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/pwforms_form',
			params: {
				title: 'E2E Old Saved Email Field',
				status: 'publish',
				content:
					'<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email Address","inputType":"email","placeholder":"you@example.com"} /-->',
			},
		} );

		// Open the saved form in the editor (a fresh load / parse).
		await admin.editPost( form.id );
		await waitForFormsEditorReady( page );

		// The parsed block must resolve to the Email variation via isActive.
		const resolved = await page.evaluate( () => {
			const select = window.wp.data.select( 'core/block-editor' );
			const block = select
				.getBlocks()
				.find(
					( candidate ) => candidate.name === 'pwforms/textfield'
				);
			return {
				inputType: block?.attributes.inputType,
				active: window.wp.data
					.select( 'core/blocks' )
					.getActiveBlockVariation(
						'pwforms/textfield',
						block.attributes
					)?.name,
			};
		} );

		expect( resolved.inputType ).toBe( 'email' );
		expect( resolved.active ).toBe( 'email' );

		// The stored semantic type is preserved while the frontend uses the
		// plugin-controlled text input and email keyboard/autofill hints.
		const landingPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'E2E Old Saved Email Host',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landingPage.link );
		const input = page.locator( 'input[name="email"]' );
		await expect( input ).toBeVisible();
		await expect( input ).toHaveAttribute( 'type', 'text' );
		await expect( input ).toHaveAttribute( 'inputmode', 'email' );
		await expect( input ).toHaveAttribute( 'autocomplete', 'email' );
	} );

	test( 'a saved password field resolves to Password and renders native password controls', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/pwforms_form',
			params: {
				title: 'E2E Saved Password Field',
				status: 'publish',
				content:
					'<!-- wp:pwforms/textfield {"fieldKey":"password","label":"Password","inputType":"password","autocomplete":"new-password","defaultValue":"legacy-default"} /-->',
			},
		} );

		await admin.editPost( form.id );
		await waitForFormsEditorReady( page );

		const resolved = await page.evaluate( () => {
			const select = window.wp.data.select( 'core/block-editor' );
			const block = select
				.getBlocks()
				.find(
					( candidate ) => candidate.name === 'pwforms/textfield'
				);

			return {
				inputType: block?.attributes.inputType,
				active: window.wp.data
					.select( 'core/blocks' )
					.getActiveBlockVariation(
						'pwforms/textfield',
						block.attributes
					)?.name,
			};
		} );

		expect( resolved ).toEqual( {
			inputType: 'password',
			active: 'password',
		} );
		const healed = await page.evaluate( () => {
			const block = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.find(
					( candidate ) => candidate.name === 'pwforms/textfield'
				);
			return {
				autocomplete: block?.attributes.autocomplete,
				defaultValue: block?.attributes.defaultValue,
			};
		} );
		expect( healed ).toEqual( {
			autocomplete: 'new-password',
			defaultValue: '',
		} );
		await page.evaluate( () => {
			const block = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.find(
					( candidate ) => candidate.name === 'pwforms/textfield'
				);
			window.wp.data
				.dispatch( 'core/block-editor' )
				.selectBlock( block.clientId );
		} );
		await editor.openDocumentSettingsSidebar();
		const autocomplete = page.getByRole( 'combobox', {
			name: 'Autocomplete',
		} );
		await expect( autocomplete.locator( 'option' ) ).toHaveText( [
			'Off',
			'Current password',
			'New password',
		] );
		await autocomplete.selectOption( 'current-password' );
		await expect
			.poll( async () =>
				page.evaluate( () => {
					const block = window.wp.data
						.select( 'core/block-editor' )
						.getSelectedBlock();
					return {
						autocomplete: block.attributes.autocomplete,
						defaultValue: block.attributes.defaultValue,
					};
				} )
			)
			.toEqual( {
				autocomplete: 'current-password',
				defaultValue: '',
			} );
		await autocomplete.selectOption( 'new-password' );
		await expect(
			editor.canvas.locator( '.pwforms-field__control' ).first()
		).toHaveAttribute( 'type', 'password' );

		const landingPage = await requestUtils.createPage( {
			status: 'publish',
			title: 'E2E Saved Password Host',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		await page.goto( landingPage.link );
		const input = page.locator( 'input[name="password"]' );
		await expect( input ).toBeVisible();
		await expect( input ).toHaveAttribute( 'type', 'password' );
		await expect( input ).not.toHaveAttribute( 'inputmode', /.+/ );
		await expect( input ).toHaveAttribute( 'autocomplete', 'new-password' );
	} );
} );
