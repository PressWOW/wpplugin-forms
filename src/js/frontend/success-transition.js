/**
 * Run a successful form transition without allowing optional UI work to strand
 * the form in its pending state.
 *
 * Each transition step is isolated deliberately. Reset, announcement, and
 * focus are browser/UI effects; one failing effect must not prevent the other
 * effects or the terminal pending-state release.
 *
 * @param {Object}                          options                Transition effects.
 * @param {(...args: unknown[]) => unknown} options.releasePending Required terminal-state release.
 * @param {(...args: unknown[]) => unknown} [options.reset]        Reset submitted values/state.
 * @param {(...args: unknown[]) => unknown} [options.announce]     Expose the success status.
 * @param {(...args: unknown[]) => unknown} [options.focus]        Move focus to the success target.
 * @return {{ errors: Error[] }} Effect errors retained for diagnostics.
 */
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
