import { speak } from '@wordpress/a11y';
import {
	Button,
	CardFooter,
	Dropdown,
	MenuGroup,
	MenuItem,
	Notice,
} from '@wordpress/components';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { ScopedModal } from '../compat/ScopedModal';
import { fieldChoicesBeforeIndex } from '../formulas/field-formulas';
import { usePostSavingLock } from '../save-lock';
import { validationParameterControlId } from './RuleParameters';
import { validateValidationRules } from './validation-diagnostics';
import {
	addValidationRule,
	cloneValidationDraft,
	commitValidationDraft,
	getAddableValidationDefinitions,
	getEqualsChoicesFromIndex,
	hasRuleError,
	MAX_VALIDATION_RULES,
	moveValidationRule,
	removeValidationRule,
	ruleDefs,
	updateValidationRule,
	validationFieldIndex,
} from './validation-model';
import { ValidationRuleCard } from './ValidationRuleCard';

const GROUP_LABELS = {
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
	const defs = ruleDefs();
	const descriptors = useMemo(
		() => validationFieldIndex( blocks ),
		[ blocks ]
	);
	const equalsChoices = useMemo(
		() => getEqualsChoicesFromIndex( descriptors, clientId ),
		[ descriptors, clientId ]
	);
	const [ draft, setDraft ] = useState( () =>
		cloneValidationDraft(
			{ inputType: fieldType, validationRules: rules },
			defs
		)
	);
	const diagnostics = useMemo(
		() =>
			validateValidationRules( draft, {
				fieldType,
				descriptors,
				currentClientId: clientId,
				equalsChoices,
				definitions: defs,
			} ),
		[ clientId, defs, descriptors, draft, equalsChoices, fieldType ]
	);
	const [ expanded, setExpanded ] = useState(
		() =>
			new Set(
				draft
					.filter( ( _, i ) =>
						hasRuleError( diagnostics.rules[ i ] )
					)
					.map( ( r ) => r.id )
			)
	);
	const [ focus, setFocus ] = useState( null );
	const formulaChoices = useMemo( () => {
		const idx = descriptors.findIndex( ( f ) => f.clientId === clientId );
		return [
			{
				key: 'value',
				label: __( 'This field value', 'presswow-forms' ),
				placeholder: '%value%',
				source: 'field',
			},
			...fieldChoicesBeforeIndex(
				descriptors,
				Math.max( 0, idx ),
				[ 'value' ],
				{ includePasswords: true }
			),
		];
	}, [ clientId, descriptors ] );
	const addable = useMemo(
		() => getAddableValidationDefinitions( fieldType, draft, defs ),
		[ defs, draft, fieldType ]
	);

	usePostSavingLock(
		'pwforms-validation-rules-draft',
		! diagnostics.isValid,
		{ autosave: false }
	);

	useEffect( () => {
		if ( ! focus ) {
			return;
		}
		const target = focus.controlId
			? document.getElementById( focus.controlId )
			: document
					.getElementById(
						`pwforms-validation-rule-${ focus.ruleId }`
					)
					?.querySelector( 'button' );
		if ( focus.controlId ) {
			target?.scrollIntoView?.( { block: 'nearest' } );
		}
		target?.focus();
		setFocus( null );
	}, [ focus ] );

	const toggleExpanded = ( id, collapse ) =>
		setExpanded( ( cur ) => {
			const next = new Set( cur );
			if ( collapse && next.has( id ) ) {
				next.delete( id );
			} else {
				next.add( id );
			}
			return next;
		} );

	const labelOf = ( type ) => defs[ type ]?.label || type;

	const add = ( type, close ) => {
		const next = addValidationRule( draft, type, defs );
		const added = next[ next.length - 1 ];
		setDraft( next );
		toggleExpanded( added.id );
		setFocus( { ruleId: added.id } );
		close();
		speak(
			sprintf(
				/* translators: 1: Validation rule name, 2: New rule position. */
				__( 'Added %1$s at position %2$d.', 'presswow-forms' ),
				labelOf( type ),
				next.length
			),
			'assertive'
		);
	};

	const move = ( from, to ) => {
		const moved = draft[ from ];
		setDraft( moveValidationRule( draft, from, to ) );
		setFocus( { ruleId: moved.id } );
		speak(
			sprintf(
				/* translators: 1: Validation rule name, 2: New rule position. */
				__( 'Moved %1$s to position %2$d.', 'presswow-forms' ),
				labelOf( moved.type ),
				to + 1
			),
			'assertive'
		);
	};

	const remove = ( rule, index ) => {
		const next = removeValidationRule( draft, rule.id );
		const nextId = next[ Math.min( index, next.length - 1 ) ]?.id;
		setDraft( next );
		setFocus( nextId ? { ruleId: nextId } : null );
		speak(
			sprintf(
				/* translators: %s: Validation rule name. */
				__( 'Removed %s.', 'presswow-forms' ),
				labelOf( rule.type )
			),
			'assertive'
		);
	};

	const reviewFirstError = () => {
		const id = diagnostics.firstInvalidRuleId;
		if ( ! id ) {
			return;
		}
		toggleExpanded( id );
		setFocus( {
			controlId: validationParameterControlId(
				id,
				diagnostics.firstInvalidParameter || 'message'
			),
		} );
		speak(
			__(
				'Moved to the first invalid validation setting.',
				'presswow-forms'
			),
			'assertive'
		);
	};

	return (
		<ScopedModal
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
												label={ GROUP_LABELS[ group ] }
											>
												{ items.map( ( def ) => (
													<MenuItem
														key={ def.type }
														info={ def.description }
														onClick={ () =>
															add(
																def.type,
																onClose
															)
														}
													>
														{ def.label }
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
					onFocus={ ( e ) =>
						e.target.scrollIntoView?.( { block: 'nearest' } )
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
								definition={ defs[ rule.type ] }
								diagnostics={ diagnostics.rules[ index ] }
								equalsChoices={ equalsChoices }
								expanded={ expanded.has( rule.id ) }
								formulaChoices={ formulaChoices }
								index={ index }
								total={ draft.length }
								onMove={ move }
								onRemove={ () => remove( rule, index ) }
								onToggle={ () =>
									toggleExpanded( rule.id, true )
								}
								onUpdate={ ( patch ) =>
									setDraft( ( cur ) =>
										updateValidationRule(
											cur,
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
								commitValidationDraft( draft, fieldType, defs )
							)
						}
						__next40pxDefaultSize
					>
						{ __( 'Apply', 'presswow-forms' ) }
					</Button>
				</CardFooter>
			</div>
		</ScopedModal>
	);
};
