/**
 * Frontend status/validation messages, field error rendering, pending state,
 * reset handling, and terminal confirmation transitions.
 *
 * @package
 */

import { getMessageText } from './config';
import {
	ACTION_BUTTON_SELECTOR,
	indexControlsByKey,
	meaningfulHeading,
	onFormEvent,
} from './dom-controls';
import { sensitiveValuesControllerFor } from './sensitive-values';
import { isStructuredControl } from './structured-text';
import { completeSuccessTransition } from './success-transition';

export const STATUS_MESSAGE_SELECTOR =
	'[data-pwforms-status-message], [data-pwforms-message]';
export const ERROR_SUMMARY_SELECTOR = '[data-pwforms-validation-message]';

const FOCUSABLE =
	'input:not([disabled]),select:not([disabled]),textarea:not([disabled]),button:not([disabled]),[href],[tabindex]:not([tabindex="-1"])';
const UNSAFE_ID = /[^a-z0-9_-]/gi;

const pendingControls = new WeakMap();
const resetPointerFocus = new WeakMap();
const formControllers = new WeakMap();

export const registerFormController = ( form, key, controller ) => {
	const cur = formControllers.get( form ) || {};
	cur[ key ] = controller;
	formControllers.set( form, cur );
};

export const getRegisteredController = ( form, key ) =>
	formControllers.get( form )?.[ key ] || null;

export const getPendingControlDisabled = ( form, control ) => {
	const pending = pendingControls.get( form );
	return pending?.has( control )
		? pending.get( control )
		: control.disabled === true;
};

export const statusMessageNode = ( form ) =>
	form.querySelector( STATUS_MESSAGE_SELECTOR );

export const validationMessageNode = ( form ) =>
	form.querySelector(
		'.pwforms-page:not([hidden]) [data-pwforms-validation-message]'
	) || form.querySelector( ERROR_SUMMARY_SELECTOR );

const updateMessage = ( node, message, isError = false ) => {
	if ( ! node ) {
		return;
	}
	node.textContent = message;
	node.classList.toggle( 'is-error', isError );
	node.classList.toggle( 'is-success', ! isError && message !== '' );
	node.setAttribute( 'role', isError ? 'alert' : 'status' );
	node.setAttribute( 'aria-live', isError ? 'assertive' : 'polite' );
};

export const setMessage = ( form, message, isError = false ) =>
	updateMessage( statusMessageNode( form ), message, isError );

export const setValidationMessage = ( form, message, isError = false ) =>
	updateMessage( validationMessageNode( form ), message, isError );

export const clearValidationMessages = ( form ) => {
	form.querySelectorAll( ERROR_SUMMARY_SELECTOR ).forEach( ( node ) => {
		node.textContent = '';
		node.classList.remove( 'is-error', 'is-success' );
		node.setAttribute( 'role', 'alert' );
		node.setAttribute( 'aria-live', 'assertive' );
	} );
};

export const clearFormMessages = ( form ) => {
	setMessage( form, '' );
	clearValidationMessages( form );
};

export const setPending = ( form, isPending ) => {
	form.dataset.pwformsPending = isPending ? 'true' : 'false';
	form.setAttribute( 'aria-busy', isPending ? 'true' : 'false' );
	const buttons = form.querySelectorAll( ACTION_BUTTON_SELECTOR );
	if ( isPending ) {
		const states = pendingControls.get( form ) || new Map();
		buttons.forEach( ( btn ) => {
			if ( ! states.has( btn ) ) {
				states.set( btn, btn.disabled );
			}
			btn.disabled = true;
			btn.classList.add( 'is-busy' );
		} );
		pendingControls.set( form, states );
		return;
	}
	buttons.forEach( ( btn ) => btn.classList.remove( 'is-busy' ) );
	if ( ! form.classList.contains( 'pwforms-form--submitted' ) ) {
		pendingControls.get( form )?.forEach( ( wasDisabled, btn ) => {
			btn.disabled = wasDisabled;
		} );
	}
	pendingControls.delete( form );
	getRegisteredController(
		form,
		'formula'
	)?.visibility?.syncDisabledControls();
};

