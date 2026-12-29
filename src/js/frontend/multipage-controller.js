/**
 * Server-driven multi-page form navigation, draft lifecycle, and replacement.
 *
 * @package
 */

import { syncPaginationActionButtons } from '../pagination/action-availability';
import {
	completionHistoryKey,
	createCompletionHistory,
} from './completion-history';
import { getMessageText, getTokenHeader, RESPONSES_PATH } from './config';
import {
	formatStepLabel,
	onFormEvent,
	pageIndexOf,
	serializeForm,
	submissionMeta,
} from './dom-controls';
import { createFormulaHistoryPruner } from './formula-history';
import * as msg from './messages-errors';
import * as nav from './navigation-focus';
import { abandonResponseDraft } from './response-abandonment';
import { bindSensitiveValuesController } from './sensitive-values';
import { bindStructuredTextFields } from './structured-text';
import { rotateAttemptId } from './submission-attempt';
import { request } from './transport';
import {
	applyApiError,
	collectClientErrors,
	fieldErrorTarget,
	reportFormErrors,
} from './validation-controller';
import { syncPageVisibility } from './visibility';

const completionHistory = createCompletionHistory( window );
const ENTER_IGNORED = new Set( [
	'button',
	'submit',
	'reset',
	'image',
	'checkbox',
	'radio',
	'file',
	'hidden',
] );

export const showPage = ( pages, index, serverAuthorized = false ) => {
	pages.forEach( ( page, i ) => {
		const active = pageIndexOf( page, i ) === index;
		page.dataset.pwformsNavActive = active ? 'true' : 'false';
		if ( active && serverAuthorized ) {
			page.dataset.pwformsServerVisible = 'true';
		} else {
			delete page.dataset.pwformsServerVisible;
		}
		syncPageVisibility( page );
	} );
};

const enabledIntentButtons = ( page, action ) =>
	Array.from(
		page?.querySelectorAll?.( `[data-pwforms-action="${ action }"]` ) || []
	).filter(
		( b ) =>
			! b.disabled &&
			! b.hidden &&
			b.getAttribute( 'aria-hidden' ) !== 'true'
	);

export const multiPageSubmitIntent = (
	form,
	currentPage,
	submitter = null,
	terminal = false
) => {
	const active = Array.from( form.querySelectorAll( '.pwforms-page' ) ).find(
		( p, i ) => pageIndexOf( p, i ) === currentPage
	);
	if ( ! active ) {
		return 'suppress';
	}
	if ( terminal ) {
		const submits = enabledIntentButtons( active, 'submit' );
		return submits.length === 1 &&
			( ! submitter || submits.includes( submitter ) )
			? 'complete'
			: 'suppress';
	}
	return enabledIntentButtons( active, 'next' ).length === 1
		? 'next'
		: 'suppress';
};

const updateProgress = ( form, current, total ) => {
	const tpl = getMessageText( 'stepOf' );
	if ( total > 0 ) {
		nav.syncActivePageStepLabel( form, current, total, tpl );
	}
	let node = form.querySelector( '[data-pwforms-progress]' );
	if ( ! total || total < 2 ) {
		if ( node ) {
			node.textContent = '';
			node.setAttribute( 'hidden', 'hidden' );
		}
		return;
	}
	if ( ! node ) {
		node = document.createElement( 'p' );
		node.className = 'pwforms-form__progress';
		node.setAttribute( 'data-pwforms-progress', '' );
		node.setAttribute( 'aria-live', 'polite' );
		const content = form.querySelector( '.pwforms-form__content' );
		( content?.parentNode || form ).insertBefore(
			node,
			content || form.firstChild
		);
	}
	node.removeAttribute( 'hidden' );
	node.textContent = formatStepLabel( tpl, current, total );
};

