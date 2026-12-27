/**
 * Shared form-settings modal presentation.
 *
 * Both the form post editor and a `pwforms/form` embed provide small storage
 * adapters to this component. This file is the single owner of the public
 * WordPress Modal, canonical section order, responsive navigation, controls,
 * loading/error states, and optional per-section override affordances.
 *
 * @package
 */

import {
	Button,
	Modal,
	Notice,
	Spinner,
	ToggleControl,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';

import { ActionsSection } from './ActionsSection';
import { SettingsNavigation } from './SettingsNavigation';
import { LabelPositionControl, RedirectUrlField } from './settings-controls';
import { VStack } from '../compat/experimental-components';

const SETTINGS_SECTION_NAMES = [ 'general', 'actions', 'confirmation' ];

const DEFAULT_SETTING = {
	value: undefined,
	onChange: () => {},
};

const OVERRIDE_LABEL = __( 'Override form default', 'presswow-forms' );

/**
 * Wrap one canonical setting section with its optional embed override toggle.
 *
 * An off override remains visible so authors can inspect the inherited value,
 * but `inert` makes every nested control unavailable to pointer, keyboard, and
 * assistive-technology interaction.
 *
 * @param {Object}  props          Component props.
 * @param {Object}  props.override Override adapter.
 * @param {string}  props.label    Toggle label.
 * @param {string}  [props.help]   Optional explanatory help.
 * @param {unknown} props.children Canonical section controls.
 * @return {unknown} Override wrapper or the unchanged controls.
 */
const OverrideSection = ( { override, label, help, children } ) => {
	if ( ! override ) {
		return children;
	}

	const enabled = !! override.enabled;

	return (
		<VStack spacing={ 4 } className="pwforms-embed-overrides__section">
			<ToggleControl
				label={ label }
				help={ help }
				checked={ enabled }
				disabled={ !! override.busy }
				onChange={ ( next ) => override.onToggle( next ) }
			/>
			{ enabled ? (
				children
			) : (
				<div
					className="pwforms-embed-overrides__inherited"
					aria-disabled="true"
					inert=""
				>
					{ children }
				</div>
			) }
		</VStack>
	);
};

/**
 * Render the canonical Actions setting, including descriptor request states.
 *
 * @param {Object} props         Component props.
 * @param {Object} props.adapter Actions value/onChange adapter.
 * @return {unknown} Actions content.
 */
const ActionsSettingsSection = ( { adapter } ) => {
	return (
		<VStack spacing={ 4 }>
			{ Array.isArray( adapter.diagnostics ) &&
				adapter.diagnostics.length > 0 && (
					<Notice status="error" isDismissible={ false }>
						{ __(
							'One or more action references no longer match this form. Update the highlighted action settings before saving.',
							'presswow-forms'
						) }
					</Notice>
				) }
			{ adapter.loading && (
				<div className="pwforms-settings__field-descriptors-loading">
					<Spinner />
					{ __( 'Loading form fields…', 'presswow-forms' ) }
				</div>
			) }
			{ adapter.error && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'Could not load form fields. Action editing and earlier action outputs remain available.',
						'presswow-forms'
					) }
				</Notice>
			) }
			<ActionsSection
				value={ Array.isArray( adapter.value ) ? adapter.value : [] }
				onChange={ adapter.onChange }
				actionTypes={ adapter.actionTypes || {} }
				fields={ Array.isArray( adapter.fields ) ? adapter.fields : [] }
			/>
		</VStack>
	);
};

/**
 * Build the one canonical settings-section descriptor list.
 *
 * @param {Object} props             Factory input.
 * @param {Object} props.settings    Value/onChange storage adapters.
 * @param {Object} [props.overrides] Optional per-section override adapters.
 * @return {Object[]} SettingsNavigation descriptors.
 */
