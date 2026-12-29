/**
 * Client-side semantic validation controller and WCAG error summary rendering.
 *
 * @package
 */

import { createFormulaContextClock } from '../formulas/formula-engine';
import {
	evaluateFieldValidation,
	normalizeCompiledValidationRules,
	validationValue,
} from '../validation/field-validation';
import { getMessageText } from './config';
import * as dom from './dom-controls';
import { bindFormulaState } from './formula-controller';
import * as msg from './messages-errors';
import { bindSensitiveValuesController } from './sensitive-values';
import {
	isStructuredControl,
	structuredValueEvidence,
} from './structured-text';
import { hiddenFieldValue } from './visibility';

const validationStates = new WeakMap();
const NUMERIC_TYPES = new Set( [ 'number', 'decimal', 'currency' ] );

const evidenceForControls = ( controls, d, sensitive ) => {
	const inputType = d.inputType || d.type || 'text';
	if ( inputType === 'password' ) {
		const raw = sensitive?.valueForValidation( d.key ) || '';
		return validationValue( raw, raw, true, inputType );
	}
	if ( controls.length === 0 ) {
		const empty = d.type === 'multiple-checkboxes' ? [] : '';
		return validationValue( empty, empty, true, inputType );
	}
	if ( isStructuredControl( controls[ 0 ] ) ) {
		const ev = structuredValueEvidence( controls[ 0 ] );
		const norm =
			ev.parseValid &&
			ev.normalized !== '' &&
			NUMERIC_TYPES.has( inputType )
				? { type: 'numeric', value: ev.normalized }
				: ev.normalized;
		return validationValue( ev.raw, norm, ev.parseValid, inputType );
	}
	const raw = dom.readControlValue( controls, d );
	return validationValue( raw, raw, true, inputType );
};

export const normalizedErrors = ( fieldErrors ) => {
	const out = Object.create( null );
	for ( const [ key, value ] of Object.entries( fieldErrors || {} ) ) {
		const valid = ( Array.isArray( value ) ? value : [ value ] ).filter(
			( m ) => typeof m === 'string'
		);
		if ( valid.length > 0 ) {
			out[ key ] = valid;
		}
	}
	return out;
};

const renderSummaryNode = ( node, entries, byKey, controlsMap, introText ) => {
	node.textContent = '';
	if ( entries.length === 0 ) {
		node.classList.remove( 'is-error', 'is-success' );
		return;
	}
	const intro = document.createElement( 'p' );
	intro.className = 'pwforms-form__validation-intro';
	intro.textContent = introText || getMessageText( 'validationSummary' );
	const list = document.createElement( 'ul' );
	list.className = 'pwforms-form__validation-errors';
	for ( const [ key, fieldMessages ] of entries ) {
		const control = controlsMap.get( key )?.[ 0 ];
		if ( ! control ) {
			continue;
		}
		const label = byKey.get( key )?.label || key;
		for ( const err of fieldMessages ) {
			const li = document.createElement( 'li' );
			const a = document.createElement( 'a' );
			a.href = `#${ control.id }`;
			a.textContent = `${ label }: ${ err }`;
			li.appendChild( a );
			list.appendChild( li );
		}
	}
	node.append( intro, list );
	node.classList.add( 'is-error' );
	node.classList.remove( 'is-success' );
	node.setAttribute( 'role', 'alert' );
	node.setAttribute( 'aria-live', 'assertive' );
};

