/**
 * Full-viewport evidence for editor-canvas acceptance rows E01-E18.
 *
 * @package
 */

const fs = require( 'fs' );
const path = require( 'path' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const AFTER = path.join( __dirname, 'artifacts', 'visual-acceptance', 'after' );
const MEASUREMENTS = path.join( AFTER, 'measurements' );
const DESKTOP = { width: 1440, height: 1000 };
const LONG_LABEL = 'L'.repeat( 120 );

const ensureEvidenceDirectories = () => {
	fs.mkdirSync( MEASUREMENTS, { recursive: true } );
};

const waitForEditor = async ( page ) => {
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/page' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/textfield' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/single-checkbox' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/multiple-checkboxes' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/radio-buttons' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/dropdown' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/buttons' ) &&
			window.wp?.data?.select( 'core/block-editor' )
	);
};

const settleCanvas = async ( page, editor ) => {
	await page.evaluate( () => document.fonts.ready );
	await editor.canvas.locator( 'body' ).evaluate( async ( body ) => {
		await body.ownerDocument.fonts.ready;
		await new Promise( ( resolve ) =>
			window.requestAnimationFrame( () =>
				window.requestAnimationFrame( resolve )
			)
		);
	} );
};

const disableMotion = async ( page, editor ) => {
	await page.addStyleTag( {
		content:
			'*,*::before,*::after{animation:none!important;caret-color:transparent!important;transition:none!important}',
	} );
	await editor.canvas.locator( 'head' ).evaluate( ( head ) => {
		const style = head.ownerDocument.createElement( 'style' );
		style.dataset.pwformsVisualEvidence = 'true';
		style.textContent =
			'*,*::before,*::after{animation:none!important;caret-color:transparent!important;transition:none!important}';
		head.appendChild( style );
	} );
};

