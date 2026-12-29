/**
 * Persistence and Gutenberg save-lock seams for validation rules.
 *
 * @package
 */

import { useSelect } from '@wordpress/data';
import { registerPlugin } from '@wordpress/plugins';
import { usePostSavingLock } from '../save-lock';
import { hasInvalidEditorValidation } from './validation-diagnostics';
import { ruleDefs } from './validation-model';

export const VALIDATION_SAVE_LOCK = 'pwforms-validation-rules';

export const ValidationSavingLock = () => {
	const invalid = useSelect(
		( select ) =>
			hasInvalidEditorValidation(
				select( 'core/block-editor' ).getBlocks() || [],
				ruleDefs()
			),
		[]
	);
	usePostSavingLock( VALIDATION_SAVE_LOCK, invalid, { autosave: false } );
	return null;
};

registerPlugin( 'pwforms-validation-saving-lock', {
	render: ValidationSavingLock,
} );
