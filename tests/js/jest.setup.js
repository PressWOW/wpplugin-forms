const crypto = require( 'crypto' );
const { unmountAll } = require( './helpers/render-react' );

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

if ( typeof globalThis.crypto === 'undefined' ) {
	globalThis.crypto = crypto.webcrypto;
} else if ( typeof globalThis.crypto.randomUUID !== 'function' ) {
	globalThis.crypto.randomUUID = () => crypto.randomUUID();
}

if ( typeof globalThis.ResizeObserver === 'undefined' ) {
	globalThis.ResizeObserver = class ResizeObserver {
		observe() {}
		unobserve() {}
		disconnect() {}
	};
}

if (
	typeof window !== 'undefined' &&
	typeof window.matchMedia !== 'function'
) {
	window.matchMedia = jest.fn( ( query ) => ( {
		matches: false,
		media: query,
		onchange: null,
		addListener: jest.fn(),
		removeListener: jest.fn(),
		addEventListener: jest.fn(),
		removeEventListener: jest.fn(),
		dispatchEvent: jest.fn(),
	} ) );
}

let initialPwformsGlobals = {};

beforeAll( () => {
	initialPwformsGlobals = {};
	if ( typeof window !== 'undefined' ) {
		for ( const key of Object.keys( window ) ) {
			if ( key.startsWith( 'pwforms' ) ) {
				initialPwformsGlobals[ key ] = window[ key ];
			}
		}
	}
} );

afterEach( () => {
	unmountAll();
	jest.clearAllMocks();
	if ( typeof document !== 'undefined' && document.body ) {
		document.body.innerHTML = '';
	}
	if ( typeof window !== 'undefined' ) {
		for ( const key of Object.keys( window ) ) {
			if ( key.startsWith( 'pwforms' ) ) {
				if ( Object.prototype.hasOwnProperty.call( initialPwformsGlobals, key ) ) {
					window[ key ] = initialPwformsGlobals[ key ];
				} else {
					delete window[ key ];
				}
			}
		}
	}
	const dataMock = require( './__mocks__/@wordpress/data' );
	if ( typeof dataMock.__reset === 'function' ) {
		dataMock.__reset();
	}
} );
