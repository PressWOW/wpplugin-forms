<?php
/**
 * Settings repository integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Options\Settings_Repository;

class SettingsRepositoryIntegrationTest extends WP_UnitTestCase {

	private Settings_Repository $repository;

	protected function setUp(): void {
		parent::setUp();
		delete_option( Settings_Repository::OPTION );
		delete_option( Settings_Repository::AKISMET_ENABLE_FLAG );
		$this->repository = new Settings_Repository();
		$this->repository->register_hooks();
	}

	public function test_old_data_typed_reads_and_unknown_keys_are_preserved(): void {
		update_option(
			Settings_Repository::OPTION,
			array(
				'akismet_enabled' => '1',
				'actions'         => array( 'mailerlite' => array( 'api_key' => 'secret' ) ),
				'future_key'      => 'keep',
			),
			false
		);

		$this->assertTrue( $this->repository->bool( 'akismet_enabled' ) );
		$this->assertSame( 'secret', $this->repository->action( 'mailerlite' )['api_key'] );
		$sanitized = $this->repository->sanitize( array( 'akismet_enabled' => '0' ), $this->repository->action_settings() );
		$this->assertFalse( $sanitized['akismet_enabled'] );
		$this->assertSame( 'keep', $sanitized['future_key'] );
	}

	public function test_sanitize_drops_arbitrary_raw_input_keys_while_preserving_stored_keys(): void {
		update_option(
			Settings_Repository::OPTION,
			array(
				'akismet_enabled' => true,
				'actions'         => array(),
				'stored_future'   => 'preserved',
			),
			false
		);

		$sanitized = $this->repository->sanitize(
			array(
				'akismet_enabled' => '1',
				'injected_raw'    => 'untrusted-value',
				'arbitrary_key'   => array( 'nested' => 'evil' ),
			),
			array()
		);

		$this->assertTrue( $sanitized['akismet_enabled'] );
		$this->assertSame( 'preserved', $sanitized['stored_future'] );
		$this->assertArrayNotHasKey( 'injected_raw', $sanitized );
		$this->assertArrayNotHasKey( 'arbitrary_key', $sanitized );
	}

	public function test_external_writes_invalidate_request_memo(): void {
		$this->assertFalse( $this->repository->bool( 'akismet_enabled' ) );
		update_option( Settings_Repository::OPTION, array( 'akismet_enabled' => true ), false );
		$this->assertTrue( $this->repository->bool( 'akismet_enabled' ) );
		delete_option( Settings_Repository::OPTION );
		$this->assertFalse( $this->repository->bool( 'akismet_enabled' ) );
	}

	public function test_activation_flag_is_non_autoloaded_and_consumed_once(): void {
		$this->assertTrue( $this->repository->mark_akismet_auto_enable() );
		$this->assertSame( 'off', $this->autoload_value( Settings_Repository::AKISMET_ENABLE_FLAG ) );
		$this->assertTrue( $this->repository->consume_akismet_auto_enable() );
		$this->assertFalse( $this->repository->consume_akismet_auto_enable() );
	}

	private function autoload_value( string $name ): string {
		global $wpdb;

		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	}
}
