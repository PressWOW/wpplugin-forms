/**
 * Conditional-visibility editor extension for form page content.
 *
 * The editor records conditions and signals their presence, but deliberately
 * leaves every block visible. Runtime and server evaluators own visibility.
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
	orderedFieldDescriptors,
} from '../formulas/field-formulas';
import { isFieldBlock } from '../settings/field-key';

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
const EMPTY_BLOCKS = Object.freeze( [] );
const documentIndexCache = new WeakMap();
let lastRootBlocks = null;
let lastDocumentIndex = null;

/**
 * Whether a block type supports conditional visibility.
 *
 * Scope within a form page is checked separately against the live block tree.
 *
 * @param {string} name Block name.
 * @return {boolean} Whether the block type is eligible.
 */
export const isVisibilityEligibleBlock = ( name ) =>
	name === PAGE_BLOCK ||
	isFieldBlock( name ) ||
	CORE_VISIBILITY_BLOCK_SET.has( name );

/**
 * Register the persisted condition on eligible Core block types.
 *
 * PressWOW blocks declare the same attribute in block.json. Core metadata is
 * extended here so the attribute serializes without changing WordPress files.
 *
 * @param {Object} settings Registered block settings.
 * @param {string} name     Block name.
 * @return {Object} Filtered settings.
 */
export const addVisibilityConditionAttribute = ( settings, name ) => {
	if ( ! CORE_VISIBILITY_BLOCK_SET.has( name ) ) {
		return settings;
	}

	return {
		...settings,
		attributes: {
			...( settings.attributes || {} ),
			visibilityCondition: {
				type: 'string',
				default: '',
			},
		},
	};
};

const sameRootSnapshot = ( first, second ) =>
	first.length === second.length &&
	first.every( ( block, index ) => block === second[ index ] );

/**
 * Build the shared document-order index used by every visibility extension.
 *
 * WordPress block-editor state is immutable. The WeakMap covers stable root
 * arrays, while the shallow root comparison also covers selectors that return
 * a fresh array containing the same immutable root block objects.
 *
 * @param {Array<Object>} blocks Complete editor block tree.
 * @return {{contexts: Map<string, Object>, descriptors: Array<Object>}} Index.
 */
export const getVisibilityDocumentIndex = ( blocks ) => {
	const rootBlocks = Array.isArray( blocks ) ? blocks : EMPTY_BLOCKS;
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

	let fieldIndex = 0;
	const contexts = new Map();

	const walk = ( list, hasPageAncestor = false ) => {
		for ( const block of Array.isArray( list ) ? list : [] ) {
			const withinPage = hasPageAncestor || block?.name === PAGE_BLOCK;
			if ( typeof block?.clientId === 'string' && block.clientId ) {
				contexts.set( block.clientId, {
					block,
					beforeIndex: fieldIndex,
					withinPage,
				} );
			}
			if ( isFieldBlock( block?.name ) ) {
				fieldIndex += 1;
			}
			walk( block?.innerBlocks, withinPage );
		}
	};

	walk( rootBlocks );
	const index = {
		contexts,
		descriptors: orderedFieldDescriptors( rootBlocks ),
	};
	documentIndexCache.set( rootBlocks, index );
	lastRootBlocks = rootBlocks;
	lastDocumentIndex = index;
	return index;
};

/**
 * Find a selected block's page scope and exclusive field boundary.
 *
 * The boundary is captured at the selected block's document-start position.
 * Consequently a field excludes itself, a page excludes all fields in that
 * page (including when it is empty), and a layout block excludes descendants.
 *
 * @param {Array<Object>} blocks   Complete editor block tree.
 * @param {string}        clientId Selected block client ID.
 * @return {?{block: Object, beforeIndex: number, withinPage: boolean}} Context.
 */
export const getVisibilityBlockContext = ( blocks, clientId ) => {
	return (
		getVisibilityDocumentIndex( blocks ).contexts.get( clientId ) || null
	);
};

/**
 * Whether the selected block can show the visibility editor.
 *
 * @param {?Object} context      Indexed block context.
 * @param {boolean} isFormEditor Whether the editor owns a form document.
 * @return {boolean} Whether the selected block is eligible in this context.
 */
export const isVisibilityContextAvailable = (
	context,
	isFormEditor = false
) => {
	return !! (
		context &&
		isFormEditor &&
		isVisibilityEligibleBlock( context.block?.name )
	);
};

/**
 * Whether an indexed block is available in the supplied editor document.
 *
 * @param {Array<Object>} blocks       Complete editor block tree.
 * @param {string}        clientId     Selected block client ID.
 * @param {boolean}       isFormEditor Whether the editor owns a form document.
 * @return {boolean} Whether the selected block can author visibility.
 */
