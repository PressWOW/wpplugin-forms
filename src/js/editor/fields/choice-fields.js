import { createBlock, registerBlockType } from '@wordpress/blocks';
import { RichText } from '@wordpress/block-editor';
import {
	Button,
	PanelBody,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	iconCheckbox,
	iconCheckboxes,
	iconDropdown,
	iconRadio,
} from '../icons';
import { VStack } from '../compat/experimental-components';
import {
	ChoiceOptionsPanel,
	ChoiceDefaultSettings,
	emptyFormats,
	FieldShell,
	getAccessibleFieldName,
	getAccessibleLabel,
	getChoiceOptions,
	isCalculatedDefault,
	matchChoiceOption,
	MultipleCheckboxSettings,
	sharedChoiceAttributes,
	useInheritedLabelPosition,
} from './shared';
import { ValidationPanel } from '../validation/ValidationPanel';
import {
	DropdownOptionsModal,
	normalizeDropdownOptionValue,
} from './DropdownOptionsModal';
import {
	choiceOptionLabelControlId,
	choiceOptionLabelErrorId,
	diagnoseChoiceOptionValues,
} from './choice-option-diagnostics';

registerBlockType( 'pwforms/single-checkbox', {
	icon: iconCheckbox,
	edit: function SingleCheckboxEdit( {
		attributes,
		setAttributes,
		clientId,
	} ) {
		const label = attributes.label ?? '';
		const labelPosition = useInheritedLabelPosition( clientId );
		const repairedBlankValue = useRef( false );
		const checkedValue =
			typeof attributes.value === 'string' &&
			attributes.value.trim() !== ''
				? attributes.value
				: 'yes';

		useEffect( () => {
			if ( checkedValue === attributes.value ) {
				repairedBlankValue.current = false;
				return;
			}
			if ( repairedBlankValue.current ) {
				return;
			}

			repairedBlankValue.current = true;
			setAttributes( { value: checkedValue } );
		}, [ attributes.value, checkedValue, setAttributes ] );

		return (
			<FieldShell
				labelPosition={ labelPosition }
				title={ __( 'Single Checkbox', 'presswow-forms' ) }
				inspector={
					<>
						<PanelBody
							title={ __( 'Settings', 'presswow-forms' ) }
							initialOpen
						>
							<VStack spacing={ 4 }>
								<TextControl
									label={ __( 'Label', 'presswow-forms' ) }
									value={ label }
									onChange={ ( nextLabel ) =>
										setAttributes( { label: nextLabel } )
									}
								/>
								<ToggleControl
									label={ __(
										'Checked by default',
										'presswow-forms'
									) }
									checked={ !! attributes.defaultChecked }
									onChange={ ( defaultChecked ) =>
										setAttributes( { defaultChecked } )
									}
								/>
							</VStack>
						</PanelBody>
						<PanelBody title={ __( 'Checkbox', 'presswow-forms' ) }>
							<VStack spacing={ 4 }>
								<TextControl
									label={ __( 'Value', 'presswow-forms' ) }
									value={ checkedValue }
									onChange={ ( value ) =>
										setAttributes( {
											value:
												value.trim() === ''
													? 'yes'
													: value,
										} )
									}
								/>
							</VStack>
						</PanelBody>
						<ValidationPanel
							attributes={ attributes }
							clientId={ clientId }
							fieldType="single-checkbox"
							setAttributes={ setAttributes }
						/>
					</>
				}
			>
				<div className="pwforms-field pwforms-field--single-checkbox">
					<input
						aria-hidden="true"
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
						onClick={ ( event ) => event.preventDefault() }
						readOnly
						tabIndex={ -1 }
						type="checkbox"
						value={ checkedValue }
					/>
					<RichText
						allowedFormats={ emptyFormats }
						className="pwforms-field__label"
						onChange={ ( nextLabel ) =>
							setAttributes( { label: nextLabel } )
						}
						placeholder={ __( 'I agree', 'presswow-forms' ) }
						tagName="span"
						value={ label }
					/>
				</div>
			</FieldShell>
		);
	},
	save: () => null,
} );

const choiceTransformsTo = ( source, targets ) => ( {
	to: targets.map( ( target ) => ( {
		type: 'block',
		blocks: [ target ],
		transform: ( attributes ) =>
			createBlock(
				target,
				sharedChoiceAttributes( attributes, source, target )
			),
	} ) ),
} );