export const bindValidationState = (
	form,
	formulaState = null,
	monotonicNow = null,
	sensitiveController = null
) => {
	if ( validationStates.has( form ) ) {
		return validationStates.get( form );
	}
	msg.scopeFieldErrorIds( form );
	const canonical = formulaState || bindFormulaState( form );
	const descriptors = canonical?.descriptors || [];
	const sensitive =
		sensitiveController ||
		bindSensitiveValuesController( form, descriptors );
	const byKey = new Map();
	const reverseDependencies = new Map();
	const compiledByKey = new Map();
	const hasFormulaDeps = canonical?.formulaDependents instanceof Map;
	const calcDeps = hasFormulaDeps ? canonical.formulaDependents : new Map();

	for ( const d of descriptors ) {
		byKey.set( d.key, d );
		if ( ! hasFormulaDeps && d.calculated ) {
			( d.dependencies || [] ).forEach( ( dep ) =>
				dom.addGraphEdge( calcDeps, dep, d.key )
			);
		}
		const compiled = normalizeCompiledValidationRules(
			d.compiledValidationRules
		);
		compiledByKey.set( d.key, compiled );
		for ( const rule of compiled || [] ) {
			if ( Array.isArray( rule?.dependencies ) ) {
				rule.dependencies.forEach( ( dep ) =>
					dom.addGraphEdge( reverseDependencies, dep, d.key )
				);
			}
		}
	}

	const ownControls = canonical?.controlsByKey
		? null
		: dom.indexControlsByKey( form, byKey );
	const controlsMap = () => canonical?.controlsByKey || ownControls;
	const controlsOf = ( key ) => controlsMap().get( key ) || [];

	const isVisible = ( d, controls ) => {
		if (
			canonical?.fieldVisibility?.get( d.key ) === false ||
			controls.length === 0
		) {
			return false;
		}
		const root = controls[ 0 ].closest( '.pwforms-field' );
		return ! root?.hidden && root?.getAttribute( 'aria-hidden' ) !== 'true';
	};

	const errors = new Map();
	const activated = new Set();
	let summaryMessage = '';
	const ctx = dom.safeJsonScript(
		form,
		'script[data-pwforms-formula-context]',
		{}
	);
	let clock;
	try {
		clock = createFormulaContextClock(
			ctx,
			monotonicNow || ( () => performance.now() )
		);
	} catch {
		clock = { current: () => ctx };
	}

	const snapshot = () => {
		const values = Object.create( null );
		const evidenceByKey = new Map();
		const visibleKeys = new Set();
		for ( const d of descriptors ) {
			const controls = controlsOf( d.key );
			if ( isVisible( d, controls ) ) {
				visibleKeys.add( d.key );
				const ev = evidenceForControls( controls, d, sensitive );
				evidenceByKey.set( d.key, ev );
				values[ d.key ] = ev.normalized;
			} else {
				values[ d.key ] = hiddenFieldValue( d );
			}
		}
		return { values, evidenceByKey, visibleKeys };
	};

	const evalField = ( d, ev, values, opCtx ) =>
		evaluateFieldValidation(
			compiledByKey.has( d.key )
				? compiledByKey.get( d.key )
				: d.compiledValidationRules,
			ev,
			values,
			opCtx,
			getMessageText( 'invalidRule' )
		).messages;

	const errorObject = () => {
		const ordered = Object.create( null );
		descriptors.forEach( ( d ) => {
			if ( errors.has( d.key ) ) {
				ordered[ d.key ] = errors.get( d.key );
			}
		} );
		errors.forEach( ( msgs, k ) => {
			if ( ! Object.hasOwn( ordered, k ) ) {
				ordered[ k ] = msgs;
			}
		} );
		return ordered;
	};

	const renderFields = () => {
		msg.clearFieldErrors( form );
		msg.applyFieldErrors( form, errorObject() );
	};

	const renderSummary = ( message = '' ) => {
		if ( message ) {
			summaryMessage = message;
		}
		const node = msg.validationMessageNode( form );
		if ( ! node ) {
			return;
		}
		const entries = Object.entries( errorObject() );
		if ( entries.length === 0 ) {
			summaryMessage = '';
		}
		const map = entries.some( ( [ k ] ) => ! byKey.has( k ) )
			? dom.indexControlsByKey( form )
			: controlsMap();
		renderSummaryNode( node, entries, byKey, map, summaryMessage );
	};

	const validateScope = ( scope, activateFailures = true ) => {
		sensitive.capturePage();
		canonical?.recalculate?.();
		if ( ownControls ) {
			dom.indexControlsByKey( form, byKey, ownControls );
		}
		const { values, evidenceByKey, visibleKeys } = snapshot();
		const opCtx = clock.current();
		const next = Object.create( null );
		for ( const d of descriptors ) {
			if (
				! visibleKeys.has( d.key ) ||
				( scope !== form &&
					! controlsOf( d.key ).some( ( c ) => scope.contains( c ) ) )
			) {
				continue;
			}
			const msgs = evalField(
				d,
				evidenceByKey.get( d.key ),
				values,
				opCtx
			);
			if ( msgs.length > 0 ) {
				next[ d.key ] = msgs;
				if ( activateFailures ) {
					activated.add( d.key );
				}
			}
		}
		return next;
	};

	const revalidateActivated = ( sourceKey ) => {
		if ( activated.size === 0 ) {
			return;
		}
		const changed = dom.collectDependents( calcDeps, [ sourceKey ] );
		const keys = new Set( changed );
		changed.forEach( ( k ) =>
			reverseDependencies.get( k )?.forEach( ( dep ) => keys.add( dep ) )
		);
		if ( ! Array.from( keys ).some( ( k ) => activated.has( k ) ) ) {
			return;
		}
		const { values, evidenceByKey, visibleKeys } = snapshot();
		const opCtx = clock.current();
		for ( const key of keys ) {
			if ( ! activated.has( key ) ) {
				continue;
			}
			const d = byKey.get( key );
			if ( ! d || ! visibleKeys.has( key ) ) {
				errors.delete( key );
				continue;
			}
			const msgs = evalField(
				d,
				evidenceByKey.get( key ),
				values,
				opCtx
			);
			if ( msgs.length > 0 ) {
				errors.set( key, msgs );
			} else {
				errors.delete( key );
			}
		}
		renderFields();
		renderSummary();
	};

	const state = {
		descriptors,
		reverseDependencies,
		errors,
		activated,
		validateScope,
		replaceErrors: ( nextErrors ) => {
			errors.clear();
			for ( const [ k, msgs ] of Object.entries(
				normalizedErrors( nextErrors )
			) ) {
				errors.set( k, msgs );
				activated.add( k );
			}
		},
		errorObject,
		renderFields,
		renderSummary,
		rebind: ( scope ) => {
			if ( ownControls ) {
				dom.indexControlsByKey( form, byKey, ownControls );
			}
			msg.scopeFieldErrorIds( form, scope );
		},
		reset: () => {
			errors.clear();
			activated.clear();
			summaryMessage = '';
		},
	};
	validationStates.set( form, state );
	msg.registerFormController( form, 'validation', state );

	dom.onFormEvent( form, [ 'input', 'change' ], ( event ) => {
		const key = dom.normalizedControlName( event.target );
		if ( byKey.has( key ) ) {
			revalidateActivated( key );
		}
	} );
	canonical?.onVisibilityChange?.( () => {
		if ( activated.size === 0 ) {
			return;
		}
		for ( const key of activated ) {
			const d = byKey.get( key );
			if ( d && ! isVisible( d, controlsOf( key ) ) ) {
				errors.delete( key );
			}
		}
		renderFields();
		renderSummary();
	} );
	return state;
};

