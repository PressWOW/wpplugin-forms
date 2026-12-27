/**
 * PressWOW Forms settings modal.
 *
 * The desktop layout uses public WordPress components to reproduce Core's
 * vertical Preferences tabs. Below WordPress's medium breakpoint, the public
 * Navigator provides category and detail screens.
 *
 * WordPress has no public fill at the Featured Image position. The supported
 * entry point is therefore a full-width button in `PluginPostStatusInfo`, which
 * places it after the status rows and before Trash.
 *
 * Data binding: every control reads `meta[ config.metaKeys.X ]` from
 * `core/editor` and writes via `editPost` → POST META (not the
 * `core/preferences` user-meta store). All keys are `show_in_rest`.
 *
 * @package
 */

import { Button } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { PluginPostStatusInfo } from '@wordpress/editor';
import apiFetch from '@wordpress/api-fetch';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';

import {
	createFormMetaSelector,
	createProjectedEditorBlocksSelector,
} from '../selector-stability';
import { collectFieldDescriptors } from './field-key';
import { normalizeActions } from './actions-model';
import {
	FormSettingsModal,
	SettingsModalBody,
	createFormSettingsSections,
} from './SettingsModal';

const DEFAULT_CONFIG = {
	restNamespace: '/pwforms/v1',
	formPostType: 'pwforms_form',
	metaKeys: {
		redirectUrl: '_pwforms_redirect_url',
		recipientEmail: '_pwforms_recipient_email',
		emailSubject: '_pwforms_email_subject',
		labelPosition: '_pwforms_label_position',
		fromName: '_pwforms_from_name',
		replyToField: '_pwforms_reply_to_field',
		actions: '_pwforms_actions',
	},
	siteAdminEmail: '',
	defaultSubject: '',
	actionTypes: {},
};

const config = window.pwformsEditorConfig || DEFAULT_CONFIG;
const KEYS = config.metaKeys;

/**
 * Read/write helpers bound to core/editor post meta.
 *
 * @return {{postType: string, meta: Object, setMeta: ((...args: unknown[]) => unknown)}} Meta helpers.
 */
const useFormMeta = () => {
	const metaSelector = useMemo( createFormMetaSelector, [] );
	const { postType, meta } = useSelect( metaSelector, [ metaSelector ] );
	const { editPost } = useDispatch( 'core/editor' );

	const setMeta = useCallback(
		( key, value ) => editPost( { meta: { ...meta, [ key ]: value } } ),
		[ editPost, meta ]
	);

	return { postType, meta, setMeta };
};

// Back-compatible test seam. The actual modal now passes these same adapters to
// SettingsModal.js, which is the only source of section descriptors.
const useSections = (
	meta,
	setMeta,
	fields,
	fieldsLoading = false,
	fieldsError = false
) =>
	useMemo(
		() =>
			createFormSettingsSections( {
				settings: {
					labelPosition: {
						value: meta[ KEYS.labelPosition ],
						onChange: ( value ) =>
							setMeta( KEYS.labelPosition, value ),
					},
					actions: {
						value: normalizeActions(
							meta[ KEYS.actions ],
							config.actionTypes,
							config
						),
						onChange: ( value ) => setMeta( KEYS.actions, value ),
						actionTypes: config.actionTypes,
						fields,
						loading: fieldsLoading,
						error: fieldsError,
					},
					redirectUrl: {
						value: meta[ KEYS.redirectUrl ],
						onChange: ( value ) =>
							setMeta( KEYS.redirectUrl, value ),
					},
				},
			} ),
		[ meta, setMeta, fields, fieldsLoading, fieldsError ]
	);

/* ------------------------------------------------------------------ */
/* Trigger + modal + document panel, all gated to the form CPT.        */
/* ------------------------------------------------------------------ */

const FormSettings = () => {
	const [ isOpen, setOpen ] = useState( false );
	const { postType, meta, setMeta } = useFormMeta();
	const editorFieldsSelector = useMemo(
		() => createProjectedEditorBlocksSelector( collectFieldDescriptors ),
		[]
	);
	const editorFields = useSelect( editorFieldsSelector, [
		editorFieldsSelector,
	] );
	const [ fieldState, setFieldState ] = useState( {
		fields: [],
		isLoading: true,
		isError: false,
		signature: '',
	} );
	const editorFieldsSignature = JSON.stringify( editorFields );
	const requestFields = useMemo(
		() => JSON.parse( editorFieldsSignature ),
		[ editorFieldsSignature ]
	);

	useEffect( () => {
		if ( ! isOpen || postType !== config.formPostType ) {
			return undefined;
		}

		let active = true;
		setFieldState( {
			fields: [],
			isLoading: true,
			isError: false,
			signature: editorFieldsSignature,
		} );
		apiFetch( {
			path: `${
				config.restNamespace || DEFAULT_CONFIG.restNamespace
			}/forms/field-descriptors`,
			method: 'POST',
			data: { fields: requestFields },
		} )
			.then( ( payload ) => {
				if ( active ) {
					setFieldState( {
						fields: Array.isArray( payload?.fields )
							? payload.fields
							: [],
						isLoading: false,
						isError: ! Array.isArray( payload?.fields ),
						signature: editorFieldsSignature,
					} );
				}
			} )
			.catch( () => {
				if ( active ) {
					setFieldState( {
						fields: [],
						isLoading: false,
						isError: true,
						signature: editorFieldsSignature,
					} );
				}
			} );

		return () => {
			active = false;
		};
	}, [ editorFieldsSignature, isOpen, postType, requestFields ] );

	const fieldsAreCurrent = fieldState.signature === editorFieldsSignature;
	const fieldsLoading = ! fieldsAreCurrent || fieldState.isLoading;
	const fieldsError = fieldsAreCurrent && fieldState.isError;

	const fields = useMemo(
		() =>
			fieldsAreCurrent && ! fieldState.isError ? fieldState.fields : [],
		[ fieldState.fields, fieldState.isError, fieldsAreCurrent ]
	);

	const storedActions = meta[ KEYS.actions ];
	const actions = useMemo(
		() => normalizeActions( storedActions, config.actionTypes, config ),
		[ storedActions ]
	);
	const settings = {
		labelPosition: {
			value: meta[ KEYS.labelPosition ],
			onChange: ( value ) => setMeta( KEYS.labelPosition, value ),
		},
		actions: {
			value: actions,
			onChange: ( value ) => setMeta( KEYS.actions, value ),
			actionTypes: config.actionTypes,
			fields,
			loading: fieldsLoading,
			error: fieldsError,
		},
		redirectUrl: {
			value: meta[ KEYS.redirectUrl ],
			onChange: ( value ) => setMeta( KEYS.redirectUrl, value ),
		},
	};

	if ( postType !== config.formPostType ) {
		return null;
	}

	return (
		<>
			{ isOpen && (
				<FormSettingsModal
					settings={ settings }
					onClose={ () => setOpen( false ) }
				/>
			) }

			<PluginPostStatusInfo className="pwforms-settings-panel">
				<Button
					className="pwforms-settings-panel__toggle"
					onClick={ () => setOpen( true ) }
					aria-haspopup="dialog"
					__next40pxDefaultSize
				>
					{ __( 'Form settings', 'presswow-forms' ) }
				</Button>
			</PluginPostStatusInfo>
		</>
	);
};

registerPlugin( 'pwforms-settings', {
	render: FormSettings,
	icon: 'feedback',
} );

export { SettingsModalBody, FormSettings, useSections };
