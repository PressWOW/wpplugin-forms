import { __, sprintf } from '@wordpress/i18n';

const CHOICE_BLOCKS = new Set( [
	'pwforms/dropdown',
	'pwforms/multiple-checkboxes',
	'pwforms/radio-buttons',
] );

export const normalizeChoiceOptionValue = ( value ) =>
	String( value ?? '' )
		.trim()
		.replace( /\s+/gu, ' ' );

export const normalizeChoiceOptionLabel = ( value ) =>
	normalizeChoiceOptionValue(
		String( value ?? '' ).replace( /<[^>]*>/gu, ' ' )
	);

const safeIdPart = ( value ) =>
	String( value || 'choice' ).replace( /[^A-Za-z0-9_-]/g, '-' );

export const choiceOptionValueControlId = ( clientId, index ) =>
	`pwforms-choice-${ safeIdPart( clientId ) }-option-${ index + 1 }-value`;

export const choiceOptionValueErrorId = ( clientId, index ) =>
	`${ choiceOptionValueControlId( clientId, index ) }-error`;

export const choiceOptionLabelControlId = ( clientId, index ) =>
	`pwforms-choice-${ safeIdPart( clientId ) }-option-${ index + 1 }-label`;

export const choiceOptionLabelErrorId = ( clientId, index ) =>
	`${ choiceOptionLabelControlId( clientId, index ) }-error`;

/**
 * Diagnose incomplete rows and duplicate submitted values without mutation.
 *
 * Every colliding row is reported, because fixing only one arbitrarily would
 * make the remaining row appear to be the owner of an identity the author did
 * not deliberately choose.
 *
 * @param {Array<Object>} options Authored choice options.
 * @return {{errors: Object, firstInvalidIndex: number, isValid: boolean}} Diagnostics.
 */
export const diagnoseChoiceOptionValues = ( options ) => {
	const source = Array.isArray( options ) ? options : [];
	const positionsByValue = new Map();
	const errors = {};
	const fields = {};

	source.forEach( ( option, index ) => {
		const label = normalizeChoiceOptionLabel( option?.label );
		if ( ! label ) {
			fields[ index ] = {
				label: __( 'Enter an option label.', 'presswow-forms' ),
			};
			errors[ index ] = fields[ index ].label;
			return;
		}
		const value = normalizeChoiceOptionValue( option?.value );
		if ( ! value ) {
			fields[ index ] = {
				value: __( 'Enter an option value.', 'presswow-forms' ),
			};
			errors[ index ] = fields[ index ].value;
			return;
		}
		positionsByValue.set( value, [
			...( positionsByValue.get( value ) || [] ),
			index,
		] );
	} );

	positionsByValue.forEach( ( positions, value ) => {
		if ( positions.length < 2 ) {
			return;
		}
		positions.forEach( ( index ) => {
			const otherPositions = positions
				.filter( ( position ) => position !== index )
				.map( ( position ) => position + 1 )
				.join( ', ' );
			const message = sprintf(
				/* translators: 1: duplicate submitted value, 2: other option positions. */
				__(
					'Value “%1$s” is also used by option %2$s. Enter a unique value.',
					'presswow-forms'
				),
				value,
				otherPositions
			);
			fields[ index ] = { value: message };
			errors[ index ] = message;
		} );
	} );
	const firstInvalidIndex = Object.keys( errors ).length
		? Number( Object.keys( errors )[ 0 ] )
		: -1;

	return {
		errors,
		fields,
		firstInvalidField:
			-1 === firstInvalidIndex
				? ''
				: Object.keys( fields[ firstInvalidIndex ] )[ 0 ],
		firstInvalidIndex,
		isValid: 0 === Object.keys( errors ).length,
	};
};

/**
 * Recursively collect invalid choice fields in Gutenberg document order.
 *
 * @param {Array<Object>} blocks Gutenberg block forest.
 * @return {Array<Object>} Ordered field diagnostics.
 */
export const collectChoiceOptionDiagnostics = ( blocks ) => {
	const diagnostics = [];
	const visit = ( block ) => {
		if ( CHOICE_BLOCKS.has( block?.name ) ) {
			const result = diagnoseChoiceOptionValues(
				block.attributes?.options
			);
			if ( ! result.isValid ) {
				const firstIndex = result.firstInvalidIndex;
				diagnostics.push( {
					blockName: block.name,
					clientId: String( block.clientId || '' ),
					controlId: choiceOptionValueControlId(
						block.clientId,
						firstIndex
					),
					controlField: result.firstInvalidField,
					firstInvalidIndex: firstIndex,
					fieldLabel: String(
						block.attributes?.label ||
							__( 'Untitled choice field', 'presswow-forms' )
					),
					message: result.errors[ firstIndex ],
				} );
				if ( 'label' === result.firstInvalidField ) {
					diagnostics[ diagnostics.length - 1 ].controlId =
						choiceOptionLabelControlId(
							block.clientId,
							firstIndex
						);
				}
			}
		}
		( block?.innerBlocks || [] ).forEach( visit );
	};

	( Array.isArray( blocks ) ? blocks : [] ).forEach( visit );
	return diagnostics;
};
