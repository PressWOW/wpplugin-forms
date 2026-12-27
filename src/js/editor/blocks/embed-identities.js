/**
 * Immutable identity reconciliation for reusable-form embeds.
 *
 * @package
 */

import { createUuid } from '../../shared/uuid';

export const FORM_EMBED_BLOCK = 'pwforms/form';

const UUID_PATTERN =
	/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;

/**
 * Return whether a value is a canonical UUID v4 identity.
 *
 * @param {unknown} value Candidate identity.
 * @return {boolean} Whether the identity is valid.
 */
export const isEmbedId = ( value ) =>
	typeof value === 'string' && UUID_PATTERN.test( value );

/**
 * Flatten every embed in document order, including nested placements.
 *
 * @param {Array<Object>} blocks Complete block tree.
 * @return {Array<Object>} Embed blocks.
 */
export const flattenFormEmbeds = ( blocks ) => {
	const embeds = [];
	const walk = ( list ) => {
		( Array.isArray( list ) ? list : [] ).forEach( ( block ) => {
			if ( ! block || typeof block !== 'object' ) {
				return;
			}
			if ( block.name === FORM_EMBED_BLOCK && block.clientId ) {
				embeds.push( block );
			}
			walk( block.innerBlocks );
		} );
	};
	walk( blocks );
	return embeds;
};

const nextUniqueId = ( used, idFactory ) => {
	for ( let attempt = 0; attempt < 100; attempt++ ) {
		const candidate = String( idFactory() || '' ).toLowerCase();
		if ( isEmbedId( candidate ) && ! used.has( candidate ) ) {
			used.add( candidate );
			return candidate;
		}
	}
	throw new Error( 'Unable to allocate a unique form embed identity.' );
};

const rewriteActionReferences = ( value, actionIds ) => {
	if ( Array.isArray( value ) ) {
		return value.map( ( item ) =>
			rewriteActionReferences( item, actionIds )
		);
	}
	if ( ! value || typeof value !== 'object' ) {
		return value;
	}
	return Object.fromEntries(
		Object.entries( value ).map( ( [ key, item ] ) => [
			key,
			key === 'actionId' && actionIds.has( item )
				? actionIds.get( item )
				: rewriteActionReferences( item, actionIds ),
		] )
	);
};

const copiedActionPatch = ( block, previousByClientId, idFactory ) => {
	if ( previousByClientId.has( block.clientId ) ) {
		return {};
	}
	const actions = Array.isArray( block.attributes?.actions )
		? block.attributes.actions
		: [];
	if ( ! actions.length ) {
		return {};
	}
	const used = new Set();
	const actionIds = new Map();
	actions.forEach( ( action ) => {
		const priorId = typeof action?.id === 'string' ? action.id : '';
		actionIds.set( priorId, nextUniqueId( used, idFactory ) );
	} );
	return {
		actions: actions.map( ( action ) => ( {
			...rewriteActionReferences( action, actionIds ),
			id: actionIds.get( action?.id ),
		} ) ),
	};
};

/**
 * Reconcile legacy and copied embed identities as one ordered patch set.
 *
 * A Gutenberg copy keeps attributes but receives a new client ID. When the old
 * client still owns the copied UUID, it remains authoritative and every new
 * copy receives a fresh identity. Legacy/malformed identities are migrated on
 * the next explicit editor save. Callers apply the returned patches through one
 * unique-by-block update action so Undo/Redo cannot expose partial identity.
 *
 * @param {Array<Object>}                   blocks         Current complete block tree.
 * @param {Array<Object>}                   previousBlocks Previous complete block tree.
 * @param {(...args: unknown[]) => unknown} idFactory      UUID source.
 * @return {Array<{clientId: string, attributes: {embedId: string}}>} Patches.
 */
export const reconcileEmbedIdentities = (
	blocks,
	previousBlocks = [],
	idFactory = createUuid
) => {
	const current = flattenFormEmbeds( blocks );
	const previous = flattenFormEmbeds( previousBlocks );
	const previousByClientId = new Map(
		previous.map( ( block ) => [ block.clientId, block ] )
	);
	const previousOwnerById = new Map();
	previous.forEach( ( block ) => {
		const id = block.attributes?.embedId;
		if ( isEmbedId( id ) && ! previousOwnerById.has( id.toLowerCase() ) ) {
			previousOwnerById.set( id.toLowerCase(), block.clientId );
		}
	} );
	const stableOwnerById = new Map();

	current.forEach( ( block ) => {
		const id = block.attributes?.embedId;
		const prior = previousByClientId.get( block.clientId );
		if (
			isEmbedId( id ) &&
			prior?.attributes?.embedId?.toLowerCase() === id.toLowerCase() &&
			previousOwnerById.get( id.toLowerCase() ) === block.clientId &&
			! stableOwnerById.has( id.toLowerCase() )
		) {
			stableOwnerById.set( id.toLowerCase(), block.clientId );
		}
	} );

	const used = new Set();
	const patches = [];
	current.forEach( ( block ) => {
		const rawId = block.attributes?.embedId;
		const id = isEmbedId( rawId ) ? rawId.toLowerCase() : '';
		const stableOwner = id ? stableOwnerById.get( id ) : undefined;
		const mayKeep =
			id &&
			! used.has( id ) &&
			( ! stableOwner || stableOwner === block.clientId );

		if ( mayKeep ) {
			used.add( id );
			const actionPatch = copiedActionPatch(
				block,
				previousByClientId,
				idFactory
			);
			if ( rawId !== id || Object.keys( actionPatch ).length ) {
				patches.push( {
					clientId: block.clientId,
					attributes: { embedId: id, ...actionPatch },
				} );
			}
			return;
		}

		const embedId = nextUniqueId( used, idFactory );
		patches.push( {
			clientId: block.clientId,
			attributes: {
				embedId,
				...copiedActionPatch( block, previousByClientId, idFactory ),
			},
		} );
	} );

	return patches;
};

/**
 * Shape an ordered patch set for Gutenberg's one-call unique-by-block action.
 *
 * @param {Array<Object>}                   blocks         Current complete block tree.
 * @param {Array<Object>}                   previousBlocks Previous complete block tree.
 * @param {(...args: unknown[]) => unknown} idFactory      UUID source.
 * @return {{clientIds: Array<string>, attributes: Object}} Transaction.
 */
export const embedIdentityTransaction = (
	blocks,
	previousBlocks = [],
	idFactory = createUuid
) => {
	const patches = reconcileEmbedIdentities(
		blocks,
		previousBlocks,
		idFactory
	);
	return {
		clientIds: patches.map( ( patch ) => patch.clientId ),
		attributes: Object.fromEntries(
			patches.map( ( patch ) => [ patch.clientId, patch.attributes ] )
		),
	};
};
