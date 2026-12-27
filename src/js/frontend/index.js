/**
 * PressWOW Forms frontend controller.
 *
 * @package
 */

import './style.css';

import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { renderGeneration } from './render-generation';
import {
	createFormulaRuntime,
	createFormulaContextClock,
} from '../formulas/formula-engine';
import { createFormulaVariables } from '../formulas/formula-variables';
import {
	evaluateFieldValidation,
	normalizeCompiledValidationRules,
	validationValue,
} from '../validation/field-validation';
import {
	clearServerPageVisibility,
	createVisibilityState,
	hiddenFieldValue,
	safeVisibilitySchema,
	syncPageVisibility,
} from './visibility';
import {
	bindStructuredTextFields,
	formatStructuredValue,
	isStructuredControl,
	normalizeStructuredValue,
	structuredValueEvidence,
} from './structured-text';
import {
	bindSensitiveValuesController,
	sensitiveValuesControllerFor,
} from './sensitive-values';
import { syncPaginationActionButtons } from '../pagination/action-availability';
import { abandonResponseDraft } from './response-abandonment';
import {
	beginNavigationFocus,
	focusNavigationDestination,
	restoreNavigationFocus,
	synchronizeFormPageSemantics,
	synchronizeReplacementPageSemantics,
	syncActivePageStepLabel,
} from './navigation-focus';
import { completeSuccessTransition } from './success-transition';
import {
	completionHistoryKey,
	createCompletionHistory,
} from './completion-history';
import { createFormulaHistoryPruner } from './formula-history';
import { attemptIdFor, rotateAttemptId } from './submission-attempt';

// Send the REST nonce for origin assurance (endpoint stays public). An
// absent/invalid nonce never blocks a logged-out submission; it only lets
// core attach the logged-in user for authenticated visitors.
const pwformsSettings = window.pwformsSettings || {};
if ( pwformsSettings.nonce ) {
	apiFetch.use( apiFetch.createNonceMiddleware( pwformsSettings.nonce ) );
}

export const REST_PATH = '/pwforms/v1/submissions';
export const RESPONSES_PATH = '/pwforms/v1/responses';
export const TOKEN_HEADER = pwformsSettings.tokenHeader || 'X-PWForms-Token';

const formulaStates = new WeakMap();
const validationStates = new WeakMap();
const pendingControls = new WeakMap();
const liveFormulaStates = new Set();
let formulaPageshowBound = false;
const completionHistory = createCompletionHistory( window );
const ENTER_IGNORED_INPUT_TYPES = new Set( [
	'button',
	'submit',
	'reset',
	'image',
	'checkbox',
	'radio',
	'file',
	'hidden',
] );

const eachLiveFormulaState = ( callback ) => {
	liveFormulaStates.forEach( ( reference ) => {
		const state =
			typeof reference?.deref === 'function'
				? reference.deref()
				: reference;
		if ( ! state || ! state.form.isConnected ) {
			liveFormulaStates.delete( reference );
			return;
		}
		callback( state );
	} );
};

const registerLiveFormulaState = ( state ) => {
	eachLiveFormulaState( () => {} );
	liveFormulaStates.add(
		typeof WeakRef === 'function' ? new WeakRef( state ) : state
	);
	if ( formulaPageshowBound ) {
		return;
	}
	formulaPageshowBound = true;
	window.addEventListener( 'pageshow', () => {
		eachLiveFormulaState( ( liveState ) => {
			setTimeout( () => {
				if ( liveState.form.isConnected ) {
					liveState.compareAutofill();
				}
			}, 0 );
		} );
	} );
};

const normalizedControlName = ( control ) => {
	const name = control.getAttribute( 'name' ) || '';
	return name.endsWith( '[]' ) ? name.slice( 0, -2 ) : name;
};

const controlsForField = ( scope, key ) =>
	Array.from(
		scope.querySelectorAll( 'input[name], select[name], textarea[name]' )
	).filter( ( control ) => normalizedControlName( control ) === key );

const readControlValue = ( controls, descriptor = {} ) => {
	if ( controls.length === 0 ) {
		return '';
	}
	if ( descriptor.inputType === 'password' ) {
		return '';
	}
	const type = ( controls[ 0 ].getAttribute( 'type' ) || '' ).toLowerCase();
	if ( type === 'radio' ) {
		return controls.find( ( control ) => control.checked )?.value || '';
	}
	if ( type === 'checkbox' ) {
		const selected = controls
			.filter( ( control ) => control.checked )
			.map( ( control ) => control.value );
		return descriptor.type === 'multiple-checkboxes'
			? selected
			: selected.join( ', ' );
	}
	return isStructuredControl( controls[ 0 ] )
		? normalizeStructuredValue( controls[ 0 ] )
		: controls[ 0 ].value || '';
};

const readDefaultControlValue = ( controls, descriptor = {} ) => {
	if ( controls.length === 0 ) {
		return '';
	}
	if ( descriptor.inputType === 'password' ) {
		return '';
	}
	const type = ( controls[ 0 ].getAttribute( 'type' ) || '' ).toLowerCase();
	if ( type === 'radio' ) {
		return (
			controls.find( ( control ) => control.defaultChecked )?.value || ''
		);
	}
	if ( type === 'checkbox' ) {
		const selected = controls
			.filter( ( control ) => control.defaultChecked )
			.map( ( control ) => control.value );
		return descriptor.type === 'multiple-checkboxes'
			? selected
			: selected.join( ', ' );
	}
	if ( controls[ 0 ].tagName === 'SELECT' ) {
		if ( controls[ 0 ].dataset.pwformsEmptyBaseline === 'true' ) {
			return '';
		}
		const options = Array.from( controls[ 0 ].options );
		const explicit = options.find( ( option ) => option.defaultSelected );
		if ( explicit ) {
			return explicit.value;
		}
		return (
			options.find(
				( option ) =>
					! option.disabled &&
					! option.closest( 'optgroup[disabled]' )
			)?.value || ''
		);
	}
	return controls[ 0 ].defaultValue || '';
};

const choiceValue = ( descriptor, result ) => {
	const value = String( result ?? '' );
	const options = Array.isArray( descriptor.options )
		? descriptor.options
		: [];
	const byValue = options.find(
		( option ) => String( option?.value ?? '' ) === value
	);
	if ( byValue ) {
		return String( byValue.value ?? '' );
	}
	const byLabel = options.find(
		( option ) => String( option?.label ?? '' ) === value
	);
	return byLabel ? String( byLabel.value ?? '' ) : '';
};

const calculatedValue = ( descriptor, result ) =>
	[ 'radio-buttons', 'dropdown' ].includes( descriptor.type )
		? choiceValue( descriptor, result )
		: String( result ?? '' );

const authoredFieldValue = ( descriptor ) => {
	if ( descriptor.inputType === 'password' ) {
		return '';
	}
	if ( descriptor.type === 'single-checkbox' ) {
		return descriptor.defaultChecked
			? String( descriptor.value ?? '' )
			: '';
	}
	if ( descriptor.type === 'multiple-checkboxes' ) {
		return ( Array.isArray( descriptor.options ) ? descriptor.options : [] )
			.filter( ( option ) => option?.defaultChecked )
			.map( ( option ) => String( option.value ?? '' ) );
	}
	return String( descriptor.defaultValue ?? '' );
};

const writeControlValue = ( form, descriptor, value, indexed = null ) => {
	const controls = indexed || controlsForField( form, descriptor.key );
	if ( controls.length === 0 ) {
		return;
	}

	if ( descriptor.type === 'radio-buttons' ) {
		let matched = false;
		controls.forEach( ( control ) => {
			const selected = ! matched && control.value === value;
			control.checked = selected;
			matched = matched || selected;
		} );
		return;
	}

	if ( descriptor.type === 'dropdown' ) {
		const select = controls[ 0 ];
		const index = Array.from( select.options ).findIndex(
			( option ) => option.value === value
		);
		select.selectedIndex = index;
		if ( descriptor.calculated && index === -1 ) {
			select.dataset.pwformsEmptyBaseline = 'true';
		} else {
			delete select.dataset.pwformsEmptyBaseline;
		}
		return;
	}
	if ( descriptor.type === 'multiple-checkboxes' ) {
		const selected = new Set(
			Array.isArray( value ) ? value.map( String ) : []
		);
		controls.forEach( ( control ) => {
			control.checked = selected.has( control.value );
		} );
		return;
	}

	controls[ 0 ].value = isStructuredControl( controls[ 0 ] )
		? formatStructuredValue( controls[ 0 ], value )
		: value;
};

const writeAuthoredValue = ( form, descriptor, indexed = null ) => {
	const controls = indexed || controlsForField( form, descriptor.key );
	if ( controls.length === 0 ) {
		return;
	}
	if ( descriptor.type === 'single-checkbox' ) {
		controls[ 0 ].checked = descriptor.defaultChecked === true;
		return;
	}
	if ( descriptor.type === 'multiple-checkboxes' ) {
		const defaults = new Set(
			( Array.isArray( descriptor.options ) ? descriptor.options : [] )
				.filter( ( option ) => option?.defaultChecked )
				.map( ( option ) => String( option.value ?? '' ) )
		);
		controls.forEach( ( control ) => {
			control.checked = defaults.has( control.value );
		} );
		return;
	}
	writeControlValue( form, descriptor, authoredFieldValue( descriptor ) );
};

const safeFormulaSchema = ( form ) => {
	const node = form.querySelector( 'script[data-pwforms-schema]' );
	if ( ! node ) {
		return [];
	}
	try {
		const parsed = JSON.parse( node.textContent || '[]' );
		return Array.isArray( parsed ) ? parsed : [];
	} catch {
		return [];
	}
};

const normalizeEmptySelections = ( scope ) => {
	const selects = new Set();
	scope
		.querySelectorAll( 'option[data-pwforms-empty-selection]' )
		.forEach( ( option ) => {
			if ( option.parentElement?.tagName === 'SELECT' ) {
				selects.add( option.parentElement );
				option.parentElement.dataset.pwformsEmptyBaseline = 'true';
			}
			option.remove();
		} );
	selects.forEach( ( select ) => {
		if (
			! Array.from( select.options ).some(
				( option ) => option.defaultSelected
			)
		) {
			select.selectedIndex = -1;
		}
	} );
};

/**
 * Bind one form's calculated-default state.
 *
 * Formula results remain inert strings and are written only through form-control
 * properties. The returned state is intentionally scoped to this form element.
 *
 * @param {HTMLFormElement} form Rendered form.
 * @return {Object|null} Formula state, or null when the form has no schema.
 */
