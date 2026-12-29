/**
 * Conditional-visibility schema and DOM state.
 *
 * @package
 */

import { createFormulaRuntime } from '../formulas/formula-engine';
import { createFormulaVariables } from '../formulas/formula-variables';
import {
	ACTION_BUTTON_SELECTOR,
	pageIndexOf,
	safeJsonScript,
} from './dom-controls';

const ALL_CONTROL_SELECTOR = 'input, select, textarea, button';

export const safeVisibilitySchema = ( form ) =>
	safeJsonScript( form, 'script[data-pwforms-visibility-schema]', [] )
		.filter(
			( x ) =>
				x &&
				typeof x === 'object' &&
				! Array.isArray( x ) &&
				typeof x.id === 'string' &&
				x.id !== '' &&
				typeof x.source === 'string' &&
				x.source !== '' &&
				Number.isInteger( x.fieldBoundary ) &&
				x.fieldBoundary >= 0
		)
		.map( ( x ) => ( {
			id: x.id,
			source: x.source,
			blockName: typeof x.blockName === 'string' ? x.blockName : '',
			path: typeof x.path === 'string' ? x.path : '',
			fieldBoundary: x.fieldBoundary,
			ancestorIds: Array.isArray( x.ancestorIds )
				? x.ancestorIds.filter( ( id ) => typeof id === 'string' && id )
				: [],
			...( typeof x.fieldKey === 'string'
				? { fieldKey: x.fieldKey }
				: {} ),
			...( Number.isInteger( x.pageIndex ) && x.pageIndex >= 0
				? { pageIndex: x.pageIndex }
				: {} ),
			...( typeof x.pageKey === 'string' ? { pageKey: x.pageKey } : {} ),
		} ) );

export const hiddenFieldValue = ( descriptor ) =>
	descriptor?.type === 'multiple-checkboxes' ? [] : '';

export const syncPageVisibility = ( page ) => {
	if ( ! page?.classList?.contains( 'pwforms-page' ) ) {
		return false;
	}
	const visible =
		( page.dataset.pwformsConditionVisible !== 'false' ||
			page.dataset.pwformsServerVisible === 'true' ) &&
		page.dataset.pwformsNavActive !== 'false';
	page.style.display = visible ? '' : 'none';
	page.toggleAttribute( 'hidden', ! visible );
	page.setAttribute( 'aria-hidden', visible ? 'false' : 'true' );
	return visible;
};

export const clearServerPageVisibility = ( form, changedPage = null ) => {
	for ( const page of form?.querySelectorAll?.( '.pwforms-page' ) || [] ) {
		const idx = pageIndexOf( page, -1 );
		if (
			Number.isInteger( changedPage ) &&
			idx >= 0 &&
			idx <= changedPage
		) {
			continue;
		}
		delete page.dataset.pwformsServerVisible;
		syncPageVisibility( page );
	}
};

export const createVisibilityState = (
	form,
	descriptors,
	originalDisabled = ( c ) => c.disabled === true,
	formulaRuntime = createFormulaRuntime()
) => {
	const results = new Map();
	const roots = new Map();
	const disabledSnapshots = new WeakMap();
	const managedControls = new Set();
	const byBoundary = new Map();
	const knownIds = new Set();
	let maximumBoundary = 0;
	let previousResults = new Map();
	let changed = false;

	for ( const d of descriptors ) {
		knownIds.add( d.id );
		maximumBoundary = Math.max( maximumBoundary, d.fieldBoundary );
		const list = byBoundary.get( d.fieldBoundary ) || [];
		if ( list.length === 0 ) {
			byBoundary.set( d.fieldBoundary, list );
		}
		list.push( d );
	}

	const refreshRoots = () => {
		roots.clear();
		if ( knownIds.size === 0 ) {
			return;
		}
		for ( const root of form.querySelectorAll(
			'[data-pwforms-condition-id]'
		) ) {
			const id = root.dataset.pwformsConditionId;
			if ( knownIds.has( id ) && ! roots.has( id ) ) {
				roots.set( id, root );
			}
		}
	};
	refreshRoots();

	const beginPass = () => {
		changed = false;
		if ( descriptors.length === 0 ) {
			return;
		}
		previousResults = new Map( results );
		results.clear();
	};

	const evaluateBoundary = ( boundary, fieldDescriptors, exprValues ) => {
		const list = byBoundary.get( boundary );
		if ( ! list ) {
			return;
		}
		for ( const d of list ) {
			const evalRes = formulaRuntime.evaluateCondition(
				d.source,
				createFormulaVariables( fieldDescriptors, exprValues, boundary )
			);
			const visible =
				d.ancestorIds.every( ( id ) => results.get( id ) === true ) &&
				evalRes.success === true &&
				evalRes.value === true;
			if ( previousResults.get( d.id ) !== visible ) {
				changed = true;
			}
			results.set( d.id, visible );
			const root = roots.get( d.id );
			if ( ! root ) {
				continue;
			}
			if ( root.classList.contains( 'pwforms-page' ) ) {
				root.dataset.pwformsConditionVisible = visible
					? 'true'
					: 'false';
				syncPageVisibility( root );
			} else {
				root.hidden = ! visible;
				root.setAttribute( 'aria-hidden', visible ? 'false' : 'true' );
			}
		}
	};

	const fieldIsVisible = ( controls, previous = true ) => {
		if ( descriptors.length === 0 ) {
			return true;
		}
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
		if ( descriptors.length === 0 && managedControls.size === 0 ) {
			return;
		}
		const shouldDisable = new Set();
		for ( const [ id, visible ] of results ) {
			const root = roots.get( id );
			if (
				visible ||
				! root ||
				! form.contains( root ) ||
				( root.classList.contains( 'pwforms-page' ) &&
					root.dataset.pwformsServerVisible === 'true' )
			) {
				continue;
			}
			for ( const c of root.querySelectorAll( ALL_CONTROL_SELECTOR ) ) {
				shouldDisable.add( c );
			}
		}
		for ( const c of shouldDisable ) {
			if ( ! disabledSnapshots.has( c ) ) {
				disabledSnapshots.set( c, originalDisabled( c ) === true );
				managedControls.add( c );
			}
			c.disabled = true;
		}
		for ( const c of managedControls ) {
			if ( shouldDisable.has( c ) ) {
				continue;
			}
			const inForm = form.contains( c );
			if (
				inForm &&
				( form.classList.contains( 'pwforms-form--submitted' ) ||
					( form.dataset.pwformsPending === 'true' &&
						c.matches?.( ACTION_BUTTON_SELECTOR ) ) )
			) {
				c.disabled = true;
				continue;
			}
			c.disabled = disabledSnapshots.get( c ) === true;
			disabledSnapshots.delete( c );
			managedControls.delete( c );
		}
	};

	return {
		descriptors,
		results,
		roots,
		maximumBoundary,
		beginPass,
		refreshRoots,
		evaluateBoundary,
		fieldIsVisible,
		syncDisabledControls,
		hasChanged: () => changed,
	};
};
