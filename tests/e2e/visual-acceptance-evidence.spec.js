/**
 * Full-viewport visual-acceptance evidence for the document entry and modal.
 *
 * @package PressWOW\Forms\Tests
 */

const fs = require( 'fs' );
const path = require( 'path' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const AFTER = path.join( __dirname, 'artifacts', 'visual-acceptance', 'after' );
const MEASUREMENTS = path.join( AFTER, 'measurements' );

const ensureEvidenceDirectories = () => {
	fs.mkdirSync( MEASUREMENTS, { recursive: true } );
};

const openSettings = async ( page, editor ) => {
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
};

const boxAndStyle = async ( locator ) => {
	return locator.evaluate( ( element ) => {
		const box = element.getBoundingClientRect();
		const style = getComputedStyle( element );
		return {
			box: {
				x: box.x,
				y: box.y,
				width: box.width,
				height: box.height,
			},
			background: style.backgroundColor,
			border: style.border,
			boxShadow: style.boxShadow,
			boxSizing: style.boxSizing,
			color: style.color,
			display: style.display,
			fontSize: style.fontSize,
			fontWeight: style.fontWeight,
			overflowX: style.overflowX,
			overflowY: style.overflowY,
			outline: style.outline,
			outlineOffset: style.outlineOffset,
			padding: style.padding,
			scrollHeight: element.scrollHeight,
			clientHeight: element.clientHeight,
			scrollWidth: element.scrollWidth,
			clientWidth: element.clientWidth,
		};
	} );
};

test.describe( 'visual acceptance evidence', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		ensureEvidenceDirectories();
		await requestUtils.activatePlugin( 'presswow-forms' );
	} );

	test( 'records full-viewport sidebar and modal evidence at every Core breakpoint', async ( {
		admin,
		editor,
		page,
	} ) => {
		await page.setViewportSize( { width: 1440, height: 1000 } );
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Visual acceptance evidence',
		} );
		await page.waitForFunction( () =>
			window.wp?.data?.select( 'core/editor' )
		);

		await editor.openDocumentSettingsSidebar();
		const trigger = page.getByRole( 'button', {
			name: 'Form settings',
			exact: true,
		} );
		await expect( trigger ).toBeVisible();
		await page.waitForTimeout( 500 );
		await page.screenshot( {
			path: path.join( AFTER, 'sidebar-default-1440x1000.png' ),
		} );
		await trigger.focus();
		await page.waitForTimeout( 150 );
		await page.screenshot( {
			path: path.join( AFTER, 'sidebar-focus-1440x1000.png' ),
		} );

		const sidebarRecord = {
			viewport: page.viewportSize(),
			devicePixelRatio: await page.evaluate( () => devicePixelRatio ),
			direction: await page.evaluate(
				() => getComputedStyle( document.documentElement ).direction
			),
			trigger: await boxAndStyle( trigger ),
			activeElement: await page.evaluate(
				() => document.activeElement?.textContent?.trim() || ''
			),
		};
		fs.writeFileSync(
			path.join( MEASUREMENTS, 'sidebar-1440x1000.json' ),
			JSON.stringify( sidebarRecord, null, 2 )
		);

		await trigger.click();
		const modal = page.locator( '.pwforms-settings-modal' );
		await expect( modal ).toBeVisible();
		const modalBoxes = {};
		for ( const name of [ 'General', 'Actions', 'Confirmation' ] ) {
			await modal.getByRole( 'tab', { name } ).click();
			await page.screenshot( {
				path: path.join(
					AFTER,
					`modal-${ name.toLowerCase() }-1440x1000.png`
				),
			} );
			modalBoxes[ name ] = await boxAndStyle( modal );
		}
		const detail = modal.locator( '.pwforms-settings-modal__detail' );
		const nav = modal.locator( '.preferences__tabs-tablist' );
		const tabs = modal.getByRole( 'tab' );
		const modalRecord = {
			viewport: page.viewportSize(),
			devicePixelRatio: await page.evaluate( () => devicePixelRatio ),
			direction: await page.evaluate(
				() => getComputedStyle( document.documentElement ).direction
			),
			sections: modalBoxes,
			navigation: await boxAndStyle( nav ),
			tabs: await tabs.evaluateAll( ( elements ) =>
				elements.map( ( element ) => ( {
					label: element.textContent.trim(),
					selected: element.getAttribute( 'aria-selected' ),
					tabIndex: element.tabIndex,
					box: element.getBoundingClientRect().toJSON(),
				} ) )
			),
			detail: await boxAndStyle( detail ),
			activeElement: await page.evaluate(
				() => document.activeElement?.textContent?.trim() || ''
			),
		};
		fs.writeFileSync(
			path.join( MEASUREMENTS, 'modal-1440x1000.json' ),
			JSON.stringify( modalRecord, null, 2 )
		);
		await page.keyboard.press( 'Escape' );

		for ( const viewport of [
			{ width: 783, height: 900 },
			{ width: 782, height: 900 },
			{ width: 781, height: 900 },
			{ width: 720, height: 900 },
			{ width: 320, height: 800 },
		] ) {
			await page.setViewportSize( viewport );
			const opened = await openSettings( page, editor );
			await page.waitForTimeout( 150 );
			await page.screenshot( {
				path: path.join(
					AFTER,
					`modal-category-${ viewport.width }x${ viewport.height }.png`
				),
			} );

			const record = {
				viewport,
				devicePixelRatio: await page.evaluate( () => devicePixelRatio ),
				direction: await page.evaluate(
					() => getComputedStyle( document.documentElement ).direction
				),
				modal: await boxAndStyle( opened.modal ),
				documentScroll: await page.evaluate( () => ( {
					width: document.documentElement.scrollWidth,
					clientWidth: document.documentElement.clientWidth,
					height: document.documentElement.scrollHeight,
					clientHeight: document.documentElement.clientHeight,
				} ) ),
			};
			fs.writeFileSync(
				path.join(
					MEASUREMENTS,
					`modal-${ viewport.width }x${ viewport.height }.json`
				),
				JSON.stringify( record, null, 2 )
			);
			await page.keyboard.press( 'Escape' );
			await expect( opened.modal ).toBeHidden();
		}
	} );

	test( 'records full-viewport editor containment evidence at every Core breakpoint', async ( {
		admin,
		editor,
		page,
	} ) => {
		await page.setViewportSize( { width: 1440, height: 1000 } );
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Canvas visual acceptance evidence',
		} );
		await page.waitForFunction( () =>
			window.wp?.blocks?.getBlockType( 'pwforms/page' )
		);
		const pageBlock = editor.canvas
			.locator( '.pwforms-page-editor' )
			.first();
		await expect( pageBlock ).toBeVisible();
		await page.evaluate( () =>
			window.wp.data.dispatch( 'core/block-editor' ).clearSelectedBlock()
		);
		await page.screenshot( {
			path: path.join( AFTER, 'editor-unselected-1440x1000.png' ),
		} );
		await page.evaluate( () => {
			const firstPage = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks()
				.find( ( block ) => block.name === 'pwforms/page' );
			if ( firstPage ) {
				window.wp.data
					.dispatch( 'core/block-editor' )
					.selectBlock( firstPage.clientId );
			}
		} );
		await page.waitForTimeout( 500 );
		await page.screenshot( {
			path: path.join( AFTER, 'editor-selected-1440x1000.png' ),
		} );

		for ( const viewport of [
			{ width: 1440, height: 1000 },
			{ width: 783, height: 900 },
			{ width: 782, height: 900 },
			{ width: 781, height: 900 },
			{ width: 720, height: 900 },
			{ width: 320, height: 800 },
		] ) {
			await page.setViewportSize( viewport );
			await page.waitForTimeout( 150 );
			await page.screenshot( {
				path: path.join(
					AFTER,
					`editor-selected-${ viewport.width }x${ viewport.height }.png`
				),
			} );

			const record = await pageBlock.evaluate( ( element ) => {
				const styleRecord = ( node ) => {
					const box = node.getBoundingClientRect();
					const style = getComputedStyle( node );
					return {
						box: {
							x: box.x,
							y: box.y,
							width: box.width,
							height: box.height,
							right: box.right,
							bottom: box.bottom,
						},
						boxSizing: style.boxSizing,
						direction: style.direction,
						overflowX: style.overflowX,
						paddingBlock: style.paddingBlock,
						paddingInline: style.paddingInline,
					};
				};
				const fields = Array.from(
					element.querySelectorAll( '.pwforms-field-editor' )
				);
				const controls = Array.from(
					element.querySelectorAll( '.pwforms-field__control' )
				);
				return {
					page: styleRecord( element ),
					fields: fields.map( styleRecord ),
					controls: controls.map( styleRecord ),
					horizontalOverflow:
						element.scrollWidth > element.clientWidth,
					scrollWidth: element.scrollWidth,
					clientWidth: element.clientWidth,
				};
			} );
			fs.writeFileSync(
				path.join(
					MEASUREMENTS,
					`editor-${ viewport.width }x${ viewport.height }.json`
				),
				JSON.stringify(
					{
						viewport,
						devicePixelRatio: await page.evaluate(
							() => devicePixelRatio
						),
						...record,
					},
					null,
					2
				)
			);
		}
	} );

	test( 'records frontend rhythm, validation, and reflow evidence', async ( {
		page,
		requestUtils,
	} ) => {
		const form = await requestUtils.createRecord( 'pwforms_form', {
			status: 'publish',
			title: 'Frontend visual acceptance evidence',
			content:
				'<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email address","inputType":"email","validationRules":[{"id":"00000000-0000-4000-8000-000000000001","type":"required","parameters":{},"messageMode":"default","message":""}]} /-->' +
				'<!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /-->' +
				'<!-- wp:pwforms/single-checkbox {"fieldKey":"consent","label":"I agree to the terms","value":"yes","validationRules":[{"id":"00000000-0000-4000-8000-000000000002","type":"required","parameters":{},"messageMode":"default","message":""}]} /-->' +
				'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- wp:pwforms/button {"text":"Reset","action":"reset","className":"is-style-outline"} /--><!-- /wp:pwforms/buttons -->',
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: { meta: { _pwforms_label_position: 'top' } },
		} );
		const landing = await requestUtils.createPage( {
			status: 'publish',
			title: 'Frontend visual acceptance evidence',
			content: `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`,
		} );

		for ( const viewport of [
			{ width: 1440, height: 1000 },
			{ width: 720, height: 900 },
			{ width: 320, height: 800 },
		] ) {
			await page.setViewportSize( viewport );
			await page.goto( landing.link );
			const renderedForm = page.locator( '.pwforms-form' );
			await expect( renderedForm ).toBeVisible();
			await page.waitForTimeout( 150 );
			await page.screenshot( {
				path: path.join(
					AFTER,
					`frontend-default-${ viewport.width }x${ viewport.height }.png`
				),
			} );

			const record = await renderedForm.evaluate( ( element ) => {
				const box = ( node ) => {
					const rect = node.getBoundingClientRect();
					const style = getComputedStyle( node );
					return {
						x: rect.x,
						y: rect.y,
						width: rect.width,
						height: rect.height,
						right: rect.right,
						bottom: rect.bottom,
						boxSizing: style.boxSizing,
					};
				};
				const fields = Array.from(
					element.querySelectorAll( '.pwforms-field' )
				);
				const fieldBoxes = fields.map( box );
				return {
					form: box( element ),
					fields: fieldBoxes,
					fieldGaps: fieldBoxes
						.slice( 1 )
						.map(
							( current, index ) =>
								current.y -
								( fieldBoxes[ index ].y +
									fieldBoxes[ index ].height )
						),
					controls: Array.from(
						element.querySelectorAll( '.pwforms-field__control' )
					).map( box ),
					buttons: Array.from(
						element.querySelectorAll( 'button' )
					).map( box ),
					horizontalOverflow:
						document.documentElement.scrollWidth >
						document.documentElement.clientWidth,
					accessibleNames: Array.from(
						element.querySelectorAll( 'input, textarea, select' )
					).map( ( control ) => ( {
						name: control.name,
						ariaLabel: control.getAttribute( 'aria-label' ),
						describedBy: control.getAttribute( 'aria-describedby' ),
					} ) ),
				};
			} );
			fs.writeFileSync(
				path.join(
					MEASUREMENTS,
					`frontend-${ viewport.width }x${ viewport.height }.json`
				),
				JSON.stringify( { viewport, ...record }, null, 2 )
			);
		}

		await page.locator( '.pwforms-form button[type="submit"]' ).click();
		const summary = page.locator( '[data-pwforms-validation-message]' );
		await expect( summary ).toBeFocused();
		await page.screenshot( {
			path: path.join( AFTER, 'frontend-validation-320x800.png' ),
		} );
		const validationRecord = await page
			.locator( '.pwforms-form' )
			.evaluate( ( element ) => ( {
				activeElement:
					document.activeElement?.getAttribute(
						'data-pwforms-validation-message'
					) !== null
						? 'summary'
						: document.activeElement?.tagName,
				busy: element.getAttribute( 'aria-busy' ),
				invalidControls: Array.from(
					element.querySelectorAll( '[aria-invalid="true"]' )
				).map( ( control ) => ( {
					name: control.getAttribute( 'name' ),
					describedBy: control.getAttribute( 'aria-describedby' ),
				} ) ),
				errorIds: Array.from(
					element.querySelectorAll(
						'.pwforms-field__error:not([hidden])'
					)
				).map( ( error ) => error.id ),
			} ) );
		fs.writeFileSync(
			path.join( MEASUREMENTS, 'frontend-validation-320x800.json' ),
			JSON.stringify( validationRecord, null, 2 )
		);
	} );
} );
