/**
 * Screenshot-contract evidence for the form-settings sidebar entry and modal.
 *
 * This suite intentionally records full viewports and computed boxes rather
 * than component crops. The JSON records are human-review inputs; assertions
 * protect the measurable parts of contract rows S01, S03-S05, and M01-M15.
 *
 * @package
 */

const fs = require( 'fs' );
const path = require( 'path' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const AFTER = path.join( __dirname, 'artifacts', 'visual-acceptance', 'after' );
const MEASUREMENTS = path.join( AFTER, 'measurements' );
const VIEWPORTS = [
	{ width: 1440, height: 1000 },
	{ width: 783, height: 900 },
	{ width: 782, height: 900 },
	{ width: 781, height: 900 },
	{ width: 720, height: 900 },
	{ width: 320, height: 800 },
];
const SECTION_NAMES = [ 'General', 'Actions', 'Confirmation' ];

const ensureDirectories = () => {
	fs.mkdirSync( MEASUREMENTS, { recursive: true } );
};

const writeRecord = ( name, value ) => {
	fs.writeFileSync(
		path.join( MEASUREMENTS, `${ name }.json` ),
		`${ JSON.stringify( value, null, 2 ) }\n`
	);
};

const settleVisuals = async ( page ) => {
	await page.addStyleTag( {
		content: `
			*, *::before, *::after {
				animation-delay: 0s !important;
				animation-duration: 0s !important;
				caret-color: transparent !important;
				transition-delay: 0s !important;
				transition-duration: 0s !important;
			}
		`,
	} );
	await page.evaluate( async () => {
		await document.fonts.ready;
		await new Promise( ( resolve ) =>
			window.requestAnimationFrame( () =>
				window.requestAnimationFrame( resolve )
			)
		);
	} );
};

const fullViewportScreenshot = async ( page, name ) => {
	await settleVisuals( page );
	await page.screenshot( { path: path.join( AFTER, `${ name }.png` ) } );
};

const forcePseudoState = async ( page, selector, forcedPseudoClasses ) => {
	const session = await page.context().newCDPSession( page );
	await session.send( 'DOM.enable' );
	await session.send( 'CSS.enable' );
	const { root } = await session.send( 'DOM.getDocument' );
	const { nodeId } = await session.send( 'DOM.querySelector', {
		nodeId: root.nodeId,
		selector,
	} );
	await session.send( 'CSS.forcePseudoState', {
		nodeId,
		forcedPseudoClasses,
	} );

	return async () => {
		await session.send( 'CSS.forcePseudoState', {
			nodeId,
			forcedPseudoClasses: [],
		} );
		await session.detach();
	};
};

const elementRecord = async ( locator ) =>
	locator.evaluate( ( element ) => {
		const box = element.getBoundingClientRect();
		const style = window.getComputedStyle( element );
		return {
			tagName: element.tagName.toLowerCase(),
			role: element.getAttribute( 'role' ),
			id: element.id,
			className: element.className,
			text: element.textContent.trim(),
			attributes: {
				ariaControls: element.getAttribute( 'aria-controls' ),
				ariaLabel: element.getAttribute( 'aria-label' ),
				ariaLabelledby: element.getAttribute( 'aria-labelledby' ),
				ariaOrientation: element.getAttribute( 'aria-orientation' ),
				ariaSelected: element.getAttribute( 'aria-selected' ),
				ariaHaspopup: element.getAttribute( 'aria-haspopup' ),
				tabIndex: element.tabIndex,
			},
			box: {
				x: box.x,
				y: box.y,
				width: box.width,
				height: box.height,
				top: box.top,
				right: box.right,
				bottom: box.bottom,
				left: box.left,
			},
			style: {
				backgroundColor: style.backgroundColor,
				border: style.border,
				borderColor: style.borderColor,
				borderRadius: style.borderRadius,
				boxShadow: style.boxShadow,
				boxSizing: style.boxSizing,
				color: style.color,
				display: style.display,
				fontFamily: style.fontFamily,
				fontSize: style.fontSize,
				fontWeight: style.fontWeight,
				gap: style.gap,
				lineHeight: style.lineHeight,
				margin: style.margin,
				outline: style.outline,
				outlineOffset: style.outlineOffset,
				overflowX: style.overflowX,
				overflowY: style.overflowY,
				padding: style.padding,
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

const chevronRecord = async ( locator ) =>
	locator.evaluate( ( svg ) => {
		const pathElement = svg.querySelector( 'path, polyline' );
		const totalLength = pathElement.getTotalLength();
		const start = pathElement.getPointAtLength( 0 );
		const middle = pathElement.getPointAtLength( totalLength / 2 );
		const end = pathElement.getPointAtLength( totalLength );
		const endpointCenter = ( start.x + end.x ) / 2;
		return {
			direction: middle.x > endpointCenter ? 'right' : 'left',
			path:
				pathElement.getAttribute( 'd' ) ||
				pathElement.getAttribute( 'points' ),
			start: { x: start.x, y: start.y },
			middle: { x: middle.x, y: middle.y },
			end: { x: end.x, y: end.y },
			viewBox: svg.getAttribute( 'viewBox' ),
		};
	} );

const activeElementRecord = async ( page ) =>
	page.evaluate( () => {
		const active = document.documentElement.ownerDocument.activeElement;
		return {
			tagName: active?.tagName?.toLowerCase() || null,
			role: active?.getAttribute?.( 'role' ) || null,
			ariaLabel: active?.getAttribute?.( 'aria-label' ) || null,
			text: active?.textContent?.trim() || '',
			className: active?.className || '',
		};
	} );

const documentRecord = async ( page ) =>
	page.evaluate( () => ( {
		url: window.location.href,
		viewport: {
			width: window.innerWidth,
			height: window.innerHeight,
			devicePixelRatio: window.devicePixelRatio,
		},
		direction: window.getComputedStyle( document.documentElement )
			.direction,
		document: {
			clientWidth: document.documentElement.clientWidth,
			clientHeight: document.documentElement.clientHeight,
			scrollWidth: document.documentElement.scrollWidth,
			scrollHeight: document.documentElement.scrollHeight,
		},
		body: {
			clientWidth: document.body.clientWidth,
			clientHeight: document.body.clientHeight,
			scrollWidth: document.body.scrollWidth,
			scrollHeight: document.body.scrollHeight,
		},
	} ) );

const sectionLogicalStartRecord = ( section, direction ) => {
	const logicalStart = ( item ) =>
		'rtl' === direction ? item.box.right : item.box.left;
	const starts = {
		fieldset: logicalStart( section.fieldset ),
		legend: logicalStart( section.legend ),
		title: logicalStart( section.title ),
		description: logicalStart( section.description ),
		content: logicalStart( section.content ),
	};
	const values = Object.values( starts );

	return {
		direction,
		starts,
		spread: Math.max( ...values ) - Math.min( ...values ),
	};
};

const expectSectionLogicalStartsToAlign = ( record ) => {
	expect( record.section ).toBeDefined();
	expect( record.section.logicalStart.spread ).toBeLessThanOrEqual( 1 );
};

const createSavedForm = async ( { admin, editor, page }, title ) => {
	await admin.createNewPost( { postType: 'pwforms_form', title } );
	await page.waitForFunction(
		() =>
			window.wp?.data?.select( 'core/editor' ) &&
			window.wp?.blocks?.getBlockType( 'pwforms/textfield' )
	);
	await editor.saveDraft().catch( async ( error ) => {
		const postId = new URL( page.url() ).searchParams.get( 'post' );
		if ( ! postId ) {
			throw error;
		}
		await page.waitForFunction(
			() => ! window.wp.data.select( 'core/editor' ).isSavingPost()
		);
	} );
	await settleVisuals( page );
};

const openSidebar = async ( page, editor ) => {
	await editor.openDocumentSettingsSidebar();
	const trigger = page.getByRole( 'button', {
		name: 'Form settings',
		exact: true,
	} );
	await expect( trigger ).toBeVisible();
	await trigger.scrollIntoViewIfNeeded();
	return trigger;
};

const openModal = async ( page, editor ) => {
	const trigger = await openSidebar( page, editor );
	await trigger.click();
	const modal = page.locator( '.pwforms-settings-modal' );
	await expect( modal ).toBeVisible();
	await settleVisuals( page );
	return { modal, trigger };
};

const addActionFromDropdown = async ( page, modal, actionLabel ) => {
	const addButton = modal.getByRole( 'button', {
		name: 'Add action',
		exact: true,
	} );
	await addButton.scrollIntoViewIfNeeded();
	await addButton.click();
	const menuItem = page.getByRole( 'menuitem', { name: actionLabel } );
	await expect( menuItem ).toBeVisible();
	await menuItem.click();
};

const modalStructureRecord = async ( page, modal ) => {
	const record = {
		document: await documentRecord( page ),
		activeElement: await activeElementRecord( page ),
		modal: await elementRecord( modal ),
		header: await elementRecord(
			modal.locator( '.components-modal__header' )
		),
		content: await elementRecord(
			modal.locator( '.components-modal__content' )
		),
		close: await elementRecord(
			modal.getByRole( 'button', { name: 'Close' } )
		),
	};

	const desktopTablist = modal.locator( '.preferences__tabs-tablist' );
	if ( await desktopTablist.count() ) {
		record.mode = 'desktop-tabs';
		record.navigation = await elementRecord( desktopTablist );
		record.tabs = await Promise.all(
			SECTION_NAMES.map( ( name ) =>
				elementRecord( modal.getByRole( 'tab', { name } ) )
			)
		);
		record.selectedChevron = await chevronRecord(
			modal.locator( '.pwforms-settings-modal__selected-icon svg' )
		);
		record.detail = await elementRecord(
			modal.locator( '.pwforms-settings-modal__detail' )
		);
	} else {
		record.mode = 'narrow-navigator';
		const categories = modal.locator(
			'.pwforms-settings-modal__categories'
		);
		if ( await categories.count() ) {
			record.categories = await elementRecord( categories );
			record.categoryButtons = await Promise.all(
				SECTION_NAMES.map( ( name ) =>
					elementRecord(
						modal.getByRole( 'button', { name, exact: true } )
					)
				)
			);
			record.categoryChevrons = await Promise.all(
				SECTION_NAMES.map( ( name ) =>
					chevronRecord(
						modal
							.getByRole( 'button', { name, exact: true } )
							.locator( 'svg' )
							.last()
					)
				)
			);
		} else {
			record.back = await elementRecord(
				modal.getByRole( 'button', { name: 'Back', exact: true } )
			);
			record.backChevron = await chevronRecord(
				modal
					.getByRole( 'button', { name: 'Back', exact: true } )
					.locator( 'svg' )
			);
			record.cardHeader = await elementRecord(
				modal.locator( '.components-card__header' )
			);
			record.mobileBody = await elementRecord(
				modal.locator( '.pwforms-settings-modal__mobile-body' )
			);
		}
	}

	const fieldset = modal.locator( 'fieldset.preferences-modal__section' );
	if ( await fieldset.count() ) {
		record.section = {
			fieldset: await elementRecord( fieldset ),
			legend: await elementRecord(
				fieldset.locator( 'legend.preferences-modal__section-legend' )
			),
			title: await elementRecord(
				fieldset.locator( '.preferences-modal__section-title' )
			),
			description: await elementRecord(
				fieldset.locator( '.preferences-modal__section-description' )
			),
			content: await elementRecord(
				fieldset.locator( '.preferences-modal__section-content' )
			),
		};
		record.section.logicalStart = sectionLogicalStartRecord(
			record.section,
			record.document.direction
		);
	}

	return record;
};

test.describe( 'sidebar and modal visual-acceptance evidence', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		ensureDirectories();
		await requestUtils.activatePlugin( 'presswow-forms' );
	} );

	test( 'S01 and S03-S05: records sidebar order, every trigger state, and every required width', async ( {
		admin,
		editor,
		page,
	} ) => {
		await page.setViewportSize( VIEWPORTS[ 0 ] );
		await createSavedForm(
			{ admin, editor, page },
			'Sidebar visual acceptance'
		);

		const records = {};
		for ( const viewport of VIEWPORTS.filter(
			( item ) => 720 !== item.width
		) ) {
			await page.setViewportSize( viewport );
			const trigger = await openSidebar( page, editor );
			await page.mouse.move( viewport.width / 2, 110 );
			await trigger.blur();
			await fullViewportScreenshot(
				page,
				`S01-S04-S05-sidebar-default-${ viewport.width }x${ viewport.height }`
			);

			const record = {
				document: await documentRecord( page ),
				postSummary: await elementRecord(
					page.locator( '.editor-post-summary' )
				),
				default: await elementRecord( trigger ),
			};
			expect( record.postSummary.box.height ).toBeGreaterThan( 0 );
			expect( record.default.box.height ).toBeCloseTo( 40, 0 );
			expect( record.default.box.left ).toBeGreaterThanOrEqual( 0 );
			expect( record.default.box.right ).toBeLessThanOrEqual(
				viewport.width
			);
			expect( record.default.style.color ).toBe( 'rgb(30, 30, 30)' );
			expect( record.default.style.boxShadow ).toContain(
				'rgb(219, 219, 219)'
			);
			const status = page.getByText( 'Status', { exact: true } ).last();
			const trash = page.getByRole( 'button', {
				name: 'Move to trash',
				exact: true,
			} );
			await expect( status ).toBeVisible();
			await expect( trash ).toBeVisible();
			record.order = {
				postSummary: record.postSummary,
				status: await elementRecord( status ),
				trigger: record.default,
				trash: await elementRecord( trash ),
			};
			expect( record.order.status.box.bottom ).toBeLessThan(
				record.order.trigger.box.top
			);
			expect( record.order.trigger.box.bottom ).toBeLessThan(
				record.order.trash.box.top
			);

			if ( 1440 === viewport.width ) {
				await trigger.hover();
				record.hover = await elementRecord( trigger );
				await fullViewportScreenshot(
					page,
					'S03-sidebar-hover-1440x1000'
				);

				const clearActive = await forcePseudoState(
					page,
					'.pwforms-settings-panel__toggle',
					[ 'active' ]
				);
				record.activeMethod =
					'Chrome DevTools CSS.forcePseudoState(:active)';
				record.active = await elementRecord( trigger );
				await fullViewportScreenshot(
					page,
					'S03-sidebar-active-1440x1000'
				);
				await clearActive();

				await trigger.focus();
				record.focus = await elementRecord( trigger );
				record.focusedElement = await activeElementRecord( page );
				await fullViewportScreenshot(
					page,
					'S03-sidebar-focus-1440x1000'
				);
				await expect( trigger ).toBeFocused();
			}

			records[ `${ viewport.width }x${ viewport.height }` ] = record;
			writeRecord(
				`S01-S05-sidebar-${ viewport.width }x${ viewport.height }`,
				record
			);
		}

		writeRecord( 'S01-S05-sidebar-index', records );
	} );

	test( 'M01-M06, M14-M15: records desktop shell, section, scroll, keyboard, focus, and action-card evidence', async ( {
		admin,
		editor,
		page,
	} ) => {
		await page.setViewportSize( VIEWPORTS[ 0 ] );
		await createSavedForm(
			{ admin, editor, page },
			'Desktop modal visual acceptance'
		);
		const opened = await openModal( page, editor );
		const { modal, trigger } = opened;
		const initialUrl = page.url();
		const close = modal.getByRole( 'button', { name: 'Close' } );
		const initial = await modalStructureRecord( page, modal );
		expectSectionLogicalStartsToAlign( initial );
		expect( initial.selectedChevron.direction ).toBe( 'right' );
		initial.backgroundModalization = await modal.evaluate( ( element ) => {
			const overlay = element.closest(
				'.components-modal__screen-overlay'
			);
			return Array.from( element.ownerDocument.body.children )
				.filter( ( child ) => child !== overlay )
				.map( ( child ) => ( {
					tagName: child.tagName.toLowerCase(),
					id: child.id,
					className: child.className,
					ariaHidden: child.getAttribute( 'aria-hidden' ),
					inert: child.inert,
				} ) );
		} );
		initial.initialFocusMatchesWrittenContract = await close.evaluate(
			( element ) => element === element.ownerDocument.activeElement
		);
		initial.initialFocusMatchesInstalledCore = await modal.evaluate(
			( element ) => element === element.ownerDocument.activeElement
		);
		expect( initial.modal.box.width ).toBeCloseTo( 750, 0 );
		expect( initial.modal.box.height ).toBeCloseTo( 700, 0 );
		expect( initial.navigation.box.width ).toBeCloseTo( 160, 0 );
		expect( initial.tabs[ 0 ].box.height ).toBeCloseTo( 40, 0 );
		expect( initial.detail.box.left - initial.modal.box.left ).toBeCloseTo(
			184,
			0
		);
		await fullViewportScreenshot( page, 'M01-M14-modal-general-1440x1000' );

		const sections = {};
		for ( const name of SECTION_NAMES ) {
			const tab = modal.getByRole( 'tab', { name } );
			await tab.click();
			sections[ name ] = await modalStructureRecord( page, modal );
			expectSectionLogicalStartsToAlign( sections[ name ] );
			await fullViewportScreenshot(
				page,
				`M02-M04-modal-${ name.toLowerCase() }-1440x1000`
			);
		}
		for ( const record of Object.values( sections ) ) {
			expect( record.modal.box ).toEqual( initial.modal.box );
		}

		const confirmationInput = modal
			.locator( '.pwforms-settings-modal__detail input' )
			.first();
		await confirmationInput.fill(
			'https://example.org/thank-you-for-completing-this-form-with-a-very-long-confirmation-address/'
		);
		await fullViewportScreenshot(
			page,
			'M04-modal-confirmation-long-1440x1000'
		);
		sections.ConfirmationLong = await modalStructureRecord( page, modal );

		const general = modal.getByRole( 'tab', { name: 'General' } );
		const actions = modal.getByRole( 'tab', { name: 'Actions' } );
		const confirmation = modal.getByRole( 'tab', {
			name: 'Confirmation',
		} );
		await general.hover();
		const navigationStates = {
			hoverGeneral: await elementRecord( general ),
		};
		expect( navigationStates.hoverGeneral.style.backgroundColor ).not.toBe(
			'rgba(0, 0, 0, 0)'
		);
		await fullViewportScreenshot( page, 'M05-tab-hover-1440x1000' );
		await general.click();
		await general.focus();
		navigationStates.focusGeneral = await elementRecord( general );
		expect( navigationStates.focusGeneral.style.backgroundColor ).not.toBe(
			'rgba(0, 0, 0, 0)'
		);
		await fullViewportScreenshot( page, 'M05-M06-tab-focus-1440x1000' );

		const keyboard = [];
		for ( const key of [
			'ArrowDown',
			'ArrowUp',
			'End',
			'Home',
			'ArrowUp',
			'Enter',
			'Space',
		] ) {
			await page.keyboard.press( key );
			keyboard.push( {
				key,
				active: await activeElementRecord( page ),
				tabs: await Promise.all(
					[ general, actions, confirmation ].map( elementRecord )
				),
			} );
		}
		await general.click();
		await general.focus();
		await page.keyboard.press( 'Tab' );
		keyboard.push( {
			key: 'Tab',
			active: await activeElementRecord( page ),
		} );
		await page.keyboard.press( 'Shift+Tab' );
		keyboard.push( {
			key: 'Shift+Tab',
			active: await activeElementRecord( page ),
		} );
		await expect( general ).toBeFocused();

		await actions.click();
		await addActionFromDropdown( page, modal, 'Webhook' );
		let cards = modal.locator( '.pwforms-actions__card' );
		await expect( cards ).toHaveCount( 2 );
		cards = modal.locator( '.pwforms-actions__card' );
		const twoCardRecord = {
			cards: await Promise.all(
				[ 0, 1 ].map( ( index ) => elementRecord( cards.nth( index ) ) )
			),
			move: await elementRecord(
				cards.nth( 1 ).getByRole( 'button', {
					name: /Move Webhook action 2 of 2 up/,
				} )
			),
			remove: await elementRecord(
				cards.nth( 1 ).getByRole( 'button', {
					name: /Remove Webhook action 2 of 2/,
				} )
			),
		};
		expect( twoCardRecord.cards[ 0 ].attributes.ariaLabel ).toBe(
			'Email action 1 of 2'
		);
		expect( twoCardRecord.cards[ 1 ].attributes.ariaLabel ).toBe(
			'Webhook action 2 of 2'
		);
		await fullViewportScreenshot( page, 'M15-two-action-cards-1440x1000' );

		await cards
			.nth( 1 )
			.getByRole( 'button', { name: /Move Webhook action 2 of 2 up/ } )
			.click();
		const announcement = page.locator( '#a11y-speak-assertive' );
		await expect( announcement ).toContainText(
			'Webhook action moved to position 1 of 2.'
		);
		twoCardRecord.reorderAnnouncement = await announcement.textContent();
		cards = modal.locator( '.pwforms-actions__card' );
		await cards
			.nth( 0 )
			.getByRole( 'button', { name: /Remove Webhook action 1 of 2/ } )
			.click();
		await expect( cards ).toHaveCount( 1 );
		await expect( cards.first() ).toBeFocused();
		twoCardRecord.afterRemoveFocus = await activeElementRecord( page );

		for ( let index = 0; index < 5; index++ ) {
			await addActionFromDropdown( page, modal, 'Email' );
		}
		const detail = modal.locator( '.pwforms-settings-modal__detail' );
		await detail.evaluate( ( element ) => {
			element.scrollTop = 0;
		} );
		await settleVisuals( page );
		const modalBeforeScroll = await elementRecord( modal );
		const headerBeforeScroll = await elementRecord(
			modal.locator( '.components-modal__header' )
		);
		const navigationBeforeScroll = await elementRecord(
			modal.locator( '.preferences__tabs-tablist' )
		);
		const scrollBefore = await elementRecord( detail );
		await fullViewportScreenshot( page, 'M03-actions-long-top-1440x1000' );
		await detail.evaluate( ( element ) => {
			element.scrollTop = element.scrollHeight;
		} );
		await settleVisuals( page );
		const scrollAfter = await elementRecord( detail );
		const modalAfterScroll = await elementRecord( modal );
		const headerAfterScroll = await elementRecord(
			modal.locator( '.components-modal__header' )
		);
		const navigationAfterScroll = await elementRecord(
			modal.locator( '.preferences__tabs-tablist' )
		);
		expect( scrollAfter.scroll.scrollTop ).toBeGreaterThan( 0 );
		expect( modalAfterScroll.box ).toEqual( modalBeforeScroll.box );
		expect( headerAfterScroll.box ).toEqual( headerBeforeScroll.box );
		expect( navigationAfterScroll.box ).toEqual(
			navigationBeforeScroll.box
		);
		await fullViewportScreenshot(
			page,
			'M03-actions-long-scrolled-1440x1000'
		);

		const focusTrap = [];
		await close.focus();
		for ( let index = 0; index < 12; index++ ) {
			await page.keyboard.press( 'Tab' );
			focusTrap.push( await activeElementRecord( page ) );
			expect(
				await modal.evaluate( ( element ) =>
					element.contains( element.ownerDocument.activeElement )
				)
			).toBe( true );
		}
		await page.keyboard.press( 'Escape' );
		await expect( modal ).toBeHidden();
		await expect( trigger ).toBeFocused();
		expect( page.url() ).toBe( initialUrl );

		writeRecord( 'M01-M06-M14-M15-modal-desktop-1440x1000', {
			initial,
			sections,
			navigationStates,
			keyboard,
			twoCardRecord,
			longActions: {
				modalBeforeScroll,
				modalAfterScroll,
				headerBeforeScroll,
				headerAfterScroll,
				navigationBeforeScroll,
				navigationAfterScroll,
				scrollBefore,
				scrollAfter,
			},
			focusTrap,
			focusAfterEscape: await activeElementRecord( page ),
		} );
	} );

	test( 'M07-M13 and M15: records the exact breakpoint, every narrow detail, Back, two cards, and RTL', async ( {
		admin,
		editor,
		page,
	} ) => {
		await page.setViewportSize( VIEWPORTS[ 1 ] );
		await createSavedForm(
			{ admin, editor, page },
			'Responsive modal visual acceptance'
		);

		for ( const viewport of VIEWPORTS.slice( 1 ) ) {
			await page.setViewportSize( viewport );
			const { modal } = await openModal( page, editor );
			const initialUrl = page.url();
			const record = {
				initial: await modalStructureRecord( page, modal ),
			};
			await fullViewportScreenshot(
				page,
				`M07-M09-M11-M13-modal-initial-${ viewport.width }x${ viewport.height }`
			);
			expect( record.initial.modal.box.left ).toBeGreaterThanOrEqual( 0 );
			expect( record.initial.modal.box.right ).toBeLessThanOrEqual(
				viewport.width
			);
			expect(
				record.initial.modal.scroll.scrollWidth
			).toBeLessThanOrEqual( record.initial.modal.scroll.clientWidth );

			if ( viewport.width >= 782 ) {
				expect( record.initial.mode ).toBe( 'desktop-tabs' );
				expect( record.initial.navigation.box.width ).toBeCloseTo(
					160,
					0
				);
				record.sections = {};
				for ( const name of SECTION_NAMES ) {
					await modal.getByRole( 'tab', { name } ).click();
					record.sections[ name ] = await modalStructureRecord(
						page,
						modal
					);
					expectSectionLogicalStartsToAlign(
						record.sections[ name ]
					);
					await fullViewportScreenshot(
						page,
						`M07-M08-modal-${ name.toLowerCase() }-${
							viewport.width
						}x${ viewport.height }`
					);
					expect( record.sections[ name ].modal.box ).toEqual(
						record.initial.modal.box
					);
				}
			} else {
				expect( record.initial.mode ).toBe( 'narrow-navigator' );
				expect(
					record.initial.categoryChevrons.every(
						( chevron ) => 'right' === chevron.direction
					)
				).toBe( true );
				record.details = {};
				for ( const name of SECTION_NAMES ) {
					const category = modal.getByRole( 'button', {
						name,
						exact: true,
					} );
					const urlBefore = page.url();
					await category.click();
					const back = modal.getByRole( 'button', {
						name: 'Back',
						exact: true,
					} );
					await expect( back ).toBeFocused();
					record.details[ name ] = await modalStructureRecord(
						page,
						modal
					);
					expectSectionLogicalStartsToAlign( record.details[ name ] );
					expect( record.details[ name ].backChevron.direction ).toBe(
						'left'
					);
					record.details[ name ].urlUnchanged =
						page.url() === urlBefore;
					await fullViewportScreenshot(
						page,
						`M10-M11-M13-modal-${ name.toLowerCase() }-detail-${
							viewport.width
						}x${ viewport.height }`
					);
					if ( 'Actions' === name && 320 === viewport.width ) {
						await addActionFromDropdown( page, modal, 'Webhook' );
						const cards = modal.locator( '.pwforms-actions__card' );
						await expect( cards ).toHaveCount( 2 );
						record.details[ name ].twoCards = await Promise.all(
							[ 0, 1 ].map( ( index ) =>
								elementRecord( cards.nth( index ) )
							)
						);
						record.details[ name ].twoCardControlLabels =
							await cards.evaluateAll( ( elements ) =>
								elements.map( ( element ) =>
									Array.from(
										element.querySelectorAll(
											'button[aria-label]'
										)
									).map( ( button ) =>
										button.getAttribute( 'aria-label' )
									)
								)
							);
						const mobileBody = modal.locator(
							'.pwforms-settings-modal__mobile-body'
						);
						await mobileBody.evaluate( ( element ) => {
							element.scrollTop = 0;
						} );
						await fullViewportScreenshot(
							page,
							'M15-two-action-cards-top-320x800'
						);
						await mobileBody.evaluate( ( element ) => {
							element.scrollTop = element.scrollHeight;
						} );
						await page.waitForTimeout( 500 );
						await fullViewportScreenshot(
							page,
							'M15-two-action-cards-bottom-320x800'
						);
						record.details[ name ].twoCardScroll =
							await elementRecord( mobileBody );
					}
					await back.click();
					await expect( category ).toBeFocused();
					record.details[ name ].focusAfterBack =
						await activeElementRecord( page );
				}
			}

			expect( page.url() ).toBe( initialUrl );
			writeRecord(
				`M07-M13-modal-${ viewport.width }x${ viewport.height }`,
				record
			);
			await page.keyboard.press( 'Escape' );
			await expect( modal ).toBeHidden();
		}

		await page.setViewportSize( { width: 320, height: 800 } );
		await page.evaluate( () => {
			window.wp.i18n.setLocaleData(
				{ 'text direction\u0004ltr': [ 'rtl' ] },
				'default'
			);
			document.documentElement.dir = 'rtl';
			document.body.classList.add( 'rtl' );
		} );
		expect( await page.evaluate( () => window.wp.i18n.isRTL() ) ).toBe(
			true
		);
		const { modal: rtlModal } = await openModal( page, editor );
		await settleVisuals( page );
		const rtlRecord = {
			method: 'runtime WordPress i18n text-direction locale data, document dir=rtl, and WordPress rtl body class before modal render',
			isRTL: await page.evaluate( () => window.wp.i18n.isRTL() ),
			category: await modalStructureRecord( page, rtlModal ),
		};
		expect(
			rtlRecord.category.categoryChevrons.every(
				( chevron ) => 'left' === chevron.direction
			)
		).toBe( true );
		await fullViewportScreenshot( page, 'M12-modal-category-rtl-320x800' );
		rtlRecord.details = {};
		for ( const name of SECTION_NAMES ) {
			const category = rtlModal.getByRole( 'button', {
				name,
				exact: true,
			} );
			await category.click();
			const back = rtlModal.getByRole( 'button', {
				name: 'Back',
				exact: true,
			} );
			await expect( back ).toBeFocused();
			rtlRecord.details[ name ] = await modalStructureRecord(
				page,
				rtlModal
			);
			expect( rtlRecord.details[ name ].backChevron.direction ).toBe(
				'right'
			);
			expectSectionLogicalStartsToAlign( rtlRecord.details[ name ] );
			await fullViewportScreenshot(
				page,
				`M12-M15-modal-${ name.toLowerCase() }-detail-rtl-320x800`
			);
			await back.click();
			await expect( category ).toBeFocused();
		}
		writeRecord( 'M12-modal-rtl-320x800', rtlRecord );
	} );
} );
