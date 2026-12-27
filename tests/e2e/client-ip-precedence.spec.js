/**
 * Real-request coverage for proxy-header client IP precedence.
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

async function resolveClient( request, headers ) {
	const response = await request.get( '/wp-json/pwforms-test/v1/client-ip', {
		headers,
	} );
	expect( response.ok() ).toBe( true );
	return response.json();
}

test.describe( 'proxy-first client identity', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-forms' );
	} );

	test( 'Cloudflare wins over all lower-priority sources', async ( { request } ) => {
		const result = await resolveClient( request, {
			'CF-Connecting-IP': '203.0.113.70',
			'X-Forwarded-For': '203.0.113.80, 10.0.0.8',
			'X-Real-IP': '203.0.113.90',
		} );
		expect( result.client ).toBe( '203.0.113.70' );
	} );

	test( 'forwarded-for uses the first valid address', async ( { request } ) => {
		const result = await resolveClient( request, {
			'X-PWForms-Test-Forwarded-For': 'invalid, 203.0.113.81, 10.0.0.8',
			'X-Real-IP': '203.0.113.91',
		} );
		expect( result.client ).toBe( '203.0.113.81' );
	} );

	test( 'real-ip wins over the socket peer when higher headers are absent', async ( {
		request,
	} ) => {
		const result = await resolveClient( request, {
			'X-Real-IP': '203.0.113.92',
		} );
		expect( result.client ).toBe( '203.0.113.92' );
	} );
} );
