<?php
/**
 * Exact action-settings structure tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Actions\Action_Resolver;

final class Action_Settings_Structure_Test extends TestCase {

	public function test_accepts_exact_json_safe_boundaries(): void {
		$entries = array_fill( 0, Action_Resolver::MAX_SETTING_ENTRIES, true );
		$deep    = array( 'level-1' => array( 'level-2' => array( 'level-3' => array( 'level-4' => array( 'level-5' => 'value' ) ) ) ) );
		$value   = array(
			'null'           => null,
			'bool'           => true,
			'int'            => 7,
			'float'          => 1.5,
			'string'         => str_repeat( 'ä', Action_Resolver::MAX_STRING_LENGTH ),
			'callableString' => 'strlen',
			'mailString'     => 'mail',
			'dateString'     => 'date',
			'callableArray'  => array( DateTime::class, 'createFromFormat' ),
			'list'           => $entries,
			'deep'           => $deep,
		);

		self::assertTrue( Action_Resolver::is_exact_settings( $value ) );
	}

	/**
	 * @dataProvider invalid_settings_provider
	 * @param array<mixed> $settings Corrupted settings.
	 */
	public function test_rejects_values_the_resolver_would_drop_or_rewrite( array $settings ): void {
		self::assertFalse( Action_Resolver::is_exact_settings( $settings ) );
	}

	/** @return array<string, array{array<mixed>}> */
	public function invalid_settings_provider(): array {
		$too_many = array_fill( 0, Action_Resolver::MAX_SETTING_ENTRIES + 1, true );
		$too_deep = array( 'level-1' => array( 'level-2' => array( 'level-3' => array( 'level-4' => array( 'level-5' => array( 'level-6' => 'value' ) ) ) ) ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Pure value-type fixture, not filesystem access.
		$resource = fopen( 'php://memory', 'r' );

		return array(
			'root entry cap'      => array( $too_many ),
			'nested entry cap'    => array( array( 'nested' => $too_many ) ),
			'depth cap'           => array( array( 'deep' => $too_deep ) ),
			'long key'            => array( array( str_repeat( 'k', Action_Resolver::MAX_STRING_LENGTH + 1 ) => true ) ),
			'long string'         => array( array( 'value' => str_repeat( 'v', Action_Resolver::MAX_STRING_LENGTH + 1 ) ) ),
			'invalid UTF-8 key'   => array( array( "\xC3\x28" => true ) ),
			'invalid UTF-8 value' => array( array( 'value' => "\xC3\x28" ) ),
			'non-finite float'    => array( array( 'value' => INF ) ),
			'object'              => array( array( 'value' => new stdClass() ) ),
			'closure'             => array( array( 'value' => static fn(): bool => true ) ),
			'resource'            => array( array( 'value' => $resource ) ),
		);
	}
}
