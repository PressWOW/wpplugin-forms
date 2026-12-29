/**
 * Shared choice-option authoring model for Dropdown, Radio Buttons, and Checkboxes.
 *
 * @package
 */

import { __, sprintf } from '@wordpress/i18n';
import { moveItem } from '../utils';
import {
	diagnoseChoiceOptionValues,
	normalizeChoiceOptionValue,
} from './choice-option-diagnostics';

export { moveItem };

export const createGeneratedChoiceOption = ( options, start = 1 ) => {
	const used = new Set(
		( Array.isArray( options ) ? options : [] ).map( ( o ) =>
			normalizeChoiceOptionValue( o?.value )
		)
	);
	let num = start;
	while ( used.has( `option-${ num }` ) ) {
		num += 1;
	}
	return {
		label: sprintf(
			/* translators: %d: Option number. */
			__( 'Option %d', 'presswow-forms' ),
			num
		),
		value: `option-${ num }`,
		defaultChecked: false,
	};
};

export const getChoiceOptions = ( options, minimum = 1 ) => {
	const current = Array.isArray( options ) ? [ ...options ] : [];
	while ( current.length < minimum ) {
		current.push(
			createGeneratedChoiceOption( current, current.length + 1 )
		);
	}
	return current;
};

export const addChoiceOption = ( options ) => {
	const source = Array.isArray( options ) ? options : [];
	return [ ...source, createGeneratedChoiceOption( source ) ];
};

export const removeChoiceOptionAt = ( options, index, minimum = 1 ) =>
	! Array.isArray( options ) ||
	options.length <= minimum ||
	! Number.isInteger( index ) ||
	index < 0 ||
	index >= options.length
		? options
		: options.filter( ( _o, i ) => i !== index );

export const findChoiceDefaultOption = ( options, defaultValue ) => {
	const target = normalizeChoiceOptionValue( defaultValue );
	if ( ! target || ! Array.isArray( options ) ) {
		return null;
	}
	return (
		options.find(
			( o ) => normalizeChoiceOptionValue( o?.value ) === target
		) || null
	);
};

const isSelectedOption = ( options, index, defaultMode, defaultValue ) =>
	defaultMode === 'option' &&
	index >= 0 &&
	options.findIndex(
		( o ) => String( o.value ?? '' ) === String( defaultValue ?? '' )
	) === index;

export const reconcileChoiceOptionUpdate = (
	options,
	index,
	patch,
	{ defaultMode, defaultValue } = {}
) => {
	const result = {
		options: options.map( ( o, i ) =>
			i === index ? { ...o, ...patch } : o
		),
	};
	if (
		! Object.hasOwn( patch, 'value' ) ||
		! isSelectedOption( options, index, defaultMode, defaultValue )
	) {
		return result;
	}

	const nextValue = String( patch.value ?? '' );
	const normalized = normalizeChoiceOptionValue( nextValue );
	const collides = options.some(
		( o, i ) =>
			i !== index &&
			( String( o?.value ?? '' ) === nextValue ||
				( normalized &&
					normalizeChoiceOptionValue( o?.value ) === normalized ) )
	);
	if ( ! collides ) {
		result.defaultValue = nextValue;
	}
	return result;
};

export const reconcileChoiceOptionRemoval = (
	options,
	index,
	{ defaultMode, defaultValue, minimum = 1 } = {}
) => {
	const next = removeChoiceOptionAt( options, index, minimum );
	if ( next === options ) {
		return { options };
	}
	return {
		options: next,
		...( isSelectedOption( options, index, defaultMode, defaultValue )
			? { defaultValue: '' }
			: {} ),
	};
};

export const validateChoiceOptions = ( options, minimum = 1 ) => {
	const list = Array.isArray( options ) ? options : [];
	const diagnostics = diagnoseChoiceOptionValues( list );
	const optionCountError =
		list.length < minimum
			? __( 'Add at least two options.', 'presswow-forms' )
			: '';
	return {
		diagnostics,
		optionCountError,
		isValid: ! optionCountError && diagnostics.isValid,
	};
};
