/**
 * Shared Playwright fixture with single-request reset and runtime health guards.
 *
 * @package PressWOW\Forms\Tests
 */

const {
	test: baseTest,
	expect,
} = require( '@wordpress/e2e-test-utils-playwright' );

const ASSET_PATH_PATTERN =
	/\/(?:wp-content\/plugins\/presswow-forms|wp-includes)\//;

function attachHealthGuards( page, { allowResponse } = {} ) {
	const pageErrors = [];
	const failedRequests = [];
	const badResponses = [];
	const predicates = allowResponse ? [ allowResponse ] : [];

	const isAllowed = ( entry ) =>
		predicates.some( ( predicate ) => {
			try {
				return Boolean( predicate( entry ) );
			} catch {
				return false;
			}
		} );

	const onPageError = ( error ) => {
		pageErrors.push( error?.stack || error?.message || String( error ) );
	};

	const onRequestFailed = ( request ) => {
		const errorText = request.failure()?.errorText || '';
		if ( errorText === 'net::ERR_ABORTED' ) {
			return;
		}
		const url = request.url();
		if (
			! ASSET_PATH_PATTERN.test( url ) &&
			! url.includes( '/wp-json/' )
		) {
			return;
		}
		if ( isAllowed( request ) ) {
			return;
		}
		failedRequests.push(
			`${ request.method() } ${ url } (${ errorText || 'requestfailed' })`
		);
	};

	const onResponse = ( response ) => {
		const status = response.status();
		if ( status < 400 ) {
			return;
		}
		const url = response.url();
		const isTrackedAsset = ASSET_PATH_PATTERN.test( url );
		const isServerError = status >= 500;
		if ( ! isTrackedAsset && ! isServerError ) {
			return;
		}
		if ( isAllowed( response ) ) {
			return;
		}
		badResponses.push(
			`${ status } ${ response.request().method() } ${ url }`
		);
	};

	page.on( 'pageerror', onPageError );
	page.on( 'requestfailed', onRequestFailed );
	page.on( 'response', onResponse );

	return {
		allow( predicate ) {
			predicates.push( predicate );
		},
		detach() {
			page.off( 'pageerror', onPageError );
			page.off( 'requestfailed', onRequestFailed );
			page.off( 'response', onResponse );
		},
		assertHealthy() {
			const issues = [];
			if ( pageErrors.length ) {
				issues.push( `Uncaught pageerror(s):\n${ pageErrors.join( '\n' ) }` );
			}
			if ( failedRequests.length ) {
				issues.push(
					`Failed request(s):\n${ failedRequests.join( '\n' ) }`
				);
			}
			if ( badResponses.length ) {
				issues.push(
					`Unexpected error response(s):\n${ badResponses.join( '\n' ) }`
				);
			}
			expect( issues, issues.join( '\n\n' ) ).toEqual( [] );
		},
	};
}

async function withAnonymousPage(
	browser,
	fn,
	{ allowResponse, contextOptions = {} } = {}
) {
	const context = await browser.newContext( {
		storageState: { cookies: [], origins: [] },
		...contextOptions,
	} );
	const anonPage = await context.newPage();
	const guard = attachHealthGuards( anonPage, { allowResponse } );
	try {
		const result = await fn( anonPage, context, guard );
		guard.assertHealthy();
		return result;
	} finally {
		guard.detach();
		await context.close();
	}
}

const test = baseTest.extend( {
	_pwformsReset: [
		async ( { requestUtils }, use ) => {
			await requestUtils.rest( {
				method: 'POST',
				path: '/pwforms-test/v1/reset',
			} );
			await use();
		},
		{ auto: true },
	],

	allowFailedResponses: async ( {}, use ) => {
		const predicates = [];
		const allow = ( predicate ) => {
			predicates.push( predicate );
		};
		allow._predicates = predicates;
		await use( allow );
	},

	_pwformsHealthGuard: [
		async ( { page, allowFailedResponses }, use, testInfo ) => {
			const guard = attachHealthGuards( page, {
				allowResponse: ( entry ) =>
					allowFailedResponses._predicates.some( ( fn ) =>
						fn( entry )
					),
			} );
			await use();
			guard.detach();
			if ( testInfo.status === testInfo.expectedStatus ) {
				guard.assertHealthy();
			}
		},
		{ auto: true },
	],
} );

module.exports = {
	attachHealthGuards,
	expect,
	test,
	withAnonymousPage,
};
