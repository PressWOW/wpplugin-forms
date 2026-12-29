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