export const replacePageContent = (
	form,
	targetPage,
	html,
	formulaState = null,
	validationState = null,
	sensitive = null,
	captureExisting = true
) => {
	if ( captureExisting ) {
		formulaState?.compareAutofill( targetPage );
	}
	const temp = document.createElement( 'div' );
	temp.innerHTML = html;
	const fresh = temp.querySelector( '.pwforms-page' );
	if ( ! fresh ) {
		return;
	}
	const navActive = targetPage.dataset.pwformsNavActive;
	targetPage.innerHTML = fresh.innerHTML;
	Array.from( targetPage.attributes ).forEach( ( { name } ) => {
		if (
			name.startsWith( 'data-' ) &&
			name !== 'data-pwforms-nav-active' &&
			! fresh.hasAttribute( name )
		) {
			targetPage.removeAttribute( name );
		}
	} );
	Array.from( fresh.attributes ).forEach( ( { name, value } ) => {
		if ( name.startsWith( 'data-' ) ) {
			targetPage.setAttribute( name, value );
		}
	} );
	if ( navActive ) {
		targetPage.dataset.pwformsNavActive = navActive;
	}
	nav.synchronizeReplacementPageSemantics( form, targetPage, fresh );
	syncPageVisibility( targetPage );
	msg.scopeFieldErrorIds( form, targetPage );
	bindStructuredTextFields( targetPage );
	formulaState?.rebind( targetPage );
	validationState?.rebind( targetPage );
	sensitive?.rebind( targetPage );
};

const isPlainEnterInput = ( event, activePage ) =>
	event.key === 'Enter' &&
	! event.defaultPrevented &&
	! event.isComposing &&
	! event.altKey &&
	! event.ctrlKey &&
	! event.metaKey &&
	! event.shiftKey &&
	event.target?.tagName === 'INPUT' &&
	! ENTER_IGNORED.has(
		String( event.target.type || 'text' ).toLowerCase()
	) &&
	Boolean( activePage?.contains( event.target ) );

