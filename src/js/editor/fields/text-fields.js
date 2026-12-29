import { createBlock, registerBlockType } from '@wordpress/blocks';
import { BlockControls } from '@wordpress/block-editor';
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
	bindAttr,
	FieldShell,
	getAccessibleFieldName,
	PlainRichText,
	sharedTextAttributes,
	TextFieldSettings,
	useInheritedLabelPosition,
} from './shared';
import { reconcileValidationRulesForFieldChange } from '../../validation/rule-schema';
import { reconcileSemanticPurpose } from './semantic-purpose';

const DECIMAL_DEFAULTS = {
	decimalPlaces: 2,
	decimalSeparator: '.',
	groupingSeparator: '',
};
const FORMAT_INPUT_TYPES = new Set( [ 'date', 'time', 'decimal', 'currency' ] );
const toOptions = ( values ) =>
	values.map( ( value ) => ( { label: value, value } ) );

// Single source of truth for the 10 textfield input-type block variations.
// `isActive: [ 'inputType' ]` resolves saved blocks without migration; explicit
// `placeholder` clears the prior variation's placeholder on type switches.
export const TEXTFIELD_VARIATIONS = [
	[
		'text',
		__( 'Text', 'presswow-forms' ),
		__( 'A single-line plain text field.', 'presswow-forms' ),
		iconText,
	],
	[
		'email',
		__( 'Email', 'presswow-forms' ),
		__( 'Collect a validated email address.', 'presswow-forms' ),
		iconEmail,
		{ placeholder: 'you@example.com' },
	],
	[
		'tel',
		__( 'Phone', 'presswow-forms' ),
		__( 'Collect a telephone number.', 'presswow-forms' ),
		iconPhone,
	],
	[
		'url',
		__( 'URL', 'presswow-forms' ),
		__( 'Collect a web address.', 'presswow-forms' ),
		iconUrl,
		{
			label: __( 'Website', 'presswow-forms' ),
			placeholder: 'https://example.com',
		},
	],
	[
		'number',
		__( 'Integer', 'presswow-forms' ),
		__( 'Collect a whole-number value.', 'presswow-forms' ),
		iconNumber,
	],
	[
		'password',
		__( 'Password', 'presswow-forms' ),
		__( 'Collect a password.', 'presswow-forms' ),
		iconPassword,
		{ defaultValue: '', autocomplete: 'off' },
	],
	[
		'date',
		__( 'Date', 'presswow-forms' ),
		__( 'Collect a date in a fixed text pattern.', 'presswow-forms' ),
		iconDate,
		{ formatPattern: 'DD.MM.YYYY' },
	],
	[
		'time',
		__( 'Time', 'presswow-forms' ),
		__( 'Collect a time in a fixed text pattern.', 'presswow-forms' ),
		iconTime,
		{ formatPattern: 'HH:MM' },
	],
	[
		'decimal',
		__( 'Decimal', 'presswow-forms' ),
		__( 'Collect a formatted decimal value.', 'presswow-forms' ),
		iconDecimal,
		DECIMAL_DEFAULTS,
	],
	[
		'currency',
		__( 'Currency Amount', 'presswow-forms' ),
		__( 'Collect a formatted amount in one currency.', 'presswow-forms' ),
		iconCurrency,
		{ ...DECIMAL_DEFAULTS, currencySymbol: '', currencyPosition: 'left' },
	],
].map( ( [ name, title, description, icon, extra ] ) => {
	const attributes = {
		inputType: name,
		label: title,
		placeholder: '',
		...extra,
	};
	const variation = {
		name,
		title,
		description,
		icon,
		attributes,
		scope: [ 'inserter', 'block' ],
		isActive: [ 'inputType' ],
	};
	if ( name === 'text' ) {
		variation.isDefault = true;
	}
	if ( ! FORMAT_INPUT_TYPES.has( name ) ) {
		variation.example = {
			attributes: {
				inputType: name,
				label: attributes.label,
				placeholder: attributes.placeholder,
			},
		};
	}
	return variation;
} );

