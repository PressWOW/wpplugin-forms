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
