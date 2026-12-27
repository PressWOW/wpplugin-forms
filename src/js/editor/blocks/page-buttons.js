import { createBlock, registerBlockType } from '@wordpress/blocks';
import {
	InnerBlocks,
	InspectorControls,
	RichText,
	store as blockEditorStore,
	useBlockProps,
} from '@wordpress/block-editor';
import { Notice, PanelBody } from '@wordpress/components';
import { select, useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { iconButton, iconButtons, iconPage, iconSubmit } from '../icons';
import { emptyFormats } from '../fields/shared';
import {
	ToggleGroupControl,
	ToggleGroupControlOption,
	VStack,
} from '../compat/experimental-components';
import FormButtonsPanel from './FormButtonsPanel';
import FormPageHeadingPanel from './FormPageHeadingPanel';
import {
	BUTTON_ACTIONS,
	buttonAccessibleName,
	buttonAccessibleNames,
	normalizeButtonAction,
} from './button-actions';
import pageBlockMetadata from '../../../../blocks/page/block.json';
import buttonsBlockMetadata from '../../../../blocks/buttons/block.json';
import { paginationActionAvailability } from '../../pagination/action-availability';

const config = window.pwformsEditorConfig || {
	formPostType: 'pwforms_form',
};

const useStaticPaginationAvailability = ( clientId, action ) =>
	useSelect(
		( selectStore ) => {
			if ( action !== 'next' && action !== 'previous' ) {
				return { available: true, target: null, reason: '' };
			}
			const store = selectStore( blockEditorStore );
			const page = store
				.getBlockParents( clientId )
				.map( ( parentId ) => store.getBlock( parentId ) )
				.find( ( parent ) => parent?.name === 'pwforms/page' );
			if ( ! page ) {
				return { available: true, target: null, reason: '' };
			}
			const rootId = store.getBlockRootClientId( page.clientId );
			const route = store
				.getBlocks( rootId )
				.filter( ( block ) => block.name === 'pwforms/page' )
				.map( ( block ) => block.clientId );
			const position = route.indexOf( page.clientId );

			return paginationActionAvailability( action, {
				currentPage: page.clientId,
				route,
				history: position > 0 ? route.slice( 0, position ) : [],
			} );
		},
		[ action, clientId ]
	);

const paginationWarning = ( reason ) => {
	if ( reason === 'no-next-page' ) {
		return __(
			'Next has no later Form Page. Add a page after this one or change the action.',
			'presswow-forms'
		);
	}
	if ( reason === 'no-previous-page' ) {
		return __(
			'Previous has no earlier Form Page. Add a page before this one or change the action.',
			'presswow-forms'
		);
	}
	return '';
};

const useGroupedButtonAccessibleName = ( clientId, attributes ) =>
	useSelect(
		( selectStore ) => {
			const store = selectStore( blockEditorStore );
			const buttonsId = store
				.getBlockParents( clientId )
				.find(
					( parentId ) =>
						store.getBlock( parentId )?.name === 'pwforms/buttons'
				);
			if ( ! buttonsId ) {
				return buttonAccessibleName(
					attributes.text,
					attributes.action
				);
			}

			const buttons = store
				.getBlocks( buttonsId )
				.filter( ( block ) => block.name === 'pwforms/button' );
			const index = buttons.findIndex(
				( button ) => button.clientId === clientId
			);

			return buttonAccessibleNames(
				buttons.map( ( button ) => button.attributes )
			)[ index ];
		},
		[ attributes.action, attributes.text, clientId ]
	);

// A fresh page seeds, in order: an H2 heading (the visible page title), an empty
// paragraph (an obvious insertion point for the first control), then a Buttons
// block with Previous and Next buttons. The heading is the title — there is no
// separate title attribute — and the empty paragraph shows the inserter `+` on
// hover so an author immediately sees where to add a control.
export const PAGE_DEFAULT_TEMPLATE = [
	[
		'core/heading',
		{ level: 2, placeholder: __( 'Form Page Title', 'presswow-forms' ) },
	],
	[
		'core/paragraph',
		{
			placeholder: __(
				'Add fields above. Buttons go below.',
				'presswow-forms'
			),
		},
	],
	[
		'pwforms/buttons',
		{},
		[
			[
				'pwforms/button',
				{
					text: __( 'Previous', 'presswow-forms' ),
					action: 'previous',
				},
			],
			[
				'pwforms/button',
				{ text: __( 'Next', 'presswow-forms' ), action: 'next' },
			],
		],
	],
];

export const FORM_BUTTONS_DEFAULT_TEMPLATE = [
	[
		'pwforms/button',
		{ text: __( 'Submit', 'presswow-forms' ), action: 'submit' },
	],
];

// Group -> Form Page transform, scoped to the form CPT editor.
//
// WordPress core ships no `core/group` -> custom-container transform, so an
// author who built content inside a plain Group cannot promote it to a form
// page out of the box. This `transforms.from` entry adds exactly that one
// direction (group -> page) and carries the group's inner blocks straight into
// the new page, so the author's existing content/fields move with it. The page
// seeds the default attributes (pageIndex 0, empty pageKey, no branching rules)
// declared in blocks/page/block.json; the form schema parser/Form_Post_Type
// re-derives the real page order from document position, so a flat default
// pageIndex is safe here.
//
// `isMatch` is the scoping gate: the "Transform to -> Form Page" entry only
// appears when the CURRENT editor is the `pwforms_form` CPT. Core calls
// `isMatch` for the selected source block, so a `core/group` selected in a
// normal post/page/template never offers this transform. We read the post type
// straight from the editor store with a bare `select` (transforms run outside a
// React render, so a hook is not available) and compare against the editor
// config slug (window.pwformsEditorConfig.formPostType, defaulting to
// `pwforms_form`). `core/editor` may be absent in the Site Editor, so we guard
// the optional chain and fall back to a non-match.
const PAGE_FROM_GROUP_TRANSFORM = {
	type: 'block',
	blocks: [ 'core/group' ],
	isMatch: () =>
		select( 'core/editor' )?.getCurrentPostType?.() === config.formPostType,
	transform: ( attributes, innerBlocks ) =>
		createBlock(
			'pwforms/page',
			{ pageIndex: 0, pageKey: '', branchingRules: [] },
			innerBlocks
		),
};

registerBlockType( 'pwforms/page', {
	icon: iconPage,
	template: PAGE_DEFAULT_TEMPLATE,
	transforms: {
		from: [ PAGE_FROM_GROUP_TRANSFORM ],
	},
	edit: function FormPageEdit( { clientId, isSelected } ) {
		const blockProps = useBlockProps( {
			className: 'pwforms-page-editor',
		} );

		return (
			<>
				{ isSelected && <FormPageHeadingPanel clientId={ clientId } /> }
				<div { ...blockProps }>
					<InnerBlocks
						allowedBlocks={ pageBlockMetadata.allowedBlocks }
						templateLock={ false }
						renderAppender={ InnerBlocks.ButtonBlockAppender }
					/>
				</div>
			</>
		);
	},
	save: () => <InnerBlocks.Content />,
} );

registerBlockType( 'pwforms/buttons', {
	icon: iconButtons,
	edit: function FormButtonsEdit( { clientId, isSelected } ) {
		const blockProps = useBlockProps( {
			className: 'wp-block-buttons pwforms-buttons-editor',
		} );
		const seededDefault = useRef( false );
		const shouldSeedDefault = useSelect(
			( selectStore ) => {
				const store = selectStore( blockEditorStore );

				return (
					store.wasBlockJustInserted( clientId ) &&
					0 === store.getBlockCount( clientId ) &&
					store.canInsertBlockType( 'pwforms/button', clientId )
				);
			},
			[ clientId ]
		);
		const { insertBlock } = useDispatch( blockEditorStore );

		useEffect( () => {
			if ( ! shouldSeedDefault || seededDefault.current ) {
				return;
			}

			seededDefault.current = true;
			const [ blockName, attributes ] =
				FORM_BUTTONS_DEFAULT_TEMPLATE[ 0 ];
			insertBlock(
				createBlock( blockName, attributes ),
				0,
				clientId,
				false
			);
		}, [ clientId, insertBlock, shouldSeedDefault ] );

		return (
			<>
				{ isSelected && <FormButtonsPanel clientId={ clientId } /> }
				<div { ...blockProps }>
					<InnerBlocks
						allowedBlocks={ buttonsBlockMetadata.allowedBlocks }
						renderAppender={ InnerBlocks.ButtonBlockAppender }
					/>
				</div>
			</>
		);
	},
	save: () => <InnerBlocks.Content />,
} );

registerBlockType( 'pwforms/button', {
	icon: iconButton,
	edit: function FormButtonEdit( { attributes, clientId, setAttributes } ) {
		const blockProps = useBlockProps( { className: 'wp-block-button' } );
		const action = normalizeButtonAction( attributes.action );
		const accessibleName = useGroupedButtonAccessibleName(
			clientId,
			attributes
		);
		const availability = useStaticPaginationAvailability(
			clientId,
			action
		);
		const warning = paginationWarning( availability.reason );
		// Only `submit` is a native submit button; every other action is an
		// inert preview button, mirroring the rendered `type` + data-attribute.
		const buttonType = action === 'submit' ? 'submit' : 'button';

		return (
			<div { ...blockProps }>
				<InspectorControls>
					<PanelBody title={ __( 'Action', 'presswow-forms' ) }>
						<VStack spacing={ 4 }>
							{ warning && (
								<Notice
									status="warning"
									isDismissible={ false }
								>
									{ warning }
								</Notice>
							) }
							{ /* Action picker as a segmented control (point 15),
							    matching the clean look of the input-type
							    variation switcher — clear text labels, no
							    indentation, no stray standalone icon. The button
							    preview below still shows the action's glyph. */ }
							<ToggleGroupControl
								label={ __( 'Action', 'presswow-forms' ) }
								value={ action }
								isBlock
								onChange={ ( nextAction ) =>
									setAttributes( { action: nextAction } )
								}
							>
								{ BUTTON_ACTIONS.map( ( { label, value } ) => (
									<ToggleGroupControlOption
										key={ value }
										value={ value }
										label={ label }
									/>
								) ) }
							</ToggleGroupControl>
						</VStack>
					</PanelBody>
				</InspectorControls>
				<button
					aria-label={ accessibleName }
					className="wp-block-button__link wp-element-button pwforms-button-editor__control"
					data-pwforms-action={ action }
					onClick={ ( event ) => event.preventDefault() }
					type={ buttonType }
				>
					<RichText
						allowedFormats={ emptyFormats }
						onChange={ ( text ) => setAttributes( { text } ) }
						placeholder={ __( 'Button text', 'presswow-forms' ) }
						tagName="span"
						value={ attributes.text || '' }
					/>
				</button>
			</div>
		);
	},
	save: () => null,
} );

registerBlockType( 'pwforms/submit-button', {
	icon: iconSubmit,
	transforms: {
		to: [
			{
				type: 'block',
				blocks: [ 'pwforms/buttons' ],
				transform: ( attributes ) =>
					createBlock( 'pwforms/buttons', {}, [
						createBlock( 'pwforms/button', {
							text: attributes.label ?? '',
							action: 'submit',
						} ),
					] ),
			},
		],
	},
	// The legacy `align` attribute was dropped; accept and discard it so old
	// saved content stays valid.
	deprecated: [
		{
			attributes: {
				label: { type: 'string', default: 'Submit' },
				align: { type: 'string', default: 'left' },
			},
			supports: {
				html: false,
				inserter: false,
			},
			isEligible: ( attributes ) =>
				Object.prototype.hasOwnProperty.call( attributes, 'align' ),
			migrate: ( attributes ) => {
				const { align, ...rest } = attributes;
				return rest;
			},
			save: () => null,
		},
	],
	edit: function LegacySubmitButtonEdit( { attributes, setAttributes } ) {
		const blockProps = useBlockProps( {
			className: 'wp-block-buttons pwforms-submit-editor',
		} );

		return (
			<div { ...blockProps }>
				<div className="wp-block-button">
					<button
						aria-label={ buttonAccessibleName(
							attributes.label,
							'submit'
						) }
						className="wp-block-button__link wp-element-button pwforms-button-editor__control"
						onClick={ ( event ) => event.preventDefault() }
						type="submit"
					>
						<RichText
							allowedFormats={ emptyFormats }
							onChange={ ( label ) => setAttributes( { label } ) }
							placeholder={ __( 'Submit', 'presswow-forms' ) }
							tagName="span"
							value={ attributes.label ?? '' }
						/>
					</button>
				</div>
			</div>
		);
	},
	save: () => null,
} );
