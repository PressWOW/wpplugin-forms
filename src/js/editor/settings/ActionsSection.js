/**
 * Definition-driven ordered submission-action editor.
 *
 * @package
 */

import { speak } from '@wordpress/a11y';
import {
	Button,
	DropdownMenu,
	Icon,
	SelectControl,
	TextControl,
	TextareaControl,
	ToggleControl,
} from '@wordpress/components';
import { useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { HStack, VStack } from '../compat/experimental-components';
import {
	conditionFormulaDiagnostics,
	formulaChoices,
} from '../formulas/field-formulas';
import { FormulaTextControl } from '../formulas/FormulaTextControl';
import { iconChevronDown, iconChevronUp, iconPlus, iconTrash } from '../icons';
import { isActionControlVisible } from './action-control-visibility';
import {
	actionOutputChoices,
	availableFieldsForAction,
	canAddAction,
	isSensitiveActionControl,
	moveAction,
	newAction,
	patchRequirementAt,
	patchSettingsAt,
	removeAt,
	sensitiveFieldsForActionControl,
} from './actions-model';

const MAX_ACTIONS = 20;

const REQUIREMENT_MESSAGES = {
	formula_syntax_error: __(
		'Enter a valid condition that begins with =.',
		'presswow-forms'
	),
	formula_invalid_source: __(
		'This condition contains unsupported characters.',
		'presswow-forms'
	),
	formula_source_too_long: __(
		'This condition is too long. Shorten it and try again.',
		'presswow-forms'
	),
	formula_unknown_function: __(
		'This condition uses an unsupported function.',
		'presswow-forms'
	),
};

const deferFocus = ( getEl ) => window.setTimeout( () => getEl()?.focus(), 0 );

const focusAfterRemove = ( index, remaining, getEl, fallbackRef ) =>
	deferFocus( () =>
		remaining
			? getEl( Math.min( index, remaining - 1 ) )
			: fallbackRef.current
	);

const actionLabel = ( action, def ) =>
	def?.label || action.type || __( 'Unknown', 'presswow-forms' );

const requirementDiagnostics = ( source, choices ) => {
	if ( ! source ) {
		return [];
	}
	const list = Array.isArray( choices ) ? choices : [];
	return conditionFormulaDiagnostics( source, list, list.length ).map(
		( d ) => ( {
			...d,
			message:
				d.code === 'formula_unknown_variable'
					? sprintf(
							/* translators: %s: item label. */
							__(
								'No available field matches “%s”.',
								'presswow-forms'
							),
							d.identifier || ''
						)
					: REQUIREMENT_MESSAGES[ d.code ] ||
						__(
							'Check this condition for errors.',
							'presswow-forms'
						),
		} )
	);
};

const fieldOptions = ( choices, inputTypes ) => {
	const allowed = Array.isArray( inputTypes ) ? inputTypes : [];
	const out = [ { label: __( '— None —', 'presswow-forms' ), value: '' } ];
	for ( const c of Array.isArray( choices ) ? choices : [] ) {
		if ( c?.source === 'details' || typeof c?.value !== 'string' ) {
			continue;
		}
		const type =
			c.source === 'action'
				? c.outputType || 'string'
				: c.inputType || '';
		if ( allowed.length && ! allowed.includes( type ) ) {
			continue;
		}
		out.push( {
			label:
				c.source === 'action'
					? sprintf(
							/* translators: 1: output name, 2: source action. */
							__( '%1$s — from %2$s', 'presswow-forms' ),
							c.label,
							c.actionLabel
						)
					: c.label,
			value: c.value,
		} );
	}
	return out;
};

const passwordFieldChoices = ( fields, action, control ) =>
	action?.type === 'register_user' &&
	control?.key === 'passwordField' &&
	control?.type === 'field' &&
	Array.isArray( control.inputTypes ) &&
	control.inputTypes.includes( 'password' )
		? formulaChoices(
				( Array.isArray( fields ) ? fields : [] ).filter(
					( f ) => f?.inputType === 'password'
				),
				[],
				{ includePasswords: true }
			)
		: [];

const handleNumberChange = ( next, onChange ) => {
	if (
		next === null ||
		next === undefined ||
		( typeof next === 'string' && ! next.trim() )
	) {
		onChange( '' );
	} else if ( Number.isFinite( Number( next ) ) ) {
		onChange( Number( next ) );
	}
};

const ItemOrderButtons = ( {
	className,
	justify,
	reorderable = true,
	index,
	count,
	labels: [ upLabel, downLabel, removeLabel ],
	removeClassName,
	onMove,
	onRemove,
} ) => (
	<HStack
		className={ className }
		spacing={ 1 }
		justify={ justify }
		expanded={ false }
	>
		{ reorderable && (
			<>
				<Button
					icon={ iconChevronUp }
					size="small"
					label={ upLabel }
					disabled={ index === 0 }
					onClick={ () => onMove( index - 1 ) }
				/>
				<Button
					icon={ iconChevronDown }
					size="small"
					label={ downLabel }
					disabled={ index === count - 1 }
					onClick={ () => onMove( index + 1 ) }
				/>
			</>
		) }
		<Button
			className={ removeClassName }
			icon={ iconTrash }
			size="small"
			isDestructive
			label={ removeLabel }
			onClick={ onRemove }
		/>
	</HStack>
);

const TextOrFormula = ( {
	component: Component = TextControl,
	placeholders,
	formulas,
	choices,
	value,
	...props
} ) =>
	placeholders || formulas ? (
		<FormulaTextControl
			component={ Component }
			allowFormulas={ formulas === true }
			choices={ choices }
			value={ value }
			{ ...props }
		/>
	) : (
		<Component value={ value ?? '' } { ...props } />
	);

const KeyValueControl = ( { control, value, onChange, choices } ) => {
	const rows = Array.isArray( value ) ? value : [];
	const rowRefs = useRef( [] );
	const addRef = useRef();
	const rowInput = ( i ) =>
		rowRefs.current[ i ]?.querySelector( 'input, textarea, button' );

	const updateRow = ( idx, key, val ) =>
		onChange(
			rows.map( ( r, i ) => ( i === idx ? { ...r, [ key ]: val } : r ) )
		);
	const moveRow = ( from, to ) => {
		const next = moveAction( rows, from, to );
		if ( next !== rows ) {
			onChange( next );
			deferFocus( () => rowInput( to ) );
		}
	};
	const removeRow = ( idx ) => {
		const next = removeAt( rows, idx );
		onChange( next );
		focusAfterRemove( idx, next.length, rowInput, addRef );
	};

	return (
		<fieldset className="pwforms-actions__key-value">
			<legend>{ control.label }</legend>
			{ control.help && <p>{ control.help }</p> }
			<VStack spacing={ 3 }>
				{ rows.map( ( row, i ) => {
					const pos = i + 1;
					const keyLabel = sprintf(
						/* translators: 1: setting label, 2: row number. */
						__( '%1$s key %2$d', 'presswow-forms' ),
						control.label,
						pos
					);
					const valLabel = sprintf(
						/* translators: 1: setting label, 2: row number. */
						__( '%1$s value %2$d', 'presswow-forms' ),
						control.label,
						pos
					);
					const onKey = ( v ) => updateRow( i, 'key', v );
					return (
						<div
							key={ i }
							className="pwforms-actions__key-value-row"
							ref={ ( n ) => {
								rowRefs.current[ i ] = n;
							} }
						>
							{ Array.isArray( control.keyOptions ) ? (
								<SelectControl
									label={ keyLabel }
									value={ row?.key || '' }
									onChange={ onKey }
									options={ control.keyOptions }
								/>
							) : (
								<TextOrFormula
									label={ keyLabel }
									value={ row?.key || '' }
									onChange={ onKey }
									placeholders={ control.keyPlaceholders }
									choices={ choices }
								/>
							) }
							<TextOrFormula
								label={ valLabel }
								value={ row?.value || '' }
								onChange={ ( v ) => updateRow( i, 'value', v ) }
								placeholders={ control.valuePlaceholders }
								formulas={ control.formulas }
								choices={ choices }
							/>
							<ItemOrderButtons
								className="pwforms-actions__key-value-controls"
								reorderable={ !! control.reorderable }
								index={ i }
								count={ rows.length }
								labels={ [
									sprintf(
										/* translators: 1: setting label, 2: row number. */
										__(
											'Move %1$s row %2$d up',
											'presswow-forms'
										),
										control.label,
										pos
									),
									sprintf(
										/* translators: 1: setting label, 2: row number. */
										__(
											'Move %1$s row %2$d down',
											'presswow-forms'
										),
										control.label,
										pos
									),
									sprintf(
										/* translators: 1: setting label, 2: row number. */
										__(
											'Remove %1$s row %2$d',
											'presswow-forms'
										),
										control.label,
										pos
									),
								] }
								onMove={ ( to ) => moveRow( i, to ) }
								onRemove={ () => removeRow( i ) }
							/>
						</div>
					);
				} ) }
				<Button
					ref={ addRef }
					variant="secondary"
					icon={ iconPlus }
					label={ sprintf(
						/* translators: %s: item label. */
						__( 'Add %s row', 'presswow-forms' ),
						control.label
					) }
					onClick={ () =>
						onChange( [
							...rows,
							{
								key: control.keyOptions?.[ 0 ]?.value || '',
								value: '',
							},
						] )
					}
				>
					{ sprintf(
						/* translators: %s: item label. */
						__( 'Add %s', 'presswow-forms' ),
						control.label
					) }
				</Button>
			</VStack>
		</fieldset>
	);
};

const SettingsControl = ( { control, value, onChange, choices } ) => {
	const base = {
		label: control.label,
		help: control.help,
		value: value ?? '',
		onChange,
	};
	const { type } = control;

	if ( type === 'text' || type === 'textarea' ) {
		return (
			<TextOrFormula
				component={
					type === 'textarea' ? TextareaControl : TextControl
				}
				{ ...base }
				value={ value }
				placeholders={ control.placeholders }
				formulas={ control.formulas }
				choices={ choices }
			/>
		);
	}
	if ( type === 'number' ) {
		return (
			<TextControl
				{ ...base }
				type="number"
				min={ control.min }
				max={ control.max }
				step={ control.step }
				onChange={ ( v ) => handleNumberChange( v, onChange ) }
			/>
		);
	}
	if ( type === 'output_name' ) {
		return (
			<TextControl
				{ ...base }
				help={
					control.help ||
					__(
						'This name becomes available as a field to later actions.',
						'presswow-forms'
					)
				}
			/>
		);
	}
	if ( type === 'toggle' ) {
		return (
			<ToggleControl
				label={ control.label }
				help={ control.help }
				checked={ !! value }
				onChange={ onChange }
			/>
		);
	}
	if ( type === 'select' || type === 'field' ) {
		const options =
			type === 'field'
				? fieldOptions( choices, control.inputTypes )
				: control.options || [];
		return (
			<SelectControl
				{ ...base }
				options={ options }
				onChange={ ( next ) => {
					if (
						type === 'field' ||
						next === ( value ?? '' ) ||
						options.find( ( o ) => o.value === next )?.disabled !==
							true
					) {
						onChange( next );
					}
				} }
			/>
		);
	}
	if ( type === 'key_value' ) {
		return (
			<KeyValueControl
				control={ control }
				value={ value }
				onChange={ onChange }
				choices={ choices }
			/>
		);
	}
	return null;
};

const ActionCard = ( {
	action,
	definition,
	index,
	count,
	choices,
	fields,
	onRequirementChange,
	onPatch,
	onMove,
	onRemove,
	cardRef,
} ) => {
	const label = actionLabel( action, definition );
	const groupLabel = sprintf(
		/* translators: 1: action label, 2: position, 3: total actions. */
		__( '%1$s action %2$d of %3$d', 'presswow-forms' ),
		label,
		index + 1,
		count
	);
	const settings = action.settings || {};
	const req = action.requirement || '';
	const reqChoices = ( Array.isArray( choices ) ? choices : [] ).filter(
		( c ) => c?.source !== 'details'
	);

	const renderControl = ( control ) => {
		const sensitive = isSensitiveActionControl( action, control );
		const extra = sensitive
			? sensitiveFieldsForActionControl( fields, action, control )
			: passwordFieldChoices( fields, action, control );
		const el = (
			<SettingsControl
				key={ control.key }
				control={ control }
				value={ settings[ control.key ] }
				onChange={ ( v ) => onPatch( { [ control.key ]: v } ) }
				choices={ extra.length ? [ ...choices, ...extra ] : choices }
			/>
		);
		return sensitive ? (
			<div
				className="pwforms-actions__sensitive-control"
				key={ control.key }
			>
				<div className="pwforms-actions__sensitive-meta">
					<strong className="pwforms-actions__sensitive-badge">
						{ __( 'Sensitive', 'presswow-forms' ) }
					</strong>
					<p>
						{ __(
							'Inserted Password values are sent to this action. Use only a destination you trust.',
							'presswow-forms'
						) }
					</p>
				</div>
				{ el }
			</div>
		) : (
			el
		);
	};

	return (
		<div
			className="pwforms-actions__card"
			role="group"
			aria-label={ groupLabel }
			tabIndex="-1"
			ref={ cardRef }
		>
			<HStack
				className="pwforms-actions__head"
				alignment="center"
				justify="space-between"
				expanded
			>
				<div className="pwforms-actions__identity">
					{ definition?.icon && <Icon icon={ definition.icon } /> }
					<strong>{ label }</strong>
					<span className="pwforms-actions__position">
						{ sprintf(
							/* translators: 1: action position, 2: total actions. */
							__( '%1$d of %2$d', 'presswow-forms' ),
							index + 1,
							count
						) }
					</span>
				</div>
				<ItemOrderButtons
					className="pwforms-actions__controls"
					justify="flex-end"
					index={ index }
					count={ count }
					labels={ [
						sprintf(
							/* translators: %s: item label. */
							__( 'Move %s up', 'presswow-forms' ),
							groupLabel
						),
						sprintf(
							/* translators: %s: item label. */
							__( 'Move %s down', 'presswow-forms' ),
							groupLabel
						),
						sprintf(
							/* translators: %s: item label. */
							__( 'Remove %s', 'presswow-forms' ),
							groupLabel
						),
					] }
					removeClassName="pwforms-actions__remove"
					onMove={ onMove }
					onRemove={ onRemove }
				/>
			</HStack>

			<div className="pwforms-actions__requirement">
				<FormulaTextControl
					label={ __( 'Requirement', 'presswow-forms' ) }
					help={ __(
						'The action runs only when this condition returns true. Leave empty to always run.',
						'presswow-forms'
					) }
					mode="condition"
					value={ req }
					onChange={ onRequirementChange }
					choices={ reqChoices }
					diagnostics={ requirementDiagnostics( req, reqChoices ) }
				/>
			</div>

			{ definition ? (
				<VStack spacing={ 4 } className="pwforms-actions__body">
					{ definition.globalSettings?.configured === false && (
						<div
							className="pwforms-actions__settings-warning"
							role="status"
						>
							<span>
								{ __(
									'This action needs additional plugin settings before it can run.',
									'presswow-forms'
								) }
							</span>{ ' ' }
							{ definition.globalSettings.url && (
								<a href={ definition.globalSettings.url }>
									{ __(
										'Configure settings',
										'presswow-forms'
									) }
								</a>
							) }
						</div>
					) }
					{ definition.description && (
						<p className="pwforms-actions__description">
							{ definition.description }
						</p>
					) }
					{ ( definition.controls || [] )
						.filter( ( c ) =>
							isActionControlVisible( c, settings )
						)
						.map( renderControl ) }
				</VStack>
			) : (
				<div className="pwforms-actions__unavailable">
					<strong>
						{ __( 'Action type unavailable', 'presswow-forms' ) }
					</strong>
					<p>
						{ __(
							'Its saved settings are preserved. Reinstall the provider plugin to edit them.',
							'presswow-forms'
						) }
					</p>
					<pre>{ JSON.stringify( settings, null, 2 ) }</pre>
				</div>
			) }
		</div>
	);
};

const ActionsSection = ( {
	value = [],
	onChange,
	actionTypes = {},
	fields = [],
} ) => {
	const list = Array.isArray( value ) ? value : [];
	const latestRef = useRef( list );
	latestRef.current = list;
	const cardRefs = useRef( [] );
	const addRef = useRef();
	const definitions = Object.entries( actionTypes ).filter(
		( [ type, def ] ) =>
			def?.type === type && canAddAction( type, def, list )
	);

	const commit = ( next, message, focusTarget ) => {
		onChange( next );
		speak( message, 'assertive' );
		focusTarget();
	};
	const move = ( action, def, index, to ) =>
		commit(
			moveAction( list, index, to ),
			sprintf(
				/* translators: 1: action label, 2: new position, 3: total actions. */
				__(
					'%1$s action moved to position %2$d of %3$d.',
					'presswow-forms'
				),
				actionLabel( action, def ),
				to + 1,
				list.length
			),
			() => deferFocus( () => cardRefs.current[ to ] )
		);
	const remove = ( action, def, index ) => {
		const next = removeAt( list, index );
		commit(
			next,
			sprintf(
				/* translators: %s: item label. */
				__( '%s action removed.', 'presswow-forms' ),
				actionLabel( action, def )
			),
			() =>
				focusAfterRemove(
					index,
					next.length,
					( i ) => cardRefs.current[ i ],
					addRef
				)
		);
	};
	const add = ( type, def ) => {
		const cur = latestRef.current;
		if ( cur.length >= MAX_ACTIONS || ! canAddAction( type, def, cur ) ) {
			return;
		}
		const next = [ ...cur, newAction( type, def, cur ) ];
		commit(
			next,
			sprintf(
				/* translators: %s: item label. */
				__( '%s action added.', 'presswow-forms' ),
				def.label || type
			),
			() => deferFocus( () => cardRefs.current[ next.length - 1 ] )
		);
	};

	const baseChoices = availableFieldsForAction( fields, [], actionTypes, 0 );
	const precedingOutputs = [];

	return (
		<VStack spacing={ 4 } className="pwforms-actions">
			<div className="pwforms-actions__toolbar">
				<DropdownMenu
					className="pwforms-actions__add"
					icon={ iconPlus }
					label={ __( 'Add action', 'presswow-forms' ) }
					toggleProps={ {
						ref: addRef,
						variant: 'secondary',
						disabled: list.length >= MAX_ACTIONS,
						__next40pxDefaultSize: true,
					} }
					controls={ definitions.map( ( [ type, def ] ) => ( {
						title: def.label,
						icon: def.icon,
						onClick: () => add( type, def ),
					} ) ) }
				/>
			</div>
			<div className="pwforms-actions__list">
				{ list.map( ( action, index ) => {
					const def = actionTypes[ action.type ];
					const choices = precedingOutputs.length
						? [ ...baseChoices, ...precedingOutputs ]
						: baseChoices;
					precedingOutputs.push(
						...actionOutputChoices( action, def, index )
					);
					return (
						<ActionCard
							key={ action.id }
							action={ action }
							definition={ def }
							index={ index }
							count={ list.length }
							fields={ fields }
							choices={ choices }
							onPatch={ ( p ) =>
								onChange( patchSettingsAt( list, index, p ) )
							}
							onRequirementChange={ ( r ) =>
								onChange( patchRequirementAt( list, index, r ) )
							}
							onMove={ ( to ) => move( action, def, index, to ) }
							onRemove={ () => remove( action, def, index ) }
							cardRef={ ( n ) => {
								cardRefs.current[ index ] = n;
							} }
						/>
					);
				} ) }
			</div>
		</VStack>
	);
};

export { ActionsSection, ActionCard, KeyValueControl, SettingsControl };
