/**
 * Field key derivation (editor side).
 *
 * JavaScript key derivation is display-only. Persisted settings must use exact
 * descriptors returned by the server, where Field_Key is the authority.
 *
 * Keep this algorithm in lock-step with src/Services/Field_Key.php:
 *   1. A stored non-empty `fieldKey` is honoured verbatim (legacy back-compat).
 *   2. Otherwise the base key is a sanitize_title()-style slug of the label;
 *      a blank label yields `field`.
 *   3. Uniqueness is enforced in document order, reserving stored keys first so
 *      a derived key never collides with a legacy one.
 *
 * @package
 */

const FIELD_BLOCKS = [
	'pwforms/textfield',
	'pwforms/textarea',
	'pwforms/single-checkbox',
	'pwforms/multiple-checkboxes',
	'pwforms/radio-buttons',
	'pwforms/dropdown',
];

const EMPTY_LABEL_KEY = 'field';

/**
 * Slugify a label the way WordPress sanitize_title() would for ASCII input.
 *
 * This is a pragmatic subset: lowercase, strip tags, collapse any run of
 * non-alphanumeric characters to a single hyphen, trim hyphens. It matches
 * sanitize_title() for the common Latin labels editors use; exotic Unicode may
 * differ, in which case the stored fieldKey back-compat path still applies.
 *
 * @param {string} label Raw label.
 * @return {string} Slug, possibly empty.
 */
const slug = ( label ) =>
	String( label || '' )
		.replace( /<[^>]*>/g, '' )
		.toLowerCase()
		.replace( /[^a-z0-9]+/g, '-' )
		.replace( /^-+|-+$/g, '' );

/**
 * Derive the base key for one field, before uniqueness resolution.
 *
 * @param {string} label Raw label.
 * @return {string} Non-empty base key.
 */
export const baseFromLabel = ( label ) => slug( label ) || EMPTY_LABEL_KEY;

/**
 * Whether a block name is a submittable field block (receives a derived key).
 *
 * @param {string} name Block name.
 * @return {boolean} True for field blocks.
 */
export const isFieldBlock = ( name ) => FIELD_BLOCKS.includes( name );

/**
 * Flatten editor blocks into ordered descriptors for the server endpoint.
 *
 * @param {Array} blocks Editor blocks from getBlocks().
 * @return {Array<{name: string, label: string, inputType: string, fieldKey: string}>} Descriptors.
 */
export const collectFieldDescriptors = ( blocks ) => {
	const fields = [];
	const walk = ( list ) =>
		( list || [] ).forEach( ( block ) => {
			if ( isFieldBlock( block.name ) ) {
				fields.push( {
					name: block.name,
					label: block.attributes?.label || '',
					inputType: block.attributes?.inputType || '',
					fieldKey: block.attributes?.fieldKey || '',
				} );
			}
			if ( block.innerBlocks?.length ) {
				walk( block.innerBlocks );
			}
		} );
	walk( blocks );

	return fields;
};

/**
 * Convert server-returned email descriptors into Reply-To options.
 *
 * @param {Array} fields Server-returned field descriptors.
 * @return {Array<{label: string, value: string}>} Select options.
 */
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

/**
 * Assign a unique derived key to each field, in document order.
 *
 * @param {Array<{label?: string, fieldKey?: string}>} fields Ordered descriptors.
 * @return {string[]} Keys aligned by index with the input.
 */
export const assignFieldKeys = ( fields ) => {
	const taken = {};
	const emitted = {};

	// Pass 1: reserve stored (legacy) keys.
	fields.forEach( ( field ) => {
		const stored = ( field.fieldKey || '' ).trim();
		if ( stored ) {
			taken[ stored ] = true;
		}
	} );

	// Pass 2: emit a key per field.
	return fields.map( ( field ) => {
		const stored = ( field.fieldKey || '' ).trim();
		if ( stored && ! emitted[ stored ] ) {
			emitted[ stored ] = true;
			return stored;
		}

		const base = stored || baseFromLabel( field.label );
		let key = base;
		let suffix = 2;
		while ( taken[ key ] ) {
			key = `${ base }-${ suffix }`;
			suffix += 1;
		}
		taken[ key ] = true;
		emitted[ key ] = true;
		return key;
	} );
};

/**
 * Flatten editor blocks into ordered field descriptors with derived keys.
 *
 * Depth-first in document order, matching the server traversal.
 *
 * @param {Array} blocks Editor blocks (from getBlocks()).
 * @return {Array<{key: string, label: string, name: string, inputType: string}>} Ordered field descriptors.
 */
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
