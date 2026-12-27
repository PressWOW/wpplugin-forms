import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	BaseControl,
	Button,
	CheckboxControl,
	Notice,
	PanelBody,
	SelectControl,
	TextControl,
	useBaseControlProps,
} from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { useMemo } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { iconChevronDown, iconChevronUp, iconPlus, iconTrash } from '../icons';
import { Grid, HStack, VStack } from '../compat/experimental-components';
import { getFormColumnsLabelPosition } from '../extensions/form-columns';
import { normalizeLabelPosition } from '../settings/label-position';
import { FormulaTextControl } from '../formulas/FormulaTextControl';
import { createFieldFormulaContextSelector } from '../formulas/field-formula-selector';
import { semanticPurposeControlProps } from './semantic-purpose';
import {
	choiceOptionValueControlId,
	choiceOptionValueErrorId,
	diagnoseChoiceOptionValues,
	normalizeChoiceOptionValue,
} from './choice-option-diagnostics';
import { getAccessibleLabel } from './accessible-name';

export { getAccessibleFieldName, getAccessibleLabel } from './accessible-name';

const config = window.pwformsEditorConfig || {
	restNamespace: '/pwforms/v1',
	formPostType: 'pwforms_form',
	metaKeys: {
		redirectUrl: '_pwforms_redirect_url',
		recipientEmail: '_pwforms_recipient_email',
		emailSubject: '_pwforms_email_subject',
		labelPosition: '_pwforms_label_position',
	},
	labelPositions: [ 'left', 'top', 'inside' ],
};
export const emptyFormats = [];
export const useInheritedLabelPosition = ( clientId ) =>
	useSelect(
		( select ) => {
			const blockEditor = select( 'core/block-editor' );
			const editor = select( 'core/editor' );
			const meta = editor.getEditedPostAttribute( 'meta' ) || {};
			const parents = blockEditor.getBlockParents( clientId ) || [];

			for ( let index = parents.length - 1; index >= 0; index-- ) {
				const parent = blockEditor.getBlock( parents[ index ] );
				if ( parent?.name === 'core/columns' ) {
					const override = getFormColumnsLabelPosition(
						parent.attributes
					);
					if ( override && override !== 'inherit' ) {
						return override;
					}
				}
			}

			return normalizeLabelPosition(
				meta[ config.metaKeys.labelPosition ] || 'left'
			);
		},
		[ clientId ]
	);

export const FieldShell = ( { children, inspector, labelPosition } ) => {
	const blockProps = useBlockProps( {
		className: `pwforms-field-editor pwforms-form--label-${ labelPosition }`,
	} );

	return (
		<div { ...blockProps }>
			<InspectorControls>{ inspector }</InspectorControls>
			{ children }
		</div>
	);
};
const defaultChoiceOptions = [
	{
		value: 'option-1',
		label: __( 'Option 1', 'presswow-forms' ),
		defaultChecked: false,
	},
	{
		value: 'option-2',
		label: __( 'Option 2', 'presswow-forms' ),
		defaultChecked: false,
	},
];

export const getChoiceOptions = ( options, minimum = 1 ) => {
	const current =
		Array.isArray( options ) && options.length
			? options
			: defaultChoiceOptions.slice( 0, minimum );
	return current.length >= minimum
		? current
		: [
				...current,
				...defaultChoiceOptions.slice( current.length, minimum ),
			];
};

// Immutably move an option row from one index to another. Out-of-range moves
// (past either end) are no-ops, so the up/down controls can call it freely.
// Exported as a pure seam so the reorder bounds are unit-testable.
export const moveOption = ( options, from, to ) => {
	if ( to < 0 || to >= options.length ) {
		return options;
	}
	const next = [ ...options ];
	const [ moved ] = next.splice( from, 1 );
	next.splice( to, 0, moved );
	return next;
};