const seedCanvasFixture = async ( page ) => {
	return page.evaluate( ( longLabel ) => {
		const { createBlock } = window.wp.blocks;
		const requiredRules = ( suffix ) => [
			{
				id: `00000000-0000-4000-8000-${ suffix
					.toString()
					.padStart( 12, '0' ) }`,
				type: 'required',
				parameters: {},
				messageMode: 'default',
				message: '',
			},
		];
		let requiredIndex = 1;
		const field = ( inputType, label, isRequired = false ) =>
			createBlock( 'pwforms/textfield', {
				fieldKey: `${ inputType }_${ label.length }`,
				inputType,
				label,
				placeholder: `${ inputType } placeholder`,
				validationRules: isRequired
					? requiredRules( requiredIndex++ )
					: [],
			} );
		const choices = [
			{ value: 'accented', label: 'Crème brûlée' },
			{ value: 'arabic', label: 'الخيار العربي' },
			{ value: 'cjk', label: '日本語の選択肢' },
		];
		const buttons = createBlock( 'pwforms/buttons', {}, [
			createBlock( 'pwforms/button', {
				text: 'Submit',
				action: 'submit',
			} ),
			createBlock( 'pwforms/button', {
				text: 'Reset',
				action: 'reset',
			} ),
			createBlock( 'pwforms/button', {
				text: 'Next',
				action: 'next',
			} ),
			createBlock( 'pwforms/button', {
				text: 'Back',
				action: 'previous',
			} ),
		] );
		const columns = [ 2, 3, 4, 5, 6 ].map( ( count ) =>
			createBlock(
				'core/columns',
				{
					className:
						'pwforms-form-columns pwforms-label-position-top',
					pwformsLabelPosition: 'top',
					pwformsRole: 'form-columns',
				},
				Array.from( { length: count }, ( unused, index ) =>
					createBlock( 'core/column', {}, [
						field(
							index % 2 ? 'email' : 'text',
							`Column ${ count }.${ index + 1 }`
						),
					] )
				)
			)
		);
		const legacyColumns = createBlock(
			'core/columns',
			{
				className: 'pwforms-form-columns pwforms-label-position-top',
			},
			[
				createBlock( 'core/column', {}, [
					field( 'text', 'Legacy column one' ),
				] ),
				createBlock( 'core/column', {}, [
					field( 'email', 'Legacy column two' ),
				] ),
			]
		);
		const pageBlock = createBlock(
			'pwforms/page',
			{ pageIndex: 0, pageKey: 'canvas-evidence' },
			[
				createBlock( 'core/heading', {
					content: 'Canvas evidence fixture',
					level: 2,
				} ),
				field( 'text', '' ),
				field( 'text', 'Text required', true ),
				field( 'email', 'Email optional' ),
				field( 'tel', 'Phone required', true ),
				field( 'number', 'Number optional' ),
				field( 'date', 'Date required', true ),
				createBlock( 'pwforms/textarea', {
					fieldKey: 'message',
					label: 'Résumé naïve façade',
					placeholder: 'Textarea placeholder',
					validationRules: requiredRules( requiredIndex++ ),
				} ),
				createBlock( 'pwforms/dropdown', {
					fieldKey: 'dropdown',
					label: '日本語ラベル',
					placeholder: '',
					options: choices,
				} ),
				createBlock( 'pwforms/radio-buttons', {
					fieldKey: 'radio',
					label: 'اختيار واحد',
					validationRules: requiredRules( requiredIndex++ ),
					defaultValue: 'arabic',
					options: choices,
				} ),
				createBlock( 'pwforms/multiple-checkboxes', {
					fieldKey: 'checkboxes',
					label: longLabel,
					options: choices.map( ( option, index ) => ( {
						...option,
						defaultChecked: index === 0,
					} ) ),
				} ),
				createBlock( 'pwforms/single-checkbox', {
					fieldKey: 'consent',
					label: '',
					value: 'yes',
					validationRules: requiredRules( requiredIndex++ ),
				} ),
				...columns,
				legacyColumns,
				buttons,
			]
		);
		window.wp.data.dispatch( 'core/editor' ).editPost( {
			meta: { _pwforms_label_position: 'left' },
		} );
		window.wp.data
			.dispatch( 'core/block-editor' )
			.resetBlocks( [ pageBlock ] );
		return {
			page: pageBlock.clientId,
			buttons: buttons.clientId,
			columns: columns.map( ( block ) => block.clientId ),
			legacyColumns: legacyColumns.clientId,
			fields: pageBlock.innerBlocks
				.filter( ( block ) => block.name.startsWith( 'pwforms/' ) )
				.map( ( block ) => ( {
					clientId: block.clientId,
					name: block.name,
					label: block.attributes.label || '',
				} ) ),
		};
	}, LONG_LABEL );
};

const selectBlock = async ( page, clientId ) => {
	await page.evaluate( ( id ) => {
		window.wp.data.dispatch( 'core/block-editor' ).selectBlock( id );
	}, clientId );
};

const setLabelPosition = async ( page, position ) => {
	await page.evaluate( ( labelPosition ) => {
		window.wp.data.dispatch( 'core/editor' ).editPost( {
			meta: { _pwforms_label_position: labelPosition },
		} );
	}, position );
	await page.waitForFunction(
		( className ) =>
			document
				.querySelector( 'iframe[name="editor-canvas"]' )
				?.contentDocument?.querySelector( `.${ className }` ),
		`pwforms-form--label-${ position }`
	);
};

