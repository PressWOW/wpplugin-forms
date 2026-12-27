/**
 * Build one atomic editor-attribute transaction for the complete form.
 *
 * @package
 */

import { canonicalPageIndexPatches } from '../page-order';
import { newFieldSemanticPurposePatches } from '../fields/semantic-purpose-initialization';
import { reconcileFieldIdentities } from './field-identities';

/**
 * Merge ordered block patches into the shape accepted by Gutenberg's
 * unique-by-block update action.
 *
 * @param {Array<{clientId: string, attributes: Object}>} patches Patches.
 * @return {{clientIds: Array<string>, attributes: Object}} Transaction.
 */
export const mergeFormDocumentPatches = ( patches ) => {
	const clientIds = [];
	const attributes = {};
	( Array.isArray( patches ) ? patches : [] ).forEach( ( patch ) => {
		if ( ! patch?.clientId || ! patch.attributes ) {
			return;
		}
		if ( ! Object.hasOwn( attributes, patch.clientId ) ) {
			clientIds.push( patch.clientId );
		}
		attributes[ patch.clientId ] = {
			...( attributes[ patch.clientId ] || {} ),
			...patch.attributes,
		};
	} );
	return { clientIds, attributes };
};

/**
 * Reconcile every derived form identity in one pure document transaction.
 *
 * @param {Array<Object>}                   blocks         Current complete block tree.
 * @param {Array<Object>}                   previousBlocks Previous complete block tree.
 * @param {(...args: unknown[]) => unknown} idFactory      UUID source.
 * @param {Object}                          definitions    Frozen validation definitions.
 * @param {boolean}                         hasEditorUndo  Whether Gutenberg has authored history.
 * @param {Set<string>|null}                knownClientIds Client IDs previously observed in this session.
 * @return {{clientIds: Array<string>, attributes: Object}} Transaction.
 */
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
