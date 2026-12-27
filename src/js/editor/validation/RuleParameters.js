/**
 * Registry-driven Gutenberg controls for semantic validation parameters.
 *
 * @package
 */

import {
	SelectControl,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import {
	ToggleGroupControl,
	ToggleGroupControlOption,
} from '../compat/experimental-components';
import { FormulaTextControl } from '../formulas/FormulaTextControl';

const labels = {
	length: __( 'Character count', 'presswow-forms' ),
	value: __( 'Inclusive value', 'presswow-forms' ),
	mode: __( 'Bound source', 'presswow-forms' ),
	fieldKey: __( 'Field to compare', 'presswow-forms' ),
	caseInsensitive: __(
		'Ignore uppercase and lowercase differences',
		'presswow-forms'
	),
	formula: __( 'Validation formula', 'presswow-forms' ),
};

const optionLabels = {
	fixed: __( 'Fixed', 'presswow-forms' ),
	formula: __( 'Formula', 'presswow-forms' ),
};

const parameterLabel = ( parameter ) =>
	parameter?.label ||
	labels[ parameter?.key ] ||
	String( parameter?.key || '' )
		.replace( /([a-z])([A-Z])/gu, '$1 $2' )
		.replace( /[_-]+/gu, ' ' )
		.replace( /^./u, ( character ) => character.toUpperCase() );

const activeParameter = ( parameter, parameters, definition ) => {
	const discriminator = definition?.parameterSchema?.discriminator;
	if ( ! discriminator || parameter.key === discriminator.property ) {
		return true;
	}
	return Boolean(
		discriminator.mapping?.[ parameters?.[ discriminator.property ] ]
			?.properties?.[ parameter.key ]
	);
};

const parameterSchema = ( parameter, parameters, definition ) => {
	const schema = definition?.parameterSchema || {};
	if ( schema.properties?.[ parameter.key ] ) {
		return schema.properties[ parameter.key ];
	}
	const discriminator = schema.discriminator;
	return (
		discriminator?.mapping?.[ parameters?.[ discriminator.property ] ]
			?.properties?.[ parameter.key ] || {}
	);
};

const ParameterStatus = ( { id, error, result } ) => {
	if ( error ) {
		return (
			<p
				id={ id }
				className="pwforms-validation-rule__error"
				role="alert"
			>
				{ error }
			</p>
		);
	}
	if ( result ) {
		const value =
			result.type === 'boolean' ? String( result.value ) : result.value;
		return (
			<p
				id={ id }
				className="pwforms-validation-rule__result"
				role="status"
			>
				{ sprintf(
					/* translators: 1: Formula result type, 2: Formula result value. */
					__( 'Valid %1$s result: %2$s', 'presswow-forms' ),
					result.type === 'boolean'
						? __( 'Boolean', 'presswow-forms' )
						: result.type,
					value
				) }
			</p>
		);
	}
	return null;
};

export const validationParameterControlId = ( ruleId, key ) =>
	`pwforms-validation-${ ruleId }-${ key }`;

export const RuleParameters = ( {
	definition: explicitDefinition,
	rule,
	errors = {},
	results = {},
	equalsChoices = [],
	formulaChoices = [],
	onChange,
} ) => {
	const definition =
		explicitDefinition ||
		globalThis.pwformsEditorConfig?.validationRuleDefinitions?.[
			rule.type
		];
	const parameters = rule.parameters || {};
	const editorParameters = definition?.editor?.parameters || [];
	const patch = ( next ) => onChange( { ...parameters, ...next } );

	if ( ! editorParameters.length ) {
		return (
			<p className="pwforms-validation-rule__no-parameters">
				{ __(
					'This rule has no additional settings.',
					'presswow-forms'
				) }
			</p>
		);
	}

	return editorParameters.map( ( parameter ) => {
		if ( ! activeParameter( parameter, parameters, definition ) ) {
			return null;
		}
		const key = parameter.key;
		const schema = parameterSchema( parameter, parameters, definition );
		const label = parameterLabel( parameter );
		const controlId = validationParameterControlId(
			rule.id || rule.type,
			key
		);
		const statusId = `${ controlId }-status`;
		const invalid = Boolean( errors[ key ] );
		const accessible = {
			id: controlId,
			'aria-invalid': invalid || undefined,
			'aria-describedby':
				invalid || results[ key ] ? statusId : undefined,
		};
		let control;

		if ( parameter.type === 'segmented' ) {
			control = (
				<ToggleGroupControl
					key={ key }
					label={ label }
					value={ parameters[ key ] }
					onChange={ ( value ) => patch( { [ key ]: value } ) }
					tabIndex={ -1 }
					{ ...accessible }
					isBlock
				>
					{ ( parameter.options || schema.enum || [] ).map(
						( option ) => (
							<ToggleGroupControlOption
								key={ option }
								label={ optionLabels[ option ] || option }
								value={ option }
							/>
						)
					) }
				</ToggleGroupControl>
			);
		} else if ( parameter.type === 'field' ) {
			control = (
				<SelectControl
					label={ label }
					help={ __(
						'Fields on this page and earlier pages are available. Later pages are excluded.',
						'presswow-forms'
					) }
					value={ parameters[ key ] || '' }
					options={ [
						{
							label: __( 'Choose a field', 'presswow-forms' ),
							value: '',
						},
						...equalsChoices.map( ( field ) => ( {
							label: `${ field.label } - ${ field.pageLabel }`,
							value: field.key,
						} ) ),
					] }
					onChange={ ( value ) => patch( { [ key ]: value } ) }
					{ ...accessible }
				/>
			);
		} else if ( parameter.type === 'toggle' ) {
			control = (
				<ToggleControl
					label={ label }
					checked={ parameters[ key ] === true }
					onChange={ ( value ) => patch( { [ key ]: value } ) }
					{ ...accessible }
				/>
			);
		} else if ( parameter.type === 'formula' ) {
			const temporal = editorParameters.find(
				( item ) => item.type === 'date' || item.type === 'time'
			)?.type;
			const boolean = parameter.resultType === 'boolean' || ! temporal;
			let formulaLabel = label;
			if ( temporal === 'date' ) {
				formulaLabel = __( 'Date formula', 'presswow-forms' );
			} else if ( temporal === 'time' ) {
				formulaLabel = __( 'Time formula', 'presswow-forms' );
			}
			control = (
				<FormulaTextControl
					allowFormulas={ ! boolean }
					choices={
						boolean
							? formulaChoices
							: formulaChoices.filter(
									( choice ) =>
										choice?.inputType !== 'password'
								)
					}
					diagnostics={ errors[ key ] ? [ errors[ key ] ] : [] }
					help={
						boolean
							? sprintf(
									/* translators: %s: Reserved token for this field's current value. */
									__(
										'Use %s for this field. The formula must return true or false.',
										'presswow-forms'
									),
									'%value%'
								)
							: __(
									'Return one date or time value. Relative functions use the site timezone.',
									'presswow-forms'
								)
					}
					label={ formulaLabel }
					mode={ boolean ? 'condition' : 'template' }
					onChange={ ( value ) => patch( { [ key ]: value } ) }
					value={ parameters[ key ] || '' }
					{ ...accessible }
				/>
			);
		} else {
			const temporal =
				parameter.type === 'date' || parameter.type === 'time';
			let inputType = 'text';
			if ( temporal ) {
				inputType = parameter.type;
			} else if ( parameter.type === 'number' ) {
				inputType = 'number';
			}
			let inputLabel = label;
			if ( parameter.type === 'date' ) {
				inputLabel = __( 'Date', 'presswow-forms' );
			} else if ( parameter.type === 'time' ) {
				inputLabel = __( 'Time', 'presswow-forms' );
			}
			control = (
				<TextControl
					type={ inputType }
					inputMode={
						parameter.type === 'text' ? 'decimal' : undefined
					}
					min={ parameter.min ?? schema.minimum }
					max={ parameter.max ?? schema.maximum }
					label={ inputLabel }
					help={
						parameter.type === 'text'
							? __(
									'Use a dot as the decimal separator.',
									'presswow-forms'
								)
							: undefined
					}
					value={ String( parameters[ key ] ?? '' ) }
					onChange={ ( value ) => patch( { [ key ]: value } ) }
					{ ...accessible }
				/>
			);
		}

		return (
			<div className="pwforms-validation-rule__parameter" key={ key }>
				{ control }
				<ParameterStatus
					id={ statusId }
					error={ errors[ key ] }
					result={ results[ key ] }
				/>
			</div>
		);
	} );
};