// The options table editor (point 12a). A tidy, spreadsheet-like grid with
// Two aligned columns — Label | Value — plus a per-row action
// cluster (move up / move down / remove) and an add-row button. Built from
// @wordpress/components primitives: __experimentalGrid lays the columns out so
// the header captions and every input align to the same tracks (a real CSS
// grid, not stacked ad-hoc controls); BaseControl gives the panel its label.
//
// `minimum` (1 for checkboxes, 2 for radio/dropdown) gates the remove control
// so a field never drops below its sensible floor. Value auto-derives from the
// label when left blank (mirrors how field keys derive from labels): the server
// drops a blank-value option, so an explicit value is encouraged but the Add
// button seeds one and the placeholder hints the derive-from-label behaviour.
export const ChoiceOptionsPanel = ( {
	clientId,
	defaultMode,
	defaultValue,
	minimum = 1,
	options,
	setAttributes,
} ) => {
	const diagnostics = diagnoseChoiceOptionValues( options );
	// No `label` here: the enclosing PanelBody is already titled "Options", so a
	// BaseControl label would duplicate that caption. Visible option labels are
	// edited in the canvas; this table identifies each row and owns only the
	// submitted value, default state, and row actions. The help text is associated
	// with the table via the
	// generated id from useBaseControlProps.
	const { baseControlProps } = useBaseControlProps( {
		help: __(
			'Edit labels in the form. Values are stored on submit.',
			'presswow-forms'
		),
	} );

	const updateOption = ( index, patch ) => {
		const option = options[ index ];
		const firstSelectedIndex = options.findIndex(
			( candidate ) =>
				String( candidate.value ?? '' ) === String( defaultValue ?? '' )
		);
		const attributesPatch = {
			options: options.map( ( candidate, optionIndex ) =>
				optionIndex === index ? { ...candidate, ...patch } : candidate
			),
		};
		const nextValue = Object.prototype.hasOwnProperty.call( patch, 'value' )
			? String( patch.value ?? '' )
			: null;
		const normalizedNext =
			null === nextValue ? '' : normalizeChoiceOptionValue( nextValue );
		const collidesWithOtherOption =
			null !== nextValue &&
			options.some(
				( candidate, optionIndex ) =>
					optionIndex !== index &&
					( String( candidate?.value ?? '' ) === nextValue ||
						( '' !== normalizedNext &&
							normalizeChoiceOptionValue( candidate?.value ) ===
								normalizedNext ) )
			);
		if (
			defaultMode === 'option' &&
			index === firstSelectedIndex &&
			null !== nextValue &&
			String( defaultValue ?? '' ) === String( option?.value ?? '' ) &&
			! collidesWithOtherOption
		) {
			attributesPatch.defaultValue = nextValue;
		}
		setAttributes( attributesPatch );
	};
	const removeOption = ( index ) => {
		const firstSelectedIndex = options.findIndex(
			( option ) =>
				String( option.value ?? '' ) === String( defaultValue ?? '' )
		);
		const attributesPatch = {
			options: options.filter(
				( ignored, optionIndex ) => optionIndex !== index
			),
		};
		if ( defaultMode === 'option' && index === firstSelectedIndex ) {
			attributesPatch.defaultValue = '';
		}
		setAttributes( attributesPatch );
	};

	// Label + Value share the flexible space; the actions track is
	// FIXED (and kept narrow) so the header captions and every row land on the
	// SAME column edges — each Grid (head + rows) is a separate grid instance,
	// so `auto` tracks would drift between them. The Label/Value inputs keep the
	// lion's share of the narrow Inspector width.
	const columns = 'minmax(0, 1fr) minmax(0, 1fr) 5rem';

	return (
		<PanelBody
			title={ __( 'Options', 'presswow-forms' ) }
			initialOpen={ ! diagnostics.isValid }
		>
			<BaseControl { ...baseControlProps }>
				{ ! diagnostics.isValid && (
					<Notice status="error" isDismissible={ false }>
						{ __(
							'Each option needs a visible label and a unique submitted value. Fix the highlighted rows to save this form.',
							'presswow-forms'
						) }
					</Notice>
				) }
				<div className="pwforms-options-table">
					<Grid
						className="pwforms-options-table__head"
						templateColumns={ columns }
						alignment="center"
						gap={ 1 }
					>
						<span className="pwforms-options-table__col">
							{ __( 'Label', 'presswow-forms' ) }
						</span>
						<span className="pwforms-options-table__col">
							{ __( 'Value', 'presswow-forms' ) }
						</span>
						<span
							className="pwforms-options-table__col"
							aria-hidden="true"
						/>
					</Grid>

					{ options.map( ( option, index ) => {
						const error = diagnostics.fields[ index ]?.value;
						const controlId = choiceOptionValueControlId(
							clientId,
							index
						);
						const errorId = choiceOptionValueErrorId(
							clientId,
							index
						);
						return (
							<Grid
								key={ index }
								className="pwforms-options-table__row"
								templateColumns={ columns }
								alignment="center"
								gap={ 1 }
							>
								<span className="pwforms-options-table__label">
									{ option.label ||
										__(
											'Untitled option',
											'presswow-forms'
										) }
								</span>
								<div className="pwforms-options-table__value">
									<TextControl
										id={ controlId }
										aria-describedby={
											error ? errorId : undefined
										}
										aria-invalid={ !! error }
										label={ __(
											'Option value',
											'presswow-forms'
										) }
										hideLabelFromVision
										placeholder={
											option.label ||
											__( 'Value', 'presswow-forms' )
										}
										value={ option.value || '' }
										onChange={ ( value ) =>
											updateOption( index, { value } )
										}
									/>
									{ error && (
										<p
											id={ errorId }
											className="pwforms-options-table__error"
										>
											{ error }
										</p>
									) }
								</div>
								<HStack
									className="pwforms-options-table__actions"
									spacing={ 0 }
									justify="flex-end"
									expanded={ false }
								>
									<Button
										icon={ iconChevronUp }
										size="small"
										label={ __(
											'Move up',
											'presswow-forms'
										) }
										disabled={ 0 === index }
										onClick={ () =>
											setAttributes( {
												options: moveOption(
													options,
													index,
													index - 1
												),
											} )
										}
									/>
									<Button
										icon={ iconChevronDown }
										size="small"
										label={ __(
											'Move down',
											'presswow-forms'
										) }
										disabled={
											index === options.length - 1
										}
										onClick={ () =>
											setAttributes( {
												options: moveOption(
													options,
													index,
													index + 1
												),
											} )
										}
									/>
									<Button
										icon={ iconTrash }
										size="small"
										isDestructive
										label={ __(
											'Remove option',
											'presswow-forms'
										) }
										disabled={ options.length <= minimum }
										onClick={ () => removeOption( index ) }
									/>
								</HStack>
							</Grid>
						);
					} ) }

					<Button
						className="pwforms-options-table__add"
						variant="secondary"
						icon={ iconPlus }
						__next40pxDefaultSize
						onClick={ () =>
							setAttributes( {
								options: [
									...options,
									{
										value: `option-${ options.length + 1 }`,
										label: `${ __(
											'Option',
											'presswow-forms'
										) } ${ options.length + 1 }`,
										defaultChecked: false,
									},
								],
							} )
						}
					>
						{ __( 'Add option', 'presswow-forms' ) }
					</Button>
				</div>
			</BaseControl>
		</PanelBody>
	);
};

