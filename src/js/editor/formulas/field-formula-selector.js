/**
 * Stable selector projection for formula-capable field settings.
 *
 * @package
 */

import { createProjectedEditorBlocksSelector } from '../selector-stability';
import {
	fieldChoicesBeforeIndex,
	fieldFormulaDiagnostics,
	orderedFieldDescriptors,
} from './field-formulas';

/**
 * Create a stable formula context for one field and authored source value.
 *
 * @param {string}  clientId Current field client ID.
 * @param {unknown} source   Authored default value.
 * @return {(...args: unknown[]) => unknown} Stable Gutenberg selector.
 */
export const createFieldFormulaContextSelector = ( clientId, source = '' ) =>
	createProjectedEditorBlocksSelector( ( blocks ) => {
		const descriptors = orderedFieldDescriptors( blocks );
		const currentIndex = descriptors.findIndex(
			( field ) => field.clientId === clientId
		);

		return {
			choices:
				currentIndex < 0
					? []
					: fieldChoicesBeforeIndex( descriptors, currentIndex ),
			diagnostics: fieldFormulaDiagnostics(
				String( source ?? '' ),
				descriptors,
				clientId
			),
		};
	} );
