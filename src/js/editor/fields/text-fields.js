import { createBlock, registerBlockType } from '@wordpress/blocks';
import { BlockControls, RichText } from '@wordpress/block-editor';
import {
	PanelBody,
	SelectControl,
	TextControl,
	ToolbarDropdownMenu,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { useEffect } from '@wordpress/element';
import {
	iconCurrency,
	iconDate,
	iconDecimal,
	iconEmail,
	iconNumber,
	iconPassword,
	iconPhone,
	iconText,
	iconTextarea,
	iconTime,
	iconUrl,
} from '../icons';
import { VStack } from '../compat/experimental-components';
import {
	emptyFormats,
	FieldShell,
	getAccessibleFieldName,
	sharedTextAttributes,
	TextFieldSettings,
	useInheritedLabelPosition,
} from './shared';
import { ValidationPanel } from '../validation/ValidationPanel';
import { reconcileValidationRulesForFieldChange } from '../../validation/rule-schema';
import { reconcileSemanticPurpose } from './semantic-purpose';

// Single source of truth for the textfield input-type block variations.
//
// The editor owns the toolbar switch as one attribute transaction because
// validation rules depend on both the source and target types. The registered
// variations remain available to insertion and active-variation resolution,
// but are not exposed through Core's generic transform menu, which can only
// write the variation's static attributes. `isActive: [ 'inputType' ]` lists ONLY
// the discriminator attribute so `getActiveBlockVariation` resolves old saved
// blocks (which already carry `inputType`) to the right variation with no data
// migration. Never add `label` to `isActive` — it is not a discriminator.
//
// blocks/textfield/block.json intentionally does NOT also declare these
// variations: the runtime registration happens here on the JS settings object
// (the bundle registers the block by literal name), so this file is the only
// place variations are defined to avoid double-registration.
const TEXTFIELD_VARIATIONS = [
	{
		name: 'text',
		title: __( 'Text', 'presswow-forms' ),
		description: __( 'A single-line plain text field.', 'presswow-forms' ),
		icon: iconText,
		// Every variation declares its OWN `placeholder` (empty string included)
		// so switching variations always OVERWRITES the previous variation's
		// placeholder — switching e.g. URL → Number must clear the URL
		// placeholder rather than leave `https://example.com` stranded.
		attributes: {
			inputType: 'text',
			label: __( 'Text', 'presswow-forms' ),
			placeholder: '',
		},
		isDefault: true,
		scope: [ 'inserter', 'block' ],
		isActive: [ 'inputType' ],
		example: {
			attributes: {
				inputType: 'text',
				label: __( 'Text', 'presswow-forms' ),
				placeholder: '',
			},
		},
	},
	{
		name: 'email',
		title: __( 'Email', 'presswow-forms' ),
		description: __(
			'Collect a validated email address.',
			'presswow-forms'
		),
		icon: iconEmail,
		attributes: {
			inputType: 'email',
			label: __( 'Email', 'presswow-forms' ),
			placeholder: 'you@example.com',
		},
		scope: [ 'inserter', 'block' ],
		isActive: [ 'inputType' ],
		example: {
			attributes: {
				inputType: 'email',
				label: __( 'Email', 'presswow-forms' ),
				placeholder: 'you@example.com',
			},
		},
	},
	{
		name: 'tel',
		title: __( 'Phone', 'presswow-forms' ),
		description: __( 'Collect a telephone number.', 'presswow-forms' ),
		icon: iconPhone,
		attributes: {
			inputType: 'tel',
			label: __( 'Phone', 'presswow-forms' ),
			placeholder: '',
		},
		scope: [ 'inserter', 'block' ],
		isActive: [ 'inputType' ],
		example: {
			attributes: {
				inputType: 'tel',
				label: __( 'Phone', 'presswow-forms' ),
				placeholder: '',
			},
		},
	},
	{
		name: 'url',
		title: __( 'URL', 'presswow-forms' ),
		description: __( 'Collect a web address.', 'presswow-forms' ),
		icon: iconUrl,
		attributes: {
			inputType: 'url',
			label: __( 'Website', 'presswow-forms' ),
			placeholder: 'https://example.com',
		},
		scope: [ 'inserter', 'block' ],
		isActive: [ 'inputType' ],
		example: {
			attributes: {
				inputType: 'url',
				label: __( 'Website', 'presswow-forms' ),
				placeholder: 'https://example.com',
			},
		},
	},
	{
		name: 'number',
		title: __( 'Integer', 'presswow-forms' ),
		description: __( 'Collect a whole-number value.', 'presswow-forms' ),
		icon: iconNumber,
		attributes: {
			inputType: 'number',
			label: __( 'Integer', 'presswow-forms' ),
			placeholder: '',
		},
		scope: [ 'inserter', 'block' ],
		isActive: [ 'inputType' ],
		example: {
			attributes: {
				inputType: 'number',
				label: __( 'Integer', 'presswow-forms' ),
				placeholder: '',
			},
		},
	},
	{
		name: 'password',
		title: __( 'Password', 'presswow-forms' ),
		description: __( 'Collect a password.', 'presswow-forms' ),
		icon: iconPassword,
		attributes: {
			inputType: 'password',
			label: __( 'Password', 'presswow-forms' ),
			placeholder: '',
			defaultValue: '',
			autocomplete: 'off',
		},
		scope: [ 'inserter', 'block' ],
		isActive: [ 'inputType' ],
		example: {
			attributes: {
				inputType: 'password',
				label: __( 'Password', 'presswow-forms' ),
				placeholder: '',
			},
		},
	},
	{
		name: 'date',
		title: __( 'Date', 'presswow-forms' ),
		description: __(
			'Collect a date in a fixed text pattern.',
			'presswow-forms'
		),
		icon: iconDate,
		attributes: {
			inputType: 'date',
			label: __( 'Date', 'presswow-forms' ),
			placeholder: '',
			formatPattern: 'DD.MM.YYYY',
		},
		scope: [ 'inserter', 'block' ],
		isActive: [ 'inputType' ],
	},
	{
		name: 'time',
		title: __( 'Time', 'presswow-forms' ),
		description: __(
			'Collect a time in a fixed text pattern.',
			'presswow-forms'
		),
		icon: iconTime,
		attributes: {
			inputType: 'time',
			label: __( 'Time', 'presswow-forms' ),
			placeholder: '',
			formatPattern: 'HH:MM',
		},
		scope: [ 'inserter', 'block' ],
		isActive: [ 'inputType' ],
	},
	{
		name: 'decimal',
		title: __( 'Decimal', 'presswow-forms' ),
		description: __(
			'Collect a formatted decimal value.',
			'presswow-forms'
		),
		icon: iconDecimal,
		attributes: {
			inputType: 'decimal',
			label: __( 'Decimal', 'presswow-forms' ),
			placeholder: '',
			decimalPlaces: 2,
			decimalSeparator: '.',
			groupingSeparator: '',
		},
		scope: [ 'inserter', 'block' ],
		isActive: [ 'inputType' ],
	},
	{
		name: 'currency',
		title: __( 'Currency Amount', 'presswow-forms' ),
		description: __(
			'Collect a formatted amount in one currency.',
			'presswow-forms'
		),
		icon: iconCurrency,
		attributes: {
			inputType: 'currency',
			label: __( 'Currency Amount', 'presswow-forms' ),
			placeholder: '',
			decimalPlaces: 2,
			decimalSeparator: '.',
			groupingSeparator: '',
			currencySymbol: '',
			currencyPosition: 'left',
		},
		scope: [ 'inserter', 'block' ],
		isActive: [ 'inputType' ],
	},
];

/**
 * Build the one attribute patch used by an authored text-field type change.
 *
 * @param {Object} attributes  Current block attributes.
 * @param {Object} variation   Selected registered variation.
 * @param {Object} definitions Optional validation definitions for tests.
 * @return {Object} Atomic Gutenberg attribute patch.
 */
export const textFieldVariationPatch = (
	attributes,
	variation,
	definitions
) => {
	const targetType = variation.attributes.inputType;
	const patch = {
		...variation.attributes,
		validationRules: reconcileValidationRulesForFieldChange(
			attributes.validationRules,
			attributes.inputType || 'text',
			targetType,
			definitions
		),
	};

	if ( targetType !== 'date' && targetType !== 'time' ) {
		patch.formatPattern = undefined;
	}
	if ( targetType !== 'decimal' && targetType !== 'currency' ) {
		patch.decimalPlaces = undefined;
		patch.decimalSeparator = undefined;
		patch.groupingSeparator = undefined;
	}
	if ( targetType !== 'currency' ) {
		patch.currencySymbol = undefined;
		patch.currencyPosition = undefined;
	}
	if ( targetType !== 'password' ) {
		patch.autocomplete = undefined;
	}
	patch.semanticPurpose = reconcileSemanticPurpose(
		attributes.semanticPurpose,
		'textfield',
		targetType
	);

	return patch;
};

const TextFieldVariationSwitcher = ( { attributes, setAttributes } ) => {
	const active =
		TEXTFIELD_VARIATIONS.find(
			( variation ) =>
				variation.attributes.inputType ===
				( attributes.inputType || 'text' )
		) || TEXTFIELD_VARIATIONS[ 0 ];

	return (
		<BlockControls group="block">
			<ToolbarDropdownMenu
				icon={ active.icon }
				label={ sprintf(
					/* translators: %s: current field type. */
					__( 'Change field type: %s', 'presswow-forms' ),
					active.title
				) }
				controls={ TEXTFIELD_VARIATIONS.filter(
					( variation ) => variation.name !== active.name
				).map( ( variation ) => ( {
					icon: variation.icon,
					title: variation.title,
					onClick: () =>
						setAttributes(
							textFieldVariationPatch( attributes, variation )
						),
				} ) ) }
			/>
		</BlockControls>
	);
};

const DATE_PATTERNS = [
	'DD.MM.YYYY',
	'DD/MM/YYYY',
	'MM/DD/YYYY',
	'YYYY-MM-DD',
];
const TIME_PATTERNS = [ 'HH.MM', 'HH:MM', 'HH:MM AM/PM' ];
const separatorLabel = ( separator ) => {
	if ( separator === '' ) {
		return __( 'None', 'presswow-forms' );
	}
	if ( separator === ' ' ) {
		return __( 'Space', 'presswow-forms' );
	}
	if ( separator === "'" ) {
		return __( 'Apostrophe', 'presswow-forms' );
	}
	return separator;
};

const StructuredValidationControls = ( { attributes, setAttributes } ) => {
	const inputType = attributes.inputType || 'text';
	if ( inputType === 'date' || inputType === 'time' ) {
		const patterns = inputType === 'date' ? DATE_PATTERNS : TIME_PATTERNS;
		return (
			<>
				<SelectControl
					label={ __( 'Pattern', 'presswow-forms' ) }
					value={ attributes.formatPattern || patterns[ 0 ] }
					options={ patterns.map( ( pattern ) => ( {
						label: pattern,
						value: pattern,
					} ) ) }
					onChange={ ( formatPattern ) =>
						setAttributes( { formatPattern } )
					}
				/>
			</>
		);
	}

	if ( inputType !== 'decimal' && inputType !== 'currency' ) {
		return null;
	}

	const decimalSeparator = attributes.decimalSeparator === ',' ? ',' : '.';
	const groupingOptions = [ '', ',', '.', ' ', "'" ].map( ( value ) => ( {
		label: separatorLabel( value ),
		value,
		disabled: value !== '' && value === decimalSeparator,
	} ) );

	return (
		<>
			<TextControl
				type="number"
				label={
					inputType === 'currency'
						? __( 'Fractional digits', 'presswow-forms' )
						: __( 'Maximum fractional digits', 'presswow-forms' )
				}
				value={ String( attributes.decimalPlaces ?? 2 ) }
				onChange={ ( value ) =>
					setAttributes( {
						decimalPlaces: Math.min(
							15,
							Math.max( 0, Number.parseInt( value, 10 ) || 0 )
						),
					} )
				}
			/>
			<SelectControl
				label={ __( 'Decimal separator', 'presswow-forms' ) }
				value={ decimalSeparator }
				options={ [ '.', ',' ].map( ( value ) => ( {
					label: value,
					value,
				} ) ) }
				onChange={ ( value ) =>
					setAttributes( {
						decimalSeparator: value,
						...( attributes.groupingSeparator === value
							? { groupingSeparator: '' }
							: {} ),
					} )
				}
			/>
			<SelectControl
				label={ __( 'Thousands separator', 'presswow-forms' ) }
				value={ attributes.groupingSeparator || '' }
				options={ groupingOptions }
				onChange={ ( groupingSeparator ) =>
					setAttributes( { groupingSeparator } )
				}
			/>
			{ inputType === 'currency' && (
				<>
					<TextControl
						label={ __( 'Currency symbol', 'presswow-forms' ) }
						value={ attributes.currencySymbol || '' }
						onChange={ ( currencySymbol ) =>
							setAttributes( { currencySymbol } )
						}
					/>
					<SelectControl
						label={ __( 'Currency position', 'presswow-forms' ) }
						value={ attributes.currencyPosition || 'left' }
						options={ [
							{
								label: __( 'Left', 'presswow-forms' ),
								value: 'left',
							},
							{
								label: __( 'Right', 'presswow-forms' ),
								value: 'right',
							},
						] }
						onChange={ ( currencyPosition ) =>
							setAttributes( { currencyPosition } )
						}
					/>
				</>
			) }
		</>
	);
};

// Constraint controls rendered INSIDE the single shared Validation panel.
// These intentionally do NOT wrap themselves in a PanelBody — the field block
// owns the one and only "Validation" PanelBody and composes these inside it,
// next to the Required toggle, so every field shows exactly one Validation
// section in the Inspector.
const registerTextBlock = (
	name,
	title,
	defaultLabel,
	isTextarea,
	variations,
	icon
) => {
	const sibling = isTextarea ? 'pwforms/textfield' : 'pwforms/textarea';

	registerBlockType( name, {
		icon,
		...( variations ? { variations } : {} ),
		transforms: {
			to: [
				{
					type: 'block',
					blocks: [ sibling ],
					transform: ( attributes ) =>
						createBlock( sibling, {
							...sharedTextAttributes( attributes ),
							semanticPurpose: reconcileSemanticPurpose(
								attributes.semanticPurpose,
								isTextarea ? 'textfield' : 'textarea',
								isTextarea ? 'text' : 'textarea'
							),
							validationRules:
								reconcileValidationRulesForFieldChange(
									attributes.validationRules,
									isTextarea
										? 'textarea'
										: attributes.inputType || 'text',
									isTextarea ? 'text' : 'textarea'
								),
						} ),
				},
			],
		},
		edit: function TextFieldEdit( {
			attributes,
			setAttributes,
			clientId,
		} ) {
			useEffect( () => {
				if (
					attributes.inputType === 'password' &&
					attributes.defaultValue
				) {
					setAttributes( { defaultValue: '' } );
				}
			}, [
				attributes.inputType,
				attributes.defaultValue,
				setAttributes,
			] );

			// Gutenberg's RichText placeholder supplies the authoring hint. Keep an
			// intentionally cleared label empty instead of silently saving or
			// displaying the block's insertion default again.
			const label = attributes.label ?? '';
			const labelPosition = useInheritedLabelPosition( clientId );
			const isInsideLabel = labelPosition === 'inside';
			const authoredDefault =
				attributes.inputType === 'password'
					? ''
					: String( attributes.defaultValue ?? '' );
			let canvasTarget = 'placeholder';
			if ( isInsideLabel ) {
				canvasTarget = 'label';
			}
			if ( authoredDefault ) {
				canvasTarget = 'defaultValue';
			}
			const canvasValue = attributes[ canvasTarget ] || '';
			const updateCanvas = ( value ) =>
				setAttributes( { [ canvasTarget ]: value } );
			const isRequired =
				Array.isArray( attributes.validationRules ) &&
				attributes.validationRules.some(
					( rule ) => rule?.type === 'required'
				);
			const hasFormatSettings = [
				'date',
				'time',
				'decimal',
				'currency',
			].includes( attributes.inputType );

			let control;
			if ( canvasTarget === 'label' ) {
				control = (
					<div className="pwforms-field__control">
						<RichText
							allowedFormats={ emptyFormats }
							onChange={ updateCanvas }
							placeholder={ defaultLabel }
							tagName="span"
							value={ canvasValue }
						/>
					</div>
				);
			} else if ( isTextarea ) {
				control = (
					<textarea
						aria-label={ sprintf(
							/* translators: %s: field label. */
							__( 'Placeholder for %s', 'presswow-forms' ),
							getAccessibleFieldName(
								label,
								attributes.fieldKey,
								defaultLabel
							)
						) }
						className="pwforms-field__control"
						onChange={ ( event ) =>
							updateCanvas( event.target.value )
						}
						placeholder=""
						value={ canvasValue }
					/>
				);
			} else {
				control = (
					<input
						aria-label={ sprintf(
							/* translators: %s: field label. */
							__( 'Placeholder for %s', 'presswow-forms' ),
							getAccessibleFieldName(
								label,
								attributes.fieldKey,
								defaultLabel
							)
						) }
						className="pwforms-field__control"
						onChange={ ( event ) =>
							updateCanvas( event.target.value )
						}
						placeholder=""
						type={
							attributes.inputType === 'password'
								? 'password'
								: 'text'
						}
						value={ canvasValue }
					/>
				);
			}

			return (
				<>
					{ ! isTextarea && (
						<TextFieldVariationSwitcher
							attributes={ attributes }
							setAttributes={ setAttributes }
						/>
					) }
					<FieldShell
						labelPosition={ labelPosition }
						title={ title }
						inspector={
							<>
								<TextFieldSettings
									attributes={ attributes }
									blockType={
										isTextarea ? 'textarea' : 'textfield'
									}
									clientId={ clientId }
									setAttributes={ setAttributes }
								/>
								{ hasFormatSettings && (
									<PanelBody
										title={ __(
											'Format',
											'presswow-forms'
										) }
										initialOpen={ false }
									>
										<VStack spacing={ 4 }>
											<StructuredValidationControls
												attributes={ attributes }
												setAttributes={ setAttributes }
											/>
										</VStack>
									</PanelBody>
								) }
								<ValidationPanel
									attributes={ attributes }
									clientId={ clientId }
									fieldType={
										isTextarea
											? 'textarea'
											: attributes.inputType || 'text'
									}
									setAttributes={ setAttributes }
								/>
							</>
						}
					>
						<div
							className={ `pwforms-field pwforms-field--${
								isTextarea ? 'textarea' : 'textfield'
							}` }
						>
							{ ! isInsideLabel && (
								<span className="pwforms-field__label">
									<RichText
										allowedFormats={ emptyFormats }
										onChange={ ( nextLabel ) =>
											setAttributes( {
												label: nextLabel,
											} )
										}
										placeholder={ defaultLabel }
										tagName="span"
										value={ label }
									/>
									{ isRequired && (
										<span
											className="pwforms-field__required"
											aria-hidden="true"
										>
											{ ' *' }
										</span>
									) }
								</span>
							) }
							{ /*
							 * Point 11: typing into the canvas preview sets the
							 * `placeholder` (not a default value), so the author sees
							 * the exact placeholder a visitor will see (WYSIWYG). In
							 * `inside` label mode the placeholder is the label, so an
							 * input-shaped RichText keeps that visible label editable.
							 */ }
							{ control }
						</div>
					</FieldShell>
				</>
			);
		},
		save: () => null,
	} );
};
registerTextBlock(
	'pwforms/textfield',
	__( 'Textfield', 'presswow-forms' ),
	__( 'Text', 'presswow-forms' ),
	false,
	TEXTFIELD_VARIATIONS,
	iconText
);
registerTextBlock(
	'pwforms/textarea',
	__( 'Textarea', 'presswow-forms' ),
	__( 'Message', 'presswow-forms' ),
	true,
	undefined,
	iconTextarea
);
