import { registerBlockType } from '@wordpress/blocks';
import {
	BlockControls,
	InspectorControls,
	useBlockProps,
} from '@wordpress/block-editor';
import {
	Button,
	Disabled,
	Notice,
	PanelBody,
	Placeholder,
	SelectControl,
	Spinner,
	ToolbarButton,
	ToolbarGroup,
} from '@wordpress/components';
import {
	useCallback,
	useContext,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';
import apiFetch from '@wordpress/api-fetch';
import { useSelect } from '@wordpress/data';
import ServerSideRender from '@wordpress/server-side-render';
import { VStack } from '../compat/experimental-components';
import { iconForm } from '../icons';
import { EmbedOverrides } from '../settings/EmbedOverrides';
import { attributesForSelectedForm } from './embed-resource-state';
import './persist-embed-identities';
import {
	beginCatalogueLoad,
	completeCatalogueLoad,
	createFormCatalogueRequester,
	failCatalogueLoad,
} from './form-catalogue-resource';

const config = window.pwformsEditorConfig || { restNamespace: '/pwforms/v1' };
const requestFormCatalogue = createFormCatalogueRequester( apiFetch );

export const pwformsNavigation = {
	navigate: ( url ) => {
		window.location.assign( url );
	},
	openNewTab: ( url ) => window.open( url, '_blank', 'noopener' ),
};

registerBlockType( 'pwforms/form', {
	icon: iconForm,
	edit: function FormEmbedEdit( { attributes, setAttributes } ) {
		const formId = parseInt( attributes.formId, 10 ) || 0;
		const contextPostId = useSelect(
			( select ) =>
				parseInt( select( 'core/editor' )?.getCurrentPostId?.(), 10 ) ||
				0,
			[]
		);
		const blockProps = useBlockProps( {
			className: formId
				? 'pwforms-embed-selected'
				: 'pwforms-editor-placeholder',
		} );
		const isPreview = useContext( Disabled.Context );

		const [ catalogue, setCatalogue ] = useState( {
			status: isPreview ? 'idle' : 'loading',
			generation: 0,
			records: [],
			error: null,
		} );
		const generationRef = useRef( 0 );
		const mountedRef = useRef( true );
		useEffect( () => {
			mountedRef.current = true;
			return () => {
				mountedRef.current = false;
			};
		}, [] );

		const cataloguePath = useMemo(
			() =>
				addQueryArgs( `${ config.restNamespace }/forms`, {
					context_post_id: contextPostId,
					selected_form_id: formId,
				} ),
			[ contextPostId, formId ]
		);
		const catalogueKey = `${ contextPostId }:${ formId }:${ cataloguePath }`;
		const loadCatalogue = useCallback( () => {
			if ( isPreview ) {
				return;
			}
			const generation = ++generationRef.current;
			setCatalogue( ( cur ) => beginCatalogueLoad( cur, generation ) );
			requestFormCatalogue( catalogueKey, { path: cataloguePath } ).then(
				( res ) =>
					mountedRef.current &&
					setCatalogue( ( cur ) =>
						completeCatalogueLoad( cur, generation, res )
					),
				( err ) =>
					mountedRef.current &&
					setCatalogue( ( cur ) =>
						failCatalogueLoad( cur, generation, err )
					)
			);
		}, [ catalogueKey, cataloguePath, isPreview ] );

		useEffect( () => {
			if ( ! isPreview ) {
				loadCatalogue();
			}
		}, [ isPreview, loadCatalogue ] );

		const forms = catalogue.records;
		const isLoading = catalogue.status === 'loading';
		const isError = catalogue.status === 'error';
		const hasForms = forms.length > 0;

		const effectiveForm = useMemo(
			() =>
				forms.find(
					( form ) =>
						( parseInt( form.id, 10 ) || 0 ) === formId ||
						( Array.isArray( form.translationIds ) &&
							form.translationIds.some(
								( id ) => ( parseInt( id, 10 ) || 0 ) === formId
							) )
				),
			[ formId, forms ]
		);
		const effectiveFormId = parseInt( effectiveForm?.id, 10 ) || formId;
		const selectOptions = useMemo(
			() => [
				{ label: __( 'Select a form', 'presswow-forms' ), value: '0' },
				...forms.map( ( form ) => ( {
					label: form.title,
					value: String( form.id ),
				} ) ),
			],
			[ forms ]
		);
		const sharedSelectProps = {
			value: String( effectiveFormId ),
			options: selectOptions,
			onChange: ( nextId ) => {
				const nextFormId = parseInt( nextId, 10 ) || 0;
				if ( nextFormId !== formId ) {
					setAttributes( attributesForSelectedForm( nextFormId ) );
				}
			},
			onFocus: loadCatalogue,
		};

		const catalogueFeedback = (
			<>
				{ isLoading && hasForms && <Spinner /> }
				{ isError && (
					<Notice status="error" isDismissible={ false }>
						{ __(
							'The form list could not be refreshed. Existing choices are still available.',
							'presswow-forms'
						) }
					</Notice>
				) }
				<Button
					variant="secondary"
					onClick={ loadCatalogue }
					disabled={ isLoading }
					__next40pxDefaultSize
				>
					{ isError
						? __( 'Retry', 'presswow-forms' )
						: __( 'Refresh forms', 'presswow-forms' ) }
				</Button>
			</>
		);

		const inspector = (
			<InspectorControls>
				<PanelBody title={ __( 'Form', 'presswow-forms' ) }>
					<VStack spacing={ 4 }>
						<SelectControl
							label={ __( 'Selected form', 'presswow-forms' ) }
							{ ...sharedSelectProps }
						/>
						{ !! formId && catalogueFeedback }
						{ !! formId && (
							<EmbedOverrides
								formId={ effectiveFormId }
								attributes={ attributes }
								setAttributes={ setAttributes }
							/>
						) }
					</VStack>
				</PanelBody>
			</InspectorControls>
		);

		if ( formId ) {
			return (
				<div { ...blockProps }>
					{ inspector }
					<BlockControls group="other">
						<ToolbarGroup>
							<ToolbarButton
								icon="edit"
								label={ __( 'Edit form', 'presswow-forms' ) }
								onClick={ () =>
									pwformsNavigation.navigate(
										addQueryArgs( 'post.php', {
											post: effectiveFormId,
											action: 'edit',
										} )
									)
								}
							/>
						</ToolbarGroup>
					</BlockControls>
					<Disabled className="pwforms-embed-preview">
						<ServerSideRender
							block="pwforms/form"
							attributes={ {
								formId,
								contextPostId,
								previewFirstPageOnly: true,
								overrideLabelPosition:
									!! attributes.overrideLabelPosition,
								labelPosition:
									attributes.labelPosition || 'left',
							} }
						/>
					</Disabled>
				</div>
			);
		}

		const renderPlaceholderBody = () => {
			if ( isLoading ) {
				return <Spinner />;
			}
			if ( hasForms ) {
				return (
					<SelectControl
						label={ __( 'Form', 'presswow-forms' ) }
						hideLabelFromVision
						{ ...sharedSelectProps }
					/>
				);
			}
			if ( isError ) {
				return catalogueFeedback;
			}
			return (
				<>
					<p className="pwforms-embed-placeholder__empty">
						{ __(
							'No published forms yet. Create a form first, then embed it here.',
							'presswow-forms'
						) }
					</p>
					{ catalogueFeedback }
				</>
			);
		};

		return (
			<div { ...blockProps }>
				{ inspector }
				<Placeholder
					className="pwforms-embed-placeholder"
					icon="feedback"
					label={ __( 'Form', 'presswow-forms' ) }
					instructions={ __(
						'Select an existing form to embed.',
						'presswow-forms'
					) }
				>
					{ renderPlaceholderBody() }
					{ hasForms && catalogueFeedback }
				</Placeholder>
			</div>
		);
	},
	save: () => null,
} );