export const bindFormulaState = ( form ) => {
	if ( formulaStates.has( form ) ) {
		return formulaStates.get( form );
	}

	const schema = safeFormulaSchema( form );
	const visibilitySchema = safeVisibilitySchema( form );
	if ( schema.length === 0 && visibilitySchema.length === 0 ) {
		formulaStates.set( form, null );
		return null;
	}
	const formulaRuntime = createFormulaRuntime();

	const descriptors = schema
		.filter( ( field ) => field && typeof field.key === 'string' )
		.map( ( field, index ) => ( {
			...field,
			position: Number.isInteger( field.position )
				? field.position
				: index,
			page: Number.isInteger( field.page ) ? field.page : 0,
			dependencies: Array.isArray( field.dependencies )
				? field.dependencies.filter(
						( dependency ) => typeof dependency === 'string'
					)
				: [],
			calculated: field.calculated === true,
		} ) )
		.sort( ( left, right ) => left.position - right.position );
	const byKey = new Map(
		descriptors.map( ( descriptor ) => [ descriptor.key, descriptor ] )
	);
	const controlsByKey = new Map();
	const indexControls = () => {
		controlsByKey.clear();
		form.querySelectorAll(
			'input[name], select[name], textarea[name]'
		).forEach( ( control ) => {
			const key = normalizedControlName( control );
			if ( ! byKey.has( key ) ) {
				return;
			}
			const controls = controlsByKey.get( key ) || [];
			controls.push( control );
			controlsByKey.set( key, controls );
		} );
	};
	const indexedControlsFor = ( descriptor, scope = form ) => {
		if ( scope === form ) {
			return controlsByKey.get( descriptor.key ) || [];
		}
		return controlsForField( scope, descriptor.key );
	};
	const formulaDependents = new Map();
	descriptors
		.filter( ( descriptor ) => descriptor.calculated )
		.forEach( ( descriptor ) => {
			descriptor.dependencies.forEach( ( dependency ) => {
				const dependents = formulaDependents.get( dependency ) || [];
				dependents.push( descriptor.key );
				formulaDependents.set( dependency, dependents );
			} );
		} );
	indexControls();
	const values = new Map();
	const expressionValues = new Map();
	const fieldVisibility = new Map();
	const generated = new Map();
	const touched = new Set();
	const pendingRebind = new Set();
	const rebindTokens = new Map();
	const visibilityListeners = new Set();
	const seen = new Set(
		descriptors
			.filter(
				( descriptor ) => indexedControlsFor( descriptor ).length > 0
			)
			.map( ( descriptor ) => descriptor.key )
	);

	const valueFromForm = ( descriptor, scope = form ) => {
		const controls = indexedControlsFor( descriptor, scope );
		return controls.length > 0
			? readControlValue( controls, descriptor )
			: authoredFieldValue( descriptor );
	};
	const valuesEqual = ( left, right ) =>
		Array.isArray( left ) && Array.isArray( right )
			? left.length === right.length &&
				left.every( ( value, index ) => value === right[ index ] )
			: left === right;
	const visibility = createVisibilityState(
		form,
		visibilitySchema,
		( control ) => {
			const pendingState = pendingControls.get( form );
			return pendingState?.has( control )
				? pendingState.get( control )
				: control.disabled === true;
		},
		formulaRuntime
	);

	descriptors.forEach( ( descriptor ) => {
		const current = valueFromForm( descriptor );
		values.set( descriptor.key, current );
		if ( descriptor.calculated ) {
			const initial = calculatedValue(
				descriptor,
				descriptor.defaultValue ?? ''
			);
			generated.set( descriptor.key, initial );
			if (
				! descriptor.referenceError &&
				! valuesEqual( current, initial )
			) {
				touched.add( descriptor.key );
			}
		}
	} );

	const calculate = ( descriptor, availableValues = expressionValues ) => {
		if ( descriptor.referenceError ) {
			generated.set( descriptor.key, '' );
			values.set( descriptor.key, '' );
			writeControlValue(
				form,
				descriptor,
				'',
				indexedControlsFor( descriptor )
			);
			return;
		}
		const variables = createFormulaVariables(
			descriptors,
			availableValues,
			descriptor.position
		);
		const result = formulaRuntime.resolveTemplate(
			String( descriptor.authoredDefault ?? '' ),
			variables
		);
		const next = calculatedValue(
			descriptor,
			result.success ? result.value : ''
		);
		generated.set( descriptor.key, next );
		values.set( descriptor.key, next );
		writeControlValue(
			form,
			descriptor,
			next,
			indexedControlsFor( descriptor )
		);
	};

	const updateExpressionValue = ( descriptor ) => {
		const visible = visibility.fieldIsVisible(
			indexedControlsFor( descriptor ),
			fieldVisibility.get( descriptor.key ) ?? true
		);
		const visibilityChanged =
			fieldVisibility.has( descriptor.key ) &&
			fieldVisibility.get( descriptor.key ) !== visible;
		fieldVisibility.set( descriptor.key, visible );
		expressionValues.set(
			descriptor.key,
			visible
				? ( values.get( descriptor.key ) ??
						authoredFieldValue( descriptor ) )
				: hiddenFieldValue( descriptor )
		);
		return visibilityChanged;
	};

	const notifyVisibilityChange = ( changed ) => {
		if ( changed ) {
			visibilityListeners.forEach( ( listener ) => listener() );
		}
	};

	const evaluateVisibility = () => {
		visibility.beginPass();
		expressionValues.clear();
		const fieldsChanged = new Set();
		descriptors.forEach( ( descriptor, index ) => {
			visibility.evaluateBoundary( index, descriptors, expressionValues );
			if ( updateExpressionValue( descriptor ) ) {
				fieldsChanged.add( descriptor.key );
			}
		} );
		for (
			let boundary = descriptors.length;
			boundary <= visibility.maximumBoundary;
			boundary += 1
		) {
			visibility.evaluateBoundary(
				boundary,
				descriptors,
				expressionValues
			);
		}
		visibility.syncDisabledControls();
		return {
			changed: visibility.hasChanged(),
			fieldsChanged,
		};
	};

	const recalculateAll = ( skip = new Set() ) => {
		visibility.beginPass();
		expressionValues.clear();
		descriptors.forEach( ( descriptor, index ) => {
			visibility.evaluateBoundary( index, descriptors, expressionValues );
			if (
				descriptor.calculated &&
				! touched.has( descriptor.key ) &&
				! skip.has( descriptor.key )
			) {
				calculate( descriptor, expressionValues );
			}
			updateExpressionValue( descriptor );
		} );
		for (
			let boundary = descriptors.length;
			boundary <= visibility.maximumBoundary;
			boundary += 1
		) {
			visibility.evaluateBoundary(
				boundary,
				descriptors,
				expressionValues
			);
		}
		visibility.syncDisabledControls();
		const changed = visibility.hasChanged();
		notifyVisibilityChange( changed );
		return changed;
	};

	const recalculateDescendants = ( sourceKeys, skip = new Set() ) => {
		const affected = new Set(
			Array.isArray( sourceKeys ) || sourceKeys instanceof Set
				? sourceKeys
				: [ sourceKeys ]
		);
		const addDescendants = ( keys ) => {
			const pending = [ ...keys ];
			for ( let index = 0; index < pending.length; index += 1 ) {
				( formulaDependents.get( pending[ index ] ) || [] ).forEach(
					( dependent ) => {
						if ( ! affected.has( dependent ) ) {
							affected.add( dependent );
							pending.push( dependent );
						}
					}
				);
			}
		};
		addDescendants( affected );

		expressionValues.clear();
		descriptors.forEach( updateExpressionValue );
		const recalculateAffected = () => {
			descriptors.forEach( ( descriptor ) => {
				if (
					descriptor.calculated &&
					affected.has( descriptor.key ) &&
					! touched.has( descriptor.key ) &&
					! skip.has( descriptor.key )
				) {
					calculate( descriptor, expressionValues );
					updateExpressionValue( descriptor );
				}
			} );
		};
		recalculateAffected();
		let visibilityUpdate = evaluateVisibility();
		let changed = visibilityUpdate.changed;
		for (
			let pass = 0;
			pass < descriptors.length &&
			visibilityUpdate.fieldsChanged.size > 0;
			pass += 1
		) {
			addDescendants( visibilityUpdate.fieldsChanged );
			recalculateAffected();
			visibilityUpdate = evaluateVisibility();
			changed = visibilityUpdate.changed || changed;
		}
		notifyVisibilityChange( changed );
		return affected;
	};

	const captureControl = ( control, markCalculated = true ) => {
		const key = normalizedControlName( control );
		const descriptor = byKey.get( key );
		if ( ! descriptor ) {
			return;
		}
		clearServerPageVisibility( form, descriptor.page );
		const next = valueFromForm( descriptor );
		const newlyTouched =
			descriptor.calculated && markCalculated && ! touched.has( key );
		if ( newlyTouched ) {
			touched.add( key );
		}
		if ( valuesEqual( values.get( key ), next ) && ! newlyTouched ) {
			return;
		}
		values.set( key, next );
		recalculateDescendants( key );
	};

	const compareAutofill = ( scope = form ) => {
		const snapshot = new Map();
		const changedKeys = new Set();
		descriptors.forEach( ( descriptor ) => {
			if ( pendingRebind.has( descriptor.key ) ) {
				return;
			}
			const controls = indexedControlsFor( descriptor, scope );
			if ( controls.length > 0 ) {
				snapshot.set(
					descriptor.key,
					readControlValue( controls, descriptor )
				);
			}
		} );

		descriptors.forEach( ( descriptor ) => {
			if ( ! snapshot.has( descriptor.key ) ) {
				return;
			}
			const actual = snapshot.get( descriptor.key );
			if (
				descriptor.calculated &&
				! valuesEqual( actual, generated.get( descriptor.key ) )
			) {
				touched.add( descriptor.key );
			}
			if (
				( ! descriptor.calculated || touched.has( descriptor.key ) ) &&
				! valuesEqual( actual, values.get( descriptor.key ) )
			) {
				values.set( descriptor.key, actual );
				changedKeys.add( descriptor.key );
			}
		} );

		if ( changedKeys.size > 0 ) {
			recalculateDescendants( changedKeys );
		}
	};

	const rebind = ( scope ) => {
		normalizeEmptySelections( scope );
		indexControls();
		visibility.refreshRoots();
		const mounted = descriptors
			.map( ( descriptor ) => ( {
				descriptor,
				controls: indexedControlsFor( descriptor, scope ),
				wasSeen: seen.has( descriptor.key ),
				token: Symbol( descriptor.key ),
			} ) )
			.filter( ( item ) => item.controls.length > 0 );
		mounted.forEach( ( item ) => {
			pendingRebind.add( item.descriptor.key );
			rebindTokens.set( item.descriptor.key, item.token );
		} );

		setTimeout( () => {
			const activeMounted = mounted.filter(
				( item ) =>
					rebindTokens.get( item.descriptor.key ) === item.token
			);
			const snapshot = activeMounted.map( ( item ) => ( {
				...item,
				actual: readControlValue( item.controls, item.descriptor ),
				serverDefault: readDefaultControlValue(
					item.controls,
					item.descriptor
				),
			} ) );
			const restore = [];
			const firstTime = new Set();
			const recalculateFrom = new Set();

			snapshot.forEach(
				( { descriptor, actual, serverDefault, wasSeen } ) => {
					const autofilled = ! valuesEqual( actual, serverDefault );
					if ( autofilled ) {
						if (
							! valuesEqual(
								actual,
								values.get( descriptor.key )
							)
						) {
							recalculateFrom.add( descriptor.key );
						}
						values.set( descriptor.key, actual );
						if ( descriptor.calculated ) {
							touched.add( descriptor.key );
						}
					} else if ( ! wasSeen ) {
						firstTime.add( descriptor.key );
						if (
							! valuesEqual(
								actual,
								values.get( descriptor.key )
							)
						) {
							recalculateFrom.add( descriptor.key );
						}
						values.set( descriptor.key, actual );
						if ( descriptor.calculated ) {
							generated.set( descriptor.key, actual );
						}
					} else if (
						! descriptor.calculated ||
						touched.has( descriptor.key )
					) {
						restore.push( descriptor );
						recalculateFrom.add( descriptor.key );
					}
					seen.add( descriptor.key );
				}
			);

			restore.forEach( ( descriptor ) => {
				writeControlValue(
					form,
					descriptor,
					values.get( descriptor.key ) ?? '',
					indexedControlsFor( descriptor )
				);
			} );
			activeMounted.forEach( ( item ) => {
				if ( rebindTokens.get( item.descriptor.key ) === item.token ) {
					rebindTokens.delete( item.descriptor.key );
					pendingRebind.delete( item.descriptor.key );
				}
			} );
			let affected = new Set();
			if ( recalculateFrom.size > 0 ) {
				affected = recalculateDescendants( recalculateFrom, firstTime );
			} else {
				recalculateAll();
			}
			snapshot.forEach( ( { descriptor, wasSeen } ) => {
				if (
					wasSeen &&
					descriptor.calculated &&
					! touched.has( descriptor.key ) &&
					! affected.has( descriptor.key )
				) {
					writeControlValue(
						form,
						descriptor,
						generated.get( descriptor.key ) ?? ''
					);
				}
			} );
			setTimeout( () => compareAutofill( scope ), 0 );
		}, 0 );
	};

	const pruneAfterPage = ( page ) => {
		const pages = new Set(
			descriptors
				.filter( ( descriptor ) => descriptor.page > page )
				.map( ( descriptor ) => descriptor.page )
		);
		prunePages( pages );
	};

	const prunePages = ( pages ) => {
		const invalidated = new Set( pages || [] );
		descriptors.forEach( ( descriptor ) => {
			if ( ! invalidated.has( descriptor.page ) ) {
				return;
			}
			values.delete( descriptor.key );
			generated.delete( descriptor.key );
			touched.delete( descriptor.key );
			seen.delete( descriptor.key );
			pendingRebind.delete( descriptor.key );
			rebindTokens.delete( descriptor.key );
		} );
	};

	const reset = () => {
		touched.clear();
		descriptors.forEach( ( descriptor ) => {
			writeAuthoredValue(
				form,
				descriptor,
				indexedControlsFor( descriptor )
			);
			values.set( descriptor.key, authoredFieldValue( descriptor ) );
		} );
		recalculateAll();
	};

	const state = {
		form,
		descriptors,
		values,
		expressionValues,
		fieldVisibility,
		touched,
		generated,
		controlsByKey,
		formulaDependents,
		rebind,
		pruneAfterPage,
		prunePages,
		reset,
		compareAutofill,
		recalculate: recalculateAll,
		visibility,
		onVisibilityChange: ( listener ) => {
			visibilityListeners.add( listener );
			return () => visibilityListeners.delete( listener );
		},
		visiblePageIndexes: () =>
			Array.from( form.querySelectorAll( '.pwforms-page' ) )
				.filter(
					( page ) => page.dataset.pwformsConditionVisible !== 'false'
				)
				.map( ( page, fallback ) => {
					const parsed = Number.parseInt(
						page.dataset.pageIndex || '',
						10
					);
					return Number.isInteger( parsed ) ? parsed : fallback;
				} ),
		touchedFields: ( page = null ) =>
			descriptors
				.filter(
					( descriptor ) =>
						descriptor.calculated &&
						touched.has( descriptor.key ) &&
						( page === null || descriptor.page === page )
				)
				.map( ( descriptor ) => descriptor.key ),
	};
	formulaStates.set( form, state );
	registerLiveFormulaState( state );

	normalizeEmptySelections( form );
	recalculateAll();

	form.addEventListener( 'input', ( event ) => {
		if (
			event.target?.matches?.(
				'input[name], select[name], textarea[name]'
			)
		) {
			captureControl( event.target );
		}
	} );
	form.addEventListener( 'change', ( event ) => {
		if (
			event.target?.matches?.(
				'input[name], select[name], textarea[name]'
			)
		) {
			captureControl( event.target );
		}
	} );
	form.addEventListener( 'keydown', ( event ) => {
		if ( ! [ 'Backspace', 'Delete' ].includes( event.key ) ) {
			return;
		}
		const key = normalizedControlName( event.target );
		const descriptor = byKey.get( key );
		if (
			! descriptor?.calculated ||
			! touched.has( key ) ||
			readControlValue( indexedControlsFor( descriptor ), descriptor ) !==
				''
		) {
			return;
		}
		event.preventDefault();
		touched.delete( key );
		recalculateDescendants( key );
	} );
	setTimeout( () => compareAutofill(), 0 );

	return state;
};