export const useFieldFormulaContext = ( clientId, source = '' ) => {
	const selector = useMemo(
		() => createFieldFormulaContextSelector( clientId, source ),
		[ clientId, source ]
	);
	return useSelect( selector, [ selector ] );
};

export const TextFieldSettings = ( {
	attributes,
	blockType = 'textfield',
	clientId,
	setAttributes,
} ) => {
	const formula = useFieldFormulaContext( clientId, attributes.defaultValue );
	const password = attributes.inputType === 'password';
	const inputType =
		blockType === 'textarea' ? 'textarea' : attributes.inputType || 'text';

	return (
		<PanelBody title={ __( 'Settings', 'presswow-forms' ) } initialOpen>
			<VStack spacing={ 4 }>
				<TextControl
					label={ __( 'Label', 'presswow-forms' ) }
					value={ attributes.label || '' }
					onChange={ ( label ) => setAttributes( { label } ) }
				/>
				{ ! password && (
					<SelectControl
						{ ...semanticPurposeControlProps( {
							blockType,
							inputType,
							purpose: attributes.semanticPurpose,
							onChange: ( semanticPurpose ) =>
								setAttributes( { semanticPurpose } ),
						} ) }
					/>
				) }
				<TextControl
					label={ __( 'Placeholder', 'presswow-forms' ) }
					value={ attributes.placeholder || '' }
					onChange={ ( placeholder ) =>
						setAttributes( { placeholder } )
					}
				/>
				{ password ? (
					<SelectControl
						label={ __( 'Autocomplete', 'presswow-forms' ) }
						value={
							[
								'current-password',
								'new-password',
								'off',
							].includes( attributes.autocomplete )
								? attributes.autocomplete
								: 'off'
						}
						options={ [
							{
								label: __( 'Off', 'presswow-forms' ),
								value: 'off',
							},
							{
								label: __(
									'Current password',
									'presswow-forms'
								),
								value: 'current-password',
							},
							{
								label: __( 'New password', 'presswow-forms' ),
								value: 'new-password',
							},
						] }
						onChange={ ( autocomplete ) =>
							setAttributes( { autocomplete, defaultValue: '' } )
						}
					/>
				) : (
					<FormulaTextControl
						allowFormulas
						label={ __( 'Default value', 'presswow-forms' ) }
						value={ attributes.defaultValue || '' }
						onChange={ ( defaultValue ) =>
							setAttributes( { defaultValue } )
						}
						choices={ formula.choices }
						diagnostics={ formula.diagnostics }
					/>
				) }
			</VStack>
		</PanelBody>
	);
};