registerBlockType( 'pwforms/multiple-checkboxes', {
	icon: iconCheckboxes,
	transforms: choiceTransformsTo( 'pwforms/multiple-checkboxes', [
		'pwforms/radio-buttons',
		'pwforms/dropdown',
	] ),
	edit: function MultipleCheckboxesEdit( {
		attributes,
		setAttributes,
		clientId,
	} ) {
		const fieldLabel = attributes.label ?? '';
		const labelPosition = useInheritedLabelPosition( clientId );
		const options = getChoiceOptions( attributes.options, 1 );
		const optionDiagnostics = diagnoseChoiceOptionValues( options );

		const updateOption = ( index, patch ) => {
			const next = options.map( ( option, optionIndex ) =>
				optionIndex === index ? { ...option, ...patch } : option
			);
			setAttributes( { options: next } );
		};

		return (
			<FieldShell
				labelPosition={ labelPosition }
				title={ __( 'Multiple Checkboxes', 'presswow-forms' ) }
				inspector={
					<>
						<MultipleCheckboxSettings
							attributes={ attributes }
							options={ options }
							setAttributes={ setAttributes }
						/>
						<ChoiceOptionsPanel
							clientId={ clientId }
							minimum={ 1 }
							options={ options }
							setAttributes={ setAttributes }
						/>
						<ValidationPanel
							attributes={ attributes }
							clientId={ clientId }
							fieldType="multiple-checkboxes"
							setAttributes={ setAttributes }
						/>
					</>
				}
			>
				<fieldset
					aria-label={
						getAccessibleLabel( fieldLabel )
							? undefined
							: getAccessibleFieldName(
									fieldLabel,
									attributes.fieldKey,
									__( 'Options', 'presswow-forms' )
								)
					}
					className="pwforms-field pwforms-field--multiple-checkboxes"
				>
					{ /* Legend follows the form label position (point 12b):
					    mirrors Form_Renderer — left puts the legend in the label
					    column, top stacks it above, with options grid-laid in
					    `.pwforms-field__choices`. */ }
					<RichText
						allowedFormats={ emptyFormats }
						className="pwforms-field__label"
						onChange={ ( label ) => setAttributes( { label } ) }
						placeholder={ __( 'Options', 'presswow-forms' ) }
						tagName="legend"
						value={ fieldLabel }
					/>
					<div className="pwforms-field__choices">
						{ options.map( ( option, index ) => {
							const labelError =
								optionDiagnostics.fields[ index ]?.label;
							const labelErrorId = choiceOptionLabelErrorId(
								clientId,
								index
							);
							return (
								<div
									className="pwforms-field__choice"
									key={ index }
								>
									<input
										aria-hidden="true"
										aria-label={ sprintf(
											/* translators: %s: field or option label. */
											__(
												'Checked by default: %s',
												'presswow-forms'
											),
											getAccessibleLabel(
												option.label,
												__(
													'Untitled option',
													'presswow-forms'
												)
											)
										) }
										checked={ !! option.defaultChecked }
										onClick={ ( event ) =>
											event.preventDefault()
										}
										readOnly
										tabIndex={ -1 }
										type="checkbox"
										value={ option.value || '' }
									/>
									<RichText
										allowedFormats={ emptyFormats }
										aria-describedby={
											labelError
												? labelErrorId
												: undefined
										}
										aria-invalid={ !! labelError }
										id={ choiceOptionLabelControlId(
											clientId,
											index
										) }
										onChange={ ( label ) =>
											updateOption( index, { label } )
										}
										placeholder={ __(
											'Option label',
											'presswow-forms'
										) }
										tagName="span"
										value={ option.label || '' }
									/>
									{ labelError && (
										<span
											className="pwforms-options-table__error"
											id={ labelErrorId }
											role="alert"
										>
											{ labelError }
										</span>
									) }
								</div>
							);
						} ) }
					</div>
				</fieldset>
			</FieldShell>
		);
	},
	save: () => null,
} );

