import { createBlock, registerBlockType } from '@wordpress/blocks';
import {
	Button,
	PanelBody,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	iconCheckbox,
	iconCheckboxes,
	iconDropdown,
	iconRadio,
} from '../icons';
import { VStack } from '../compat/experimental-components';
import {
	bindAttr,
	ChoiceDefaultSettings,
	ChoiceOptionsPanel,
	FieldSettingsPanel,
	FieldShell,
	getAccessibleFieldName,
	getAccessibleLabel,
	getChoiceOptions,
	MultipleCheckboxSettings,
	PlainRichText,
	resolveChoicePreview,
	sharedChoiceAttributes,
} from './shared';
import {
	DropdownOptionsModal,
	normalizeDropdownOptionValue,
} from './DropdownOptionsModal';
import {
	choiceOptionLabelControlId,
	choiceOptionLabelErrorId,
	diagnoseChoiceOptionValues,
} from './choice-option-diagnostics';

const save = () => null;
const preventClick = ( event ) => event.preventDefault();
const CHOICE_BLOCK_NAMES = [
	'pwforms/multiple-checkboxes',
	'pwforms/radio-buttons',
	'pwforms/dropdown',
];

const InertChoiceInput = ( props ) => (
	<input
		aria-hidden="true"
		onClick={ preventClick }
		readOnly
		tabIndex={ -1 }
		{ ...props }
	/>
);

const choiceTransforms = ( source ) => ( {
	to: CHOICE_BLOCK_NAMES.filter( ( target ) => target !== source ).map(
		( target ) => ( {
			type: 'block',
			blocks: [ target ],
			transform: ( attributes ) =>
				createBlock(
					target,
					sharedChoiceAttributes( attributes, source, target )
				),
		} )
	),
} );

const SingleCheckboxEdit = ( { attributes, setAttributes, clientId } ) => {
	const label = attributes.label ?? '';
	const repaired = useRef( false );
	const checkedValue =
		typeof attributes.value === 'string' && attributes.value.trim() !== ''
			? attributes.value
			: 'yes';

	useEffect( () => {
		if ( checkedValue === attributes.value ) {
			repaired.current = false;
		} else if ( ! repaired.current ) {
			repaired.current = true;
			setAttributes( { value: checkedValue } );
		}
	}, [ attributes.value, checkedValue, setAttributes ] );

	const inspector = (
		<>
			<FieldSettingsPanel label={ label } setAttributes={ setAttributes }>
				<ToggleControl
					label={ __( 'Checked by default', 'presswow-forms' ) }
					checked={ !! attributes.defaultChecked }
					onChange={ bindAttr( setAttributes, 'defaultChecked' ) }
				/>
			</FieldSettingsPanel>
			<PanelBody title={ __( 'Checkbox', 'presswow-forms' ) }>
				<VStack spacing={ 4 }>
					<TextControl
						label={ __( 'Value', 'presswow-forms' ) }
						value={ checkedValue }
						onChange={ ( value ) =>
							setAttributes( {
								value: value.trim() === '' ? 'yes' : value,
							} )
						}
					/>
				</VStack>
			</PanelBody>
		</>
	);

	return (
		<FieldShell
			attributes={ attributes }
			clientId={ clientId }
			fieldType="single-checkbox"
			setAttributes={ setAttributes }
			inspector={ inspector }
		>
			<div className="pwforms-field pwforms-field--single-checkbox">
				<InertChoiceInput
					aria-label={ sprintf(
						/* translators: %s: field or option label. */
						__( 'Checked by default: %s', 'presswow-forms' ),
						getAccessibleFieldName(
							label,
							attributes.fieldKey,
							__( 'I agree', 'presswow-forms' )
						)
					) }
					checked={ !! attributes.defaultChecked }
					type="checkbox"
					value={ checkedValue }
				/>
				<PlainRichText
					className="pwforms-field__label"
					onChange={ bindAttr( setAttributes, 'label' ) }
					placeholder={ __( 'I agree', 'presswow-forms' ) }
					value={ label }
				/>
			</div>
		</FieldShell>
	);
};

const ChoiceCanvasOption = ( {
	checked,
	clientId,
	config,
	index,
	labelError,
	option,
	onLabelChange,
} ) => {
	const errorId = choiceOptionLabelErrorId( clientId, index );
	return (
		<div className="pwforms-field__choice">
			<InertChoiceInput
				aria-label={ config.optionAriaLabel(
					getAccessibleLabel(
						option.label,
						__( 'Untitled option', 'presswow-forms' )
					)
				) }
				checked={ checked }
				type={ config.inputType }
				value={ option.value || '' }
			/>
			<PlainRichText
				aria-describedby={ labelError ? errorId : undefined }
				aria-invalid={ !! labelError }
				id={ choiceOptionLabelControlId( clientId, index ) }
				onChange={ onLabelChange }
				placeholder={ __( 'Option label', 'presswow-forms' ) }
				value={ option.label || '' }
			/>
			{ labelError && (
				<span
					className="pwforms-options-table__error"
					id={ errorId }
					role="alert"
				>
					{ labelError }
				</span>
			) }
		</div>
	);
};

