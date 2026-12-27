/**
 * Return the signed render-generation authority emitted by the server.
 *
 * Empty tokens are omitted so old or malformed cached markup reaches the
 * endpoint as a missing token and receives the same recoverable 409 contract.
 *
 * @param {HTMLFormElement} form Form instance.
 * @return {Object} REST transport fragment.
 */
export const renderGeneration = ( form ) => {
	const token = form.dataset.pwformsGenerationToken || '';
	return token === '' ? {} : { generation_token: token };
};
