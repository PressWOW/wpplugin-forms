/**
 * Per-embed setting overrides (WX-3) — modal editor.
 *
 * The `pwforms/form` embed block can override the form's defaults for ONE
 * placement: label position, redirect URL, and the action list. The editing UI
 * is the same shared Form settings modal used by the form editor (owned by
 * SettingsModal.js), opened from a single "Override
 * form settings" button in the embed's Form inspector panel. Each section is
 * gated by an "Override form default" toggle:
 *
 *   - OFF (default): the setting is INHERITED from the form. The control is shown
 *     DISABLED and seeded with the form's CURRENT value so the author sees exactly
 *     what they would be overriding. The stored override attribute is ignored
 *     server-side while its toggle is off.
 *   - ON: the matching reused control becomes editable, bound to the BLOCK
 *     ATTRIBUTE, and the embed value REPLACES the form default for this placement
 *     (resolved server-side from trusted post content).
 *
 * SEED BASIS — the override starts from the FORM'S CURRENT value, never blank.
 * When a toggle is turned ON, the matching block attribute is INITIALIZED from
 * the form's effective settings (GET /pwforms/v1/forms/{id}: labelPosition,
 * redirectUrl, actions), so label position + redirect + actions all seed from the
 * real form default. Every modal open revalidates the source form. Only
 * simultaneous reads share a request; a settled response is never reused as a
 * later editor-session snapshot.
 *
 * SettingsModal.js owns the dialog, navigation, sections, and controls for both
 * editor contexts. This file supplies only block-attribute storage adapters and
 * override toggle handlers. The Actions override is ALL-OR-NOTHING: the embed's
 * list fully replaces the form's at submit time.
 *
 * SECURITY NOTE: nothing here is trusted at submit time. The editor writes block
 * attributes; the server re-reads them from the host post content and re-runs the
 * same sanitizers (Embed_Settings_Resolver). The editor UI is authoring
 * convenience only.
 *
 * @package
 */

