export const renderGeneration = ( form ) => {
	const token = form.dataset.pwformsGenerationToken || '';
	return token === '' ? {} : { generation_token: token };
};