// Serialize a form (or any scoped element) into a { key: value } map. Checkbox
// groups (`name="x[]"`) collapse into arrays; the `[]` suffix is stripped. When
// `scope` is a non-form element (e.g. a `.pwforms-page`), inputs are collected
// directly since FormData only accepts a <form>.
export const serializeForm = ( scope ) => {
	const values = Object.create( null );

	const addValue = ( rawKey, value, control = null ) => {
		if ( control?.matches?.( 'input[type="password"]' ) ) {
			return;
		}
		const key = rawKey.endsWith( '[]' ) ? rawKey.slice( 0, -2 ) : rawKey;
		const storedValue = isStructuredControl( control )
			? normalizeStructuredValue( control, value )
			: value;
		if ( rawKey.endsWith( '[]' ) ) {
			values[ key ] = Array.isArray( values[ key ] ) ? values[ key ] : [];
			values[ key ].push( storedValue );
			return;
		}
		values[ key ] = storedValue;
	};

	if ( typeof FormData === 'function' && scope?.tagName === 'FORM' ) {
		for ( const [ rawKey, value ] of new FormData( scope ).entries() ) {
			const key = rawKey.endsWith( '[]' )
				? rawKey.slice( 0, -2 )
				: rawKey;
			const control =
				controlsForField( scope, key ).find(
					( candidate ) => candidate.value === value
				) || controlsForField( scope, key )[ 0 ];
			addValue( rawKey, value, control );
		}
		return values;
	}

	// Non-form scope: mirror FormData's "successful controls" rules closely
	// enough for our field types (skip unchecked checkboxes/radios, skip
	// buttons and nameless controls).
	scope
		.querySelectorAll( 'input[name], select[name], textarea[name]' )
		.forEach( ( control ) => {
			const rawKey = control.getAttribute( 'name' );
			if ( ! rawKey || control.disabled ) {
				return;
			}
			const type = ( control.getAttribute( 'type' ) || '' ).toLowerCase();
			if ( type === 'submit' || type === 'button' || type === 'reset' ) {
				return;
			}
			if (
				( type === 'checkbox' || type === 'radio' ) &&
				! control.checked
			) {
				return;
			}
			addValue( rawKey, control.value, control );
		} );

	return values;
};

// Read the NON-secret embed identifiers the renderer emitted on the <form>
// (WX-3). These only NAME the embed placement; the server re-reads the trusted
// overrides from post content and ignores any override values in the body. An
// absent pair (direct form view) resolves to the form's own settings server-side.
// Returned omitting empty values so a non-embed form sends neither key.
export const embedIdentifiers = ( form ) => {
	const data = {};
	const sourceId = parseInt( form.dataset.pwformsSourceId || '0', 10 );
	const embedId = form.dataset.pwformsEmbedId || '';

	if ( sourceId > 0 ) {
		data.source_id = sourceId;
	}
	if ( embedId !== '' ) {
		data.embed_id = embedId;
	}

	return data;
};

export const STATUS_MESSAGE_SELECTOR =
	'[data-pwforms-status-message], [data-pwforms-message]';
export const ERROR_SUMMARY_SELECTOR = '[data-pwforms-validation-message]';

const statusMessageNode = ( form ) =>
	form.querySelector( STATUS_MESSAGE_SELECTOR );

const validationMessageNode = ( form ) =>
	form.querySelector(
		'.pwforms-page:not([hidden]) [data-pwforms-validation-message]'
	) || form.querySelector( ERROR_SUMMARY_SELECTOR );

const updateMessageNode = ( messageNode, message, isError = false ) => {
	if ( ! messageNode ) {
		return;
	}

	messageNode.textContent = message;
	messageNode.classList.toggle( 'is-error', isError );
	messageNode.classList.toggle( 'is-success', ! isError && message !== '' );
	messageNode.setAttribute( 'role', isError ? 'alert' : 'status' );
	messageNode.setAttribute( 'aria-live', isError ? 'assertive' : 'polite' );
};

export const setMessage = ( form, message, isError = false ) => {
	updateMessageNode( statusMessageNode( form ), message, isError );
};

const setValidationMessage = ( form, message, isError = false ) => {
	updateMessageNode( validationMessageNode( form ), message, isError );
};

const clearValidationMessages = ( form ) => {
	form.querySelectorAll( '[data-pwforms-validation-message]' ).forEach(
		( node ) => {
			node.textContent = '';
			node.classList.remove( 'is-error', 'is-success' );
			node.setAttribute( 'role', 'alert' );
			node.setAttribute( 'aria-live', 'assertive' );
		}
	);
};

const clearFormMessages = ( form ) => {
	setMessage( form, '' );
	clearValidationMessages( form );
};

export const setPending = ( form, isPending ) => {
	form.dataset.pwformsPending = isPending ? 'true' : 'false';
	form.setAttribute( 'aria-busy', isPending ? 'true' : 'false' );

	const buttons = form.querySelectorAll(
		'button[type="submit"], button[type="reset"], button[data-pwforms-action]'
	);

	if ( isPending ) {
		const states = pendingControls.get( form ) || new Map();
		buttons.forEach( ( button ) => {
			if ( ! states.has( button ) ) {
				states.set( button, button.disabled );
			}
		} );
		pendingControls.set( form, states );
	}

	buttons.forEach( ( button ) => {
		if ( isPending ) {
			button.disabled = true;
		}
		button.classList.toggle( 'is-busy', isPending );
	} );

	if ( ! isPending ) {
		if ( ! form.classList.contains( 'pwforms-form--submitted' ) ) {
			pendingControls.get( form )?.forEach( ( wasDisabled, button ) => {
				button.disabled = wasDisabled;
			} );
		}
		pendingControls.delete( form );
		formulaStates.get( form )?.visibility?.syncDisabledControls();
	}
};

