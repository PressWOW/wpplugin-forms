/**
 * Exhaustive frontend visual-acceptance evidence for contract rows F01–F18.
 *
 * This is intentionally separate from the functional suite. Each checkpoint
 * writes an uncropped PNG and a machine-readable record of the rendered form,
 * its accessibility state, focus, geometry, and overflow.
 *
 * @package
 */

const fs = require( 'fs' );
const path = require( 'path' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const AFTER = path.join( __dirname, 'artifacts', 'visual-acceptance', 'after' );
const MEASUREMENTS = path.join( AFTER, 'measurements' );
const SUBMISSIONS_ENDPOINT =
	/\/pwforms\/v1\/submissions(?:\?|$)|pwforms%2Fv1%2Fsubmissions/i;
const RESPONSES_ENDPOINT =
	/\/pwforms\/v1\/responses(?:\/|\?|$)|pwforms%2Fv1%2Fresponses/i;

const isResponseCreateUrl = ( rawUrl ) => {
	const url = new URL( rawUrl );
	const restRoute = ( url.searchParams.get( 'rest_route' ) || '' ).replace(
		/\/$/,
		''
	);
	const pathname = url.pathname.replace( /\/$/, '' );

	return (
		restRoute === '/pwforms/v1/responses' ||
		pathname.endsWith( '/wp-json/pwforms/v1/responses' )
	);
};

const SINGLE_CONTENT =
	'<!-- wp:pwforms/textfield {"fieldKey":"required_email","label":"Émail requis","inputType":"email","placeholder":"nom@example.com","validationRules":[{"id":"00000000-0000-4000-8000-000000000001","type":"required","parameters":{},"messageMode":"default","message":""}]} /-->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"long_optional","label":"Optional label that deliberately contains one hundred and twenty characters so wrapping, alignment, containment, and rhythm remain visible in narrow layouts","defaultValue":"Authored default"} /-->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"arabic","label":"الاسم الكامل","placeholder":"اكتب اسمك"} /-->' +
	'<!-- wp:pwforms/textarea {"fieldKey":"cjk_message","label":"お問い合わせ内容","defaultValue":"既定のメッセージ"} /-->' +
	'<!-- wp:pwforms/single-checkbox {"fieldKey":"consent","label":"I agree to the required terms","value":"yes","validationRules":[{"id":"00000000-0000-4000-8000-000000000002","type":"required","parameters":{},"messageMode":"default","message":""}],"defaultChecked":false} /-->' +
	'<!-- wp:pwforms/multiple-checkboxes {"fieldKey":"topics","label":"Topics — sujets — المواضيع","options":[{"value":"alpha","label":"Très long accented choice that must wrap without colliding with its checkbox","defaultChecked":true},{"value":"arabic","label":"خيار باللغة العربية","defaultChecked":false},{"value":"empty","label":"Option 3","defaultChecked":false}]} /-->' +
	'<!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"プラン","defaultValue":"pro","options":[{"value":"basic","label":"Básico"},{"value":"pro","label":"プロフェッショナル"}]} /-->' +
	'<!-- wp:pwforms/dropdown {"fieldKey":"country","label":"Country / 国家","placeholder":"Choose a country","defaultValue":"ch","options":[{"value":"ch","label":"Schweiz"},{"value":"jp","label":"日本"}]} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Reset authored defaults","action":"reset"} /--><!-- wp:pwforms/button {"text":"Send form","action":"submit"} /--><!-- /wp:pwforms/buttons -->';

const MULTI_CONTENT =
	'<!-- wp:pwforms/page {"pageIndex":0,"pageTitle":"Identity"} -->' +
	'<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","defaultValue":"Authored name","validationRules":[{"id":"00000000-0000-4000-8000-000000000003","type":"required","parameters":{},"messageMode":"default","message":""}]} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Reset","action":"reset"} /--><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->' +
	'<!-- wp:pwforms/page {"pageIndex":1,"pageTitle":"Details"} -->' +
	'<!-- wp:pwforms/textarea {"fieldKey":"details","label":"Details","defaultValue":"Authored details"} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Back","action":"previous"} /--><!-- wp:pwforms/button {"text":"Next","action":"next"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->' +
	'<!-- wp:pwforms/page {"pageIndex":2,"pageTitle":"Review"} -->' +
	'<!-- wp:pwforms/dropdown {"fieldKey":"language","label":"Preferred language","defaultValue":"de","options":[{"value":"de","label":"Deutsch"},{"value":"ja","label":"日本語"}]} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Back","action":"previous"} /--><!-- wp:pwforms/button {"text":"Reset","action":"reset"} /--><!-- wp:pwforms/button {"text":"Submit","action":"submit"} /--><!-- /wp:pwforms/buttons -->' +
	'<!-- /wp:pwforms/page -->';

const DUPLICATE_CONTENT =
	'<!-- wp:pwforms/textfield {"fieldKey":"duplicate_name","label":"Name","validationRules":[{"id":"00000000-0000-4000-8000-000000000004","type":"required","parameters":{},"messageMode":"default","message":""}]} /-->' +
	'<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send form","action":"submit"} /--><!-- /wp:pwforms/buttons -->';

const ensureEvidenceDirectories = () => {
	fs.mkdirSync( MEASUREMENTS, { recursive: true } );
	fs.writeFileSync(
		path.join( MEASUREMENTS, 'frontend-f01-f18-index.json' ),
		JSON.stringify(
			{
				schema: {
					screenshot: 'after/<stem>.png',
					measurement: 'after/measurements/<stem>.json',
					records:
						'viewport, devicePixelRatio, direction, active focus, form/page/field/control/button/message/progress boxes, accessible names, invalid/busy/live states, and overflow',
				},
				rows: {
					F01: [ 'frontend-f01-default-1440x1000' ],
					F02: [ 'frontend-f02-default-320x800' ],
					F03: [
						'frontend-f03-f12-left-1440x1000',
						'frontend-f03-f12-left-320x800',
						'frontend-f03-f12-top-1440x1000',
						'frontend-f03-f12-top-320x800',
						'frontend-f03-f12-inside-1440x1000',
						'frontend-f03-f12-inside-320x800',
					],
					F04: [
						'frontend-f04-validation-1440x1000',
						'frontend-f04-validation-320x800',
					],
					F05: [
						'frontend-f05-f17-corrected-pending-submit-1440x1000',
						'frontend-f05-f17-corrected-pending-submit-320x800',
					],
					F06: [
						'frontend-f06-reset-authored-defaults-1440x1000',
						'frontend-f06-reset-authored-defaults-320x800',
						'frontend-f06-f18-multi-reset-1440x1000',
						'frontend-f06-f18-multi-reset-320x800',
					],
					F07: [
						'frontend-f07-multi-initial-1440x1000',
						'frontend-f07-multi-initial-320x800',
					],
					F08: [
						'frontend-f08-f18-multi-middle-1440x1000',
						'frontend-f08-f18-multi-middle-320x800',
						'frontend-f08-f18-multi-final-1440x1000',
						'frontend-f08-f18-multi-final-320x800',
					],
					F09: [
						'frontend-f09-back-edit-forward-1440x1000',
						'frontend-f09-back-edit-forward-320x800',
					],
					F10: {
						qualification:
							'Every terminal receipt follows the authored confirmation. Inline status is captured separately when no redirect is configured.',
						artifacts: [
							'frontend-f10-genuine-redirect-1440x1000',
							'frontend-f10-genuine-redirect-320x800',
							'frontend-f10-inline-success-1440x1000',
							'frontend-f10-inline-success-320x800',
							'frontend-f10-multi-success-1440x1000',
						],
					},
					F11: [
						'frontend-f11-server-error-1440x1000',
						'frontend-f11-server-error-320x800',
					],
					F12: [
						'frontend-f03-f12-left-1440x1000',
						'frontend-f03-f12-left-320x800',
						'frontend-f03-f12-top-1440x1000',
						'frontend-f03-f12-top-320x800',
						'frontend-f03-f12-inside-1440x1000',
						'frontend-f03-f12-inside-320x800',
					],
					F13: [
						'frontend-f13-keyboard-left-1440x1000',
						'frontend-f13-keyboard-left-320x800',
						'frontend-f13-keyboard-top-1440x1000',
						'frontend-f13-keyboard-top-320x800',
						'frontend-f13-keyboard-inside-1440x1000',
						'frontend-f13-keyboard-inside-320x800',
					],
					F14: [
						'frontend-f14-rtl-single-1440x1000',
						'frontend-f14-rtl-single-320x800',
						'frontend-f14-rtl-multi-1440x1000',
						'frontend-f14-rtl-multi-320x800',
					],
					F15: [ 'frontend-f15-validation-reflow-720x900' ],
					F16: [ 'frontend-f16-duplicate-embeds-1440x1000' ],
					F17: [
						'frontend-f17-pending-next-1440x1000',
						'frontend-f17-pending-next-320x800',
						'frontend-f17-pending-submit-1440x1000',
					],
					F18: [
						'frontend-f08-f18-multi-middle-1440x1000',
						'frontend-f08-f18-multi-middle-320x800',
						'frontend-f08-f18-multi-final-1440x1000',
						'frontend-f08-f18-multi-final-320x800',
						'frontend-f06-f18-multi-reset-1440x1000',
						'frontend-f06-f18-multi-reset-320x800',
					],
				},
			},
			null,
			2
		)
	);
};

const resetFrontendEvidence = () => {
	fs.mkdirSync( MEASUREMENTS, { recursive: true } );
	for ( const filename of fs.readdirSync( AFTER ) ) {
		if ( /^frontend-f.*\.png$/.test( filename ) ) {
			fs.unlinkSync( path.join( AFTER, filename ) );
		}
	}
	for ( const filename of fs.readdirSync( MEASUREMENTS ) ) {
		if ( /^frontend-f.*\.json$/.test( filename ) ) {
			fs.unlinkSync( path.join( MEASUREMENTS, filename ) );
		}
	}
	ensureEvidenceDirectories();
};

const cleanRecords = async ( requestUtils ) => {
	await requestUtils.deleteAllPages();
	for ( const type of [ 'pwforms_form', 'pwforms_submission' ] ) {
		const records = await requestUtils.rest( {
			path: `/wp/v2/${ type }`,
			params: {
				context: 'edit',
				per_page: 100,
				status: 'publish,future,draft,pending,private,trash',
			},
		} );
		await Promise.all(
			records.map( ( record ) =>
				requestUtils.rest( {
					method: 'DELETE',
					path: `/wp/v2/${ type }/${ record.id }`,
					params: { force: true },
				} )
			)
		);
	}
};

const seedFormPage = async (
	requestUtils,
	{
		content,
		labelPosition = 'top',
		title = 'Frontend evidence',
		embeds = 1,
		redirectUrl = '',
	}
) => {
	const form = await requestUtils.createRecord( 'pwforms_form', {
		status: 'publish',
		title,
		content,
	} );
	await requestUtils.rest( {
		method: 'POST',
		path: `/wp/v2/pwforms_form/${ form.id }`,
		data: {
			meta: {
				_pwforms_label_position: labelPosition,
				_pwforms_recipient_email: 'editor@example.org',
				_pwforms_redirect_url: redirectUrl,
			},
		},
	} );

	const embed = `<!-- wp:pwforms/form {"formId":${ form.id }} /-->`;
	const landing = await requestUtils.createPage( {
		status: 'publish',
		title: `${ title } landing`,
		content: Array.from( { length: embeds }, () => embed ).join( '\n' ),
	} );
	return { form, landing };
};

const collectFrontendRecord = async ( page, state ) =>
	page.evaluate( ( stateName ) => {
		const rect = ( element ) =>
			element ? element.getBoundingClientRect().toJSON() : null;
		const style = ( element ) => {
			if ( ! element ) {
				return null;
			}
			const computed = window.getComputedStyle( element );
			return {
				display: computed.display,
				visibility: computed.visibility,
				direction: computed.direction,
				boxSizing: computed.boxSizing,
				gap: computed.gap,
				rowGap: computed.rowGap,
				columnGap: computed.columnGap,
				padding: computed.padding,
				margin: computed.margin,
				border: computed.border,
				borderRadius: computed.borderRadius,
				fontSize: computed.fontSize,
				fontWeight: computed.fontWeight,
				lineHeight: computed.lineHeight,
				overflowX: computed.overflowX,
				overflowY: computed.overflowY,
			};
		};
		const accessibleName = ( control ) => {
			const ariaLabel = control.getAttribute( 'aria-label' );
			if ( ariaLabel ) {
				return ariaLabel;
			}
			if ( control.labels?.length ) {
				return Array.from( control.labels )
					.map( ( label ) => label.textContent.trim() )
					.join( ' ' );
			}
			const fieldset = control.closest( 'fieldset' );
			if ( fieldset ) {
				const legend = fieldset.querySelector( ':scope > legend' );
				const option = control.closest( 'label' )?.textContent?.trim();
				return [ legend?.textContent?.trim(), option ]
					.filter( Boolean )
					.join( ' ' );
			}
			return control.getAttribute( 'placeholder' ) || '';
		};
		const controlRecord = ( control ) => ( {
			tag: control.tagName,
			type: control.getAttribute( 'type' ) || '',
			name: control.getAttribute( 'name' ) || '',
			id: control.id,
			classes: control.className,
			accessibleName: accessibleName( control ),
			placeholder: control.getAttribute( 'placeholder' ) || '',
			value: control.value,
			checked: 'checked' in control ? control.checked : null,
			disabled: control.disabled,
			required:
				control.required ||
				control.getAttribute( 'aria-required' ) === 'true',
			invalid: control.getAttribute( 'aria-invalid' ),
			describedBy: control.getAttribute( 'aria-describedby' ) || '',
			focused: control === control.ownerDocument.activeElement,
			box: rect( control ),
			style: style( control ),
		} );
		const activeElement = document.body.ownerDocument.activeElement;
		const activeElementState = activeElement
			? {
					tag: activeElement.tagName,
					type: activeElement.getAttribute( 'type' ) || '',
					name: activeElement.getAttribute( 'name' ) || '',
					text: activeElement.textContent?.trim() || '',
					ariaLabel: activeElement.getAttribute( 'aria-label' ) || '',
					box: rect( activeElement ),
			  }
			: null;

		const forms = Array.from(
			document.querySelectorAll( 'form[data-pwforms-form]' )
		).map( ( form, formIndex ) => {
			const formBox = form.getBoundingClientRect();
			const fields = Array.from(
				form.querySelectorAll( '.pwforms-field' )
			).filter( ( field ) => ! field.closest( '[hidden]' ) );
			const controls = Array.from(
				form.querySelectorAll( 'input, textarea, select' )
			).filter( ( control ) => ! control.closest( '[hidden]' ) );
			const buttons = Array.from(
				form.querySelectorAll( 'button' )
			).filter( ( button ) => ! button.closest( '[hidden]' ) );
			const message = form.querySelector( '[data-pwforms-message]' );
			const progress = form.querySelector( '[data-pwforms-progress]' );
			const visiblePages = Array.from(
				form.querySelectorAll( '.pwforms-page' )
			).filter( ( formPage ) => ! formPage.hidden );

			return {
				index: formIndex,
				instance: form.dataset.pwformsInstance || '',
				busy: form.getAttribute( 'aria-busy' ),
				pending: form.dataset.pwformsPending || '',
				submitted: form.classList.contains( 'pwforms-form--submitted' ),
				box: rect( form ),
				style: style( form ),
				pages: visiblePages.map( ( formPage ) => ( {
					index: formPage.dataset.pageIndex || '',
					hidden: formPage.hidden,
					box: rect( formPage ),
					style: style( formPage ),
				} ) ),
				fields: fields.map( ( field ) => {
					const label = field.querySelector(
						':scope > .pwforms-field__label'
					);
					const error = field.querySelector(
						':scope > .pwforms-field__error'
					);
					return {
						classes: field.className,
						box: rect( field ),
						style: style( field ),
						label: label
							? {
									text: label.textContent.trim(),
									box: rect( label ),
									style: style( label ),
							  }
							: null,
						error: error
							? {
									id: error.id,
									text: error.textContent.trim(),
									hidden: error.hidden,
									box: rect( error ),
							  }
							: null,
					};
				} ),
				controls: controls.map( controlRecord ),
				buttons: buttons.map( ( button ) => ( {
					text: button.textContent.trim(),
					action: button.dataset.pwformsAction || '',
					disabled: button.disabled,
					focused: button === button.ownerDocument.activeElement,
					box: rect( button ),
					style: style( button ),
				} ) ),
				message: message
					? {
							text: message.textContent.trim(),
							role: message.getAttribute( 'role' ),
							live: message.getAttribute( 'aria-live' ),
							tabIndex: message.tabIndex,
							focused:
								message === message.ownerDocument.activeElement,
							box: rect( message ),
							style: style( message ),
					  }
					: null,
				progress: progress
					? {
							text: progress.textContent.trim(),
							live: progress.getAttribute( 'aria-live' ),
							box: rect( progress ),
							style: style( progress ),
					  }
					: null,
				overflow: {
					scrollWidth: form.scrollWidth,
					clientWidth: form.clientWidth,
					horizontal: form.scrollWidth > form.clientWidth + 1,
					outsideForm: [ ...fields, ...controls, ...buttons ]
						.filter( ( element ) => {
							const box = element.getBoundingClientRect();
							return (
								box.left < formBox.left - 1 ||
								box.right > formBox.right + 1
							);
						} )
						.map(
							( element ) =>
								element.getAttribute( 'name' ) ||
								element.textContent?.trim() ||
								element.className
						),
				},
			};
		} );

		return {
			state: stateName,
			url: window.location.href,
			viewport: {
				width: window.innerWidth,
				height: window.innerHeight,
			},
			devicePixelRatio: window.devicePixelRatio,
			direction: window.getComputedStyle( document.documentElement )
				.direction,
			activeElement: activeElementState,
			document: {
				htmlBackground: window.getComputedStyle(
					document.documentElement
				).backgroundColor,
				bodyBackground: window.getComputedStyle( document.body )
					.backgroundColor,
				scrollWidth: document.documentElement.scrollWidth,
				clientWidth: document.documentElement.clientWidth,
				scrollHeight: document.documentElement.scrollHeight,
				clientHeight: document.documentElement.clientHeight,
				horizontalOverflow:
					document.documentElement.scrollWidth >
					document.documentElement.clientWidth + 1,
			},
			forms,
		};
	}, state );

const capture = async ( page, name, { fullPage = false } = {} ) => {
	await page.evaluate( () => {
		document.documentElement.style.backgroundColor = '#fff';
		document.body.style.backgroundColor = '#fff';
	} );
	await page.evaluate(
		() =>
			new Promise( ( resolve ) => {
				window.requestAnimationFrame( () => {
					window.requestAnimationFrame( resolve );
				} );
			} )
	);
	const record = await collectFrontendRecord( page, name );
	await page.screenshot( {
		path: path.join( AFTER, `${ name }.png` ),
		fullPage,
	} );
	fs.writeFileSync(
		path.join( MEASUREMENTS, `${ name }.json` ),
		JSON.stringify( record, null, 2 )
	);
	return record;
};

const expectContained = ( record ) => {
	expect( record.document.horizontalOverflow ).toBe( false );
	for ( const form of record.forms ) {
		expect( form.overflow.horizontal ).toBe( false );
		expect( form.overflow.outsideForm ).toEqual( [] );
	}
};

const openLanding = async ( page, landing, viewport ) => {
	await page.setViewportSize( viewport );
	await page.goto( landing.link );
	await page.locator( 'form[data-pwforms-form]' ).first().waitFor();
	await page.evaluate( () => {
		document.documentElement.setAttribute( 'dir', 'ltr' );
		document.body.setAttribute( 'dir', 'ltr' );
		document.documentElement.style.backgroundColor = '#fff';
		document.body.style.backgroundColor = '#fff';
	} );
};

test.describe( 'frontend visual-acceptance evidence F01–F18', () => {
	test.describe.configure( { mode: 'serial' } );
	test.beforeAll( resetFrontendEvidence );

	test.beforeEach( async ( { requestUtils } ) => {
		ensureEvidenceDirectories();
		await requestUtils.activatePlugin( 'presswow-forms' );
		await requestUtils.activateTheme( 'theme' );
		await cleanRecords( requestUtils );
		await requestUtils
			.rest( {
				method: 'POST',
				path: '/pwforms-test/v1/reset-rate-limit',
			} )
			.catch( () => {} );
	} );

	test( 'single-page labels, text, keyboard, validation, correction, Reset, success, error, RTL, reflow, and duplicate embeds', async ( {
		page,
		requestUtils,
	} ) => {
		for ( const labelPosition of [ 'left', 'top', 'inside' ] ) {
			const { landing } = await seedFormPage( requestUtils, {
				content: SINGLE_CONTENT,
				labelPosition,
				title: `Single ${ labelPosition }`,
			} );

			for ( const viewport of [
				{ width: 1440, height: 1000 },
				{ width: 320, height: 800 },
			] ) {
				await openLanding( page, landing, viewport );
				const stem = `frontend-f03-f12-${ labelPosition }-${ viewport.width }x${ viewport.height }`;
				const record = await capture( page, stem );
				expectContained( record );
				const controls = record.forms[ 0 ].controls;
				expect( controls ).not.toHaveLength( 0 );
				controls.forEach( ( control ) => {
					expect( control.accessibleName ).toBeDefined();
				} );
				if ( labelPosition === 'top' ) {
					const acceptanceName =
						viewport.width === 1440
							? 'frontend-f01-default-1440x1000'
							: 'frontend-f02-default-320x800';
					await capture( page, acceptanceName );
					const fields = record.forms[ 0 ].fields;
					const gaps = fields.slice( 1 ).map( ( field, index ) => {
						const previous = fields[ index ].box;
						return field.box.y - ( previous.y + previous.height );
					} );
					gaps.forEach( ( gap ) =>
						expect( gap ).toBeCloseTo( 24, 0 )
					);
					const boxedControls = controls.filter( ( control ) =>
						String( control.classes ).includes(
							'pwforms-field__control'
						)
					);
					const starts = boxedControls.map(
						( control ) => control.box.x
					);
					const ends = boxedControls.map(
						( control ) => control.box.x + control.box.width
					);
					expect(
						Math.max( ...starts ) - Math.min( ...starts )
					).toBeLessThanOrEqual( 1 );
					expect(
						Math.max( ...ends ) - Math.min( ...ends )
					).toBeLessThanOrEqual( 1 );
				}

				const enabled = page
					.locator( 'form[data-pwforms-form]' )
					.locator(
						'input:not([type="radio"]):not([disabled]), input[type="radio"]:checked, textarea:not([disabled]), select:not([disabled]), button:not([disabled])'
					);
				const count = await enabled.count();
				await enabled.evaluateAll( ( elements ) => {
					elements.forEach( ( element, index ) => {
						element.dataset.visualJourneyIndex = String( index );
					} );
				} );
				const journey = [];
				await enabled.first().focus();
				for ( let index = 0; index < count; index++ ) {
					journey.push(
						await page.evaluate( () => ( {
							tag: document.body.ownerDocument.activeElement
								?.tagName,
							index:
								document.body.ownerDocument.activeElement
									?.dataset.visualJourneyIndex || '',
							name:
								document.body.ownerDocument.activeElement?.getAttribute(
									'name'
								) ||
								document.body.ownerDocument.activeElement?.textContent?.trim() ||
								'',
						} ) )
					);
					if ( index < count - 1 ) {
						await page.keyboard.press( 'Tab' );
					}
				}
				expect( journey ).toHaveLength( count );
				expect( journey.map( ( stop ) => stop.index ) ).toEqual(
					Array.from( { length: count }, ( unused, index ) =>
						String( index )
					)
				);
				fs.writeFileSync(
					path.join( MEASUREMENTS, `${ stem }-keyboard.json` ),
					JSON.stringify( journey, null, 2 )
				);
				await capture(
					page,
					`frontend-f13-keyboard-${ labelPosition }-${ viewport.width }x${ viewport.height }`,
					{ fullPage: false }
				);
			}
		}

		const { landing } = await seedFormPage( requestUtils, {
			content: SINGLE_CONTENT,
			labelPosition: 'top',
			title: 'Single validation and states',
		} );
		for ( const viewport of [
			{ width: 1440, height: 1000 },
			{ width: 320, height: 800 },
		] ) {
			await openLanding( page, landing, viewport );
			const send = page.getByRole( 'button', { name: 'Send form' } );
			await send.click();
			const summary = page.locator(
				'[data-pwforms-validation-message]'
			);
			await expect( summary ).toBeFocused();
			await expect( summary ).toHaveAttribute( 'role', 'alert' );
			const validation = await capture(
				page,
				`frontend-f04-validation-${ viewport.width }x${ viewport.height }`
			);
			expectContained( validation );
			const invalid = validation.forms[ 0 ].controls.filter(
				( control ) => control.invalid === 'true'
			);
			expect( invalid.length ).toBeGreaterThanOrEqual( 2 );
			const consentField = page.locator(
				'.pwforms-field--single-checkbox'
			);
			const checkboxErrorBelow = await consentField.evaluate(
				( field ) => {
					const label = field.querySelector(
						'.pwforms-field__label'
					);
					const error = field.querySelector(
						'.pwforms-field__error'
					);
					return (
						error.getBoundingClientRect().top >=
						label.getBoundingClientRect().bottom
					);
				}
			);
			expect( checkboxErrorBelow ).toBe( true );

			await page.getByLabel( /Émail requis/ ).fill( 'valid@example.org' );
			await page.getByLabel( /I agree to the required terms/ ).check();
			let releaseSubmit;
			await page.route( SUBMISSIONS_ENDPOINT, async ( route ) => {
				await new Promise( ( resolve ) => {
					releaseSubmit = () => {
						resolve();
					};
				} );
				await route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( {
						success: true,
						redirect_url: '',
						confirmation: { redirect_url: '' },
					} ),
				} );
			} );
			await send.click();
			await expect.poll( () => typeof releaseSubmit ).toBe( 'function' );
			await expect(
				page.locator( 'form[data-pwforms-form]' )
			).toHaveAttribute( 'aria-busy', 'true' );
			await expect( send ).toBeDisabled();
			const pending = await capture(
				page,
				`frontend-f05-f17-corrected-pending-submit-${ viewport.width }x${ viewport.height }`
			);
			expect(
				pending.forms[ 0 ].controls.every(
					( control ) => control.invalid !== 'true'
				)
			).toBe( true );
			releaseSubmit();
			const successMessage = page.locator(
				'[data-pwforms-status-message]'
			);
			await expect( successMessage ).toHaveAttribute( 'role', 'status' );
			await expect( successMessage ).toBeFocused();
			const success = await capture(
				page,
				`frontend-f10-inline-success-${ viewport.width }x${ viewport.height }`
			);
			expect( success.forms[ 0 ].submitted ).toBe( false );
			expect(
				success.forms[ 0 ].controls.every(
					( control ) => ! control.disabled
				)
			).toBe( true );
			await page.unroute( SUBMISSIONS_ENDPOINT );
		}

		await openLanding( page, landing, { width: 1440, height: 1000 } );
		await page.getByLabel( /Optional label/ ).fill( 'Changed' );
		await page.getByLabel( /お問い合わせ内容/ ).fill( 'Changed' );
		await page.getByLabel( /Très long accented/ ).uncheck();
		await page.getByLabel( /Básico/ ).check();
		await page.getByLabel( /Country/ ).selectOption( 'jp' );
		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await page
			.getByRole( 'button', { name: 'Reset authored defaults' } )
			.click();
		await expect( page.getByLabel( /Optional label/ ) ).toHaveValue(
			'Authored default'
		);
		await expect( page.getByLabel( /お問い合わせ内容/ ) ).toHaveValue(
			'既定のメッセージ'
		);
		await expect( page.getByLabel( /Très long accented/ ) ).toBeChecked();
		await expect( page.getByLabel( /プロフェッショナル/ ) ).toBeChecked();
		await expect( page.getByLabel( /Country/ ) ).toHaveValue( 'ch' );
		await expect( page.getByLabel( /Émail requis/ ) ).toBeFocused();
		await capture( page, 'frontend-f06-reset-authored-defaults-1440x1000' );

		await openLanding( page, landing, { width: 320, height: 800 } );
		await page.getByLabel( /Optional label/ ).fill( 'Changed' );
		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await page
			.getByRole( 'button', { name: 'Reset authored defaults' } )
			.click();
		await expect( page.getByLabel( /Optional label/ ) ).toHaveValue(
			'Authored default'
		);
		await expect( page.getByLabel( /Émail requis/ ) ).toBeFocused();
		await capture( page, 'frontend-f06-reset-authored-defaults-320x800' );

		for ( const viewport of [
			{ width: 1440, height: 1000 },
			{ width: 320, height: 800 },
		] ) {
			await openLanding( page, landing, viewport );
			await page.getByLabel( /Émail requis/ ).fill( 'valid@example.org' );
			await page.getByLabel( /I agree to the required terms/ ).check();
			await page.route( SUBMISSIONS_ENDPOINT, ( route ) =>
				route.fulfill( {
					status: 500,
					contentType: 'application/json',
					body: JSON.stringify( {
						code: 'pwforms_visual_test_error',
						message:
							'The test server could not complete this request.',
						data: { status: 500 },
					} ),
				} )
			);
			await page.getByRole( 'button', { name: 'Send form' } ).click();
			await expect(
				page.locator( '[data-pwforms-message]' )
			).toBeFocused();
			await expect(
				page.getByRole( 'button', { name: 'Send form' } )
			).toBeEnabled();
			const error = await capture(
				page,
				`frontend-f11-server-error-${ viewport.width }x${ viewport.height }`
			);
			expectContained( error );
			await page.unroute( SUBMISSIONS_ENDPOINT );
		}

		const thanks = await requestUtils.createPage( {
			status: 'publish',
			title: 'Frontend evidence confirmation',
			content:
				'<!-- wp:heading --><h2 class="wp-block-heading">Submission received</h2><!-- /wp:heading --><!-- wp:paragraph --><p>Thank you. The authored redirect completed.</p><!-- /wp:paragraph -->',
		} );
		const genuine = await seedFormPage( requestUtils, {
			content: SINGLE_CONTENT,
			labelPosition: 'top',
			title: 'Genuine redirect evidence',
			redirectUrl: thanks.link,
		} );
		for ( const viewport of [
			{ width: 1440, height: 1000 },
			{ width: 320, height: 800 },
		] ) {
			await openLanding( page, genuine.landing, viewport );
			await page.getByLabel( /Émail requis/ ).fill( 'valid@example.org' );
			await page.getByLabel( /I agree to the required terms/ ).check();
			await Promise.all( [
				page.waitForURL( thanks.link ),
				page.getByRole( 'button', { name: 'Send form' } ).click(),
			] );
			await expect(
				page.getByRole( 'heading', { name: 'Submission received' } )
			).toBeVisible();
			const redirected = await capture(
				page,
				`frontend-f10-genuine-redirect-${ viewport.width }x${ viewport.height }`
			);
			expect( redirected.url ).toBe( thanks.link );
			expect( redirected.forms ).toEqual( [] );
		}

		await openLanding( page, landing, { width: 720, height: 900 } );
		await page.getByRole( 'button', { name: 'Send form' } ).click();
		const reflow = await capture(
			page,
			'frontend-f15-validation-reflow-720x900'
		);
		expectContained( reflow );

		for ( const viewport of [
			{ width: 1440, height: 1000 },
			{ width: 320, height: 800 },
		] ) {
			await openLanding( page, landing, viewport );
			await page.evaluate( () => {
				document.documentElement.setAttribute( 'dir', 'rtl' );
				document.body.setAttribute( 'dir', 'rtl' );
			} );
			const rtl = await capture(
				page,
				`frontend-f14-rtl-single-${ viewport.width }x${ viewport.height }`
			);
			expectContained( rtl );
			expect( rtl.direction ).toBe( 'rtl' );
			expect( rtl.forms[ 0 ].style.direction ).toBe( 'rtl' );
		}

		const duplicate = await seedFormPage( requestUtils, {
			content: DUPLICATE_CONTENT,
			labelPosition: 'top',
			title: 'Duplicate embed identity',
			embeds: 2,
		} );
		await openLanding( page, duplicate.landing, {
			width: 1440,
			height: 1000,
		} );
		const duplicateRecord = await capture(
			page,
			'frontend-f16-duplicate-embeds-1440x1000'
		);
		expect( duplicateRecord.forms ).toHaveLength( 2 );
		expect(
			duplicateRecord.forms.every(
				( form ) => form.box.top >= 0 && form.box.bottom <= 1000
			)
		).toBe( true );
		const ids = await page
			.locator( '[id]' )
			.evaluateAll( ( elements ) =>
				elements.map( ( element ) => element.id ).filter( Boolean )
			);
		expect( new Set( ids ).size ).toBe( ids.length );
		for ( const form of duplicateRecord.forms ) {
			form.controls.forEach( ( control ) => {
				if ( control.describedBy ) {
					expect(
						form.fields.some(
							( field ) => field.error?.id === control.describedBy
						)
					).toBe( true );
				}
			} );
		}
	} );

	test( 'multi-page initial, pending Next, middle, final, Back/edit, Reset, focus, RTL, and completion states', async ( {
		page,
		requestUtils,
	} ) => {
		const { landing } = await seedFormPage( requestUtils, {
			content: MULTI_CONTENT,
			labelPosition: 'top',
			title: 'Multi-page evidence',
		} );

		for ( const viewport of [
			{ width: 1440, height: 1000 },
			{ width: 320, height: 800 },
		] ) {
			await openLanding( page, landing, viewport );
			const initial = await capture(
				page,
				`frontend-f07-multi-initial-${ viewport.width }x${ viewport.height }`
			);
			expectContained( initial );
			expect( initial.forms[ 0 ].progress.text ).toBe( 'Step 1 of 3' );

			let releaseCreate;
			await page.route( RESPONSES_ENDPOINT, async ( route ) => {
				if ( ! isResponseCreateUrl( route.request().url() ) ) {
					await route.continue();
					return;
				}
				await new Promise( ( resolve ) => {
					releaseCreate = resolve;
				} );
				await route.continue();
			} );
			await page.getByRole( 'button', { name: 'Next' } ).click();
			await expect.poll( () => typeof releaseCreate ).toBe( 'function' );
			await expect(
				page.locator( 'form[data-pwforms-form]' )
			).toHaveAttribute( 'aria-busy', 'true' );
			const pending = await capture(
				page,
				`frontend-f17-pending-next-${ viewport.width }x${ viewport.height }`
			);
			expect(
				pending.forms[ 0 ].buttons.every(
					( button ) => button.disabled
				)
			).toBe( true );
			releaseCreate();
			const middlePage = page.locator(
				'.pwforms-page[data-page-index="1"]'
			);
			await expect( middlePage ).toBeVisible();
			await page.unroute( RESPONSES_ENDPOINT );
			await expect(
				middlePage
					.locator(
						'h1, h2, h3, h4, h5, h6, input:not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled])'
					)
					.first()
			).toBeFocused();
			const middle = await capture(
				page,
				`frontend-f08-f18-multi-middle-${ viewport.width }x${ viewport.height }`
			);
			expect( middle.forms[ 0 ].progress.text ).toBe( 'Step 2 of 3' );

			await middlePage.getByLabel( 'Details' ).fill( 'Edited details' );
			await middlePage.getByRole( 'button', { name: 'Next' } ).click();
			const finalPage = page.locator(
				'.pwforms-page[data-page-index="2"]'
			);
			await expect( finalPage ).toBeVisible();
			await expect(
				finalPage
					.locator(
						'h1, h2, h3, h4, h5, h6, input:not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled])'
					)
					.first()
			).toBeFocused();
			const final = await capture(
				page,
				`frontend-f08-f18-multi-final-${ viewport.width }x${ viewport.height }`
			);
			expect( final.forms[ 0 ].progress.text ).toBe( 'Step 3 of 3' );

			await finalPage.getByRole( 'button', { name: 'Back' } ).click();
			await expect( middlePage ).toBeVisible();
			await expect(
				middlePage
					.locator(
						'h1, h2, h3, h4, h5, h6, input:not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled])'
					)
					.first()
			).toBeFocused();
			await middlePage
				.getByLabel( 'Details' )
				.fill( 'Back-edited details' );
			await middlePage.getByRole( 'button', { name: 'Next' } ).click();
			await expect( finalPage ).toBeVisible();
			await expect(
				finalPage
					.locator(
						'h1, h2, h3, h4, h5, h6, input:not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled])'
					)
					.first()
			).toBeFocused();
			await capture(
				page,
				`frontend-f09-back-edit-forward-${ viewport.width }x${ viewport.height }`
			);

			page.once( 'dialog', ( dialog ) => dialog.accept() );
			await finalPage.getByRole( 'button', { name: 'Reset' } ).click();
			const firstPage = page.locator(
				'.pwforms-page[data-page-index="0"]'
			);
			await expect( firstPage ).toBeVisible();
			await expect( firstPage.getByLabel( 'Name' ) ).toHaveValue(
				'Authored name'
			);
			await expect( firstPage.getByLabel( 'Name' ) ).toBeFocused();
			await capture(
				page,
				`frontend-f06-f18-multi-reset-${ viewport.width }x${ viewport.height }`
			);
		}

		for ( const viewport of [
			{ width: 1440, height: 1000 },
			{ width: 320, height: 800 },
		] ) {
			await openLanding( page, landing, viewport );
			await page.evaluate( () => {
				document.documentElement.setAttribute( 'dir', 'rtl' );
				document.body.setAttribute( 'dir', 'rtl' );
			} );
			const rtl = await capture(
				page,
				`frontend-f14-rtl-multi-${ viewport.width }x${ viewport.height }`
			);
			expectContained( rtl );
			expect( rtl.direction ).toBe( 'rtl' );
			expect( rtl.forms[ 0 ].style.direction ).toBe( 'rtl' );
		}

		await openLanding( page, landing, { width: 1440, height: 1000 } );
		await page.getByRole( 'button', { name: 'Next' } ).click();
		await page
			.locator( '.pwforms-page[data-page-index="1"]' )
			.getByRole( 'button', { name: 'Next' } )
			.click();
		let releaseComplete;
		await page.route( RESPONSES_ENDPOINT, async ( route ) => {
			if (
				! decodeURIComponent( route.request().url() ).includes(
					'/complete'
				)
			) {
				await route.continue();
				return;
			}
			await new Promise( ( resolve ) => {
				releaseComplete = resolve;
			} );
			await route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify( {
					success: true,
					redirect_url: '',
					confirmation: { redirect_url: '' },
				} ),
			} );
		} );
		await page.getByRole( 'button', { name: 'Submit' } ).click();
		await expect.poll( () => typeof releaseComplete ).toBe( 'function' );
		await capture( page, 'frontend-f17-pending-submit-1440x1000' );
		releaseComplete();
		await expect(
			page.locator( '[data-pwforms-message]' )
		).toHaveAttribute( 'role', 'status' );
		await expect( page.locator( '[data-pwforms-message]' ) ).toBeFocused();
		await capture( page, 'frontend-f10-multi-success-1440x1000' );
	} );
} );
