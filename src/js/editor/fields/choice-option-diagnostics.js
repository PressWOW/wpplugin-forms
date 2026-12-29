import { __, sprintf } from '@wordpress/i18n';
import { walkBlocks } from '../utils';

const CHOICE_BLOCKS = new Set( [
	'pwforms/dropdown',
	'pwforms/multiple-checkboxes',
	'pwforms/radio-buttons',
] );

export const INVALID_CHOICE_OPTION_TEXT_PATTERN =
	/[<>\u0000-\u001f\u007f]|%[a-f0-9]{2}/i;

export const normalizeChoiceOptionValue = ( value ) =>
	String( value ?? '' )
		.trim()
		.replace( /\s+/gu, ' ' );

export const normalizeChoiceOptionLabel = ( value ) =>
	normalizeChoiceOptionValue(
		String( value ?? '' ).replace( /<[^>]*>/gu, ' ' )
	);

const controlIdFor = ( clientId, index, field ) =>
	`pwforms-choice-${ String( clientId || 'choice' ).replace(
		/[^A-Za-z0-9_-]/g,
		'-'
	) }-option-${ index + 1 }-${ field }`;

export const choiceOptionValueControlId = ( clientId, index ) =>
	controlIdFor( clientId, index, 'value' );
export const choiceOptionValueErrorId = ( clientId, index ) =>
	`${ controlIdFor( clientId, index, 'value' ) }-error`;
export const choiceOptionLabelControlId = ( clientId, index ) =>
	controlIdFor( clientId, index, 'label' );
export const choiceOptionLabelErrorId = ( clientId, index ) =>
	`${ controlIdFor( clientId, index, 'label' ) }-error`;

const checkText = ( normalized, raw, emptyMsg ) => {
	if ( ! normalized ) {
		return emptyMsg;
	}
	return INVALID_CHOICE_OPTION_TEXT_PATTERN.test( raw )
		? __(
				'Remove angle brackets, control characters, and codes like %20.',
				'presswow-forms'
			)
		: '';
};

export const diagnoseChoiceOptionValues = ( options ) => {
	const positionsByValue = new Map();
	const errors = {};
	const fields = {};

	( Array.isArray( options ) ? options : [] ).forEach( ( option, index ) => {
		const rawLabel = String( option?.label ?? '' ).replace(
			/<br\s*\/?>/giu,
			' '
		);
		const labelErr = checkText(
			normalizeChoiceOptionValue( rawLabel ),
			rawLabel,
			__( 'Enter an option label.', 'presswow-forms' )
		);
		const rawValue = String( option?.value ?? '' );
		const value = normalizeChoiceOptionValue( rawValue );
		const valueErr = checkText(
			value,
			rawValue,
			__( 'Enter an option value.', 'presswow-forms' )
		);

		if ( ! valueErr ) {
			const list = positionsByValue.get( value );
			if ( list ) {
				list.push( index );
			} else {
				positionsByValue.set( value, [ index ] );
			}
		}

		if ( labelErr || valueErr ) {
			fields[ index ] = {
				...( labelErr && { label: labelErr } ),
				...( valueErr && { value: valueErr } ),
			};
			errors[ index ] = labelErr || valueErr;
		}
	} );

	positionsByValue.forEach( ( positions, value ) => {
		if ( positions.length < 2 ) {
			return;
		}
		positions.forEach( ( index ) => {
			const others = positions
				.filter( ( p ) => p !== index )
				.map( ( p ) => p + 1 )
				.join( ', ' );
			const message = sprintf(
				/* translators: 1: duplicate submitted value, 2: other option positions. */
				__(
					'Value “%1$s” is also used by option %2$s. Enter a unique value.',
					'presswow-forms'
				),
				value,
				others
			);
			fields[ index ] = { ...fields[ index ], value: message };
			errors[ index ] = errors[ index ] || message;
		} );
	} );

	const keys = Object.keys( errors );
	const firstInvalidIndex = keys.length ? Number( keys[ 0 ] ) : -1;
	let firstInvalidField = '';
	if ( firstInvalidIndex >= 0 ) {
		firstInvalidField = fields[ firstInvalidIndex ].label
			? 'label'
			: 'value';
	}

	return {
		errors,
		fields,
		firstInvalidField,
		firstInvalidIndex,
		isValid: keys.length === 0,
	};
};

export const collectChoiceOptionDiagnostics = ( blocks ) => {
	const diagnostics = [];
	walkBlocks( blocks, ( block ) => {
		if ( ! CHOICE_BLOCKS.has( block.name ) ) {
			return;
		}
		const result = diagnoseChoiceOptionValues( block.attributes?.options );
		if ( result.isValid ) {
			return;
		}
		const idx = result.firstInvalidIndex;
		const field = result.firstInvalidField === 'label' ? 'label' : 'value';
		diagnostics.push( {
			blockName: block.name,
			clientId: String( block.clientId || '' ),
			controlId: controlIdFor( block.clientId, idx, field ),
			controlField: result.firstInvalidField,
			firstInvalidIndex: idx,
			fieldLabel: String(
				block.attributes?.label ||
					__( 'Untitled choice field', 'presswow-forms' )
			),
			message: result.errors[ idx ],
		} );
	} );
	return diagnostics;
};
