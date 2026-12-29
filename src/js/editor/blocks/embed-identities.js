/**
 * Immutable identity reconciliation for reusable-form embeds.
 *
 * @package
 */

import { createUuid, isUuidV4 } from '../../shared/uuid';
import { isObject, walkBlocks } from '../utils';

export const FORM_EMBED_BLOCK = 'pwforms/form';
export const isEmbedId = isUuidV4;

export const flattenFormEmbeds = ( blocks ) => {
	const embeds = [];
	walkBlocks( blocks, ( block ) => {
		if ( block.name === FORM_EMBED_BLOCK && block.clientId ) {
			embeds.push( block );
		}
	} );
	return embeds;
};

const nextUniqueId = ( used, idFactory ) => {
	for ( let attempt = 0; attempt < 100; attempt += 1 ) {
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
	if ( ! isObject( value ) ) {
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
	const actions = block.attributes?.actions;
	if (
		previousByClientId.has( block.clientId ) ||
		! Array.isArray( actions ) ||
		actions.length === 0
	) {
		return {};
	}
	const used = new Set();
	const actionIds = new Map(
		actions.map( ( action ) => [
			typeof action?.id === 'string' ? action.id : '',
			nextUniqueId( used, idFactory ),
		] )
	);
	return {
		actions: actions.map( ( action ) => ( {
			...rewriteActionReferences( action, actionIds ),
			id: actionIds.get( action?.id ),
		} ) ),
	};
};

export const reconcileEmbedIdentities = (
	blocks,
	previousBlocks = [],
	idFactory = createUuid
) => {
	const current = flattenFormEmbeds( blocks );
	const previous = flattenFormEmbeds( previousBlocks );
	const previousByClientId = new Map();
	const previousOwnerById = new Map();
	for ( const block of previous ) {
		previousByClientId.set( block.clientId, block );
		const id = block.attributes?.embedId;
		if ( isEmbedId( id ) ) {
			const lower = id.toLowerCase();
			if ( ! previousOwnerById.has( lower ) ) {
				previousOwnerById.set( lower, block.clientId );
			}
		}
	}

	const stableOwnerById = new Map();
	for ( const block of current ) {
		const id = block.attributes?.embedId;
		if ( ! isEmbedId( id ) ) {
			continue;
		}
		const lower = id.toLowerCase();
		const prior = previousByClientId.get( block.clientId );
		if (
			prior?.attributes?.embedId?.toLowerCase() === lower &&
			previousOwnerById.get( lower ) === block.clientId &&
			! stableOwnerById.has( lower )
		) {
			stableOwnerById.set( lower, block.clientId );
		}
	}

	const used = new Set();
	const patches = [];
	for ( const block of current ) {
		const rawId = block.attributes?.embedId;
		const id = isEmbedId( rawId ) ? rawId.toLowerCase() : '';
		const stableOwner = id ? stableOwnerById.get( id ) : undefined;
		const mayKeep =
			id &&
			! used.has( id ) &&
			( ! stableOwner || stableOwner === block.clientId );
		let embedId;
		if ( mayKeep ) {
			used.add( id );
			embedId = id;
		} else {
			embedId = nextUniqueId( used, idFactory );
		}
		const actionPatch = copiedActionPatch(
			block,
			previousByClientId,
			idFactory
		);

		if (
			! mayKeep ||
			rawId !== embedId ||
			Object.keys( actionPatch ).length
		) {
			patches.push( {
				clientId: block.clientId,
				attributes: { embedId, ...actionPatch },
			} );
		}
	}
	return patches;
};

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
