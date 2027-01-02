/**
 * Fast REST seeders and Gutenberg block markup builders for E2E specs.
 *
 * @package PressWOW\Forms\Tests
 */

const normalizeBlockName = ( blockType ) =>
	blockType.includes( '/' ) ? blockType : `pwforms/${ blockType }`;

const serializeAttrs = ( attrs ) =>
	attrs && Object.keys( attrs ).length ? ` ${ JSON.stringify( attrs ) }` : '';

const uuid = ( suffix ) =>
	`00000000-0000-4000-8000-${ String( suffix ).padStart( 12, '0' ) }`;

const validationRule = ( id, type, parameters = {}, message = '' ) => ( {
	id,
	type,
	parameters,
	messageMode: message ? 'custom' : 'default',
	message,
} );

const emailAction = (
	settings = {},
	{ id = uuid( 100 ), requirement = '' } = {}
) => ( {
	id,
	type: 'email',
	requirement,
	settings: {
		to: 'editor@example.org',
		subject: 'New submission',
		fromName: '',
		replyToField: '',
		additionalContent: '',
		...settings,
	},
} );

const emailActionSucceeded = ( submission ) =>
	Array.isArray( submission?.meta?._pwforms_action_results ) &&
	submission.meta._pwforms_action_results.some(
		( result ) => result?.type === 'email' && result?.success === true
	);

const fieldMarkup = ( blockType, attrs = {} ) =>
	`<!-- wp:${ normalizeBlockName( blockType ) }${ serializeAttrs( attrs ) } /-->`;

const buttonsMarkup = (
	items = [ { text: 'Submit', action: 'submit' } ],
	attrs = {}
) => {
	const inner = items
		.map( ( item ) => `<!-- wp:pwforms/button${ serializeAttrs( item ) } /-->` )
		.join( '' );
	return `<!-- wp:pwforms/buttons${ serializeAttrs( attrs ) } -->${ inner }<!-- /wp:pwforms/buttons -->`;
};

const pageMarkup = ( innerBlocks, attrs = {} ) => {
	const body = Array.isArray( innerBlocks )
		? innerBlocks.join( '' )
		: innerBlocks;
	return `<!-- wp:pwforms/page${ serializeAttrs( attrs ) } -->${ body }<!-- /wp:pwforms/page -->`;
};

const formColumnsMarkup = ( columns, attrs = {} ) => {
	const mergedAttrs = {
		pwformsRole: 'form-columns',
		pwformsLabelPosition: 'inherit',
		...attrs,
		className: [ 'pwforms-form-columns', attrs.className ].filter( Boolean ).join( ' ' ),
	};
	const outerClasses = [ 'wp-block-columns', mergedAttrs.isStackedOnMobile === false && 'is-not-stacked-on-mobile', mergedAttrs.className ]
		.filter( Boolean )
		.join( ' ' );
	const inner = columns
		.map( ( { attrs: colAttrs = {}, blocks = '' } ) => {
			const content = Array.isArray( blocks ) ? blocks.join( '' ) : blocks;
			const classes = [ 'wp-block-column', colAttrs.className ].filter( Boolean ).join( ' ' );
			const style = colAttrs.width ? ` style="flex-basis:${ colAttrs.width }"` : '';
			return `<!-- wp:column${ serializeAttrs( colAttrs ) } --><div class="${ classes }"${ style }>${ content }</div><!-- /wp:column -->`;
		} )
		.join( '' );
	return `<!-- wp:columns${ serializeAttrs( mergedAttrs ) } --><div class="${ outerClasses }">${ inner }</div><!-- /wp:columns -->`;
};

const embedMarkup = ( formId, attrs = {} ) =>
	`<!-- wp:pwforms/form ${ JSON.stringify( { formId, ...attrs } ) } /-->`;

async function seedForm(
	requestUtils,
	{ title = 'Test Form', content = '', status = 'publish', meta = null } = {}
) {
	let form = await requestUtils.createRecord( 'pwforms_form', {
		status,
		title,
		content,
	} );
	if ( meta && Object.keys( meta ).length ) {
		form = await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/pwforms_form/${ form.id }`,
			data: { meta },
		} );
	}
	return form;
}

async function seedLandingPage(
	requestUtils,
	{
		title = 'Test Landing',
		content = '',
		status = 'publish',
		formId = null,
		embedAttrs = {},
	} = {}
) {
	const resolvedContent =
		content || ( formId ? embedMarkup( formId, embedAttrs ) : '' );
	return requestUtils.createPage( {
		status,
		title,
		content: resolvedContent,
	} );
}

async function seedFormAndPage(
	requestUtils,
	{
		title = 'Test Form',
		content = '',
		status = 'publish',
		meta = null,
		embedAttrs = {},
		embedCount = 1,
		pageTitle = null,
		pageContent = null,
	} = {}
) {
	const form = await seedForm( requestUtils, { title, content, status, meta } );
	const resolvedPageContent =
		pageContent ??
		Array.from( { length: embedCount }, () =>
			embedMarkup( form.id, embedAttrs )
		).join( '' );
	const landing = await seedLandingPage( requestUtils, {
		title: pageTitle || `${ title } Landing`,
		content: resolvedPageContent,
	} );
	return { form, landing };
}

async function getSubmissions( requestUtils, params = {} ) {
	return requestUtils.rest( {
		path: '/wp/v2/pwforms_submission',
		params: {
			context: 'edit',
			per_page: 100,
			status: 'publish,draft,private,trash',
			...params,
		},
	} );
}

async function getCaptures( requestUtils ) {
	return requestUtils.rest( { path: '/pwforms-test/v1/captures' } );
}

async function clearCaptures( requestUtils ) {
	return requestUtils.rest( {
		method: 'DELETE',
		path: '/pwforms-test/v1/captures',
	} );
}

async function getUsers( requestUtils, params = {} ) {
	return requestUtils.rest( {
		path: '/wp/v2/users',
		params: { context: 'edit', per_page: 100, ...params },
	} );
}

async function createUser( requestUtils, data ) {
	return requestUtils.rest( {
		method: 'POST',
		path: '/wp/v2/users',
		data,
	} );
}

async function resetTestState( requestUtils, data = {} ) {
	return requestUtils.rest( {
		method: 'POST',
		path: '/pwforms-test/v1/reset',
		data,
	} );
}

async function setRawFormContent( requestUtils, formId, content ) {
	return requestUtils.rest( {
		method: 'POST',
		path: `/pwforms-test/v1/raw-form-content/${ formId }`,
		data: { content },
	} );
}

async function setRawPostContent( requestUtils, postId, content ) {
	return requestUtils.rest( {
		method: 'POST',
		path: `/pwforms-test/v1/raw-post-content/${ postId }`,
		data: { content },
	} );
}

async function setRawActions( requestUtils, formId, actions ) {
	return requestUtils.rest( {
		method: 'POST',
		path: `/pwforms-test/v1/raw-actions/${ formId }`,
		data: { actions },
	} );
}

module.exports = {
	buttonsMarkup,
	clearCaptures,
	createUser,
	emailAction,
	emailActionSucceeded,
	embedMarkup,
	fieldMarkup,
	formColumnsMarkup,
	getCaptures,
	getSubmissions,
	getUsers,
	pageMarkup,
	resetTestState,
	seedForm,
	seedFormAndPage,
	seedLandingPage,
	setRawActions,
	setRawFormContent,
	setRawPostContent,
	uuid,
	validationRule,
};