export const MultipleCheckboxSettings = ( {
	attributes,
	options,
	setAttributes,
} ) => {
	const updateDefault = ( index, defaultChecked ) =>
		setAttributes( {
			options: options.map( ( option, optionIndex ) =>
				optionIndex === index ? { ...option, defaultChecked } : option
			),
		} );

	return (
		<PanelBody title={ __( 'Settings', 'presswow-forms' ) } initialOpen>
			<VStack spacing={ 4 }>
				<TextControl
					label={ __( 'Label', 'presswow-forms' ) }
					value={ attributes.label || '' }
					onChange={ ( label ) => setAttributes( { label } ) }
				/>
				{ options.map( ( option, index ) => (
					<CheckboxControl
						key={ index }
						label={ sprintf(
							/* translators: %s: option label. */
							__( 'Default: %s', 'presswow-forms' ),
							getAccessibleLabel(
								option.label,
								__( 'Untitled option', 'presswow-forms' )
							)
						) }
						checked={ !! option.defaultChecked }
						onChange={ ( checked ) =>
							updateDefault( index, checked )
						}
					/>
				) ) }
			</VStack>
		</PanelBody>
	);
};

export const matchChoiceOption = ( options, source ) => {
	const value = String( source ?? '' );
	if ( '' === value ) {
		return null;
	}
	const list = Array.isArray( options ) ? options : [];
	return (
		list.find( ( option ) => String( option.value ?? '' ) === value ) ||
		list.find( ( option ) => String( option.label ?? '' ) === value ) ||
		null
	);
};

export const isCalculatedDefault = ( source ) => {
	const value = String( source ?? '' );
	return (
		value.startsWith( '=' ) ||
		value.includes( '(=' ) ||
		/%[^%]+%/u.test( value )
	);
};

