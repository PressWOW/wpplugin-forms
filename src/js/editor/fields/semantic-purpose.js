import { __, sprintf } from '@wordpress/i18n';

export const SEMANTIC_PURPOSE_OPTIONS = [
	{ value: 'inherit', label: __( 'Use field default', 'presswow-forms' ) },
	{ value: 'none', label: __( 'No semantic purpose', 'presswow-forms' ) },
	{ value: 'name', label: __( 'Full name', 'presswow-forms' ) },
	{ value: 'email', label: __( 'Email address', 'presswow-forms' ) },
	{ value: 'organization', label: __( 'Organization', 'presswow-forms' ) },
	{ value: 'tel', label: __( 'Telephone number', 'presswow-forms' ) },
	{ value: 'url', label: __( 'Web address', 'presswow-forms' ) },
	{ value: 'message', label: __( 'Message', 'presswow-forms' ) },
];

const makeBucket = ( allowed ) => {
	const values = new Set(
		allowed || SEMANTIC_PURPOSE_OPTIONS.map( ( o ) => o.value )
	);
	return {
		values,
		options: allowed
			? SEMANTIC_PURPOSE_OPTIONS.filter( ( o ) => values.has( o.value ) )
			: SEMANTIC_PURPOSE_OPTIONS,
	};
};

const ALL = makeBucket();
const BASE = makeBucket( [ 'inherit', 'none' ] );
const TEXTAREA = makeBucket( [ 'inherit', 'none', 'message' ] );
const TEXT_TYPES = new Set( [ 'text', 'email', 'tel', 'url' ] );

const bucketFor = ( blockType, inputType ) => {
	if ( inputType === 'password' ) {
		return BASE;
	}
	if ( blockType === 'textarea' ) {
		return TEXTAREA;
	}
	return TEXT_TYPES.has( inputType ) ? ALL : BASE;
};

export const defaultSemanticPurpose = ( blockType, inputType ) => {
	if ( blockType === 'textarea' ) {
		return 'message';
	}
	return inputType !== 'text' && TEXT_TYPES.has( inputType )
		? inputType
		: 'none';
};

export const semanticPurposeOptionsForField = ( blockType, inputType ) =>
	bucketFor( blockType, inputType ).options;

export const effectiveSemanticPurpose = ( {
	blockType,
	inputType,
	purpose,
} ) => {
	if ( purpose === '' || purpose === undefined || purpose === 'inherit' ) {
		return defaultSemanticPurpose( blockType, inputType );
	}
	return bucketFor( blockType, inputType ).values.has( purpose )
		? purpose
		: 'none';
};

export const reconcileSemanticPurpose = ( purpose, blockType, inputType ) =>
	purpose && bucketFor( blockType, inputType ).values.has( purpose )
		? purpose
		: 'inherit';

export const semanticPurposeControlProps = ( {
	blockType,
	inputType,
	purpose,
	onChange,
} ) => {
	const effective = effectiveSemanticPurpose( {
		blockType,
		inputType,
		purpose,
	} );
	const template = purpose
		? /* translators: %s: effective semantic input purpose. */
			__(
				'Effective purpose: %s. Labels do not change this value.',
				'presswow-forms'
			)
		: /* translators: %s: inherited semantic input purpose. */
			__(
				'Inherited purpose: %s. Choose a purpose to make legacy or default semantics explicit; labels are never guessed.',
				'presswow-forms'
			);
	return {
		label: __( 'Input purpose', 'presswow-forms' ),
		help: sprintf( template, effective ),
		value: purpose || 'inherit',
		options: bucketFor( blockType, inputType ).options,
		onChange,
	};
};
