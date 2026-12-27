/**
 * Focus effects for asynchronous page navigation.
 *
 * The controller owns when a transition starts or settles. This module owns
 * only the DOM focus effects so disabling an activating button cannot strand
 * keyboard focus on the document body.
 *
 * @package
 */

const isHidden = ( candidate ) =>
	Boolean(
		candidate.closest?.( '[hidden], [aria-hidden="true"]' ) ||
		candidate.getAttribute?.( 'type' ) === 'hidden'
	);

const fieldTarget = ( page, selector ) =>
	Array.from( page?.querySelectorAll?.( selector ) || [] ).find(
		( candidate ) => ! candidate.disabled && ! isHidden( candidate )
	) || null;

const meaningfulHeading = ( page ) =>
	Array.from(
		page?.querySelectorAll?.( 'h1, h2, h3, h4, h5, h6' ) || []
	).find(
		( candidate ) =>
			! isHidden( candidate ) &&
			( candidate.textContent.trim() ||
				candidate.getAttribute( 'aria-label' )?.trim() ||
				candidate.getAttribute( 'aria-labelledby' )?.trim() )
	) || null;

let semanticInstanceSequence = 0;

const formSemanticToken = ( form ) => {
	if ( form.dataset.pwformsPageSemanticInstance ) {
		return form.dataset.pwformsPageSemanticInstance;
	}

	semanticInstanceSequence += 1;
	const token = `pwforms-page-instance-${ semanticInstanceSequence }`;
	form.dataset.pwformsPageSemanticInstance = token;

	return token;
};

const managedHeading = ( page ) => {
	const content = page?.querySelector?.( ':scope > .pwforms-page__content' );
	const heading = content?.firstElementChild;

	// Check only the heading's own hiddenness because replacePageContent()
	// synchronizes heading semantics before showPage() unhides the page.
	return heading?.tagName === 'H2' &&
		! heading.hasAttribute( 'hidden' ) &&
		heading.getAttribute( 'aria-hidden' ) !== 'true'
		? heading
		: null;
};

const headingLabelTarget = ( heading, id ) => {
	let target = heading.querySelector(
		':scope > [data-pwforms-page-heading-label]'
	);
	if ( ! target ) {
		target = document.createElement( 'span' );
		target.setAttribute( 'data-pwforms-page-heading-label', '' );
		while ( heading.firstChild ) {
			target.appendChild( heading.firstChild );
		}
		heading.appendChild( target );
	}
	target.id = id;

	// Server-generated IDs are request-local semantic scaffolding. Authored Core
	// Heading anchors have no marker and remain untouched for links and CSS.
	if ( heading.hasAttribute( 'data-pwforms-generated-heading-id' ) ) {
		heading.removeAttribute( 'id' );
	}

	return target;
};

/**
 * Finalize one server-rendered page's semantic intent for this document.
 *
 * Server requests cannot mint document-unique IDs across separate REST
 * responses. Binding therefore remaps managed-heading relationships through a
 * client form-instance token after initial rendering and every replacement.
 *
 * @param {Element} form Form instance that owns the page.
 * @param {Element} page Page wrapper.
 * @return {Element} Synchronized page wrapper.
 */
export const synchronizePageSemantics = ( form, page ) => {
	page.setAttribute( 'role', 'group' );
	page.setAttribute( 'tabindex', '-1' );

	if ( page.dataset.pwformsPageLabelSource === 'heading' ) {
		const heading = managedHeading( page );
		if ( heading ) {
			const pages = Array.from(
				form.querySelectorAll( '.pwforms-page' )
			);
			const ordinal = Math.max( 0, pages.indexOf( page ) );
			const labelTarget = headingLabelTarget(
				heading,
				`${ formSemanticToken( form ) }-page-${
					ordinal + 1
				}-heading-label`
			);
			page.setAttribute( 'aria-labelledby', labelTarget.id );
			page.removeAttribute( 'aria-label' );
		}
	} else {
		page.removeAttribute( 'aria-labelledby' );
	}

	return page;
};

/**
 * Finalize every initially rendered page within one form instance.
 *
 * @param {Element} form Form instance.
 * @return {void}
 */
