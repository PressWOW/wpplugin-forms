/**
 * Editor-side field key derivation (display-only mirror of Field_Key.php).
 *
 * @package
 */

import { walkBlocks } from '../utils';

const FIELD_BLOCKS = new Set( [
	'pwforms/textfield',
	'pwforms/textarea',
	'pwforms/single-checkbox',
	'pwforms/multiple-checkboxes',
	'pwforms/radio-buttons',
	'pwforms/dropdown',
] );

export const baseFromLabel = ( label ) =>
	String( label || '' )
		.replace( /<[^>]*>/g, '' )
		.toLowerCase()
		.replace( /[^a-z0-9]+/g, '-' )
		.replace( /^-+|-+$/g, '' ) || 'field';

export const isFieldBlock = ( name ) => FIELD_BLOCKS.has( name );

export const collectFieldDescriptors = ( blocks ) => {
	const fields = [];
	walkBlocks( blocks, ( block ) => {
		if ( FIELD_BLOCKS.has( block.name ) ) {
			fields.push( {
				name: block.name,
				label: block.attributes?.label || '',
				inputType: block.attributes?.inputType || '',
				fieldKey: block.attributes?.fieldKey || '',
			} );
		}
	} );
	return fields;
};

export const emailFieldOptions = ( fields ) =>
	( Array.isArray( fields ) ? fields : [] )
		.filter(
			( field ) =>
				field?.name === 'pwforms/textfield' &&
				field?.inputType === 'email' &&
				typeof field?.key === 'string' &&
				field.key
		)
		.map( ( field ) => ( {
			label: field.label || field.key,
			value: field.key,
		} ) );

export const assignFieldKeys = ( fields ) => {
	const taken = new Set();
	const emitted = new Set();
	const storedKeys = fields.map( ( field ) => {
		const stored = ( field.fieldKey || '' ).trim();
		if ( stored ) {
			taken.add( stored );
		}
		return stored;
	} );

	return fields.map( ( field, index ) => {
		const stored = storedKeys[ index ];
		if ( stored && ! emitted.has( stored ) ) {
			emitted.add( stored );
			return stored;
		}
		const base = stored || baseFromLabel( field.label );
		let key = base;
		let suffix = 2;
		while ( taken.has( key ) ) {
			key = `${ base }-${ suffix }`;
			suffix += 1;
		}
		taken.add( key );
		emitted.add( key );
		return key;
	} );
};

export const deriveFieldList = ( blocks ) => {
	const flat = collectFieldDescriptors( blocks );
	const keys = assignFieldKeys( flat );
	return flat.map( ( field, index ) => ( {
		key: keys[ index ],
		label: field.label,
		name: field.name,
		inputType: field.inputType,
	} ) );
};
