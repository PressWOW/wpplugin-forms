<?php
/**
 * Proxy-aware client IP integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Services\Client_IP;

final class ClientIpIntegrationTest extends WP_UnitTestCase {

	/** @var array<string, mixed> */
	private array $original_server = array();

	public function set_up(): void {
		parent::set_up();
		$this->original_server = $_SERVER;
		$this->clear_headers();
	}

	public function tear_down(): void {
		$_SERVER = $this->original_server;
		parent::tear_down();
	}

	public function test_cloudflare_header_has_first_precedence(): void {
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '203.0.113.71';
		$_SERVER['HTTP_X_FORWARDED_FOR']  = '203.0.113.72, 198.51.100.8';
		$_SERVER['HTTP_X_REAL_IP']        = '203.0.113.73';
		$_SERVER['REMOTE_ADDR']           = '198.51.100.20';

		$this->assertSame( '203.0.113.71', ( new Client_IP() )->get() );
	}

	public function test_forwarded_for_uses_first_valid_address(): void {
		$_SERVER['HTTP_X_FORWARDED_FOR'] = 'invalid, 203.0.113.72, 198.51.100.8';
		$_SERVER['HTTP_X_REAL_IP']       = '203.0.113.73';
		$_SERVER['REMOTE_ADDR']          = '198.51.100.20';

		$this->assertSame( '203.0.113.72', ( new Client_IP() )->get() );
	}

	public function test_invalid_headers_fall_through_in_order(): void {
		$_SERVER['HTTP_CF_CONNECTING_IP'] = 'invalid';
		$_SERVER['HTTP_X_FORWARDED_FOR']  = 'also-invalid';
		$_SERVER['HTTP_X_REAL_IP']        = '2001:db8::73';
		$_SERVER['REMOTE_ADDR']           = '198.51.100.20';

		$this->assertSame( '2001:db8::73', ( new Client_IP() )->get() );

		$_SERVER['HTTP_X_REAL_IP'] = 'invalid';
		$this->assertSame( '198.51.100.20', ( new Client_IP() )->get() );
	}

	public function test_empty_or_nonscalar_server_values_are_ignored(): void {
		$_SERVER['HTTP_CF_CONNECTING_IP'] = array( '203.0.113.71' );
		$_SERVER['HTTP_X_REAL_IP']        = '';

		$this->assertSame( '', ( new Client_IP() )->get() );
	}

	private function clear_headers(): void {
		foreach ( array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'REMOTE_ADDR' ) as $header ) {
			unset( $_SERVER[ $header ] );
		}
	}
}