const collectCanvasRecord = async ( page, editor, row, state ) => {
	const frameRecord = await page
		.locator( 'iframe[name="editor-canvas"]' )
		.evaluate( ( frame ) => {
			const rect = frame.getBoundingClientRect();
			const computed = window.getComputedStyle( frame );
			return {
				box: {
					x: rect.x,
					y: rect.y,
					width: rect.width,
					height: rect.height,
					right: rect.right,
					bottom: rect.bottom,
				},
				overflowX: computed.overflowX,
				overflowY: computed.overflowY,
			};
		} );
	const canvasRecord = await editor.canvas
		.locator( 'body' )
		.evaluate( ( body ) => {
			const doc = body.ownerDocument;
			const round = ( value ) => Math.round( value * 100 ) / 100;
			const box = ( element ) => {
				const rect = element.getBoundingClientRect();
				return {
					x: round( rect.x ),
					y: round( rect.y ),
					width: round( rect.width ),
					height: round( rect.height ),
					right: round( rect.right ),
					bottom: round( rect.bottom ),
				};
			};
			const style = ( element ) => {
				const computed = window.getComputedStyle( element );
				return {
					box: box( element ),
					boxSizing: computed.boxSizing,
					border: computed.border,
					borderRadius: computed.borderRadius,
					direction: computed.direction,
					display: computed.display,
					outline: computed.outline,
					outlineOffset: computed.outlineOffset,
					overflowX: computed.overflowX,
					overflowY: computed.overflowY,
					paddingBlockStart: computed.paddingBlockStart,
					paddingBlockEnd: computed.paddingBlockEnd,
					paddingInlineStart: computed.paddingInlineStart,
					paddingInlineEnd: computed.paddingInlineEnd,
					marginBlockStart: computed.marginBlockStart,
					marginBlockEnd: computed.marginBlockEnd,
					rowGap: computed.rowGap,
					columnGap: computed.columnGap,
					scrollWidth: element.scrollWidth,
					clientWidth: element.clientWidth,
					scrollHeight: element.scrollHeight,
					clientHeight: element.clientHeight,
				};
			};
			const intersects = ( first, second ) =>
				first.left < second.right &&
				first.right > second.left &&
				first.top < second.bottom &&
				first.bottom > second.top;
			const pages = Array.from(
				doc.querySelectorAll( '.pwforms-page-editor' )
			).map( ( pageElement ) => {
				const computed = window.getComputedStyle( pageElement );
				const pageBox = pageElement.getBoundingClientRect();
				const paddingStart = parseFloat( computed.paddingInlineStart );
				const paddingEnd = parseFloat( computed.paddingInlineEnd );
				const direction = computed.direction;
				const contentStart =
					direction === 'rtl'
						? pageBox.right - paddingStart
						: pageBox.left + paddingStart;
				const contentEnd =
					direction === 'rtl'
						? pageBox.left + paddingEnd
						: pageBox.right - paddingEnd;
				const directChildren = Array.from(
					pageElement.querySelectorAll(
						':scope > .block-editor-inner-blocks > .block-editor-block-list__layout > .block-editor-block-list__block'
					)
				);
				const controls = Array.from(
					pageElement.querySelectorAll(
						'.pwforms-field__control, .pwforms-field__choice input, .pwforms-field--single-checkbox input'
					)
				);
				const buttons = Array.from(
					pageElement.querySelectorAll(
						'.pwforms-button-editor__control'
					)
				);
				const appenders = Array.from(
					pageElement.querySelectorAll( '.block-list-appender' )
				).filter( ( appender ) => appender.getClientRects().length );
				const adjacentPressWowFieldGaps = directChildren
					.slice( 1 )
					.flatMap( ( child, index ) => {
						const previous = directChildren[ index ];
						if (
							! previous.matches( '.pwforms-field-editor' ) ||
							! child.matches( '.pwforms-field-editor' )
						) {
							return [];
						}
						return [
							{
								previousBlockName:
									previous.dataset.type || '',
								blockName: child.dataset.type || '',
								gap: round(
									child.getBoundingClientRect().top -
										previous.getBoundingClientRect().bottom
								),
								marginBlockStart:
									window.getComputedStyle( child )
										.marginBlockStart,
							},
						];
					} );
				return {
					style: style( pageElement ),
					logicalGaps: {
						paddingStart,
						paddingEnd,
						contentStart: round( contentStart ),
						contentEnd: round( contentEnd ),
					},
					adjacentPressWowFieldGaps,
					children: directChildren.map( ( child, index ) => {
						const childBox = child.getBoundingClientRect();
						const nextBox =
							directChildren[
								index + 1
							]?.getBoundingClientRect();
						return {
							blockName: child.dataset.type || '',
							style: style( child ),
							logicalStartGap: round(
								direction === 'rtl'
									? contentStart - childBox.right
									: childBox.left - contentStart
							),
							logicalEndGap: round(
								direction === 'rtl'
									? childBox.left - contentEnd
									: contentEnd - childBox.right
							),
							blockGapToNext: nextBox
								? round( nextBox.top - childBox.bottom )
								: null,
							columns: Array.from(
								child.querySelectorAll(
									':scope > .wp-block-column'
								)
							).map( ( column ) => ( {
								style: style( column ),
								fieldStyles: Array.from(
									column.querySelectorAll(
										'.pwforms-field-editor'
									)
								).map( style ),
							} ) ),
							overlapsNext:
								!! nextBox && intersects( childBox, nextBox ),
						};
					} ),
					fields: Array.from(
						pageElement.querySelectorAll( '.pwforms-field-editor' )
					).map( ( field ) => {
						const preview = field.querySelector( '.pwforms-field' );
						const label = preview?.querySelector(
							':scope > .pwforms-field__label'
						);
						const primaryControl = preview?.querySelector(
							':scope > .pwforms-field__control, :scope > .pwforms-field__choices'
						);
						return {
							blockName:
								field.closest( '[data-type]' )?.dataset.type ||
								'',
							className: field.className,
							style: style( field ),
							label: label?.textContent,
							labelStyle: label ? style( label ) : null,
							primaryControlStyle: primaryControl
								? style( primaryControl )
								: null,
							labelToControlGap:
								label && primaryControl
									? round(
											primaryControl.getBoundingClientRect()
												.top -
												label.getBoundingClientRect()
													.bottom
									  )
									: null,
							contentEditors: field.querySelectorAll(
								'[contenteditable="true"]'
							).length,
						};
					} ),
					controls: controls.map( ( control ) => ( {
						style: style( control ),
						contained:
							control.getBoundingClientRect().left >=
								pageBox.left + paddingStart - 1 &&
							control.getBoundingClientRect().right <=
								pageBox.right - paddingEnd + 1,
					} ) ),
					buttons: buttons.map( ( button ) => ( {
						style: style( button ),
						contained:
							button.getBoundingClientRect().left >=
								pageBox.left + paddingStart - 1 &&
							button.getBoundingClientRect().right <=
								pageBox.right - paddingEnd + 1,
					} ) ),
					appenders: appenders.map( style ),
					buttonAppenderIntersections: buttons.flatMap(
						( button, buttonIndex ) =>
							appenders.map( ( appender, appenderIndex ) => ( {
								buttonIndex,
								appenderIndex,
								intersects: intersects(
									button.getBoundingClientRect(),
									appender.getBoundingClientRect()
								),
							} ) )
					),
					horizontalOverflow:
						pageElement.scrollWidth > pageElement.clientWidth,
				};
			} );
			const active = doc.activeElement;
			return {
				direction: window.getComputedStyle( doc.documentElement )
					.direction,
				document: {
					scrollWidth: doc.documentElement.scrollWidth,
					clientWidth: doc.documentElement.clientWidth,
					scrollHeight: doc.documentElement.scrollHeight,
					clientHeight: doc.documentElement.clientHeight,
				},
				focus: active
					? {
							blockName:
								active.closest( '[data-type]' )?.dataset.type ||
								'',
							className: active.className?.toString() || '',
							role: active.getAttribute( 'role' ),
							tagName: active.tagName,
							text: active.textContent?.trim() || '',
							style: style( active ),
					  }
					: null,
				pages,
			};
		} );
	return {
		row,
		state,
		viewport: page.viewportSize(),
		devicePixelRatio: await page.evaluate( () => window.devicePixelRatio ),
		mainDirection: await page.evaluate(
			() => window.getComputedStyle( document.documentElement ).direction
		),
		editorFrame: frameRecord,
		mainDocument: await page.evaluate( () => ( {
			scrollWidth: document.documentElement.scrollWidth,
			clientWidth: document.documentElement.clientWidth,
			scrollHeight: document.documentElement.scrollHeight,
			clientHeight: document.documentElement.clientHeight,
		} ) ),
		...canvasRecord,
	};
};

