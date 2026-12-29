export const completeSuccessTransition = ( {
	releasePending,
	reset = null,
	announce = null,
	focus = null,
} ) => {
	const errors = [];
	const attempt = ( effect ) => {
		if ( typeof effect !== 'function' ) {
			return;
		}
		try {
			effect();
		} catch ( error ) {
			errors.push( error );
		}
	};

	try {
		attempt( reset );
		attempt( announce );
		attempt( focus );
	} finally {
		attempt( releasePending );
	}
	return { errors };
};