export const bindMultiPageForm = (
	form,
	pages,
	formulaState = null,
	validationState = null,
	sensitiveController = null
) => {
	const sensitive =
		sensitiveController ||
		bindSensitiveValuesController( form, formulaState?.descriptors || [] );
	const pageByIndex = new Map();
	const authored = pages.map( ( p, i ) => {
		const idx = pageIndexOf( p, i );
		pageByIndex.set( idx, p );
		return idx;
	} );
	const pageOf = ( i ) => pageByIndex.get( i );
	const visibleClient = () =>
		formulaState?.visiblePageIndexes?.() || authored;
	const initial = visibleClient();
	const state = {
		responseId: null,
		token: null,
		currentPage: initial[ 0 ] ?? 0,
		visibleIndexes: initial,
		history: [],
		pending: false,
		terminal: false,
	};
	const hydrated = new Set( [ state.currentPage ] );
	const invalidated = new Set();
	const formulaHistory = createFormulaHistoryPruner();
	const completionKey = completionHistoryKey( form );

	completionHistory.register( completionKey, () => {
		state.responseId = null;
		state.token = null;
		state.pending = false;
		msg.terminalizeRedirectCompletion( form );
	} );

	const syncActions = () => {
		if ( ! form.classList.contains( 'pwforms-form--submitted' ) ) {
			syncPaginationActionButtons( form, {
				currentPage: state.currentPage,
				route: authored,
				history: state.history,
				pending: state.pending,
				terminal: state.terminal,
			} );
		}
	};

	const syncUi = () => {
		const pos = Math.max(
			0,
			state.visibleIndexes.indexOf( state.currentPage )
		);
		updateProgress( form, pos, state.visibleIndexes.length );
		syncActions();
	};

	const activatePage = ( idx, { server = false, terminal = false } = {} ) => {
		showPage( pages, idx, server );
		state.currentPage = idx;
		state.terminal = terminal;
		sensitive.setNavigation( state.history, idx );
		syncUi();
	};

	const tokenHeaders = () =>
		state.token ? { [ getTokenHeader() ]: state.token } : {};

	const invalidateRemoved = ( next ) => {
		state.visibleIndexes.forEach( ( i ) => {
			if ( ! next.includes( i ) ) {
				invalidated.add( i );
			}
		} );
		formulaState?.prunePages( invalidated );
	};

	const withPending = async ( work, onDone = null ) => {
		state.pending = true;
		msg.setPending( form, true );
		try {
			return await work();
		} finally {
			state.pending = false;
			msg.setPending( form, false );
			syncActions();
			onDone?.();
		}
	};

	activatePage( state.currentPage );
	sensitive.applyAuthoritativeRoute(
		[ state.currentPage ],
		state.visibleIndexes
	);

	formulaState?.onVisibilityChange( () => {
		const next = visibleClient();
		invalidateRemoved( next );
		state.visibleIndexes = next;
		state.history = state.history.filter( ( i ) => next.includes( i ) );
		sensitive.applyAuthoritativeRoute(
			[ ...state.history, state.currentPage ],
			next
		);
		state.terminal =
			state.terminal && next[ next.length - 1 ] === state.currentPage;
		syncUi();
	} );

	const applyError = ( error ) => {
		const target = fieldErrorTarget(
			form,
			pages,
			error?.data?.field_errors
		);
		let recovered = null;
		if ( target ) {
			const idx = pageIndexOf(
				target.page,
				pages.indexOf( target.page )
			);
			if ( idx !== state.currentPage ) {
				const visited = [ ...state.history, state.currentPage ];
				const pos = visited.lastIndexOf( idx );
				state.history = pos >= 0 ? visited.slice( 0, pos ) : [];
				activatePage( idx, { server: true } );
				recovered = target.control;
			}
		}
		applyApiError( form, error, validationState );
		recovered?.focus();
	};

	const applyResponse = ( res ) => {
		if ( Array.isArray( res?.visible_page_indexes ) ) {
			const next = res.visible_page_indexes.slice();
			invalidateRemoved( next );
			state.visibleIndexes = next;
		}
		if ( Array.isArray( res?.page_history ) ) {
			state.history = res.page_history.slice();
		}
		sensitive.applyAuthoritativeRoute(
			Array.isArray( res?.page_history )
				? res.page_history
				: [ ...state.history, state.currentPage ],
			state.visibleIndexes
		);
	};

	const saveActivePage = async () => {
		if ( ! state.responseId ) {
			const created = await request( {
				path: RESPONSES_PATH,
				method: 'POST',
				data: submissionMeta( form ),
			} );
			state.responseId = created.response_id;
			state.token = created.token;
			if ( Array.isArray( created.visible_page_indexes ) ) {
				state.visibleIndexes = created.visible_page_indexes;
				sensitive.applyAuthoritativeRoute(
					[ state.currentPage ],
					state.visibleIndexes
				);
			}
		}
		sensitive.setNavigation( state.history, state.currentPage );
		sensitive.capturePage();
		return request( {
			path: `${ RESPONSES_PATH }/${ state.responseId }`,
			method: 'PATCH',
			headers: tokenHeaders(),
			data: {
				page_index: state.currentPage,
				values: serializeForm( pageOf( state.currentPage ) ),
				sensitive_values: sensitive.sensitiveValuesForRoute(),
				...( formulaState
					? {
							touched_fields: formulaState.touchedFields(
								state.currentPage
							),
						}
					: {} ),
			},
		} );
	};

	const preparePage = () => {
		msg.clearFieldErrors( form );
		msg.clearFormMessages( form );
		const page = pageOf( state.currentPage );
		sensitive.setNavigation( state.history, state.currentPage );
		sensitive.capturePage();
		const errs = collectClientErrors( page, validationState );
		if ( Object.keys( errs ).length > 0 ) {
			reportFormErrors( form, errs, '', validationState );
			return null;
		}
		return page;
	};

	const goNext = async ( activator = null ) => {
		if ( state.pending ) {
			return;
		}
		const page = preparePage();
		if ( ! page ) {
			return;
		}
		const focusCtx = nav.beginNavigationFocus( form, page, activator );
		let dest = null;
		let failed = false;

		await withPending(
			async () => {
				try {
					const res = await saveActivePage();
					applyResponse( res );
					const abandoned = formulaHistory.commit();
					abandoned.forEach( ( i ) => invalidated.add( i ) );
					formulaState?.prunePages( abandoned );
					if ( res.is_last_page ) {
						state.terminal = true;
						syncUi();
						return;
					}
					const nextIdx = res.next_page_index;
					const nextPage = pageOf( nextIdx );
					if ( ! Array.isArray( res.page_history ) ) {
						state.history = [ ...state.history, state.currentPage ];
					}
					sensitive.setNavigation( state.history, nextIdx );
					if (
						res.next_page_html &&
						nextPage &&
						( ! hydrated.has( nextIdx ) ||
							invalidated.has( nextIdx ) )
					) {
						replacePageContent(
							form,
							nextPage,
							res.next_page_html,
							formulaState,
							validationState,
							sensitive,
							! invalidated.has( nextIdx )
						);
						hydrated.add( nextIdx );
						invalidated.delete( nextIdx );
						msg.setPending( form, true );
					}
					const lastVisible =
						state.visibleIndexes[ state.visibleIndexes.length - 1 ];
					activatePage( nextIdx, {
						server: true,
						terminal: lastVisible === nextIdx,
					} );
					dest = nextPage;
				} catch ( error ) {
					failed = true;
					applyError( error );
				}
			},
			() => {
				if ( failed ) {
					nav.restoreNavigationFocus( focusCtx );
				} else if ( dest ) {
					nav.focusNavigationDestination( dest );
				}
			}
		);
	};

	const goPrevious = () => {
		if ( state.pending || state.history.length === 0 ) {
			return;
		}
		msg.clearFieldErrors( form );
		msg.clearFormMessages( form );
		formulaHistory.abandon( state.currentPage );
		const prev = state.history.pop();
		activatePage( prev );
		sensitive.rebind( pageOf( prev ) );
		msg.focusRevealedPage( pageOf( prev ) );
	};

	const submitLast = async () => {
		if (
			state.pending ||
			completionHistory.isCompleted( completionKey ) ||
			! preparePage()
		) {
			return;
		}
		await withPending( async () => {
			try {
				applyResponse( await saveActivePage() );
				sensitive.setNavigation( state.history, state.currentPage );
				const result = await request( {
					path: `${ RESPONSES_PATH }/${ state.responseId }/complete`,
					method: 'POST',
					headers: tokenHeaders(),
					data: {
						sensitive_values: sensitive.sensitiveValuesForRoute(),
					},
				} );
				rotateAttemptId( form );
				msg.showConfirmation( form, msg.confirmationFrom( result ), {
					beforeRedirect: () => {
						const rollback =
							completionHistory.markCompleted( completionKey );
						return () => {
							if ( rollback() ) {
								msg.restoreRedirectCompletion( form );
							}
						};
					},
				} );
			} catch ( error ) {
				applyError( error );
			}
		} );
	};

	const resetAll = async ( btn, event ) => {
		if ( state.pending || ! msg.confirmResetFromEvent( btn, event ) ) {
			return;
		}
		await withPending( async () => {
			syncActions();
			try {
				await abandonResponseDraft( {
					responseId: state.responseId,
					token: state.token,
				} );
				state.responseId = null;
				state.token = null;
				rotateAttemptId( form );
				state.pending = false;
				msg.setPending( form, false );
				msg.resetForm( form, () => {
					formulaState?.reset();
					validationState?.reset();
					state.visibleIndexes = visibleClient();
					state.history = [];
					invalidated.clear();
					hydrated.clear();
					const first = state.visibleIndexes[ 0 ] ?? 0;
					hydrated.add( first );
					activatePage( first );
					msg.focusFirstControl( pageOf( first ) );
				} );
			} catch ( error ) {
				applyApiError( form, error, validationState );
			}
		} );
	};

	const dispatchSubmit = ( submitter = null ) => {
		const intent = multiPageSubmitIntent(
			form,
			state.currentPage,
			submitter,
			state.terminal
		);
		if ( intent === 'next' ) {
			goNext();
		} else if ( intent === 'complete' ) {
			submitLast();
		}
	};

	onFormEvent( form, 'click', ( event ) => {
		const btn = event.target.closest( '[data-pwforms-action]' );
		if ( ! btn || ! form.contains( btn ) ) {
			return;
		}
		const action = btn.getAttribute( 'data-pwforms-action' );
		if ( btn.disabled ) {
			event.preventDefault();
		} else if ( action === 'next' ) {
			event.preventDefault();
			goNext( btn );
		} else if ( action === 'previous' ) {
			event.preventDefault();
			goPrevious();
		} else if ( action === 'reset' ) {
			event.preventDefault();
			resetAll( btn, event );
		}
	} );

	onFormEvent( form, 'submit', ( event ) => {
		event.preventDefault();
		dispatchSubmit( event.submitter || null );
	} );

	onFormEvent( form, 'keydown', ( event ) => {
		if ( isPlainEnterInput( event, pageOf( state.currentPage ) ) ) {
			event.preventDefault();
			dispatchSubmit( null );
		}
	} );
};
