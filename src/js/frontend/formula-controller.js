/**
 * Frontend calculated-default and conditional-visibility state controller.
 *
 * @package
 */

import { createFormulaRuntime } from '../formulas/formula-engine';
import { createFormulaVariables } from '../formulas/formula-variables';
import * as dom from './dom-controls';
import {
	getPendingControlDisabled,
	registerFormController,
} from './messages-errors';
import {
	clearServerPageVisibility,
	createVisibilityState,
	hiddenFieldValue,
	safeVisibilitySchema,
} from './visibility';

const formulaStates = new WeakMap();
const liveStates = new Set();
let pageshowBound = false;

export const safeFormulaSchema = ( form ) =>
	dom.safeJsonScript( form, 'script[data-pwforms-schema]', [] );

const registerLiveState = ( state ) => {
	for ( const ref of liveStates ) {
		const live = ref.deref();
		if ( ! live || ! live.form.isConnected ) {
			liveStates.delete( ref );
		}
	}
	liveStates.add( new WeakRef( state ) );
	if ( pageshowBound ) {
		return;
	}
	pageshowBound = true;
	window.addEventListener( 'pageshow', () => {
		for ( const ref of liveStates ) {
			const live = ref.deref();
			if ( ! live || ! live.form.isConnected ) {
				liveStates.delete( ref );
				continue;
			}
			setTimeout( () => {
				if ( live.form.isConnected ) {
					live.compareAutofill();
				}
			}, 0 );
		}
	} );
};

