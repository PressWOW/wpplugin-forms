import { speak } from '@wordpress/a11y';
import {
	Button,
	Card,
	CardBody,
	CardFooter,
	Modal,
	Notice,
	TextControl,
} from '@wordpress/components';
import { useInstanceId } from '@wordpress/compose';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	iconChevronDown as chevronDown,
	iconChevronUp as chevronUp,
	iconTrash as trash,
} from '../icons';
import {
	diagnoseChoiceOptionValues,
	normalizeChoiceOptionValue,
} from './choice-option-diagnostics';

let draftSequence = 0;

const createDraftKey = () => `pwforms-option-${ ++draftSequence }`;

const invalidDropdownOptionTextPattern =
	/[<>\u0000-\u001f\u007f]|%[a-f0-9]{2}/i;

export const normalizeDropdownOptionValue = normalizeChoiceOptionValue;

const createGeneratedOption = ( options, startingNumber = 1 ) => {
	const usedValues = new Set(
		options.map( ( option ) =>
			normalizeDropdownOptionValue( option.value )
		)
	);
	let optionNumber = startingNumber;
	while ( usedValues.has( `option-${ optionNumber }` ) ) {
		optionNumber++;
	}

	return {
		label: sprintf(
			/* translators: %d: Option number. */
			__( 'Option %d', 'presswow-forms' ),
			optionNumber
		),
		value: `option-${ optionNumber }`,
		defaultChecked: false,
	};
};

const getDropdownOptions = ( options ) => {
	const current = Array.isArray( options ) ? [ ...options ] : [];
	while ( current.length < 2 ) {
		current.push( createGeneratedOption( current, current.length + 1 ) );
	}
	return current;
};

const allocateDraftKey = ( options, keyFactory ) => {
	const usedKeys = new Set(
		options.map( ( option ) => String( option._editorKey || '' ) )
	);

	for ( let attempt = 0; attempt < 100; attempt++ ) {
		const candidate = String( keyFactory() || '' );
		if ( candidate && ! usedKeys.has( candidate ) ) {
			return candidate;
		}
	}

	let fallback = createDraftKey();
	while ( usedKeys.has( fallback ) ) {
		fallback = createDraftKey();
	}
	return fallback;
};

export const getDropdownOptionControlId = ( editorKey, field ) => {
	const safeKey = String( editorKey || 'option' ).replace(
		/[^A-Za-z0-9_-]/g,
		'-'
	);
	return `pwforms-dropdown-option-${ safeKey }-${ field }`;
};

export const cloneDropdownOptions = ( options, keyFactory = createDraftKey ) =>
	getDropdownOptions( options ).reduce( ( draft, option ) => {
		const nextOption = { ...option };
		delete nextOption._editorKey;
		return [
			...draft,
			{
				...nextOption,
				_editorKey: allocateDraftKey( draft, keyFactory ),
			},
		];
	}, [] );

export const addDropdownOption = ( options, keyFactory = createDraftKey ) => {
	const generatedOption = createGeneratedOption( options );

	return [
		...options,
		{
			...generatedOption,
			_editorKey: allocateDraftKey( options, keyFactory ),
		},
	];
};

export const moveDropdownOption = ( options, from, to ) => {
	if (
		! Array.isArray( options ) ||
		! Number.isInteger( from ) ||
		! Number.isInteger( to ) ||
		from < 0 ||
		from >= options.length ||
		to < 0 ||
		to >= options.length ||
		from === to
	) {
		return options;
	}

	const next = [ ...options ];
	const [ moved ] = next.splice( from, 1 );
	next.splice( to, 0, moved );
	return next;
};

export const removeDropdownOption = ( options, editorKey, minimum = 2 ) => {
	if ( ! Array.isArray( options ) || options.length <= minimum ) {
		return options;
	}

	const index = options.findIndex(
		( option ) => option._editorKey === editorKey
	);
	if ( -1 === index ) {
		return options;
	}

	return options.filter( ( option, optionIndex ) => optionIndex !== index );
};

export const getDropdownDefaultKey = ( options, defaultValue ) => {
	const normalizedDefault = normalizeDropdownOptionValue( defaultValue );
	return normalizedDefault
		? options.find(
				( option ) =>
					normalizeDropdownOptionValue( option.value ) ===
					normalizedDefault
			)?._editorKey || ''
		: '';
};

