import {
	InspectorControls,
	RichText,
	useBlockProps,
} from '@wordpress/block-editor';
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
import { ValidationPanel } from '../validation/ValidationPanel';
import { semanticPurposeControlProps } from './semantic-purpose';
import {
	choiceOptionValueControlId,
	choiceOptionValueErrorId,
	diagnoseChoiceOptionValues,
} from './choice-option-diagnostics';
import {
	addChoiceOption,
	getChoiceOptions,
	moveItem as moveOption,
	reconcileChoiceOptionRemoval,
	reconcileChoiceOptionUpdate,
} from './choice-options-model';
import { getAccessibleLabel } from './accessible-name';

export { getAccessibleFieldName, getAccessibleLabel } from './accessible-name';
export { getChoiceOptions, moveOption };

export const emptyFormats = [];

const OPTIONS_GRID_COLUMNS = 'minmax(0, 1fr) minmax(0, 1fr) 5rem';
const PASSWORD_AUTOCOMPLETE_VALUES = new Set( [
	'off',
	'current-password',
	'new-password',
] );
const PASSWORD_AUTOCOMPLETE_OPTIONS = [
	{ label: __( 'Off', 'presswow-forms' ), value: 'off' },
	{
		label: __( 'Current password', 'presswow-forms' ),
		value: 'current-password',
	},
	{ label: __( 'New password', 'presswow-forms' ), value: 'new-password' },
];
const TEXT_ATTR_KEYS = [
	'fieldKey',
	'label',
	'placeholder',
	'defaultValue',
	'validationRules',
	'visibilityCondition',
	'semanticPurpose',
];

export const bindAttr = ( setAttributes, key ) => ( value ) =>
	setAttributes( { [ key ]: value } );

export const PlainRichText = ( props ) => (
	<RichText allowedFormats={ emptyFormats } tagName="span" { ...props } />
);

export const FieldSettingsPanel = ( { label, setAttributes, children } ) => (
	<PanelBody title={ __( 'Settings', 'presswow-forms' ) } initialOpen>
		<VStack spacing={ 4 }>
			<TextControl
				label={ __( 'Label', 'presswow-forms' ) }
				value={ label || '' }
				onChange={ bindAttr( setAttributes, 'label' ) }
			/>
			{ children }
		</VStack>
	</PanelBody>
);

export const useInheritedLabelPosition = ( clientId ) =>
	useSelect(
		( select ) => {
			if ( ! clientId ) {
				return 'left';
			}
			const blockEditor = select( 'core/block-editor' );
			const parents = blockEditor.getBlockParents( clientId ) || [];
			for ( let i = parents.length - 1; i >= 0; i-- ) {
				const parent = blockEditor.getBlock( parents[ i ] );
				if ( parent?.name === 'core/columns' ) {
					const override = getFormColumnsLabelPosition(
						parent.attributes
					);
					if ( override && override !== 'inherit' ) {
						return override;
					}
				}
			}
			const meta =
				select( 'core/editor' ).getEditedPostAttribute( 'meta' ) || {};
			const metaKey =
				window.pwformsEditorConfig?.metaKeys?.labelPosition ||
				'_pwforms_label_position';
			return normalizeLabelPosition( meta[ metaKey ] || 'left' );
		},
		[ clientId ]
	);

export const FieldShell = ( {
	attributes,
	children,
	clientId,
	fieldType,
	inspector,
	labelPosition,
	setAttributes,
} ) => {
	const inherited = useInheritedLabelPosition(
		labelPosition ? null : clientId
	);
	const blockProps = useBlockProps( {
		className: `pwforms-field-editor pwforms-form--label-${
			labelPosition ?? inherited
		}`,
	} );
	return (
		<div { ...blockProps }>
			<InspectorControls>
				{ inspector }
				{ fieldType && (
					<ValidationPanel
						attributes={ attributes }
						clientId={ clientId }
						fieldType={ fieldType }
						setAttributes={ setAttributes }
					/>
				) }
			</InspectorControls>
			{ children }
		</div>
	);
};

const OptionsGrid = ( { className, children } ) => (
	<Grid
		className={ className }
		templateColumns={ OPTIONS_GRID_COLUMNS }
		alignment="center"
		gap={ 1 }
	>
		{ children }
	</Grid>
);

