import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

const RESPONSES_PATH = '/pwforms/v1/responses';
const TOKEN_HEADER = 'X-PWForms-Token';

/**
 * Permanently abandon the current server draft before resetting local state.
 *
 * A missing identity is the valid pre-draft case. A partial identity is unsafe:
 * the UI must remain intact because it cannot prove that saved data was erased.
 *
 * @param {{responseId: number|null, token: string|null}} identity Draft identity.
 * @return {Promise<boolean>} Whether a server draft was abandoned.
 */
export const abandonResponseDraft = async ( { responseId, token } ) => {
	if ( ! responseId && ! token ) {
		return false;
	}

	if ( ! responseId || ! token ) {
		throw new Error(
			__(
				'The saved draft could not be erased. Your form has not been reset.',
				'presswow-forms'
			)
		);
	}

	await apiFetch( {
		path: `${ RESPONSES_PATH }/${ responseId }`,
		method: 'DELETE',
		headers: { [ TOKEN_HEADER ]: token },
	} );

	return true;
};
