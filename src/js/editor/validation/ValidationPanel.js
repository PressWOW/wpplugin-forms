import { Button, PanelBody, ToggleControl } from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { createEditorBlocksSelector } from '../selector-stability';
import { areValuesEqual } from '../utils';
import {
	cloneValidationDraft,
	commitValidationDraft,
	getValidationSummary,
	MAX_VALIDATION_RULES,
	ruleDefs,
	synchronizeRequiredWithinLimit,
} from './validation-model';
import { ValidationRulesModal } from './ValidationRulesModal';

const ModalLoader = ( props ) => {
	const sel = useMemo( createEditorBlocksSelector, [] );
	return (
		<ValidationRulesModal
			{ ...props }
			blocks={ useSelect( sel, [ sel ] ) }
		/>
	);
};

export const ValidationPanel = ( {
	attributes,
	clientId,
	fieldType: explicitType,
	setAttributes,
} ) => {
	const defs = useMemo( ruleDefs, [] );
	const fieldType =
		explicitType || attributes.inputType || attributes.type || '';
	const healed = useMemo(
		() =>
			cloneValidationDraft(
				{ ...attributes, inputType: fieldType },
				defs
			),
		[ attributes, defs, fieldType ]
	);
	const hasInvalid = healed.some( ( r ) => r.invalid === true );
	const rules = useMemo(
		() =>
			hasInvalid
				? attributes.validationRules || []
				: commitValidationDraft( healed, fieldType, defs ),
		[ attributes.validationRules, defs, fieldType, hasInvalid, healed ]
	);
	const summary = getValidationSummary( healed );
	const [ open, setOpen ] = useState( false );
	const triggerRef = useRef();
	const atCap = ! summary.required && summary.total >= MAX_VALIDATION_RULES;

	useEffect( () => {
		if (
			! hasInvalid &&
			! areValuesEqual( attributes.validationRules || [], rules )
		) {
			setAttributes( { validationRules: rules } );
		}
	}, [ attributes.validationRules, hasInvalid, rules, setAttributes ] );

	const close = () => {
		setOpen( false );
		window.setTimeout( () => triggerRef.current?.focus(), 0 );
	};

	return (
		<>
			<PanelBody
				title={ __( 'Validation', 'presswow-forms' ) }
				initialOpen={ false }
			>
				<div className="pwforms-validation-panel">
					<ToggleControl
						label={ __( 'Required', 'presswow-forms' ) }
						help={
							atCap
								? __(
										'Remove another rule before enabling Required. The 20-rule limit includes mandatory rules.',
										'presswow-forms'
									)
								: __(
										'Visitors must complete this field before submitting.',
										'presswow-forms'
									)
						}
						checked={ summary.required }
						disabled={ atCap }
						onChange={ ( req ) => {
							const next = synchronizeRequiredWithinLimit(
								rules,
								req
							);
							setAttributes( {
								validationRules: hasInvalid
									? next
									: commitValidationDraft(
											next,
											fieldType,
											defs
										),
							} );
						} }
					/>
					<div
						className="pwforms-validation-panel__summary"
						role="status"
					>
						<strong>
							{ sprintf(
								/* translators: %d: Total number of validation rules. */
								__( '%d rules active', 'presswow-forms' ),
								summary.total
							) }
						</strong>
						<span>
							{ sprintf(
								/* translators: 1: Mandatory rule count, 2: Additional rule count, 3: Custom-message count. */
								__(
									'%1$d mandatory, %2$d additional, %3$d custom messages',
									'presswow-forms'
								),
								summary.mandatory,
								summary.additional,
								summary.customizedMessages
							) }
						</span>
					</div>
					<Button
						ref={ triggerRef }
						className="pwforms-validation-panel__manage"
						variant="secondary"
						onClick={ () => setOpen( true ) }
						aria-haspopup="dialog"
						__next40pxDefaultSize
					>
						{ __( 'Manage validation rules', 'presswow-forms' ) }
					</Button>
				</div>
			</PanelBody>
			{ open && (
				<ModalLoader
					clientId={ clientId }
					fieldType={ fieldType }
					rules={ healed }
					onApply={ ( validationRules ) => {
						setAttributes( { validationRules } );
						close();
					} }
					onCancel={ close }
				/>
			) }
		</>
	);
};
