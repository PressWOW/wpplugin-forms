/**
 * Action control visibility predicate.
 *
 * @package
 */

export const isActionControlVisible = ( control, settings ) => {
	const condition = control?.visibleWhen;
	if ( ! condition ) {
		return true;
	}
	const matches = settings?.[ condition.key ] === condition.value;
	return condition.operator === '!=' ? ! matches : matches;
};