const VARIATIONS_BY_TYPE = new Map(
	TEXTFIELD_VARIATIONS.map( ( v ) => [ v.name, v ] )
);
const RESETTABLE_ATTRS = [
	[ 'date time', [ 'formatPattern' ] ],
	[
		'decimal currency',
		[ 'decimalPlaces', 'decimalSeparator', 'groupingSeparator' ],
	],
	[ 'currency', [ 'currencySymbol', 'currencyPosition' ] ],
	[ 'password', [ 'autocomplete' ] ],
].map( ( [ types, keys ] ) => [ new Set( types.split( ' ' ) ), keys ] );

const PATTERN_OPTIONS = {
	date: toOptions( [
		'DD.MM.YYYY',
		'DD/MM/YYYY',
		'MM/DD/YYYY',
		'YYYY-MM-DD',
	] ),
	time: toOptions( [ 'HH.MM', 'HH:MM', 'HH:MM AM/PM' ] ),
};
const DECIMAL_SEPARATOR_OPTIONS = toOptions( [ '.', ',' ] );
const GROUPING_SEPARATORS = [
	[ '', __( 'None', 'presswow-forms' ) ],
	[ ',', ',' ],
	[ '.', '.' ],
	[ ' ', __( 'Space', 'presswow-forms' ) ],
	[ "'", __( 'Apostrophe', 'presswow-forms' ) ],
];
const GROUPING_OPTIONS_BY_DECIMAL = Object.fromEntries(
	[ '.', ',' ].map( ( decimal ) => [
		decimal,
		GROUPING_SEPARATORS.map( ( [ value, label ] ) => ( {
			label,
			value,
			disabled: value !== '' && value === decimal,
		} ) ),
	] )
);
const CURRENCY_POSITION_OPTIONS = [
	{ label: __( 'Left', 'presswow-forms' ), value: 'left' },
	{ label: __( 'Right', 'presswow-forms' ), value: 'right' },
];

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
		semanticPurpose: reconcileSemanticPurpose(
			attributes.semanticPurpose,
			'textfield',
			targetType
		),
	};
	RESETTABLE_ATTRS.forEach( ( [ allowed, keys ] ) => {
		if ( ! allowed.has( targetType ) ) {
			keys.forEach( ( key ) => {
				patch[ key ] = undefined;
			} );
		}
	} );
	return patch;
};