export const validateDropdownOptions = ( options ) => {
	const draft = Array.isArray( options ) ? options : [];
	const errors = {};
	const optionCountError =
		draft.length < 2
			? __( 'Add at least two options.', 'presswow-forms' )
			: '';

	draft.forEach( ( option, index ) => {
		const editorKey = option._editorKey || `option-${ index + 1 }`;
		const rawLabel = String( option.label ?? '' );
		const label = normalizeDropdownOptionValue( rawLabel );
		const rawValue = String( option.value ?? '' );
		const value = normalizeDropdownOptionValue( rawValue );
		const rowErrors = {};

		if ( ! label ) {
			rowErrors.label = __( 'Enter an option label.', 'presswow-forms' );
		} else if ( invalidDropdownOptionTextPattern.test( rawLabel ) ) {
			rowErrors.label = __(
				'Remove angle brackets, control characters, and codes like %20.',
				'presswow-forms'
			);
		}
		if ( ! value ) {
			rowErrors.value = __( 'Enter an option value.', 'presswow-forms' );
		} else if ( invalidDropdownOptionTextPattern.test( rawValue ) ) {
			rowErrors.value = __(
				'Remove angle brackets, control characters, and codes like %20.',
				'presswow-forms'
			);
		}

		if ( Object.keys( rowErrors ).length ) {
			errors[ editorKey ] = rowErrors;
		}
	} );

	const duplicateValues = diagnoseChoiceOptionValues( draft );
	Object.entries( duplicateValues.fields ).forEach(
		( [ index, fieldErrors ] ) => {
			const editorKey = draft[ Number( index ) ]?._editorKey;
			if ( editorKey && fieldErrors.value ) {
				errors[ editorKey ] = {
					...( errors[ editorKey ] || {} ),
					value: fieldErrors.value,
				};
			}
		}
	);

	let firstInvalidControlId = optionCountError
		? 'pwforms-dropdown-options-add'
		: '';
	if ( ! firstInvalidControlId ) {
		for ( const option of draft ) {
			const rowErrors = errors[ option._editorKey ];
			if ( rowErrors?.label ) {
				firstInvalidControlId = getDropdownOptionControlId(
					option._editorKey,
					'label'
				);
				break;
			}
			if ( rowErrors?.value ) {
				firstInvalidControlId = getDropdownOptionControlId(
					option._editorKey,
					'value'
				);
				break;
			}
		}
	}

	return {
		errors,
		firstInvalidControlId,
		isValid: ! optionCountError && 0 === Object.keys( errors ).length,
		optionCountError,
	};
};

export const commitDropdownDraft = ( options, defaultKey ) => ( {
	options: options.map( ( option ) => {
		const committedOption = { ...option };
		delete committedOption._editorKey;
		committedOption.label = normalizeDropdownOptionValue(
			committedOption.label
		);
		committedOption.value = normalizeDropdownOptionValue(
			committedOption.value
		);
		return committedOption;
	} ),
	defaultValue: normalizeDropdownOptionValue(
		options.find( ( option ) => option._editorKey === defaultKey )?.value
	),
} );

const revealFocusedOptionControl = ( event ) => {
	if (
		event.target !== event.currentTarget &&
		'function' === typeof event.target.scrollIntoView
	) {
		event.target.scrollIntoView( {
			block: 'nearest',
			inline: 'nearest',
		} );
	}
};

