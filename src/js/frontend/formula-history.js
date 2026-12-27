/**
 * Formula state pruning for authoritative multi-page routes.
 *
 * @package
 */

/**
 * Track pages abandoned through Previous until an earlier page is saved.
 *
 * Back navigation itself is DOM-only and reversible. The successful save is
 * the authority boundary which invalidates the abandoned forward pages.
 *
 * @return {Object} Per-form history pruner.
 */
export const createFormulaHistoryPruner = () => {
	const abandoned = new Set();

	return {
		abandon: ( page ) => {
			if ( Number.isInteger( page ) ) {
				abandoned.add( page );
			}
		},
		commit: () => {
			const pages = new Set( abandoned );
			abandoned.clear();
			return pages;
		},
		pending: () => new Set( abandoned ),
	};
};