registerBlockType( 'pwforms/radio-buttons', {
	icon: iconRadio,
	transforms: choiceTransformsTo( 'pwforms/radio-buttons', [
		'pwforms/dropdown',
		'pwforms/multiple-checkboxes',
	] ),
	edit: function RadioButtonsEdit( { attributes, setAttributes, clientId } ) {
		const fieldLabel = attributes.label ?? '';
		const labelPosition = useInheritedLabelPosition( clientId );
		const options = getChoiceOptions( attributes.options, 2 );
		const optionDiagnostics = diagnoseChoiceOptionValues( options );
		const isCustom = attributes.defaultMode === 'custom';
		const previewDefault =
			isCustom && isCalculatedDefault( attributes.defaultValue )
				? null
				: matchChoiceOption( options, attributes.defaultValue );

		const updateOption = ( index, patch ) => {
			const next = options.map( ( option, optionIndex ) =>
				optionIndex === index ? { ...option, ...patch } : option
			);
			setAttributes( { options: next } );
		};

		return (
			<FieldShell
				labelPosition={ labelPosition }
				title={ __( 'Radio Buttons', 'presswow-forms' ) }
				inspector={
					<>
						<PanelBody
							title={ __( 'Settings', 'presswow-forms' ) }
							initialOpen
						>
							<VStack spacing={ 4 }>
								<TextControl
									label={ __( 'Label', 'presswow-forms' ) }
									value={ fieldLabel }
									onChange={ ( label ) =>
										setAttributes( { label } )
									}
								/>
								<ChoiceDefaultSettings
									attributes={ attributes }
									clientId={ clientId }
									options={ options }
									setAttributes={ setAttributes }
								/>
							</VStack>
						</PanelBody>
						<ChoiceOptionsPanel
							clientId={ clientId }
							defaultMode={ attributes.defaultMode || 'option' }
							defaultValue={ attributes.defaultValue }
							minimum={ 2 }
							options={ options }
							setAttributes={ setAttributes }
						/>
						<ValidationPanel
							attributes={ attributes }
							clientId={ clientId }
							fieldType="radio-buttons"
							setAttributes={ setAttributes }
						/>
					</>
				}
			>
				<fieldset
					aria-label={
						getAccessibleLabel( fieldLabel )
							? undefined
							: getAccessibleFieldName(
									fieldLabel,
									attributes.fieldKey,
									__( 'Choose one', 'presswow-forms' )
								)
					}
					className="pwforms-field pwforms-field--radio-buttons"
				>
					{ /* Legend follows the form label position (point 12b):
					    mirrors Form_Renderer — left puts the legend in the label
					    column, top stacks it above, with options grid-laid in
					    `.pwforms-field__choices`. */ }
					<RichText
						allowedFormats={ emptyFormats }
						className="pwforms-field__label"
						onChange={ ( label ) => setAttributes( { label } ) }
						placeholder={ __( 'Choose one', 'presswow-forms' ) }
						tagName="legend"
						value={ fieldLabel }
					/>
					<div className="pwforms-field__choices">
						{ options.map( ( option, index ) => {
							const labelError =
								optionDiagnostics.fields[ index ]?.label;
							const labelErrorId = choiceOptionLabelErrorId(
								clientId,
								index
							);
							return (
								<div
									className="pwforms-field__choice"
									key={ index }
								>
									<input
										aria-hidden="true"
										aria-label={ sprintf(
											/* translators: %s: option label. */
											__(
												'Default option: %s',
												'presswow-forms'
											),
											getAccessibleLabel(
												option.label,
												__(
													'Untitled option',
													'presswow-forms'
												)
											)
										) }
										checked={ previewDefault === option }
										onClick={ ( event ) =>
											event.preventDefault()
										}
										readOnly
										tabIndex={ -1 }
										type="radio"
										value={ option.value || '' }
									/>
									<RichText
										allowedFormats={ emptyFormats }
										aria-describedby={
											labelError
												? labelErrorId
												: undefined
										}
										aria-invalid={ !! labelError }
										id={ choiceOptionLabelControlId(
											clientId,
											index
										) }
										onChange={ ( label ) =>
											updateOption( index, { label } )
										}
										placeholder={ __(
											'Option label',
											'presswow-forms'
										) }
										tagName="span"
										value={ option.label || '' }
									/>
									{ labelError && (
										<span
											className="pwforms-options-table__error"
											id={ labelErrorId }
											role="alert"
										>
											{ labelError }
										</span>
									) }
								</div>
							);
						} ) }
					</div>
				</fieldset>
			</FieldShell>
		);
	},
	save: () => null,
} );

