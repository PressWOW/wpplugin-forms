/**
 * Conditional-visibility schema and DOM state.
 *
 * @package
 */

import { createFormulaRuntime } from '../formulas/formula-engine';
import { createFormulaVariables } from '../formulas/formula-variables';

const CONTROL_SELECTOR = 'input, select, textarea, button';
const PENDING_CONTROL_SELECTOR =
	'button[type="submit"], button[type="reset"], button[data-pwforms-action]';

const safeString = ( value ) => ( typeof value === 'string' ? value : '' );

const safeInteger = ( value, fallback = null ) =>
	Number.isInteger( value ) && value >= 0 ? value : fallback;

/**
 * Read and normalize the renderer-owned visibility schema.
 *
 * @param {Element} form Form root.
 * @return {Array} Safe descriptors in document order.
 */
export const safeVisibilitySchema = ( form ) => {
	const node = form?.querySelector?.(
		'script[data-pwforms-visibility-schema]'
	);
	if ( ! node ) {
		return [];
	}

	let parsed;
	try {
		parsed = JSON.parse( node.textContent || '[]' );
	} catch {
		return [];
	}
	if ( ! Array.isArray( parsed ) ) {
		return [];
	}

	return parsed
		.filter(
			( item ) =>
				item &&
				typeof item === 'object' &&
				! Array.isArray( item ) &&
				typeof item.id === 'string' &&
				item.id !== '' &&
				typeof item.source === 'string' &&
				item.source !== '' &&
				Number.isInteger( item.fieldBoundary ) &&
				item.fieldBoundary >= 0
		)
		.map( ( item ) => ( {
			id: item.id,
			source: item.source,
			blockName: safeString( item.blockName ),
			path: safeString( item.path ),
			fieldBoundary: item.fieldBoundary,
			ancestorIds: Array.isArray( item.ancestorIds )
				? item.ancestorIds.filter(
						( id ) => typeof id === 'string' && id !== ''
					)
				: [],
			...( typeof item.fieldKey === 'string'
				? { fieldKey: item.fieldKey }
				: {} ),
			...( safeInteger( item.pageIndex ) !== null
				? { pageIndex: item.pageIndex }
				: {} ),
			...( typeof item.pageKey === 'string'
				? { pageKey: item.pageKey }
				: {} ),
		} ) );
};

/**
 * Expression-visible empty value for a hidden field.
 *
 * @param {Object} descriptor Field descriptor.
 * @return {string|Array} Empty scalar or list.
 */
export const hiddenFieldValue = ( descriptor ) =>
	descriptor?.type === 'multiple-checkboxes' ? [] : '';

/**
 * Compose authored conditional visibility with client-side page navigation.
 *
 * @param {Element} page Page root.
 * @return {boolean} Whether the page is currently shown.
 */
export const syncPageVisibility = ( page ) => {
	if ( ! page?.classList?.contains( 'pwforms-page' ) ) {
		return false;
	}
	const conditionVisible = page.dataset.pwformsConditionVisible !== 'false';
	const navigationActive = page.dataset.pwformsNavActive !== 'false';
	const serverAuthorized = page.dataset.pwformsServerVisible === 'true';
	const visible =
		( conditionVisible || serverAuthorized ) && navigationActive;
	page.style.display = visible ? '' : 'none';
	page.toggleAttribute( 'hidden', ! visible );
	page.setAttribute( 'aria-hidden', visible ? 'false' : 'true' );
	return visible;
};

/**
 * Clear a server route override without changing the condition result.
 *
 * @param {Element}     form        Form root.
 * @param {number|null} changedPage Page containing a changed source, or null.
 */
export const clearServerPageVisibility = ( form, changedPage = null ) => {
	form?.querySelectorAll?.( '.pwforms-page' ).forEach( ( page ) => {
		const pageIndex = Number.parseInt( page.dataset.pageIndex || '', 10 );
		if (
			Number.isInteger( changedPage ) &&
			Number.isInteger( pageIndex ) &&
			pageIndex <= changedPage
		) {
			return;
		}
		delete page.dataset.pwformsServerVisible;
		syncPageVisibility( page );
	} );
};

/**
 * Own the DOM side effects while the formula controller owns recalculation.
 *
 * @param {Element}                         form             Form root.
 * @param {Array}                           descriptors      Normalized visibility descriptors.
 * @param {(...args: unknown[]) => unknown} originalDisabled Resolve the control's uncomposed state.
 * @param {Object}                          formulaRuntime   Controller-owned formula runtime.
 * @return {Object} Visibility state.
 */
