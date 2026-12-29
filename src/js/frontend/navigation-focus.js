/**
 * Focus and semantic page-identity effects for asynchronous page navigation.
 *
 * @package
 */

import { formatStepLabel, meaningfulHeading } from './dom-controls';

const INVALID_FIELD_SELECTOR =
	'input[aria-invalid="true"],select[aria-invalid="true"],textarea[aria-invalid="true"]';
const SEMANTIC_ATTRS = [ 'role', 'tabindex', 'aria-label', 'aria-labelledby' ];

const fieldTarget = ( page, selector ) => {
	for ( const el of page?.querySelectorAll?.( selector ) || [] ) {
		if (
			! el.disabled &&
			el.getAttribute?.( 'type' ) !== 'hidden' &&
			! el.closest?.( '[hidden],[aria-hidden="true"]' )
		) {
			return el;
		}
	}
	return null;
};

let seq = 0;

const semanticToken = ( form ) => {
	if ( ! form.dataset.pwformsPageSemanticInstance ) {
		seq += 1;
		form.dataset.pwformsPageSemanticInstance = `pwforms-page-instance-${ seq }`;
	}
	return form.dataset.pwformsPageSemanticInstance;
};

export const synchronizePageSemantics = ( form, page, knownOrdinal = null ) => {
	page.setAttribute( 'role', 'group' );
	page.setAttribute( 'tabindex', '-1' );
	if ( page.dataset.pwformsPageLabelSource !== 'heading' ) {
		page.removeAttribute( 'aria-labelledby' );
		return page;
	}
	const heading = page.querySelector(
		':scope > .pwforms-page__content'
	)?.firstElementChild;
	if (
		heading?.tagName !== 'H2' ||
		heading.hasAttribute( 'hidden' ) ||
		heading.getAttribute( 'aria-hidden' ) === 'true'
	) {
		return page;
	}
	const ordinal =
		knownOrdinal ??
		Math.max(
			0,
			Array.from( form.querySelectorAll( '.pwforms-page' ) ).indexOf(
				page
			)
		);
	let target = heading.querySelector(
		':scope > [data-pwforms-page-heading-label]'
	);
	if ( ! target ) {
		target = document.createElement( 'span' );
		target.setAttribute( 'data-pwforms-page-heading-label', '' );
		target.append( ...heading.childNodes );
		heading.appendChild( target );
	}
	target.id = `${ semanticToken( form ) }-page-${
		ordinal + 1
	}-heading-label`;
	if ( heading.hasAttribute( 'data-pwforms-generated-heading-id' ) ) {
		heading.removeAttribute( 'id' );
	}
	page.setAttribute( 'aria-labelledby', target.id );
	page.removeAttribute( 'aria-label' );
	return page;
};

export const synchronizeFormPageSemantics = ( form ) => {
	form.querySelectorAll( '.pwforms-page' ).forEach( ( page, ordinal ) =>
		synchronizePageSemantics( form, page, ordinal )
	);
};

export const synchronizeReplacementPageSemantics = ( form, target, fresh ) => {
	for ( const attr of SEMANTIC_ATTRS ) {
		if ( fresh.hasAttribute( attr ) ) {
			target.setAttribute( attr, fresh.getAttribute( attr ) );
		} else {
			target.removeAttribute( attr );
		}
	}
	synchronizePageSemantics( form, target );
};

export const ensurePageFocusTarget = ( page ) => {
	if ( page && ! page.hasAttribute( 'tabindex' ) ) {
		page.setAttribute( 'tabindex', '-1' );
	}
	return page || null;
};

export const beginNavigationFocus = ( form, page, activator = null ) => {
	( ensurePageFocusTarget( page ) || form )?.focus?.();
	return {
		activator:
			activator?.isConnected && form?.contains?.( activator )
				? activator
				: null,
	};
};

export const restoreNavigationFocus = ( context ) => {
	const el = context?.activator;
	if ( ! el?.isConnected || el.disabled ) {
		return null;
	}
	el.focus();
	return el;
};

export const focusNavigationDestination = ( page ) => {
	if ( ! page ) {
		return null;
	}
	const heading = meaningfulHeading( page, true );
	const target =
		fieldTarget( page, INVALID_FIELD_SELECTOR ) ||
		fieldTarget( page, 'input,select,textarea' ) ||
		heading ||
		ensurePageFocusTarget( page );
	if ( heading === target && ! heading.hasAttribute( 'tabindex' ) ) {
		heading.setAttribute( 'tabindex', '-1' );
	}
	target?.focus?.();
	return target;
};

export const syncActivePageStepLabel = ( form, current, total, template ) => {
	const page = form?.querySelector?.(
		'.pwforms-page[data-pwforms-nav-active="true"]'
	);
	if ( page?.dataset.pwformsPageLabelSource === 'step' ) {
		page.setAttribute(
			'aria-label',
			formatStepLabel( template, current, total )
		);
	}
};