const assertContainment = ( record ) => {
	for ( const pageRecord of record.pages ) {
		expect( pageRecord.logicalGaps.paddingStart ).toBeCloseTo( 16, 0 );
		expect( pageRecord.logicalGaps.paddingEnd ).toBeCloseTo( 16, 0 );
		expect( pageRecord.horizontalOverflow ).toBe( false );
		expect(
			pageRecord.adjacentPressWowFieldGaps.length
		).toBeGreaterThan( 0 );
		for ( const fieldGap of pageRecord.adjacentPressWowFieldGaps ) {
			expect( fieldGap.marginBlockStart ).toBe( '24px' );
			expect( fieldGap.gap ).toBe( 24 );
		}
		expect(
			pageRecord.children.every( ( child ) => ! child.overlapsNext )
		).toBe( true );
		expect(
			pageRecord.controls.every(
				( control ) =>
					control.contained &&
					control.style.boxSizing === 'border-box'
			)
		).toBe( true );
		expect(
			pageRecord.buttonAppenderIntersections.every(
				( result ) => ! result.intersects
			)
		).toBe( true );
		expect(
			pageRecord.buttons.every( ( button ) => button.contained )
		).toBe( true );
	}
	expect( record.mainDocument.scrollWidth ).toBeLessThanOrEqual(
		record.mainDocument.clientWidth
	);
};

