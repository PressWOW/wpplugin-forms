/**
 * PressWOW Forms settings modal bound to form post meta.
 *
 * @package
 */

import apiFetch from '@wordpress/api-fetch';
import { Button } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { PluginPostStatusInfo } from '@wordpress/editor';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';

import {
	createFormMetaSelector,
	createProjectedEditorBlocksSelector,
} from '../selector-stability';
import { normalizeActions } from './actions-model';
import { collectFieldDescriptors } from './field-key';
import { FormSettingsModal, SettingsModalBody } from './SettingsModal';

const DEFAULT_CONFIG = {
	restNamespace: '/pwforms/v1',
	formPostType: 'pwforms_form',
	metaKeys: {
		redirectUrl: '_pwforms_redirect_url',
		labelPosition: '_pwforms_label_position',
		actions: '_pwforms_actions',
	},
	actionTypes: {},
};

const config = window.pwformsEditorConfig || DEFAULT_CONFIG;
const KEYS = config.metaKeys;
const EMPTY_FIELDS = Object.freeze( [] );
const makeFieldState = ( source, fields, isLoading, isError ) => ( {
	source,
	fields,
	isLoading,
	isError,
} );

const FormSettings = () => {
	const [ isOpen, setOpen ] = useState( false );
	const metaSelector = useMemo( createFormMetaSelector, [] );
	const { postType, meta } = useSelect( metaSelector, [ metaSelector ] );
	const { editPost } = useDispatch( 'core/editor' );
	const setMeta = useCallback(
		( key, value ) => editPost( { meta: { ...meta, [ key ]: value } } ),
		[ editPost, meta ]
	);
	const fieldsSelector = useMemo(
		() => createProjectedEditorBlocksSelector( collectFieldDescriptors ),
		[]
	);
	const editorFields = useSelect( fieldsSelector, [ fieldsSelector ] );
	const [ fieldState, setFieldState ] = useState( () =>
		makeFieldState( null, EMPTY_FIELDS, true, false )
	);

	useEffect( () => {
		if ( ! isOpen || postType !== config.formPostType ) {
			return undefined;
		}
		let active = true;
		setFieldState(
			makeFieldState( editorFields, EMPTY_FIELDS, true, false )
		);
		apiFetch( {
			path: `${
				config.restNamespace || DEFAULT_CONFIG.restNamespace
			}/forms/field-descriptors`,
			method: 'POST',
			data: { fields: editorFields },
		} ).then(
			( payload ) => {
				if ( active ) {
					const valid = Array.isArray( payload?.fields );
					setFieldState(
						makeFieldState(
							editorFields,
							valid ? payload.fields : EMPTY_FIELDS,
							false,
							! valid
						)
					);
				}
			},
			() =>
				active &&
				setFieldState(
					makeFieldState( editorFields, EMPTY_FIELDS, false, true )
				)
		);
		return () => {
			active = false;
		};
	}, [ editorFields, isOpen, postType ] );

	const storedActions = meta[ KEYS.actions ];
	const actions = useMemo(
		() => normalizeActions( storedActions, config.actionTypes ),
		[ storedActions ]
	);

	if ( postType !== config.formPostType ) {
		return null;
	}

	const current = fieldState.source === editorFields;
	return (
		<>
			{ isOpen && (
				<FormSettingsModal
					settings={ {
						labelPosition: {
							value: meta[ KEYS.labelPosition ],
							onChange: ( v ) => setMeta( KEYS.labelPosition, v ),
						},
						actions: {
							value: actions,
							onChange: ( v ) => setMeta( KEYS.actions, v ),
							actionTypes: config.actionTypes,
							fields:
								current && ! fieldState.isError
									? fieldState.fields
									: EMPTY_FIELDS,
							loading: ! current || fieldState.isLoading,
							error: current && fieldState.isError,
						},
						redirectUrl: {
							value: meta[ KEYS.redirectUrl ],
							onChange: ( v ) => setMeta( KEYS.redirectUrl, v ),
						},
					} }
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

export { SettingsModalBody, FormSettings };