export const isVisibilityAvailable = (
	blocks,
	clientId,
	isFormEditor = false
) =>
	isVisibilityContextAvailable(
		getVisibilityBlockContext( blocks, clientId ),
		isFormEditor
	);

/**
 * Add the neutral editor indicator class for an authored condition.
 *
 * @param {string}  className Existing wrapper classes.
 * @param {unknown} source    Authored condition.
 * @return {string} Updated wrapper classes.
 */
export const visibilityIndicatorClassName = ( className, source = '' ) =>
	typeof source === 'string' && source.length > 0
		? [ className, INDICATOR_CLASS ].filter( Boolean ).join( ' ' )
		: className;

/**
 * Map an engine diagnostic to localized, actionable editor guidance.
 *
 * @param {{code?: string, identifier?: string}} diagnostic Engine diagnostic.
 * @return {{code?: string, identifier?: string, message: string}} UI message.
 */
export const visibilityDiagnosticMessage = ( diagnostic = {} ) => {
	const identifier = String( diagnostic.identifier ?? '' );
	let message;

	switch ( diagnostic.code ) {
		case 'formula_syntax_error':
			message = __(
				'Enter a valid condition that begins with =.',
				'presswow-forms'
			);
			break;
		case 'formula_forward_reference':
			message = sprintf(
				/* translators: %s: field identifier. */
				__(
					'Only earlier fields can be referenced. “%s” is not available here.',
					'presswow-forms'
				),
				identifier
			);
			break;
		case 'formula_unknown_variable':
			message = sprintf(
				/* translators: %s: field identifier. */
				__( 'No form field matches “%s”.', 'presswow-forms' ),
				identifier
			);
			break;
		case 'formula_invalid_result_type':
			message = __(
				'The condition must return true or false.',
				'presswow-forms'
			);
			break;
		case 'formula_invalid_source':
			message = __(
				'This condition contains unsupported characters.',
				'presswow-forms'
			);
			break;
		case 'formula_source_too_long':
			message = __(
				'This condition is too long. Shorten it and try again.',
				'presswow-forms'
			);
			break;
		case 'formula_unknown_function':
			message = __(
				'This condition uses an unsupported function.',
				'presswow-forms'
			);
			break;
		default:
			message = __(
				'Check this condition for errors.',
				'presswow-forms'
			);
	}

	return { ...diagnostic, message };
};

const selectEditorBlocks = ( select ) =>
	select( 'core/block-editor' )?.getBlocks?.() || [];

const selectVisibilityDocumentIndex = ( select ) =>
	getVisibilityDocumentIndex( selectEditorBlocks( select ) );

const selectIsFormEditor = ( select ) =>
	select( 'core/editor' )?.getCurrentPostType?.() === 'pwforms_form';

export const withVisibilityControls = createHigherOrderComponent(
	( BlockEdit ) => ( props ) => {
		const documentIndex = useSelect( selectVisibilityDocumentIndex, [] );
		const isFormEditor = useSelect( selectIsFormEditor, [] );
		const context = documentIndex.contexts.get( props.clientId );
		const available = isVisibilityContextAvailable( context, isFormEditor );

		if ( ! available ) {
			return <BlockEdit { ...props } />;
		}

		const descriptors = documentIndex.descriptors;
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
		const documentIndex = useSelect( selectVisibilityDocumentIndex, [] );
		const isFormEditor = useSelect( selectIsFormEditor, [] );
		const context = documentIndex.contexts.get( props.clientId );
		if ( ! isVisibilityContextAvailable( context, isFormEditor ) ) {
			return <BlockListBlock { ...props } />;
		}

		const condition = props.attributes?.visibilityCondition;
		const hasCondition =
			typeof condition === 'string' && condition.length > 0;
		const className = visibilityIndicatorClassName(
			props.className,
			condition
		);
		const label = __( 'Conditional visibility', 'presswow-forms' );

		return (
			<BlockListBlock
				{ ...props }
				className={ className }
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

/** Register the visibility editor filters exactly once. */
export const registerBlockVisibility = () => {
	if ( registered ) {
		return;
	}
	registered = true;
	addFilter(
		'blocks.registerBlockType',
		'presswow-forms/visibility-attribute',
		addVisibilityConditionAttribute
	);
	addFilter(
		'editor.BlockEdit',
		'presswow-forms/visibility-controls',
		withVisibilityControls
	);
	addFilter(
		'editor.BlockListBlock',
		'presswow-forms/visibility-indicator',
		withVisibilityIndicator
	);
};

registerBlockVisibility();