const capture = async ( {
	editor,
	page,
	row,
	state,
	target,
	viewport = DESKTOP,
} ) => {
	await page.setViewportSize( viewport );
	if ( target ) {
		await target.scrollIntoViewIfNeeded();
	}
	await settleCanvas( page, editor );
	const record = await collectCanvasRecord( page, editor, row, state );
	const basename = `${ row.toLowerCase() }-${ state }-${ viewport.width }x${
		viewport.height
	}`;
	await page.screenshot( {
		animations: 'disabled',
		path: path.join( AFTER, `${ basename }.png` ),
	} );
	fs.writeFileSync(
		path.join( MEASUREMENTS, `${ basename }.json` ),
		JSON.stringify( record, null, 2 )
	);
	assertContainment( record );
	return record;
};

test.describe( 'visual acceptance canvas evidence E01-E18', () => {
	test.beforeEach( async ( { admin, editor, page, requestUtils } ) => {
		ensureEvidenceDirectories();
		await requestUtils.activatePlugin( 'presswow-forms' );
		await page.setViewportSize( DESKTOP );
		await admin.createNewPost( {
			postType: 'pwforms_form',
			title: 'Canvas visual acceptance',
		} );
		await waitForEditor( page );
		await disableMotion( page, editor );
	} );

	test( 'E03 records the untouched new-form starter content', async ( {
		editor,
		page,
	} ) => {
		const starter = await page.evaluate( () => {
			const blocks = window.wp.data
				.select( 'core/block-editor' )
				.getBlocks();
			const flatten = ( items ) =>
				items.flatMap( ( block ) => [
					block.name,
					...flatten( block.innerBlocks || [] ),
				] );
			return flatten( blocks );
		} );
		expect( starter ).toContain( 'pwforms/page' );
		expect( starter ).toContain( 'pwforms/textfield' );
		expect( starter ).toContain( 'pwforms/buttons' );
		expect( starter ).toContain( 'pwforms/button' );
		const pageBlock = editor.canvas
			.locator( '.pwforms-page-editor' )
			.first();
		await expect( pageBlock ).toBeVisible();
		await capture( {
			editor,
			page,
			row: 'E03',
			state: 'new-form-starter',
			target: pageBlock,
		} );
	} );

	test( 'E01-E13 record desktop containment and authoring states', async ( {
		editor,
		page,
	} ) => {
		const fixture = await seedCanvasFixture( page );
		const pageBlock = editor.canvas
			.locator( '.pwforms-page-editor' )
			.first();
		await expect( pageBlock ).toBeVisible();
		const adjacentField = pageBlock
			.locator(
				':scope > .block-editor-inner-blocks > .block-editor-block-list__layout > .pwforms-field-editor + .pwforms-field-editor'
			)
			.first();
		await expect( adjacentField ).toBeVisible();
		const tokenProbeRecord = await adjacentField.evaluate( ( field ) => {
			const previous = field.previousElementSibling;
			if ( ! previous?.matches( '.pwforms-field-editor' ) ) {
				throw new Error( 'Expected an adjacent PressWOW field wrapper.' );
			}
			const measure = () => ( {
				marginBlockStart:
					window.getComputedStyle( field ).marginBlockStart,
				gap:
					Math.round(
						( field.getBoundingClientRect().top -
							previous.getBoundingClientRect().bottom ) *
							100
					) / 100,
			} );
			const baseline = measure();
			field.style.setProperty( '--pwforms-field-gap', '37px' );
			const overridden = measure();
			field.style.removeProperty( '--pwforms-field-gap' );
			const restored = measure();
			return { baseline, overridden, restored };
		} );
		expect( tokenProbeRecord.baseline ).toEqual( {
			marginBlockStart: '24px',
			gap: 24,
		} );
		expect( tokenProbeRecord.overridden ).toEqual( {
			marginBlockStart: '37px',
			gap: 37,
		} );
		expect( tokenProbeRecord.restored ).toEqual( {
			marginBlockStart: '24px',
			gap: 24,
		} );
		await page.evaluate( () =>
			window.wp.data.dispatch( 'core/block-editor' ).clearSelectedBlock()
		);
		await capture( {
			editor,
			page,
			row: 'E01',
			state: 'existing-unselected',
			target: pageBlock,
		} );

		await selectBlock( page, fixture.page );
		await capture( {
			editor,
			page,
			row: 'E02',
			state: 'page-selected',
			target: pageBlock,
		} );

		for ( const [ row, state, selector ] of [
			[ 'E04', 'textfield-types', '.pwforms-field-editor' ],
			[ 'E04', 'textarea-select', '.pwforms-field--textarea' ],
			[ 'E04', 'radio-checkbox', '.pwforms-field--radio-buttons' ],
			[ 'E10', 'required-optional', '.pwforms-field--textfield' ],
			[
				'E11',
				'empty-long-non-latin',
				'.pwforms-field--multiple-checkboxes',
			],
		] ) {
			const target = editor.canvas.locator( selector ).last();
			await expect( target ).toBeVisible();
			await capture( { editor, page, row, state, target } );
		}
		for ( let index = 0; index < fixture.columns.length; index++ ) {
			const columnGroup = editor.canvas.locator(
				`[data-block="${ fixture.columns[ index ] }"]`
			);
			await expect( columnGroup ).toBeVisible();
			await capture( {
				editor,
				page,
				row: 'E13',
				state: `form-columns-${ index + 2 }`,
				target: columnGroup,
			} );
		}
		const legacyColumnGroup = editor.canvas.locator(
			`[data-block="${ fixture.legacyColumns }"]`
		);
		await expect( legacyColumnGroup ).toBeVisible();
		await expect(
			legacyColumnGroup.locator( '.pwforms-form--label-top' )
		).toHaveCount( 2 );
		await capture( {
			editor,
			page,
			row: 'E13',
			state: 'form-columns-legacy-class-only',
			target: legacyColumnGroup,
		} );

		await selectBlock( page, fixture.buttons );
		const buttons = editor.canvas.locator( '.pwforms-buttons-editor' );
		await capture( {
			editor,
			page,
			row: 'E05',
			state: 'all-buttons-button-appender',
			target: buttons,
		} );
		await selectBlock( page, fixture.page );
		await capture( {
			editor,
			page,
			row: 'E05',
			state: 'page-appender',
			target: pageBlock,
		} );

		const textField = fixture.fields.find(
			( field ) => field.name === 'pwforms/textfield'
		);
		await page.evaluate( () =>
			window.wp.data.dispatch( 'core/block-editor' ).clearSelectedBlock()
		);
		await capture( {
			editor,
			page,
			row: 'E06',
			state: 'field-unselected',
			target: editor.canvas.locator( '.pwforms-field-editor' ).first(),
		} );
		await selectBlock( page, textField.clientId );
		await editor.canvas
			.locator( `[data-block="${ textField.clientId }"]` )
			.focus();
		await capture( {
			editor,
			page,
			row: 'E06',
			state: 'field-selected-focused',
			target: editor.canvas.locator( '.pwforms-field-editor' ).first(),
		} );

		const leftRecord = await capture( {
			editor,
			page,
			row: 'E07',
			state: 'labels-left-long-120',
			target: editor.canvas.locator(
				'.pwforms-field--multiple-checkboxes'
			),
		} );
		const leftStarts = leftRecord.pages[ 0 ].fields
			.filter(
				( field ) =>
					field.className.includes( 'pwforms-form--label-left' ) &&
					field.primaryControlStyle
			)
			.map( ( field ) => field.primaryControlStyle.box.x );
		expect(
			Math.max( ...leftStarts ) - Math.min( ...leftStarts )
		).toBeLessThanOrEqual( 1 );

		await setLabelPosition( page, 'top' );
		await capture( {
			editor,
			page,
			row: 'E08',
			state: 'labels-top',
			target: editor.canvas.locator( '.pwforms-field-editor' ).first(),
		} );
		await setLabelPosition( page, 'inside' );
		const emptyTextField = fixture.fields.find(
			( field ) =>
				field.name === 'pwforms/textfield' && field.label === ''
		);
		const emptyInsideControl = editor.canvas
			.locator( `[data-block="${ emptyTextField.clientId }"]` )
			.locator( '.pwforms-field__control [contenteditable="true"]' );
		await expect( emptyInsideControl ).toBeVisible();
		await expect( emptyInsideControl ).toHaveText( '' );
		await capture( {
			editor,
			page,
			row: 'E09',
			state: 'labels-in-field-empty',
			target: emptyInsideControl,
		} );

		await setLabelPosition( page, 'left' );
		const radio = fixture.fields.find(
			( field ) => field.name === 'pwforms/radio-buttons'
		);
		await selectBlock( page, radio.clientId );
		await editor.openDocumentSettingsSidebar();
		const sidebar = page.getByRole( 'region', { name: 'Editor settings' } );
		const optionsPanel = sidebar.getByRole( 'button', {
			name: 'Options',
			exact: true,
		} );
		await expect( optionsPanel ).toBeVisible();
		if (
			( await optionsPanel.getAttribute( 'aria-expanded' ) ) !== 'true'
		) {
			await optionsPanel.click();
		}
		const optionsTable = sidebar.locator( '.pwforms-options-table' );
		await expect( optionsTable ).toBeVisible();
		await expect(
			editor.canvas.locator(
				'.pwforms-field--radio-buttons [contenteditable="true"]'
			)
		).toHaveCount( 4 );
		await capture( {
			editor,
			page,
			row: 'E12',
			state: 'choice-canvas-and-inspector',
			target: editor.canvas.locator( '.pwforms-field--radio-buttons' ),
		} );

		const dropdown = fixture.fields.find(
			( field ) => field.name === 'pwforms/dropdown'
		);
		await selectBlock( page, dropdown.clientId );
		const dropdownCanvas = editor.canvas.locator(
			`[data-block="${ dropdown.clientId }"] .pwforms-field--dropdown`
		);
		await expect( dropdownCanvas ).toBeVisible();
		await expect(
			dropdownCanvas.locator( '[contenteditable="true"]' )
		).toHaveCount( 2 );
		await expect(
			dropdownCanvas.locator(
				'.pwforms-options-table, .pwforms-field__choice'
			)
		).toHaveCount( 0 );
		await expect( dropdownCanvas.getByText( 'Crème brûlée' ) ).toHaveCount(
			0
		);
		await expect( optionsTable ).toHaveCount( 0 );
		const manageOptions = page.getByRole( 'button', {
			name: 'Manage options',
			exact: true,
		} );
		await expect( manageOptions ).toBeVisible();
		await expect( manageOptions ).toHaveAttribute(
			'aria-haspopup',
			'dialog'
		);
		const manageOptionsBox = await manageOptions.boundingBox();
		expect( manageOptionsBox.height ).toBe( 40 );
	} );

	test( 'E14-E18 record each responsive boundary and keyboard focus', async ( {
		editor,
		page,
	} ) => {
		const fixture = await seedCanvasFixture( page );
		await selectBlock( page, fixture.page );
		const pageBlock = editor.canvas
			.locator( '.pwforms-page-editor' )
			.first();
		for ( const [ row, state, viewport ] of [
			[ 'E14', 'selected-page', { width: 783, height: 900 } ],
			[ 'E15', 'selected-page', { width: 782, height: 900 } ],
			[ 'E16', 'selected-page', { width: 781, height: 900 } ],
			[ 'E16', 'selected-page-keyboard', { width: 320, height: 800 } ],
			[
				'E18',
				'reflow-equivalent-200-percent',
				{ width: 720, height: 900 },
			],
		] ) {
			if ( viewport.width === 320 ) {
				await selectBlock( page, fixture.buttons );
				const appender = editor.canvas
					.locator(
						'.pwforms-buttons-editor .block-list-appender button'
					)
					.first();
				await expect( appender ).toBeVisible();
				await appender.focus();
			}
			await capture( {
				editor,
				page,
				row,
				state,
				target:
					viewport.width === 320
						? editor.canvas.locator( '.pwforms-buttons-editor' )
						: pageBlock,
				viewport,
			} );
		}
	} );

	test( 'E17 records logical spacing and appender separation in a WordPress right-to-left locale', async ( {
		editor,
		page,
		requestUtils,
	} ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/settings',
			data: { language: 'ar' },
		} );
		try {
			await page.reload();
			await waitForEditor( page );
			await disableMotion( page, editor );
			const fixture = await seedCanvasFixture( page );
			await selectBlock( page, fixture.buttons );
			const record = await capture( {
				editor,
				page,
				row: 'E17',
				state: 'rtl-buttons-and-appender',
				target: editor.canvas.locator( '.pwforms-buttons-editor' ),
			} );
			expect( record.mainDirection ).toBe( 'rtl' );
			expect( record.direction ).toBe( 'rtl' );
			expect( record.mainDocument.scrollWidth ).toBeLessThanOrEqual(
				record.mainDocument.clientWidth
			);
			expect( record.pages[ 0 ].logicalGaps.paddingStart ).toBeCloseTo(
				record.pages[ 0 ].logicalGaps.paddingEnd,
				0
			);
		} finally {
			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: { language: '' },
			} );
		}
	} );
} );