const TextFieldVariationSwitcher = ( { attributes, setAttributes } ) => {
	const active =
		VARIATIONS_BY_TYPE.get( attributes.inputType || 'text' ) ||
		TEXTFIELD_VARIATIONS[ 0 ];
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
					( v ) => v.name !== active.name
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

const FormatControls = ( { attributes, setAttributes } ) => {
	const inputType = attributes.inputType;
	const patterns = PATTERN_OPTIONS[ inputType ];
	if ( patterns ) {
		return (
			<SelectControl
				label={ __( 'Pattern', 'presswow-forms' ) }
				value={ attributes.formatPattern || patterns[ 0 ].value }
				options={ patterns }
				onChange={ bindAttr( setAttributes, 'formatPattern' ) }
			/>
		);
	}

	const decimalSep = attributes.decimalSeparator === ',' ? ',' : '.';
	const digitsLabel =
		inputType === 'currency'
			? __( 'Fractional digits', 'presswow-forms' )
			: __( 'Maximum fractional digits', 'presswow-forms' );

	return (
		<>
			<TextControl
				type="number"
				label={ digitsLabel }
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
				value={ decimalSep }
				options={ DECIMAL_SEPARATOR_OPTIONS }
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
				options={ GROUPING_OPTIONS_BY_DECIMAL[ decimalSep ] }
				onChange={ bindAttr( setAttributes, 'groupingSeparator' ) }
			/>
			{ inputType === 'currency' && (
				<>
					<TextControl
						label={ __( 'Currency symbol', 'presswow-forms' ) }
						value={ attributes.currencySymbol || '' }
						onChange={ bindAttr( setAttributes, 'currencySymbol' ) }
					/>
					<SelectControl
						label={ __( 'Currency position', 'presswow-forms' ) }
						value={ attributes.currencyPosition || 'left' }
						options={ CURRENCY_POSITION_OPTIONS }
						onChange={ bindAttr(
							setAttributes,
							'currencyPosition'
						) }
					/>
				</>
			) }
		</>
	);
};

const TextFieldEdit = ( {
	attributes,
	setAttributes,
	clientId,
	defaultLabel,
	isTextarea,
} ) => {
	useEffect( () => {
		if ( attributes.inputType === 'password' && attributes.defaultValue ) {
			setAttributes( { defaultValue: '' } );
		}
	}, [ attributes.inputType, attributes.defaultValue, setAttributes ] );

	const label = attributes.label ?? '';
	const labelPosition = useInheritedLabelPosition( clientId );
	const isInsideLabel = labelPosition === 'inside';
	let canvasTarget = isInsideLabel ? 'label' : 'placeholder';
	if (
		attributes.inputType !== 'password' &&
		String( attributes.defaultValue ?? '' )
	) {
		canvasTarget = 'defaultValue';
	}
	const canvasValue = attributes[ canvasTarget ] || '';
	const isRequired = Boolean(
		attributes.validationRules?.some( ( r ) => r?.type === 'required' )
	);
	const blockType = isTextarea ? 'textarea' : 'textfield';
	const fieldType = isTextarea ? 'textarea' : attributes.inputType || 'text';
	const CanvasTag = isTextarea ? 'textarea' : 'input';
	const inputProps = isTextarea
		? {}
		: { type: attributes.inputType === 'password' ? 'password' : 'text' };

	const inspector = (
		<>
			<TextFieldSettings
				attributes={ attributes }
				blockType={ blockType }
				clientId={ clientId }
				setAttributes={ setAttributes }
			/>
			{ FORMAT_INPUT_TYPES.has( attributes.inputType ) && (
				<PanelBody
					title={ __( 'Format', 'presswow-forms' ) }
					initialOpen={ false }
				>
					<VStack spacing={ 4 }>
						<FormatControls
							attributes={ attributes }
							setAttributes={ setAttributes }
						/>
					</VStack>
				</PanelBody>
			) }
		</>
	);

	const control =
		canvasTarget === 'label' ? (
			<div className="pwforms-field__control">
				<PlainRichText
					onChange={ bindAttr( setAttributes, canvasTarget ) }
					placeholder={ defaultLabel }
					value={ canvasValue }
				/>
			</div>
		) : (
			<CanvasTag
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
				onChange={ ( e ) =>
					setAttributes( { [ canvasTarget ]: e.target.value } )
				}
				placeholder=""
				{ ...inputProps }
				value={ canvasValue }
			/>
		);

	return (
		<>
			{ ! isTextarea && (
				<TextFieldVariationSwitcher
					attributes={ attributes }
					setAttributes={ setAttributes }
				/>
			) }
			<FieldShell
				attributes={ attributes }
				clientId={ clientId }
				fieldType={ fieldType }
				labelPosition={ labelPosition }
				setAttributes={ setAttributes }
				inspector={ inspector }
			>
				<div
					className={ `pwforms-field pwforms-field--${ blockType }` }
				>
					{ ! isInsideLabel && (
						<span className="pwforms-field__label">
							<PlainRichText
								onChange={ bindAttr( setAttributes, 'label' ) }
								placeholder={ defaultLabel }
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
					{ control }
				</div>
			</FieldShell>
		</>
	);
};

[
	[
		'pwforms/textfield',
		__( 'Text', 'presswow-forms' ),
		false,
		TEXTFIELD_VARIATIONS,
		iconText,
	],
	[
		'pwforms/textarea',
		__( 'Message', 'presswow-forms' ),
		true,
		undefined,
		iconTextarea,
	],
].forEach( ( [ name, defaultLabel, isTextarea, variations, icon ] ) => {
	const sibling = isTextarea ? 'pwforms/textfield' : 'pwforms/textarea';
	const targetBlock = isTextarea ? 'textfield' : 'textarea';
	const targetType = isTextarea ? 'text' : 'textarea';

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
								targetBlock,
								targetType
							),
							validationRules:
								reconcileValidationRulesForFieldChange(
									attributes.validationRules,
									isTextarea
										? 'textarea'
										: attributes.inputType || 'text',
									targetType
								),
						} ),
				},
			],
		},
		edit: ( props ) => (
			<TextFieldEdit
				{ ...props }
				defaultLabel={ defaultLabel }
				isTextarea={ isTextarea }
			/>
		),
		save: () => null,
	} );
} );
