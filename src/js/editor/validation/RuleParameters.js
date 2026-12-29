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
import { activeParam, ruleDefs } from './validation-model';

const LABELS = {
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
const OPTION_LABELS = {
	fixed: __( 'Fixed', 'presswow-forms' ),
	formula: __( 'Formula', 'presswow-forms' ),
};
const TEMPORAL_LABELS = {
	date: __( 'Date', 'presswow-forms' ),
	time: __( 'Time', 'presswow-forms' ),
};
const FORMULA_LABELS = {
	date: __( 'Date formula', 'presswow-forms' ),
	time: __( 'Time formula', 'presswow-forms' ),
};
const MSG = {
	noParams: __( 'This rule has no additional settings.', 'presswow-forms' ),
	fieldHelp: __(
		'Fields on this page and earlier pages are available. Later pages are excluded.',
		'presswow-forms'
	),
	chooseField: __( 'Choose a field', 'presswow-forms' ),
	decimalHelp: __( 'Use a dot as the decimal separator.', 'presswow-forms' ),
	temporalHelp: __(
		'Return one date or time value. Relative functions use the site timezone.',
		'presswow-forms'
	),
	boolHelp: sprintf(
		/* translators: %s: Reserved token for this field's current value. */
		__(
			'Use %s for this field. The formula must return true or false.',
			'presswow-forms'
		),
		'%value%'
	),
};

const paramLabel = ( p ) =>
	p?.label ||
	LABELS[ p?.key ] ||
	String( p?.key || '' )
		.replace( /([a-z])([A-Z])/gu, '$1 $2' )
		.replace( /[_-]+/gu, ' ' )
		.replace( /^./u, ( ch ) => ch.toUpperCase() );

const paramSchema = ( p, params, def ) => {
	const s = def?.parameterSchema || {};
	return (
		s.properties?.[ p.key ] ||
		s.discriminator?.mapping?.[ params?.[ s.discriminator.property ] ]
			?.properties?.[ p.key ] ||
		{}
	);
};

const ParameterStatus = ( { id, error, result } ) => {
	if ( ! error && ! result ) {
		return null;
	}
	const isBool = result?.type === 'boolean';
	return (
		<p
			id={ id }
			className={ `pwforms-validation-rule__${
				error ? 'error' : 'result'
			}` }
			role={ error ? 'alert' : 'status' }
		>
			{ error ||
				sprintf(
					/* translators: 1: Formula result type, 2: Formula result value. */
					__( 'Valid %1$s result: %2$s', 'presswow-forms' ),
					isBool ? __( 'Boolean', 'presswow-forms' ) : result.type,
					isBool ? String( result.value ) : result.value
				) }
		</p>
	);
};

const RENDERERS = {
	segmented: ( p, c ) => (
		<ToggleGroupControl
			key={ p.key }
			label={ c.label }
			value={ c.val }
			onChange={ c.set }
			tabIndex={ -1 }
			{ ...c.a11y }
			isBlock
		>
			{ ( p.options || c.schema.enum || [] ).map( ( opt ) => (
				<ToggleGroupControlOption
					key={ opt }
					label={ OPTION_LABELS[ opt ] || opt }
					value={ opt }
				/>
			) ) }
		</ToggleGroupControl>
	),
	field: ( _p, c ) => (
		<SelectControl
			label={ c.label }
			help={ MSG.fieldHelp }
			value={ c.val || '' }
			options={ [
				{ label: MSG.chooseField, value: '' },
				...c.equalsChoices.map( ( f ) => ( {
					label: `${ f.label } - ${ f.pageLabel }`,
					value: f.key,
				} ) ),
			] }
			onChange={ c.set }
			{ ...c.a11y }
		/>
	),
	toggle: ( _p, c ) => (
		<ToggleControl
			label={ c.label }
			checked={ c.val === true }
			onChange={ c.set }
			{ ...c.a11y }
		/>
	),
	formula: ( p, c ) => {
		const temporal = c.params.find(
			( x ) => x.type === 'date' || x.type === 'time'
		)?.type;
		const isBool = p.resultType === 'boolean' || ! temporal;
		return (
			<FormulaTextControl
				allowFormulas={ ! isBool }
				choices={
					isBool
						? c.formulaChoices
						: c.formulaChoices.filter(
								( ch ) => ch?.inputType !== 'password'
							)
				}
				diagnostics={ c.err ? [ c.err ] : [] }
				help={ isBool ? MSG.boolHelp : MSG.temporalHelp }
				label={ FORMULA_LABELS[ temporal ] || c.label }
				mode={ isBool ? 'condition' : 'template' }
				onChange={ c.set }
				value={ c.val || '' }
				{ ...c.a11y }
			/>
		);
	},
};

const renderText = ( p, c ) => (
	<TextControl
		type={
			p.type === 'date' || p.type === 'time' || p.type === 'number'
				? p.type
				: 'text'
		}
		inputMode={ p.type === 'text' ? 'decimal' : undefined }
		min={ p.min ?? c.schema.minimum }
		max={ p.max ?? c.schema.maximum }
		label={ TEMPORAL_LABELS[ p.type ] || c.label }
		help={ p.type === 'text' ? MSG.decimalHelp : undefined }
		value={ String( c.val ?? '' ) }
		onChange={ c.set }
		{ ...c.a11y }
	/>
);

export const validationParameterControlId = ( ruleId, key ) =>
	`pwforms-validation-${ ruleId }-${ key }`;

export const RuleParameters = ( {
	definition: explicitDef,
	rule,
	errors = {},
	results = {},
	equalsChoices = [],
	formulaChoices = [],
	onChange,
} ) => {
	const def = explicitDef || ruleDefs()[ rule.type ];
	const values = rule.parameters || {};
	const params = def?.editor?.parameters || [];
	if ( ! params.length ) {
		return (
			<p className="pwforms-validation-rule__no-parameters">
				{ MSG.noParams }
			</p>
		);
	}
	return params.map( ( p ) => {
		if ( ! activeParam( p, values, def ) ) {
			return null;
		}
		const { key } = p;
		const id = validationParameterControlId( rule.id || rule.type, key );
		const statusId = `${ id }-status`;
		const err = errors[ key ];
		const ctx = {
			schema: paramSchema( p, values, def ),
			label: paramLabel( p ),
			val: values[ key ],
			set: ( v ) => onChange( { ...values, [ key ]: v } ),
			a11y: {
				id,
				'aria-invalid': Boolean( err ) || undefined,
				'aria-describedby':
					err || results[ key ] ? statusId : undefined,
			},
			err,
			equalsChoices,
			formulaChoices,
			params,
		};
		return (
			<div className="pwforms-validation-rule__parameter" key={ key }>
				{ ( RENDERERS[ p.type ] || renderText )( p, ctx ) }
				<ParameterStatus
					id={ statusId }
					error={ err }
					result={ results[ key ] }
				/>
			</div>
		);
	} );
};
