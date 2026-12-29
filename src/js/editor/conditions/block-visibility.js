/**
 * Conditional-visibility editor extension for form page content.
 *
 * @package
 */

import { InspectorControls } from '@wordpress/block-editor';
import { PanelBody } from '@wordpress/components';
import { createHigherOrderComponent } from '@wordpress/compose';
import { useSelect } from '@wordpress/data';
import { addFilter } from '@wordpress/hooks';
import { __, sprintf } from '@wordpress/i18n';
import { FormulaTextControl } from '../formulas/FormulaTextControl';
import {
	conditionFormulaDiagnostics,
	fieldChoicesBeforeIndex,
} from '../formulas/field-formulas';
import { assignFieldKeys, isFieldBlock } from '../settings/field-key';
import { EMPTY_EDITOR_BLOCKS } from '../selector-stability';

export const CORE_VISIBILITY_BLOCKS = Object.freeze( [
	'core/paragraph',
	'core/heading',
	'core/image',
	'core/list',
	'core/list-item',
	'core/quote',
	'core/separator',
	'core/spacer',
	'core/columns',
	'core/column',
	'core/group',
] );

const CORE_VISIBILITY_BLOCK_SET = new Set( CORE_VISIBILITY_BLOCKS );
const PAGE_BLOCK = 'pwforms/page';
const INDICATOR_CLASS = 'pwforms-has-visibility-condition';
const documentIndexCache = new WeakMap();
let lastRootBlocks = null;
let lastDocumentIndex = null;

export const isVisibilityEligibleBlock = ( name ) =>
	name === PAGE_BLOCK ||
	isFieldBlock( name ) ||
	CORE_VISIBILITY_BLOCK_SET.has( name );

export const addVisibilityConditionAttribute = ( settings, name ) =>
	CORE_VISIBILITY_BLOCK_SET.has( name )
		? {
				...settings,
				attributes: {
					...( settings.attributes || {} ),
					visibilityCondition: { type: 'string', default: '' },
				},
			}
		: settings;

const sameRootSnapshot = ( first, second ) =>
	first.length === second.length &&
	first.every( ( block, index ) => block === second[ index ] );

export const getVisibilityDocumentIndex = ( blocks ) => {
	const rootBlocks = Array.isArray( blocks ) ? blocks : EMPTY_EDITOR_BLOCKS;
	const cached = documentIndexCache.get( rootBlocks );
	if ( cached ) {
		return cached;
	}
	if (
		lastRootBlocks &&
		lastDocumentIndex &&
		sameRootSnapshot( rootBlocks, lastRootBlocks )
	) {
		documentIndexCache.set( rootBlocks, lastDocumentIndex );
		lastRootBlocks = rootBlocks;
		return lastDocumentIndex;
	}

	const contexts = new Map();
	const fields = [];
	const walk = ( list, hasPageAncestor = false ) => {
		for ( const block of Array.isArray( list ) ? list : [] ) {
			if ( ! block ) {
				continue;
			}
			const withinPage = hasPageAncestor || block.name === PAGE_BLOCK;
			if ( typeof block.clientId === 'string' && block.clientId ) {
				contexts.set( block.clientId, {
					block,
					beforeIndex: fields.length,
					withinPage,
				} );
			}
			if ( isFieldBlock( block.name ) ) {
				fields.push( {
					clientId: block.clientId || '',
					name: block.name,
					label: block.attributes?.label || '',
					inputType: block.attributes?.inputType || '',
					fieldKey: block.attributes?.fieldKey || '',
				} );
			}
			walk( block.innerBlocks, withinPage );
		}
	};

	walk( rootBlocks );
	const keys = assignFieldKeys( fields );
	const index = {
		contexts,
		descriptors: fields.map( ( field, i ) => ( {
			...field,
			key: keys[ i ],
			index: i,
		} ) ),
	};
	documentIndexCache.set( rootBlocks, index );
	lastRootBlocks = rootBlocks;
	lastDocumentIndex = index;
	return index;
};

export const getVisibilityBlockContext = ( blocks, clientId ) =>
	getVisibilityDocumentIndex( blocks ).contexts.get( clientId ) || null;

export const isVisibilityContextAvailable = ( context, isFormEditor = false ) =>
	Boolean(
		context &&
		isFormEditor &&
		isVisibilityEligibleBlock( context.block?.name )
	);

export const isVisibilityAvailable = (
	blocks,
	clientId,
	isFormEditor = false
) =>
	isVisibilityContextAvailable(
		getVisibilityBlockContext( blocks, clientId ),
		isFormEditor
	);

export const visibilityIndicatorClassName = ( className, source = '' ) =>
	typeof source === 'string' && source.length > 0
		? [ className, INDICATOR_CLASS ].filter( Boolean ).join( ' ' )
		: className;

