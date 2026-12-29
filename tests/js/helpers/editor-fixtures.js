let blockCounter = 0;

const resetBlockCounter = () => {
	blockCounter = 0;
};

const makeFieldBlock = (
	name = 'pwforms/textfield',
	attributes = {},
	innerBlocks = []
) => ( {
	clientId: attributes.clientId || `field-${ ++blockCounter }`,
	name,
	attributes: {
		label: 'Field',
		fieldKey: `field_${ blockCounter }`,
		...attributes,
	},
	innerBlocks,
} );

const makePageBlock = ( innerBlocks = [], attributes = {} ) => ( {
	clientId: attributes.clientId || `page-${ ++blockCounter }`,
	name: 'pwforms/page',
	attributes,
	innerBlocks,
} );

const makeFormBlock = ( attributes = {}, innerBlocks = [] ) => ( {
	clientId: attributes.clientId || `embed-${ ++blockCounter }`,
	name: 'pwforms/form',
	attributes: {
		formId: 10,
		...attributes,
	},
	innerBlocks,
} );

const makeActionEnvelope = ( actions = [], extra = {} ) => ( {
	version: 1,
	actions,
	...extra,
} );

const makeEditorDataStore = ( {
	blocks = [],
	postType = 'pwforms_form',
	postId = 42,
	meta = {},
	editPost = jest.fn(),
	updateBlockAttributes = jest.fn(),
	lockPostSaving = jest.fn(),
	unlockPostSaving = jest.fn(),
} = {} ) => ( {
	stores: {
		'core/block-editor': {
			getBlocks: () => blocks,
			getBlock: ( id ) => blocks.find( ( b ) => b.clientId === id ) || null,
			getBlockParents: () => [],
			getSettings: () => ( {} ),
			wasBlockJustInserted: () => false,
		},
		'core/editor': {
			getCurrentPostType: () => postType,
			getCurrentPostId: () => postId,
			getEditedPostAttribute: ( key ) => ( key === 'meta' ? meta : undefined ),
		},
	},
	dispatchers: {
		'core/editor': {
			editPost,
			lockPostSaving,
			unlockPostSaving,
		},
		'core/block-editor': {
			updateBlockAttributes,
		},
	},
} );

module.exports = {
	resetBlockCounter,
	makeFieldBlock,
	makePageBlock,
	makeFormBlock,
	makeActionEnvelope,
	makeEditorDataStore,
};
