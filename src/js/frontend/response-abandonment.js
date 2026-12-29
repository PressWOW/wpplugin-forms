import { getMessageText, getTokenHeader, RESPONSES_PATH } from './config';
import { request } from './transport';

export const abandonResponseDraft = async ( { responseId, token } ) => {
	if ( ! responseId && ! token ) {
		return false;
	}
	if ( ! responseId || ! token ) {
		throw new Error( getMessageText( 'abandonDraftError' ) );
	}
	await request( {
		path: `${ RESPONSES_PATH }/${ responseId }`,
		method: 'DELETE',
		headers: { [ getTokenHeader() ]: token },
	} );
	return true;
};