export const navigator = { go: ( url ) => window.location.assign( url ) };

export const isSameDocumentUrl = ( url, current = window.location.href ) => {
	if ( typeof url !== 'string' || url.trim() === '' ) {
		return true;
	}
	try {
		const a = new URL( url, current );
		const b = new URL( current, current );
		return (
			a.origin === b.origin &&
			a.pathname === b.pathname &&
			a.search === b.search
		);
	} catch {
		return false;
	}
};

export const confirmationFrom = ( response ) =>
	response?.confirmation || { redirect_url: '' };

const safeKey = ( key ) => String( key ).replace( UNSAFE_ID, '-' );
const ownerOf = ( c ) => c?.closest( 'fieldset' ) || c || null;
const tokensOf = ( el ) =>
	( el?.getAttribute( 'aria-describedby' ) || '' )
		.split( /\s+/ )
		.filter( Boolean );

const setTokens = ( el, tokens ) => {
	if ( ! el ) {
		return;
	}
	const unique = Array.from( new Set( tokens.filter( Boolean ) ) );
	if ( unique.length > 0 ) {
		el.setAttribute( 'aria-describedby', unique.join( ' ' ) );
	} else {
		el.removeAttribute( 'aria-describedby' );
	}
};

const describedErrorNode = ( form, key, control, errorNodesByKey ) => {
	const owner = control?.closest( 'fieldset[aria-describedby]' ) || control;
	for ( const id of tokensOf( owner ) ) {
		const esc =
			typeof window.CSS?.escape === 'function'
				? window.CSS.escape( id )
				: id;
		const node = form.querySelector( `#${ esc }` );
		if ( node?.classList.contains( 'pwforms-field__error' ) ) {
			return node;
		}
	}
	return errorNodesByKey.get( key ) || null;
};

export const scopeFieldErrorIds = ( form, scope = form ) => {
	const instance = form.dataset.pwformsInstance;
	if ( ! instance ) {
		return;
	}
	const nodesById = new Map();
	scope
		.querySelectorAll( '[id]' )
		.forEach( ( n ) => nodesById.set( n.id, n ) );
	const controlsByKey = indexControlsByKey( scope );
	const errorNodes = Array.from(
		scope.querySelectorAll( '[data-pwforms-error-for]' )
	);
	const replacements = new Map();
	const scopedIds = new Map();

	for ( const node of errorNodes ) {
		const key = node.dataset.pwformsErrorFor || '';
		const safe = safeKey( key );
		const id = `${ instance }-error-${ safe }`;
		scopedIds.set( node, id );
		if ( node.id ) {
			replacements.set( node.id, id );
		}
		const control = controlsByKey.get( key )?.[ 0 ];
		if ( control && ! control.id ) {
			control.id = `${ instance }-field-${ safe }`;
		}
	}
	for ( const [ key, controls ] of controlsByKey ) {
		const safe = safeKey( key );
		const suffix = `-help-${ safe }`;
		for ( const c of controls ) {
			if ( isStructuredControl( c ) ) {
				for ( const t of tokensOf( c ) ) {
					const node = nodesById.get( t );
					if ( node && t.endsWith( suffix ) ) {
						const id = `${ instance }-help-${ safe }`;
						scopedIds.set( node, id );
						replacements.set( t, id );
					}
				}
			}
		}
	}
	scopedIds.forEach( ( id, node ) => {
		node.id = id;
	} );
	scope.querySelectorAll( '[aria-describedby]' ).forEach( ( owner ) =>
		setTokens(
			owner,
			tokensOf( owner ).map( ( t ) => replacements.get( t ) || t )
		)
	);
	for ( const node of errorNodes ) {
		const key = node.dataset.pwformsErrorFor || '';
		const suffix = `-error-${ safeKey( key ) }`;
		const owner = ownerOf( controlsByKey.get( key )?.[ 0 ] );
		const keep = tokensOf( owner ).filter( ( t ) => {
			const ex = nodesById.get( t );
			return ex
				? ! (
						ex.classList.contains( 'pwforms-field__error' ) &&
						ex.dataset.pwformsErrorFor === key
					)
				: ! ( t.startsWith( 'pwforms-' ) && t.endsWith( suffix ) );
		} );
		setTokens( owner, [ ...keep, node.id ] );
	}
};

