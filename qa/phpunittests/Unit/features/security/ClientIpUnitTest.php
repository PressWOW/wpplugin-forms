<?php
/**
 * Proxy-aware client IP resolver unit tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Client_IP;

final class ClientIpUnitTest extends TestCase {

	/** @var array<string, mixed> */
	private array $original_server = array();

	protected function setUp(): void {
		parent::setUp();
		$this->original_server = $_SERVER;
		foreach ( array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'REMOTE_ADDR' ) as $header ) {
			unset( $_SERVER[ $header ] );
		}
	}

	protected function tearDown(): void {
		$_SERVER = $this->original_server;
		parent::tearDown();
	}

	/**
	 * @dataProvider header_precedence_provider
	 *
	 * @param array<string, mixed> $headers  Simulated $_SERVER entries.
	 * @param string               $expected Expected resolved IP.
	 */
	public function test_header_precedence_and_validation( array $headers, string $expected ): void {
		foreach ( $headers as $key => $value ) {
			$_SERVER[ $key ] = $value;
		}

		$this->assertSame( $expected, ( new Client_IP() )->get() );
	}

	/** @return array<string, array{array<string, mixed>, string}> */
	public static function header_precedence_provider(): array {
		return array(
			'cloudflare wins over all others'    => array(
				array(
					'HTTP_CF_CONNECTING_IP' => '203.0.113.71',
					'HTTP_X_FORWARDED_FOR'  => '203.0.113.72, 198.51.100.8',
					'HTTP_X_REAL_IP'        => '203.0.113.73',
					'REMOTE_ADDR'           => '198.51.100.20',
				),
				'203.0.113.71',
			),
			'forwarded-for uses first valid IP'  => array(
				array(
					'HTTP_X_FORWARDED_FOR' => 'invalid, 203.0.113.72, 198.51.100.8',
					'HTTP_X_REAL_IP'       => '203.0.113.73',
					'REMOTE_ADDR'          => '198.51.100.20',
				),
				'203.0.113.72',
			),
			'invalid higher headers fall to IPv6 X-Real-IP' => array(
				array(
					'HTTP_CF_CONNECTING_IP' => 'invalid',
					'HTTP_X_FORWARDED_FOR'  => 'also-invalid',
					'HTTP_X_REAL_IP'        => '2001:db8::73',
					'REMOTE_ADDR'           => '198.51.100.20',
				),
				'2001:db8::73',
			),
			'all proxy headers invalid falls to REMOTE_ADDR' => array(
				array(
					'HTTP_CF_CONNECTING_IP' => 'invalid',
					'HTTP_X_FORWARDED_FOR'  => 'also-invalid',
					'HTTP_X_REAL_IP'        => 'invalid',
					'REMOTE_ADDR'           => '198.51.100.20',
				),
				'198.51.100.20',
			),
			'non-scalar and empty values ignored' => array(
				array(
					'HTTP_CF_CONNECTING_IP' => array( '203.0.113.71' ),
					'HTTP_X_REAL_IP'        => '',
				),
				'',
			),
		);
	}
}
