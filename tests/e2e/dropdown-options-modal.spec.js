/**
 * Dropdown-options modal behavior and visual-acceptance evidence (O01-O06).
 *
 * The screenshots are intentionally full-viewport records. JSON companions
 * preserve the geometry, computed styles, focus state, option values, and
 * overflow facts required to review the same states without inference.
 *
 * @package
 */

const fs = require( 'fs' );
const path = require( 'path' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const AFTER = path.join( __dirname, 'artifacts', 'visual-acceptance', 'after' );
const MEASUREMENTS = path.join( AFTER, 'measurements' );
const DESKTOP = { width: 1440, height: 1000 };
const LONG_LABEL =
	'An intentionally long option label that remains editable: Crème brûlée — الخيار العربي — 日本語の選択肢';
const INITIAL_OPTIONS = [
	{
		value: 'ch',
		label: 'Switzerland',
		integrationProperty: 'preserve-me',
	},
	{ value: 'de', label: 'Germany' },
	{ value: 'accented', label: 'Crème brûlée' },
	{ value: 'arabic', label: 'الخيار العربي' },
];

test.describe.configure( { mode: 'serial' } );

const ensureEvidenceDirectories = () => {
	fs.mkdirSync( MEASUREMENTS, { recursive: true } );
};

const writeRecord = ( name, value ) => {
	fs.writeFileSync(
		path.join( MEASUREMENTS, `${ name }.json` ),
		`${ JSON.stringify( value, null, 2 ) }\n`
	);
};

const settle = async ( page, editor ) => {
	await page.addStyleTag( {
		content:
			'*,*::before,*::after{animation-delay:0s!important;animation-duration:0s!important;caret-color:transparent!important;transition-delay:0s!important;transition-duration:0s!important}',
	} );
	await page.evaluate( async () => {
		await document.fonts.ready;
		await new Promise( ( resolve ) =>
			window.requestAnimationFrame( () =>
				window.requestAnimationFrame( resolve )
			)
		);
	} );
	if ( await page.locator( 'iframe[name="editor-canvas"]' ).count() ) {
		await editor.canvas.locator( 'head' ).evaluate( ( head ) => {
			if ( head.querySelector( '[data-pwforms-dropdown-evidence]' ) ) {
				return;
			}
			const style = head.ownerDocument.createElement( 'style' );
			style.dataset.pwformsDropdownEvidence = 'true';
			style.textContent =
				'*,*::before,*::after{animation-delay:0s!important;animation-duration:0s!important;caret-color:transparent!important;transition-delay:0s!important;transition-duration:0s!important}';
			head.appendChild( style );
		} );
		await editor.canvas.locator( 'body' ).evaluate( async ( body ) => {
			await body.ownerDocument.fonts.ready;
			await new Promise( ( resolve ) =>
				body.ownerDocument.defaultView.requestAnimationFrame( () =>
					body.ownerDocument.defaultView.requestAnimationFrame(
						resolve
					)
				)
			);
		} );
	}
};

const elementRecord = async ( locator ) => {
	if ( 0 === ( await locator.count() ) ) {
		return null;
	}
	return locator.first().evaluate( ( element ) => {
		const rect = element.getBoundingClientRect();
		const style = window.getComputedStyle( element );
		const round = ( value ) => Math.round( value * 100 ) / 100;
		return {
			tagName: element.tagName.toLowerCase(),
			className: element.className,
			id: element.id,
			text: element.textContent.trim(),
			value: 'value' in element ? element.value : null,
			attributes: {
				ariaDescribedby: element.getAttribute( 'aria-describedby' ),
				ariaHaspopup: element.getAttribute( 'aria-haspopup' ),
				ariaInvalid: element.getAttribute( 'aria-invalid' ),
				ariaLabel: element.getAttribute( 'aria-label' ),
				ariaLabelledby: element.getAttribute( 'aria-labelledby' ),
				checked: 'checked' in element ? element.checked : null,
				disabled: element.disabled || false,
				name: 'name' in element ? element.name : null,
				role: element.getAttribute( 'role' ),
				tabIndex: element.tabIndex,
			},
			box: {
				x: round( rect.x ),
				y: round( rect.y ),
				width: round( rect.width ),
				height: round( rect.height ),
				top: round( rect.top ),
				right: round( rect.right ),
				bottom: round( rect.bottom ),
				left: round( rect.left ),
			},
			style: {
				backgroundColor: style.backgroundColor,
				border: style.border,
				borderRadius: style.borderRadius,
				boxShadow: style.boxShadow,
				boxSizing: style.boxSizing,
				direction: style.direction,
				display: style.display,
				fontFamily: style.fontFamily,
				fontSize: style.fontSize,
				fontWeight: style.fontWeight,
				flexWrap: style.flexWrap,
				gap: style.gap,
				gridTemplateColumns: style.gridTemplateColumns,
				height: style.height,
				lineHeight: style.lineHeight,
				overflowX: style.overflowX,
				overflowY: style.overflowY,
				padding: style.padding,
				paddingInlineEnd: style.paddingInlineEnd,
				paddingInlineStart: style.paddingInlineStart,
				whiteSpace: style.whiteSpace,
				width: style.width,
			},
			scroll: {
				clientHeight: element.clientHeight,
				clientWidth: element.clientWidth,
				scrollHeight: element.scrollHeight,
				scrollLeft: element.scrollLeft,
				scrollTop: element.scrollTop,
				scrollWidth: element.scrollWidth,
			},
		};
	} );
};

const activeElementRecord = async ( page ) =>
	page.evaluate( () => {
		const active = document.documentElement.ownerDocument.activeElement;
		return {
			ariaLabel: active?.getAttribute?.( 'aria-label' ) || '',
			className: active?.className || '',
			id: active?.id || '',
			insideModal: !! active?.closest?.(
				'.pwforms-dropdown-options-modal'
			),
			tagName: active?.tagName?.toLowerCase() || '',
			text: active?.textContent?.trim() || '',
		};
	} );

const evidenceContext = async ( page ) => ( {
	viewport: page.viewportSize(),
	devicePixelRatio: await page.evaluate( () => window.devicePixelRatio ),
} );

const getDropdownAttributes = async ( page ) =>
	page.evaluate( () => {
		const flatten = ( blocks ) =>
			blocks.flatMap( ( block ) => [
				block,
				...flatten( block.innerBlocks || [] ),
			] );
		const dropdown = flatten(
			window.wp.data.select( 'core/block-editor' ).getBlocks()
		).find( ( block ) => 'pwforms/dropdown' === block.name );
		if ( ! dropdown ) {
			throw new Error( 'Dropdown block is not present in the editor.' );
		}
		return {
			defaultMode: dropdown.attributes.defaultMode || 'option',
			defaultValue: dropdown.attributes.defaultValue || '',
			fieldKey: dropdown.attributes.fieldKey || '',
			label: dropdown.attributes.label || '',
			options: dropdown.attributes.options,
			placeholder: dropdown.attributes.placeholder || '',
			showPlaceholder: dropdown.attributes.showPlaceholder !== false,
		};
	} );

const seedDropdownFixture = async ( page ) =>
	page.evaluate( ( options ) => {
		const { createBlock } = window.wp.blocks;
		const dropdown = createBlock( 'pwforms/dropdown', {
			defaultValue: 'de',
			fieldKey: 'country',
			label: 'Country',
			options,
			placeholder: 'Choose a country',
			showPlaceholder: true,
		} );
		const text = createBlock( 'pwforms/textfield', {
			fieldKey: 'name',
			label: 'Name',
			placeholder: 'Your name',
		} );
		const buttons = createBlock( 'pwforms/buttons', {}, [
			createBlock( 'pwforms/button', {
				action: 'submit',
				text: 'Submit',
			} ),
		] );
		const formPage = createBlock(
			'pwforms/page',
			{ pageIndex: 0, pageKey: 'dropdown-options-evidence' },
			[ text, dropdown, buttons ]
		);
		const blockEditor = window.wp.data.dispatch( 'core/block-editor' );
		blockEditor.resetBlocks( [ formPage ] );
		blockEditor.selectBlock( dropdown.clientId );
	}, INITIAL_OPTIONS );

const waitForEditor = async ( page ) => {
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockType( 'pwforms/dropdown' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/page' ) &&
			window.wp?.data?.select( 'core/block-editor' )
	);
};

const createEditorFixture = async ( { admin, editor, page }, title ) => {
	await page.setViewportSize( DESKTOP );
	await admin.createNewPost( { postType: 'pwforms_form', title } );
	await waitForEditor( page );
	await seedDropdownFixture( page );
	await editor.openDocumentSettingsSidebar();
	await settle( page, editor );
	const trigger = page.getByRole( 'button', {
		name: 'Manage options',
		exact: true,
	} );
	await expect( trigger ).toBeVisible();
	return trigger;
};

const openOptionsModal = async ( page, editor ) => {
	const trigger = page.getByRole( 'button', {
		name: 'Manage options',
		exact: true,
	} );
	await expect( trigger ).toBeVisible();
	await trigger.click();
	const modal = page.locator( '.pwforms-dropdown-options-modal' );
	await expect( modal ).toBeVisible();
	await settle( page, editor );
	return { modal, trigger };
};

const modalRecord = async ( page, modal, trigger ) => {
	const rows = modal.locator( '.pwforms-dropdown-options-modal__row' );
	const controls = modal.locator(
		'.pwforms-dropdown-options-modal__body input, .pwforms-dropdown-options-modal__body button'
	);
	const rowRecord = async ( row ) => {
		const orderButtons = row
			.locator( '.pwforms-dropdown-options-modal__order' )
			.getByRole( 'button' );
		return {
			box: await elementRecord( row ),
			domOrder: await row.evaluate( ( element ) =>
				Array.from( element.querySelectorAll( 'input, button' ) ).map(
					( control ) =>
						'INPUT' === control.tagName ? control.type : 'button'
				)
			),
			labelCell: await elementRecord(
				row.locator( '.pwforms-dropdown-options-modal__label' )
			),
			labelInput: await elementRecord(
				row
					.locator( '.pwforms-dropdown-options-modal__label' )
					.locator( 'input' )
			),
			orderButtons: await Promise.all(
				Array.from(
					{ length: await orderButtons.count() },
					( unused, index ) =>
						elementRecord( orderButtons.nth( index ) )
				)
			),
			orderCell: await elementRecord(
				row.locator( '.pwforms-dropdown-options-modal__order' )
			),
			removeButton: await elementRecord(
				row
					.locator( '.pwforms-dropdown-options-modal__remove' )
					.getByRole( 'button' )
			),
			removeCell: await elementRecord(
				row.locator( '.pwforms-dropdown-options-modal__remove' )
			),
			valueCell: await elementRecord(
				row.locator( '.pwforms-dropdown-options-modal__value' )
			),
			valueInput: await elementRecord(
				row
					.locator( '.pwforms-dropdown-options-modal__value' )
					.locator( 'input' )
			),
		};
	};
	return {
		activeElement: await activeElementRecord( page ),
		body: await elementRecord(
			modal.locator( '.pwforms-dropdown-options-modal__body' )
		),
		content: await elementRecord(
			modal.locator( '.components-modal__content' )
		),
		controls: await Promise.all(
			Array.from( { length: await controls.count() }, ( unused, index ) =>
				elementRecord( controls.nth( index ) )
			)
		),
		direction: await modal.evaluate(
			( element ) => window.getComputedStyle( element ).direction
		),
		document: await page.evaluate( () => ( {
			bodyClientWidth: document.body.clientWidth,
			bodyScrollWidth: document.body.scrollWidth,
			documentClientWidth: document.documentElement.clientWidth,
			documentScrollWidth: document.documentElement.scrollWidth,
			height: window.innerHeight,
			width: window.innerWidth,
		} ) ),
		footer: await elementRecord(
			modal.locator( '.pwforms-dropdown-options-modal__footer' )
		),
		footerButtons: await Promise.all( [
			elementRecord(
				modal.getByRole( 'button', { name: 'Cancel', exact: true } )
			),
			elementRecord(
				modal.getByRole( 'button', { name: 'Apply', exact: true } )
			),
		] ),
		header: await elementRecord(
			modal.locator( '.components-modal__header' )
		),
		intro: await elementRecord(
			modal.locator( '.pwforms-dropdown-options-modal__intro' )
		),
		introDescription: await elementRecord(
			modal.locator( '.pwforms-dropdown-options-modal__intro p' )
		),
		introTitle: await elementRecord(
			modal.locator( '.pwforms-dropdown-options-modal__intro h2' )
		),
		legend: await elementRecord(
			modal.locator( '.pwforms-dropdown-options-modal__legend' )
		),
		layout: await elementRecord(
			modal.locator( '.pwforms-dropdown-options-modal__layout' )
		),
		modal: await elementRecord( modal ),
		opener: await elementRecord( trigger ),
		options: await Promise.all(
			Array.from(
				{ length: await rows.count() },
				async ( unused, index ) => ( {
					label: await rows
						.nth( index )
						.locator(
							'.pwforms-dropdown-options-modal__label input'
						)
						.inputValue(),
					value: await rows
						.nth( index )
						.locator(
							'.pwforms-dropdown-options-modal__value input'
						)
						.inputValue(),
				} )
			)
		),
		rows: await Promise.all(
			Array.from( { length: await rows.count() }, ( unused, index ) =>
				rowRecord( rows.nth( index ) )
			)
		),
		table: await elementRecord(
			modal.locator( '.pwforms-dropdown-options-modal__table' )
		),
		tableHeader: await elementRecord(
			modal.locator( '.pwforms-dropdown-options-modal__header' )
		),
		tableScroll: await elementRecord(
			modal.locator( '.pwforms-dropdown-options-modal__table-scroll' )
		),
	};
};

const canvasRecord = async ( page, editor, trigger ) => {
	const canvas = await editor.canvas
		.locator( '.pwforms-field--dropdown' )
		.evaluate( ( dropdown ) => {
			const box = ( element ) => {
				const rect = element.getBoundingClientRect();
				return {
					bottom: rect.bottom,
					height: rect.height,
					left: rect.left,
					right: rect.right,
					top: rect.top,
					width: rect.width,
					x: rect.x,
					y: rect.y,
				};
			};
			const wrapper = dropdown.closest( '.pwforms-field-editor' );
			const previous = wrapper?.previousElementSibling;
			const editable = Array.from(
				dropdown.querySelectorAll( '[contenteditable="true"]' )
			);
			const control = dropdown.querySelector(
				'.pwforms-dropdown-editor__control'
			);
			return {
				box: box( dropdown ),
				control: box( control ),
				controlRole: control.getAttribute( 'role' ),
				editableCount: editable.length,
				editableText: editable.map( ( element ) =>
					element.textContent.trim()
				),
				fallback:
					dropdown.querySelector( '.pwforms-dropdown-editor__value' )
						?.textContent || '',
				gapFromPrevious: previous?.matches( '.pwforms-field-editor' )
					? wrapper.getBoundingClientRect().top -
					  previous.getBoundingClientRect().bottom
					: null,
				horizontalOverflow:
					dropdown.scrollWidth > dropdown.clientWidth + 1,
				optionEditorCount: dropdown.querySelectorAll(
					'.pwforms-options-table, .pwforms-field__choice'
				).length,
			};
		} );
	return {
		canvas,
		document: await page.evaluate( () => ( {
			clientWidth: document.documentElement.clientWidth,
			scrollWidth: document.documentElement.scrollWidth,
		} ) ),
		opener: await elementRecord( trigger ),
	};
};

const captureCanvas = async ( page, editor, trigger, name ) => {
	await settle( page, editor );
	const record = {
		...( await evidenceContext( page ) ),
		...( await canvasRecord( page, editor, trigger ) ),
	};
	await page.screenshot( { path: path.join( AFTER, `${ name }.png` ) } );
	writeRecord( name, record );
	return record;
};

const captureModal = async ( page, editor, modal, trigger, name ) => {
	await settle( page, editor );
	const record = {
		...( await evidenceContext( page ) ),
		...( await modalRecord( page, modal, trigger ) ),
	};
	record.logicalStart = dropdownLogicalStartRecord( record );
	await page.screenshot( { path: path.join( AFTER, `${ name }.png` ) } );
	writeRecord( name, record );
	return record;
};

const expectNoHorizontalOverflow = ( record ) => {
	expect( record.header.box.left ).toBe( record.modal.box.left );
	expect( record.header.box.right ).toBe( record.modal.box.right );
	expect( record.header.box.top ).toBe( record.modal.box.top );
	expect( record.header.box.bottom ).toBe( record.content.box.top );
	expect(
		record.intro.box.left - record.modal.box.left
	).toBeGreaterThanOrEqual( 16 );
	expect(
		record.modal.box.right - record.intro.box.right
	).toBeGreaterThanOrEqual( 16 );
	expect(
		record.footerButtons[ 0 ].box.left - record.modal.box.left
	).toBeGreaterThanOrEqual( 16 );
	expect(
		record.modal.box.right - record.footerButtons[ 1 ].box.right
	).toBeGreaterThanOrEqual( 16 );
	expect( record.document.documentScrollWidth ).toBeLessThanOrEqual(
		record.document.documentClientWidth
	);
	expect( record.document.bodyScrollWidth ).toBeLessThanOrEqual(
		record.document.bodyClientWidth
	);
	expect( record.modal.scroll.scrollWidth ).toBeLessThanOrEqual(
		record.modal.scroll.clientWidth + 1
	);
	expect( record.tableScroll.box.left ).toBeGreaterThanOrEqual(
		record.body.box.left - 1
	);
	expect( record.tableScroll.box.right ).toBeLessThanOrEqual(
		record.body.box.right + 1
	);
};

function dropdownLogicalStartRecord( record ) {
	const logicalBorderStart = ( item ) =>
		'rtl' === record.direction ? item.box.right : item.box.left;
	const logicalContentStart = ( item ) => {
		const padding = Number.parseFloat( item.style.paddingInlineStart ) || 0;
		return 'rtl' === record.direction
			? item.box.right - padding
			: item.box.left + padding;
	};
	const starts = {
		body: logicalContentStart( record.body ),
		intro: logicalBorderStart( record.intro ),
		introTitle: logicalBorderStart( record.introTitle ),
		introDescription: logicalBorderStart( record.introDescription ),
		tableScroll: logicalBorderStart( record.tableScroll ),
		footer: logicalContentStart( record.footer ),
	};
	const values = Object.values( starts );

	return {
		direction: record.direction,
		starts,
		spread: Math.max( ...values ) - Math.min( ...values ),
	};
}

const expectDropdownLogicalStartsToAlign = ( record ) => {
	const alignment =
		record.logicalStart || dropdownLogicalStartRecord( record );
	expect( alignment.spread ).toBeLessThanOrEqual( 1 );
	return alignment;
};

const expectNaturalIntroSpacing = ( record ) => {
	const gap = record.introDescription.box.top - record.introTitle.box.bottom;
	const titleLineHeight = Number.parseFloat(
		record.introTitle.style.lineHeight
	);
	expect( gap ).toBeGreaterThanOrEqual( 7 );
	expect( gap ).toBeLessThanOrEqual( 9 );
	expect( record.introTitle.box.height ).toBeLessThanOrEqual(
		titleLineHeight + 1
	);
};

const expectRowControlOrder = ( row ) => {
	expect( row.domOrder ).toEqual( [
		'text',
		'text',
		'button',
		'button',
		'button',
	] );
};

const expectOneLineRows = ( record ) => {
	for ( const row of record.rows ) {
		expectRowControlOrder( row );
		expect( row.box.scroll.scrollHeight ).toBeLessThanOrEqual(
			row.box.scroll.clientHeight + 1
		);
		expect( row.labelInput.box.top ).toBeCloseTo(
			row.valueInput.box.top,
			0
		);
		expect( row.labelInput.box.bottom ).toBeCloseTo(
			row.valueInput.box.bottom,
			0
		);
		for ( const action of [ ...row.orderButtons, row.removeButton ] ) {
			expect( action.box.top ).toBeCloseTo( row.labelInput.box.top, 0 );
			expect( action.box.bottom ).toBeCloseTo(
				row.labelInput.box.bottom,
				0
			);
		}
	}
};

const expectVisualColumnOrder = ( row, direction = 'ltr' ) => {
	const cells = [
		row.labelCell,
		row.valueCell,
		row.orderCell,
		row.removeCell,
	];
	for ( let index = 0; index < cells.length - 1; index++ ) {
		if ( 'rtl' === direction ) {
			expect( cells[ index ].box.left ).toBeGreaterThan(
				cells[ index + 1 ].box.left
			);
		} else {
			expect( cells[ index ].box.left ).toBeLessThan(
				cells[ index + 1 ].box.left
			);
		}
	}
};

const expectDesktopShell = ( record ) => {
	expect( record.modal.box.width ).toBe( 750 );
	expect( record.modal.box.height ).toBe( 700 );
	expectNoHorizontalOverflow( record );
	expectDropdownLogicalStartsToAlign( record );
	expectNaturalIntroSpacing( record );
	expect( record.tableScroll.scroll.scrollWidth ).toBeLessThanOrEqual(
		record.tableScroll.scroll.clientWidth
	);
};

const expectSameShell = ( first, second ) => {
	expect( second.modal.box ).toEqual( first.modal.box );
	expect( second.content.box ).toEqual( first.content.box );
};

const selectDropdownBlock = async ( page ) => {
	await page.evaluate( () => {
		const flatten = ( blocks ) =>
			blocks.flatMap( ( block ) => [
				block,
				...flatten( block.innerBlocks || [] ),
			] );
		const dropdown = flatten(
			window.wp.data.select( 'core/block-editor' ).getBlocks()
		).find( ( block ) => 'pwforms/dropdown' === block.name );
		window.wp.data
			.dispatch( 'core/block-editor' )
			.selectBlock( dropdown.clientId );
	} );
};

const optionRows = ( modal ) =>
	modal.locator( '.pwforms-dropdown-options-modal__row' );

const optionLabelInput = ( modal, index ) =>
	optionRows( modal )
		.nth( index )
		.locator( '.pwforms-dropdown-options-modal__label input' );

const optionValueInput = ( modal, index ) =>
	optionRows( modal )
		.nth( index )
		.locator( '.pwforms-dropdown-options-modal__value input' );

test.describe( 'Dropdown options modal O01-O06', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		ensureEvidenceDirectories();
		await requestUtils.activatePlugin( 'presswow-forms' );
	} );

	test( 'O01-O03/O05 prove allocation, draft isolation, one-step persistence, frontend rendering, and submission allow-list', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const trigger = await createEditorFixture(
			{ admin, editor, page },
			'Dropdown options behavior evidence'
		);

		await expect( trigger ).toHaveAttribute( 'aria-haspopup', 'dialog' );
		await expect( trigger ).toHaveClass( /is-secondary/ );
		const triggerGeometry = await trigger.evaluate( ( button ) => {
			const rect = button.getBoundingClientRect();
			const parent = button.parentElement;
			const parentRect = parent.getBoundingClientRect();
			const parentStyle = window.getComputedStyle( parent );
			return {
				height: rect.height,
				parentContentWidth:
					parentRect.width -
					parseFloat( parentStyle.paddingInlineStart ) -
					parseFloat( parentStyle.paddingInlineEnd ),
				width: rect.width,
			};
		} );
		expect( triggerGeometry.height ).toBe( 40 );
		expect( triggerGeometry.width ).toBeCloseTo(
			triggerGeometry.parentContentWidth,
			0
		);

		const initialCanvas = await captureCanvas(
			page,
			editor,
			trigger,
			'e12-o01-dropdown-canvas-trigger-1440x1000'
		);
		// The authored default replaces the placeholder in the canvas. The
		// placeholder remains editable in Settings.
		expect( initialCanvas.canvas.editableCount ).toBe( 1 );
		expect( initialCanvas.canvas.editableText ).toEqual( [ 'Country' ] );
		expect( initialCanvas.canvas.fallback.trim() ).toBe( 'Germany' );
		expect( initialCanvas.canvas.optionEditorCount ).toBe( 0 );
		expect( initialCanvas.canvas.gapFromPrevious ).toBe( 24 );
		expect( initialCanvas.canvas.horizontalOverflow ).toBe( false );

		const sidebar = page.getByRole( 'region', { name: 'Editor settings' } );
		await sidebar
			.getByRole( 'checkbox', { name: 'Show placeholder option' } )
			.uncheck();
		await expect
			.poll( () => getDropdownAttributes( page ) )
			.toMatchObject( {
				showPlaceholder: false,
			} );
		const placeholderOff = await captureCanvas(
			page,
			editor,
			trigger,
			'o01-placeholder-off-preview-1440x1000'
		);
		expect( placeholderOff.canvas.editableCount ).toBe( 1 );
		expect( placeholderOff.canvas.fallback.trim() ).toBe( 'Germany' );
		expect( placeholderOff.canvas.optionEditorCount ).toBe( 0 );

		const beforeDraft = await getDropdownAttributes( page );
		let opened = await openOptionsModal( page, editor );
		await optionLabelInput( opened.modal, 0 ).fill( 'Cancelled' );
		await opened.modal
			.getByRole( 'button', { name: 'Cancel', exact: true } )
			.click();
		await expect( opened.modal ).toBeHidden();
		await expect( trigger ).toBeFocused();
		expect( await getDropdownAttributes( page ) ).toEqual( beforeDraft );

		opened = await openOptionsModal( page, editor );
		await optionLabelInput( opened.modal, 0 ).fill( 'Escaped' );
		await page.keyboard.press( 'Escape' );
		await expect( opened.modal ).toBeHidden();
		await expect( trigger ).toBeFocused();
		expect( await getDropdownAttributes( page ) ).toEqual( beforeDraft );

		opened = await openOptionsModal( page, editor );
		await optionLabelInput( opened.modal, 0 ).fill( 'Closed' );
		await opened.modal
			.getByRole( 'button', { name: 'Close', exact: true } )
			.click();
		await expect( opened.modal ).toBeHidden();
		await expect( trigger ).toBeFocused();
		expect( await getDropdownAttributes( page ) ).toEqual( beforeDraft );

		opened = await openOptionsModal( page, editor );
		const initialModal = await modalRecord( page, opened.modal, trigger );
		expectDesktopShell( initialModal );
		expect( initialModal.rows ).toHaveLength( INITIAL_OPTIONS.length );
		expect( initialModal.legend.text ).toBe( 'Dropdown options' );
		expect( initialModal.tableScroll.attributes.tabIndex ).toBe( 0 );
		expect(
			initialModal.tableScroll.attributes.ariaLabel ||
				initialModal.tableScroll.attributes.ariaLabelledby
		).toBeTruthy();
		await expect( opened.modal.getByRole( 'radio' ) ).toHaveCount( 0 );
		await expect(
			opened.modal.getByRole( 'button', { name: 'Clear', exact: true } )
		).toHaveCount( 0 );
		await expect( opened.modal.getByRole( 'combobox' ) ).toHaveCount( 0 );
		expectOneLineRows( initialModal );
		expectVisualColumnOrder( initialModal.rows[ 0 ] );
		expect( await getDropdownAttributes( page ) ).toEqual( beforeDraft );
		await opened.modal
			.getByRole( 'button', { name: 'Cancel', exact: true } )
			.click();
		await expect( opened.modal ).toBeHidden();
		expect( await getDropdownAttributes( page ) ).toEqual( beforeDraft );

		opened = await openOptionsModal( page, editor );

		await opened.modal
			.getByRole( 'button', { name: 'Remove option 2' } )
			.click();
		await opened.modal
			.locator( '.pwforms-dropdown-options-modal__body' )
			.evaluate( ( body ) => {
				body.scrollTop = body.scrollHeight;
			} );
		const defaultRemoved = await captureModal(
			page,
			editor,
			opened.modal,
			trigger,
			'o02-default-removal-1440x1000'
		);
		expectDesktopShell( defaultRemoved );
		expectSameShell( initialModal, defaultRemoved );
		await opened.modal
			.getByRole( 'button', { name: 'Apply', exact: true } )
			.click();
		await expect( opened.modal ).toBeHidden();
		await expect( trigger ).toBeFocused();
		await expect
			.poll( () => getDropdownAttributes( page ) )
			.toMatchObject( {
				defaultValue: '',
				options: [
					INITIAL_OPTIONS[ 0 ],
					INITIAL_OPTIONS[ 2 ],
					INITIAL_OPTIONS[ 3 ],
				],
			} );

		await page.evaluate( () =>
			window.wp.data.dispatch( 'core/editor' ).undo()
		);
		await expect
			.poll( () => getDropdownAttributes( page ) )
			.toEqual( beforeDraft );
		await page.evaluate( () =>
			window.wp.data.dispatch( 'core/editor' ).redo()
		);
		await expect
			.poll( () => getDropdownAttributes( page ) )
			.toMatchObject( {
				defaultValue: '',
				options: [
					INITIAL_OPTIONS[ 0 ],
					INITIAL_OPTIONS[ 2 ],
					INITIAL_OPTIONS[ 3 ],
				],
			} );
		await page.evaluate( () =>
			window.wp.data.dispatch( 'core/editor' ).undo()
		);
		await expect
			.poll( () => getDropdownAttributes( page ) )
			.toEqual( beforeDraft );

		opened = await openOptionsModal( page, editor );
		await optionValueInput( opened.modal, 1 ).fill( 'de-renamed' );
		await opened.modal
			.getByRole( 'button', { name: 'Move option 2 up' } )
			.click();
		await expect( optionLabelInput( opened.modal, 0 ) ).toHaveValue(
			'Germany'
		);
		await opened.modal
			.getByRole( 'button', { name: 'Remove option 3' } )
			.click();
		await opened.modal
			.getByRole( 'button', { name: 'Add option', exact: true } )
			.click();
		await optionLabelInput(
			opened.modal,
			( await optionRows( opened.modal ).count() ) - 1
		).fill( LONG_LABEL );
		await optionValueInput(
			opened.modal,
			( await optionRows( opened.modal ).count() ) - 1
		).fill( 'global-response' );
		await opened.modal
			.locator( '.pwforms-dropdown-options-modal__body' )
			.evaluate( ( body ) => {
				body.scrollTop = body.scrollHeight;
			} );
		const longListModal = await captureModal(
			page,
			editor,
			opened.modal,
			trigger,
			'o02-edited-long-list-1440x1000'
		);
		expectDesktopShell( longListModal );
		expectSameShell( initialModal, longListModal );
		expectOneLineRows( longListModal );
		expect( longListModal.options ).toEqual( [
			{ label: 'Germany', value: 'de-renamed' },
			{ label: 'Switzerland', value: 'ch' },
			{ label: 'الخيار العربي', value: 'arabic' },
			{ label: LONG_LABEL, value: 'global-response' },
		] );

		const attributesBeforeInvalidApply =
			await getDropdownAttributes( page );
		await optionLabelInput( opened.modal, 0 ).fill( '' );
		await opened.modal
			.getByRole( 'button', { name: 'Apply', exact: true } )
			.click();
		await expect( opened.modal ).toBeVisible();
		await expect( optionLabelInput( opened.modal, 0 ) ).toBeFocused();
		await expect( optionLabelInput( opened.modal, 0 ) ).toHaveAttribute(
			'aria-invalid',
			'true'
		);
		await expect(
			opened.modal.getByText( 'Fix the option errors below.' )
		).toBeVisible();
		expect( await getDropdownAttributes( page ) ).toEqual(
			attributesBeforeInvalidApply
		);
		await opened.modal
			.locator( '.pwforms-dropdown-options-modal__body' )
			.evaluate( ( body ) => {
				body.scrollTop = 0;
			} );
		await expect( optionLabelInput( opened.modal, 0 ) ).toBeFocused();
		const invalidModal = await captureModal(
			page,
			editor,
			opened.modal,
			trigger,
			'o03-validation-1440x1000'
		);
		expectDesktopShell( invalidModal );
		expectSameShell( initialModal, invalidModal );
		expectOneLineRows( invalidModal );
		expectVisualColumnOrder( invalidModal.rows[ 0 ] );

		await optionLabelInput( opened.modal, 0 ).fill( 'Germany' );
		await opened.modal
			.getByRole( 'button', { name: 'Remove option 4' } )
			.click();
		await opened.modal
			.getByRole( 'button', { name: 'Remove option 3' } )
			.click();
		await expect(
			opened.modal.getByRole( 'button', { name: 'Remove option 1' } )
		).toBeDisabled();
		await expect(
			opened.modal.getByRole( 'button', { name: 'Remove option 2' } )
		).toBeDisabled();
		await opened.modal
			.getByRole( 'button', { name: 'Add option', exact: true } )
			.click();
		await opened.modal
			.getByRole( 'button', { name: 'Add option', exact: true } )
			.click();
		await optionLabelInput( opened.modal, 2 ).fill( 'الخيار العربي' );
		await optionValueInput( opened.modal, 2 ).fill( 'arabic' );
		await optionLabelInput( opened.modal, 3 ).fill( LONG_LABEL );
		await optionValueInput( opened.modal, 3 ).fill( 'global-response' );
		await opened.modal
			.getByRole( 'button', { name: 'Apply', exact: true } )
			.focus();
		await page.keyboard.press( 'Tab' );
		expect( ( await activeElementRecord( page ) ).insideModal ).toBe(
			true
		);
		await opened.modal
			.getByRole( 'button', { name: 'Close', exact: true } )
			.focus();
		await page.keyboard.press( 'Shift+Tab' );
		expect( ( await activeElementRecord( page ) ).insideModal ).toBe(
			true
		);
		await opened.modal
			.getByRole( 'button', { name: 'Apply', exact: true } )
			.focus();
		const focusRecord = await captureModal(
			page,
			editor,
			opened.modal,
			trigger,
			'o05-focus-trap-1440x1000'
		);
		expect( focusRecord.activeElement.insideModal ).toBe( true );
		expect( focusRecord.activeElement.text ).toBe( 'Apply' );

		await opened.modal
			.getByRole( 'button', { name: 'Apply', exact: true } )
			.click();
		await expect( opened.modal ).toBeHidden();
		await expect( trigger ).toBeFocused();
		const applied = await getDropdownAttributes( page );
		expect( applied ).toMatchObject( {
			defaultValue: 'de-renamed',
			fieldKey: 'country',
			label: 'Country',
			options: [
				{ label: 'Germany', value: 'de-renamed' },
				{
					integrationProperty: 'preserve-me',
					label: 'Switzerland',
					value: 'ch',
				},
				{ label: 'الخيار العربي', value: 'arabic' },
				{ label: LONG_LABEL, value: 'global-response' },
			],
			showPlaceholder: false,
		} );
		expect(
			applied.options.some( ( option ) => '_editorKey' in option )
		).toBe( false );

		await page.evaluate( () =>
			window.wp.data.dispatch( 'core/editor' ).undo()
		);
		await expect
			.poll( () => getDropdownAttributes( page ) )
			.toEqual( attributesBeforeInvalidApply );
		await page.evaluate( () =>
			window.wp.data.dispatch( 'core/editor' ).redo()
		);
		await expect
			.poll( () => getDropdownAttributes( page ) )
			.toEqual( applied );

		await editor.saveDraft();
		const formId = Number(
			new URL( page.url() ).searchParams.get( 'post' )
		);
		await page.reload();
		await waitForEditor( page );
		await expect
			.poll( () => getDropdownAttributes( page ) )
			.toEqual( applied );
		const saved = await requestUtils.rest( {
			path: `/wp/v2/pwforms_form/${ formId }`,
			params: { context: 'edit' },
		} );
		expect( saved.content.raw ).toContain( '"defaultValue":"de-renamed"' );
		expect( saved.content.raw ).toContain(
			'"integrationProperty":"preserve-me"'
		);
		expect( saved.content.raw ).not.toContain( '_editorKey' );

		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ formId }`,
			data: { status: 'publish' },
		} );
		const landing = await requestUtils.createPage( {
			content: `<!-- wp:pwforms/form {"formId":${ formId }} /-->`,
			status: 'publish',
			title: 'Dropdown options frontend evidence',
		} );
		await page.goto( landing.link );
		const frontendDropdown = page.getByLabel( 'Country' );
		await expect( frontendDropdown ).toBeVisible();
		await expect( frontendDropdown ).toHaveValue( 'de-renamed' );
		await expect( frontendDropdown.locator( 'option' ) ).toHaveCount( 4 );
		await expect(
			frontendDropdown.locator( 'option[value=""]' )
		).toHaveCount( 0 );
		expect(
			await frontendDropdown
				.locator( 'option' )
				.evaluateAll( ( options ) =>
					options.map( ( option ) => option.textContent.trim() )
				)
		).toEqual( [ 'Germany', 'Switzerland', 'الخيار العربي', LONG_LABEL ] );

		await frontendDropdown.selectOption( 'global-response' );
		const form = page.locator( '[data-pwforms-form]' );
		const locationBeforeSubmit = page.url();
		const submissionResponse = page.waitForResponse(
			( response ) =>
				response.url().includes( '/pwforms/v1/submissions' ) &&
				'POST' === response.request().method()
		);
		await Promise.all( [
			submissionResponse,
			page.getByRole( 'button', { name: 'Submit', exact: true } ).click(),
		] );
		await expect(
			form.locator( '[data-pwforms-status-message]' )
		).toHaveClass( /is-success/ );
		await expect(
			form.locator( '[data-pwforms-status-message]' )
		).toBeFocused();
		await expect( form ).not.toHaveAttribute( 'aria-busy', 'true' );
		expect( page.url() ).toBe( locationBeforeSubmit );
		await expect
			.poll( async () => {
				const submissions = await requestUtils.rest( {
					path: '/wp/v2/pwforms_submission',
					params: { context: 'edit', per_page: 100 },
				} );
				return submissions.find(
					( submission ) =>
						submission.meta._pwforms_form_id === formId
				)?.meta._pwforms_payload.country;
			} )
			.toBe( 'global-response' );
	} );

	test( 'Custom formulas survive option edits without modal default authoring', async ( {
		admin,
		editor,
		page,
	} ) => {
		const trigger = await createEditorFixture(
			{ admin, editor, page },
			'Dropdown custom default option edits'
		);
		const source = '=(toUpper(%country%))';
		await page.evaluate( ( formula ) => {
			const flatten = ( blocks ) =>
				blocks.flatMap( ( block ) => [
					block,
					...flatten( block.innerBlocks || [] ),
				] );
			const dropdown = flatten(
				window.wp.data.select( 'core/block-editor' ).getBlocks()
			).find( ( block ) => 'pwforms/dropdown' === block.name );
			window.wp.data
				.dispatch( 'core/block-editor' )
				.updateBlockAttributes( dropdown.clientId, {
					defaultMode: 'custom',
					defaultValue: formula,
				} );
		}, source );

		const opened = await openOptionsModal( page, editor );
		await expect( opened.modal.getByRole( 'radio' ) ).toHaveCount( 0 );
		await expect(
			opened.modal.getByRole( 'button', { name: 'Clear', exact: true } )
		).toHaveCount( 0 );
		await optionLabelInput( opened.modal, 0 ).fill( 'Swiss option' );
		await opened.modal
			.getByRole( 'button', { name: 'Apply', exact: true } )
			.click();
		await expect( opened.modal ).toBeHidden();
		await expect( trigger ).toBeFocused();
		await expect
			.poll( () => getDropdownAttributes( page ) )
			.toMatchObject( {
				defaultMode: 'custom',
				defaultValue: source,
				options: [
					{ ...INITIAL_OPTIONS[ 0 ], label: 'Swiss option' },
					...INITIAL_OPTIONS.slice( 1 ),
				],
			} );
	} );

	test( 'O04/O06 prove one-line rows, table-local narrow scrolling, keyboard access, and containment', async ( {
		admin,
		editor,
		page,
	} ) => {
		const trigger = await createEditorFixture(
			{ admin, editor, page },
			'Dropdown options responsive evidence'
		);
		const { modal } = await openOptionsModal( page, editor );

		for ( const state of [
			{
				footerInset: 0,
				name: 'o04-o06-responsive-320x800',
				requiresLocalScroll: true,
				viewport: { width: 320, height: 800 },
				width: 320,
			},
			{
				footerInset: 24,
				name: 'o04-responsive-783x900',
				viewport: { width: 783, height: 900 },
				width: 750,
			},
			{
				footerInset: 24,
				name: 'o04-responsive-782x900',
				viewport: { width: 782, height: 900 },
				width: 750,
			},
			{
				footerInset: 0,
				name: 'o04-responsive-781x900',
				viewport: { width: 781, height: 900 },
				width: 749,
			},
			{
				footerInset: 0,
				name: 'o04-o06-reflow-720x900',
				requiresLocalScroll: true,
				viewport: { width: 720, height: 900 },
				width: 688,
			},
		] ) {
			await page.setViewportSize( state.viewport );
			await modal
				.locator( '.pwforms-dropdown-options-modal__table-scroll' )
				.evaluate( ( region ) => {
					region.scrollLeft = 0;
					region.ownerDocument.activeElement?.blur();
				} );
			const record = await captureModal(
				page,
				editor,
				modal,
				trigger,
				state.name
			);
			expect( record.modal.box.width ).toBe( state.width );
			expectNoHorizontalOverflow( record );
			expectDropdownLogicalStartsToAlign( record );
			expectNaturalIntroSpacing( record );
			expectOneLineRows( record );
			expectVisualColumnOrder( record.rows[ 0 ] );
			expect(
				record.modal.box.bottom - record.footer.box.bottom
			).toBeCloseTo( state.footerInset, 0 );
			expect( [ 'auto', 'scroll' ] ).toContain(
				record.tableScroll.style.overflowX
			);
			if ( state.requiresLocalScroll ) {
				expect( record.tableScroll.scroll.scrollWidth ).toBeGreaterThan(
					record.tableScroll.scroll.clientWidth
				);
			} else {
				expect(
					record.tableScroll.scroll.scrollWidth
				).toBeLessThanOrEqual( record.tableScroll.scroll.clientWidth );
			}

			const footerBeforeScroll = record.footer.box;
			await modal
				.locator( '.pwforms-dropdown-options-modal__body' )
				.evaluate( ( body ) => {
					body.scrollTop = body.scrollHeight;
				} );
			expect(
				(
					await elementRecord(
						modal.locator(
							'.pwforms-dropdown-options-modal__footer'
						)
					)
				).box
			).toEqual( footerBeforeScroll );

			if ( state.requiresLocalScroll ) {
				const tableScroll = modal.locator(
					'.pwforms-dropdown-options-modal__table-scroll'
				);
				await tableScroll.evaluate( ( region ) => {
					region.scrollLeft = 0;
				} );
				await tableScroll.focus();
				await expect( tableScroll ).toBeFocused();
				const lastRemove = optionRows( modal )
					.last()
					.locator( '.pwforms-dropdown-options-modal__remove' )
					.getByRole( 'button' );
				const lastRemoveLabel =
					await lastRemove.getAttribute( 'aria-label' );
				for ( let press = 0; press < 30; press++ ) {
					await page.keyboard.press( 'Tab' );
					if (
						lastRemoveLabel ===
						( await lastRemove.evaluate( ( button ) =>
							button.ownerDocument.activeElement?.getAttribute(
								'aria-label'
							)
						) )
					) {
						break;
					}
				}
				await expect( lastRemove ).toBeFocused();
				expect(
					await lastRemove.evaluate( ( button ) => {
						const region = button.closest(
							'.pwforms-dropdown-options-modal__table-scroll'
						);
						const buttonRect = button.getBoundingClientRect();
						const regionRect = region.getBoundingClientRect();
						return (
							buttonRect.left >= regionRect.left - 1 &&
							buttonRect.right <= regionRect.right + 1
						);
					} )
				).toBe( true );
			}
		}
	} );

	test( 'O06 proves long, accented, Arabic, and CJK values in the real RTL locale without changing option order', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await createEditorFixture(
			{ admin, editor, page },
			'Dropdown options RTL evidence'
		);
		await editor.saveDraft();
		await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/settings',
			data: { language: 'ar' },
		} );
		try {
			await page.reload();
			await waitForEditor( page );
			await selectDropdownBlock( page );
			await page.evaluate( () =>
				window.wp.data
					.dispatch( 'core/edit-post' )
					.openGeneralSidebar( 'edit-post/block' )
			);
			await settle( page, editor );
			const trigger = page.getByRole( 'button', {
				name: 'Manage options',
				exact: true,
			} );
			const { modal } = await openOptionsModal( page, editor );
			await optionLabelInput( modal, 0 ).fill( LONG_LABEL );
			await optionValueInput( modal, 0 ).fill( 'long-safe-value' );
			const record = await captureModal(
				page,
				editor,
				modal,
				trigger,
				'o04-o06-rtl-long-content-1440x1000'
			);
			expectDesktopShell( record );
			expect( record.direction ).toBe( 'rtl' );
			expect( record.options.map( ( option ) => option.label ) ).toEqual(
				[ LONG_LABEL, 'Germany', 'Crème brûlée', 'الخيار العربي' ]
			);
			expectOneLineRows( record );
			expectVisualColumnOrder( record.rows[ 0 ], 'rtl' );
			for ( const row of record.rows ) {
				expectRowControlOrder( row );
			}
			expectNoHorizontalOverflow( record );
		} finally {
			await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/settings',
				data: { language: '' },
			} );
		}
	} );
} );