export const clearFieldErrors = ( form ) => {
	form.querySelectorAll( '.pwforms-field__error' ).forEach( ( n ) => {
		n.textContent = '';
		n.hidden = true;
	} );
	form.querySelectorAll( '[aria-invalid="true"]' ).forEach( ( el ) =>
		el.setAttribute( 'aria-invalid', 'false' )
	);
};

export const applyFieldErrors = ( form, fieldErrors ) => {
	const entries = Object.entries( fieldErrors || {} );
	if ( entries.length === 0 ) {
		return null;
	}
	const controlsByKey = indexControlsByKey( form );
	const errorNodesByKey = new Map();
	form.querySelectorAll( '[data-pwforms-error-for]' ).forEach( ( n ) => {
		const k = n.dataset.pwformsErrorFor;
		if ( k && ! errorNodesByKey.has( k ) ) {
			errorNodesByKey.set( k, n );
		}
	} );
	let firstInvalid = null;
	for ( const [ key, raw ] of entries ) {
		const msgs = ( Array.isArray( raw ) ? raw : [ raw ] ).filter(
			( m ) => typeof m === 'string'
		);
		if ( msgs.length === 0 ) {
			continue;
		}
		const control = controlsByKey.get( key )?.[ 0 ] || null;
		const owner = ownerOf( control );
		const node = describedErrorNode( form, key, control, errorNodesByKey );
		if ( node ) {
			node.textContent = '';
			const list = document.createElement( 'ul' );
			list.className = 'pwforms-field__errors';
			msgs.forEach( ( m ) => {
				const li = document.createElement( 'li' );
				li.textContent = m;
				list.appendChild( li );
			} );
			node.appendChild( list );
			node.hidden = false;
			if ( node.id ) {
				setTokens( owner, [ ...tokensOf( owner ), node.id ] );
			}
		}
		if ( owner ) {
			owner.setAttribute( 'aria-invalid', 'true' );
			firstInvalid ||= control || owner;
		}
	}
	return firstInvalid;
};

const toggleSubmitted = ( form, hidden ) => {
	const content = form.querySelector( '.pwforms-form__content' );
	if ( hidden ) {
		content?.setAttribute( 'hidden', 'hidden' );
		content?.setAttribute( 'aria-hidden', 'true' );
	} else {
		content?.removeAttribute( 'hidden' );
		content?.removeAttribute( 'aria-hidden' );
	}
	form.classList.toggle( 'pwforms-form--submitted', hidden );
};

const resetFormDom = ( form ) => {
	form.reset();
	sensitiveValuesControllerFor( form )?.clear();
	clearFieldErrors( form );
	clearFormMessages( form );
};

export const showConfirmation = ( form, confirmation, options = {} ) => {
	sensitiveValuesControllerFor( form )?.clear();
	const url = confirmation?.redirect_url || '';
	if (
		! confirmation?.inlineStatus &&
		url !== '' &&
		( confirmation?.automatic !== true || ! isSameDocumentUrl( url ) )
	) {
		let rollback = null;
		const { errors } = completeSuccessTransition( {
			announce: () => {
				rollback = options.beforeRedirect?.() || null;
				navigator.go( url );
			},
			releasePending: () => {
				if ( ! rollback ) {
					setPending( form, false );
				}
			},
		} );
		if ( errors.length > 0 ) {
			rollback?.();
			showConfirmation( form, { ...confirmation, redirect_url: '' } );
		}
		return;
	}
	const messageNode = statusMessageNode( form );
	const fakeSuccess = confirmation?.inlineStatus === true;
	completeSuccessTransition( {
		reset: () => {
			resetFormDom( form );
			getRegisteredController( form, 'formula' )?.reset();
			getRegisteredController( form, 'validation' )?.reset();
			if ( fakeSuccess ) {
				form.querySelectorAll( 'input,textarea,select,button' ).forEach(
					( c ) => {
						c.disabled = true;
					}
				);
				toggleSubmitted( form, true );
			}
		},
		announce: () => {
			updateMessage(
				messageNode,
				getMessageText( 'submitSuccess' ),
				false
			);
			messageNode?.setAttribute( 'tabindex', '-1' );
		},
		focus: () => messageNode?.focus(),
		releasePending: () => {
			if ( ! fakeSuccess ) {
				setPending( form, false );
			}
		},
	} );
};

