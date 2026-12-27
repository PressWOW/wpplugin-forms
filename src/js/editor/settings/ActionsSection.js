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
import { Fragment, useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { FormulaTextControl } from '../formulas/FormulaTextControl';
import {
	conditionFormulaDiagnostics,
	formulaChoices,
} from '../formulas/field-formulas';
import {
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
import { iconChevronDown, iconChevronUp, iconPlus, iconTrash } from '../icons';
import { HStack, VStack } from '../compat/experimental-components';
import { isActionControlVisible } from './action-control-visibility';

const MAX_ACTIONS = 20;
const actionLabel = ( action, definition ) =>
	definition?.label || action.type || __( 'Unknown', 'presswow-forms' );

const actionGroupLabel = ( action, definition, index, count ) =>
	sprintf(
		/* translators: 1: action label, 2: position, 3: total actions. */
		__( '%1$s action %2$d of %3$d', 'presswow-forms' ),
		actionLabel( action, definition ),
		index + 1,
		count
	);

const requirementDiagnostics = ( source, choices ) =>
	! source
		? []
		: conditionFormulaDiagnostics(
				source,
				Array.isArray( choices ) ? choices : [],
				Array.isArray( choices ) ? choices.length : 0
			).map( ( diagnostic ) => {
				if ( diagnostic.code === 'formula_unknown_variable' ) {
					return {
						...diagnostic,
						message: sprintf(
							/* translators: %s: item label. */
							__(
								'No available field matches “%s”.',
								'presswow-forms'
							),
							diagnostic.identifier || ''
						),
					};
				}
				const messages = {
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
				return {
					...diagnostic,
					message:
						messages[ diagnostic.code ] ||
						__(
							'Check this condition for errors.',
							'presswow-forms'
						),
				};
			} );

const fieldOptions = ( choices, inputTypes ) => {
	const allowed = Array.isArray( inputTypes ) ? inputTypes : [];
	return [
		{ label: __( '— None —', 'presswow-forms' ), value: '' },
		...( Array.isArray( choices ) ? choices : [] )
			.filter(
				( choice ) =>
					choice?.source !== 'details' &&
					typeof choice?.value === 'string' &&
					( allowed.length === 0 ||
						allowed.includes(
							choice.source === 'action'
								? choice.outputType || 'string'
								: choice.inputType || ''
						) )
			)
			.map( ( choice ) => ( {
				label:
					choice.source === 'action'
						? sprintf(
								/* translators: 1: output name, 2: source action. */
								__( '%1$s — from %2$s', 'presswow-forms' ),
								choice.label,
								choice.actionLabel
							)
						: choice.label,
				value: choice.value,
			} ) ),
	];
};

const passwordFieldMappingChoices = ( fields, action, control ) => {
	if (
		action?.type !== 'register_user' ||
		control?.key !== 'passwordField' ||
		control?.type !== 'field' ||
		! Array.isArray( control.inputTypes ) ||
		! control.inputTypes.includes( 'password' )
	) {
		return [];
	}

	return formulaChoices(
		( Array.isArray( fields ) ? fields : [] ).filter(
			( field ) => field?.inputType === 'password'
		),
		[],
		{ includePasswords: true }
	);
};

const KeyValueKeyControl = ( {
	control,
	row,
	rowIndex,
	onChange,
	choices,
} ) => {
	const label = sprintf(
		/* translators: 1: setting label, 2: row number. */
		__( '%1$s key %2$d', 'presswow-forms' ),
		control.label,
		rowIndex + 1
	);

	if ( Array.isArray( control.keyOptions ) ) {
		return (
			<SelectControl
				label={ label }
				value={ row?.key || '' }
				onChange={ onChange }
				options={ control.keyOptions }
			/>
		);
	}

	if ( control.keyPlaceholders ) {
		return (
			<FormulaTextControl
				component={ TextControl }
				label={ label }
				value={ row?.key || '' }
				onChange={ onChange }
				choices={ choices }
			/>
		);
	}

	return (
		<TextControl
			label={ label }
			value={ row?.key || '' }
			onChange={ onChange }
		/>
	);
};

const KeyValueControl = ( { control, value, onChange, choices } ) => {
	const rows = Array.isArray( value ) ? value : [];
	const rowRefs = useRef( [] );
	const addButtonRef = useRef();
	const focusRow = ( rowIndex ) => {
		window.setTimeout( () => {
			rowRefs.current[ rowIndex ]
				?.querySelector( 'input, textarea, button' )
				?.focus();
		}, 0 );
	};
	const updateRow = ( rowIndex, key, nextValue ) =>
		onChange(
			rows.map( ( row, index ) =>
				index === rowIndex ? { ...row, [ key ]: nextValue } : row
			)
		);
	const moveRow = ( from, to ) => {
		if ( to < 0 || to >= rows.length ) {
			return;
		}
		const next = [ ...rows ];
		const [ moved ] = next.splice( from, 1 );
		next.splice( to, 0, moved );
		onChange( next );
		focusRow( to );
	};
	const removeRow = ( rowIndex ) => {
		const next = rows.filter( ( ignored, index ) => index !== rowIndex );
		onChange( next );
		window.setTimeout( () => {
			if ( next.length ) {
				rowRefs.current[ Math.min( rowIndex, next.length - 1 ) ]
					?.querySelector( 'input, textarea, button' )
					?.focus();
			} else {
				addButtonRef.current?.focus();
			}
		}, 0 );
	};

	return (
		<fieldset className="pwforms-actions__key-value">
			<legend>{ control.label }</legend>
			{ control.help && <p>{ control.help }</p> }
			<VStack spacing={ 3 }>
				{ rows.map( ( row, rowIndex ) => (
					<div
						key={ rowIndex }
						className="pwforms-actions__key-value-row"
						ref={ ( node ) => {
							rowRefs.current[ rowIndex ] = node;
						} }
					>
						<KeyValueKeyControl
							control={ control }
							row={ row }
							rowIndex={ rowIndex }
							onChange={ ( next ) =>
								updateRow( rowIndex, 'key', next )
							}
							choices={ choices }
						/>
						{ control.valuePlaceholders || control.formulas ? (
							<FormulaTextControl
								component={ TextControl }
								label={ sprintf(
									/* translators: 1: setting label, 2: row number. */
									__( '%1$s value %2$d', 'presswow-forms' ),
									control.label,
									rowIndex + 1
								) }
								allowFormulas={ control.formulas === true }
								value={ row?.value || '' }
								onChange={ ( next ) =>
									updateRow( rowIndex, 'value', next )
								}
								choices={ choices }
							/>
						) : (
							<TextControl
								label={ sprintf(
									/* translators: 1: setting label, 2: row number. */
									__( '%1$s value %2$d', 'presswow-forms' ),
									control.label,
									rowIndex + 1
								) }
								value={ row?.value || '' }
								onChange={ ( next ) =>
									updateRow( rowIndex, 'value', next )
								}
							/>
						) }
						<HStack
							className="pwforms-actions__key-value-controls"
							spacing={ 1 }
							expanded={ false }
						>
							{ control.reorderable && (
								<>
									<Button
										icon={ iconChevronUp }
										size="small"
										label={ sprintf(
											/* translators: 1: setting label, 2: row number. */
											__(
												'Move %1$s row %2$d up',
												'presswow-forms'
											),
											control.label,
											rowIndex + 1
										) }
										disabled={ rowIndex === 0 }
										onClick={ () =>
											moveRow( rowIndex, rowIndex - 1 )
										}
									/>
									<Button
										icon={ iconChevronDown }
										size="small"
										label={ sprintf(
											/* translators: 1: setting label, 2: row number. */
											__(
												'Move %1$s row %2$d down',
												'presswow-forms'
											),
											control.label,
											rowIndex + 1
										) }
										disabled={
											rowIndex === rows.length - 1
										}
										onClick={ () =>
											moveRow( rowIndex, rowIndex + 1 )
										}
									/>
								</>
							) }
							<Button
								icon={ iconTrash }
								size="small"
								isDestructive
								label={ sprintf(
									/* translators: 1: setting label, 2: row number. */
									__(
										'Remove %1$s row %2$d',
										'presswow-forms'
									),
									control.label,
									rowIndex + 1
								) }
								onClick={ () => removeRow( rowIndex ) }
							/>
						</HStack>
					</div>
				) ) }
				<Button
					ref={ addButtonRef }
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
	const shared = {
		label: control.label,
		help: control.help,
		value: value ?? '',
		onChange,
	};

	if ( control.type === 'text' || control.type === 'textarea' ) {
		const Component =
			control.type === 'textarea' ? TextareaControl : TextControl;
		return control.placeholders || control.formulas ? (
			<FormulaTextControl
				component={ Component }
				label={ control.label }
				help={ control.help }
				allowFormulas={ control.formulas === true }
				value={ value }
				onChange={ onChange }
				choices={ choices }
			/>
		) : (
			<Component { ...shared } />
		);
	}
	if ( control.type === 'number' ) {
		const onNumberChange = ( next ) => {
			if (
				next === null ||
				next === undefined ||
				( typeof next === 'string' && next.trim() === '' )
			) {
				onChange( '' );
				return;
			}
			const numeric = Number( next );
			if ( Number.isFinite( numeric ) ) {
				onChange( numeric );
			}
		};
		return (
			<TextControl
				{ ...shared }
				onChange={ onNumberChange }
				type="number"
				min={ control.min }
				max={ control.max }
				step={ control.step }
			/>
		);
	}
	if ( control.type === 'toggle' ) {
		return (
			<ToggleControl
				label={ control.label }
				help={ control.help }
				checked={ !! value }
				onChange={ onChange }
			/>
		);
	}
	if ( control.type === 'select' ) {
		const options = control.options || [];
		const onSelectChange = ( next ) => {
			const selected = options.find(
				( option ) => option.value === next
			);
			if ( selected?.disabled === true && next !== ( value ?? '' ) ) {
				return;
			}
			onChange( next );
		};
		return (
			<SelectControl
				{ ...shared }
				onChange={ onSelectChange }
				options={ options }
			/>
		);
	}
	if ( control.type === 'field' ) {
		return (
			<SelectControl
				{ ...shared }
				options={ fieldOptions( choices, control.inputTypes ) }
			/>
		);
	}
	if ( control.type === 'output_name' ) {
		return (
			<TextControl
				{ ...shared }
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
	if ( control.type === 'key_value' ) {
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
	const groupLabel = actionGroupLabel( action, definition, index, count );
	const settings = action.settings || {};
	const requirementChoices = (
		Array.isArray( choices ) ? choices : []
	).filter( ( choice ) => choice?.source !== 'details' );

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
					<strong>{ actionLabel( action, definition ) }</strong>
					<span className="pwforms-actions__position">
						{ sprintf(
							/* translators: 1: action position, 2: total actions. */
							__( '%1$d of %2$d', 'presswow-forms' ),
							index + 1,
							count
						) }
					</span>
				</div>
				<HStack
					className="pwforms-actions__controls"
					spacing={ 1 }
					justify="flex-end"
					expanded={ false }
				>
					<Button
						icon={ iconChevronUp }
						size="small"
						label={ sprintf(
							/* translators: %s: item label. */
							__( 'Move %s up', 'presswow-forms' ),
							groupLabel
						) }
						disabled={ index === 0 }
						onClick={ () => onMove( index - 1 ) }
					/>
					<Button
						icon={ iconChevronDown }
						size="small"
						label={ sprintf(
							/* translators: %s: item label. */
							__( 'Move %s down', 'presswow-forms' ),
							groupLabel
						) }
						disabled={ index === count - 1 }
						onClick={ () => onMove( index + 1 ) }
					/>
					<Button
						className="pwforms-actions__remove"
						icon={ iconTrash }
						size="small"
						isDestructive
						label={ sprintf(
							/* translators: %s: item label. */
							__( 'Remove %s', 'presswow-forms' ),
							groupLabel
						) }
						disabled={ count === 1 }
						onClick={ onRemove }
					/>
				</HStack>
			</HStack>

			<div className="pwforms-actions__requirement">
				<FormulaTextControl
					label={ __( 'Requirement', 'presswow-forms' ) }
					help={ __(
						'The action runs only when this condition returns true. Leave empty to always run.',
						'presswow-forms'
					) }
					mode="condition"
					value={ action.requirement || '' }
					onChange={ onRequirementChange }
					choices={ requirementChoices }
					diagnostics={ requirementDiagnostics(
						action.requirement || '',
						requirementChoices
					) }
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
						.filter( ( control ) =>
							isActionControlVisible( control, settings )
						)
						.map( ( control ) => {
							const sensitive = isSensitiveActionControl(
								action,
								control
							);
							const passwordMappings =
								passwordFieldMappingChoices(
									fields,
									action,
									control
								);
							const controlChoices = sensitive
								? [
										...choices,
										...sensitiveFieldsForActionControl(
											fields,
											action,
											control
										),
									]
								: [ ...choices, ...passwordMappings ];
							const controlElement = (
								<SettingsControl
									control={ control }
									value={ settings[ control.key ] }
									onChange={ ( next ) =>
										onPatch( { [ control.key ]: next } )
									}
									choices={ controlChoices }
								/>
							);
							return sensitive ? (
								<div
									className="pwforms-actions__sensitive-control"
									key={ control.key }
								>
									<div className="pwforms-actions__sensitive-meta">
										<strong className="pwforms-actions__sensitive-badge">
											{ __(
												'Sensitive',
												'presswow-forms'
											) }
										</strong>
										<p>
											{ __(
												'Inserted Password values are sent to this action. Use only a destination you trust.',
												'presswow-forms'
											) }
										</p>
									</div>
									{ controlElement }
								</div>
							) : (
								<Fragment key={ control.key }>
									{ controlElement }
								</Fragment>
							);
						} ) }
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
	const latestListRef = useRef( list );
	latestListRef.current = list;
	const cardRefs = useRef( [] );
	const addButtonRef = useRef();
	const definitions = Object.entries( actionTypes ).filter(
		( [ type, definition ] ) =>
			definition?.type === type && canAddAction( type, definition, list )
	);

	const move = ( action, definition, index, to ) => {
		onChange( moveAction( list, index, to ) );
		speak(
			sprintf(
				/* translators: 1: action label, 2: new position, 3: total actions. */
				__(
					'%1$s action moved to position %2$d of %3$d.',
					'presswow-forms'
				),
				actionLabel( action, definition ),
				to + 1,
				list.length
			),
			'assertive'
		);
		window.setTimeout( () => cardRefs.current[ to ]?.focus(), 0 );
	};
	const remove = ( action, definition, index ) => {
		const next = removeAt( list, index );
		onChange( next );
		speak(
			sprintf(
				/* translators: %s: item label. */
				__( '%s action removed.', 'presswow-forms' ),
				actionLabel( action, definition )
			),
			'assertive'
		);
		window.setTimeout( () => {
			if ( next.length ) {
				cardRefs.current[ Math.min( index, next.length - 1 ) ]?.focus();
			} else {
				addButtonRef.current?.focus();
			}
		}, 0 );
	};
	const add = ( type, definition ) => {
		const latestList = latestListRef.current;
		if ( latestList.length >= MAX_ACTIONS ) {
			return;
		}
		if ( ! canAddAction( type, definition, latestList ) ) {
			return;
		}
		const next = [
			...latestList,
			newAction( type, definition, latestList ),
		];
		onChange( next );
		speak(
			sprintf(
				/* translators: %s: item label. */
				__( '%s action added.', 'presswow-forms' ),
				definition.label || type
			),
			'assertive'
		);
		window.setTimeout(
			() => cardRefs.current[ next.length - 1 ]?.focus(),
			0
		);
	};

	return (
		<VStack spacing={ 4 } className="pwforms-actions">
			<div className="pwforms-actions__toolbar">
				<DropdownMenu
					className="pwforms-actions__add"
					icon={ iconPlus }
					label={ __( 'Add action', 'presswow-forms' ) }
					toggleProps={ {
						ref: addButtonRef,
						variant: 'secondary',
						disabled: list.length >= MAX_ACTIONS,
						__next40pxDefaultSize: true,
					} }
					controls={ definitions.map( ( [ type, definition ] ) => ( {
						title: definition.label,
						icon: definition.icon,
						onClick: () => add( type, definition ),
					} ) ) }
				/>
			</div>
			<div className="pwforms-actions__list">
				{ list.map( ( action, index ) => {
					const definition = actionTypes[ action.type ];
					return (
						<ActionCard
							key={ action.id }
							action={ action }
							definition={ definition }
							index={ index }
							count={ list.length }
							fields={ fields }
							choices={ availableFieldsForAction(
								fields,
								list,
								actionTypes,
								index
							) }
							onPatch={ ( patch ) =>
								onChange(
									patchSettingsAt( list, index, patch )
								)
							}
							onRequirementChange={ ( requirement ) =>
								onChange(
									patchRequirementAt(
										list,
										index,
										requirement
									)
								)
							}
							onMove={ ( to ) =>
								move( action, definition, index, to )
							}
							onRemove={ () =>
								remove( action, definition, index )
							}
							cardRef={ ( node ) => {
								cardRefs.current[ index ] = node;
							} }
						/>
					);
				} ) }
			</div>
		</VStack>
	);
};

export { ActionsSection, ActionCard, KeyValueControl, SettingsControl };