const ChoiceGroupFieldEdit = ( {
	attributes,
	setAttributes,
	clientId,
	config,
} ) => {
	const fieldLabel = attributes.label ?? '';
	const options = getChoiceOptions( attributes.options, config.minimum );
	const diagnostics = useMemo(
		() => diagnoseChoiceOptionValues( options ),
		[ options ]
	);
	const isRadio = config.inputType === 'radio';
	const previewDefault = isRadio
		? resolveChoicePreview( options, attributes )
		: null;
	const fieldType = config.name.slice( 8 );

	const inspector = (
		<>
			{ isRadio ? (
				<FieldSettingsPanel
					label={ fieldLabel }
					setAttributes={ setAttributes }
				>
					<ChoiceDefaultSettings
						attributes={ attributes }
						clientId={ clientId }
						options={ options }
						setAttributes={ setAttributes }
					/>
				</FieldSettingsPanel>
			) : (
				<MultipleCheckboxSettings
					attributes={ attributes }
					options={ options }
					setAttributes={ setAttributes }
				/>
			) }
			<ChoiceOptionsPanel
				clientId={ clientId }
				defaultMode={
					isRadio ? attributes.defaultMode || 'option' : undefined
				}
				defaultValue={ isRadio ? attributes.defaultValue : undefined }
				diagnostics={ diagnostics }
				minimum={ config.minimum }
				options={ options }
				setAttributes={ setAttributes }
			/>
		</>
	);

	return (
		<FieldShell
			attributes={ attributes }
			clientId={ clientId }
			fieldType={ fieldType }
			setAttributes={ setAttributes }
			inspector={ inspector }
		>
			<fieldset
				aria-label={
					getAccessibleLabel( fieldLabel )
						? undefined
						: getAccessibleFieldName(
								fieldLabel,
								attributes.fieldKey,
								config.placeholder
							)
				}
				className={ `pwforms-field pwforms-field--${ fieldType }` }
			>
				<PlainRichText
					className="pwforms-field__label"
					onChange={ bindAttr( setAttributes, 'label' ) }
					placeholder={ config.placeholder }
					tagName="legend"
					value={ fieldLabel }
				/>
				<div className="pwforms-field__choices">
					{ options.map( ( option, index ) => (
						<ChoiceCanvasOption
							key={ index }
							checked={
								isRadio
									? previewDefault === option
									: !! option.defaultChecked
							}
							clientId={ clientId }
							config={ config }
							index={ index }
							labelError={ diagnostics.fields[ index ]?.label }
							option={ option }
							onLabelChange={ ( label ) =>
								setAttributes( {
									options: options.map( ( o, i ) =>
										i === index ? { ...o, label } : o
									),
								} )
							}
						/>
					) ) }
				</div>
			</fieldset>
		</FieldShell>
	);
};

const DropdownPreview = ( {
	selectedOption,
	showPlaceholder,
	placeholder,
	setAttributes,
} ) => {
	if ( selectedOption ) {
		return (
			<span className="pwforms-dropdown-editor__value">
				{ normalizeDropdownOptionValue( selectedOption.label ) ||
					__( 'Untitled option', 'presswow-forms' ) }
			</span>
		);
	}
	if ( showPlaceholder ) {
		return (
			<PlainRichText
				className="pwforms-dropdown-editor__option is-placeholder"
				onChange={ bindAttr( setAttributes, 'placeholder' ) }
				placeholder={ __( 'Choose an option', 'presswow-forms' ) }
				tagName="div"
				value={ placeholder || '' }
			/>
		);
	}
	return <span className="pwforms-dropdown-editor__value" />;
};

