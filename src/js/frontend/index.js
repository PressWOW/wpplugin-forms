/**
 * PressWOW Forms frontend Script Module entry point.
 *
 * @package
 */

import './style.css';

import { syncPaginationActionButtons } from '../pagination/action-availability';
import { getTokenHeader, REST_PATH } from './config';
import {
	onFormEvent,
	pageIndexOf,
	serializeForm,
	submissionMeta,
} from './dom-controls';
import { bindFormulaState, safeFormulaSchema } from './formula-controller';
import * as msg from './messages-errors';
import { bindMultiPageForm } from './multipage-controller';
import { synchronizeFormPageSemantics } from './navigation-focus';
import {
	bindSensitiveValuesController,
	sensitiveValuesControllerFor,
} from './sensitive-values';
import { bindStructuredTextFields } from './structured-text';
import { rotateAttemptId } from './submission-attempt';
import { request } from './transport';
import {
	applyApiError,
	bindValidationState,
	collectClientErrors,
	reportFormErrors,
} from './validation-controller';

export const TOKEN_HEADER = getTokenHeader();

export { getFrontendConfig, RESPONSES_PATH, REST_PATH } from './config';
export { embedIdentifiers, serializeForm } from './dom-controls';
export { bindFormulaState } from './formula-controller';
export {
	applyFieldErrors,
	clearFieldErrors,
	confirmReset,
	ERROR_SUMMARY_SELECTOR,
	focusErrorSummary,
	focusFirstControl,
	focusRevealedPage,
	isSameDocumentUrl,
	navigator,
	resetForm,
	scopeFieldErrorIds,
	setMessage,
	setPending,
	showConfirmation,
	STATUS_MESSAGE_SELECTOR,
	terminalizeRedirectCompletion,
} from './messages-errors';
export {
	bindMultiPageForm,
	multiPageSubmitIntent,
	replacePageContent,
	showPage,
} from './multipage-controller';
export { request } from './transport';
export {
	bindValidationState,
	collectClientErrors,
	fieldErrorTarget,
	reportFormErrors,
} from './validation-controller';

const submitSinglePage = async (
	form,
	formulaState = null,
	validationState = null,
	automatic = false
) => {
	if ( form.dataset.pwformsPending === 'true' ) {
		return;
	}
	msg.clearFieldErrors( form );
	msg.clearFormMessages( form );
	const sensitive = sensitiveValuesControllerFor( form );
	sensitive?.capturePage();

	const clientErrors = collectClientErrors( form, validationState );
	if ( Object.keys( clientErrors ).length > 0 ) {
		reportFormErrors( form, clientErrors, '', validationState );
		return;
	}

	msg.setPending( form, true );
	try {
		const response = await request( {
			path: REST_PATH,
			method: 'POST',
			data: {
				...submissionMeta( form ),
				values: serializeForm( form ),
				sensitive_values: sensitive?.sensitiveValuesForRoute() || {},
				...( formulaState
					? { touched_fields: formulaState.touchedFields() }
					: {} ),
			},
		} );
		rotateAttemptId( form );
		msg.showConfirmation( form, {
			...msg.confirmationFrom( response ),
			...( automatic ? { automatic: true } : {} ),
		} );
	} catch ( error ) {
		applyApiError( form, error, validationState );
		msg.setPending( form, false );
	}
};

export const bindForm = ( form ) => {
	if ( form.dataset.pwformsBound === 'true' ) {
		return;
	}
	form.dataset.pwformsBound = 'true';
	synchronizeFormPageSemantics( form );
	msg.scopeFieldErrorIds( form );
	bindStructuredTextFields( form );
	const formulaState = bindFormulaState( form );
	const sensitive = bindSensitiveValuesController(
		form,
		formulaState?.descriptors || safeFormulaSchema( form )
	);
	onFormEvent( form, [ 'input', 'change' ], ( event ) =>
		sensitive.captureControl( event.target )
	);
	formulaState?.onVisibilityChange( () => sensitive.pruneVisibility() );
	const validationState = bindValidationState(
		form,
		formulaState,
		null,
		sensitive
	);
	msg.bindResetPointerFocus( form );

	const pages = Array.from( form.querySelectorAll( '.pwforms-page' ) );
	const visiblePages =
		formulaState?.visiblePageIndexes?.() || pages.map( pageIndexOf );
	sensitive.setNavigation( [], visiblePages[ 0 ] ?? 0 );

	if ( pages.length > 0 && visiblePages.length === 0 ) {
		if ( form.dataset.pwformsAutoSubmitted !== 'true' ) {
			form.dataset.pwformsAutoSubmitted = 'true';
			void submitSinglePage( form, formulaState, validationState, true );
		}
		return;
	}
	if ( pages.length > 1 ) {
		bindMultiPageForm(
			form,
			pages,
			formulaState,
			validationState,
			sensitive
		);
		return;
	}

	syncPaginationActionButtons( form, {
		currentPage: visiblePages[ 0 ] ?? 0,
		route: visiblePages,
		history: [],
	} );

	onFormEvent( form, 'click', ( event ) => {
		const btn = event.target.closest( '[data-pwforms-action="reset"]' );
		if ( ! btn || ! form.contains( btn ) ) {
			return;
		}
		event.preventDefault();
		if (
			form.dataset.pwformsPending === 'true' ||
			! msg.confirmResetFromEvent( btn, event )
		) {
			return;
		}
		rotateAttemptId( form );
		msg.resetForm( form, () => {
			formulaState?.reset();
			validationState.reset();
			msg.focusFirstControl(
				pages[ 0 ] ||
					form.querySelector( '.pwforms-form__content' ) ||
					form
			);
		} );
	} );

	onFormEvent( form, 'submit', async ( event ) => {
		event.preventDefault();
		await submitSinglePage( form, formulaState, validationState );
	} );
};

const bindFormsWithin = ( root ) => {
	if ( root.matches?.( '[data-pwforms-form]' ) ) {
		bindForm( root );
	}
	if ( root === document || root.childElementCount > 0 ) {
		root.querySelectorAll( '[data-pwforms-form]' ).forEach( bindForm );
	}
};

let formsObserver;

export const init = () => {
	bindFormsWithin( document );
	if ( formsObserver ) {
		return;
	}
	formsObserver = new window.MutationObserver( ( mutations ) => {
		for ( const mutation of mutations ) {
			for ( const node of mutation.addedNodes ) {
				if (
					node.nodeType === window.Node.ELEMENT_NODE &&
					node.isConnected
				) {
					bindFormsWithin( node );
				}
			}
		}
	} );
	formsObserver.observe( document.documentElement, {
		childList: true,
		subtree: true,
	} );
};

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', init );
} else {
	init();
}
