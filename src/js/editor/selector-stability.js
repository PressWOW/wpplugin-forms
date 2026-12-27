/**
 * Stable projections for Gutenberg data selectors.
 *
 * WordPress data warns when a selector returns a fresh reference for an
 * unchanged store snapshot. These helpers retain immutable store values while
 * still replacing projections as soon as one of their inputs changes.
 *
 * @package
 */

export const EMPTY_EDITOR_BLOCKS = Object.freeze( [] );

const EMPTY_POST_META = Object.freeze( {} );

const haveSameItems = ( first, second ) =>
	first === second ||
	( first.length === second.length &&
		first.every( ( item, index ) => item === second[ index ] ) );

const areShallowEqual = ( first, second ) => {
	if ( first === second ) {
		return true;
	}

	const firstKeys = Object.keys( first );
	const secondKeys = Object.keys( second );
	return (
		firstKeys.length === secondKeys.length &&
		firstKeys.every(
			( key ) =>
				Object.prototype.hasOwnProperty.call( second, key ) &&
				first[ key ] === second[ key ]
		)
	);
};

const areStructurallyEqual = ( first, second ) => {
	if ( first === second ) {
		return true;
	}
	if ( Array.isArray( first ) && Array.isArray( second ) ) {
		return (
			first.length === second.length &&
			first.every( ( item, index ) =>
				areStructurallyEqual( item, second[ index ] )
			)
		);
	}
	if (
		first &&
		second &&
		typeof first === 'object' &&
		typeof second === 'object'
	) {
		const firstKeys = Object.keys( first );
		const secondKeys = Object.keys( second );
		return (
			firstKeys.length === secondKeys.length &&
			firstKeys.every(
				( key ) =>
					Object.prototype.hasOwnProperty.call( second, key ) &&
					areStructurallyEqual( first[ key ], second[ key ] )
			)
		);
	}
	return false;
};

/**
 * Create a selector that preserves shallow-equal top-level block snapshots.
 *
 * @return {(...args: unknown[]) => unknown} Stable block selector.
 */
export const createEditorBlocksSelector = () => {
	let cachedBlocks = EMPTY_EDITOR_BLOCKS;

	return ( select ) => {
		const selectedBlocks = select( 'core/block-editor' )?.getBlocks?.();
		const nextBlocks = Array.isArray( selectedBlocks )
			? selectedBlocks
			: EMPTY_EDITOR_BLOCKS;

		if ( haveSameItems( cachedBlocks, nextBlocks ) ) {
			return cachedBlocks;
		}

		cachedBlocks = nextBlocks;
		return cachedBlocks;
	};
};

/**
 * Create a stable projection of the editor block snapshot.
 *
 * @param {(...args: unknown[]) => unknown} project Projection function.
 * @return {(...args: unknown[]) => unknown} Stable projected selector.
 */
export const createProjectedEditorBlocksSelector = ( project ) => {
	const selectBlocks = createEditorBlocksSelector();
	let cachedProjection;

	return ( select ) => {
		const blocks = selectBlocks( select );
		const projection = project( blocks );
		if ( areStructurallyEqual( cachedProjection, projection ) ) {
			return cachedProjection;
		}

		cachedProjection = projection;
		return cachedProjection;
	};
};

/**
 * Create a stable selector for the current post type and editor meta.
 *
 * @return {(...args: unknown[]) => unknown} Stable form meta selector.
 */
export const createFormMetaSelector = () => {
	let cachedPostType;
	let cachedMeta = EMPTY_POST_META;
	let cachedResult;

	return ( select ) => {
		const editor = select( 'core/editor' );
		const postType = editor?.getCurrentPostType?.() || '';
		const selectedMeta = editor?.getEditedPostAttribute?.( 'meta' );
		const meta =
			selectedMeta &&
			typeof selectedMeta === 'object' &&
			! Array.isArray( selectedMeta )
				? selectedMeta
				: EMPTY_POST_META;

		if (
			cachedResult &&
			postType === cachedPostType &&
			areShallowEqual( cachedMeta, meta )
		) {
			return cachedResult;
		}

		cachedPostType = postType;
		cachedMeta = meta;
		cachedResult = { postType, meta };
		return cachedResult;
	};
};
