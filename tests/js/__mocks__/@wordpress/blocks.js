const registerBlockType = jest.fn();
const registerBlockVariation = jest.fn();
const createBlock = jest.fn(
	( name, attributes = {}, innerBlocks = [] ) => ( {
		name,
		attributes,
		innerBlocks,
	} )
);
const cloneBlock = jest.fn( ( block, mergeAttributes = {}, newInnerBlocks ) => ( {
	...block,
	attributes: { ...( block.attributes || {} ), ...mergeAttributes },
	innerBlocks: newInnerBlocks || block.innerBlocks || [],
} ) );
const getBlockType = jest.fn();
const getBlockVariations = jest.fn( () => [] );
const unregisterBlockType = jest.fn();

module.exports = {
	registerBlockType,
	registerBlockVariation,
	createBlock,
	cloneBlock,
	getBlockType,
	getBlockVariations,
	unregisterBlockType,
	store: 'core/blocks',
};