export const terminalizeRedirectCompletion = ( form ) => {
	form.dataset.pwformsRedirectCompleted = 'true';
	form.dataset.pwformsPending = 'false';
	form.setAttribute( 'aria-busy', 'false' );
	form.querySelectorAll( ACTION_BUTTON_SELECTOR ).forEach( ( btn ) => {
		btn.disabled = true;
		btn.classList.remove( 'is-busy' );
	} );
	toggleSubmitted( form, true );
	updateMessage(
		statusMessageNode( form ),
		getMessageText( 'submitSuccess' ),
		false
	);
};

export const restoreRedirectCompletion = ( form ) => {
	delete form.dataset.pwformsRedirectCompleted;
	toggleSubmitted( form, false );
	setPending( form, false );
};

export const focusMessageNode = ( summary ) => {
	if ( ! summary ) {
		return null;
	}
	summary.setAttribute( 'role', 'alert' );
	summary.setAttribute( 'tabindex', '-1' );
	if ( typeof summary.scrollIntoView === 'function' ) {
		const reduced = window.matchMedia?.(
			'(prefers-reduced-motion: reduce)'
		).matches;
		summary.scrollIntoView( {
			behavior: reduced ? 'auto' : 'smooth',
			block: 'start',
		} );
	}
	summary.focus?.();
	return summary;
};

export const focusErrorSummary = ( form ) =>
	focusMessageNode( validationMessageNode( form ) );

export const reportStatusError = ( form, message ) => {
	setMessage( form, message || getMessageText( 'submitError' ), true );
	focusMessageNode( statusMessageNode( form ) );
};

export const confirmReset = () =>
	// The native browser dialog is intentional for this destructive action.
	// eslint-disable-next-line no-alert
	window.confirm( getMessageText( 'confirmReset' ) );

export const bindResetPointerFocus = ( form ) =>
	onFormEvent( form, 'pointerdown', ( e ) => {
		const btn = e.target.closest?.( '[data-pwforms-action="reset"]' );
		if ( btn && form.contains( btn ) ) {
			resetPointerFocus.set( btn, btn.ownerDocument.activeElement );
		}
	} );

export const confirmResetFromEvent = ( button, event ) => {
	const previous = resetPointerFocus.get( button ) || null;
	resetPointerFocus.delete( button );
	if ( confirmReset() ) {
		return true;
	}
	if ( event.detail > 0 && previous?.isConnected ) {
		previous.focus?.();
	}
	return false;
};

export const resetForm = ( form, afterReset = null ) => {
	if ( form.dataset.pwformsPending === 'true' ) {
		return false;
	}
	resetFormDom( form );
	setPending( form, false );
	afterReset?.();
	return true;
};

export const focusRevealedPage = ( page ) => {
	if ( ! page ) {
		return null;
	}
	const heading = meaningfulHeading( page );
	const target = heading || page.querySelector( FOCUSABLE );
	if ( heading && ! heading.hasAttribute( 'tabindex' ) ) {
		heading.setAttribute( 'tabindex', '-1' );
	}
	target?.focus();
	return target || null;
};

export const focusFirstControl = ( page ) => {
	const target = page?.querySelector( FOCUSABLE ) || null;
	target?.focus();
	return target;
};
