const readRenderedGenerationAuthority = async ( page, formLocator = null ) => {
	const form = formLocator || page.locator( '[data-pwforms-form]' ).first();
	await form.waitFor( { state: 'attached' } );

	const authority = await form.evaluate( ( element ) => {
		const rendered = {
			generation_token:
				element.dataset.pwformsGenerationToken || '',
		};
		const sourceId = Number.parseInt(
			element.dataset.pwformsSourceId || '0',
			10
		);
		const embedId = element.dataset.pwformsEmbedId || '';

		if ( sourceId > 0 ) {
			rendered.source_id = sourceId;
		}
		if ( embedId !== '' ) {
			rendered.embed_id = embedId;
		}

		return rendered;
	} );

	if ( authority.generation_token === '' ) {
		throw new Error( 'Rendered form has no generation authority.' );
	}

	return authority;
};

module.exports = { readRenderedGenerationAuthority };
