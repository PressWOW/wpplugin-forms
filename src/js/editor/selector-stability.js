/**
 * Stable projections for Gutenberg data selectors.
 *
 * @package
 */

import { areValuesEqual, isObject } from './utils';

export const EMPTY_EDITOR_BLOCKS = Object.freeze( [] );
const EMPTY_POST_META = Object.freeze( {} );

const sameArrayItems = ( first, second ) =>
	first === second ||
	( first.length === second.length &&
		first.every( ( item, index ) => item === second[ index ] ) );

const sameShallowObject = ( first, second ) => {
	if ( first === second ) {
		return true;
	}
	const keys = Object.keys( first );
	return (
		keys.length === Object.keys( second ).length &&
		keys.every(
			( key ) =>
				Object.prototype.hasOwnProperty.call( second, key ) &&
				first[ key ] === second[ key ]
		)
	);
};

export const createEditorBlocksSelector = () => {
	let cachedBlocks = EMPTY_EDITOR_BLOCKS;

	return ( select ) => {
		const selected = select( 'core/block-editor' )?.getBlocks?.();
		const next = Array.isArray( selected ) ? selected : EMPTY_EDITOR_BLOCKS;
		if ( ! sameArrayItems( cachedBlocks, next ) ) {
			cachedBlocks = next;
		}
		return cachedBlocks;
	};
};

export const createProjectedEditorBlocksSelector = ( project ) => {
	const selectBlocks = createEditorBlocksSelector();
	let cachedProjection;

	return ( select ) => {
		const projection = project( selectBlocks( select ) );
		if ( ! areValuesEqual( cachedProjection, projection ) ) {
			cachedProjection = projection;
		}
		return cachedProjection;
	};
};

export const createFormMetaSelector = () => {
	let cachedPostType;
	let cachedMeta = EMPTY_POST_META;
	let cachedResult;

	return ( select ) => {
		const editor = select( 'core/editor' );
		const postType = editor?.getCurrentPostType?.() || '';
		const selected = editor?.getEditedPostAttribute?.( 'meta' );
		const meta = isObject( selected ) ? selected : EMPTY_POST_META;

		if (
			! cachedResult ||
			postType !== cachedPostType ||
			! sameShallowObject( cachedMeta, meta )
		) {
			cachedPostType = postType;
			cachedMeta = meta;
			cachedResult = { postType, meta };
		}
		return cachedResult;
	};
};
