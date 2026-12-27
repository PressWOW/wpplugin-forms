import { speak } from '@wordpress/a11y';
import {
	Button,
	CardFooter,
	Dropdown,
	MenuGroup,
	MenuItem,
	Modal,
	Notice,
} from '@wordpress/components';
import { useDispatch } from '@wordpress/data';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { fieldChoicesBeforeIndex } from '../formulas/field-formulas';
import {
	addValidationRule,
	cloneValidationDraft,
	commitValidationDraft,
	getAddableValidationDefinitions,
	getEqualsChoicesFromIndex,
	MAX_VALIDATION_RULES,
	moveValidationRule,
	removeValidationRule,
	updateValidationRule,
	validationFieldIndex,
} from './validation-model';
import { validateValidationRules } from './validation-diagnostics';
import { ValidationRuleCard } from './ValidationRuleCard';

const groupLabels = {
	standard: __( 'Standard', 'presswow-forms' ),
	fieldSpecific: __( 'Field-specific', 'presswow-forms' ),
	custom: __( 'Custom', 'presswow-forms' ),
};

export const ValidationRulesModal = ( {
	blocks,
	clientId,
	fieldType,
	onApply,
	onCancel,
	rules,
} ) => {
	const definitions =
		globalThis.pwformsEditorConfig?.validationRuleDefinitions || {};
	const descriptors = useMemo(
		() => validationFieldIndex( blocks ),
		[ blocks ]
	);
	const currentIndex = descriptors.findIndex(
		( field ) => field.clientId === clientId
	);
	const equalsChoices = useMemo(
		() => getEqualsChoicesFromIndex( descriptors, clientId ),
		[ descriptors, clientId ]
	);
	const [ draft, setDraft ] = useState( () =>
		cloneValidationDraft(
			{ inputType: fieldType, validationRules: rules },
			definitions
		)
	);
	const [ initialDiagnostics ] = useState( () =>
		validateValidationRules( draft, {
			fieldType,
			descriptors,
			currentClientId: clientId,
			equalsChoices,
			definitions,
		} )
	);
	const [ expanded, setExpanded ] = useState(
		() =>
			new Set(
				draft
					.filter( ( rule, index ) => {
						const errors = initialDiagnostics.rules[ index ];
						return Boolean(
							errors?.general ||
							errors?.message ||
							Object.keys( errors?.parameters || {} ).length
						);
					} )
					.map( ( rule ) => rule.id )
			)
	);
	const [ focusId, setFocusId ] = useState( '' );
	const [ focusControlId, setFocusControlId ] = useState( '' );
	const bodyRef = useRef();
	const formulaChoices = useMemo(
		() => [
			{
				key: 'value',
				label: __( 'This field value', 'presswow-forms' ),
				placeholder: '%value%',
				source: 'field',
			},
			...fieldChoicesBeforeIndex(
				descriptors,
				Math.max( 0, currentIndex ),
				[ 'value' ],
				{ includePasswords: true }
			),
		],
		[ currentIndex, descriptors ]
	);
	const diagnostics = validateValidationRules( draft, {
		fieldType,
		descriptors,
		currentClientId: clientId,
		equalsChoices,
		definitions,
	} );
	const { lockPostSaving, unlockPostSaving } = useDispatch( 'core/editor' );
	const addable = getAddableValidationDefinitions(
		fieldType,
		draft,
		definitions
	);

	useEffect( () => {
		if ( focusControlId ) {
			const control = document.getElementById( focusControlId );
			control?.scrollIntoView?.( { block: 'nearest' } );
			control?.focus();
			setFocusControlId( '' );
			return;
		}
		if ( focusId ) {
			document
				.getElementById( `pwforms-validation-rule-${ focusId }` )
				?.querySelector( 'button' )
				?.focus();
		}
	}, [ focusControlId, focusId ] );

	useEffect( () => {
		const lockName = 'pwforms-validation-rules-draft';
		if ( diagnostics.isValid ) {
			unlockPostSaving?.( lockName );
		} else {
			lockPostSaving?.( lockName );
		}
		return () => unlockPostSaving?.( lockName );
	}, [ diagnostics.isValid, lockPostSaving, unlockPostSaving ] );

	const add = ( type, close ) => {
		const next = addValidationRule( draft, type, definitions );
		const added = next[ next.length - 1 ];
		setDraft( next );
		setExpanded( ( current ) => new Set( [ ...current, added.id ] ) );
		setFocusId( added.id );
		close();
		speak(
			sprintf(
				/* translators: 1: Validation rule name, 2: New rule position. */
				__( 'Added %1$s at position %2$d.', 'presswow-forms' ),
				definitions[ type ]?.label || type,
				next.length
			),
			'assertive'
		);
	};
	const move = ( from, to ) => {
		const moved = draft[ from ];
		setDraft( moveValidationRule( draft, from, to ) );
		setFocusId( moved.id );
		speak(
			sprintf(
				/* translators: 1: Validation rule name, 2: New rule position. */
				__( 'Moved %1$s to position %2$d.', 'presswow-forms' ),
				definitions[ moved.type ]?.label || moved.type,
				to + 1
			),
			'assertive'
		);
	};
	const remove = ( rule, index ) => {
		const next = removeValidationRule( draft, rule.id );
		setDraft( next );
		setFocusId( next[ Math.min( index, next.length - 1 ) ]?.id || '' );
		speak(
			sprintf(
				/* translators: %s: Validation rule name. */
				__( 'Removed %s.', 'presswow-forms' ),
				definitions[ rule.type ]?.label || rule.type
			),
			'assertive'
		);
	};
	const reviewFirstError = () => {
		const ruleId = diagnostics.firstInvalidRuleId;
		if ( ! ruleId ) {
			return;
		}
		setExpanded( ( current ) => new Set( [ ...current, ruleId ] ) );
		setFocusControlId(
			`pwforms-validation-${ ruleId }-${
				diagnostics.firstInvalidParameter || 'message'
			}`
		);
		speak(
			__(
				'Moved to the first invalid validation setting.',
				'presswow-forms'
			),
			'assertive'
		);
	};

	return (
		<Modal
			className="pwforms-validation-modal"
			focusOnMount="firstContentElement"
			onRequestClose={ onCancel }
			title={ __( 'Validation rules', 'presswow-forms' ) }
		>
			<div className="pwforms-validation-modal__shell">
				<div className="pwforms-validation-modal__toolbar">
					<div>
						<strong>
							{ sprintf(
								/* translators: %d: Total number of validation rules. */
								_n(
									'%d rule',
									'%d rules',
									draft.length,
									'presswow-forms'
								),
								draft.length
							) }
						</strong>
						<span>
							{ __(
								'All rules must pass. Messages appear in this order.',
								'presswow-forms'
							) }
						</span>
					</div>
					<Dropdown
						renderToggle={ ( { isOpen, onToggle } ) => (
							<Button
								variant="primary"
								aria-expanded={ isOpen }
								disabled={
									draft.length >= MAX_VALIDATION_RULES
								}
								onClick={ onToggle }
								__next40pxDefaultSize
							>
								{ __( 'Add rule', 'presswow-forms' ) }
							</Button>
						) }
						renderContent={ ( { onClose } ) => (
							<div className="pwforms-validation-modal__add-menu">
								{ Object.entries( addable ).map(
									( [ group, items ] ) =>
										items.length ? (
											<MenuGroup
												key={ group }
												label={ groupLabels[ group ] }
											>
												{ items.map( ( definition ) => (
													<MenuItem
														key={ definition.type }
														info={
															definition.description
														}
														onClick={ () =>
															add(
																definition.type,
																onClose
															)
														}
													>
														{ definition.label }
													</MenuItem>
												) ) }
											</MenuGroup>
										) : null
								) }
							</div>
						) }
					/>
				</div>
				{ draft.length >= MAX_VALIDATION_RULES && (
					<Notice status="info" isDismissible={ false }>
						{ __(
							'This field has the maximum of 20 rules, including mandatory rules.',
							'presswow-forms'
						) }
					</Notice>
				) }
				{ ! diagnostics.isValid && (
					<Notice status="error" isDismissible={ false }>
						<p>
							{ __(
								'Correct the highlighted validation setting before applying.',
								'presswow-forms'
							) }
						</p>
						{ diagnostics.firstInvalidRuleId && (
							<Button variant="link" onClick={ reviewFirstError }>
								{ __( 'Review first error', 'presswow-forms' ) }
							</Button>
						) }
					</Notice>
				) }
				<div
					className="pwforms-validation-modal__body"
					ref={ bodyRef }
					onFocus={ ( event ) =>
						event.target.scrollIntoView?.( { block: 'nearest' } )
					}
				>
					{ ! draft.length ? (
						<div className="pwforms-validation-modal__empty">
							<strong>
								{ __(
									'No validation rules yet',
									'presswow-forms'
								) }
							</strong>
							<p>
								{ __(
									'Add a rule when this field needs more than its built-in format checks.',
									'presswow-forms'
								) }
							</p>
						</div>
					) : (
						draft.map( ( rule, index ) => (
							<ValidationRuleCard
								key={ rule.id }
								rule={ rule }
								definition={ definitions[ rule.type ] }
								diagnostics={ diagnostics.rules[ index ] }
								equalsChoices={ equalsChoices }
								expanded={ expanded.has( rule.id ) }
								formulaChoices={ formulaChoices }
								index={ index }
								total={ draft.length }
								onMove={ move }
								onRemove={ () => remove( rule, index ) }
								onToggle={ () =>
									setExpanded( ( current ) => {
										const next = new Set( current );
										if ( next.has( rule.id ) ) {
											next.delete( rule.id );
										} else {
											next.add( rule.id );
										}
										return next;
									} )
								}
								onUpdate={ ( patch ) =>
									setDraft( ( current ) =>
										updateValidationRule(
											current,
											rule.id,
											patch
										)
									)
								}
							/>
						) )
					) }
				</div>
				<CardFooter className="pwforms-validation-modal__footer">
					<Button
						variant="tertiary"
						onClick={ onCancel }
						__next40pxDefaultSize
					>
						{ __( 'Cancel', 'presswow-forms' ) }
					</Button>
					<Button
						variant="primary"
						disabled={ ! diagnostics.isValid }
						onClick={ () =>
							onApply(
								commitValidationDraft(
									draft,
									fieldType,
									definitions
								)
							)
						}
						__next40pxDefaultSize
					>
						{ __( 'Apply', 'presswow-forms' ) }
					</Button>
				</CardFooter>
			</div>
		</Modal>
	);
};