export const DropdownOptionsModal = ( {
	options,
	defaultValue,
	onApply,
	onCancel,
} ) => {
	const [ draft, setDraft ] = useState( () =>
		cloneDropdownOptions( options )
	);
	const [ defaultKey, setDefaultKey ] = useState( () =>
		getDropdownDefaultKey( draft, defaultValue )
	);
	const validation = validateDropdownOptions( draft );
	const [ focusRequest, setFocusRequest ] = useState( {
		controlId: '',
		sequence: 0,
	} );
	const defaultGroupName = useInstanceId(
		DropdownOptionsModal,
		'pwforms-dropdown-options-default'
	);
	const tableLegendId = `${ defaultGroupName }-legend`;

	useEffect( () => {
		if ( ! focusRequest.controlId ) {
			return;
		}
		document.getElementById( focusRequest.controlId )?.focus();
	}, [ focusRequest ] );

	const updateOption = ( editorKey, field, value ) => {
		setDraft( ( current ) =>
			current.map( ( option ) =>
				option._editorKey === editorKey
					? { ...option, [ field ]: value }
					: option
			)
		);
	};

	const moveOption = ( index, nextIndex ) => {
		setDraft( ( current ) =>
			moveDropdownOption( current, index, nextIndex )
		);
		speak(
			sprintf(
				/* translators: 1: Previous option position, 2: New option position. */
				__( 'Moved option %1$d to position %2$d.', 'presswow-forms' ),
				index + 1,
				nextIndex + 1
			),
			'assertive'
		);
	};

	const removeOption = ( option, index ) => {
		const nextDraft = removeDropdownOption( draft, option._editorKey );
		const nextIndex = Math.min( index, nextDraft.length - 1 );
		const nextOption = nextDraft[ nextIndex ];
		setDraft( nextDraft );
		if ( defaultKey === option._editorKey ) {
			setDefaultKey( '' );
		}
		if ( nextOption ) {
			setFocusRequest( ( current ) => ( {
				controlId: getDropdownOptionControlId(
					nextOption._editorKey,
					'label'
				),
				sequence: current.sequence + 1,
			} ) );
		}
		speak(
			sprintf(
				/* translators: %d: Removed option position. */
				__( 'Removed option %d.', 'presswow-forms' ),
				index + 1
			),
			'assertive'
		);
	};

	const applyDraft = () => {
		const nextValidation = validateDropdownOptions( draft );
		if ( ! nextValidation.isValid ) {
			setFocusRequest( ( current ) => ( {
				controlId: nextValidation.firstInvalidControlId,
				sequence: current.sequence + 1,
			} ) );
			return;
		}
		onApply( commitDropdownDraft( draft, defaultKey ) );
	};

	return (
		<Modal
			title={ __( 'Dropdown options', 'presswow-forms' ) }
			className="preferences-modal pwforms-preferences-modal pwforms-dropdown-options-modal"
			onRequestClose={ onCancel }
			isFullScreen={ false }
		>
			<div className="pwforms-dropdown-options-modal__layout">
				<div className="pwforms-dropdown-options-modal__body">
					<section className="pwforms-dropdown-options-modal__intro">
						<h2>{ __( 'Options', 'presswow-forms' ) }</h2>
						<p>
							{ __(
								'Set option labels, submitted values, and order.',
								'presswow-forms'
							) }
						</p>
					</section>

					{ ! validation.isValid && (
						<Notice status="error" isDismissible={ false }>
							{ validation.optionCountError ||
								__(
									'Fix the option errors below.',
									'presswow-forms'
								) }
						</Notice>
					) }

					<Card className="pwforms-dropdown-options-modal__table">
						<CardBody>
							<fieldset className="pwforms-dropdown-options-modal__fieldset">
								<legend
									id={ tableLegendId }
									className="pwforms-dropdown-options-modal__legend"
								>
									{ __(
										'Dropdown options',
										'presswow-forms'
									) }
								</legend>
								<div
									className="pwforms-dropdown-options-modal__table-scroll"
									role="region"
									aria-labelledby={ tableLegendId }
									onFocusCapture={
										revealFocusedOptionControl
									}
									tabIndex={ 0 }
								>
									<table>
										<thead>
											<tr className="pwforms-dropdown-options-modal__header">
												<th
													className="pwforms-dropdown-options-modal__label"
													scope="col"
												>
													{ __(
														'Label',
														'presswow-forms'
													) }
												</th>
												<th
													className="pwforms-dropdown-options-modal__value"
													scope="col"
												>
													{ __(
														'Value',
														'presswow-forms'
													) }
												</th>
												<th
													className="pwforms-dropdown-options-modal__order"
													scope="col"
												>
													{ __(
														'Order',
														'presswow-forms'
													) }
												</th>
												<th
													className="pwforms-dropdown-options-modal__remove"
													scope="col"
												>
													{ __(
														'Remove',
														'presswow-forms'
													) }
												</th>
											</tr>
										</thead>
										<tbody>
											{ draft.map( ( option, index ) => {
												const optionNumber = index + 1;
												const labelId =
													getDropdownOptionControlId(
														option._editorKey,
														'label'
													);
												const valueId =
													getDropdownOptionControlId(
														option._editorKey,
														'value'
													);
												return (
													<tr
														className="pwforms-dropdown-options-modal__row"
														data-pwforms-option-index={
															index
														}
														key={
															option._editorKey
														}
													>
														<td className="pwforms-dropdown-options-modal__label">
															<TextControl
																id={ labelId }
																aria-invalid={
																	!! validation
																		.errors[
																		option
																			._editorKey
																	]?.label
																}
																label={ __(
																	'Label',
																	'presswow-forms'
																) }
																hideLabelFromVision
																value={
																	option.label ??
																	''
																}
																onChange={ (
																	value
																) =>
																	updateOption(
																		option._editorKey,
																		'label',
																		value
																	)
																}
																help={
																	validation
																		.errors[
																		option
																			._editorKey
																	]?.label
																}
															/>
														</td>
														<td className="pwforms-dropdown-options-modal__value">
															<TextControl
																id={ valueId }
																aria-invalid={
																	!! validation
																		.errors[
																		option
																			._editorKey
																	]?.value
																}
																label={ __(
																	'Value',
																	'presswow-forms'
																) }
																hideLabelFromVision
																value={
																	option.value ??
																	''
																}
																onChange={ (
																	value
																) =>
																	updateOption(
																		option._editorKey,
																		'value',
																		value
																	)
																}
																help={
																	validation
																		.errors[
																		option
																			._editorKey
																	]?.value
																}
															/>
														</td>
														<td className="pwforms-dropdown-options-modal__order">
															<div className="pwforms-dropdown-options-modal__order-actions">
																<Button
																	icon={
																		chevronUp
																	}
																	label={ sprintf(
																		/* translators: %d: Option position. */
																		__(
																			'Move option %d up',
																			'presswow-forms'
																		),
																		optionNumber
																	) }
																	disabled={
																		0 ===
																		index
																	}
																	onClick={ () =>
																		moveOption(
																			index,
																			index -
																				1
																		)
																	}
																	__next40pxDefaultSize
																/>
																<Button
																	icon={
																		chevronDown
																	}
																	label={ sprintf(
																		/* translators: %d: Option position. */
																		__(
																			'Move option %d down',
																			'presswow-forms'
																		),
																		optionNumber
																	) }
																	disabled={
																		index ===
																		draft.length -
																			1
																	}
																	onClick={ () =>
																		moveOption(
																			index,
																			index +
																				1
																		)
																	}
																	__next40pxDefaultSize
																/>
															</div>
														</td>
														<td className="pwforms-dropdown-options-modal__remove">
															<Button
																icon={ trash }
																label={ sprintf(
																	/* translators: %d: Option position. */
																	__(
																		'Remove option %d',
																		'presswow-forms'
																	),
																	optionNumber
																) }
																disabled={
																	draft.length <=
																	2
																}
																isDestructive
																onClick={ () =>
																	removeOption(
																		option,
																		index
																	)
																}
																__next40pxDefaultSize
															/>
														</td>
													</tr>
												);
											} ) }
										</tbody>
									</table>
								</div>
							</fieldset>
						</CardBody>
					</Card>

					<Button
						id="pwforms-dropdown-options-add"
						className="pwforms-dropdown-options-modal__add"
						variant="secondary"
						onClick={ () =>
							setDraft( ( current ) =>
								addDropdownOption( current )
							)
						}
						__next40pxDefaultSize
					>
						{ __( 'Add option', 'presswow-forms' ) }
					</Button>
				</div>

				<CardFooter className="pwforms-dropdown-options-modal__footer">
					<Button onClick={ onCancel } __next40pxDefaultSize>
						{ __( 'Cancel', 'presswow-forms' ) }
					</Button>
					<Button
						variant="primary"
						onClick={ applyDraft }
						__next40pxDefaultSize
					>
						{ __( 'Apply', 'presswow-forms' ) }
					</Button>
				</CardFooter>
			</div>
		</Modal>
	);
};