export const collectClientErrors = ( scope, validationState = null ) => {
	const form = scope?.matches?.( '[data-pwforms-form]' )
		? scope
		: scope?.closest?.( '[data-pwforms-form]' );
	return form
		? ( validationState || bindValidationState( form ) ).validateScope(
				scope
			)
		: Object.create( null );
};

export const reportFormErrors = (
	form,
	fieldErrors,
	summaryMessage = '',
	validationState = null
) => {
	const state =
		validationState || msg.getRegisteredController( form, 'validation' );
	if ( state ) {
		state.replaceErrors( fieldErrors );
		state.renderFields();
		state.renderSummary( summaryMessage );
	} else {
		msg.applyFieldErrors( form, fieldErrors );
		msg.setValidationMessage(
			form,
			summaryMessage || getMessageText( 'validationSummary' ),
			true
		);
	}
	msg.focusErrorSummary( form );
};

export const applyApiError = ( form, error, validationState = null ) => {
	const fieldErrors = error?.data?.field_errors;
	if (
		fieldErrors &&
		typeof fieldErrors === 'object' &&
		Object.keys( fieldErrors ).length > 0
	) {
		reportFormErrors( form, fieldErrors, error?.message, validationState );
	} else {
		msg.reportStatusError(
			form,
			error?.message || getMessageText( 'submitError' )
		);
	}
};

export const fieldErrorTarget = ( form, pages, fieldErrors ) => {
	const keys = new Set( Object.keys( normalizedErrors( fieldErrors ) ) );
	if ( keys.size === 0 ) {
		return null;
	}
	for ( const c of form.querySelectorAll( dom.CONTROL_SELECTOR ) ) {
		if ( keys.has( dom.normalizedControlName( c ) ) ) {
			const page = c.closest( '.pwforms-page' );
			if ( page && pages.includes( page ) ) {
				return { control: c, page };
			}
		}
	}
	return null;
};
