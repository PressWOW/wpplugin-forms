/**
 * Form-owned state reset for the `pwforms/form` embed block.
 *
 * @package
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
