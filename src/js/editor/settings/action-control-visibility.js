/**
 * Whether a normalized action control is active for the current settings.
 *
 * @param {Object} control  Localized control definition.
 * @param {Object} settings Effective action settings.
 * @return {boolean} True when the control participates in editing and compile-time checks.
 */
export const isActionControlVisible = ( control, settings ) => {
	const condition = control?.visibleWhen;
	if ( ! condition ) {
		return true;
	}

	const matches = settings?.[ condition.key ] === condition.value;
	return condition.operator === '!=' ? ! matches : matches;
};