// Navigation seam: kept as an object method so tests can stub `navigator.go`
// without fighting jsdom's read-only `window.location`.
export const navigator = {
	go: ( url ) => {
		window.location.assign( url );
	},
};

export const isSameDocumentUrl = ( url, current = window.location.href ) => {
	if ( typeof url !== 'string' || url.trim() === '' ) {
		return true;
	}
	try {
		const target = new URL( url, current );
		const source = new URL( current, current );
		return (
			target.origin === source.origin &&
			target.pathname === source.pathname &&
			target.search === source.search
		);
	} catch {
		return false;
	}
};

// A configured redirect remains navigation. An empty redirect completes inline:
// relying on `location.assign( window.location.href )` is unsafe because a URL
// carrying the already-current field fragment is a browser no-op. Terminal UI
// effects are isolated so reset, announcement, focus, or navigation cannot leave
// the form permanently busy.
export const showConfirmation = ( form, confirmation, options = {} ) => {
	sensitiveValuesControllerFor( form )?.clear();
	const automatic = confirmation?.automatic === true;
	const url = confirmation?.redirect_url || '';
	if (
		! confirmation?.inlineStatus &&
		url !== '' &&
		( ! automatic || ! isSameDocumentUrl( url ) )
	) {
		let rollback = null;
		const transition = completeSuccessTransition( {
			announce: () => {
				rollback = options.beforeRedirect?.() || null;
				navigator.go( url );
			},
			releasePending: () => {
				// A marked redirect has already terminalized this history
				// entry. Keep the original pending-control snapshot until
				// navigation either succeeds or rolls back after an error.
				if ( ! rollback ) {
					setPending( form, false );
				}
			},
		} );
		if ( transition.errors.length > 0 ) {
			rollback?.();
			showConfirmation( form, {
				...confirmation,
				redirect_url: '',
			} );
		}
		return;
	}

	const messageNode = statusMessageNode( form );
	const message = __( 'Thanks. Your submission was sent.', 'presswow-forms' );
	const fakeSuccess = confirmation?.inlineStatus === true;

	completeSuccessTransition( {
		reset: () => {
			form.reset();
			sensitiveValuesControllerFor( form )?.clear();
			clearFieldErrors( form );
			clearFormMessages( form );
			formulaStates.get( form )?.reset();
			validationStates.get( form )?.reset();
			if ( fakeSuccess ) {
				form.querySelectorAll(
					'input, textarea, select, button'
				).forEach( ( control ) => {
					control.disabled = true;
				} );
				const content = form.querySelector( '.pwforms-form__content' );
				if ( content ) {
					content.setAttribute( 'hidden', 'hidden' );
					content.setAttribute( 'aria-hidden', 'true' );
				}
				form.classList.add( 'pwforms-form--submitted' );
			}
		},
		announce: () => {
			if ( ! messageNode ) {
				return;
			}
			messageNode.textContent = message;
			messageNode.classList.remove( 'is-error' );
			messageNode.classList.add( 'is-success' );
			messageNode.setAttribute( 'role', 'status' );
			messageNode.setAttribute( 'aria-live', 'polite' );
			messageNode.setAttribute( 'tabindex', '-1' );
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
	form.classList.add( 'pwforms-form--submitted' );
	form.querySelectorAll(
		'button[type="submit"], button[type="reset"], button[data-pwforms-action]'
	).forEach( ( button ) => {
		button.disabled = true;
		button.classList.remove( 'is-busy' );
	} );
	const content = form.querySelector( '.pwforms-form__content' );
	content?.setAttribute( 'hidden', 'hidden' );
	content?.setAttribute( 'aria-hidden', 'true' );
	const message = statusMessageNode( form );
	if ( message ) {
		message.textContent = __(
			'Thanks. Your submission was sent.',
			'presswow-forms'
		);
		message.classList.remove( 'is-error' );
		message.classList.add( 'is-success' );
		message.setAttribute( 'role', 'status' );
		message.setAttribute( 'aria-live', 'polite' );
	}
};

const restoreRedirectCompletion = ( form ) => {
	delete form.dataset.pwformsRedirectCompleted;
	form.classList.remove( 'pwforms-form--submitted' );
	const content = form.querySelector( '.pwforms-form__content' );
	content?.removeAttribute( 'hidden' );
	content?.removeAttribute( 'aria-hidden' );
	setPending( form, false );
};

const focusMessageNode = ( summary ) => {
	if ( ! summary ) {
		return null;
	}

	summary.setAttribute( 'role', 'alert' );
	summary.setAttribute( 'tabindex', '-1' );

	if ( typeof summary.scrollIntoView === 'function' ) {
		const reducedMotion =
			typeof window.matchMedia === 'function' &&
			window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
		summary.scrollIntoView( {
			behavior: reducedMotion ? 'auto' : 'smooth',
			block: 'start',
		} );
	}
	if ( typeof summary.focus === 'function' ) {
		summary.focus();
	}

	return summary;
};

// Field-validation summaries sit immediately before the visible page's Form
// Buttons block. Technical submission errors keep using the form-level status
// region above the content.
export const focusErrorSummary = ( form ) =>
	focusMessageNode( validationMessageNode( form ) );

export const reportFormErrors = (
	form,
	fieldErrors,
	summaryMessage,
	validationState = null
) => {
	const state = validationState || validationStates.get( form );
	if ( state ) {
		state.replaceErrors( fieldErrors );
		state.renderFields();
		state.renderSummary( summaryMessage );
	} else {
		applyFieldErrors( form, fieldErrors );
		setValidationMessage(
			form,
			summaryMessage ||
				__(
					'Please correct the highlighted fields.',
					'presswow-forms'
				),
			true
		);
	}
	focusErrorSummary( form );
};

const reportStatusError = ( form, message ) => {
	setMessage(
		form,
		message || __( 'The form could not be submitted.', 'presswow-forms' ),
		true
	);
	focusMessageNode( statusMessageNode( form ) );
};

const sanitizedErrorKey = ( key ) =>
	String( key ).replace( /[^a-z0-9_-]/gi, '-' );

const matchingControl = ( form, key ) =>
	Array.from(
		form.querySelectorAll( 'input[name], select[name], textarea[name]' )
	).find( ( control ) => {
		const name = control.getAttribute( 'name' ) || '';
		return ( name.endsWith( '[]' ) ? name.slice( 0, -2 ) : name ) === key;
	} ) || null;

const describedErrorNode = ( form, key, control ) => {
	const describedByOwner =
		control?.closest( 'fieldset[aria-describedby]' ) || control;
	const describedBy =
		describedByOwner?.getAttribute( 'aria-describedby' ) || '';

	for ( const id of describedBy.split( /\s+/ ).filter( Boolean ) ) {
		const escaped =
			window.CSS && typeof window.CSS.escape === 'function'
				? window.CSS.escape( id )
				: id;
		const node = form.querySelector( `#${ escaped }` );
		if ( node?.classList.contains( 'pwforms-field__error' ) ) {
			return node;
		}
	}

	return (
		Array.from( form.querySelectorAll( '[data-pwforms-error-for]' ) ).find(
			( node ) => node.dataset.pwformsErrorFor === key
		) || null
	);
};

const describedByOwner = ( control ) =>
	control?.closest( 'fieldset' ) || control || null;

const descriptionTokens = ( owner ) =>
	( owner?.getAttribute( 'aria-describedby' ) || '' )
		.split( /\s+/ )
		.filter( Boolean );

const setDescriptionTokens = ( owner, tokens ) => {
	if ( ! owner ) {
		return;
	}
	const unique = Array.from( new Set( tokens.filter( Boolean ) ) );
	if ( unique.length > 0 ) {
		owner.setAttribute( 'aria-describedby', unique.join( ' ' ) );
	} else {
		owner.removeAttribute( 'aria-describedby' );
	}
};

const addErrorDescription = ( owner, errorId ) => {
	if ( errorId ) {
		setDescriptionTokens( owner, [
			...descriptionTokens( owner ),
			errorId,
		] );
	}
};

const isPresswowErrorDescription = ( token, suffix, nodesById, key ) => {
	const node = nodesById.get( token );
	if ( node ) {
		return (
			node.classList.contains( 'pwforms-field__error' ) &&
			node.dataset.pwformsErrorFor === key
		);
	}

	return token.startsWith( 'pwforms-' ) && token.endsWith( suffix );
};

export const scopeFieldErrorIds = ( form, scope = form ) => {
	const instance = form.dataset.pwformsInstance;
	if ( ! instance ) {
		return;
	}
	const nodesById = new Map(
		Array.from( scope.querySelectorAll( '[id]' ) ).map( ( node ) => [
			node.id,
			node,
		] )
	);
	const replacements = new Map();
	const scopedIds = new Map();

	scope.querySelectorAll( '[data-pwforms-error-for]' ).forEach( ( node ) => {
		const key = node.dataset.pwformsErrorFor || '';
		const previousId = node.id;
		const id = `${ instance }-error-${ sanitizedErrorKey( key ) }`;
		scopedIds.set( node, id );
		if ( previousId ) {
			replacements.set( previousId, id );
		}

		const control = matchingControl( scope, key );
		if ( control && ! control.id ) {
			control.id = `${ instance }-field-${ sanitizedErrorKey( key ) }`;
		}
	} );

	scope
		.querySelectorAll( 'input[name], select[name], textarea[name]' )
		.forEach( ( control ) => {
			if ( ! isStructuredControl( control ) ) {
				return;
			}
			const key = normalizedControlName( control );
			const suffix = `-help-${ sanitizedErrorKey( key ) }`;
			descriptionTokens( control ).forEach( ( token ) => {
				const node = nodesById.get( token );
				if ( ! node || ! token.endsWith( suffix ) ) {
					return;
				}
				const id = `${ instance }-help-${ sanitizedErrorKey( key ) }`;
				scopedIds.set( node, id );
				replacements.set( token, id );
			} );
		} );

	scopedIds.forEach( ( id, node ) => {
		node.id = id;
	} );
	scope.querySelectorAll( '[aria-describedby]' ).forEach( ( owner ) => {
		setDescriptionTokens(
			owner,
			descriptionTokens( owner ).map(
				( token ) => replacements.get( token ) || token
			)
		);
	} );
	scope.querySelectorAll( '[data-pwforms-error-for]' ).forEach( ( node ) => {
		const key = node.dataset.pwformsErrorFor || '';
		const suffix = `-error-${ sanitizedErrorKey( key ) }`;
		const owner = describedByOwner( matchingControl( scope, key ) );
		setDescriptionTokens( owner, [
			...descriptionTokens( owner ).filter(
				( token ) =>
					! isPresswowErrorDescription(
						token,
						suffix,
						nodesById,
						key
					)
			),
			node.id,
		] );
	} );
};

export const clearFieldErrors = ( form ) => {
	form.querySelectorAll( '.pwforms-field__error' ).forEach( ( node ) => {
		node.textContent = '';
		node.hidden = true;
	} );
	form.querySelectorAll( '[aria-invalid="true"]' ).forEach( ( control ) => {
		control.setAttribute( 'aria-invalid', 'false' );
	} );
};

export const confirmReset = () =>
	// The native browser dialog is intentional for this destructive action.
	// eslint-disable-next-line no-alert
	window.confirm(
		__( 'Are you sure you want to empty all fields?', 'presswow-forms' )
	);

const resetPointerFocus = new WeakMap();

const bindResetPointerFocus = ( form ) => {
	form.addEventListener( 'pointerdown', ( event ) => {
		const button = event.target.closest?.(
			'[data-pwforms-action="reset"]'
		);
		if ( button && form.contains( button ) ) {
			resetPointerFocus.set( button, button.ownerDocument.activeElement );
		}
	} );
};

const consumeResetPointerFocus = ( button, event ) => {
	const previous = resetPointerFocus.get( button ) || null;
	resetPointerFocus.delete( button );
	return event.detail > 0 ? previous : null;
};

const restoreResetPointerFocus = ( element ) => {
	if ( element?.isConnected && typeof element.focus === 'function' ) {
		element.focus();
	}
};

// Use native reset so text, choices, and selects return to authored defaults.
// PressWOW state is cleared separately. Ignore Reset while a request is pending
// because its response may still update the interface.
export const resetForm = ( form, afterReset = null ) => {
	if ( form.dataset.pwformsPending === 'true' ) {
		return false;
	}

	form.reset();
	sensitiveValuesControllerFor( form )?.clear();
	clearFieldErrors( form );
	clearFormMessages( form );
	setPending( form, false );

	if ( typeof afterReset === 'function' ) {
		afterReset();
	}

	return true;
};

export const applyFieldErrors = ( form, fieldErrors ) => {
	const keys = Object.keys( fieldErrors || {} );
	let firstInvalid = null;

	keys.forEach( ( key ) => {
		const control = matchingControl( form, key );
		const errorNode = describedErrorNode( form, key, control );
		let messages = [];
		if ( Array.isArray( fieldErrors[ key ] ) ) {
			messages = fieldErrors[ key ].filter(
				( message ) => typeof message === 'string'
			);
		} else if ( typeof fieldErrors[ key ] === 'string' ) {
			messages = [ fieldErrors[ key ] ];
		}

		if ( errorNode && messages.length > 0 ) {
			errorNode.textContent = '';
			const list = document.createElement( 'ul' );
			list.className = 'pwforms-field__errors';
			messages.forEach( ( message ) => {
				const item = document.createElement( 'li' );
				item.textContent = message;
				list.appendChild( item );
			} );
			errorNode.appendChild( list );
			errorNode.hidden = false;
			addErrorDescription( describedByOwner( control ), errorNode.id );
		}

		const invalidTarget =
			control && control.closest( 'fieldset' )
				? control.closest( 'fieldset' )
				: control;
		if ( invalidTarget && messages.length > 0 ) {
			invalidTarget.setAttribute( 'aria-invalid', 'true' );
			if ( ! firstInvalid ) {
				firstInvalid = control || invalidTarget;
			}
		}
	} );

	return firstInvalid;
};

const numericValidationTypes = new Set( [ 'number', 'decimal', 'currency' ] );

const safeFormulaContext = ( form ) => {
	const node = form.querySelector( 'script[data-pwforms-formula-context]' );
	if ( ! node ) {
		return {};
	}
	try {
		const parsed = JSON.parse( node.textContent || '{}' );
		return parsed && typeof parsed === 'object' && ! Array.isArray( parsed )
			? parsed
			: {};
	} catch {
		return {};
	}
};

const validationEvidence = ( form, descriptor, sensitiveController = null ) => {
	const inputType = descriptor.inputType || descriptor.type || 'text';
	if ( inputType === 'password' ) {
		const raw =
			sensitiveController?.valueForValidation( descriptor.key ) || '';
		return validationValue( raw, raw, true, inputType );
	}
	const controls = controlsForField( form, descriptor.key );
	if ( controls.length === 0 ) {
		const normalized = descriptor.type === 'multiple-checkboxes' ? [] : '';
		return validationValue( normalized, normalized, true, inputType );
	}
	if ( isStructuredControl( controls[ 0 ] ) ) {
		const evidence = structuredValueEvidence( controls[ 0 ] );
		const normalized =
			evidence.parseValid &&
			evidence.normalized !== '' &&
			numericValidationTypes.has( inputType )
				? { type: 'numeric', value: evidence.normalized }
				: evidence.normalized;
		return validationValue(
			evidence.raw,
			normalized,
			evidence.parseValid,
			inputType
		);
	}
	const raw = readControlValue( controls, descriptor );
	return validationValue( raw, raw, true, inputType );
};

const fieldIsConditionVisible = ( form, descriptor, formulaState ) => {
	if ( formulaState?.fieldVisibility.get( descriptor.key ) === false ) {
		return false;
	}
	const controls = controlsForField( form, descriptor.key );
	if ( controls.length === 0 ) {
		return false;
	}
	const root = controls[ 0 ].closest( '.pwforms-field' );
	return ! root?.hidden && root?.getAttribute( 'aria-hidden' ) !== 'true';
};

const normalizedErrors = ( fieldErrors ) => {
	const normalized = Object.create( null );
	Object.entries( fieldErrors || {} ).forEach( ( [ key, value ] ) => {
		const messages = Array.isArray( value ) ? value : [ value ];
		const valid = messages.filter(
			( message ) => typeof message === 'string'
		);
		if ( valid.length > 0 ) {
			normalized[ key ] = valid;
		}
	} );
	return normalized;
};

/**
 * Bind exact server-compiled validation to one form.
 *
 * @param {HTMLFormElement}                        form                Form root.
 * @param {Object|null}                            formulaState        Canonical formula and visibility state.
 * @param {((...args: unknown[]) => unknown)|null} monotonicNow        Injectable elapsed-time reader.
 * @param {Object|null}                            sensitiveController Memory-only Password resolver.
 * @return {Object} Validation state.
 */
export const bindValidationState = (
	form,
	formulaState = null,
	monotonicNow = null,
	sensitiveController = null
) => {
	if ( validationStates.has( form ) ) {
		return validationStates.get( form );
	}
	scopeFieldErrorIds( form );
	const canonicalState = formulaState || bindFormulaState( form );
	const descriptors = canonicalState?.descriptors || [];
	const sensitive =
		sensitiveController ||
		bindSensitiveValuesController( form, descriptors );
	const byKey = new Map(
		descriptors.map( ( descriptor ) => [ descriptor.key, descriptor ] )
	);
	const reverseDependencies = new Map();
	const calculatedReverseDependencies = new Map();
	descriptors.forEach( ( descriptor ) => {
		if ( descriptor.calculated ) {
			descriptor.dependencies.forEach( ( dependency ) => {
				const dependents =
					calculatedReverseDependencies.get( dependency ) ||
					new Set();
				dependents.add( descriptor.key );
				calculatedReverseDependencies.set( dependency, dependents );
			} );
		}
		const compiled = normalizeCompiledValidationRules(
			descriptor.compiledValidationRules
		);
		( compiled || [] ).forEach( ( rule ) => {
			( Array.isArray( rule?.dependencies )
				? rule.dependencies
				: []
			).forEach( ( dependency ) => {
				const dependents =
					reverseDependencies.get( dependency ) || new Set();
				dependents.add( descriptor.key );
				reverseDependencies.set( dependency, dependents );
			} );
		} );
	} );
	const errors = new Map();
	const activated = new Set();
	let summaryMessage = '';
	const context = safeFormulaContext( form );
	const now =
		monotonicNow ||
		( () =>
			window.performance && typeof window.performance.now === 'function'
				? window.performance.now()
				: Date.now() );
	let clock = null;
	try {
		clock = createFormulaContextClock( context, now );
	} catch {
		clock = { current: () => context };
	}

	const operationValues = () => {
		const values = Object.create( null );
		descriptors.forEach( ( descriptor ) => {
			values[ descriptor.key ] = fieldIsConditionVisible(
				form,
				descriptor,
				canonicalState
			)
				? validationEvidence( form, descriptor, sensitive ).normalized
				: hiddenFieldValue( descriptor );
		} );
		return values;
	};

	const evaluate = ( descriptor, values, operationContext ) =>
		evaluateFieldValidation(
			descriptor.compiledValidationRules,
			validationEvidence( form, descriptor, sensitive ),
			values,
			operationContext
		).messages;

	const replaceErrors = ( nextErrors ) => {
		errors.clear();
		Object.entries( normalizedErrors( nextErrors ) ).forEach(
			( [ key, messages ] ) => {
				errors.set( key, messages );
				activated.add( key );
			}
		);
	};

	const errorObject = () => {
		const ordered = Object.create( null );
		descriptors.forEach( ( descriptor ) => {
			if ( errors.has( descriptor.key ) ) {
				ordered[ descriptor.key ] = errors.get( descriptor.key );
			}
		} );
		errors.forEach( ( messages, key ) => {
			if ( ! Object.prototype.hasOwnProperty.call( ordered, key ) ) {
				ordered[ key ] = messages;
			}
		} );
		return ordered;
	};

	const renderFields = () => {
		clearFieldErrors( form );
		applyFieldErrors( form, errorObject() );
	};

	const renderSummary = ( message = '' ) => {
		if ( message ) {
			summaryMessage = message;
		}
		const node = validationMessageNode( form );
		if ( ! node ) {
			return;
		}
		node.textContent = '';
		const current = errorObject();
		if ( Object.keys( current ).length === 0 ) {
			summaryMessage = '';
			node.classList.remove( 'is-error', 'is-success' );
			return;
		}
		const intro = document.createElement( 'p' );
		intro.className = 'pwforms-form__validation-intro';
		intro.textContent =
			summaryMessage ||
			__( 'Please correct the highlighted fields.', 'presswow-forms' );
		const list = document.createElement( 'ul' );
		list.className = 'pwforms-form__validation-errors';
		const summaryDescriptors = [ ...descriptors ];
		Object.keys( current ).forEach( ( key ) => {
			if ( ! byKey.has( key ) ) {
				summaryDescriptors.push( { key, label: key } );
			}
		} );
		summaryDescriptors.forEach( ( descriptor ) => {
			( current[ descriptor.key ] || [] ).forEach( ( error ) => {
				const control = matchingControl( form, descriptor.key );
				if ( ! control ) {
					return;
				}
				const item = document.createElement( 'li' );
				const link = document.createElement( 'a' );
				link.href = `#${ control.id }`;
				link.textContent = `${
					descriptor.label || descriptor.key
				}: ${ error }`;
				item.appendChild( link );
				list.appendChild( item );
			} );
		} );
		node.append( intro, list );
		node.classList.add( 'is-error' );
		node.classList.remove( 'is-success' );
		node.setAttribute( 'role', 'alert' );
		node.setAttribute( 'aria-live', 'assertive' );
	};

	const validateScope = ( scope, activateFailures = true ) => {
		sensitive.capturePage();
		canonicalState?.recalculate();
		const values = operationValues();
		const operationContext = clock.current();
		const next = Object.create( null );
		descriptors.forEach( ( descriptor ) => {
			if (
				controlsForField( scope, descriptor.key ).length === 0 ||
				! fieldIsConditionVisible( form, descriptor, canonicalState )
			) {
				return;
			}
			const messages = evaluate( descriptor, values, operationContext );
			if ( messages.length > 0 ) {
				next[ descriptor.key ] = messages;
				if ( activateFailures ) {
					activated.add( descriptor.key );
				}
			}
		} );
		return next;
	};

	const revalidateActivated = ( sourceKey ) => {
		const changedKeys = new Set( [ sourceKey ] );
		const pending = [ sourceKey ];
		for ( let index = 0; index < pending.length; index++ ) {
			const dependency = pending[ index ];
			( calculatedReverseDependencies.get( dependency ) || [] ).forEach(
				( dependent ) => {
					if ( ! changedKeys.has( dependent ) ) {
						changedKeys.add( dependent );
						pending.push( dependent );
					}
				}
			);
		}
		const keys = new Set( changedKeys );
		changedKeys.forEach( ( changedKey ) => {
			( reverseDependencies.get( changedKey ) || [] ).forEach(
				( dependent ) => keys.add( dependent )
			);
		} );
		const values = operationValues();
		const operationContext = clock.current();
		keys.forEach( ( key ) => {
			if ( ! activated.has( key ) ) {
				return;
			}
			const descriptor = byKey.get( key );
			if (
				! descriptor ||
				! fieldIsConditionVisible( form, descriptor, canonicalState )
			) {
				errors.delete( key );
				return;
			}
			const messages = evaluate( descriptor, values, operationContext );
			if ( messages.length > 0 ) {
				errors.set( key, messages );
			} else {
				errors.delete( key );
			}
		} );
		renderFields();
		renderSummary();
	};

	const state = {
		descriptors,
		reverseDependencies,
		errors,
		activated,
		validateScope,
		replaceErrors,
		errorObject,
		renderFields,
		renderSummary,
		rebind: ( scope ) => scopeFieldErrorIds( form, scope ),
		reset: () => {
			errors.clear();
			activated.clear();
			summaryMessage = '';
		},
	};
	validationStates.set( form, state );

	form.addEventListener( 'input', ( event ) => {
		const key = normalizedControlName( event.target );
		if ( byKey.has( key ) ) {
			revalidateActivated( key );
		}
	} );
	form.addEventListener( 'change', ( event ) => {
		const key = normalizedControlName( event.target );
		if ( byKey.has( key ) ) {
			revalidateActivated( key );
		}
	} );
	canonicalState?.onVisibilityChange( () => {
		Array.from( activated ).forEach( ( key ) => {
			const descriptor = byKey.get( key );
			if (
				descriptor &&
				! fieldIsConditionVisible( form, descriptor, canonicalState )
			) {
				errors.delete( key );
			}
		} );
		renderFields();
		renderSummary();
	} );

	return state;
};

export const collectClientErrors = ( scope, validationState = null ) => {
	const form = scope?.matches?.( '[data-pwforms-form]' )
		? scope
		: scope?.closest?.( '[data-pwforms-form]' );
	if ( ! form ) {
		return Object.create( null );
	}
	return ( validationState || bindValidationState( form ) ).validateScope(
		scope
	);
};

export const fieldErrorTarget = ( form, pages, fieldErrors ) => {
	const errorKeys = new Set( Object.keys( normalizedErrors( fieldErrors ) ) );
	if ( errorKeys.size === 0 ) {
		return null;
	}

	for ( const control of form.querySelectorAll(
		'input[name], select[name], textarea[name]'
	) ) {
		if ( ! errorKeys.has( normalizedControlName( control ) ) ) {
			continue;
		}
		const page = control.closest( '.pwforms-page' );
		if ( page && pages.includes( page ) ) {
			return { control, page };
		}
	}

	return null;
};

// Apply a rejected apiFetch error to the form: per-field 400 errors when a
// `field_errors` map is present, otherwise a generic message. Returns nothing.
const applyApiError = ( form, error, validationState = null ) => {
	const fieldErrors = error?.data?.field_errors;
	if (
		fieldErrors &&
		typeof fieldErrors === 'object' &&
		Object.keys( fieldErrors ).length > 0
	) {
		reportFormErrors( form, fieldErrors, error?.message, validationState );
		return;
	}

	reportStatusError(
		form,
		error?.message ||
			__( 'The form could not be submitted.', 'presswow-forms' )
	);
};

// Resolve a confirmation object from a complete/legacy response, honouring the
// back-compat top-level `redirect_url`. A non-empty URL redirects; an empty URL
// completes through the inline terminal transition.
const confirmationFrom = ( response ) =>
	response?.confirmation || {
		redirect_url: response?.redirect_url || '',
	};

// Single-page (or un-paged) submit: one combined request to the legacy
// /submissions endpoint, which internally creates + completes in one shot (no
// lingering draft). Behaviour — spam handling, confirmation, errors — is
// identical to before Phase 2.
const submitSinglePage = async (
	form,
	formulaState = null,
	validationState = null,
	automatic = false
) => {
	if ( form.dataset.pwformsPending === 'true' ) {
		return;
	}
	clearFieldErrors( form );
	clearFormMessages( form );
	const sensitive = sensitiveValuesControllerFor( form );
	sensitive?.capturePage();

	const clientErrors = collectClientErrors( form, validationState );
	if ( Object.keys( clientErrors ).length > 0 ) {
		reportFormErrors( form, clientErrors, '', validationState );
		return;
	}

	setPending( form, true );

	try {
		const touchedFields = formulaState?.touchedFields() || [];
		const response = await apiFetch( {
			path: REST_PATH,
			method: 'POST',
			data: {
				form_id: parseInt( form.dataset.formId || '0', 10 ),
				attempt_id: attemptIdFor( form ),
				...renderGeneration( form ),
				values: serializeForm( form ),
				sensitive_values: sensitive?.sensitiveValuesForRoute() || {},
				...( formulaState ? { touched_fields: touchedFields } : {} ),
				source_url: window.location.href,
				// WX-3: name the embed placement so the server resolves trusted
				// per-embed overrides. Override VALUES are never sent.
				...embedIdentifiers( form ),
			},
		} );

		rotateAttemptId( form );
		showConfirmation( form, {
			...confirmationFrom( response ),
			...( automatic ? { automatic: true } : {} ),
		} );
	} catch ( error ) {
		applyApiError( form, error, validationState );
		// Re-enable submission only on failure; success hides/disables the form.
		setPending( form, false );
	}
};

// Reveal exactly one `.pwforms-page` (by index), hiding the others. Pages render
// VISIBLE server-side (JS-off shows page 0 content), so on first init we hide
// every page except the active one.
export const showPage = ( pages, index, serverAuthorized = false ) => {
	pages.forEach( ( page, i ) => {
		const authored = Number.parseInt(
			page.dataset.pageIndex || `${ i }`,
			10
		);
		page.dataset.pwformsNavActive = authored === index ? 'true' : 'false';
		if ( authored === index && serverAuthorized ) {
			page.dataset.pwformsServerVisible = 'true';
		} else {
			delete page.dataset.pwformsServerVisible;
		}
		syncPageVisibility( page );
	} );
};

export const focusRevealedPage = ( page ) => {
	if ( ! page ) {
		return null;
	}

	const heading = Array.from(
		page.querySelectorAll( 'h1, h2, h3, h4, h5, h6' )
	).find(
		( candidate ) =>
			candidate.textContent.trim() ||
			candidate.getAttribute( 'aria-label' )?.trim() ||
			candidate.getAttribute( 'aria-labelledby' )?.trim()
	);
	const target =
		heading ||
		page.querySelector(
			'input:not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled]), [href], [tabindex]:not([tabindex="-1"])'
		);

	if ( ! target ) {
		return null;
	}
	if ( heading && ! heading.hasAttribute( 'tabindex' ) ) {
		heading.setAttribute( 'tabindex', '-1' );
	}
	target.focus();
	return target;
};

export const focusFirstControl = ( page ) => {
	if ( ! page ) {
		return null;
	}

	const target = page.querySelector(
		'input:not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled]), [href], [tabindex]:not([tabindex="-1"])'
	);
	target?.focus();
	return target;
};

const enabledIntentButtons = ( page, action ) =>
	Array.from(
		page?.querySelectorAll?.( `[data-pwforms-action="${ action }"]` ) || []
	).filter(
		( button ) =>
			! button.disabled &&
			! button.hidden &&
			button.getAttribute( 'aria-hidden' ) !== 'true'
	);

/**
 * Classify implicit or explicit form submission against the active route.
 *
 * Browsers may nominate a Submit control from a hidden future page when Enter
 * is pressed in an earlier field. Authored intent on the active page is the
 * authority: one available Next advances a nonterminal route, while completion
 * requires an available Submit on the terminal page.
 *
 * @param {HTMLFormElement}  form        Rendered form.
 * @param {number}           currentPage Active authored page index.
 * @param {HTMLElement|null} submitter   Native SubmitEvent submitter.
 * @param {boolean}          terminal    Whether the server-authorized route ends here.
 * @return {'next'|'complete'|'suppress'} Submit intent.
 */
export const multiPageSubmitIntent = (
	form,
	currentPage,
	submitter = null,
	terminal = false
) => {
	const activePage = Array.from(
		form.querySelectorAll( '.pwforms-page' )
	).find( ( page, fallback ) => {
		const parsed = Number.parseInt(
			page.dataset.pageIndex || `${ fallback }`,
			10
		);
		return parsed === currentPage;
	} );
	if ( ! activePage ) {
		return 'suppress';
	}

	if ( terminal ) {
		const submits = enabledIntentButtons( activePage, 'submit' );
		if ( submits.length !== 1 ) {
			return 'suppress';
		}
		return ! submitter || submits.includes( submitter )
			? 'complete'
			: 'suppress';
	}

	return enabledIntentButtons( activePage, 'next' ).length === 1
		? 'next'
		: 'suppress';
};

// Render a "Step X of N" progress label into the form's message-adjacent
// progress node, creating it once if needed.
const updateProgress = ( form, current, total ) => {
	/* translators: 1: current step number, 2: total steps. */
	const defaultTemplate = __( 'Step %1$d of %2$d', 'presswow-forms' );
	const template = pwformsSettings?.i18n?.stepOf || defaultTemplate;
	if ( total > 0 ) {
		syncActivePageStepLabel( form, current, total, template );
	}
	if ( ! total || total < 2 ) {
		const existing = form.querySelector( '[data-pwforms-progress]' );
		if ( existing ) {
			existing.textContent = '';
			existing.setAttribute( 'hidden', 'hidden' );
		}
		return;
	}
	let node = form.querySelector( '[data-pwforms-progress]' );
	if ( ! node ) {
		node = document.createElement( 'p' );
		node.className = 'pwforms-form__progress';
		node.setAttribute( 'data-pwforms-progress', '' );
		node.setAttribute( 'aria-live', 'polite' );
		const content = form.querySelector( '.pwforms-form__content' );
		if ( content && content.parentNode ) {
			content.parentNode.insertBefore( node, content );
		} else {
			form.insertBefore( node, form.firstChild );
		}
	}
	node.removeAttribute( 'hidden' );
	node.textContent = template
		.replace( '%1$d', current + 1 )
		.replace( '%2$d', total );
};

// Replace a target page's inner content with server-rendered next_page_html and
// copy its data-* attributes, mirroring questionnaire's replacePageContent.
export const replacePageContent = (
	form,
	targetPage,
	html,
	formulaState = null,
	validationState = null,
	sensitiveController = null,
	captureExisting = true
) => {
	if ( captureExisting ) {
		formulaState?.compareAutofill( targetPage );
	}
	const temp = document.createElement( 'div' );
	// next_page_html is trusted server-rendered content from our own REST API
	// (Form_Renderer::render_page, escaped per block renderer) — identical in
	// trust to the initial page WordPress rendered server-side. This mirrors the
	// questionnaire reference's replacePageContent injection.
	temp.innerHTML = html;
	const fresh = temp.querySelector( '.pwforms-page' );
	if ( ! fresh ) {
		return;
	}
	const navigationActive = targetPage.dataset.pwformsNavActive;
	targetPage.innerHTML = fresh.innerHTML;
	Array.from( targetPage.attributes ).forEach( ( attr ) => {
		if (
			attr.name.startsWith( 'data-' ) &&
			attr.name !== 'data-pwforms-nav-active' &&
			! fresh.hasAttribute( attr.name )
		) {
			targetPage.removeAttribute( attr.name );
		}
	} );
	Array.from( fresh.attributes ).forEach( ( attr ) => {
		if ( attr.name.startsWith( 'data-' ) ) {
			targetPage.setAttribute( attr.name, attr.value );
		}
	} );
	if ( navigationActive ) {
		targetPage.dataset.pwformsNavActive = navigationActive;
	}
	synchronizeReplacementPageSemantics( form, targetPage, fresh );
	syncPageVisibility( targetPage );
	scopeFieldErrorIds( form, targetPage );
	bindStructuredTextFields( targetPage );
	formulaState?.rebind( targetPage );
	validationState?.rebind( targetPage );
	sensitiveController?.rebind( targetPage );
};

// Multi-page controller: server-driven navigation. The server decides the next
// page; the client only sends page_index + values + renders returned HTML. Back
// navigation is DOM-only (no server round-trip), mirroring questionnaire.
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
	const pageIndex = ( page, fallback = 0 ) => {
		const parsed = Number.parseInt( page?.dataset?.pageIndex || '', 10 );
		return Number.isInteger( parsed ) ? parsed : fallback;
	};
	const pageForIndex = ( index ) =>
		pages.find(
			( page, fallback ) => pageIndex( page, fallback ) === index
		);
	const clientVisibleIndexes = () =>
		formulaState?.visiblePageIndexes?.() ||
		pages.map( ( page, fallback ) => pageIndex( page, fallback ) );
	const authoredIndexes = pages.map( ( page, fallback ) =>
		pageIndex( page, fallback )
	);
	const initialVisible = clientVisibleIndexes();
	const state = {
		responseId: null,
		token: null,
		currentPage: initialVisible[ 0 ] ?? 0,
		visibleIndexes: initialVisible,
		pageCount: initialVisible.length,
		history: [],
		pending: false,
		terminal: false,
	};
	const hydratedPages = new Set( [ state.currentPage ] );
	const invalidatedPages = new Set();
	const formulaHistory = createFormulaHistoryPruner();
	const completionKey = completionHistoryKey( form );
	completionHistory.register( completionKey, () => {
		state.responseId = null;
		state.token = null;
		state.pending = false;
		terminalizeRedirectCompletion( form );
	} );
	const syncActions = () => {
		if ( form.classList.contains( 'pwforms-form--submitted' ) ) {
			return;
		}
		syncPaginationActionButtons( form, {
			currentPage: state.currentPage,
			// A locally hidden authored successor remains a possible server route.
			// The server decides whether Next skips to it, skips beyond it, or
			// completes. Only the authored final page is statically terminal.
			route: authoredIndexes,
			history: state.history,
			pending: state.pending,
			terminal: state.terminal,
		} );
	};

	showPage( pages, state.currentPage );
	sensitive.setNavigation( [], state.currentPage );
	sensitive.applyAuthoritativeRoute(
		[ state.currentPage ],
		state.visibleIndexes
	);
	updateProgress( form, 0, state.pageCount );
	syncActions();

	const progress = () => {
		const ordinal = Math.max(
			0,
			state.visibleIndexes.indexOf( state.currentPage )
		);
		updateProgress( form, ordinal, state.visibleIndexes.length );
	};

	const applyMultiPageApiError = ( error ) => {
		const target = fieldErrorTarget(
			form,
			pages,
			error?.data?.field_errors
		);
		let recoveredControl = null;

		if ( target ) {
			const targetIndex = pageIndex(
				target.page,
				pages.indexOf( target.page )
			);
			if ( targetIndex !== state.currentPage ) {
				const visitedRoute = [ ...state.history, state.currentPage ];
				const targetPosition = visitedRoute.lastIndexOf( targetIndex );
				state.history =
					targetPosition >= 0
						? visitedRoute.slice( 0, targetPosition )
						: [];
				showPage( pages, targetIndex, true );
				state.currentPage = targetIndex;
				state.terminal = false;
				sensitive.setNavigation( state.history, targetIndex );
				progress();
				syncActions();
				recoveredControl = target.control;
			}
		}

		applyApiError( form, error, validationState );
		recoveredControl?.focus();
	};

	const invalidateRemovedPages = ( nextVisible ) => {
		state.visibleIndexes.forEach( ( index ) => {
			if ( ! nextVisible.includes( index ) ) {
				invalidatedPages.add( index );
			}
		} );
		formulaState?.prunePages( invalidatedPages );
	};
	const invalidateAbandonedFormulaPages = () => {
		const abandonedPages = formulaHistory.commit();
		abandonedPages.forEach( ( index ) => invalidatedPages.add( index ) );
		formulaState?.prunePages( abandonedPages );
	};

	formulaState?.onVisibilityChange( () => {
		const nextVisible = clientVisibleIndexes();
		invalidateRemovedPages( nextVisible );
		state.visibleIndexes = nextVisible;
		state.pageCount = state.visibleIndexes.length;
		state.history = state.history.filter( ( index ) =>
			state.visibleIndexes.includes( index )
		);
		sensitive.applyAuthoritativeRoute(
			[ ...state.history, state.currentPage ],
			state.visibleIndexes
		);
		state.terminal =
			state.terminal &&
			state.visibleIndexes[ state.visibleIndexes.length - 1 ] ===
				state.currentPage;
		progress();
		syncActions();
	} );

	const formId = () => parseInt( form.dataset.formId || '0', 10 );

	const headers = () =>
		state.token ? { [ TOKEN_HEADER ]: state.token } : {};

	const applyResponseState = ( result ) => {
		if ( Array.isArray( result?.visible_page_indexes ) ) {
			const nextVisible = result.visible_page_indexes.slice();
			invalidateRemovedPages( nextVisible );
			state.visibleIndexes = nextVisible;
			state.pageCount = state.visibleIndexes.length;
		}
		if ( Array.isArray( result?.page_history ) ) {
			state.history = result.page_history.slice();
		}
		const authoritativeHistory = Array.isArray( result?.page_history )
			? result.page_history
			: [ ...state.history, state.currentPage ];
		sensitive.applyAuthoritativeRoute(
			authoritativeHistory,
			state.visibleIndexes
		);
	};

	const ensureDraft = async () => {
		if ( state.responseId ) {
			return true;
		}
		const created = await apiFetch( {
			path: RESPONSES_PATH,
			method: 'POST',
			data: {
				form_id: formId(),
				attempt_id: attemptIdFor( form ),
				...renderGeneration( form ),
				source_url: window.location.href,
				// WX-3: the override is resolved + frozen on the draft at CREATE
				// from trusted content; PATCH/complete are token-bound and never
				// re-read these. Override values are never sent.
				...embedIdentifiers( form ),
			},
		} );
		state.responseId = created.response_id;
		state.token = created.token;
		if ( created.page_count ) {
			state.pageCount = created.page_count;
		}
		if ( Array.isArray( created.visible_page_indexes ) ) {
			state.visibleIndexes = created.visible_page_indexes;
			state.pageCount = state.visibleIndexes.length;
			sensitive.applyAuthoritativeRoute(
				[ state.currentPage ],
				state.visibleIndexes
			);
		}
		return true;
	};

	const savePage = async () => {
		const page = pageForIndex( state.currentPage );
		sensitive.setNavigation( state.history, state.currentPage );
		sensitive.capturePage();
		return apiFetch( {
			path: `${ RESPONSES_PATH }/${ state.responseId }`,
			method: 'PATCH',
			headers: headers(),
			data: {
				page_index: state.currentPage,
				values: serializeForm( page ),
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

	const complete = async () => {
		sensitive.setNavigation( state.history, state.currentPage );
		const result = await apiFetch( {
			path: `${ RESPONSES_PATH }/${ state.responseId }/complete`,
			method: 'POST',
			headers: headers(),
			data: {
				sensitive_values: sensitive.sensitiveValuesForRoute(),
			},
		} );
		rotateAttemptId( form );
		showConfirmation( form, confirmationFrom( result ), {
			beforeRedirect: () => {
				const rollbackHistory =
					completionHistory.markCompleted( completionKey );
				return () => {
					if ( rollbackHistory() ) {
						restoreRedirectCompletion( form );
					}
				};
			},
		} );
	};

	const goNext = async ( activator = null ) => {
		if ( state.pending ) {
			return;
		}
		clearFieldErrors( form );
		clearFormMessages( form );

		const page = pageForIndex( state.currentPage );
		sensitive.setNavigation( state.history, state.currentPage );
		sensitive.capturePage();
		const clientErrors = collectClientErrors( page, validationState );
		if ( Object.keys( clientErrors ).length > 0 ) {
			reportFormErrors( form, clientErrors, '', validationState );
			return;
		}

		// The context must be captured before setPending disables the activator.
		// eslint-disable-next-line @wordpress/no-unused-vars-before-return
		const focusContext = beginNavigationFocus( form, page, activator );
		let destination = null;
		let failed = false;
		state.pending = true;
		setPending( form, true );

		try {
			if ( ! ( await ensureDraft() ) ) {
				return;
			}

			const result = await savePage();
			applyResponseState( result );
			invalidateAbandonedFormulaPages();

			if ( result.is_last_page ) {
				state.terminal = true;
				progress();
				syncActions();
				return;
			}

			const nextIndex = result.next_page_index;
			const nextPage = pageForIndex( nextIndex );
			if ( ! Array.isArray( result.page_history ) ) {
				state.history = [ ...state.history, state.currentPage ];
			}
			sensitive.setNavigation( state.history, nextIndex );
			const needsHydration =
				! hydratedPages.has( nextIndex ) ||
				invalidatedPages.has( nextIndex );
			if ( result.next_page_html && nextPage && needsHydration ) {
				replacePageContent(
					form,
					nextPage,
					result.next_page_html,
					formulaState,
					validationState,
					sensitive,
					! invalidatedPages.has( nextIndex )
				);
				hydratedPages.add( nextIndex );
				invalidatedPages.delete( nextIndex );
				setPending( form, true );
			}
			showPage( pages, nextIndex, true );
			state.currentPage = nextIndex;
			state.terminal =
				state.visibleIndexes[ state.visibleIndexes.length - 1 ] ===
				nextIndex;
			progress();
			syncActions();
			destination = nextPage;
		} catch ( error ) {
			failed = true;
			applyMultiPageApiError( error );
		} finally {
			state.pending = false;
			setPending( form, false );
			syncActions();
			if ( failed ) {
				restoreNavigationFocus( focusContext );
			} else if ( destination ) {
				focusNavigationDestination( destination );
			}
		}
	};

	// Back: DOM-only, no server call (values already persisted server-side).
	const goPrevious = () => {
		if ( state.pending || state.history.length === 0 ) {
			return;
		}
		clearFieldErrors( form );
		clearFormMessages( form );
		formulaHistory.abandon( state.currentPage );
		const previous = state.history.pop();
		showPage( pages, previous );
		state.currentPage = previous;
		state.terminal = false;
		sensitive.setNavigation( state.history, previous );
		sensitive.rebind( pageForIndex( previous ) );
		progress();
		syncActions();
		focusRevealedPage( pageForIndex( previous ) );
	};

	const submitLast = async () => {
		if ( state.pending || completionHistory.isCompleted( completionKey ) ) {
			return;
		}
		clearFieldErrors( form );
		clearFormMessages( form );

		const page = pageForIndex( state.currentPage );
		sensitive.setNavigation( state.history, state.currentPage );
		sensitive.capturePage();
		const clientErrors = collectClientErrors( page, validationState );
		if ( Object.keys( clientErrors ).length > 0 ) {
			reportFormErrors( form, clientErrors, '', validationState );
			return;
		}

		state.pending = true;
		setPending( form, true );
		try {
			if ( ! ( await ensureDraft() ) ) {
				return;
			}
			const result = await savePage();
			applyResponseState( result );
			await complete();
		} catch ( error ) {
			applyMultiPageApiError( error );
		} finally {
			state.pending = false;
			setPending( form, false );
			syncActions();
		}
	};

	// Bind authored buttons by data-pwforms-action. The buttons are server-
	// rendered pwforms/button blocks; the controller only wires their clicks.
	form.addEventListener( 'click', async ( event ) => {
		const button = event.target.closest( '[data-pwforms-action]' );
		if ( ! button || ! form.contains( button ) ) {
			return;
		}
		if ( button.disabled ) {
			event.preventDefault();
			return;
		}
		const action = button.getAttribute( 'data-pwforms-action' );
		if ( action === 'next' ) {
			event.preventDefault();
			goNext( button );
		} else if ( action === 'previous' ) {
			event.preventDefault();
			goPrevious();
		} else if ( action === 'reset' ) {
			event.preventDefault();
			if ( state.pending ) {
				return;
			}
			const focusBeforeReset = consumeResetPointerFocus( button, event );
			if ( ! confirmReset() ) {
				restoreResetPointerFocus( focusBeforeReset );
				return;
			}

			state.pending = true;
			setPending( form, true );
			syncActions();
			try {
				await abandonResponseDraft( {
					responseId: state.responseId,
					token: state.token,
				} );

				// Local state is cleared only after the server proves the persisted
				// draft was erased. A subsequent Next must create a new draft/token.
				state.responseId = null;
				state.token = null;
				rotateAttemptId( form );
				state.pending = false;
				setPending( form, false );
				resetForm( form, () => {
					formulaState?.reset();
					validationState?.reset();
					state.visibleIndexes = clientVisibleIndexes();
					state.currentPage = state.visibleIndexes[ 0 ] ?? 0;
					state.history = [];
					state.terminal = false;
					invalidatedPages.clear();
					hydratedPages.clear();
					hydratedPages.add( state.currentPage );
					sensitive.setNavigation( [], state.currentPage );
					showPage( pages, state.currentPage );
					progress();
					syncActions();
					focusFirstControl( pageForIndex( state.currentPage ) );
				} );
			} catch ( error ) {
				applyApiError( form, error, validationState );
			} finally {
				state.pending = false;
				setPending( form, false );
				syncActions();
			}
		}
	} );

	// A submit (last-page) button is rendered type="submit"; intercept the form
	// submit so the last page persists then completes.
	form.addEventListener( 'submit', ( event ) => {
		event.preventDefault();
		const intent = multiPageSubmitIntent(
			form,
			state.currentPage,
			event.submitter || null,
			state.terminal
		);
		if ( intent === 'next' ) {
			goNext();
		} else if ( intent === 'complete' ) {
			submitLast();
		}
	} );

	// Handle Enter in text-like inputs directly because disabled hidden-page
	// submit buttons prevent Chromium from emitting a synthetic submit event.
	form.addEventListener( 'keydown', ( event ) => {
		if (
			event.key !== 'Enter' ||
			event.defaultPrevented ||
			event.isComposing ||
			event.altKey ||
			event.ctrlKey ||
			event.metaKey ||
			event.shiftKey
		) {
			return;
		}
		if ( event.target?.tagName !== 'INPUT' ) {
			return;
		}
		const type = String( event.target.type || 'text' ).toLowerCase();
		if ( ENTER_IGNORED_INPUT_TYPES.has( type ) ) {
			return;
		}
		const activePage = pageForIndex( state.currentPage );
		if ( ! activePage || ! activePage.contains( event.target ) ) {
			return;
		}
		event.preventDefault();
		const intent = multiPageSubmitIntent(
			form,
			state.currentPage,
			null,
			state.terminal
		);
		if ( intent === 'next' ) {
			goNext();
		} else if ( intent === 'complete' ) {
			submitLast();
		}
	} );
};

export const bindForm = ( form ) => {
	if ( form.dataset.pwformsBound === 'true' ) {
		return;
	}

	form.dataset.pwformsBound = 'true';
	synchronizeFormPageSemantics( form );
	scopeFieldErrorIds( form );
	bindStructuredTextFields( form );
	const formulaState = bindFormulaState( form );
	const sensitiveController = bindSensitiveValuesController(
		form,
		formulaState?.descriptors || safeFormulaSchema( form )
	);
	form.addEventListener( 'input', ( event ) => {
		sensitiveController.captureControl( event.target );
	} );
	form.addEventListener( 'change', ( event ) => {
		sensitiveController.captureControl( event.target );
	} );
	formulaState?.onVisibilityChange( () => {
		sensitiveController.pruneVisibility();
	} );
	const validationState = bindValidationState(
		form,
		formulaState,
		null,
		sensitiveController
	);
	bindResetPointerFocus( form );

	const pages = Array.from( form.querySelectorAll( '.pwforms-page' ) );
	const visiblePages =
		formulaState?.visiblePageIndexes?.() ||
		pages.map( ( page, index ) =>
			Number.parseInt( page.dataset.pageIndex || `${ index }`, 10 )
		);
	sensitiveController.setNavigation( [], visiblePages[ 0 ] ?? 0 );

	if ( pages.length > 0 && visiblePages.length === 0 ) {
		if ( form.dataset.pwformsAutoSubmitted !== 'true' ) {
			form.dataset.pwformsAutoSubmitted = 'true';
			void submitSinglePage( form, formulaState, validationState, true );
		}
		return;
	}

	// Zero or one page → single-page fast path (behaviour identical to before).
	if ( pages.length > 1 ) {
		bindMultiPageForm(
			form,
			pages,
			formulaState,
			validationState,
			sensitiveController
		);
		return;
	}

	syncPaginationActionButtons( form, {
		currentPage: visiblePages[ 0 ] ?? 0,
		route: visiblePages,
		history: [],
	} );

	form.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( '[data-pwforms-action="reset"]' );
		if ( ! button || ! form.contains( button ) ) {
			return;
		}
		event.preventDefault();
		if ( form.dataset.pwformsPending === 'true' ) {
			return;
		}
		const focusBeforeReset = consumeResetPointerFocus( button, event );
		if ( ! confirmReset() ) {
			restoreResetPointerFocus( focusBeforeReset );
			return;
		}
		rotateAttemptId( form );
		resetForm( form, () => {
			formulaState?.reset();
			validationState.reset();
			focusFirstControl(
				pages[ 0 ] ||
					form.querySelector( '.pwforms-form__content' ) ||
					form
			);
		} );
	} );

	form.addEventListener( 'submit', async ( event ) => {
		event.preventDefault();
		await submitSinglePage( form, formulaState, validationState );
	} );
};

const bindFormsWithin = ( root ) => {
	if ( root.matches?.( '[data-pwforms-form]' ) ) {
		bindForm( root );
	}
	root.querySelectorAll( '[data-pwforms-form]' ).forEach( bindForm );
};

let formsObserver;

export const init = () => {
	bindFormsWithin( document );
	if ( formsObserver ) {
		return;
	}

	// Templates are inert until a popup or another content loader inserts them.
	formsObserver = new window.MutationObserver( ( mutations ) => {
		mutations.forEach( ( mutation ) => {
			mutation.addedNodes.forEach( ( node ) => {
				if (
					node.nodeType === window.Node.ELEMENT_NODE &&
					node.isConnected
				) {
					bindFormsWithin( node );
				}
			} );
		} );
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
