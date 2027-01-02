import { createBlock, registerBlockType } from '@wordpress/blocks';
import {
	InnerBlocks,
	InspectorControls,
	RichText,
	store as blockEditorStore,
	useBlockProps,
	useInnerBlocksProps,
} from '@wordpress/block-editor';
import { Notice, PanelBody } from '@wordpress/components';
import { select, useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { iconButton, iconButtons, iconPage } from '../icons';
import { emptyFormats } from '../fields/shared';
import {
	getSpacingClassesAndStyles,
	useBorderProps,
	useColorProps,
} from '../compat/experimental-block-editor';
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

const config = window.pwformsEditorConfig || { formPostType: 'pwforms_form' };
const AVAILABLE = Object.freeze( {
	available: true,
	target: null,
	reason: '',
} );
const PAGINATION_WARNINGS = {
	'no-next-page': () =>
		__(
			'Next has no later Form Page. Add a page after this one or change the action.',
			'presswow-forms'
		),
	'no-previous-page': () =>
		__(
			'Previous has no earlier Form Page. Add a page before this one or change the action.',
			'presswow-forms'
		),
};

const findParentId = ( store, clientId, blockName ) =>
	store
		.getBlockParents( clientId )
		.find( ( id ) => store.getBlock( id )?.name === blockName );

const getChildBlocks = ( store, parentId, blockName ) =>
	store.getBlocks( parentId ).filter( ( block ) => block.name === blockName );

const useStaticPaginationAvailability = ( clientId, action ) =>
	useSelect(
		( selectStore ) => {
			if ( action !== 'next' && action !== 'previous' ) {
				return AVAILABLE;
			}
			const store = selectStore( blockEditorStore );
			const pageId = findParentId( store, clientId, 'pwforms/page' );
			if ( ! pageId ) {
				return AVAILABLE;
			}
			const route = getChildBlocks(
				store,
				store.getBlockRootClientId( pageId ),
				'pwforms/page'
			).map( ( block ) => block.clientId );
			const position = route.indexOf( pageId );
			return paginationActionAvailability( action, {
				currentPage: pageId,
				route,
				history: position > 0 ? route.slice( 0, position ) : [],
			} );
		},
		[ action, clientId ]
	);

const useGroupedButtonAccessibleName = ( clientId, attributes ) =>
	useSelect(
		( selectStore ) => {
			const store = selectStore( blockEditorStore );
			const buttonsId = findParentId(
				store,
				clientId,
				'pwforms/buttons'
			);
			if ( ! buttonsId ) {
				return buttonAccessibleName(
					attributes.text,
					attributes.action
				);
			}
			const buttons = getChildBlocks(
				store,
				buttonsId,
				'pwforms/button'
			);
			const index = buttons.findIndex(
				( button ) => button.clientId === clientId
			);
			return buttonAccessibleNames(
				buttons.map( ( button ) => button.attributes )
			)[ index ];
		},
		[ attributes.action, attributes.text, clientId ]
	);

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

registerBlockType( 'pwforms/page', {
	icon: iconPage,
	template: PAGE_DEFAULT_TEMPLATE,
	transforms: {
		from: [
			{
				type: 'block',
				blocks: [ 'core/group' ],
				isMatch: () =>
					select( 'core/editor' )?.getCurrentPostType?.() ===
					config.formPostType,
				transform: ( _attributes, innerBlocks ) =>
					createBlock(
						'pwforms/page',
						{ pageIndex: 0, pageKey: '' },
						innerBlocks
					),
			},
		],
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
	edit: function FormButtonsEdit( { attributes, clientId, isSelected } ) {
		const blockProps = useBlockProps( {
			className: 'wp-block-buttons pwforms-buttons-editor',
		} );
		const innerBlocksProps = useInnerBlocksProps( blockProps, {
			allowedBlocks: buttonsBlockMetadata.allowedBlocks,
			orientation: attributes?.layout?.orientation ?? 'horizontal',
			renderAppender: InnerBlocks.ButtonBlockAppender,
		} );
		const seededDefault = useRef( false );
		const shouldSeedDefault = useSelect(
			( selectStore ) => {
				const store = selectStore( blockEditorStore );
				return (
					store.wasBlockJustInserted( clientId ) &&
					store.getBlockCount( clientId ) === 0 &&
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
			const [ blockName, blockAttributes ] =
				FORM_BUTTONS_DEFAULT_TEMPLATE[ 0 ];
			insertBlock(
				createBlock( blockName, blockAttributes ),
				0,
				clientId,
				false
			);
		}, [ clientId, insertBlock, shouldSeedDefault ] );

		return (
			<>
				{ isSelected && <FormButtonsPanel clientId={ clientId } /> }
				<div { ...innerBlocksProps } />
			</>
		);
	},
	save: () => <InnerBlocks.Content />,
} );

registerBlockType( 'pwforms/button', {
	icon: iconButton,
	edit: function FormButtonEdit( { attributes, clientId, setAttributes } ) {
		const blockProps = useBlockProps( { className: 'wp-block-button' } );
		const borderProps = useBorderProps( attributes );
		const colorProps = useColorProps( attributes );
		const spacingProps = getSpacingClassesAndStyles( attributes );
		const buttonClasses = [
			'wp-block-button__link',
			'wp-element-button',
			'pwforms-button-editor__control',
			colorProps?.className,
			borderProps?.className,
			[ 0, '0', '0px' ].includes( attributes.style?.border?.radius ) &&
				'no-border-radius',
		]
			.filter( Boolean )
			.join( ' ' );
		const buttonStyle = {
			...borderProps?.style,
			...colorProps?.style,
			...spacingProps?.style,
		};
		const action = normalizeButtonAction( attributes.action );
		const accessibleName = useGroupedButtonAccessibleName(
			clientId,
			attributes
		);
		const { reason } = useStaticPaginationAvailability( clientId, action );
		const warning = PAGINATION_WARNINGS[ reason ]?.() || '';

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
					className={ buttonClasses }
					data-pwforms-action={ action }
					onClick={ ( event ) => event.preventDefault() }
					style={
						Object.keys( buttonStyle ).length
							? buttonStyle
							: undefined
					}
					type={ action === 'submit' ? 'submit' : 'button' }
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