const createFormSettingsSections = ( { settings = {}, overrides } ) => {
	const labelPosition = settings.labelPosition || DEFAULT_SETTING;
	const actions = settings.actions || DEFAULT_SETTING;
	const redirectUrl = settings.redirectUrl || DEFAULT_SETTING;

	return [
		{
			name: 'general',
			tabLabel: __( 'General', 'presswow-forms' ),
			title: __( 'General', 'presswow-forms' ),
			description: __(
				'Layout and defaults for this form.',
				'presswow-forms'
			),
			content: (
				<OverrideSection
					override={ overrides?.labelPosition }
					label={ OVERRIDE_LABEL }
				>
					<VStack spacing={ 4 }>
						<LabelPositionControl
							value={ labelPosition.value }
							onChange={ labelPosition.onChange }
						/>
					</VStack>
				</OverrideSection>
			),
		},
		{
			name: 'actions',
			tabLabel: __( 'Actions', 'presswow-forms' ),
			title: __( 'Actions', 'presswow-forms' ),
			description: __(
				'What runs when the form is submitted — emails and webhooks, in order.',
				'presswow-forms'
			),
			content: (
				<OverrideSection
					override={ overrides?.actions }
					label={ OVERRIDE_LABEL }
					help={
						overrides?.actions
							? __(
									'Turning this on copies the form’s current actions as a starting point, then fully replaces them for this placement.',
									'presswow-forms'
								)
							: undefined
					}
				>
					<ActionsSettingsSection adapter={ actions } />
				</OverrideSection>
			),
		},
		{
			name: 'confirmation',
			tabLabel: __( 'Confirmation', 'presswow-forms' ),
			title: __( 'Confirmation', 'presswow-forms' ),
			description: __(
				'What happens after a visitor submits.',
				'presswow-forms'
			),
			content: (
				<OverrideSection
					override={ overrides?.redirectUrl }
					label={ OVERRIDE_LABEL }
				>
					<VStack spacing={ 4 }>
						<RedirectUrlField
							value={ redirectUrl.value }
							onChange={ redirectUrl.onChange }
						/>
					</VStack>
				</OverrideSection>
			),
		},
	];
};

/**
 * Shared responsive master-detail body.
 *
 * @param {Object}   props          Component props.
 * @param {Object[]} props.sections Navigation descriptors.
 * @return {unknown} Responsive navigation.
 */
const SettingsModalBody = ( { sections } ) => (
	<SettingsNavigation sections={ sections } />
);

/**
 * The single public WordPress Modal used by both settings contexts.
 *
 * @param {Object}                          props             Component props.
 * @param {Object}                          props.settings    Value/onChange storage adapters.
 * @param {Object}                          [props.overrides] Optional embed override adapters.
 * @param {(...args: unknown[]) => unknown} props.onClose     Close handler.
 * @param {boolean}                         [props.isLoading] Current form settings are loading.
 * @param {boolean}                         [props.isError]   Current form settings failed to load.
 * @param {(...args: unknown[]) => unknown} [props.onRetry]   Retry the current form settings request.
 * @return {unknown} Canonical settings modal.
 */
const FormSettingsModal = ( {
	settings,
	overrides,
	onClose,
	isLoading = false,
	isError = false,
	onRetry,
} ) => {
	const sections = createFormSettingsSections( { settings, overrides } );
	let modalBody = <SettingsModalBody sections={ sections } />;
	if ( isLoading ) {
		modalBody = (
			<div className="pwforms-embed-overrides-modal__loading">
				<Spinner />
			</div>
		);
	}
	if ( isError ) {
		modalBody = null;
	}
	const className = [
		'preferences-modal',
		'pwforms-preferences-modal',
		'pwforms-settings-modal',
		overrides ? 'pwforms-embed-overrides-modal' : '',
	]
		.filter( Boolean )
		.join( ' ' );

	return (
		<Modal
			title={ __( 'Form settings', 'presswow-forms' ) }
			className={ className }
			size="large"
			onRequestClose={ onClose }
			isFullScreen={ false }
		>
			{ isError && (
				<Notice
					status="error"
					isDismissible={ false }
					className="pwforms-embed-overrides-modal__notice"
				>
					<p>
						{ __(
							'Could not load the form’s current settings. Existing inherited settings and overrides have not been changed.',
							'presswow-forms'
						) }
					</p>
					{ onRetry && (
						<Button variant="secondary" onClick={ onRetry }>
							{ __( 'Retry', 'presswow-forms' ) }
						</Button>
					) }
				</Notice>
			) }
			{ modalBody }
		</Modal>
	);
};

export {
	FormSettingsModal,
	SettingsModalBody,
	SETTINGS_SECTION_NAMES,
	createFormSettingsSections,
};