const normalizeDescriptors = ( schema ) =>
	schema
		.filter( ( f ) => f && typeof f.key === 'string' )
		.map( ( f, i ) => ( {
			...f,
			position: Number.isInteger( f.position ) ? f.position : i,
			page: Number.isInteger( f.page ) ? f.page : 0,
			dependencies: Array.isArray( f.dependencies )
				? f.dependencies.filter( ( d ) => typeof d === 'string' )
				: [],
			calculated: f.calculated === true,
		} ) )
		.sort( ( a, b ) => a.position - b.position );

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

	const runtime = createFormulaRuntime();
	const hasVisibility = visibilitySchema.length > 0;
	const descriptors = normalizeDescriptors( schema );
	const byKey = new Map();
	const formulaDependents = new Map();
	for ( const d of descriptors ) {
		byKey.set( d.key, d );
		if ( d.calculated ) {
			d.dependencies.forEach( ( dep ) =>
				dom.addGraphEdge( formulaDependents, dep, d.key )
			);
		}
	}

	const controlsByKey = new Map();
	const indexControls = () =>
		dom.indexControlsByKey( form, byKey, controlsByKey );
	const controlsOf = ( d, scope = form ) =>
		scope === form
			? controlsByKey.get( d.key ) || []
			: dom.controlsForField( scope, d.key );
	indexControls();

	const values = new Map();
	const expressionValues = new Map();
	const fieldVisibility = new Map();
	const generated = new Map();
	const touched = new Set();
	const pendingRebind = new Set();
	const rebindTokens = new Map();
	const visibilityListeners = new Set();
	const seen = new Set();
	const visibility = createVisibilityState(
		form,
		visibilitySchema,
		( c ) => getPendingControlDisabled( form, c ),
		runtime
	);

	for ( const d of descriptors ) {
		const controls = controlsOf( d );
		if ( controls.length > 0 ) {
			seen.add( d.key );
		}
		const current =
			controls.length > 0
				? dom.readControlValue( controls, d )
				: dom.authoredFieldValue( d );
		values.set( d.key, current );
		if ( d.calculated ) {
			const init = dom.calculatedValue( d, d.defaultValue ?? '' );
			generated.set( d.key, init );
			if ( ! d.referenceError && ! dom.valuesEqual( current, init ) ) {
				touched.add( d.key );
			}
		}
	}

	const calculate = ( d ) => {
		let next = '';
		if ( ! d.referenceError ) {
			const res = runtime.resolveTemplate(
				String( d.authoredDefault ?? '' ),
				createFormulaVariables(
					descriptors,
					expressionValues,
					d.position
				)
			);
			next = dom.calculatedValue( d, res.success ? res.value : '' );
		}
		generated.set( d.key, next );
		values.set( d.key, next );
		dom.writeControlValue( form, d, next, controlsOf( d ) );
	};

	const updateExpr = ( d ) => {
		const vis = hasVisibility
			? visibility.fieldIsVisible(
					controlsOf( d ),
					fieldVisibility.get( d.key ) ?? true
				)
			: true;
		const changed =
			fieldVisibility.has( d.key ) &&
			fieldVisibility.get( d.key ) !== vis;
		fieldVisibility.set( d.key, vis );
		expressionValues.set(
			d.key,
			vis
				? ( values.get( d.key ) ?? dom.authoredFieldValue( d ) )
				: hiddenFieldValue( d )
		);
		return changed;
	};

	const evaluatePass = ( recalculate = false, skip = new Set() ) => {
		visibility.beginPass();
		expressionValues.clear();
		const fieldsChanged = new Set();
		for ( let i = 0; i < descriptors.length; i += 1 ) {
			const d = descriptors[ i ];
			visibility.evaluateBoundary( i, descriptors, expressionValues );
			if (
				recalculate &&
				d.calculated &&
				! touched.has( d.key ) &&
				! skip.has( d.key )
			) {
				calculate( d );
			}
			if ( updateExpr( d ) ) {
				fieldsChanged.add( d.key );
			}
		}
		for (
			let b = descriptors.length;
			b <= visibility.maximumBoundary;
			b += 1
		) {
			visibility.evaluateBoundary( b, descriptors, expressionValues );
		}
		visibility.syncDisabledControls();
		return { changed: visibility.hasChanged(), fieldsChanged };
	};

	const recalculateAll = ( skip = new Set() ) => {
		const { changed } = evaluatePass( true, skip );
		if ( changed ) {
			visibilityListeners.forEach( ( fn ) => fn() );
		}
		return changed;
	};

	const recalculateDescendants = ( sourceKeys, skip = new Set() ) => {
		const seeds =
			Array.isArray( sourceKeys ) || sourceKeys instanceof Set
				? sourceKeys
				: [ sourceKeys ];
		const affected = dom.collectDependents( formulaDependents, seeds );
		const canRecalc = ( d ) =>
			d.calculated &&
			affected.has( d.key ) &&
			! touched.has( d.key ) &&
			! skip.has( d.key );
		if ( ! hasVisibility && ! descriptors.some( canRecalc ) ) {
			return affected;
		}
		expressionValues.clear();
		descriptors.forEach( updateExpr );
		const runAffected = () => {
			for ( const d of descriptors ) {
				if ( canRecalc( d ) ) {
					calculate( d );
					updateExpr( d );
				}
			}
		};
		runAffected();
		if ( ! hasVisibility ) {
			return affected;
		}
		let update = evaluatePass();
		let changed = update.changed;
		for (
			let pass = 0;
			pass < descriptors.length && update.fieldsChanged.size > 0;
			pass += 1
		) {
			dom.collectDependents(
				formulaDependents,
				update.fieldsChanged,
				affected
			);
			runAffected();
			update = evaluatePass();
			changed = update.changed || changed;
		}
		if ( changed ) {
			visibilityListeners.forEach( ( fn ) => fn() );
		}
		return affected;
	};

	const compareAutofill = ( scope = form ) => {
		const changedKeys = new Set();
		for ( const d of descriptors ) {
			if ( pendingRebind.has( d.key ) ) {
				continue;
			}
			const controls = controlsOf( d, scope );
			if ( controls.length === 0 ) {
				continue;
			}
			const actual = dom.readControlValue( controls, d );
			if (
				d.calculated &&
				! dom.valuesEqual( actual, generated.get( d.key ) )
			) {
				touched.add( d.key );
			}
			if (
				( ! d.calculated || touched.has( d.key ) ) &&
				! dom.valuesEqual( actual, values.get( d.key ) )
			) {
				values.set( d.key, actual );
				changedKeys.add( d.key );
			}
		}
		if ( changedKeys.size > 0 ) {
			recalculateDescendants( changedKeys );
		}
	};

	const rebind = ( scope ) => {
		dom.normalizeEmptySelections( scope );
		indexControls();
		visibility.refreshRoots();
		const mounted = [];
		for ( const d of descriptors ) {
			const controls = controlsOf( d, scope );
			if ( controls.length > 0 ) {
				const token = Symbol( d.key );
				pendingRebind.add( d.key );
				rebindTokens.set( d.key, token );
				mounted.push( {
					d,
					controls,
					wasSeen: seen.has( d.key ),
					token,
				} );
			}
		}
		setTimeout( () => {
			const active = mounted.filter(
				( item ) => rebindTokens.get( item.d.key ) === item.token
			);
			const firstTime = new Set();
			const recalcFrom = new Set();
			const restore = [];
			for ( const { d, controls, wasSeen, token } of active ) {
				const actual = dom.readControlValue( controls, d );
				const autofilled = ! dom.valuesEqual(
					actual,
					dom.readControlValue( controls, d, true )
				);
				if ( autofilled || ! wasSeen ) {
					if ( ! dom.valuesEqual( actual, values.get( d.key ) ) ) {
						recalcFrom.add( d.key );
					}
					values.set( d.key, actual );
					if ( autofilled && d.calculated ) {
						touched.add( d.key );
					} else if ( ! autofilled ) {
						firstTime.add( d.key );
						if ( d.calculated ) {
							generated.set( d.key, actual );
						}
					}
				} else if ( ! d.calculated || touched.has( d.key ) ) {
					restore.push( d );
					recalcFrom.add( d.key );
				}
				seen.add( d.key );
				if ( rebindTokens.get( d.key ) === token ) {
					rebindTokens.delete( d.key );
					pendingRebind.delete( d.key );
				}
			}
			restore.forEach( ( d ) =>
				dom.writeControlValue(
					form,
					d,
					values.get( d.key ) ?? '',
					controlsOf( d )
				)
			);
			const affected =
				recalcFrom.size > 0
					? recalculateDescendants( recalcFrom, firstTime )
					: ( recalculateAll(), new Set() );
			for ( const { d, wasSeen } of active ) {
				if (
					wasSeen &&
					d.calculated &&
					! touched.has( d.key ) &&
					! affected.has( d.key )
				) {
					dom.writeControlValue(
						form,
						d,
						generated.get( d.key ) ?? '',
						controlsOf( d )
					);
				}
			}
			setTimeout( () => compareAutofill( scope ), 0 );
		}, 0 );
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
		prunePages: ( pages ) => {
			const invalid = new Set( pages || [] );
			const stores = [
				values,
				generated,
				touched,
				seen,
				pendingRebind,
				rebindTokens,
			];
			for ( const d of descriptors ) {
				if ( invalid.has( d.page ) ) {
					stores.forEach( ( s ) => s.delete( d.key ) );
				}
			}
		},
		reset: () => {
			touched.clear();
			for ( const d of descriptors ) {
				const controls = controlsOf( d );
				const authored = dom.authoredFieldValue( d );
				if ( d.type === 'single-checkbox' ) {
					if ( controls[ 0 ] ) {
						controls[ 0 ].checked = d.defaultChecked === true;
					}
				} else {
					dom.writeControlValue( form, d, authored, controls );
				}
				values.set( d.key, authored );
			}
			recalculateAll();
		},
		compareAutofill,
		recalculate: recalculateAll,
		visibility,
		onVisibilityChange: ( fn ) => {
			visibilityListeners.add( fn );
			return () => visibilityListeners.delete( fn );
		},
		visiblePageIndexes: () =>
			Array.from( form.querySelectorAll( '.pwforms-page' ) )
				.filter(
					( p ) => p.dataset.pwformsConditionVisible !== 'false'
				)
				.map( dom.pageIndexOf ),
		touchedFields: ( page = null ) =>
			descriptors
				.filter(
					( d ) =>
						d.calculated &&
						touched.has( d.key ) &&
						( page === null || d.page === page )
				)
				.map( ( d ) => d.key ),
	};
	formulaStates.set( form, state );
	registerFormController( form, 'formula', state );
	registerLiveState( state );

	dom.normalizeEmptySelections( form );
	recalculateAll();

	dom.onFormEvent( form, [ 'input', 'change' ], ( event ) => {
		if ( ! event.target?.matches?.( dom.CONTROL_SELECTOR ) ) {
			return;
		}
		const key = dom.normalizedControlName( event.target );
		const d = byKey.get( key );
		if ( ! d ) {
			return;
		}
		clearServerPageVisibility( form, d.page );
		const controls = controlsOf( d );
		const next =
			controls.length > 0
				? dom.readControlValue( controls, d )
				: dom.authoredFieldValue( d );
		const newlyTouched = d.calculated && ! touched.has( key );
		if ( newlyTouched ) {
			touched.add( key );
		}
		if ( ! dom.valuesEqual( values.get( key ), next ) || newlyTouched ) {
			values.set( key, next );
			recalculateDescendants( key );
		}
	} );
	dom.onFormEvent( form, 'keydown', ( event ) => {
		if ( event.key !== 'Backspace' && event.key !== 'Delete' ) {
			return;
		}
		const key = dom.normalizedControlName( event.target );
		const d = byKey.get( key );
		if (
			d?.calculated &&
			touched.has( key ) &&
			dom.readControlValue( controlsOf( d ), d ) === ''
		) {
			event.preventDefault();
			touched.delete( key );
			recalculateDescendants( key );
		}
	} );
	setTimeout( () => compareAutofill(), 0 );
	return state;
};
