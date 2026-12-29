/**
 * Frontend Script Module configuration and localized copy.
 *
 * @package
 */

export const SCRIPT_MODULE_DATA_ID = 'wp-script-module-data-pwforms-frontend';
export const REST_PATH = '/pwforms/v1/submissions';
export const RESPONSES_PATH = '/pwforms/v1/responses';
export const DEFAULT_TOKEN_HEADER = 'X-PWForms-Token';

const DEFAULT_I18N = Object.freeze( {
	stepOf: 'Step %1$d of %2$d',
	submitSuccess: 'Thanks. Your submission was sent.',
	validationSummary: 'Please correct the highlighted fields.',
	submitError: 'The form could not be submitted.',
	confirmReset: 'Are you sure you want to empty all fields?',
	abandonDraftError:
		'The saved draft could not be erased. Your form has not been reset.',
	invalidRule: 'This validation rule is invalid.',
} );

let cachedNode = null;
let cachedText = null;
let cachedData = null;

const readModuleData = () => {
	const node =
		typeof document !== 'undefined'
			? document.getElementById( SCRIPT_MODULE_DATA_ID )
			: null;
	const text = node?.textContent || '';
	if ( ! text ) {
		return null;
	}
	if ( node === cachedNode && text === cachedText ) {
		return cachedData;
	}
	cachedNode = node;
	cachedText = text;
	try {
		const parsed = JSON.parse( text );
		cachedData =
			parsed && typeof parsed === 'object' && ! Array.isArray( parsed )
				? parsed
				: null;
	} catch {
		cachedData = null;
	}
	return cachedData;
};

export const getFrontendConfig = () => {
	const source = readModuleData() || {};
	return {
		restUrl: typeof source.restUrl === 'string' ? source.restUrl : '',
		nonce: typeof source.nonce === 'string' ? source.nonce : '',
		tokenHeader:
			typeof source.tokenHeader === 'string' && source.tokenHeader
				? source.tokenHeader
				: DEFAULT_TOKEN_HEADER,
		i18n: {
			...DEFAULT_I18N,
			...( source.i18n && typeof source.i18n === 'object'
				? source.i18n
				: {} ),
		},
	};
};

export const getTokenHeader = () => getFrontendConfig().tokenHeader;

export const getMessageText = ( key ) =>
	getFrontendConfig().i18n[ key ] || DEFAULT_I18N[ key ] || '';
