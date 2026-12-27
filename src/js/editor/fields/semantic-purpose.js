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

const allowedValues = SEMANTIC_PURPOSE_OPTIONS.map(
	( option ) => option.value
);

export const defaultSemanticPurpose = ( blockType, inputType ) => {
	if ( blockType === 'textarea' ) {
		return 'message';
	}
	return [ 'email', 'tel', 'url' ].includes( inputType ) ? inputType : 'none';
};

export const semanticPurposeOptionsForField = ( blockType, inputType ) => {
	if ( inputType === 'password' ) {
		return SEMANTIC_PURPOSE_OPTIONS.filter( ( option ) =>
			[ 'inherit', 'none' ].includes( option.value )
		);
	}
	if ( blockType === 'textarea' ) {
		return SEMANTIC_PURPOSE_OPTIONS.filter( ( option ) =>
			[ 'inherit', 'none', 'message' ].includes( option.value )
		);
	}
	if ( ! [ 'text', 'email', 'tel', 'url' ].includes( inputType ) ) {
		return SEMANTIC_PURPOSE_OPTIONS.filter( ( option ) =>
			[ 'inherit', 'none' ].includes( option.value )
		);
	}
	return SEMANTIC_PURPOSE_OPTIONS;
};

export const effectiveSemanticPurpose = ( {
	blockType,
	inputType,
	purpose,
} ) => {
	if ( purpose === '' || purpose === undefined || purpose === 'inherit' ) {
		return defaultSemanticPurpose( blockType, inputType );
	}
	if ( ! allowedValues.includes( purpose ) ) {
		return 'none';
	}
	const allowed = semanticPurposeOptionsForField( blockType, inputType ).some(
		( option ) => option.value === purpose
	);
	return allowed ? purpose : 'none';
};

export const reconcileSemanticPurpose = ( purpose, blockType, inputType ) => {
	if ( ! purpose ) {
		return 'inherit';
	}
	return semanticPurposeOptionsForField( blockType, inputType ).some(
		( option ) => option.value === purpose
	)
		? purpose
		: 'inherit';
};

export const semanticPurposeControlProps = ( {
	blockType,
	inputType,
	purpose,
	onChange,
} ) => {
	const effectivePurpose = effectiveSemanticPurpose( {
		blockType,
		inputType,
		purpose,
	} );
	return {
		label: __( 'Input purpose', 'presswow-forms' ),
		help: purpose
			? sprintf(
					/* translators: %s: effective semantic input purpose. */
					__(
						'Effective purpose: %s. Labels do not change this value.',
						'presswow-forms'
					),
					effectivePurpose
				)
			: sprintf(
					/* translators: %s: inherited semantic input purpose. */
					__(
						'Inherited purpose: %s. Choose a purpose to make legacy or default semantics explicit; labels are never guessed.',
						'presswow-forms'
					),
					effectivePurpose
				),
		value: purpose || 'inherit',
		options: semanticPurposeOptionsForField( blockType, inputType ),
		onChange,
	};
};
