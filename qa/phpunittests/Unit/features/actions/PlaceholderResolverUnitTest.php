<?php
/**
 * Placeholder_Resolver unit tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Placeholder_Resolver;

final class PlaceholderResolverUnitTest extends TestCase {

	/**
	 * @var array<string, mixed>
	 */
	private array $payload;

	/**
	 * @var array<string, string>
	 */
	private array $labels;

	protected function setUp(): void {
		parent::setUp();

		$this->payload = array(
			'full-name' => 'Ada Lovelace',
			'email'     => 'ada@example.org',
			'topics'    => array( 'alpha', 'beta' ),
		);
		$this->labels  = array(
			'full-name' => 'Full Name',
			'email'     => 'Email',
			'topics'    => 'Topics',
		);
	}

	public function test_resolves_by_label_primary(): void {
		$this->assertSame(
			'Ada Lovelace',
			Placeholder_Resolver::resolve( '%Full Name%', $this->payload, $this->labels, false )
		);
	}

	public function test_resolves_by_field_key_fallback(): void {
		$this->assertSame(
			'ada@example.org',
			Placeholder_Resolver::resolve( '%email%', $this->payload, $this->labels, false )
		);
		// The derived key works even though the label is "Full Name".
		$this->assertSame(
			'Ada Lovelace',
			Placeholder_Resolver::resolve( '%full-name%', $this->payload, $this->labels, false )
		);
	}

	public function test_token_is_case_and_whitespace_insensitive(): void {
		foreach ( array( '%Email%', '%email%', '% EMAIL %', '%  Email  %' ) as $token ) {
			$this->assertSame(
				'ada@example.org',
				Placeholder_Resolver::resolve( $token, $this->payload, $this->labels, false ),
				"Token $token should resolve"
			);
		}
	}

	public function test_unknown_token_resolves_to_empty_not_literal(): void {
		$this->assertSame(
			'',
			Placeholder_Resolver::resolve( '%Nope%', $this->payload, $this->labels, false )
		);
		// In a larger string the literal token must never leak.
		$this->assertSame(
			'before-after',
			Placeholder_Resolver::resolve( 'before-%Nope%after', $this->payload, $this->labels, false )
		);
	}

	public function test_array_value_joins_with_comma_space(): void {
		$this->assertSame(
			'alpha, beta',
			Placeholder_Resolver::resolve( '%Topics%', $this->payload, $this->labels, false )
		);
	}

	public function test_url_encode_rawurlencodes_values(): void {
		$payload = array( 'email' => 'a b+c@example.org' );
		$labels  = array( 'email' => 'Email' );

		$this->assertSame(
			'a%20b%2Bc%40example.org',
			Placeholder_Resolver::resolve( '%Email%', $payload, $labels, true )
		);
	}

	public function test_url_encode_array_value(): void {
		$this->assertSame(
			'alpha%2C%20beta',
			Placeholder_Resolver::resolve( '%Topics%', $this->payload, $this->labels, true )
		);
	}

	public function test_multiple_tokens_in_one_string(): void {
		$this->assertSame(
			'https://hook?name=Ada%20Lovelace&mail=ada%40example.org&x=',
			Placeholder_Resolver::resolve(
				'https://hook?name=%Full Name%&mail=%Email%&x=%Unknown%',
				$this->payload,
				$this->labels,
				true
			)
		);
	}

	public function test_blank_label_field_still_resolves_by_key(): void {
		$payload = array( 'k' => 'v' );
		$labels  = array( 'k' => '' );

		// A blank label must not register an empty identifier, but the derived
		// key still resolves the value.
		$this->assertSame( 'v', Placeholder_Resolver::resolve( '%k%', $payload, $labels, false ) );
		// A whitespace-only token (empty identifier) matches nothing.
		$this->assertSame( '', Placeholder_Resolver::resolve( '% %', $payload, $labels, false ) );
	}
}