const DropdownEdit = ( { attributes, setAttributes, clientId } ) => {
	const label = attributes.label ?? '';
	const options = getChoiceOptions( attributes.options, 2 );
	const showPlaceholder = attributes.showPlaceholder !== false;
	const isCustom = attributes.defaultMode === 'custom';
	const [ optionsOpen, setOptionsOpen ] = useState( false );
	const optionsButtonRef = useRef( null );
	const optionsWereOpen = useRef( false );

	useEffect( () => {
		if ( optionsWereOpen.current && ! optionsOpen ) {
			optionsButtonRef.current?.focus();
		}
		optionsWereOpen.current = optionsOpen;
	}, [ optionsOpen ] );

	const inspector = (
		<>
			<FieldSettingsPanel label={ label } setAttributes={ setAttributes }>
				<TextControl
					label={ __( 'Placeholder', 'presswow-forms' ) }
					value={ attributes.placeholder || '' }
					onChange={ bindAttr( setAttributes, 'placeholder' ) }
				/>
				<ToggleControl
					label={ __( 'Show placeholder option', 'presswow-forms' ) }
					help={ __(
						'Adds a leading prompt option, separate from any default selection.',
						'presswow-forms'
					) }
					checked={ showPlaceholder }
					onChange={ bindAttr( setAttributes, 'showPlaceholder' ) }
				/>
				<ChoiceDefaultSettings
					attributes={ attributes }
					clientId={ clientId }
					dropdown
					options={ options }
					setAttributes={ setAttributes }
				/>
			</FieldSettingsPanel>
			<PanelBody
				className="pwforms-dropdown-options-panel"
				title={ __( 'Options', 'presswow-forms' ) }
			>
				<p className="pwforms-dropdown-options__count">
					{ sprintf(
						/* translators: %d: Number of dropdown options. */
						_n(
							'%d option',
							'%d options',
							options.length,
							'presswow-forms'
						),
						options.length
					) }
				</p>
				<Button
					ref={ optionsButtonRef }
					className="pwforms-dropdown-options__open"
					variant="secondary"
					onClick={ () => setOptionsOpen( true ) }
					aria-haspopup="dialog"
					__next40pxDefaultSize
				>
					{ __( 'Manage options', 'presswow-forms' ) }
				</Button>
			</PanelBody>
		</>
	);

	return (
		<>
			<FieldShell
				attributes={ attributes }
				clientId={ clientId }
				fieldType="dropdown"
				setAttributes={ setAttributes }
				inspector={ inspector }
			>
				<div className="pwforms-field pwforms-field--dropdown">
					<PlainRichText
						className="pwforms-field__label"
						onChange={ bindAttr( setAttributes, 'label' ) }
						placeholder={ __( 'Choose one', 'presswow-forms' ) }
						value={ label }
					/>
					<div
						className="pwforms-field__control pwforms-dropdown-editor__control"
						role="group"
						aria-label={ sprintf(
							/* translators: %s: field label. */
							__( 'Options for %s', 'presswow-forms' ),
							getAccessibleFieldName(
								label,
								attributes.fieldKey,
								__( 'Choose one', 'presswow-forms' )
							)
						) }
					>
						<DropdownPreview
							selectedOption={ resolveChoicePreview(
								options,
								attributes
							) }
							showPlaceholder={ showPlaceholder }
							placeholder={ attributes.placeholder }
							setAttributes={ setAttributes }
						/>
					</div>
				</div>
			</FieldShell>
			{ optionsOpen && (
				<DropdownOptionsModal
					options={ attributes.options }
					defaultValue={
						isCustom ? '' : attributes.defaultValue || ''
					}
					onApply={ ( patch ) => {
						setAttributes(
							isCustom
								? {
										...patch,
										defaultValue:
											attributes.defaultValue || '',
									}
								: patch
						);
						setOptionsOpen( false );
					} }
					onCancel={ () => setOptionsOpen( false ) }
				/>
			) }
		</>
	);
};

registerBlockType( 'pwforms/single-checkbox', {
	icon: iconCheckbox,
	edit: SingleCheckboxEdit,
	save,
} );

[
	{
		name: 'pwforms/multiple-checkboxes',
		icon: iconCheckboxes,
		inputType: 'checkbox',
		minimum: 1,
		placeholder: __( 'Options', 'presswow-forms' ),
		optionAriaLabel: ( label ) =>
			sprintf(
				/* translators: %s: field or option label. */
				__( 'Checked by default: %s', 'presswow-forms' ),
				label
			),
	},
	{
		name: 'pwforms/radio-buttons',
		icon: iconRadio,
		inputType: 'radio',
		minimum: 2,
		placeholder: __( 'Choose one', 'presswow-forms' ),
		optionAriaLabel: ( label ) =>
			sprintf(
				/* translators: %s: option label. */
				__( 'Default option: %s', 'presswow-forms' ),
				label
			),
	},
].forEach( ( config ) => {
	registerBlockType( config.name, {
		icon: config.icon,
		transforms: choiceTransforms( config.name ),
		edit: ( props ) => (
			<ChoiceGroupFieldEdit { ...props } config={ config } />
		),
		save,
	} );
} );

registerBlockType( 'pwforms/dropdown', {
	icon: iconDropdown,
	transforms: choiceTransforms( 'pwforms/dropdown' ),
	edit: DropdownEdit,
	save,
} );