registerBlockType( 'pwforms/dropdown', {
	icon: iconDropdown,
	transforms: choiceTransformsTo( 'pwforms/dropdown', [
		'pwforms/radio-buttons',
		'pwforms/multiple-checkboxes',
	] ),
	edit: function DropdownEdit( { attributes, setAttributes, clientId } ) {
		const label = attributes.label ?? '';
		const labelPosition = useInheritedLabelPosition( clientId );
		const options = getChoiceOptions( attributes.options, 2 );
		// Default true: only an explicit false hides the placeholder option.
		const showPlaceholder = attributes.showPlaceholder !== false;
		const isCustom = attributes.defaultMode === 'custom';
		const [ optionsOpen, setOptionsOpen ] = useState( false );
		const optionsButtonRef = useRef( null );
		const optionsWereOpen = useRef( false );
		const selectedOption =
			isCustom && isCalculatedDefault( attributes.defaultValue )
				? null
				: matchChoiceOption( options, attributes.defaultValue );
		const previewValue = selectedOption
			? normalizeDropdownOptionValue( selectedOption.label ) ||
				__( 'Untitled option', 'presswow-forms' )
			: '';
		let previewControl = (
			<span className="pwforms-dropdown-editor__value" />
		);
		if ( showPlaceholder ) {
			previewControl = (
				<RichText
					allowedFormats={ emptyFormats }
					className="pwforms-dropdown-editor__option is-placeholder"
					onChange={ ( placeholder ) =>
						setAttributes( { placeholder } )
					}
					placeholder={ __( 'Choose an option', 'presswow-forms' ) }
					tagName="div"
					value={ attributes.placeholder || '' }
				/>
			);
		}
		if ( selectedOption ) {
			previewControl = (
				<span className="pwforms-dropdown-editor__value">
					{ previewValue }
				</span>
			);
		}

		useEffect( () => {
			if ( optionsWereOpen.current && ! optionsOpen ) {
				optionsButtonRef.current?.focus();
			}
			optionsWereOpen.current = optionsOpen;
		}, [ optionsOpen ] );

		return (
			<>
				<FieldShell
					labelPosition={ labelPosition }
					title={ __( 'Dropdown', 'presswow-forms' ) }
					inspector={
						<>
							<PanelBody
								title={ __( 'Settings', 'presswow-forms' ) }
								initialOpen
							>
								<VStack spacing={ 4 }>
									<TextControl
										label={ __(
											'Label',
											'presswow-forms'
										) }
										value={ label }
										onChange={ ( nextLabel ) =>
											setAttributes( {
												label: nextLabel,
											} )
										}
									/>
									<TextControl
										label={ __(
											'Placeholder',
											'presswow-forms'
										) }
										value={ attributes.placeholder || '' }
										onChange={ ( placeholder ) =>
											setAttributes( { placeholder } )
										}
									/>
									<ToggleControl
										label={ __(
											'Show placeholder option',
											'presswow-forms'
										) }
										help={ __(
											'Adds a leading prompt option, separate from any default selection.',
											'presswow-forms'
										) }
										checked={ showPlaceholder }
										onChange={ ( next ) =>
											setAttributes( {
												showPlaceholder: next,
											} )
										}
									/>
									<ChoiceDefaultSettings
										attributes={ attributes }
										clientId={ clientId }
										dropdown
										options={ options }
										setAttributes={ setAttributes }
									/>
								</VStack>
							</PanelBody>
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
							<ValidationPanel
								attributes={ attributes }
								clientId={ clientId }
								fieldType="dropdown"
								setAttributes={ setAttributes }
							/>
						</>
					}
				>
					<div className="pwforms-field pwforms-field--dropdown">
						{ /* A <select> keeps its VISIBLE label in every label
					    position (no placeholder text) — mirrors Form_Renderer. */ }
						<RichText
							allowedFormats={ emptyFormats }
							className="pwforms-field__label"
							onChange={ ( nextLabel ) =>
								setAttributes( { label: nextLabel } )
							}
							placeholder={ __( 'Choose one', 'presswow-forms' ) }
							tagName="span"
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
							{ previewControl }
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
	},
	save: () => null,
} );