const DIAGNOSTIC_MESSAGES = {
	formula_syntax_error: () =>
		__( 'Enter a valid condition that begins with =.', 'presswow-forms' ),
	formula_forward_reference: ( id ) =>
		sprintf(
			/* translators: %s: field identifier. */
			__(
				'Only earlier fields can be referenced. “%s” is not available here.',
				'presswow-forms'
			),
			id
		),
	formula_unknown_variable: ( id ) =>
		sprintf(
			/* translators: %s: field identifier. */
			__( 'No form field matches “%s”.', 'presswow-forms' ),
			id
		),
	formula_invalid_result_type: () =>
		__( 'The condition must return true or false.', 'presswow-forms' ),
	formula_invalid_source: () =>
		__(
			'This condition contains unsupported characters.',
			'presswow-forms'
		),
	formula_source_too_long: () =>
		__(
			'This condition is too long. Shorten it and try again.',
			'presswow-forms'
		),
	formula_unknown_function: () =>
		__( 'This condition uses an unsupported function.', 'presswow-forms' ),
};

export const visibilityDiagnosticMessage = ( diagnostic = {} ) => {
	const format = DIAGNOSTIC_MESSAGES[ diagnostic.code ];
	return {
		...diagnostic,
		message: format
			? format( String( diagnostic.identifier ?? '' ) )
			: __( 'Check this condition for errors.', 'presswow-forms' ),
	};
};

const selectVisibilityDocumentIndex = ( select ) =>
	getVisibilityDocumentIndex(
		select( 'core/block-editor' )?.getBlocks?.() || EMPTY_EDITOR_BLOCKS
	);

const selectIsFormEditor = ( select ) =>
	select( 'core/editor' )?.getCurrentPostType?.() === 'pwforms_form';

const useVisibilityContext = ( clientId ) => {
	const documentIndex = useSelect( selectVisibilityDocumentIndex, [] );
	const isFormEditor = useSelect( selectIsFormEditor, [] );
	const context = documentIndex.contexts.get( clientId );
	return isVisibilityContextAvailable( context, isFormEditor )
		? { context, descriptors: documentIndex.descriptors }
		: null;
};

export const withVisibilityControls = createHigherOrderComponent(
	( BlockEdit ) => ( props ) => {
		const visibility = useVisibilityContext( props.clientId );
		if ( ! visibility ) {
			return <BlockEdit { ...props } />;
		}

		const { context, descriptors } = visibility;
		const condition = String( props.attributes?.visibilityCondition ?? '' );
		const diagnostics = condition
			? conditionFormulaDiagnostics(
					condition,
					descriptors,
					context.beforeIndex
				).map( visibilityDiagnosticMessage )
			: [];

		return (
			<>
				<BlockEdit { ...props } />
				<InspectorControls>
					<PanelBody
						title={ __( 'Visibility', 'presswow-forms' ) }
						initialOpen={ false }
					>
						<FormulaTextControl
							label={ __( 'Show when', 'presswow-forms' ) }
							help={ __(
								'Leave empty to always show this block.',
								'presswow-forms'
							) }
							mode="condition"
							choices={ fieldChoicesBeforeIndex(
								descriptors,
								context.beforeIndex
							) }
							value={ condition }
							onChange={ ( visibilityCondition ) =>
								props.setAttributes( { visibilityCondition } )
							}
							diagnostics={ diagnostics }
						/>
					</PanelBody>
				</InspectorControls>
			</>
		);
	},
	'withVisibilityControls'
);

export const withVisibilityIndicator = createHigherOrderComponent(
	( BlockListBlock ) => ( props ) => {
		if ( ! useVisibilityContext( props.clientId ) ) {
			return <BlockListBlock { ...props } />;
		}

		const condition = props.attributes?.visibilityCondition;
		const hasCondition =
			typeof condition === 'string' && condition.length > 0;
		const label = __( 'Conditional visibility', 'presswow-forms' );

		return (
			<BlockListBlock
				{ ...props }
				className={ visibilityIndicatorClassName(
					props.className,
					condition
				) }
				wrapperProps={
					hasCondition
						? {
								...( props.wrapperProps || {} ),
								'data-pwforms-visibility-label': label,
								title: label,
							}
						: props.wrapperProps
				}
			/>
		);
	},
	'withVisibilityIndicator'
);

let registered = false;

export const registerBlockVisibility = () => {
	if ( registered ) {
		return;
	}
	registered = true;
	[
		[
			'blocks.registerBlockType',
			'presswow-forms/visibility-attribute',
			addVisibilityConditionAttribute,
		],
		[
			'editor.BlockEdit',
			'presswow-forms/visibility-controls',
			withVisibilityControls,
		],
		[
			'editor.BlockListBlock',
			'presswow-forms/visibility-indicator',
			withVisibilityIndicator,
		],
	].forEach( ( args ) => addFilter( ...args ) );
};

registerBlockVisibility();
