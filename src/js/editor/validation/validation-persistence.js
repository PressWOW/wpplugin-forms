/**
 * Persistence and Gutenberg save-lock seams for validation rules.
 *
 * @package
 */

import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect } from '@wordpress/element';
import { registerPlugin } from '@wordpress/plugins';
import { hasInvalidEditorValidation } from './validation-diagnostics';

export const VALIDATION_SAVE_LOCK = 'pwforms-validation-rules';

export const ValidationSavingLock = () => {
	const invalid = useSelect(
		( select ) =>
			hasInvalidEditorValidation(
				select( 'core/block-editor' ).getBlocks() || [],
				globalThis.pwformsEditorConfig?.validationRuleDefinitions || {}
			),
		[]
	);
	const { lockPostSaving, unlockPostSaving } = useDispatch( 'core/editor' );

	useEffect( () => {
		if ( invalid ) {
			lockPostSaving?.( VALIDATION_SAVE_LOCK );
		} else {
			unlockPostSaving?.( VALIDATION_SAVE_LOCK );
		}
		return () => unlockPostSaving?.( VALIDATION_SAVE_LOCK );
	}, [ invalid, lockPostSaving, unlockPostSaving ] );
	return null;
};

registerPlugin( 'pwforms-validation-saving-lock', {
	render: ValidationSavingLock,
} );