const ChoiceOptionRow = ( {
	clientId,
	defaultConfig,
	error,
	index,
	option,
	options,
	setAttributes,
} ) => {
	const controlId = choiceOptionValueControlId( clientId, index );
	const errorId = choiceOptionValueErrorId( clientId, index );
	const move = ( to ) =>
		setAttributes( { options: moveOption( options, index, to ) } );

	return (
		<OptionsGrid className="pwforms-options-table__row">
			<span className="pwforms-options-table__label">
				{ option.label || __( 'Untitled option', 'presswow-forms' ) }
			</span>
			<div className="pwforms-options-table__value">
				<TextControl
					id={ controlId }
					aria-describedby={ error ? errorId : undefined }
					aria-invalid={ !! error }
					label={ __( 'Option value', 'presswow-forms' ) }
					hideLabelFromVision
					placeholder={
						option.label || __( 'Value', 'presswow-forms' )
					}
					value={ option.value || '' }
					onChange={ ( value ) =>
						setAttributes(
							reconcileChoiceOptionUpdate(
								options,
								index,
								{ value },
								defaultConfig
							)
						)
					}
				/>
				{ error && (
					<p id={ errorId } className="pwforms-options-table__error">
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
					label={ __( 'Move up', 'presswow-forms' ) }
					disabled={ index === 0 }
					onClick={ () => move( index - 1 ) }
				/>
				<Button
					icon={ iconChevronDown }
					size="small"
					label={ __( 'Move down', 'presswow-forms' ) }
					disabled={ index === options.length - 1 }
					onClick={ () => move( index + 1 ) }
				/>
				<Button
					icon={ iconTrash }
					size="small"
					isDestructive
					label={ __( 'Remove option', 'presswow-forms' ) }
					disabled={ options.length <= defaultConfig.minimum }
					onClick={ () =>
						setAttributes(
							reconcileChoiceOptionRemoval(
								options,
								index,
								defaultConfig
							)
						)
					}
				/>
			</HStack>
		</OptionsGrid>
	);
};

export const ChoiceOptionsPanel = ( {
	clientId,
	defaultMode,
	defaultValue,
	diagnostics: providedDiagnostics,
	minimum = 1,
	options,
	setAttributes,
} ) => {
	const diagnostics = useMemo(
		() => providedDiagnostics || diagnoseChoiceOptionValues( options ),
		[ options, providedDiagnostics ]
	);
	const { baseControlProps } = useBaseControlProps( {
		help: __(
			'Edit labels in the form. Values are stored on submit.',
			'presswow-forms'
		),
	} );
	const defaultConfig = { defaultMode, defaultValue, minimum };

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
					<OptionsGrid className="pwforms-options-table__head">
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
					</OptionsGrid>

					{ options.map( ( option, index ) => (
						<ChoiceOptionRow
							key={ index }
							clientId={ clientId }
							defaultConfig={ defaultConfig }
							error={ diagnostics.fields[ index ]?.value }
							index={ index }
							option={ option }
							options={ options }
							setAttributes={ setAttributes }
						/>
					) ) }

					<Button
						className="pwforms-options-table__add"
						variant="secondary"
						icon={ iconPlus }
						__next40pxDefaultSize
						onClick={ () =>
							setAttributes( {
								options: addChoiceOption( options ),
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
	const password = attributes.inputType === 'password';
	const formula = useFieldFormulaContext(
		clientId,
		password ? '' : attributes.defaultValue
	);
	const inputType =
		blockType === 'textarea' ? 'textarea' : attributes.inputType || 'text';

	return (
		<FieldSettingsPanel
			label={ attributes.label }
			setAttributes={ setAttributes }
		>
			{ ! password && (
				<SelectControl
					{ ...semanticPurposeControlProps( {
						blockType,
						inputType,
						purpose: attributes.semanticPurpose,
						onChange: bindAttr( setAttributes, 'semanticPurpose' ),
					} ) }
				/>
			) }
			<TextControl
				label={ __( 'Placeholder', 'presswow-forms' ) }
				value={ attributes.placeholder || '' }
				onChange={ bindAttr( setAttributes, 'placeholder' ) }
			/>
			{ password ? (
				<SelectControl
					label={ __( 'Autocomplete', 'presswow-forms' ) }
					value={
						PASSWORD_AUTOCOMPLETE_VALUES.has(
							attributes.autocomplete
						)
							? attributes.autocomplete
							: 'off'
					}
					options={ PASSWORD_AUTOCOMPLETE_OPTIONS }
					onChange={ ( autocomplete ) =>
						setAttributes( { autocomplete, defaultValue: '' } )
					}
				/>
			) : (
				<FormulaTextControl
					allowFormulas
					label={ __( 'Default value', 'presswow-forms' ) }
					value={ attributes.defaultValue || '' }
					onChange={ bindAttr( setAttributes, 'defaultValue' ) }
					choices={ formula.choices }
					diagnostics={ formula.diagnostics }
				/>
			) }
		</FieldSettingsPanel>
	);
};

export const MultipleCheckboxSettings = ( {
	attributes,
	options,
	setAttributes,
} ) => (
	<FieldSettingsPanel
		label={ attributes.label }
		setAttributes={ setAttributes }
	>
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
				onChange={ ( defaultChecked ) =>
					setAttributes( {
						options: options.map( ( o, i ) =>
							i === index ? { ...o, defaultChecked } : o
						),
					} )
				}
			/>
		) ) }
	</FieldSettingsPanel>
);

export const matchChoiceOption = ( options, source ) => {
	const value = String( source ?? '' );
	if ( ! value || ! Array.isArray( options ) ) {
		return null;
	}
	let labelMatch = null;
	for ( const option of options ) {
		if ( String( option.value ?? '' ) === value ) {
			return option;
		}
		if ( ! labelMatch && String( option.label ?? '' ) === value ) {
			labelMatch = option;
		}
	}
	return labelMatch;
};

export const isCalculatedDefault = ( source ) => {
	const value = String( source ?? '' );
	return (
		value.startsWith( '=' ) ||
		value.includes( '(=' ) ||
		/%[^%]+%/u.test( value )
	);
};

export const resolveChoicePreview = ( options, attributes ) =>
	attributes.defaultMode === 'custom' &&
	isCalculatedDefault( attributes.defaultValue )
		? null
		: matchChoiceOption( options, attributes.defaultValue );

export const ChoiceDefaultSettings = ( {
	attributes,
	clientId,
	dropdown = false,
	options,
	setAttributes,
} ) => {
	const isCustom = attributes.defaultMode === 'custom';
	const usePlaceholder = dropdown && attributes.showPlaceholder !== false;
	const selected = isCustom
		? null
		: matchChoiceOption( options, attributes.defaultValue );
	let value = usePlaceholder ? 'placeholder' : 'none';
	if ( selected ) {
		value = `option:${ options.indexOf( selected ) }`;
	}
	if ( isCustom ) {
		value = 'custom';
	}
	const formula = useFieldFormulaContext(
		clientId,
		isCustom ? attributes.defaultValue : ''
	);
	const selectorOptions = [
		usePlaceholder
			? {
					label: __( 'Placeholder', 'presswow-forms' ),
					value: 'placeholder',
				}
			: { label: __( 'No default', 'presswow-forms' ), value: 'none' },
		...options.map( ( o, i ) => ( {
			label:
				getAccessibleLabel( o.label ) ||
				__( 'Untitled option', 'presswow-forms' ),
			value: `option:${ i }`,
		} ) ),
		{ label: __( 'Custom', 'presswow-forms' ), value: 'custom' },
	];

	return (
		<>
			<SelectControl
				label={ __( 'Default value', 'presswow-forms' ) }
				value={ value }
				options={ selectorOptions }
				onChange={ ( next ) => {
					if ( next === 'custom' ) {
						setAttributes( { defaultMode: 'custom' } );
						return;
					}
					const defaultValue = next.startsWith( 'option:' )
						? String(
								options[ Number( next.slice( 7 ) ) ]?.value ??
									''
							)
						: '';
					setAttributes( { defaultMode: 'option', defaultValue } );
				} }
			/>
			{ isCustom && (
				<FormulaTextControl
					allowFormulas
					label={ __( 'Custom default value', 'presswow-forms' ) }
					value={ attributes.defaultValue || '' }
					onChange={ bindAttr( setAttributes, 'defaultValue' ) }
					choices={ formula.choices }
					diagnostics={ formula.diagnostics }
				/>
			) }
		</>
	);
};

export const sharedTextAttributes = ( attributes ) =>
	Object.fromEntries( TEXT_ATTR_KEYS.map( ( k ) => [ k, attributes[ k ] ] ) );

export const sharedChoiceAttributes = ( attributes, source, target ) => {
	const sourceOptions = Array.isArray( attributes.options )
		? attributes.options
		: undefined;
	const fromMulti = source === 'pwforms/multiple-checkboxes';
	const defaultMode = fromMulti ? 'option' : attributes.defaultMode;
	const defaultValue = fromMulti
		? String(
				sourceOptions?.find( ( o ) => o.defaultChecked )?.value ?? ''
			)
		: attributes.defaultValue;
	const targetDefault = String( defaultValue ?? '' );
	let matched = false;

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
		options: sourceOptions?.map( ( { value, label } ) => {
			if ( target !== 'pwforms/multiple-checkboxes' ) {
				return { value, label };
			}
			const defaultChecked =
				! matched &&
				targetDefault !== '' &&
				String( value ?? '' ) === targetDefault;
			matched = matched || defaultChecked;
			return { value, label, defaultChecked };
		} ),
	};
};
