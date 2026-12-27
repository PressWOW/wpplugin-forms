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

const config = window.pwformsEditorConfig || {
	restNamespace: '/pwforms/v1',
};

const requestFormCatalogue = createFormCatalogueRequester( apiFetch );

// Build the wp-admin edit URL for a form post. "Edit form" always opens the
// form CPT's OWN editor via a full-page navigation to
// `post.php?post=<id>&action=edit`. We deliberately do NOT use the block
// editor's in-place `onNavigateToEntityRecord` entity switch: in the post
// editor that switch does not load the `pwforms_form` CPT and lands in an
// EMPTY editor (the form's content never mounts). The CPT editor reached via
// its normal admin URL works correctly, so a full-page navigation is the
// reliable, regression-proof path for both the post editor and the Site Editor.
const formEditUrl = ( formId ) =>
	addQueryArgs( 'post.php', { post: formId, action: 'edit' } );

// Navigation seams kept as overridable module exports so the navigation
// behaviour is assertable without fighting jsdom's read-only window.location.
// `navigate` is a full-page assign (window.location.assign) so "Edit form"
// leaves the host post and loads the form CPT editor.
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
		const contextPostId = useSelect( ( select ) => {
			const editor = select( 'core/editor' );
			return editor.getCurrentPostId
				? parseInt( editor.getCurrentPostId(), 10 ) || 0
				: 0;
		}, [] );
		const blockProps = useBlockProps( {
			className: formId
				? 'pwforms-embed-selected'
				: 'pwforms-editor-placeholder',
		} );

		// Inserter `example`/style previews render the block inside a Disabled
		// boundary; skip the network request so previews stay static and fast.
		const isPreview = useContext( Disabled.Context );

		const [ catalogue, setCatalogue ] = useState( {
			status: isPreview ? 'idle' : 'loading',
			generation: 0,
			records: [],
			error: null,
		} );
		const catalogueGeneration = useRef( 0 );
		const catalogueMounted = useRef( true );
		useEffect( () => {
			catalogueMounted.current = true;
			return () => {
				catalogueMounted.current = false;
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

			const generation = catalogueGeneration.current + 1;
			catalogueGeneration.current = generation;
			setCatalogue( ( current ) =>
				beginCatalogueLoad( current, generation )
			);
			requestFormCatalogue( catalogueKey, { path: cataloguePath } ).then(
				( response ) => {
					if ( ! catalogueMounted.current ) {
						return;
					}
					setCatalogue( ( current ) =>
						completeCatalogueLoad( current, generation, response )
					);
				},
				( error ) => {
					if ( ! catalogueMounted.current ) {
						return;
					}
					setCatalogue( ( current ) =>
						failCatalogueLoad( current, generation, error )
					);
				}
			);
		}, [ catalogueKey, cataloguePath, isPreview ] );

		useEffect( () => {
			if ( isPreview ) {
				return undefined;
			}

			loadCatalogue();
			return undefined;
		}, [ isPreview, loadCatalogue ] );

		const forms = catalogue.records;
		const isLoading = catalogue.status === 'loading';
		const isError = catalogue.status === 'error';

		const effectiveForm = useMemo(
			() =>
				forms.find( ( form ) => {
					const ids = [
						form.id,
						...( Array.isArray( form.translationIds )
							? form.translationIds
							: [] ),
					].map( ( id ) => parseInt( id, 10 ) || 0 );
					return ids.includes( formId );
				} ),
			[ formId, forms ]
		);
		const effectiveFormId = parseInt( effectiveForm?.id, 10 ) || formId;

		const formOptions = useMemo(
			() =>
				forms.map( ( form ) => ( {
					label: form.title,
					value: String( form.id ),
				} ) ),
			[ forms ]
		);

		// Native <select> options, with a zero "Select a form" entry. A native
		// SelectControl opens an OS overlay that floats above the block, so the
		// picker never grows the block's bounding box the way ComboboxControl's
		// in-flow list did.
		const selectOptions = useMemo(
			() => [
				{ label: __( 'Select a form', 'presswow-forms' ), value: '0' },
				...formOptions,
			],
			[ formOptions ]
		);

		const selectedValue = String( effectiveFormId );
		const hasForms = forms.length > 0;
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

		const onPick = ( nextId ) => {
			const nextFormId = parseInt( nextId, 10 ) || 0;
			if ( nextFormId === formId ) {
				return;
			}

			setAttributes( attributesForSelectedForm( nextFormId ) );
		};

		// The toolbar edit action opens the form editor in a full page.
		// "Edit form" always opens the form CPT's OWN editor via a full-page
		// navigation. We intentionally do NOT use the block editor's in-place
		// `onNavigateToEntityRecord` entity switch: in the post editor that
		// switch does not load the pwforms_form CPT and lands in an EMPTY
		// editor. A full-page navigation to post.php reliably loads the
		// populated form editor.
		const onEditForm = () => {
			if ( ! formId ) {
				return;
			}

			pwformsNavigation.navigate( formEditUrl( effectiveFormId ) );
		};

		const inspector = (
			<InspectorControls>
				<PanelBody title={ __( 'Form', 'presswow-forms' ) }>
					<VStack spacing={ 4 }>
						<SelectControl
							label={ __( 'Selected form', 'presswow-forms' ) }
							value={ selectedValue }
							options={ selectOptions }
							onChange={ onPick }
							onFocus={ loadCatalogue }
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

		// A selected form: render a readonly, frontend-accurate preview via
		// ServerSideRender wrapped in Disabled + a pointer-events:none rule.
		if ( formId ) {
			return (
				<div { ...blockProps }>
					{ inspector }
					<BlockControls group="other">
						<ToolbarGroup>
							<ToolbarButton
								icon="edit"
								label={ __( 'Edit form', 'presswow-forms' ) }
								onClick={ onEditForm }
							/>
						</ToolbarGroup>
					</BlockControls>
					<Disabled className="pwforms-embed-preview">
						{ /*
						 * Point 5: the embed editor preview renders ONLY the first
						 * page, with a page badge and buttons styled by WordPress
						 * Core and the active theme, so authors can see the preview
						 * scope. `previewFirstPageOnly`
						 * is a transient, editor-only attribute passed to
						 * ServerSideRender; it is never saved, and Form_Block honours
						 * it only on the preview (admin/JSON) path, so the published
						 * form always renders in full.
						 */ }
						<ServerSideRender
							block="pwforms/form"
							attributes={ {
								formId,
								contextPostId,
								previewFirstPageOnly: true,
								// Pass the override attributes so the preview reflects
								// an overridden label position. The renderer uses these
								// ONLY on the preview path; a public render resolves
								// the effective settings server-side from post content.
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

		// No form yet: a wide, fixed-size Placeholder with a native SelectControl.
		let placeholderContent;
		if ( isLoading ) {
			placeholderContent = <Spinner />;
		} else if ( hasForms ) {
			placeholderContent = (
				<SelectControl
					label={ __( 'Form', 'presswow-forms' ) }
					hideLabelFromVision
					value={ selectedValue }
					options={ selectOptions }
					onChange={ onPick }
					onFocus={ loadCatalogue }
				/>
			);
		} else if ( isError ) {
			placeholderContent = catalogueFeedback;
		} else {
			placeholderContent = (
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
		}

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
					{ placeholderContent }
					{ hasForms && catalogueFeedback }
				</Placeholder>
			</div>
		);
	},
	save: () => null,
} );
