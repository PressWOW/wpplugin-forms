/**
 * DOM control lookup, value read/write, event hub, graph traversal, and serialization.
 *
 * @package
 */

import { renderGeneration } from './render-generation';
import {
	formatStructuredValue,
	isStructuredControl,
	normalizeStructuredValue,
} from './structured-text';
import { attemptIdFor } from './submission-attempt';

export const CONTROL_SELECTOR = 'input[name], select[name], textarea[name]';
export const ACTION_BUTTON_SELECTOR =
	'button[type="submit"], button[type="reset"], button[data-pwforms-action]';
const SKIPPED_TYPES = new Set( [
	'submit',
	'button',
	'reset',
	'image',
	'password',
] );

const formEventHub = new WeakMap();

export const onFormEvent = ( form, types, handler ) => {
	const map = formEventHub.get( form ) || new Map();
	formEventHub.set( form, map );
	for ( const type of Array.isArray( types ) ? types : [ types ] ) {
		let set = map.get( type );
		if ( ! set ) {
			set = new Set();
			map.set( type, set );
			form.addEventListener( type, ( e ) =>
				set.forEach( ( fn ) => fn( e ) )
			);
		}
		set.add( handler );
	}
};

export const normalizedControlName = ( el ) => {
	const name = el?.getAttribute?.( 'name' ) || '';
	return name.endsWith( '[]' ) ? name.slice( 0, -2 ) : name;
};

export const indexControlsByKey = (
	scope,
	allowedKeys = null,
	target = new Map()
) => {
	target.clear();
	for ( const c of scope?.querySelectorAll?.( CONTROL_SELECTOR ) || [] ) {
		const key = normalizedControlName( c );
		if ( key && ( ! allowedKeys || allowedKeys.has( key ) ) ) {
			const list = target.get( key ) || [];
			if ( list.length === 0 ) {
				target.set( key, list );
			}
			list.push( c );
		}
	}
	return target;
};

export const controlsForField = ( scope, key ) =>
	Array.from( scope?.querySelectorAll?.( CONTROL_SELECTOR ) || [] ).filter(
		( c ) => normalizedControlName( c ) === key
	);

export const valuesEqual = ( a, b ) =>
	Array.isArray( a ) && Array.isArray( b )
		? a.length === b.length && a.every( ( v, i ) => v === b[ i ] )
		: a === b;

export const pageIndexOf = ( page, fallback = 0 ) => {
	const n = Number.parseInt( page?.dataset?.pageIndex || '', 10 );
	return Number.isInteger( n ) ? n : fallback;
};

export const formatStepLabel = ( tpl, current, total ) =>
	tpl.replace( '%1$d', current + 1 ).replace( '%2$d', total );

export const meaningfulHeading = ( scope, skipHidden = false ) => {
	for ( const h of scope?.querySelectorAll?.( 'h1,h2,h3,h4,h5,h6' ) || [] ) {
		if (
			( ! skipHidden ||
				! h.closest?.( '[hidden],[aria-hidden="true"]' ) ) &&
			( h.textContent.trim() ||
				h.getAttribute( 'aria-label' )?.trim() ||
				h.getAttribute( 'aria-labelledby' )?.trim() )
		) {
			return h;
		}
	}
	return null;
};

export const addGraphEdge = ( map, from, to ) => {
	const set = map.get( from ) || new Set();
	if ( set.size === 0 ) {
		map.set( from, set );
	}
	set.add( to );
};

export const collectDependents = ( adjacency, seeds, target = new Set() ) => {
	const queue = [ ...seeds ];
	queue.forEach( ( k ) => target.add( k ) );
	for ( let i = 0; i < queue.length; i += 1 ) {
		adjacency.get( queue[ i ] )?.forEach( ( dep ) => {
			if ( ! target.has( dep ) ) {
				target.add( dep );
				queue.push( dep );
			}
		} );
	}
	return target;
};

export const safeJsonScript = ( form, selector, fallback ) => {
	const text = form?.querySelector?.( selector )?.textContent;
	if ( ! text ) {
		return fallback;
	}
	try {
		const parsed = JSON.parse( text );
		if ( Array.isArray( fallback ) ) {
			return Array.isArray( parsed ) ? parsed : fallback;
		}
		return parsed && typeof parsed === 'object' && ! Array.isArray( parsed )
			? parsed
			: fallback;
	} catch {
		return fallback;
	}
};

export const readControlValue = ( controls, d = {}, useDefaults = false ) => {
	if ( controls.length === 0 || d.inputType === 'password' ) {
		return '';
	}
	const first = controls[ 0 ];
	const type = ( first.getAttribute( 'type' ) || '' ).toLowerCase();
	const k = useDefaults ? 'defaultChecked' : 'checked';
	if ( type === 'radio' ) {
		return controls.find( ( c ) => c[ k ] )?.value || '';
	}
	if ( type === 'checkbox' ) {
		const vals = controls.filter( ( c ) => c[ k ] ).map( ( c ) => c.value );
		return d.type === 'multiple-checkboxes' ? vals : vals.join( ', ' );
	}
	if ( useDefaults ) {
		if ( first.tagName !== 'SELECT' ) {
			return first.defaultValue || '';
		}
		if ( first.dataset.pwformsEmptyBaseline === 'true' ) {
			return '';
		}
		const opts = Array.from( first.options );
		return (
			opts.find( ( o ) => o.defaultSelected )?.value ||
			opts.find(
				( o ) => ! o.disabled && ! o.closest( 'optgroup[disabled]' )
			)?.value ||
			''
		);
	}
	return isStructuredControl( first )
		? normalizeStructuredValue( first )
		: first.value || '';
};