export const ChoiceDefaultSettings = ( {
	attributes,
	clientId,
	dropdown = false,
	options,
	setAttributes,
} ) => {
	const isCustom = attributes.defaultMode === 'custom';
	const selected = isCustom
		? 'custom'
		: matchChoiceOption( options, attributes.defaultValue );
	let selectorValue = 'none';
	if ( dropdown && attributes.showPlaceholder !== false ) {
		selectorValue = 'placeholder';
	}
	if ( selected ) {
		selectorValue = `option:${ options.indexOf( selected ) }`;
	}
	if ( isCustom ) {
		selectorValue = 'custom';
	}
	const formula = useFieldFormulaContext(
		clientId,
		isCustom ? attributes.defaultValue : ''
	);
	const selectorOptions = [
		...( dropdown && attributes.showPlaceholder !== false
			? [
					{
						label: __( 'Placeholder', 'presswow-forms' ),
						value: 'placeholder',
					},
				]
			: [
					{
						label: __( 'No default', 'presswow-forms' ),
						value: 'none',
					},
				] ),
		...options.map( ( option, index ) => ( {
			label:
				getAccessibleLabel( option.label ) ||
				__( 'Untitled option', 'presswow-forms' ),
			value: `option:${ index }`,
		} ) ),
		{ label: __( 'Custom', 'presswow-forms' ), value: 'custom' },
	];
	const updateSelection = ( next ) => {
		if ( next === 'custom' ) {
			setAttributes( { defaultMode: 'custom' } );
			return;
		}
		if ( next === 'placeholder' || next === 'none' ) {
			setAttributes( { defaultMode: 'option', defaultValue: '' } );
			return;
		}
		const index = Number.parseInt( next.slice( 'option:'.length ), 10 );
		setAttributes( {
			defaultMode: 'option',
			defaultValue: String( options[ index ]?.value ?? '' ),
		} );
	};

	return (
		<>
			<SelectControl
				label={ __( 'Default value', 'presswow-forms' ) }
				value={ selectorValue }
				options={ selectorOptions }
				onChange={ updateSelection }
			/>
			{ isCustom && (
				<FormulaTextControl
					allowFormulas
					label={ __( 'Custom default value', 'presswow-forms' ) }
					value={ attributes.defaultValue || '' }
					onChange={ ( defaultValue ) =>
						setAttributes( { defaultValue } )
					}
					choices={ formula.choices }
					diagnostics={ formula.diagnostics }
				/>
			) }
		</>
	);
};

// Attributes shared by textfield and textarea, carried across transforms.
// `validationRules` is the only configurable validation source.
export const sharedTextAttributes = ( attributes ) => ( {
	fieldKey: attributes.fieldKey,
	label: attributes.label,
	placeholder: attributes.placeholder,
	defaultValue: attributes.defaultValue,
	validationRules: attributes.validationRules,
	visibilityCondition: attributes.visibilityCondition,
	semanticPurpose: attributes.semanticPurpose,
} );

// Attributes carried between the three choice blocks. Multiple Checkboxes
// stores defaults per option, while Radio Buttons and Dropdown store one value
// on the block. Transform at that representation boundary instead of copying
// an attribute the source block does not own.
export const sharedChoiceAttributes = ( attributes, source, target ) => {
	const sourceOptions = Array.isArray( attributes.options )
		? attributes.options
		: undefined;
	let defaultValue = attributes.defaultValue;
	let defaultMode = attributes.defaultMode;

	if ( source === 'pwforms/multiple-checkboxes' ) {
		const selected = sourceOptions?.find( ( option ) =>
			Boolean( option.defaultChecked )
		);
		defaultValue = selected ? String( selected.value ?? '' ) : '';
		defaultMode = 'option';
	}

	let matchedDefault = false;
	const options = sourceOptions?.map( ( option ) => {
		const transformed = {
			value: option.value,
			label: option.label,
		};

		if ( target === 'pwforms/multiple-checkboxes' ) {
			const matches =
				! matchedDefault &&
				String( defaultValue ?? '' ) !== '' &&
				String( option.value ?? '' ) === String( defaultValue ?? '' );
			transformed.defaultChecked = matches;
			matchedDefault = matchedDefault || matches;
		}

		return transformed;
	} );

	return {
		fieldKey: attributes.fieldKey,
		label: attributes.label,
		validationRules: attributes.validationRules,
		defaultValue,
		defaultMode,
		...( target === 'pwforms/dropdown'
			? {
					placeholder: attributes.placeholder,
					showPlaceholder: attributes.showPlaceholder,
				}
			: {} ),
		options,
	};
};
