<?php
/**
 * Settings repository integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Options\Settings_Repository;

final class SettingsRepositoryIntegrationTest extends Integration_Test_Case {

	private Settings_Repository $repository;

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings_Repository::OPTION );
		delete_option( Settings_Repository::AKISMET_ENABLE_FLAG );
		$this->repository = new Settings_Repository();
		$this->repository->register_hooks();
	}

	public function tear_down(): void {
		remove_action( 'add_option_' . Settings_Repository::OPTION, array( $this->repository, 'handle_change' ), 10 );
		remove_action( 'update_option_' . Settings_Repository::OPTION, array( $this->repository, 'handle_update' ), 10 );
		remove_action( 'delete_option_' . Settings_Repository::OPTION, array( $this->repository, 'handle_delete' ), 10 );
		parent::tear_down();
	}

	public function test_typed_reads_preserve_unknown_stored_keys_and_drop_untrusted_raw_keys(): void {
		update_option(
			Settings_Repository::OPTION,
			array(
				'akismet_enabled' => '1',
				'actions'         => array( 'mailerlite' => array( 'api_key' => 'secret' ) ),
				'stored_future'   => 'preserved',
			),
			false
		);

		$this->assertTrue( $this->repository->bool( 'akismet_enabled' ) );
		$this->assertSame( 'secret', $this->repository->action( 'mailerlite' )['api_key'] );

		$sanitized = $this->repository->sanitize(
			array(
				'akismet_enabled' => '0',
				'injected_raw'    => 'untrusted-value',
				'arbitrary_key'   => array( 'nested' => 'evil' ),
			),
			$this->repository->action_settings()
		);

		$this->assertFalse( $sanitized['akismet_enabled'] );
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
		global $wpdb;

		$this->assertTrue( $this->repository->mark_akismet_auto_enable() );
		$autoload = (string) $wpdb->get_var(
			$wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Settings_Repository::AKISMET_ENABLE_FLAG )
		);
		$this->assertSame( 'off', $autoload );
		$this->assertTrue( $this->repository->consume_akismet_auto_enable() );
		$this->assertFalse( $this->repository->consume_akismet_auto_enable() );
	}
}