export const calculatedValue = ( d, result ) => {
	const v = String( result ?? '' );
	if ( d.type !== 'radio-buttons' && d.type !== 'dropdown' ) {
		return v;
	}
	const opts = Array.isArray( d.options ) ? d.options : [];
	const match =
		opts.find( ( o ) => String( o?.value ?? '' ) === v ) ||
		opts.find( ( o ) => String( o?.label ?? '' ) === v );
	return match ? String( match.value ?? '' ) : '';
};

export const authoredFieldValue = ( d ) => {
	if ( d.inputType === 'password' ) {
		return '';
	}
	if ( d.type === 'single-checkbox' ) {
		return d.defaultChecked ? String( d.value ?? '' ) : '';
	}
	if ( d.type === 'multiple-checkboxes' ) {
		return ( Array.isArray( d.options ) ? d.options : [] )
			.filter( ( o ) => o?.defaultChecked )
			.map( ( o ) => String( o.value ?? '' ) );
	}
	return String( d.defaultValue ?? '' );
};

export const writeControlValue = ( form, d, value, indexed = null ) => {
	const controls = indexed || controlsForField( form, d.key );
	if ( controls.length === 0 ) {
		return;
	}
	if ( d.type === 'radio-buttons' ) {
		let matched = false;
		controls.forEach( ( c ) => {
			c.checked = ! matched && c.value === value;
			matched = matched || c.checked;
		} );
		return;
	}
	if ( d.type === 'dropdown' ) {
		const select = controls[ 0 ];
		const idx = Array.from( select.options ).findIndex(
			( o ) => o.value === value
		);
		select.selectedIndex = idx;
		if ( d.calculated && idx === -1 ) {
			select.dataset.pwformsEmptyBaseline = 'true';
		} else {
			delete select.dataset.pwformsEmptyBaseline;
		}
		return;
	}
	if ( d.type === 'multiple-checkboxes' ) {
		const set = new Set(
			Array.isArray( value ) ? value.map( String ) : []
		);
		controls.forEach( ( c ) => {
			c.checked = set.has( c.value );
		} );
		return;
	}
	controls[ 0 ].value = isStructuredControl( controls[ 0 ] )
		? formatStructuredValue( controls[ 0 ], value )
		: value;
};

export const normalizeEmptySelections = ( scope ) => {
	const selects = new Set();
	for ( const opt of scope.querySelectorAll(
		'option[data-pwforms-empty-selection]'
	) ) {
		if ( opt.parentElement?.tagName === 'SELECT' ) {
			selects.add( opt.parentElement );
			opt.parentElement.dataset.pwformsEmptyBaseline = 'true';
		}
		opt.remove();
	}
	selects.forEach( ( select ) => {
		if (
			! Array.from( select.options ).some( ( o ) => o.defaultSelected )
		) {
			select.selectedIndex = -1;
		}
	} );
};

export const serializeForm = ( scope ) => {
	const values = Object.create( null );
	for ( const c of scope.querySelectorAll( CONTROL_SELECTOR ) ) {
		const rawKey = c.getAttribute( 'name' );
		const type = ( c.getAttribute( 'type' ) || '' ).toLowerCase();
		if (
			! rawKey ||
			c.disabled ||
			c.closest?.( 'fieldset[disabled]' ) ||
			SKIPPED_TYPES.has( type ) ||
			( ( type === 'checkbox' || type === 'radio' ) && ! c.checked ) ||
			( c.tagName === 'SELECT' && c.selectedIndex === -1 )
		) {
			continue;
		}
		const isArray = rawKey.endsWith( '[]' );
		const key = isArray ? rawKey.slice( 0, -2 ) : rawKey;
		const val = isStructuredControl( c )
			? normalizeStructuredValue( c, c.value )
			: c.value;
		if ( isArray ) {
			( values[ key ] ||= [] ).push( val );
		} else {
			values[ key ] = val;
		}
	}
	return values;
};

export const embedIdentifiers = ( form ) => {
	const sourceId = parseInt( form.dataset.pwformsSourceId || '0', 10 );
	const embedId = form.dataset.pwformsEmbedId || '';
	return {
		...( sourceId > 0 ? { source_id: sourceId } : {} ),
		...( embedId !== '' ? { embed_id: embedId } : {} ),
	};
};

export const submissionMeta = ( form ) => ( {
	form_id: parseInt( form.dataset.formId || '0', 10 ),
	attempt_id: attemptIdFor( form ),
	...renderGeneration( form ),
	source_url: window.location.href,
	...embedIdentifiers( form ),
} );