import { Button } from '@wordpress/components';
import { useDispatch } from '@wordpress/data';
import {
	useCallback,
	useEffect,
	useId,
	useMemo,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';

import { reconcileActionFieldReferences } from './action-field-reference-integrity';
import { deepCopyActions, normalizeActions } from './actions-model';
import { normalizeLabelPosition } from './label-position';
import { FormSettingsModal } from './SettingsModal';

const config = window.pwformsEditorConfig || {
	restNamespace: '/pwforms/v1',
	actionTypes: {},
};

/* ------------------------------------------------------------------ */
/* Per-form effective-settings request boundary + fetch hook.          */
/* GET /pwforms/v1/forms/{id} returns the form's CURRENT labelPosition  */
/* + redirectUrl + actions, used to SEED a section when its override    */
/* toggle is turned on. Concurrent readers share an in-flight request,  */
/* but settled data is never cached across modal opens.                 */
/* ------------------------------------------------------------------ */

const formSettingsRequests = new Map();

/**
 * The empty/default effective settings used before a fetch resolves.
 *
 * @return {{labelPosition: string, redirectUrl: string, actions: Array}} Defaults.
 */
const emptyFormSettings = () => ( {
	labelPosition: 'left',
	redirectUrl: '',
	actions: [],
	fields: [],
} );

/**
 * Normalize a REST form payload into the seed shape, clamping the label position
 * and defaulting the redirect/actions so a partial/legacy payload is always safe.
 *
 * @param {Object} payload Raw GET /forms/{id} response.
 * @return {{labelPosition: string, redirectUrl: string, actions: Array}} Seed.
 */
const toFormSettings = ( payload ) => ( {
	labelPosition: normalizeLabelPosition( payload?.labelPosition || 'left' ),
	redirectUrl:
		typeof payload?.redirectUrl === 'string' ? payload.redirectUrl : '',
	actions: normalizeActions(
		Array.isArray( payload?.actions ) ? payload.actions : [],
		config.actionTypes,
		config
	),
	fields: Array.isArray( payload?.fields ) ? payload.fields : [],
} );

/**
 * Fetch the form's effective settings used to seed overrides.
 *
 * Returns the resolved settings plus loading/error flags and an explicit retry.
 * Requests in flight for the same form are coalesced, but their result is
 * discarded after settlement so reopening always observes the current source.
 *
 * @param {number}  formId  Selected form ID.
 * @param {boolean} enabled Whether to fetch (the modal is open).
 * @return {{settings: Object, isLoading: boolean, isError: boolean, retry: ((...args: unknown[]) => unknown)}} Hook state.
 */
const useFormSettings = ( formId, enabled ) => {
	const [ settingsState, setSettingsState ] = useState( {
		formId: null,
		settings: emptyFormSettings(),
	} );
	const [ isLoading, setIsLoading ] = useState( false );
	const [ isError, setIsError ] = useState( false );
	const [ requestVersion, setRequestVersion ] = useState( 0 );
	const retry = useCallback(
		() => setRequestVersion( ( version ) => version + 1 ),
		[]
	);

	useEffect( () => {
		if ( ! enabled || ! formId ) {
			setSettingsState( {
				formId: null,
				settings: emptyFormSettings(),
			} );
			setIsLoading( false );
			setIsError( false );
			return undefined;
		}

		let active = true;
		setSettingsState( {
			formId: null,
			settings: emptyFormSettings(),
		} );
		setIsLoading( true );
		setIsError( false );

		let promise = formSettingsRequests.get( formId );
		if ( ! promise ) {
			promise = apiFetch( {
				path: `${ config.restNamespace }/forms/${ formId }`,
			} ).then( toFormSettings );
			formSettingsRequests.set( formId, promise );
		}

		promise
			.then( ( resolved ) => {
				if ( active ) {
					setSettingsState( { formId, settings: resolved } );
				}
			} )
			.catch( () => {
				if ( active ) {
					setSettingsState( {
						formId,
						settings: emptyFormSettings(),
					} );
					setIsError( true );
				}
			} )
			.finally( () => {
				if ( formSettingsRequests.get( formId ) === promise ) {
					formSettingsRequests.delete( formId );
				}
				if ( active ) {
					setIsLoading( false );
				}
			} );

		return () => {
			active = false;
		};
	}, [ formId, enabled, requestVersion ] );

	const settingsAreCurrent = settingsState.formId === formId;

	return {
		settings: settingsAreCurrent
			? settingsState.settings
			: emptyFormSettings(),
		isLoading: settingsAreCurrent
			? isLoading
			: Boolean( enabled && formId ),
		isError: settingsAreCurrent && isError,
		isReady: settingsAreCurrent && ! isLoading && ! isError,
		retry,
	};
};

/* ------------------------------------------------------------------ */
/* Form Block adapter for the shared modal, with a per-setting override. */
/* ------------------------------------------------------------------ */

/**
 * The per-embed override modal.
 *
 * @param {Object}                          props                 Component props.
 * @param {number}                          props.formId          Selected form ID (seed source).
 * @param {Object}                          props.attributes      Block attributes.
 * @param {(...args: unknown[]) => unknown} props.setAttributes   Block attribute writer.
 * @param {(...args: unknown[]) => unknown} props.onClose         Close handler.
 * @param {Object}                          props.actionIntegrity Reconciled override actions and diagnostics.
 */
const EmbedOverrideModal = ( {
	formId,
	attributes,
	setAttributes,
	onClose,
	actionIntegrity,
} ) => {
	const {
		overrideLabelPosition = false,
		labelPosition = 'left',
		overrideRedirect = false,
		redirectUrl = '',
		overrideActions = false,
	} = attributes;

	const { settings, isLoading, isError, retry } = useFormSettings(
		formId,
		true
	);

	// Turning an override ON SEEDS the matching block attribute from the form's
	// CURRENT value (never blank); turning it OFF reverts to inheriting (the stored
	// attribute is ignored server-side while the toggle is off).
	const onToggleLabel = ( next ) =>
		setAttributes(
			next
				? {
						overrideLabelPosition: true,
						labelPosition: settings.labelPosition,
					}
				: { overrideLabelPosition: false }
		);

	const onToggleRedirect = ( next ) =>
		setAttributes(
			next
				? { overrideRedirect: true, redirectUrl: settings.redirectUrl }
				: { overrideRedirect: false }
		);

	const onToggleActions = ( next ) =>
		setAttributes(
			next
				? {
						overrideActions: true,
						// Retain envelope IDs while recursively separating provider
						// settings (including nested header rows) from the cache.
						actions: deepCopyActions( settings.actions ),
					}
				: { overrideActions: false }
		);

	// When a section is INHERITING (toggle off), the control previews the form's
	// CURRENT value (seeded, read-only). When OVERRIDING, it shows the block value.
	const labelValue = overrideLabelPosition
		? labelPosition
		: settings.labelPosition;
	const redirectValue = overrideRedirect ? redirectUrl : settings.redirectUrl;
	const actionsValue = overrideActions
		? actionIntegrity.actions
		: settings.actions;

	const settingAdapters = {
		labelPosition: {
			value: labelValue,
			onChange: ( value ) => setAttributes( { labelPosition: value } ),
		},
		actions: {
			value: actionsValue,
			onChange: ( next ) =>
				setAttributes( { actions: deepCopyActions( next ) } ),
			actionTypes: config.actionTypes,
			fields: settings.fields,
			diagnostics: actionIntegrity.diagnostics,
			loading: false,
			error: false,
		},
		redirectUrl: {
			value: redirectValue,
			onChange: ( url ) => setAttributes( { redirectUrl: url } ),
		},
	};
	const overrideAdapters = {
		labelPosition: {
			enabled: overrideLabelPosition,
			onToggle: onToggleLabel,
			busy: isLoading || isError,
		},
		actions: {
			enabled: overrideActions,
			onToggle: onToggleActions,
			busy: isLoading || isError,
		},
		redirectUrl: {
			enabled: overrideRedirect,
			onToggle: onToggleRedirect,
			busy: isLoading || isError,
		},
	};

	return (
		<FormSettingsModal
			settings={ settingAdapters }
			overrides={ overrideAdapters }
			onClose={ onClose }
			isLoading={ isLoading }
			isError={ isError }
			onRetry={ retry }
		/>
	);
};

/* ------------------------------------------------------------------ */
/* The inspector entry: a single "Override form settings" button that   */
/* opens the modal. Replaces the old inline "Overrides" panel.          */
/* ------------------------------------------------------------------ */

/**
 * The override entry button + modal, rendered inside the embed Form panel.
 *
 * @param {Object}                          props               Component props.
 * @param {number}                          props.formId        Selected form ID (seed source).
 * @param {Object}                          props.attributes    Block attributes.
 * @param {(...args: unknown[]) => unknown} props.setAttributes Block attribute writer.
 */
export const EmbedOverrides = ( { formId, attributes, setAttributes } ) => {
	const [ isOpen, setOpen ] = useState( false );
	const editor = useDispatch( 'core/editor' );
	const lockId = `pwforms-embed-action-field-references-${ useId() }`;
	const overrideActions = attributes.overrideActions === true;
	const { settings, isReady } = useFormSettings( formId, overrideActions );
	const actionInput = JSON.stringify(
		Array.isArray( attributes.actions ) ? attributes.actions : []
	);
	const normalizedActions = useMemo( () => {
		const storedActions = JSON.parse( actionInput );
		return storedActions.length > 0
			? normalizeActions( storedActions, config.actionTypes, config )
			: [];
	}, [ actionInput ] );
	const actionIntegrity = useMemo(
		() =>
			isReady && overrideActions
				? reconcileActionFieldReferences(
						normalizedActions,
						config.actionTypes,
						settings.fields
					)
				: {
						actions: normalizedActions,
						diagnostics: [],
						repairs: [],
					},
		[ isReady, normalizedActions, overrideActions, settings.fields ]
	);

	useEffect( () => {
		if ( actionIntegrity.repairs.length > 0 ) {
			setAttributes( {
				actions: deepCopyActions( actionIntegrity.actions ),
			} );
		}
		const blocked =
			overrideActions &&
			( ! isReady || actionIntegrity.diagnostics.length > 0 );
		if ( blocked ) {
			editor.lockPostSaving?.( lockId );
			editor.lockPostAutosaving?.( lockId );
		} else {
			editor.unlockPostSaving?.( lockId );
			editor.unlockPostAutosaving?.( lockId );
		}
		return () => {
			editor.unlockPostSaving?.( lockId );
			editor.unlockPostAutosaving?.( lockId );
		};
	}, [
		actionIntegrity,
		editor,
		isReady,
		lockId,
		overrideActions,
		setAttributes,
	] );

	return (
		<>
			<Button
				className="pwforms-embed-overrides__open pwforms-settings-panel__toggle"
				aria-label={ __( 'Override form settings', 'presswow-forms' ) }
				aria-haspopup="dialog"
				onClick={ () => setOpen( true ) }
				__next40pxDefaultSize
			>
				{ __( 'Override form settings', 'presswow-forms' ) }
			</Button>
			{ isOpen && (
				<EmbedOverrideModal
					formId={ formId }
					attributes={ attributes }
					setAttributes={ setAttributes }
					onClose={ () => setOpen( false ) }
					actionIntegrity={ actionIntegrity }
				/>
			) }
		</>
	);
};

export { EmbedOverrideModal, useFormSettings };
