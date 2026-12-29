/**
 * Shared form-settings modal presentation for form editor and embeds.
 *
 * @package
 */

import { Button, Notice, Spinner, ToggleControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

import { VStack } from '../compat/experimental-components';
import { ScopedModal } from '../compat/ScopedModal';
import { ActionsSection } from './ActionsSection';
import { LabelPositionControl, RedirectUrlField } from './settings-controls';
import { SettingsNavigation } from './SettingsNavigation';

const SETTINGS_SECTION_NAMES = [ 'general', 'actions', 'confirmation' ];
const DEFAULT_SETTING = { value: undefined, onChange: () => {} };
const OVERRIDE_LABEL = __( 'Override form default', 'presswow-forms' );

const OverrideSection = ( { override, help, children } ) => {
	if ( ! override ) {
		return children;
	}
	const enabled = !! override.enabled;
	return (
		<VStack spacing={ 4 } className="pwforms-embed-overrides__section">
			<ToggleControl
				label={ OVERRIDE_LABEL }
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

const ActionsSettingsSection = ( { adapter } ) => (
	<VStack spacing={ 4 }>
		{ adapter.diagnostics?.length > 0 && (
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

const makeSection = ( name, label, description, override, body, help ) => ( {
	name,
	tabLabel: label,
	title: label,
	description,
	content: (
		<OverrideSection override={ override } help={ help }>
			{ body }
		</OverrideSection>
	),
} );

const createFormSettingsSections = ( { settings = {}, overrides } ) => {
	const lp = settings.labelPosition || DEFAULT_SETTING;
	const actions = settings.actions || DEFAULT_SETTING;
	const redirect = settings.redirectUrl || DEFAULT_SETTING;

	return [
		makeSection(
			'general',
			__( 'General', 'presswow-forms' ),
			__( 'Layout and defaults for this form.', 'presswow-forms' ),
			overrides?.labelPosition,
			<VStack spacing={ 4 }>
				<LabelPositionControl
					value={ lp.value }
					onChange={ lp.onChange }
				/>
			</VStack>
		),
		makeSection(
			'actions',
			__( 'Actions', 'presswow-forms' ),
			__(
				'What runs when the form is submitted — emails and webhooks, in order.',
				'presswow-forms'
			),
			overrides?.actions,
			<ActionsSettingsSection adapter={ actions } />,
			overrides?.actions
				? __(
						'Turning this on copies the form’s current actions as a starting point, then fully replaces them for this placement.',
						'presswow-forms'
					)
				: undefined
		),
		makeSection(
			'confirmation',
			__( 'Confirmation', 'presswow-forms' ),
			__( 'What happens after a visitor submits.', 'presswow-forms' ),
			overrides?.redirectUrl,
			<VStack spacing={ 4 }>
				<RedirectUrlField
					value={ redirect.value }
					onChange={ redirect.onChange }
				/>
			</VStack>
		),
	];
};

const SettingsModalBody = ( { sections } ) => (
	<SettingsNavigation sections={ sections } />
);

const FormSettingsModal = ( {
	settings,
	overrides,
	onClose,
	isLoading = false,
	isError = false,
	onRetry,
} ) => {
	let body = null;
	if ( ! isError ) {
		body = isLoading ? (
			<div className="pwforms-embed-overrides-modal__loading">
				<Spinner />
			</div>
		) : (
			<SettingsModalBody
				sections={ createFormSettingsSections( {
					settings,
					overrides,
				} ) }
			/>
		);
	}

	return (
		<ScopedModal
			title={ __( 'Form settings', 'presswow-forms' ) }
			className={ `preferences-modal pwforms-preferences-modal pwforms-settings-modal${
				overrides ? ' pwforms-embed-overrides-modal' : ''
			}` }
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
			{ body }
		</ScopedModal>
	);
};

export {
	FormSettingsModal,
	SettingsModalBody,
	SETTINGS_SECTION_NAMES,
	createFormSettingsSections,
};
