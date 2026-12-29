import { Button, Card, CardBody, TextareaControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { iconChevronDown, iconChevronUp, iconTrash } from '../icons';
import { RuleParameters, validationParameterControlId } from './RuleParameters';
import { draftRule, hasRuleError } from './validation-model';

const DEFAULT_MSG = { messageMode: 'default', message: '' };

export const ValidationRuleCard = ( {
	definition,
	diagnostics = { parameters: {} },
	equalsChoices,
	expanded,
	formulaChoices,
	index,
	onMove,
	onRemove,
	onToggle,
	onUpdate,
	rule,
	total,
} ) => {
	const label = definition?.label || __( 'Invalid rule', 'presswow-forms' );
	const isCustom = rule.messageMode === 'custom';
	const msg = isCustom
		? rule.message || ''
		: definition?.defaultMessage || '';
	const msgId = validationParameterControlId( rule.id, 'message' );
	const msgStatusId = `${ msgId }-status`;

	return (
		<Card
			className={ `pwforms-validation-rule${
				hasRuleError( diagnostics ) ? ' has-error' : ''
			}` }
			id={ `pwforms-validation-rule-${ rule.id }` }
		>
			<div className="pwforms-validation-rule__header">
				<div
					className="pwforms-validation-rule__order"
					aria-hidden="true"
				>
					<span>{ index + 1 }</span>
					<i />
				</div>
				<div className="pwforms-validation-rule__identity">
					<strong>{ label }</strong>
					{ rule.mandatory && (
						<span className="pwforms-validation-rule__mandatory">
							{ __( 'Mandatory', 'presswow-forms' ) }
						</span>
					) }
					<span className="pwforms-validation-rule__description">
						{ definition?.description }
					</span>
				</div>
				<div className="pwforms-validation-rule__actions">
					<Button
						icon={ iconChevronUp }
						label={ sprintf(
							/* translators: %s: item label. */
							__( 'Move %s up', 'presswow-forms' ),
							label
						) }
						disabled={ index === 0 }
						onClick={ () => onMove( index, index - 1 ) }
					/>
					<Button
						icon={ iconChevronDown }
						label={ sprintf(
							/* translators: %s: item label. */
							__( 'Move %s down', 'presswow-forms' ),
							label
						) }
						disabled={ index === total - 1 }
						onClick={ () => onMove( index, index + 1 ) }
					/>
					{ ! rule.mandatory && (
						<Button
							icon={ iconTrash }
							isDestructive
							label={ sprintf(
								/* translators: %s: item label. */
								__( 'Remove %s', 'presswow-forms' ),
								label
							) }
							onClick={ onRemove }
						/>
					) }
					<Button
						aria-expanded={ expanded }
						label={
							expanded
								? sprintf(
										/* translators: %s: item label. */
										__( 'Collapse %s', 'presswow-forms' ),
										label
									)
								: sprintf(
										/* translators: %s: item label. */
										__( 'Edit %s', 'presswow-forms' ),
										label
									)
						}
						onClick={ onToggle }
					>
						{ expanded
							? __( 'Done', 'presswow-forms' )
							: __( 'Edit', 'presswow-forms' ) }
					</Button>
				</div>
			</div>
			{ expanded && (
				<CardBody className="pwforms-validation-rule__body">
					{ diagnostics.general && (
						<p
							className="pwforms-validation-rule__error"
							role="alert"
						>
							{ diagnostics.general }
						</p>
					) }
					<div className="pwforms-validation-rule__parameters">
						<RuleParameters
							definition={ definition }
							rule={ draftRule( rule ) }
							errors={ diagnostics.parameters }
							results={ diagnostics.parameterResults }
							equalsChoices={ equalsChoices }
							formulaChoices={ formulaChoices }
							onChange={ ( parameters ) =>
								onUpdate( { parameters } )
							}
						/>
					</div>
					<div className="pwforms-validation-rule__message">
						<TextareaControl
							id={ msgId }
							label={ __(
								'Validation message',
								'presswow-forms'
							) }
							aria-invalid={
								diagnostics.message ? true : undefined
							}
							aria-describedby={
								diagnostics.message ? msgStatusId : undefined
							}
							help={
								isCustom
									? __(
											'Custom message for this form translation.',
											'presswow-forms'
										)
									: __(
											'Using the translated plugin default.',
											'presswow-forms'
										)
							}
							value={ msg }
							onChange={ ( message ) =>
								onUpdate(
									message
										? { messageMode: 'custom', message }
										: DEFAULT_MSG
								)
							}
						/>
						<div className="pwforms-validation-rule__message-meta">
							<span className="pwforms-validation-rule__message-count">
								{ sprintf(
									/* translators: %d: Current validation-message character count. */
									__(
										'%d of 500 characters',
										'presswow-forms'
									),
									Array.from( msg ).length
								) }
							</span>
							{ isCustom && (
								<Button
									variant="link"
									onClick={ () => onUpdate( DEFAULT_MSG ) }
								>
									{ __(
										'Reset to default',
										'presswow-forms'
									) }
								</Button>
							) }
						</div>
						{ diagnostics.message && (
							<p
								id={ msgStatusId }
								className="pwforms-validation-rule__error"
								role="status"
							>
								{ diagnostics.message }
							</p>
						) }
					</div>
				</CardBody>
			) }
		</Card>
	);
};
