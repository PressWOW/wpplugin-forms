const SCRIPT_MODULE_DATA_ID = 'wp-script-module-data-pwforms-frontend';

const setFrontendConfig = ( config ) => {
	const existing = document.getElementById( SCRIPT_MODULE_DATA_ID );
	if ( existing ) {
		existing.remove();
	}
	if ( config ) {
		const script = document.createElement( 'script' );
		script.type = 'application/json';
		script.id = SCRIPT_MODULE_DATA_ID;
		script.textContent = JSON.stringify( config );
		document.body.appendChild( script );
	}
};

const buildForm = ( html, config = null ) => {
	document.body.innerHTML = html;
	if ( config ) {
		setFrontendConfig( config );
	}
	return document.querySelector( 'form.pwforms-form' ) || document.querySelector( 'form' );
};

const mockFetchResponse = ( body = { success: true }, { ok = true, status = 200 } = {} ) =>
	Promise.resolve( {
		ok,
		status,
		json: async () => body,
		text: async () => ( body === undefined || body === null ? '' : JSON.stringify( body ) ),
	} );

const mockFetchError = ( body = { message: 'Error' }, status = 400 ) =>
	mockFetchResponse( body, { ok: false, status } );

const mockFetchNoContent = () =>
	Promise.resolve( { ok: true, status: 204, text: async () => '' } );

const installFetchMock = ( handler ) => {
	const fn = jest.fn(
		handler || ( () => mockFetchResponse( { success: true, confirmation: { redirect_url: '' } } ) )
	);
	globalThis.fetch = fn;
	global.fetch = fn;
	window.fetch = fn;
	return fn;
};

const parseFetchCall = ( fetchMock, index = 0 ) => {
	const calls = fetchMock.mock.calls;
	const resolvedIndex = index < 0 ? calls.length + index : index;
	const [ url, init = {} ] = calls[ resolvedIndex ] || [];
	return {
		url,
		path: String( url || '' )
			.replace( /^https?:\/\/[^/]+/, '' )
			.replace( /^\/wp-json/, '' ),
		method: init.method || 'GET',
		headers: init.headers || {},
		credentials: init.credentials,
		data: init.body ? JSON.parse( init.body ) : undefined,
	};
};

const dispatchInput = ( input, value ) => {
	if ( value !== undefined ) {
		input.value = value;
	}
	input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
};

const submitForm = async ( form ) => {
	const event = new Event( 'submit', { bubbles: true, cancelable: true } );
	form.dispatchEvent( event );
	await Promise.resolve();
	await Promise.resolve();
	return event;
};

const flushFrontend = async ( turns = 12 ) => {
	for ( let i = 0; i < turns; i += 1 ) {
		await Promise.resolve();
	}
};

module.exports = {
	setFrontendConfig,
	buildForm,
	mockFetchResponse,
	mockFetchError,
	mockFetchNoContent,
	installFetchMock,
	parseFetchCall,
	dispatchInput,
	submitForm,
	flushFrontend,
};
