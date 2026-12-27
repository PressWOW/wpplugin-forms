/**
 * Form-owned state for the `pwforms/form` embed block.
 *
 * Override values are meaningful only for the form that supplied their field
 * descriptors and defaults. Selecting another form therefore establishes a
 * new resource boundary and must replace the identity and every form-owned
 * override in one block-editor update.
 *
 * @package
 */

/**
 * Build the complete attribute patch for a newly selected form.
 *
 * Clearing both the flags and their dormant values prevents a stale action
 * field mapping or redirect from being resurrected by a later editor change.
 *
 * @param {number|string} nextFormId Newly selected form ID.
 * @return {Object} Atomic block attribute patch.
 */
export const attributesForSelectedForm = ( nextFormId ) => ( {
	formId: parseInt( nextFormId, 10 ) || 0,
	overrideLabelPosition: false,
	labelPosition: 'left',
	overrideRedirect: false,
	redirectUrl: '',
	overrideActions: false,
	actions: [],
} );
