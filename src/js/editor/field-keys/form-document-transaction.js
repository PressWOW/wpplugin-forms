/**
 * Build one atomic editor-attribute transaction for the complete form.
 *
 * @package
 */

import { canonicalPageIndexPatches } from '../page-order';
import { newFieldSemanticPurposePatches } from '../fields/semantic-purpose-initialization';
import { reconcileFieldIdentities } from './field-identities';

export const mergeFormDocumentPatches = ( patches ) => {
	const clientIds = [];
	const attributes = {};
	for ( const patch of Array.isArray( patches ) ? patches : [] ) {
		if ( ! patch?.clientId || ! patch.attributes ) {
			continue;
		}
		if ( ! Object.hasOwn( attributes, patch.clientId ) ) {
			clientIds.push( patch.clientId );
		}
		attributes[ patch.clientId ] = {
			...( attributes[ patch.clientId ] || {} ),
			...patch.attributes,
		};
	}
	return { clientIds, attributes };
};

export const reconcileFormDocument = (
	blocks,
	previousBlocks = [],
	idFactory,
	definitions,
	hasEditorUndo = false,
	knownClientIds = null
) =>
	mergeFormDocumentPatches( [
		...reconcileFieldIdentities(
			blocks,
			idFactory,
			previousBlocks,
			definitions
		),
		...canonicalPageIndexPatches( blocks ),
		...newFieldSemanticPurposePatches(
			blocks,
			previousBlocks,
			hasEditorUndo,
			knownClientIds
		),
	] );