export const synchronizeFormPageSemantics = ( form ) => {
	Array.from( form.querySelectorAll( '.pwforms-page' ) ).forEach( ( page ) =>
		synchronizePageSemantics( form, page )
	);
};

/**
 * Copy fresh REST wrapper intent before assigning document-local identity.
 *
 * @param {Element} form   Form instance.
 * @param {Element} target Existing page wrapper retained by the controller.
 * @param {Element} fresh  Fresh server-rendered wrapper.
 * @return {void}
 */
export const synchronizeReplacementPageSemantics = ( form, target, fresh ) => {
	[ 'role', 'tabindex', 'aria-label', 'aria-labelledby' ].forEach(
		( attribute ) => {
			if ( fresh.hasAttribute( attribute ) ) {
				target.setAttribute(
					attribute,
					fresh.getAttribute( attribute )
				);
			} else {
				target.removeAttribute( attribute );
			}
		}
	);
	synchronizePageSemantics( form, target );
};

/**
 * Ensure a page is a programmatic focus target, including legacy markup.
 *
 * @param {Element|null} page Page wrapper.
 * @return {Element|null} Focusable page wrapper.
 */
export const ensurePageFocusTarget = ( page ) => {
	if ( ! page ) {
		return null;
	}
	if ( ! page.hasAttribute( 'tabindex' ) ) {
		page.setAttribute( 'tabindex', '-1' );
	}

	return page;
};

/**
 * Move focus inside the form before the activating control is disabled.
 *
 * @param {Element}      form      Owning form.
 * @param {Element|null} page      Current page wrapper.
 * @param {Element|null} activator Activating intent control.
 * @return {{activator: Element|null}} Transition focus context.
 */
export const beginNavigationFocus = ( form, page, activator = null ) => {
	const ownedActivator =
		activator?.isConnected && form?.contains?.( activator )
			? activator
			: null;
	const pendingTarget = ensurePageFocusTarget( page ) || form;
	pendingTarget?.focus?.();

	return { activator: ownedActivator };
};

/**
 * Restore the activating intent after a failed async transition.
 *
 * @param {{activator: Element|null}} context Transition focus context.
 * @return {Element|null} Restored activator.
 */
export const restoreNavigationFocus = ( context ) => {
	const activator = context?.activator;
	if ( ! activator?.isConnected || activator.disabled ) {
		return null;
	}
	activator.focus();

	return activator;
};

/**
 * Focus a successfully revealed page using semantic transition order.
 *
 * Invalid fields win, then ordinary data-entry controls, then an authored
 * heading, then the guaranteed labelled page wrapper. Navigation buttons are
 * deliberately not the fallback because they do not identify the new step.
 *
 * @param {Element|null} page Revealed page wrapper.
 * @return {Element|null} Focused destination.
 */
export const focusNavigationDestination = ( page ) => {
	if ( ! page ) {
		return null;
	}

	const invalid = fieldTarget(
		page,
		'input[aria-invalid="true"], select[aria-invalid="true"], textarea[aria-invalid="true"]'
	);
	const field = fieldTarget( page, 'input, select, textarea' );
	const heading = meaningfulHeading( page );
	const target = invalid || field || heading || ensurePageFocusTarget( page );

	if ( heading === target && ! heading.hasAttribute( 'tabindex' ) ) {
		heading.setAttribute( 'tabindex', '-1' );
	}
	target?.focus?.();

	return target;
};

/**
 * Keep a step-derived page wrapper name aligned with the visible route.
 *
 * @param {Element} form     Owning form.
 * @param {number}  current  Zero-based visible route position.
 * @param {number}  total    Visible route length.
 * @param {string}  template Localized Step N of M template.
 * @return {void}
 */
export const syncActivePageStepLabel = ( form, current, total, template ) => {
	const activePage = form?.querySelector?.(
		'.pwforms-page[data-pwforms-nav-active="true"]'
	);
	if (
		! activePage ||
		activePage.dataset.pwformsPageLabelSource !== 'step'
	) {
		return;
	}

	activePage.setAttribute(
		'aria-label',
		template.replace( '%1$d', current + 1 ).replace( '%2$d', total )
	);
};
