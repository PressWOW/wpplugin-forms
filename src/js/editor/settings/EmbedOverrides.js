/**
 * Per-embed setting overrides modal adapter.
 *
 * @package
 */

import apiFetch from '@wordpress/api-fetch';
import { Button } from '@wordpress/components';
import {
	useCallback,
	useEffect,
	useId,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import { usePostSavingLock } from '../save-lock';
import { areValuesEqual, createInFlightRequester } from '../utils';
import { reconcileActionFieldReferences } from './action-field-reference-integrity';
import { deepCopyActions, normalizeActions } from './actions-model';
import { normalizeLabelPosition } from './label-position';
import { FormSettingsModal } from './SettingsModal';

const config = window.pwformsEditorConfig || {
	restNamespace: '/pwforms/v1',
	actionTypes: {},
};

const EMPTY_ARRAY = Object.freeze( [] );
const EMPTY_SETTINGS = Object.freeze( {
	labelPosition: 'left',
	redirectUrl: '',
	actions: EMPTY_ARRAY,
	fields: EMPTY_ARRAY,
} );

const makeState = ( formId, settings, isLoading, isError ) => ( {
	formId,
	settings,
	isLoading,
	isError,
} );
const IDLE = Object.freeze( makeState( null, EMPTY_SETTINGS, false, false ) );

const requestFormSettings = createInFlightRequester( ( formId ) =>
	apiFetch( { path: `${ config.restNamespace }/forms/${ formId }` } ).then(
		( p ) => ( {
			labelPosition: normalizeLabelPosition( p?.labelPosition || 'left' ),
			redirectUrl:
				typeof p?.redirectUrl === 'string' ? p.redirectUrl : '',
			actions: normalizeActions(
				Array.isArray( p?.actions ) ? p.actions : [],
				config.actionTypes
			),
			fields: Array.isArray( p?.fields ) ? p.fields : [],
		} )
	)
);

const useFormSettings = ( formId, enabled ) => {
	const [ state, setState ] = useState( IDLE );
	const [ version, setVersion ] = useState( 0 );
	const retry = useCallback( () => setVersion( ( v ) => v + 1 ), [] );

	useEffect( () => {
		if ( ! enabled || ! formId ) {
			setState( IDLE );
			return undefined;
		}
		let active = true;
		setState( makeState( null, EMPTY_SETTINGS, true, false ) );
		requestFormSettings( formId, formId ).then(
			( s ) => active && setState( makeState( formId, s, false, false ) ),
			() =>
				active &&
				setState( makeState( formId, EMPTY_SETTINGS, false, true ) )
		);
		return () => {
			active = false;
		};
	}, [ formId, enabled, version ] );

	const current = state.formId === formId;
	return {
		settings: current ? state.settings : EMPTY_SETTINGS,
		isLoading: current ? state.isLoading : Boolean( enabled && formId ),
		isError: current && state.isError,
		isReady: current && ! state.isLoading && ! state.isError,
		retry,
	};
};

const EmbedOverrideModal = ( {
	formId,
	attributes,
	setAttributes,
	onClose,
	actionIntegrity,
} ) => {
	const { settings, isLoading, isError, retry } = useFormSettings(
		formId,
		true
	);
	const busy = isLoading || isError;
	const {
		overrideLabelPosition = false,
		labelPosition = 'left',
		overrideRedirect = false,
		redirectUrl = '',
		overrideActions = false,
	} = attributes;
	const override = ( flag, key, copy ) => ( {
		enabled: !! attributes[ flag ],
		busy,
		onToggle: ( on ) =>
			setAttributes(
				on
					? {
							[ flag ]: true,
							[ key ]: copy
								? copy( settings[ key ] )
								: settings[ key ],
						}
					: { [ flag ]: false }
			),
	} );

	return (
		<FormSettingsModal
			settings={ {
				labelPosition: {
					value: overrideLabelPosition
						? labelPosition
						: settings.labelPosition,
					onChange: ( v ) => setAttributes( { labelPosition: v } ),
				},
				actions: {
					value: overrideActions
						? actionIntegrity.actions
						: settings.actions,
					onChange: ( v ) =>
						setAttributes( { actions: deepCopyActions( v ) } ),
					actionTypes: config.actionTypes,
					fields: settings.fields,
					diagnostics: actionIntegrity.diagnostics,
					loading: false,
					error: false,
				},
				redirectUrl: {
					value: overrideRedirect
						? redirectUrl
						: settings.redirectUrl,
					onChange: ( v ) => setAttributes( { redirectUrl: v } ),
				},
			} }
			overrides={ {
				labelPosition: override(
					'overrideLabelPosition',
					'labelPosition'
				),
				actions: override(
					'overrideActions',
					'actions',
					deepCopyActions
				),
				redirectUrl: override( 'overrideRedirect', 'redirectUrl' ),
			} }
			onClose={ onClose }
			isLoading={ isLoading }
			isError={ isError }
			onRetry={ retry }
		/>
	);
};

export const EmbedOverrides = ( { formId, attributes, setAttributes } ) => {
	const [ isOpen, setOpen ] = useState( false );
	const lockId = `pwforms-embed-action-field-references-${ useId() }`;
	const overrideActions = attributes.overrideActions === true;
	const { settings, isReady } = useFormSettings( formId, overrideActions );

	const rawActions = Array.isArray( attributes.actions )
		? attributes.actions
		: EMPTY_ARRAY;
	const cacheRef = useRef( { input: null, normalized: EMPTY_ARRAY } );
	if ( ! areValuesEqual( cacheRef.current.input, rawActions ) ) {
		cacheRef.current = {
			input: rawActions,
			normalized: rawActions.length
				? normalizeActions( rawActions, config.actionTypes )
				: EMPTY_ARRAY,
		};
	}
	const normalizedActions = cacheRef.current.normalized;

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
						diagnostics: EMPTY_ARRAY,
						repairs: EMPTY_ARRAY,
					},
		[ isReady, normalizedActions, overrideActions, settings.fields ]
	);

	useEffect( () => {
		if ( actionIntegrity.repairs.length > 0 ) {
			setAttributes( {
				actions: deepCopyActions( actionIntegrity.actions ),
			} );
		}
	}, [ actionIntegrity, setAttributes ] );

	usePostSavingLock(
		lockId,
		overrideActions &&
			( ! isReady || actionIntegrity.diagnostics.length > 0 )
	);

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
