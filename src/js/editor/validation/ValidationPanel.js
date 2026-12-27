import { Button, PanelBody, ToggleControl } from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	cloneValidationDraft,
	commitValidationDraft,
	getValidationSummary,
	MAX_VALIDATION_RULES,
	synchronizeRequiredWithinLimit,
} from './validation-model';
import { ValidationRulesModal } from './ValidationRulesModal';
import { createEditorBlocksSelector } from '../selector-stability';

const ValidationRulesModalLoader = ( props ) => {
	const blocksSelector = useMemo( createEditorBlocksSelector, [] );
	const blocks = useSelect( blocksSelector, [ blocksSelector ] );
	return <ValidationRulesModal { ...props } blocks={ blocks } />;
};

export const ValidationPanel = ( {
	attributes,
	clientId,
	fieldType: explicitFieldType,
	setAttributes,
} ) => {
	const definitions = useMemo(
		() => globalThis.pwformsEditorConfig?.validationRuleDefinitions || {},
		[]
	);
	const fieldType =
		explicitFieldType || attributes.inputType || attributes.type || '';
	const healed = useMemo(
		() =>
			cloneValidationDraft(
				{ ...attributes, inputType: fieldType },
				definitions
			),
		[ attributes, definitions, fieldType ]
	);
	const invalidSentinel = healed.some( ( rule ) => rule.invalid === true );
	const persistedRules = useMemo(
		() => commitValidationDraft( healed, fieldType, definitions ),
		[ definitions, fieldType, healed ]
	);
	const rules = useMemo(
		() =>
			invalidSentinel ? attributes.validationRules || [] : persistedRules,
		[ attributes.validationRules, invalidSentinel, persistedRules ]
	);
	const summary = getValidationSummary( healed );
	const [ open, setOpen ] = useState( false );
	const triggerRef = useRef();
	const requiredAtCapacity =
		! summary.required && summary.total >= MAX_VALIDATION_RULES;

	useEffect( () => {
		if (
			! invalidSentinel &&
			JSON.stringify( attributes.validationRules || [] ) !==
				JSON.stringify( rules )
		) {
			setAttributes( { validationRules: rules } );
		}
	}, [ attributes.validationRules, invalidSentinel, rules, setAttributes ] );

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
							requiredAtCapacity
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
						disabled={ requiredAtCapacity }
						onChange={ ( required ) => {
							const synchronized = synchronizeRequiredWithinLimit(
								rules,
								required
							);
							setAttributes( {
								validationRules: invalidSentinel
									? synchronized
									: commitValidationDraft(
											synchronized,
											fieldType,
											definitions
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
				<ValidationRulesModalLoader
					clientId={ clientId }
					fieldType={ fieldType }
					rules={ healed }
					onApply={ ( validationRules ) => {
						setAttributes( { validationRules } );
						setOpen( false );
						window.setTimeout(
							() => triggerRef.current?.focus(),
							0
						);
					} }
					onCancel={ () => {
						setOpen( false );
						window.setTimeout(
							() => triggerRef.current?.focus(),
							0
						);
					} }
				/>
			) }
		</>
	);
};