export const createVisibilityState = (
	form,
	descriptors,
	originalDisabled = ( control ) => control.disabled === true,
	formulaRuntime = createFormulaRuntime()
) => {
	const results = new Map();
	const roots = new Map();
	const disabledSnapshots = new WeakMap();
	const managedControls = new Set();
	const descriptorsByBoundary = new Map();
	let previousResults = new Map();
	let changed = false;
	descriptors.forEach( ( descriptor ) => {
		const atBoundary =
			descriptorsByBoundary.get( descriptor.fieldBoundary ) || [];
		atBoundary.push( descriptor );
		descriptorsByBoundary.set( descriptor.fieldBoundary, atBoundary );
	} );

	const refreshRoots = () => {
		roots.clear();
		const knownIds = new Set(
			descriptors.map( ( descriptor ) => descriptor.id )
		);
		form.querySelectorAll( '[data-pwforms-condition-id]' ).forEach(
			( root ) => {
				const id = root.dataset.pwformsConditionId;
				if ( knownIds.has( id ) && ! roots.has( id ) ) {
					roots.set( id, root );
				}
			}
		);
	};
	refreshRoots();

	const beginPass = () => {
		previousResults = new Map( results );
		changed = false;
		results.clear();
	};

	const evaluateBoundary = (
		boundary,
		fieldDescriptors,
		expressionValues
	) => {
		( descriptorsByBoundary.get( boundary ) || [] ).forEach(
			( descriptor ) => {
				const variables = createFormulaVariables(
					fieldDescriptors,
					expressionValues,
					boundary
				);
				const evaluation = formulaRuntime.evaluateCondition(
					descriptor.source,
					variables
				);
				const ancestorsVisible = descriptor.ancestorIds.every(
					( id ) => results.get( id ) === true
				);
				const visible =
					ancestorsVisible &&
					evaluation.success === true &&
					evaluation.value === true;
				if ( previousResults.get( descriptor.id ) !== visible ) {
					changed = true;
				}
				results.set( descriptor.id, visible );
				const root = roots.get( descriptor.id );
				if ( root ) {
					if ( root.classList.contains( 'pwforms-page' ) ) {
						root.dataset.pwformsConditionVisible = visible
							? 'true'
							: 'false';
						syncPageVisibility( root );
					} else {
						root.hidden = ! visible;
						root.setAttribute(
							'aria-hidden',
							visible ? 'false' : 'true'
						);
					}
				}
			}
		);
	};

	const fieldIsVisible = ( controls, previous = true ) => {
		if ( controls.length === 0 ) {
			return previous;
		}
		return controls.every( ( control ) => {
			let node = control.closest( '[data-pwforms-condition-id]' );
			while ( node && form.contains( node ) ) {
				const id = node.dataset.pwformsConditionId;
				if ( results.has( id ) && results.get( id ) !== true ) {
					return false;
				}
				node = node.parentElement?.closest(
					'[data-pwforms-condition-id]'
				);
			}
			return true;
		} );
	};

	const syncDisabledControls = () => {
		const shouldDisable = new Set();
		results.forEach( ( visible, id ) => {
			const root = roots.get( id );
			if (
				visible ||
				! root ||
				! form.contains( root ) ||
				( root.classList.contains( 'pwforms-page' ) &&
					root.dataset.pwformsServerVisible === 'true' )
			) {
				return;
			}
			root.querySelectorAll( CONTROL_SELECTOR ).forEach( ( control ) =>
				shouldDisable.add( control )
			);
		} );

		shouldDisable.forEach( ( control ) => {
			if ( ! disabledSnapshots.has( control ) ) {
				disabledSnapshots.set(
					control,
					originalDisabled( control ) === true
				);
				managedControls.add( control );
			}
			control.disabled = true;
		} );

		Array.from( managedControls ).forEach( ( control ) => {
			if ( shouldDisable.has( control ) ) {
				return;
			}
			const belongsToForm = form.contains( control );
			const submitted =
				belongsToForm &&
				form.classList.contains( 'pwforms-form--submitted' );
			const pendingOwner =
				belongsToForm &&
				form.dataset.pwformsPending === 'true' &&
				control.matches?.( PENDING_CONTROL_SELECTOR );
			if ( submitted || pendingOwner ) {
				control.disabled = true;
				return;
			}
			control.disabled = disabledSnapshots.get( control ) === true;
			disabledSnapshots.delete( control );
			managedControls.delete( control );
		} );
	};

	return {
		descriptors,
		results,
		roots,
		maximumBoundary: descriptors.reduce(
			( maximum, descriptor ) =>
				Math.max( maximum, descriptor.fieldBoundary ),
			0
		),
		beginPass,
		refreshRoots,
		evaluateBoundary,
		fieldIsVisible,
		syncDisabledControls,
		hasChanged: () => changed,
	};
};
